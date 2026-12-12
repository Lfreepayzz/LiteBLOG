<?php
declare(strict_types=1);

/**
 * APPLICATION ENTRY-POINT BOUNDARY FOR AI AND DEVELOPERS:
 * - Do not modify this file to add plugin or theme extension APIs.
 * - Add or change plugin extension APIs only in app/plugin.php.
 * - Add or change theme extension APIs only in app/template.php.
 * - Keep this file limited to bootstrap, fixed framework wiring, and dispatch;
 *   extensions must use the declared plugin and theme APIs instead.
 */

define('LITEBBS_REQUEST_STARTED_AT', (float)($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true)));
if (PHP_VERSION_ID < 80100) { http_response_code(500); exit('LiteBBS requires PHP 8.1 or newer.'); }

// Shared security headers. Declared before the static and HTML fast paths so
// every response — including ones that never boot the framework — carries the
// same policy set.
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (PHP_SAPI !== 'cli' && getenv('LITEBBS_HTTPS') === '1');
$securityHeaders = [
    "Content-Security-Policy: default-src 'self'; base-uri 'self'; object-src 'none'; frame-ancestors 'none'; form-action 'self'; style-src 'self'; script-src 'self'; connect-src 'self' https:; img-src 'self' data: blob: https:",
    'X-Frame-Options: DENY',
    'X-Content-Type-Options: nosniff',
    'Referrer-Policy: strict-origin-when-cross-origin',
    'Permissions-Policy: camera=(), microphone=(), geolocation=()',
    'Cross-Origin-Opener-Policy: same-origin',
];
if ($isHttps) $securityHeaders[] = 'Strict-Transport-Security: max-age=31536000; includeSubDomains';

