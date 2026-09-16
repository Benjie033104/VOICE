<?php

declare(strict_types=1);

/**
 * Which office owns a complaint.
 *
 * One definition, used by every surface that has to draw the SAS/HR boundary:
 * the admin Complaints tabs, the admin write gate, and the SAS Complaints
 * badge. They previously each decided this for themselves, which is how the
 * badge ended up counting HR's complaints as SAS work.
 *
 * Ownership is decided at submission time and persisted in complaints.submit_to:
 *
 *   'hr'         -> complaint is about a faculty member, HR handles it
 *   'sas_office' -> every other student complaint, SAS/Admin handles it
 *
 * submit_to is NULL only on rows written before the column existed, so
 * reported_type stands in for those — it is what the submission router itself
 * branches on. The Dean is not a complaint handler and never appears here.
 *
 * Viewing is a separate question: SAS can still open HR-owned complaints in
 * the "View Only" tab. Ownership governs what SAS may act on and what counts
 * as SAS workload, not what SAS may look at.
 */

/**
 * SQL predicate matching HR-owned complaints.
 *
 * $alias is the table alias used by the calling query ('c' in the admin
 * complaint queries, '' when the query selects FROM complaints with no alias).
 * Returns a bare boolean expression with no bound parameters, so it can be
 * dropped into a WHERE clause and negated with NOT.
 */
function complaint_hr_owned_sql(string $alias = 'c'): string
{
    $p = $alias === '' ? '' : $alias . '.';

    return "({$p}submit_to = 'hr' OR ({$p}submit_to IS NULL AND {$p}reported_type = 'faculty'))";
}

/** SQL predicate matching SAS/Admin-owned complaints — the exact complement. */
function complaint_sas_owned_sql(string $alias = 'c'): string
{
    return 'NOT ' . complaint_hr_owned_sql($alias);
}

/**
 * Row-level equivalent of the predicates above, for a complaint already
 * fetched. Expects at least 'submit_to' and 'reported_type'.
 */
function complaint_is_hr_owned(array $row): bool
{
    $submitTo = strtolower(trim((string)($row['submit_to'] ?? '')));

    return $submitTo === 'hr'
        || ($submitTo === '' && (string)($row['reported_type'] ?? '') === 'faculty');
}
