<?php

declare(strict_types=1);

function expiry_warning_days(): int
{
    $raw = setting('expiry_warning_days', '30');
    if (!is_string($raw) || preg_match('/^\d{1,3}$/', $raw) !== 1) {
        return 30;
    }
    $days = (int) $raw;

    return ($days >= 1 && $days <= 365) ? $days : 30;
}

function save_expiry_warning_days(int $days): bool
{
    if ($days < 1 || $days > 365) {
        return false;
    }
    $statement = db()->prepare(
        'INSERT INTO ' . panda_table('settings') . ' (setting_key, setting_value) VALUES (:setting_key, :setting_value)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
    );
    $statement->execute([
        'setting_key' => 'expiry_warning_days',
        'setting_value' => (string) $days,
    ]);

    return true;
}

function expiry_band(?string $expiryDate, ?DateTimeImmutable $today = null): string
{
    $expiryDate = $expiryDate === null ? '' : substr(trim($expiryDate), 0, 10);
    if ($expiryDate === '') {
        return 'unknown';
    }

    $expiry = DateTimeImmutable::createFromFormat('!Y-m-d', $expiryDate);
    if ($expiry === false || $expiry->format('Y-m-d') !== $expiryDate) {
        return 'unknown';
    }

    $today = ($today ?? new DateTimeImmutable('today'))->setTime(0, 0);
    if ($expiry < $today) {
        return 'expired';
    }

    $days = (int) $today->diff($expiry)->format('%a');
    $warning = expiry_warning_days();
    if ($days <= $warning) {
        return 'within_30';
    }
    if ($days <= max(60, $warning)) {
        return 'within_60';
    }
    if ($days <= max(90, $warning)) {
        return 'within_90';
    }

    return 'later';
}

function expiry_band_label(string $band): string
{
    return match ($band) {
        'expired' => 'Expired stock',
        'within_30' => 'Expiring within ' . expiry_warning_days() . ' days',
        'within_60' => 'Expiring within 31–60 days',
        'within_90' => 'Expiring within 61–90 days',
        'unknown' => 'Expiry date missing',
        'later' => 'More than 90 days',
        default => 'Expiry',
    };
}

function expiry_card_label(string $band): string
{
    return match ($band) {
        'expired' => 'Expired',
        'within_30' => 'Within ' . expiry_warning_days() . ' Days',
        'within_60' => '31–60 Days',
        'within_90' => '61–90 Days',
        'unknown' => 'Missing Expiry Dates',
        'later' => 'More Than 90 Days',
        default => 'Expiry',
    };
}

function expiry_status_label(string $band): string
{
    return match ($band) {
        'expired' => 'Expired',
        'within_30' => 'Expires within ' . expiry_warning_days() . ' days',
        'within_60' => 'Expires within 31–60 days',
        'within_90' => 'Expires within 61–90 days',
        'unknown' => 'Missing expiry date',
        'later' => 'More than 90 days',
        default => 'Expiry',
    };
}

function expiry_date_label(?string $expiryDate): string
{
    $expiryDate = $expiryDate === null ? '' : substr(trim($expiryDate), 0, 10);
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $expiryDate);
    if ($expiryDate === '' || $parsed === false || $parsed->format('Y-m-d') !== $expiryDate) {
        return 'Not recorded';
    }

    return $parsed->format('j M Y');
}

function expiry_batch_rows(): array
{
    $rows = db()->query(
        'SELECT b.batch_id, b.product_id, b.batch_code, b.expiry_date, b.quantity, p.name AS product_name
         FROM ' . panda_table('product_batches') . ' b
         INNER JOIN ' . panda_table('products') . ' p ON p.product_id = b.product_id
         WHERE p.catalogue_state = \'current\'
         ORDER BY p.name ASC, b.batch_code ASC'
    )->fetchAll();

    $today = new DateTimeImmutable('today');
    foreach ($rows as $index => $row) {
        $rows[$index]['band'] = expiry_band($row['expiry_date'] === null ? null : (string) $row['expiry_date'], $today);
        $rows[$index]['quantity'] = (int) $row['quantity'];
        $rows[$index]['batch_id'] = (int) $row['batch_id'];
        $rows[$index]['product_id'] = (int) $row['product_id'];
    }

    return $rows;
}

