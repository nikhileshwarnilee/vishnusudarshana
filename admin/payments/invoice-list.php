<?php
require_once __DIR__ . '/../includes/permissions.php';
admin_enforce_mapped_permission('view');
require_once __DIR__ . '/../../config/db.php';

$billingUserId = (int) $_SESSION['user_id'];
$canViewInvoices = vs_admin_can_access_operation($billingUserId, 'payments/invoice-list.php', 'invoices');
$canViewDues = vs_admin_can_access_operation($billingUserId, 'payments/invoice-list.php', 'dues');
$canCollect = $canViewDues && vs_admin_can_access_route($billingUserId, 'payments/collect-payment.php', 'edit');
$canMessage = $canViewDues && vs_admin_can_access_operation($billingUserId, 'payments/send_due_reminder.php', 'message');
$canRemindAll = $canViewDues && vs_admin_can_access_operation($billingUserId, 'payments/send_due_reminder.php', 'bulk');
$canEditInvoices = $canViewInvoices && vs_admin_can_access_route($billingUserId, 'payments/edit-invoice.php', 'edit');
$canDeleteInvoices = $canViewInvoices && vs_admin_can_access_route($billingUserId, 'payments/delete-invoice.php', 'delete');
$canViewPayments = vs_admin_can_access_route($billingUserId, 'payments/view-customer-payments.php', 'view');
$canCreateInvoice = vs_admin_can_access_route($billingUserId, 'payments/create-invoice.php', 'view');
$canEditCustomerMobile = vs_admin_can_access_route($billingUserId, 'payments/update_customer_mobile.php');

$inlineInvoices = ($_GET['inline'] ?? '') === '1';
if ($inlineInvoices && !$canViewInvoices) {
    http_response_code(403);
    exit;
}

$isDues = !$inlineInvoices && $canViewDues && (($_GET['view'] ?? '') === 'dues' || !$canViewInvoices);
$canRemind = $canViewDues && vs_admin_can_access_operation($billingUserId, 'payments/send_due_reminder.php',
    $isDues ? 'customer_reminder' : 'invoice_reminder');
$view = $isDues ? 'dues' : 'invoices';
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

