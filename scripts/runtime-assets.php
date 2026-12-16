<?php
declare(strict_types=1);

// Runs before the kernel. Plugin assets always go through the plugin registry.
function static_asset_path(string $path, bool $apcu): ?string
{
    $root = (string)realpath(__DIR__.'/..');
    if ($path === '/assets/index.svg' || preg_match('~^/assets/(?:css|js)/[A-Za-z0-9][A-Za-z0-9._-]*\.(?:css|js)$~D', $path)) {
        return $root.$path;
    }
    if (!preg_match('~^/theme-assets/([a-z][a-z0-9_-]{1,31})/([A-Za-z0-9][A-Za-z0-9._-]*\.(?:css|js))$~D', $path, $match)) return null;
    [, $theme, $asset] = $match;
    $dir = $root.'/templates/'.$theme;
    $base = realpath($dir);
    if ($base === false || !is_dir($base) || is_link($dir) || is_link(dirname($dir))) return null;
    $file = $base.'/theme.json';
    $stat = @stat($file);
    if (!$stat || $stat['size'] > 2097152 || !is_file($file)) return null;
    $key = 'theme-manifest:v2:'.hash('sha256', $file).':'.$stat['mtime'].':'.$stat['ctime'].':'.$stat['size'];
    $declared = $apcu ? apcu_fetch($key) : false;
    if (!is_array($declared)) {
        $raw = @file_get_contents($file, false, null, 0, 2097153);
        if (!is_string($raw) || strlen($raw) > 2097152) return null;
        $manifest = json_decode($raw, true, 32);
        if (($manifest['name'] ?? null) !== $theme || !is_array($manifest['assets'] ?? null)) return null;
        $declared = array_column($manifest['assets'], 'path');
        if ($apcu) apcu_store($key, $declared, 86400);
    }
    if (!in_array($asset, $declared, true)) return null;
    $real = realpath($base.'/assets/'.$asset);
    return $real !== false && str_starts_with($real, $base.DIRECTORY_SEPARATOR) ? $real : null;
}

function serve_static_asset(string $path, string $method): void
{
    $apcu = function_exists('apcu_fetch') && apcu_enabled();
    $file = static_asset_path($path, $apcu);
    if ($file === null || !is_file($file)) return;
    $stat = @stat($file);
    if (!$stat) return;
    $mtime = $stat['mtime'];
    $key = 'asset-etag:v2:'.hash('sha256', $file).':'.$mtime.':'.$stat['ctime'].':'.$stat['size'];
    $version = $apcu ? apcu_fetch($key) : false;
    $body = null;
    if (!is_string($version) || !preg_match('/^[0-9a-f]{12}$/D', $version)) {
        // Hash and send the same bytes for small files without APCu.
        if ($stat['size'] <= 2097152 && $method === 'GET') {
            $body = @file_get_contents($file, false, null, 0, 2097153);
            if (!is_string($body) || strlen($body) > 2097152) return;
            $hash = hash('sha256', $body);
        } else {
            $hash = @hash_file('sha256', $file);
            if ($hash === false) return;
        }
        $version = substr($hash, 0, 12);
        if ($apcu) apcu_store($key, $version, 86400);
    }
    $etag = '"'.$version.'"';
    header('Cache-Control: '.(($_GET['v'] ?? null) === $version ? 'public, max-age=31536000, immutable' : 'public, max-age=0, must-revalidate'));
    header('ETag: '.$etag);
    header('Last-Modified: '.gmdate('D, d M Y H:i:s', $mtime).' GMT');
    if (isset($_SERVER['HTTP_IF_NONE_MATCH'])) {
        $unchanged = request_etag_matches($etag);
    } else {
        $since = strtotime((string)($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? ''));
        $unchanged = $since !== false && $since >= $mtime;
    }
    if ($unchanged) {
        http_response_code(304);
        exit;
    }
    $type = match (pathinfo($path, PATHINFO_EXTENSION)) {
        'css' => 'text/css; charset=utf-8',
        'js' => 'application/javascript; charset=utf-8',
        'svg' => 'image/svg+xml',
    };
    header('Content-Type: '.$type);
    if ($body !== null) echo $body;
    elseif ($method !== 'HEAD') readfile($file);
    exit;
}
