<?php

declare(strict_types=1);

require_once __DIR__ . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$contact = pharmacy_contact();
$phoneHref = preg_replace('/\s+/', '', $contact['phone']) ?? '';
$deliveryArea = trim((string) setting('delivery_area', ''));
$deliveryCurrency = strtoupper(trim((string) setting('delivery_fee_currency', '')));
$offersDelivery = $deliveryArea !== '' && $deliveryCurrency === 'GHS';

$pageTitle = 'Panda Pharmacy | About Us';
$activeNav = 'about';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="about-page">
    <section class="rx-hero">
        <div class="container rx-hero-grid">
            <div class="rx-hero-copy">
                <p class="rx-kicker">Juba, South Sudan</p>
                <h1>A pharmacy for customers and clinics.</h1>
                <p>Panda Pharmacy publishes medicines for customers and approved clinics in Juba. Prices are in Ghanaian cedis, and orders are collected from the pharmacy.</p>
                <div class="rx-hero-actions">
                    <a class="btn btn-light" href="<?= e(url('products.php')) ?>">Shop medicines</a>
                    <a class="btn btn-outline-light" href="<?= e(url('contact.php')) ?>">Contact Us</a>
                </div>
            </div>
            <figure class="rx-hero-visual">
                <img src="<?= e(asset('img/home/pharmacy-mark.svg')) ?>" alt="Panda Pharmacy">
            </figure>
        </div>
    </section>

    <section class="home-section">
        <div class="container about-split">
            <article class="about-story">
                <h2>Our commitment</h2>
                <p>The shop lists the medicines the pharmacy has published. Each current price is shown in Ghanaian cedis. A medicine that needs a prescription is marked, and a pharmacist reviews that prescription before the medicine is supplied.</p>
                <p class="mb-0">You can collect an order from the pharmacy<?php if ($offersDelivery): ?>, or request delivery in <?= e($deliveryArea) ?><?php endif; ?>. Product information on this website does not replace advice from a pharmacist or clinician.</p>
            </article>
            <aside class="about-details">
                <h2>Pharmacy details</h2>
                <dl class="about-facts">
                    <div>
                        <dt>Address</dt>
                        <dd><?= e($contact['address']) ?></dd>
                    </div>
                    <div>
                        <dt>Phone</dt>
                        <dd><a href="tel:<?= e($phoneHref) ?>"><?= e($contact['phone']) ?></a></dd>
                    </div>
                    <div>
                        <dt>Hours</dt>
                        <dd><?= e($contact['hours']) ?></dd>
                    </div>
                </dl>
                <a class="btn btn-success" href="<?= e(url('contact.php')) ?>">Contact Us</a>
            </aside>
        </div>
    </section>

    <section class="home-section about-points-section">
        <div class="container">
            <header class="home-heading">
                <h2>How the pharmacy works</h2>
            </header>
            <div class="about-points">
                <article>
                    <span class="rx-service-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M6 7h12M6 12h12M6 17h7"/><path d="M4 4h16v16H4z"/></svg></span>
                    <h2>Customers</h2>
                    <p>Browse the shop, add medicines to the basket, and check out as a guest or with an account.</p>
                </article>
                <article>
                    <span class="rx-service-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M8 4h8a2 2 0 0 1 2 2v14l-6-3-6 3V6a2 2 0 0 1 2-2z"/><path d="M9 9h6M9 13h4"/></svg></span>
                    <h2>Prescriptions</h2>
                    <p>Upload a prescription when a medicine requires one. The pharmacy reviews it before supply.</p>
                </article>
                <article>
                    <span class="rx-service-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 20V9l8-5 8 5v11"/><path d="M9 20v-6h6v6"/></svg></span>
                    <h2>Clinics</h2>
                    <p>An approved clinic can place bulk orders after an administrator has approved the account.</p>
                </article>
            </div>
        </div>
    </section>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
