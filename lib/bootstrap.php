<?php

date_default_timezone_set('America/Chicago');

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $path = __DIR__ . '/../db.sqlite';
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA foreign_keys = ON');
    }
    return $pdo;
}

function current_staff(): array {
    $stmt = db()->prepare('SELECT * FROM staff WHERE id = 1');
    $stmt->execute();
    $row = $stmt->fetch();
    if (!$row) {
        throw new RuntimeException('No staff row #1 found. Did you run `php seed.php`?');
    }
    return $row;
}

function audit_log(string $action, string $entity_type, int $entity_id, array $details = []): void {
    $staff = current_staff();
    $stmt = db()->prepare('
        INSERT INTO audit_log (staff_id, action, entity_type, entity_id, details)
        VALUES (?, ?, ?, ?, ?)
    ');
    $stmt->execute([
        $staff['id'],
        $action,
        $entity_type,
        $entity_id,
        json_encode($details),
    ]);
}

function random_token(int $bytes = 16): string {
    return bin2hex(random_bytes($bytes));
}

/**
 * Indirection over `exit` so the test harness can treat early-exits as
 * normal request completion instead of terminating the test process.
 *
 * Production behaviour is identical to `exit`. In tests, define
 * `FOLIO_TEST_MODE` and catch `FolioHttpExit`.
 */
class FolioHttpExit extends RuntimeException {}

function http_exit(): void {
    if (defined('FOLIO_TEST_MODE')) {
        throw new FolioHttpExit();
    }
    exit;
}

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

/**
 * Is this document visible to recipients right now?
 *
 * NULL published_at = visible immediately (back-compat default).
 * Future published_at = scheduled, not yet visible.
 * Past published_at = visible.
 */
function is_published(array $doc, ?string $now = null): bool {
    if (empty($doc['published_at'])) {
        return true;
    }
    $now ??= gmdate('Y-m-d H:i:s');
    return $doc['published_at'] <= $now;
}

/**
 * Convert a browser-supplied datetime-local value (in the staff timezone)
 * to a UTC string suitable for storage. Returns null for empty input.
 */
function parse_publish_at(?string $local): ?string {
    if ($local === null || trim($local) === '') {
        return null;
    }
    // datetime-local has no timezone; interpret in the configured staff tz.
    $tz = new DateTimeZone(date_default_timezone_get());
    $dt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $local, $tz)
        ?: DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s', $local, $tz);
    if (!$dt) {
        throw new InvalidArgumentException("Invalid publish-at value: {$local}");
    }
    return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/** Render UTC storage string back into a human-readable local time. */
function format_publish_at(?string $utc): string {
    if (!$utc) return '';
    $dt = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
    return $dt->setTimezone(new DateTimeZone(date_default_timezone_get()))
              ->format('M j, Y g:i A T');
}
