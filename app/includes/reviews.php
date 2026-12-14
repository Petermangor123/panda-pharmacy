<?php

declare(strict_types=1);

function catalogue_review_columns(): string
{
    return 'COALESCE(reviews.review_count, 0) AS review_count, reviews.average_rating';
}

function catalogue_review_join(): string
{
    return 'LEFT JOIN (
            SELECT product_id, COUNT(*) AS review_count, AVG(rating) AS average_rating
            FROM ' . panda_table('product_reviews') . '
            WHERE is_hidden = 0
            GROUP BY product_id
        ) reviews ON reviews.product_id = p.product_id';
}

function product_rating_from_row(array $product): array
{
    if (!array_key_exists('review_count', $product)) {
        return product_rating_summary((int) $product['product_id']);
    }

    $count = (int) $product['review_count'];
    $average = $product['average_rating'] ?? null;

    return [
        'count' => $count,
        'average' => $count > 0 && $average !== null ? round((float) $average, 1) : null,
    ];
}

function product_rating_summary(int $productId): array
{
    $statement = db()->prepare(
        'SELECT COUNT(*) AS review_count, AVG(rating) AS average_rating
         FROM ' . panda_table('product_reviews') . '
         WHERE product_id = :product_id AND is_hidden = 0'
    );
    $statement->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $statement->execute();
    $row = $statement->fetch();
    $count = (int) ($row['review_count'] ?? 0);

    return [
        'count' => $count,
        'average' => $count > 0 ? round((float) $row['average_rating'], 1) : null,
    ];
}

function product_review_rows(int $productId): array
{
    $statement = db()->prepare(
        'SELECT r.review_id, r.rating, r.body, r.created_at, u.full_name
         FROM ' . panda_table('product_reviews') . ' r
         INNER JOIN ' . panda_table('users') . ' u ON u.user_id = r.user_id
         WHERE r.product_id = :product_id AND r.is_hidden = 0
         ORDER BY r.created_at DESC, r.review_id DESC'
    );
    $statement->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $statement->execute();

    return $statement->fetchAll();
}

function reviewable_order_id(PDO $pdo, int $userId, int $productId): ?int
{
    $statement = $pdo->prepare(
        'SELECT o.order_id
         FROM ' . panda_table('orders') . ' o
         INNER JOIN ' . panda_table('order_items') . ' oi ON oi.order_id = o.order_id
         WHERE o.user_id = :user_id
           AND o.order_status = \'completed\'
           AND o.payment_status = \'paid\'
           AND oi.product_id = :product_id
           AND NOT EXISTS (
                SELECT 1 FROM ' . panda_table('product_reviews') . ' r
                WHERE r.order_id = o.order_id
                  AND r.product_id = oi.product_id
                  AND r.user_id = o.user_id
           )
         ORDER BY o.order_id DESC
         LIMIT 1
         FOR UPDATE'
    );
    $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $statement->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $statement->execute();
    $orderId = $statement->fetchColumn();

    return $orderId === false ? null : (int) $orderId;
}

function submit_product_review(int $userId, int $productId, int $rating, string $body): array
{
    if ($userId < 1 || $productId < 1) {
        return ['ok' => false, 'error' => 'Choose a medicine you have bought.'];
    }
    if ($rating < 1 || $rating > 5) {
        return ['ok' => false, 'error' => 'Choose a rating from 1 to 5.'];
    }
    $body = clean_text($body, 1000, false);
    if (mb_strlen($body) < 10) {
        return ['ok' => false, 'error' => 'Write at least 10 characters about this purchase.'];
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $buyer = $pdo->prepare('SELECT role, status FROM ' . panda_table('users') . ' WHERE user_id = :user_id FOR UPDATE');
        $buyer->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $buyer->execute();
        $user = $buyer->fetch();
        if ($user === false || (string) $user['status'] !== 'active' || !in_array((string) $user['role'], ['customer', 'clinic'], true)) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Only a customer or approved clinic can review a purchase.'];
        }

        $product = $pdo->prepare('SELECT product_id FROM ' . panda_table('products') . ' WHERE product_id = :product_id');
        $product->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $product->execute();
        if ($product->fetch() === false) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'That medicine was not found.'];
        }

        $orderId = reviewable_order_id($pdo, $userId, $productId);
        if ($orderId === null) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'A review can be added only after you complete a paid order that includes this medicine.'];
        }

        $insert = $pdo->prepare(
            'INSERT INTO ' . panda_table('product_reviews') . ' (product_id, user_id, order_id, rating, body)
             VALUES (:product_id, :user_id, :order_id, :rating, :body)'
        );
        $insert->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $insert->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $insert->bindValue(':order_id', $orderId, PDO::PARAM_INT);
        $insert->bindValue(':rating', $rating, PDO::PARAM_INT);
        $insert->bindValue(':body', $body);
        $insert->execute();
        $reviewId = (int) $pdo->lastInsertId();
        $pdo->commit();

        return ['ok' => true, 'review_id' => $reviewId, 'order_id' => $orderId];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception instanceof PDOException && (string) $exception->getCode() === '23000') {
            return ['ok' => false, 'error' => 'This purchase has already been reviewed.'];
        }
        throw $exception;
    }
}

function admin_review_rows(): array
{
    return db()->query(
        'SELECT r.review_id, r.rating, r.body, r.is_hidden, r.created_at, r.order_id,
                p.name AS product_name, u.full_name, o.order_ref
         FROM ' . panda_table('product_reviews') . ' r
         INNER JOIN ' . panda_table('products') . ' p ON p.product_id = r.product_id
         INNER JOIN ' . panda_table('users') . ' u ON u.user_id = r.user_id
         INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = r.order_id
         ORDER BY r.created_at DESC, r.review_id DESC'
    )->fetchAll();
}

function set_review_visibility(int $reviewId, int $actorId, bool $hidden): array
{
    $pdo = db();
    $actor = $pdo->prepare('SELECT role, status FROM ' . panda_table('users') . ' WHERE user_id = :user_id');
    $actor->bindValue(':user_id', $actorId, PDO::PARAM_INT);
    $actor->execute();
    $row = $actor->fetch();
    if ($row === false || (string) $row['status'] !== 'active' || (string) $row['role'] !== 'admin') {
        return ['ok' => false, 'error' => 'Only an administrator can moderate reviews.'];
    }

    $update = $pdo->prepare('UPDATE ' . panda_table('product_reviews') . ' SET is_hidden = :is_hidden WHERE review_id = :review_id');
    $update->bindValue(':is_hidden', $hidden ? 1 : 0, PDO::PARAM_INT);
    $update->bindValue(':review_id', $reviewId, PDO::PARAM_INT);
    $update->execute();
    if ($update->rowCount() !== 1) {
        $exists = $pdo->prepare('SELECT review_id FROM ' . panda_table('product_reviews') . ' WHERE review_id = :review_id');
        $exists->bindValue(':review_id', $reviewId, PDO::PARAM_INT);
        $exists->execute();
        if ($exists->fetch() === false) {
            return ['ok' => false, 'error' => 'That review was not found.'];
        }
    }

    return ['ok' => true];
}
