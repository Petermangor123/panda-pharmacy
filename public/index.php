<?php

declare(strict_types=1);

require_once __DIR__ . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

if (isset($_GET['q']) || isset($_GET['category'])) {
    $query = [];
    if (isset($_GET['q'])) {
        $query['q'] = (string) $_GET['q'];
    }
    if (isset($_GET['category'])) {
        $query['category'] = (string) $_GET['category'];
    }
    redirect(url('products.php') . '?' . http_build_query($query));
}

$searchValue = '';
$pageTitle = 'Panda Pharmacy | Home';
$activeNav = 'home';

$categories = [];
$featured = [];
$dbError = null;
$pharmacyContact = pharmacy_contact();
$footerPhone = $pharmacyContact['phone'];
$footerAddress = $pharmacyContact['address'];
$footerHours = $pharmacyContact['hours'];

try {
    $categories = active_categories();
    $featured = home_shelf_products(4);
} catch (PDOException $exception) {
    error_log('Catalogue query failed. SQLSTATE ' . $exception->getCode() . '. Table prefix is ' . (panda_table_prefix() === '' ? 'empty' : 'set') . '.');
    error_log($exception->getMessage());
    $dbError = 'The product catalogue is temporarily unavailable. Please try again shortly.';
    if ((bool) config('app.debug', false)) {
        $dbError .= ' ' . $exception->getMessage();
    }
}

$babyCategoryUrl = url('products.php');
foreach ($categories as $category) {
    $categoryName = strtolower((string) $category['name']);
    if (str_contains($categoryName, 'baby') || str_contains($categoryName, 'mother')) {
        $babyCategoryUrl = url('products.php?category=' . (int) $category['category_id']);
        break;
    }
}

require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>