// Static asset fast-path: serve core/theme assets straight from disk before
// the framework boots. Without this, every small CSS/JS request would load
// ~490 KB of framework PHP (kernel + core + plugin + template), which is the
// dominant cost on setups where the web server routes these URLs to PHP or
// OPcache is disabled.
// Plugin assets must go through extension_plugin_asset_response() so enabled
// state, manifest validity and asset declarations remain authoritative.
// Security: names are whitelisted by regex (no path separators); theme assets
// must be declared in theme.json and confined to their theme directory. Only
// GET/HEAD requests and static MIME types can use this path.
$uriPath = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if (!is_string($uriPath) || $uriPath === '') {
    $uriPath = '/';
}
$assetMethod = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
foreach ($securityHeaders as $header) header($header);
// Shared with the static fast path below: stat-keyed hashes are immutable for
// a given (path, mtime, size), so declaring something twice costs one lookup.
$apcuAvailable = function_exists('apcu_fetch') && apcu_enabled();
if ($assetMethod === 'GET' || $assetMethod === 'HEAD') {
    $root = __DIR__;
    $candidate = null;
    if (preg_match('~^/theme-assets/([a-z][a-z0-9_-]{1,31})/([A-Za-z0-9][A-Za-z0-9._-]*\.(?:css|js))$~', $uriPath, $m)) {
        // Theme CSS/JS is the largest asset on every page. Booting the whole
        // framework just to stream it costs ~25ms without OPcache, so validate
        // the declaration from theme.json and stream it here instead. The
        // manifest check keeps the "only declared assets" rule intact.
        $themeBase = $root.'/templates/'.$m[1];
        $realBase = realpath($themeBase);
        if ($realBase !== false && is_dir($realBase) && !is_link($themeBase) && !is_link(dirname($themeBase))) {
            $manifestFile = $realBase.'/theme.json';
            $manifest = null;
            $manifestStat = is_file($manifestFile) ? @stat($manifestFile) : false;
            if (is_array($manifestStat)) {
                $manifestKey = 'theme-manifest:v1:'.hash('sha256', $manifestFile).':'.$manifestStat['mtime'].':'.$manifestStat['size'];
                if ($apcuAvailable) {
                    $manifestHit = apcu_fetch($manifestKey);
                    if (is_array($manifestHit)) $manifest = $manifestHit;
                }
                if ($manifest === null) {
                    $manifestRaw = @file_get_contents($manifestFile, false, null, 0, 2097153);
                    $manifest = is_string($manifestRaw) && strlen($manifestRaw) <= 2097152 ? json_decode($manifestRaw, true, 32) : null;
                    if (is_array($manifest) && $apcuAvailable) apcu_store($manifestKey, $manifest, 86400);
                }
            }
            $declared = false;
            if (is_array($manifest) && ($manifest['name'] ?? null) === $m[1] && is_array($manifest['assets'] ?? null)) {
                foreach ($manifest['assets'] as $asset) {
                    if (is_array($asset) && ($asset['path'] ?? null) === $m[2]) { $declared = true; break; }
                }
            }
            if ($declared) {
                $try = $themeBase.'/assets/'.$m[2];
                $real = is_file($try) ? realpath($try) : false;
                if ($real !== false && str_starts_with($real, $realBase.DIRECTORY_SEPARATOR)) $candidate = $real;
            }
        }
    } elseif (preg_match('~^/assets/(?:css|js)/[A-Za-z0-9][A-Za-z0-9._-]*\.(?:css|js)$~', $uriPath) || $uriPath === '/assets/index.svg') {
        $candidate = $root.$uriPath;
    }

    if ($candidate !== null && is_file($candidate)) {
        $mimeMap = [
            'css' => 'text/css; charset=utf-8',
            'js' => 'application/javascript; charset=utf-8',
            'svg' => 'image/svg+xml',
            'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif', 'webp' => 'image/webp', 'ico' => 'image/x-icon',
            'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf',
        ];
        $ext = strtolower(pathinfo($candidate, PATHINFO_EXTENSION));
        if (isset($mimeMap[$ext])) {
            $mtime = filemtime($candidate);
            $size = filesize($candidate);
            // Match the framework's asset_version() ETag exactly (first 12 hex of
            // SHA-256) so a browser cached by either path revalidates instantly here
            // instead of falling through to a full kernel boot just to return a 304.
            // Cache the hash by (path, mtime, size) so a revalidation request does
            // not re-read the asset just to rebuild an unchanged ETag.
            $etagKey = 'asset-etag:v1:'.hash('sha256', $candidate).':'.$mtime.':'.$size;
            $etag = $apcuAvailable ? apcu_fetch($etagKey) : false;
            if (!is_string($etag) || !preg_match('/^"[0-9a-f]{12}"$/D', $etag)) {
                $etag = '"'.substr((string)hash_file('sha256', $candidate), 0, 12).'"';
                if ($apcuAvailable) apcu_store($etagKey, $etag, 86400);
            }
            // Only an exact version match may be cached immutable for a year,
            // matching the framework's asset handlers.
            $versioned = isset($_GET['v']) && is_string($_GET['v']) && hash_equals(trim($etag, '"'), $_GET['v']);
            header('Cache-Control: '.($versioned ? 'public, max-age=31536000, immutable' : 'public, max-age=0, must-revalidate'));
            foreach ($securityHeaders as $header) header($header);
            header('ETag: '.$etag);
            header('Last-Modified: '.gmdate('D, d M Y H:i:s', $mtime).' GMT');
            $notModified = false;
            if (isset($_SERVER['HTTP_IF_NONE_MATCH'])) {
                foreach (explode(',', (string)$_SERVER['HTTP_IF_NONE_MATCH']) as $etagCandidate) {
                    $etagCandidate = trim($etagCandidate);
                    if ($etagCandidate === '*' || $etagCandidate === $etag || $etagCandidate === 'W/'.$etag) {
                        $notModified = true;
                        break;
                    }
                }
            } else {
                $ims = isset($_SERVER['HTTP_IF_MODIFIED_SINCE']) ? strtotime((string)$_SERVER['HTTP_IF_MODIFIED_SINCE']) : false;
                $notModified = $ims !== false && $ims >= $mtime;
            }
            if ($notModified) {
                http_response_code(304);
                exit;
            }
            header('Content-Type: '.$mimeMap[$ext]);
            if ($assetMethod !== 'HEAD') {
                readfile($candidate);
            }
            exit;
        }
    }
}

