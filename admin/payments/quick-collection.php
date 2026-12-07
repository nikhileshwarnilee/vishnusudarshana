<?php
/**
 * Fast, phone-friendly collection entry screen.
 * Uses the admin session in the browser and the installed shortcut.
 */
require_once __DIR__ . '/../includes/permissions.php';
if (empty($billingAdminEntry)) {
    admin_enforce_mapped_permission('view');
}
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../helpers/billing_customer_mobile.php';

$billingAdminEntry = !empty($billingAdminEntry);
$billingEntryUserId = (int) $_SESSION['user_id'];
$canSaveInvoice = vs_admin_can_access_route($billingEntryUserId, 'payments/save_invoice.php');
$canAddBillingCustomer = vs_admin_can_access_route($billingEntryUserId, 'payments/add_customer.php');
$canTakeInitialPayment = vs_admin_can_access_operation($billingEntryUserId, 'payments/create-invoice.php', 'initial_payment');
$canEditCustomerMobile = $billingAdminEntry && vs_admin_can_access_route($billingEntryUserId, 'payments/update_customer_mobile.php');
$canCollectBill = vs_admin_can_access_route($billingEntryUserId, 'payments/collect-payment.php');
$canReadInvoiceHistory = vs_admin_can_access_route($billingEntryUserId, 'payments/fetch_customer_invoices.php');
$canReadPaymentHistory = vs_admin_can_access_route($billingEntryUserId, 'payments/fetch_customer_payments.php');

