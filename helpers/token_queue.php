<?php

require_once __DIR__ . '/system_settings.php';

const TOKEN_SILENT_CALL_SETTING = 'token_silent_call_enabled';

function tokenSilentCallEnabled(PDO $pdo): bool
{
    try {
        return vs_settings_get_value($pdo, TOKEN_SILENT_CALL_SETTING) !== '0';
    } catch (PDOException $e) {
        if ((string) $e->getCode() !== '42S02') {
            throw $e;
        }
        return true; // No settings table yet.
    }
}

function saveTokenSilentCallEnabled(PDO $pdo, bool $enabled): void
{
    vs_settings_ensure_table($pdo);
    vs_settings_upsert($pdo, TOKEN_SILENT_CALL_SETTING, $enabled ? '1' : '0');
}

// For waiting tokens the flag means eligibility. Once called, it records
// how the token was actually handled, even if the setting changes later.
function isSilentTokenCall(array $booking, bool $enabled): bool
{
    $status = strtolower(trim((string) ($booking['status'] ?? '')));
    return !empty($booking['silent_call']) && ($enabled || in_array($status, ['called', 'completed'], true));
}

// Run before starting a transaction. ALTER TABLE implicitly commits in MySQL.
function ensureTokenQueueColumns(PDO $pdo): void
{
    try {
        $pdo->query('SELECT was_skipped, silent_call FROM token_bookings LIMIT 0');
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? null) !== 1054) {
            throw $e;
        }

        $columns = $pdo->query('SHOW COLUMNS FROM token_bookings')->fetchAll(PDO::FETCH_COLUMN);
        $add = [];
        foreach (['was_skipped', 'silent_call'] as $column) {
            if (!in_array($column, $columns, true)) {
                $add[] = "ADD COLUMN $column TINYINT(1) NOT NULL DEFAULT 0";
            }
        }
        if ($add) {
            try {
                $pdo->exec('ALTER TABLE token_bookings ' . implode(', ', $add));
            } catch (PDOException $alterError) {
                // Another request may have finished the same migration.
                if (($alterError->errorInfo[1] ?? null) !== 1060) {
                    throw $alterError;
                }
                $pdo->query('SELECT was_skipped, silent_call FROM token_bookings LIMIT 0');
            }
        }
    }
}
