<?php

function vs_admin_permission_editor_sections(int $userId, array $current): array
{
    $modules = [];
    foreach (vs_admin_permission_catalog() as $route => $entry) {
        $module = $entry['module'];
        foreach ($entry['actions'] as $name => $operation) {
            $page = $entry['page'];
            if ($module === 'Reception' && in_array($page, ['Visitors Log', 'Closed Visitors Log'], true)) {
                $page = 'Visitors Log';
            } elseif ($route === 'payments/invoice-list.php' && $name === 'dues') {
                $page = 'Customer Dues';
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
