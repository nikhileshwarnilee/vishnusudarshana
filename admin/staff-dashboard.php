<?php
require_once (is_file(__DIR__ . '/includes/permissions.php') ? __DIR__ . '/includes/permissions.php' : dirname(__DIR__) . '/includes/permissions.php');
require_once __DIR__ . '/includes/admin-auth.php';

date_default_timezone_set('Asia/Kolkata');
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

if (vs_admin_is_super_admin()) {
    header('Location: index.php');
    exit;
}

require_once __DIR__ . '/../config/db.php';
if (!vs_admin_can_access_route((int) $_SESSION['user_id'], 'staff-dashboard.php', 'view')) {
    ?>
    <!doctype html>
    <html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Staff Home</title></head>
    <body>
    <?php require __DIR__ . '/includes/top-menu.php'; ?>
    <main style="max-width:900px;margin:24px auto;padding:0 16px">
        <h1>Staff Home</h1>
        <p>Open one of your assigned pages from the admin menu.</p>
    </main>
    </body></html>
    <?php
    return;
}
require_once __DIR__ . '/includes/dashboard-data.php';

$dashboardPageTitle = 'Staff Dashboard';
$dashboardHeading = 'Daily Service Desk';
$dashboard = vs_dashboard_build($pdo, [
    'user_id' => (int)($_SESSION['user_id'] ?? 0),
    'user_name' => (string)($_SESSION['user_name'] ?? 'Staff'),
    'is_super_admin' => false,
]);

require __DIR__ . '/includes/dashboard-template.php';