function vs_quick_collection_json(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

function vs_quick_collection_history(PDO $pdo, int $customerId): array
{
    $customerStmt = $pdo->prepare('SELECT id, name, mobile FROM customers WHERE id = ? LIMIT 1');
    $customerStmt->execute([$customerId]);
    $customer = $customerStmt->fetch(PDO::FETCH_ASSOC);
    if (!$customer) {
        return ['error' => 'Customer not found.'];
    }

    $summaryStmt = $pdo->prepare('SELECT COALESCE(SUM(total_amount), 0) AS total_bill, COALESCE(SUM(paid_amount), 0) AS total_paid FROM invoices WHERE customer_id = ?');
    $summaryStmt->execute([$customerId]);
    $summary = $summaryStmt->fetch(PDO::FETCH_ASSOC) ?: ['total_bill' => 0, 'total_paid' => 0];
    $totalBill = (float)$summary['total_bill'];
    $totalPaid = (float)$summary['total_paid'];

    $invoiceStmt = $pdo->prepare("
        SELECT i.id, i.invoice_date, i.total_amount, i.paid_amount, i.notes,
               GROUP_CONCAT(ii.product_name ORDER BY ii.id SEPARATOR ', ') AS services
        FROM invoices i
        LEFT JOIN invoice_items ii ON ii.invoice_id = i.id
        WHERE i.customer_id = ?
        GROUP BY i.id, i.invoice_date, i.total_amount, i.paid_amount, i.notes
        ORDER BY i.invoice_date DESC, i.id DESC
        LIMIT 30
    ");
    $invoiceStmt->execute([$customerId]);
    $invoices = $invoiceStmt->fetchAll(PDO::FETCH_ASSOC);

    $paymentStmt = $pdo->prepare('SELECT paid_date, paid_amount, method, transaction_details, note FROM payments WHERE customer_id = ? ORDER BY paid_date DESC, id DESC LIMIT 30');
    $paymentStmt->execute([$customerId]);
    $payments = $paymentStmt->fetchAll(PDO::FETCH_ASSOC);

    return [
        'customer' => $customer,
        'summary' => [
            'total_bill' => $totalBill,
            'total_paid' => $totalPaid,
            'remaining' => max(0, $totalBill - $totalPaid),
        ],
        'invoices' => $invoices,
        'payments' => $payments,
    ];
}

$action = trim((string)($_REQUEST['action'] ?? ''));
if ($action !== '') {
    try {
        if ($action === 'customers') {
            if (!vs_admin_can_access_operation($billingEntryUserId, 'payments/create-invoice.php', 'find_customer')) {
                vs_quick_collection_json(['error' => 'You do not have permission to search billing customers.'], 403);
            }
            $query = trim((string)($_GET['q'] ?? ''));
            if ($query === '') {
                vs_quick_collection_json(['customers' => []]);
            }

            $stmt = $pdo->prepare("
                SELECT c.id, c.name, c.mobile,
                       COALESCE((SELECT SUM(i.total_amount) FROM invoices i WHERE i.customer_id = c.id), 0)
                       - COALESCE((SELECT SUM(p.paid_amount) FROM payments p WHERE p.customer_id = c.id), 0) AS remaining
                FROM customers c
                WHERE c.name LIKE ? OR c.mobile LIKE ?
                ORDER BY c.name ASC, c.id DESC
                LIMIT 12
            ");
            $like = '%' . $query . '%';
            $stmt->execute([$like, $like]);
            vs_quick_collection_json(['customers' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        }

        if ($action === 'products') {
            if (!vs_admin_can_access_operation($billingEntryUserId, 'payments/create-invoice.php', 'find_service')) {
                vs_quick_collection_json(['error' => 'You do not have permission to search billing services.'], 403);
            }
            $query = trim((string)($_GET['q'] ?? ''));
            $stmt = $pdo->prepare("
                SELECT MIN(service_name) AS service_name
                FROM (
                    SELECT TRIM(product_name) AS service_name
                    FROM invoice_items
                    WHERE product_name IS NOT NULL AND TRIM(product_name) <> ''
                    UNION ALL
                    SELECT TRIM(title) AS service_name
                    FROM letterpad_titles
                    WHERE source = 'product' AND title IS NOT NULL AND TRIM(title) <> ''
                ) AS saved_services
                WHERE service_name LIKE ?
                GROUP BY LOWER(service_name)
                ORDER BY service_name ASC
                LIMIT 20
            ");
            $stmt->execute(['%' . $query . '%']);
            vs_quick_collection_json(['services' => $stmt->fetchAll(PDO::FETCH_COLUMN)]);
        }

        if ($action === 'history') {
            $customerId = (int)($_GET['customer_id'] ?? 0);
            if ($customerId <= 0) {
                vs_quick_collection_json(['error' => 'Select a valid customer first.'], 422);
            }
            if (!$canReadInvoiceHistory && !$canReadPaymentHistory) {
                vs_quick_collection_json(['error' => 'You do not have permission to view customer history.'], 403);
            }
            $history = vs_quick_collection_history($pdo, $customerId);
            if (!$canReadInvoiceHistory && isset($history['invoices'])) {
                $history['invoices'] = [];
            }
            if (!$canReadPaymentHistory && isset($history['payments'])) {
                $history['payments'] = [];
            }
            vs_quick_collection_json($history);
        }

        if ($action === 'pending_bills') {
            if (!$canCollectBill) {
                vs_quick_collection_json(['bills' => []]);
            }
            $customerId = (int) ($_GET['customer_id'] ?? 0);
            if ($customerId <= 0) {
                vs_quick_collection_json(['error' => 'Select a valid customer first.'], 422);
            }
            $stmt = $pdo->prepare("
                SELECT i.id, i.invoice_date, i.total_amount - COALESCE(i.paid_amount, 0) AS pending_amount,
                       GROUP_CONCAT(ii.product_name ORDER BY ii.id SEPARATOR ', ') AS services
                FROM invoices i
                LEFT JOIN invoice_items ii ON ii.invoice_id = i.id
                WHERE i.customer_id = ? AND i.total_amount > COALESCE(i.paid_amount, 0)
                GROUP BY i.id, i.invoice_date, i.total_amount, i.paid_amount
                ORDER BY i.invoice_date ASC, i.id ASC
            ");
            $stmt->execute([$customerId]);
            vs_quick_collection_json(['bills' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        }

        if ($action === 'save') {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                vs_quick_collection_json(['success' => false, 'error' => 'Invalid request method.'], 405);
            }

            $customerId = (int)($_POST['customer_id'] ?? 0);
            $requestedIds = $_POST['invoice_ids'] ?? [];
            $legacyId = filter_var($_POST['invoice_id'] ?? '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if (!is_array($requestedIds) || $legacyId === false) {
                vs_quick_collection_json(['success' => false, 'error' => 'Select valid bills.'], 422);
            }
            if (!$requestedIds && $legacyId > 0) {
                $requestedIds = [$legacyId];
            }
            $invoiceIds = [];
            foreach ($requestedIds as $requestedId) {
                $id = filter_var($requestedId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id === false) {
                    vs_quick_collection_json(['success' => false, 'error' => 'Select valid bills.'], 422);
                }
                $invoiceIds[$id] = $id;
            }
            if ($invoiceIds ? !$canCollectBill : !$canSaveInvoice) {
                vs_quick_collection_json(['success' => false, 'error' => 'You do not have permission for this billing action.'], 403);
            }
            if (!$invoiceIds && $customerId <= 0 && !$canAddBillingCustomer) {
                vs_quick_collection_json(['success' => false, 'error' => 'You do not have permission to add a billing customer.'], 403);
            }
            $newCustomerName = trim((string)($_POST['new_customer_name'] ?? ''));
            $newCustomerMobile = billingNormalizeCustomerMobile($_POST['new_customer_mobile'] ?? null);
            $serviceName = trim((string)($_POST['service_name'] ?? ''));
            $invoiceDate = trim((string)($_POST['invoice_date'] ?? ''));
            $totalAmount = (float)($_POST['total_amount'] ?? 0);
            $paidAmountInput = trim((string) ($_POST['paid_amount'] ?? ''));
            $paidAmount = $paidAmountInput === '' ? 0.0 : (float) $paidAmountInput;
            if (!$invoiceIds && $paidAmount > 0 && !$canTakeInitialPayment) {
                vs_quick_collection_json(['success' => false, 'error' => 'You do not have permission to record a payment on a new bill.'], 403);
            }
            $note = trim((string)($_POST['note'] ?? ''));

            $date = DateTime::createFromFormat('Y-m-d', $invoiceDate);
            if (!$date || $date->format('Y-m-d') !== $invoiceDate) {
                vs_quick_collection_json(['success' => false, 'error' => 'Choose a valid date.'], 422);
            }
            if ($paidAmountInput !== '' && (!is_numeric($paidAmountInput) || !is_finite($paidAmount) || $paidAmount < 0 || round($paidAmount, 2) !== $paidAmount)) {
                vs_quick_collection_json(['success' => false, 'error' => 'Enter a valid paid amount with up to two decimal places.'], 422);
            }
            if ($invoiceIds) {
                if ($customerId <= 0 || $paidAmount <= 0) {
                    vs_quick_collection_json(['success' => false, 'error' => 'Select a customer and enter an amount to pay.'], 422);
                }
            } else {
                if ($serviceName === '') {
                    vs_quick_collection_json(['success' => false, 'error' => 'Enter the product or service name.'], 422);
                }
                if ($totalAmount <= 0) {
                    vs_quick_collection_json(['success' => false, 'error' => 'Bill total must be more than zero.'], 422);
                }
                if ($paidAmount > $totalAmount) {
                    vs_quick_collection_json(['success' => false, 'error' => 'Paid amount cannot exceed the bill total.'], 422);
                }
            }

            $pdo->beginTransaction();
            try {
                $balance = $totalAmount;
                $bills = [];
                if ($invoiceIds) {
                    $placeholders = implode(', ', array_fill(0, count($invoiceIds), '?'));
                    $billStmt = $pdo->prepare("
                        SELECT id, total_amount - COALESCE(paid_amount, 0) AS pending_amount
                        FROM invoices
                        WHERE customer_id = ? AND id IN ($placeholders)
                        ORDER BY invoice_date ASC, id ASC
                        FOR UPDATE
                    ");
                    $billStmt->execute(array_merge([$customerId], array_values($invoiceIds)));
                    $bills = $billStmt->fetchAll(PDO::FETCH_ASSOC);
                    if (count($bills) !== count($invoiceIds)) {
                        throw new DomainException('One or more bills are unavailable for the selected customer.');
                    }
                    $balance = 0.0;
                    foreach ($bills as $bill) {
                        if ((float) $bill['pending_amount'] <= 0) {
                            throw new DomainException('A selected bill is already paid. Reload the page to see the current balances.');
                        }
                        $balance += (float) $bill['pending_amount'];
                    }
                    $balance = round($balance, 2);
                    if ($paidAmount > $balance) {
                        throw new DomainException('Enter ' . number_format($balance, 2) . ' or less for the selected bills.');
                    }
                } elseif ($customerId > 0) {
                    $customerStmt = $pdo->prepare('SELECT id FROM customers WHERE id = ? LIMIT 1');
                    $customerStmt->execute([$customerId]);
                    if (!$customerStmt->fetchColumn()) {
                        throw new DomainException('The selected customer no longer exists.');
                    }
                } else {
                    if ($newCustomerName === '') {
                        throw new DomainException('Select an existing customer or enter a new customer name.');
                    }
                    if ($newCustomerMobile === null) {
                        throw new DomainException('Enter a valid mobile number for the new customer. Use +91 for India or enter another country code.');
                    }
                    if (billingCustomerMobileExists($pdo, $newCustomerMobile)) {
                        throw new DomainException('This mobile number already belongs to a customer. Search for the number and select that customer.');
                    }
                    $customerStmt = $pdo->prepare('INSERT INTO customers (name, mobile, address, created_at) VALUES (?, ?, ?, ?)');
                    $customerStmt->execute([$newCustomerName, $newCustomerMobile, '', date('Y-m-d H:i:s')]);
                    $customerId = (int)$pdo->lastInsertId();
                }

                if (!$bills) {
                    $invoiceStmt = $pdo->prepare('INSERT INTO invoices (customer_id, invoice_date, notes, total_qty, total_amount, paid_amount, created_at) VALUES (?, ?, ?, 1, ?, 0, ?)');
                    $invoiceStmt->execute([$customerId, $invoiceDate, $note, $totalAmount, date('Y-m-d H:i:s')]);
                    $invoiceId = (int)$pdo->lastInsertId();

                    $itemStmt = $pdo->prepare('INSERT INTO invoice_items (invoice_id, product_name, qty, amount) VALUES (?, ?, 1, ?)');
                    $itemStmt->execute([$invoiceId, $serviceName, $totalAmount]);
                    $bills = [['id' => $invoiceId, 'pending_amount' => $totalAmount]];
                }

                if ($paidAmount > 0) {
                    $updateInvoice = $pdo->prepare('UPDATE invoices SET paid_amount = COALESCE(paid_amount, 0) + ? WHERE id = ?');
                    $paymentStmt = $pdo->prepare('INSERT INTO payments (customer_id, invoice_id, paid_date, paid_amount, note, method, transaction_details) VALUES (?, ?, ?, ?, ?, ?, ?)');
                    $unallocated = $paidAmount;
                    foreach ($bills as $bill) {
                        if ($unallocated <= 0) {
                            break;
                        }
                        $applied = min($unallocated, (float) $bill['pending_amount']);
                        $updateInvoice->execute([$applied, $bill['id']]);
                        $paymentStmt->execute([$customerId, $bill['id'], $invoiceDate, $applied, $note, '', '']);
                        $unallocated = round($unallocated - $applied, 2);
                    }
                }

                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }

            vs_quick_collection_json([
                'success' => true,
                'customer_id' => $customerId,
                'invoice_id' => (int) $bills[0]['id'],
                'message' => 'Saved. Remaining balance: ₹' . number_format($balance - $paidAmount, 2),
            ]);
        }

        vs_quick_collection_json(['error' => 'Unknown action.'], 404);
    } catch (DomainException $e) {
        vs_quick_collection_json(['success' => false, 'error' => $e->getMessage()], 422);
    } catch (Throwable $e) {
        error_log('Quick collection error: ' . $e->getMessage());
        vs_quick_collection_json(['success' => false, 'error' => 'Unable to save right now. Please try again.'], 500);
    }
}

$today = date('Y-m-d');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <meta name="robots" content="noindex, nofollow">
    <title><?= $billingAdminEntry ? 'Create Invoice' : 'Quick Pooja Collection' ?></title>
    <?php if (!$billingAdminEntry): ?>
        <link rel="manifest" href="quick-collection-manifest.json">
        <link rel="apple-touch-icon" href="../../assets/images/logo/logo-iconpwa192.png">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-title" content="Quick Collection">
        <meta name="theme-color" content="#167341">
        <script src="quick-collection-install.js" defer></script>
    <?php endif; ?>
    <style>
        :root { --green:#167341; --green-dark:#105b33; --ink:#1b2921; --muted:#55655b; --line:#dce6de; --soft:#f1f8f3; --surface:#f5f8f5; }
        * { box-sizing:border-box; }
        body { margin:0; min-height:100vh; color:var(--ink); background:var(--surface); font-family:Arial,Helvetica,sans-serif; }
        .shell { width:min(580px,100%); margin:0 auto; padding:calc(18px + env(safe-area-inset-top)) 14px calc(132px + env(safe-area-inset-bottom)); }
        .top { padding:0 2px 13px; }
        .quick-collection-top { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:4px; }
        .install-help h2 { margin:0 0 6px; font-size:1rem; }
        .install-help ol { margin:0; padding-left:20px; font-size:.9rem; line-height:1.5; }
        h1 { margin:0; font-size:1.45rem; line-height:1.2; }
        .card { margin:0 0 10px; padding:14px; border:1px solid var(--line); border-radius:13px; background:#fff; }
        .card-title { margin:0 0 10px; font-size:1rem; }
        .section-heading { display:flex; align-items:center; justify-content:space-between; gap:8px; margin-bottom:4px; }
        .section-heading .card-title { margin:0; }
        fieldset { min-width:0; margin:0; padding:0; border:0; }
        label { display:block; margin:0 0 5px; font-size:.86rem; font-weight:700; }
        input, button { font:inherit; }
        input { width:100%; min-width:0; min-height:46px; padding:10px 11px; border:1px solid #b9cabb; border-radius:9px; color:var(--ink); background:#fff; font-size:16px; scroll-margin-bottom:135px; }
        input:focus, button:focus-visible, summary:focus-visible { border-color:var(--green); outline:2px solid #348452; outline-offset:2px; }
        .field { margin-bottom:10px; }
        .field:last-child { margin-bottom:0; }
        .lookup-results { max-height:218px; overflow-y:auto; margin-top:6px; border:1px solid var(--line); border-radius:9px; }
        .lookup-results:empty { display:none; }
        .lookup-option { width:100%; min-height:44px; padding:9px 11px; border:0; border-bottom:1px solid var(--line); background:#fff; color:var(--ink); text-align:left; cursor:pointer; }
        .lookup-option:last-child { border-bottom:0; }
        .lookup-option:hover, .lookup-option:active { background:var(--soft); }
        .lookup-option strong, .lookup-option small { display:block; }
        .lookup-option small { margin-top:3px; color:var(--muted); line-height:1.35; }
        .selected { display:flex; align-items:center; justify-content:space-between; gap:10px; padding:5px 10px 5px 11px; border-radius:9px; background:var(--soft); border:1px solid var(--line); }
        .selected > div { min-width:0; overflow-wrap:anywhere; }
        .selected-actions { display:flex; flex-wrap:wrap; justify-content:flex-end; }
        .selected strong, .selected span { display:block; }
        .selected span { margin-top:3px; color:var(--muted); font-size:.82rem; }
        .bill-picker { margin:0 0 12px; }
        .bill-picker legend { padding:0; margin-bottom:5px; font-size:.86rem; font-weight:700; }
        .bill-options { max-height:200px; overflow-y:auto; }
        .bill-choice { display:flex; align-items:center; gap:9px; min-height:44px; margin:0 0 5px; padding:8px 10px; border:1px solid var(--line); border-radius:8px; cursor:pointer; }
        .bill-choice:has(input:checked) { border-color:#92bd9e; background:var(--soft); }
        .bill-choice input { flex:none; width:18px; height:18px; min-height:0; margin:0; padding:0; accent-color:var(--green); }
        .bill-choice .bill-text { flex:1; min-width:0; overflow-wrap:anywhere; }
        .bill-choice small { display:block; margin-top:3px; color:var(--muted); font-size:.75rem; font-weight:400; }
        .bill-choice .bill-due { margin-left:auto; color:var(--green-dark); white-space:nowrap; }
        .pending-amount { display:block; min-height:46px; padding:12px 11px; border:1px solid var(--line); border-radius:9px; background:var(--soft); font-weight:700; }
        #serviceName:disabled { color:var(--muted); background:var(--surface); }
        .link-button { min-height:44px; padding:6px 8px; border:0; border-radius:8px; background:transparent; color:var(--green-dark); font-size:.85rem; font-weight:700; cursor:pointer; }
        .link-button:hover { background:var(--soft); }
        .new-customer { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:9px; }
        .amounts { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:10px; }
        .new-customer .field, .amounts .field { margin:0; }
        .mobile-hint { display:block; margin-top:4px; color:var(--muted); }
        .amount-tools { display:flex; align-items:center; justify-content:space-between; gap:8px; margin:6px 0 10px; }
        .shortcut { border:1px solid #c4dccb; background:var(--soft); padding-inline:10px; }
        .balance { margin:0; text-align:right; color:var(--muted); font-size:.8rem; font-weight:700; }
        .balance output { display:block; margin-top:3px; color:var(--ink); font-size:1.06rem; }
        .save-wrap { position:fixed; inset:auto 0 0; z-index:3; border-top:1px solid var(--line); background:#fff; }
        .save-inner { width:min(580px,100%); margin:0 auto; padding:8px 14px calc(9px + env(safe-area-inset-bottom)); }
        .save { width:100%; min-height:50px; border:0; border-radius:10px; color:#fff; background:var(--green); font-weight:800; cursor:pointer; }
        .save:hover { background:var(--green-dark); }
        .save:disabled { cursor:wait; opacity:.68; }
        .message { margin:0 0 7px; padding:8px 10px; border-radius:8px; font-size:.83rem; font-weight:700; }
        .message[hidden] { display:none; }
        .message.ok { color:#166534; border:1px solid #b9dfc2; background:#f0fbf2; }
        .message.error { color:#a31616; border:1px solid #efc1c1; background:#fff1f1; }
        .history summary { min-height:28px; padding:4px 0; font-size:.93rem; font-weight:700; cursor:pointer; }
        .history[open] summary { margin-bottom:9px; }
        .summary-grid { display:grid; grid-template-columns:repeat(3,1fr); gap:8px; margin-bottom:13px; }
        .summary { padding:9px 6px; border-radius:8px; background:var(--soft); text-align:center; overflow-wrap:anywhere; }
        .summary span { display:block; color:var(--muted); font-size:.71rem; font-weight:700; }
        .summary strong { display:block; margin-top:4px; color:var(--green-dark); font-size:.96rem; }
        .history-title { margin:12px 0 6px; font-size:.89rem; }
        .table-wrap { overflow-x:auto; border:1px solid var(--line); border-radius:8px; }
        table { width:100%; min-width:410px; border-collapse:collapse; background:#fff; font-size:.82rem; }
        th, td { padding:8px; border-bottom:1px solid var(--line); text-align:left; vertical-align:top; }
        th { color:var(--green-dark); background:var(--soft); font-size:.76rem; }
        tr:last-child td { border-bottom:0; }
        .right { text-align:right; }
        .empty { padding:13px; color:var(--muted); font-size:.86rem; text-align:center; }
        [hidden] { display:none !important; }
        @media (max-width:430px) { .shell, .save-inner { padding-inline:10px; } .card { padding:11px; } .new-customer { grid-template-columns:1fr; } }
        .admin-entry .shell { width:min(1140px,100%); padding:26px clamp(14px,4vw,32px) 34px; }
        .admin-entry .top { display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:7px; }
        .admin-entry .entry-links { display:flex; gap:10px; flex-wrap:wrap; }
        .admin-entry .card { padding:clamp(14px,2vw,22px); }
        .admin-entry .save-wrap { position:static; border:0; background:transparent; margin:0 0 12px; }
        .admin-entry .save-inner { width:100%; padding:0; }
        .admin-entry .save { width:auto; min-width:170px; padding-inline:20px; }
        .admin-entry .message { max-width:570px; }
        @media (min-width:850px) {
            .admin-entry #entryFields { display:grid; grid-template-columns:minmax(0, 1fr) minmax(0, 1.45fr); align-items:start; gap:16px; }
            .admin-entry .save-inner { display:flex; align-items:center; justify-content:flex-end; gap:12px; }
            .admin-entry .message { margin:0; }
        }
        @media (max-width:480px) { .admin-entry .save { width:100%; } }
    </style>
</head>
<body<?= $billingAdminEntry ? ' class="admin-entry"' : '' ?>>
<?php if ($billingAdminEntry) require __DIR__ . '/../includes/top-menu.php'; ?>
<main class="shell">
    <header class="top<?= $billingAdminEntry ? '' : ' quick-collection-top' ?>">
        <h1><?= $billingAdminEntry ? 'Create Invoice' : 'Quick Pooja Collection' ?></h1>
        <?php if ($billingAdminEntry): ?>
            <?php if (vs_admin_can_access_route($billingEntryUserId, 'payments/invoice-list.php', 'view')): ?>
            <nav class="entry-links" aria-label="Billing shortcuts">
                <a class="link-button" href="invoice-list.php">Invoices &amp; dues</a>
            </nav>
            <?php endif; ?>
        <?php else: ?>
            <button type="button" class="link-button" id="quickCollectionInstall" aria-controls="quickCollectionInstallHelp" aria-expanded="false" hidden>Add to Home Screen</button>
        <?php endif; ?>
    </header>

    <?php if (!$billingAdminEntry): ?>
        <section class="card install-help" id="quickCollectionInstallHelp" aria-labelledby="quickCollectionInstallTitle" hidden>
            <h2 id="quickCollectionInstallTitle">Add Quick Collection to your Home Screen</h2>
            <ol id="quickCollectionInstallApple" hidden>
                <li>Open this page in Safari and tap <strong>Share</strong>. On some layouts, tap the page menu first.</li>
                <li>Choose <strong>Add to Home Screen</strong>.</li>
                <li>Turn on <strong>Open as Web App</strong> if shown, then tap <strong>Add</strong>.</li>
            </ol>
            <ol id="quickCollectionInstallAndroid" hidden>
                <li>Open this page in Chrome and tap the three-dot menu.</li>
                <li>Tap <strong>Install and create shortcut</strong> or <strong>Add to Home screen</strong>.</li>
                <li>Choose <strong>Install</strong> or <strong>Create shortcut</strong> and confirm.</li>
            </ol>
        </section>
    <?php endif; ?>

    <form id="collectionForm" method="post" autocomplete="off">
        <fieldset id="entryFields">
        <section class="card">
            <div class="section-heading">
                <h2 class="card-title">Customer</h2>
                <button class="link-button" type="button" id="showNewCustomer" aria-controls="newCustomerFields" aria-expanded="false"
                    data-can-add="<?= $canAddBillingCustomer ? '1' : '0' ?>" <?= $canAddBillingCustomer ? '' : 'hidden' ?>>+ New customer</button>
            </div>
            <div id="customerLookup">
                <label for="customerSearch">Find existing customer</label>
                <input id="customerSearch" type="search" placeholder="Name or mobile number" enterkeyhint="search">
                <div id="customerResults" class="lookup-results" aria-live="polite"></div>
            </div>
            <div id="selectedCustomer" class="selected" data-mobile-customer-id="" hidden>
                <div><strong id="selectedCustomerName"></strong><span id="selectedCustomerInfo" data-mobile-display></span></div>
                <div class="selected-actions">
                    <?php if ($canEditCustomerMobile): ?>
                        <button class="link-button" type="button" id="editCustomerMobile" data-edit-customer-mobile>Edit mobile</button>
                    <?php endif; ?>
                    <button class="link-button" type="button" id="changeCustomer">Change</button>
                </div>
            </div>
            <input type="hidden" id="customerId" name="customer_id">
            <fieldset class="new-customer" id="newCustomerFields" hidden disabled>
                <div class="field"><label for="newCustomerName">Customer name</label><input id="newCustomerName" name="new_customer_name" type="text" enterkeyhint="next" required></div>
                <div class="field">
                    <label for="newCustomerMobile">Mobile number</label>
                    <input id="newCustomerMobile" name="new_customer_mobile" type="tel" autocomplete="tel" enterkeyhint="next" value="+91" aria-describedby="newMobileHint" required>
                    <small id="newMobileHint" class="mobile-hint">Edit +91 for a different country code.</small>
                </div>
            </fieldset>
        </section>

        <section class="card">
            <h2 class="card-title">Bill details</h2>
            <p id="pendingBillsStatus" class="empty" role="status" hidden></p>
            <fieldset id="billPicker" class="bill-picker" hidden>
                <legend>Select pending bills or start a new bill</legend>
                <label class="bill-choice"><input type="radio" id="newBill" checked><span>New bill</span></label>
                <div id="pendingBillOptions" class="bill-options" aria-label="Pending bills"></div>
                <p id="paymentOrder" class="empty" hidden>Partial payments go to the oldest selected bill first.</p>
            </fieldset>
            <div class="field" id="serviceLookup">
                <label for="serviceName">Product or service</label>
                <input id="serviceName" name="service_name" type="text" placeholder="Search or enter a name" enterkeyhint="next" required>
                <div id="serviceSuggestions" class="lookup-results" aria-live="polite"></div>
            </div>
            <div class="amounts">
                <div class="field" id="billTotalField"><label for="totalAmount">Bill total</label><input id="totalAmount" name="total_amount" type="number" inputmode="decimal" min="0.01" step="0.01" placeholder="0.00" enterkeyhint="next" required></div>
                <div class="field" id="pendingAmountField" hidden><label for="pendingAmount">Selected bills total due</label><output id="pendingAmount" class="pending-amount">₹0.00</output></div>
                <div class="field" id="paidAmountField" <?= $canTakeInitialPayment ? '' : 'hidden' ?>><label for="paidAmount">Paid now</label><input id="paidAmount" name="paid_amount" type="number" inputmode="decimal" min="0" step="0.01" placeholder="0.00" enterkeyhint="done" data-can-take-initial="<?= $canTakeInitialPayment ? '1' : '0' ?>" <?= $canTakeInitialPayment ? '' : 'disabled' ?>></div>
            </div>
            <div class="amount-tools">
                <button class="link-button shortcut" type="button" id="payInFull" <?= $canTakeInitialPayment ? '' : 'hidden' ?>>Pay in full</button>
                <p class="balance">Balance due <output id="remainingAmount" for="totalAmount paidAmount">₹0.00</output></p>
            </div>
            <div class="field"><label for="note">Note</label><input id="note" name="note" type="text" placeholder="Optional"></div>
            <div class="field"><label for="invoiceDate">Date</label><input id="invoiceDate" name="invoice_date" type="date" value="<?= htmlspecialchars($today, ENT_QUOTES, 'UTF-8') ?>" required></div>
        </section>
        </fieldset>

        <div class="save-wrap">
            <div class="save-inner">
                <div id="message" class="message" role="status" aria-live="polite" hidden></div>
                <button id="saveButton" class="save" type="submit" data-can-create="<?= $canSaveInvoice ? '1' : '0' ?>" <?= $canSaveInvoice ? '' : 'disabled' ?>>Save collection</button>
            </div>
        </div>
    </form>

    <?php if ($canEditCustomerMobile) require __DIR__ . '/customer-mobile-dialog.php'; ?>

    <details id="history" class="card history" data-enabled="<?= $canReadInvoiceHistory || $canReadPaymentHistory ? '1' : '0' ?>" hidden>
        <summary>Customer history</summary>
        <p id="historyStatus" role="status" class="empty" hidden></p>
        <div id="historyContent" hidden>
        <div class="summary-grid">
            <div class="summary"><span>Total billed</span><strong id="historyBilled">₹0.00</strong></div>
            <div class="summary"><span>Total paid</span><strong id="historyPaid">₹0.00</strong></div>
            <div class="summary"><span>Balance due</span><strong id="historyDue">₹0.00</strong></div>
        </div>
        <div<?= $canReadInvoiceHistory ? '' : ' hidden' ?>>
            <h3 class="history-title">Bills</h3>
            <div class="table-wrap"><table><thead><tr><th>Date</th><th>Service</th><th class="right">Bill</th><th class="right">Paid</th><th class="right">Due</th></tr></thead><tbody id="invoiceHistory"></tbody></table></div>
        </div>
        <div<?= $canReadPaymentHistory ? '' : ' hidden' ?>>
            <h3 class="history-title">Payments</h3>
            <div class="table-wrap"><table><thead><tr><th>Date</th><th>Method</th><th>Reference / note</th><th class="right">Paid</th></tr></thead><tbody id="paymentHistory"></tbody></table></div>
        </div>
        </div>
    </details>
</main>
<script>
(function () {
    var endpoint = window.location.pathname;
    var form = document.getElementById('collectionForm');
    var entryFields = document.getElementById('entryFields');
    var customerLookup = document.getElementById('customerLookup');
    var customerSearch = document.getElementById('customerSearch');
    var customerResults = document.getElementById('customerResults');
    var customerId = document.getElementById('customerId');
    var customerToggle = document.getElementById('showNewCustomer');
    var selectedCard = document.getElementById('selectedCustomer');
    var editCustomerMobile = document.getElementById('editCustomerMobile');
    var newCustomerFields = document.getElementById('newCustomerFields');
    var newCustomerName = document.getElementById('newCustomerName');
    var newCustomerMobile = document.getElementById('newCustomerMobile');
    var serviceLookup = document.getElementById('serviceLookup');
    var serviceName = document.getElementById('serviceName');
    var serviceSuggestions = document.getElementById('serviceSuggestions');
    var totalAmount = document.getElementById('totalAmount');
    var billTotalField = document.getElementById('billTotalField');
    var billPicker = document.getElementById('billPicker');
    var newBill = document.getElementById('newBill');
    var pendingBillOptions = document.getElementById('pendingBillOptions');
    var pendingBillsStatus = document.getElementById('pendingBillsStatus');
    var pendingAmountField = document.getElementById('pendingAmountField');
    var pendingAmount = document.getElementById('pendingAmount');
    var paidAmount = document.getElementById('paidAmount');
    var paidAmountField = document.getElementById('paidAmountField');
    var payInFull = document.getElementById('payInFull');
    var remainingAmount = document.getElementById('remainingAmount');
    var saveButton = document.getElementById('saveButton');
    var message = document.getElementById('message');
    var history = document.getElementById('history');
    var historyStatus = document.getElementById('historyStatus');
    var historyContent = document.getElementById('historyContent');
    var selectedCustomer = null;
    var selectedBills = new Map();
    var pendingBillsVersion = 0;
    var historyVersion = 0;
    var payingInFull = false;

    function money(value) {
        return '₹' + Number(value || 0).toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    }

    function escapeHtml(value) {
        var div = document.createElement('div');
        div.textContent = value || '';
        return div.innerHTML;
    }

    function setMessage(text, type) {
        message.textContent = text;
        message.className = 'message ' + type;
        message.hidden = !text;
    }

    function billAmount() {
        if (!selectedBills.size) return Number(totalAmount.value || 0);
        var totalCents = 0;
        selectedBills.forEach(function (bill) {
            totalCents += Math.round(Number(bill.pending_amount) * 100);
        });
        return totalCents / 100;
    }

    function updateRemaining() {
        if (payingInFull) paidAmount.value = selectedBills.size ? billAmount().toFixed(2) : totalAmount.value;
        var remaining = Math.max(0, billAmount() - Number(paidAmount.value || 0));
        remainingAmount.textContent = money(remaining);
    }

    function updateBillSelection() {
        payingInFull = false;
        paidAmount.value = '';
        var isPending = selectedBills.size > 0;
        document.getElementById('paymentOrder').hidden = selectedBills.size < 2;
        newBill.checked = !isPending;
        serviceName.disabled = isPending;
        serviceName.placeholder = isPending ? 'From the selected bills' : 'Search or enter a name';
        totalAmount.disabled = isPending;
        billTotalField.hidden = isPending;
        pendingAmountField.hidden = !isPending;
        pendingAmount.textContent = money(billAmount());
        paidAmount.required = isPending;
        paidAmount.disabled = !isPending && paidAmount.dataset.canTakeInitial !== '1';
        paidAmountField.hidden = payInFull.hidden = paidAmount.disabled;
        saveButton.disabled = !isPending && saveButton.dataset.canCreate === '0';
        paidAmount.min = isPending ? '0.01' : '0';
        if (isPending) paidAmount.max = billAmount().toFixed(2);
        else paidAmount.removeAttribute('max');
        services.clear();
        updateRemaining();
    }

    function loadPendingBills(customer) {
        var version = ++pendingBillsVersion;
        pendingBillsStatus.textContent = 'Checking for pending bills…';
        pendingBillsStatus.hidden = false;
        fetch(endpoint + '?action=pending_bills&customer_id=' + encodeURIComponent(customer.id))
            .then(function (response) {
                if (!response.ok) throw new Error();
                return response.json();
            })
            .then(function (data) {
                if (version !== pendingBillsVersion) return;
                pendingBillsStatus.hidden = true;
                // Keep the new-bill flow compact for customers without a balance.
                billPicker.hidden = !data.bills.length;
                data.bills.forEach(function (bill) {
                    var option = document.createElement('label');
                    option.className = 'bill-choice';
                    var checkbox = document.createElement('input');
                    checkbox.type = 'checkbox';
                    checkbox.name = 'invoice_ids[]';
                    checkbox.value = bill.id;
                    var text = document.createElement('span');
                    text.className = 'bill-text';
                    text.textContent = bill.services || 'Bill #' + bill.id;
                    var date = document.createElement('small');
                    date.textContent = bill.services ? '#' + bill.id + ' · ' + bill.invoice_date : bill.invoice_date;
                    text.appendChild(date);
                    var due = document.createElement('strong');
                    due.className = 'bill-due';
                    due.textContent = money(bill.pending_amount) + ' due';
                    option.append(checkbox, text, due);
                    pendingBillOptions.appendChild(option);
                    checkbox.addEventListener('change', function () {
                        if (checkbox.checked) selectedBills.set(bill.id, bill);
                        else selectedBills.delete(bill.id);
                        updateBillSelection();
                    });
                });
            })
            .catch(function () {
                if (version === pendingBillsVersion) pendingBillsStatus.textContent = 'Unable to load pending bills. Select the customer again to retry.';
            });
    }

    function createLookup(action, results, render, errorText) {
        var timer;
        var requestVersion = 0;

        function clear() {
            clearTimeout(timer);
            requestVersion++;
            results.replaceChildren();
        }

        function search(query) {
            clear();
            if (!query) return;
            var version = requestVersion;
            timer = setTimeout(function () {
                fetch(endpoint + '?action=' + action + '&q=' + encodeURIComponent(query), {headers: {'Accept': 'application/json'}})
                    .then(function (response) {
                        if (!response.ok) throw new Error();
                        return response.json();
                    })
                    .then(function (data) {
                        if (version === requestVersion) render(data, query);
                    })
                    .catch(function () {
                        if (version !== requestVersion || !errorText) return;
                        var status = document.createElement('div');
                        status.className = 'empty';
                        status.textContent = errorText;
                        results.replaceChildren(status);
                    });
            }, 120);
        }

        return {clear: clear, search: search};
    }

    function setCustomerMode(mode) {
        customers.clear();
        pendingBillsVersion++;
        billPicker.hidden = true;
        pendingBillsStatus.hidden = true;
        pendingBillOptions.replaceChildren();
        selectedBills.clear();
        updateBillSelection();
        customerLookup.hidden = mode !== 'search';
        selectedCard.hidden = mode !== 'selected';
        newCustomerFields.hidden = mode !== 'new';
        newCustomerFields.disabled = mode !== 'new';
        customerToggle.hidden = customerToggle.dataset.canAdd !== '1' || mode === 'selected';
        customerToggle.textContent = mode === 'new' ? 'Find existing' : '+ New customer';
        customerToggle.setAttribute('aria-expanded', String(mode === 'new'));
        history.hidden = mode !== 'selected' || history.dataset.enabled !== '1';
        if (history.hidden) {
            historyVersion++;
            history.open = false;
            historyContent.hidden = true;
            historyStatus.hidden = true;
        }
    }

    function selectCustomer(customer) {
        selectedCustomer = customer;
        customerId.value = customer.id;
        customerSearch.value = '';
        newCustomerName.value = '';
        newCustomerMobile.value = '';
        document.getElementById('selectedCustomerName').textContent = customer.name;
        document.getElementById('selectedCustomerInfo').textContent = customer.mobile || '';
        selectedCard.dataset.mobileCustomerId = customer.id;
        if (editCustomerMobile) editCustomerMobile.dataset.customerName = customer.name;
        setCustomerMode('selected');
        loadPendingBills(customer);
        if (history.open) loadHistory(customer.id);
    }

    function openCustomerSearch() {
        selectedCustomer = null;
        customerId.value = '';
        setCustomerMode('search');
        customerSearch.focus();
        customers.search(customerSearch.value.trim());
    }

    function startNewCustomer(query) {
        if (customerToggle.dataset.canAdd !== '1') return;
        selectedCustomer = null;
        customerId.value = '';
        var isMobile = /^\+?[\d\s().-]+$/.test(query);
        newCustomerName.value = isMobile ? '' : query;
        newCustomerMobile.value = '+91';
        if (isMobile) {
            var digits = query.replace(/\D/g, '');
            if (query.startsWith('+') || query.startsWith('00')) {
                newCustomerMobile.value = query;
            } else if (/^91\d{10}$/.test(digits)) {
                newCustomerMobile.value = '+' + digits;
            } else {
                newCustomerMobile.value += ' ' + digits.replace(/^0(?=\d{10}$)/, '');
            }
        }
        setCustomerMode('new');
        (newCustomerName.value ? newCustomerMobile : newCustomerName).focus();
    }

    function lookupOption(label, onSelect) {
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'lookup-option';
        button.textContent = label;
        button.addEventListener('click', onSelect);
        return button;
    }

    function renderCustomerResults(data, query) {
        var matches = data.customers || [];
        if (!matches.length) {
            if (customerToggle.dataset.canAdd === '1') {
                customerResults.appendChild(lookupOption('No match. Add as new customer', function () {
                    startNewCustomer(query);
                }));
            } else {
                customerResults.textContent = 'No customers found.';
            }
            return;
        }

        matches.forEach(function (customer) {
            var button = lookupOption('', function () {
                selectCustomer(customer);
                if (Number(customer.remaining || 0) <= 0) serviceName.focus();
            });
            var name = document.createElement('strong');
            var details = document.createElement('small');
            name.textContent = customer.name;
            var due = Math.max(0, Number(customer.remaining || 0));
            details.textContent = [customer.mobile, due ? 'Due ' + money(due) : 'No balance due'].filter(Boolean).join(' · ');
            button.append(name, details);
            customerResults.appendChild(button);
        });
    }

    function renderServiceResults(data) {
        (data.services || []).forEach(function (name) {
            serviceSuggestions.appendChild(lookupOption(name, function () {
                serviceName.value = name;
                services.clear();
                totalAmount.focus();
            }));
        });
    }

    function loadHistory(id) {
        var version = ++historyVersion;
        historyContent.hidden = true;
        historyStatus.textContent = 'Loading history…';
        historyStatus.hidden = false;
        fetch(endpoint + '?action=history&customer_id=' + encodeURIComponent(id))
            .then(function (response) { return response.json(); })
            .then(function (data) {
                if (version !== historyVersion) return;
                if (data.error) throw new Error(data.error);
                document.getElementById('historyBilled').textContent = money(data.summary.total_bill);
                document.getElementById('historyPaid').textContent = money(data.summary.total_paid);
                document.getElementById('historyDue').textContent = money(data.summary.remaining);
                document.getElementById('invoiceHistory').innerHTML = data.invoices.length ? data.invoices.map(function (invoice) {
                    var due = Math.max(0, Number(invoice.total_amount) - Number(invoice.paid_amount));
                    return '<tr><td>' + escapeHtml(invoice.invoice_date) + '</td><td>' + escapeHtml(invoice.services || invoice.notes || '-') + '</td><td class="right">' + money(invoice.total_amount) + '</td><td class="right">' + money(invoice.paid_amount) + '</td><td class="right">' + money(due) + '</td></tr>';
                }).join('') : '<tr><td colspan="5" class="empty">No bills yet.</td></tr>';
                document.getElementById('paymentHistory').innerHTML = data.payments.length ? data.payments.map(function (payment) {
                    return '<tr><td>' + escapeHtml(payment.paid_date) + '</td><td>' + escapeHtml(payment.method || '-') + '</td><td>' + escapeHtml(payment.transaction_details || payment.note || '-') + '</td><td class="right">' + money(payment.paid_amount) + '</td></tr>';
                }).join('') : '<tr><td colspan="4" class="empty">No payments yet.</td></tr>';
                historyStatus.hidden = true;
                historyContent.hidden = false;
            })
            .catch(function () {
                if (version === historyVersion) historyStatus.textContent = 'Unable to load customer history.';
            });
    }

    var customers = createLookup('customers', customerResults, renderCustomerResults, 'Customer search is unavailable.');
    var services = createLookup('products', serviceSuggestions, renderServiceResults);

    customerSearch.addEventListener('input', function () {
        customers.search(customerSearch.value.trim());
    });
    customerSearch.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter' || event.isComposing) return;
        event.preventDefault();
        var matches = customerResults.querySelectorAll('button');
        if (matches.length === 1) matches[0].click();
        else if (matches.length > 1) matches[0].focus();
    });
    customerToggle.addEventListener('click', function () {
        if (newCustomerFields.hidden) startNewCustomer(customerSearch.value.trim());
        else openCustomerSearch();
    });
    document.getElementById('changeCustomer').addEventListener('click', openCustomerSearch);
    newBill.addEventListener('change', function () {
        if (newBill.checked) {
            pendingBillOptions.querySelectorAll('input:checked').forEach(function (checkbox) {
                checkbox.checked = false;
            });
            selectedBills.clear();
            updateBillSelection();
            serviceName.focus();
        }
    });

    serviceName.addEventListener('input', function () {
        services.search(serviceName.value.trim());
    });
    serviceName.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter' || event.isComposing) return;
        event.preventDefault();
        services.clear();
        totalAmount.focus();
    });
    document.addEventListener('focusin', function (event) {
        if (!serviceLookup.contains(event.target)) services.clear();
    });
    document.addEventListener('pointerdown', function (event) {
        if (!serviceLookup.contains(event.target)) services.clear();
    });

    history.addEventListener('toggle', function () {
        if (history.open && selectedCustomer) loadHistory(selectedCustomer.id);
    });

    totalAmount.addEventListener('input', updateRemaining);
    paidAmount.addEventListener('input', function () {
        payingInFull = false;
        updateRemaining();
    });
    payInFull.addEventListener('click', function () {
        if (!selectedBills.size && !totalAmount.checkValidity()) {
            totalAmount.reportValidity();
            totalAmount.focus();
            return;
        }
        payingInFull = true;
        updateRemaining();
    });

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        if (saveButton.disabled) return;
        if (Number(paidAmount.value || 0) > billAmount()) {
            setMessage(selectedBills.size ? 'Paid amount cannot exceed the pending amount.' : 'Paid amount cannot exceed the bill total.', 'error');
            paidAmount.focus();
            return;
        }
        if (!selectedCustomer && (newCustomerFields.hidden || !newCustomerName.value.trim())) {
            setMessage('Select a customer or add a new customer.', 'error');
            customerSearch.focus();
            return;
        }

        var data = new FormData(form);
        data.append('action', 'save');
        customers.clear();
        services.clear();
        entryFields.disabled = true;
        saveButton.disabled = true;
        saveButton.textContent = 'Saving…';
        setMessage('', '');
        fetch(endpoint, {method: 'POST', headers: {'Accept': 'application/json'}, body: data})
            .then(function (response) { return response.json(); })
            .then(function (result) {
                if (!result.success) throw new Error(result.error || result.message || 'Could not save the collection.');
                setMessage(result.message, 'ok');
                window.location.reload();
            })
            .catch(function (error) {
                setMessage(error.message || 'Could not save the collection.', 'error');
                entryFields.disabled = false;
                saveButton.disabled = false;
                saveButton.textContent = 'Save collection';
            });
    });
}());
</script>
</body>
</html>
