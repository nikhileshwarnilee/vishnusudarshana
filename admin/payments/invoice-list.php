<?php
require_once __DIR__ . '/../includes/permissions.php';
admin_enforce_mapped_permission('view');
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/billing-follow-up.php';
header('Cache-Control: private, no-store');

$billingUserId = (int) $_SESSION['user_id'];
$canViewInvoices = vs_admin_can_access_operation($billingUserId, 'payments/invoice-list.php', 'invoices');
$canViewDues = vs_admin_can_access_operation($billingUserId, 'payments/invoice-list.php', 'dues');
$canWriteInvoiceNote = $canViewInvoices && vs_admin_can_access_operation($billingUserId, 'payments/invoice-list.php', 'invoice_note');
$canWriteDuesNote = $canViewDues && vs_admin_can_access_operation($billingUserId, 'payments/invoice-list.php', 'dues_note');
$saveSort = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_sort';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$saveSort) {
    billingSaveFollowUp($pdo, $billingUserId, $canWriteInvoiceNote, $canWriteDuesNote);
}
$_SESSION['billing_note_csrf'] ??= bin2hex(random_bytes(32));
$today = date('Y-m-d');
$canCollect = $canViewDues && vs_admin_can_access_route($billingUserId, 'payments/collect-payment.php', 'edit');
$canMessage = ($canViewInvoices || $canViewDues) && vs_admin_can_access_operation($billingUserId, 'payments/send_due_reminder.php', 'message');
$canRemindAll = $canViewDues && vs_admin_can_access_operation($billingUserId, 'payments/send_due_reminder.php', 'bulk');
$canEditInvoices = $canViewInvoices && vs_admin_can_access_route($billingUserId, 'payments/edit-invoice.php', 'edit');
$canDeleteInvoices = $canViewInvoices && vs_admin_can_access_route($billingUserId, 'payments/delete-invoice.php', 'delete');
$canViewPayments = vs_admin_can_access_route($billingUserId, 'payments/view-customer-payments.php', 'view');
$canCreateInvoice = vs_admin_can_access_route($billingUserId, 'payments/create-invoice.php', 'view');
$canEditCustomerMobile = vs_admin_can_access_route($billingUserId, 'payments/update_customer_mobile.php');

$inlineInvoices = ($_GET['inline'] ?? '') === '1';
$preload = !$inlineInvoices && ($_GET['preload'] ?? '') === '1';
$requestedView = $_GET['view'] ?? '';
if (($inlineInvoices && !$canViewInvoices)
    || ($preload && !(($requestedView === 'dues' && $canViewDues) || ($requestedView === 'invoices' && $canViewInvoices)))) {
    http_response_code(403);
    exit;
}

$isDues = !$inlineInvoices && $canViewDues && (($_GET['view'] ?? '') !== 'invoices' || !$canViewInvoices);
$canRemind = ($isDues ? $canViewDues : $canViewInvoices && vs_admin_can_access_route($billingUserId, 'payments/view-invoice.php', 'view'))
    && vs_admin_can_access_operation($billingUserId, 'payments/send_due_reminder.php', $isDues ? 'customer_reminder' : 'invoice_reminder');
$view = $isDues ? 'dues' : 'invoices';
$canWriteNote = $isDues ? $canWriteDuesNote : $canWriteInvoiceNote;
if ($preload || $inlineInvoices) {
    session_write_close();
}
$search = is_string($_GET['search'] ?? null) ? trim($_GET['search']) : '';
$customerId = max(0, (int) ($_GET['customer_id'] ?? 0));
$readDate = static function ($value): string {
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
        return '';
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value ? $value : '';
};
$from = $readDate($_GET['from_date'] ?? '');
$to = $readDate($_GET['to_date'] ?? '');
$status = $_GET['status'] ?? ($isDues ? 'pending' : 'all');
if (!in_array($status, ['all', 'pending', 'paid'], true)) {
    $status = $isDues ? 'pending' : 'all';
}

