<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$user = require_approved_clinic();
$search = catalogue_search_value($_GET['q'] ?? '');
$products = find_public_products($search, 0, 48, 0, 'name', 'all', 'all');

$pageTitle = 'Panda Pharmacy | Medicine catalogue';
$activeNav = 'clinic';
$useClinicDesk = true;
$deskSection = 'catalogue';
$deskTitle = 'Medicine catalogue';
$deskCrumbs = [['Clinic', url('clinic/index.php')], ['Catalogue', null]];
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<section class="desk-panel">
    <h2>Catalogue prices</h2>
    <p>These are the same public catalogue prices used at checkout. This page does not apply a wholesale price.</p>
    <form class="desk-filters" method="get" action="<?= e(url('clinic/catalogue.php')) ?>" role="search">
        <div>
            <label class="form-label" for="catalogue-search">Search medicines</label>
            <input class="form-control" id="catalogue-search" type="search" name="q" value="<?= e($search) ?>" maxlength="100">
        </div>
        <button class="btn btn-success" type="submit">Search</button>
    </form>
    <?php if ($products['items'] === []): ?>
        <p class="mb-0">No medicines match this search.</p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table align-middle desk-table">
                <thead>
                    <tr>
                        <th scope="col">Medicine</th>
                        <th scope="col">Price</th>
                        <th scope="col">Stock</th>
                        <th scope="col">Quantity</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($products['items'] as $product): ?>
                        <tr>
                            <td>
                                <?= e((string) $product['name']) ?>
                                <?php if ((int) $product['requires_prescription'] === 1): ?>
                                    <div><span class="desk-badge desk-badge-wait">Prescription required</span></div>
                                <?php endif; ?>
                            </td>
                            <td><?= e(format_product_price($product)) ?></td>
                            <td><?= (int) $product['stock_qty'] > 0 ? e((string) $product['stock_qty']) . ' in stock' : 'Unavailable' ?></td>
                            <td>
                                <?php if ((int) $product['stock_qty'] > 0 && product_priced_in_ghs($product)): ?>
                                    <form class="d-flex gap-2" method="post" action="<?= e(url('cart.php')) ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="add">
                                        <input type="hidden" name="product_id" value="<?= e((string) $product['product_id']) ?>">
                                        <input type="hidden" name="return_to" value="<?= e(url('clinic/catalogue.php')) ?>">
                                        <label class="visually-hidden" for="qty-<?= e((string) $product['product_id']) ?>">Quantity for <?= e((string) $product['name']) ?></label>
                                        <input class="form-control" style="max-width: 6rem;" id="qty-<?= e((string) $product['product_id']) ?>" name="quantity" inputmode="numeric" value="1" required>
                                        <button class="btn btn-success btn-sm" type="submit">Add</button>
                                    </form>
                                <?php elseif ((int) $product['stock_qty'] > 0): ?>
                                    <span class="desk-note">GH₵ price not set</span>
                                <?php else: ?>
                                    <span class="desk-note">Not available</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
