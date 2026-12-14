<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

require_role('admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. Submit it again.');
        redirect(url('admin/expiry.php'));
    }
    $days = (int) ($_POST['expiry_warning_days'] ?? 0);
    if (!save_expiry_warning_days($days)) {
        flash('danger', 'Enter a warning period from 1 to 365 days.');
    } else {
        flash('success', 'The expiry warning period is now ' . $days . ' days.');
    }
    redirect(url('admin/expiry.php'));
}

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
$alerts = expiry_operational_alerts($batchRows);
$warningDays = expiry_warning_days();

$summaryCards = [
    ['expired', 'red'],
    ['within_30', 'hot'],
    ['within_60', 'amber'],
    ['within_90', 'gold'],
    ['unknown', 'grey'],
    ['later', 'green'],
];
$bandOptions = [
    'attention' => 'Needs attention',
    'expired' => expiry_status_label('expired'),
    'within_30' => expiry_status_label('within_30'),
    'within_60' => expiry_status_label('within_60'),
    'within_90' => expiry_status_label('within_90'),
    'unknown' => expiry_status_label('unknown'),
    'later' => expiry_status_label('later'),
    'all' => 'Every batch',
];

function admin_expiry_url(array $query): string
{
    $kept = [];
    foreach ($query as $key => $value) {
        if ($value !== '' && $value !== null) {
            $kept[$key] = $value;
        }
    }

    return url('admin/expiry.php' . ($kept === [] ? '' : '?' . http_build_query($kept)));
}

function admin_expiry_batch_number(string $batchCode): string
{
    $batchCode = trim($batchCode);
    if ($batchCode === '' || strcasecmp($batchCode, 'UNRECORDED') === 0) {
        return 'Not recorded';
    }

    return $batchCode;
}

function admin_expiry_status_class(string $rowBand): string
{
    return match ($rowBand) {
        'expired' => 'ad-exp-badge ad-exp-badge-red',
        'within_30' => 'ad-exp-badge ad-exp-badge-hot',
        'within_60' => 'ad-exp-badge ad-exp-badge-amber',
        'within_90' => 'ad-exp-badge ad-exp-badge-gold',
        'later' => 'ad-exp-badge ad-exp-badge-green',
        default => 'ad-exp-badge ad-exp-badge-missing',
    };
}

$pageTitle = 'Panda Pharmacy | Expiry Management';
$activeNav = 'admin';
$adminTitle = 'Expiry Management';
$adminCrumbs = [['Administration', url('admin/index.php')], ['Expiry Management', null]];
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="ad-expiry">
<div class="ad-expiry-head">
    <p class="ad-expiry-lead">Monitor medicine batches and identify stock approaching expiry.</p>
    <form class="ad-expiry-setting" method="post" action="<?= e(url('admin/expiry.php')) ?>">
        <?= csrf_field() ?>
        <label for="expiry-warning-days">Warning period</label>
        <input id="expiry-warning-days" name="expiry_warning_days" type="number" min="1" max="365" value="<?= e((string) $warningDays) ?>" required>
        <span>days</span>
        <button class="btn btn-success" type="submit">Save</button>
    </form>
</div>

<section class="ad-exp-block">
    <h2 class="visually-hidden">Expiry summary</h2>
    <div class="ad-exp-grid">
        <?php foreach ($summaryCards as $card): ?>
            <?php
            $key = $card[0];
            $cardQuery = ['band' => $key, 'sort' => $sort, 'q' => $search];
            if ($includeEmpty) {
                $cardQuery['include_empty'] = '1';
            }
            ?>
            <a class="ad-exp-card ad-exp-card-<?= e($card[1]) ?><?= $band === $key ? ' is-selected' : '' ?>" href="<?= e(admin_expiry_url($cardQuery)) ?>">
                <span class="ad-exp-kicker"><?= e(expiry_card_label($key)) ?></span>
                <strong><?= e((string) $summary[$key]['batches']) ?></strong>
                <span class="ad-exp-unit"><?= (int) $summary[$key]['batches'] === 1 ? 'batch' : 'batches' ?></span>
                <span><?= e((string) $summary[$key]['quantity']) ?> packs</span>
            </a>
        <?php endforeach; ?>
    </div>
</section>

