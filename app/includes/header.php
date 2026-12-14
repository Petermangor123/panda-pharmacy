<?php

declare(strict_types=1);

$pageTitle = $pageTitle ?? 'Panda Pharmacy';
$activeNav = $activeNav ?? 'home';
$searchValue = $searchValue ?? '';
$flashMessages = consume_flash();
$currentUser = current_user();
$customerUnread = 0;
if ($currentUser !== null && in_array((string) ($currentUser['role'] ?? ''), ['customer', 'clinic'], true)) {
    $customerUnread = unread_customer_notification_count((int) $currentUser['user_id']);
}
$clinicDashboard = !empty($clinicDashboard) && (($currentUser['role'] ?? '') === 'clinic');
$useClinicDesk = !empty($useClinicDesk) && (($currentUser['role'] ?? '') === 'clinic');
$usePharmacistDesk = !empty($usePharmacistDesk) && (($currentUser['role'] ?? '') === 'pharmacist');
if (!$usePharmacistDesk && (($currentUser['role'] ?? '') === 'pharmacist')) {
    $operationsDesk = pharmacist_operations_context();
    if ($operationsDesk !== null) {
        $usePharmacistDesk = true;
        $deskSection = (string) ($deskSection ?? $operationsDesk['section']);
        $deskTitle = (string) ($deskTitle ?? $operationsDesk['title']);
        $deskCrumbs = is_array($deskCrumbs ?? null) ? $deskCrumbs : $operationsDesk['crumbs'];
    }
}
if ($usePharmacistDesk) {
    $GLOBALS['usePharmacistDesk'] = true;
}
$adminDeskContext = (($currentUser['role'] ?? '') === 'admin') ? admin_desk_context() : null;
$useAdminDesk = $adminDeskContext !== null;
if ($useAdminDesk) {
    $adminSection = (string) ($adminSection ?? $adminDeskContext['section']);
    $adminTitle = (string) ($adminTitle ?? $adminDeskContext['title']);
    $adminCrumbs = is_array($adminCrumbs ?? null) ? $adminCrumbs : $adminDeskContext['crumbs'];
    $GLOBALS['useAdminDesk'] = true;
}