function expiry_filter_rows(array $rows, string $band, string $search, bool $includeEmpty): array
{
    $allowed = ['attention', 'all', 'expired', 'within_30', 'within_60', 'within_90', 'unknown', 'later'];
    if (!in_array($band, $allowed, true)) {
        $band = 'attention';
    }
    $search = mb_strtolower(trim($search));

    return array_values(array_filter(
        $rows,
        static function (array $row) use ($band, $search, $includeEmpty): bool {
            if (!$includeEmpty && (int) $row['quantity'] < 1) {
                return false;
            }
            $rowBand = (string) $row['band'];
            $matches = match ($band) {
                'all' => true,
                'attention' => in_array($rowBand, ['expired', 'within_30', 'within_60', 'within_90', 'unknown'], true),
                default => $rowBand === $band,
            };
            if (!$matches) {
                return false;
            }
            if ($search === '') {
                return true;
            }
            $haystack = mb_strtolower((string) $row['product_name'] . ' ' . (string) $row['batch_code']);

            return str_contains($haystack, $search);
        }
    ));
}

function expiry_sort_rows(array $rows, string $sort): array
{
    $sort = in_array($sort, ['expiry', 'name', 'quantity', 'batch'], true) ? $sort : 'expiry';
    usort(
        $rows,
        static function (array $left, array $right) use ($sort): int {
            $leftDate = (string) ($left['expiry_date'] ?? '');
            $rightDate = (string) ($right['expiry_date'] ?? '');
            $leftMissing = $leftDate === '';
            $rightMissing = $rightDate === '';

            return match ($sort) {
                'name' => [mb_strtolower((string) $left['product_name']), (string) $left['batch_code']]
                    <=> [mb_strtolower((string) $right['product_name']), (string) $right['batch_code']],
                'quantity' => [(int) $right['quantity'], mb_strtolower((string) $left['product_name'])]
                    <=> [(int) $left['quantity'], mb_strtolower((string) $right['product_name'])],
                'batch' => [(string) $left['batch_code'], mb_strtolower((string) $left['product_name'])]
                    <=> [(string) $right['batch_code'], mb_strtolower((string) $right['product_name'])],
                default => [$leftMissing ? 1 : 0, $leftDate, mb_strtolower((string) $left['product_name']), (string) $left['batch_code']]
                    <=> [$rightMissing ? 1 : 0, $rightDate, mb_strtolower((string) $right['product_name']), (string) $right['batch_code']],
            };
        }
    );

    return $rows;
}

function expiry_summary(array $rows): array
{
    $summary = [
        'expired' => ['batches' => 0, 'quantity' => 0],
        'within_30' => ['batches' => 0, 'quantity' => 0],
        'within_60' => ['batches' => 0, 'quantity' => 0],
        'within_90' => ['batches' => 0, 'quantity' => 0],
        'unknown' => ['batches' => 0, 'quantity' => 0],
        'later' => ['batches' => 0, 'quantity' => 0],
        'empty' => ['batches' => 0, 'quantity' => 0],
        'affected_quantity' => 0,
    ];
    foreach ($rows as $row) {
        if ((int) $row['quantity'] < 1) {
            $summary['empty']['batches']++;
            continue;
        }
        $band = (string) $row['band'];
        if (!isset($summary[$band])) {
            continue;
        }
        $summary[$band]['batches']++;
        $summary[$band]['quantity'] += (int) $row['quantity'];
        if (in_array($band, ['expired', 'within_30', 'within_60', 'within_90'], true)) {
            $summary['affected_quantity'] += (int) $row['quantity'];
        }
    }

    return $summary;
}

function record_staff_alert(PDO $pdo, string $eventKey, string $title, string $body): bool
{
    $eventKey = clean_text($eventKey, 120);
    $title = clean_text($title, 160);
    $body = clean_text($body, 500);
    if ($eventKey === '' || $title === '' || $body === '') {
        return false;
    }

    $statement = $pdo->prepare(
        'INSERT INTO ' . panda_table('staff_alerts') . ' (event_key, title, body)
         SELECT :event_key, :title, :body
         FROM DUAL
         WHERE NOT EXISTS (
            SELECT 1 FROM ' . panda_table('staff_alerts') . ' WHERE event_key = :existing_key
         )'
    );
    $statement->bindValue(':event_key', $eventKey);
    $statement->bindValue(':title', $title);
    $statement->bindValue(':body', $body);
    $statement->bindValue(':existing_key', $eventKey);
    $statement->execute();

    return $statement->rowCount() === 1;
}

