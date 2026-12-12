<?php

declare(strict_types=1);

function admin_desk_context(): ?array
{
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $pages = [
        '/admin/index.php' => ['overview', 'Overview', [['Administration', null]]],
        '/admin/orders.php' => ['orders', 'Orders', [['Administration', url('admin/index.php')], ['Orders', null]]],
        '/admin/order.php' => ['orders', 'Order', [['Administration', url('admin/index.php')], ['Orders', url('admin/orders.php')], ['Order', null]]],
        '/admin/users.php' => ['accounts', 'Accounts', [['Administration', url('admin/index.php')], ['Accounts', null]]],
        '/admin/customers.php' => ['customers', 'Customers', [['Administration', url('admin/index.php')], ['Customers', null]]],
        '/admin/clinics.php' => ['clinics', 'Clinics', [['Administration', url('admin/index.php')], ['Clinics', null]]],
        '/admin/products.php' => ['products', 'Products', [['Administration', url('admin/index.php')], ['Products', null]]],
        '/admin/product_form.php' => ['products', 'Product', [['Administration', url('admin/index.php')], ['Products', url('admin/products.php')], ['Product', null]]],
        '/admin/categories.php' => ['categories', 'Categories', [['Administration', url('admin/index.php')], ['Categories', null]]],
        '/admin/stock.php' => ['stock', 'Inventory', [['Administration', url('admin/index.php')], ['Inventory', null]]],
        '/admin/suppliers.php' => ['suppliers', 'Suppliers', [['Administration', url('admin/index.php')], ['Suppliers', null]]],
        '/admin/expiry.php' => ['expiry', 'Expiry', [['Administration', url('admin/index.php')], ['Expiry', null]]],
        '/admin/reviews.php' => ['reviews', 'Reviews', [['Administration', url('admin/index.php')], ['Reviews', null]]],
        '/admin/messages.php' => ['messages', 'Messages', [['Administration', url('admin/index.php')], ['Messages', null]]],
        '/admin/message.php' => ['messages', 'Message', [['Administration', url('admin/index.php')], ['Messages', url('admin/messages.php')], ['Message', null]]],
        '/admin/reports.php' => ['reports', 'Reports', [['Administration', url('admin/index.php')], ['Reports', null]]],
        '/admin/commissions.php' => ['commissions', 'Platform commission', [['Administration', url('admin/index.php')], ['Platform commission', null]]],
        '/admin/activity.php' => ['activity', 'Activity', [['Administration', url('admin/index.php')], ['Activity', null]]],
        '/admin/notifications.php' => ['notifications', 'Notifications', [['Administration', url('admin/index.php')], ['Notifications', null]]],
        '/pharmacist/index.php' => ['prescriptions', 'Prescriptions', [['Administration', url('admin/index.php')], ['Prescriptions', null]]],
        '/pharmacist/review.php' => ['prescriptions', 'Prescription review', [['Administration', url('admin/index.php')], ['Prescriptions', url('pharmacist/index.php')], ['Review', null]]],
    ];
    foreach ($pages as $suffix => $meta) {
        if (str_ends_with($script, $suffix)) {
            return ['section' => $meta[0], 'title' => $meta[1], 'crumbs' => $meta[2]];
        }
    }

    return null;
}

function admin_nav(string $active): void
{
    if (!empty($GLOBALS['useAdminDesk']) || !empty($GLOBALS['usePharmacistDesk'])) {
        return;
    }

    $items = [
        'overview' => ['Administration', 'admin/index.php'],
        'orders' => ['Orders', 'admin/orders.php'],
        'reports' => ['Reports', 'admin/reports.php'],
        'commissions' => ['Commission', 'admin/commissions.php'],
        'notifications' => ['Notifications', 'admin/notifications.php'],
        'accounts' => ['Accounts', 'admin/users.php'],
        'customers' => ['Customers', 'admin/customers.php'],
        'activity' => ['Activity', 'admin/activity.php'],
        'clinics' => ['Clinics', 'admin/clinics.php'],
        'prescriptions' => ['Prescriptions', 'pharmacist/index.php'],
        'stock' => ['Stock', 'admin/stock.php'],
        'suppliers' => ['Suppliers', 'admin/suppliers.php'],
        'expiry' => ['Expiry', 'admin/expiry.php'],
        'reviews' => ['Reviews', 'admin/reviews.php'],
        'messages' => ['Messages', 'admin/messages.php'],
        'products' => ['Products', 'admin/products.php'],
        'categories' => ['Categories', 'admin/categories.php'],
    ];

    echo '<ul class="nav nav-pills gap-2 mb-3">';
    foreach ($items as $key => $item) {
        $class = $active === $key ? ' active' : '';
        echo '<li class="nav-item"><a class="nav-link' . $class . '" href="' . e(url($item[1])) . '">' . e($item[0]) . '</a></li>';
    }
    echo '</ul>';
}

