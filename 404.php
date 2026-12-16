<?php
declare(strict_types=1);

final class LiteBBSNotFound
{
    public const PAGE = 'page';
    public const ATTACHMENT = 'attachment';

    public static function message(string $kind): string
    {
        return match ($kind) {
            self::ATTACHMENT => '附件不存在或已删除',
            default => '页面不存在',
        };
    }
}

/** Central 404 response factory used by all application routes. */
function litebbs_not_found_response(string $kind = LiteBBSNotFound::PAGE): \LiteBBS\Framework\Response
{
    return litebbs_error_response(404, LiteBBSNotFound::message($kind));
}

/** Central HTTP error response factory shared by the entire application. */
function litebbs_error_response(int $status, string $message): \LiteBBS\Framework\Response
{
    if ($status < 400 || $status > 599) throw new InvalidArgumentException('Invalid error response status.');
    $level = ob_get_level();
    ob_start();
    try {
        page($status === 404 ? '页面不存在' : '请求失败', '<section class="message"><h1>'.e($message).'</h1><a href="/">返回首页</a></section>');
        return (new \LiteBBS\Framework\Response((string)ob_get_clean(), $status))->header('X-LiteBBS-Error', (string)$status);
    } finally {
        while (ob_get_level() > $level) ob_end_clean();
    }
}

/*
 * Anonymous 404 negative cache.
 *
 * A missing page currently costs a full framework boot, theme render and (for
 * topic URLs) a database lookup on every request. The rendered 404 body is
 * identical for every path, so store one shared body per content generation and
 * a tiny per-path marker with a short TTL. Any content or theme/plugin change
 * bumps a version, which changes the stamp and makes older entries unreachable.
 * Disable with LITEBBS_NEGATIVE_404_TTL=0.
 */
function litebbs_negative_404_ttl(): int
{
    $raw = getenv('LITEBBS_NEGATIVE_404_TTL');
    if ($raw === false || $raw === '') return 60;
    return max(0, min(300, (int)$raw));
}

function litebbs_negative_404_eligible(string $path, string $method): bool
{
    if (litebbs_negative_404_ttl() <= 0) return false;
    if (!in_array($method, ['GET', 'HEAD'], true)) return false;
    if ($_GET !== []) return false;
    if (isset($_COOKIE[session_name()]) || isset($_COOKIE['__Host-lbbs']) || isset($_COOKIE['lbbs'])) return false;
    if (preg_match('~^/(?:install|admin|assets|theme-assets|plugin-assets|api|extension-download|extension-draft)(?:/|$)~', $path)) return false;
    return is_file(__DIR__.'/database/install.lock');
}

/**
 * Self-contained content stamp so the negative cache can be checked before the
 * framework boots. Local version files are the authority here; with Redis the
 * stamp simply does not change between invalidations, so the short TTL bounds
 * staleness instead.
 */
function litebbs_negative_404_stamp(): string
{
    static $stamp = null;
    if ($stamp !== null) return $stamp;
    $configFile = __DIR__.'/database/config.php';
    $config = is_file($configFile) ? (require $configFile) : [];
    if (!is_array($config)) $config = [];
    $theme = (string)($config['theme'] ?? 'default');
    $cacheDir = __DIR__.'/cache';
    $versions = [];
    foreach (['topics','categories','extension-read-pages','plugins','theme-settings:'.$theme,'page-shell','settings','permalink'] as $key) {
        $versions[] = max(1, (int)@file_get_contents($cacheDir.'/version-'.hash('sha256', $key)));
    }
    return $stamp = substr(hash('sha256', implode("\0", [
        (string)($config['site'] ?? ''),
        (string)($config['url'] ?? ''),
        $theme,
        (string)($config['locale'] ?? 'zh-CN'),
        implode(':', array_map('strval', $versions)),
    ])), 0, 32);
}

function litebbs_negative_404_dir(): ?string
{
    $dir = __DIR__.'/cache/negative';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return null;
    return $dir;
}

function litebbs_negative_404_body_path(?string $dir, string $stamp, string $variant): ?string
{
    if ($dir === null || !preg_match('~^[0-9a-f]{16}$~', $variant)) return null;
    return $dir.'/b-'.$stamp.'-'.$variant.'.html';
}

