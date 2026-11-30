<?php

require_once __DIR__ . '/mobile_display.php';

function cifClientTextKey(string $value): string
{
    $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

function cifClientWhatsAppNumber(string $mobile): string
{
    $mobile = trim($mobile);
    if (!preg_match('/^\+?[\d\s().-]+$/D', $mobile)) {
        return '';
    }

    $formatted = vs_format_mobile_for_display($mobile);
    return preg_match('/^\+[1-9]\d{7,14}$/D', $formatted) ? $formatted : '';
}

function cifClientBirthDate(string $dob): ?string
{
    $dob = trim($dob);
    $dob = preg_replace('~[ T]\d{1,2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:\s*[AP]M)?$~iD', '', $dob) ?? $dob;
    if (preg_match('~^(\d{4})[-/. ](\d{1,2})[-/. ](\d{1,2})$~D', $dob, $parts)) {
        [, $year, $month, $day] = $parts;
    } elseif (preg_match('~^(\d{1,2})[-/. ](\d{1,2})[-/. ](\d{4})$~D', $dob, $parts)) {
        [, $day, $month, $year] = $parts;
    } else {
        $dateText = preg_replace('~[-/,\s]+~', ' ', $dob) ?? $dob;
        if (!preg_match('/^(?:\d{1,2} [a-z]+|[a-z]+ \d{1,2}) \d{4}$/iD', $dateText)) {
            return null;
        }
        $format = ctype_digit($dateText[0]) ? '!j F Y' : '!F j Y';
        $date = DateTimeImmutable::createFromFormat($format, $dateText);
        $errors = DateTimeImmutable::getLastErrors();
        if (!$date || ($errors && ($errors['warning_count'] || $errors['error_count'])) || (int) $date->format('Y') < 1) {
            return null;
        }
        return $date->format('Y-m-d');
    }

    if (!checkdate((int) $month, (int) $day, (int) $year)) {
        return null;
    }
    return sprintf('%04d-%02d-%02d', $year, $month, $day);
}

function cifClientBirthTime(string $time): ?string
{
    if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/D', trim($time), $parts)) {
        return null;
    }
    return sprintf('%02d:%02d:%02d', $parts[1], $parts[2], $parts[3] ?? 0);
}

function cifClientRoot(int $id, array &$parents): int
{
    while ($parents[$id] !== $id) {
        $parents[$id] = $parents[$parents[$id]];
        $id = $parents[$id];
    }
    return $id;
}

function getCifClientProfiles(PDO $pdo): array
{
    $rows = $pdo->query('SELECT id, name, mobile, address, dob, birth_time, birth_place FROM cif_clients ORDER BY id DESC')
        ->fetchAll(PDO::FETCH_ASSOC);
    $parents = [];
    $byIdentity = [];

    foreach ($rows as &$row) {
        $id = (int) $row['id'];
        $parents[$id] = $id;
        foreach (['name', 'mobile', 'address', 'birth_time', 'birth_place'] as $field) {
            $row[$field] = (string) $row[$field];
        }
        $name = cifClientTextKey(preg_replace('/\p{P}+/u', ' ', $row['name']) ?? $row['name']);
        $row['whatsapp_number'] = cifClientWhatsAppNumber($row['mobile']);
        $row['dob'] = cifClientBirthDate((string) $row['dob']);
        if ($name === '') {
            continue;
        }

        $keys = [];
        if ($row['whatsapp_number'] !== '') {
            $keys[] = $name . '|phone|' . $row['whatsapp_number'];
        }
        if ($row['dob'] !== null) {
            $keys[] = $name . '|dob|' . $row['dob'];
        }
        if ($keys === []) {
            $keys[] = $name . '|details|' . json_encode(array_map('cifClientTextKey', [
                (string) $row['mobile'], (string) $row['address'], (string) $row['birth_time'], (string) $row['birth_place'],
            ]), JSON_INVALID_UTF8_SUBSTITUTE);
        }

        foreach ($keys as $key) {
            if (isset($byIdentity[$key])) {
                $currentRoot = cifClientRoot($id, $parents);
                $matchedRoot = cifClientRoot($byIdentity[$key], $parents);
                $parents[min($currentRoot, $matchedRoot)] = max($currentRoot, $matchedRoot);
            }
            $byIdentity[$key] = $id;
        }
    }
    unset($row);

    $profiles = [];
    foreach ($rows as $row) {
        $id = cifClientRoot((int) $row['id'], $parents);
        if (!isset($profiles[$id])) {
            $profiles[$id] = $row;
            continue;
        }

        foreach (['address', 'dob', 'birth_time', 'birth_place'] as $field) {
            if (trim((string) $profiles[$id][$field]) === '') {
                $profiles[$id][$field] = $row[$field];
            }
        }
        if (trim((string) $profiles[$id]['mobile']) === '') {
            $profiles[$id]['mobile'] = $row['mobile'];
            $profiles[$id]['whatsapp_number'] = $row['whatsapp_number'];
        }
    }

    return $profiles;
}

function cifClientsMatchingSearch(array $clients, string $search): array
{
    $search = cifClientTextKey($search);
    if ($search === '') {
        return $clients;
    }

    $phoneSearch = preg_match('/^\+?[\d\s().-]+$/D', $search) ? preg_replace('/\D/', '', $search) : '';
    $dobSearch = cifClientBirthDate($search);
    return array_filter($clients, static function (array $client) use ($search, $phoneSearch, $dobSearch): bool {
        if ($dobSearch !== null) {
            return $client['dob'] === $dobSearch;
        }
        foreach (['name', 'mobile', 'address', 'birth_place'] as $field) {
            if (str_contains(cifClientTextKey((string) $client[$field]), $search)) {
                return true;
            }
        }
        if ($phoneSearch !== '' && str_contains($client['whatsapp_number'], $phoneSearch)) {
            return true;
        }
        if ($client['dob'] === null) {
            return false;
        }
        $date = new DateTimeImmutable($client['dob']);
        return str_contains(strtolower($date->format('Y-m-d | d/m/Y | d-m-Y | d F Y | d M Y')), $search);
    });
}

function cifBirthdayToday(): DateTimeImmutable
{
    return new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata'));
}

function cifClientsWithBirthday(array $clients, DateTimeImmutable $day): array
{
    $date = $day->format('Y-m-d');
    $monthDay = $day->format('m-d');
    return array_filter($clients, static function (array $client) use ($date, $monthDay): bool {
        return $client['dob'] !== null && $client['dob'] <= $date && substr($client['dob'], 5) === $monthDay;
    });
}
