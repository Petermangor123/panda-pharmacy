<?php

declare(strict_types=1);

function catalogue_search_value(mixed $value): string
{
    $search = trim((string) $value);
    if (mb_strlen($search) > 100) {
        $search = mb_substr($search, 0, 100);
    }

    return $search;
}

function catalogue_sort(mixed $value): string
{
    $sort = (string) $value;

    return in_array($sort, ['name', 'price_asc', 'price_desc', 'stock'], true) ? $sort : 'name';
}

function catalogue_prescription(mixed $value): string
{
    $filter = (string) $value;

    return in_array($filter, ['all', 'required', 'otc'], true) ? $filter : 'all';
}

function catalogue_availability(mixed $value): string
{
    $filter = (string) $value;

    return in_array($filter, ['all', 'in_stock'], true) ? $filter : 'all';
}
function catalogue_category_id(mixed $value): int
{
    if (is_int($value)) {
        return $value > 0 ? $value : 0;
    }
    $text = (string) $value;

    return ctype_digit($text) ? (int) $text : 0;
}

function active_categories(): array
{
    $statement = db()->query(
        'SELECT c.category_id, c.name, c.description,
                COALESCE(SUM(CASE WHEN p.is_active = 1 THEN 1 ELSE 0 END), 0) AS product_count
         FROM ' . panda_table('categories') . ' c
         LEFT JOIN ' . panda_table('products') . ' p ON p.category_id = c.category_id
         WHERE c.is_active = 1
         GROUP BY c.category_id, c.name, c.description
         ORDER BY c.name ASC'
    );

    return $statement->fetchAll();
}

function find_public_products(string $search, int $categoryId, int $limit = 48, int $offset = 0, string $sort = 'name', string $prescription = 'all', string $availability = 'all'): array
{
    $conditions = ['p.is_active = 1', "p.catalogue_state = 'current'", 'c.is_active = 1'];
    $params = [];

    if ($categoryId > 0) {
        $conditions[] = 'p.category_id = :category_id';
        $params['category_id'] = $categoryId;
    }
    if ($search !== '') {
        $conditions[] = 'p.name LIKE :search ESCAPE \'\\\\\'';
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
        $params['search'] = '%' . $escaped . '%';
    }
    if ($prescription === 'required') {
        $conditions[] = 'p.requires_prescription = 1';
    } elseif ($prescription === 'otc') {
        $conditions[] = 'p.requires_prescription = 0';
    }
    $sellable = sellable_stock_expression('p');
    if ($availability === 'in_stock') {
        $conditions[] = $sellable . ' > 0';
        $conditions[] = "UPPER(p.price_currency) = 'GHS'";
    }

    $order = match ($sort) {
        'price_asc' => 'p.price ASC, p.name ASC',
        'price_desc' => 'p.price DESC, p.name ASC',
        'stock' => $sellable . ' DESC, p.name ASC',
        default => 'p.name ASC',
    };

    $where = implode(' AND ', $conditions);
    $limit = max(1, min($limit, 100));
    $offset = max(0, $offset);

    $countStatement = db()->prepare(
        "SELECT COUNT(*) FROM " . panda_table('products') . " p
         INNER JOIN " . panda_table('categories') . " c ON c.category_id = p.category_id
         WHERE $where"
    );
    foreach ($params as $name => $value) {
        $type = is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR;
        $countStatement->bindValue(':' . $name, $value, $type);
    }
    $countStatement->execute();
    $total = (int) $countStatement->fetchColumn();

    $productStatement = db()->prepare(
        "SELECT p.product_id, p.name, p.description, p.price, p.price_currency, p.archived_ssp_price, $sellable AS stock_qty, p.reorder_level,
                p.requires_prescription, p.image_path, p.category_id, c.name AS category_name,
                " . catalogue_review_columns() . "
         FROM " . panda_table('products') . " p
         INNER JOIN " . panda_table('categories') . " c ON c.category_id = p.category_id
         " . catalogue_review_join() . "
         WHERE $where
         ORDER BY $order
         LIMIT $limit OFFSET $offset"
    );
    foreach ($params as $name => $value) {
        $type = is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR;
        $productStatement->bindValue(':' . $name, $value, $type);
    }
    $productStatement->execute();

    return [
        'items' => $productStatement->fetchAll(),
        'total' => $total,
    ];
}

