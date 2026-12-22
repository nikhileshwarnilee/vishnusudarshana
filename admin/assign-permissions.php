<?php
require_once __DIR__ . '/includes/permissions.php';
admin_enforce_mapped_permission('auto');
if (!vs_admin_is_super_admin()) {
    vs_admin_permission_denied('Only the main administrator can assign permissions.');
}
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/includes/permission-editor.php';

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
$current = $user && !$locked ? vs_admin_permission_overrides($userId) : [];
$modules = $user && !$locked ? vs_admin_permission_editor_sections($userId, $current) : [];
$groups = [];
$moduleKeys = [];
foreach ($modules as $module => $sections) {
    $moduleKeys[vs_admin_module_permission_key($module)] = true;
    foreach ($sections as $section) {
        foreach ($section as $group) {
            $groups[$group['key']] = $group;
        }
    }
}
$columns = ['view' => 'View', 'edit' => 'Edit', 'delete' => 'Delete'];
$formRevision = vs_admin_permission_revision($current + array_column($groups, 'state', 'key'));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $postedCsrf = $_POST['csrf_token'] ?? null;
    $revision = $_POST['revision'] ?? null;
    $sectionChoices = $_POST['sections'] ?? null;
    $moduleChoices = $_POST['modules'] ?? null;
    if (!$user || $locked || !is_string($postedCsrf) || !hash_equals($csrf, $postedCsrf)) {
        http_response_code(403);
        $error = 'The form expired or this account cannot be changed. Reload the page.';
    } elseif (!is_string($revision) || !is_array($sectionChoices) || !is_array($moduleChoices)
        || array_diff_key($moduleKeys, $moduleChoices) || array_diff_key($moduleChoices, $moduleKeys)
    ) {
        http_response_code(400);
        $error = 'The permissions form was incomplete. Reload and try again.';
    } elseif (!hash_equals($formRevision, $revision)) {
        http_response_code(409);
        $error = 'Permissions were changed in another session. Review the latest settings below.';
    } else {
        try {
            $decisions = vs_admin_permission_editor_decisions($groups, $sectionChoices, $current);
            vs_admin_save_permission_overrides($pdo, $userId, $moduleChoices + $decisions, vs_admin_permission_revision($current));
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
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Assign Permissions</title>
    <link rel="stylesheet" href="includes/permission-editor.css?v=3">
    <script src="includes/permission-editor.js?v=3" defer></script>
</head>
<body>
<?php require __DIR__ . '/includes/top-menu.php'; ?>
<main class="permission-editor">
    <header class="permission-header">
        <h1>Assign Permissions</h1>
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
            <input type="hidden" name="revision" value="<?= $esc($formRevision) ?>">
            <div class="permission-toolbar permission-filters">
                <label for="permissionSearch">Search permissions</label>
                <input id="permissionSearch" type="search" placeholder="Module, section or action">
                <label class="permission-special-filter"><input type="checkbox" id="permissionSpecialOnly"> Special permissions only</label>
            </div>
            <p class="permission-help">Enable View to open a section. Special permissions control individual actions separately from View, Edit and Delete. Mixed means some actions in a group are allowed. Turning a module off blocks access and keeps its saved choices.</p>
            <p id="permissionNoResults" class="permission-notice" hidden>No permissions match your search.</p>
            <?php foreach ($modules as $module => $sections): ?>
                <?php
                $moduleKey = vs_admin_module_permission_key($module);
                $moduleEnabled = $current[$moduleKey] ?? true;
                ?>
                <div class="permission-module" data-permission-module>
                    <label class="permission-switch permission-module-switch">
                        <input type="hidden" name="modules[<?= $esc($moduleKey) ?>]" value="deny">
                        <input type="checkbox" role="switch" name="modules[<?= $esc($moduleKey) ?>]" value="inherit"
                            aria-label="<?= $esc($module) ?> module access" data-module-switch <?= $moduleEnabled ? 'checked' : '' ?>>
                        <span class="permission-switch-track" aria-hidden="true"></span>
                        <span class="permission-switch-on" aria-hidden="true">On</span>
                        <span class="permission-switch-off" aria-hidden="true">Off</span>
                    </label>
                    <details data-module-details <?= $moduleEnabled ? 'open' : '' ?>>
                        <summary><strong><?= $esc($module) ?></strong></summary>
                        <table class="permission-sections" aria-label="<?= $esc($module) ?> permissions" data-module-controls <?= $moduleEnabled ? '' : 'hidden' ?>>
                            <thead>
                                <tr>
                                    <th scope="col">Section</th>
                                    <?php foreach ($columns as $label): ?><th scope="col"><?= $label ?></th><?php endforeach; ?>
                                </tr>
                            </thead>
                            <?php foreach ($sections as $section => $controls): ?>
                                <?php $special = array_diff_key($controls, $columns); ?>
                                <tbody data-permission-row data-search="<?= $esc($module . ' ' . $section) ?>">
                                    <tr>
                                        <th scope="row"><?= $esc($section) ?></th>
                                        <?php foreach ($columns as $kind => $label): ?>
                                            <td>
                                                <?php if (isset($controls[$kind])): ?>
                                                    <?php
                                                    $group = $controls[$kind];
                                                    $name = 'sections[' . $group['key'] . ']';
                                                    $mixed = $group['state'] === 'mixed';
                                                    ?>
                                                    <label class="permission-switch permission-section-switch">
                                                        <input type="hidden" name="<?= $esc($name) ?>" value="<?= $mixed ? 'mixed' : 'deny' ?>">
                                                        <input type="checkbox" name="<?= $esc($name) ?>" value="allow"
                                                            aria-label="<?= $esc($label . ' ' . $section) ?>"
                                                            data-section-switch <?= $group['state'] === 'allow' ? 'checked' : '' ?>>
                                                        <span class="permission-switch-track" aria-hidden="true"></span>
                                                        <span class="permission-switch-on" aria-hidden="true">On</span>
                                                        <span class="permission-switch-off" aria-hidden="true">Off</span>
                                                        <span class="permission-switch-mixed" aria-hidden="true">Mixed</span>
                                                    </label>
                                                <?php else: ?>
                                                    <span class="permission-unavailable" title="Unavailable">&mdash;</span>
                                                <?php endif; ?>
                                            </td>
                                        <?php endforeach; ?>
                                    </tr>
                                    <?php if ($special): ?>
                                        <tr class="permission-special-row">
                                            <td colspan="4">
                                                <details data-special-list <?= $module === 'Billing' ? 'open' : '' ?>>
                                                    <summary>Special permissions (<?= count($special) ?>)</summary>
                                                    <div class="permission-special-grid">
                                                        <?php foreach ($special as $group): ?>
                                                            <?php $name = 'sections[' . $group['key'] . ']'; ?>
                                                            <label class="permission-switch permission-special-switch" data-special-action>
                                                                <span class="permission-action-label"><?= $esc($group['label']) ?></span>
                                                                <input type="hidden" name="<?= $esc($name) ?>" value="deny">
                                                                <input type="checkbox" name="<?= $esc($name) ?>" value="allow"
                                                                    aria-label="<?= $esc($section . ' — ' . $group['label']) ?>"
                                                                    data-section-switch <?= $group['state'] === 'allow' ? 'checked' : '' ?>>
                                                                <span class="permission-switch-track" aria-hidden="true"></span>
                                                                <span class="permission-switch-on" aria-hidden="true">On</span>
                                                                <span class="permission-switch-off" aria-hidden="true">Off</span>
                                                            </label>
                                                        <?php endforeach; ?>
                                                    </div>
                                                </details>
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            <?php endforeach; ?>
                        </table>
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
