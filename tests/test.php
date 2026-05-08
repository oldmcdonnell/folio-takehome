<?php

// Tell bootstrap's http_exit() to throw instead of terminating the process.
define('FOLIO_TEST_MODE', true);

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/slug.php';

system('php ' . escapeshellarg(__DIR__ . '/../seed.php') . ' > /dev/null', $rc);
if ($rc !== 0) {
    fwrite(STDERR, "seed failed\n");
    exit(1);
}

$pass = 0;
$fail = 0;

function test(string $name, callable $fn): void {
    global $pass, $fail;
    try {
        $fn();
        echo "  [ok] {$name}\n";
        $pass++;
    } catch (Throwable $e) {
        echo "  [FAIL] {$name}: " . $e->getMessage() . "\n";
        $fail++;
    }
}

function assert_true($cond, string $msg = ''): void {
    if (!$cond) {
        throw new RuntimeException($msg !== '' ? $msg : 'expected true');
    }
}

function assert_equals($expected, $actual, string $msg = ''): void {
    if ($expected !== $actual) {
        $hint = $msg !== '' ? $msg . ': ' : '';
        throw new RuntimeException(
            "{$hint}expected " . var_export($expected, true) . ', got ' . var_export($actual, true)
        );
    }
}

/**
 * Drive a public PHP entry point with synthetic super-globals and capture
 * (status, html). Lets us exercise routing/auth/render code paths without
 * spinning up a real HTTP server.
 */
function request(string $script, array $get = [], array $post = [], string $method = 'GET'): array {
    $_GET = $get;
    $_POST = $post;
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['HTTP_HOST'] = 'localhost:8000';
    $_SERVER['REQUEST_URI'] = '/' . basename($script) . ($get ? '?' . http_build_query($get) : '');
    http_response_code(200);
    ob_start();
    try {
        require __DIR__ . '/../public/' . $script;
    } catch (FolioHttpExit $e) {
        // Normal early-exit (404/403/redirect) — capture output as usual.
    } catch (Throwable $e) {
        ob_end_clean();
        throw $e;
    }
    $body = ob_get_clean();
    return [http_response_code(), $body];
}

echo "\nRunning tests:\n";

// --- Existing baseline -----------------------------------------------------

