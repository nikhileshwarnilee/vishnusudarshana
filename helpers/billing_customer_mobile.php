<?php

function billingNormalizeCustomerMobile($value): ?string
{
    $value = is_string($value) ? trim($value) : '';
    if (!preg_match('/^\+?[0-9 ().\t-]+$/D', $value)) {
        return null;
    }

    $digits = preg_replace('/[^0-9]/', '', $value);
    if (str_starts_with($value, '00')) {
        $digits = substr($digits, 2);
    } elseif (!str_starts_with($value, '+')) {
        if (preg_match('/^0?[1-9][0-9]{9}$/D', $digits)) {
            $digits = '91' . ltrim($digits, '0');
        } elseif (!preg_match('/^91[1-9][0-9]{9}$/D', $digits)) {
            return null;
        }
    }

    if (!preg_match('/^[1-9][0-9]{7,14}$/D', $digits)) {
        return null;
    }
    if (str_starts_with($digits, '91') && !preg_match('/^91[1-9][0-9]{9}$/D', $digits)) {
        return null;
    }

    return '+' . $digits;
}

function billingCustomerMobileExists(PDO $pdo, string $mobile, int $exceptId = 0): bool
{
    $digits = substr($mobile, 1);
    $variants = [$digits, '00' . $digits];
    if (str_starts_with($digits, '91')) {
        $local = substr($digits, 2);
        $variants[] = $local;
        $variants[] = '0' . $local;
    }

    $placeholders = implode(', ', array_fill(0, count($variants), '?'));
    $stmt = $pdo->prepare("SELECT 1 FROM customers WHERE id <> ? AND
        REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(mobile,
        '+', ''), ' ', ''), '-', ''), '(', ''), ')', ''), '.', ''), CHAR(9), '')
        IN ($placeholders) LIMIT 1");
    $stmt->execute(array_merge([$exceptId], $variants));
    return (bool) $stmt->fetchColumn();
}
