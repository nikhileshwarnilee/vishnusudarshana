<?php
require_once (is_file(__DIR__ . '/includes/permissions.php') ? __DIR__ . '/includes/permissions.php' : dirname(__DIR__) . '/includes/permissions.php');
$isBirthdayOptInPost = $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['birthday_opt_in']);
admin_enforce_mapped_permission($isBirthdayOptInPost ? 'edit' : 'auto');
// admin/cif/clients.php
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../helpers/cif_birthday_whatsapp.php';

$msg = $_SESSION['cif_birthday_message'] ?? '';
unset($_SESSION['cif_birthday_message']);
$edit_id = isset($_GET['edit']) ? (int)$_GET['edit'] : 0;
$clientForm = [];
$birthdaysOnly = ($_GET['birthdays'] ?? '') === 'today';
$search = is_string($_GET['search'] ?? null) ? trim($_GET['search']) : '';
$canEditBirthdayOptIn = vs_admin_can_access_route((int) $_SESSION['user_id'], 'cif/clients.php', 'edit');
$clientsUrl = static function (bool $birthdays, string $search = '', int $page = 1): string {
    $params = [];
    if ($birthdays) {
        $params['birthdays'] = 'today';
    }
    if ($search !== '') {
        $params['search'] = $search;
    }
    if ($page > 1) {
        $params['page'] = $page;
    }
    return 'clients.php' . ($params ? '?' . http_build_query($params) : '');
};

if ($canEditBirthdayOptIn) {
    $_SESSION['cif_birthday_csrf'] ??= bin2hex(random_bytes(32));
}

if ($isBirthdayOptInPost) {
    $csrf = $_POST['csrf_token'] ?? '';
    $optIn = $_POST['birthday_opt_in'];
    if (!$canEditBirthdayOptIn || !is_string($csrf) || !hash_equals($_SESSION['cif_birthday_csrf'], $csrf)) {
        http_response_code(403);
        $msg = 'The form expired. Refresh the page and try again.';
    } elseif (!in_array($optIn, ['0', '1'], true)) {
        http_response_code(400);
        $msg = 'Choose a valid WhatsApp birthday preference.';
    } else {
        $clientId = (int) ($_POST['birthday_client_id'] ?? 0);
        $profile = getCifClientProfiles($pdo)[$clientId] ?? [];
        $phone = $profile['whatsapp_number'] ?? '';
        if ($phone === '' || ($_POST['birthday_phone'] ?? '') !== $phone) {
            $msg = 'The client mobile number changed. Refresh the page and try again.';
        } else {
            setCifBirthdayOptIn($pdo, $phone, $optIn === '1');
            $_SESSION['cif_birthday_message'] = $optIn === '1' ? 'Birthday WhatsApp opt-in recorded.' : 'Birthday WhatsApp opt-in removed.';
            header('Location: ' . $clientsUrl($birthdaysOnly, $search, max(1, (int) ($_GET['page'] ?? 1))), true, 303);
            exit;
        }
    }
}

// Handle add or update
if (!$isBirthdayOptInPost && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['name'])) {
    $id = max(0, (int) ($_POST['edit_id'] ?? 0));
    $clientForm = ['id' => $id];
    foreach (['name', 'mobile', 'address', 'dob', 'birth_time', 'birth_place'] as $field) {
        $clientForm[$field] = is_string($_POST[$field] ?? null) ? trim($_POST[$field]) : '';
    }
    $dob = cifClientBirthDate($clientForm['dob']);
    $birthTime = cifClientBirthTime($clientForm['birth_time']);
    if ($clientForm['name'] === '') {
        $msg = 'Name is required.';
    } elseif ($clientForm['dob'] !== '' && $dob === null) {
        $msg = 'Enter a valid date of birth.';
    } elseif ($clientForm['birth_time'] !== '' && $birthTime === null) {
        $msg = 'Enter a valid birth time.';
    } else {
        $values = [$clientForm['name'], $clientForm['mobile'], $clientForm['address'], $dob, $birthTime, $clientForm['birth_place']];
        try {
            if ($id > 0) {
                $stmt = $pdo->prepare('UPDATE cif_clients SET name=?, mobile=?, address=?, dob=?, birth_time=?, birth_place=? WHERE id=?');
                $values[] = $id;
            } else {
                $stmt = $pdo->prepare('INSERT INTO cif_clients (name, mobile, address, dob, birth_time, birth_place) VALUES (?, ?, ?, ?, ?, ?)');
            }
            $stmt->execute($values);
            $_SESSION['cif_birthday_message'] = $id > 0 ? 'Client updated!' : 'Client added!';
            header('Location: ' . $clientsUrl($birthdaysOnly, $search), true, 303);
            exit;
        } catch (PDOException $exception) {
            error_log('CIF client save failed (SQLSTATE ' . $exception->getCode() . ').');
            $msg = 'Unable to save the client. Please try again.';
        }
    }
}

