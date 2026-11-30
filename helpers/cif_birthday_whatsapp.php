<?php

require_once __DIR__ . '/cif_clients.php';

function ensureCifBirthdayOptInTable(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS cif_birthday_whatsapp_opt_ins (
        phone VARCHAR(16) NOT NULL PRIMARY KEY,
        opted_in_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function getCifBirthdayOptIns(PDO $pdo): array
{
    try {
        $phones = $pdo->query('SELECT phone FROM cif_birthday_whatsapp_opt_ins')->fetchAll(PDO::FETCH_COLUMN);
        return array_fill_keys($phones, true);
    } catch (PDOException $exception) {
        if ((string) $exception->getCode() !== '42S02') {
            throw $exception;
        }
        return [];
    }
}

function setCifBirthdayOptIn(PDO $pdo, string $phone, bool $optIn): void
{
    ensureCifBirthdayOptInTable($pdo);
    if ($optIn) {
        $stmt = $pdo->prepare('INSERT INTO cif_birthday_whatsapp_opt_ins (phone, opted_in_at) VALUES (?, NOW())
            ON DUPLICATE KEY UPDATE opted_in_at = NOW()');
    } else {
        $stmt = $pdo->prepare('DELETE FROM cif_birthday_whatsapp_opt_ins WHERE phone = ?');
    }
    $stmt->execute([$phone]);
}

function ensureCifBirthdayDispatchTable(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS cif_birthday_whatsapp_dispatches (
        wish_date DATE NOT NULL,
        phone VARCHAR(16) NOT NULL,
        status ENUM('sending', 'accepted', 'failed') NOT NULL DEFAULT 'sending',
        attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (wish_date, phone)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function reserveCifBirthdayDispatch(PDO $pdo, string $date, string $phone): bool
{
    $stmt = $pdo->prepare('INSERT INTO cif_birthday_whatsapp_dispatches (wish_date, phone)
        SELECT ?, phone FROM cif_birthday_whatsapp_opt_ins WHERE phone = ?');
    try {
        $stmt->execute([$date, $phone]);
    } catch (PDOException $exception) {
        if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
            return false;
        }
        throw $exception;
    }
    return $stmt->rowCount() === 1;
}
