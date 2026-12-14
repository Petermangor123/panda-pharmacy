<?php

declare(strict_types=1);

function support_status_label(string $status): string
{
    return match ($status) {
        'pending' => 'Pending',
        'in_progress' => 'In progress',
        'resolved' => 'Resolved',
        default => 'Unknown',
    };
}

function support_role_label(string $role): string
{
    return match ($role) {
        'guest' => 'Guest',
        'customer' => 'Customer',
        'clinic' => 'Clinic',
        'pharmacist' => 'Pharmacist',
        'admin' => 'Administrator',
        default => 'Customer',
    };
}

function support_is_staff(array $user): bool
{
    return in_array((string) ($user['role'] ?? ''), ['admin', 'pharmacist'], true);
}

function support_form_values(array $input, ?array $user): array
{
    $name = $user !== null ? (string) $user['full_name'] : clean_text($input['sender_name'] ?? '', 150);
    $email = $user !== null ? (string) $user['email'] : strtolower(clean_text($input['sender_email'] ?? '', 190));

    return [
        'sender_name' => $name,
        'sender_email' => $email,
        'subject' => clean_text($input['subject'] ?? '', 160),
        'body' => clean_text($input['body'] ?? '', 2000, false),
    ];
}

function support_form_errors(array $values, ?array $user): array
{
    $errors = [];
    if ($user === null && mb_strlen($values['sender_name']) < 2) {
        $errors['sender_name'] = 'Enter your name.';
    }
    if ($user === null && filter_var($values['sender_email'], FILTER_VALIDATE_EMAIL) === false) {
        $errors['sender_email'] = 'Enter a valid email address.';
    }
    if (mb_strlen($values['subject']) < 3) {
        $errors['subject'] = 'Enter a subject of at least 3 characters.';
    }
    if (mb_strlen($values['body']) < 10) {
        $errors['body'] = 'Enter a message of at least 10 characters.';
    }

    return $errors;
}

