<?php

declare(strict_types=1);

/**
 * Unread-notification counts.
 *
 * The bell badge, the Dean's Suggestions badge and the JSON returned by
 * mark_notifications_read.php all have to agree with each other. They read
 * their numbers from here so there is exactly one definition of "unread", and
 * marking something read can never leave two badges disagreeing.
 *
 * Read/unread state is the existing notifications.is_read column
 * (tinyint, 0 = unread, 1 = read). No new column or table is involved.
 */

/**
 * Total unread notifications for one user.
 *
 * Counts every unread row the user owns. This deliberately does NOT reuse the
 * topbar's dropdown query, which is capped with LIMIT 12 for display — using
 * that as the count made the badge silently stop at 12.
 */
function notification_unread_total(PDO $pdo, int $userId): int
{
    if ($userId <= 0) {
        return 0;
    }

    try {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = :user_id AND is_read = 0');
        $stmt->execute([':user_id' => $userId]);
        return (int)$stmt->fetchColumn();
    } catch (PDOException $e) {
        return 0;
    }
}

/**
 * Unread suggestion notifications for one dean, restricted to that dean's own
 * college.
 *
 * The user_id filter alone is already college-correct, because a suggestion
 * notification is only ever addressed to the dean of the college the student
 * chose. The join to suggestions is defence in depth: it means a row that was
 * mis-addressed (or left behind by older routing) still cannot inflate this
 * dean's badge with another college's suggestion.
 *
 * Returns 0 for a user with no dean profile, so callers do not have to
 * special-case non-deans.
 */
function notification_unread_suggestions_for_dean(PDO $pdo, int $userId): int
{
    if ($userId <= 0) {
        return 0;
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*)
               FROM notifications n
               INNER JOIN dean_profiles dp ON dp.user_id = n.user_id
               INNER JOIN suggestions s ON s.id = n.ticket_id
              WHERE n.user_id = :user_id
                AND n.is_read = 0
                AND n.ticket_type = "suggestion"
                AND s.college_id = dp.college_id'
        );
        $stmt->execute([':user_id' => $userId]);
        return (int)$stmt->fetchColumn();
    } catch (PDOException $e) {
        return 0;
    }
}
