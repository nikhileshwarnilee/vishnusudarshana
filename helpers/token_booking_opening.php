<?php

function normalizeTokenBookingStartTime($value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }
    if (!is_string($value) || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?$/D', $value)) {
        throw new InvalidArgumentException('Enter a valid booking start time.');
    }
    return strlen($value) === 5 ? $value . ':00' : $value;
}

function ensureTokenBookingStartColumn(PDO $pdo): void
{
    if ($pdo->query("SHOW COLUMNS FROM token_management WHERE Field = 'booking_start_time'")->fetchColumn() !== false) {
        return;
    }
    try {
        $pdo->exec('ALTER TABLE token_management ADD COLUMN booking_start_time TIME NULL DEFAULT NULL');
    } catch (PDOException $e) {
        if ((int) ($e->errorInfo[1] ?? 0) !== 1060) {
            throw $e;
        }
    }
}

function findTokenBookingSchedule(PDO $pdo, string $date, string $location, bool $lock = false): ?array
{
    // Select the full row so schedules remain readable before the first admin save adds the column.
    $stmt = $pdo->prepare(
        'SELECT * FROM token_management
         WHERE (DATE(token_date) = ? OR token_date = ? OR STR_TO_DATE(token_date, "%d-%m-%Y") = ?)
         AND LOWER(TRIM(location)) = LOWER(TRIM(?))
         ORDER BY id ASC LIMIT 1' . ($lock ? ' FOR UPDATE' : '')
    );
    $stmt->execute([$date, $date, $date, $location]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function tokenBookingOpening(array $schedule, string $date, ?DateTimeImmutable $now = null): array
{
    $timezone = new DateTimeZone('Asia/Kolkata');
    $now = $now ?? new DateTimeImmutable('now', $timezone);
    $startTime = normalizeTokenBookingStartTime($schedule['booking_start_time'] ?? null);
    $opens = $startTime === null ? null
        : DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date . ' ' . $startTime, $timezone);
    if ($opens === false || ($opens !== null && $opens->format('Y-m-d') !== $date)) {
        throw new InvalidArgumentException('Enter a valid token booking date.');
    }

    return [
        'not_open' => $opens !== null && $now < $opens,
        'opens_at' => $opens === null ? null : $opens->getTimestamp(),
        'server_time' => $now->getTimestamp(),
        'display' => $opens === null ? '' : $opens->format('j M Y, g:i A') . ' IST',
    ];
}
