<?php
require_once (is_file(__DIR__ . '/includes/permissions.php') ? __DIR__ . '/includes/permissions.php' : dirname(__DIR__) . '/includes/permissions.php');
admin_enforce_mapped_permission('auto');
/**
 * admin/services/accepted-appointments.php
 *
 * Simplified Accepted Appointments: Today + Future only
 * Data source: service_requests table
 */

require_once __DIR__ . '/../../config/db.php';
$canActOnAppointment = static fn (string $action): bool => vs_admin_can_access_operation(
    (int) $_SESSION['user_id'], 'services/accepted-appointments.php', $action
);

// Handle "Mark Completed" action
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action']) && $_POST['action'] === 'complete') {
        $appointmentIds = $_POST['appointment_ids'] ?? [];
        if (!empty($appointmentIds)) {
            $placeholders = implode(',', array_fill(0, count($appointmentIds), '?'));
            $sql = "
                UPDATE service_requests
                SET service_status = 'Completed',
                    updated_at = NOW()
                WHERE id IN ($placeholders)
                  AND category_slug = 'appointment'
                  AND payment_status IN ('Paid', 'Free')
                  AND service_status = 'Accepted'
            ";
            $params = $appointmentIds;
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            // WhatsApp: Appointment Completed (for each appointment)
            require_once __DIR__ . '/../../helpers/send_whatsapp.php';
            foreach ($appointmentIds as $id) {
                $st = $pdo->prepare("SELECT customer_name, mobile, tracking_id, form_data FROM service_requests WHERE id = ?");
                $st->execute([$id]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                if ($row && $row['mobile']) {
                    try {
                        $fd = json_decode($row['form_data'], true) ?? [];
                        $assignedDate = $fd['assigned_date'] ?? '';
                        $formattedDate = $assignedDate;
                        if ($assignedDate) {
                            $dobj = DateTime::createFromFormat('Y-m-d', $assignedDate);
                            if ($dobj) {
                                $formattedDate = $dobj->format('d F Y');
                            }
                        }

                        sendWhatsAppNotification(
                            'appointment_completed_admin',
                            [
                                'mobile' => $row['mobile'],
                                'name' => $row['customer_name'],
                                'tracking_id' => $row['tracking_id'],
                                'appointment_date' => $formattedDate
                            ]
                        );
                    } catch (Throwable $e) {
                        error_log('WhatsApp completed failed: ' . $e->getMessage());
                    }
                }
            }

            header('Location: accepted-appointments.php?success=completed');
            exit;
        }
    }
    
    // Handle "Cancel" action
    elseif (isset($_POST['action']) && $_POST['action'] === 'cancel') {
        $appointmentIds = $_POST['appointment_ids'] ?? [];
        if (!empty($appointmentIds)) {
            $placeholders = implode(',', array_fill(0, count($appointmentIds), '?'));
            $sql = "
                UPDATE service_requests
                SET service_status = 'Received',
                    updated_at = NOW()
                WHERE id IN ($placeholders)
                  AND category_slug = 'appointment'
                  AND payment_status IN ('Paid', 'Free')
                  AND service_status = 'Accepted'
            ";
            $params = $appointmentIds;
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            // WhatsApp: Appointment Cancelled (for each appointment)
            require_once __DIR__ . '/../../helpers/send_whatsapp.php';
            foreach ($appointmentIds as $id) {
                $st = $pdo->prepare("SELECT customer_name, mobile, tracking_id FROM service_requests WHERE id = ?");
                $st->execute([$id]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                if ($row && $row['mobile']) {
                    try {
                        sendWhatsAppNotification(
                            'appointment_cancelled_admin',
                            [
                                'mobile' => $row['mobile'],
                                'name' => $row['customer_name'],
                                'tracking_id' => $row['tracking_id']
                            ]
                        );
                    } catch (Throwable $e) {
                        error_log('WhatsApp cancel failed: ' . $e->getMessage());
                    }
                }
            }

            header('Location: accepted-appointments.php?success=cancelled');
            exit;
        }
    }
    
    // Handle "Send Custom Message" action
    elseif (isset($_POST['action']) && $_POST['action'] === 'send_message') {
        $appointmentIds = $_POST['appointment_ids'] ?? [];
        $customMessage = $_POST['custom_message'] ?? '';
        
        if (!empty($appointmentIds) && !empty($customMessage)) {
            require_once __DIR__ . '/../../helpers/send_whatsapp.php';
            $successCount = 0;
            
            foreach ($appointmentIds as $id) {
                $st = $pdo->prepare("SELECT customer_name, mobile FROM service_requests WHERE id = ?");
                $st->execute([$id]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                if ($row && $row['mobile']) {
                    try {
                        $result = sendWhatsAppNotification(
                            'admin_custom_message',
                            [
                                'mobile' => $row['mobile'],
                                'name' => $row['customer_name'] ?? 'Customer',
                                'message' => $customMessage
                            ]
                        );
                        
                        if ($result['success']) {
                            $successCount++;
                            error_log("Custom message sent to {$row['mobile']}: " . substr($customMessage, 0, 50));
                        } else {
                            error_log("Custom message failed to {$row['mobile']}: " . $result['message']);
                        }
                    } catch (Throwable $e) {
                        error_log('Custom message failed: ' . $e->getMessage());
                    }
                }
            }
            
            header('Location: accepted-appointments.php?success=message_sent&count=' . $successCount);
            exit;
        }
    }
}

// Group all accepted appointments by assigned date
$appointmentsByDate = [];
$sql = "
    SELECT id, tracking_id, customer_name, mobile, form_data, selected_products, created_at, updated_at
    FROM service_requests
    WHERE category_slug = 'appointment'
      AND payment_status IN ('Paid', 'Free')
      AND service_status = 'Accepted'
      AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(form_data,'$.assigned_date')), '') <> ''
      AND JSON_UNQUOTE(JSON_EXTRACT(form_data,'$.assigned_date')) >= CURDATE()
    ORDER BY created_at ASC
