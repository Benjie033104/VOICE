<?php
/**
 * Complaint & Suggestion report analytics for the dean's Reports page.
 *
 * Included by dean_reports.php when the "Complaint Reports" or "Suggestion
 * Reports" tab is active. It mirrors the SAS report page (admin/report.php)
 * but is permanently scoped to one college: dean_reports.php resolves the
 * dean's own college_id from dean_profiles before this file is reached, and
 * every query below pins to it, so no filter value in the URL can widen the
 * scope to another college.
 *
 * Record visibility matches what the dean already sees elsewhere:
 *   - complaints  : approval_status = 'approved'   (as in dean_complaints.php)
 *   - suggestions : rejected/declined never shown  (as in dean_suggestions.php)
 *
 * Relies on dean_reports_semester_clause() and dean_reports_range_clause()
 * being defined by dean_reports.php, so the semester and date windows behave
 * exactly the same on every tab.
 */

/**
 * The status vocabulary a report groups by, keyed by bucket.
 *
 * Raw status columns carry values that the rest of the app never shows as
 * themselves: normalize_ticket_status() folds a complaint's 'pending' into
 * 'under_review', and suggestion_status_meta() renders the legacy
 * 'approved' as "Under Review". Reporting on the raw values would split one
 * real-world state across two rows and label most of them wrongly, so every
 * count, filter and badge below works in these buckets instead.
 */
function dean_report_status_buckets(string $tab): array
{
    if ($tab === 'complaints') {
        return [
            'new' => ['label' => 'New', 'values' => ['new']],
            'under_review' => ['label' => 'Under Review', 'values' => ['under_review', 'pending']],
            'resolved' => ['label' => 'Resolved', 'values' => ['resolved']],
            'dismissed' => ['label' => 'Dismissed', 'values' => ['dismissed']],
            'closed' => ['label' => 'Closed', 'values' => ['closed']],
        ];
    }

    return [
        'under_review' => ['label' => 'Under Review', 'values' => ['new', 'under_review', 'approved']],
        'needs_info' => ['label' => 'Needs More Info', 'values' => ['needs_info']],
        'accepted' => ['label' => 'Accepted', 'values' => ['accepted']],
        'planned' => ['label' => 'Planned', 'values' => ['planned']],
        'in_progress' => ['label' => 'In Progress', 'values' => ['in_progress']],
        'implemented' => ['label' => 'Implemented', 'values' => ['implemented']],
        'not_feasible' => ['label' => 'Not Feasible', 'values' => ['not_feasible']],
        'reviewed' => ['label' => 'Reviewed (Legacy)', 'values' => ['reviewed']],
    ];
}

/** Which bucket a raw database status falls into ('' when unrecognised). */
function dean_report_status_bucket(string $tab, string $status): string
{
    foreach (dean_report_status_buckets($tab) as $key => $bucket) {
        if (in_array($status, $bucket['values'], true)) {
            return $key;
        }
    }

    return '';
}

function dean_report_status_label(string $tab, string $status): string
{
    $bucketKey = dean_report_status_bucket($tab, $status);
    if ($bucketKey !== '') {
        return dean_report_status_buckets($tab)[$bucketKey]['label'];
    }

    return ucwords(str_replace('_', ' ', $status !== '' ? $status : 'new'));
}

function dean_report_semester_label(?string $semester): string
{
    return $semester === '1' ? '1st Semester' : ($semester === '2' ? '2nd Semester' : 'N/A');
}

/**
 * One Groq chat round-trip. Returns '' whenever Groq is unconfigured or the
 * call fails, so every caller can fall back to a locally built sentence.
 */