function sync_staff_expiry_alerts(?array $rows = null): int
{
    $created = 0;
    $pdo = db();
    foreach ($rows ?? expiry_batch_rows() as $row) {
        if ((int) $row['quantity'] < 1) {
            continue;
        }
        $band = (string) $row['band'];
        if (!in_array($band, ['expired', 'within_30', 'within_60', 'within_90', 'unknown'], true)) {
            continue;
        }
        $expiry = $band === 'unknown' ? 'missing' : substr((string) $row['expiry_date'], 0, 10);
        $eventKey = 'expiry:' . (int) $row['batch_id'] . ':' . $band . ':' . $expiry;
        $name = (string) $row['product_name'];
        $code = trim((string) $row['batch_code']);
        $batchLabel = ($code === '' || strcasecmp($code, 'UNRECORDED') === 0) ? 'Not recorded' : $code;
        $quantity = (int) $row['quantity'];
        $dateLabel = expiry_date_label($band === 'unknown' ? null : $expiry);
        [$title, $body] = match ($band) {
            'expired' => [
                'Medicine batch has expired',
                $name . ', batch ' . $batchLabel . ', expired on ' . $dateLabel . '. ' . $quantity . ' packs are affected.',
            ],
            'unknown' => [
                'Batch expiry date is missing',
                $name . ', batch ' . $batchLabel . ', has no expiry date. ' . $quantity . ' packs are affected.',
            ],
            default => [
                'Medicine batch is approaching expiry',
                $name . ', batch ' . $batchLabel . ', expires on ' . $dateLabel . '. ' . $quantity . ' packs are affected.',
            ],
        };
        if (record_staff_alert($pdo, $eventKey, $title, $body)) {
            $created++;
        }
    }

    return $created;
}

function expiry_operational_alerts(array $rows): array
{
    $pending = [];
    foreach ($rows as $row) {
        if ((int) $row['quantity'] < 1) {
            continue;
        }
        if (!in_array((string) $row['band'], ['expired', 'within_30', 'within_60', 'within_90', 'unknown'], true)) {
            continue;
        }
        $pending[] = $row;
    }

    $alerts = [];
    foreach (expiry_sort_rows($pending, 'expiry') as $row) {
        $band = (string) $row['band'];
        $code = trim((string) $row['batch_code']);
        $alerts[] = [
            'product_id' => (int) $row['product_id'],
            'product_name' => (string) $row['product_name'],
            'batch_label' => ($code === '' || strcasecmp($code, 'UNRECORDED') === 0) ? 'Not recorded' : $code,
            'expiry_label' => expiry_date_label($row['expiry_date'] === null ? null : (string) $row['expiry_date']),
            'quantity' => (int) $row['quantity'],
            'band' => $band,
            'title' => match ($band) {
                'expired' => 'Medicine batch has expired',
                'unknown' => 'Batch expiry date is missing',
                default => 'Medicine batch is approaching expiry',
            },
        ];
    }

    return $alerts;
}

function staff_alert_rows(int $limit = 20): array
{
    $limit = max(1, min(100, $limit));
    $statement = db()->query(
        'SELECT alert_id, event_key, title, body, created_at
         FROM ' . panda_table('staff_alerts') . '
         WHERE event_key LIKE \'expiry:%\'
         ORDER BY created_at DESC, alert_id DESC
         LIMIT ' . $limit
    );

    return $statement->fetchAll();
}

function staff_alert_count_for_key(string $eventKey): int
{
    $statement = db()->prepare('SELECT COUNT(*) FROM ' . panda_table('staff_alerts') . ' WHERE event_key = :event_key');
    $statement->bindValue(':event_key', $eventKey);
    $statement->execute();

    return (int) $statement->fetchColumn();
}

