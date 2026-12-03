<?php
require_once __DIR__ . '/../includes/permissions.php';
admin_enforce_mapped_permission('edit');
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../helpers/billing_customer_mobile.php';

header('Content-Type: application/json; charset=UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Invalid request method.']);
    return;
}

$token = $_POST['csrf_token'] ?? null;
if (!is_string($token) || empty($_SESSION['billing_mobile_csrf']) || !hash_equals($_SESSION['billing_mobile_csrf'], $token)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Refresh the page and try again.']);
    return;
}

$customerId = filter_var($_POST['customer_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$mobile = billingNormalizeCustomerMobile($_POST['mobile'] ?? null);
if ($customerId === false || $mobile === null) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Enter a customer mobile number with a valid country code.']);
    return;
}

try {
    $stmt = $pdo->prepare('SELECT mobile FROM customers WHERE id = ?');
    $stmt->execute([$customerId]);
    $customer = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$customer) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Customer not found.']);
        return;
    }

    if ($mobile !== $customer['mobile']) {
        if (billingCustomerMobileExists($pdo, $mobile, $customerId)) {
            http_response_code(409);
            echo json_encode(['success' => false, 'error' => 'This mobile number already belongs to another customer.']);
            return;
        }

        $stmt = $pdo->prepare('UPDATE customers SET mobile = ? WHERE id = ? AND mobile <=> ?');
        $stmt->execute([$mobile, $customerId, $customer['mobile']]);
        if ($stmt->rowCount() !== 1) {
            http_response_code(409);
            echo json_encode(['success' => false, 'error' => 'The customer was updated elsewhere. Refresh and try again.']);
            return;
        }
    }

    echo json_encode(['success' => true, 'mobile' => $mobile]);
} catch (Throwable $e) {
    error_log('Billing customer mobile update failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Could not update the mobile number. Try again.']);
}
