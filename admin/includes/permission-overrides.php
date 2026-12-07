<?php

function vs_admin_ensure_permission_overrides(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS admin_permission_overrides (
        user_id INT UNSIGNED NOT NULL,
        permission_key VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        allowed TINYINT(1) NOT NULL,
        PRIMARY KEY (user_id, permission_key)
    ) ENGINE=InnoDB');
}

function vs_admin_permission_overrides(int $userId): array
{
    if (isset($GLOBALS['_vs_admin_override_cache'][$userId])) {
        return $GLOBALS['_vs_admin_override_cache'][$userId];
    }

    if (!isset($GLOBALS['pdo']) || !$GLOBALS['pdo'] instanceof PDO) {
        require_once __DIR__ . '/../../config/db.php';
        if (isset($pdo) && $pdo instanceof PDO) {
            $GLOBALS['pdo'] = $pdo;
        }
    }

    $decisions = [];
    try {
        $stmt = $GLOBALS['pdo']->prepare('SELECT permission_key, allowed FROM admin_permission_overrides WHERE user_id = ?');
        $stmt->execute([$userId]);
        foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $key => $allowed) {
            $decisions[$key] = (int) $allowed === 1;
        }
    } catch (PDOException $e) {
        if ((string) $e->getCode() !== '42S02') {
            throw $e;
        }
    }
    return $GLOBALS['_vs_admin_override_cache'][$userId] = $decisions;
}

function vs_admin_permission_revision(array $decisions): string
{
    ksort($decisions);
    return hash('sha256', json_encode($decisions, JSON_THROW_ON_ERROR));
}

function vs_admin_module_permission_key(string $module): string
{
    return 'module#' . $module;
}

function vs_admin_module_enabled(int $userId, string $module): bool
{
    return vs_admin_has_full_access($userId)
        || (vs_admin_permission_overrides($userId)[vs_admin_module_permission_key($module)] ?? true);
}

function vs_admin_matches_permission_field(string $selector): bool
{
    $negative = str_starts_with($selector, '!');
    [$source, $condition] = explode(':', ltrim($selector, '!'), 2);
    if ($source === 'P' && strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return false;
    }
    $input = $source === 'P' ? $_POST : ($source === 'G' ? $_GET : $_REQUEST);
    if (str_contains($condition, '=')) {
        [$key, $values] = explode('=', $condition, 2);
        $value = $input[$key] ?? null;
        $matches = is_scalar($value) && in_array(strtolower(trim((string) $value)), explode('|', $values), true);
    } elseif (substr($condition, -2) === '>0') {
        $matches = (int) ($input[substr($condition, 0, -2)] ?? 0) > 0;
    } else {
        $matches = (bool) array_intersect(explode('|', $condition), array_keys($input));
    }
    return $negative ? !$matches : $matches;
}

function vs_admin_matching_operations(string $route): array
{
    $matches = [];
    foreach ((vs_admin_permission_catalog()[$route]['actions'] ?? []) as $name => $operation) {
        $selectors = $operation[2];
        if ($selectors && !in_array(false, array_map('vs_admin_matches_permission_field', $selectors), true)) {
            $matches[] = $name;
        }
    }
    return $matches;
}

function vs_admin_inherits_operation(int $userId, string $route, string $operation): bool
{
    $entry = vs_admin_permission_catalog()[$route]['actions'][$operation] ?? null;
    if (!$entry) {
        return false;
    }
    if ($entry[1] === 'signed_in') {
        return $userId > 0;
    }
    $pairs = $entry[3] ?? vs_admin_permission_map()[$route]['pairs'];
    foreach ($pairs as [$menu, $page]) {
        if (vs_admin_user_has_permission($userId, $menu, $page, $entry[1])) {
            return true;
        }
    }
    return false;
}

function vs_admin_can_access_operation(int $userId, string $route, string $operation): bool
{
    $entry = vs_admin_permission_catalog()[$route] ?? null;
    if ($userId <= 0 || !isset($entry['actions'][$operation])) {
        return false;
    }
    if (vs_admin_has_full_access($userId)) {
        return true;
    }
    if (!vs_admin_module_enabled($userId, $entry['module'])) {
        return false;
    }
    $decisions = vs_admin_permission_overrides($userId);
    return $decisions[$route . '#' . $operation] ?? vs_admin_inherits_operation($userId, $route, $operation);
}

function vs_admin_section_has_action(int $userId, string $route, string $kind): bool
{
    $catalog = vs_admin_permission_catalog();
    if (!isset($catalog[$route])) {
        return vs_admin_can_access_route($userId, $route, $kind);
    }
    $current = $catalog[$route];
    foreach ($catalog as $candidate => $entry) {
        if ($entry['module'] !== $current['module'] || $entry['page'] !== $current['page']) {
            continue;
        }
        foreach ($entry['actions'] as $name => $action) {
            if ($action[1] === $kind && vs_admin_can_access_operation($userId, $candidate, $name)) {
                return true;
            }
        }
    }
    return false;
}

function vs_admin_save_permission_overrides(PDO $pdo, int $userId, array $submitted, string $revision): void
{
    $keys = [];
    foreach (vs_admin_permission_catalog() as $route => $entry) {
        $keys[vs_admin_module_permission_key($entry['module'])] = ['inherit', 'deny'];
        foreach ($entry['actions'] as $action => $details) {
            $keys[$route . '#' . $action] = ['inherit', 'allow', 'deny'];
        }
    }

    // Require the full form, including inherited values, before applying changes.
    if (array_diff_key($keys, $submitted) || array_diff_key($submitted, $keys)) {
        throw new DomainException('The permissions form is incomplete. Reload the page before saving.');
    }
    foreach ($submitted as $key => $decision) {
        if (!in_array($decision, $keys[$key], true)) {
            throw new DomainException('The permissions form contains an invalid choice.');
        }
    }

    vs_admin_ensure_permission_overrides($pdo);
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT id, email FROM users WHERE id = ? FOR UPDATE');
        $lock->execute([$userId]);
        $user = $lock->fetch(PDO::FETCH_ASSOC);
        if (!$user || vs_admin_is_super_admin_by_user($user)) {
            throw new DomainException('Choose a staff account to assign permissions.');
        }
        $existing = $pdo->prepare('SELECT permission_key, allowed FROM admin_permission_overrides WHERE user_id = ?');
        $existing->execute([$userId]);
        $current = array_map(static fn ($allowed): bool => (int) $allowed === 1, $existing->fetchAll(PDO::FETCH_KEY_PAIR));
        if (!hash_equals(vs_admin_permission_revision($current), $revision)) {
            throw new DomainException('Permissions were changed in another session. Reload to see the latest settings.');
        }
        $remove = $pdo->prepare('DELETE FROM admin_permission_overrides WHERE user_id = ? AND permission_key = ?');
        $save = $pdo->prepare('INSERT INTO admin_permission_overrides (user_id, permission_key, allowed) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE allowed = VALUES(allowed)');
        foreach ($submitted as $key => $decision) {
            if ($decision === 'inherit') {
                if (isset($current[$key])) {
                    $remove->execute([$userId, $key]);
                }
            } elseif (($current[$key] ?? null) !== ($decision === 'allow')) {
                $save->execute([$userId, $key, (int) ($decision === 'allow')]);
            }
        }
        $pdo->commit();
        unset($GLOBALS['_vs_admin_override_cache'][$userId]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
