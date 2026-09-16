<?php
/**
 * Markup for the dean's "Complaint Reports" / "Suggestion Reports" tabs.
 *
 * Included by dean_reports.php inside <div class="main">, so every variable
 * it reads ($reportTab, $reportData, $reportSummary, ...) is already in
 * scope. dean_report_analytics.php has done all the querying by this point.
 */

$isComplaintReport = $reportTab === 'complaints';
$reportNounPlural = $isComplaintReport ? 'complaints' : 'suggestions';
$reportTotal = (int)$reportData['total'];
$reportCounts = $reportData['status_counts'];
$reportRows = $reportData['rows'];

$percentOf = static function (int $value) use ($reportTotal): int {
    return $reportTotal > 0 ? (int)round($value / $reportTotal * 100) : 0;
};

// Each tab's own end-state vocabulary: a complaint finishes at "Resolved",
// a suggestion at "Implemented". $reportCounts is already bucketed, so
// 'under_review' here covers every raw value that displays as Under Review.
if ($isComplaintReport) {
    $primaryValue = $reportCounts['resolved'];
    $primaryLabel = 'Resolved';
    $primaryIcon = 'bx-check-circle';
    $thirdValue = $reportCounts['new'];
    $thirdLabel = 'New';
    $thirdIcon = 'bx-hourglass';
} else {
    $primaryValue = $reportCounts['implemented'];
    $primaryLabel = 'Implemented';
    $primaryIcon = 'bx-check-circle';
    $thirdValue = $reportCounts['accepted'];
    $thirdLabel = 'Accepted';
    $thirdIcon = 'bx-like';
}
$underReviewValue = $reportCounts['under_review'];

$hasActiveFilter = $schoolYear !== '' || $semester !== '' || $programId > 0
    || $dateFrom !== '' || $dateTo !== '' || $reportSearch !== ''
    || $reportOffice !== '' || $reportStatus !== '' || $reportRange !== 'month';

