<?php

// Tiny forward-only migration runner.
//
// Each file in migrations/ is run once, in lexicographic order, and recorded
// in schema_migrations. Migrations may be .sql (executed verbatim) or .php
// (included; they get $pdo in scope and may run arbitrary PHP).
//
// Idempotent: safe to call on every boot. seed.php drops the db and recreates
// schema.sql, then this runner brings it up to date.

require_once __DIR__ . '/bootstrap.php';

function ensure_migrations_table(PDO $pdo): void {
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS schema_migrations (
            name TEXT PRIMARY KEY,
            applied_at TEXT NOT NULL DEFAULT (datetime(\'now\'))
        )
    ');
}

function applied_migrations(PDO $pdo): array {
    $rows = $pdo->query('SELECT name FROM schema_migrations')->fetchAll();
    return array_column($rows, 'name');
}

function pending_migrations(PDO $pdo, string $dir): array {
    $files = glob($dir . '/*.{sql,php}', GLOB_BRACE) ?: [];
    sort($files);
    $applied = applied_migrations($pdo);
    return array_values(array_filter($files, fn($f) => !in_array(basename($f), $applied, true)));
}

function run_migrations(?callable $logger = null): int {
    $pdo = db();
    $dir = __DIR__ . '/../migrations';
    $log = $logger ?? fn($m) => fwrite(STDERR, $m . "\n");

    if (!is_dir($dir)) {
        return 0;
    }

    ensure_migrations_table($pdo);
    $pending = pending_migrations($pdo, $dir);

    $count = 0;
    foreach ($pending as $file) {
        $name = basename($file);
        $log("Applying migration: {$name}");
        $pdo->beginTransaction();
        try {
            if (str_ends_with($file, '.sql')) {
                $sql = file_get_contents($file);
                $pdo->exec($sql);
            } else {
                // PHP migration: file may use $pdo
                require $file;
            }
            $stmt = $pdo->prepare('INSERT INTO schema_migrations (name) VALUES (?)');
            $stmt->execute([$name]);
            $pdo->commit();
            $count++;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw new RuntimeException("Migration {$name} failed: " . $e->getMessage(), 0, $e);
        }
    }
    return $count;
}

// Allow CLI use: `php lib/migrate.php`
if (PHP_SAPI === 'cli' && realpath($_SERVER['argv'][0] ?? '') === __FILE__) {
    $n = run_migrations(fn($m) => fwrite(STDOUT, $m . "\n"));
    echo "Done. {$n} migration(s) applied.\n";
}