function dean_report_groq_chat(string $prompt, array $extra = []): string
{
    $config = function_exists('groq_load_config') ? groq_load_config() : null;
    if ($config === null) {
        return '';
    }

    $payload = array_merge([
        'model' => $config['model'],
        'messages' => [['role' => 'user', 'content' => $prompt]],
        'temperature' => 0.1,
    ], $extra);

    $ch = curl_init('https://api.groq.com/openai/v1/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $config['api_key']],
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $config['timeout_seconds'],
        CURLOPT_CONNECTTIMEOUT => min(5, $config['timeout_seconds']),
    ]);
    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $httpCode !== 200) {
        return '';
    }

    $decoded = json_decode((string)$response, true);
    return trim((string)($decoded['choices'][0]['message']['content'] ?? ''));
}

/**
 * Turns a plain-English question into filter values. Only ids and strings the
 * caller supplied in the options can come back, and the caller re-validates
 * every one of them before use.
 */
function dean_report_groq_filters(string $query, string $tab, array $departments, array $schoolYears, array $offices, array $statuses): array
{
    if (trim($query) === '') {
        return [];
    }

    $options = [
        'departments' => array_map(static fn(array $row): array => ['id' => (int)$row['id'], 'name' => (string)$row['name']], $departments),
        'school_years' => array_values(array_map('strval', $schoolYears)),
        'offices' => array_values(array_map('strval', $offices)),
        'statuses' => array_values($statuses),
    ];

    $prompt = 'Interpret this college dean report request into filters for ' . $tab
        . ". The dean only ever sees their own college, so there is no college option. Use only ids and values from the supplied options. Return JSON only with keys department_id, school_year, semester, office, status, date_from, date_to, keyword. Use 0 or empty strings when unknown. semester must be 1 or 2. Dates must be YYYY-MM-DD. Do not invent options or records.\nOptions:\n"
        . json_encode($options) . "\nRequest:\n" . $query;

    $content = dean_report_groq_chat($prompt, ['response_format' => ['type' => 'json_object']]);
    $filters = $content !== '' ? json_decode($content, true) : null;

    return is_array($filters) ? $filters : [];
}

/**
 * A one-paragraph summary built only from counts already computed from the
 * database, so the model has no room to invent figures.
 */
function dean_report_groq_summary(string $tab, string $collegeName, int $total, array $counts, string $topLabel, string $secondLabel): string
{
    if ($total === 0) {
        return '';
    }

    $prompt = 'Write one concise factual report summary about ' . $tab . ' for ' . $collegeName
        . '. Use only these verified database facts: total=' . $total
        . ', status_counts=' . json_encode($counts)
        . ', top=' . $topLabel
        . ', second=' . $secondLabel
        . '. Do not add any number or fact not supplied. Return plain text only.';

    return dean_report_groq_chat($prompt, ['max_tokens' => 120]);
}

/**
 * Builds every figure the Complaint/Suggestion report tabs render.
 *
 * $filters keys: program_id, school_year, semester, office, status, search,
 * range (week|month|year), range_start, range_end.
 *
 * $unlimited lifts the 100-row display cap so a CSV export gets the full set.
 */
