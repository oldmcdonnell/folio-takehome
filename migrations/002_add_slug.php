<?php

// Feature 2: Human-readable document IDs ("slugs").
//
// Format: <slugified-title-up-to-40-chars>-<6-base32-suffix>
// e.g. "welcome-packet-7QX4M2"
//
// The 6-character base32 suffix (Crockford-style; no I/L/O/U) gives ~1B
// distinct values per title-prefix, which is more than enough for our scale
// and resists trivial guessing. The suffix matters because two docs with the
// same title produce different slugs.
//
// Why a PHP migration: we need to backfill slugs for any existing rows, which
// requires generating per-row values that don't collide. Pure SQL can't do
// that without UDFs.

require_once __DIR__ . '/../lib/slug.php';

/** @var PDO $pdo */
$pdo->exec("ALTER TABLE documents ADD COLUMN slug TEXT");

$rows = $pdo->query('SELECT id, title FROM documents WHERE slug IS NULL')->fetchAll();
$existing = []; // collision tracking within this batch (db has no values yet)
$update = $pdo->prepare('UPDATE documents SET slug = ? WHERE id = ?');
foreach ($rows as $r) {
    $slug = generate_slug($r['title'], fn($candidate) => !in_array($candidate, $existing, true));
    $existing[] = $slug;
    $update->execute([$slug, $r['id']]);
}

// Enforce uniqueness + NOT NULL going forward via an index.
// (SQLite can't easily ALTER a column to NOT NULL post-hoc without a table
// rebuild; a UNIQUE index plus an app-side invariant is enough for our needs.)
$pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_documents_slug ON documents(slug)");
