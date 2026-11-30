<?php
require_once (is_file(__DIR__ . '/includes/permissions.php') ? __DIR__ . '/includes/permissions.php' : dirname(__DIR__) . '/includes/permissions.php');
admin_enforce_mapped_permission('auto');
// collect-payment.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
header('Content-Type: application/json');
if (!isset($_SESSION['user_id'])) {
	echo json_encode(['success'=>false, 'error'=>'Not logged in.']);
	exit;
}
require_once __DIR__ . '/../../config/db.php';

$customer_id = isset($_POST['customer_id']) ? (int)$_POST['customer_id'] : 0;
$invoiceId = filter_var($_POST['invoice_id'] ?? '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
$requireExactAmount = $invoiceId > 0 || ($_POST['require_exact_amount'] ?? '') === '1';
$amount = is_numeric($_POST['amount'] ?? null) ? (float) $_POST['amount'] : 0.0;
$note = trim($_POST['note'] ?? '');
$pay_method = trim($_POST['pay_method'] ?? '');
$pay_date = $_POST['pay_date'] ?? date('Y-m-d');
$transaction_details = trim($_POST['transaction_details'] ?? '');

if ($customer_id <= 0 || $invoiceId === false || !is_finite($amount) || $amount <= 0 || round($amount, 2) !== $amount) {
	echo json_encode(['success'=>false, 'error'=>'Invalid customer or amount.']);
	exit;
}

$paid_any = false;
$pdo->beginTransaction();
try {
	// Lock pending balances while allocating the payment oldest first.
	$invoiceFilter = $invoiceId > 0 ? ' AND id = ?' : '';
	$invoices = $pdo->prepare('SELECT id, total_amount - COALESCE(paid_amount, 0) AS pending_amount
		FROM invoices WHERE customer_id = ? AND total_amount > COALESCE(paid_amount, 0)
		' . $invoiceFilter . ' ORDER BY invoice_date ASC, id ASC FOR UPDATE');
	$invoices->execute($invoiceId > 0 ? [$customer_id, $invoiceId] : [$customer_id]);
	$pendingInvoices = $invoices->fetchAll(PDO::FETCH_ASSOC);
	if ($requireExactAmount && $amount > round(array_sum(array_column($pendingInvoices, 'pending_amount')), 2)) {
		throw new DomainException('The outstanding balance changed. Refresh the list and try again.');
	}
	$update = $pdo->prepare('UPDATE invoices SET paid_amount = COALESCE(paid_amount, 0) + ? WHERE id = ?');
	$insert = $pdo->prepare('INSERT INTO payments (customer_id, invoice_id, paid_date, paid_amount, note, method, transaction_details) VALUES (?,?,?,?,?,?,?)');

	$remaining = $amount;
	foreach ($pendingInvoices as $inv) {
		$pay = min((float) $inv['pending_amount'], $remaining);
		if ($pay > 0) {
			$update->execute([$pay, $inv['id']]);
			$insert->execute([
				$customer_id,
				$inv['id'],
				$pay_date,
				$pay,
				$note,
				$pay_method,
				$transaction_details
			]);
			$remaining = round($remaining - $pay, 2);
			$paid_any = true;
		}
		if ($remaining <= 0) break;
	}
	$pdo->commit();
} catch (Throwable $e) {
	if ($pdo->inTransaction()) {
		$pdo->rollBack();
	}
	if (!$e instanceof DomainException) {
		error_log('Unable to collect invoice payment: ' . $e->getMessage());
	}
	echo json_encode(['success'=>false, 'error'=>$e instanceof DomainException ? $e->getMessage() : 'Unable to record the payment. Please try again.']);
	exit;
}

if ($amount > 0 && $paid_any) {
	echo json_encode(['success'=>true]);
} else {
	echo json_encode(['success'=>false, 'error'=>'No dues found or nothing paid.']);
}



