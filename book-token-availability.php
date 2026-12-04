<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers/token_booking_opening.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');

function getBookingTimezone(): DateTimeZone
{
    static $timezone = null;
    if ($timezone instanceof DateTimeZone) {
        return $timezone;
    }

    try {
        $timezone = new DateTimeZone('Asia/Kolkata');
    } catch (Throwable $e) {
        $timezone = new DateTimeZone(date_default_timezone_get());
    }

    return $timezone;
}

function normalizeSameDayOnlineBookingCutoffTime($value): string
{
    $raw = trim((string) $value);
    if ($raw === '') {
        return '09:00';
    }

    if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $raw, $matches)) {
        return $matches[1] . ':' . $matches[2];
    }

    $timestamp = strtotime($raw);
    if ($timestamp !== false) {
        return date('H:i', $timestamp);
    }

    return '09:00';
}

function getSameDayOnlineBookingCutoffTime(PDO $pdo): string
{
    try {
        $stmt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1');
        $stmt->execute(['same_day_online_booking_cutoff_time']);
        $value = $stmt->fetchColumn();
        return normalizeSameDayOnlineBookingCutoffTime($value);
    } catch (Throwable $e) {
        return '09:00';
    }
}

function isOnlineTokenBookingEnabled(PDO $pdo): bool
{
    try {
        $stmt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1');
        $stmt->execute(['online_token_booking_enabled']);
        $value = $stmt->fetchColumn();
        if ($value === false || $value === null || trim((string) $value) === '') {
            return true;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on', 'enabled'], true);
    } catch (Throwable $e) {
        return true;
    }
}

function isSameDayOnlineBookingClosed(string $selectedDate, string $cutoffTime): bool
{
    $selectedDate = trim($selectedDate);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)) {
        return false;
    }

    $timezone = getBookingTimezone();
    $now = new DateTimeImmutable('now', $timezone);
    if ($selectedDate !== $now->format('Y-m-d')) {
        return false;
    }

    $cutoffDateTime = DateTimeImmutable::createFromFormat(
        'Y-m-d H:i:s',
        $selectedDate . ' ' . $cutoffTime . ':00',
        $timezone
    );
    if (!$cutoffDateTime) {
        return false;
    }

    $parseErrors = DateTimeImmutable::getLastErrors();
    if (is_array($parseErrors) && (($parseErrors['warning_count'] ?? 0) > 0 || ($parseErrors['error_count'] ?? 0) > 0)) {
        return false;
    }

    return $now >= $cutoffDateTime;
}

function formatCutoffTimeDisplay(string $cutoffTime): string
{
    $dt = DateTime::createFromFormat('H:i', $cutoffTime);
    return $dt ? $dt->format('g:i A') : $cutoffTime;
}

try {
    $date = is_string($_GET['date'] ?? null) ? trim($_GET['date']) : '';
    $location = is_string($_GET['location'] ?? null) ? trim($_GET['location']) : '';
    $allowOfflineTokenAvailability = isset($_GET['offline_token']) && (string) $_GET['offline_token'] === '1';
    if ($date === '' && $allowOfflineTokenAvailability) {
        $date = (new DateTimeImmutable('now', getBookingTimezone()))->format('Y-m-d');
    }
    $sameDayCutoffTime = getSameDayOnlineBookingCutoffTime($pdo);
    $sameDayClosed = isSameDayOnlineBookingClosed($date, $sameDayCutoffTime);
    $sameDayCutoffDisplay = formatCutoffTimeDisplay($sameDayCutoffTime);
    $onlineTokenBookingEnabled = $allowOfflineTokenAvailability || isOnlineTokenBookingEnabled($pdo);

    if ($date === '' || $location === '') {
        echo json_encode([
            'success' => false,
            'message' => 'Missing date or location.',
            'online_token_booking_enabled' => $onlineTokenBookingEnabled,
            'offline_token_availability' => $allowOfflineTokenAvailability,
            'same_day_online_closed' => $sameDayClosed,
            'same_day_online_cutoff_time' => $sameDayCutoffTime,
            'same_day_online_cutoff_display' => $sameDayCutoffDisplay
        ]);
        exit;
    }

    if (!$onlineTokenBookingEnabled) {
        echo json_encode([
            'success' => false,
            'message' => 'No tokens available for this date/location.',
            'online_token_booking_enabled' => false,
            'offline_token_availability' => false,
            'same_day_online_closed' => $sameDayClosed,
            'same_day_online_cutoff_time' => $sameDayCutoffTime,
            'same_day_online_cutoff_display' => $sameDayCutoffDisplay
        ]);
        exit;
    }

    $row = findTokenBookingSchedule($pdo, $date, $location);

    if ($row) {
        echo json_encode([
            'success' => true,
            'data' => array_intersect_key($row, array_flip(['token_date', 'from_time', 'to_time', 'unbooked_tokens', 'total_tokens', 'notes'])),
            'opening' => tokenBookingOpening($row, $date),
            'online_token_booking_enabled' => true,
            'offline_token_availability' => $allowOfflineTokenAvailability,
            'same_day_online_closed' => $sameDayClosed,
            'same_day_online_cutoff_time' => $sameDayCutoffTime,
            'same_day_online_cutoff_display' => $sameDayCutoffDisplay
        ]);
        exit;
    }

    echo json_encode([
        'success' => false,
        'message' => 'No tokens available for this date/location.',
        'online_token_booking_enabled' => true,
        'offline_token_availability' => $allowOfflineTokenAvailability,
        'same_day_online_closed' => $sameDayClosed,
        'same_day_online_cutoff_time' => $sameDayCutoffTime,
        'same_day_online_cutoff_display' => $sameDayCutoffDisplay
    ]);
} catch (Throwable $e) {
    echo json_encode([
        'success' => false,
        'message' => 'Server error fetching availability.',
        'online_token_booking_enabled' => true,
        'same_day_online_closed' => false,
        'same_day_online_cutoff_time' => '09:00',
        'same_day_online_cutoff_display' => '9:00 AM'
    ]);
}
