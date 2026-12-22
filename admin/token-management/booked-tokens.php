<?php
require_once (is_file(__DIR__ . '/includes/permissions.php') ? __DIR__ . '/includes/permissions.php' : dirname(__DIR__) . '/includes/permissions.php');
$isSettingsPost = $_SERVER['REQUEST_METHOD'] === 'POST';
admin_enforce_mapped_permission($isSettingsPost ? 'edit' : 'auto');
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../helpers/token_reminders.php';
require_once __DIR__ . '/../../helpers/token_queue.php';
require_once __DIR__ . '/../../helpers/token_office.php';

$reminderUserId = (int) $_SESSION['user_id'];
$canEditReminders = vs_admin_can_access_operation($reminderUserId, 'token-management/booked-tokens.php', 'settings');
$canEditSilentCall = vs_admin_can_access_operation($reminderUserId, 'token-management/booked-tokens.php', 'silent_call');
$canSendReminders = vs_admin_can_access_route($reminderUserId, 'token-management/send-token-start-reminder.php', 'edit');
$canDeleteOldBookings = vs_admin_can_access_route($reminderUserId, 'token-management/delete-old-bookings.php', 'delete');
$canRevertBooking = vs_admin_can_access_route($reminderUserId, 'token-management/revert-booking.php', 'edit');
$canUnskipBooking = vs_admin_can_access_operation($reminderUserId, 'token-management/skip-booking.php', 'unskip');
$canSkipBooking = vs_admin_can_access_operation($reminderUserId, 'token-management/skip-booking.php', 'skip');
$canCallBooking = vs_admin_can_access_route($reminderUserId, 'token-management/call-booking.php', 'edit');
$canCompleteBooking = vs_admin_can_access_route($reminderUserId, 'token-management/complete-booking.php', 'edit');
$canDeleteBooking = vs_admin_can_access_route($reminderUserId, 'token-management/delete-booking.php', 'delete');
$settingsMessage = $_SESSION['token_reminder_settings_message'] ?? '';
unset($_SESSION['token_reminder_settings_message']);
$silentCallMessage = $_SESSION['token_silent_call_message'] ?? '';
unset($_SESSION['token_silent_call_message']);

$_SESSION['token_reminder_settings_csrf'] ??= bin2hex(random_bytes(32));
$isOfficeAdmin = vs_admin_is_super_admin();
$officeMessage = $_SESSION['token_office_message'] ?? '';
unset($_SESSION['token_office_message']);
$officePost = $isSettingsPost && isset($_POST['office_waiting']);
$officeSettingsPost = $isSettingsPost && isset($_POST['office_enabled']);
$csrf = $_POST['csrf_token'] ?? '';
$validCsrf = is_string($csrf) && hash_equals($_SESSION['token_reminder_settings_csrf'], $csrf);

if ($officeSettingsPost) {
    $audience = $_POST['office_audience'] ?? '';
    if (!$isOfficeAdmin || !$validCsrf) {
        vs_admin_permission_denied('Unable to change office tracking. Refresh the page and try again.');
    }
    if (!in_array($_POST['office_enabled'], ['0', '1'], true) || !is_string($audience) || !isset(TOKEN_OFFICE_AUDIENCES[$audience])) {
        http_response_code(400);
        $officeMessage = 'Choose On or Off and who can see the In office column.';
    } else {
        try {
            saveTokenOfficeSettings($pdo, $_POST['office_enabled'] === '1', $audience);
            $_SESSION['token_office_message'] = 'Office tracking settings saved.';
            header('Location: booked-tokens.php#officeSettings', true, 303);
            exit;
        } catch (PDOException $e) {
            error_log('Office settings: ' . $e->getMessage());
            $officeMessage = 'Unable to save office tracking settings.';
        }
    }
}

$showOffice = false;
$officeSettings = null;
try {
    $officeSettings = tokenOfficeSettings($pdo);
    $showOffice = $officeSettings['enabled']
        && in_array($officeSettings['audience'], ['both', $isOfficeAdmin ? 'admin' : 'staff'], true)
        && vs_admin_can_access_operation($reminderUserId, 'token-management/booked-tokens.php', 'view');
    if ($showOffice) {
        ensureTokenOfficeColumn($pdo);
    }
} catch (Throwable $e) {
    error_log('Office tracking: ' . $e->getMessage());
    $showOffice = false;
    $officeMessage = 'Office tracking is unavailable. Refresh the page and try again.';
}
$canTickOffice = $showOffice && vs_admin_can_access_operation($reminderUserId, 'token-management/booked-tokens.php', 'office_waiting');

if ($officePost) {
    header('Content-Type: application/json; charset=UTF-8');
    $id = filter_var($_POST['booking_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$canTickOffice || !$validCsrf) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Office tracking is unavailable for this account. Refresh the page.']);
    } elseif (!$id || !in_array($_POST['office_waiting'], ['0', '1'], true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid booking or checkbox value.']);
    } else {
        try {
            $saved = setTokenInOffice($pdo, $id, $_POST['office_waiting'] === '1');
            if (!$saved) {
                http_response_code(409);
            }
            echo json_encode(['success' => $saved, 'message' => $saved ? 'Saved.' : 'This booking changed. Refresh the list to see its current status.']);
        } catch (PDOException $e) {
            error_log('Save office status: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Unable to save the office status.']);
        }
    }
    exit;
}

