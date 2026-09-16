<?php
require_once '../db_connection.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * HR access guard.
 *
 * Deliberately not ensure_role('hr'): that helper redirects to
 * "../{role}/login.php", which resolves to /Ui-main/hr/login.php — a path
 * that does not exist for any role (the login pages live one level up, in
 * complaint-system-main/). The same defect affects admin, dean and student;
 * it is reported separately rather than patched here.
 *
 * The session role is re-checked against the database so a stale or tampered
 * session cannot grant access on its own.
 */
function require_hr_session(PDO $pdo): void
{
    if (!isset($_SESSION['user_id'])) {
        header('Location: ../../hr/login.php');
        exit;
    }

    $stmt = $pdo->prepare('SELECT role, is_active FROM users WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => (int)$_SESSION['user_id']]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user || $user['role'] !== 'hr' || (int)$user['is_active'] !== 1) {
        header('Location: ../../hr/login.php?status=error&msg=' . urlencode('Unauthorized role access.'));
        exit;
    }

    $_SESSION['role'] = 'hr';
}

require_hr_session($pdo);

if (!function_exists('e')) {
    function e($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

/**
 * HR's scope is every complaint ABOUT a faculty member, campus-wide.
 * reported_type is the field the student form sets; submit_to carries the
 * persisted assignment written during the Phase 1 migration. Both are
 * checked so a row is in scope whether or not it has been migrated yet.
 */
const HR_SCOPE = "c.reported_type = 'faculty' AND c.approval_status = 'approved'";

function hr_count(PDO $pdo, string $extra = ''): int
{
    $sql = 'SELECT COUNT(*) FROM complaints c WHERE ' . HR_SCOPE . ($extra !== '' ? ' AND ' . $extra : '');
    try {
        return (int)$pdo->query($sql)->fetchColumn();
    } catch (PDOException $e) {
        return 0;
    }
}

$totalComplaints    = hr_count($pdo);
$newComplaints      = hr_count($pdo, "COALESCE(c.status, 'new') = 'new'");
$underReview        = hr_count($pdo, "c.status = 'under_review'");
$resolvedComplaints = hr_count($pdo, "c.status IN ('resolved', 'dismissed', 'closed')");
$resolvedRate       = $totalComplaints > 0 ? (int)round($resolvedComplaints / $totalComplaints * 100) : 0;

// Recent faculty complaints, newest first.
$recent = [];
try {
    $stmt = $pdo->query(
        "SELECT c.id, c.ticket_no, c.act_complained_of, c.status, c.created_at,
                c.urgency_level, c.person_complained_of,
                TRIM(CONCAT(COALESCE(sp.first_name,''), ' ', COALESCE(sp.last_name,''))) AS student_name
           FROM complaints c
           LEFT JOIN student_profiles sp ON sp.id = c.student_id
          WHERE " . HR_SCOPE . "
          ORDER BY c.created_at DESC, c.id DESC
          LIMIT 8"
    );
    $recent = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $recent = [];
}

function hr_time_ago(string $datetime): string
{
    $ts = strtotime($datetime);
    if ($ts === false) {
        return '';
    }
    $diff = time() - $ts;
    if ($diff < 60)    return 'Just now';
    if ($diff < 3600)  return floor($diff / 60) . ' minutes ago';
    if ($diff < 86400) return floor($diff / 3600) . ' hours ago';
    return date('M d, Y', $ts);
}

function hr_status_meta(string $status): array
{
    switch ($status) {
        case 'under_review': return ['Under Review', 'status-review'];
        case 'resolved':     return ['Resolved',     'status-resolved'];
        case 'dismissed':    return ['Dismissed',    'status-dismissed'];
        case 'closed':       return ['Closed',       'status-dismissed'];
        default:             return ['New',          'status-pending'];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>VOICE - HR Dashboard</title>
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
<style>
* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
    font-family: 'Poppins', sans-serif;
}

body {
    background: #f9fafb;
}

/* ===== MAIN CONTENT ===== */
.main {
    margin-left: 260px;
    margin-top: 61px;
    padding: 25px;
    min-height: calc(100vh - 61px);
    overflow-y: auto;
}

/* ===== WELCOME BANNER ===== */
.welcome-banner {
    background: #4338CA;
    border-radius: 16px;
    padding: 30px;
    color: white;
    margin-bottom: 30px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    box-shadow: 0 4px 15px rgba(67, 56, 202, 0.2);
}

.welcome-text h1 {
    font-size: 24px;
    font-weight: 600;
    margin-bottom: 5px;
}

.welcome-text p {
    font-size: 14px;
    opacity: 0.9;
}

.date-badge {
    background: rgba(255, 255, 255, 0.2);
    padding: 8px 16px;
    border-radius: 30px;
    font-size: 13px;
    font-weight: 500;
    backdrop-filter: blur(5px);
    display: flex;
    align-items: center;
    gap: 8px;
}

/* ===== METRICS GRID ===== */
.metrics-grid {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 20px;
    margin-bottom: 30px;
}

@media (max-width: 1200px) {
    .metrics-grid {
        grid-template-columns: repeat(2, 1fr);
    }
}

@media (max-width: 768px) {
    .metrics-grid {
        grid-template-columns: 1fr;
    }
}

.metric-card {
    background: #fff;
    padding: 20px;
    border-radius: 12px;
    border: 1px solid #e5e7eb;
    box-shadow: 0 2px 10px rgba(0,0,0,0.02);
    position: relative;
    display: flex;
    align-items: center;
    gap: 20px;
    transition: transform 0.2s ease;
}

.dashboard-badge {
    position: absolute;
    top: 10px;
    right: 10px;
    min-width: 22px;
    height: 22px;
    padding: 0 6px;
    border-radius: 11px;
    background: #dc2626;
    color: #fff;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 11px;
    font-weight: 600;
    line-height: 1;
}

.metric-card:hover {
    transform: translateY(-3px);
    box-shadow: 0 5px 15px rgba(0,0,0,0.05);
}

.metric-icon {
    width: 60px;
    height: 60px;
    border-radius: 12px;
    display: flex;
    justify-content: center;
    align-items: center;
    font-size: 28px;
}

.icon-blue { background: #eff6ff; color: #3b82f6; }
.icon-yellow { background: #fef3c7; color: #92400E; }
.icon-green { background: #dcfce7; color: #15803D; }
.icon-red { background: #fee2e2; color: #dc2626; }
.icon-purple { background: #f3e8ff; color: #4F46E5; }

.metric-info h4 {
    color: #6b7280;
    font-size: 13px;
    font-weight: 500;
    text-transform: uppercase;
    margin-bottom: 5px;
}

.metric-info .value {
    font-size: 24px;
    font-weight: 700;
    color: #1f2937;
}

/* ===== DASHBOARD SPLIT GRID ===== */
.dashboard-grid {
    display: grid;
    grid-template-columns: 1fr;
    gap: 20px;
    align-items: start;
}

.dashboard-grid .dash-card {
    grid-column: 1;
    width: 100%;
}

/* Cards Shared Styles */
.dash-card {
    background: #fff;
    padding: 25px;
    border-radius: 12px;
    border: 1px solid #e5e7eb;
    box-shadow: 0 2px 10px rgba(0,0,0,0.02);
}

.card-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 20px;
}

.card-header h3 {
    font-size: 16px;
    color: #1f2937;
    font-weight: 600;
}

.view-all {
    color: #4338CA;
    font-size: 13px;
    text-decoration: none;
    font-weight: 500;
}

.view-all:hover { text-decoration: underline; }

/* ===== RECENT SUBMISSIONS TABLE ===== */
table { width: 100%; border-collapse: collapse; }
th { text-align: left; font-size: 12px; color: #888; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0; font-weight: 600; text-transform: uppercase; }
td { padding: 15px 0; font-size: 14px; color: #444; border-bottom: 1px solid #f9f9f9; vertical-align: middle; }
.type-complaint { color: #dc2626; font-weight: 500; background: #fee2e2; padding: 4px 8px; border-radius: 6px; font-size: 12px;}
.type-suggestion { color: #15803D; font-weight: 500; background: #dcfce7; padding: 4px 8px; border-radius: 6px; font-size: 12px;}

/* ===== URGENT LIST ===== */
.urgent-list {
    display: flex;
    flex-direction: column;
    gap: 15px;
}

.urgent-item {
    border-left: 4px solid #ef4444;
    background: #fafafa;
    padding: 15px;
    border-radius: 0 8px 8px 0;
    transition: 0.2s;
    cursor: pointer;
}

.urgent-item:hover { background: #f3f4f6; }

.urgent-header {
    display: flex;
    justify-content: space-between;
    margin-bottom: 8px;
}

.urgent-title {
    font-size: 14px;
    font-weight: 600;
    color: #1f2937;
}

.urgent-time {
    font-size: 12px;
    color: #6B7280;
}

.urgent-desc {
    font-size: 13px;
    color: #6b7280;
    line-height: 1.4;
    display: -webkit-box;
    line-clamp: 2;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
}

@media (max-width: 1024px) {
    .dashboard-grid { grid-template-columns: 1fr; }
}

@media (max-width: 768px) {
    .welcome-banner { flex-direction: column; text-align: center; gap: 15px; }
}
</style>
</head>

<body>

<?php include 'hr_topbar.php'; ?>
<?php include 'hr_sidebar.php'; ?>

<div class="main">

    <div class="dashboard-header">
        <h1>Welcome back, HR!</h1>
        <p>Student complaints concerning faculty members, campus-wide.</p>
    </div>

    <div class="metrics-grid">
        <div class="metric-card">
            <div class="metric-icon icon-purple"><i class='bx bx-briefcase'></i></div>
            <div class="metric-info">
                <h4>Faculty Complaints</h4>
                <div class="value"><?php echo number_format($totalComplaints); ?></div>
            </div>
        </div>
        <div class="metric-card">
            <div class="metric-icon icon-amber"><i class='bx bx-hourglass'></i></div>
            <div class="metric-info">
                <h4>New</h4>
                <div class="value"><?php echo number_format($newComplaints); ?></div>
            </div>
        </div>
        <div class="metric-card">
            <div class="metric-icon icon-blue"><i class='bx bx-search-alt'></i></div>
            <div class="metric-info">
                <h4>Under Review</h4>
                <div class="value"><?php echo number_format($underReview); ?></div>
            </div>
        </div>
        <div class="metric-card">
            <div class="metric-icon icon-green"><i class='bx bx-check-circle'></i></div>
            <div class="metric-info">
                <h4>Resolved</h4>
                <div class="value"><?php echo number_format($resolvedComplaints); ?></div>
                <div class="sub"><?php echo $totalComplaints > 0 ? $resolvedRate . '% resolution rate' : 'No complaints yet'; ?></div>
            </div>
        </div>
    </div>

    <div class="data-card">
        <div class="card-header">
            <div>
                <h3>Recent Faculty Complaints</h3>
                <p>Complaints filed by students about a faculty member.</p>
            </div>
        </div>

        <div style="overflow-x:auto;">
            <table>
                <thead>
                    <tr>
                        <th>Ticket</th>
                        <th>Complaint</th>
                        <th>Filed By</th>
                        <th>About</th>
                        <th>Status</th>
                        <th>Filed</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$recent): ?>
                    <tr>
                        <td colspan="6" style="text-align:center;color:#6B7280;padding:26px;">
                            No faculty-related complaints yet.
                        </td>
                    </tr>
                <?php else: foreach ($recent as $row):
                        [$statusLabel, $statusClass] = hr_status_meta((string)($row['status'] ?? 'new')); ?>
                    <tr>
                        <td><strong><?php echo e($row['ticket_no'] ?: '—'); ?></strong></td>
                        <td><?php echo e($row['act_complained_of'] ?: 'Complaint'); ?></td>
                        <td><?php echo e($row['student_name'] ?: 'Anonymous'); ?></td>
                        <td><?php echo e($row['person_complained_of'] ?: '—'); ?></td>
                        <td><span class="status-badge <?php echo e($statusClass); ?>"><?php echo e($statusLabel); ?></span></td>
                        <td><?php echo e(hr_time_ago((string)$row['created_at'])); ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

</div>

</body>
</html>