";
$stmt = $pdo->prepare($sql);
$stmt->execute();
$allAppointments = $stmt->fetchAll(PDO::FETCH_ASSOC);
foreach ($allAppointments as $row) {
    $fd = json_decode($row['form_data'], true);
    $assigned = $fd['assigned_date'] ?? null;
    if ($assigned) {
        $appointmentsByDate[$assigned][] = $row;
    }
}
ksort($appointmentsByDate);

// Default selected date: earliest available (today or future)
$selectedDate = null;
if (!empty($appointmentsByDate)) {
    if (isset($_GET['date']) && isset($appointmentsByDate[$_GET['date']])) {
        $selectedDate = $_GET['date'];
    } else {
        $selectedDate = array_key_first($appointmentsByDate);
    }
}

// Fetch appointments for selected date
$appointments = [];
if ($selectedDate !== null) {
        $sql = "
                SELECT id, tracking_id, customer_name, mobile, form_data, selected_products, created_at, updated_at
                FROM service_requests
                WHERE JSON_UNQUOTE(JSON_EXTRACT(form_data,'$.assigned_date')) = ?
                ORDER BY created_at ASC
        ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$selectedDate]);
    $appointments = $stmt->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Accepted Appointments</title>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<style>
body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: #f7f7fa; margin: 0; }
.admin-container { max-width: 1400px; margin: 0 auto; padding: 24px 12px; }
h1 { color: #800000; margin-bottom: 18px; }
.filter-bar { display: flex; gap: 12px; align-items: center; margin-bottom: 18px; }
#dateSelect { padding: 8px 12px; border-radius: 6px; border: 1px solid #ddd; min-width: 260px; }
.action-bar { display: none; background: #e9f7ef; border: 2px solid #28a745; border-radius: 8px; padding: 12px 16px; margin-bottom: 16px; align-items: center; gap: 12px; }
.action-bar.show { display: flex; }
.action-btn { padding: 6px 12px; border-radius: 6px; border: none; cursor: pointer; font-weight: 600; font-size: 0.85em; }
.btn-complete { background: #28a745; color: #fff; }
.btn-cancel { background: #dc3545; color: #fff; margin-left: 8px; }
.btn-message { background: #007bff; color: #fff; margin-left: 8px; }
.service-table { width: 100%; border-collapse: collapse; background: #fff; box-shadow: 0 2px 12px #e0bebe22; border-radius: 12px; table-layout: auto; font-size: 0.85em; }
.service-table th, .service-table td { padding: 8px 6px; border-bottom: 1px solid #f3caca; text-align: left; white-space: nowrap; }
.service-table th { background: #f9eaea; color: #800000; font-size: 0.9em; font-weight: 600; }
.service-table td { font-size: 0.95em; }
.service-table th:nth-child(1), .service-table td:nth-child(1) { width: 5%; }
.service-table th:nth-child(2), .service-table td:nth-child(2) { width: 9%; }
.service-table th:nth-child(3), .service-table td:nth-child(3) { width: 11%; }
.service-table th:nth-child(4), .service-table td:nth-child(4) { width: 13%; }
.service-table th:nth-child(5), .service-table td:nth-child(5) { width: 10%; }
.service-table th:nth-child(6), .service-table td:nth-child(6) { width: 12%; }
.service-table th:nth-child(7), .service-table td:nth-child(7) { width: 12%; }
.service-table th:nth-child(8), .service-table td:nth-child(8) { width: 11%; }
.service-table th:nth-child(9), .service-table td:nth-child(9) { width: 11%; }
.service-table th:nth-child(10), .service-table td:nth-child(10) { width: 11%; }
.no-data { text-align: center; color: #777; padding: 24px; }
.status-badge { padding: 4px 12px; border-radius: 8px; font-weight: 600; font-size: 0.9em; display: inline-block; min-width: 80px; text-align: center; }
.status-accepted { background: #e5f0ff; color: #0056b3; }
.modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: rgba(0,0,0,0.5); }
.modal.show { display: flex; align-items: center; justify-content: center; }
.modal-content { background: #fff; padding: 24px; border-radius: 12px; box-shadow: 0 4px 20px rgba(0,0,0,0.3); width: 90%; max-width: 500px; }
.modal-header { font-size: 1.3em; font-weight: 600; color: #800000; margin-bottom: 16px; }
.modal-body { margin-bottom: 16px; }
.modal-body textarea { width: 100%; height: 120px; padding: 10px; border: 1px solid #ddd; border-radius: 6px; font-family: Arial, sans-serif; resize: vertical; }
.modal-footer { display: flex; gap: 10px; justify-content: flex-end; }
.btn-send { background: #007bff; color: #fff; padding: 10px 20px; border: none; border-radius: 6px; cursor: pointer; font-weight: 600; }
.btn-close { background: #ccc; color: #333; padding: 10px 20px; border: none; border-radius: 6px; cursor: pointer; font-weight: 600; }
</style>
</head>
<body>
<div style="max-width:600px;margin:18px auto 0 auto;text-align:center;">
    <input type="text" id="globalSearch" placeholder="Search appointments..." style="width:100%;padding:10px 14px;font-size:1.1em;border-radius:8px;border:1px solid #ccc;">
</div>
<?php include __DIR__ . '/../includes/top-menu.php'; ?>
<div class="admin-container">
    <h1>Accepted Appointments</h1>

    <?php if (empty($appointmentsByDate)): ?>
        <div class="no-data" style="font-size:1.1em;color:#800000;font-weight:600;">No accepted appointments for today or future.</div>
    <?php else: ?>
        <?php foreach ($appointmentsByDate as $date => $appointments): ?>
            <?php $dobj = DateTime::createFromFormat('Y-m-d', $date); $disp = $dobj ? $dobj->format('d-M-Y') : $date; ?>
            <h2 style="margin-top:32px;color:#800000;font-size:1.3em;">
                <?= htmlspecialchars($disp) ?> - <?= count($appointments) ?> Accepted
            </h2>
            <div class="action-bar" id="actionBar-<?= htmlspecialchars($date) ?>">
                <span id="selectedCount-<?= htmlspecialchars($date) ?>">0</span> selected
                <?php if ($canActOnAppointment('complete')): ?><button class="action-btn btn-complete" onclick="submitComplete('<?= htmlspecialchars($date) ?>')">Mark Completed</button><?php endif; ?>
                <?php if ($canActOnAppointment('cancel')): ?><button class="action-btn btn-cancel" onclick="submitCancel('<?= htmlspecialchars($date) ?>')">Cancel Appointments</button><?php endif; ?>
                <?php if ($canActOnAppointment('message')): ?><button class="action-btn btn-message" onclick="openMessageModal('<?= htmlspecialchars($date) ?>')">Send Message</button><?php endif; ?>
            </div>
            <form id="completeForm-<?= htmlspecialchars($date) ?>" method="POST">
                <input type="hidden" name="action" value="complete">
                <table class="service-table">
                    <thead>
                        <tr>
                            <th><input type="checkbox" class="selectAll" data-date="<?= htmlspecialchars($date) ?>"></th>
                            <th>View</th>
                            <th>Tracking ID</th>
                            <th>Products</th>
                            <th>Customer Name</th>
                            <th>Mobile</th>
                            <th>Preferred Date</th>
                            <th>Scheduled Time</th>
                            <th>Payment Status</th>
                            <th>Service Status</th>
                            <th>Updated At</th>
                            <th>Notes</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($appointments as $a):
                        $fd = json_decode($a['form_data'], true) ?? [];
                        $notes = isset($fd['notes']) ? htmlspecialchars($fd['notes']) : '';
                        $preferredDate = $fd['preferred_date'] ?? '';
                        if ($preferredDate) {
                            $preferredDateObj = DateTime::createFromFormat('Y-m-d', $preferredDate);
                            $preferredDisplay = $preferredDateObj ? $preferredDateObj->format('d-M-Y') : $preferredDate;
                        } else {
                            $preferredDisplay = '--';
                        }
                        $updatedDisplay = '';
                        if (!empty($a['updated_at'])) {
                            $uo = new DateTime($a['updated_at']);
                            $updatedDisplay = $uo->format('d-M-Y h:i A');
                        }
                        $fromTime = $fd['assigned_from_time'] ?? ($fd['time_from'] ?? '');
                        $toTime = $fd['assigned_to_time'] ?? ($fd['time_to'] ?? '');
                    ?>
                        <tr>
                            <td><input type="checkbox" class="rowCheckbox" value="<?= (int)$a['id'] ?>" data-date="<?= htmlspecialchars($date) ?>"></td>
                            <td><a href="view.php?id=<?= (int)$a['id'] ?>" class="view-btn" style="padding:6px 14px;background:#007bff;color:#fff;border-radius:6px;text-decoration:none;font-weight:600;">View</a></td>
                            <td><?= htmlspecialchars($a['tracking_id']) ?></td>
                            <td>
                                <?php
                                $products = '-';
                                $decoded = json_decode($a['selected_products'], true);
                                if (is_array($decoded) && count($decoded)) {
                                    $productDetails = [];
                                    foreach ($decoded as $prod) {
                                        $qty = isset($prod['qty']) ? (int)$prod['qty'] : 1;
                                        $name = isset($prod['name']) ? htmlspecialchars($prod['name']) : '';
                                        $price = isset($prod['price']) ? $prod['price'] : '';
                                        if ($name === '' && isset($prod['id'])) {
                                            $pid = (int)$prod['id'];
                                            $stmtP = $pdo->prepare('SELECT product_name FROM products WHERE id = ? LIMIT 1');
                                            $stmtP->execute([$pid]);
                                            $rowP = $stmtP->fetch(PDO::FETCH_ASSOC);
                                            if ($rowP && isset($rowP['product_name'])) {
                                                $name = htmlspecialchars($rowP['product_name']);
                                            }
                                        }
                                        if ($name !== '') {
                                            $label = $name . ' x' . $qty;
                                            if ($price !== '') {
                                                $label .= ' (&#8377;' . number_format((float)$price, 2) . ')';
                                            }
                                            $productDetails[] = $label;
                                        }
                                    }
                                    if ($productDetails) {
                                        $products = implode(', ', $productDetails);
                                    }
                                }
                                echo $products;
                                ?>
                            </td>
                            <td>
                                <a href="../cif/index.php?prefill_name=<?= rawurlencode($a['customer_name']) ?>" style="color:#0056b3;text-decoration:underline;">
                                    <?= htmlspecialchars($a['customer_name']) ?>
                                </a>
                            </td>
                            <td><?= htmlspecialchars(vs_format_mobile_from_form_data($a['mobile'] ?? '', $a['form_data'] ?? null)) ?></td>
                            <td style="font-weight:600;color:#800000;">
                                <?= htmlspecialchars($preferredDisplay) ?>
                            </td>
                            <td><?= htmlspecialchars($fromTime) ?> - <?= htmlspecialchars($toTime) ?></td>
                            <td><span class="status-badge payment-paid">Paid</span></td>
                            <td><span class="status-badge status-accepted">Accepted</span></td>
                            <td><?= htmlspecialchars($updatedDisplay) ?></td>
                            <td><?= $notes ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </form>
        <?php endforeach; ?>
    <?php endif; ?>
</div>
<script>
// Global search filter for all tables
document.addEventListener('DOMContentLoaded', function() {
    const searchInput = document.getElementById('globalSearch');
    if (!searchInput) return;
    searchInput.addEventListener('input', function() {
        const val = this.value.trim().toLowerCase();
        document.querySelectorAll('.service-table tbody tr').forEach(row => {
            const text = row.textContent.toLowerCase();
            row.style.display = val === '' || text.includes(val) ? '' : 'none';
        });
    });
});
// Track selected appointments per date
let selectedAppointmentsByDate = {};

function updateActionBar(date) {
    const checkboxes = document.querySelectorAll('.rowCheckbox[data-date="' + date + '"]:checked');
    selectedAppointmentsByDate[date] = Array.from(checkboxes).map(cb => cb.value);
    const count = selectedAppointmentsByDate[date].length;
    document.getElementById('selectedCount-' + date).textContent = count;
    document.getElementById('actionBar-' + date).classList.toggle('show', count > 0);
}

// Select/Deselect all checkboxes per table
setTimeout(function() {
    document.querySelectorAll('.selectAll').forEach(selectAll => {
        const date = selectAll.getAttribute('data-date');
        selectAll.addEventListener('change', function () {
            document.querySelectorAll('.rowCheckbox[data-date="' + date + '"]').forEach(cb => {
                cb.checked = selectAll.checked;
            });
            updateActionBar(date);
        });
    });
    // Listen to individual checkbox changes per table
    document.querySelectorAll('.rowCheckbox').forEach(checkbox => {
        const date = checkbox.getAttribute('data-date');
        checkbox.addEventListener('change', function() {
            updateActionBar(date);
        });
    });
}, 100);

function submitComplete(date) {
    const ids = selectedAppointmentsByDate[date] || [];
    if (ids.length === 0) return;
    if (!confirm(`Mark ${ids.length} appointment(s) as Completed?`)) return;
    const form = document.getElementById('completeForm-' + date);
    Array.from(form.querySelectorAll('input[name="appointment_ids[]"]')).forEach(el => el.remove());
    ids.forEach(id => {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'appointment_ids[]';
        input.value = id;
        form.appendChild(input);
    });
    form.action = '?action=complete';
    form.submit();
}

function submitCancel(date) {
    const ids = selectedAppointmentsByDate[date] || [];
    if (ids.length === 0) return;
    if (!confirm(`Cancel ${ids.length} appointment(s)? Customers will be notified.`)) return;
    const form = document.getElementById('completeForm-' + date);
    Array.from(form.querySelectorAll('input[name="appointment_ids[]"]')).forEach(el => el.remove());
    ids.forEach(id => {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'appointment_ids[]';
        input.value = id;
        form.appendChild(input);
    });
    form.action = location.href;
    form.querySelector('input[name="action"]').value = 'cancel';
    form.submit();
}

function openMessageModal(date) {
    const ids = selectedAppointmentsByDate[date] || [];
    if (ids.length === 0) {
        alert('Please select at least one appointment');
        return;
    }
    document.getElementById('messageModal').classList.add('show');
    document.getElementById('messageModal').setAttribute('data-date', date);
}

function closeMessageModal() {
    document.getElementById('messageModal').classList.remove('show');
    document.getElementById('customMessage').value = '';
}

function submitMessage() {
    const date = document.getElementById('messageModal').getAttribute('data-date');
    const ids = selectedAppointmentsByDate[date] || [];
    const message = document.getElementById('customMessage').value.trim();
    if (!message) {
        alert('Please write a message');
        return;
    }
    if (!confirm(`Send message to ${ids.length} customer(s)?`)) return;
    const form = document.getElementById('completeForm-' + date);
    Array.from(form.querySelectorAll('input[name="appointment_ids[]"]')).forEach(el => el.remove());
    ids.forEach(id => {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'appointment_ids[]';
        input.value = id;
        form.appendChild(input);
    });
    const msgInput = document.createElement('input');
    msgInput.type = 'hidden';
    msgInput.name = 'custom_message';
    msgInput.value = message;
    form.appendChild(msgInput);
    form.action = location.href;
    form.querySelector('input[name="action"]').value = 'send_message';
    form.submit();
    closeMessageModal();
}

document.getElementById('messageModal')?.addEventListener('click', (e) => {
    if (e.target.id === 'messageModal') closeMessageModal();
});
</script>

<?php if ($canActOnAppointment('message')): ?>
<!-- Custom Message Modal -->
<div id="messageModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">Send Custom Message</div>
        <div class="modal-body">
            <textarea id="customMessage" placeholder="Type your message here..."></textarea>
        </div>
        <div class="modal-footer">
            <button class="btn-close" onclick="closeMessageModal()">Cancel</button>
            <button class="btn-send" onclick="submitMessage()">Send Message</button>
        </div>
    </div>
</div>

<?php endif; ?>
</body>
</html>


