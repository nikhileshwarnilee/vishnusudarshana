<?php
require_once (is_file(__DIR__ . '/includes/permissions.php') ? __DIR__ . '/includes/permissions.php' : dirname(__DIR__) . '/includes/permissions.php');
admin_enforce_mapped_permission('auto');
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../helpers/token_reminders.php';
header('Content-Type: application/json');

$id = (int) ($_POST['id'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $id <= 0) {
    echo json_encode(['success' => false]);
    exit;
}

$stmt = $pdo->prepare('SELECT token_no, token_date, location FROM token_bookings WHERE id = ?');
$stmt->execute([$id]);
$currentBooking = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$currentBooking) {
    echo json_encode(['success' => false]);
    exit;
}

$updateStmt = $pdo->prepare("UPDATE token_bookings SET status = 'completed', updated_at = NOW() WHERE id = ?");
$updateStmt->execute([$id]);

try {
    $reminderSettings = getTokenReminderSettings($pdo);
    if ($reminderSettings['enabled']) {
        $date = $currentBooking['token_date'];
        $location = $currentBooking['location'];
        $nextTokenNo = (int) $currentBooking['token_no'] + 5;
        $nextStmt = $pdo->prepare('SELECT name, mobile FROM token_bookings WHERE token_no = ? AND token_date = ? AND LOWER(TRIM(location)) = LOWER(TRIM(?))');
        $nextStmt->execute([$nextTokenNo, $date, $location]);
        $nextBooking = $nextStmt->fetch(PDO::FETCH_ASSOC);

        if ($nextBooking && $nextBooking['mobile']) {
            $slotStmt = $pdo->prepare('SELECT from_time, to_time, total_tokens FROM token_management WHERE token_date = ? AND LOWER(TRIM(location)) = LOWER(TRIM(?)) LIMIT 1');
            $slotStmt->execute([$date, $location]);
            $slot = $slotStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $timeSlot = calculateTokenReminderSlot($pdo, $date, $location, $nextTokenNo, $slot, $reminderSettings['time_source']);

            $currentTokenStmt = $pdo->prepare("SELECT MAX(token_no) FROM token_bookings WHERE token_date = ? AND LOWER(TRIM(location)) = LOWER(TRIM(?)) AND status = 'completed'");
            $currentTokenStmt->execute([$date, $location]);
            $currentToken = $currentTokenStmt->fetchColumn() ?? 0;

            $dateObj = DateTime::createFromFormat('Y-m-d', $date);
            $formattedDate = $dateObj ? $dateObj->format('d-M-Y') : $date;
            $location = strtolower(trim($location));
            $template = $location === 'hyderabad' ? 'token_update_telugu' : 'token_update_marathi';

            require_once __DIR__ . '/../../helpers/send_whatsapp.php';
            error_log('Token +5 Reminder: Location=' . $location . ', Template=' . $template . ', NextToken=' . $nextTokenNo . ' to ' . $nextBooking['mobile']);
            $result = sendWhatsAppMessage(
                $nextBooking['mobile'],
                $template,
                [
                    'name' => $nextBooking['name'],
                    'token_no' => $nextTokenNo,
                    'revised_slot' => $formattedDate . ' | ' . $timeSlot,
                    'current_token' => $currentToken
                ]
            );

            if ($result['success']) {
                error_log('Token +5 Reminder: SUCCESS for token ' . $nextTokenNo);
            } else {
                error_log('Token +5 Reminder: FAILED - ' . $result['message']);
            }
        }
    }
} catch (Throwable $e) {
    error_log('Token +5 Reminder: Exception - ' . $e->getMessage());
}

echo json_encode(['success' => true]);
exit;

