<?php

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));

require_once __DIR__ . '/../vendor/autoload.php';

// Register tests namespace for PHPUnit test cases
spl_autoload_register(function (string $class): void {
    $prefix = 'App\\Tests\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relativeClass = substr($class, strlen($prefix));
    $file = __DIR__ . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $relativeClass) . '.php';
    if (file_exists($file)) {
        require $file;
    }
});

date_default_timezone_set('UTC');
error_reporting(E_ALL);
ini_set('display_errors', '1');

// Test runs are always the "testing" environment, even on a fresh checkout
// with no .env file (CI copies .env.testing -> .env; a local run may not).
// Without this, App::boot() loads core's bundled .env.siro
// (APP_ENV=production) and routes/api.php forces THROTTLE_FALLBACK to
// fail_closed, so every throttled route answers 503 and the suite fails.
// Only set it when the real environment does not already define APP_ENV,
// so CI or a developer override still wins.
if (getenv('APP_ENV') === false && !array_key_exists('APP_ENV', $_ENV)) {
    $_ENV['APP_ENV'] = 'testing';
    putenv('APP_ENV=testing');
}
