<?php
require_once __DIR__ . '/includes/permissions.php';
admin_enforce_mapped_permission('auto');
if (!vs_admin_is_super_admin()) {
    vs_admin_permission_denied('Only the main administrator can assign permissions.');
}
require_once __DIR__ . '/../config/db.php';

$esc = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$userId = filter_var($_GET['user_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
$users = $pdo->query('SELECT id, name, email FROM users ORDER BY name, id')->fetchAll(PDO::FETCH_ASSOC);
$user = null;
foreach ($users as $candidate) {
    if ((int) $candidate['id'] === $userId) {
        $user = $candidate;
        break;
    }
}
$locked = $user && vs_admin_is_super_admin_by_user($user);
$error = '';
$_SESSION['permission_editor_csrf'] ??= bin2hex(random_bytes(32));
$csrf = $_SESSION['permission_editor_csrf'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $postedCsrf = $_POST['csrf_token'] ?? null;
    $revision = $_POST['revision'] ?? null;
    $decisions = $_POST['access'] ?? null;
    if (!$user || $locked || !is_string($postedCsrf) || !hash_equals($csrf, $postedCsrf)) {
        http_response_code(403);
        $error = 'The form expired or this account cannot be changed. Reload the page.';
    } elseif (!is_string($revision) || !is_array($decisions)) {
        http_response_code(400);
        $error = 'The permissions form was incomplete. Reload and try again.';
    } else {
        try {
            vs_admin_save_permission_overrides($pdo, $userId, $decisions, $revision);
            $_SESSION['permission_editor_saved_user'] = $userId;
            header('Location: assign-permissions.php?user_id=' . $userId, true, 303);
            exit;
        } catch (DomainException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('Permission save failed: ' . get_class($e));
            $error = 'Could not save permissions. The previous permissions are still active.';
        }
    }
}

$saved = $user && ($_SESSION['permission_editor_saved_user'] ?? null) === $userId;
unset($_SESSION['permission_editor_saved_user']);
$modules = [];
$current = $user && !$locked ? vs_admin_permission_overrides($userId) : [];
foreach (vs_admin_permission_catalog() as $route => $entry) {
    $modules[$entry['module']][$entry['page']][$route] = $entry;
}
$actionCount = array_sum(array_map(static fn (array $page): int => count($page['actions']), vs_admin_permission_catalog()));
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Assign Permissions</title>
    <link rel="stylesheet" href="includes/permission-editor.css">
    <script src="includes/permission-editor.js" defer></script>
</head>
<body>
<?php require __DIR__ . '/includes/top-menu.php'; ?>
<main class="permission-editor">
    <header class="permission-header">
        <div><h1>Assign Permissions</h1><p><?= $actionCount ?> controls across <?= count($modules) ?> admin modules</p></div>
        <a class="permission-button" href="users.php">Back to Users</a>
    </header>

    <form method="get" class="permission-toolbar">
        <label for="permissionAccount">Staff account</label>
        <select id="permissionAccount" name="user_id" required>
            <option value="">Select an account</option>
            <?php foreach ($users as $candidate): ?>
                <option value="<?= (int) $candidate['id'] ?>" <?= (int) $candidate['id'] === $userId ? 'selected' : '' ?>>
                    <?= $esc($candidate['name'] . ' (' . $candidate['email'] . ')') ?>
                </option>
            <?php endforeach; ?>
        </select>
        <button class="permission-button" type="submit">Open permissions</button>
    </form>

    <?php if ($error): ?><p class="permission-notice error" role="alert"><?= $esc($error) ?></p><?php endif; ?>
    <?php if ($saved): ?><p class="permission-notice" role="status">Permissions saved for <?= $esc($user['name']) ?>.</p><?php endif; ?>

    <?php if ($locked): ?>
        <p class="permission-notice">The main administrator has full access, including user management and permission assignment.</p>
    <?php elseif ($user): ?>
        <form id="permissionEditorForm" method="post" action="assign-permissions.php?user_id=<?= $userId ?>">
            <input type="hidden" name="csrf_token" value="<?= $esc($csrf) ?>">
            <input type="hidden" name="revision" value="<?= $esc(vs_admin_permission_revision($current)) ?>">
            <div class="permission-toolbar permission-filters">
                <label for="permissionSearch">Search permissions</label>
                <input id="permissionSearch" type="search" placeholder="Page, action or module">
                <label for="permissionFilter">Show</label>
                <select id="permissionFilter">
                    <option value="all">All controls</option>
                    <option value="overrides">Explicit decisions</option>
                    <option value="allowed">Effective access</option>
                    <option value="denied">Effective denial</option>
                </select>
            </div>
            <p class="permission-help">Turn a module off to hide it and block access for this account. Turn it on to configure its saved controls. Inherit uses the account's existing permissions.</p>
            <p id="permissionNoResults" class="permission-notice" hidden>No controls match your filters.</p>
            <?php foreach ($modules as $module => $pages): ?>
                <?php
                $moduleKey = vs_admin_module_permission_key($module);
                $moduleEnabled = $current[$moduleKey] ?? true;
                ?>
                <div class="permission-module" data-permission-module>
                    <label class="permission-module-switch">
                        <input type="hidden" name="access[<?= $esc($moduleKey) ?>]" value="deny">
                        <input type="checkbox" role="switch" name="access[<?= $esc($moduleKey) ?>]" value="inherit"
                            aria-label="<?= $esc($module) ?> module access" data-module-switch <?= $moduleEnabled ? 'checked' : '' ?>>
                        <span class="permission-switch-track" aria-hidden="true"></span>
                        <span class="permission-switch-on" aria-hidden="true">On</span>
                        <span class="permission-switch-off" aria-hidden="true">Off</span>
                    </label>
                    <details data-module-details <?= $moduleEnabled ? 'open' : '' ?>>
                    <summary><strong><?= $esc($module) ?></strong><span data-module-count></span></summary>
                    <div data-module-controls <?= $moduleEnabled ? '' : 'hidden' ?>>
                    <?php foreach ($pages as $page => $routes): ?>
                        <section class="permission-section" data-permission-section>
                            <h2><?= $esc($page === 'main' ? $module : $page) ?></h2>
                            <?php foreach ($routes as $route => $entry): ?>
                                <div class="permission-page" data-permission-page>
                                    <header><h3><?= $esc($entry['title']) ?></h3><small><?= $esc($route) ?></small></header>
                                    <?php foreach ($entry['actions'] as $name => $operation): ?>
                                        <?php
                                        $key = $route . '#' . $name;
                                        $value = isset($current[$key]) ? ($current[$key] ? 'allow' : 'deny') : 'inherit';
                                        $inherited = vs_admin_inherits_operation($userId, $route, $name);
                                        ?>
                                        <label class="permission-row" data-permission-row data-search="<?= $esc(implode(' ', [$module, $page, $entry['title'], $operation[0], $route])) ?>">
                                            <span><?= $esc($operation[0]) ?></span>
                                            <select name="access[<?= $esc($key) ?>]" data-inherited="<?= $inherited ? 'allow' : 'deny' ?>">
                                                <option value="inherit" <?= $value === 'inherit' ? 'selected' : '' ?>>Inherit / <?= $inherited ? 'Allowed' : 'Blocked' ?></option>
                                                <option value="allow" <?= $value === 'allow' ? 'selected' : '' ?>>Allow</option>
                                                <option value="deny" <?= $value === 'deny' ? 'selected' : '' ?>>Block</option>
                                            </select>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            <?php endforeach; ?>
                        </section>
                    <?php endforeach; ?>
                    </div>
                    </details>
                </div>
            <?php endforeach; ?>
            <div class="permission-footer">
                <span id="permissionChanges" aria-live="polite"></span>
                <button class="permission-button primary" type="submit">Save permissions</button>
            </div>
        </form>
    <?php elseif ($userId !== 0): ?>
        <p class="permission-notice error">Staff account not found.</p>
    <?php endif; ?>
</main>
</body>
</html>
