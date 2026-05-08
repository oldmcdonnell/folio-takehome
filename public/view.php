<?php

require_once __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/../lib/layout.php';

// We accept two ways to view a document:
//
//   1. ?token=<hex>  — per-recipient share token (privacy-preserving, single
//                      recipient, audit-trackable). This is the default for
//                      "create share" and predates this change.
//
//   2. ?slug=<slug>  — public slug. Anyone with the slug can view (subject to
//                      the publish gate). This trades guessability for a
//                      clean, shareable URL. Slugs include a 6-char random
//                      suffix to make brute-force impractical for our scale.
//
// Tradeoff: keeping both lets staff pick the right link for the situation
// rather than forcing one model. Slug URLs are *not* logged per-view (they
// have no recipient identity); token URLs retain the existing one-time
// recipient association.

$token = $_GET['token'] ?? '';
$slug = $_GET['slug'] ?? '';

$doc = null;
$recipient_email = null;

if ($token !== '') {
    $stmt = db()->prepare('
        SELECT d.*, s.recipient_email
        FROM shares s
        JOIN documents d ON d.id = s.document_id
        WHERE s.token = ?
    ');
    $stmt->execute([$token]);
    $row = $stmt->fetch();
    if ($row) {
        $doc = $row;
        $recipient_email = $row['recipient_email'];
    }
} elseif ($slug !== '') {
    $stmt = db()->prepare('SELECT * FROM documents WHERE slug = ?');
    $stmt->execute([$slug]);
    $doc = $stmt->fetch() ?: null;
}

if (!$doc) {
    http_response_code(404);
    render_header('Not found');
    ?>
    <div class="centered-message">
        <h1>Share link not found</h1>
        <p>The link you used is invalid or has been removed.</p>
    </div>
    <?php
    render_footer();
    http_exit();
    return;
}

if (!is_published($doc)) {
    http_response_code(403);
    render_header('Not yet available');
    ?>
    <div class="centered-message">
        <h1>Not yet available</h1>
        <p>
            This document is scheduled to be published on
            <strong><?= h(format_publish_at($doc['published_at'])) ?></strong>.
            Please check back then.
        </p>
    </div>
    <?php
    render_footer();
    http_exit();
    return;
}

render_header($doc['title']);
?>

<h1 class="page-title"><?= h($doc['title']) ?></h1>
<?php if ($recipient_email): ?>
    <p class="meta">Shared with <?= h($recipient_email) ?></p>
<?php else: ?>
    <p class="meta">Public share · <code><?= h($doc['slug']) ?></code></p>
<?php endif ?>

<pre class="doc-body"><?= h($doc['body']) ?></pre>

<?php render_footer(); ?>
