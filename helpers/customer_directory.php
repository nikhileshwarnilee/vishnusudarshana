<?php

require_once __DIR__ . '/cif_clients.php';

function customerDirectoryTables(PDO $pdo): array
{
    return array_fill_keys($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), true);
}

function customerDirectorySources(PDO $pdo, array $tables): array
{
    $sources = [];
    if (isset($tables['cif_clients'])) {
        $markerJoin = isset($tables['customer_directory_manual_clients'])
            ? 'LEFT JOIN customer_directory_manual_clients m ON m.client_id = c.id' : '';
        $manual = $markerJoin === '' ? '0' : 'm.client_id IS NOT NULL';
        $linked = [];
        foreach (['cif_enquiries', 'remedies'] as $table) {
            if (isset($tables[$table])) {
                $linked[] = "EXISTS (SELECT 1 FROM $table linked WHERE linked.client_id = c.id)";
            }
        }
        $linkedSql = $linked ? implode(' OR ', $linked) : '0';
        $sources['cif_clients'] = ['CIF', "SELECT c.id, c.name, c.mobile, c.address, c.dob,
            c.birth_time, c.birth_place, ($manual) AS manual, ($linkedSql) AS linked
            FROM cif_clients c $markerJoin ORDER BY c.id DESC"];
    }
    if (isset($tables['customers'])) {
        $sources['customers'] = ['Billing', 'SELECT id, name, mobile, address FROM customers ORDER BY id DESC'];
    }
    if (isset($tables['service_requests'])) {
        $sources['service_requests'] = ['Services & appointments', 'SELECT id, customer_name AS name, mobile,
            city AS address, form_data, category_slug AS category FROM service_requests ORDER BY id DESC'];
    }
    if (isset($tables['event_registrations'])) {
        $eventFields = '';
        $eventJoin = '';
        if (isset($tables['event_registration_data'])) {
            $eventFields = ', d.address, d.dob, d.birth_time, d.birth_place';
            $field = "LOWER(REPLACE(REPLACE(TRIM(field_name), '_', ' '), '-', ' '))";
            $eventJoin = "LEFT JOIN (
                SELECT registration_id,
                       MAX(CASE WHEN $field LIKE '%city%' OR $field LIKE '%address%' OR $field LIKE '%location%' THEN value END) AS address,
                       MAX(CASE WHEN $field IN ('dob', 'birth date', 'date of birth') THEN value END) AS dob,
                       MAX(CASE WHEN $field IN ('birth time', 'time of birth') THEN value END) AS birth_time,
                       MAX(CASE WHEN $field IN ('birth place', 'place of birth') THEN value END) AS birth_place
                FROM event_registration_data GROUP BY registration_id
            ) d ON d.registration_id = r.id";
        }
        $sources['event_registrations'] = ['Event registrations',
            "SELECT r.id, r.name, r.phone AS mobile $eventFields FROM event_registrations r $eventJoin ORDER BY r.id DESC"];
    }
    if (isset($tables['token_bookings'])) {
        $sources['token_bookings'] = ['Token bookings', 'SELECT id, name, mobile, location AS address FROM token_bookings ORDER BY id DESC'];
    }
    if (isset($tables['visitor_tickets'])) {
        $sources['visitor_tickets'] = ['Visitor logs', 'SELECT id, visitor_name AS name, contact_number AS mobile, address
            FROM visitor_tickets ORDER BY id DESC'];
    }
    if (isset($tables['vastu_visits'])) {
        $areaField = isset($tables['vastu_visit_areas']) ? "NULLIF(TRIM(a.area_name), '')" : 'NULL';
        $areaJoin = isset($tables['vastu_visit_areas']) ? 'LEFT JOIN vastu_visit_areas a ON a.id = v.area_id' : '';
        $sources['vastu_visits'] = ['Vastu visits', "SELECT v.id, v.customer_name AS name, v.contact_number AS mobile,
            CONCAT_WS(', ', NULLIF(TRIM(v.address_line1), ''), NULLIF(TRIM(v.landmark), ''), $areaField) AS address
            FROM vastu_visits v $areaJoin ORDER BY v.id DESC"];
    }
    if (isset($tables['event_waitlist'])) {
        $sources['event_waitlist'] = ['Event waitlist', 'SELECT id, name, phone AS mobile FROM event_waitlist ORDER BY id DESC'];
    }
    if (isset($tables['pending_payments'])) {
        $sources['pending_payments'] = ['Service checkout', "SELECT id, customer_details, form_data,
            category FROM pending_payments WHERE source = 'service' ORDER BY id DESC"];
    }
    if (isset($tables['appointments'])) {
        $columns = $pdo->query('SHOW COLUMNS FROM appointments')->fetchAll(PDO::FETCH_COLUMN);
        $name = array_values(array_intersect(['customer_name', 'full_name', 'name'], $columns))[0] ?? null;
        $mobile = array_values(array_intersect(['mobile', 'phone', 'contact_number', 'phone_number'], $columns))[0] ?? null;
        $address = array_values(array_intersect(['address', 'city'], $columns))[0] ?? null;
        if ($name !== null && $mobile !== null && in_array('id', $columns, true)) {
            $addressField = $address === null ? "''" : "`$address`";
            $sources['appointments'] = ['Legacy appointments', "SELECT id, `$name` AS name, `$mobile` AS mobile,
                $addressField AS address FROM appointments ORDER BY id DESC"];
        }
    }

    return $sources;
}

function customerDirectoryText(array $row, string $key): string
{
    return is_string($row[$key] ?? null) ? trim($row[$key]) : '';
}

function customerDirectoryRows(PDO $pdo, array $sources): Generator
{
    foreach ($sources as $source => [$label, $sql]) {
        $stmt = $pdo->query($sql);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (isset($row['form_data']) || isset($row['customer_details'])) {
                $form = (array) json_decode((string) ($row['form_data'] ?? ''), true);
                $details = (array) json_decode((string) ($row['customer_details'] ?? ''), true);
                $form = array_replace($form, array_filter($details, static fn ($value) => is_string($value) && trim($value) !== ''));
                $name = customerDirectoryText($row, 'name');
                $mobile = customerDirectoryText($row, 'mobile');
                $row['name'] = in_array(strtolower($name), ['', 'n/a'], true) ? customerDirectoryText($form, 'full_name') : $name;
                $row['mobile'] = in_array(strtolower($mobile), ['', 'n/a'], true) ? customerDirectoryText($form, 'mobile') : $mobile;
                $row['address'] = customerDirectoryText($row, 'address') ?: customerDirectoryText($form, 'city');
                if (preg_match('/^\+?[\d\s().-]+$/D', $row['mobile'])) {
                    $row['mobile'] = vs_format_mobile_from_form_data($row['mobile'], $form);
                }
                $person = cifClientTextKey(customerDirectoryText($form, 'person_name'));
                // Service forms also capture birth details for children and matchmaking participants.
                if (($row['category'] ?? '') === 'astrology-consultation'
                    && ($person === '' || $person === cifClientTextKey($row['name']))) {
                    $row['dob'] = customerDirectoryText($form, 'dob');
                    $row['birth_time'] = customerDirectoryText($form, 'tob');
                    $row['birth_place'] = customerDirectoryText($form, 'pob');
                }
            }
            yield [
                'key' => $source . ':' . (int) $row['id'],
                'cif_id' => $source === 'cif_clients' ? (int) $row['id'] : 0,
                'source' => !empty($row['manual']) ? 'Added here' : $label,
                'manual' => !empty($row['manual']),
                'linked' => !empty($row['linked']),
                'name' => customerDirectoryText($row, 'name'),
                'mobile' => customerDirectoryText($row, 'mobile'),
                'address' => customerDirectoryText($row, 'address'),
                'dob' => cifClientBirthDate(customerDirectoryText($row, 'dob')),
                'birth_time' => cifClientBirthTime(customerDirectoryText($row, 'birth_time')) ?? '',
                'birth_place' => customerDirectoryText($row, 'birth_place'),
            ];
        }
    }
}

function customerDirectoryProfiles(iterable $records): array
{
    $rows = [];
    $parents = [];
    $identities = [];
    foreach ($records as $record) {
        foreach (['name', 'mobile'] as $field) {
            if (strtolower($record[$field]) === 'n/a') {
                $record[$field] = '';
            }
        }
        if ($record['name'] === '' && $record['mobile'] === '') {
            continue;
        }
        $record['whatsapp_number'] = cifClientWhatsAppNumber($record['mobile']);
        $id = count($rows);
        $rows[$id] = $record;
        $parents[$id] = $id;
        $keys = cifClientIdentityKeys($record);
        if (!$keys && $record['whatsapp_number'] !== '') {
            $keys[] = '|phone|' . $record['whatsapp_number'];
        }
        foreach ($keys as $key) {
            if (isset($identities[$key])) {
                $root = cifClientRoot($id, $parents);
                $other = cifClientRoot($identities[$key], $parents);
                $parents[max($root, $other)] = min($root, $other);
            }
            $identities[$key] = $id;
        }
    }

    $profiles = [];
    foreach ($rows as $id => $record) {
        $key = $rows[cifClientRoot($id, $parents)]['key'];
        if (!isset($profiles[$key])) {
            $profiles[$key] = $record + ['sources' => [], 'phones' => [], 'search_terms' => [], 'cif_ids' => [], 'deletable' => $record['manual'] && !$record['linked']];
        } else {
            $profiles[$key]['deletable'] = false;
        }
        $profile = &$profiles[$key];
        $profile['sources'][$record['source']] = true;
        if ($record['cif_id'] > 0) {
            $profile['cif_ids'][] = $record['cif_id'];
        }
        if ($record['whatsapp_number'] !== '') {
            $profile['phones'][$record['whatsapp_number']] = true;
        }
        foreach (['name', 'mobile', 'address', 'dob', 'birth_time', 'birth_place', 'whatsapp_number'] as $field) {
            if (($profile[$field] ?? '') === '') {
                $profile[$field] = $record[$field];
            }
        }
        foreach (['name', 'mobile', 'address', 'whatsapp_number'] as $field) {
            if ($record[$field] !== '') {
                $profile['search_terms'][cifClientTextKey($record[$field])] = true;
            }
        }
        unset($profile);
    }

    return $profiles;
}

function loadCustomerDirectory(PDO $pdo): array
{
    return customerDirectoryProfiles(customerDirectoryRows($pdo, customerDirectorySources($pdo, customerDirectoryTables($pdo))));
}

function customerDirectorySearch(array $profiles, string $search, bool $includeBirth): array
{
    $search = cifClientTextKey($search);
    if ($search === '') {
        return $profiles;
    }
    $phone = cifClientWhatsAppNumber($search);
    $birthMatches = $includeBirth ? cifClientsMatchingSearch($profiles, $search) : [];
    return array_filter($profiles, static function (array $profile, string $key) use ($search, $phone, $birthMatches): bool {
        if (isset($birthMatches[$key]) || ($phone !== '' && isset($profile['phones'][$phone]))) {
            return true;
        }
        foreach (array_keys($profile['search_terms']) as $term) {
            if (str_contains((string) $term, $search)) {
                return true;
            }
        }
        return false;
    }, ARRAY_FILTER_USE_BOTH);
}

function ensureCustomerDirectoryManualTable(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS customer_directory_manual_clients (
        client_id INT UNSIGNED NOT NULL PRIMARY KEY
    ) ENGINE=InnoDB');
}

function customerDirectorySaveClient(PDO $pdo, int $id, array $client): void
{
    $phone = cifClientWhatsAppNumber($client['mobile']);
    if ($id === 0) {
        if ($phone === '') {
            throw new DomainException('Enter a valid mobile number for the new customer.');
        }
        ensureCustomerDirectoryManualTable($pdo);
        $lockName = 'customer_directory:' . $phone;
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 5)');
        $lock->execute([$lockName]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new DomainException('This mobile number is being saved. Try again.');
        }
    }

    try {
        $pdo->beginTransaction();
        if ($id === 0) {
            foreach (loadCustomerDirectory($pdo) as $existing) {
                if (isset($existing['phones'][$phone])) {
                    throw new DomainException('This mobile number already exists. Search for it in the customer directory.');
                }
            }
        } else {
            $stmt = $pdo->prepare('SELECT mobile FROM cif_clients WHERE id = ? FOR UPDATE');
            $stmt->execute([$id]);
            $current = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$current) {
                throw new DomainException('The CIF customer could not be found.');
            }
            if ($client['mobile'] !== '' && $phone === '' && $client['mobile'] !== (string) $current['mobile']) {
                throw new DomainException('Enter a valid mobile number.');
            }
        }

        $values = [$client['name'], $phone ?: $client['mobile'], $client['address'], $client['dob'],
            $client['birth_time'], $client['birth_place']];
        if ($id > 0) {
            $values[] = $id;
            $pdo->prepare('UPDATE cif_clients SET name=?, mobile=?, address=?, dob=?, birth_time=?, birth_place=? WHERE id=?')->execute($values);
        } else {
            $pdo->prepare('INSERT INTO cif_clients (name, mobile, address, dob, birth_time, birth_place) VALUES (?, ?, ?, ?, ?, ?)')->execute($values);
            $pdo->prepare('INSERT INTO customer_directory_manual_clients (client_id) VALUES (?)')->execute([$pdo->lastInsertId()]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    } finally {
        if (isset($lockName)) {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
        }
    }
}

function customerDirectoryDeleteManual(PDO $pdo, int $id): bool
{
    $pdo->beginTransaction();
    try {
        $profile = loadCustomerDirectory($pdo)['cif_clients:' . $id] ?? [];
        if (empty($profile['deletable'])) {
            $pdo->rollBack();
            return false;
        }
        $tables = customerDirectoryTables($pdo);
        $sql = 'DELETE FROM cif_clients WHERE id = ? AND
            EXISTS (SELECT 1 FROM customer_directory_manual_clients m WHERE m.client_id = cif_clients.id)';
        foreach (['cif_enquiries', 'remedies'] as $table) {
            if (isset($tables[$table])) {
                $sql .= " AND NOT EXISTS (SELECT 1 FROM $table linked WHERE linked.client_id = cif_clients.id)";
            }
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$id]);
        $deleted = $stmt->rowCount() === 1;
        if ($deleted) {
            $pdo->prepare('DELETE FROM customer_directory_manual_clients WHERE client_id = ?')->execute([$id]);
        }
        $pdo->commit();
        return $deleted;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}
