<?php

/**
 * Router script for PHP built-in development server.
 *
 * Handles CORS preflight (OPTIONS) requests early — before
 * booting the framework — so the browser gets CORS headers
 * immediately without framework overhead.
 *
 * PHP built-in server behavior with this router script:
 *   php -S localhost:8000 -t public public/router.php
 *
 * - Static files that exist in public/ → served directly by PHP
 * - Virtual paths (e.g. /api/v1/auth/login) → routed here → index.php
 * - OPTIONS preflight → handled here → 204 with CORS headers → exit
 */

declare(strict_types=1);

// ──────────────────────────────────────────────
// 0. Load .env early for CORS (framework not booted yet)
// ──────────────────────────────────────────────
$envFile = __DIR__ . '/../.env';
if (is_file($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (is_array($lines)) {
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $pos = strpos($line, '=');
            if ($pos === false) {
                continue;
            }
            $key = trim(substr($line, 0, $pos));
            $value = trim(substr($line, $pos + 1));
            // Parse exactly like Siro\Core\Env::load(): strip an inline
            // comment (a '#' at the start or preceded by whitespace,
            // outside quotes) and surrounding quotes. The old naive
            // parse putenv()'d the raw value including the comment, and
            // because real env wins in Env::load(), the framework then
            // saw e.g. DB_CONNECTION="sqlite   # Database engine: ..." —
            // `php siro serve` 500'd on every DB-touching route while
            // the CLI (which never loads this router) worked fine.
            if ($value !== '' && str_contains($value, '#')) {
                $inSingle = false;
                $inDouble = false;
                $length = strlen($value);
                for ($i = 0; $i < $length; $i++) {
                    $char = $value[$i];
                    if ($char === "'" && !$inDouble) {
                        $inSingle = !$inSingle;
                    } elseif ($char === '"' && !$inSingle) {
                        $inDouble = !$inDouble;
                    } elseif (
                        $char === '#' && !$inSingle && !$inDouble
                        && ($i === 0 || $value[$i - 1] === ' ' || $value[$i - 1] === "\t")
                    ) {
                        $value = trim(substr($value, 0, $i));
                        break;
                    }
                }
            }
            if (
                strlen($value) >= 2
                && (($value[0] === '"' && str_ends_with($value, '"'))
                    || ($value[0] === "'" && str_ends_with($value, "'")))
            ) {
                $value = substr($value, 1, -1);
            }
            // Real server environment wins, same as Env::load() (M18).
            if ($key !== '' && getenv($key) === false) {
                putenv($key . '=' . $value);
            }
        }
    }
}

// ──────────────────────────────────────────────
// 1. OPTIONS preflight — respond without framework boot
// ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    $allowedOrigins = getenv('CORS_ALLOWED_ORIGINS') ?: '*';
    $allowedMethods = getenv('CORS_ALLOWED_METHODS') ?: 'GET,POST,PUT,DELETE,OPTIONS,PATCH';
    $allowedHeaders = getenv('CORS_ALLOWED_HEADERS') ?: 'Content-Type,Authorization,X-Requested-With,X-CSRF-TOKEN';

    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';

    if ($allowedOrigins === '*') {
        header('Access-Control-Allow-Origin: *');
    } elseif ($origin !== '') {
        $origins = array_map('trim', explode(',', $allowedOrigins));
        if (in_array($origin, $origins, true)) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Access-Control-Allow-Credentials: true');
        }
    }

    header('Access-Control-Allow-Methods: ' . $allowedMethods);
    header('Access-Control-Allow-Headers: ' . $allowedHeaders);
    header('Access-Control-Expose-Headers: X-RateLimit-Limit,X-RateLimit-Remaining,X-RateLimit-Reset,X-Siro-Trace-Id');
    header('Access-Control-Max-Age: 86400');
    header('Vary: Origin');

    http_response_code(204);
    exit(0);
}

// ──────────────────────────────────────────────
// 2. Serve uploaded files from storage/public/
// ──────────────────────────────────────────────
$rawUri = is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/';
$requestUri = parse_url($rawUri, PHP_URL_PATH);
if (is_string($requestUri) && str_starts_with($requestUri, '/storage/')) {
    // Allow cross-origin access from configured origins only
    $origin = is_string($_SERVER['HTTP_ORIGIN'] ?? null) ? $_SERVER['HTTP_ORIGIN'] : '';
    $allowedOrigins = array_map('trim', explode(',', getenv('CORS_ALLOWED_ORIGINS') ?: ''));
    if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Access-Control-Allow-Credentials: true');
        header('Vary: Origin');
    }

    $relativePath = substr($requestUri, 9); // Remove '/storage/'
    $storageFile = __DIR__ . '/../storage/public/' . $relativePath;
    $realFile = realpath($storageFile);
    $storagePublic = realpath(__DIR__ . '/../storage/public');
    if ($realFile !== false && $storagePublic !== false && str_starts_with($realFile, $storagePublic) && is_file($realFile)) {
        $mime = (function_exists('mime_content_type') ? mime_content_type($realFile) : 'application/octet-stream') ?: 'application/octet-stream';
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($realFile));
        header('Cache-Control: public, max-age=31536000');
        readfile($realFile);
        exit(0);
    }
}

// ──────────────────────────────────────────────
// 3. Serve static files that exist in public/
//
// php -S invokes this router for EVERY request, including ones for real
// files. Returning false hands the request back to the built-in server,
// which serves the file directly with the correct MIME type. Without
// this, every request falls through to index.php and static assets
// (docs.html, openapi.json, docs/index.html) 404 — including the three
// URLs `make:openapi --with-swagger` prints.
//
// Guards:
// - Only GET/HEAD: writes still go through the app.
// - realpath() + prefix check confines the file to public/ (no traversal).
// - *.php is never served as a static file: PHP source must not leak and
//   /index.php keeps booting the app via the fall-through below.
// - Directory requests (e.g. /docs) serve the directory's index.html,
//   the same as php -S does without a router script — except the root
//   path `/`, which keeps booting the app (it is the API entry point,
//   not the static Dev Dashboard in public/index.html).
// ──────────────────────────────────────────────
$requestMethod = is_string($_SERVER['REQUEST_METHOD'] ?? null) ? $_SERVER['REQUEST_METHOD'] : 'GET';
if (in_array($requestMethod, ['GET', 'HEAD'], true) && is_string($requestUri) && str_starts_with($requestUri, '/')) {
    $decodedPath = urldecode($requestUri);
    $publicDir = realpath(__DIR__);
    $candidate = realpath(__DIR__ . $decodedPath);
    if (
        $publicDir !== false && $candidate !== false
        && str_starts_with($candidate, $publicDir . DIRECTORY_SEPARATOR)
        && is_file($candidate)
        && strtolower(pathinfo($candidate, PATHINFO_EXTENSION)) !== 'php'
    ) {
        return false;
    }
    if (
        $publicDir !== false && $decodedPath !== '/' && $candidate !== false
        && str_starts_with($candidate, $publicDir . DIRECTORY_SEPARATOR)
        && is_dir($candidate) && is_file($candidate . DIRECTORY_SEPARATOR . 'index.html')
    ) {
        return false;
    }
}

// ──────────────────────────────────────────────
// 4. All other requests → normal application bootstrap
// ──────────────────────────────────────────────
require __DIR__ . '/index.php';
