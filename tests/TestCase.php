<?php

declare(strict_types=1);

namespace App\Tests;

use App\Role;
use PHPUnit\Framework\TestCase as BaseTestCase;
use Siro\Core\App;
use Siro\Core\Database;
use Siro\Core\Lang;
use Siro\Core\Request;
use Siro\Core\Response;
use Siro\Core\Router;
use Siro\Core\Schema;
use Siro\Core\ValidationException;

abstract class TestCase extends BaseTestCase
{
    protected string $basePath;
    private static bool $tablesCreated = false;
    private static string $dbDriver = '';

    protected static function isSqlite(): bool
    {
        try {
            $pdo = Database::connection();
            return $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite';
        } catch (\Throwable) {
            return false;
        }
    }

    protected static function createdAtDefault(): string
    {
        try {
            $driver = Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME);
        } catch (\Throwable) {
            $driver = 'sqlite';
        }
        return match ($driver) {
            'mysql', 'mariadb' => 'DATETIME DEFAULT CURRENT_TIMESTAMP',
            'pgsql', 'postgres', 'postgresql' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP',
            default => 'TEXT DEFAULT (datetime(\'now\'))',
        };
    }

    protected static function autoIncrementPK(): string
    {
        try {
            $driver = Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME);
        } catch (\Throwable) {
            $driver = 'sqlite';
        }
        return match ($driver) {
            'mysql', 'mariadb' => 'id INT AUTO_INCREMENT PRIMARY KEY',
            'pgsql', 'postgres', 'postgresql' => 'id SERIAL PRIMARY KEY',
            default => 'id INTEGER PRIMARY KEY AUTOINCREMENT',
        };
    }

    /** @return array{ai:string, dt:string, ti:string} */
    protected static function dbDialect(): array
    {
        try {
            $driver = Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME);
        } catch (\Throwable) {
            $driver = 'sqlite';
        }
        return match ($driver) {
            'mysql', 'mariadb' => ['ai' => 'INT AUTO_INCREMENT PRIMARY KEY', 'dt' => 'DATETIME', 'ti' => 'TINYINT'],
            'pgsql', 'postgres', 'postgresql' => ['ai' => 'SERIAL PRIMARY KEY', 'dt' => 'TIMESTAMP', 'ti' => 'SMALLINT'],
            default => ['ai' => 'INTEGER PRIMARY KEY AUTOINCREMENT', 'dt' => 'TEXT', 'ti' => 'INTEGER'], // sqlite
        };
    }

    private ?App $cachedApp = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->basePath = dirname(__DIR__);
        // Reset tables created flag for new test class (each class uses its own DB file)
        self::$tablesCreated = false;
        self::$dbDriver = '';
        $this->cachedApp = null;
        Lang::setLocale('en');

        $rateDir = $this->basePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'rate_limit';
        if (is_dir($rateDir)) {
            foreach (glob($rateDir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $f) {
                @unlink($f);
            }
        }

        // Roll back any transaction left over from the previous test before
        // touching the per-class DB config (this must happen FIRST: once we
        // reconfigure below, an eager connection would pin the per-class
        // sqlite file and break test classes that unlink their own DB file).
        self::resetTransaction();

        // Configure the per-class SQLite test database for EVERY test, not
        // only those that boot the full app. Repository/Service tests hit the
        // DB directly without calling createApp(); without this, the first
        // such test in a class fails with "Database connection 'default' is
        // not configured" (and on CI the default config points at a
        // non-existent file, surfacing as a readonly-database error).
        // purgeAll() also releases file handles so per-class DB files can be
        // removed between runs.
        $tempDb = $this->basePath . '/storage/tests/' . str_replace('\\', '_', static::class) . '.db';
        $dir = dirname($tempDb);
        if (!is_dir($dir)) { mkdir($dir, 0775, true); }
        \Siro\Core\Database::purgeAll();
        \Siro\Core\Database::configure([
            'driver' => 'sqlite',
            'host' => '127.0.0.1',
            'port' => 0,
            'database' => $tempDb,
            'username' => '',
            'password' => '',
            'charset' => 'utf8',
        ]);
    }

    protected function tearDown(): void
    {
        self::rollbackTransaction();
        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        // Release any open PDO handles first so the per-class DB file is not
        // locked (Windows) and can actually be removed.
        \Siro\Core\Database::purgeAll();
        $dbFile = dirname(__DIR__) . '/storage/tests/' . str_replace('\\', '_', static::class) . '.db';
        if (is_file($dbFile)) { @unlink($dbFile); }
    }

    protected static function resetTransaction(): void
    {
        try {
            $pdo = Database::connection();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
                $pdo->beginTransaction();
            }
        } catch (\Throwable) {
        }
    }

    protected static function rollbackTransaction(): void
    {
        try {
            $pdo = Database::connection();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } catch (\Throwable) {
        }
    }

    protected static function ensureTablesCreated(): void
    {
        if (self::$tablesCreated) {
            return;
        }
        self::$tablesCreated = true;

        $migrationsDir = dirname(__DIR__) . '/database/migrations';
        if (!is_dir($migrationsDir)) {
            return;
        }

        // Detect driver — skip SQLite file deletion for MySQL/MariaDB
        try {
            $pdo = Database::connection();
            self::$dbDriver = (string) $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        } catch (\Throwable) {
            return;
        }

        // Build driver-specific SQL helpers
        $ai = 'INT AUTO_INCREMENT';        // auto_increment syntax
        $dt = 'DATETIME';                  // datetime type
        $ti = 'TINYINT';                   // tinyint type
        $ts = 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP'; // created_at default
        $insertMig = 'INSERT IGNORE INTO migrations (migration, batch) VALUES (:m, :b)';
        $quote = '`';                      // identifier quote char

        // Driver-specific SQL syntax
        if (in_array(self::$dbDriver, ['pgsql', 'postgres', 'postgresql'], true)) {
            $ai = 'SERIAL'; $dt = 'TIMESTAMP'; $ti = 'SMALLINT';
            $ts = 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP';
            $insertMig = 'INSERT INTO migrations (migration, batch) VALUES (:m, :b) ON CONFLICT (migration) DO NOTHING';
            $quote = '"';
        } elseif (in_array(self::$dbDriver, ['mysql', 'mariadb'], true)) {
            $ai = 'INT AUTO_INCREMENT'; $dt = 'DATETIME'; $ti = 'TINYINT';
            $ts = 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP';
            $insertMig = 'INSERT IGNORE INTO migrations (migration, batch) VALUES (:m, :b)';
            $quote = '`';
        } else {
            // SQLite
            $ai = 'INTEGER PRIMARY KEY AUTOINCREMENT'; $dt = 'TEXT'; $ti = 'INTEGER';
            $ts = 'TEXT DEFAULT (datetime(\'now\'))';
            $insertMig = 'INSERT OR IGNORE INTO migrations (migration, batch) VALUES (:m, :b)';
            $quote = '"';
        }

        $q = $quote; // shorthand

        // Create migrations table
        $migId = self::$dbDriver === 'sqlite' ? 'id INTEGER PRIMARY KEY AUTOINCREMENT' : 'id INT AUTO_INCREMENT PRIMARY KEY';
        $pdo->exec("CREATE TABLE IF NOT EXISTS migrations (
            $migId,
            migration VARCHAR(255) NOT NULL UNIQUE,
            batch INT NOT NULL DEFAULT 1,
            created_at $ts
        )");

        // Create users table
        $idCol = self::$dbDriver === 'sqlite' ? 'id INTEGER PRIMARY KEY AUTOINCREMENT' : "id $ai PRIMARY KEY";
        $pdo->exec("CREATE TABLE IF NOT EXISTS users (
            $idCol,
            name VARCHAR(255) NOT NULL DEFAULT '',
            email VARCHAR(255) NOT NULL UNIQUE,
            password VARCHAR(255) NOT NULL DEFAULT '',
            status $ti DEFAULT 1,
            token_version INT DEFAULT 1,
            role VARCHAR(50) DEFAULT 'user',
            verification_token VARCHAR(255) NULL,
            email_verified_at $dt NULL,
            password_reset_token VARCHAR(255) NULL,
            password_reset_expires_at $dt NULL,
            login_attempts INT DEFAULT 0,
            locked_until $dt NULL,
            created_at $dt,
            updated_at $dt,
            deleted_at $dt NULL
        )");

        // Create refresh_tokens table
        $pdo->exec("CREATE TABLE IF NOT EXISTS refresh_tokens (
            $idCol,
            user_id INT NOT NULL,
            jti VARCHAR(255),
            revoked SMALLINT DEFAULT 0,
            expires_at $dt,
            created_at $dt DEFAULT CURRENT_TIMESTAMP
        )");

        // jobs and failed_jobs tables are created by migration

        // Record migration so system doesn't try to run them
        $existing = $pdo->query("SELECT migration FROM {$q}migrations{$q}")->fetchAll(\PDO::FETCH_COLUMN);
        $existingMigrations = array_flip($existing ?: []);

        $files = glob($migrationsDir . '/*.php') ?: [];
        sort($files);
        foreach ($files as $file) {
            $name = basename($file);
            if (!isset($existingMigrations[$name])) {
                try {
                    $migration = require $file;
                    if (is_object($migration) && method_exists($migration, 'up')) {
                        $migration->up();
                    }
                    $pdo->prepare($insertMig)->execute(['m' => $name, 'b' => 1]);
                } catch (\Throwable $e) {
                    // Migration failed — do NOT record it so it can be retried
                    error_log(sprintf(
                        '[SiroPHP Test] Migration "%s" failed: %s in %s:%d',
                        $name,
                        $e->getMessage(),
                        $e->getFile(),
                        $e->getLine()
                    ));
                }
            }
        }

        // Start transaction for test isolation (MySQL only; SQLite DDL is transactional)
        if (self::$dbDriver !== 'sqlite') {
            try {
                if (!$pdo->inTransaction()) {
                    $pdo->beginTransaction();
                }
            } catch (\Throwable) {
            }
        }
    }

    protected function createApp(): App
    {
        Router::setMiddlewareAliases([
            'auth' => \App\Middleware\AuthMiddleware::class,
            'throttle' => \Siro\Core\Middleware\ThrottleMiddleware::class,
            'cors' => \Siro\Core\Middleware\CorsMiddleware::class,
            'json' => \Siro\Core\Middleware\JsonMiddleware::class,
        ]);

        $app = new App($this->basePath);
        $app->boot();
        // Override to SQLite temp file for test speed + cross-request data sharing
        \Siro\Core\Database::purgeAll();
        $tempDb = $this->basePath . '/storage/tests/' . str_replace('\\', '_', static::class) . '.db';
        $dir = dirname($tempDb);
        if (!is_dir($dir)) { mkdir($dir, 0775, true); }
        \Siro\Core\Database::configure([
            'driver' => 'sqlite',
            'host' => '127.0.0.1',
            'port' => 0,
            'database' => $tempDb,
            'username' => '',
            'password' => '',
            'charset' => 'utf8',
        ]);
        $_ENV['THROTTLE_FALLBACK'] = 'disabled';
        putenv('THROTTLE_FALLBACK=disabled');
        $app->loadRoutes($this->basePath . '/routes/api.php');

        self::ensureTablesCreated();

        return $app;
    }

    protected function dispatch(App $app, string $method, string $path, array $body = [], array $headers = []): Response
    {
        $queryParams = [];
        $pathParts = explode('?', $path, 2);
        $cleanPath = $pathParts[0];
        if (isset($pathParts[1])) {
            parse_str($pathParts[1], $queryParams);
        }
        $request = new Request($method, $cleanPath, $queryParams, $headers, $body, '127.0.0.1');
        // Parity with the HTTP runtime (public/index.php): a PHP warning
        // raised inside dispatch (e.g. Model's fillable-discard warning)
        // becomes a 500 there. Without the same handler here, tests
        // dispatched in-process would report the success status the real
        // HTTP path never returns (false-green, P0-1).
        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            if (!(error_reporting() & $severity)) {
                return false;
            }
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            return $app->router->dispatch($request);
        } catch (ValidationException $e) {
            return $e->toResponse();
        } catch (\ErrorException $e) {
            return Response::error('Internal Server Error', 500);
        } finally {
            restore_error_handler();
        }
    }

    protected function responseJson(Response $response): array
    {
        ob_start();
        $response->send();
        $output = strval(ob_get_clean());
        $decoded = json_decode($output, true);
        return $decoded;
    }

    /** @return array<string, string> */
    protected function authenticate(?App $app = null): array
    {
        $app ??= $this->createApp();
        $email = 'auth-' . uniqid() . '@test.com';

        $register = $this->dispatch($app, 'POST', '/api/auth/register', [
            'name' => 'Test Auth User',
            'email' => $email,
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);

        $this->assertContains($register->statusCode(), [200, 201], 'Failed to register auth test user.');

        $login = $this->dispatch($app, 'POST', '/api/auth/login', [
            'email' => $email,
            'password' => 'secret123',
        ]);

        $this->assertSame(200, $login->statusCode(), 'Failed to login auth test user.');
        $loginJson = $this->responseJson($login);
        $loginData = $loginJson['data'] ?? [];
        $token = $loginData['token'] ?? '';
        $this->assertNotSame('', $token, 'Auth token missing from login response.');

        return [
            'authorization' => 'Bearer ' . $token,
            'content-type' => 'application/json',
        ];
    }

    /**
     * Register a user with a DETERMINISTIC role and return its auth headers,
     * id and email.
     *
     * Why this exists: UserService makes the FIRST registered user in a
     * (per-class) database an admin. A test that registers one user and
     * assumes it is a plain user is therefore order-dependent — in
     * defects-first order it runs first, its user IS the admin, and a
     * forbidden-action assertion sees 200/201 instead of 403 (and a
     * hardcoded resource id 1 may not exist yet, giving 404 instead).
     * Forcing the role via SQL after registration (the same trick the
     * per-class auth() helpers already use for admins) makes the test
     * pass in ANY execution order.
     *
     * @return array{headers: array<string,string>, id: int, email: string}
     */
    protected function registerUser(string $prefix, string $role = Role::USER): array
    {
        $app = $this->createApp();
        $email = $prefix . uniqid() . '@test.com';

        $register = $this->dispatch($app, 'POST', '/api/auth/register', [
            'name' => 'Test User',
            'email' => $email,
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);
        $registerJson = $this->responseJson($register);
        $data = $registerJson['data'] ?? null;
        $this->assertIsArray($data, 'Register response has no data object.');
        $user = $data['user'] ?? null;
        $this->assertIsArray($user, 'Register response has no user object.');
        $id = $user['id'] ?? 0;
        $this->assertIsInt($id, 'Register response has no integer user id.');
        $this->assertGreaterThan(0, $id, 'Failed to register test user.');

        Database::execute('UPDATE users SET role = ? WHERE email = ?', [$role, $email]);

        $login = $this->dispatch($app, 'POST', '/api/auth/login', [
            'email' => $email,
            'password' => 'secret123',
        ]);
        $loginJson = $this->responseJson($login);
        $token = $loginJson['data']['token'] ?? '';
        $this->assertNotSame('', $token, 'Auth token missing from login response.');

        return [
            'headers' => [
                'authorization' => 'Bearer ' . $token,
                'content-type' => 'application/json',
            ],
            'id' => $id,
            'email' => $email,
        ];
    }

    protected function get(string $path, array $headers = []): TestResponse
    {
        if ($this->cachedApp === null) { $this->cachedApp = $this->createApp(); }
        return new TestResponse($this->dispatch($this->cachedApp, 'GET', $path, [], $headers));
    }

    protected function post(string $path, array $body = [], array $headers = []): TestResponse
    {
        if ($this->cachedApp === null) { $this->cachedApp = $this->createApp(); }
        return new TestResponse($this->dispatch($this->cachedApp, 'POST', $path, $body, $headers));
    }

    protected function put(string $path, array $body = [], array $headers = []): TestResponse
    {
        if ($this->cachedApp === null) { $this->cachedApp = $this->createApp(); }
        return new TestResponse($this->dispatch($this->cachedApp, 'PUT', $path, $body, $headers));
    }

    protected function delete(string $path, array $headers = []): TestResponse
    {
        if ($this->cachedApp === null) { $this->cachedApp = $this->createApp(); }
        return new TestResponse($this->dispatch($this->cachedApp, 'DELETE', $path, [], $headers));
    }

    protected function assertDatabaseHas(string $table, array $conditions, ?string $connection = null): void
    {
        $driver = Database::connection($connection)->getAttribute(\PDO::ATTR_DRIVER_NAME);

        $wheres = [];
        $bindings = [];
        foreach ($conditions as $col => $val) {
            $wheres[] = "$col = :$col";
            $bindings[":$col"] = $val;
        }
        $sql = 'SELECT COUNT(*) FROM ' . ($driver === 'pgsql' ? '"' . $table . '"' : '`' . $table . '`') . ' WHERE ' . implode(' AND ', $wheres);
        $stmt = Database::connection($connection)->prepare($sql);
        $stmt->execute($bindings);
        $count = (int) $stmt->fetchColumn();

        $this->assertGreaterThan(
            0,
            $count,
            sprintf('Failed asserting that table [%s] has row matching %s.', $table, json_encode($conditions, JSON_UNESCAPED_UNICODE))
        );
    }

    protected function assertDatabaseMissing(string $table, array $conditions, ?string $connection = null): void
    {
        $driver = Database::connection($connection)->getAttribute(\PDO::ATTR_DRIVER_NAME);

        $wheres = [];
        $bindings = [];
        foreach ($conditions as $col => $val) {
            $wheres[] = "$col = :$col";
            $bindings[":$col"] = $val;
        }
        $sql = 'SELECT COUNT(*) FROM ' . ($driver === 'pgsql' ? '"' . $table . '"' : '`' . $table . '`') . ' WHERE ' . implode(' AND ', $wheres);
        $stmt = Database::connection($connection)->prepare($sql);
        $stmt->execute($bindings);
        $count = (int) $stmt->fetchColumn();

        $this->assertEquals(0, $count, sprintf('Failed asserting that table [%s] does not have row matching %s.', $table, json_encode($conditions, JSON_UNESCAPED_UNICODE)));
    }
}

final class TestResponse
{
    private Response $response;
    private ?array $parsedBody = null;

    public function __construct(Response $response)
    {
        $this->response = $response;
    }

    public function assertStatus(int $status): self
    {
        \PHPUnit\Framework\Assert::assertEquals($status, $this->response->statusCode(), "Expected status {$status}, got {$this->response->statusCode()}.");
        return $this;
    }

    public function assertOk(): self { return $this->assertStatus(200); }
    public function assertCreated(): self { return $this->assertStatus(201); }
    public function assertNoContent(): self { return $this->assertStatus(204); }
    public function assertUnauthorized(): self { return $this->assertStatus(401); }
    public function assertForbidden(): self { return $this->assertStatus(403); }
    public function assertNotFound(): self { return $this->assertStatus(404); }
    public function assertValidationError(): self { return $this->assertStatus(422); }
    public function assertServerError(): self { return $this->assertStatus(500); }

    public function assertJson(array $expected): self
    {
        $body = $this->json();
        foreach ($expected as $key => $value) {
            \PHPUnit\Framework\Assert::assertArrayHasKey($key, $body, "Response missing key '{$key}'.");
            \PHPUnit\Framework\Assert::assertEquals($value, $body[$key], "Key '{$key}' mismatch.");
        }
        return $this;
    }

    public function assertJsonPath(string $path, mixed $expected): self
    {
        $keys = explode('.', $path);
        $value = $this->json();
        foreach ($keys as $key) {
            \PHPUnit\Framework\Assert::assertIsArray($value, "Path '{$path}' not found.");
            \PHPUnit\Framework\Assert::assertArrayHasKey($key, $value, "Key '{$key}' not found in path '{$path}'.");
            $value = $value[$key];
        }
        \PHPUnit\Framework\Assert::assertEquals($expected, $value, "Path '{$path}' mismatch.");
        return $this;
    }

    public function assertHeader(string $name, string $value): self
    {
        \PHPUnit\Framework\Assert::assertContains("{$name}: {$value}", $this->response->getHeaders());
        return $this;
    }

    public function json(): array
    {
        if ($this->parsedBody === null) {
            ob_start();
            $this->response->send();
            $output = ob_get_clean();
            $decoded = json_decode(strval($output), true);
            $this->parsedBody = is_array($decoded) ? $decoded : [];
        }
        return $this->parsedBody;
    }

    public function status(): int
    {
        return $this->response->statusCode();
    }
}
