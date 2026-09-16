<?php
require_once '../db_connection.php';
require_once '../school_year_helpers.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * Faculty-Related Student Complaint Reports (HR).
 *
 * The SAS and Dean report pages carry two tabs because those roles handle
 * both complaints and suggestions. HR handles neither suggestions nor
 * non-faculty complaints, so this page is a single report and has no tab
 * strip — the scope is fixed by hr_report_build() to:
 *
 *     reported_type = 'faculty' AND approval_status = 'approved'
 *
 * Filters, charts, CSV export and the Groq "Ask Reports" search all behave
 * exactly as they do on the other two report pages.
 */

// HR access guard. The session role is re-checked against the database so a
// stale or tampered session cannot grant access on its own.
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../hr/login.php');
    exit;
}

$hrUserId = (int)$_SESSION['user_id'];
$hrRoleStmt = $pdo->prepare('SELECT role, is_active FROM users WHERE id = :id LIMIT 1');
$hrRoleStmt->execute([':id' => $hrUserId]);
$hrUser = $hrRoleStmt->fetch(PDO::FETCH_ASSOC);

if (!$hrUser || $hrUser['role'] !== 'hr' || (int)$hrUser['is_active'] !== 1) {
    header('Location: ../../hr/login.php?status=error&msg=' . urlencode('Unauthorized role access.'));
    exit;
}
$_SESSION['role'] = 'hr';

