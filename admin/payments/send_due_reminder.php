<?php
require_once (is_file(__DIR__ . '/includes/permissions.php') ? __DIR__ . '/includes/permissions.php' : dirname(__DIR__) . '/includes/permissions.php');
admin_enforce_mapped_permission('auto');
// send_due_reminder.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Not logged in']);
    exit;
}

$action = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['action'] ?? '') : '';
$billingUserId = (int) $_SESSION['user_id'];
$canViewInvoices = vs_admin_can_access_operation($billingUserId, 'payments/invoice-list.php', 'invoices');
$canViewDues = vs_admin_can_access_operation($billingUserId, 'payments/invoice-list.php', 'dues');
$invoiceReminder = $action === 'send_due_reminder' && array_key_exists('invoice_id', $_POST);
$canViewSource = $invoiceReminder ? $canViewInvoices : $canViewDues;
if ($action === 'custom_msg') {
    $canViewSource = $canViewInvoices || $canViewDues;
}
if (!$canViewSource) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'You do not have access to this billing view.']);
    exit;
}
$invoiceId = null;
if ($invoiceReminder) {
    $invoiceId = filter_var($_POST['invoice_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($invoiceId === false) {
        echo json_encode(['success' => false, 'message' => 'Select a valid invoice.']);
        exit;
    }
    if (!vs_admin_can_access_route((int) $_SESSION['user_id'], 'payments/view-invoice.php', 'view')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'You do not have permission to view invoices.']);
        exit;
    }
}
$customerId = filter_var($_POST['customer_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($action === 'send_bulk_due_reminder') {
    $job = $_SESSION['billing_due_reminder_job'] ?? [];
    $token = $_POST['job'] ?? null;
    if (!is_string($token) || !isset($job['token'], $job['remaining'][$customerId]) || !hash_equals($job['token'], $token)) {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'This bulk reminder is no longer active.']);
        exit;
    }
    unset($_SESSION['billing_due_reminder_job']['remaining'][$customerId]);
    if (empty($_SESSION['billing_due_reminder_job']['remaining'])) {
        unset($_SESSION['billing_due_reminder_job']);
    }
}
if ($action !== 'due_reminder_recipients') {
    session_write_close();
}

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../helpers/send_whatsapp.php';

