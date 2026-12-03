<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if ($argc !== 2 || !in_array($argv[1], ['--dry-run', '--send'], true)) {
    fwrite(STDERR, "Usage: php scripts/cif_birthday_whatsapp_cronjob.php --dry-run|--send\n");
    exit(1);
}

require_once __DIR__ . '/../helpers/send_whatsapp.php';
$send = $argv[1] === '--send';
$template = 'birthday_wish';
if ($send && (!getTemplateName($template) || WHATSAPP_TEST_MODE)) {
    fwrite(STDERR, "Birthday dispatch requires a configured AiSensy campaign and live WhatsApp mode.\n");
    exit(1);
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/cif_birthday_whatsapp.php';
require_once __DIR__ . '/../helpers/customer_directory.php';

try {
    $today = cifBirthdayToday();
    $date = $today->format('Y-m-d');
    $clients = cifClientsWithBirthday(loadCustomerDirectory($pdo), $today);
    $optIns = getCifBirthdayOptIns($pdo);
    $recipients = [];
    foreach ($clients as $client) {
        $phone = $client['whatsapp_number'];
        $name = trim(preg_replace('/\s+/u', ' ', (string) $client['name']) ?? '');
        if ($name !== '' && isset($optIns[$phone])) {
            $recipients[$phone][$name] = $name;
        }
    }

    printf("[%s IST] %d birthdays, %d opted-in WhatsApp number(s).\n", $date, count($clients), count($recipients));
    if (!$send || $recipients === []) {
        exit(0);
    }

    ensureCifBirthdayDispatchTable($pdo);
    $update = $pdo->prepare('UPDATE cif_birthday_whatsapp_dispatches SET status = ? WHERE wish_date = ? AND phone = ?');
    $accepted = 0;
    $failed = 0;
    $skipped = 0;
    foreach ($recipients as $phone => $names) {
        if ($date !== cifBirthdayToday()->format('Y-m-d')) {
            $skipped += count($recipients) - $accepted - $failed - $skipped;
            break;
        }
        if (!reserveCifBirthdayDispatch($pdo, $date, $phone)) {
            $skipped++;
            continue;
        }

        try {
            $result = sendWhatsAppMessage($phone, $template, ['name' => implode(' and ', $names)]);
            $success = !empty($result['success']);
        } catch (Throwable $exception) {
            $success = false;
        }

        $update->execute([$success ? 'accepted' : 'failed', $date, $phone]);
        if ($success) {
            $accepted++;
        } else {
            $failed++;
        }
    }

    printf("Accepted by AiSensy: %d. Failed: %d. Skipped: %d.\n", $accepted, $failed, $skipped);
    exit($failed > 0 ? 1 : 0);
} catch (Throwable $exception) {
    error_log('CIF birthday dispatch failed (' . get_class($exception) . ').');
    exit(1);
}
