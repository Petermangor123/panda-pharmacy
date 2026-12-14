<?php

declare(strict_types=1);

require_once __DIR__ . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$dbError = null;
$categories = [];
try {
    $categories = active_categories();
} catch (PDOException $exception) {
    error_log('Catalogue query failed. SQLSTATE ' . $exception->getCode() . '. Table prefix is ' . (panda_table_prefix() === '' ? 'empty' : 'set') . '.');
    error_log($exception->getMessage());
    $dbError = 'The product catalogue is temporarily unavailable.';
}

$pageTitle = 'Panda Pharmacy | Categories';
$activeNav = 'categories';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="category-page">
    <section class="rx-hero">
        <div class="container rx-hero-grid">
            <div class="rx-hero-copy">
                <p class="rx-kicker">Juba, South Sudan</p>
                <h1>Shop by category.</h1>
                <p>Browse the medicines Panda Pharmacy has published. Each count is the number of active products in that category.</p>
                <div class="rx-hero-actions">
                    <a class="btn btn-light" href="<?= e(url('products.php')) ?>">Open the shop</a>
                    <a class="btn btn-outline-light" href="<?= e(url('index.php')) ?>">Back to home</a>
                </div>
            </div>
            <figure class="rx-hero-visual">
                <img src="<?= e(asset('img/home/pharmacy-mark.svg')) ?>" alt="Panda Pharmacy">
            </figure>
        </div>
    </section>

    <section class="home-section">
        <div class="container">
            <?php if ($dbError !== null): ?>
                <div class="alert alert-warning" role="alert"><?= e($dbError) ?></div>
            <?php elseif ($categories === []): ?>
                <div class="info-panel">
                    <h2 class="h5">No categories yet</h2>
                    <p class="mb-0">The pharmacy has not published any categories. <a href="<?= e(url('products.php')) ?>">Open the shop</a>.</p>
                </div>
            <?php else: ?>
                <div class="cat-board">
                    <?php foreach ($categories as $category): ?>
                        <?php
                        $productCount = (int) $category['product_count'];
                        $description = trim((string) ($category['description'] ?? ''));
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
                        <a class="cat-tile<?= $productCount === 0 ? ' is-empty' : ' is-stocked' ?>" href="<?= e(url('products.php?category=' . (int) $category['category_id'])) ?>">
                            <span class="home-category-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="<?= e($icon) ?>"/></svg></span>
                            <h2><?= e((string) $category['name']) ?></h2>
                            <?php if ($description !== ''): ?>
                                <p class="cat-tile-copy"><?= e($description) ?></p>
                            <?php endif; ?>
                            <p class="cat-tile-count"><?= e($productCount === 1 ? '1 active product' : $productCount . ' active products') ?></p>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