$sortOptions = ['invoice_date' => 'Invoice date', 'added' => 'Date added', 'pending' => 'Pending days', 'balance' => 'Balance'];
$sort = $isDues ? 'balance' : 'invoice_date';
$direction = 'desc';
$sortError = '';
$validSort = static fn ($value): bool => is_string($value) && isset($sortOptions[$value]);
$validDirection = static fn ($value): bool => in_array($value, ['asc', 'desc'], true);
// Explicit links can override the defaults for a visit. Only the sort form saves them.
if (!$validSort($_GET['sort'] ?? null) || !$validDirection($_GET['direction'] ?? null)) {
    try {
        $preference = $pdo->prepare('SELECT sort_field, sort_direction FROM billing_sort_preferences WHERE user_id = ?');
        $preference->execute([$billingUserId]);
        $saved = $preference->fetch(PDO::FETCH_ASSOC);
        if ($saved && $validSort($saved['sort_field']) && $validDirection($saved['sort_direction'])) {
            $sort = $saved['sort_field'];
            $direction = $saved['sort_direction'];
        }
    } catch (PDOException $error) {
        if ($error->getCode() !== '42S02') {
            throw $error;
        }
    }
}
if ($validSort($_GET['sort'] ?? null)) $sort = $_GET['sort'];
if ($validDirection($_GET['direction'] ?? null)) $direction = $_GET['direction'];
$dir = strtoupper($direction);
$pageSizes = [15, 25, 50, 100];
$perPage = (int) ($_GET['per_page'] ?? 15);
if (!in_array($perPage, $pageSizes, true)) {
    $perPage = 15;
}
$filters = ['view' => $view, 'search' => $search, 'from_date' => $from, 'to_date' => $to,
    'customer_id' => $customerId, 'status' => $status, 'per_page' => $perPage];
if (isset($_GET['sort']) || isset($_GET['direction'])) {
    $filters += ['sort' => $sort, 'direction' => $direction];
}
$billingUrl = static function (array $changes = []) use ($filters): string {
    $params = array_filter(array_replace($filters, $changes), static fn ($value) => $value !== '' && $value !== 0);
    return 'invoice-list.php?' . http_build_query($params);
};
if ($saveSort) {
    $csrf = $_POST['csrf_token'] ?? null;
    if ($inlineInvoices || $preload || !is_string($csrf) || !hash_equals($_SESSION['billing_note_csrf'], $csrf)
        || !($isDues ? $canViewDues : $canViewInvoices)) {
        vs_admin_permission_denied('Refresh the billing page and try again.');
    }
    if (!$validSort($_POST['sort'] ?? null) || !$validDirection($_POST['direction'] ?? null)) {
        http_response_code(400);
        exit('Invalid sort selection.');
    }
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS billing_sort_preferences (
            user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            sort_field VARCHAR(20) NOT NULL,
            sort_direction VARCHAR(4) NOT NULL
        ) ENGINE=InnoDB");
        $save = $pdo->prepare('INSERT INTO billing_sort_preferences (user_id, sort_field, sort_direction)
            VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE sort_field = VALUES(sort_field), sort_direction = VALUES(sort_direction)');
        $save->execute([$billingUserId, $_POST['sort'], $_POST['direction']]);
        header('Location: ' . $billingUrl(['sort' => '', 'direction' => '']), true, 303);
        exit;
    } catch (PDOException $error) {
        error_log('Billing sort preference save failed: ' . $error->getCode());
        $sortError = 'Could not save your sorting preference. Please try again.';
    }
}
$esc = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$money = static fn ($value): string => '₹' . number_format((float) $value, 2);
$queryBilling = static function (string $sql, array $params = []) use ($pdo): PDOStatement {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
};