// Handle delete
if (isset($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    $pdo->prepare('DELETE FROM cif_clients WHERE id = ?')->execute([$id]);
    header('Location: clients.php');
    exit;
}

// If editing, fetch the client
if ($clientForm === [] && $edit_id > 0) {
    $stmt = $pdo->prepare('SELECT * FROM cif_clients WHERE id = ?');
    $stmt->execute([$edit_id]);
    $clientForm = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
}

$isEditingClient = !empty($clientForm['id']);
$profiles = getCifClientProfiles($pdo);
$birthdayToday = cifBirthdayToday();
$todayBirthdays = cifClientsWithBirthday($profiles, $birthdayToday);
$optIns = getCifBirthdayOptIns($pdo);
$matchingClients = cifClientsMatchingSearch($birthdaysOnly ? $todayBirthdays : $profiles, $search);
$perPage = 10;
$total_pages = max(1, (int) ceil(count($matchingClients) / $perPage));
$page = min($total_pages, max(1, (int) ($_GET['page'] ?? 1)));
$clients = array_slice($matchingClients, ($page - 1) * $perPage, $perPage);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>CIF Clients</title>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<link rel="stylesheet" href="../includes/responsive-tables.css">
<style>
body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: #f7f7fa; margin: 0; }
.admin-container { max-width: 1400px; margin: 0 auto; padding: 24px 12px; }
h1 { color: #800000; margin-bottom: 18px; }
.summary-cards { display: flex; gap: 18px; margin-bottom: 24px; flex-wrap: wrap; }
.summary-card { flex: 1 1 180px; background: #fffbe7; border-radius: 14px; padding: 16px; text-align: center; box-shadow: 0 2px 8px #e0bebe22; text-decoration: none; }
.summary-card[aria-current="true"], .summary-card:hover { outline: 2px solid #800000; }
.birthday-opt-in-form { display: inline-block; margin-left: 5px; }
.summary-count { font-size: 2.2em; font-weight: 700; color: #800000; }
.summary-label { font-size: 1em; color: #444; }
.summary-date { margin-top: 4px; font-size: 0.85em; color: #555; }
@media (max-width: 700px) { .summary-cards { flex-direction: column; } }
.filter-bar { display: flex; gap: 12px; align-items: center; margin-bottom: 18px; flex-wrap: wrap; }
.filter-bar input { min-width: 220px; padding: 7px 12px; border-radius: 6px; font-size: 1em; border: 1px solid #ddd; }
.filter-bar .btn-main { padding: 8px 16px; background: #800000; color: #fff; border: none; border-radius: 6px; font-weight: 600; cursor: pointer; }
.filter-bar .btn-main:hover { background: #600000; }
table { width: 100%; border-collapse: collapse; background: #fff; box-shadow: 0 2px 12px #e0bebe22; border-radius: 12px; table-layout: auto; font-size: 0.85em; }
table th, table td { padding: 8px 6px; text-align: left; border-bottom: 1px solid #f3caca; white-space: nowrap; }
table thead { background: #f9eaea; color: #800000; font-size: 0.9em; font-weight: 600; }
table td { font-size: 0.95em; }
table tbody tr:hover { background: #f3f7fa; }
.page-link { display: inline-block; padding: 8px 14px; margin: 0 2px; border-radius: 6px; background: #f9eaea; color: #800000; font-weight: 600; text-decoration: none; }
.page-link:hover { background: #800000; color: #fff; }
.page-link.active { background: #800000; color: #fff; }
</style>
</head>
<body>
<?php include __DIR__ . '/../includes/top-menu.php'; ?>
<div class="admin-container">
    <h1>CIF Clients</h1>
    <div class="summary-cards">
        <a class="summary-card" href="<?= htmlspecialchars($clientsUrl(false)) ?>" <?= !$birthdaysOnly ? 'aria-current="true"' : '' ?>>
            <div class="summary-count"><?= count($profiles) ?></div>
            <div class="summary-label">All Clients</div>
        </a>
        <a class="summary-card" href="<?= htmlspecialchars($clientsUrl(true)) ?>" <?= $birthdaysOnly ? 'aria-current="true"' : '' ?>>
            <div class="summary-count"><?= count($todayBirthdays) ?></div>
            <div class="summary-label">Today’s Birthdays</div>
            <div class="summary-date"><?= htmlspecialchars($birthdayToday->format('d F')) ?></div>
        </a>
    </div>
    <div style="background:#fff;padding:24px;border-radius:12px;box-shadow:0 2px 8px rgba(139,21,56,0.08);">
        <h2 style="color:var(--maroon);"> <?= $isEditingClient ? 'Edit Client' : 'Add Client' ?> </h2>
        <?php if ($msg): ?>
            <div style="color: var(--maroon); font-weight: 600; margin-bottom: 12px;"> <?= htmlspecialchars($msg) ?> </div>
        <?php endif; ?>
        <form method="post" style="display:flex;gap:18px;align-items:center;flex-wrap:wrap;margin-bottom:24px;">
            <div style="position:relative;">
                <input type="text" name="name" id="clientNameInput" placeholder="Name" required style="padding:8px 12px;border-radius:6px;border:1px solid #ccc;font-size:1em;" value="<?= htmlspecialchars($clientForm['name'] ?? '') ?>">
                <div id="clientSearchResults" style="display:none;position:absolute;top:110%;left:0;z-index:10;background:#fff;border:1px solid #ccc;border-radius:8px;box-shadow:0 2px 8px #e0bebe22;min-width:220px;max-height:220px;overflow-y:auto;"></div>
            </div>
            <input type="text" name="mobile" placeholder="Mobile No" style="padding:8px 12px;border-radius:6px;border:1px solid #ccc;font-size:1em;" value="<?= htmlspecialchars($clientForm['mobile'] ?? '') ?>">
            <input type="text" name="address" placeholder="Address" style="padding:8px 12px;border-radius:6px;border:1px solid #ccc;font-size:1em;min-width:180px;" value="<?= htmlspecialchars($clientForm['address'] ?? '') ?>">
            <input type="date" name="dob" placeholder="DOB" style="padding:8px 12px;border-radius:6px;border:1px solid #ccc;font-size:1em;" value="<?= htmlspecialchars(cifClientBirthDate((string) ($clientForm['dob'] ?? '')) ?? '') ?>">
            <input type="time" name="birth_time" placeholder="Birth Time" step="1" style="padding:8px 12px;border-radius:6px;border:1px solid #ccc;font-size:1em;" value="<?= htmlspecialchars(cifClientBirthTime((string) ($clientForm['birth_time'] ?? '')) ?? '') ?>">
            <input type="text" name="birth_place" placeholder="Birth Place" style="padding:8px 12px;border-radius:6px;border:1px solid #ccc;font-size:1em;" value="<?= htmlspecialchars($clientForm['birth_place'] ?? '') ?>">
            <?php if ($isEditingClient): ?>
                <input type="hidden" name="edit_id" value="<?= (int) $clientForm['id'] ?>">
            <?php endif; ?>
            <button type="submit" style="padding:10px 22px;background:#28a745;color:#fff;border:none;border-radius:6px;font-weight:600;">
                <?= $isEditingClient ? 'Update Client' : 'Add Client' ?>
            </button>
            <?php if ($isEditingClient): ?>
                <a href="clients.php" style="padding:10px 22px;background:#6c757d;color:#fff;border:none;border-radius:6px;font-weight:600;text-decoration:none;">Cancel</a>
            <?php endif; ?>
        </form>
        <h2 style="color:#800000;"><?= $birthdaysOnly ? 'Today’s Birthdays' : 'Clients List' ?></h2>
        <form id="clientsSearchForm" method="get" action="clients.php" class="filter-bar" style="margin-bottom:18px;gap:12px;align-items:center;">
            <?php if ($birthdaysOnly): ?><input type="hidden" name="birthdays" value="today"><?php endif; ?>
            <input type="text" name="search" id="searchInput" value="<?= htmlspecialchars($search) ?>" placeholder="Search clients or date of birth" style="min-width:220px;padding:7px 12px;border-radius:6px;font-size:1em;border:1px solid #ddd;">
            <button type="submit" class="btn-main">Search</button>
        </form>
        <div id="clientsAjaxResult">
        <table style="width:100%;border-collapse:collapse;background:#fff;box-shadow:0 2px 8px #e0bebe22;border-radius:12px;overflow:hidden;">
            <thead>
                <tr style="background:#f9eaea;color:#800000;">
                    <th style="padding:12px 10px;">#</th>
                    <th style="padding:12px 10px;">Name</th>
                    <th style="padding:12px 10px;">Mobile</th>
                    <th style="padding:12px 10px;">Address</th>
                    <th style="padding:12px 10px;">DOB</th>
                    <th style="padding:12px 10px;">Birth Time</th>
                    <th style="padding:12px 10px;">Birth Place</th>
                    <th style="padding:12px 10px;">WhatsApp Birthday Wishes</th>
                    <th style="padding:12px 10px;">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($clients)): ?>
                    <tr><td colspan="9" style="text-align:center;color:#777;padding:24px;"><?= $birthdaysOnly && $search === '' ? 'No birthdays today.' : 'No clients found.' ?></td></tr>
                <?php else: foreach ($clients as $c): ?>
                    <tr id="client-row-<?= (int)$c['id'] ?>">
                        <td style="padding:10px;"> <?= (int)$c['id'] ?> </td>
                        <td style="padding:10px;">
                            <span class="client-view-<?= (int)$c['id'] ?>"> <?= htmlspecialchars($c['name']) ?> </span>
                            <input type="text" name="name" value="<?= htmlspecialchars($c['name']) ?>" required class="client-edit-<?= (int)$c['id'] ?>" style="display:none;padding:6px 10px;border-radius:6px;border:1px solid #ccc;font-size:0.9em;width:120px;" form="client-form-<?= (int)$c['id'] ?>">
                        </td>
                        <td style="padding:10px;">
                            <span class="client-view-<?= (int)$c['id'] ?>"> <?= htmlspecialchars(vs_format_mobile_for_display($c['mobile'] ?? '')) ?> </span>
                            <input type="text" name="mobile" value="<?= htmlspecialchars($c['mobile']) ?>" class="client-edit-<?= (int)$c['id'] ?>" style="display:none;padding:6px 10px;border-radius:6px;border:1px solid #ccc;font-size:0.9em;width:100px;" form="client-form-<?= (int)$c['id'] ?>">
                        </td>
                        <td style="padding:10px;">
                            <span class="client-view-<?= (int)$c['id'] ?>"> <?= htmlspecialchars($c['address']) ?> </span>
                            <input type="text" name="address" value="<?= htmlspecialchars($c['address']) ?>" class="client-edit-<?= (int)$c['id'] ?>" style="display:none;padding:6px 10px;border-radius:6px;border:1px solid #ccc;font-size:0.9em;width:140px;" form="client-form-<?= (int)$c['id'] ?>">
                        </td>
                        <td style="padding:10px;">
                            <span class="client-view-<?= (int)$c['id'] ?>" data-no-date-format="1"><?= $c['dob'] !== null ? htmlspecialchars((new DateTimeImmutable($c['dob']))->format('d F Y')) : '' ?></span>
                            <input type="date" name="dob" value="<?= htmlspecialchars((string) $c['dob']) ?>" class="client-edit-<?= (int)$c['id'] ?>" style="display:none;padding:6px 10px;border-radius:6px;border:1px solid #ccc;font-size:0.9em;width:130px;" form="client-form-<?= (int)$c['id'] ?>">
                        </td>
                        <td style="padding:10px;">
                            <span class="client-view-<?= (int)$c['id'] ?>"> <?= htmlspecialchars($c['birth_time']) ?> </span>
                            <input type="time" name="birth_time" step="1" value="<?= htmlspecialchars(cifClientBirthTime($c['birth_time']) ?? '') ?>" class="client-edit-<?= (int)$c['id'] ?>" style="display:none;padding:6px 10px;border-radius:6px;border:1px solid #ccc;font-size:0.9em;width:100px;" form="client-form-<?= (int)$c['id'] ?>">
                        </td>
                        <td style="padding:10px;">
                            <span class="client-view-<?= (int)$c['id'] ?>"> <?= htmlspecialchars($c['birth_place']) ?> </span>
                            <input type="text" name="birth_place" value="<?= htmlspecialchars($c['birth_place']) ?>" class="client-edit-<?= (int)$c['id'] ?>" style="display:none;padding:6px 10px;border-radius:6px;border:1px solid #ccc;font-size:0.9em;width:120px;" form="client-form-<?= (int)$c['id'] ?>">
                        </td>
                        <td style="padding:10px;">
                            <?php if ($c['whatsapp_number'] !== ''): ?>
                                <?php $optedIn = isset($optIns[$c['whatsapp_number']]); ?>
                                <?= $optedIn ? 'Opted in' : 'No opt-in recorded' ?>
                                <?php if ($canEditBirthdayOptIn): ?>
                                    <form method="post" action="<?= htmlspecialchars($clientsUrl($birthdaysOnly, $search, $page)) ?>" class="birthday-opt-in-form">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['cif_birthday_csrf']) ?>">
                                        <input type="hidden" name="birthday_client_id" value="<?= (int) $c['id'] ?>">
                                        <input type="hidden" name="birthday_phone" value="<?= htmlspecialchars($c['whatsapp_number']) ?>">
                                        <button type="submit" name="birthday_opt_in" value="<?= $optedIn ? '0' : '1' ?>"><?= $optedIn ? 'Remove opt-in' : 'Record opt-in' ?></button>
                                    </form>
                                <?php endif; ?>
                            <?php else: ?>
                                No valid mobile
                            <?php endif; ?>
                        </td>
                        <td style="padding:10px;">
                            <span class="client-view-<?= (int)$c['id'] ?>">
                                <button type="button" onclick="toggleEditClient(<?= (int)$c['id'] ?>)" style="padding:6px 14px;background:#007bff;color:#fff;border:none;border-radius:6px;font-weight:600;margin-right:8px;cursor:pointer;">Edit</button>
                                <a href="clients.php?delete=<?= (int)$c['id'] ?>" onclick="return confirm('Delete this client?');" style="padding:6px 14px;background:#dc3545;color:#fff;border-radius:6px;text-decoration:none;font-weight:600;">Delete</a>
                            </span>
                            <form id="client-form-<?= (int)$c['id'] ?>" method="post" class="client-edit-<?= (int)$c['id'] ?>" style="display:none;">
                                <input type="hidden" name="edit_id" value="<?= (int)$c['id'] ?>">
                                <button type="submit" style="padding:6px 14px;background:#28a745;color:#fff;border:none;border-radius:6px;font-weight:600;margin-right:8px;">Save</button>
                                <button type="button" onclick="toggleEditClient(<?= (int)$c['id'] ?>)" style="padding:6px 14px;background:#6c757d;color:#fff;border:none;border-radius:6px;font-weight:600;">Cancel</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
        <div style="margin-top:18px;text-align:center;">
            <?php
            $startPage = max(1, $page - 2);
            $endPage = min($total_pages, $page + 2);
            $pageLinks = array_unique(array_merge([1], range($startPage, $endPage), [$total_pages]));
            $previousPage = 0;
            ?>
            <?php foreach ($pageLinks as $pageNumber): ?>
                <?php if ($pageNumber > $previousPage + 1): ?><span aria-hidden="true">&hellip;</span><?php endif; ?>
                <a href="<?= htmlspecialchars($clientsUrl($birthdaysOnly, $search, $pageNumber)) ?>" class="page-link<?= $pageNumber === $page ? ' active' : '' ?>" data-page="<?= $pageNumber ?>" <?= $pageNumber === $page ? 'aria-current="page"' : '' ?>><?= $pageNumber ?></a>
                <?php $previousPage = $pageNumber; ?>
            <?php endforeach; ?>
        </div>
        </div>
    </div>
</div>
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script>
var clientsRequest;
function loadClientsAjax(page) {
    var data = $('#clientsSearchForm').serialize();
    if (page) data += '&page=' + page;
    if (clientsRequest) clientsRequest.abort();
    clientsRequest = $.get(window.location.pathname, data, function(res) {
        var html = $(res).find('#clientsAjaxResult').html();
        $('#clientsAjaxResult').html(html);
    });
}
$('#searchInput').on('input', function() {
    loadClientsAjax(1);
});
$('#clientsSearchForm').on('submit', function() {
    loadClientsAjax(1);
    return false;
});
$(document).on('click', '.page-link', function(e) {
    e.preventDefault();
    var page = $(this).data('page');
    loadClientsAjax(page);
});
document.addEventListener('DOMContentLoaded', function() {
  var nameInput = document.getElementById('clientNameInput');
  var resultsBox = document.getElementById('clientSearchResults');
  if (!nameInput || !resultsBox) return;

  let hideTimeout;

  nameInput.addEventListener('input', function() {
    const q = nameInput.value.trim();
    if (q.length < 2) {
      resultsBox.style.display = 'none';
      resultsBox.innerHTML = '';
      return;
    }
    fetch('ajax_search_clients.php?q=' + encodeURIComponent(q))
      .then(r => r.json())
      .then(list => {
        if (nameInput.value.trim() !== q) return;
        resultsBox.replaceChildren();
        if (!list.length) {
          resultsBox.textContent = 'No matches found';
        } else {
          list.forEach(c => {
            const option = document.createElement('button');
            option.type = 'button';
            option.style.cssText = 'display:block;width:100%;padding:8px;text-align:left;';
            option.textContent = c.mobile ? c.name + ' (' + c.mobile + ')' : c.name;
            option.addEventListener('click', function() {
              nameInput.value = c.name;
              resultsBox.style.display = 'none';
            });
            resultsBox.append(option);
          });
        }
        resultsBox.style.display = 'block';
      });
  });

  nameInput.addEventListener('blur', function() {
    hideTimeout = setTimeout(() => { resultsBox.style.display = 'none'; }, 200);
  });
  resultsBox.addEventListener('mousedown', function() {
    clearTimeout(hideTimeout);
  });
});

function toggleEditClient(id) {
    const viewEls = document.querySelectorAll('.client-view-' + id);
    const editEls = document.querySelectorAll('.client-edit-' + id);
    viewEls.forEach(el => el.style.display = el.style.display === 'none' ? '' : 'none');
    editEls.forEach(el => el.style.display = el.style.display === 'none' ? '' : 'none');
}
</script>
<script src="../includes/responsive-tables.js"></script>
</body>
</html>

