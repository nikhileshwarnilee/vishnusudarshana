<?php
require_once __DIR__ . '/../includes/permissions.php';
admin_enforce_mapped_permission('view');

// Keep existing bookmarks and filter links on the combined workspace.
$query = array_intersect_key($_GET, array_flip(['search', 'from_date', 'to_date', 'customer_id', 'status', 'page']));
$query['view'] = 'dues';
header('Location: invoice-list.php?' . http_build_query($query));
exit;