function dean_report_build(PDO $pdo, string $tab, int $collegeId, array $filters, bool $unlimited = false): array
{
    // Phase 6: the Dean does not handle complaints. dean_reports.php already
    // refuses ?tab=complaints, and this is the second lock: whatever is asked
    // for here, only a suggestion report is ever built. It means no caller —
    // present or future, and no tampered request that slips past the page's
    // allow-list — can make this function read the complaints table.
    $tab = 'suggestions';

    $isComplaints = $tab === 'complaints';
    $alias = $isComplaints ? 'c' : 's';

    $joins = $isComplaints
        ? ' FROM complaints c
            LEFT JOIN complaint_categories cc ON cc.id = c.category_id
            LEFT JOIN student_profiles sp ON sp.id = c.student_id
            LEFT JOIN programs p ON p.id = sp.program_id'
        : ' FROM suggestions s
            LEFT JOIN suggestion_categories sc ON sc.id = s.category_id
            LEFT JOIN student_profiles sp ON sp.id = s.student_id
            LEFT JOIN programs p ON p.id = sp.program_id';

    // College scope first, then the visibility rule for this record type.
    // Neither is ever driven by user input.
    $where = $isComplaints
        ? "c.college_id = :college_id AND c.approval_status = 'approved'"
        : "s.college_id = :college_id AND s.status NOT IN ('rejected', 'declined')";
    $params = [':college_id' => $collegeId];

    $programId = (int)($filters['program_id'] ?? 0);
    if ($programId > 0) {
        $where .= ' AND sp.program_id = :program_id';
        $params[':program_id'] = $programId;
    }

    $schoolYear = (string)($filters['school_year'] ?? '');
    if ($schoolYear !== '') {
        $where .= " AND {$alias}.school_year = :school_year";
        $params[':school_year'] = $schoolYear;
    }

    $where .= dean_reports_semester_clause($alias, (string)($filters['semester'] ?? ''), $params, 'rpt_semester');
    $where .= dean_reports_range_clause($alias, (string)($filters['range_start'] ?? ''), (string)($filters['range_end'] ?? ''), $params, 'rpt_range');

    $office = (string)($filters['office'] ?? '');
    if (!$isComplaints && $office !== '') {
        $where .= ' AND s.office = :office';
        $params[':office'] = $office;
    }

    // A status filter selects a bucket, so picking "Under Review" also
    // catches the raw values that merely display as it.
    $statusBuckets = dean_report_status_buckets($tab);
    $status = (string)($filters['status'] ?? '');
    if ($status !== '' && isset($statusBuckets[$status])) {
        $statusPlaceholders = [];
        foreach ($statusBuckets[$status]['values'] as $index => $value) {
            $placeholder = ':status_' . $index;
            $statusPlaceholders[] = $placeholder;
            $params[$placeholder] = $value;
        }
        $where .= " AND {$alias}.status IN (" . implode(', ', $statusPlaceholders) . ')';
    }

    // ATTR_EMULATE_PREPARES is off on this connection, so every placeholder
    // must be unique even when it carries the same value.
    $search = (string)($filters['search'] ?? '');
    if ($search !== '') {
        $searchColumns = $isComplaints
            ? ['c.ticket_no', 'c.narrative_report', 'c.act_complained_of', 'cc.name', 'p.name']
            : ['s.ticket_no', 's.subject', 's.description', 's.office', 'sc.name', 'p.name'];
        $searchParts = [];
        foreach ($searchColumns as $index => $column) {
            $placeholder = ':search_' . $index;
            $searchParts[] = $column . ' LIKE ' . $placeholder;
            $params[$placeholder] = '%' . $search . '%';
        }
        $where .= ' AND (' . implode(' OR ', $searchParts) . ')';
    }

    $run = static function (string $select, string $tail = '') use ($pdo, $joins, $where, $params): array {
        $stmt = $pdo->prepare($select . $joins . ' WHERE ' . $where . ' ' . $tail);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    };

    $total = (int)($run('SELECT COUNT(*) AS total')[0]['total'] ?? 0);

    // Counts are accumulated per bucket, so two raw values that mean the same
    // thing land on one line instead of two.
    $statusCounts = array_fill_keys(array_keys($statusBuckets), 0);
    foreach ($run("SELECT {$alias}.status AS status, COUNT(*) AS total", "GROUP BY {$alias}.status") as $row) {
        $bucketKey = dean_report_status_bucket($tab, (string)$row['status']);
        if ($bucketKey !== '') {
            $statusCounts[$bucketKey] += (int)$row['total'];
        }
    }

    $rowSelect = $isComplaints
        ? "SELECT c.id, c.ticket_no, c.created_at, c.narrative_report, c.act_complained_of, c.school_year, c.semester, c.status,
                  COALESCE(cc.name, 'Uncategorized') AS category_name,
                  COALESCE(p.name, 'Not assigned') AS department_name,
                  TRIM(CONCAT(COALESCE(sp.first_name, ''), ' ', COALESCE(sp.last_name, ''))) AS student_name"
        : "SELECT s.id, s.ticket_no, s.created_at, s.subject, s.description, s.office, s.school_year, s.semester, s.status,
                  COALESCE(sc.name, 'Uncategorized') AS category_name,
                  COALESCE(p.name, 'Not assigned') AS department_name,
                  TRIM(CONCAT(COALESCE(sp.first_name, ''), ' ', COALESCE(sp.last_name, ''))) AS student_name";
    $rows = $run($rowSelect, "ORDER BY {$alias}.created_at DESC, {$alias}.id DESC" . ($unlimited ? '' : ' LIMIT 100'));

    $categoryColumn = $isComplaints ? 'cc.name' : 'sc.name';
    $categories = $run("SELECT COALESCE({$categoryColumn}, 'Uncategorized') AS label, COUNT(*) AS total", 'GROUP BY label ORDER BY total DESC LIMIT 8');

    // A dean owns a single college, so the SAS "colleges vs departments"
    // breakdown collapses to departments only.
    $departmentCounts = $run("SELECT COALESCE(p.name, 'Unassigned') AS label, COUNT(*) AS total", 'GROUP BY p.id, p.name ORDER BY total DESC LIMIT 8');

    $offices = $isComplaints
        ? []
        : $run("SELECT COALESCE(NULLIF(TRIM(s.office), ''), 'Unassigned') AS label, COUNT(*) AS total", 'GROUP BY label ORDER BY total DESC LIMIT 6');

    $range = (string)($filters['range'] ?? 'month');
    $trendExpression = $range === 'week'
        ? "DATE_FORMAT({$alias}.created_at, '%x-W%v')"
        : ($range === 'year' ? "DATE_FORMAT({$alias}.created_at, '%Y')" : "DATE_FORMAT({$alias}.created_at, '%Y-%m')");
    $trend = array_reverse($run("SELECT {$trendExpression} AS period, COUNT(*) AS total", 'GROUP BY period ORDER BY period DESC LIMIT 24'));

    return [
        'total' => $total,
        'status_counts' => $statusCounts,
        'rows' => $rows,
        'categories' => $categories,
        'departments' => $departmentCounts,
        'offices' => $offices,
        'trend' => $trend,
    ];
}

