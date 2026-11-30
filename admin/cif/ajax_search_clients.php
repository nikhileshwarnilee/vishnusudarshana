<?php
require_once (is_file(__DIR__ . '/includes/permissions.php') ? __DIR__ . '/includes/permissions.php' : dirname(__DIR__) . '/includes/permissions.php');
admin_enforce_mapped_permission('auto');
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../helpers/cif_clients.php';
header('Content-Type: application/json');
$q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
if ($q === '') {
    echo json_encode([]);
    exit;
}
$matches = cifClientsMatchingSearch(getCifClientProfiles($pdo), $q);
usort($matches, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
$results = array_map(
    static fn (array $client): array => array_intersect_key($client, ['id' => true, 'name' => true, 'mobile' => true]),
    array_slice($matches, 0, 10)
);
echo json_encode($results, JSON_INVALID_UTF8_SUBSTITUTE);

