<?php
require_once (is_file(__DIR__ . '/includes/permissions.php') ? __DIR__ . '/includes/permissions.php' : dirname(__DIR__) . '/includes/permissions.php');
$isSettingsPost = $_SERVER['REQUEST_METHOD'] === 'POST';
admin_enforce_mapped_permission($isSettingsPost ? 'edit' : 'auto');
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../helpers/token_reminders.php';

$reminderUserId = (int) $_SESSION['user_id'];
$canEditReminders = vs_admin_can_access_operation($reminderUserId, 'token-management/booked-tokens.php', 'settings');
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

if ($canEditReminders || $canSendReminders) {
    $_SESSION['token_reminder_settings_csrf'] ??= bin2hex(random_bytes(32));
}

if ($isSettingsPost) {
    $csrf = $_POST['csrf_token'] ?? '';
    $enabled = $_POST['reminders_enabled'] ?? '';
    $timeSource = $_POST['reminder_time_source'] ?? '';
    $startScope = $_POST['reminder_start_scope'] ?? '';
    $startLimit = filter_var($_POST['reminder_start_limit'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    if (!is_string($csrf) || !hash_equals($_SESSION['token_reminder_settings_csrf'], $csrf)) {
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
            header('Location: booked-tokens.php', true, 303);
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
                <a class="action-link" href="completed-tokens.php">Completed Tokens</a>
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
        <section class="booking-table-group" aria-labelledby="reminderSettingsTitle">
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

    <div class="admin-container" id="bookedTokenGroups">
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
    <div class="booking-table-group" data-city="<?= htmlspecialchars($city) ?>">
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
        <div class="table-wrap">
        <table class="bookedTokensTable">
            <thead>
                <tr>
                    <th>Token No</th>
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
                <?php $bookingStatus = strtolower(trim((string)($b['status'] ?? ''))); ?>
                <tr class="<?= $bookingStatus === 'called' ? 'called-row' : '' ?>">
                    <td class="token-no"><?= htmlspecialchars($b['token_no']) ?><?php if ($bookingStatus === 'called'): ?><span class="called-badge">Called</span><?php endif; ?></td>
                    <td><?= htmlspecialchars($b['location']) ?></td>
                    <td>
                        <a href="../cif/index.php?prefill_name=<?= rawurlencode($b['name']) ?>" style="color:#0056b3;text-decoration:underline;">
                            <?= htmlspecialchars($b['name']) ?>
                        </a>
                    </td>
                    <td><?= htmlspecialchars(vs_format_mobile_for_display($b['mobile'] ?? '')) ?></td>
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
                            <?php if ($canCallBooking): ?><button class="call-btn" data-booking-id="<?= htmlspecialchars($b['id']) ?>">Call</button><?php endif; ?>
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
            if (preferredCity && hasCityOption(preferredCity)) {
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
                postAction('call-booking.php', 'id=' + encodeURIComponent(bookingId), button, 'Calling...', 'Failed to call booking.');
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

