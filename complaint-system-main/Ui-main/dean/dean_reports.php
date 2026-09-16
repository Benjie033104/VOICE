<?php
session_start();
require_once '../db_connection.php';

// Ensure dean access
function require_dean_session($pdo) {
    if (!isset($_SESSION['user_id'])) {
        header('Location: /complaint-system-main/dean/login.php');
        exit;
    }

    if (($_SESSION['role'] ?? '') === 'dean') {
        return true;
    }

    $stmt = $pdo->prepare('SELECT role FROM users WHERE id = ?');
    $stmt->execute([$_SESSION['user_id']]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($user && $user['role'] === 'dean') {
        $_SESSION['role'] = 'dean';
        return true;
    }

    header('Location: /complaint-system-main/dean/login.php');
    exit;
}

require_dean_session($pdo);
require_once __DIR__ . '/../school_year_helpers.php';

if (!function_exists('e')) {
    function e($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

// Get dean's college. This is the ONLY source of truth for which college's
// data this page ever queries — every query below is scoped to it, so a
// dean can never see another college's reports regardless of what filter
// values are passed in the URL.
$deanProfileStmt = $pdo->prepare('SELECT college_id, first_name, last_name FROM dean_profiles WHERE user_id = ?');
$deanProfileStmt->execute([$_SESSION['user_id']]);
$deanProfile = $deanProfileStmt->fetch(PDO::FETCH_ASSOC);
$collegeId = $deanProfile['college_id'] ?? null;
$deanDisplayName = trim((string)(($deanProfile['first_name'] ?? '') . ' ' . ($deanProfile['last_name'] ?? '')));
if ($deanDisplayName === '') {
    $deanDisplayName = 'Dean';
}

if (!$collegeId) {
    $collegeStmt = $pdo->prepare('SELECT id FROM colleges LIMIT 1');
    $collegeStmt->execute();
    $college = $collegeStmt->fetch(PDO::FETCH_ASSOC);
    $collegeId = $college['id'] ?? 1;
}
$collegeId = (int)$collegeId;

// Get college information
$collegeStmt = $pdo->prepare('SELECT code, name FROM colleges WHERE id = ?');
$collegeStmt->execute([$collegeId]);
$collegeInfo = $collegeStmt->fetch(PDO::FETCH_ASSOC);
$collegeName = $collegeInfo['name'] ?? 'Unknown College';
$collegeCode = $collegeInfo['code'] ?? 'N/A';

// ---------------------------------------------------------------------
// Filters: School Year, Semester, and Department (program). All three
// are validated server-side against this dean's own college before use, so
// a tampered request param can never pull in another college's data.
// ---------------------------------------------------------------------

// Departments/programs within THIS college only.
$departmentsStmt = $pdo->prepare('SELECT id, name FROM programs WHERE college_id = ? ORDER BY name ASC');
$departmentsStmt->execute([$collegeId]);
$departments = $departmentsStmt->fetchAll(PDO::FETCH_ASSOC);
$departmentIds = array_map(static fn($d) => (int)$d['id'], $departments);

$programId = (int)($_GET['department'] ?? 0);
if ($programId <= 0 || !in_array($programId, $departmentIds, true)) {
    $programId = 0; // 0 = All Departments
}
$selectedDepartmentName = '';
foreach ($departments as $d) {
    if ((int)$d['id'] === $programId) {
        $selectedDepartmentName = (string)$d['name'];
        break;
    }
}

// School years with data in this college, plus the current one.
$availableSchoolYears = sy_list_for_college($pdo, $collegeId);
$schoolYear = trim((string)($_GET['school_year'] ?? ''));
if ($schoolYear !== '' && (!sy_is_valid_label($schoolYear) || !in_array($schoolYear, $availableSchoolYears, true))) {
    $schoolYear = '';
}

$semester = trim((string)($_GET['semester'] ?? ''));
if (!in_array($semester, ['1', '2'], true)) {
    $semester = '';
}

$dateFrom = trim((string)($_GET['date_from'] ?? ''));
$dateTo = trim((string)($_GET['date_to'] ?? ''));

function dean_reports_valid_date(string $date): bool
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $parsed !== false && $parsed->format('Y-m-d') === $date;
}

if ($dateFrom !== '' && !dean_reports_valid_date($dateFrom)) {
    $dateFrom = '';
}
if ($dateTo !== '' && !dean_reports_valid_date($dateTo)) {
    $dateTo = '';
}
if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
    [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
}

// Phase 6: the 'complaints' and 'resolved_complaints' card filters went out
// with the two complaint KPI cards that set them. A stale bookmark carrying
// either value now fails this allow-list and falls back to 'All Records'.
$cardFilter = trim((string)($_GET['card_filter'] ?? ''));
if (!in_array($cardFilter, ['suggestions', 'reviewed_suggestions'], true)) {
    $cardFilter = '';
}
$cardFilterLabels = [
    '' => 'All Records',
    'suggestions' => 'Suggestions',
    'reviewed_suggestions' => 'Reviewed Suggestions',
];

// ---------------------------------------------------------------------
// Report tabs. "overview" is the original Enrollees Directory view; the
// other two mirror the SAS report page (admin/report.php) but stay scoped
// to this dean's own college. The report-only filters are parsed here,
// ahead of $reportRangeStart below, so the AI search can rewrite the dates
// and have the rest of the page pick the new window up.
// ---------------------------------------------------------------------
// Phase 6: 'complaints' is no longer an accepted tab. The Dean does not
// handle complaints, so the Complaint Reports tab and every code path that
// built a complaint report from it are gone. ?tab=complaints now fails this
// allow-list and lands on the Overview, the same as any other bad value.
$reportTab = (string)($_GET['tab'] ?? 'overview');
if (!in_array($reportTab, ['overview', 'suggestions'], true)) {
    $reportTab = 'overview';
}
$isReportTab = $reportTab !== 'overview';
$isCsvExport = $isReportTab && (string)($_GET['export'] ?? '') === 'csv';

$reportSearch = '';
$reportOffice = '';
$reportStatus = '';
$reportRange = 'month';
$reportOffices = [];
$reportStatusOptions = [];

if ($isReportTab) {
    require_once __DIR__ . '/dean_report_analytics.php';
    require_once __DIR__ . '/../complaint_groq_helpers.php';

    $reportSearch = trim((string)($_GET['report_q'] ?? ''));
    $reportOffice = trim((string)($_GET['office'] ?? ''));
    $reportStatus = trim((string)($_GET['status'] ?? ''));
    $reportRange = in_array((string)($_GET['range'] ?? ''), ['week', 'month', 'year'], true) ? (string)$_GET['range'] : 'month';

    // Offices this college's own suggestions were actually routed to.
    $officeStmt = $pdo->prepare("SELECT DISTINCT TRIM(office) AS office FROM suggestions WHERE college_id = :college_id AND office IS NOT NULL AND TRIM(office) <> '' ORDER BY office");
    $officeStmt->execute([':college_id' => $collegeId]);
    $reportOffices = $officeStmt->fetchAll(PDO::FETCH_COLUMN);

    // Bucket keys, not raw column values — see dean_report_status_buckets().
    // 'rejected'/'declined' have no bucket on purpose: the dean's suggestion
    // list hides them, so they must not be filterable here either.
    $reportStatusOptions = array_keys(dean_report_status_buckets($reportTab));

    if ((int)($_GET['ai_search'] ?? 0) === 1 && $reportSearch !== '') {
        // Everything the model returns is re-checked against the same
        // allow-lists the dropdowns are built from before it is used.
        $interpreted = dean_report_groq_filters($reportSearch, $reportTab, $departments, $availableSchoolYears, $reportOffices, $reportStatusOptions);

        $aiDepartment = (int)($interpreted['department_id'] ?? 0);
        if ($aiDepartment > 0 && in_array($aiDepartment, $departmentIds, true)) {
            $programId = $aiDepartment;
            $selectedDepartmentName = '';
            foreach ($departments as $d) {
                if ((int)$d['id'] === $programId) {
                    $selectedDepartmentName = (string)$d['name'];
                    break;
                }
            }
        }
        if (is_string($interpreted['school_year'] ?? null) && in_array($interpreted['school_year'], $availableSchoolYears, true)) {
            $schoolYear = (string)$interpreted['school_year'];
        }
        if (in_array((string)($interpreted['semester'] ?? ''), ['1', '2'], true)) {
            $semester = (string)$interpreted['semester'];
        }
        if ($reportTab === 'suggestions' && is_string($interpreted['office'] ?? null) && in_array($interpreted['office'], $reportOffices, true)) {
            $reportOffice = (string)$interpreted['office'];
        }
        if (is_string($interpreted['status'] ?? null) && in_array($interpreted['status'], $reportStatusOptions, true)) {
            $reportStatus = (string)$interpreted['status'];
        }
        if (dean_reports_valid_date((string)($interpreted['date_from'] ?? ''))) {
            $dateFrom = (string)$interpreted['date_from'];
        }
        if (dean_reports_valid_date((string)($interpreted['date_to'] ?? ''))) {
            $dateTo = (string)$interpreted['date_to'];
        }
        if (trim((string)($interpreted['keyword'] ?? '')) !== '') {
            $reportSearch = trim((string)$interpreted['keyword']);
        }
        if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }
    }

    if ($reportOffice !== '' && !in_array($reportOffice, $reportOffices, true)) {
        $reportOffice = '';
    }
    if ($reportStatus !== '' && !in_array($reportStatus, $reportStatusOptions, true)) {
        $reportStatus = '';
    }
}

$reportRangeStart = $dateFrom !== '' ? $dateFrom . ' 00:00:00' : '';
$reportRangeEnd = $dateTo !== ''
    ? (new DateTimeImmutable($dateTo))->modify('+1 day')->format('Y-m-d 00:00:00')
    : '';

// Student search and counts (Enrollees Directory)
$q = trim((string)($_GET['q'] ?? ''));
$sort = trim((string)($_GET['sort'] ?? ''));

$filterPreserve = array_filter([
    'q' => $q,
    'sort' => $sort,
    'school_year' => $schoolYear,
    'semester' => $semester,
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
    'department' => $programId > 0 ? (string)$programId : '',
    'card_filter' => $cardFilter,
], static fn($v) => $v !== '');

$cardFilterUrl = static function (string $value) use ($filterPreserve): string {
    $params = $filterPreserve;
    if ($value === '') {
        unset($params['card_filter']);
    } else {
        $params['card_filter'] = $value;
    }
    return 'dean_reports.php' . ($params !== [] ? '?' . http_build_query($params) : '');
};

function dean_reports_semester_clause(string $alias, string $semester, array &$params, string $prefix): string
{
    if ($semester === '1') {
        $params[":" . $prefix . "_start"] = '08-01';
        $params[":" . $prefix . "_end"] = '01-01';
        return " AND (DATE_FORMAT({$alias}.created_at, '%m-%d') >= :{$prefix}_start OR DATE_FORMAT({$alias}.created_at, '%m-%d') < :{$prefix}_end)";
    }

    if ($semester === '2') {
        $params[":" . $prefix . "_start"] = '01-01';
        $params[":" . $prefix . "_end"] = '08-01';
        return " AND DATE_FORMAT({$alias}.created_at, '%m-%d') >= :{$prefix}_start AND DATE_FORMAT({$alias}.created_at, '%m-%d') < :{$prefix}_end";
    }

    return '';
}

function dean_reports_range_clause(string $alias, string $rangeStart, string $rangeEnd, array &$params, string $prefix): string
{
    $clause = '';
    if ($rangeStart !== '') {
        $params[":" . $prefix . "_start"] = $rangeStart;
        $clause .= " AND {$alias}.created_at >= :{$prefix}_start";
    }
    if ($rangeEnd !== '') {
        $params[":" . $prefix . "_end"] = $rangeEnd;
        $clause .= " AND {$alias}.created_at < :{$prefix}_end";
    }
    return $clause;
}

// ---------------------------------------------------------------------
// KPI counts — scoped by college (always), department and school year
// (when selected). These give an at-a-glance snapshot.
// ---------------------------------------------------------------------
function dean_reports_scoped_count(PDO $pdo, string $table, int $collegeId, int $programId, string $schoolYear, string $semester, string $rangeStart, string $rangeEnd, string $statusClause = ''): int
{
    $alias = $table === 'complaints' ? 'c' : 's';
    $sql = "SELECT COUNT(*) FROM {$table} {$alias}";
    $params = [':college_id' => $collegeId];

    if ($programId > 0) {
        $sql .= " INNER JOIN student_profiles sp ON sp.id = {$alias}.student_id";
    }

    $sql .= " WHERE {$alias}.college_id = :college_id";

    if ($programId > 0) {
        $sql .= " AND sp.program_id = :program_id";
        $params[':program_id'] = $programId;
    }

    if ($schoolYear !== '') {
        $sql .= " AND {$alias}.school_year = :school_year";
        $params[':school_year'] = $schoolYear;
    }

    $sql .= dean_reports_semester_clause($alias, $semester, $params, $alias . '_semester');

    $sql .= dean_reports_range_clause($alias, $rangeStart, $rangeEnd, $params, $alias . '_range');

    if ($statusClause !== '') {
        $sql .= " AND {$statusClause}";
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return (int)$stmt->fetchColumn();
}

// Phase 6: the Complaints and Resolved Complaints KPI counts were removed
// along with their cards. dean_reports_scoped_count() still accepts
// 'complaints' as a table, but nothing on this page asks it for one any more.
$totalSuggestions = dean_reports_scoped_count($pdo, 'suggestions', $collegeId, $programId, $schoolYear, $semester, $reportRangeStart, $reportRangeEnd);
$reviewedSuggestions = dean_reports_scoped_count($pdo, 'suggestions', $collegeId, $programId, $schoolYear, $semester, $reportRangeStart, $reportRangeEnd, "s.status = 'reviewed'");
$reviewedRate = $totalSuggestions > 0 ? (int)round(($reviewedSuggestions / $totalSuggestions) * 100) : 0;

// ---------------------------------------------------------------------
// Enrollees Directory — same college/department/school-year scope as the
// KPI cards above, plus free-text search and sorting.
// ---------------------------------------------------------------------
$directoryWhere = 'sp.college_id = :college_id';
$directoryParams = [':college_id' => $collegeId];

if ($programId > 0) {
    $directoryWhere .= ' AND sp.program_id = :program_id';
    $directoryParams[':program_id'] = $programId;
}

if ($q !== '') {
    $like = '%' . $q . '%';
    $directoryWhere .= ' AND (sp.student_number LIKE :q1 OR sp.first_name LIKE :q2 OR sp.last_name LIKE :q3 OR u.username LIKE :q4 OR prog.name LIKE :q5)';
    $directoryParams[':q1'] = $like;
    $directoryParams[':q2'] = $like;
    $directoryParams[':q3'] = $like;
    $directoryParams[':q4'] = $like;
    $directoryParams[':q5'] = $like;
}

$reportedSubquery = '(SELECT COUNT(*) FROM complaint_student_links csl INNER JOIN complaints rc ON rc.id = csl.complaint_id WHERE csl.student_id = sp.id';
$complaintsSubquery = '(SELECT COUNT(*) FROM complaints fc WHERE fc.student_id = sp.id';
// Scoped to this dean's own college as well as to the student: a student can
// now address a suggestion to a different college's Dean's Office, and that
// suggestion belongs on that dean's report, not on this one.
$suggestionsSubquery = '(SELECT COUNT(*) FROM suggestions fs WHERE fs.student_id = sp.id AND fs.college_id = :college_id_suggestions';
$directoryParams[':college_id_suggestions'] = $collegeId;
if ($schoolYear !== '') {
    $reportedSubquery .= ' AND rc.school_year = :sy_reported';
    $complaintsSubquery .= ' AND fc.school_year = :sy_filed';
    $suggestionsSubquery .= ' AND fs.school_year = :sy_suggestions';
    $directoryParams[':sy_reported'] = $schoolYear;
    $directoryParams[':sy_filed'] = $schoolYear;
    $directoryParams[':sy_suggestions'] = $schoolYear;
}
$reportedSubquery .= dean_reports_semester_clause('rc', $semester, $directoryParams, 'semester_reported');
$complaintsSubquery .= dean_reports_semester_clause('fc', $semester, $directoryParams, 'semester_filed');
$suggestionsSubquery .= dean_reports_semester_clause('fs', $semester, $directoryParams, 'semester_suggestions');
$reportedSubquery .= dean_reports_range_clause('rc', $reportRangeStart, $reportRangeEnd, $directoryParams, 'range_reported');
$complaintsSubquery .= dean_reports_range_clause('fc', $reportRangeStart, $reportRangeEnd, $directoryParams, 'range_filed');
$suggestionsSubquery .= dean_reports_range_clause('fs', $reportRangeStart, $reportRangeEnd, $directoryParams, 'range_suggestions');
// Phase 6: the two complaint card filters are gone, so the only remaining
// filters are the suggestion ones, and both of them zero out the complaint
// columns. The former "complaint card zeroes the suggestion column" branch
// no longer has any filter value that could reach it.
$suggestionsSubquery .= in_array($cardFilter, ['reviewed_suggestions'], true) ? " AND fs.status = 'reviewed'" : '';
if (in_array($cardFilter, ['suggestions', 'reviewed_suggestions'], true)) {
    $reportedSubquery .= ' AND 1 = 0';
    $complaintsSubquery .= ' AND 1 = 0';
}
$latestComplaintSubquery = preg_replace('/^\(SELECT COUNT\(\*\)/', '(SELECT MAX(fc.created_at)', $complaintsSubquery);
$latestSuggestionSubquery = preg_replace('/^\(SELECT COUNT\(\*\)/', '(SELECT MAX(fs.created_at)', $suggestionsSubquery);
$latestParameterPrefixes = [
    'sy_filed' => 'latest_sy_filed',
    'semester_filed_start' => 'latest_semester_filed_start',
    'semester_filed_end' => 'latest_semester_filed_end',
    'range_filed_start' => 'latest_range_filed_start',
    'range_filed_end' => 'latest_range_filed_end',
    // Placeholders must be unique across the whole statement (the connection
    // runs with emulated prepares off), so the MAX() copy of the suggestion
    // subquery gets its own name for the college scope too.
    'college_id_suggestions' => 'latest_college_id_suggestions',
    'sy_suggestions' => 'latest_sy_suggestions',
    'semester_suggestions_start' => 'latest_semester_suggestions_start',
    'semester_suggestions_end' => 'latest_semester_suggestions_end',
    'range_suggestions_start' => 'latest_range_suggestions_start',
    'range_suggestions_end' => 'latest_range_suggestions_end',
];
foreach ($latestParameterPrefixes as $sourcePrefix => $latestPrefix) {
    $sourceParameter = ':' . $sourcePrefix;
    $latestParameter = ':' . $latestPrefix;
    $latestComplaintSubquery = str_replace($sourceParameter, $latestParameter, $latestComplaintSubquery);
    $latestSuggestionSubquery = str_replace($sourceParameter, $latestParameter, $latestSuggestionSubquery);
    if (array_key_exists($sourceParameter, $directoryParams)) {
        $directoryParams[$latestParameter] = $directoryParams[$sourceParameter];
    }
}
$latestComplaintSubquery .= ')';
$latestSuggestionSubquery .= ')';
$latestActivitySql = "GREATEST(COALESCE({$latestComplaintSubquery}, '1000-01-01 00:00:00'), COALESCE({$latestSuggestionSubquery}, '1000-01-01 00:00:00'))";
$reportedSubquery .= ') AS times_reported';
$complaintsSubquery .= ') AS complaints_filed';
$suggestionsSubquery .= ') AS suggestions_filed';

$cardActivitySql = '';
if ($cardFilter !== '') {
    // Phase 6: with the complaint cards gone, every surviving card filter is
    // a suggestion filter, so this is always the suggestions table now.
    $activityTable = 'suggestions';
    $activityAlias = 'af_s';
    $cardActivitySql = " AND EXISTS (SELECT 1 FROM {$activityTable} {$activityAlias} WHERE {$activityAlias}.student_id = sp.id";
    if ($schoolYear !== '') {
        $cardActivitySql .= " AND {$activityAlias}.school_year = :sy_card_activity";
        $directoryParams[':sy_card_activity'] = $schoolYear;
    }
    $cardActivitySql .= dean_reports_semester_clause($activityAlias, $semester, $directoryParams, 'semester_card_activity');
    $cardActivitySql .= dean_reports_range_clause($activityAlias, $reportRangeStart, $reportRangeEnd, $directoryParams, 'range_card_activity');
    if ($cardFilter === 'reviewed_suggestions') {
        $cardActivitySql .= " AND {$activityAlias}.status = 'reviewed'";
    }
    $cardActivitySql .= ')';
}

// Sorting: newest matching complaint/suggestion activity first by default.
$sortSql = " ORDER BY {$latestActivitySql} DESC, sp.first_name, sp.last_name";
if ($sort === 'complaints_desc') {
    $sortSql = ' ORDER BY complaints_filed DESC, sp.first_name, sp.last_name';
} elseif ($sort === 'reports_desc') {
    $sortSql = ' ORDER BY times_reported DESC, sp.first_name, sp.last_name';
} elseif ($sort === 'name_desc') {
    $sortSql = ' ORDER BY sp.last_name DESC, sp.first_name DESC';
}

$baseSql = "SELECT
        sp.id as sp_id,
        sp.student_number,
        sp.first_name,
        sp.last_name,
        u.username as username,
        prog.name as program,
        sp.year_level,
        sp.status,
        {$reportedSubquery},
        {$complaintsSubquery},
        {$suggestionsSubquery}
    FROM student_profiles sp
    LEFT JOIN users u ON sp.user_id = u.id
    LEFT JOIN programs prog ON sp.program_id = prog.id
    WHERE {$directoryWhere}{$cardActivitySql}";

// The directory query carries a correlated subquery per student, so it only
// runs for the tab that actually renders it.
$students = [];
if (!$isReportTab) {
    $sql = $baseSql . $sortSql . ' LIMIT 50';
    $studentStmt = $pdo->prepare($sql);
    $studentStmt->execute($directoryParams);
    $students = $studentStmt->fetchAll(PDO::FETCH_ASSOC);
    $students = array_values(array_filter($students, static function (array $student): bool {
        return (int)($student['times_reported'] ?? 0) > 0 || (int)($student['complaints_filed'] ?? 0) > 0 || (int)($student['suggestions_filed'] ?? 0) > 0;
    }));
}

// If AJAX request, return only table rows HTML for live search
if ((string)($_GET['ajax'] ?? '') === '1') {
    if (empty($students)) {
        echo '<tr><td colspan="8" style="text-align:center;color:#aaa">No data found for selected filters</td></tr>';
        exit;
    }
    foreach ($students as $student) {
        $sid = htmlspecialchars($student['student_number'] ?? $student['username'] ?? 'N/A');
        $name = htmlspecialchars(trim(($student['first_name'] ?? '') . ' ' . ($student['last_name'] ?? '')));
        $program = htmlspecialchars($student['program'] ?? 'N/A');
        $year = htmlspecialchars($student['year_level'] ?? 'N/A');
        $detailParams = $filterPreserve;
        $detailParams['student_id'] = (int)$student['sp_id'];
        $detailUrl = 'dean_report_student_detail.php?' . http_build_query($detailParams);
        $reported = (int)($student['times_reported'] ?? 0);
        $complaints = (int)($student['complaints_filed'] ?? 0);
        $suggestions = (int)($student['suggestions_filed'] ?? 0);
        $status = htmlspecialchars(ucfirst($student['status'] ?? 'active'));
        $statusClass = 'status-' . strtolower($student['status'] ?? 'active');
        echo '<tr class="report-student-row" tabindex="0" role="link" data-href="' . htmlspecialchars($detailUrl, ENT_QUOTES, 'UTF-8') . '" title="Open student report details">';
        echo "<td><strong>{$sid}</strong></td>";
        echo "<td>{$name}</td>";
        echo "<td>{$program}</td>";
        echo "<td>{$year}</td>";
        // Phase 6: these two counts stay as directory statistics but no longer
        // link anywhere. dean_reported_complaints.php was retired with the rest
        // of the Dean's complaint surface, so a link would only bounce back.
        echo '<td><span class="complaint-count-badge" title="Times reported by others">' . $reported . '</span></td>';
        echo '<td><span class="complaint-count-badge" title="Complaints filed by this student">' . $complaints . '</span></td>';
        echo '<td><span class="complaint-count-badge" title="Student suggestions">' . $suggestions . '</span></td>';
        echo "<td><span class=\"{$statusClass}\">{$status}</span></td>";
        echo "</tr>";
    }
    exit;
}

// ---------------------------------------------------------------------
// Complaint / Suggestion report tabs. Must stay ahead of the first byte of
// HTML below, because the CSV export writes its own headers and exits.
// ---------------------------------------------------------------------
$reportData = null;
$reportSummary = '';
$reportExportUrl = '';

if ($isReportTab) {
    $reportData = dean_report_build($pdo, $reportTab, $collegeId, [
        'program_id' => $programId,
        'school_year' => $schoolYear,
        'semester' => $semester,
        'office' => $reportOffice,
        'status' => $reportStatus,
        'search' => $reportSearch,
        'range' => $reportRange,
        'range_start' => $reportRangeStart,
        'range_end' => $reportRangeEnd,
    ], $isCsvExport);

    if ($isCsvExport) {
        dean_report_export_csv($reportTab, $collegeName, $reportData['rows']);
    }

    $reportNoun = 'suggestion';
    $reportTopLabel = $reportData['categories'][0]['label'] ?? 'No category yet';
    $reportSecondLabel = $reportData['categories'][1]['label'] ?? 'No second category';
    $reportSummary = $reportData['total'] === 0
        ? 'No ' . $reportNoun . 's match the selected filters.'
        : $reportData['total'] . ' ' . ($reportData['total'] === 1 ? $reportNoun . ' was' : $reportNoun . 's were')
            . ' found for ' . $collegeName . '. Most were categorized as ' . $reportTopLabel . ', followed by ' . $reportSecondLabel . '.';

    // Groq only ever sees the counts already computed above, and a failed or
    // unconfigured call leaves the locally built sentence in place.
    $groqSummary = dean_report_groq_summary($reportTab, $collegeName, $reportData['total'], $reportData['status_counts'], $reportTopLabel, $reportSecondLabel);
    if ($groqSummary !== '') {
        $reportSummary = $groqSummary;
    }

    $reportExportUrl = 'dean_reports.php?' . http_build_query(array_filter([
        'tab' => $reportTab,
        'report_q' => $reportSearch,
        'department' => $programId > 0 ? (string)$programId : '',
        'school_year' => $schoolYear,
        'semester' => $semester,
        'office' => $reportOffice,
        'status' => $reportStatus,
        'range' => $reportRange,
        'date_from' => $dateFrom,
        'date_to' => $dateTo,
        'export' => 'csv',
    ], static fn($v) => $v !== ''));
}

// Tab links keep only the filters that mean the same thing on every tab —
// status and office are per-tab vocabularies, so they are dropped on switch.
$reportTabUrl = static function (string $tab) use ($schoolYear, $semester, $programId, $dateFrom, $dateTo): string {
    $params = array_filter([
        'tab' => $tab === 'overview' ? '' : $tab,
        'school_year' => $schoolYear,
        'semester' => $semester,
        'department' => $programId > 0 ? (string)$programId : '',
        'date_from' => $dateFrom,
        'date_to' => $dateTo,
    ], static fn($v) => $v !== '');

    return 'dean_reports.php' . ($params !== [] ? '?' . http_build_query($params) : '');
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>VOICE - <?php echo $reportTab === 'suggestions' ? 'Suggestion Reports' : 'Reports Management'; ?></title>
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
<?php if ($isReportTab): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>
<?php endif; ?>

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
/* Phase 6: three cards instead of four, so the track count follows the card
   count rather than leaving an empty fourth column. */
.metrics-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 14px; margin-bottom: 16px; }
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

<body class="<?php echo $isReportTab ? 'tab-report' : 'tab-overview'; ?>">

<!-- TOPBAR (fixed, full width) -->
<?php include 'dean_topbar.php'; ?>

<!-- SIDEBAR (fixed, below topbar) -->
<?php include 'dean_sidebar.php'; ?>

<!-- MAIN CONTENT -->
<div class="main">

    <div class="page-header">
        <h2><?php echo $reportTab === 'suggestions' ? 'Suggestion Reports' : 'Reports Management'; ?></h2>
    </div>
    <p class="page-subtitle"><?php echo e($collegeName); ?> (<?php echo e($collegeCode); ?>) <?php echo $isReportTab ? 'Report' : 'Performance Overview'; ?></p>
    <p class="print-only" style="font-size:12px;color:#6b7280;margin-bottom:16px;">
        Generated <?php echo e(date('F j, Y g:i A')); ?> by <?php echo e($deanDisplayName); ?>, Dean of <?php echo e($collegeName); ?>
    </p>

    <nav class="rpt-tabs no-print" aria-label="Report types">
        <a class="rpt-tab <?php echo $reportTab === 'overview' ? 'active' : ''; ?>" href="<?php echo e($reportTabUrl('overview')); ?>">Overview</a>
        <a class="rpt-tab <?php echo $reportTab === 'suggestions' ? 'active' : ''; ?>" href="<?php echo e($reportTabUrl('suggestions')); ?>">Suggestion Reports</a>
    </nav>

<?php if ($isReportTab): ?>
<?php include __DIR__ . '/dean_report_tab_view.php'; ?>
<?php else: ?>

    <!-- FILTER BAR -->
    <div class="filter-bar no-print">
        <form method="GET" class="filter-form" id="reportFilterForm">
            <?php if ($q !== ''): ?><input type="hidden" name="q" value="<?php echo e($q); ?>"><?php endif; ?>
            <?php if ($sort !== ''): ?><input type="hidden" name="sort" value="<?php echo e($sort); ?>"><?php endif; ?>
            <?php if ($cardFilter !== ''): ?><input type="hidden" name="card_filter" value="<?php echo e($cardFilter); ?>"><?php endif; ?>
            <div class="filter-field">
                <label for="schoolYearFilter">School Year</label>
                <input type="text" class="filter-select" id="schoolYearFilter" name="school_year"
                       inputmode="numeric" maxlength="9" autocomplete="off"
                       placeholder="All School Years (e.g. 2024)" value="<?php echo e($schoolYear); ?>"
                       oninput="formatSchoolYearInput(this, true, event)" onkeydown="schoolYearInputKeydown(event, this)">
            </div>

            <div class="filter-field">
                <label for="semesterFilter">Semester</label>
                <select class="filter-select" id="semesterFilter" name="semester" onchange="this.form.submit()">
                    <option value="">All Semesters</option>
                    <option value="1" <?php echo $semester === '1' ? 'selected' : ''; ?>>1st Semester</option>
                    <option value="2" <?php echo $semester === '2' ? 'selected' : ''; ?>>2nd Semester</option>
                </select>
            </div>

            <div class="filter-field">
                <label for="departmentFilter">Department</label>
                <select class="filter-select" id="departmentFilter" name="department" onchange="this.form.submit()">
                    <option value="">All Departments</option>
                    <?php foreach ($departments as $d): ?>
                        <option value="<?php echo (int)$d['id']; ?>" <?php echo $programId === (int)$d['id'] ? 'selected' : ''; ?>>
                            <?php echo e($d['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="filter-field">
                <label for="dateFromFilter">From Date</label>
                <input class="filter-select" type="date" id="dateFromFilter" name="date_from" value="<?php echo e($dateFrom); ?>" onchange="this.form.submit()">
            </div>

            <div class="filter-field">
                <label for="dateToFilter">To Date</label>
                <input class="filter-select" type="date" id="dateToFilter" name="date_to" value="<?php echo e($dateTo); ?>" onchange="this.form.submit()">
            </div>
        </form>

        <div class="filter-actions">
            <?php if ($schoolYear !== '' || $semester !== '' || $programId > 0 || $dateFrom !== '' || $dateTo !== ''): ?>
                <a class="btn-ghost" href="dean_reports.php">
                    <i class='bx bx-x'></i> Clear Filters
                </a>
            <?php endif; ?>
            <button type="button" class="btn-print" onclick="window.print()">
                <i class='bx bx-printer'></i> Print Report
            </button>
        </div>
    </div>

    <!-- KPI METRICS -->
    <div class="metrics-grid">
        <a class="metric-card <?php echo $cardFilter === 'suggestions' ? 'active' : ''; ?>" href="<?php echo e($cardFilterUrl($cardFilter === 'suggestions' ? '' : 'suggestions')); ?>" aria-pressed="<?php echo $cardFilter === 'suggestions' ? 'true' : 'false'; ?>">
            <div class="metric-icon icon-purple"><i class='bx bx-bulb'></i></div>
            <div class="metric-info">
                <h4>Suggestions</h4>
                <div class="value"><?php echo number_format($totalSuggestions); ?></div>
            </div>
        </a>
        <a class="metric-card <?php echo $cardFilter === 'reviewed_suggestions' ? 'active' : ''; ?>" href="<?php echo e($cardFilterUrl($cardFilter === 'reviewed_suggestions' ? '' : 'reviewed_suggestions')); ?>" aria-pressed="<?php echo $cardFilter === 'reviewed_suggestions' ? 'true' : 'false'; ?>">
            <div class="metric-icon icon-blue"><i class='bx bx-check-circle'></i></div>
            <div class="metric-info">
                <h4>Reviewed Suggestions</h4>
                <div class="value"><?php echo number_format($reviewedSuggestions); ?></div>
            </div>
        </a>
        <a class="metric-card <?php echo $cardFilter === 'reviewed_suggestions' ? 'active' : ''; ?>" href="<?php echo e($cardFilterUrl($cardFilter === 'reviewed_suggestions' ? '' : 'reviewed_suggestions')); ?>" aria-pressed="<?php echo $cardFilter === 'reviewed_suggestions' ? 'true' : 'false'; ?>">
            <div class="metric-icon icon-green"><i class='bx bx-check-circle'></i></div>
            <div class="metric-info">
                <h4>Review Rate</h4>
                <div class="value"><?php echo $totalSuggestions > 0 ? $reviewedRate . '%' : '—'; ?></div>
                <div class="sub"><?php echo $totalSuggestions > 0 ? number_format($reviewedSuggestions) . ' of ' . number_format($totalSuggestions) . ' reviewed' : 'No suggestions yet'; ?></div>
            </div>
        </a>
    </div>

    <!-- ENROLLEES DIRECTORY -->
    <div class="data-card directory-card">
        <div class="card-header">
            <div>
                <h3><?php echo e($collegeName); ?> Enrollees Directory</h3>
                <p>Filters: School Year: <?php echo $schoolYear !== '' ? e($schoolYear) : 'All'; ?> &middot;
                    Semester: <?php echo $semester !== '' ? e($semester === '1' ? '1st Semester' : '2nd Semester') : 'All'; ?> &middot;
                    Department: <?php echo $programId > 0 ? e($selectedDepartmentName) : 'All'; ?> &middot;
                    Dates: <?php echo e($dateFrom !== '' ? $dateFrom : 'Beginning'); ?> to <?php echo e($dateTo !== '' ? $dateTo : 'Today'); ?> &middot;
                    Card: <?php echo e($cardFilterLabels[$cardFilter]); ?></p>
            </div>
        </div>

        <form method="GET" class="directory-toolbar no-print">
            <?php if ($schoolYear !== ''): ?><input type="hidden" name="school_year" value="<?php echo e($schoolYear); ?>"><?php endif; ?>
            <?php if ($semester !== ''): ?><input type="hidden" name="semester" value="<?php echo e($semester); ?>"><?php endif; ?>
            <?php if ($programId > 0): ?><input type="hidden" name="department" value="<?php echo (int)$programId; ?>"><?php endif; ?>
            <?php if ($dateFrom !== ''): ?><input type="hidden" name="date_from" value="<?php echo e($dateFrom); ?>"><?php endif; ?>
            <?php if ($dateTo !== ''): ?><input type="hidden" name="date_to" value="<?php echo e($dateTo); ?>"><?php endif; ?>
            <?php if ($cardFilter !== ''): ?><input type="hidden" name="card_filter" value="<?php echo e($cardFilter); ?>"><?php endif; ?>
            <div class="search-box">
                <i class='bx bx-search'></i>
                <input type="text" name="q" placeholder="Search by ID, Name or Program..." value="<?php echo e($q); ?>">
            </div>
            <div>
                <select name="sort" class="filter-select" style="min-width:160px;">
                    <option value="complaints_desc" <?php echo $sort === 'complaints_desc' ? 'selected' : ''; ?>>Most Complaints</option>
                    <option value="reports_desc" <?php echo $sort === 'reports_desc' ? 'selected' : ''; ?>>Most Reported</option>
                </select>
            </div>
        </form>

        <div style="overflow-x:auto;">
            <table>
                <thead>
                    <tr>
                        <th>Student ID</th>
                        <th>Full Name</th>
                        <th>Program</th>
                        <th>Year Level</th>
                        <th>Reported</th>
                        <th>Complaints</th>
                        <th>Suggestions</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($students)): ?>
                    <tr>
                        <td colspan="8" style="text-align:center;color:#aaa">No data found for selected filters</td>
                    </tr>
                    <?php else: ?>
                        <?php foreach ($students as $student): ?>
                        <?php $detailParams = $filterPreserve; $detailParams['student_id'] = (int)$student['sp_id']; ?>
                        <tr class="report-student-row" tabindex="0" role="link" data-href="<?php echo e('dean_report_student_detail.php?' . http_build_query($detailParams)); ?>" title="Open student report details">
                            <td><strong><?php echo e($student['student_number'] ?? $student['username'] ?? 'N/A'); ?></strong></td>
                            <td><?php echo e(trim(($student['first_name'] ?? '') . ' ' . ($student['last_name'] ?? ''))); ?></td>
                            <td><?php echo e($student['program'] ?? 'N/A'); ?></td>
                            <td><?php echo e($student['year_level'] ?? 'N/A'); ?></td>
                            <?php /* Phase 6: directory statistics only — the links into
                                     dean_reported_complaints.php were removed with it. */ ?>
                            <td><span class="complaint-count-badge" title="Times reported by others"><?php echo (int)($student['times_reported'] ?? 0); ?></span></td>
                            <td><span class="complaint-count-badge" title="Complaints filed by this student"><?php echo (int)($student['complaints_filed'] ?? 0); ?></span></td>
                            <td><span class="complaint-count-badge" title="Student suggestions"><?php echo (int)($student['suggestions_filed'] ?? 0); ?></span></td>
                            <td><span class="status-<?php echo strtolower($student['status'] ?? 'active'); ?>"><?php echo ucfirst($student['status'] ?? 'active'); ?></span></td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

<?php endif; ?>

</div>

</body>
</html>

<?php if (!$isReportTab): ?>
<script>
document.addEventListener('DOMContentLoaded', function(){
    const qInput = document.querySelector('input[name="q"]');
    const sortSelect = document.querySelector('.directory-toolbar select[name="sort"]');
    const tbody = document.querySelector('table tbody');
    const schoolYear = <?php echo json_encode($schoolYear); ?>;
    const semester = <?php echo json_encode($semester); ?>;
    const department = <?php echo json_encode($programId > 0 ? (string)$programId : ''); ?>;
    const dateFrom = <?php echo json_encode($dateFrom); ?>;
    const dateTo = <?php echo json_encode($dateTo); ?>;
    const cardFilter = <?php echo json_encode($cardFilter); ?>;
    let timer = null;

    function doSearch() {
        const params = new URLSearchParams();
        if (qInput && qInput.value.trim() !== '') params.set('q', qInput.value.trim());
        if (sortSelect && sortSelect.value) params.set('sort', sortSelect.value);
        if (schoolYear) params.set('school_year', schoolYear);
        if (semester) params.set('semester', semester);
        if (department) params.set('department', department);
        if (dateFrom) params.set('date_from', dateFrom);
        if (dateTo) params.set('date_to', dateTo);
        if (cardFilter) params.set('card_filter', cardFilter);
        params.set('ajax', '1');
        fetch(window.location.pathname + '?' + params.toString(), {headers: {'X-Requested-With': 'XMLHttpRequest'}})
            .then(r => r.text())
            .then(html => {
                if (tbody) tbody.innerHTML = html;
                bindStudentRows();
            }).catch(err => console.error('Search error', err));
    }

    if (qInput) {
        qInput.addEventListener('input', function(){
            clearTimeout(timer);
            timer = setTimeout(doSearch, 300);
        });
    }
    if (sortSelect) {
        sortSelect.addEventListener('change', function(){ doSearch(); });
    }

    function bindStudentRows() {
        if (!tbody) return;
        tbody.querySelectorAll('.report-student-row').forEach(function(row) {
            if (row.dataset.bound === '1') return;
            row.dataset.bound = '1';
            const openDetails = function(event) {
                if (event.target.closest('a, button, input, select, textarea')) return;
                const href = row.dataset.href;
                if (href) window.location.href = href;
            };
            row.addEventListener('click', openDetails);
            row.addEventListener('keydown', function(event) {
                if ((event.key === 'Enter' || event.key === ' ') && !event.target.closest('a, button, input, select, textarea')) {
                    event.preventDefault();
                    openDetails(event);
                }
            });
        });
    }

    bindStudentRows();
});
</script>
<?php echo sy_smart_input_script(); ?>
<?php endif; ?>
