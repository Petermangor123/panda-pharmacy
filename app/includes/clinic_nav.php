<?php

declare(strict_types=1);

function clinic_desk_open(string $section, string $title, array $crumbs): void
{
    $user = current_user();
    $facility = trim((string) ($user['facility_name'] ?? ''));
    if ($facility === '') {
        $facility = 'Clinic';
    }
    $items = [
        'overview' => ['Overview', 'clinic/index.php'],
        'catalogue' => ['Medicine Catalogue', 'clinic/catalogue.php'],
        'bulk' => ['Bulk Orders', 'clinic/orders.php'],
        'history' => ['Order History', 'clinic/orders.php?scope=history'],
        'prescriptions' => ['Prescriptions', 'clinic/prescriptions.php'],
        'payments' => ['Payments', 'clinic/payments.php'],
        'profile' => ['Clinic Profile', 'clinic/profile.php'],
        'messages' => ['Messages', 'clinic/messages.php'],
    ];

    echo '<div class="desk-backdrop" data-desk-backdrop></div>';
    echo '<aside class="desk-side" id="desk-sidebar">';
    echo '<a class="desk-brand" href="' . e(url('clinic/index.php')) . '">';
    echo '<img src="' . e(asset('img/logo.svg')) . '" width="36" height="36" alt="">';
    echo '<span><span class="desk-brand-name">Panda Pharmacy</span><span class="desk-brand-role">Clinic workspace</span></span>';
    echo '</a>';
    echo '<nav class="desk-nav" aria-label="Clinic">';
    foreach ($items as $key => $item) {
        $current = $section === $key;
        echo '<a class="desk-link' . ($current ? ' is-active' : '') . '" href="' . e(url($item[1])) . '"' . ($current ? ' aria-current="page"' : '') . '>';
        echo '<span class="desk-link-mark" aria-hidden="true"></span><span class="desk-link-label">' . e($item[0]) . '</span></a>';
        if ($key === 'payments') {
            echo '<span class="desk-link is-soon"><span class="desk-link-mark" aria-hidden="true"></span><span class="desk-link-label">Invoices, coming soon</span></span>';
        }
    }
    echo '</nav>';
    echo '<div class="desk-profile">';
    echo '<p class="desk-profile-name">' . e($facility) . '</p>';
    echo '<p class="desk-profile-role">Approved clinic</p>';
    echo '<a class="desk-profile-link" href="' . e(url('index.php')) . '">Visit Website</a>';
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
    echo '<a class="desk-site-link" href="' . e(url('products.php')) . '">Public catalogue</a>';
    echo '</header>';
}
