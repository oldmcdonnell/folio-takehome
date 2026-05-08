<?php

require_once __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/../lib/layout.php';

$staff = current_staff();

// Accept either a numeric id (legacy) or a slug. Staff URLs use slugs now,
// but old bookmarks with ?doc=1 still work.
$docKey = $_GET['doc'] ?? '';
if (ctype_digit((string) $docKey)) {
    $stmt = db()->prepare('SELECT * FROM documents WHERE id = ?');
    $stmt->execute([(int) $docKey]);
} else {
    $stmt = db()->prepare('SELECT * FROM documents WHERE slug = ?');
    $stmt->execute([(string) $docKey]);
}
$doc = $stmt->fetch();

if (!$doc) {
    http_response_code(404);
    render_header('Not found', $staff);
    ?>
    <div class="banner banner-error">Document not found.</div>
    <p><a href="/admin.php" class="back-link">← back to admin</a></p>
    <?php
    render_footer();
    http_exit();
    return;
}

$error = null;
$created_token = null;
$reschedule_message = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'share';

    if ($action === 'reschedule') {
        // Update the publish time (or clear it). This is logged separately so
        // we have an audit trail of schedule changes — the README explicitly
        // calls this out as a loggable event.
        try {
            $newPublishAt = parse_publish_at($_POST['published_at'] ?? '');
            $stmt = db()->prepare('UPDATE documents SET published_at = ? WHERE id = ?');
            $stmt->execute([$newPublishAt, $doc['id']]);

            audit_log('schedule', 'document', $doc['id'], [
                'previous' => $doc['published_at'],
                'new' => $newPublishAt,
            ]);

            $doc['published_at'] = $newPublishAt;
            $reschedule_message = $newPublishAt
                ? 'Publish time updated to ' . format_publish_at($newPublishAt) . '.'
                : 'Schedule cleared — document is now visible immediately.';
        } catch (InvalidArgumentException $e) {
            $error = 'Invalid publish date.';
        }
    } else {
        $email = trim($_POST['email'] ?? '');
        if ($email === '') {
            $error = 'Recipient email is required.';
        } else {
            $token = random_token();
            $stmt = db()->prepare('
                INSERT INTO shares (document_id, token, recipient_email)
                VALUES (?, ?, ?)
            ');
            $stmt->execute([$doc['id'], $token, $email]);
            $shareId = (int) db()->lastInsertId();
            audit_log('create', 'share', $shareId, [
                'document_id' => $doc['id'],
                'document_slug' => $doc['slug'],
                'recipient_email' => $email,
            ]);
            $created_token = $token;
        }
    }
}

render_header('Share · ' . $doc['title'], $staff);
?>

<a href="/admin.php" class="back-link">← back to admin</a>

<h1 class="page-title">Share "<?= h($doc['title']) ?>"</h1>
<p class="page-subtitle">
    <code><?= h($doc['slug']) ?></code> ·
    <?php if (is_published($doc)): ?>
        <span class="pill pill-success">Published</span>
    <?php else: ?>
        <span class="pill pill-warn">Scheduled for <?= h(format_publish_at($doc['published_at'])) ?></span>
    <?php endif ?>
</p>

<?php if ($error): ?>
    <div class="banner banner-error"><?= h($error) ?></div>
<?php endif ?>

<?php if ($reschedule_message): ?>
    <div class="banner banner-success"><?= h($reschedule_message) ?></div>
<?php endif ?>

<?php if ($created_token): ?>
    <div class="banner banner-success">
        Per-recipient share link:
        <code>http://<?= h($_SERVER['HTTP_HOST']) ?>/view.php?token=<?= h($created_token) ?></code>
    </div>
<?php endif ?>

<section class="card">
    <h2 class="card-title">Create per-recipient share link</h2>
    <p class="card-subtitle">
        Generates a unique token tied to one recipient. Use this when you need an
        audit trail of who opened the document.
    </p>
    <form method="post">
        <input type="hidden" name="action" value="share">
        <div class="form-field">
            <label for="email">Recipient email</label>
            <input type="email" id="email" name="email" required>
        </div>
        <button type="submit" class="btn">Generate link</button>
    </form>
</section>

<section class="card">
    <h2 class="card-title">Public slug link</h2>
    <p class="card-subtitle">
        Anyone with this URL can view the document
        <?= empty($doc['published_at']) ? '' : '(once it has been published)' ?>.
        Use when you want a clean, paste-friendly URL.
    </p>
    <code class="block-code">http://<?= h($_SERVER['HTTP_HOST']) ?>/d/<?= h($doc['slug']) ?></code>
</section>

<section class="card">
    <h2 class="card-title">Reschedule</h2>
    <p class="card-subtitle">Set a new publish time, or leave blank to make it visible immediately.</p>
    <form method="post">
        <input type="hidden" name="action" value="reschedule">
        <div class="form-field">
            <label for="published_at">Publish at</label>
            <input
                type="datetime-local"
                id="published_at"
                name="published_at"
                value="<?php
                    if ($doc['published_at']) {
                        $tz = new DateTimeZone(date_default_timezone_get());
                        $dt = new DateTimeImmutable($doc['published_at'], new DateTimeZone('UTC'));
                        echo h($dt->setTimezone($tz)->format('Y-m-d\TH:i'));
                    }
                ?>">
        </div>
        <button type="submit" class="btn">Update schedule</button>
    </form>
</section>

<?php render_footer(); ?>
