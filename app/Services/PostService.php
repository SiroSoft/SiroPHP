<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\PostRepository;
use App\Support\ImagePath;
use Siro\Core\Lang;
use Siro\Core\Logger;

/**
 * Post business logic layer.
 *
 * Handles file upload (image), locale filtering, and storage cleanup on delete.
 */
final class PostService extends AbstractService
{
    public function __construct(PostRepository $repo)
    {
        parent::__construct($repo);
    }

    /**
     * Get paginated posts with optional locale/user_id filter.
     *
     * @param array<array-key, mixed> $queryParams Query parameters (locale, user_id)
     * @return array{data: \Siro\Core\Model[], meta: array{page: int, per_page: int, total: int, last_page: int}}
     */
    public function getAll(array $queryParams = [], int $page = 1, int $perPage = 20): array
    {
        $filters = [];
        if (isset($queryParams['locale']) && $queryParams['locale'] !== '') {
            $locale = $queryParams['locale'];
            /** @var string $locale */
            $filters['locale'] = $locale;
        }
        $uid = $queryParams['user_id'] ?? 0;
        if (is_numeric($uid) && (int) $uid > 0) {
            $filters['user_id'] = (int) $uid;
        }

        return $this->repo->findAll($filters, $page, $perPage);
    }

    /**
     * Create a new post with optional image upload.
     *
     * @param array<string, mixed> $validated Validated post data (title, body, locale, status, user_id, image)
     * @param mixed $uploadedFile Optional uploaded file for cover image
     * @return \Siro\Core\Model Created post model
     */
    public function create(array $validated, mixed $uploadedFile = null): \Siro\Core\Model
    {
        $rawUid = $validated['user_id'] ?? 0;
        $data = [
            'title' => $validated['title'],
            'body' => $validated['body'],
            'locale' => $validated['locale'],
            'status' => $validated['status'] ?? 'draft',
            'user_id' => is_numeric($rawUid) ? (int) $rawUid : 0,
        ];

        if ($uploadedFile !== null) {
            /** @var \Siro\Core\UploadedFile $uploadedFile */
            $data['image'] = $uploadedFile->store('posts');
        } elseif (ImagePath::isStoredImage($validated['image'] ?? null, 'posts')) {
            // Pre-uploaded cover referenced by path (validated again here
            // so no caller can persist an arbitrary path — F1).
            $data['image'] = $validated['image'];
        }

        return $this->repo->store($data);
    }

    /**
     * Update a post; when the cover changes, remove the old file — but
     * only if it is a whitelisted upload under storage/public/posts.
     *
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): ?\Siro\Core\Model
    {
        if (
            array_key_exists('image', $data) && $data['image'] !== ''
            && !ImagePath::isStoredImage($data['image'], 'posts')
        ) {
            unset($data['image']); // never persist an arbitrary path (F1)
        }
        $existing = $this->repo->findById($id);
        // Copy the scalar now: the repository may return the same model
        // instance update() then mutates in place.
        $old = $existing?->toArray()['image'] ?? null;
        $updated = $this->repo->update($id, $data);
        if (
            $updated !== null && array_key_exists('image', $data)
            && is_string($old) && $old !== $data['image']
        ) {
            self::deleteCoverFile($old);
        }
        return $updated;
    }

    /**
     * Delete a post and its associated image. Returns true if deleted.
     *
     * The stored image value is untrusted (legacy rows may hold poisoned
     * paths such as ".env" or "storage/app/database.sqlite" — F1): only
     * a whitelisted /storage/posts/ upload is unlinked, everything else
     * is skipped, and a file-cleanup failure never blocks row deletion
     * or surfaces as a 500.
     */
    public function delete(int $id): bool
    {
        $post = $this->repo->findById($id);
        /** @var \Siro\Core\Model|null $post */
        if ($post === null) {
            return false;
        }
        $image = $post->toArray()['image'] ?? null;
        if (is_string($image) && $image !== '') {
            self::deleteCoverFile($image);
        }
        return $this->repo->destroy($id);
    }

    private static function deleteCoverFile(string $image): void
    {
        $path = ImagePath::resolveStoredImage($image, 'posts');
        if ($path === null) {
            return; // not a managed upload — never unlink it
        }
        try {
            if (is_file($path) || is_link($path)) {
                unlink($path);
            }
        } catch (\Throwable $e) {
            Logger::error('Post cover cleanup failed: ' . $e->getMessage());
        }
    }

    /** Get localized "not found" message. */
    public function notFoundMessage(): string
    {
        return Lang::get('messages.not_found', ['resource' => 'Post']);
    }
}
