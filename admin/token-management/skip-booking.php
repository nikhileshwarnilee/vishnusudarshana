<?php
require_once (is_file(__DIR__ . '/includes/permissions.php') ? __DIR__ . '/includes/permissions.php' : dirname(__DIR__) . '/includes/permissions.php');
admin_enforce_mapped_permission('auto');
// skip-booking.php
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../helpers/token_queue.php';

$id = $_POST['id'] ?? null;
$unskip = isset($_POST['unskip']) ? true : false;
$response = ['success' => false];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $id && is_numeric($id)) {
    try {
        ensureTokenQueueColumns($pdo);
        if ($unskip) {
            // Also handle bookings skipped before silent calls were introduced.
            $stmt = $pdo->prepare(
                "UPDATE token_bookings b
                 LEFT JOIN token_bookings later
                   ON later.token_date = b.token_date
                  AND LOWER(TRIM(later.location)) = LOWER(TRIM(b.location))
                  AND CAST(later.token_no AS UNSIGNED) > CAST(b.token_no AS UNSIGNED)
                  AND later.status IN ('called', 'completed') AND later.silent_call = 0
                 SET b.status = NULL, b.was_skipped = 1,
                     b.silent_call = IF(later.id IS NULL, b.silent_call, 1)
                 WHERE b.id = ? AND b.status = 'skip'"
            );
        } else {
            $stmt = $pdo->prepare(
                "UPDATE token_bookings SET status = 'skip', was_skipped = 1
                 WHERE id = ? AND (status IS NULL OR status NOT IN ('skip', 'completed'))"
            );
        }
        $stmt->execute([$id]);
        $response['success'] = $stmt->rowCount() > 0;
    } catch (Throwable $e) {
        error_log('skip-booking: ' . $e->getMessage());
    }
}
header('Content-Type: application/json');
echo json_encode($response);

