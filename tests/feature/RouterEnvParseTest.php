<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * Router script .env parsing (DX dogfood F2).
 *
 * `public/router.php` loads `.env` early for CORS. The old naive parse
 * putenv()'d raw values including inline comments
 * (`DB_CONNECTION=sqlite   # Database engine: ...`), and because real
 * env wins in `Env::load()`, the framework then saw the polluted value
 * — `php siro serve` returned 500 on every DB-touching route while the
 * CLI worked fine.
 *
 * This test boots a real `php -S` against a throwaway project holding a
 * copy of the real router.php, a fixture `.env` with inline comments
 * and quoted values, and a stub index.php that echoes the environment
 * the router produced.
 */
final class RouterEnvParseTest extends TestCase
{
    private const PORT = 8108;

    private static mixed $server = null;

    private static string $projectDir = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (!extension_loaded('curl')) {
            self::markTestSkipped('ext-curl is required for the router env-parse test.');
        }

        $probe = @fsockopen('127.0.0.1', self::PORT);
        if (is_resource($probe)) {
            fclose($probe);
            self::markTestSkipped('Port ' . self::PORT . ' is busy; cannot boot router test server.');
        }

        $base = dirname(__DIR__, 2);
        self::$projectDir = sys_get_temp_dir() . '/siro-router-env-test';
        self::removeDir(self::$projectDir);
        mkdir(self::$projectDir . '/public', 0777, true);
        // The real router script under test.
        copy($base . '/public/router.php', self::$projectDir . '/public/router.php');
        file_put_contents(
            self::$projectDir . '/.env',
            "# fixture env\n"
            . "DB_CONNECTION=sqlite                                             # Database engine: mysql, sqlite\n"
            . "APP_NAME=\"Siro API\"                                              # Application name\n"
            . "QUOTED_HASH=\"a # b\"   # comment after a quoted hash\n"
            . "SINGLE_QUOTED='x # y'   # single quotes keep the hash too\n"
            . "UNQUOTED_HASH=pass#word\n"
            . "EMPTY_VALUE=   # nothing here\n"
            . "CORS_ALLOWED_ORIGINS=https://example.test   # origins\n"
        );
        // Stub app entry point: echoes what the router put in the env.
        file_put_contents(
            self::$projectDir . '/public/index.php',
            '<?php header("Content-Type: application/json"); echo json_encode(['
            . '"DB_CONNECTION" => getenv("DB_CONNECTION"),'
            . '"APP_NAME" => getenv("APP_NAME"),'
            . '"QUOTED_HASH" => getenv("QUOTED_HASH"),'
            . '"SINGLE_QUOTED" => getenv("SINGLE_QUOTED"),'
            . '"UNQUOTED_HASH" => getenv("UNQUOTED_HASH"),'
            . '"EMPTY_VALUE" => getenv("EMPTY_VALUE"),'
            . ']);'
        );

        $nul = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $descriptors = [0 => ['file', $nul, 'r'], 1 => ['file', $nul, 'w'], 2 => ['file', $nul, 'w']];
        // DB_CONNECTION etc. must not leak in from the test process env:
        // the router (correctly) lets real env win, which would mask the
        // .env parsing under test.
        $env = getenv();
        foreach (['DB_CONNECTION', 'APP_NAME', 'QUOTED_HASH', 'SINGLE_QUOTED', 'UNQUOTED_HASH', 'EMPTY_VALUE', 'CORS_ALLOWED_ORIGINS'] as $key) {
            unset($env[$key]);
        }
        $pipes = null;
        $proc = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::PORT, '-t', self::$projectDir . '/public', self::$projectDir . '/public/router.php'],
            $descriptors,
            $pipes,
            self::$projectDir,
            $env
        );
        if (!is_resource($proc)) {
            self::markTestSkipped('Could not boot php -S.');
        }
        self::$server = $proc;

        $ready = false;
        for ($i = 0; $i < 40; $i++) {
            $status = proc_get_status($proc);
            if ($status['running'] === false) {
                break;
            }
            $sock = @fsockopen('127.0.0.1', self::PORT, $errno, $errstr, 1);
            if (is_resource($sock)) {
                fclose($sock);
                $ready = true;
                break;
            }
            usleep(250000);
        }
        if (!$ready) {
            self::markTestSkipped('Router test server did not become ready.');
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server, 9);
            proc_close(self::$server);
        }
        self::$server = null;
        self::removeDir(self::$projectDir);
        self::$projectDir = '';
        parent::tearDownAfterClass();
    }

    public function testInlineCommentsAreStripped(): void
    {
        $values = $this->fetchEnv();
        $this->assertSame('sqlite', $values['DB_CONNECTION'] ?? null);
        $this->assertSame('', $values['EMPTY_VALUE'] ?? null);
    }

    public function testQuotedValuesKeepTheirContent(): void
    {
        $values = $this->fetchEnv();
        $this->assertSame('Siro API', $values['APP_NAME'] ?? null);
        $this->assertSame('a # b', $values['QUOTED_HASH'] ?? null);
        $this->assertSame('x # y', $values['SINGLE_QUOTED'] ?? null);
    }

    public function testHashInsideUnquotedValueIsKept(): void
    {
        $values = $this->fetchEnv();
        $this->assertSame('pass#word', $values['UNQUOTED_HASH'] ?? null);
    }

    /** @return array<string, mixed> */
    private function fetchEnv(): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::PORT . '/api/anything');
        $this->assertNotFalse($ch);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $this->assertSame(200, $code, is_string($body) ? $body : '');
        $decoded = json_decode(is_string($body) ? $body : '', true);
        $this->assertIsArray($decoded);
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private static function removeDir(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        foreach (
            new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            ) as $entry
        ) {
            /** @var \SplFileInfo $entry */
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($dir);
    }
}
