<?php

require_once __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/../lib/layout.php';
require_once __DIR__ . '/../lib/slug.php';

$staff = current_staff();
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title = trim($_POST['title'] ?? '');
    $body = trim($_POST['body'] ?? '');
    $publishAtRaw = $_POST['published_at'] ?? '';

    $publishedAt = null;
    try {
        $publishedAt = parse_publish_at($publishAtRaw);
    } catch (InvalidArgumentException $e) {
        $error = 'Invalid publish date.';
    }

    if (!$error && ($title === '' || $body === '')) {
        $error = 'Title and body are required.';
    }

    if (!$error) {
        $slug = generate_slug($title);
        $stmt = db()->prepare('
            INSERT INTO documents (title, body, created_by, published_at, slug)
            VALUES (?, ?, ?, ?, ?)
        ');
        $stmt->execute([$title, $body, $staff['id'], $publishedAt, $slug]);
        $docId = (int) db()->lastInsertId();

        audit_log('create', 'document', $docId, [
            'title' => $title,
            'slug' => $slug,
            'published_at' => $publishedAt, // null = published immediately
        ]);

        header('Location: /admin.php?created=' . urlencode($slug));
        http_exit();
        return;
    }
}

// --- Search -----------------------------------------------------------------
// Choice: case-insensitive substring match on title (LIKE '%q%').
//
// Why: predictable, no extra setup, surfaces both prefix matches ("welcome…")
// and partial mid-title matches ("…packet"). Operational behaviour is obvious
// to staff. With more docs we'd switch to SQLite FTS5 for ranking and tokenization
// (handles plurals, stemming, ranking by relevance) — a clear upgrade path
// when the dataset grows past a few thousand rows.
$q = trim($_GET['q'] ?? '');

$sql = '
    SELECT d.*, s.name AS creator_name
    FROM documents d
    JOIN staff s ON s.id = d.created_by
';
$params = [];
if ($q !== '') {
    $sql .= ' WHERE d.title LIKE ? ';
    // SQLite LIKE is case-insensitive for ASCII characters by default.
    $params[] = '%' . $q . '%';
}
$sql .= ' ORDER BY d.created_at DESC';

$stmt = db()->prepare($sql);
$stmt->execute($params);
$docs = $stmt->fetchAll();

render_header('Admin', $staff);
?>

<h1 class="page-title">Admin</h1>
<p class="page-subtitle">Create documents and generate share links for recipients.</p>

<?php if (!empty($_GET['created'])): ?>
    <div class="banner banner-success">Document <code><?= h($_GET['created']) ?></code> created.</div>
<?php endif ?>

<?php if ($error): ?>
    <div class="banner banner-error"><?= h($error) ?></div>
<?php endif ?>

<section class="card">
    <h2 class="card-title">New document</h2>
    <form method="post">
        <div class="form-field">
            <label for="title">Title</label>
            <input type="text" id="title" name="title" required>
        </div>
        <div class="form-field">
            <label for="body">Body</label>
            <textarea id="body" name="body" required></textarea>
        </div>
        <div class="form-field">
            <label for="published_at">Publish at <span class="hint">(optional — leave blank to publish now)</span></label>
            <input type="datetime-local" id="published_at" name="published_at">
        </div>
        <button type="submit" class="btn">Create document</button>
    </form>
</section>

<section class="card">
    <h2 class="card-title">Documents</h2>

    <form method="get" class="search-form">
        <input type="search" name="q" value="<?= h($q) ?>" placeholder="Search by title…" autofocus>
        <button type="submit" class="btn-secondary">Search</button>
        <?php if ($q !== ''): ?>
            <a href="/admin.php" class="btn-link">clear</a>
        <?php endif ?>
    </form>

    <?php if (empty($docs)): ?>
        <p class="empty">
            <?= $q !== '' ? 'No documents match "' . h($q) . '".' : 'No documents yet.' ?>
        </p>
    <?php else: ?>
        <table class="data">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Title</th>
                    <th>Status</th>
                    <th>Creator</th>
                    <th>Created</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($docs as $d): ?>
                    <tr>
                        <td class="id"><?= h($d['slug']) ?></td>
                        <td><?= h($d['title']) ?></td>
                        <td>
                            <?php if (empty($d['published_at'])): ?>
                                <span class="pill pill-success">Published</span>
                            <?php elseif (is_published($d)): ?>
                                <span class="pill pill-success">Published</span>
                                <span class="pill-meta"><?= h(format_publish_at($d['published_at'])) ?></span>
                            <?php else: ?>
                                <span class="pill pill-warn">Scheduled</span>
                                <span class="pill-meta"><?= h(format_publish_at($d['published_at'])) ?></span>
                            <?php endif ?>
                        </td>
                        <td><?= h($d['creator_name']) ?></td>
                        <td><?= h($d['created_at']) ?></td>
                        <td><a href="/share.php?doc=<?= h($d['slug']) ?>" class="btn-link">Create share →</a></td>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
    <?php endif ?>
</section>

<?php render_footer(); ?>