if (!function_exists('e')) {
    function e($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

function hr_reports_valid_date(string $date): bool
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $parsed !== false && $parsed->format('Y-m-d') === $date;
}

/**
 * Semester and date-window clauses, identical in behaviour to the dean and
 * SAS report pages so the same filter produces the same window everywhere.
 * August–December is the 1st semester.
 */
function hr_reports_semester_clause(string $alias, string $semester, array &$params, string $prefix): string
{
    if ($semester === '1') {
        $params[':' . $prefix . '_start'] = '08-01';
        $params[':' . $prefix . '_end'] = '01-01';
        return " AND (DATE_FORMAT({$alias}.created_at, '%m-%d') >= :{$prefix}_start OR DATE_FORMAT({$alias}.created_at, '%m-%d') < :{$prefix}_end)";
    }

    if ($semester === '2') {
        $params[':' . $prefix . '_start'] = '01-01';
        $params[':' . $prefix . '_end'] = '08-01';
        return " AND DATE_FORMAT({$alias}.created_at, '%m-%d') >= :{$prefix}_start AND DATE_FORMAT({$alias}.created_at, '%m-%d') < :{$prefix}_end";
    }

    return '';
}

function hr_reports_range_clause(string $alias, string $rangeStart, string $rangeEnd, array &$params, string $prefix): string
{
    $clause = '';
    if ($rangeStart !== '') {
        $params[':' . $prefix . '_start'] = $rangeStart;
        $clause .= " AND {$alias}.created_at >= :{$prefix}_start";
    }
    if ($rangeEnd !== '') {
        $params[':' . $prefix . '_end'] = $rangeEnd;
        $clause .= " AND {$alias}.created_at < :{$prefix}_end";
    }
    return $clause;
}

require_once __DIR__ . '/hr_report_analytics.php';
require_once __DIR__ . '/../complaint_groq_helpers.php';

// ---------------------------------------------------------------------
// Filters. Every value is validated against a list built from the data
// before it reaches a query.
// ---------------------------------------------------------------------
$reportSearch = trim((string)($_GET['report_q'] ?? ''));
$reportStatus = trim((string)($_GET['status'] ?? ''));
$reportRange  = in_array((string)($_GET['range'] ?? ''), ['week', 'month', 'year'], true) ? (string)$_GET['range'] : 'month';
$programId    = max(0, (int)($_GET['department'] ?? 0));
$schoolYear   = trim((string)($_GET['school_year'] ?? ''));
$semester     = in_array((string)($_GET['semester'] ?? ''), ['1', '2'], true) ? (string)$_GET['semester'] : '';
$dateFrom     = trim((string)($_GET['date_from'] ?? ''));
$dateTo       = trim((string)($_GET['date_to'] ?? ''));
$isCsvExport  = (string)($_GET['export'] ?? '') === 'csv';

if ($dateFrom !== '' && !hr_reports_valid_date($dateFrom)) { $dateFrom = ''; }
if ($dateTo !== '' && !hr_reports_valid_date($dateTo))     { $dateTo = ''; }
if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
    [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
}

// HR is campus-wide, so every active program is selectable and the
// school-year list is drawn from the faculty complaints themselves.
$departments = $pdo->query('SELECT id, name FROM programs WHERE status = "active" ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
$departmentIds = array_map(static fn(array $d): int => (int)$d['id'], $departments);
if ($programId > 0 && !in_array($programId, $departmentIds, true)) {
    $programId = 0;
}

$availableSchoolYears = $pdo->query(
    "SELECT DISTINCT school_year FROM complaints
      WHERE reported_type = 'faculty' AND school_year IS NOT NULL AND school_year <> ''
      ORDER BY school_year DESC"
)->fetchAll(PDO::FETCH_COLUMN);
if ($schoolYear !== '' && !in_array($schoolYear, $availableSchoolYears, true)) {
    $schoolYear = '';
}

$reportStatusOptions = array_keys(hr_report_status_buckets('complaints'));

// Groq "Ask Reports". Everything the model returns is re-checked against the
// same allow-lists the dropdowns are built from before it is used.
if ((int)($_GET['ai_search'] ?? 0) === 1 && $reportSearch !== '') {
    $interpreted = hr_report_groq_filters($reportSearch, 'complaints', $departments, $availableSchoolYears, [], $reportStatusOptions);

    $aiDepartment = (int)($interpreted['department_id'] ?? 0);
    if ($aiDepartment > 0 && in_array($aiDepartment, $departmentIds, true)) {
        $programId = $aiDepartment;
    }
    if (is_string($interpreted['school_year'] ?? null) && in_array($interpreted['school_year'], $availableSchoolYears, true)) {
        $schoolYear = (string)$interpreted['school_year'];
    }
    if (in_array((string)($interpreted['semester'] ?? ''), ['1', '2'], true)) {
        $semester = (string)$interpreted['semester'];
    }
    if (is_string($interpreted['status'] ?? null) && in_array($interpreted['status'], $reportStatusOptions, true)) {
        $reportStatus = (string)$interpreted['status'];
    }
    if (hr_reports_valid_date((string)($interpreted['date_from'] ?? ''))) { $dateFrom = (string)$interpreted['date_from']; }
    if (hr_reports_valid_date((string)($interpreted['date_to'] ?? '')))   { $dateTo = (string)$interpreted['date_to']; }
    if (trim((string)($interpreted['keyword'] ?? '')) !== '') {
        $reportSearch = trim((string)$interpreted['keyword']);
    }
    if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
        [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
    }
}

if ($reportStatus !== '' && !in_array($reportStatus, $reportStatusOptions, true)) {
    $reportStatus = '';
}

$selectedDepartmentName = '';
foreach ($departments as $d) {
    if ((int)$d['id'] === $programId) { $selectedDepartmentName = (string)$d['name']; break; }
}

$rangeStart = $dateFrom !== '' ? $dateFrom . ' 00:00:00' : '';
$rangeEnd   = $dateTo !== '' ? (new DateTimeImmutable($dateTo))->modify('+1 day')->format('Y-m-d 00:00:00') : '';

// ---------------------------------------------------------------------
// Build. Must stay ahead of the first byte of HTML: the CSV export writes
// its own headers and exits.
// ---------------------------------------------------------------------
$reportData = hr_report_build($pdo, 'complaints', 0, [
    'program_id'  => $programId,
    'school_year' => $schoolYear,
    'semester'    => $semester,
    'office'      => '',
    'status'      => $reportStatus,
    'search'      => $reportSearch,
    'range'       => $reportRange,
    'range_start' => $rangeStart,
    'range_end'   => $rangeEnd,
], $isCsvExport);

if ($isCsvExport) {
    hr_report_export_csv('complaints', 'BISU Balilihan Campus', $reportData['rows']);
}

$reportTotal  = (int)$reportData['total'];
$reportCounts = $reportData['status_counts'];
$reportRows   = $reportData['rows'];

$topLabel    = $reportData['categories'][0]['label'] ?? 'No category yet';
$secondLabel = $reportData['categories'][1]['label'] ?? 'No second category';
$reportSummary = $reportTotal === 0
    ? 'No faculty-related complaints match the selected filters.'
    : $reportTotal . ' ' . ($reportTotal === 1 ? 'complaint was' : 'complaints were')
        . ' found about faculty members. Most were categorized as ' . $topLabel . ', followed by ' . $secondLabel . '.';

$groqSummary = hr_report_groq_summary('faculty-related student complaints', 'BISU Balilihan Campus', $reportTotal, $reportCounts, $topLabel, $secondLabel);
if ($groqSummary !== '') {
    $reportSummary = $groqSummary;
}

$exportUrl = 'hr_reports.php?' . http_build_query(array_filter([
    'report_q'    => $reportSearch,
    'department'  => $programId > 0 ? (string)$programId : '',
    'school_year' => $schoolYear,
    'semester'    => $semester,
    'status'      => $reportStatus,
    'range'       => $reportRange,
    'date_from'   => $dateFrom,
    'date_to'     => $dateTo,
    'export'      => 'csv',
], static fn($v) => $v !== ''));

$percentOf = static function (int $value) use ($reportTotal): int {
    return $reportTotal > 0 ? (int)round($value / $reportTotal * 100) : 0;
};

/**
 * A canvas is opaque to screen readers, so each chart carries a text
 * alternative built from the same rows it plots.
 */
$chartSummary = static function (string $lead, array $rows, string $labelKey = 'label'): string {
    if (!$rows) {
        return $lead . ' No data for the selected filters.';
    }
    $parts = [];
    foreach (array_slice($rows, 0, 6) as $row) {
        $parts[] = $row[$labelKey] . ': ' . (int)$row['total'];
    }
    $more = count($rows) > 6 ? ', and ' . (count($rows) - 6) . ' more' : '';
    return $lead . ' ' . implode(', ', $parts) . $more . '.';
};

$rangeWord = $reportRange === 'week' ? 'week' : ($reportRange === 'year' ? 'year' : 'month');

$hasActiveFilter = $schoolYear !== '' || $semester !== '' || $programId > 0
    || $dateFrom !== '' || $dateTo !== '' || $reportSearch !== ''
    || $reportStatus !== '' || $reportRange !== 'month';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>VOICE - Faculty-Related Complaint Reports</title>
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>
<style>
* { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Poppins', sans-serif; }
body { background: #f9fafb; }
.main { margin-left: 260px; margin-top: 61px; padding: 20px 24px; min-height: calc(100vh - 61px); overflow-y: auto; }

/* ===== PAGE HEADER ===== */
.page-header { margin-bottom: 4px; }
.page-header h2 { font-size: 24px; font-weight: 700; color: #1f2937; }
.page-subtitle { color: #6b7280; font-size: 14px; margin-bottom: 6px; }
.filter-summary { color: #6b7280; font-size: 13px; margin-bottom: 12px; }
.filter-summary strong { color: #374151; font-weight: 600; }
.print-only { display: none; }

/* ===== REPORT TABS ===== */
.rpt-tabs { display: flex; gap: 4px; border-bottom: 1px solid #e5e7eb; margin: 10px 0 16px; flex-wrap: wrap; }
.rpt-tab { padding: 10px 15px; color: #6b7280; text-decoration: none; font-size: 13px; font-weight: 600; border-bottom: 3px solid transparent; white-space: nowrap; }
.rpt-tab:hover { color: #4338CA; }
.rpt-tab.active { color: #4338CA; border-bottom-color: #4338CA; }

/* ===== REPORT: AI SEARCH ===== */
.rpt-ask { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; box-shadow: 0 2px 10px rgba(0,0,0,0.02); padding: 14px; margin-bottom: 14px; }
.rpt-ask-label { display: block; color: #374151; font-size: 12px; font-weight: 700; margin-bottom: 8px; }
.rpt-ask-row { display: flex; gap: 10px; }
.rpt-ask-row input { flex: 1; min-width: 0; height: 38px; border: 1px solid #e5e7eb; border-radius: 8px; padding: 0 12px; font-size: 13px; color: #1f2937; font-family: 'Poppins', sans-serif; outline: none; }
.rpt-ask-row input:focus { border-color: #4338CA; box-shadow: 0 0 0 3px rgba(67, 56, 202,0.1); }
.rpt-ask-btn { display: inline-flex; align-items: center; gap: 6px; border: 0; border-radius: 8px; background: #4338CA; color: #fff; padding: 0 16px; height: 38px; font-weight: 600; font-size: 12.5px; font-family: 'Poppins', sans-serif; cursor: pointer; white-space: nowrap; }
.rpt-ask-btn:hover { background: #3730A3; }
.rpt-ask-hint { margin-top: 8px; color: #6b7280; font-size: 12px; }

/* ===== REPORT: CHARTS & SUMMARY ===== */
.rpt-grid { display: grid; grid-template-columns: minmax(0, 1.6fr) minmax(260px, .9fr); gap: 14px; margin-bottom: 16px; }
@media (max-width: 1050px) { .rpt-grid { grid-template-columns: 1fr; } }
.rpt-card-title { font-size: 14px; font-weight: 600; color: #1f2937; margin-bottom: 12px; }
.rpt-chart-wrap { height: 215px; position: relative; }
.rpt-ai { border-top: 3px solid #4F46E5; }
.rpt-ai-badge { display: inline-flex; align-items: center; gap: 5px; color: #4338CA; background: #f3e8ff; border-radius: 99px; padding: 5px 9px; font-size: 11px; font-weight: 700; margin-bottom: 10px; letter-spacing: .03em; }
.rpt-ai p { color: #52627a; font-size: 12.5px; line-height: 1.7; }
.rpt-ai-note { margin-top: 12px; padding-top: 11px; border-top: 1px solid #f1ecfb; color: #6b7280; font-size: 12px; }

/* ===== REPORT: OFFICE BARS ===== */
.rpt-office { display: grid; grid-template-columns: minmax(110px, 1fr) 2fr 34px; align-items: center; gap: 10px; margin: 12px 0; font-size: 12px; color: #52627a; }
.rpt-bar { height: 8px; background: #E0E7FF; border-radius: 5px; overflow: hidden; }
.rpt-bar span { display: block; height: 100%; background: #4F46E5; border-radius: 5px; }
.rpt-office strong { font-size: 12px; color: #374151; text-align: right; }

/* ===== REPORT: TABLE ===== */
/* Visible to screen readers only — carries the table caption that the
   charts point at via aria-describedby, without altering the layout. */
.sr-only {
    position: absolute;
    width: 1px;
    height: 1px;
    padding: 0;
    margin: -1px;
    overflow: hidden;
    clip: rect(0, 0, 0, 0);
    white-space: nowrap;
    border: 0;
}
.rpt-table-wrap { overflow-x: auto; }
.rpt-table { min-width: 980px; }
.rpt-subject { max-width: 230px; color: #1f2937; font-weight: 600; }
.rpt-subject small { display: block; overflow: hidden; color: #6b7280; font-size: 12px; font-weight: 400; text-overflow: ellipsis; white-space: nowrap; }
.rpt-status { display: inline-block; padding: 4px 9px; border-radius: 6px; background: #f3f4f6; color: #52627a; font-size: 11.5px; font-weight: 600; white-space: nowrap; }
/* Keyed by the bucket names in dean_report_status_buckets(), not by raw
   column values. Anything unmatched keeps the neutral grey above. */
.rpt-status.resolved, .rpt-status.implemented { background: #dcfce7; color: #166534; }
.rpt-status.accepted, .rpt-status.reviewed { background: #ccfbf1; color: #0f766e; }
.rpt-status.under_review, .rpt-status.needs_info { background: #fef3c7; color: #92400e; }
.rpt-status.new, .rpt-status.planned, .rpt-status.in_progress { background: #dbeafe; color: #1e40af; }
.rpt-status.dismissed, .rpt-status.not_feasible { background: #fee2e2; color: #b91c1c; }
.rpt-view { color: #4338CA; text-decoration: none; font-weight: 600; white-space: nowrap; }
.rpt-view:hover { text-decoration: underline; }

/* ===== REPORT: KEYBOARD FOCUS =====
   The page-wide reset zeroes out default outlines, so every interactive
   element added by the report tabs declares its own visible indicator.
   :focus-visible keeps the ring for keyboard users without flashing it
   on mouse clicks. */
.rpt-tab:focus-visible,
.rpt-view:focus-visible,
.rpt-ask-btn:focus-visible,
.rpt-ask-row input:focus-visible {
    outline: 2px solid #4338CA;
    outline-offset: 2px;
    border-radius: 4px;
}

/* ===== REPORT: REDUCED MOTION =====
   Scoped to the report tabs' own components; the Overview tab keeps its
   existing behaviour untouched. */
@media (prefers-reduced-motion: reduce) {
    .rpt-tab,
    .rpt-view,
    .rpt-ask-btn,
    .rpt-ask-row input,
    .rpt-bar span {
        transition: none !important;
        animation: none !important;
    }
}
.rpt-empty { text-align: center; color: #6b7280; padding: 26px 10px; font-size: 12.5px; }
.rpt-capped { margin-top: 10px; color: #6b7280; font-size: 12px; }

/* ===== FILTER BAR ===== */
.filter-bar {
    background: #fff;
    border: 1px solid #e5e7eb;
    border-radius: 12px;
    box-shadow: 0 2px 10px rgba(0,0,0,0.02);
    padding: 12px 14px;
    margin-bottom: 16px;
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    gap: 10px;
}
.filter-form { display: flex; flex-wrap: nowrap; gap: 10px; align-items: flex-end; flex: 1 1 700px; min-width: 0; }
.filter-field { display: flex; flex-direction: column; gap: 4px; min-width: 0; flex: 1 1 125px; }
.filter-field label { font-size: 11px; font-weight: 600; color: #52627a; text-transform: uppercase; letter-spacing: .03em; }
.filter-select {
    height: 36px;
    padding: 6px 10px;
    border: 1px solid #e5e7eb;
    border-radius: 8px;
    background: #fff;
    font-size: 12.5px;
    color: #1f2937;
    font-family: 'Poppins', sans-serif;
    min-width: 0;
    width: 100%;
    cursor: pointer;
}
.filter-select:focus { outline: none; border-color: #4338CA; box-shadow: 0 0 0 3px rgba(67, 56, 202,0.1); }
input.filter-select { cursor: text; }

.filter-actions { display: flex; gap: 8px; align-items: flex-end; flex: 0 0 auto; }
.btn-print, .btn-ghost {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    height: 36px;
    padding: 7px 12px;
    border-radius: 8px;
    font-size: 12.5px;
    font-weight: 600;
    cursor: pointer;
    text-decoration: none;
    border: none;
    font-family: 'Poppins', sans-serif;
    white-space: nowrap;
}
.btn-print { background: #4338CA; color: #fff; min-width: 125px; justify-content: center; }
.btn-ghost { background: #fff; color: #6b7280; border: 1px solid #e5e7eb; }
.btn-ghost:hover { background: #f3f4f6; color: #374151; }

/* ===== KPI METRICS ===== */
.metrics-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 14px; margin-bottom: 16px; }
@media (max-width: 1200px) { .metrics-grid { grid-template-columns: repeat(2, 1fr); } }
@media (max-width: 640px) { .metrics-grid { grid-template-columns: 1fr; } }

.metric-card {
    background: #fff;
    padding: 13px 14px;
    border-radius: 12px;
    border: 1px solid #e5e7eb;
    box-shadow: 0 2px 10px rgba(0,0,0,0.02);
    display: flex;
    align-items: center;
    gap: 11px;
    transition: transform 0.2s ease;
    text-decoration: none;
    color: inherit;
    cursor: pointer;
}
.metric-card:hover { transform: translateY(-3px); box-shadow: 0 5px 15px rgba(0,0,0,0.05); }
.metric-card.active { border-color: #4338CA; box-shadow: 0 0 0 3px rgba(67, 56, 202,0.12), 0 5px 15px rgba(0,0,0,0.05); }
.metric-icon { width: 42px; height: 42px; border-radius: 10px; display: flex; justify-content: center; align-items: center; font-size: 20px; flex-shrink: 0; }
.icon-blue { background: #eff6ff; color: #3b82f6; }
.icon-purple { background: #f3e8ff; color: #4F46E5; }
.icon-green { background: #dcfce7; color: #15803D; }
.icon-amber { background: #fef3c7; color: #92400E; }
.metric-info h4 { color: #6b7280; font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: .03em; margin-bottom: 3px; }
.metric-info .value { font-size: 21px; font-weight: 700; color: #1f2937; line-height: 1; }
.metric-info .sub { font-size: 12px; color: #6B7280; margin-top: 4px; }

/* ===== SHARED CARD ===== */
.data-card { background: #fff; padding: 16px 18px; border-radius: 12px; border: 1px solid #e5e7eb; box-shadow: 0 2px 10px rgba(0,0,0,0.02); margin-bottom: 16px; }
.card-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 11px; flex-wrap: wrap; gap: 8px; }
.card-header h3 { font-size: 16px; font-weight: 600; color: #1f2937; }
.card-header p { font-size: 12.5px; color: #6B7280; margin-top: 2px; }

/* ===== DIRECTORY TOOLBAR ===== */
.directory-toolbar { display: flex; gap: 8px; align-items: center; margin-bottom: 11px; flex-wrap: wrap; }
.search-box { display: flex; align-items: center; background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 8px; padding: 7px 10px; flex: 1; min-width: 220px; }
.search-box i { color: #6B7280; margin-right: 8px; }
.search-box input { border: none; background: transparent; outline: none; width: 100%; font-size: 13.5px; font-family: 'Poppins', sans-serif; }

/* ===== TABLE ===== */
table { width: 100%; border-collapse: collapse; min-width: 760px; }
.data-card > div[style*="overflow"] { overflow-x: auto; }
th { text-align: left; font-size: 11px; color: #6B7280; padding: 9px 10px; border-bottom: 2px solid #f0f1f3; font-weight: 600; text-transform: uppercase; letter-spacing: .03em; }
td { padding: 10px; font-size: 13px; color: #374151; border-bottom: 1px solid #f9f9f9; vertical-align: middle; }
tbody tr:hover td { background: #fafafa; }
.report-student-row { cursor: pointer; }
.report-student-row:focus td { background: #f5f3ff; outline: none; }
.complaint-count-badge { display: inline-flex; align-items: center; justify-content: center; min-width: 34px; padding: 5px 10px; border-radius: 999px; background: #eef2ff; color: #4338ca; font-weight: 600; text-decoration: none; font-size: 13px; }
.complaint-count-badge:hover { background: #e0e7ff; }
.status-active { background: #dcfce7; color: #15803D; padding: 5px 10px; border-radius: 6px; font-size: 12px; font-weight: 600; }
.status-inactive { background: #fee2e2; color: #dc2626; padding: 5px 10px; border-radius: 6px; font-size: 12px; font-weight: 600; }

@media (max-width: 900px) {
    .main { margin-left: 0 !important; padding: 16px !important; }
    .filter-bar { align-items: stretch; }
    .filter-form { flex-wrap: wrap; }
    .filter-field { flex: 1 1 180px; }
    .filter-actions { justify-content: flex-end; }
}

@media (max-width: 640px) {
    .filter-actions { width: 100%; justify-content: stretch; }
    .filter-actions > * { flex: 1; }
    .metrics-grid { gap: 10px; }
    .metric-card { padding: 11px; }
    .data-card { padding: 14px 12px; }
}

/* ===== PRINT ===== */
@media print {
    @page { size: landscape; margin: 12mm; }
    body { background: #fff; }
    .topbar, .sidebar, .mobile-sidebar-overlay, .no-print { display: none !important; }
    .main { margin: 0 !important; padding: 0 !important; }
    /* Overview prints the directory alone; the report tabs print in full
       (summary, charts and table), so the blanket hide is scoped. */
    body.tab-overview .main > * { display: none !important; }
    body.tab-overview .main > .directory-card { display: block !important; }
    body.tab-report .rpt-tabs { display: none !important; }
    body.tab-report .rpt-grid { grid-template-columns: 1fr !important; }
    body.tab-report .rpt-table-wrap { overflow: visible !important; }
    body.tab-report .rpt-table { min-width: 0 !important; table-layout: fixed; font-size: 10px; }
    body.tab-report .rpt-table th, body.tab-report .rpt-table td { padding: 6px 5px; word-wrap: break-word; }
    body.tab-report .rpt-subject { max-width: none; }
    body.tab-report .rpt-subject small { white-space: normal; }
    body.tab-report canvas { max-width: 100% !important; }
    .directory-card { padding: 0 !important; margin: 0 !important; width: 100% !important; }
    .directory-card > div[style*="overflow"] { overflow: visible !important; }
    .directory-card table { width: 100% !important; min-width: 0 !important; table-layout: fixed; font-size: 10px; }
    .directory-card th, .directory-card td { padding: 7px 6px; word-wrap: break-word; }
    .print-only { display: block !important; }
    .data-card, .metric-card { box-shadow: none !important; border: 1px solid #ddd !important; break-inside: avoid; }
    .metrics-grid { gap: 12px; }
    .rpt-table-wrap { max-height: none !important; overflow: visible !important; }
    .complaint-count-badge { background: none !important; color: #111 !important; text-decoration: none !important; padding: 0 !important; }
    a { color: inherit !important; }
}
</style>
</head>

<body class="tab-report">

<?php include 'hr_topbar.php'; ?>
<?php include 'hr_sidebar.php'; ?>

<div class="main">

    <div class="page-header">
        <h1>Faculty-Related Complaint Reports</h1>
    </div>
    <p class="page-subtitle">Student complaints concerning faculty members, campus-wide.</p>
    <p class="print-only" style="font-size:12px;color:#6B7280;margin-bottom:16px;">
        Generated <?php echo e(date('F j, Y g:i A')); ?> by the HR Office
    </p>

    <!-- ASK REPORTS (AI) -->
    <form class="rpt-ask no-print" method="GET" action="hr_reports.php">
        <input type="hidden" name="ai_search" value="1">
        <label class="rpt-ask-label" for="rptAsk">Ask Reports &mdash; Powered by Groq</label>
        <div class="rpt-ask-row">
            <input id="rptAsk" name="report_q" value="<?php echo e($reportSearch); ?>"
                   placeholder="Ask about faculty complaints (keyword, category, department, school year, semester, status, dates...)">
            <button class="rpt-ask-btn" type="submit"><i class='bx bx-search-alt'></i> Generate Report</button>
        </div>
        <p class="rpt-ask-hint">Results always stay within faculty-related complaints. Plain keywords work too.</p>
    </form>

    <!-- FILTERS -->
    <div class="filter-bar no-print">
        <form method="GET" action="hr_reports.php" class="filter-form" style="flex-wrap:wrap;">
            <div class="filter-field">
                <label for="rptKeyword">Search / Keyword</label>
                <input class="filter-select" type="text" id="rptKeyword" name="report_q" value="<?php echo e($reportSearch); ?>" placeholder="Ticket no, text, category...">
            </div>
            <div class="filter-field">
                <label for="rptDepartment">Department</label>
                <select class="filter-select" id="rptDepartment" name="department">
                    <option value="">All Departments</option>
                    <?php foreach ($departments as $d): ?>
                        <option value="<?php echo (int)$d['id']; ?>" <?php echo $programId === (int)$d['id'] ? 'selected' : ''; ?>><?php echo e($d['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-field">
                <label for="rptSchoolYear">School Year</label>
                <select class="filter-select" id="rptSchoolYear" name="school_year">
                    <option value="">All School Years</option>
                    <?php foreach ($availableSchoolYears as $year): ?>
                        <option value="<?php echo e($year); ?>" <?php echo $schoolYear === $year ? 'selected' : ''; ?>><?php echo e($year); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-field">
                <label for="rptSemester">Semester</label>
                <select class="filter-select" id="rptSemester" name="semester">
                    <option value="">All Semesters</option>
                    <option value="1" <?php echo $semester === '1' ? 'selected' : ''; ?>>1st Semester</option>
                    <option value="2" <?php echo $semester === '2' ? 'selected' : ''; ?>>2nd Semester</option>
                </select>
            </div>
            <div class="filter-field">
                <label for="rptStatus">Status</label>
                <select class="filter-select" id="rptStatus" name="status">
                    <option value="">All Statuses</option>
                    <?php foreach ($reportStatusOptions as $statusOption): ?>
                        <option value="<?php echo e($statusOption); ?>" <?php echo $reportStatus === $statusOption ? 'selected' : ''; ?>><?php echo e(hr_report_status_label('complaints', $statusOption)); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-field">
                <label for="rptRange">Trend Grouping</label>
                <select class="filter-select" id="rptRange" name="range">
                    <option value="week" <?php echo $reportRange === 'week' ? 'selected' : ''; ?>>Weekly</option>
                    <option value="month" <?php echo $reportRange === 'month' ? 'selected' : ''; ?>>Monthly</option>
                    <option value="year" <?php echo $reportRange === 'year' ? 'selected' : ''; ?>>Yearly</option>
                </select>
            </div>
            <div class="filter-field">
                <label for="rptDateFrom">From Date</label>
                <input class="filter-select" type="date" id="rptDateFrom" name="date_from" value="<?php echo e($dateFrom); ?>">
            </div>
            <div class="filter-field">
                <label for="rptDateTo">To Date</label>
                <input class="filter-select" type="date" id="rptDateTo" name="date_to" value="<?php echo e($dateTo); ?>">
            </div>
            <div class="filter-actions" style="padding-bottom:1px;">
                <?php if ($hasActiveFilter): ?>
                    <a class="btn-ghost" href="hr_reports.php"><i class='bx bx-x'></i> Clear</a>
                <?php endif; ?>
                <a class="btn-ghost" href="<?php echo e($exportUrl); ?>"><i class='bx bx-download'></i> Export CSV</a>
                <button type="button" class="btn-ghost" onclick="window.print()"><i class='bx bx-printer'></i> Print</button>
                <button type="submit" class="btn-print"><i class='bx bx-filter-alt'></i> Apply Filters</button>
            </div>
        </form>
    </div>

    <!-- KPI METRICS -->
    <div class="metrics-grid">
        <div class="metric-card" style="cursor:default;">
            <div class="metric-icon icon-purple"><i class='bx bx-briefcase'></i></div>
            <div class="metric-info">
                <h4>Total Complaints</h4>
                <div class="value"><?php echo number_format($reportTotal); ?></div>
                <div class="sub">100% of results</div>
            </div>
        </div>
        <div class="metric-card" style="cursor:default;">
            <div class="metric-icon icon-green"><i class='bx bx-check-circle'></i></div>
            <div class="metric-info">
                <h4>Resolved</h4>
                <div class="value"><?php echo number_format($reportCounts['resolved']); ?></div>
                <div class="sub"><?php echo $percentOf($reportCounts['resolved']); ?>% of results</div>
            </div>
        </div>
        <div class="metric-card" style="cursor:default;">
            <div class="metric-icon icon-blue"><i class='bx bx-time-five'></i></div>
            <div class="metric-info">
                <h4>Under Review</h4>
                <div class="value"><?php echo number_format($reportCounts['under_review']); ?></div>
                <div class="sub"><?php echo $percentOf($reportCounts['under_review']); ?>% of results</div>
            </div>
        </div>
        <div class="metric-card" style="cursor:default;">
            <div class="metric-icon icon-amber"><i class='bx bx-hourglass'></i></div>
            <div class="metric-info">
                <h4>New</h4>
                <div class="value"><?php echo number_format($reportCounts['new']); ?></div>
                <div class="sub"><?php echo $percentOf($reportCounts['new']); ?>% of results</div>
            </div>
        </div>
    </div>

    <!-- CATEGORY + AI SUMMARY -->
    <div class="rpt-grid">
        <div class="data-card" style="margin-bottom:0;">
            <div class="rpt-card-title">Top Complaint Categories</div>
            <?php if ($reportData['categories']): ?>
                <div class="rpt-chart-wrap"><canvas id="rptCategoryChart" role="img" aria-describedby="rptRecordsTable"
                    aria-label="<?php echo e($chartSummary('Bar chart of faculty-related complaints by category.', $reportData['categories'])); ?>"></canvas></div>
            <?php else: ?>
                <div class="rpt-empty">No category data for the selected filters.</div>
            <?php endif; ?>
        </div>
        <div class="data-card rpt-ai" style="margin-bottom:0;">
            <span class="rpt-ai-badge"><i class='bx bx-bulb'></i> AI SUMMARY</span>
            <div class="rpt-card-title">Summary</div>
            <p><?php echo e($reportSummary); ?></p>
            <p class="rpt-ai-note">AI-generated from the figures shown on this page. Verify against the table below before quoting it.</p>
        </div>
    </div>

    <!-- TREND + DEPARTMENTS -->
    <div class="rpt-grid">
        <div class="data-card" style="margin-bottom:0;">
            <div class="rpt-card-title">Complaints Over Time</div>
            <?php if ($reportData['trend']): ?>
                <div class="rpt-chart-wrap"><canvas id="rptTrendChart" role="img" aria-describedby="rptRecordsTable"
                    aria-label="<?php echo e($chartSummary('Line chart of faculty-related complaints over time, grouped by ' . $rangeWord . '.', $reportData['trend'], 'period')); ?>"></canvas></div>
            <?php else: ?>
                <div class="rpt-empty">No activity in the selected period.</div>
            <?php endif; ?>
        </div>
        <div class="data-card" style="margin-bottom:0;">
            <div class="rpt-card-title">Complaints by Student Department</div>
            <?php if ($reportData['departments']): ?>
                <div class="rpt-chart-wrap"><canvas id="rptDepartmentChart" role="img" aria-describedby="rptRecordsTable"
                    aria-label="<?php echo e($chartSummary('Bar chart of faculty-related complaints by the filing student department.', $reportData['departments'])); ?>"></canvas></div>
            <?php else: ?>
                <div class="rpt-empty">No department data for the selected filters.</div>
            <?php endif; ?>
        </div>
    </div>

    <!-- RESULTS TABLE -->
    <div class="data-card">
        <div class="card-header">
            <div>
                <h3>Faculty-Related Complaint Records</h3>
                <p>School Year: <?php echo $schoolYear !== '' ? e($schoolYear) : 'All'; ?> &middot;
                    Semester: <?php echo $semester !== '' ? e($semester === '1' ? '1st Semester' : '2nd Semester') : 'All'; ?> &middot;
                    Department: <?php echo $programId > 0 ? e($selectedDepartmentName) : 'All'; ?> &middot;
                    Status: <?php echo $reportStatus !== '' ? e(hr_report_status_label('complaints', $reportStatus)) : 'All'; ?> &middot;
                    Dates: <?php echo e($dateFrom !== '' ? $dateFrom : 'Beginning'); ?> to <?php echo e($dateTo !== '' ? $dateTo : 'Today'); ?></p>
            </div>
        </div>

        <div class="rpt-table-wrap">
            <table class="rpt-table" id="rptRecordsTable">
                <caption class="sr-only">
                    Faculty-related student complaint records matching the selected filters &mdash; the text alternative for the charts above.
                </caption>
                <thead>
                    <tr>
                        <th scope="col">Ticket No</th>
                        <th scope="col">Date Submitted</th>
                        <th scope="col">Complaint</th>
                        <th scope="col">Category</th>
                        <th scope="col">Department</th>
                        <th scope="col">School Year</th>
                        <th scope="col">Semester</th>
                        <th scope="col">Status</th>
                        <th scope="col" class="no-print">Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$reportRows): ?>
                    <tr><td class="rpt-empty" colspan="9">No faculty-related complaints match the selected filters.</td></tr>
                <?php else: foreach ($reportRows as $row):
                        $statusBucket = hr_report_status_bucket('complaints', (string)$row['status']); ?>
                    <tr>
                        <td><strong><?php echo e($row['ticket_no'] ?: '—'); ?></strong></td>
                        <td><?php echo e(date('M j, Y', strtotime((string)$row['created_at']))); ?></td>
                        <td class="rpt-subject">
                            <?php echo e($row['act_complained_of'] ?: 'Complaint'); ?>
                            <small><?php echo e($row['narrative_report']); ?></small>
                        </td>
                        <td><?php echo e($row['category_name']); ?></td>
                        <td><?php echo e($row['department_name']); ?></td>
                        <td><?php echo e($row['school_year'] ?: 'N/A'); ?></td>
                        <td><?php echo e(hr_report_semester_label($row['semester'])); ?></td>
                        <td><span class="rpt-status <?php echo e($statusBucket); ?>"><?php echo e(hr_report_status_label('complaints', (string)$row['status'])); ?></span></td>
                        <td class="no-print"><a class="rpt-view" href="hr_complaint_detail.php?id=<?php echo (int)$row['id']; ?>">View</a></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($reportTotal > count($reportRows)): ?>
            <p class="rpt-capped">Showing the <?php echo count($reportRows); ?> most recent of <?php echo number_format($reportTotal); ?> matching complaints. Export to CSV for the full list.</p>
        <?php endif; ?>
    </div>

</div>

<script>
(function () {
    if (!window.Chart) { return; }

    const horizontal = {
        indexAxis: 'y', responsive: true, maintainAspectRatio: false,
        plugins: { legend: { display: false } },
        scales: { x: { beginAtZero: true, ticks: { precision: 0 } }, y: { grid: { display: false } } }
    };
    const lineOptions = {
        responsive: true, maintainAspectRatio: false,
        plugins: { legend: { display: false } },
        scales: { y: { beginAtZero: true, ticks: { precision: 0 } }, x: { grid: { display: false } } }
    };

    const cat = document.getElementById('rptCategoryChart');
    if (cat) {
        new Chart(cat, { type: 'bar', data: {
            labels: <?php echo json_encode(array_column($reportData['categories'], 'label'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
            datasets: [{ data: <?php echo json_encode(array_map('intval', array_column($reportData['categories'], 'total'))); ?>, backgroundColor: '#4338CA', borderRadius: 5, barThickness: 18 }]
        }, options: horizontal });
    }

    const dept = document.getElementById('rptDepartmentChart');
    if (dept) {
        new Chart(dept, { type: 'bar', data: {
            labels: <?php echo json_encode(array_column($reportData['departments'], 'label'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
            datasets: [{ data: <?php echo json_encode(array_map('intval', array_column($reportData['departments'], 'total'))); ?>, backgroundColor: '#B45309', borderRadius: 5, barThickness: 18 }]
        }, options: horizontal });
    }

    const trend = document.getElementById('rptTrendChart');
    if (trend) {
        new Chart(trend, { type: 'line', data: {
            labels: <?php echo json_encode(array_column($reportData['trend'], 'period'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
            datasets: [{ data: <?php echo json_encode(array_map('intval', array_column($reportData['trend'], 'total'))); ?>, borderColor: '#4338CA', backgroundColor: 'rgba(67, 56, 202,.12)', fill: true, tension: .35, pointRadius: 3 }]
        }, options: lineOptions });
    }
})();
</script>
</body>
</html>