function render_expiry_monitor(string $pageUrl, bool $desk = false): void
{
    $band = (string) ($_GET['band'] ?? 'attention');
    $sort = (string) ($_GET['sort'] ?? 'expiry');
    $search = clean_text($_GET['q'] ?? '', 100);
    $includeEmpty = ($_GET['include_empty'] ?? '') === '1';
    $allowedBands = ['attention', 'all', 'expired', 'within_30', 'within_60', 'within_90', 'unknown', 'later'];
    if (!in_array($band, $allowedBands, true)) {
        $band = 'attention';
    }
    if (!in_array($sort, ['expiry', 'name', 'quantity', 'batch'], true)) {
        $sort = 'expiry';
    }

    $batchRows = expiry_batch_rows();
    sync_staff_expiry_alerts($batchRows);
    $summary = expiry_summary($batchRows);
    $rows = expiry_sort_rows(expiry_filter_rows($batchRows, $band, $search, $includeEmpty), $sort);
    $alerts = staff_alert_rows(12);
    $bands = [
        'attention' => 'Needs attention',
        'expired' => 'Expired',
        'within_30' => 'Within ' . expiry_warning_days() . ' days',
        'within_60' => '31 to 60 days',
        'within_90' => '61 to 90 days',
        'unknown' => 'Date not recorded',
        'later' => 'More than 90 days',
        'all' => 'Every batch',
    ];
    ?>
    <p>Dates use the pharmacy timezone (<?= e((string) config('app.timezone', 'Africa/Juba')) ?>). The first warning covers <?= e((string) expiry_warning_days()) ?> days. A batch that expires today is still inside that window. A batch that expired yesterday is expired and is not sold. A missing expiry date is a separate category: the expiry status cannot be determined, so those packs are not marked safe and they are not marked expired.</p>
    <?php if ((int) $summary['unknown']['batches'] > 0 && (int) $summary['unknown']['quantity'] > 0): ?>
        <div class="alert alert-warning expiry-missing" role="status">
            <p class="mb-1"><strong><?= e((string) $summary['unknown']['batches']) ?> batches, <?= e((string) $summary['unknown']['quantity']) ?> packs, have no recorded expiry date.</strong></p>
            <p class="mb-2">The expiry status of these packs cannot be determined. They are not marked expired, and they are not marked safe.</p>
            <?php if ($desk): ?>
                <p class="mb-0">An administrator can inspect the batch list on the stock page. An expiry date is recorded when packs are received for that batch.</p>
            <?php else: ?>
                <p class="mb-0"><a href="<?= e(url('admin/stock.php')) ?>">Inspect these batches on the stock page</a>. An expiry date is recorded when packs are received for that batch.</p>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <div class="<?= $desk ? 'desk-grid' : 'row g-3 mb-4' ?>">
        <?php foreach (['expired', 'within_30', 'within_60', 'within_90', 'unknown', 'later'] as $key): ?>
            <?php $unknownCard = $key === 'unknown' && (int) $summary[$key]['quantity'] > 0; ?>
            <?php if ($desk): ?>
                <a class="desk-stat<?= $unknownCard ? ' expiry-unknown-card' : '' ?>" href="<?= e($pageUrl . '?band=' . $key) ?>">
                    <span><?= e(expiry_band_label($key)) ?></span>
                    <strong><?= e((string) $summary[$key]['batches']) ?></strong>
                    <span><?= e((string) $summary[$key]['quantity']) ?> packs</span>
                </a>
            <?php else: ?>
                <div class="col-md-4 col-xl">
                    <a class="auth-card d-block p-3 h-100 text-decoration-none<?= $unknownCard ? ' expiry-unknown-card' : '' ?>" href="<?= e($pageUrl . '?band=' . $key) ?>">
                        <span><?= e(expiry_band_label($key)) ?></span>
                        <strong class="d-block"><?= e((string) $summary[$key]['batches']) ?></strong>
                        <span><?= e((string) $summary[$key]['quantity']) ?> packs</span>
                    </a>
                </div>
            <?php endif; ?>
        <?php endforeach; ?>
    </div>
    <p><strong><?= e((string) $summary['affected_quantity']) ?></strong> packs are expired or expire within 90 days. Packs with no recorded expiry date are not included in that total. <strong><?= e((string) $summary['empty']['batches']) ?></strong> batches have no packs left. Empty batches stay out of the table unless “Include empty batches” is selected.</p>
    <form method="get" action="<?= e($pageUrl) ?>" class="expiry-filters mb-3">
        <fieldset>
            <legend>Filter batches</legend>
            <div class="expiry-filter-grid">
                <div>
                    <label for="expiry-band">Show</label>
                    <select id="expiry-band" name="band">
                        <?php foreach ($bands as $value => $label): ?>
                            <option value="<?= e($value) ?>"<?= $band === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="expiry-sort">Sort</label>
                    <select id="expiry-sort" name="sort">
                        <option value="expiry"<?= $sort === 'expiry' ? ' selected' : '' ?>>Expiry date</option>
                        <option value="name"<?= $sort === 'name' ? ' selected' : '' ?>>Product name</option>
                        <option value="quantity"<?= $sort === 'quantity' ? ' selected' : '' ?>>Quantity</option>
                        <option value="batch"<?= $sort === 'batch' ? ' selected' : '' ?>>Batch code</option>
                    </select>
                </div>
                <div>
                    <label for="expiry-search">Product or batch</label>
                    <input id="expiry-search" name="q" value="<?= e($search) ?>" maxlength="100" placeholder="Name or batch code">
                </div>
                <div class="expiry-filter-check">
                    <input id="expiry-empty" name="include_empty" type="checkbox" value="1"<?= $includeEmpty ? ' checked' : '' ?>>
                    <label for="expiry-empty">Include empty batches</label>
                </div>
                <div class="expiry-filter-submit">
                    <button class="btn btn-success" type="submit">Apply</button>
                </div>
            </div>
        </fieldset>
    </form>
    <div class="table-responsive <?= $desk ? 'desk-panel' : 'auth-card' ?> mb-4">
        <table class="table expiry-table mb-0">
            <thead>
                <tr>
                    <th scope="col">Product</th>
                    <th scope="col">Batch</th>
                    <th scope="col">Expiry</th>
                    <th scope="col" class="expiry-qty">Packs</th>
                    <th scope="col">Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($rows === []): ?>
                    <tr><td colspan="5">No batches match this filter.</td></tr>
                <?php endif; ?>
                <?php foreach ($rows as $row): ?>
                    <?php $rowBand = (string) $row['band']; ?>
                    <tr>
                        <td class="expiry-product"><?= e((string) $row['product_name']) ?></td>
                        <td><span class="expiry-batch"><?= e((string) $row['batch_code']) ?></span></td>
                        <td><?= e(expiry_date_label($row['expiry_date'] === null ? null : (string) $row['expiry_date'])) ?></td>
                        <td class="expiry-qty"><?= e((string) $row['quantity']) ?></td>
                        <td><span class="expiry-badge expiry-badge-<?= e($rowBand) ?>"><?= e(expiry_band_label($rowBand)) ?></span></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <h2 class="h5">Staff alerts</h2>
    <p>An alert is stored once for a batch and its current expiry window. Opening this page again does not add another copy. A batch with no recorded expiry date does not create an alert.</p>
    <?php if ((int) $summary['unknown']['quantity'] > 0): ?>
        <p class="expiry-verify">Batches still requiring expiry-date verification: <a href="<?= e($pageUrl . '?band=unknown') ?>"><?= e((string) $summary['unknown']['batches']) ?> batches, <?= e((string) $summary['unknown']['quantity']) ?> packs</a>. These are not covered by the alerts below.</p>
    <?php endif; ?>
    <?php if ($alerts === []): ?>
        <p class="expiry-empty-alerts">No alert has been generated for a recorded expiry date. This does not mean every pack has a known expiry date.</p>
    <?php else: ?>
        <ul class="list-unstyled mb-0">
            <?php foreach ($alerts as $alert): ?>
                <li class="mb-3">
                    <strong><?= e((string) $alert['title']) ?></strong>
                    <span class="d-block"><?= e((string) $alert['body']) ?></span>
                    <span class="d-block small text-secondary"><?= e((string) $alert['created_at']) ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php
}
