<?php
declare(strict_types=1);

// Shared by pre-boot responses and framework handlers.
function request_etag_matches(string $etag): bool
{
    if (!isset($_SERVER['HTTP_IF_NONE_MATCH'])) return false;
    foreach (explode(',', (string)$_SERVER['HTTP_IF_NONE_MATCH']) as $candidate) {
        $candidate = trim($candidate);
        if ($candidate === '*' || $candidate === $etag || $candidate === 'W/'.$etag) return true;
    }
    return false;
}

final class HtmlMirror
{
    private const MEMBER_TABS = ['overview', 'profile', 'security', 'notifications', 'bookmarks', 'blocks'];

    /** Return null for any query that must render live. */
    public static function canonicalQuery(string $path, array $query): ?string
    {
        if (!$query) return '';
        if (count($query) !== 1) return null;
        $key = match ($path) {
            '/search' => 'q',
            '/me' => 'tab',
            '/messages' => 'to',
            default => null,
        };
        if ($key === null || !is_string($value = $query[$key] ?? null)) return null;
        if ($key === 'q') {
            $value = trim($value);
            if (strlen($value) > 180) return null;
        } elseif ($key === 'tab') {
            if (!in_array($value, self::MEMBER_TABS, true)) return null;
        } elseif (preg_match('/^[\p{L}\p{N}_.-]{1,64}$/u', $value) !== 1) {
            return null;
        }
        return $key.'='.rawurlencode($value);
    }

    public static function key(string $scope, string $path, string $canonicalQuery): string
    {
        return hash('sha256', $scope."\0".$path."\0".$canonicalQuery);
    }

    public static function path(string $path, string $query, ?string $cookie = null): string
    {
        $prefix = $cookie === null ? 'mirror-v4-' : 'umirror-v1/'.hash('sha256', 'user-mirror:'.$cookie).'/';
        return __DIR__.'/../cache/'.$prefix.self::key('', $path, $query).'.html';
    }

    public static function ttl(string $path): int
    {
        // Search ordering follows last_post_at, which replies change without
        // bumping the topic generation; bound it tighter than a normal page.
        return $path === '/search' ? 20 : 0;
    }

    public static function guard(): string
    {
        $file = __DIR__.'/../cache/mirror-guard';
        $value = @file_get_contents($file);
        if (is_string($value) && preg_match('/^[0-9a-f]{16}$/D', $value) === 1) return $value;
        // Exclusive creation never overwrites a concurrent rotation.
        $handle = @fopen($file, 'x');
        if ($handle === false) {
            $value = @file_get_contents($file);
            return is_string($value) && preg_match('/^[0-9a-f]{16}$/D', $value) === 1 ? $value : '';
        }
        $value = bin2hex(random_bytes(8));
        fwrite($handle, $value);
        fclose($handle);
        return $value;
    }

    public static function publicTtl(): int
    {
        $ttl = getenv('LITEBBS_HTML_MIRROR_TTL');
        if ($ttl !== false) return max(0, min(120, (int)$ttl));
        $age = (int)getenv('LITEBBS_PAGE_MAX_AGE');
        return $age > 0 ? min(120, $age) : 120;
    }