function find_public_product(int $productId): ?array
{
    $statement = db()->prepare(
        'SELECT p.product_id, p.name, p.description, p.price, p.price_currency, p.archived_ssp_price, ' . sellable_stock_expression('p') . ' AS stock_qty, p.reorder_level,
                p.requires_prescription, p.image_path, p.category_id, c.name AS category_name
         FROM ' . panda_table('products') . ' p
         INNER JOIN ' . panda_table('categories') . ' c ON c.category_id = p.category_id
         WHERE p.product_id = :product_id AND p.is_active = 1 AND p.catalogue_state = \'current\' AND c.is_active = 1'
    );
    $statement->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $statement->execute();
    $product = $statement->fetch();

    return $product === false ? null : $product;
}

function home_shelf_products(int $limit = 8): array
{
    $limit = max(1, min(12, $limit));
    $sellable = sellable_stock_expression('p');
    $statement = db()->query(
        'SELECT p.product_id, p.name, p.description, p.price, p.price_currency, p.archived_ssp_price, ' . $sellable . ' AS stock_qty, p.reorder_level,
                p.requires_prescription, p.image_path, p.category_id, c.name AS category_name,
                COALESCE(sold.units_sold, 0) AS units_sold, ' . catalogue_review_columns() . '
         FROM ' . panda_table('products') . ' p
         INNER JOIN ' . panda_table('categories') . ' c ON c.category_id = p.category_id
         ' . catalogue_review_join() . '
         LEFT JOIN (
             SELECT oi.product_id, SUM(oi.quantity) AS units_sold
             FROM ' . panda_table('order_items') . ' oi
             INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = oi.order_id
             WHERE o.payment_status = \'paid\'
               AND EXISTS (
                   SELECT 1 FROM ' . panda_table('payments') . ' py
                   WHERE py.order_id = o.order_id AND py.status = \'paid\'
               )
             GROUP BY oi.product_id
         ) sold ON sold.product_id = p.product_id
         WHERE p.is_active = 1 AND p.catalogue_state = \'current\' AND c.is_active = 1
         ORDER BY CASE WHEN ' . $sellable . ' > 0 THEN 0 ELSE 1 END, units_sold DESC, p.name ASC
         LIMIT ' . $limit
    );

    return $statement->fetchAll();
}

function recent_public_products(int $limit = 8): array
{
    $limit = max(1, min(12, $limit));
    $sellable = sellable_stock_expression('p');
    $statement = db()->query(
        'SELECT p.product_id, p.name, p.description, p.price, p.price_currency, p.archived_ssp_price, ' . $sellable . ' AS stock_qty, p.reorder_level,
                p.requires_prescription, p.image_path, p.category_id, c.name AS category_name,
                ' . catalogue_review_columns() . '
         FROM ' . panda_table('products') . ' p
         INNER JOIN ' . panda_table('categories') . ' c ON c.category_id = p.category_id
         ' . catalogue_review_join() . '
         WHERE p.is_active = 1 AND p.catalogue_state = \'current\' AND c.is_active = 1
         ORDER BY p.created_at DESC, p.name ASC
         LIMIT ' . $limit
    );

    return $statement->fetchAll();
}

function feature_product_summary(?string $text, int $maxWords = 25): string
{
    $text = trim(preg_replace('/\s+/u', ' ', (string) $text) ?? '');
    if ($text === '') {
        return '';
    }

    $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
    if ($words === false || count($words) <= $maxWords) {
        return $text;
    }

    return implode(' ', array_slice($words, 0, $maxWords)) . '…';
}

function render_product_image(?string $stored, string $label = 'Pharmacy product', bool $priority = false): void
{
    $fallback = asset('img/logo.svg');
    $imageUrl = product_image_url($stored, $label);
    $missing = str_contains($imageUrl, 'logo.svg');
    $label = trim($label) === '' ? 'Pharmacy product' : trim($label);
    $alt = $missing ? 'Image not available for ' . $label : $label;
    $class = 'product-photo' . ($missing ? ' product-mark' : '');
    echo '<img class="' . e($class) . '" src="' . e($imageUrl) . '" alt="' . e($alt) . '" loading="' . ($priority ? 'eager' : 'lazy') . '" decoding="async"';
    if ($priority) {
        echo ' fetchpriority="high"';
    }
    if (!$missing) {
        echo ' onerror="this.onerror=null;this.src=\'' . e($fallback) . '\';this.alt=\'Image not available\';this.classList.add(\'product-mark\');"';
    }
    echo '>';
}