/** Serve a cached 404 when this anonymous path was recently missing. */
function litebbs_negative_404_lookup(string $path, string $method): bool
{
    if (!litebbs_negative_404_eligible($path, $method)) return false;
    // Only the writer needs to create the directory.
    $dir = __DIR__.'/cache/negative';
    $marker = $dir.'/m-'.hash('sha256', $path).'.json';
    $raw = @file_get_contents($marker, false, null, 0, 512);
    if ($raw === false) return false;
    $meta = json_decode($raw, true);
    if (!is_array($meta) || !is_string($meta['s'] ?? null) || !is_int($meta['e'] ?? null) || $meta['e'] <= time()
        || !is_string($meta['v'] ?? null) || !preg_match('~^[0-9a-f]{16}$~', $meta['v'])) {
        if (is_file($marker)) @unlink($marker);
        return false;
    }
    $stamp = litebbs_negative_404_stamp();
    if (!hash_equals((string)$meta['s'], $stamp)) {
        @unlink($marker);
        return false;
    }
    $bodyFile = litebbs_negative_404_body_path($dir, $stamp, $meta['v']);
    $body = $bodyFile === null ? false : @file_get_contents($bodyFile);
    if (!is_string($body) || $body === '') {
        @unlink($marker);
        return false;
    }
    http_response_code(404);
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: private, no-store');
    header('X-LiteBBS-Page-Cache: NEGATIVE-404');
    header('Content-Length: '.strlen($body));
    $startedAt = defined('LITEBBS_REQUEST_STARTED_AT') ? (float)LITEBBS_REQUEST_STARTED_AT : microtime(true);
    header('Server-Timing: php;dur='.round(max(0.0, (microtime(true) - $startedAt) * 1000), 1).', cache;desc="negative-404"');
    if ($method !== 'HEAD') echo $body;
    return true;
}

/** Remember a rendered page 404 for a few seconds (anonymous GET only). */
function litebbs_negative_404_store(string $path, string $method, int $status, string $body, bool $coreGenerated = false): void
{
    $ttl = litebbs_negative_404_ttl();
    if ($ttl <= 0 || !$coreGenerated || $status !== 404 || $method !== 'GET' || $body === '') return;
    if (strlen($body) > 65536 || stripos(ltrim($body), '<!DOCTYPE html') !== 0) return;
    if (!str_contains($body, '页面不存在') || str_contains($body, '附件不存在')) return;
    if (!litebbs_negative_404_eligible($path, $method)) return;
    $dir = litebbs_negative_404_dir();
    if ($dir === null) return;
    $stamp = litebbs_negative_404_stamp();
    // Message text and route-specific asset tags differ between missing pages
    // (a missing topic says 主题不存在), so store one body per distinct render
    // instead of sharing the first one across every path.
    $body = str_replace(' aria-current="page"', '', $body);
    $variant = substr(hash('sha256', $body), 0, 16);
    $bodyFile = litebbs_negative_404_body_path($dir, $stamp, $variant);
    if ($bodyFile === null) return;
    if (!is_file($bodyFile)) {
        $tmp = $bodyFile.'.'.bin2hex(random_bytes(4)).'.tmp';
        if (@file_put_contents($tmp, $body) === false || !@rename($tmp, $bodyFile)) { @unlink($tmp); return; }
    } else {
        @touch($bodyFile);
    }
    $marker = $dir.'/m-'.hash('sha256', $path).'.json';
    $tmp = $marker.'.'.bin2hex(random_bytes(4)).'.tmp';
    $encoded = json_encode(['e'=>time() + $ttl, 's'=>$stamp, 'v'=>$variant], JSON_UNESCAPED_SLASHES);
    if (@file_put_contents($tmp, $encoded) === false || !@rename($tmp, $marker)) { @unlink($tmp); return; }
    // Keep marker growth bounded without an extra directory scan per request.
    if (random_int(1, 16) === 1) litebbs_negative_404_prune($dir);
}

function litebbs_negative_404_prune(string $dir, int $limit = 256): void
{
    $now = time();
    $seen = 0;
    $removed = 0;
    foreach (new DirectoryIterator($dir) as $file) {
        if ($seen >= $limit || $removed >= 128) break;
        if (!$file->isFile() || $file->isLink()) continue;
        if (!str_starts_with($file->getFilename(), 'm-')) continue;
        $seen++;
        if ($file->getMTime() > $now - 60) continue;
        if (@unlink($file->getPathname())) $removed++;
    }
}
