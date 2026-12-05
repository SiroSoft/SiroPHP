<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * Router script static-file serving (P0-4).
 *
 * `public/router.php` is the `php -S` router for every request. Before the
 * fix it pushed everything into `index.php`, so the three URLs
 * `make:openapi --with-swagger` prints (`/docs.html`, `/docs`,
 * `/openapi.json`) all 404'd even though the files existed on disk.
 *
 * This test boots a real `php -S` against a throwaway docroot holding a
 * copy of the real router.php plus fixture static files and a stub
 * index.php, so it covers the router script itself — not the framework
 * Router class (see tests/unit/RouterTest.php for that). Skipped when
 * ext-curl is missing or the port is busy.
 */
final class RouterStaticFilesTest extends TestCase
{
    private const PORT = 8107;

    private const DOCS_HTML_MARKER = '<!-- docs.html fixture -->';
    private const DOCS_INDEX_MARKER = '<!-- docs/index.html fixture -->';
    private const OPENAPI_MARKER = '"openapi": "3.0.0-fixture"';
    private const APP_MARKER = 'APP_STUB_MARKER';

    private static mixed $server = null;

    private static string $docroot = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (!extension_loaded('curl')) {
            self::markTestSkipped('ext-curl is required for the router static-files test.');
        }

        $probe = @fsockopen('127.0.0.1', self::PORT);
        if (is_resource($probe)) {
            fclose($probe);
            self::markTestSkipped('Port ' . self::PORT . ' is busy; cannot boot router test server.');
        }

        $base = dirname(__DIR__, 2);
        self::$docroot = sys_get_temp_dir() . '/siro-router-static-test';
        self::removeDir(self::$docroot);
        mkdir(self::$docroot . '/docs', 0777, true);
        // The real router script under test.
        copy($base . '/public/router.php', self::$docroot . '/router.php');
        file_put_contents(self::$docroot . '/docs.html', '<!DOCTYPE html><html><body>' . self::DOCS_HTML_MARKER . '</body></html>');
        file_put_contents(self::$docroot . '/docs/index.html', '<!DOCTYPE html><html><body>' . self::DOCS_INDEX_MARKER . '</body></html>');
        file_put_contents(self::$docroot . '/openapi.json', '{"openapi": "3.0.0-fixture"}');
        // Stub app entry point: proves virtual paths still reach index.php.
        file_put_contents(self::$docroot . '/index.php', '<?php http_response_code(200); echo ' . var_export(self::APP_MARKER, true) . ';');

        $nul = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $descriptors = [0 => ['file', $nul, 'r'], 1 => ['file', $nul, 'w'], 2 => ['file', $nul, 'w']];
        // Array form: a shell-string command leaves an orphan php -S
        // behind on proc_terminate (the shell dies, the server does
        // not), holding the port and any inherited fds.
        $pipes = null;
        $proc = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::PORT, '-t', self::$docroot, self::$docroot . '/router.php'],
            $descriptors,
            $pipes,
            self::$docroot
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
        self::removeDir(self::$docroot);
        self::$docroot = '';
        parent::tearDownAfterClass();
    }

    public function testDocsHtmlIsServedAsStaticFile(): void
    {
        $res = self::get('/docs.html');
        $this->assertNotNull($res);
        $this->assertSame(200, $res['code']);
        $this->assertStringContainsString(self::DOCS_HTML_MARKER, $res['body']);
    }

    public function testOpenApiJsonIsServedAsStaticFile(): void
    {
        $res = self::get('/openapi.json');
        $this->assertNotNull($res);
        $this->assertSame(200, $res['code']);
        $this->assertStringContainsString(self::OPENAPI_MARKER, $res['body']);
    }

    public function testDocsDirectoryServesItsIndex(): void
    {
        $res = self::get('/docs');
        $this->assertNotNull($res);
        $this->assertSame(200, $res['code']);
        $this->assertStringContainsString(self::DOCS_INDEX_MARKER, $res['body']);

        $res = self::get('/docs/');
        $this->assertNotNull($res);
        $this->assertSame(200, $res['code']);
        $this->assertStringContainsString(self::DOCS_INDEX_MARKER, $res['body']);
    }

    public function testVirtualPathStillReachesIndexPhp(): void
    {
        $res = self::get('/api/widget');
        $this->assertNotNull($res);
        $this->assertSame(200, $res['code']);
        $this->assertSame(self::APP_MARKER, $res['body']);
    }

    public function testPhpSourceIsNeverServedAsStaticFile(): void
    {
        // /router.php must fall through to index.php (the app marker),
        // never leak the router's own source.
        $res = self::get('/router.php');
        $this->assertNotNull($res);
        $this->assertSame(200, $res['code']);
        $this->assertSame(self::APP_MARKER, $res['body']);
        $this->assertStringNotContainsString('Serve static files', $res['body']);
    }

    /**
     * @return array{code:int,body:string}|null
     */
    private static function get(string $path): ?array
    {
        $ch = curl_init('http://127.0.0.1:' . self::PORT . $path);
        if ($ch === false) {
            return null;
        }
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        $body = curl_exec($ch);
        if ($body === false) {
            curl_close($ch);
            return null;
        }
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['code' => $code, 'body' => (string) $body];
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            $path = $item->getPathname();
            if ($item->isDir()) {
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
