<?php

function formatTokenSlotMinutes(int $mins): string
{
    $hours24 = (int) floor($mins / 60);
    $minutes = (int) ($mins % 60);
    if ($minutes < 0) {
        $minutes += 60;
        $hours24 -= 1;
    }

    $ampm = $hours24 >= 12 ? 'PM' : 'AM';
    $hours12 = $hours24 % 12;
    if ($hours12 === 0) {
        $hours12 = 12;
    }

    return sprintf('%02d:%02d %s', $hours12, $minutes, $ampm);
}

function parseTokenSlotMinutes(string $timeValue): ?int
{
    $timeValue = trim($timeValue);
    if ($timeValue === '') {
        return null;
    }

    $parts = explode(':', $timeValue);
    if (count($parts) < 2) {
        return null;
    }

    $hours = (int) $parts[0];
    $minutes = (int) $parts[1];
    if ($hours < 0 || $hours > 23 || $minutes < 0 || $minutes > 59) {
        return null;
    }

    return ($hours * 60) + $minutes;
}

function getTokenSlotDurationMinutes(array $slot): int
{
    $fromMins = parseTokenSlotMinutes((string) ($slot['from_time'] ?? ''));
    $toMins = parseTokenSlotMinutes((string) ($slot['to_time'] ?? ''));
    $totalTokens = (int) ($slot['total_tokens'] ?? 0);

    if ($fromMins === null || $toMins === null || $toMins <= $fromMins || $totalTokens <= 0) {
        return 0;
    }

    return intdiv($toMins - $fromMins, $totalTokens);
}

function calculateEstimatedServiceSlot(PDO $pdo, string $tokenDate, string $location, int $tokenNo, array $slot, ?int $baseMinutes = null): string
{
    $perTokenMins = getTokenSlotDurationMinutes($slot);
    if ($tokenNo <= 0 || $perTokenMins <= 0) {
        return '-';
    }

    $rowIndexStmt = $pdo->prepare(
        'SELECT COUNT(*)
         FROM token_bookings
         WHERE token_date = ?
         AND LOWER(TRIM(location)) = LOWER(TRIM(?))
         AND CAST(token_no AS UNSIGNED) < ?'
    );
    $rowIndexStmt->execute([$tokenDate, $location, $tokenNo]);
    $rowIndex = (int) $rowIndexStmt->fetchColumn();
    if ($rowIndex < 0) {
        $rowIndex = 0;
    }

    $baseMinutes = $baseMinutes ?? parseTokenSlotMinutes((string) $slot['from_time']);
    $startMins = $baseMinutes + ($rowIndex * $perTokenMins);
    $endMins = $startMins + $perTokenMins;

    return formatTokenSlotMinutes($startMins) . ' - ' . formatTokenSlotMinutes($endMins);
}

function getBookingEstimatedServiceSlot(PDO $pdo, string $tokenDate, string $location, int $tokenNo): string
{
    try {
        $stmt = $pdo->prepare(
            'SELECT from_time, to_time, total_tokens
             FROM token_management
             WHERE token_date = ?
             AND LOWER(TRIM(location)) = LOWER(TRIM(?))
             LIMIT 1'
        );
        $stmt->execute([$tokenDate, $location]);
        $slot = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return calculateEstimatedServiceSlot($pdo, $tokenDate, $location, $tokenNo, $slot);
    } catch (PDOException $e) {
        error_log('Unable to calculate estimated service slot: ' . $e->getMessage());
        return '-';
    }
}