$filters = ['view' => $view, 'search' => $search, 'from_date' => $from, 'to_date' => $to, 'customer_id' => $customerId, 'status' => $status];
$billingUrl = static function (array $changes = []) use ($filters): string {
    $params = array_filter(array_replace($filters, $changes), static fn ($value) => $value !== '' && $value !== 0);
    return 'invoice-list.php?' . http_build_query($params);
};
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
if ($isDues) {
    $records = "SELECT c.id AS customer_id, c.name AS customer_name, c.mobile, c.address,
        COUNT(i.id) AS invoice_count, COALESCE(SUM(i.total_amount), 0) AS billed,
        COALESCE(SUM(i.paid_amount), 0) AS paid, SUM($balanceSql) AS balance
        FROM customers c LEFT JOIN invoices i ON i.customer_id = c.id
        $whereSql GROUP BY c.id, c.name, c.mobile, c.address";
    $order = 'balance DESC, customer_name ASC, customer_id ASC';
} else {
    $records = "SELECT i.id, i.customer_id, i.invoice_date, i.notes, i.total_qty, i.total_amount AS billed,
        COALESCE(i.paid_amount, 0) AS paid, $balanceSql AS balance,
        c.name AS customer_name, c.mobile,
        (SELECT GROUP_CONCAT(ii.product_name ORDER BY ii.id SEPARATOR ', ') FROM invoice_items ii WHERE ii.invoice_id = i.id) AS items
        FROM invoices i LEFT JOIN customers c ON c.id = i.customer_id $whereSql";
    $order = 'invoice_date DESC, id DESC';
}
$statusSql = $status === 'pending' ? ' WHERE balance > 0' : ($status === 'paid' ? ' WHERE balance = 0' : '');
$resultsSql = "FROM ($records) AS billing_records$statusSql";
$billingTotals = $queryBilling("SELECT COUNT(*) AS row_count, COALESCE(SUM(billed), 0) AS billed,
    COALESCE(SUM(paid), 0) AS paid, COALESCE(SUM(balance), 0) AS balance $resultsSql", $params)->fetch(PDO::FETCH_ASSOC);
$perPage = 15;
$totalPages = max(1, (int) ceil($billingTotals['row_count'] / $perPage));
$page = min($totalPages, max(1, (int) ($_GET['page'] ?? 1)));
$offset = ($page - 1) * $perPage;
$billingRows = $queryBilling("SELECT * $resultsSql ORDER BY $order LIMIT $perPage OFFSET $offset", $params)->fetchAll(PDO::FETCH_ASSOC);
if (!$inlineInvoices) {
    $billingCustomers = $queryBilling('SELECT id, name, mobile FROM customers ORDER BY name ASC, id ASC')->fetchAll(PDO::FETCH_ASSOC);
    $today = date('Y-m-d');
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
    <link rel="stylesheet" href="billing-workspace.css">
    <script src="billing-workspace.js" defer></script>
</head>
<body>
<?php require_once __DIR__ . '/../includes/top-menu.php'; ?>
<main class="billing">
    <header class="billing-header">
        <h1>Invoices &amp; Dues</h1>
        <div class="billing-actions">
            <?php if ($canCreateInvoice): ?><a class="billing-button primary" href="create-invoice.php">Create invoice</a><?php endif; ?>
        </div>
    </header>

    <div id="billingFeedback" class="billing-feedback" role="status" <?= $notice === '' ? 'hidden' : '' ?>><?= $esc($notice) ?></div>

    <section class="billing-metrics" aria-label="Billing totals">
        <div><span>Billed</span><strong><?= $money($billingTotals['billed']) ?></strong></div>
        <div><span>Paid</span><strong><?= $money($billingTotals['paid']) ?></strong></div>
        <div><span>Outstanding</span><strong class="billing-outstanding"><?= $money($billingTotals['balance']) ?></strong></div>
        <?php if ($todayCollected !== null): ?><div><span>Collected today</span><strong><?= $money($todayCollected) ?></strong></div><?php endif; ?>
    </section>

    <section class="billing-card">
        <div class="billing-toolbar">
            <nav class="billing-tabs" aria-label="Billing views">
                <?php if ($isDues && $canViewInvoices): ?>
                    <button type="button" class="billing-button small" aria-expanded="false" aria-controls="billingInvoicePanel" data-invoice-toggle>Invoices</button>
                <?php elseif ($canViewInvoices): ?>
                    <a href="<?= $esc($billingUrl(['view' => 'invoices', 'status' => 'all'])) ?>" aria-current="page">Invoices</a>
                <?php endif; ?>
                <?php if ($canViewDues): ?><a href="<?= $esc($billingUrl(['view' => 'dues', 'status' => 'pending'])) ?>" <?= $isDues ? 'aria-current="page"' : '' ?>>Customer dues</a><?php endif; ?>
            </nav>
            <?php if ($isDues && $canRemindAll): ?><button type="button" class="billing-button" data-billing-action="remind-all">Send WhatsApp reminders to all with dues</button><?php endif; ?>
        </div>
        <?php if ($isDues && $canViewInvoices): ?>
            <div id="billingInvoicePanel" class="billing-invoice-panel" data-invoice-url="<?= $esc($billingUrl(['view' => 'invoices', 'status' => 'all', 'inline' => 1])) ?>" hidden></div>
        <?php endif; ?>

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
            <label>From<input type="date" name="from_date" value="<?= $esc($from) ?>"></label>
            <label>To<input type="date" name="to_date" value="<?= $esc($to) ?>"></label>
            <div class="billing-actions"><button type="submit" class="billing-button primary">Apply</button><a class="billing-clear" href="invoice-list.php?view=<?= $view ?>">Clear</a></div>
        </form>
<?php endif; ?>

    <?php if ($inlineInvoices): ?><div data-invoice-results><?php endif; ?>
        <?php if (!$billingRows): ?>
            <p class="billing-empty"><?= $isDues ? 'No customers match these filters.' : 'No invoices match these filters.' ?></p>
        <?php else: ?>
            <div class="billing-table-wrap">
                <table class="billing-table">
                    <thead><tr>
                        <th scope="col"><?= $isDues ? 'Customer' : 'Invoice' ?></th>
                        <th scope="col"><?= $isDues ? 'Invoices' : 'Customer' ?></th>
                        <th scope="col" class="number">Billed</th><th scope="col" class="number">Paid</th><th scope="col" class="number">Balance</th><th scope="col">Actions</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($billingRows as $bill): ?>
                        <?php
                        $billCustomerId = (int) $bill['customer_id'];
                        $canEditRowMobile = $billCustomerId > 0 && $canEditCustomerMobile;
                        $billName = $bill['customer_name'] ?: 'Customer #' . $billCustomerId;
                        $billId = $isDues ? 0 : (int) $bill['id'];
                        $balance = (float) $bill['balance'];
                        $mobile = trim((string) $bill['mobile']);
                        $showCustomerInvoices = $isDues && $canViewInvoices && (int) $bill['invoice_count'] > 0;
                        $invoicePanelId = 'billingInvoices-' . $billCustomerId;
                        ?>
                        <tr data-mobile-customer-id="<?= $billCustomerId ?>">
                            <?php if ($isDues): ?>
                                <td data-label="Customer"><strong><?= $esc($billName) ?></strong><small data-mobile-display><?= $esc($mobile) ?></small><small><?= $esc($bill['address']) ?></small></td>
                                <td data-label="Invoices">
                                    <?php if ($showCustomerInvoices): ?>
                                        <button type="button" class="billing-button small" aria-expanded="false" aria-controls="<?= $invoicePanelId ?>" data-invoice-toggle><?= (int) $bill['invoice_count'] ?> invoices</button>
                                    <?php else: ?>
                                        <?= (int) $bill['invoice_count'] ?>
                                    <?php endif; ?>
                                </td>
                            <?php else: ?>
                                <td data-label="Invoice"><a href="view-invoice.php?id=<?= $billId ?>"><strong>INV-<?= $billId ?></strong></a><small><?= $esc($bill['invoice_date']) ?> · <?= (int) $bill['total_qty'] ?> qty</small>
                                    <?php if ($bill['items']): ?><small class="billing-item-name"><?= $esc($bill['items']) ?></small><?php endif; ?>
                                    <?php if ($bill['notes']): ?><small class="billing-item-name"><?= $esc($bill['notes']) ?></small><?php endif; ?>
                                </td>
                                <td data-label="Customer"><strong><?= $esc($billName) ?></strong><small data-mobile-display><?= $esc($mobile) ?></small></td>
                            <?php endif; ?>
                            <td data-label="Billed" class="number"><?= $money($bill['billed']) ?></td>
                            <td data-label="Paid" class="number"><?= $money($bill['paid']) ?></td>
                            <td data-label="Balance" class="number"><span class="billing-balance <?= $balance > 0 ? 'has-due' : '' ?>"><?= $money($balance) ?></span></td>
                            <td data-label="Actions">
                                <div class="billing-row-actions" data-customer-id="<?= $billCustomerId ?>" data-customer-name="<?= $esc($billName) ?>" data-invoice-id="<?= $billId ?>" data-balance="<?= number_format($balance, 2, '.', '') ?>">
                                    <?php if ($canCollect && $balance > 0 && $billCustomerId > 0): ?><button type="button" class="billing-button primary small" data-billing-action="collect">Collect</button><?php endif; ?>
                                    <?php if (!$isDues): ?><a class="billing-button small" href="view-invoice.php?id=<?= $billId ?>">View</a><?php endif; ?>
                                    <?php if ($canRemind && $balance > 0 && $billCustomerId > 0): ?><button type="button" class="billing-button small" data-billing-action="remind" data-mobile-required <?= $mobile === '' ? 'hidden' : '' ?>><?= $isDues ? 'Send dues reminder' : 'Send invoice reminder' ?></button><?php endif; ?>
                                    <?php if ($canMessage && $billCustomerId > 0): ?><button type="button" class="billing-button small" data-billing-action="message" data-mobile-required <?= $mobile === '' ? 'hidden' : '' ?>>Custom WhatsApp message</button><?php endif; ?>
                                    <?php if ($canEditRowMobile || ($billCustomerId > 0 && $canViewPayments) || (!$isDues && $canViewInvoices)): ?>
                                        <details class="billing-more">
                                            <summary class="billing-button small">More</summary>
                                            <div class="billing-more-actions">
                                                <?php if ($canEditRowMobile): ?><button type="button" data-edit-customer-mobile data-customer-name="<?= $esc($billName) ?>">Edit mobile</button><?php endif; ?>
                                                <?php if (!$isDues && $canViewInvoices && $billCustomerId > 0): ?><a href="view-customer-invoices.php?id=<?= $billCustomerId ?>">Invoice history</a><?php endif; ?>
                                                <?php if ($billCustomerId > 0 && $canViewPayments): ?><a href="view-customer-payments.php?id=<?= $billCustomerId ?>">Payment history</a><?php endif; ?>
                                                <?php if ($billId > 0 && $canEditInvoices): ?><a href="edit-invoice.php?id=<?= $billId ?>">Edit invoice</a><?php endif; ?>
                                                <?php if ($billId > 0 && $canDeleteInvoices): ?><a class="danger" href="delete-invoice.php?id=<?= $billId ?>" data-billing-action="delete">Delete invoice</a><?php endif; ?>
                                            </div>
                                        </details>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php if ($showCustomerInvoices): ?>
                            <tr class="billing-invoice-row" id="<?= $invoicePanelId ?>" data-invoice-url="<?= $esc($billingUrl(['view' => 'invoices', 'customer_id' => $billCustomerId, 'search' => '', 'status' => 'all', 'inline' => 1])) ?>" hidden>
                                <td colspan="6"><div class="billing-invoice-panel"></div></td>
                            </tr>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <nav class="billing-pagination" aria-label="Page navigation">
                <span><?= $offset + 1 ?>–<?= $offset + count($billingRows) ?> of <?= (int) $billingTotals['row_count'] ?></span>
                <div class="billing-actions">
                    <?php if ($page > 1): ?><a class="billing-button small" href="<?= $esc($billingUrl(['page' => $page - 1])) ?>" <?= $inlineInvoices ? 'data-invoice-page' : '' ?>>Previous</a><?php endif; ?>
                    <?php if ($page < $totalPages): ?><a class="billing-button small" href="<?= $esc($billingUrl(['page' => $page + 1])) ?>" <?= $inlineInvoices ? 'data-invoice-page' : '' ?>>Next</a><?php endif; ?>
                </div>
            </nav>
        <?php endif; ?>
    <?php if ($inlineInvoices): ?>
        </div>
        <?php return; ?>
    <?php endif; ?>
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




