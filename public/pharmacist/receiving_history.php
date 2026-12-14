<?php

declare(strict_types=1);

$receiptRows = $receipts ?? [];
?>
<div class="table-responsive">
    <table class="table table-sm align-middle mb-0">
        <thead>
            <tr>
                <th scope="col">Medicine</th>
                <th scope="col">Supplier</th>
                <th scope="col">Batch</th>
                <th class="num" scope="col">Packs</th>
                <th scope="col">Received</th>
                <th scope="col">Expiry</th>
            </tr>
        </thead>
        <tbody>
            <?php if ($receiptRows === []): ?>
                <tr><td colspan="6">No deliveries have been recorded yet.</td></tr>
            <?php else: ?>
                <?php foreach ($receiptRows as $receipt): ?>
                    <tr>
                        <td><?= e((string) $receipt['product_name']) ?></td>
                        <td><?= e((string) $receipt['supplier_name']) ?></td>
                        <td><?= e(batch_reconciliation_label((string) $receipt['batch_code'], $receipt['expiry_date'] === null ? null : (string) $receipt['expiry_date'])) ?></td>
                        <td class="num"><?= e((string) $receipt['quantity']) ?></td>
                        <td><?= e(expiry_date_label((string) $receipt['received_on'])) ?></td>
                        <td><?= e(expiry_date_label($receipt['expiry_date'] === null ? null : (string) $receipt['expiry_date'])) ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
</div>
