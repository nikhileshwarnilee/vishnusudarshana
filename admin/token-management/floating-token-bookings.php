<?php
require_once (is_file(__DIR__ . '/includes/permissions.php') ? __DIR__ . '/includes/permissions.php' : dirname(__DIR__) . '/includes/permissions.php');
admin_enforce_mapped_permission('view');
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../helpers/token_queue.php';

header('Content-Type: application/json; charset=UTF-8');

try {
    ensureTokenQueueColumns($pdo);
    $today = date('Y-m-d');
    $countStmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM token_bookings
         WHERE token_date = ?"
    );
    $countStmt->execute([$today]);
    $todayCount = (int) $countStmt->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT id, token_no, name, location, status, silent_call
         FROM token_bookings
         WHERE token_date = ?
           AND (
                status IS NULL
                OR TRIM(status) = ''
                OR LOWER(TRIM(status)) NOT IN ('completed', 'skip')
           )
         ORDER BY LOWER(TRIM(location)) ASC, CAST(token_no AS UNSIGNED) ASC, token_no ASC
         LIMIT 100"
    );
    $stmt->execute([$today]);
    $tokens = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $silentCallEnabled = tokenSilentCallEnabled($pdo);
    foreach ($tokens as $index => $token) {
        $tokens[$index]['silent_call'] = (int) isSilentTokenCall($token, $silentCallEnabled);
    }

    echo json_encode([
        'success' => true,
        'date' => $today,
        'today_count' => $todayCount,
        'tokens' => $tokens,
    ]);
} catch (Throwable $e) {
    echo json_encode([
        'success' => false,
        'message' => 'Unable to load today tokens.',
        'tokens' => [],
    ]);
}
