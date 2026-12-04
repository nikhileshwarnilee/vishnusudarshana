<?php
require_once (is_file(__DIR__ . '/includes/permissions.php') ? __DIR__ . '/includes/permissions.php' : dirname(__DIR__) . '/includes/permissions.php');
admin_enforce_mapped_permission('auto');
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../helpers/token_booking_opening.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');

try {
    $date = $_GET['date'] ?? '';
    $location = $_GET['location'] ?? '';

    if ($date === '' || $location === '') {
        echo json_encode(['success' => false, 'message' => 'Missing date or location.']);
        exit;
    }

    $row = findTokenBookingSchedule($pdo, $date, $location);

    if ($row) {
        echo json_encode(['success' => true,
            'data' => array_intersect_key($row, array_flip(['token_date', 'from_time', 'to_time', 'unbooked_tokens'])),
            'opening' => tokenBookingOpening($row, $date),
        ]);
        exit;
    }

    echo json_encode(['success' => false, 'message' => 'No tokens available for this date/location.']);
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'message' => 'Server error fetching availability.']);
}

