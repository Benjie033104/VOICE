<?php

declare(strict_types=1);

session_start();
require_once __DIR__ . '/db_connection.php';
require_once __DIR__ . '/notification_counts.php';

header('Content-Type: application/json; charset=utf-8');

/**
 * Every response carries the caller's current unread counts, so the page can
 * repaint the bell badge and the Dean's Suggestions badge from authoritative
 * server numbers instead of decrementing them locally and drifting.
 */
function mark_read_response(PDO $pdo, int $userId, array $extra = []): string
{
    return json_encode($extra + [
        'unread_total' => notification_unread_total($pdo, $userId),
        'unread_suggestions' => notification_unread_suggestions_for_dean($pdo, $userId),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed.']);
    exit;
}

$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
if ($userId <= 0) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'message' => 'Unauthorized.']);
    exit;
}

$scope = trim((string)($_POST['scope'] ?? 'all'));

try {
    if ($scope === 'all') {
        // Marks read, never deletes. Scoped to this user's own rows.
        $stmt = $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = :user_id AND is_read = 0');
        $stmt->execute([':user_id' => $userId]);
        echo mark_read_response($pdo, $userId, ['ok' => true, 'updated' => $stmt->rowCount()]);
        exit;
    }

    $notificationId = (int)($_POST['notification_id'] ?? 0);
    if ($notificationId <= 0) {
        echo mark_read_response($pdo, $userId, ['ok' => false, 'message' => 'Invalid notification ID.']);
        exit;
    }

    // Authorization: the "user_id = :user_id" term is what stops one user
    // marking another user's notification read by editing the id in the
    // request. A row belonging to someone else simply matches nothing, so
    // rowCount() comes back 0 and nothing is written.
    $stmt = $pdo->prepare(
        'UPDATE notifications
         SET is_read = 1
         WHERE id = :id AND user_id = :user_id AND is_read = 0'
    );
    $stmt->execute([
        ':id' => $notificationId,
        ':user_id' => $userId,
    ]);

    $updated = $stmt->rowCount();
    if ($updated === 0) {
        // Either the row is not this user's, or it was already read. Both are
        // reported the same way so the response cannot be used to probe which
        // notification ids exist.
        $ownedStmt = $pdo->prepare('SELECT is_read FROM notifications WHERE id = :id AND user_id = :user_id LIMIT 1');
        $ownedStmt->execute([':id' => $notificationId, ':user_id' => $userId]);
        $owned = $ownedStmt->fetchColumn();
        if ($owned === false) {
            http_response_code(403);
            echo mark_read_response($pdo, $userId, ['ok' => false, 'message' => 'Notification not found.']);
            exit;
        }
    }

    echo mark_read_response($pdo, $userId, ['ok' => true, 'updated' => $updated]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Database error.']);
}
