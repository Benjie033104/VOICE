<?php
// db_connect.php

// Both clocks must agree, or every "time ago" label and every complaint-age
// calculation is wrong by the offset between them. Timestamps are written by
// MySQL (created_at defaults to current_timestamp()) but ages are computed in
// PHP with time() - strtotime(), so an unpinned server timezone on either side
// silently skews the SLA badges away from the overdue sweep, which uses NOW().
// Philippine Standard Time, no DST.
date_default_timezone_set('Asia/Manila');

$host     = 'localhost';
$dbname   = 'voicedb';
$username = 'root';
$password = '';

try {
    $pdo = new PDO(
        "mysql:host=$host;dbname=$dbname;charset=utf8mb4",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );

    // Pin the session timezone to match PHP above. A fixed offset is used
    // rather than 'Asia/Manila' because the named zone requires MySQL's
    // timezone tables to be loaded, which a default XAMPP install does not do.
    // PST has no DST, so +08:00 is exact year-round.
    $pdo->exec("SET time_zone = '+08:00'");
} catch (PDOException $e) {
    die(json_encode([
        'status'  => 'error',
        'message' => 'Database connection failed: ' . $e->getMessage()
    ]));
}
?>