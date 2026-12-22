<?php
// Internal collection notes are independent of the invoice text shown to customers.
function billingFollowUps(PDO $pdo, string $scope, array $ids): array
{
    if (!$ids) {
        return [];
    }
    $slots = implode(',', array_fill(0, count($ids), '?'));
    try {
        $stmt = $pdo->prepare("SELECT record_id, note, revision FROM billing_follow_ups
            WHERE scope = ? AND record_id IN ($slots)");
        $stmt->execute(array_merge([$scope], $ids));
        return $stmt->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    } catch (PDOException $error) {
        if ($error->getCode() !== '42S02') {
            throw $error;
        }
        return []; // The first save creates the table.
    }
}

function billingSaveFollowUp(PDO $pdo, int $userId, bool $invoiceAccess, bool $duesAccess): void
{
    header('Content-Type: application/json; charset=utf-8');
    $fail = static function (int $code, string $message): void {
        http_response_code($code);
        echo json_encode(['success' => false, 'message' => $message]);
        exit;
    };
    $scope = $_POST['note_scope'] ?? '';
    $csrf = $_POST['csrf_token'] ?? '';
    if (!is_string($csrf) || empty($_SESSION['billing_note_csrf']) || !hash_equals($_SESSION['billing_note_csrf'], $csrf)
        || !(($scope === 'invoices' && $invoiceAccess) || ($scope === 'dues' && $duesAccess))) {
        $fail(403, 'Cannot save this note. Refresh and check your permissions.');
    }
    $id = filter_var($_POST['record_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $revision = filter_var($_POST['revision'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $note = $_POST['note'] ?? null;
    if (!$id || $revision === false || !is_string($note) || !preg_match('/\A.{0,2000}\z/us', $note)) {
        $fail(400, 'Check the record and keep notes within 2,000 characters.');
    }
    $note = str_replace(["\r\n", "\r"], "\n", $note);
    session_write_close();
    try {
        try {
            $pdo->query('SELECT 1 FROM billing_follow_ups LIMIT 0');
        } catch (PDOException $error) {
            if ($error->getCode() !== '42S02') {
                throw $error;
            }
            $pdo->exec("CREATE TABLE IF NOT EXISTS billing_follow_ups (
                scope VARCHAR(12) CHARACTER SET ascii NOT NULL,
                record_id BIGINT UNSIGNED NOT NULL,
                note TEXT NOT NULL,
                revision INT UNSIGNED NOT NULL,
                updated_by BIGINT UNSIGNED NOT NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (scope, record_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        $pdo->beginTransaction();
        $table = $scope === 'invoices' ? 'invoices' : 'customers';
        $record = $pdo->prepare("SELECT id FROM $table WHERE id = ? FOR UPDATE");
        $record->execute([$id]);
        if (!$record->fetchColumn()) {
            $pdo->rollBack();
            $fail(404, 'This record no longer exists.');
        }
        $current = billingFollowUps($pdo, $scope, [$id])[$id] ?? ['revision' => 0, 'note' => ''];
        $version = (int) $current['revision'];
        if ($current['note'] !== $note) {
            if ($version !== $revision) {
                $pdo->rollBack();
                $fail(409, 'Someone else changed this note. Copy your text and reload before editing.');
            }
            $stmt = $pdo->prepare('INSERT INTO billing_follow_ups (scope, record_id, note, revision, updated_by)
                VALUES (?, ?, ?, 1, ?) ON DUPLICATE KEY UPDATE note = VALUES(note),
                revision = revision + 1, updated_by = VALUES(updated_by)');
            $stmt->execute([$scope, $id, $note, $userId]);
            $version++;
        }
        $pdo->commit();
        echo json_encode(['success' => true, 'revision' => $version]);
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Billing note save failed: ' . $error->getCode());
        $fail(500, 'Could not save the note. Please retry.');
    }
    exit;
}