$where = [];
$params = [];
if ($customerId > 0) {
    $where[] = $isDues ? 'c.id = ?' : 'i.customer_id = ?';
    $params[] = $customerId;
}
if ($from !== '') {
    $where[] = 'i.invoice_date >= ?';
    $params[] = $from;
}
if ($to !== '') {
    $where[] = 'i.invoice_date <= ?';
    $params[] = $to;
}
if ($search !== '') {
    $terms = ['c.name LIKE ?', 'c.mobile LIKE ?', 'c.address LIKE ?'];
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like);
    if (!$isDues) {
        $terms[] = 'i.notes LIKE ?';
        $terms[] = 'EXISTS (SELECT 1 FROM invoice_items si WHERE si.invoice_id = i.id AND si.product_name LIKE ?)';
        array_push($params, $like, $like);
        if (preg_match('/^(?:INV[-# ]*)?#?(\d+)$/iD', $search, $idMatch)) {
            $terms[] = 'i.id = ?';
            $params[] = (int) $idMatch[1];
        }
    }
    $where[] = '(' . implode(' OR ', $terms) . ')';
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$balanceSql = 'GREATEST(COALESCE(i.total_amount, 0) - COALESCE(i.paid_amount, 0), 0)';
$pendingDate = "CASE WHEN $balanceSql > 0 THEN NULLIF(i.invoice_date, '0000-00-00') END";
$added = "COALESCE(NULLIF(i.created_at, '0000-00-00 00:00:00'), i.invoice_date)";
if ($isDues) {
    // A customer's oldest or newest matching invoice determines their position.
    $aggregate = $direction === 'asc' ? 'MIN' : 'MAX';
    $relevant = $status === 'pending' ? "$balanceSql > 0" : 'i.id IS NOT NULL';
    $records = "SELECT c.id AS customer_id, c.name AS customer_name, c.mobile, c.address,
        MIN($pendingDate) AS pending_since,
        $aggregate(CASE WHEN $relevant THEN i.invoice_date END) AS invoice_date,
        $aggregate(CASE WHEN $relevant THEN $added END) AS added,
        COUNT(i.id) AS invoice_count, COALESCE(SUM(i.total_amount), 0) AS billed,
        COALESCE(SUM(i.paid_amount), 0) AS paid, SUM($balanceSql) AS balance
        FROM customers c LEFT JOIN invoices i ON i.customer_id = c.id
        $whereSql GROUP BY c.id, c.name, c.mobile, c.address";
    $tieBreak = 'customer_name ASC, customer_id ASC';
} else {
    $records = "SELECT i.id, i.customer_id, i.invoice_date, i.notes, i.total_qty, i.total_amount AS billed,
        $pendingDate AS pending_since, $added AS added,
        COALESCE(i.paid_amount, 0) AS paid, $balanceSql AS balance,
        c.name AS customer_name, c.mobile
        FROM invoices i LEFT JOIN customers c ON c.id = i.customer_id $whereSql";
    $tieBreak = "id $dir";
}
$order = $sort === 'pending'
    ? "pending_since IS NULL, pending_days $dir, $tieBreak"
    : "$sort IS NULL, $sort $dir, $tieBreak";
$statusSql = $status === 'pending' ? ' WHERE balance > 0' : ($status === 'paid' ? ' WHERE balance = 0' : '');
$resultsSql = "FROM ($records) AS billing_records$statusSql";
$billingTotals = $queryBilling("SELECT COUNT(*) AS row_count, COALESCE(SUM(billed), 0) AS billed,
    COALESCE(SUM(paid), 0) AS paid, COALESCE(SUM(balance), 0) AS balance $resultsSql", $params)->fetch(PDO::FETCH_ASSOC);
$totalPages = max(1, (int) ceil($billingTotals['row_count'] / $perPage));
$page = min($totalPages, max(1, (int) ($_GET['page'] ?? 1)));
$offset = ($page - 1) * $perPage;
$limit = $preload ? intdiv(200, $perPage) * $perPage : $perPage;
$items = $isDues ? '' : ", (SELECT GROUP_CONCAT(ii.product_name ORDER BY ii.id SEPARATOR ', ')
    FROM invoice_items ii WHERE ii.invoice_id = listed.id) AS items";