function admin_desk_open(string $section, string $title, array $crumbs): void
{
    $user = current_user();
    $name = trim((string) ($user['full_name'] ?? ''));
    $email = strtolower(trim((string) ($user['email'] ?? '')));
    if ($name === '' || ($email === 'admin@panda.com' && strcasecmp($name, 'Replacement administrator') === 0)) {
        $name = 'Administrator';
    }
    $items = [
        'overview' => ['Overview', 'admin/index.php'],
        'orders' => ['Orders', 'admin/orders.php'],
        'accounts' => ['Accounts', 'admin/users.php'],
        'customers' => ['Customers', 'admin/customers.php'],
        'activity' => ['Activity', 'admin/activity.php'],
        'clinics' => ['Clinics', 'admin/clinics.php'],
        'products' => ['Products', 'admin/products.php'],
        'categories' => ['Categories', 'admin/categories.php'],
        'stock' => ['Inventory', 'admin/stock.php'],
        'suppliers' => ['Suppliers', 'admin/suppliers.php'],
        'expiry' => ['Expiry', 'admin/expiry.php'],
        'reviews' => ['Reviews', 'admin/reviews.php'],
        'messages' => ['Messages', 'admin/messages.php'],
        'prescriptions' => ['Prescriptions', 'pharmacist/index.php'],
        'reports' => ['Reports', 'admin/reports.php'],
        'commissions' => ['Commission', 'admin/commissions.php'],
        'notifications' => ['Notifications', 'admin/notifications.php'],
    ];

    echo '<div class="ad-backdrop" data-ad-backdrop></div>';
    echo '<aside class="ad-side" id="admin-sidebar">';
    echo '<a class="ad-brand" href="' . e(url('admin/index.php')) . '">';
    echo '<img src="' . e(asset('img/logo.svg')) . '" width="36" height="36" alt="">';
    echo '<span><span class="ad-brand-name">Panda Pharmacy</span><span class="ad-brand-role">Administration</span></span>';
    echo '</a><nav class="ad-nav" aria-label="Administration">';
    foreach ($items as $key => $item) {
        $current = $section === $key;
        echo '<a class="ad-link' . ($current ? ' is-active' : '') . '" href="' . e(url($item[1])) . '"' . ($current ? ' aria-current="page"' : '') . '>';
        echo '<span class="ad-mark" aria-hidden="true"></span><span class="ad-label">' . e($item[0]) . '</span></a>';
    }
    echo '</nav><div class="ad-profile">';
    echo '<p class="ad-profile-name">' . e($name) . '</p>';
    if (strcasecmp($name, 'Administrator') !== 0) {
        echo '<p class="ad-profile-role">Administrator</p>';
    }
    echo '<a class="ad-quiet" href="' . e(url('index.php')) . '">Visit Website</a>';
    echo '<a class="ad-quiet" href="' . e(url('account.php')) . '">My account</a>';
    echo '<form method="post" action="' . e(url('logout.php')) . '">';
    echo csrf_field();
    echo '<button class="ad-quiet" type="submit">Log out</button></form></div></aside>';

    echo '<header class="ad-top">';
    echo '<button class="ad-toggle" type="button" data-ad-toggle aria-controls="admin-sidebar" aria-expanded="false">Menu</button>';
    echo '<div class="ad-heading"><nav class="ad-crumb" aria-label="Breadcrumb"><ol>';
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
    echo '</ol></nav><h1>' . e($title) . '</h1></div>';
    $unread = unread_admin_notification_count((int) ($user['user_id'] ?? 0));
    echo '<a class="ad-site-link" href="' . e(url('index.php')) . '">Visit Website</a>';
    echo '<a class="ad-note-link" href="' . e(url('admin/notifications.php')) . '">Notifications <span class="ad-note-count">' . e((string) $unread) . '</span></a>';
    echo '<div class="ad-account dropdown">';
    echo '<button class="ad-account-button dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">' . e($name) . '</button>';
    echo '<ul class="dropdown-menu dropdown-menu-end">';
    echo '<li><a class="dropdown-item" href="' . e(url('index.php')) . '">Visit Website</a></li>';
    echo '<li><a class="dropdown-item" href="' . e(url('account.php')) . '">My account</a></li>';
    echo '<li><hr class="dropdown-divider"></li>';
    echo '<li><form method="post" action="' . e(url('logout.php')) . '">';
    echo csrf_field();
    echo '<button class="dropdown-item" type="submit">Log out</button></form></li>';
    echo '</ul></div></header>';
}
