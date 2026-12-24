<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Tests\TestCase;
use Siro\Core\Database;

/**
 * F1 regression: post cover_image must never become an arbitrary file
 * deletion primitive. Attack values are refused at write time (422);
 * poisoned legacy rows delete the row only; a real uploaded cover
 * still deletes with its post.
 */
final class PostCoverSecurityF1Test extends TestCase
{
    /** @var array<int, string> */
    private array $canaries = [];

    protected function tearDown(): void
    {
        foreach ($this->canaries as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    /** @return array<string, string> */
    private function auth(): array
    {
        return $this->registerUser('f1-', \App\Role::ADMIN)['headers'];
    }

    /** @param array<string, string> $auth */
    private function createPost(array $auth): int
    {
        $resp = $this->dispatch($this->createApp(), 'POST', '/api/posts', [
            'title' => 'F1 Lab Post',
            'body' => 'F1 lab post body with enough content.',
            'locale' => 'en',
            'status' => 'published',
        ], $auth);
        $this->assertContains($resp->statusCode(), [200, 201]);
        $data = $this->responseJson($resp)['data'] ?? null;
        $this->assertIsArray($data);
        $id = $data['id'] ?? 0;
        $this->assertIsInt($id);
        $this->assertGreaterThan(0, $id);
        return $id;
    }

    private function canary(string $relative): string
    {
        $path = dirname(__DIR__, 2) . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, 'f1-canary');
        $this->canaries[] = $path;
        return $path;
    }

    private function dbCanary(): string
    {
        $path = dirname(__DIR__, 2) . '/storage/app/database.sqlite';
        if (!file_exists($path)) {
            return $this->canary('storage/app/database.sqlite');
        }
        return $path; // pre-existing file: assert survival, never clean up
    }

    /** @return array<string, array{string}> */
    public static function attackCovers(): array
    {
        return [
            'sqlite db' => ['storage/app/database.sqlite'],
            'env file' => ['.env'],
            'cgi index' => ['index.php'],
            'public index' => ['public/index.php'],
            'traversal' => ['../../.env'],
            'absolute' => ['/etc/passwd'],
            'backslash' => ['..\\..\\.env'],
            'external url' => ['https://example.com/cover.jpg'],
            'nonexistent upload' => ['/storage/posts/does-not-exist-f1.jpg'],
            'upload traversal' => ['/storage/posts/../../.env'],
            'other storage dir' => ['/storage/uploads/seed/x.jpg'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('attackCovers')]
    public function testUpdateRejectsAttackCover(string $cover): void
    {
        $auth = $this->auth();
        $id = $this->createPost($auth);
        $resp = $this->dispatch($this->createApp(), 'PUT', "/api/posts/{$id}", [
            'cover_image' => $cover,
        ], $auth);
        $this->assertSame(422, $resp->statusCode(), "cover '{$cover}' must be 422");
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('attackCovers')]
    public function testStoreRejectsAttackCover(string $cover): void
    {
        $auth = $this->auth();
        $resp = $this->dispatch($this->createApp(), 'POST', '/api/posts', [
            'title' => 'F1 Attack Post',
            'body' => 'F1 attack post body with enough content.',
            'locale' => 'en',
            'cover_image' => $cover,
        ], $auth);
        $this->assertSame(422, $resp->statusCode(), "cover '{$cover}' must be 422");
    }

    public function testValidUploadedCoverDeletesWithPost(): void
    {
        $auth = $this->auth();
        $name = 'f1-cover-' . bin2hex(random_bytes(4)) . '.jpg';
        $file = $this->canary('storage/public/posts/' . $name);
        $id = $this->createPost($auth);
        $put = $this->dispatch($this->createApp(), 'PUT', "/api/posts/{$id}", [
            'cover_image' => '/storage/posts/' . $name,
        ], $auth);
        $this->assertSame(200, $put->statusCode());
        $del = $this->dispatch($this->createApp(), 'DELETE', "/api/posts/{$id}", [], $auth);
        $this->assertSame(204, $del->statusCode());
        $this->assertFileDoesNotExist($file);
    }

    public function testReplacingCoverDeletesOldFile(): void
    {
        $auth = $this->auth();
        $old = $this->canary('storage/public/posts/f1-old-' . bin2hex(random_bytes(4)) . '.jpg');
        $new = $this->canary('storage/public/posts/f1-new-' . bin2hex(random_bytes(4)) . '.jpg');
        $id = $this->createPost($auth);
        $this->dispatch($this->createApp(), 'PUT', "/api/posts/{$id}", [
            'cover_image' => '/storage/posts/' . basename($old),
        ], $auth);
        $put = $this->dispatch($this->createApp(), 'PUT', "/api/posts/{$id}", [
            'cover_image' => '/storage/posts/' . basename($new),
        ], $auth);
        $this->assertSame(200, $put->statusCode());
        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($new);
    }

    /**
     * Legacy poisoned rows: deleting the post must delete the row only
     * — 204, and every canary survives. Exact F1 exploit shape.
     */
    public function testPoisonedLegacyRowDeletesRowOnly(): void
    {
        $auth = $this->auth();
        $cases = [
            '.env.f1-canary' => $this->canary('.env.f1-canary'),
            'storage/app/f1-canary.sqlite' => $this->canary('storage/app/f1-canary.sqlite'),
            'index.php' => dirname(__DIR__, 2) . '/public/index.php',
            'storage/app/database.sqlite' => $this->dbCanary(),
        ];
        foreach ($cases as $poison => $mustSurvive) {
            $id = $this->createPost($auth);
            Database::execute('UPDATE posts SET image = ? WHERE id = ?', [$poison, $id]);
            $del = $this->dispatch($this->createApp(), 'DELETE', "/api/posts/{$id}", [], $auth);
            $this->assertSame(204, $del->statusCode(), "poison '{$poison}' delete must be 204");
            $this->assertFileExists($mustSurvive, "poison '{$poison}' must not delete files");
            $row = Database::first('SELECT id FROM posts WHERE id = ?', [$id]);
            $this->assertEmpty($row, 'row must be deleted');
        }
    }

    public function testAvatarAttackPathRejected(): void
    {
        $auth = $this->auth();
        $resp = $this->dispatch($this->createApp(), 'PUT', '/api/profile', [
            'avatar' => 'storage/app/database.sqlite',
        ], $auth);
        $this->assertSame(422, $resp->statusCode());
    }

    public function testProductCoverAttackPathRejected(): void
    {
        $auth = $this->auth();
        $resp = $this->dispatch($this->createApp(), 'POST', '/api/products', [
            'name' => 'F1 Product',
            'price' => 10,
            'stock' => 1,
            'cover_image' => '.env',
        ], $auth);
        $this->assertSame(422, $resp->statusCode());
    }
}
