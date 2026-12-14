<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

require_role('admin');

$activity = management_activity_page($_GET);
$filters = $activity['filters'];
$pageTitle = 'Panda Pharmacy | Activity';
$activeNav = 'admin';

$activityQuery = static function (int $page) use ($filters): string {
    $params = ['page' => (string) $page];
    foreach (['area', 'action', 'q' => 'search', 'from', 'to'] as $requestKey => $filterKey) {
        if (is_int($requestKey)) {
            $requestKey = $filterKey;
        }
        $value = (string) ($filters[$filterKey] ?? '');
        if ($value !== '') {
            $params[$requestKey] = $value;
        }
    }

    return url('admin/activity.php?' . http_build_query($params));
};

require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4">
    <?php admin_nav('activity'); ?>
    <h1 class="h3">Activity</h1>
    <p>Changes recorded since this history was installed. Earlier records are not backfilled.</p>
    <?php if ($activity['ready'] !== true): ?>
        <div class="auth-card">
            <p class="mb-0">Activity history is not installed on this database yet. Apply <code>database/migrate_management_audit.sql</code> after approval. Until then, product and account changes continue without a new history row.</p>
        </div>
    <?php else: ?>
        <form class="auth-card mb-3" method="get" action="<?= e(url('admin/activity.php')) ?>">
            <div class="row g-2 align-items-end">
                <div class="col-md-3">
                    <label class="form-label" for="activity-q">Product or account</label>
                    <input class="form-control" id="activity-q" name="q" value="<?= e($filters['search']) ?>" maxlength="80">
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="activity-area">Area</label>
                    <select class="form-select" id="activity-area" name="area">
                        <option value="">All</option>
                        <option value="product"<?= $filters['area'] === 'product' ? ' selected' : '' ?>>Products</option>
                        <option value="account"<?= $filters['area'] === 'account' ? ' selected' : '' ?>>Accounts</option>
                        <option value="supplier"<?= $filters['area'] === 'supplier' ? ' selected' : '' ?>>Suppliers</option>
                        <option value="stock"<?= $filters['area'] === 'stock' ? ' selected' : '' ?>>Stock</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="activity-action">Action</label>
                    <select class="form-select" id="activity-action" name="action">
                        <option value="">All</option>
                        <?php foreach (management_audit_actions() as $value => $label): ?>
                            <option value="<?= e($value) ?>"<?= $filters['action'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="activity-from">From</label>
                    <input class="form-control" id="activity-from" name="from" type="date" value="<?= e($filters['from']) ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="activity-to">To</label>
                    <input class="form-control" id="activity-to" name="to" type="date" value="<?= e($filters['to']) ?>">
                </div>
                <div class="col-12">
                    <button class="btn btn-success" type="submit">Filter</button>
                    <a class="btn btn-outline-success" href="<?= e(url('admin/activity.php')) ?>">Clear</a>
                </div>
            </div>
        </form>
        <p class="text-secondary"><?= e((string) $activity['total']) ?> event<?= (int) $activity['total'] === 1 ? '' : 's' ?>.</p>
        <?php if ($activity['rows'] === []): ?>
            <div class="auth-card">
                <p class="mb-0">No activity matches these filters.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive auth-card">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th scope="col">When</th>
                            <th scope="col">Action</th>
                            <th scope="col">Recorded by</th>
                            <th scope="col">Subject</th>
                            <th scope="col">Previous</th>
                            <th scope="col">New</th>
                            <th scope="col">Note</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($activity['rows'] as $event): ?>
                            <tr>
                                <td><?= e((string) $event['created_at']) ?></td>
                                <td><?= e(management_action_label((string) $event['action'])) ?></td>
                                <td>
                                    <?php if ($event['actor_user_id'] === null): ?>
                                        No administrator
                                    <?php else: ?>
                                        <?= e((string) $event['actor_name']) ?>
                                        <span class="d-block small">User <?= e((string) $event['actor_user_id']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($event['product_id'] !== null || trim((string) ($event['product_name'] ?? '')) !== ''): ?>
                                        <?= e((string) ($event['product_name'] ?? 'Product')) ?>
                                        <?php if ($event['product_id'] !== null): ?>
                                            <span class="d-block small">Product <?= e((string) $event['product_id']) ?></span>
                                        <?php endif; ?>
                                    <?php elseif ($event['target_user_id'] !== null): ?>
                                        <?= e((string) ($event['target_name'] ?? 'Account')) ?>
                                        <span class="d-block small">User <?= e((string) $event['target_user_id']) ?></span>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>
                                </td>
                                <td style="white-space: pre-line;"><?= e(management_audit_pairs($event['previous_values'] !== null ? (string) $event['previous_values'] : null)) ?></td>
                                <td style="white-space: pre-line;"><?= e(management_audit_pairs($event['new_values'] !== null ? (string) $event['new_values'] : null)) ?></td>
                                <td><?= trim((string) ($event['note'] ?? '')) === '' ? '—' : e((string) $event['note']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ((int) $activity['pages'] > 1): ?>
                <nav class="mt-3" aria-label="Activity pages">
                    <ul class="pagination">
                        <li class="page-item<?= (int) $activity['page'] <= 1 ? ' disabled' : '' ?>">
                            <a class="page-link" href="<?= e($activityQuery(max(1, (int) $activity['page'] - 1))) ?>">Previous</a>
                        </li>
                        <?php for ($pageNumber = 1; $pageNumber <= (int) $activity['pages']; $pageNumber++): ?>
                            <li class="page-item<?= $pageNumber === (int) $activity['page'] ? ' active' : '' ?>">
                                <a class="page-link" href="<?= e($activityQuery($pageNumber)) ?>"><?= e((string) $pageNumber) ?></a>
                            </li>
                        <?php endfor; ?>
                        <li class="page-item<?= (int) $activity['page'] >= (int) $activity['pages'] ? ' disabled' : '' ?>">
                            <a class="page-link" href="<?= e($activityQuery(min((int) $activity['pages'], (int) $activity['page'] + 1))) ?>">Next</a>
                        </li>
                    </ul>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