<section class="ad-exp-block">
    <h2>Batches</h2>
    <form class="ad-exp-filters" method="get" action="<?= e(url('admin/expiry.php')) ?>">
        <div class="row g-2 align-items-end">
            <div class="col-12 col-md-6 col-xl-3">
                <label class="form-label" for="expiry-band">Expiry status</label>
                <select class="form-select" id="expiry-band" name="band">
                    <?php foreach ($bandOptions as $value => $label): ?>
                        <option value="<?= e($value) ?>"<?= $band === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12 col-md-6 col-xl-2">
                <label class="form-label" for="expiry-sort">Sort</label>
                <select class="form-select" id="expiry-sort" name="sort">
                    <option value="expiry"<?= $sort === 'expiry' ? ' selected' : '' ?>>Expiry date</option>
                    <option value="name"<?= $sort === 'name' ? ' selected' : '' ?>>Medicine name</option>
                    <option value="quantity"<?= $sort === 'quantity' ? ' selected' : '' ?>>Quantity</option>
                    <option value="batch"<?= $sort === 'batch' ? ' selected' : '' ?>>Batch number</option>
                </select>
            </div>
            <div class="col-12 col-xl-3">
                <label class="form-label" for="expiry-search">Medicine or batch</label>
                <input class="form-control" id="expiry-search" type="search" name="q" value="<?= e($search) ?>" maxlength="100" placeholder="Medicine or batch">
            </div>
            <div class="col-12 col-md-6 col-xl-auto">
                <div class="form-check ad-exp-check">
                    <input class="form-check-input" id="expiry-empty" name="include_empty" type="checkbox" value="1"<?= $includeEmpty ? ' checked' : '' ?>>
                    <label class="form-check-label" for="expiry-empty">Include empty batches</label>
                </div>
            </div>
            <div class="col-12 col-md-6 col-xl-auto">
                <button class="btn btn-success w-100" type="submit">Search</button>
            </div>
        </div>
    </form>
    <div class="ad-exp-panel">
        <div class="table-responsive">
            <table class="table table-sm align-middle ad-exp-table mb-0">
                <thead>
                    <tr>
                        <th class="ad-exp-name" scope="col">Medicine</th>
                        <th class="ad-exp-batch" scope="col">Batch number</th>
                        <th class="ad-exp-date" scope="col">Expiry date</th>
                        <th class="num" scope="col">Packs</th>
                        <th class="ad-exp-status" scope="col">Status</th>
                        <th scope="col">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($rows === []): ?>
                        <tr>
                            <td colspan="6">No batches match this filter.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($rows as $row): ?>
                            <?php $rowBand = (string) $row['band']; ?>
                            <tr>
                                <td class="ad-exp-name"><?= e((string) $row['product_name']) ?></td>
                                <td class="ad-exp-batch"><?= e(admin_expiry_batch_number((string) $row['batch_code'])) ?></td>
                                <td class="ad-exp-date"><?= e(expiry_date_label($row['expiry_date'] === null ? null : (string) $row['expiry_date'])) ?></td>
                                <td class="num"><?= e((string) $row['quantity']) ?></td>
                                <td class="ad-exp-status"><span class="<?= e(admin_expiry_status_class($rowBand)) ?>"><?= e(expiry_status_label($rowBand)) ?></span></td>
                                <td><a class="ad-expiry-action" href="<?= e(url('admin/product_form.php?id=' . (int) $row['product_id'])) ?>">Update</a></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<section class="ad-exp-block">
    <h2>Staff Alerts</h2>
    <div class="ad-exp-panel">
        <?php if ($alerts === []): ?>
            <p class="ad-exp-empty">No expiry alerts at the moment.</p>
        <?php else: ?>
            <ul class="ad-exp-alerts">
                <?php foreach ($alerts as $alert): ?>
                    <li>
                        <strong><?= e((string) $alert['title']) ?></strong>
                        <span><?= e((string) $alert['product_name']) ?> · <?= e((string) $alert['batch_label']) ?> · <?= e((string) $alert['expiry_label']) ?> · <?= e((string) $alert['quantity']) ?> packs</span>
                        <a class="ad-expiry-action" href="<?= e(url('admin/product_form.php?id=' . (int) $alert['product_id'])) ?>">Update</a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
</section>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
