<?php

// Router for `php -S` (used by `docker compose up`).
// Apache/nginx would handle this with a rewrite rule.
//
// Pretty slug URLs:  /d/{slug} → view.php?slug={slug}
// Everything else falls through to the existing files.

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/';

if (preg_match('#^/d/([A-Za-z0-9_-]+)/?$#', $uri, $m)) {
    $_GET['slug'] = $m[1];
    $_SERVER['SCRIPT_NAME'] = '/view.php';
    require __DIR__ . '/view.php';
    return true;
}

// Serve static files directly when they exist.
$file = __DIR__ . $uri;
if ($uri !== '/' && file_exists($file) && !is_dir($file)) {
    return false; // tells `php -S` to serve the file as-is
}

// Default: let the built-in server route to whatever PHP file matches the URL.
return false;