// Anonymous HTML mirror: serve the last rendered anonymous page straight from
// disk before the framework boots. The framework still owns correctness; the
// mirror stores the cache-version stamp of the render and is only served while
// every stamped version still matches its authoritative version file. That
// makes a long TTL safe under content writes (any new post/reply/setting bumps
// a version and the mirror falls through to a fresh render), while repeat hits
// stay in the low milliseconds even when OPcache is unavailable. The TTL only
// bounds time-derived content such as relative timestamps. Disable with
// LITEBBS_HTML_MIRROR_TTL=0. Requests with a session cookie, a non-mirrorable
// query string, or an unfinished install always fall through.
require_once __DIR__.'/app/mirror.php';
{
    $mirrorTtlEnv = getenv('LITEBBS_HTML_MIRROR_TTL');
    if ($mirrorTtlEnv === false) {
        // Match the framework page-cache/browser window by default so a valid
        // mirror is not thrown away every couple of seconds.
        $mirrorMaxAge = (int)(getenv('LITEBBS_PAGE_MAX_AGE') ?: '');
        $mirrorTtl = $mirrorMaxAge > 0 ? $mirrorMaxAge : 120;
    } else {
        $mirrorTtl = max(0, (int)$mirrorTtlEnv);
    }
    $mirrorTtl = min(120, $mirrorTtl);
    $mirrorMethod = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $mirrorQuery = $mirrorTtl > 0 ? HtmlMirror::canonicalQuery($uriPath, $_GET) : null;
    if ($mirrorQuery !== null && (string)getenv('LITEBBS_REDIS_HOST') === ''
        && ($mirrorMethod === 'GET' || $mirrorMethod === 'HEAD')
        && !isset($_COOKIE['__Host-lbbs']) && !isset($_COOKIE['lbbs'])
        && stripos((string)($_SERVER['HTTP_CACHE_CONTROL'] ?? ''), 'no-cache') === false
        && stripos((string)($_SERVER['HTTP_PRAGMA'] ?? ''), 'no-cache') === false
        && is_file(__DIR__.'/database/install.lock')) {
        // The mirror key is host-neutral; the render records the host scope in
        // meta 'h' (canonical tags embed Host when the site URL is unset), so
        // this reader enforces it without booting database/config.php.
        HtmlMirror::serve(
            __DIR__.'/cache/mirror-v4-'.HtmlMirror::key('', $uriPath, $mirrorQuery).'.html',
            'MIRROR', true, $mirrorTtl, 3600, $securityHeaders
        );
    }
}

// Signed-in HTML mirror (opt-in via LITEBBS_USER_MIRROR_TTL, 0 = off). The
// anonymous mirror above deliberately skips any request with a session cookie;
// on hosts without OPcache those requests would recompile the whole framework
// on every view. The framework stores a render per session cookie and per path
// (and allowlisted query) with the same cache-version stamp as the anonymous
// mirror, so content writes invalidate it, logout deletes it, and stale time
// labels are bounded by the TTL. Everything else (actions, editor pages,
// non-allowlisted queries) falls through to the framework.
{
    // Hosts without a bytecode cache pay a ~30ms compile floor on every
    // dynamic view; there a short-TTL page mirror is the only way to reach
    // low single-digit milliseconds. Explicit LITEBBS_USER_MIRROR_TTL always
    // wins (0 disables); otherwise it auto-enables at 10s only when neither
    // OPcache nor APCu is available.
    $userMirrorTtlEnv = getenv('LITEBBS_USER_MIRROR_TTL');
    if ($userMirrorTtlEnv === false) {
        $userMirrorAccelerated = (extension_loaded('Zend OPcache') && (int)ini_get('opcache.enable') === 1)
            || (extension_loaded('apcu') && (int)ini_get('apc.enabled') === 1);
        $userMirrorTtl = $userMirrorAccelerated ? 0 : 10;
    } else {
        $userMirrorTtl = max(0, (int)$userMirrorTtlEnv);
    }
    if (!defined('LITEBBS_USER_MIRROR_TTL')) define('LITEBBS_USER_MIRROR_TTL', $userMirrorTtl);
    $userMirrorCookie = '';
    foreach (['lbbs', '__Host-lbbs'] as $userMirrorCookieName) {
        if (!empty($_COOKIE[$userMirrorCookieName]) && is_string($_COOKIE[$userMirrorCookieName])) {
            $userMirrorCookie = $_COOKIE[$userMirrorCookieName];
            break;
        }
    }
    $userMirrorMethod = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $userMirrorQuery = $userMirrorTtl > 0 ? HtmlMirror::canonicalQuery($uriPath, $_GET) : null;
    if ($userMirrorQuery !== null && $userMirrorCookie !== '' && (string)getenv('LITEBBS_REDIS_HOST') === ''
        && ($userMirrorMethod === 'GET' || $userMirrorMethod === 'HEAD')
        && stripos((string)($_SERVER['HTTP_CACHE_CONTROL'] ?? ''), 'no-cache') === false
        && stripos((string)($_SERVER['HTTP_PRAGMA'] ?? ''), 'no-cache') === false
        && is_file(__DIR__.'/database/install.lock')) {
        // Host-neutral key; meta 'h' carries the scope (see the anonymous
        // mirror above), so no config is loaded before the framework boots.
        HtmlMirror::serve(
            __DIR__.'/cache/umirror-v1/'.hash('sha256', 'user-mirror:'.$userMirrorCookie)
                .'/'.HtmlMirror::key('', $uriPath, $userMirrorQuery).'.html',
            'USER-MIRROR', false, $userMirrorTtl, $userMirrorTtl, $securityHeaders
        );
    }
}

