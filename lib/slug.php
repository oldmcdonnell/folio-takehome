<?php

require_once __DIR__ . '/bootstrap.php';

// Crockford-style base32 (no I/L/O/U, no 0/1) — easy to read aloud and type.
const SLUG_ALPHABET = '23456789ABCDEFGHJKMNPQRSTVWXYZ';
const SLUG_SUFFIX_LEN = 6;
const SLUG_TITLE_MAX = 40;

function slugify_title(string $title): string {
    $title = strtolower($title);
    // Replace anything that isn't [a-z0-9] with a hyphen.
    $title = preg_replace('/[^a-z0-9]+/u', '-', $title) ?? '';
    $title = trim($title, '-');
    if ($title === '') {
        $title = 'doc';
    }
    if (strlen($title) > SLUG_TITLE_MAX) {
        $title = rtrim(substr($title, 0, SLUG_TITLE_MAX), '-');
    }
    return $title;
}

function random_slug_suffix(int $len = SLUG_SUFFIX_LEN): string {
    $alphabet = SLUG_ALPHABET;
    $max = strlen($alphabet) - 1;
    $out = '';
    for ($i = 0; $i < $len; $i++) {
        $out .= $alphabet[random_int(0, $max)];
    }
    return $out;
}

/**
 * Generate a unique slug for a title.
 *
 * @param string        $title
 * @param callable|null $isAvailable Callable receiving a candidate slug and
 *                                   returning true if it's free. Defaults to a
 *                                   db lookup against documents.slug.
 */
function generate_slug(string $title, ?callable $isAvailable = null): string {
    $base = slugify_title($title);
    $isAvailable ??= function (string $candidate): bool {
        $stmt = db()->prepare('SELECT 1 FROM documents WHERE slug = ? LIMIT 1');
        $stmt->execute([$candidate]);
        return $stmt->fetchColumn() === false;
    };

    // Try a handful of times before giving up — collisions are astronomically
    // unlikely with a 6-char suffix, but we still bail loudly rather than loop.
    for ($attempt = 0; $attempt < 8; $attempt++) {
        $candidate = $base . '-' . random_slug_suffix();
        if ($isAvailable($candidate)) {
            return $candidate;
        }
    }
    throw new RuntimeException("Could not generate a unique slug for '{$title}' after 8 attempts");
}