/**
 * Streams the current result set as CSV. Must be called before any output.
 */
function dean_report_export_csv(string $tab, string $collegeName, array $rows): void
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=' . $tab . '-report-' . date('Y-m-d') . '.csv');

    $output = fopen('php://output', 'w');

    if ($tab === 'complaints') {
        fputcsv($output, ['Ticket No', 'Date Submitted', 'Complaint', 'Category', 'College', 'Department', 'School Year', 'Semester', 'Status']);
        foreach ($rows as $row) {
            fputcsv($output, [
                (string)($row['ticket_no'] ?? ''),
                (string)$row['created_at'],
                ($row['act_complained_of'] ?: 'Complaint'),
                (string)$row['category_name'],
                $collegeName,
                (string)$row['department_name'],
                (string)$row['school_year'],
                dean_report_semester_label($row['semester']),
                dean_report_status_label($tab, (string)$row["status"]),
            ]);
        }
    } else {
        fputcsv($output, ['Ticket No', 'Date Submitted', 'Suggestion', 'Category', 'College', 'Department', 'Office', 'School Year', 'Semester', 'Status']);
        foreach ($rows as $row) {
            fputcsv($output, [
                (string)($row['ticket_no'] ?? ''),
                (string)$row['created_at'],
                (string)$row['subject'],
                (string)$row['category_name'],
                $collegeName,
                (string)$row['department_name'],
                (string)$row['office'],
                (string)$row['school_year'],
                dean_report_semester_label($row['semester']),
                dean_report_status_label($tab, (string)$row["status"]),
            ]);
        }
    }

    fclose($output);
    exit;
}
