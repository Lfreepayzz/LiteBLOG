<?php
declare(strict_types=1);

/**
 * Path and query rules shared by the pre-boot HTML mirror readers in index.php
 * and the framework-side writers. index.php runs this before the autoloader
 * exists, so the file must stay dependency-free.
 *
 * Only read-only query surfaces are mirrorable. Write surfaces (editors,
 * admin, login/register) always render live because a mirror could show a
 * stale CSRF form or a form pre-filled with outdated content.
 */
final class HtmlMirror
{
    private const MEMBER_TABS = ['overview', 'profile', 'security', 'notifications', 'bookmarks', 'blocks'];

    /**
     * Canonical query for a mirrorable GET: '' without a query string, a
     * sorted RFC 3986 string when every parameter is allowlisted, or null when
     * the request must render live.
     *
     * @param array<string, mixed> $query
     */
    public static function canonicalQuery(string $path, array $query): ?string
    {
        if ($query === []) return '';
        $allowed = match ($path) {
            '/search' => ['q'],
            '/me' => ['tab'],
            '/messages' => ['to'],
            default => null,
        };
        if ($allowed === null || array_diff(array_keys($query), $allowed) !== []) return null;
        $params = [];
        foreach ($allowed as $name) {
            $value = $query[$name] ?? null;
            if (!is_string($value)) return null;
            if ($name === 'q') {
                $value = trim($value);
                // The route enforces 60 characters after boot; 180 bytes is a
                // safe pre-boot ceiling for UTF-8 without requiring mbstring.
                if (strlen($value) > 180) return null;
            } elseif ($name === 'tab') {
                if (!in_array($value, self::MEMBER_TABS, true)) return null;
            } elseif (preg_match('/^[\p{L}\p{N}_.-]{1,64}$/u', $value) !== 1) {
                return null;
            }
            $params[$name] = $value;
        }
        ksort($params);
        return http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /** Mirror file key: one file per path (and allowlisted query) per scope. */
    public static function key(string $scope, string $path, string $canonicalQuery): string
    {
        return hash('sha256', $scope."\0".$path."\0".$canonicalQuery);
    }

    /** Per-path freshness override; 0 keeps the global mirror TTL. */
    public static function ttl(string $path): int
    {
        // Search ordering follows last_post_at, which replies change without
        // bumping the topic generation; bound it tighter than a normal page.
        return $path === '/search' ? 20 : 0;
    }

    /**
     * Global invalidation guard. Every local cache-version advance rotates it,
     * so a mirror whose guard hint still matches has seen no content write and
     * can skip its per-key version reads (one tiny read instead of one per
     * key). Mirrors are only served without Redis, which is also the only mode
     * where invalidate() writes these version files.
     */
    public static function guard(): string
    {
        $file = dirname(__DIR__).'/cache/mirror-guard';
        $value = @file_get_contents($file);
        if (is_string($value) && preg_match('/^[0-9a-f]{16}$/D', $value) === 1) return $value;
        // Self-initialize once so read-only sites still get the fast path. The
        // exclusive create can never overwrite a guard a concurrent write
        // rotated, which is what makes a stale hint impossible.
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

    /**
     * Serve a stored mirror when it is still valid, then exit; return when it
     * is not, so the caller falls through to a live render. Both scopes (public
     * pages and signed-in pages) only differ in label, cache-control source and
     * TTL bounds, so one reader keeps the guard/version/304 rules identical.
     *
     * @param list<string> $securityHeaders
     */
    public static function serve(
        string $file,
        string $label,
        bool $cacheControlFromMeta,
        int $defaultTtl,
        int $ttlCeil,
        array $securityHeaders
    ): void {
        $stream = @fopen($file, 'rb');
        if ($stream === false) return;
        $stat = fstat($stream);
        // Read the meta line for any plausibly prunable file: a document
        // mirror can declare a TTL beyond the page default (sitemap 600s).
        $line = ($stat['mtime'] ?? 0) > time() - 86400 ? fgets($stream, 8192) : false;
        $meta = is_string($line) && str_ends_with($line, "\n") ? json_decode($line, true) : null;
        $etag = is_array($meta) && is_string($meta['e'] ?? null) ? $meta['e'] : '';
        $versions = is_array($meta) && is_array($meta['v'] ?? null) ? $meta['v'] : [];
        $host = is_array($meta) && is_string($meta['h'] ?? null) ? $meta['h'] : '';
        $ttl = is_array($meta) && is_int($meta['t'] ?? null) ? max(1, min($ttlCeil, $meta['t'])) : $defaultTtl;
        $cacheControl = 'private, no-store';
        if ($cacheControlFromMeta) {
            $cacheControl = is_array($meta) && is_string($meta['c'] ?? null) ? $meta['c'] : '';
        }
        $contentType = is_array($meta) && is_string($meta['ct'] ?? null) && self::validContentType($meta['ct'])
            ? $meta['ct'] : 'text/html; charset=UTF-8';
        // A tampered meta line never reaches header(), and a guard hint match
        // still skips the per-key version reads below.
        if ($etag === '' || str_contains($etag, "\r") || str_contains($etag, "\n")
            || str_contains($cacheControl, "\r") || str_contains($cacheControl, "\n")
            || ($host !== '' && $host !== (string)($_SERVER['HTTP_HOST'] ?? ''))
            || (int)($stat['mtime'] ?? 0) <= time() - $ttl
            || !self::versionsMatch($file, $versions)) {
            fclose($stream);
            return;
        }
        header('Content-Type: '.$contentType);
        header('Cache-Control: '.$cacheControl);
        header('Vary: Cookie');
        header('ETag: '.$etag);
        header('X-LiteBBS-Page-Cache: '.$label);
        foreach ($securityHeaders as $header) header($header);
        $inm = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
        if ($inm !== '') {
            foreach (explode(',', $inm) as $candidate) {
                $candidate = trim($candidate);
                if ($candidate === '*' || $candidate === $etag || $candidate === 'W/'.$etag) {
                    header('X-LiteBBS-Page-Cache: '.$label.'-REVALIDATED');
                    http_response_code(304);
                    fclose($stream);
                    exit;
                }
            }
        }
        if ((string)($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') fpassthru($stream);
        fclose($stream);
        exit;
    }

    /** Guard against header injection from a tampered meta line. */
    public static function validContentType(string $value): bool
    {
        return preg_match('~^[A-Za-z0-9.+-]+/[A-Za-z0-9.+-]+(?:; charset=[A-Za-z0-9._-]+)?$~D', $value) === 1;
    }

    /**
     * Guard fast path, then the authoritative version files cache_versions()
     * reads. A match records the hint for the next request.
     *
     * @param array<mixed> $versions
     */
    private static function versionsMatch(string $file, array $versions): bool
    {
        if ($versions === []) return false;
        $guard = self::guard();
        if ($guard !== '' && $guard === self::guardHint($file)) return true;
        $dir = dirname(__DIR__).'/cache/version-';
        foreach ($versions as $key => $value) {
            if (!is_string($key) || !is_int($value)
                || max(1, (int)@file_get_contents($dir.hash('sha256', $key))) !== $value) {
                return false;
            }
        }
        if ($guard !== '') self::rememberGuard($file, $guard);
        return true;
    }

    /** Guard value recorded when the mirror content was last verified. */
    public static function guardHint(string $mirrorFile): string
    {
        $value = @file_get_contents($mirrorFile.'.g');
        return is_string($value) && preg_match('/^[0-9a-f]{16}$/D', $value) === 1 ? $value : '';
    }

    /**
     * Record the guard observed before a successful full version check. The
     * guard is read before the version files, so a bump that starts mid-check
     * still changes the guard afterwards and the hint keeps failing next time.
     */
    public static function rememberGuard(string $mirrorFile, string $guard): void
    {
        if (preg_match('/^[0-9a-f]{16}$/D', $guard) !== 1) return;
        @file_put_contents($mirrorFile.'.g', $guard);
    }

    /**
     * Rotate the guard after a version file was replaced, never before: a
     * hint written by a concurrent reader must observe the new version, not
     * just the guard. Written last, the guard flips only once the new version
     * is already on disk, so a matching hint proves the check saw it.
     */
    public static function bumpGuard(): void
    {
        $file = dirname(__DIR__).'/cache/mirror-guard';
        $temporary = $file.'.'.bin2hex(random_bytes(4)).'.tmp';
        if (@file_put_contents($temporary, bin2hex(random_bytes(8))) === false || !@rename($temporary, $file)) {
            @unlink($temporary);
        }
    }
}
