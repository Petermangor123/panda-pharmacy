<?php

declare(strict_types=1);

require_once __DIR__ . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$user = current_user();
$errors = [];
$values = support_form_values($_POST, $user);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        $errors['form'] = 'The form expired. Submit it again.';
    } else {
        $result = open_support_thread($_POST, $user);
        if ($result['ok'] === true) {
            flash('success', (string) $result['message']);
            redirect($user === null ? url('contact.php') : url('message.php?id=' . (int) $result['thread_id']));
        }
        $errors = $result['errors'];
        if ($errors === [] && isset($result['error'])) {
            $errors['form'] = (string) $result['error'];
        }
        $values = $result['values'];
    }
}

$contact = pharmacy_contact();
$phoneHref = preg_replace('/\s+/', '', $contact['phone']) ?? '';
$pageTitle = 'Panda Pharmacy | Contact';
$activeNav = 'contact';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4 contact-page">
    <header class="page-intro">
        <p class="page-kicker">Panda Pharmacy · Juba</p>
        <h1 class="h3">Contact Us</h1>
        <p class="section-lead">Send a message to the pharmacy. A member of staff will read it in the pharmacy inbox.</p>
    </header>
    <div class="row g-4">
        <div class="col-lg-4">
            <article class="home-panel contact-facts">
                <h2>Pharmacy</h2>
                <p class="mb-2"><?= e($contact['address']) ?></p>
                <p class="mb-2"><a href="tel:<?= e($phoneHref) ?>"><?= e($contact['phone']) ?></a></p>
                <p class="mb-0"><?= e($contact['hours']) ?></p>
            </article>
        </div>
        <div class="col-lg-8">
            <form class="auth-card" method="post" action="<?= e(url('contact.php')) ?>">
                <?= csrf_field() ?>
                <div hidden>
                    <label for="company">Company</label>
                    <input id="company" name="company" type="text" tabindex="-1" autocomplete="off">
                </div>
                <?= field_message($errors, 'form') ?>
                <?php if ($user === null): ?>
                    <div class="mb-3">
                        <label class="form-label" for="sender-name">Name</label>
                        <input class="form-control<?= e(invalid_class($errors, 'sender_name')) ?>" id="sender-name" name="sender_name" value="<?= e($values['sender_name']) ?>" maxlength="150" required>
                        <?= field_message($errors, 'sender_name') ?>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="sender-email">Email</label>
                        <input class="form-control<?= e(invalid_class($errors, 'sender_email')) ?>" id="sender-email" name="sender_email" type="email" value="<?= e($values['sender_email']) ?>" maxlength="190" required>
                        <?= field_message($errors, 'sender_email') ?>
                    </div>
                <?php else: ?>
                    <p class="mb-1"><strong>Name:</strong> <?= e($values['sender_name']) ?></p>
                    <p><strong>Email:</strong> <?= e($values['sender_email']) ?></p>
                <?php endif; ?>
                <div class="mb-3">
                    <label class="form-label" for="subject">Subject</label>
                    <input class="form-control<?= e(invalid_class($errors, 'subject')) ?>" id="subject" name="subject" value="<?= e($values['subject']) ?>" maxlength="160" required>
                    <?= field_message($errors, 'subject') ?>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="body">Message</label>
                    <textarea class="form-control<?= e(invalid_class($errors, 'body')) ?>" id="body" name="body" rows="6" maxlength="2000" required><?= e($values['body']) ?></textarea>
                    <?= field_message($errors, 'body') ?>
                </div>
                <button class="btn btn-success" type="submit">Send message</button>
            </form>
        </div>
    </div>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