<div class="home">
    <section class="rx-hero home-hero" data-home-hero aria-roledescription="carousel" aria-label="Pharmacy highlights">
        <div class="home-hero-stage" data-hero-stage>
            <article class="home-hero-slide is-active" data-hero-slide>
                <div class="container rx-hero-grid">
                    <div class="rx-hero-copy">
                        <p class="rx-kicker">Juba, South Sudan</p>
                        <h1>Your health, our priority.</h1>
                        <p>Discover medicines and healthcare essentials at Panda Pharmacy. Quality care starts with making the right choices.</p>
                        <div class="rx-hero-actions">
                            <a class="btn btn-light" href="<?= e(url('products.php')) ?>">Shop medicines</a>
                            <a class="btn btn-outline-light" href="<?= e(url('categories.php')) ?>">Explore categories</a>
                        </div>
                    </div>
                    <figure class="rx-hero-visual rx-hero-photo">
                        <img src="<?= e(asset('img/home/hero-pharmacist.jpg')) ?>" alt="Pharmacist holding a medicine bottle" fetchpriority="high">
                    </figure>
                </div>
            </article>
            <article class="home-hero-slide" data-hero-slide aria-hidden="true" inert>
                <div class="container rx-hero-grid">
                    <div class="rx-hero-copy">
                        <p class="rx-kicker">Juba, South Sudan</p>
                        <h1>Care for every little one.</h1>
                        <p>Explore mother and baby essentials, gentle skincare and everyday products for your family's wellbeing.</p>
                        <div class="rx-hero-actions">
                            <a class="btn btn-light" href="<?= e($babyCategoryUrl) ?>">Shop baby care</a>
                            <a class="btn btn-outline-light" href="<?= e(url('products.php')) ?>">Explore products</a>
                        </div>
                    </div>
                    <figure class="rx-hero-visual rx-hero-photo">
                        <img src="<?= e(asset('img/home/hero-family.jpg')) ?>" alt="A mother holding her baby" loading="lazy">
                    </figure>
                </div>
            </article>
            <article class="home-hero-slide" data-hero-slide aria-hidden="true" inert>
                <div class="container rx-hero-grid">
                    <div class="rx-hero-copy">
                        <p class="rx-kicker">Juba, South Sudan</p>
                        <h1>Your prescription, handled with care.</h1>
                        <p>Submit your prescription for pharmacist review. Get guidance before collecting prescription medicines.</p>
                        <div class="rx-hero-actions">
                            <a class="btn btn-light" href="<?= e(url('products.php?prescription=required')) ?>">Prescription medicines</a>
                            <a class="btn btn-outline-light" href="<?= e(url('about.php')) ?>">Learn more</a>
                        </div>
                    </div>
                    <figure class="rx-hero-visual rx-hero-photo">
                        <img src="<?= e(asset('img/home/hero-prescription.jpg')) ?>" alt="Pharmacist reviewing a prescription" loading="lazy">
                    </figure>
                </div>
            </article>
            <button class="home-hero-arrow home-hero-prev" type="button" data-hero-prev aria-label="Previous slide">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg>
            </button>
            <button class="home-hero-arrow home-hero-next" type="button" data-hero-next aria-label="Next slide">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 5l7 7-7 7"/></svg>
            </button>
        </div>
        <div class="home-hero-dots" role="group" aria-label="Choose a slide">
            <button class="is-active" type="button" data-hero-dot="0" aria-label="Your health, our priority" aria-current="true"></button>
            <button type="button" data-hero-dot="1" aria-label="Care for every little one" aria-current="false"></button>
            <button type="button" data-hero-dot="2" aria-label="Your prescription, handled with care" aria-current="false"></button>
        </div>
    </section>

    <section class="home-section home-section-shop" id="shop">
        <div class="container">
            <header class="home-heading">
                <h2>Featured products</h2>
                <a href="<?= e(url('products.php')) ?>">Open the shop</a>
            </header>
            <?php if ($dbError !== null): ?>
            <?php elseif ($featured === []): ?>
                <p class="panda-empty">No medicines are available to feature yet.</p>
            <?php else: ?>
                <div class="home-feature-list">
                    <?php foreach ($featured as $product): ?>
                        <?php render_product_card($product, 'feature'); ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <section class="home-section" id="categories">
        <div class="container">
            <header class="home-heading">
                <h2>Categories</h2>
                <a href="<?= e(url('categories.php')) ?>">View all categories</a>
            </header>
            <?php if ($dbError !== null): ?>
                <div class="alert alert-warning" role="alert"><?= e($dbError) ?></div>
            <?php elseif ($categories === []): ?>
                <p class="panda-empty">No categories are available yet.</p>
            <?php else: ?>
                <div class="home-category-grid">
                    <?php foreach ($categories as $category): ?>
                        <?php $productCount = (int) $category['product_count']; ?>
                        <?php
                        $categoryName = strtolower((string) $category['name']);
                        $icon = 'M12 5v14M5 12h14';
                        if (str_contains($categoryName, 'baby') || str_contains($categoryName, 'mother')) {
                            $icon = 'M12 20s-7-4.4-7-9a4 4 0 0 1 7-2 4 4 0 0 1 7 2c0 4.6-7 9-7 9z';
                        } elseif (str_contains($categoryName, 'vitamin')) {
                            $icon = 'M12 3v18M8 7c2 2 6 2 8 0M8 17c2-2 6-2 8 0';
                        } elseif (str_contains($categoryName, 'anti')) {
                            $icon = 'M12 3l8 3v6c0 5-3.4 8-8 9-4.6-1-8-4-8-9V6l8-3z';
                        } elseif (str_contains($categoryName, 'chronic')) {
                            $icon = 'M12 7v5l3 2M12 21a9 9 0 1 0-9-9';
                        }
                        ?>
                        <a class="category-card home-category<?= $productCount === 0 ? ' is-empty' : '' ?>" href="<?= e(url('products.php?category=' . (int) $category['category_id'])) ?>">
                            <span class="home-category-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="<?= e($icon) ?>"/></svg></span>
                            <span>
                                <h3><?= e((string) $category['name']) ?></h3>
                                <p class="mb-0"><?= e($productCount === 1 ? '1 active product' : $productCount . ' active products') ?></p>
                            </span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>
</div>
<script src="<?= e(asset('js/home-hero.js')) ?>?v=<?= e((string) filemtime(__DIR__ . '/assets/js/home-hero.js')) ?>"></script>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
