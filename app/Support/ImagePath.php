<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Whitelist for stored image paths (F1).
 *
 * A post cover may only ever reference a file this application uploaded
 * into storage/public/posts (UploadedFile::store('posts') and the
 * Uploader's posts/YYYY/MM shape). Anything else — relative paths like
 * "storage/app/database.sqlite" or ".env", absolute paths, traversal,
 * external URLs — is rejected at write time (422) and ignored at delete
 * time, so a poisoned legacy row can never turn post deletion into
 * arbitrary file deletion.
 */
final class ImagePath
{
    /**
     * True only for `/storage/<dir>/[YYYY/MM/]<file>` values whose real
     * path exists and is confined to storage/public/<dir> (symlink and
     * sibling-prefix escapes refused).
     */
    public static function isStoredImage(mixed $value, string $dir): bool
    {
        return self::resolveStoredImage($value, $dir) !== null;
    }

    /** Absolute filesystem path for a whitelisted value, or null. */
    public static function resolveStoredImage(mixed $value, string $dir): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $pattern = '#^/storage/' . preg_quote($dir, '#')
            . '/(?:\d{4}/\d{2}/)?[A-Za-z0-9][A-Za-z0-9._-]*$#';
        if (preg_match($pattern, $value) !== 1 || str_contains($value, '..')) {
            return null;
        }
        $base = self::basePath();
        if ($base === null) {
            return null; // fail closed: no known project root, no file ops
        }
        $root = $base . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR
            . 'public' . DIRECTORY_SEPARATOR . $dir;
        $realRoot = realpath($root);
        if ($realRoot === false) {
            return null;
        }
        $relative = substr($value, strlen('/storage/' . $dir . '/'));
        $candidate = $root . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $real = realpath($candidate);
        if ($real === false || !is_file($real)) {
            return null;
        }
        if (!str_starts_with($real, $realRoot . DIRECTORY_SEPARATOR)) {
            return null;
        }
        return $candidate;
    }

    /**
     * Product covers / avatars may also be external https URLs (display
     * only — nothing ever deletes them) or an uploaded file under one of
     * the given storage dirs. Local paths outside the whitelist are
     * rejected so a future cleanup feature cannot re-arm F1.
     *
     * @param array<int, string> $dirs
     */
    public static function isAllowedCoverOrUrl(mixed $value, array $dirs): bool
    {
        if (!is_string($value) || $value === '') {
            return false;
        }
        if (str_starts_with($value, 'https://')) {
            return filter_var($value, FILTER_VALIDATE_URL) !== false;
        }
        foreach ($dirs as $dir) {
            if (self::isStoredImage($value, $dir)) {
                return true;
            }
        }
        return false;
    }

    private static function basePath(): ?string
    {
        if (defined('SIRO_BASE_PATH') && is_string(SIRO_BASE_PATH) && SIRO_BASE_PATH !== '') {
            return rtrim(SIRO_BASE_PATH, DIRECTORY_SEPARATOR);
        }
        if (defined('BASE_PATH') && is_string(BASE_PATH) && BASE_PATH !== '') {
            return rtrim(BASE_PATH, DIRECTORY_SEPARATOR);
        }
        return null;
    }
}