if (!$officeSettingsPost && $isSettingsPost && isset($_POST['silent_call_enabled'])) {
    $value = $_POST['silent_call_enabled'];
    if (!$canEditSilentCall || !$validCsrf) {
        http_response_code(403);
        $silentCallMessage = 'Unable to save Silent Call. Refresh the page and try again.';
    } elseif (!in_array($value, ['0', '1'], true)) {
        http_response_code(400);
        $silentCallMessage = 'Choose On or Off for Silent Call.';
    } else {
        try {
            saveTokenSilentCallEnabled($pdo, $value === '1');
            $_SESSION['token_silent_call_message'] = 'Silent Call is now ' . ($value === '1' ? 'on.' : 'off.');
            header('Location: booked-tokens.php#silentCallSettings', true, 303);
            exit;
        } catch (PDOException $e) {
            error_log('Unable to save Silent Call: ' . $e->getMessage());
            $silentCallMessage = 'Unable to save the Silent Call setting.';
        }
    }
} elseif (!$officeSettingsPost && $isSettingsPost) {
    $enabled = $_POST['reminders_enabled'] ?? '';
    $timeSource = $_POST['reminder_time_source'] ?? '';
    $startScope = $_POST['reminder_start_scope'] ?? '';
    $startLimit = filter_var($_POST['reminder_start_limit'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    if (!$canEditReminders || !$validCsrf) {
        http_response_code(403);
        $settingsMessage = 'The form expired. Refresh the page and try again.';
    } elseif (!in_array($enabled, ['0', '1'], true) || !in_array($timeSource, ['queue', 'printed'], true)) {
        http_response_code(400);
        $settingsMessage = 'Choose a reminder status and time source.';
    } elseif (!in_array($startScope, ['all', 'limited'], true) || ($enabled === '1' && $startScope === 'limited' && $startLimit === false)) {
        http_response_code(400);
        $settingsMessage = 'Choose which token holders to remind. For a limited send, enter a positive whole number.';
    } else {
        try {
            if ($startLimit === false) {
                $startLimit = getTokenReminderSettings($pdo)['start_limit'];
            }
            saveTokenReminderSettings($pdo, $enabled === '1', $timeSource, $startScope, $startLimit);
            $_SESSION['token_reminder_settings_message'] = 'WhatsApp reminder settings saved.';
            header('Location: booked-tokens.php#reminderSettings', true, 303);
            exit;
        } catch (PDOException $e) {
            error_log('Unable to save token reminder settings: ' . $e->getMessage());
            $settingsMessage = 'Unable to save WhatsApp reminder settings.';
        }
    }
}

try {
    $reminderSettings = getTokenReminderSettings($pdo);
} catch (PDOException $e) {
    error_log('Unable to load token reminder settings: ' . $e->getMessage());
    $reminderSettings = ['enabled' => false, 'time_source' => 'queue', 'start_scope' => 'all', 'start_limit' => TOKEN_REMINDER_DEFAULT_LIMIT];
    $settingsMessage = 'Unable to load WhatsApp reminder settings.';
}

try {
    $silentCallEnabled = tokenSilentCallEnabled($pdo);
} catch (PDOException $e) {
    error_log('Unable to load Silent Call: ' . $e->getMessage());
    $silentCallEnabled = true;
    $canEditSilentCall = false;
    $silentCallMessage = 'Unable to load the Silent Call setting. Refresh the page and try again.';
}

// Utility function for time formatting
if (!function_exists('minsToTime')) {
    function minsToTime($mins) {
        $h = floor($mins / 60);
        $m = $mins % 60;
        $ampm = $h >= 12 ? 'PM' : 'AM';
        $h12 = $h % 12;
        if ($h12 == 0) $h12 = 12;
        return sprintf('%02d:%02d %s', $h12, $m, $ampm);
    }
}

if (!function_exists('formatTime12')) {
    function formatTime12($time) {
        if ($time === null || $time === '') {
            return '';
        }
        $dt = DateTime::createFromFormat('H:i:s', $time);
        if (!$dt) {
            $dt = DateTime::createFromFormat('H:i', $time);
        }
        return $dt ? $dt->format('g:i A') : $time;
    }
}

// Fetch all booked tokens
$bookings = $pdo->query("SELECT * FROM token_bookings ORDER BY token_date DESC, token_no ASC")->fetchAll(PDO::FETCH_ASSOC);

// Show only today/future dates; past dates only if not completed
$today = date('Y-m-d');
$bookings = array_values(array_filter($bookings, function($b) use ($today) {
    $date = $b['token_date'] ?? '';
    if ($date >= $today) {
        return true;
    }
    $status = strtolower(trim((string)($b['status'] ?? '')));
    return $status !== 'completed';
}));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Booked Tokens</title>
    <style>
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: #f7f7fa;
            margin: 0;
            padding: 24px 0 32px 0;
            color: #2b2b2b;
        }
        .admin-container {
            max-width: 1400px;
            margin: 0 auto;
            padding: 0 12px 24px 12px;
        }
        .page-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            background: #fff;
            border-radius: 14px;
            box-shadow: 0 2px 12px #e0bebe22;
            padding: 16px 18px;
            margin-bottom: 18px;
        }
        .page-header h2 {
            margin: 0;
            font-size: 1.4em;
            color: #800000;
            letter-spacing: 0.3px;
        }
        .filter-bar {
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .header-actions {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .action-link {
            display: inline-block;
            padding: 8px 14px;
            border-radius: 8px;
            background: #800000;
            color: #fff;
            text-decoration: none;
            font-weight: 600;
            font-size: 0.95em;
        }
        button.action-link {
            border: none;
            cursor: pointer;
            font-family: inherit;
        }
        .action-link:hover {
            background: #600000;
        }
        .action-link.danger-action {
            background: #c00;
        }
        .action-link.danger-action:hover {
            background: #990000;
        }
        .filter-bar label {
            font-size: 1em;
            color: #444;
        }
        #cityFilter, .reminder-settings select {
            padding: 8px 12px;
            border-radius: 6px;
            border: 1px solid #ddd;
            min-width: 180px;
            background: #fff;
            font-size: 1em;
        }
        .reminder-settings input[type="number"] {
            padding: 8px 12px;
            border-radius: 6px;
            border: 1px solid #ddd;
            width: 9em;
            font-size: 1em;
        }
        .booking-table-group {
            margin-bottom: 18px;
            background: #fff;
            border-radius: 14px;
            box-shadow: 0 2px 12px #e0bebe22;
            padding: 14px;
        }
        .group-title {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 10px;
        }
        .group-title h3 {
            margin: 0;
            color: #800000;
            font-size: 1.1em;
        }
        .reminder-settings {
            display: flex;
            flex-wrap: wrap;
            align-items: end;
            gap: 12px;
        }
        .reminder-settings label {
            display: block;
            margin-bottom: 4px;
            font-weight: 600;
        }
        .reminder-settings-message {
            margin: 10px 0 0;
        }
        .silent-call-settings {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }
        .silent-call-settings .group-title {
            flex: 1 1 360px;
            display: block;
            margin: 0;
        }
        .silent-call-settings p {
            margin: 4px 0 0;
            font-size: 0.92em;
            color: #555;
        }
        .silent-call-settings label {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-weight: 600;
        }
        .silent-call-settings input { accent-color: #800000; }
        .office-settings select, .office-tools button {
            font: inherit;
            border: 1px solid #decaca;
            border-radius: 7px;
            background: #fff;
            padding: 7px 10px;
            color: #582323;
        }
        .office-tools {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 6px;
            margin: 0 0 10px;
            font-size: .88em;
        }
        .office-tools button { cursor: pointer; font-weight: 600; }
        .office-tools button[aria-pressed="true"] { background: #800000; border-color: #800000; color: white; }
        .office-tools .office-refresh { margin-left: auto; }
        .office-tools .office-hint { color: #655858; margin: 0 4px; }
        .office-check { display: inline-flex; gap: 5px; align-items: center; min-height: 28px; cursor: pointer; }
        .office-check input { width: 19px; height: 19px; accent-color: #217a35; margin: 0; cursor: pointer; }
        .office-check input:disabled { cursor: default; }
        .office-check span { font-size: .9em; color: #88470a; }
        .office-check input:checked + span { color: #176b33; font-weight: 600; }
        .office-phone { color: #0056b3; text-underline-offset: 2px; }
        .office-empty { margin: 12px 0; color: #655858; }
        .group-meta {
            color: #6b5b00;
            font-weight: 600;
            font-size: 0.95em;
        }
        .start-btn {
            display: inline-block;
            padding: 8px 16px;
            border-radius: 8px;
            background: #1a8917;
            color: #fff;
            font-weight: 600;
            font-size: 0.95em;
            border: none;
            cursor: pointer;
            transition: background 0.3s;
        }
        .start-btn:hover {
            background: #158910;
        }
        .start-btn:disabled {
            background: #888;
            cursor: not-allowed;
        }
        .table-wrap {
            overflow-x: auto;
        }
        .bookedTokensTable {
            width: 100%;
            border-collapse: collapse;
            background: #fff;
            border-radius: 12px;
            overflow: hidden;
            table-layout: auto;
            font-size: 0.9em;
        }
        .bookedTokensTable th, .bookedTokensTable td {
            padding: 8px 6px;
            border-bottom: 1px solid #f3caca;
            text-align: left;
            white-space: nowrap;
        }
        .bookedTokensTable th {
            background: #f9eaea;
            color: #800000;
            font-size: 0.92em;
            font-weight: 600;
        }
        .bookedTokensTable tbody tr:nth-child(even) td {
            background: #fcf7f7;
        }
        .bookedTokensTable tbody tr:hover td {
            background: #fff0d6;
        }
        .bookedTokensTable td.token-no {
            font-weight: 700;
            color: #800000;
        }
        .call-btn, .present-btn, .complete-btn, .revert-btn, .skip-btn, .unskip-btn, .delete-btn {
            font-size: 0.95em;
            padding: 4px 10px;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            margin-right: 6px;
        }
        .call-btn { background: #9a5700; color: #fff; }
        .present-btn, .complete-btn { background: #217a35; color: #fff; }
        .revert-btn { background: #5a295f; color: #fff; }
        .skip-btn { background: #ffe08a; color: #522e09; }
        .unskip-btn { background: #c5efe6; color: #124641; box-shadow: inset 0 0 0 1px #6ab2a4; }
        .delete-btn { background: #c00; color: #fff; margin-right: 0; }
        .called-row td {
            background: #fff4cf !important;
        }
        .called-badge {
            display: inline-block;
            margin-left: 6px;
            padding: 2px 7px;
            border-radius: 999px;
            background: #fff0bd;
            color: #7c4b00;
            font-size: 0.78em;
            font-weight: 700;
        }
        @media (max-width: 800px) {
            .bookedTokensTable { font-size: 0.88em; }
            .page-header { padding: 14px; }
        }
        @media (max-width: 600px) {
            .page-header { flex-direction: column; align-items: flex-start; }
            #cityFilter { width: 100%; }
            body { padding: 12px 0 20px 0; }
            .admin-container { padding: 0 8px 18px 8px; }
            .page-header h2 { font-size: 1.1em; }
            .header-actions { width: 100%; }
            .action-link { width: 100%; text-align: center; }
            .filter-bar { width: 100%; flex-wrap: wrap; }
        }
    </style>
</head>
<body>
    <?php include __DIR__ . '/../includes/top-menu.php'; ?>
    
    <div class="admin-container">
        <div class="page-header">
            <h2>All Booked Token Details</h2>
            <div class="header-actions">
                <?php if (vs_admin_can_access_route($reminderUserId, 'token-management/completed-tokens.php', 'view')): ?>
                    <a class="action-link" href="completed-tokens.php">Completed Tokens</a>
                <?php endif; ?>
                <?php if ($canDeleteOldBookings): ?><button type="button" class="action-link danger-action" id="deletePreviousBookingsBtn">Delete Previous Records</button><?php endif; ?>
                <div class="filter-bar">
                    <label for="cityFilter">Filter by City:</label>
                    <select id="cityFilter">
                        <option value="solapur" selected>Solapur</option>
                        <option value="">All</option>
                        <?php
                        // Collect unique cities from bookings
                        $cities = array_unique(array_map(function($b) { return strtolower(trim($b['location'])); }, $bookings));
                        foreach ($cities as $city) {
                            if ($city !== 'solapur') {
                                echo '<option value="' . htmlspecialchars($city) . '">' . htmlspecialchars(ucfirst($city)) . '</option>';
                            }
                        }
                        ?>
                    </select>
                </div>
            </div>
        </div>
        <div id="bookedTokenGroups">
    <?php
    // Group bookings by date
    $grouped = [];
    foreach ($bookings as $b) {
        $grouped[$b['token_date']][] = $b;
    }

    // Sort all dates ascending (oldest to newest)
    $finalDates = array_keys($grouped);
    sort($finalDates);

    // Fetch total tokens for each date/location
    $tokenTotals = [];
    $stmt = $pdo->prepare("SELECT token_date, location, total_tokens FROM token_management");
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $tokenTotals[$row['token_date']][strtolower(trim($row['location']))] = $row['total_tokens'];
    }

    foreach ($finalDates as $date):
        $bookingsForDate = $grouped[$date];
        $dayName = date('l', strtotime($date));
        $marathiDays = [
            'Sunday' => 'रविवार',
            'Monday' => 'सोमवार',
            'Tuesday' => 'मंगळवार',
            'Wednesday' => 'बुधवार',
            'Thursday' => 'गुरुवार',
            'Friday' => 'शुक्रवार',
            'Saturday' => 'शनिवार'
        ];
        $marathiDay = $marathiDays[$dayName] ?? '';
        // Group by city for filter
        $cityGroups = [];
        foreach ($bookingsForDate as $b) {
            $cityGroups[strtolower(trim($b['location']))][] = $b;
        }
        foreach ($cityGroups as $city => $cityBookings):
            // Sort bookings by token_no ascending
            usort($cityBookings, function($a, $b) {
                return $a['token_no'] - $b['token_no'];
            });
            $perTokenLabel = '-';
            $slotInfoStmt = $pdo->prepare("SELECT from_time, to_time, total_tokens FROM token_management WHERE token_date = ? AND LOWER(TRIM(location)) = LOWER(TRIM(?)) LIMIT 1");
            $slotInfoStmt->execute([$date, $city]);
            $slotInfo = $slotInfoStmt->fetch(PDO::FETCH_ASSOC);
            if ($slotInfo && $slotInfo['from_time'] && $slotInfo['to_time'] && (int)$slotInfo['total_tokens'] > 0) {
                $fromParts = explode(':', $slotInfo['from_time']);
                $toParts = explode(':', $slotInfo['to_time']);
                if (count($fromParts) >= 2 && count($toParts) >= 2) {
                    $fromMins = intval($fromParts[0]) * 60 + intval($fromParts[1]);
                    $toMins = intval($toParts[0]) * 60 + intval($toParts[1]);
                    $diffMins = $toMins - $fromMins;
                    if ($diffMins > 0) {
                        $perMins = floor($diffMins / (int)$slotInfo['total_tokens']);
                        if ($perMins > 0) {
                            $hours = floor($perMins / 60);
                            $mins = $perMins % 60;
                            $perTokenLabel = ($hours ? $hours . 'h ' : '') . $mins . 'm';
                        }
                    }
                }
            }
    ?>
    <div class="booking-table-group" data-city="<?= htmlspecialchars($city) ?>" data-date="<?= htmlspecialchars($date) ?>">
        <div class="group-title">
            <h3>
                <?= htmlspecialchars($date) ?>
                <?php if ($marathiDay !== ''): ?>
                    (<?= htmlspecialchars($marathiDay) ?>)
                <?php endif; ?>
                - <?= htmlspecialchars(ucfirst($city)) ?>
            </h3>
            <div class="group-meta">Total Tokens: <?= isset($tokenTotals[$date][$city]) ? $tokenTotals[$date][$city] : '-' ?> | Booked Tokens: <?= count($cityBookings) ?> | Per Token: <?= htmlspecialchars($perTokenLabel) ?></div>
            <?php if ($date === $today && $canSendReminders): ?>
                <?php
                $hasRecipients = (bool) array_filter($cityBookings, 'isTokenStartReminderRecipient');
                $canSendReminder = $reminderSettings['enabled'] && $hasRecipients;
                $sendReminderLabel = $reminderSettings['enabled'] ? ($hasRecipients ? 'Send Reminder' : 'No Waiting Tokens With Mobile Numbers') : 'Reminders Off';
                ?>
                <button type="button" class="start-btn" data-date="<?= htmlspecialchars($date) ?>" data-city="<?= htmlspecialchars($city) ?>" <?= $canSendReminder ? '' : 'disabled' ?>><?= $sendReminderLabel ?></button>
            <?php endif; ?>
        </div>
        <?php if ($showOffice): ?>
        <div class="office-tools" role="group" aria-label="Office waiting list for <?= htmlspecialchars($city . ' ' . $date) ?>">
            <button type="button" data-office-filter="all" aria-pressed="true">All (<?= count($cityBookings) ?>)</button>
            <button type="button" data-office-filter="waiting" aria-pressed="false">Waiting (<span data-count="waiting"></span>)</button>
            <button type="button" data-office-filter="phone" aria-pressed="false">To phone (<span data-count="phone"></span>)</button>
            <span class="office-hint">To phone includes unchecked, unfinished bookings, even if skipped.</span>
            <button type="button" class="office-refresh">Refresh list</button>
        </div>
        <p class="office-empty" hidden>No bookings match this filter.</p>
        <?php endif; ?>
        <div class="table-wrap">
        <table class="bookedTokensTable">
            <thead>
                <tr>
                    <th>Token No</th>
                    <?php if ($showOffice): ?><th scope="col">In office</th><?php endif; ?>
                    <th>Location</th>
                    <th>Name</th>
                    <th>Mobile</th>
                    <th>Service Time</th>
                    <th>Time Slot</th>
                    <th>Revised Time Slot</th>
                    <th>Delayed By</th>
                    <th>Action</th>
                    <th>Created At</th>
                </tr>
            </thead>
            <tbody>
                <?php $rowIndex = 0; foreach ($cityBookings as $b): ?>
                <?php
                $bookingStatus = strtolower(trim((string)($b['status'] ?? '')));
                $silentCall = isSilentTokenCall($b, $silentCallEnabled);
                ?>
                <tr class="<?= $bookingStatus === 'called' ? 'called-row' : '' ?>">
                    <td class="token-no"><?= htmlspecialchars($b['token_no']) ?><?php if ($bookingStatus === 'called'): ?><span class="called-badge"><?= $silentCall ? 'Called silently' : 'Called' ?></span><?php endif; ?></td>
                    <?php if ($showOffice): ?>
                    <td>
                        <?php if ($bookingStatus === 'completed'): ?>
                            Completed
                        <?php else: ?>
                            <label class="office-check">
                                <input type="checkbox" data-office-id="<?= (int) $b['id'] ?>" autocomplete="off"
                                    aria-label="In office, token <?= htmlspecialchars($b['token_no'] . ', ' . $b['name']) ?>"
                                    <?= !empty($b['in_office']) ? 'checked' : '' ?> <?= $canTickOffice ? '' : 'disabled' ?>>
                                <span><?= $b['in_office'] === null ? '' : ($b['in_office'] ? 'Waiting' : 'Left') ?></span>
                            </label>
                        <?php endif; ?>
                    </td>
                    <?php endif; ?>
                    <td><?= htmlspecialchars($b['location']) ?></td>
                    <td>
                        <a href="../cif/index.php?prefill_name=<?= rawurlencode($b['name']) ?>" style="color:#0056b3;text-decoration:underline;">
                            <?= htmlspecialchars($b['name']) ?>
                        </a>
                    </td>
                    <?php $mobileDisplay = vs_format_mobile_for_display($b['mobile'] ?? ''); ?>
                    <td>
                        <?php if ($showOffice && preg_match('/^\+[0-9]{8,15}$/D', $mobileDisplay)): ?>
                            <a class="office-phone" href="tel:<?= htmlspecialchars($mobileDisplay) ?>"><?= htmlspecialchars($mobileDisplay) ?></a>
                        <?php else: ?>
                            <?= htmlspecialchars($mobileDisplay) ?>
                        <?php endif; ?>
                    </td>
                    <td><?= htmlspecialchars(formatTime12($b['service_time'])) ?></td>
                    <td>
                        <?php
                        // Calculate time slot window based on row index
                        $slot = null;
                        $row = $pdo->prepare("SELECT from_time, to_time, total_tokens FROM token_management WHERE token_date = ? AND LOWER(TRIM(location)) = LOWER(TRIM(?)) LIMIT 1");
                        $row->execute([$b['token_date'], $b['location']]);
                        $slot = $row->fetch(PDO::FETCH_ASSOC);
                        $slotText = '-';
                        $highlight = false;
                        $perMinsCalc = 0;
                        $slotStartMins = null;
                        if ($slot && $slot['from_time'] && $slot['to_time'] && $slot['total_tokens'] > 0) {
                            $fromParts = explode(':', $slot['from_time']);
                            $toParts = explode(':', $slot['to_time']);
                            if (count($fromParts) >= 2 && count($toParts) >= 2) {
                                $fromMins = intval($fromParts[0]) * 60 + intval($fromParts[1]);
                                $toMins = intval($toParts[0]) * 60 + intval($toParts[1]);
                                $diffMins = $toMins - $fromMins;
                                if ($diffMins > 0) {
                                    $perMinsCalc = floor($diffMins / $slot['total_tokens']);
                                    $startMins = $fromMins + ($rowIndex) * $perMinsCalc;
                                    $endMins = $fromMins + ($rowIndex + 1) * $perMinsCalc;
                                    $slotStartMins = $startMins;
                                    $slotText = minsToTime($startMins) . ' - ' . minsToTime($endMins);
                                    // Highlight if current time is within slot and date is today
                                    $today = date('Y-m-d');
                                    if ($b['token_date'] === $today) {
                                        $now = time();
                                        $slotStartTimestamp = strtotime($b['token_date'] . sprintf(' %02d:%02d:00', floor($startMins/60), $startMins%60));
                                        $slotEndTimestamp = strtotime($b['token_date'] . sprintf(' %02d:%02d:00', floor($endMins/60), $endMins%60));
                                        if ($now >= $slotStartTimestamp && $now < $slotEndTimestamp) {
                                            $highlight = true;
                                        }
                                    }
                                }
                            }
                        }
                        if ($highlight) {
                            echo '<span style="color:#fff;background:#1a8917;padding:2px 8px;border-radius:4px;">' . htmlspecialchars($slotText) . '</span>';
                        } else {
                            echo htmlspecialchars($slotText);
                        }
                        ?>
                    </td>
                    <td>
                        <?php
                        $revisedText = '-';
                        $revisedStartMins = null;
                        if ($perMinsCalc > 0) {
                            $nowMins = ((int)date('G')) * 60 + (int)date('i');
                            $revStart = $nowMins + ($rowIndex * $perMinsCalc);
                            $revEnd = $nowMins + (($rowIndex + 1) * $perMinsCalc);
                            $revisedStartMins = $revStart;
                            $revisedText = minsToTime($revStart) . ' - ' . minsToTime($revEnd);
                        }
                        echo htmlspecialchars($revisedText);
                        ?>
                    </td>
                    <td>
                        <?php
                        $delayText = '-';
                        if ($slotStartMins !== null && $revisedStartMins !== null) {
                            $delayMins = $revisedStartMins - $slotStartMins;
                            if ($delayMins > 0) {
                                $hours = floor($delayMins / 60);
                                $mins = $delayMins % 60;
                                $delayText = ($hours ? $hours . 'h ' : '') . $mins . 'm late';
                            } elseif ($delayMins < 0) {
                                $earlyMins = abs($delayMins);
                                $hours = floor($earlyMins / 60);
                                $mins = $earlyMins % 60;
                                $delayText = 'Early by ' . ($hours ? $hours . 'h ' : '') . $mins . 'm';
                            } else {
                                $delayText = 'On time';
                            }
                        }
                        if (strpos($delayText, 'late') !== false) {
                            echo '<span style="color:#c00;font-weight:bold;">' . htmlspecialchars($delayText) . '</span>';
                        } else {
                            echo htmlspecialchars($delayText);
                        }
                        ?>
                    </td>
                    <td>
                        <?php if ($bookingStatus === 'completed'): ?>
                            <?php if ($canRevertBooking): ?><button class="revert-btn" data-booking-id="<?= htmlspecialchars($b['id']) ?>">Revert</button><?php endif; ?>
                        <?php elseif ($bookingStatus === 'skip'): ?>
                            <?php if ($canUnskipBooking): ?><button class="unskip-btn" data-booking-id="<?= htmlspecialchars($b['id']) ?>">Unskip</button><?php endif; ?>
                        <?php elseif ($bookingStatus === 'called'): ?>
                            <?php if ($canCompleteBooking): ?><button class="present-btn" data-booking-id="<?= htmlspecialchars($b['id']) ?>">Present</button><?php endif; ?>
                            <?php if ($canSkipBooking): ?><button class="skip-btn" data-booking-id="<?= htmlspecialchars($b['id']) ?>">Skip</button><?php endif; ?>
                        <?php else: ?>
                            <?php if ($canCallBooking): ?>
                                <button class="call-btn" data-booking-id="<?= htmlspecialchars($b['id']) ?>" data-silent="<?= (int) $silentCall ?>"
                                    <?= $silentCall ? 'title="Call without changing the TV display or ringing the bell"' : '' ?>><?= $silentCall ? 'Silent Call' : 'Call' ?></button>
                            <?php endif; ?>
                            <?php if ($canSkipBooking): ?><button class="skip-btn" data-booking-id="<?= htmlspecialchars($b['id']) ?>">Skip</button><?php endif; ?>
                        <?php endif; ?>
                        <?php if ($canDeleteBooking): ?><button class="delete-btn" data-booking-id="<?= htmlspecialchars($b['id']) ?>">Delete</button><?php endif; ?>
                    </td>
                    <td><?= htmlspecialchars($b['created_at']) ?></td>
                </tr>
                <?php $rowIndex++; endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>
    <?php endforeach; endforeach; ?>
        </div>

        <?php if ($isOfficeAdmin): ?>
        <section id="officeSettings" class="booking-table-group" aria-labelledby="officeTitle">
            <?php if ($officeSettings !== null): ?>
            <form method="post" action="booked-tokens.php" class="silent-call-settings office-settings" aria-labelledby="officeTitle">
                <div class="group-title">
                    <h3 id="officeTitle">Office waiting list</h3>
                    <p>Tick people when they arrive. Untick them if they leave. Turning this off hides the column and keeps saved ticks.</p>
                </div>
                <label><input type="radio" name="office_enabled" value="1" <?= $officeSettings['enabled'] ? 'checked' : '' ?>> On</label>
                <label><input type="radio" name="office_enabled" value="0" <?= !$officeSettings['enabled'] ? 'checked' : '' ?>> Off</label>
                <label>Show to
                    <select name="office_audience">
                        <?php foreach (TOKEN_OFFICE_AUDIENCES as $value => $label): ?>
                            <option value="<?= $value ?>" <?= $officeSettings['audience'] === $value ? 'selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['token_reminder_settings_csrf']) ?>">
                <button type="submit" class="action-link">Save Office Settings</button>
            </form>
            <?php endif; ?>
            <?php if ($officeMessage !== ''): ?>
                <p class="reminder-settings-message" role="status"><?= htmlspecialchars($officeMessage) ?></p>
            <?php endif; ?>
        </section>
        <?php endif; ?>
        <section id="silentCallSettings" class="booking-table-group" aria-labelledby="silentCallTitle">
            <form method="post" action="booked-tokens.php" class="silent-call-settings" aria-labelledby="silentCallTitle" aria-describedby="silentCallHelp">
                <div class="group-title">
                    <h3 id="silentCallTitle">Automatic Silent Call</h3>
                    <p id="silentCallHelp">When on, calling a skipped token after the queue has moved ahead keeps the TV unchanged and skips the bell. Applies to new calls in all cities.</p>
                </div>
                <label><input type="radio" name="silent_call_enabled" value="1" <?= $silentCallEnabled ? 'checked' : '' ?> <?= $canEditSilentCall ? '' : 'disabled' ?>> On</label>
                <label><input type="radio" name="silent_call_enabled" value="0" <?= !$silentCallEnabled ? 'checked' : '' ?> <?= $canEditSilentCall ? '' : 'disabled' ?>> Off</label>
                <?php if ($canEditSilentCall): ?>
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['token_reminder_settings_csrf']) ?>">
                    <button type="submit" class="action-link">Save Silent Call</button>
                <?php endif; ?>
            </form>
            <?php if ($silentCallMessage !== ''): ?>
                <p class="reminder-settings-message" role="status"><?= htmlspecialchars($silentCallMessage) ?></p>
            <?php endif; ?>
        </section>
        <section id="reminderSettings" class="booking-table-group" aria-labelledby="reminderSettingsTitle">
            <div class="group-title">
                <h3 id="reminderSettingsTitle">WhatsApp Reminder Settings</h3>
            </div>
            <form method="post" action="booked-tokens.php" class="reminder-settings">
                <div>
                    <label for="remindersEnabled">Send WhatsApp reminders</label>
                    <select id="remindersEnabled" name="reminders_enabled" <?= $canEditReminders ? '' : 'disabled' ?>>
                        <option value="1" <?= $reminderSettings['enabled'] ? 'selected' : '' ?>>On</option>
                        <option value="0" <?= !$reminderSettings['enabled'] ? 'selected' : '' ?>>Off</option>
                    </select>
                </div>
                <div id="reminderTimeSetting" <?= $reminderSettings['enabled'] ? '' : 'hidden' ?>>
                    <label for="reminderTimeSource">Time shown in reminders</label>
                    <select id="reminderTimeSource" name="reminder_time_source" <?= $canEditReminders ? '' : 'disabled' ?>>
                        <option value="queue" <?= $reminderSettings['time_source'] === 'queue' ? 'selected' : '' ?>>AS PER QUEUE</option>
                        <option value="printed" <?= $reminderSettings['time_source'] === 'printed' ? 'selected' : '' ?>>AS PER TOKEN PRINTED TIME</option>
                    </select>
                </div>
                <div id="reminderScopeSetting" <?= $reminderSettings['enabled'] ? '' : 'hidden' ?>>
                    <label for="reminderStartScope">Send Reminder recipients</label>
                    <select id="reminderStartScope" name="reminder_start_scope" <?= $canEditReminders ? '' : 'disabled' ?>>
                        <option value="all" <?= $reminderSettings['start_scope'] === 'all' ? 'selected' : '' ?>>All waiting token holders</option>
                        <option value="limited" <?= $reminderSettings['start_scope'] === 'limited' ? 'selected' : '' ?>>First few waiting token holders</option>
                    </select>
                </div>
                <div id="reminderLimitSetting" <?= $reminderSettings['enabled'] && $reminderSettings['start_scope'] === 'limited' ? '' : 'hidden' ?>>
                    <label for="reminderStartLimit">Number of token holders</label>
                    <input type="number" id="reminderStartLimit" name="reminder_start_limit" min="1" step="1"
                        value="<?= $reminderSettings['start_limit'] ?>"
                        <?= $canEditReminders && $reminderSettings['enabled'] && $reminderSettings['start_scope'] === 'limited' ? 'required' : 'disabled' ?>>
                </div>
                <?php if ($canEditReminders): ?>
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['token_reminder_settings_csrf']) ?>">
                    <button type="submit" class="action-link">Save Reminder Settings</button>
                <?php endif; ?>
            </form>
            <?php if ($settingsMessage !== ''): ?>
                <p class="reminder-settings-message" role="status"><?= htmlspecialchars($settingsMessage) ?></p>
            <?php endif; ?>
        </section>
    </div>

    <script>
    (function() {
        var cityStorageKey = 'bookedTokensCityFilter';
        var cityFilterDropdown = document.getElementById('cityFilter');
        var tokenGroups = document.getElementById('bookedTokenGroups');
        var remindersEnabled = document.getElementById('remindersEnabled');
        var reminderTimeSetting = document.getElementById('reminderTimeSetting');
        var reminderScopeSetting = document.getElementById('reminderScopeSetting');
        var reminderScope = document.getElementById('reminderStartScope');
        var reminderLimitSetting = document.getElementById('reminderLimitSetting');
        var reminderLimit = document.getElementById('reminderStartLimit');
        var reminderCsrf = <?= json_encode($_SESSION['token_reminder_settings_csrf'] ?? '') ?>;
        var isRefreshing = false;
        var sendingReminders = false;
        var officeFilters = new Map();

        function updateOfficeList(group, filter) {
            var key = group.dataset.date + '/' + group.dataset.city;
            if (filter) officeFilters.set(key, filter);
            filter = officeFilters.get(key) || 'all';
            var counts = {waiting: 0, phone: 0};
            group.querySelectorAll('tbody tr').forEach(function(row) {
                var checkbox = row.querySelector('[data-office-id]');
                var state = checkbox ? (checkbox.checked ? 'waiting' : 'phone') : 'completed';
                if (checkbox) counts[state]++;
                row.hidden = filter !== 'all' && state !== filter;
            });
            group.querySelectorAll('[data-office-filter]').forEach(function(button) {
                button.setAttribute('aria-pressed', String(button.dataset.officeFilter === filter));
            });
            group.querySelectorAll('[data-count]').forEach(function(label) {
                label.textContent = counts[label.dataset.count];
            });
            group.querySelector('.office-empty').hidden = filter === 'all' || counts[filter] > 0;
        }

        function updateOfficeLists() {
            tokenGroups.querySelectorAll('.office-tools').forEach(function(tools) {
                updateOfficeList(tools.closest('.booking-table-group'));
            });
        }

        tokenGroups.addEventListener('click', function(event) {
            var button = event.target.closest('[data-office-filter], .office-refresh');
            if (!button) return;
            if (button.dataset.officeFilter) {
                updateOfficeList(button.closest('.booking-table-group'), button.dataset.officeFilter);
            } else {
                setButtonBusy(button, true, 'Refreshing...');
                refreshBookedTokens().catch(function(error) {
                    alert(error.message);
                }).finally(function() { setButtonBusy(button, false); });
            }
        });

        tokenGroups.addEventListener('change', async function(event) {
            var box = event.target;
            if (!box.matches('[data-office-id]')) return;
            var waiting = box.checked;
            box.disabled = true;
            try {
                var response = await fetch('booked-tokens.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {'Accept': 'application/json'},
                    body: new URLSearchParams({
                        booking_id: box.dataset.officeId,
                        office_waiting: waiting ? '1' : '0',
                        csrf_token: reminderCsrf
                    })
                });
                var result = await response.json().catch(function() { return null; });
                if (!response.ok || !result || !result.success) {
                    throw new Error((result && result.message) || 'Could not save the office status. Refresh the list.');
                }
                if (!box.isConnected) {
                    await refreshBookedTokens();
                    return;
                }
                box.nextElementSibling.textContent = waiting ? 'Waiting' : 'Left';
                updateOfficeList(box.closest('.booking-table-group'));
            } catch (error) {
                box.checked = !waiting;
                alert(error.message);
                refreshBookedTokens().catch(function() {});
            } finally {
                box.disabled = false;
            }
        });

        function updateReminderSettings() {
            var enabled = remindersEnabled.value === '1';
            var showLimit = enabled && reminderScope.value === 'limited';
            reminderTimeSetting.hidden = reminderScopeSetting.hidden = !enabled;
            reminderLimitSetting.hidden = !showLimit;
            reminderLimit.disabled = remindersEnabled.disabled || !showLimit;
            reminderLimit.required = showLimit;
        }

        remindersEnabled.addEventListener('change', updateReminderSettings);
        reminderScope.addEventListener('change', updateReminderSettings);

        function hasCityOption(city) {
            if (!cityFilterDropdown) return false;
            return Array.prototype.some.call(cityFilterDropdown.options, function(option) {
                return option.value === city;
            });
        }

        function resolveCity(preferredCity) {
            if (preferredCity !== undefined && hasCityOption(preferredCity)) {
                return preferredCity;
            }
            var savedCity = localStorage.getItem(cityStorageKey) || '';
            if (savedCity && hasCityOption(savedCity)) {
                return savedCity;
            }
            return hasCityOption('solapur') ? 'solapur' : '';
        }

        function filterByCity(city) {
            document.querySelectorAll('#bookedTokenGroups .booking-table-group').forEach(function(group) {
                group.style.display = (!city || group.getAttribute('data-city') === city) ? '' : 'none';
            });
        }

        function applyCityFilter(preferredCity) {
            if (!cityFilterDropdown) return;
            var city = resolveCity(preferredCity);
            cityFilterDropdown.value = city;
            localStorage.setItem(cityStorageKey, city);
            filterByCity(city);
        }

        function refreshBookedTokens(preferredCity) {
            if (isRefreshing || !tokenGroups) {
                return Promise.resolve();
            }
            isRefreshing = true;
            var city = preferredCity;
            if (city === undefined && cityFilterDropdown) {
                city = cityFilterDropdown.value;
            }
            var scrollY = window.scrollY;

            return fetch(window.location.href, {
                headers: {
                    'Accept': 'text/html',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                credentials: 'same-origin'
            })
                .then(function(res) { return res.text(); })
                .then(function(html) {
                    var parsed = new DOMParser().parseFromString(html, 'text/html');
                    var freshGroups = parsed.getElementById('bookedTokenGroups');
                    var freshCityFilter = parsed.getElementById('cityFilter');

                    if (!freshGroups) {
                        throw new Error('Unable to refresh token list.');
                    }

                    tokenGroups.innerHTML = freshGroups.innerHTML;
                    updateOfficeLists();
                    if (cityFilterDropdown && freshCityFilter) {
                        cityFilterDropdown.innerHTML = freshCityFilter.innerHTML;
                    }
                    applyCityFilter(city);
                    window.scrollTo({ top: scrollY, left: 0, behavior: 'auto' });
                })
                .finally(function() {
                    isRefreshing = false;
                });
        }

        function setButtonBusy(button, busy, busyText) {
            if (!button) return;
            if (busy) {
                button.dataset.originalText = button.textContent;
                button.disabled = true;
                if (busyText) {
                    button.textContent = busyText;
                }
            } else {
                button.disabled = false;
                if (button.dataset.originalText) {
                    button.textContent = button.dataset.originalText;
                    delete button.dataset.originalText;
                }
            }
        }

        function postAction(url, body, button, busyText, failureMessage, refreshCity) {
            setButtonBusy(button, true, busyText);
            return fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'Accept': 'application/json'
                },
                credentials: 'same-origin',
                body: body
            })
                .then(function(res) { return res.json(); })
                .then(function(data) {
                    if (!data.success) {
                        throw new Error(data.message || failureMessage);
                    }
                    return refreshBookedTokens(refreshCity).then(function() {
                        if (typeof window.VSRefreshTokenWidget === 'function') {
                            window.VSRefreshTokenWidget();
                        }
                        return data;
                    });
                })
                .catch(function(err) {
                    alert(err.message || failureMessage);
                    setButtonBusy(button, false);
                });
        }

        async function reminderRequest(fields) {
            fields.csrf_token = reminderCsrf;
            var response = await fetch('send-token-start-reminder.php', {
                method: 'POST',
                headers: {'Accept': 'application/json'},
                credentials: 'same-origin',
                body: new URLSearchParams(fields)
            });
            var data = await response.json().catch(function() { return null; });
            if (!response.ok || !data || !data.success) {
                throw new Error((data && data.message) || 'Unable to send WhatsApp reminders.');
            }
            return data;
        }

        async function sendStartReminders(button) {
            if (button.disabled || sendingReminders) return;
            var city = button.dataset.city;
            var date = button.dataset.date;
            if (!city || !date) return;
            sendingReminders = true;
            setButtonBusy(button, true, 'Checking recipients...');
            var sent = 0;
            var failed = 0;
            var skipped = 0;
            var started = false;
            try {
                var job = await reminderRequest({action: 'prepare', date: date, location: city});
                var group = job.scope === 'limited' ? 'the first ' + job.total : 'all ' + job.total;
                if (!confirm('Send WhatsApp reminders to ' + group + ' waiting token holder(s) in ' + city + '? Keep this page open until sending finishes.')) return;
                started = true;
                for (var i = 0; i < job.total; i++) {
                    button.textContent = 'Sending ' + (i + 1) + ' of ' + job.total + '...';
                    var delivery = await reminderRequest({action: 'send_next', job: job.job, index: i});
                    if (delivery.outcome === 'sent') sent++;
                    else if (delivery.outcome === 'skipped') skipped++;
                    else failed++;
                }
                alert('Reminders sent: ' + sent + '. Failed: ' + failed + '. Skipped: ' + skipped + '.');
                if (failed === 0 && skipped === 0) button.style.display = 'none';
            } catch (error) {
                var progress = started ? 'Confirmed sent: ' + sent + '. Failed: ' + failed + '. Skipped: ' + skipped + '. ' : '';
                alert(progress + error.message);
            } finally {
                sendingReminders = false;
                setButtonBusy(button, false);
            }
        }

        applyCityFilter();
        updateOfficeLists();

        if (cityFilterDropdown) {
            cityFilterDropdown.addEventListener('change', function() {
                localStorage.setItem(cityStorageKey, this.value);
                filterByCity(this.value);
            });
        }

        window.VSRefreshBookedTokensPage = function() {
            return refreshBookedTokens(cityFilterDropdown ? cityFilterDropdown.value : undefined);
        };

        document.addEventListener('click', function(event) {
            var button = event.target.closest('button');
            if (!button) return;

            if (button.id === 'deletePreviousBookingsBtn') {
                if (!confirm('Delete all booked tokens from previous days? Today\'s tokens will remain. This cannot be undone.')) return;
                postAction('delete-old-bookings.php', '', button, 'Deleting...', 'Failed to delete previous booked tokens.')
                    .then(function(data) {
                        if (data && data.success) {
                            alert((data.deleted_count || 0) + ' previous booked token record(s) deleted.');
                        }
                    });
                return;
            }

            if (button.classList.contains('start-btn')) {
                sendStartReminders(button);
                return;
            }

            var bookingId = button.getAttribute('data-booking-id');
            if (!bookingId) return;

            if (button.classList.contains('delete-btn')) {
                if (!confirm('Are you sure you want to delete this booking?')) return;
                postAction('delete-booking.php', 'id=' + encodeURIComponent(bookingId), button, 'Deleting...', 'Failed to delete booking.');
                return;
            }

            if (button.classList.contains('call-btn')) {
                postAction('call-booking.php', 'id=' + encodeURIComponent(bookingId) + '&expected_silent=' + button.dataset.silent, button, 'Calling...', 'Failed to call booking.');
                return;
            }

            if (button.classList.contains('present-btn')) {
                postAction('complete-booking.php', 'id=' + encodeURIComponent(bookingId), button, 'Saving...', 'Failed to mark booking as present.');
                return;
            }

            if (button.classList.contains('revert-btn')) {
                postAction('revert-booking.php', 'id=' + encodeURIComponent(bookingId), button, 'Reverting...', 'Failed to revert booking status.');
                return;
            }

            if (button.classList.contains('skip-btn')) {
                postAction('skip-booking.php', 'id=' + encodeURIComponent(bookingId), button, 'Skipping...', 'Failed to skip booking.');
                return;
            }

            if (button.classList.contains('unskip-btn')) {
                postAction('skip-booking.php', 'id=' + encodeURIComponent(bookingId) + '&unskip=1', button, 'Saving...', 'Failed to unskip booking.');
            }
        });
    })();
    </script>
</body>
</html>