$billingRows = $queryBilling("SELECT listed.* $items FROM (
    SELECT *, GREATEST(0, DATEDIFF(?, pending_since)) AS pending_days
    $resultsSql ORDER BY $order LIMIT $limit OFFSET $offset
) listed ORDER BY $order", array_merge([$today], $params))->fetchAll(PDO::FETCH_ASSOC);
$followUps = billingFollowUps($pdo, $view, array_column($billingRows, $isDues ? 'customer_id' : 'id'));
if ($preload) {
    header('Content-Type: application/json; charset=utf-8');
    // Repeated table markup compresses well, even on hosts without HTTP compression.
    if (function_exists('ob_gzhandler') && !ini_get('zlib.output_compression')
        && !in_array('ob_gzhandler', ob_list_handlers(), true) && !empty($_SERVER['HTTP_ACCEPT_ENCODING'])) {
        ob_start('ob_gzhandler');
    }
    $pages = [];
    $chunks = array_chunk($billingRows, $perPage);
    foreach ($chunks ?: [[]] as $billingRows) {
        ob_start();
        require __DIR__ . '/billing-list-results.php';
        $pages[$page] = ob_get_clean();
        $page++;
        $offset += $perPage;
    }
    echo json_encode(['view' => $view, 'status' => $status, 'sort' => $sort, 'direction' => $direction,
        'pages' => $pages, 'totalPages' => $totalPages, 'next' => $page <= $totalPages ? $page : null,
        'totals' => array_map($money, array_intersect_key($billingTotals, array_flip(['billed', 'paid', 'balance'])))],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
if (!$inlineInvoices) {
    $billingCustomers = $queryBilling('SELECT id, name, mobile FROM customers ORDER BY name ASC, id ASC')->fetchAll(PDO::FETCH_ASSOC);
    $todayCollected = $canViewDues || $canViewPayments
        ? $queryBilling('SELECT COALESCE(SUM(paid_amount), 0) FROM payments WHERE paid_date = ?', [$today])->fetchColumn() : null;
    $notice = [
        'updated' => 'Invoice updated.',
        'deleted' => 'Invoice deleted.',
        'notfound' => 'Invoice could not be found.',
        'collected' => 'Payment recorded.',
    ][is_string($_GET['msg'] ?? null) ? $_GET['msg'] : ''] ?? '';
}
?>
<?php if (!$inlineInvoices): ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Invoices &amp; Dues</title>
    <link rel="stylesheet" href="billing-workspace.css?v=3">
    <script src="billing-lists.js?v=2" defer></script>
    <script src="billing-workspace.js?v=2" defer></script>
</head>
<body>
<?php require_once __DIR__ . '/../includes/top-menu.php'; ?>
<main class="billing" data-note-csrf="<?= $esc($_SESSION['billing_note_csrf']) ?>">
    <header class="billing-header">
        <h1>Invoices &amp; Dues</h1>
        <div class="billing-actions">
            <?php if ($canCreateInvoice): ?><a class="billing-button primary" href="create-invoice.php">Create invoice</a><?php endif; ?>
        </div>
    </header>

    <div id="billingFeedback" class="billing-feedback" role="status" <?= $notice === '' ? 'hidden' : '' ?>><?= $esc($notice) ?></div>

    <section class="billing-metrics" aria-label="Billing totals">
        <div><span>Billed</span><strong data-total="billed"><?= $money($billingTotals['billed']) ?></strong></div>
        <div><span>Paid</span><strong data-total="paid"><?= $money($billingTotals['paid']) ?></strong></div>
        <div><span>Outstanding</span><strong data-total="balance" class="billing-outstanding"><?= $money($billingTotals['balance']) ?></strong></div>
        <?php if ($todayCollected !== null): ?><div><span>Collected today</span><strong><?= $money($todayCollected) ?></strong></div><?php endif; ?>
    </section>

    <section class="billing-card">
        <div class="billing-toolbar">
            <nav class="billing-tabs" aria-label="Billing views">
                <?php if ($canViewDues): ?><a href="<?= $esc($billingUrl(['view' => 'dues', 'status' => 'pending'])) ?>" <?= $isDues ? 'aria-current="page"' : '' ?>>Customer dues</a><?php endif; ?>
                <?php if ($canViewInvoices): ?><a href="<?= $esc($billingUrl(['view' => 'invoices', 'status' => 'all'])) ?>" <?= !$isDues ? 'aria-current="page"' : '' ?>>Invoices</a><?php endif; ?>
            </nav>
            <?php if ($canRemindAll): ?><button type="button" class="billing-button" data-billing-action="remind-all" <?= $isDues ? '' : 'hidden' ?>>Send WhatsApp reminders to all with dues</button><?php endif; ?>
        </div>

        <form class="billing-filters" method="get" action="invoice-list.php">
            <input type="hidden" name="view" value="<?= $view ?>">
            <label class="billing-search">Search<input type="search" name="search" value="<?= $esc($search) ?>" placeholder="<?= $isDues ? 'Name, mobile or address' : 'Invoice, customer, mobile or item' ?>"></label>
            <label>Customer<select name="customer_id"><option value="0">All customers</option>
                <?php foreach ($billingCustomers as $customer): ?>
                    <option value="<?= (int) $customer['id'] ?>" <?= (int) $customer['id'] === $customerId ? 'selected' : '' ?>><?= $esc($customer['name'] . ($customer['mobile'] ? ' · ' . $customer['mobile'] : '')) ?></option>
                <?php endforeach; ?>
            </select></label>
            <label>Status<select name="status">
                <option value="all" <?= $status === 'all' ? 'selected' : '' ?>>All</option>
                <option value="pending" <?= $status === 'pending' ? 'selected' : '' ?>>Pending</option>
                <option value="paid" <?= $status === 'paid' ? 'selected' : '' ?>><?= $isDues ? 'No dues' : 'Paid' ?></option>
            </select></label>
            <label>Invoice date from<input type="date" name="from_date" value="<?= $esc($from) ?>"></label>
            <label>Invoice date to<input type="date" name="to_date" value="<?= $esc($to) ?>"></label>
            <label>Rows per page<select name="per_page">
                <?php foreach ($pageSizes as $size): ?>
                    <option <?= $perPage === $size ? 'selected' : '' ?>><?= $size ?></option>
                <?php endforeach; ?>
            </select></label>
            <div class="billing-actions"><button type="submit" class="billing-button primary">Apply</button><a class="billing-clear" href="invoice-list.php?view=<?= $view ?>">Clear</a></div>
        </form>
        <form class="billing-sort" method="post" aria-label="List sorting">
            <input type="hidden" name="action" value="save_sort">
            <input type="hidden" name="csrf_token" value="<?= $esc($_SESSION['billing_note_csrf']) ?>">
            <label>Sort by<select name="sort">
                <?php foreach ($sortOptions as $key => $label): ?>
                    <option value="<?= $key ?>" <?= $sort === $key ? 'selected' : '' ?>><?= $label ?></option>
                <?php endforeach; ?>
            </select></label>
            <label>Order<select name="direction">
                <option value="desc" <?= $direction === 'desc' ? 'selected' : '' ?>>Descending</option>
                <option value="asc" <?= $direction === 'asc' ? 'selected' : '' ?>>Ascending</option>
            </select></label>
            <noscript><button type="submit" class="billing-button primary">Save sorting</button></noscript>
            <div class="billing-sort-help"><strong id="billingSortHint"></strong> Changes save automatically for both tabs on your account.</div>
            <?php if ($sortError): ?><div class="billing-feedback error" role="alert"><?= $esc($sortError) ?></div><?php endif; ?>
        </form>
        <p class="billing-list-help">Pending days start on the oldest unpaid invoice date in the selected period. Staff notes stay internal and save automatically.</p>
        <div id="billingResults" data-url="<?= $esc($billingUrl()) ?>" data-page="<?= $page ?>" data-pages="<?= $totalPages ?>">
<?php endif; ?>

    <?php if ($inlineInvoices): ?><div data-invoice-results><?php endif; ?>
        <?php require __DIR__ . '/billing-list-results.php'; ?>
    <?php if ($inlineInvoices): ?>
        </div>
        <?php return; ?>
    <?php endif; ?>
        </div>
    </section>

    <?php if ($canEditCustomerMobile) require __DIR__ . '/customer-mobile-dialog.php'; ?>

    <?php if ($canCollect || $canMessage): ?>
    <dialog id="billingDialog" class="billing-dialog" aria-labelledby="billingDialogTitle">
        <form id="billingActionForm">
            <header class="billing-dialog-header">
                <div><h2 id="billingDialogTitle"></h2><p id="billingDialogCustomer"></p></div>
                <button type="button" class="billing-button small" data-billing-action="close">Close</button>
            </header>
            <fieldset id="billingCollectFields">
                <div class="billing-payment-summary"><span id="billingAllocation"></span><strong id="billingPendingAmount"></strong></div>
                <div class="billing-dialog-grid">
                    <label>Paid now<input name="amount" id="billingAmount" type="number" inputmode="decimal" min="0.01" step="0.01" required></label>
                    <label>Payment date<input name="pay_date" type="date" value="<?= $esc($today) ?>" required></label>
                </div>
                <button type="button" class="billing-button small" data-billing-action="full">Pay in full</button>
                <label>Note<input name="note" type="text" placeholder="Optional"></label>
                <details class="billing-payment-details">
                    <summary>Payment method and reference</summary>
                    <div class="billing-dialog-grid">
                        <label>Method<select name="pay_method"><option value="">Select method</option><option>Cash</option><option>UPI</option><option>Bank</option><option>Other</option></select></label>
                        <label>Reference<input name="transaction_details" type="text"></label>
                    </div>
                </details>
            </fieldset>
            <fieldset id="billingMessageFields" hidden disabled>
                <label>Message<textarea name="message" id="billingMessage" rows="4" required></textarea></label>
            </fieldset>
            <p id="billingDialogFeedback" class="billing-feedback error" role="status" hidden></p>
            <button id="billingActionSubmit" class="billing-button primary" type="submit"></button>
        </form>
    </dialog>
    <?php endif; ?>
</main>
</body>
</html>