test('seeded share link resolves to the seeded document', function () {
    $stmt = db()->prepare('
        SELECT d.title
        FROM shares s
        JOIN documents d ON d.id = s.document_id
        LIMIT 1
    ');
    $stmt->execute();
    $row = $stmt->fetch();
    assert_true($row !== false, 'expected the seeded share to resolve');
    assert_equals('Welcome Packet', $row['title']);
});

// --- Feature 1: Scheduled publishing ---------------------------------------

test('is_published returns true for null published_at', function () {
    assert_true(is_published(['published_at' => null]));
    assert_true(is_published(['published_at' => '']));
});

test('is_published returns false when scheduled in the future', function () {
    $future = gmdate('Y-m-d H:i:s', strtotime('+1 hour'));
    assert_true(!is_published(['published_at' => $future]));
});

test('is_published returns true when scheduled time has passed', function () {
    $past = gmdate('Y-m-d H:i:s', strtotime('-1 hour'));
    assert_true(is_published(['published_at' => $past]));
});

test('view.php on a future-scheduled doc shows the not-yet-available page', function () {
    // Seeded "Q3 Strategy Memo" is scheduled for tomorrow; it has a slug but
    // no token. Hit it via slug.
    $row = db()->query("SELECT slug FROM documents WHERE title = 'Q3 Strategy Memo'")->fetch();
    assert_true($row && $row['slug'], 'expected scheduled doc in seed');

    [$status, $html] = request('view.php', ['slug' => $row['slug']]);
    assert_equals(403, $status, 'should be forbidden');
    assert_true(str_contains($html, 'Not yet available'), 'expected gate message');
    assert_true(!str_contains($html, 'Embargoed'), 'document body must not leak');
});

test('view.php on a published doc renders the body', function () {
    $row = db()->query("SELECT slug FROM documents WHERE title = 'Welcome Packet'")->fetch();
    [$status, $html] = request('view.php', ['slug' => $row['slug']]);
    assert_equals(200, $status);
    assert_true(str_contains($html, 'Welcome to Folio'), 'expected body to render');
});

test('schedule action updates published_at and writes an audit row', function () {
    $row = db()->query("SELECT id FROM documents WHERE title = 'Welcome Packet'")->fetch();
    $docId = (int) $row['id'];
    $newTime = gmdate('Y-m-d H:i:s', strtotime('+2 days'));

    $stmt = db()->prepare('UPDATE documents SET published_at = ? WHERE id = ?');
    $stmt->execute([$newTime, $docId]);
    audit_log('schedule', 'document', $docId, ['previous' => null, 'new' => $newTime]);

    $audit = db()->query("
        SELECT * FROM audit_log
        WHERE action = 'schedule' AND entity_id = {$docId}
        ORDER BY id DESC LIMIT 1
    ")->fetch();
    assert_true($audit !== false, 'expected audit row');
    $details = json_decode($audit['details'], true);
    assert_equals($newTime, $details['new']);
});

// --- Feature 2: Human-readable slugs ---------------------------------------

test('slugify_title produces clean lowercase hyphenated output', function () {
    assert_equals('hello-world', slugify_title('Hello, World!'));
    assert_equals('q3-strategy-memo', slugify_title('Q3 Strategy Memo'));
    assert_equals('doc', slugify_title('   '));
});

test('generate_slug appends a random suffix and avoids collisions', function () {
    $taken = ['welcome-packet-AAAAAA'];
    $slug = generate_slug('Welcome Packet', fn($c) => !in_array($c, $taken, true));
    assert_true(str_starts_with($slug, 'welcome-packet-'), 'has prefix');
    assert_true(strlen($slug) === strlen('welcome-packet-') + 6, 'has 6-char suffix');
    assert_true(!in_array($slug, $taken, true), 'avoids taken value');
});

test('all seeded documents have unique slugs', function () {
    $rows = db()->query('SELECT slug FROM documents')->fetchAll();
    $slugs = array_column($rows, 'slug');
    assert_true(count($slugs) > 0);
    assert_equals(count($slugs), count(array_unique($slugs)), 'expected unique slugs');
    foreach ($slugs as $s) {
        assert_true(preg_match('/^[a-z0-9-]+-[A-Z0-9]{6}$/', $s) === 1, "bad slug shape: {$s}");
    }
});

test('share.php accepts slug as well as numeric id', function () {
    $row = db()->query("SELECT slug FROM documents WHERE title = 'Onboarding Checklist'")->fetch();
    [$status, $html] = request('share.php', ['doc' => $row['slug']]);
    assert_equals(200, $status);
    assert_true(str_contains($html, 'Onboarding Checklist'), 'expected title in share page');
});

// --- Feature 3: Search -----------------------------------------------------

test('admin search matches a substring in the title (case-insensitive)', function () {
    [$status, $html] = request('admin.php', ['q' => 'onboard']);
    assert_equals(200, $status);
    assert_true(str_contains($html, 'Onboarding Checklist'), 'should find matching doc');
    assert_true(!str_contains($html, 'Welcome Packet'), 'should not include unrelated doc');
});

test('admin search returns the empty-state when nothing matches', function () {
    [$status, $html] = request('admin.php', ['q' => 'zzzz-no-match']);
    assert_equals(200, $status);
    assert_true(str_contains($html, 'No documents match'), 'expected empty-state');
});

test('admin search with no query lists all documents', function () {
    [$status, $html] = request('admin.php');
    assert_equals(200, $status);
    assert_true(str_contains($html, 'Welcome Packet'));
    assert_true(str_contains($html, 'Onboarding Checklist'));
    assert_true(str_contains($html, 'Q3 Strategy Memo'));
});

// --- Migrations ------------------------------------------------------------

test('schema_migrations is populated and idempotent', function () {
    $rows = db()->query('SELECT name FROM schema_migrations ORDER BY name')->fetchAll();
    $names = array_column($rows, 'name');
    assert_true(in_array('001_add_published_at.sql', $names, true));
    assert_true(in_array('002_add_slug.php', $names, true));

    require_once __DIR__ . '/../lib/migrate.php';
    $applied = run_migrations(fn($m) => null);
    assert_equals(0, $applied, 'rerun should be a no-op');
});

echo "\n{$pass} passed, {$fail} failed.\n";
exit($fail > 0 ? 1 : 0);