function render_product_card(array $product, string $layout = 'grid'): void
{
    $stock = (int) $product['stock_qty'];
    $reorder = (int) $product['reorder_level'];
    $priced = product_priced_in_ghs($product);
    $unavailable = $stock < 1 || !$priced;
    $viewer = current_user();
    $canAdd = !$unavailable && ($viewer === null || can_order($viewer));
    $href = url('product.php?id=' . (int) $product['product_id']);
    $feature = $layout === 'feature';
    $summary = $feature ? feature_product_summary(isset($product['description']) ? (string) $product['description'] : null) : '';
    $photoPending = product_image_conflicts(
        isset($product['image_path']) ? (string) $product['image_path'] : null,
        (string) $product['name']
    );
    ?>
    <?php if (!$feature): ?><div class="col-6 col-md-4 col-xl-3"><?php endif; ?>
        <article class="product-card<?= $unavailable ? ' is-unavailable' : '' ?><?= $feature ? ' product-card-feature' : '' ?>">
            <a class="product-frame product-visual" href="<?= e($href) ?>">
                <?php render_product_image(isset($product['image_path']) ? (string) $product['image_path'] : null, (string) $product['name']); ?>
            </a>
            <div class="card-body">
                <p class="product-category mb-1"><?= e((string) $product['category_name']) ?></p>
                <h2 class="h6"><a class="product-title-link" href="<?= e($href) ?>"><?= e((string) $product['name']) ?></a></h2>
                <?php if ($summary !== ''): ?>
                    <p class="product-summary"><?= e($summary) ?></p>
                <?php endif; ?>
                <?php if ($photoPending): ?>
                    <p class="photo-pending mb-1">Photo does not match this medicine</p>
                <?php endif; ?>
                <p class="price mb-1"><?= e(format_product_price($product)) ?></p>
                <p class="stock-line mb-2">
                    <?php if ($unavailable): ?>
                        Unavailable
                    <?php elseif ($stock <= $reorder): ?>
                        Low stock
                    <?php else: ?>
                        In stock
                    <?php endif; ?>
                    <?php if ((int) $product['requires_prescription'] === 1): ?>
                        <span class="rx-mark">Prescription</span>
                    <?php endif; ?>
                </p>
                <?php if ($canAdd): ?>
                    <form method="post" action="<?= e(url('cart.php')) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="add">
                        <input type="hidden" name="product_id" value="<?= e((string) $product['product_id']) ?>">
                        <input type="hidden" name="quantity" value="1">
                        <input type="hidden" name="return_to" value="<?= e(request_return_path()) ?>">
                        <button class="btn btn-success" type="submit">Add to cart</button>
                    </form>
                <?php else: ?>
                    <a class="btn btn-outline-success" href="<?= e($href) ?>">View</a>
                <?php endif; ?>
            </div>
        </article>
    <?php if (!$feature): ?></div><?php endif; ?>
    <?php
}

function parse_quantity(string $raw, int $max = 1000000): ?int
{
    $raw = trim($raw);
    if (preg_match('/^\d{1,7}$/', $raw) !== 1) {
        return null;
    }

    $number = (int) $raw;

    return $number <= $max ? $number : null;
}

function parse_money_amount(string $raw, bool $allowZero = false): ?string
{
    $raw = trim(str_replace([',', ' '], '', $raw));
    if (preg_match('/^\d{1,10}(\.\d{1,2})?$/', $raw) !== 1) {
        return null;
    }

    [$whole, $fraction] = array_pad(explode('.', $raw, 2), 2, '00');
    $fraction = substr(str_pad($fraction, 2, '0'), 0, 2);
    if (!$allowZero && (int) $whole === 0 && $fraction === '00') {
        return null;
    }

    return $whole . '.' . $fraction;
}

function parse_ssp_price(string $raw): ?string
{
    return parse_money_amount($raw, false);
}