    public static function serve(
        string $file,
        string $label,
        bool $cacheControlFromMeta,
        int $defaultTtl,
        int $ttlCeil
    ): void {
        $stream = @fopen($file, 'rb');
        if ($stream === false) return;
        $stat = fstat($stream);
        $line = fgets($stream, 8192);
        $meta = is_string($line) && str_ends_with($line, "\n") ? json_decode($line, true) : null;
        if (!is_array($meta) || !is_array($meta['v'] ?? null)) {
            fclose($stream);
            return;
        }
        $etag = $meta['e'] ?? null;
        $host = $meta['h'] ?? '';
        $ttl = is_int($meta['t'] ?? null) ? max(1, min($ttlCeil, $meta['t'])) : $defaultTtl;
        $cacheControl = $cacheControlFromMeta ? ($meta['c'] ?? '') : 'private, no-store';
        $contentType = $meta['ct'] ?? 'text/html; charset=UTF-8';
        if (!is_string($etag) || $etag === '' || strpbrk($etag, "\r\n\0") !== false
            || !is_string($cacheControl) || strpbrk($cacheControl, "\r\n\0") !== false
            || !is_string($contentType) || !self::validContentType($contentType)
            || ($host !== '' && $host !== (string)($_SERVER['HTTP_HOST'] ?? ''))
            || ($stat['mtime'] ?? 0) <= time() - $ttl
            || (isset($meta['until']) && (!is_int($meta['until']) || $meta['until'] <= time()))
            || !self::versionsMatch($file, $meta['v'], $meta['g'] ?? null)) {
            fclose($stream);
            return;
        }
        header('Content-Type: '.$contentType);
        header('Cache-Control: '.$cacheControl);
        header('Vary: Cookie');
        header('ETag: '.$etag);
        if (request_etag_matches($etag)) {
            header('X-LiteBBS-Page-Cache: '.$label.'-REVALIDATED');
            http_response_code(304);
        } else {
            header('X-LiteBBS-Page-Cache: '.$label);
            if (isset($stat['size']) && !ini_get('zlib.output_compression')) {
                header('Content-Length: '.($stat['size'] - strlen($line)));
            }
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') fpassthru($stream);
        }
        fclose($stream);
        exit;
    }

    /** Guard against header injection from a tampered meta line. */
    public static function validContentType(string $value): bool
    {
        return preg_match('~^[A-Za-z0-9.+-]+/[A-Za-z0-9.+-]+(?:; charset=[A-Za-z0-9._-]+)?$~D', $value) === 1;
    }

    /** Capture the guard before checking disk, never from request-local generations. */
    public static function verifiedGuard(array $versions): string
    {
        $guard = self::guard();
        return $guard !== '' && self::current($versions) ? $guard : '';
    }

    private static function current(array $versions): bool
    {
        $dir = __DIR__.'/../cache/version-';
        foreach ($versions as $key => $value) {
            if (!is_string($key) || !is_int($value)
                || max(1, (int)@file_get_contents($dir.hash('sha256', $key))) !== $value) {
                return false;
            }
        }
        return $versions !== [];
    }

    private static function versionsMatch(string $file, array $versions, mixed $hint): bool
    {
        if (!$versions) return false;
        $guard = self::guard();
        if ($guard !== '' && $guard === $hint) return true;
        // Unrelated writes rotate the guard. Bind the sidecar to these exact
        // generations so a concurrent replacement cannot reuse another check.
        $stamp = $guard.hash('sha256', serialize($versions));
        if ($guard !== '' && $stamp === @file_get_contents($file.'.g', false, null, 0, 81)) return true;
        if (!self::current($versions)) return false;
        if ($guard !== '') @file_put_contents($file.'.g', $stamp);
        return true;
    }

    private static function metadata(string $file): array
    {
        $raw = @file_get_contents($file, false, null, 0, 8192);
        $meta = json_decode(explode("\n", (string)$raw, 2)[0], true);
        return is_array($meta) ? $meta : [];
    }

    public static function guardHint(string $mirrorFile): string
    {
        $meta = self::metadata($mirrorFile);
        $hint = $meta['g'] ?? '';
        return is_string($hint) ? $hint : '';
    }

    public static function rememberGuard(string $mirrorFile, string $guard): void
    {
        $versions = self::metadata($mirrorFile)['v'] ?? null;
        if ($guard !== '' && is_array($versions) && $guard === self::verifiedGuard($versions)) {
            @file_put_contents($mirrorFile.'.g', $guard.hash('sha256', serialize($versions)));
        }
    }

    /** Rotate only after the new version file is visible. */
    public static function bumpGuard(): void
    {
        $file = __DIR__.'/../cache/mirror-guard';
        $temporary = $file.'.'.bin2hex(random_bytes(4)).'.tmp';
        if (@file_put_contents($temporary, bin2hex(random_bytes(8))) === false || !@rename($temporary, $file)) {
            @unlink($temporary);
        }
    }
}
