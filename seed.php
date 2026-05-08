<?php

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/migrate.php';
require __DIR__ . '/lib/slug.php';

$dbPath = __DIR__ . '/db.sqlite';
if (file_exists($dbPath)) {
    unlink($dbPath);
}

$pdo = db();
$pdo->exec(file_get_contents(__DIR__ . '/schema.sql'));

// Bring the fresh schema up to date with all migrations before seeding.
run_migrations(fn($m) => fwrite(STDOUT, $m . "\n"));

$pdo->exec("
    INSERT INTO staff (email, name) VALUES
        ('freddy@folio.example', 'Freddy Folio')
");

// --- Sample documents ------------------------------------------------------
// We seed three docs to exercise all three new features:
//   1. Welcome Packet — already published, has a token share (legacy flow)
//   2. Q3 Strategy   — scheduled for the future (demonstrates publish gate)
//   3. Onboarding Checklist — an extra title to make search non-trivial

$insertDoc = $pdo->prepare('
    INSERT INTO documents (title, body, created_by, published_at, slug)
    VALUES (?, ?, 1, ?, ?)
');

$samples = [
    ['Welcome Packet',        "Welcome to Folio!\n\nThis is the body of your welcome packet.", null],
    ['Q3 Strategy Memo',      "Confidential. Embargoed until the scheduled release time.",     gmdate('Y-m-d H:i:s', strtotime('+1 day'))],
    ['Onboarding Checklist',  "1. Sign HR paperwork\n2. Set up laptop\n3. Meet your team",     null],
];

$firstDocId = null;
foreach ($samples as [$title, $body, $publishedAt]) {
    $slug = generate_slug($title);
    $insertDoc->execute([$title, $body, $publishedAt, $slug]);
    if ($firstDocId === null) {
        $firstDocId = (int) $pdo->lastInsertId();
        $firstSlug = $slug;
    }
}

$token = random_token();
$stmt = $pdo->prepare('
    INSERT INTO shares (document_id, token, recipient_email)
    VALUES (?, ?, ?)
');
$stmt->execute([$firstDocId, $token, 'recipient@example.com']);

echo "Seeded db.sqlite.\n";
echo "Admin:        http://localhost:8000/admin.php\n";
echo "Sample share: http://localhost:8000/view.php?token={$token}\n";
echo "By slug:      http://localhost:8000/d/{$firstSlug}\n";
