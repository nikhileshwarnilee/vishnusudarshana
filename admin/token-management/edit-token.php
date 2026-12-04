<?php
require_once (is_file(__DIR__ . '/includes/permissions.php') ? __DIR__ . '/includes/permissions.php' : dirname(__DIR__) . '/includes/permissions.php');
admin_enforce_mapped_permission('auto');
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../helpers/token_booking_opening.php';
header('Content-Type: application/json');

function format_time_ampm($time) {
    if ($time === null || $time === '') {
        return '';
    }
    $dt = DateTime::createFromFormat('H:i:s', $time);
    if (!$dt) {
        $dt = DateTime::createFromFormat('H:i', $time);
    }
    if (!$dt) {
        $dt = DateTime::createFromFormat('g:i A', $time);
    }
    if (!$dt) {
        $dt = DateTime::createFromFormat('g:i a', $time);
    }
    return $dt ? $dt->format('g:i A') : $time;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = intval($_POST['id'] ?? 0);
    $date = $_POST['token_date'] ?? '';
    $from_time = $_POST['from_time'] ?? '';
    $to_time = $_POST['to_time'] ?? '';
    $total_tokens = intval($_POST['total_tokens'] ?? 0);
    $location = $_POST['location'] ?? 'solapur';
    $notes = $_POST['note'] ?? '';
    if ($id > 0) {
        try {
            $bookingStartTime = normalizeTokenBookingStartTime($_POST['booking_start_time'] ?? null);
            ensureTokenBookingStartColumn($pdo);
            $pdo->beginTransaction();
            // Fetch current total and unbooked tokens
            $stmt = $pdo->prepare("SELECT total_tokens, unbooked_tokens, booking_start_time FROM token_management WHERE id = ? FOR UPDATE");
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new DomainException('Token entry not found.');
            }
            if (!array_key_exists('booking_start_time', $_POST)) {
                $bookingStartTime = $row['booking_start_time'];
            }
            $old_total = (int)$row['total_tokens'];
            $old_unbooked = (int)$row['unbooked_tokens'];
            $diff = $total_tokens - $old_total;
            $new_unbooked = $old_unbooked + $diff;
            // Prevent negative unbooked tokens
            if ($new_unbooked < 0) {
                throw new DomainException('Cannot reduce tokens below number already booked.');
            }
            $stmt = $pdo->prepare("UPDATE token_management SET token_date = ?, from_time = ?, to_time = ?, total_tokens = ?, unbooked_tokens = ?, location = ?, notes = ?, booking_start_time = ? WHERE id = ?");
            $stmt->execute([$date, $from_time, $to_time, $total_tokens, $new_unbooked, $location, $notes, $bookingStartTime, $id]);

            // Update service_time in token_bookings for all bookings on the same date and location
            if ($from_time && $to_time && $date && $location) {
                $service_time = format_time_ampm($from_time) . ' to ' . format_time_ampm($to_time);
                $updateBookings = $pdo->prepare("UPDATE token_bookings SET service_time = ? WHERE token_date = ? AND LOWER(TRIM(location)) = LOWER(TRIM(?))");
                $updateBookings->execute([$service_time, $date, $location]);
            }

            $pdo->commit();
            echo json_encode(['success' => true]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $message = 'Unable to update the token schedule.';
            if ($e instanceof DomainException || $e instanceof InvalidArgumentException) {
                $message = $e->getMessage();
            } else {
                error_log('Unable to update token schedule: ' . get_class($e));
            }
            echo json_encode(['success' => false, 'error' => $message]);
        }
        exit;
    }
}
echo json_encode(['success' => false]);
exit;