if ($action === 'send_due_reminder' || $action === 'send_bulk_due_reminder') {
    if ($customerId <= 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid parameters']);
        exit;
    }
    
    try {
        $invoiceFilter = $invoiceId === null ? '' : ' AND i.id = ?';
        $stmt = $pdo->prepare("SELECT c.name, c.mobile,
            (SELECT COALESCE(SUM(GREATEST(i.total_amount - COALESCE(i.paid_amount, 0), 0)), 0)
             FROM invoices i WHERE i.customer_id = c.id$invoiceFilter) AS due_amount
            FROM customers c WHERE c.id = ?");
        $stmt->execute($invoiceId === null ? [$customerId] : [$invoiceId, $customerId]);
        $customer = $stmt->fetch(PDO::FETCH_ASSOC);
        $customerName = trim((string) ($customer['name'] ?? ''));
        $mobile = trim((string) ($customer['mobile'] ?? ''));
        $dueAmount = (float) ($customer['due_amount'] ?? 0);
        if ($customerName === '' || $mobile === '') {
            echo json_encode(['success' => false, 'message' => 'The customer needs a name and mobile number.']);
            exit;
        }
        if ($dueAmount <= 0) {
            $message = $invoiceId === null
                ? 'The customer has no outstanding balance.'
                : 'The invoice is unavailable for this customer or has no outstanding balance.';
            echo json_encode(['success' => false, 'message' => $message]);
            exit;
        }

        // Format due amount
        $formattedAmount = number_format($dueAmount, 2, '.', '');
        
        // Send WhatsApp reminder
        $result = sendWhatsAppMessage(
            $mobile,
            'PAYMENT_DUES_REMINDER',
            [
                'name' => $customerName,
                'due_amount' => $formattedAmount
            ]
        );
        
        if ($result['success']) {
            error_log("Payment due reminder sent to $mobile for customer $customerName, amount: &#8377;$formattedAmount");
            echo json_encode(['success' => true]);
        } else {
            error_log("Payment due reminder failed for $mobile: " . ($result['message'] ?? 'Unknown error'));
            echo json_encode(['success' => false, 'message' => $result['message'] ?? 'Failed to send']);
        }
    } catch (Throwable $e) {
        error_log('Payment due reminder exception: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Exception: ' . $e->getMessage()]);
    }
} elseif ($action === 'custom_msg') {
    // Send custom message using admin notes template
    $customerId = isset($_POST['customer_id']) ? (int)$_POST['customer_id'] : 0;
    $message = trim($_POST['message'] ?? '');
    
    if ($customerId <= 0 || !$message) {
        echo json_encode(['success' => false, 'message' => 'Invalid parameters']);
        exit;
    }
    
    try {
        $stmt = $pdo->prepare('SELECT name, mobile FROM customers WHERE id = ?');
        $stmt->execute([$customerId]);
        $customer = $stmt->fetch(PDO::FETCH_ASSOC);
        $customerName = trim((string) ($customer['name'] ?? ''));
        $mobile = trim((string) ($customer['mobile'] ?? ''));
        if ($customerName === '' || $mobile === '') {
            echo json_encode(['success' => false, 'message' => 'The customer needs a mobile number.']);
            exit;
        }

        $result = sendWhatsAppMessage(
            $mobile,
            'APPOINTMENT_MESSAGE',
            [
                'name' => $customerName,
                'message' => $message
            ]
        );
        
        if ($result['success']) {
            error_log("Custom message sent to $mobile for customer $customerName (ID $customerId)");
            echo json_encode(['success' => true]);
        } else {
            error_log("Custom message failed for $mobile: " . ($result['message'] ?? 'Unknown error'));
            echo json_encode(['success' => false, 'message' => $result['message'] ?? 'Failed to send']);
        }
    } catch (Throwable $e) {
        error_log('Custom message exception: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Exception: ' . $e->getMessage()]);
    }
} elseif (in_array($action, ['due_reminder_recipients', 'send_to_all'], true)) {
    try {
        // Get all customers with unpaid dues
        $sql = "SELECT c.id, c.name, c.mobile,
                COALESCE(SUM(GREATEST(i.total_amount - COALESCE(i.paid_amount, 0), 0)), 0) AS unpaid_dues
            FROM customers c
            LEFT JOIN invoices i ON i.customer_id = c.id
            GROUP BY c.id, c.name, c.mobile
            HAVING unpaid_dues > 0
            ORDER BY c.name ASC";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute();
        $customers = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if ($action === 'due_reminder_recipients') {
            $customerIds = [];
            foreach ($customers as $customer) {
                if (trim((string) $customer['name']) !== '' && formatWhatsAppPhone((string) $customer['mobile'])) {
                    $customerIds[] = (int) $customer['id'];
                }
            }
            $jobToken = bin2hex(random_bytes(16));
            $_SESSION['billing_due_reminder_job'] = ['token' => $jobToken, 'remaining' => array_fill_keys($customerIds, true)];
            echo json_encode([
                'success' => true,
                'job' => $jobToken,
                'customer_ids' => $customerIds,
                'skipped' => count($customers) - count($customerIds),
            ]);
            exit;
        }
        
        $count = 0;
        $failed = 0;
        
        foreach ($customers as $customer) {
            if (empty($customer['mobile'])) {
                $failed++;
                continue;
            }
            
            $formattedAmount = number_format($customer['unpaid_dues'], 2, '.', '');
            
            $result = sendWhatsAppMessage(
                $customer['mobile'],
                'PAYMENT_DUES_REMINDER',
                [
                    'name' => $customer['name'],
                    'due_amount' => $formattedAmount
                ]
            );
            
            if ($result['success']) {
                $count++;
                error_log("Bulk: Payment due reminder sent to {$customer['mobile']} for {$customer['name']}, amount: &#8377;$formattedAmount");
            } else {
                $failed++;
                error_log("Bulk: Payment due reminder failed for {$customer['mobile']}: " . ($result['message'] ?? 'Unknown error'));
            }
        }
        
        echo json_encode([
            'success' => true,
            'count' => $count,
            'failed' => $failed,
            'message' => "Sent to $count customer(s)" . ($failed > 0 ? ", $failed failed" : "")
        ]);
    } catch (Throwable $e) {
        error_log('Bulk payment due reminder exception: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Exception: ' . $e->getMessage()]);
    }
} else {
    echo json_encode(['success' => false, 'message' => 'Invalid request']);
}





