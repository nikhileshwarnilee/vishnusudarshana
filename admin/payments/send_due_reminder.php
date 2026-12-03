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
session_write_close();

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../helpers/send_whatsapp.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'send_due_reminder') {
    $customerId = isset($_POST['customer_id']) ? (int)$_POST['customer_id'] : 0;
    if ($customerId <= 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid parameters']);
        exit;
    }
    
    try {
        $stmt = $pdo->prepare('SELECT c.name, c.mobile,
            (SELECT COALESCE(SUM(GREATEST(i.total_amount - COALESCE(i.paid_amount, 0), 0)), 0)
             FROM invoices i WHERE i.customer_id = c.id) AS due_amount
            FROM customers c WHERE c.id = ?');
        $stmt->execute([$customerId]);
        $customer = $stmt->fetch(PDO::FETCH_ASSOC);
        $customerName = trim((string) ($customer['name'] ?? ''));
        $mobile = trim((string) ($customer['mobile'] ?? ''));
        $dueAmount = (float) ($customer['due_amount'] ?? 0);
        if ($customerName === '' || $mobile === '' || $dueAmount <= 0) {
            echo json_encode(['success' => false, 'message' => 'The customer needs a mobile number and an outstanding balance.']);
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
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'custom_msg') {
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
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['due_reminder_recipients', 'send_to_all'], true)) {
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

        if ($_POST['action'] === 'due_reminder_recipients') {
            $customerIds = [];
            foreach ($customers as $customer) {
                if (trim((string) $customer['name']) !== '' && formatWhatsAppPhone((string) $customer['mobile'])) {
                    $customerIds[] = (int) $customer['id'];
                }
            }
            echo json_encode([
                'success' => true,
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





