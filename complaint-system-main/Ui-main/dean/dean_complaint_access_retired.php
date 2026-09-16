<?php
/**
 * Phase 6 — Dean complaint handling retired.
 *
 * Complaints no longer belong to the Dean. Under the workflow settled in
 * Phase 4 every complaint is routed at submission time to one of two offices:
 *
 *   - complaints about faculty      -> HR        (submit_to = 'hr')
 *   - every other complaint         -> SAS/Admin (submit_to = 'sas_office')
 *
 * The Dean keeps suggestions, which students still address to an office of
 * their choosing, and keeps the Suggestion Reports built on them.
 *
 * This file is included at the very top of the three pages that made up the
 * Dean's complaint surface, BEFORE those pages run any of their own logic.
 * Placement matters: dean_complaints.php calls auto_close_expired_tickets()
 * and check_and_send_complaint_overdue_notifications(), and
 * dean_ticket_detail.php calls mark_complaint_under_review() — all of which
 * write to the database on a plain page load. Redirecting first means a
 * bookmarked or hand-typed dean complaint URL can no longer mutate a
 * complaint that is now owned by another office.
 *
 * Nothing about the complaint records themselves changed in Phase 6. This is
 * an access change only, and it is reverted by deleting this file and the
 * single require_once line at the top of each of the three pages.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Location: dean_dashboard.php?notice=complaints_moved');
exit;
