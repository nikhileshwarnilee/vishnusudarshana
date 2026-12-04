<?php
require_once __DIR__ . '/../includes/permissions.php';
admin_enforce_mapped_permission('edit');
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../helpers/token_reminders.php';

header('Content-Type: application/json; charset=UTF-8');
$respond = static function (array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

$action = $_POST['action'] ?? '';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !in_array($action, ['prepare', 'send_next'], true)) {
    $respond(['success' => false, 'message' => 'Invalid reminder request.'], 400);
}
$csrf = $_POST['csrf_token'] ?? null;
if (!is_string($csrf) || empty($_SESSION['token_reminder_settings_csrf'])
    || !hash_equals($_SESSION['token_reminder_settings_csrf'], $csrf)) {
    $respond(['success' => false, 'message' => 'Refresh Booked Tokens and try again.'], 403);
}

try {
    $settings = getTokenReminderSettings($pdo);
    if (!$settings['enabled']) {
        $respond(['success' => false, 'message' => 'WhatsApp reminders are off.'], 409);
    }
    $today = date('Y-m-d');

    if ($action === 'prepare') {
        $date = $_POST['date'] ?? '';
        $location = is_string($_POST['location'] ?? null) ? trim($_POST['location']) : '';
        if ($date !== $today || $location === '') {
            $respond(['success' => false, 'message' => 'Choose a location in Booked Tokens for today.'], 422);
        }

        $slotStmt = $pdo->prepare('SELECT from_time, to_time, total_tokens FROM token_management
            WHERE token_date = ? AND LOWER(TRIM(location)) = LOWER(?) LIMIT 1');
        $slotStmt->execute([$date, $location]);
        $slot = $slotStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        if (getTokenSlotDurationMinutes($slot) <= 0) {
            $respond(['success' => false, 'message' => 'There is no valid time slot for this location today.'], 422);
        }

        $stmt = $pdo->prepare('SELECT id, token_no, mobile, status FROM token_bookings
            WHERE token_date = ? AND LOWER(TRIM(location)) = LOWER(?)');
        $stmt->execute([$date, $location]);
        $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $recipients = tokenStartReminderRecipients($bookings, $settings);
        if (!$recipients) {
            $respond(['success' => false, 'message' => 'No waiting token holders with mobile numbers for this location.'], 422);
        }

        $currentToken = 0;
        foreach ($bookings as $booking) {
            if (strtolower(trim((string) ($booking['status'] ?? ''))) === 'completed') {
                $currentToken = max($currentToken, (int) $booking['token_no']);
            }
        }

        $jobId = bin2hex(random_bytes(16));
        $_SESSION['token_start_reminder_job'] = [
            'id' => $jobId,
            'date' => $date,
            'location' => $location,
            'booking_ids' => array_column($recipients, 'id'),
            'next' => 0,
            'slot' => $slot,
            'time_source' => $settings['time_source'],
            'base_minutes' => (int) date('G') * 60 + (int) date('i'),
            'current_token' => $currentToken,
        ];
        $respond(['success' => true, 'job' => $jobId, 'total' => count($recipients), 'scope' => $settings['start_scope']]);
    }

    $job = $_SESSION['token_start_reminder_job'] ?? [];
    $jobId = $_POST['job'] ?? null;
    $index = filter_var($_POST['index'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    if (!is_string($jobId) || !isset($job['id']) || !hash_equals($job['id'], $jobId)
        || $job['date'] !== $today || $job['next'] !== $index || !isset($job['booking_ids'][$index])) {
        $respond(['success' => false, 'message' => 'This reminder send is no longer active.'], 409);
    }

    $bookingId = $job['booking_ids'][$index];
    if ($index + 1 === count($job['booking_ids'])) {
        unset($_SESSION['token_start_reminder_job']);
    } else {
        $_SESSION['token_start_reminder_job']['next']++;
    }
    session_write_close();

    $stmt = $pdo->prepare('SELECT token_no, name, mobile, status FROM token_bookings
        WHERE id = ? AND token_date = ? AND LOWER(TRIM(location)) = LOWER(?)');
    $stmt->execute([$bookingId, $job['date'], $job['location']]);
    $booking = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$booking || !isTokenStartReminderRecipient($booking)) {
        $respond(['success' => true, 'outcome' => 'skipped']);
    }

    $tokenNo = (int) $booking['token_no'];
    $timeSlot = calculateTokenReminderSlot($pdo, $job['date'], $job['location'], $tokenNo, $job['slot'], $job['time_source'], $job['base_minutes']);
    $formattedDate = (new DateTimeImmutable($job['date']))->format('d-M-Y');
    $template = strtolower($job['location']) === 'hyderabad' ? 'token_update_telugu' : 'token_update_marathi';

    require_once __DIR__ . '/../../helpers/send_whatsapp.php';
    try {
        $result = sendWhatsAppMessage(
            $booking['mobile'],
            $template,
            [
                'name' => $booking['name'],
                'token_no' => $tokenNo,
                'revised_slot' => $formattedDate . ' | ' . $timeSlot,
                'current_token' => $job['current_token'],
            ]
        );
        $sent = !empty($result['success']);
    } catch (Throwable $e) {
        error_log('Token start reminder delivery failed for booking ' . $bookingId . ': ' . get_class($e));
        $sent = false;
    }
    $respond(['success' => true, 'outcome' => $sent ? 'sent' : 'failed', 'token_no' => $tokenNo]);
} catch (Throwable $e) {
    error_log('Token start reminders failed: ' . get_class($e));
    $respond(['success' => false, 'message' => 'Unable to complete the WhatsApp reminder request.'], 500);
}