// Repeated anonymous 404s (missing IDs, scanners) are answered before the
// framework boots; the static and mirror fast paths above answer first so a
// valid file or cached page never pays for loading the 404 renderer. The
// shared body plus a per-path marker keeps repeated misses bounded.
require_once __DIR__.'/404.php';
if (litebbs_negative_404_lookup($uriPath, $assetMethod)) exit;

require __DIR__.'/app/kernel.php';

// Clear explicitly owned cache state before dispatch; PHP-FPM also resets
// userland statics at the end of each request.
reset_request_scoped_cache();

if (!extension_loaded('mbstring')) { http_response_code(500); exit('LiteBBS requires the mbstring extension.'); }
ini_set('display_errors', '0');
error_reporting(E_ALL);
configure_session();
$request = \LiteBBS\Framework\Request::fromGlobals();
if (!request_values_utf8_valid($request->query) || !request_values_utf8_valid($request->post) || !request_values_utf8_valid($request->cookies)) {
    fail(400, '请求包含无效的 UTF-8 数据');
}
$path = $request->path;
header('Cache-Control: private, no-store');
foreach ($securityHeaders as $header) header($header);
$method = $request->method;
if (!is_file(install_lock_file()) && !in_array($path, ['/install', '/install.php', '/assets/css/install.css'], true)) redirect('/install.php');

$rawRequestPath = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
if (in_array($method, ['GET','HEAD'], true) && preg_match('~^/(?:t/\d+(?:-[^/]+)?|c/\d+|u/[^/]+|forum-(?:[2-9]|[1-9][0-9]+)|topic-\d+(?:-\d+)?|category-\d+(?:-\d+)?)/+$~', $rawRequestPath)) {
    $query = parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_QUERY);
    redirect(rtrim($rawRequestPath, '/').(is_string($query) && $query !== '' ? '?'.$query : ''), 301);
}

// Rewrite custom permalink structures to their default internal form before
// route dispatch. Dispatch regexes only accept the default shapes (/t/N,
// /c/N, /u/name, /forum-N, /p/N/edit), so a request like /t/35.html would be
// rejected before any handler ever runs. Legacy default URLs 301 to the custom
// canonical here; this is a no-op when every structure is left at default.
// request_internal_path() resolves once (cached per request) and is reused by
// page()/render_core_layout for theme-surface matching, so /t/19.html and /t/19
// load the same assets instead of the raw .html path missing topic.* resources.
$request->path = request_internal_path();

