<?php

require_once __DIR__ . '/system_settings.php';
require_once __DIR__ . '/token_service_slot.php';

const TOKEN_REMINDER_SETTINGS_KEY = 'token_reminder_settings';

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
    return [
        'enabled' => ($settings['enabled'] ?? true) === true,
        'time_source' => ($settings['time_source'] ?? '') === 'printed' ? 'printed' : 'queue',
    ];
}

function saveTokenReminderSettings(PDO $pdo, bool $enabled, string $timeSource): void
{
    vs_settings_ensure_table($pdo);
    vs_settings_upsert($pdo, TOKEN_REMINDER_SETTINGS_KEY, json_encode([
        'enabled' => $enabled,
        'time_source' => $timeSource,
    ], JSON_THROW_ON_ERROR));
}

function calculateTokenReminderSlot(PDO $pdo, string $date, string $location, int $tokenNo, array $slot, string $timeSource): string
{
    $baseMinutes = $timeSource === 'queue' ? (int) date('G') * 60 + (int) date('i') : null;
    return calculateEstimatedServiceSlot($pdo, $date, $location, $tokenNo, $slot, $baseMinutes);
}
