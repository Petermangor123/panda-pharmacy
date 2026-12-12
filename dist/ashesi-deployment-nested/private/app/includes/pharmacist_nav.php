<?php

declare(strict_types=1);

function pharmacist_status_presentation(array $order): array
{
    $status = (string) ($order['order_status'] ?? '');
    $paid = (string) ($order['payment_status'] ?? '') === 'paid';
    if ($status === 'confirmed' && !$paid) {
        return ['label' => 'Confirmed — Awaiting Payment', 'tone' => 'wait'];
    }
    if ($status === 'awaiting_payment' && $paid) {
        return ['label' => order_status_label($status, $order), 'tone' => 'ok'];
    }

    $tones = [
        'pending_prescription' => 'wait',
        'awaiting_payment' => 'wait',
        'confirmed' => 'ok',
        'processing' => 'work',
        'ready' => 'ok',
        'out_for_delivery' => 'work',
        'completed' => 'muted',
        'cancelled' => 'muted',
        'rejected' => 'danger',
    ];

    return [
        'label' => order_status_label($status, $order),
        'tone' => $tones[$status] ?? 'muted',
    ];
}

function pharmacist_payment_tone(string $status): string
{
    return match ($status) {
        'paid' => 'ok',
        'unpaid', 'pending' => 'wait',
        'failed', 'cancelled' => 'danger',
        default => 'muted',
    };
}

function pharmacist_operations_context(): ?array
{
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $home = url('pharmacist/dashboard.php');
    $pages = [
        '/admin/products.php' => ['products', 'Medicines', [['Pharmacy', $home], ['Medicines', null]]],
        '/admin/product_form.php' => ['products', 'Medicine', [['Pharmacy', $home], ['Medicines', url('admin/products.php')], ['Medicine', null]]],
        '/admin/categories.php' => ['categories', 'Categories', [['Pharmacy', $home], ['Categories', null]]],
        '/admin/orders.php' => ['order-register', 'Orders', [['Pharmacy', $home], ['Orders', null]]],
        '/admin/order.php' => ['order-register', 'Order', [['Pharmacy', $home], ['Orders', url('admin/orders.php')], ['Order', null]]],
        '/admin/reports.php' => ['reports', 'Reports', [['Pharmacy', $home], ['Reports', null]]],
        '/admin/customers.php' => ['customers', 'Customers', [['Pharmacy', $home], ['Customers', null]]],
    ];
    foreach ($pages as $suffix => $meta) {
        if (str_ends_with($script, $suffix)) {
            return ['section' => $meta[0], 'title' => $meta[1], 'crumbs' => $meta[2]];
        }
    }

    return null;
}

