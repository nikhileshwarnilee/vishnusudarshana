<?php

require_once __DIR__ . '/system_settings.php';
require_once __DIR__ . '/token_service_slot.php';

const TOKEN_REMINDER_SETTINGS_KEY = 'token_reminder_settings';
const TOKEN_REMINDER_DEFAULT_LIMIT = 5;

function getTokenReminderSettings(PDO $pdo): array
{
    try {
        $value = vs_settings_get_value($pdo, TOKEN_REMINDER_SETTINGS_KEY);
    } catch (PDOException $e) {
        if ((string) $e->getCode() !== '42S02') {
            throw $e;
        }
        $value = null;
    }

    $settings = json_decode($value ?? '', true);
    $limit = filter_var($settings['start_limit'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return [
        'enabled' => ($settings['enabled'] ?? true) === true,
        'time_source' => ($settings['time_source'] ?? '') === 'printed' ? 'printed' : 'queue',
        'start_scope' => ($settings['start_scope'] ?? '') === 'limited' ? 'limited' : 'all',
        'start_limit' => $limit === false ? TOKEN_REMINDER_DEFAULT_LIMIT : $limit,
    ];
}

function saveTokenReminderSettings(PDO $pdo, bool $enabled, string $timeSource, string $startScope, int $startLimit): void
{
    vs_settings_ensure_table($pdo);
    vs_settings_upsert($pdo, TOKEN_REMINDER_SETTINGS_KEY, json_encode([
        'enabled' => $enabled,
        'time_source' => $timeSource,
        'start_scope' => $startScope,
        'start_limit' => $startLimit,
    ], JSON_THROW_ON_ERROR));
}

function isTokenStartReminderRecipient(array $booking): bool
{
    $status = strtolower(trim((string) ($booking['status'] ?? '')));
    return (int) $booking['token_no'] > 0
        && trim((string) ($booking['mobile'] ?? '')) !== ''
        && !in_array($status, ['completed', 'skip'], true);
}

function tokenStartReminderRecipients(array $bookings, array $settings): array
{
    $recipients = array_filter($bookings, 'isTokenStartReminderRecipient');
    usort($recipients, static fn (array $a, array $b): int => ((int) $a['token_no'] <=> (int) $b['token_no'])
        ?: ((int) $a['id'] <=> (int) $b['id']));
    return $settings['start_scope'] === 'limited' ? array_slice($recipients, 0, $settings['start_limit']) : $recipients;
}

function calculateTokenReminderSlot(PDO $pdo, string $date, string $location, int $tokenNo, array $slot, string $timeSource, ?int $queueBaseMinutes = null): string
{
    $baseMinutes = $timeSource === 'queue' ? ($queueBaseMinutes ?? ((int) date('G') * 60 + (int) date('i'))) : null;
    return calculateEstimatedServiceSlot($pdo, $date, $location, $tokenNo, $slot, $baseMinutes);
}