define('LITEBBS_FRAMEWORK_DISPATCH',true);
$kernel = new \LiteBBS\Framework\Kernel();
extension_bind_core_services($kernel->container);
theme_extension_boot();
$kernel->middleware(new \LiteBBS\Application\RequestObservabilityMiddleware());
$kernel->middleware(new \LiteBBS\Application\PluginRequestMiddleware());
$kernel->middleware(new \LiteBBS\Application\AdminAuthorizationMiddleware());
$kernel->router->add('GET', '~^/theme-assets/(?P<theme>[a-z][a-z0-9_-]{1,31})/(?P<asset>[A-Za-z0-9][A-Za-z0-9._-]*\.(?:css|js))$~', static function (\LiteBBS\Framework\Request $request, \LiteBBS\Framework\Container $container, array $params): \LiteBBS\Framework\Response {
    return theme_asset_response((string)$params['theme'], (string)$params['asset']);
});
$kernel->router->add('GET', '~^/plugin-assets/(?P<plugin>[a-z][a-z0-9_-]{1,31})/(?P<asset>.+)$~', static function (\LiteBBS\Framework\Request $request, \LiteBBS\Framework\Container $container, array $params): \LiteBBS\Framework\Response {
    return extension_plugin_asset_response((string)$params['plugin'], rawurldecode((string)$params['asset']));
});
$kernel->router->add('GET', '~^/plugin-assets/_common/assets\.(?P<type>css|js)$~D', static function (\LiteBBS\Framework\Request $request, \LiteBBS\Framework\Container $container, array $params): \LiteBBS\Framework\Response {
    return ExtensionAssetBundle::forType($params['type'])->response();
});
$kernel->router->add('POST', '~^/topic-views/(?P<topicId>[1-9][0-9]*)$~', new TopicViewController());
$kernel->router->add('POST', '~^/t/(?P<topicId>[0-9]+)/reply$~', static function (\LiteBBS\Framework\Request $request, \LiteBBS\Framework\Container $container, array $params): ?\LiteBBS\Framework\Response {
    try { handle_topic_reply($request, (int)$params['topicId']); }
    catch (\LiteBBS\Framework\ResponseHalt $halt) { return $halt->response; }
});
$kernel->router->add('GET', '~^/robots\.txt$~', static function (\LiteBBS\Framework\Request $request): \LiteBBS\Framework\Response {
    $body = "User-agent: *\nDisallow: /\n";
    if (seo_indexing_enabled()) {
        $body = "User-agent: *\nDisallow: /admin\nDisallow: /me\nDisallow: /search\n";
        $base = public_site_base();
        $body .= 'Sitemap: '.$base."/sitemap.xml\n";
    }
    mirror_public_document($request->path, $body, ['page-shell', 'permalink'], 'text/plain; charset=utf-8', 'public, max-age=300', 60, 300);
    return (new \LiteBBS\Framework\Response($body))
        ->header('Content-Type', 'text/plain; charset=utf-8')
        ->header('Cache-Control', 'public, max-age=300');
});
$kernel->router->add('GET', '~^/sitemap\.xml$~', static function (\LiteBBS\Framework\Request $request): \LiteBBS\Framework\Response {
    if (!seo_indexing_enabled()) return (new \LiteBBS\Framework\Response('Not Found',404))->header('X-Robots-Tag','noindex');
    $base=public_site_base();
    $versions=cache_versions(['topics','categories','sitemap']);
    $key='sitemap:index:v2:'.(int)$versions['topics'].':'.(int)$versions['categories'].':'.(int)$versions['sitemap'].':'.hash('sha256',$base);
    $document=public_cached($key, 3600, static function () use ($base): array {
        $chunkSize=45000;
        $chunks=max(1,(int)ceil(cached_sitemap_max_topic_id()/$chunkSize));
        $xml='<?xml version="1.0" encoding="UTF-8"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>'.e($base.'/sitemap-static.xml').'</loc></sitemap>';
        for($page=1;$page<=$chunks;$page++)$xml.='<sitemap><loc>'.e($base.'/sitemap-topics-'.$page.'.xml').'</loc></sitemap>';
        return [$xml.'</sitemapindex>'];
    });
    $body = (string)($document[0] ?? '');
    mirror_public_document($request->path, $body, ['topics', 'categories', 'sitemap', 'page-shell'], 'application/xml; charset=utf-8', 'public, max-age=600', 60, 600);
    return (new \LiteBBS\Framework\Response($body))->header('Content-Type','application/xml; charset=utf-8')->header('Cache-Control','public, max-age=600');
});
$kernel->router->add('GET', '~^/sitemap-static\.xml$~', static function (\LiteBBS\Framework\Request $request): \LiteBBS\Framework\Response {
    if (!seo_indexing_enabled()) return (new \LiteBBS\Framework\Response('Not Found',404))->header('X-Robots-Tag','noindex');
    $base=public_site_base();
    $versions=cache_versions(['topics','categories','sitemap']);
    $key='sitemap:static:v3:'.(int)$versions['topics'].':'.(int)$versions['categories'].':'.(int)$versions['sitemap'].':'.hash('sha256',$base);
    $document=public_cached($key, 3600, static function () use ($base): array {
        $xml='<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>'.e($base.'/').'</loc></url>';
        foreach(h('SELECT id,slug FROM categories WHERE is_visible=1 ORDER BY id')->fetchAll() as $category)$xml.='<url><loc>'.e($base.category_url(['id'=>(int)$category['id'],'slug'=>(string)$category['slug']])).'</loc></url>';
        return [$xml.'</urlset>'];
    });
    $body = (string)($document[0] ?? '');
    mirror_public_document($request->path, $body, ['topics', 'categories', 'sitemap', 'page-shell'], 'application/xml; charset=utf-8', 'public, max-age=600', 60, 600);
    return (new \LiteBBS\Framework\Response($body))->header('Content-Type','application/xml; charset=utf-8')->header('Cache-Control','public, max-age=600');
});
$kernel->router->add('GET', '~^/sitemap-topics-(?P<page>[1-9][0-9]*)\.xml$~', static function (\LiteBBS\Framework\Request $request, \LiteBBS\Framework\Container $container, array $params): \LiteBBS\Framework\Response {
    if (!seo_indexing_enabled()) return (new \LiteBBS\Framework\Response('Not Found',404))->header('X-Robots-Tag','noindex');
    $base=public_site_base();
    $page=(int)$params['page'];
    $chunkSize=45000;
    $maxTopicId=cached_sitemap_max_topic_id();
    if ($page > max(1,(int)ceil($maxTopicId/$chunkSize))) return new \LiteBBS\Framework\Response('Not Found',404);
    $versions=cache_versions(['topics','categories','sitemap']);
    $key='sitemap:topics:v3:'.$page.':'.(int)$versions['topics'].':'.(int)$versions['categories'].':'.(int)$versions['sitemap'].':'.hash('sha256',$base);
    $document=public_cached($key, 3600, static function () use ($base,$page,$chunkSize): array {
        $lowerId=($page-1)*$chunkSize;$upperId=$page*$chunkSize;
        $xml='<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
        $rows=h('SELECT t.id,t.slug,t.created_at,t.category_id,c.slug category_slug,u.username,t.last_post_at FROM topics t JOIN categories c ON c.id=t.category_id JOIN users u ON u.id=t.user_id WHERE t.id>? AND t.id<=? AND t.status="normal" AND c.is_visible=1 ORDER BY t.id ASC',[$lowerId,$upperId]);
        while($topic=$rows->fetch())$xml.='<url><loc>'.e($base.topic_url($topic)).'</loc><lastmod>'.e(substr((string)$topic['last_post_at'],0,10)).'</lastmod></url>';
        return [$xml.'</urlset>'];
    });
    $body = (string)($document[0] ?? '');
    mirror_public_document($request->path, $body, ['topics', 'categories', 'sitemap', 'page-shell'], 'application/xml; charset=utf-8', 'public, max-age=600', 500, 600);
    return (new \LiteBBS\Framework\Response($body))->header('Content-Type','application/xml; charset=utf-8')->header('Cache-Control','public, max-age=600');
});
$kernel->router->add('GET', '~^/(?:forum-(?:[2-9]|[1-9][0-9]+))?$~', static function (\LiteBBS\Framework\Request $request): \LiteBBS\Framework\Response {
    $legacyNumbered = $request->path !== '/';
    $numberedPage = $legacyNumbered ? (int)substr($request->path, 7) : 1;
    // ?page=N is not a supported surface: it would render page-1 content under
    // the "/" canonical, creating an infinite set of duplicate URLs. Send it to
    // the numbered canonical so crawlers only see one URL per page.
    if (isset($request->query['page']) && !$legacyNumbered) {
        $pageParam = $request->query['page'];
        $pageNumber = is_string($pageParam) && preg_match('~^[1-9][0-9]{0,6}$~', $pageParam) === 1 ? (int)$pageParam : 0;
        if ($pageNumber < 1 || array_diff(array_keys($request->query), ['page']) !== []) fail(400, '分页参数无效');
        redirect($pageNumber === 1 ? '/' : '/forum-'.$pageNumber, 301);
    }
    $config = load_config();
    $theme = (string)($config['theme'] ?? 'default');
    $pageSize = theme_page_size($theme, 'home');
    // Cursor links navigate by keyset, so any depth costs one index range step.
    // Numbered paths remain as a compatibility/SEO surface.
    $cursorToken = $request->query['after'] ?? null;
    $page = $numberedPage;
    if ($cursorToken !== null) {
        if (!is_string($cursorToken) || array_diff(array_keys($request->query), ['after']) !== [] || $legacyNumbered) fail(400, '分页参数无效');
        try { $page = \LiteBBS\Application\FeedCursor::decode($cursorToken)['n']; }
        catch (InvalidArgumentException) { fail(400, '分页游标无效'); }
        $cursor = $cursorToken;
    } elseif ($legacyNumbered) {
        $numberedItemCount = cached_topic_count('pagination');
        $numberedPageCount = \LiteBBS\Application\NumericPageCursor::pageCount($numberedItemCount, $pageSize);
        if ($numberedPage > $numberedPageCount) fail(404, '页面不存在');
        $cursor = \LiteBBS\Application\NumericPageCursor::feed($numberedPage, $pageSize, null, $numberedItemCount);
        if ($cursor === '') fail(404, '页面不存在');
    } else {
        $cursor = '';
    }
    try {
        $cursorData = $cursor === '' ? null : \LiteBBS\Application\FeedCursor::decode($cursor);
    } catch (InvalidArgumentException) {
        fail(400, '分页游标无效');
    }
    $hasSessionCookie = !empty($request->cookies[session_name()]);
    $viewer = $hasSessionCookie ? current_user() : null;
    $anonymous = $viewer === null;
    $themeAvailable = theme_effective_package($theme) !== null;
    $dynamicPage = extension_dynamic_read_page('home');
    $cachePage = $anonymous && !$hasSessionCookie && $themeAvailable && !$dynamicPage;
    // The feed object cache key only depends on these three generations.
    // topics/plugins/theme-settings versions and the asset signature are needed
    // solely by the shared page-cache key, so signed-in readers skip them
    // entirely (the topic route follows the same rule).
    $versions=cache_versions($cachePage
        ? ['topics','categories','home-feed','extension-read-pages','plugins','theme-settings:'.$theme,'page-shell','settings','permalink']
        : ['categories','home-feed','extension-read-pages']);
    $pageCacheKey='';
    if ($cachePage) {
        $pageCacheKey='home-page:v13:'.$pageSize.':'.hash('sha256',public_host_scope()."\0".$cursor."\0".request_raw_path()).':'.page_shell_signature($config,$theme,$versions).':'.(int)$versions['topics'].':'.(int)$versions['categories'].':'.(int)$versions['home-feed'].':'.(int)$versions['extension-read-pages'].':'.(int)$versions['plugins'].':'.(int)$versions['theme-settings:'.$theme];
    } else {
        page_cache_bypass(!$anonymous || $hasSessionCookie
            ? 'session'
            : (!$themeAvailable ? 'theme' : ($dynamicPage ? 'extension' : 'request')));
    }
    $pageStale = page_cache_stale_seconds();
    if ($cachePage && ($cachedPage = page_cache_read($pageCacheKey, 120, true, $pageStale)) !== null) {
        $html = (string)($cachedPage[0] ?? '');
        return page_cache_respond($html, $versions, page_cache_was_stale($pageCacheKey) ? 'HIT-STALE' : 'HIT', is_string($cachedPage[1] ?? null) ? $cachedPage[1] : null)
            ? new \LiteBBS\Framework\Response($html)
            : new \LiteBBS\Framework\Response('', 304);
    }
    $key='home:v8:'.$pageSize.':'.hash('sha256',$cursor).':'.(int)$versions['home-feed'].':'.(int)$versions['categories'].':'.(int)$versions['extension-read-pages'];
    $readContext = new ReadSelection('home', $pageSize + 1, null, $cursorData, isset($viewer['id']) ? (int)$viewer['id'] : null);
    $selection = $page > 1 ? null : extension_select_ids($readContext);
    $loadRows = static fn(): array => read_feed_rows($cursorData, $pageSize, null, $selection, $viewer);
    $categoryPolicies = extension_candidate_plugins('policies', 'category.view');
    // Rebuilding the page cache already single-flights this exact page; the
    // inner feed cache would only add a second lock + publish for a value the
    // outer page entry supersedes. Signed-in readers still use it.
    $rows = $cursorData === null && $selection === null && $categoryPolicies === [] && !$cachePage ? cached($key, 120, $loadRows) : $loadRows();
    $hasMore = count($rows) > $pageSize;
    if ($hasMore) array_pop($rows);
    $boundaryTopic = $rows ? end($rows) : null;
    if ($hasMore && $legacyNumbered && $selection === null && is_array($boundaryTopic)) {
        \LiteBBS\Application\NumericPageCursor::rememberNext(null, $page, $pageSize, $boundaryTopic);
    }
    $rows = extension_transform_rows($readContext, $rows);
    $nextUrl = $hasMore && is_array($boundaryTopic)
        ? '/forum-'.($page + 1)
        : '';
    $homeView = ['topics'=>$rows,'viewer'=>$viewer,'next_page'=>$hasMore ? $page + 1 : null];
    extension_preload('home.feed.items', $homeView);
    $topicCount = extension_has_slot_plugins('home.feed.before', 'home.feed.after') ? cached_topic_count('all') : null;
    if ($topicCount !== null) $homeView['topic_count'] = $topicCount;
    $pagination = ['context'=>'home','page_size'=>$pageSize,'first_url'=>'/','current_page'=>$page,'has_more'=>$hasMore,'next_url'=>$nextUrl];
    $pagination += \LiteBBS\Application\Pagination::forView($page, $selection === null ? feed_pagination_count($page, $hasMore, $pageSize) : null, $pageSize, '/', '/forum');
    $paginationHtml = theme_render_standard('pagination',['pagination'=>$pagination],static fn(array $view): string => template_pagination_fallback($view['pagination']));
    $body = theme_render_page('home', ['topics'=>$rows, 'viewer'=>$viewer, 'pagination'=>ThemeTrustedHtml::fromCore($paginationHtml)], static function (array $view) use ($homeView): string {
        $viewer = $view['viewer'];
        $body='<header class="home-heading"><div><h1>讨论</h1></div>'.($viewer?'<a class="feed-create" href="/new">发布主题</a>':'<a class="feed-create" href="/login">登录</a>').'</header>'.extension_slot('home.feed.before',$homeView).'<section class="topic-feed" aria-label="主题列表">';
        if(!$view['topics'])$body.='<div class="topic-empty"><h2>暂无主题</h2><a href="'.($viewer?'/new':'/login').'">'.($viewer?'发布主题':'登录后发布').' →</a></div>';
        foreach ($view['topics'] as $topic) $body .= topic_feed_item_html($topic, $viewer, 'home', true);
        return $body.'</section>'.extension_slot('home.feed.after',$homeView).$view['pagination'];
    });
    ob_start();
    page($page === 1 ? '首页' : '更多讨论 · 第 '.$page.' 页', $body, '最新社区讨论', true);
    $html=(string)ob_get_clean();
    if ($cachePage) {
        $etag = page_cache_etag($html);
        page_cache_write($pageCacheKey, [$html, $etag], 120, $pageStale);
        if (!page_cache_respond($html, $versions, 'MISS', $etag)) return new \LiteBBS\Framework\Response('', 304);
    } elseif ($viewer !== null && !$dynamicPage) {
        user_mirror_store(request_raw_path(), page_cache_etag($html), $html, user_mirror_versions(['topics', 'categories', 'home-feed', 'extension-read-pages']));
    }
    return new \LiteBBS\Framework\Response($html);
});
register_application_routes($kernel->router);
// Load only the extension that owns the requested public route. Plugin
// management is dispatched inside the shared /admin/plugins controller.
if (($publicPlugin = extension_public_route_plugin($path)) !== null) extension_runtime_register_routes($kernel->router, $publicPlugin);
theme_extension_register_routes($kernel->router);
$frameworkResponse = $kernel->handle($request, static fn(): \LiteBBS\Framework\Response => litebbs_not_found_response());
if ($frameworkResponse instanceof \LiteBBS\Framework\Response) {
    litebbs_negative_404_store($uriPath, $assetMethod, $frameworkResponse->status, $frameworkResponse->body, ($frameworkResponse->headers()['X-LiteBBS-Error'] ?? '') === '404');
    $frameworkResponse->send(); exit;
}
exit;
