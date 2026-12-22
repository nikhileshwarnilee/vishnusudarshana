<?php

// Some dedicated endpoints use a generic access level as their operation name.
// Keep their existing override keys, but give each its own switch in the editor.
function vs_admin_is_special_permission(string $route, string $name): bool
{
    static $standalone = [
        'token-management/floating-token-bookings.php', 'token-management/completed-tokens.php',
        'token-management/call-booking.php', 'token-management/complete-booking.php',
        'token-management/revert-booking.php', 'token-management/send-token-start-reminder.php',
        'token-management/delete-old-tokens.php', 'token-management/delete-old-bookings.php',
        'reception/ajax_get_notes.php', 'reception/ajax_add_note.php',
        'services/ajax_get_notes.php', 'services/ajax_add_note.php',
        'services/auto_rollback_appointments.php', 'services/collect-service-payment.php',
        'services/ajax_update_payment_status.php', 'services/saved-msgs.php',
        'products/update_mandatory.php', 'products/update_sequence.php', 'products/upload-editor-image.php',
        'events/export-pdf.php', 'events/export-registrations.php', 'events/update-package-order.php',
        'events/payment-collections.php', 'events/checkin-history.php',
        'payments/collect-payment.php', 'payments/add_customer.php', 'payments/update_customer_mobile.php',
        'payments/products.php', 'popup_titles_handler.php', 'popup-floating.php',
        'schedule/send-schedule.php', 'website/upload-blog-image.php', 'website/upload-editor-image.php',
        'website/delete-blog-image.php', 'website/marquee-editor-frame.php',
    ];
    if ($route === 'payments/invoice-list.php') {
        return !in_array($name, ['invoices', 'dues'], true);
    }
    if ($route === 'schedule/send-schedule.php' && $name === 'view') {
        return false;
    }
    return in_array($route, $standalone, true)
        || !in_array($name, ['view', 'edit', 'delete', 'add', 'create', 'update'], true);
}

function vs_admin_permission_editor_sections(int $userId, array $current): array
{
    $modules = [];
    foreach (vs_admin_permission_catalog() as $route => $entry) {
        $module = $entry['module'];
        foreach ($entry['actions'] as $name => $operation) {
            $page = $entry['page'];
            if ($module === 'Reception' && in_array($page, ['Visitors Log', 'Closed Visitors Log'], true)) {
                $page = 'Visitors Log';
            } elseif ($route === 'payments/invoice-list.php' && in_array($name, ['dues', 'dues_note'], true)) {
                $page = 'Customer Dues';
            } elseif ($route === 'payments/send_due_reminder.php' && in_array($name, ['invoice_reminder', 'message'], true)) {
                $page = 'Invoices List';
            } elseif ($module === 'Reception' && $page === 'Clients') {
                $page = 'Client Birth Details';
            } elseif ($page === 'main') {
                $page = $module;
            }

            $kind = $operation[1];
            if ($name === 'view' || $kind === 'view') {
                $kind = 'view';
            } elseif ($name === 'delete' || $kind === 'delete') {
                $kind = 'delete';
            } else {
                $kind = 'edit';
            }

            $key = $route . '#' . $name;
            $allowed = $current[$key] ?? vs_admin_inherits_operation($userId, $route, $name);
            $state = $allowed ? 'allow' : 'deny';
            if (vs_admin_is_special_permission($route, $name)) {
                $modules[$module][$page][$key] = [
                    'key' => $key,
                    'label' => $operation[0],
                    'state' => $state,
                    'operations' => [$key],
                ];
                continue;
            }
            $group = $modules[$module][$page][$kind] ?? [
                'key' => 'section#' . $module . '#' . $page . '#' . $kind,
                'state' => $state,
                'operations' => [],
            ];
            if ($group['state'] !== $state) {
                $group['state'] = 'mixed';
            }
            $group['operations'][] = $key;
            $modules[$module][$page][$kind] = $group;
        }
    }

    return $modules;
}

function vs_admin_permission_editor_decisions(array $groups, array $submitted, array $current): array
{
    if (array_diff_key($groups, $submitted) || array_diff_key($submitted, $groups)) {
        throw new DomainException('The permissions form was incomplete. Reload the page and try again.');
    }

    $decisions = [];
    foreach ($groups as $key => $group) {
        $choice = $submitted[$key];
        if ($choice !== $group['state'] && !in_array($choice, ['allow', 'deny'], true)) {
            throw new DomainException('The permissions form contains an invalid choice.');
        }

        foreach ($group['operations'] as $operationKey) {
            if ($choice === $group['state']) {
                $decisions[$operationKey] = isset($current[$operationKey])
                    ? ($current[$operationKey] ? 'allow' : 'deny')
                    : 'inherit';
            } else {
                $decisions[$operationKey] = $choice;
            }
        }
    }

    return $decisions;
}
