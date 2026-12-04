<?php
require_once (is_file(__DIR__ . '/includes/permissions.php') ? __DIR__ . '/includes/permissions.php' : dirname(__DIR__) . '/includes/permissions.php');
admin_enforce_mapped_permission('auto');
// Handle token management form submission
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../helpers/token_booking_opening.php';
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $date = $_POST['token_date'] ?? '';
    $from_time = $_POST['from_time'] ?? '';
    $to_time = $_POST['to_time'] ?? '';
    $total_tokens = isset($_POST['total_tokens']) ? intval($_POST['total_tokens']) : 0;
    $location = $_POST['location'] ?? 'solapur';
    $notes = $_POST['note'] ?? '';
    try {
        $bookingStartTime = normalizeTokenBookingStartTime($_POST['booking_start_time'] ?? null);
        if (findTokenBookingSchedule($pdo, $date, $location)) {
            echo json_encode(['success' => false, 'error' => 'Tokens are already scheduled for this date and location.']);
            exit;
        }
        ensureTokenBookingStartColumn($pdo);
        $stmt = $pdo->prepare("INSERT INTO token_management (token_date, from_time, to_time, total_tokens, unbooked_tokens, location, notes, booking_start_time) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$date, $from_time, $to_time, $total_tokens, $total_tokens, $location, $notes, $bookingStartTime]);
        echo json_encode(['success' => true]);
    } catch (InvalidArgumentException $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        error_log('Unable to save token schedule: ' . get_class($e));
        echo json_encode(['success' => false, 'error' => 'Unable to save the token schedule.']);
    }
    exit;
}
echo json_encode(['success' => false]);
exit;