function open_support_thread(array $input, ?array $user): array
{
    if (clean_text($input['company'] ?? '', 100) !== '') {
        return ['ok' => false, 'error' => 'The message could not be sent.', 'errors' => [], 'values' => support_form_values($input, $user)];
    }

    $values = support_form_values($input, $user);
    $errors = support_form_errors($values, $user);
    if ($errors !== []) {
        return ['ok' => false, 'error' => 'Check the message and try again.', 'errors' => $errors, 'values' => $values];
    }

    $lastSent = (int) ($_SESSION['support_last'] ?? 0);
    if ($lastSent > 0 && (time() - $lastSent) < 20) {
        return ['ok' => false, 'error' => 'Please wait a moment before sending another message.', 'errors' => [], 'values' => $values];
    }

    $limit = support_rate_error($values['sender_email'], $values['subject'], $values['body']);
    if ($limit !== null) {
        return ['ok' => false, 'error' => $limit, 'errors' => [], 'values' => $values];
    }

    $role = $user === null ? 'guest' : (string) $user['role'];
    if (!in_array($role, ['guest', 'customer', 'clinic', 'pharmacist', 'admin'], true)) {
        $role = 'customer';
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $thread = $pdo->prepare(
            'INSERT INTO ' . panda_table('support_threads') . ' (user_id, sender_name, sender_email, subject, status)
             VALUES (:user_id, :sender_name, :sender_email, :subject, \'pending\')'
        );
        if ($user === null) {
            $thread->bindValue(':user_id', null, PDO::PARAM_NULL);
        } else {
            $thread->bindValue(':user_id', (int) $user['user_id'], PDO::PARAM_INT);
        }
        $thread->bindValue(':sender_name', $values['sender_name']);
        $thread->bindValue(':sender_email', $values['sender_email']);
        $thread->bindValue(':subject', $values['subject']);
        $thread->execute();
        $threadId = (int) $pdo->lastInsertId();
        support_insert_post(
            $pdo,
            $threadId,
            $user === null ? null : (int) $user['user_id'],
            $values['sender_name'],
            $role,
            $values['body']
        );
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    $_SESSION['support_last'] = time();

    return ['ok' => true, 'thread_id' => $threadId, 'message' => 'Your message is in the pharmacy inbox. It is not sent by email or SMS.'];
}

function support_rate_error(string $email, string $subject, string $body): ?string
{
    $duplicate = db()->prepare(
        'SELECT COUNT(*)
         FROM ' . panda_table('support_threads') . ' t
         INNER JOIN ' . panda_table('support_posts') . ' p ON p.thread_id = t.thread_id
         WHERE t.sender_email = :email
           AND t.subject = :subject
           AND p.body = :body
           AND t.created_at >= (NOW() - INTERVAL 10 MINUTE)'
    );
    $duplicate->bindValue(':email', $email);
    $duplicate->bindValue(':subject', $subject);
    $duplicate->bindValue(':body', $body);
    $duplicate->execute();
    if ((int) $duplicate->fetchColumn() > 0) {
        return 'This message was already sent. Please wait before sending the same message again.';
    }

    $hourly = db()->prepare(
        'SELECT COUNT(*) FROM ' . panda_table('support_threads') . '
         WHERE sender_email = :email AND created_at >= (NOW() - INTERVAL 1 HOUR)'
    );
    $hourly->bindValue(':email', $email);
    $hourly->execute();
    if ((int) $hourly->fetchColumn() >= 5) {
        return 'Too many messages were sent from this email in the last hour.';
    }

    return null;
}

function support_insert_post(PDO $pdo, int $threadId, ?int $userId, string $name, string $role, string $body): void
{
    $post = $pdo->prepare(
        'INSERT INTO ' . panda_table('support_posts') . ' (thread_id, user_id, author_name, author_role, body)
         VALUES (:thread_id, :user_id, :author_name, :author_role, :body)'
    );
    $post->bindValue(':thread_id', $threadId, PDO::PARAM_INT);
    if ($userId === null) {
        $post->bindValue(':user_id', null, PDO::PARAM_NULL);
    } else {
        $post->bindValue(':user_id', $userId, PDO::PARAM_INT);
    }
    $post->bindValue(':author_name', $name);
    $post->bindValue(':author_role', $role);
    $post->bindValue(':body', $body);
    $post->execute();
}

function support_threads(?string $status = null): array
{
    $sql = 'SELECT thread_id, user_id, sender_name, sender_email, subject, status, created_at, updated_at
            FROM ' . panda_table('support_threads') . '';
    if ($status !== null) {
        $sql .= ' WHERE status = :status';
    }
    $sql .= ' ORDER BY updated_at DESC, thread_id DESC';
    $statement = db()->prepare($sql);
    if ($status !== null) {
        $statement->bindValue(':status', $status);
    }
    $statement->execute();

    return $statement->fetchAll();
}

function own_support_threads(int $userId): array
{
    $statement = db()->prepare(
        'SELECT thread_id, subject, status, created_at, updated_at
         FROM ' . panda_table('support_threads') . '
         WHERE user_id = :user_id
         ORDER BY updated_at DESC, thread_id DESC'
    );
    $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $statement->execute();

    return $statement->fetchAll();
}

function find_support_thread(int $threadId): ?array
{
    $statement = db()->prepare(
        'SELECT thread_id, user_id, sender_name, sender_email, subject, status, created_at, updated_at
         FROM ' . panda_table('support_threads') . '
         WHERE thread_id = :thread_id'
    );
    $statement->bindValue(':thread_id', $threadId, PDO::PARAM_INT);
    $statement->execute();
    $thread = $statement->fetch();

    return $thread === false ? null : $thread;
}

function support_posts(int $threadId): array
{
    $statement = db()->prepare(
        'SELECT post_id, author_name, author_role, body, created_at
         FROM ' . panda_table('support_posts') . '
         WHERE thread_id = :thread_id
         ORDER BY created_at ASC, post_id ASC'
    );
    $statement->bindValue(':thread_id', $threadId, PDO::PARAM_INT);
    $statement->execute();

    return $statement->fetchAll();
}

function support_can_view(array $thread, array $user): bool
{
    if (support_is_staff($user)) {
        return true;
    }

    return $thread['user_id'] !== null && (int) $thread['user_id'] === (int) $user['user_id'];
}

function add_support_reply(int $threadId, array $user, string $body, ?string $status = null): array
{
    $body = clean_text($body, 2000, false);
    if (mb_strlen($body) < 10) {
        return ['ok' => false, 'error' => 'Enter a reply of at least 10 characters.'];
    }
    if ($status !== null && !in_array($status, ['pending', 'in_progress', 'resolved'], true)) {
        return ['ok' => false, 'error' => 'That status is not available.'];
    }
    if ($status !== null && !support_is_staff($user)) {
        return ['ok' => false, 'error' => 'You cannot change the status of this message.'];
    }

    $role = (string) $user['role'];
    if (!in_array($role, ['customer', 'clinic', 'pharmacist', 'admin'], true)) {
        return ['ok' => false, 'error' => 'This account cannot reply.'];
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare(
            'SELECT thread_id, user_id, status FROM ' . panda_table('support_threads') . ' WHERE thread_id = :thread_id FOR UPDATE'
        );
        $statement->bindValue(':thread_id', $threadId, PDO::PARAM_INT);
        $statement->execute();
        $thread = $statement->fetch();
        if ($thread === false || !support_can_view($thread, $user)) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'That message was not found.'];
        }

        support_insert_post($pdo, $threadId, (int) $user['user_id'], (string) $user['full_name'], $role, $body);
        $nextStatus = $status;
        if ($nextStatus === null && !support_is_staff($user)) {
            $nextStatus = 'pending';
        }
        if ($nextStatus !== null) {
            $update = $pdo->prepare(
                'UPDATE ' . panda_table('support_threads') . ' SET status = :status WHERE thread_id = :thread_id'
            );
            $update->bindValue(':status', $nextStatus);
            $update->bindValue(':thread_id', $threadId, PDO::PARAM_INT);
            $update->execute();
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    return ['ok' => true, 'message' => 'The reply was saved in the inbox. It is not sent by email or SMS.'];
}

function set_support_status(int $threadId, array $user, string $status): array
{
    if (!support_is_staff($user)) {
        return ['ok' => false, 'error' => 'You cannot change the status of this message.'];
    }
    if (!in_array($status, ['pending', 'in_progress', 'resolved'], true)) {
        return ['ok' => false, 'error' => 'That status is not available.'];
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare(
            'SELECT thread_id, status FROM ' . panda_table('support_threads') . ' WHERE thread_id = :thread_id FOR UPDATE'
        );
        $statement->bindValue(':thread_id', $threadId, PDO::PARAM_INT);
        $statement->execute();
        $thread = $statement->fetch();
        if ($thread === false) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'That message was not found.'];
        }
        if ((string) $thread['status'] === $status) {
            $pdo->commit();
            return ['ok' => true, 'message' => 'The message already has that status.'];
        }
        $update = $pdo->prepare('UPDATE ' . panda_table('support_threads') . ' SET status = :status WHERE thread_id = :thread_id');
        $update->bindValue(':status', $status);
        $update->bindValue(':thread_id', $threadId, PDO::PARAM_INT);
        $update->execute();
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    return ['ok' => true, 'message' => 'The message status was updated.'];
}