function pharmacist_desk_open(string $section, string $title, array $crumbs): void
{
    $user = current_user();
    $name = trim((string) ($user['full_name'] ?? ''));
    $email = strtolower(trim((string) ($user['email'] ?? '')));
    if ($name === '' || ($email === 'pharmacist@panda.com' && strcasecmp($name, 'Replacement pharmacist') === 0)) {
        $name = 'Pharmacist';
    }
    $items = [
        'dashboard' => ['Overview', 'pharmacist/dashboard.php'],
        'orders' => ['Orders', 'pharmacist/orders.php'],
        'prescriptions' => ['Prescriptions', 'pharmacist/index.php'],
        'products' => ['Medicines', 'admin/products.php'],
        'expiry' => ['Expiry', 'pharmacist/expiry.php'],
        'adjustments' => ['Stock adjustments', 'pharmacist/adjustments.php'],
    ];
    $search = $GLOBALS['deskSearch'] ?? null;

    echo '<div class="desk-backdrop" data-desk-backdrop></div>';
    echo '<aside class="desk-side" id="desk-sidebar">';
    echo '<a class="desk-brand" href="' . e(url('pharmacist/dashboard.php')) . '">';
    echo '<img src="' . e(asset('img/logo.svg')) . '" width="36" height="36" alt="">';
    echo '<span><span class="desk-brand-name">Panda Pharmacy</span><span class="desk-brand-role">Pharmacy desk</span></span>';
    echo '</a>';
    echo '<nav class="desk-nav" aria-label="Pharmacy">';
    foreach ($items as $key => $item) {
        $current = $section === $key;
        echo '<a class="desk-link' . ($current ? ' is-active' : '') . '" href="' . e(url($item[1])) . '"' . ($current ? ' aria-current="page"' : '') . '>';
        echo '<span class="desk-link-mark" aria-hidden="true"></span><span class="desk-link-label">' . e($item[0]) . '</span></a>';
    }
    echo '</nav>';
    echo '<div class="desk-profile">';
    echo '<p class="desk-profile-name">' . e($name) . '</p>';
    if (strcasecmp($name, 'Pharmacist') !== 0) {
        echo '<p class="desk-profile-role">Pharmacist</p>';
    }
    echo '<a class="desk-profile-link" href="' . e(url('index.php')) . '">Visit Website</a>';
    echo '<a class="desk-profile-link" href="' . e(url('account.php')) . '">My account</a>';
    echo '<form method="post" action="' . e(url('logout.php')) . '">';
    echo csrf_field();
    echo '<button class="desk-logout" type="submit">Log out</button>';
    echo '</form></div></aside>';

    echo '<header class="desk-top">';
    echo '<button class="desk-toggle" type="button" data-desk-toggle aria-controls="desk-sidebar" aria-expanded="false">Menu</button>';
    echo '<div class="desk-heading">';
    echo '<nav class="desk-crumb" aria-label="Breadcrumb"><ol>';
    foreach ($crumbs as $crumb) {
        $label = (string) ($crumb[0] ?? '');
        $href = $crumb[1] ?? null;
        echo '<li>';
        if (is_string($href) && $href !== '') {
            echo '<a href="' . e($href) . '">' . e($label) . '</a>';
        } else {
            echo '<span aria-current="page">' . e($label) . '</span>';
        }
        echo '</li>';
    }
    echo '</ol></nav>';
    echo '<h1>' . e($title) . '</h1>';
    echo '</div>';
    echo '<div class="desk-tools">';
    if (is_array($search)) {
        echo '<form class="desk-search" method="get" action="' . e((string) $search['action']) . '" role="search">';
        echo '<label class="visually-hidden" for="desk-search">' . e((string) ($search['label'] ?? 'Search')) . '</label>';
        echo '<input id="desk-search" type="search" name="q" value="' . e((string) ($search['value'] ?? '')) . '" placeholder="' . e((string) ($search['placeholder'] ?? 'Search')) . '" maxlength="100">';
        if (isset($search['hidden']) && is_array($search['hidden'])) {
            foreach ($search['hidden'] as $hiddenName => $hiddenValue) {
                if (!is_string($hiddenName) || preg_match('/^[a-z_]+$/', $hiddenName) !== 1) {
                    continue;
                }
                echo '<input type="hidden" name="' . e($hiddenName) . '" value="' . e((string) $hiddenValue) . '">';
            }
        }
        echo '<button type="submit">Search</button></form>';
    }
    echo '<a class="desk-site-link" href="' . e(url('index.php')) . '">Visit Website</a>';
    echo '<div class="desk-account dropdown">';
    echo '<button class="desk-account-button dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">' . e($name) . '</button>';
    echo '<ul class="dropdown-menu dropdown-menu-end">';
    echo '<li><a class="dropdown-item" href="' . e(url('index.php')) . '">Visit Website</a></li>';
    echo '<li><a class="dropdown-item" href="' . e(url('account.php')) . '">My account</a></li>';
    echo '<li><hr class="dropdown-divider"></li>';
    echo '<li><form method="post" action="' . e(url('logout.php')) . '">';
    echo csrf_field();
    echo '<button class="dropdown-item" type="submit">Log out</button></form></li>';
    echo '</ul></div></div></header>';
}