$navItems = [
    'home' => ['label' => 'Home', 'href' => url('index.php')],
    'shop' => ['label' => 'Shop', 'href' => url('products.php')],
    'categories' => ['label' => 'Categories', 'href' => url('categories.php')],
    'about' => ['label' => 'About Us', 'href' => url('about.php')],
    'contact' => ['label' => 'Contact Us', 'href' => url('contact.php')],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#0f5c34">
    <title><?= e($pageTitle) ?></title>
    <link rel="icon" href="<?= e(asset('img/logo.svg')) ?>" type="image/svg+xml">
    <link rel="stylesheet" href="<?= e(asset('vendor/bootstrap/bootstrap.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('css/style.css')) ?>?v=<?= e((string) filemtime(panda_public_asset_path('assets/css/style.css'))) ?>">
    <link rel="stylesheet" href="<?= e(asset('css/foundation.css')) ?>?v=<?= e((string) filemtime(panda_public_asset_path('assets/css/foundation.css'))) ?>">
<?php if (!$usePharmacistDesk && !$useClinicDesk && !$useAdminDesk): ?>
    <link rel="stylesheet" href="<?= e(asset('css/public.css')) ?>?v=<?= e((string) filemtime(panda_public_asset_path('assets/css/public.css'))) ?>">
    <link rel="stylesheet" href="<?= e(asset('css/storefront.css')) ?>?v=<?= e((string) filemtime(panda_public_asset_path('assets/css/storefront.css'))) ?>">
<?php endif; ?>
<?php if ($usePharmacistDesk || $useClinicDesk): ?>
<link rel="stylesheet" href="<?= e(asset('css/pharmacist.css')) ?>?v=<?= e((string) filemtime(panda_public_asset_path('assets/css/pharmacist.css'))) ?>">
<?php endif; ?>
<?php if ($useAdminDesk): ?>
<link rel="stylesheet" href="<?= e(asset('css/admin.css')) ?>?v=<?= e((string) filemtime(panda_public_asset_path('assets/css/admin.css'))) ?>">
<?php endif; ?>
</head>
<body<?= ($usePharmacistDesk || $useClinicDesk) ? ' class="desk"' : ($useAdminDesk ? ' class="admin-desk"' : '') ?>>
<a class="skip-link" href="#content">Skip to content</a>
<?php if ($useClinicDesk): ?>
<?php
    clinic_desk_open(
        (string) ($deskSection ?? 'overview'),
        (string) ($deskTitle ?? 'Clinic'),
        is_array($deskCrumbs ?? null) ? $deskCrumbs : [['Clinic', null]]
    );
?>
<main class="desk-main" id="content">
<?php elseif ($usePharmacistDesk): ?>
<?php
    pharmacist_desk_open(
        (string) ($deskSection ?? 'dashboard'),
        (string) ($deskTitle ?? 'Pharmacy'),
        is_array($deskCrumbs ?? null) ? $deskCrumbs : [['Pharmacy', null]]
    );
?>
<main class="desk-main" id="content">
<?php elseif ($useAdminDesk): ?>
<?php admin_desk_open($adminSection, $adminTitle, $adminCrumbs); ?>
<main class="ad-main" id="content">
<?php else: ?>
<header class="site-header">
    <div class="container header-shell">
        <div class="header-top">
            <a class="header-brand" href="<?= e($clinicDashboard ? url('clinic/index.php') : url('index.php')) ?>">
                <img src="<?= e(asset('img/logo.svg')) ?>" width="40" height="40" alt="">
                <span>
                    <span class="brand-name d-block">Panda Pharmacy</span>
                    <span class="brand-place d-block">Juba, South Sudan</span>
                </span>
            </a>
            <button class="navbar-toggler header-toggle" type="button" data-bs-toggle="collapse" data-bs-target="#mainNav" aria-controls="mainNav" aria-expanded="false" aria-label="Open menu">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="header-actions">
                    <?php if ($clinicDashboard): ?>
                        <a class="btn btn-outline-success" href="<?= e(url('index.php')) ?>">Visit Website</a>
                    <?php endif; ?>
                    <?php if ($currentUser === null): ?>
                        <a class="btn btn-outline-success<?= $activeNav === 'cart' ? ' active' : '' ?>" href="<?= e(url('cart.php')) ?>" data-cart-open>Cart (<?= e((string) cart_count()) ?>)</a>
                        <?php if (guest_checkout_ready()): ?>
                            <a class="btn btn-outline-success d-none d-lg-inline-flex<?= $activeNav === 'track' ? ' active' : '' ?>" href="<?= e(url('track.php')) ?>">Track order</a>
                        <?php endif; ?>
                        <a class="btn btn-outline-success d-none d-lg-inline-flex<?= $activeNav === 'login' ? ' active' : '' ?>" href="<?= e(url('login.php')) ?>">Log in</a>
                        <a class="btn btn-success d-none d-lg-inline-flex<?= $activeNav === 'register' ? ' active' : '' ?>" href="<?= e(url('register.php')) ?>">Register</a>
                    <?php else: ?>
                        <?php if (can_order($currentUser)): ?>
                            <a class="btn btn-outline-success<?= $activeNav === 'cart' ? ' active' : '' ?>" href="<?= e(url('cart.php')) ?>" data-cart-open>Cart (<?= e((string) cart_count()) ?>)</a>
                        <?php endif; ?>
                        <div class="dropdown">
                            <button class="btn btn-success dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                Account<?= $customerUnread > 0 ? ' (' . e((string) $customerUnread) . ')' : '' ?>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end">
                                <li><a class="dropdown-item<?= $activeNav === 'account' ? ' active' : '' ?>" href="<?= e(url('account.php')) ?>">My account</a></li>
                                <?php if (in_array((string) ($currentUser['role'] ?? ''), ['customer', 'clinic'], true)): ?>
                                    <li><a class="dropdown-item<?= $activeNav === 'notices' ? ' active' : '' ?>" href="<?= e(url('notifications.php')) ?>">Notices<?= $customerUnread > 0 ? ' (' . e((string) $customerUnread) . ')' : '' ?></a></li>
                                <?php endif; ?>
                                <?php if ($currentUser['role'] === 'clinic'): ?>
                                    <li><a class="dropdown-item<?= $activeNav === 'clinic' ? ' active' : '' ?>" href="<?= e(url('clinic/index.php')) ?>">Facility</a></li>
                                <?php endif; ?>
                                <?php if (can_order($currentUser)): ?>
                                    <li><a class="dropdown-item<?= $activeNav === 'cart' ? ' active' : '' ?>" href="<?= e(url('cart.php')) ?>" data-cart-open>Cart (<?= e((string) cart_count()) ?>)</a></li>
                                    <li><a class="dropdown-item<?= $activeNav === 'orders' ? ' active' : '' ?>" href="<?= e(url('orders.php')) ?>">Your orders</a></li>
                                <?php endif; ?>
                                <?php if ($currentUser['role'] === 'pharmacist'): ?>
                                    <li><a class="dropdown-item<?= $activeNav === 'pharmacy' ? ' active' : '' ?>" href="<?= e(url('pharmacist/dashboard.php')) ?>">Pharmacy</a></li>
                                <?php endif; ?>
                                <?php if ($currentUser['role'] === 'pharmacist' || $currentUser['role'] === 'admin'): ?>
                                    <li><a class="dropdown-item<?= $activeNav === 'prescriptions' ? ' active' : '' ?>" href="<?= e(url('pharmacist/index.php')) ?>">Prescriptions</a></li>
                                <?php endif; ?>
                                <?php if ($currentUser['role'] === 'admin'): ?>
                                    <li><a class="dropdown-item<?= $activeNav === 'admin' ? ' active' : '' ?>" href="<?= e(url('admin/index.php')) ?>">Administration</a></li>
                                <?php endif; ?>
                                <li><hr class="dropdown-divider"></li>
                                <li>
                                    <form method="post" action="<?= e(url('logout.php')) ?>">
                                        <?= csrf_field() ?>
                                        <button class="dropdown-item" type="submit">Log out</button>
                                    </form>
                                </li>
                            </ul>
                        </div>
                    <?php endif; ?>
            </div>
        </div>
        <nav class="header-nav collapse" id="mainNav">
            <ul class="header-links">
                <?php foreach ($navItems as $key => $item): ?>
                    <li>
                        <a class="nav-link<?= $activeNav === $key ? ' active' : '' ?>" href="<?= e($item['href']) ?>"<?= $activeNav === $key ? ' aria-current="page"' : '' ?>><?= e($item['label']) ?></a>
                    </li>
                <?php endforeach; ?>
                <?php if ($currentUser === null): ?>
                    <?php if (guest_checkout_ready()): ?>
                        <li class="d-lg-none">
                            <a class="nav-link<?= $activeNav === 'track' ? ' active' : '' ?>" href="<?= e(url('track.php')) ?>">Track order</a>
                        </li>
                    <?php endif; ?>
                    <li class="d-lg-none">
                        <a class="nav-link<?= $activeNav === 'login' ? ' active' : '' ?>" href="<?= e(url('login.php')) ?>">Log in</a>
                    </li>
                    <li class="d-lg-none">
                        <a class="nav-link<?= $activeNav === 'register' ? ' active' : '' ?>" href="<?= e(url('register.php')) ?>">Register</a>
                    </li>
                <?php endif; ?>
            </ul>
        </nav>
        <form class="search-form header-search" method="get" action="<?= e(url('products.php')) ?>" role="search">
            <label class="visually-hidden" for="nav-search">Search medicines</label>
            <input class="form-control" id="nav-search" type="search" name="q" value="<?= e($searchValue) ?>" placeholder="Search medicines" maxlength="100">
            <button class="btn btn-success" type="submit">Search</button>
        </form>
    </div>
</header>
<main id="content">
<?php endif; ?>
<?php if ($flashMessages !== []): ?>
    <div class="container pt-3">
        <?php foreach ($flashMessages as $flashMessage): ?>
            <?php
            $type = (string) ($flashMessage['type'] ?? 'info');
            $allowed = ['success', 'danger', 'warning', 'info'];
            if (!in_array($type, $allowed, true)) {
                $type = 'info';
            }
            ?>
            <div class="alert alert-<?= e($type) ?>" role="alert"><?= e($flashMessage['message'] ?? '') ?></div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
