<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

require_role('pharmacist');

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

$summaryCards = [
    ['expired', 'red'],
    ['within_30', 'hot'],
    ['within_60', 'amber'],
    ['within_90', 'gold'],
    ['unknown', 'grey'],
    ['later', 'green'],
];

$alertBands = ['expired', 'within_30', 'within_60', 'within_90', 'unknown'];
$alerts = [];
foreach ($alertBands as $alertBand) {
    if ((int) $summary[$alertBand]['batches'] < 1) {
        continue;
    }
    $alerts[] = [
        'band' => $alertBand,
        'label' => $alertBand === 'unknown' ? 'Missing expiry date' : expiry_status_label($alertBand),
        'batches' => (int) $summary[$alertBand]['batches'],
        'quantity' => (int) $summary[$alertBand]['quantity'],
    ];
}

function expiry_page_url(array $query): string
{
    $kept = [];
    foreach ($query as $key => $value) {
        if ($value !== '' && $value !== null) {
            $kept[$key] = $value;
        }
    }

    return url('pharmacist/expiry.php' . ($kept === [] ? '' : '?' . http_build_query($kept)));
}

function expiry_batch_number(string $batchCode): string
{
    $batchCode = trim($batchCode);
    if ($batchCode === '' || strcasecmp($batchCode, 'UNRECORDED') === 0) {
        return 'Not recorded';
    }

    return $batchCode;
}

function expiry_status_class(string $rowBand): string
{
    return match ($rowBand) {
        'expired' => 'desk-badge desk-badge-danger',
        'within_30' => 'desk-badge exp-badge-hot',
        'within_60' => 'desk-badge desk-badge-wait',
        'within_90' => 'desk-badge exp-badge-gold',
        'later' => 'desk-badge desk-badge-ok',
        default => 'desk-badge exp-badge-missing',
    };
}

$pageTitle = 'Panda Pharmacy | Expiry';
$activeNav = 'pharmacy';
$usePharmacistDesk = true;
$deskSection = 'expiry';
$deskTitle = 'Expiry Management';
$deskCrumbs = [['Pharmacy', url('pharmacist/dashboard.php')], ['Expiry', null]];
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<section class="pharm-block">
    <h2 class="visually-hidden">Expiry summary</h2>
    <div class="row g-2 g-md-3">
        <?php foreach ($summaryCards as $card): ?>
            <?php $key = $card[0]; ?>
            <div class="col-6 col-lg-4 col-xl-2">
                <a class="pharm-kpi exp-card exp-card-<?= e($card[1]) ?>" href="<?= e(expiry_page_url(['band' => $key])) ?>">
                    <span>
                        <strong><?= e((string) $summary[$key]['batches']) ?></strong>
                        <span><?= e(expiry_card_label($key)) ?></span>
                        <span class="exp-packs"><?= e((string) $summary[$key]['quantity']) ?> packs</span>
                    </span>
                </a>
            </div>
        <?php endforeach; ?>
    </div>
</section>

<section class="pharm-block">
    <h2>Batches</h2>
    <form class="inv-filters" method="get" action="<?= e(url('pharmacist/expiry.php')) ?>">
        <div class="row g-2 align-items-end">
            <div class="col-12 col-md-6 col-xl-3">
                <label class="form-label" for="expiry-band">Expiry status</label>
                <select class="form-select" id="expiry-band" name="band">
                    <?php foreach ($bandOptions as $value => $label): ?>
                        <option value="<?= e($value) ?>"<?= $band === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12 col-md-6 col-xl-3">
                <label class="form-label" for="expiry-sort">Sort order</label>
                <select class="form-select" id="expiry-sort" name="sort">
                    <option value="expiry"<?= $sort === 'expiry' ? ' selected' : '' ?>>Expiry date</option>
                    <option value="name"<?= $sort === 'name' ? ' selected' : '' ?>>Medicine name</option>
                    <option value="quantity"<?= $sort === 'quantity' ? ' selected' : '' ?>>Quantity</option>
                    <option value="batch"<?= $sort === 'batch' ? ' selected' : '' ?>>Batch number</option>
                </select>
            </div>
            <div class="col-12 col-xl-3">
                <label class="form-label" for="expiry-search">Medicine or batch</label>
                <input class="form-control" id="expiry-search" type="search" name="q" value="<?= e($search) ?>" maxlength="100" placeholder="Name or batch">
            </div>
            <div class="col-12 col-md-6 col-xl-auto">
                <div class="form-check exp-empty-check">
                    <input class="form-check-input" id="expiry-empty" name="include_empty" type="checkbox" value="1"<?= $includeEmpty ? ' checked' : '' ?>>
                    <label class="form-check-label" for="expiry-empty">Include empty batches</label>
                </div>
            </div>
            <div class="col-12 col-md-6 col-xl-auto">
                <button class="btn btn-success w-100" type="submit">Search</button>
            </div>
        </div>
    </form>
    <div class="pharm-panel">
        <div class="table-responsive">
            <table class="table table-sm align-middle inv-table mb-0">
                <thead>
                    <tr>
                        <th class="inv-name" scope="col">Medicine</th>
                        <th class="inv-batch" scope="col">Batch number</th>
                        <th class="inv-date" scope="col">Expiry date</th>
                        <th class="num" scope="col">Available quantity</th>
                        <th class="inv-status" scope="col">Expiry status</th>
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
                                <td class="inv-name"><?= e((string) $row['product_name']) ?></td>
                                <td class="inv-batch"><?= e(expiry_batch_number((string) $row['batch_code'])) ?></td>
                                <td class="inv-date"><?= e(expiry_date_label($row['expiry_date'] === null ? null : (string) $row['expiry_date'])) ?></td>
                                <td class="num"><?= e((string) $row['quantity']) ?></td>
                                <td class="inv-status"><span class="<?= e(expiry_status_class($rowBand)) ?>"><?= e(expiry_status_label($rowBand)) ?></span></td>
                                <td><a href="<?= e(url('admin/product_form.php?id=' . (int) $row['product_id'])) ?>">Update</a></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
