<?php

if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}

$query = array_intersect_key($_GET, array_flip(['birthdays', 'search', 'page', 'edit']));
header('Location: ../crm/customerdatabase.php' . ($query ? '?' . http_build_query($query) : ''), true, 302);
exit;
