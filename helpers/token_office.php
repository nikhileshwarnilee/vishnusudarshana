<?php

require_once __DIR__ . '/system_settings.php';

const TOKEN_OFFICE_SETTING = 'token_office_tracking';
const TOKEN_OFFICE_AUDIENCES = [
    'both' => 'Staff and admins',
    'staff' => 'Staff only',
    'admin' => 'Admins only',
];

function tokenOfficeSettings(PDO $pdo): array
{
    try {
        $raw = vs_settings_get_value($pdo, TOKEN_OFFICE_SETTING);
    } catch (PDOException $e) {
        if ((string) $e->getCode() !== '42S02') {
            throw $e;
        }
        $raw = null;
    }
    if ($raw === null) {
        return ['enabled' => true, 'audience' => 'both'];
    }
    $settings = json_decode($raw, true);
    if (!is_bool($settings['enabled'] ?? null) || !in_array($settings['audience'] ?? null, array_keys(TOKEN_OFFICE_AUDIENCES), true)) {
        throw new UnexpectedValueException('Invalid office tracking settings.');
    }
    return $settings;
}

function saveTokenOfficeSettings(PDO $pdo, bool $enabled, string $audience): void
{
    vs_settings_ensure_table($pdo);
    vs_settings_upsert($pdo, TOKEN_OFFICE_SETTING, json_encode([
        'enabled' => $enabled, 'audience' => $audience,
    ], JSON_THROW_ON_ERROR));
}

function ensureTokenOfficeColumn(PDO $pdo): void
{
    try {
        $pdo->query('SELECT in_office FROM token_bookings LIMIT 0');
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? null) !== 1054) {
            throw $e;
        }
        // NULL means no arrival recorded, 1 means waiting, 0 means left.
        try {
            $pdo->exec('ALTER TABLE token_bookings ADD COLUMN in_office TINYINT(1) NULL DEFAULT NULL');
        } catch (PDOException $alterError) {
            if (($alterError->errorInfo[1] ?? null) !== 1060) {
                throw $alterError;
            }
        }
    }
}

function setTokenInOffice(PDO $pdo, int $id, bool $waiting): bool
{
    // Preserve the timestamp used for TV call bells and announcement ordering.
    $stmt = $pdo->prepare(
        "UPDATE token_bookings SET in_office = ?, updated_at = updated_at
         WHERE id = ? AND (status IS NULL OR LOWER(TRIM(status)) != 'completed')
           AND COALESCE(in_office, 0) != ?"
    );
    $stmt->execute([(int) $waiting, $id, (int) $waiting]);
    return $stmt->rowCount() === 1;
}
