<?php
require_once (is_file(__DIR__ . '/includes/permissions.php') ? __DIR__ . '/includes/permissions.php' : dirname(__DIR__) . '/includes/permissions.php');
admin_enforce_mapped_permission('auto');
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../helpers/token_queue.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request.']);
    exit;
}

$id = intval($_POST['id'] ?? 0);
if ($id <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid booking.']);
    exit;
}

try {
    ensureTokenQueueColumns($pdo);
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("SELECT id, token_no, token_date, location, status, silent_call FROM token_bookings WHERE id = ? FOR UPDATE");
    $stmt->execute([$id]);
    $booking = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$booking) {
        $pdo->rollBack();
        echo json_encode(['success' => false, 'message' => 'Booking not found.']);
        exit;
    }

    $status = strtolower(trim((string)($booking['status'] ?? '')));
    if ($status === 'completed' || $status === 'skip') {
        $pdo->rollBack();
        echo json_encode(['success' => false, 'message' => 'This booking cannot be called.']);
        exit;
    }

    $silent = isSilentTokenCall($booking, tokenSilentCallEnabled($pdo));
    // A different staff member may have changed the setting since the list loaded.
    if (isset($_POST['expected_silent']) && $_POST['expected_silent'] !== (string) (int) $silent) {
        $pdo->rollBack();
        echo json_encode(['success' => false, 'message' => 'The call mode changed. Refresh the token list and check the Call button before trying again.']);
        exit;
    }
    if (!$silent) {
        // Only a public call replaces the current TV call. Staff can still
        // mark a silently called booking Present after the queue moves on.
        $clearStmt = $pdo->prepare(
            "UPDATE token_bookings
             SET status = NULL, updated_at = NOW()
             WHERE id != ?
               AND token_date = ?
               AND LOWER(TRIM(location)) = LOWER(TRIM(?))
               AND status = 'called' AND silent_call = 0"
        );
        $clearStmt->execute([$id, $booking['token_date'], $booking['location']]);

        // Remember passing a skipped number even if this new call is later
        // skipped itself, or the earlier booking was already unskipped.
        $passedStmt = $pdo->prepare(
            "UPDATE token_bookings SET silent_call = 1
             WHERE token_date = ?
               AND LOWER(TRIM(location)) = LOWER(TRIM(?))
               AND CAST(token_no AS UNSIGNED) < ?
               AND (was_skipped = 1 OR status = 'skip')
               AND (status IS NULL OR status != 'completed')
               AND silent_call = 0"
        );
        $passedStmt->execute([$booking['token_date'], $booking['location'], (int) $booking['token_no']]);
    }

    $updateStmt = $pdo->prepare("UPDATE token_bookings SET status = 'called', silent_call = ?, updated_at = NOW() WHERE id = ?");
    $updateStmt->execute([(int) $silent, $id]);

    $pdo->commit();

    echo json_encode([
        'success' => true,
        'token_no' => $booking['token_no'],
        'silent_call' => $silent,
        'message' => $silent ? 'Token called silently.' : 'Token called.',
    ]);
    exit;
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('call-booking: ' . $e->getMessage());
}

echo json_encode(['success' => false, 'message' => 'Failed to call booking.']);
exit;