/**
 * A canvas is opaque to screen readers, so each chart carries a text
 * alternative built from the same rows it plots. The records table below is
 * the full alternative; this is the at-a-glance summary.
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
?>

    <!-- ASK REPORTS (AI) -->
    <form class="rpt-ask no-print" method="GET" action="dean_reports.php">
        <input type="hidden" name="tab" value="<?php echo e($reportTab); ?>">
        <input type="hidden" name="ai_search" value="1">
        <label class="rpt-ask-label" for="rptAsk">Ask Reports &mdash; Powered by Groq</label>
        <div class="rpt-ask-row">
            <input id="rptAsk" name="report_q" value="<?php echo e($reportSearch); ?>"
                   placeholder="Ask about <?php echo $isComplaintReport ? 'complaints (keyword, category, department, school year, semester, status, dates...)' : 'suggestions (keyword, category, department, office, school year, semester, status, dates...)'; ?>">
            <button class="rpt-ask-btn" type="submit"><i class='bx bx-search-alt'></i> Generate Report</button>
        </div>
        <p class="rpt-ask-hint">Results always stay within <?php echo e($collegeName); ?>. Plain keywords work too.</p>
    </form>

    <!-- FILTER BAR -->
    <div class="filter-bar no-print">
        <form method="GET" action="dean_reports.php" class="filter-form" id="rptFilterForm" style="flex-wrap:wrap;">
            <input type="hidden" name="tab" value="<?php echo e($reportTab); ?>">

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

            <?php if (!$isComplaintReport): ?>
            <div class="filter-field">
                <label for="rptOffice">Office</label>
                <select class="filter-select" id="rptOffice" name="office">
                    <option value="">All Offices</option>
                    <?php foreach ($reportOffices as $officeOption): ?>
                        <option value="<?php echo e($officeOption); ?>" <?php echo $reportOffice === $officeOption ? 'selected' : ''; ?>><?php echo e($officeOption); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>

            <div class="filter-field">
                <label for="rptStatus">Status</label>
                <select class="filter-select" id="rptStatus" name="status">
                    <option value="">All Statuses</option>
                    <?php foreach ($reportStatusOptions as $statusOption): ?>
                        <option value="<?php echo e($statusOption); ?>" <?php echo $reportStatus === $statusOption ? 'selected' : ''; ?>><?php echo e(dean_report_status_label($reportTab, $statusOption)); ?></option>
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
                    <a class="btn-ghost" href="dean_reports.php?tab=<?php echo e($reportTab); ?>"><i class='bx bx-x'></i> Clear</a>
                <?php endif; ?>
                <a class="btn-ghost" href="<?php echo e($reportExportUrl); ?>"><i class='bx bx-download'></i> Export CSV</a>
                <button type="button" class="btn-ghost" onclick="window.print()"><i class='bx bx-printer'></i> Print</button>
                <button type="submit" class="btn-print"><i class='bx bx-filter-alt'></i> Apply Filters</button>
            </div>
        </form>
    </div>

    <!-- KPI METRICS -->
    <div class="metrics-grid">
        <div class="metric-card" style="cursor:default;">
            <div class="metric-icon icon-purple"><i class='bx <?php echo $isComplaintReport ? 'bx-message-square-detail' : 'bx-bulb'; ?>'></i></div>
            <div class="metric-info">
                <h4>Total <?php echo $isComplaintReport ? 'Complaints' : 'Suggestions'; ?></h4>
                <div class="value"><?php echo number_format($reportTotal); ?></div>
                <div class="sub">100% of results</div>
            </div>
        </div>
        <div class="metric-card" style="cursor:default;">
            <div class="metric-icon icon-green"><i class='bx <?php echo $primaryIcon; ?>'></i></div>
            <div class="metric-info">
                <h4><?php echo e($primaryLabel); ?></h4>
                <div class="value"><?php echo number_format($primaryValue); ?></div>
                <div class="sub"><?php echo $percentOf($primaryValue); ?>% of results</div>
            </div>
        </div>
        <div class="metric-card" style="cursor:default;">
            <div class="metric-icon icon-blue"><i class='bx bx-time-five'></i></div>
            <div class="metric-info">
                <h4>Under Review</h4>
                <div class="value"><?php echo number_format($underReviewValue); ?></div>
                <div class="sub"><?php echo $percentOf($underReviewValue); ?>% of results</div>
            </div>
        </div>
        <div class="metric-card" style="cursor:default;">
            <div class="metric-icon icon-amber"><i class='bx <?php echo $thirdIcon; ?>'></i></div>
            <div class="metric-info">
                <h4><?php echo e($thirdLabel); ?></h4>
                <div class="value"><?php echo number_format($thirdValue); ?></div>
                <div class="sub"><?php echo $percentOf($thirdValue); ?>% of results</div>
            </div>
        </div>
    </div>

    <!-- CATEGORY CHART + AI SUMMARY -->
    <div class="rpt-grid">
        <div class="data-card" style="margin-bottom:0;">
            <div class="rpt-card-title"><?php echo $isComplaintReport ? 'Top Complaint Categories' : 'Suggestions by Category'; ?></div>
            <?php if ($reportData['categories']): ?>
                <div class="rpt-chart-wrap"><canvas id="rptCategoryChart" role="img" aria-describedby="rptRecordsTable"
                    aria-label="<?php echo e($chartSummary(
                        'Bar chart of ' . $reportNounPlural . ' by category.',
                        $reportData['categories']
                    )); ?>"></canvas></div>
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
            <div class="rpt-card-title"><?php echo $isComplaintReport ? 'Complaints' : 'Suggestions'; ?> Over Time</div>
            <?php if ($reportData['trend']): ?>
                <div class="rpt-chart-wrap"><canvas id="rptTrendChart" role="img" aria-describedby="rptRecordsTable"
                    aria-label="<?php echo e($chartSummary(
                        'Line chart of ' . $reportNounPlural . ' over time, grouped by ' . $rangeWord . '.',
                        $reportData['trend'],
                        'period'
                    )); ?>"></canvas></div>
            <?php else: ?>
                <div class="rpt-empty">No activity in the selected period.</div>
            <?php endif; ?>
        </div>
        <div class="data-card" style="margin-bottom:0;">
            <div class="rpt-card-title">Top Departments</div>
            <?php if ($reportData['departments']): ?>
                <div class="rpt-chart-wrap"><canvas id="rptDepartmentChart" role="img" aria-describedby="rptRecordsTable"
                    aria-label="<?php echo e($chartSummary(
                        'Bar chart of ' . $reportNounPlural . ' by department.',
                        $reportData['departments']
                    )); ?>"></canvas></div>
            <?php else: ?>
                <div class="rpt-empty">No department data for the selected filters.</div>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!$isComplaintReport): ?>
    <!-- OFFICE BREAKDOWN -->
    <div class="data-card">
        <div class="rpt-card-title">Top Offices Receiving Suggestions</div>
        <?php if ($reportData['offices']): ?>
            <?php $maxOffice = max(1, (int)($reportData['offices'][0]['total'] ?? 1)); ?>
            <?php foreach ($reportData['offices'] as $officeRow): ?>
                <div class="rpt-office">
                    <span><?php echo e($officeRow['label']); ?></span>
                    <div class="rpt-bar"><span style="width:<?php echo (int)round((int)$officeRow['total'] / $maxOffice * 100); ?>%"></span></div>
                    <strong><?php echo (int)$officeRow['total']; ?></strong>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="rpt-empty">No office data for the selected filters.</div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- RESULTS TABLE -->
    <div class="data-card">
        <div class="card-header">
            <div>
                <h3><?php echo $isComplaintReport ? 'Complaint Records' : 'Suggestion Records'; ?></h3>
                <p>School Year: <?php echo $schoolYear !== '' ? e($schoolYear) : 'All'; ?> &middot;
                    Semester: <?php echo $semester !== '' ? e($semester === '1' ? '1st Semester' : '2nd Semester') : 'All'; ?> &middot;
                    Department: <?php echo $programId > 0 ? e($selectedDepartmentName) : 'All'; ?> &middot;
                    <?php if (!$isComplaintReport): ?>Office: <?php echo $reportOffice !== '' ? e($reportOffice) : 'All'; ?> &middot; <?php endif; ?>
                    Status: <?php echo $reportStatus !== '' ? e(dean_report_status_label($reportTab, $reportStatus)) : 'All'; ?> &middot;
                    Dates: <?php echo e($dateFrom !== '' ? $dateFrom : 'Beginning'); ?> to <?php echo e($dateTo !== '' ? $dateTo : 'Today'); ?></p>
            </div>
        </div>

        <div class="rpt-table-wrap">
            <table class="rpt-table" id="rptRecordsTable">
                <caption class="sr-only">
                    Full <?php echo $reportNounPlural; ?> records for <?php echo e($collegeName); ?> matching the selected filters &mdash; the text alternative for the charts above.
                </caption>
                <thead>
                    <tr>
                        <th scope="col">Ticket No</th>
                        <th scope="col">Date Submitted</th>
                        <th scope="col"><?php echo $isComplaintReport ? 'Complaint' : 'Suggestion'; ?></th>
                        <th scope="col">Category</th>
                        <th scope="col">Department</th>
                        <?php if (!$isComplaintReport): ?><th scope="col">Office</th><?php endif; ?>
                        <th scope="col">School Year</th>
                        <th scope="col">Semester</th>
                        <th scope="col">Status</th>
                        <th scope="col" class="no-print">Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$reportRows): ?>
                    <tr><td class="rpt-empty" colspan="<?php echo $isComplaintReport ? 9 : 10; ?>">No <?php echo $reportNounPlural; ?> match the selected filters.</td></tr>
                <?php else: foreach ($reportRows as $row): ?>
                    <tr>
                        <td><strong><?php echo e($row['ticket_no'] ?: '—'); ?></strong></td>
                        <td><?php echo e(date('M j, Y', strtotime((string)$row['created_at']))); ?></td>
                        <td class="rpt-subject">
                            <?php echo e($isComplaintReport ? ($row['act_complained_of'] ?: 'Complaint') : $row['subject']); ?>
                            <small><?php echo e($isComplaintReport ? $row['narrative_report'] : $row['description']); ?></small>
                        </td>
                        <td><?php echo e($row['category_name']); ?></td>
                        <td><?php echo e($row['department_name']); ?></td>
                        <?php if (!$isComplaintReport): ?><td><?php echo e($row['office'] ?: 'Unassigned'); ?></td><?php endif; ?>
                        <td><?php echo e($row['school_year'] ?: 'N/A'); ?></td>
                        <td><?php echo e(dean_report_semester_label($row['semester'])); ?></td>
                        <td><?php $statusBucket = dean_report_status_bucket($reportTab, (string)$row["status"]); ?><span class="rpt-status <?php echo e($statusBucket); ?>"><?php echo e(dean_report_status_label($reportTab, (string)$row["status"])); ?></span></td>
                        <td class="no-print">
                            <a class="rpt-view" href="<?php echo $isComplaintReport ? 'dean_ticket_detail.php' : 'dean_suggestion_detail.php'; ?>?id=<?php echo (int)$row['id']; ?>">View</a>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($reportTotal > count($reportRows)): ?>
            <p class="rpt-capped">Showing the <?php echo count($reportRows); ?> most recent of <?php echo number_format($reportTotal); ?> matching <?php echo $reportNounPlural; ?>. Export to CSV for the full list.</p>
        <?php endif; ?>
    </div>

<script>
(function () {
    if (!window.Chart) { return; }

    const horizontal = {
        indexAxis: 'y',
        responsive: true,
        maintainAspectRatio: false,
        plugins: { legend: { display: false } },
        scales: { x: { beginAtZero: true, ticks: { precision: 0 } }, y: { grid: { display: false } } }
    };
    const lineOptions = {
        responsive: true,
        maintainAspectRatio: false,
        plugins: { legend: { display: false } },
        scales: { y: { beginAtZero: true, ticks: { precision: 0 } }, x: { grid: { display: false } } }
    };

    const categoryChart = document.getElementById('rptCategoryChart');
    if (categoryChart) {
        new Chart(categoryChart, {
            type: 'bar',
            data: {
                labels: <?php echo json_encode(array_column($reportData['categories'], 'label'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
                datasets: [{ data: <?php echo json_encode(array_map('intval', array_column($reportData['categories'], 'total'))); ?>, backgroundColor: '#4338CA', borderRadius: 5, barThickness: 18 }]
            },
            options: horizontal
        });
    }

    const departmentChart = document.getElementById('rptDepartmentChart');
    if (departmentChart) {
        new Chart(departmentChart, {
            type: 'bar',
            data: {
                labels: <?php echo json_encode(array_column($reportData['departments'], 'label'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
                datasets: [{ data: <?php echo json_encode(array_map('intval', array_column($reportData['departments'], 'total'))); ?>, backgroundColor: '#B45309', borderRadius: 5, barThickness: 18 }]
            },
            options: horizontal
        });
    }

    const trendChart = document.getElementById('rptTrendChart');
    if (trendChart) {
        new Chart(trendChart, {
            type: 'line',
            data: {
                labels: <?php echo json_encode(array_column($reportData['trend'], 'period'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
                datasets: [{ data: <?php echo json_encode(array_map('intval', array_column($reportData['trend'], 'total'))); ?>, borderColor: '#4338CA', backgroundColor: 'rgba(67, 56, 202,.12)', fill: true, tension: .35, pointRadius: 3 }]
            },
            options: lineOptions
        });
    }
})();
</script>
