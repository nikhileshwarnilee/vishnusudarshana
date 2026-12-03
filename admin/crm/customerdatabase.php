<?php
require_once __DIR__ . '/../includes/permissions.php';
admin_enforce_mapped_permission('view');
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../helpers/customer_directory.php';
require_once __DIR__ . '/../../helpers/cif_birthday_whatsapp.php';

$userId = (int) $_SESSION['user_id'];
$canViewBirth = vs_admin_can_access_route($userId, 'cif/clients.php', 'view');
$canEdit = $canViewBirth && vs_admin_can_access_route($userId, 'cif/clients.php', 'edit');
$canDelete = $canViewBirth && vs_admin_can_access_route($userId, 'cif/clients.php', 'delete');
$canMessage = vs_admin_user_has_permission($userId, 'Reception', 'Customer Database', 'edit')
    || vs_admin_user_has_permission($userId, 'CRM', 'Customer Database', 'edit');
$canOpenCif = vs_admin_can_access_route($userId, 'cif/index.php', 'view');
$birthdaysOnly = $canViewBirth && ($_GET['birthdays'] ?? '') === 'today';
$search = customerDirectoryText($_GET, 'search');
$page = max(1, (int) ($_GET['page'] ?? 1));
$clientForm = [];
$editId = 0;
$esc = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$directoryUrl = static function (array $changes = []) use ($birthdaysOnly, $search): string {
    $params = array_filter(array_replace(['birthdays' => $birthdaysOnly ? 'today' : '', 'search' => $search], $changes),
        static fn ($value) => $value !== '' && $value !== null);
    return 'customerdatabase.php' . ($params ? '?' . http_build_query($params) : '');
};
$json = static function (array $data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

if ($canEdit || $canDelete || $canMessage) {
    $_SESSION['customer_directory_csrf'] ??= bin2hex(random_bytes(32));
}
$csrf = $_SESSION['customer_directory_csrf'] ?? '';
$notice = $_SESSION['customer_directory_notice'] ?? '';
unset($_SESSION['customer_directory_notice']);
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = customerDirectoryText($_POST, 'action');
    $isMessage = in_array($action, ['custom_msg', 'bulk_send', 'bulk_next'], true);
    $allowed = match ($action) {
        'custom_msg', 'bulk_send', 'bulk_next' => $canMessage,
        'delete' => $canDelete,
        'save', 'birthday_opt_in' => $canEdit,
        default => false,
    };
    if (!$allowed || $csrf === '' || !hash_equals($csrf, customerDirectoryText($_POST, 'csrf_token'))) {
        if ($isMessage) {
            $json(['success' => false, 'message' => 'Refresh the page and confirm you still have permission.'], 403);
        }
        http_response_code(403);
        $error = 'The form expired or you do not have permission for this action.';
    } else {
        try {
            if ($action === 'save') {
                $clientId = filter_var($_POST['client_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                if ($clientId === false) {
                    throw new DomainException('Select a valid customer.');
                }
                $editId = $clientId;
                foreach (['name', 'mobile', 'address', 'dob', 'birth_time', 'birth_place'] as $field) {
                    $clientForm[$field] = customerDirectoryText($_POST, $field);
                }
                $dob = cifClientBirthDate($clientForm['dob']);
                $birthTime = cifClientBirthTime($clientForm['birth_time']);
                if ($clientForm['name'] === '') {
                    throw new DomainException('Enter the customer name.');
                }
                if ($clientForm['dob'] !== '' && $dob === null) {
                    throw new DomainException('Enter a valid date of birth.');
                }
                if ($clientForm['birth_time'] !== '' && $birthTime === null) {
                    throw new DomainException('Enter a valid birth time.');
                }
                customerDirectorySaveClient($pdo, $editId, array_replace($clientForm, ['dob' => $dob, 'birth_time' => $birthTime]));
                $notice = $editId > 0 ? 'Customer updated.' : 'Customer added.';
            } elseif ($action === 'delete') {
                $clientId = filter_var($_POST['client_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($clientId === false || !customerDirectoryDeleteManual($pdo, $clientId)) {
                    throw new DomainException('Only customers added here without linked records can be deleted.');
                }
                $notice = 'Customer deleted.';
            } elseif ($action === 'birthday_opt_in') {
                $profile = loadCustomerDirectory($pdo)[customerDirectoryText($_POST, 'profile_key')] ?? [];
                $phone = $profile['whatsapp_number'] ?? '';
                $choice = customerDirectoryText($_POST, 'birthday_opt_in');
                if ($phone === '' || $phone !== customerDirectoryText($_POST, 'birthday_phone') || !in_array($choice, ['0', '1'], true)) {
                    throw new DomainException('The customer or mobile number changed. Refresh and try again.');
                }
                setCifBirthdayOptIn($pdo, $phone, $choice === '1');
                $notice = $choice === '1' ? 'Birthday WhatsApp opt-in recorded.' : 'Birthday WhatsApp opt-in removed.';
            } elseif ($isMessage) {
                if ($action === 'bulk_next') {
                    $job = &$_SESSION['customer_directory_message_job'];
                    if (empty($job['token']) || !hash_equals($job['token'], customerDirectoryText($_POST, 'job'))
                        || !isset($job['recipients'][$job['next']])) {
                        throw new DomainException('This WhatsApp send is no longer active.');
                    }
                    [$phone, $name] = $job['recipients'][$job['next']++];
                    $message = $job['message'];
                    if ($job['next'] >= count($job['recipients'])) {
                        unset($_SESSION['customer_directory_message_job']);
                    }
                    session_write_close();
                    require_once __DIR__ . '/../../helpers/send_whatsapp.php';
                    $result = sendWhatsAppMessage($phone, 'APPOINTMENT_MESSAGE', ['name' => $name, 'message' => $message]);
                    $json(['success' => true, 'sent' => !empty($result['success'])]);
                }

                $message = customerDirectoryText($_POST, 'message');
                if ($message === '') {
                    throw new DomainException('Enter a WhatsApp message.');
                }
                $profiles = loadCustomerDirectory($pdo);
                if ($action === 'custom_msg') {
                    $profile = $profiles[customerDirectoryText($_POST, 'profile_key')] ?? [];
                    $phone = $profile['whatsapp_number'] ?? '';
                    if ($phone === '' || $phone !== customerDirectoryText($_POST, 'recipient_phone')) {
                        throw new DomainException('The customer or mobile number changed. Refresh and try again.');
                    }
                    session_write_close();
                    require_once __DIR__ . '/../../helpers/send_whatsapp.php';
                    $result = sendWhatsAppMessage($phone, 'APPOINTMENT_MESSAGE', ['name' => $profile['name'] ?: 'Customer', 'message' => $message]);
                    $json([
                        'success' => !empty($result['success']),
                        'message' => !empty($result['success']) ? 'WhatsApp message sent.' : ($result['message'] ?? 'Could not send the WhatsApp message.'),
                    ]);
                }

                $recipients = [];
                foreach ($profiles as $profile) {
                    $phone = $profile['whatsapp_number'];
                    if ($phone !== '') {
                        $recipients[$phone] ??= [$phone, $profile['name'] ?: 'Customer'];
                    }
                }
                $token = bin2hex(random_bytes(16));
                if ($recipients) {
                    $_SESSION['customer_directory_message_job'] = [
                        'token' => $token, 'recipients' => array_values($recipients), 'message' => $message, 'next' => 0,
                    ];
                }
                $json(['success' => true, 'job' => $token, 'total' => count($recipients)]);
            }
            $_SESSION['customer_directory_notice'] = $notice;
            header('Location: ' . $directoryUrl(['page' => $page > 1 ? $page : null]), true, 303);
            exit;
        } catch (DomainException $exception) {
            $error = $exception->getMessage();
            if ($isMessage) {
                $json(['success' => false, 'message' => $error], 422);
            }
        } catch (Throwable $exception) {
            error_log('Customer directory action failed (' . get_class($exception) . ').');
            $error = 'Could not complete the customer action. Try again.';
            if ($isMessage) {
                $json(['success' => false, 'message' => $error], 500);
            }
        }
    }
}

$requestedEdit = filter_var($_GET['edit'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($canEdit && !$clientForm && $requestedEdit !== false) {
    $stmt = $pdo->prepare('SELECT id, name, mobile, address, dob, birth_time, birth_place FROM cif_clients WHERE id = ?');
    $stmt->execute([$requestedEdit]);
    $clientForm = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $editId = (int) ($clientForm['id'] ?? 0);
}

$sources = customerDirectorySources($pdo, customerDirectoryTables($pdo));
$profiles = customerDirectoryProfiles(customerDirectoryRows($pdo, $sources));
$birthdayToday = cifBirthdayToday();
$birthdays = $canViewBirth ? cifClientsWithBirthday($profiles, $birthdayToday) : [];
$matching = customerDirectorySearch($birthdaysOnly ? $birthdays : $profiles, $search, $canViewBirth);
uasort($matching, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['key'], $b['key']));
if (($_GET['lookup'] ?? '') === '1') {
    if (!$canEdit) {
        $json([], 403);
    }
    $suggestions = $search === '' ? [] : array_map(
        static fn (array $profile): array => ['name' => $profile['name'], 'mobile' => $profile['whatsapp_number'] ?: $profile['mobile']],
        array_slice(array_values($matching), 0, 10)
    );
    $json($suggestions);
}

$perPage = 15;
$totalPages = max(1, (int) ceil(count($matching) / $perPage));
$page = min($totalPages, $page);
$customers = array_slice($matching, ($page - 1) * $perPage, $perPage);
$optIns = $canViewBirth ? getCifBirthdayOptIns($pdo) : [];
$returnUrl = $directoryUrl(['page' => $page > 1 ? $page : null]);
if (($_GET['fragment'] ?? '') === '1') {
    require __DIR__ . '/customer-directory-results.php';
    return;
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Customer Database</title>
    <link rel="stylesheet" href="../includes/responsive-tables.css">
    <link rel="stylesheet" href="customer-directory.css">
    <script src="customer-directory.js" defer></script>
</head>
<body>
<?php require __DIR__ . '/../includes/top-menu.php'; ?>
<main class="directory">
    <header class="directory-header">
        <h1>Customer Database</h1>
        <?php if ($canMessage): ?><button type="button" class="directory-button" data-directory-message="all">Send Message to All</button><?php endif; ?>
    </header>

    <div id="directoryFeedback" class="directory-feedback" role="status" <?= $notice === '' && $error === '' ? 'hidden' : '' ?>><?= $esc($error ?: $notice) ?></div>
    <nav class="directory-summary" aria-label="Customer lists">
        <a class="directory-total" href="<?= $esc($directoryUrl(['birthdays' => '', 'search' => ''])) ?>" <?= !$birthdaysOnly ? 'aria-current="page"' : '' ?>>
            <strong><?= count($profiles) ?></strong><span>All Customers</span>
        </a>
        <?php if ($canViewBirth): ?>
            <a class="directory-total" href="<?= $esc($directoryUrl(['birthdays' => 'today', 'search' => ''])) ?>" <?= $birthdaysOnly ? 'aria-current="page"' : '' ?>>
                <strong><?= count($birthdays) ?></strong><span>Today's Birthdays</span>
                <small data-no-date-format="1"><?= $esc($birthdayToday->format('d F')) ?></small>
            </a>
        <?php endif; ?>
    </nav>

    <?php if ($canEdit): ?>
        <details class="directory-panel" <?= $clientForm ? 'open' : '' ?>>
            <summary><?= $editId > 0 ? 'Edit customer' : 'Add customer' ?></summary>
            <form method="post" action="<?= $esc($returnUrl) ?>" class="directory-fields">
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="csrf_token" value="<?= $esc($csrf) ?>">
                <input type="hidden" name="client_id" value="<?= $editId ?>">
                <label>Name<input type="text" name="name" value="<?= $esc($clientForm['name'] ?? '') ?>" <?= $editId === 0 ? 'list="directoryExistingNames" autocomplete="off"' : '' ?> required></label>
                <?php if ($editId === 0): ?><datalist id="directoryExistingNames"></datalist><?php endif; ?>
                <label>Mobile<input type="tel" name="mobile" value="<?= $esc($clientForm['mobile'] ?? '') ?>" placeholder="+91 or other country code" <?= $editId === 0 ? 'required' : '' ?>></label>
                <label>Address<input type="text" name="address" value="<?= $esc($clientForm['address'] ?? '') ?>"></label>
                <label>Date of birth<input type="date" name="dob" value="<?= $esc(cifClientBirthDate((string) ($clientForm['dob'] ?? '')) ?? '') ?>"></label>
                <label>Birth time<input type="time" name="birth_time" step="1" value="<?= $esc(cifClientBirthTime((string) ($clientForm['birth_time'] ?? '')) ?? '') ?>"></label>
                <label>Birth place<input type="text" name="birth_place" value="<?= $esc($clientForm['birth_place'] ?? '') ?>"></label>
                <div class="directory-actions">
                    <button type="submit" class="directory-button primary"><?= $editId > 0 ? 'Save customer' : 'Add customer' ?></button>
                    <?php if ($editId > 0): ?><a class="directory-button" href="<?= $esc($returnUrl) ?>">Cancel</a><?php endif; ?>
                </div>
            </form>
        </details>
    <?php endif; ?>

    <section class="directory-panel">
        <form id="directorySearchForm" action="customerdatabase.php" method="get" class="directory-toolbar">
            <?php if ($birthdaysOnly): ?><input type="hidden" name="birthdays" value="today"><?php endif; ?>
            <label for="directorySearch">Search <?= $birthdaysOnly ? "today's birthdays" : 'customers' ?></label>
            <input id="directorySearch" type="search" name="search" value="<?= $esc($search) ?>" placeholder="<?= $canViewBirth ? 'Name, mobile, address or date of birth' : 'Name, mobile or address' ?>">
            <button class="directory-button" type="submit">Search</button>
            <a class="directory-button" href="<?= $esc($directoryUrl(['search' => ''])) ?>">Clear</a>
        </form>
        <div id="directoryResults">
            <?php require __DIR__ . '/customer-directory-results.php'; ?>
        </div>
    </section>

    <details class="directory-panel directory-sources">
        <summary>Customer data sources</summary>
        <p><?= $esc(implode(', ', array_column($sources, 0))) ?></p>
    </details>

    <?php if ($canMessage): ?>
        <dialog id="directoryMessageDialog" aria-labelledby="directoryMessageTitle">
            <form id="directoryMessageForm" method="post">
                <h2 id="directoryMessageTitle">Send WhatsApp message</h2>
                <p id="directoryMessageRecipient"></p>
                <input type="hidden" name="csrf_token" value="<?= $esc($csrf) ?>">
                <input type="hidden" name="action">
                <input type="hidden" name="profile_key">
                <input type="hidden" name="recipient_phone">
                <label>Message<textarea name="message" rows="4" required></textarea></label>
                <p id="directoryMessageFeedback" role="status" hidden></p>
                <div class="directory-actions">
                    <button type="submit" class="directory-button primary">Send WhatsApp</button>
                    <button type="button" class="directory-button" id="directoryMessageCancel">Cancel</button>
                </div>
            </form>
        </dialog>
    <?php endif; ?>
</main>
<script src="../includes/responsive-tables.js"></script>
</body>
</html>
