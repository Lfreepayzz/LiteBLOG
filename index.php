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

// Static asset fast-path: serve plugin/core assets straight from disk before
// the framework boots. Without this, every small CSS/JS request would load
// ~490 KB of framework PHP (kernel + core + plugin + template), which is the
// dominant cost on setups where the web server routes these URLs to PHP or
// OPcache is disabled.
// Theme CSS/JS deliberately does NOT take this path: it must go through
// theme_asset_response() so only assets declared in theme.json are served.
// Security: names are whitelisted by regex (no path separators); nested plugin
// paths are confined to their plugin directory via a realpath prefix check; only
// static MIME types are served. Dynamic responses (_common bundles) and unknown
// file types fall through to the normal framework boot unchanged.
{
    $uriPath = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if (!is_string($uriPath) || $uriPath === '') {
        $uriPath = '/';
    }
    $root = __DIR__;
    $candidate = null;
    if (preg_match('~^/plugin-assets/([a-z][a-z0-9_-]{1,31})/(.+)$~', $uriPath, $m) && $m[1] !== '_common') {
        $base = $root.'/plugins/'.$m[1];
        $realBase = realpath($base);
        if ($realBase !== false && is_dir($realBase)) {
            $try = $base.'/'.ltrim($m[2], '/');
            $real = is_file($try) ? realpath($try) : false;
            if ($real !== false && str_starts_with($real, $realBase.DIRECTORY_SEPARATOR)) {
                $candidate = $real;
            }
        }
    } elseif (preg_match('~^/theme-assets/([a-z][a-z0-9_-]{1,31})/([A-Za-z0-9][A-Za-z0-9._-]*\.(?:css|js))$~', $uriPath, $m)) {
        // Theme CSS/JS is the largest asset on every page. Booting the whole
        // framework just to stream it costs ~25ms without OPcache, so validate
        // the declaration from theme.json and stream it here instead. The
        // manifest check keeps the "only declared assets" rule intact.
        $themeBase = $root.'/templates/'.$m[1];
        $realBase = realpath($themeBase);
        if ($realBase !== false && is_dir($realBase) && !is_link($themeBase) && !is_link(dirname($themeBase))) {
            $manifestFile = $realBase.'/theme.json';
            $manifestRaw = is_file($manifestFile) ? @file_get_contents($manifestFile, false, null, 0, 2097153) : false;
            $manifest = is_string($manifestRaw) && strlen($manifestRaw) <= 2097152 ? json_decode($manifestRaw, true, 32) : null;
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
            // Match the framework's asset_version() ETag exactly (first 12 hex of
            // SHA-256) so a browser cached by either path revalidates instantly here
            // instead of falling through to a full kernel boot just to return a 304.
            $etag = '"'.substr((string)hash_file('sha256', $candidate), 0, 12).'"';
            // Only an exact version match may be cached immutable for a year,
            // matching the framework's asset handlers.
            $versioned = isset($_GET['v']) && is_string($_GET['v']) && hash_equals(trim($etag, '"'), $_GET['v']);
            header('Cache-Control: '.($versioned ? 'public, max-age=31536000, immutable' : 'public, max-age=0, must-revalidate'));
            foreach ($securityHeaders as $header) header($header);
            header('ETag: '.$etag);
            header('Last-Modified: '.gmdate('D, d M Y H:i:s', $mtime).' GMT');
            $inm = (string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');
            $ims = isset($_SERVER['HTTP_IF_MODIFIED_SINCE']) ? strtotime((string)$_SERVER['HTTP_IF_MODIFIED_SINCE']) : false;
            if (($inm !== '' && hash_equals($etag, $inm)) || ($ims !== false && $ims >= $mtime)) {
                http_response_code(304);
                exit;
            }
            header('Content-Type: '.$mimeMap[$ext]);
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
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
// LITEBBS_HTML_MIRROR_TTL=0. Requests with a session cookie, a query string, or
// an unfinished install always fall through.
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
    $mirrorMethod = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($mirrorTtl > 0
        && ($mirrorMethod === 'GET' || $mirrorMethod === 'HEAD')
        && $_GET === []
        && !isset($_COOKIE['__Host-lbbs']) && !isset($_COOKIE['lbbs'])
        && stripos((string)($_SERVER['HTTP_CACHE_CONTROL'] ?? ''), 'no-cache') === false
        && stripos((string)($_SERVER['HTTP_PRAGMA'] ?? ''), 'no-cache') === false
        && is_file(__DIR__.'/database/install.lock')) {
        $mirrorFile = __DIR__.'/cache/mirror-'.hash('sha256', $uriPath).'.html';
        $mirrorMtime = @filemtime($mirrorFile);
        if ($mirrorMtime !== false && $mirrorMtime >= time() - $mirrorTtl) {
            $mirrorRaw = @file_get_contents($mirrorFile);
            $mirrorSplit = is_string($mirrorRaw) ? strpos($mirrorRaw, "\n") : false;
            $mirrorMeta = $mirrorSplit !== false ? json_decode(substr($mirrorRaw, 0, $mirrorSplit), true) : null;
            $mirrorEtag = is_array($mirrorMeta) && is_string($mirrorMeta['e'] ?? null) ? $mirrorMeta['e'] : '';
            $mirrorCacheControl = is_array($mirrorMeta) && is_string($mirrorMeta['c'] ?? null) ? $mirrorMeta['c'] : '';
            // Validate the render's cache-version stamp against the same
            // authoritative version files cache_versions() reads. A mismatch
            // means content changed; fall through and let the framework render.
            $mirrorVersions = is_array($mirrorMeta) && is_array($mirrorMeta['v'] ?? null) ? $mirrorMeta['v'] : null;
            $mirrorVersionsValid = is_array($mirrorVersions) && $mirrorVersions !== [];
            if ($mirrorVersionsValid) {
                foreach ($mirrorVersions as $versionKey => $versionValue) {
                    if (!is_string($versionKey) || !is_int($versionValue)
                        || max(1, (int)@file_get_contents(__DIR__.'/cache/version-'.hash('sha256', $versionKey))) !== $versionValue) {
                        $mirrorVersionsValid = false;
                        break;
                    }
                }
            }
            if ($mirrorSplit !== false && $mirrorEtag !== '' && $mirrorVersionsValid
                && !str_contains($mirrorEtag, "\r") && !str_contains($mirrorEtag, "\n")
                && !str_contains($mirrorCacheControl, "\r") && !str_contains($mirrorCacheControl, "\n")) {
                header('Content-Type: text/html; charset=UTF-8');
                header('Cache-Control: '.$mirrorCacheControl);
                header('Vary: Cookie');
                header('ETag: '.$mirrorEtag);
                header('X-LiteBBS-Page-Cache: MIRROR');
                foreach ($securityHeaders as $header) header($header);
                $mirrorInm = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
                if ($mirrorInm !== '') {
                    foreach (explode(',', $mirrorInm) as $mirrorCandidate) {
                        $mirrorCandidate = trim($mirrorCandidate);
                        if ($mirrorCandidate === $mirrorEtag || $mirrorCandidate === 'W/'.$mirrorEtag) {
                            header('X-LiteBBS-Page-Cache: MIRROR-REVALIDATED');
                            http_response_code(304);
                            exit;
                        }
                    }
                }
                if ($mirrorMethod !== 'HEAD') echo substr($mirrorRaw, $mirrorSplit + 1);
                exit;
            }
        }
    }
}

require __DIR__.'/app/kernel.php';

// PHP-FPM workers are long-lived: function-static request state would persist
// across requests without this reset, leaking the authenticated user/CSRF token
// between visitors, hiding cache invalidations from other workers, and growing
// worker memory without bound. Clear it before any request code runs.
reset_request_scoped_cache();

if (!extension_loaded('mbstring')) { http_response_code(500); exit('LiteBBS requires the mbstring extension.'); }
ini_set('display_errors', '0');
error_reporting(E_ALL);
configure_session();
$request = \LiteBBS\Framework\Request::fromGlobals();
$path = $request->path;
header('Cache-Control: private, no-store');
foreach ($securityHeaders as $header) header($header);
$method = $request->method;
if (!is_file(install_lock_file()) && !in_array($path, ['/install', '/install.php', '/assets/css/install.css'], true)) redirect('/install.php');

$rawRequestPath = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
if (in_array($method, ['GET','HEAD'], true) && preg_match('~^/(?:t/\d+(?:-[^/]+)?|c/\d+|u/[^/]+)/+$~', $rawRequestPath)) {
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
$kernel->router->add('GET', '~^/robots\.txt$~', static function (): \LiteBBS\Framework\Response {
    $body = "User-agent: *\nDisallow: /\n";
    if (seo_indexing_enabled()) {
        $body = "User-agent: *\nDisallow: /admin\nDisallow: /me\n";
        $base = rtrim((string)(load_config()['url'] ?? ''), '/');
        if ($base !== '') $body .= 'Sitemap: '.$base."/sitemap.xml\n";
    }
    return (new \LiteBBS\Framework\Response($body))
        ->header('Content-Type', 'text/plain; charset=utf-8');
});
$kernel->router->add('GET', '~^/sitemap\.xml$~', static function (): \LiteBBS\Framework\Response {
    if (!seo_indexing_enabled()) return (new \LiteBBS\Framework\Response('Not Found',404))->header('X-Robots-Tag','noindex');
    $base=rtrim((string)load_config()['url'],'/');
    $versions=cache_versions(['topics','categories','sitemap']);
    $key='sitemap:index:v2:'.(int)$versions['topics'].':'.(int)$versions['categories'].':'.(int)$versions['sitemap'].':'.hash('sha256',$base);
    $document=public_cached($key, 3600, static function () use ($base): array {
        $chunkSize=45000;
        $chunks=max(1,(int)ceil(cached_sitemap_max_topic_id()/$chunkSize));
        $xml='<?xml version="1.0" encoding="UTF-8"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>'.e($base.'/sitemap-static.xml').'</loc></sitemap>';
        for($page=1;$page<=$chunks;$page++)$xml.='<sitemap><loc>'.e($base.'/sitemap-topics-'.$page.'.xml').'</loc></sitemap>';
        return [$xml.'</sitemapindex>'];
    });
    return (new \LiteBBS\Framework\Response($document[0]??''))->header('Content-Type','application/xml; charset=utf-8');
});
$kernel->router->add('GET', '~^/sitemap-static\.xml$~', static function (): \LiteBBS\Framework\Response {
    if (!seo_indexing_enabled()) return (new \LiteBBS\Framework\Response('Not Found',404))->header('X-Robots-Tag','noindex');
    $base=rtrim((string)load_config()['url'],'/');
    $versions=cache_versions(['topics','categories','sitemap']);
    $key='sitemap:static:v3:'.(int)$versions['topics'].':'.(int)$versions['categories'].':'.(int)$versions['sitemap'].':'.hash('sha256',$base);
    $document=public_cached($key, 3600, static function () use ($base): array {
        $xml='<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>'.e($base.'/').'</loc></url>';
        foreach(h('SELECT id,slug FROM categories WHERE is_visible=1 ORDER BY id')->fetchAll() as $category)$xml.='<url><loc>'.e($base.category_url(['id'=>(int)$category['id'],'slug'=>(string)$category['slug']])).'</loc></url>';
        return [$xml.'</urlset>'];
    });
    return (new \LiteBBS\Framework\Response($document[0]??''))->header('Content-Type','application/xml; charset=utf-8');
});
$kernel->router->add('GET', '~^/sitemap-topics-(?P<page>[1-9][0-9]*)\.xml$~', static function (\LiteBBS\Framework\Request $request, \LiteBBS\Framework\Container $container, array $params): \LiteBBS\Framework\Response {
    if (!seo_indexing_enabled()) return (new \LiteBBS\Framework\Response('Not Found',404))->header('X-Robots-Tag','noindex');
    $base=rtrim((string)load_config()['url'],'/');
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
    return (new \LiteBBS\Framework\Response($document[0]??''))->header('Content-Type','application/xml; charset=utf-8');
});
$kernel->router->add('GET', '~^/(?:forum-(?:[2-9]|[1-9][0-9]+))?$~', static function (\LiteBBS\Framework\Request $request): \LiteBBS\Framework\Response {
    $legacyNumbered = $request->path !== '/';
    $numberedPage = $legacyNumbered ? (int)substr($request->path, 7) : 1;
    $config = load_config();
    $theme = (string)($config['theme'] ?? 'default');
    $pageSize = theme_page_size($theme, 'home');
    if ($request->query) fail(400, '分页参数无效');
    if ($legacyNumbered) \LiteBBS\Application\NumericPageCursor::assertAllowed($numberedPage);
    $cursor = $legacyNumbered ? \LiteBBS\Application\NumericPageCursor::feed($numberedPage, $pageSize) : '';
    if ($legacyNumbered && $cursor === '') fail(404, '页面不存在');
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
    $cachePage = $anonymous && $themeAvailable && !$dynamicPage;
    // The feed object cache key only depends on these three generations.
    // topics/plugins/theme-settings versions and the asset signature are needed
    // solely by the shared page-cache key, so signed-in readers skip them
    // entirely (the topic route follows the same rule).
    $versions=cache_versions($cachePage
        ? ['topics','categories','home-feed','extension-read-pages','plugins','theme-settings:'.$theme]
        : ['categories','home-feed','extension-read-pages']);
    $pageCacheKey='';
    if ($cachePage) {
        $shellVersion=hash('sha256',implode("\0",[
            (string)($config['site']??''),
            (string)($config['url']??''),
            (string)($config['theme']??'default'),
            (string)($config['locale']??'zh-CN'),
            json_encode($config['seo']??[], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) ?: '',
            theme_asset_signature($theme),
        ]));
        $pageCacheKey='home-page:v10:'.$pageSize.':'.hash('sha256',$cursor).':'.$shellVersion.':'.(int)$versions['topics'].':'.(int)$versions['categories'].':'.(int)$versions['home-feed'].':'.(int)$versions['extension-read-pages'].':'.(int)$versions['plugins'].':'.(int)$versions['theme-settings:'.$theme];
    }
    if ($cachePage) {
        // Browser caches hot anonymous pages for page_cache_browser_ttl() (default
        // 120s); on revalidation the version-derived ETag answers 304 when unchanged.
        $pageEtag = page_cache_etag($pageCacheKey);
        header('Cache-Control: '.page_cache_control_value());
        header('Vary: Cookie');
        header('ETag: '.$pageEtag);
        header('X-LiteBBS-Page-Cache: MISS');
        if (page_cache_not_modified($pageEtag)) {
            header('X-LiteBBS-Page-Cache: REVALIDATED');
            return new \LiteBBS\Framework\Response('', 304);
        }
    } else {
        $bypassReason = !$anonymous || $hasSessionCookie
            ? 'session'
            : (!$themeAvailable ? 'theme' : ($dynamicPage ? 'extension' : 'request'));
        header('Cache-Control: private, no-store');
        header('X-LiteBBS-Page-Cache: BYPASS; reason='.$bypassReason);
    }
    if($cachePage&&($cachedPage=page_cache_read($pageCacheKey,120))!==null){
        header('X-LiteBBS-Page-Cache: HIT');
        html_mirror_store(request_raw_path(),$pageEtag,(string)($cachedPage[0]??''),$versions);
        return new \LiteBBS\Framework\Response((string)($cachedPage[0]??''));
    }
    $key='home:v7:'.$pageSize.':'.hash('sha256',$cursor).':'.(int)$versions['home-feed'].':'.(int)$versions['categories'].':'.(int)$versions['extension-read-pages'];
    $readContext = new ReadSelection('home', $pageSize + 1, null, $cursorData, isset($viewer['id']) ? (int)$viewer['id'] : null);
    $selection = $numberedPage > 1 ? null : extension_select_ids($readContext);
    $loadRows = static fn(): array => read_feed_rows($cursorData, $pageSize, null, $selection, $viewer);
    $categoryPolicies = extension_candidate_plugins('policies', 'category.view');
    $rows = $cursorData === null && $selection === null && $categoryPolicies === [] ? cached($key, 120, $loadRows) : $loadRows();
    $hasMore = count($rows) > $pageSize;
    $nextCursor = '';
    if ($hasMore) {
        array_pop($rows);
        $nextCursor = \LiteBBS\Application\FeedCursor::fromTopic(end($rows), ($cursorData['n'] ?? 1) + 1);
        if ($selection === null && $categoryPolicies === []) {
            \LiteBBS\Application\NumericPageCursor::rememberFeed($numberedPage + 1, $pageSize, $nextCursor);
        }
    }
    $rows = extension_transform_rows($readContext, $rows);
    $nextUrl = $nextCursor === '' ? '' : home_page_url($numberedPage + 1);
    $homeView = ['topics'=>$rows,'viewer'=>$viewer,'next_page'=>$hasMore ? $numberedPage + 1 : null];
    extension_preload('home.feed.items', $homeView);
    $topicCount = $selection === null || extension_has_slot_plugins('home.feed.before', 'home.feed.after') ? cached_topic_count('all') : null;
    if ($topicCount !== null) $homeView['topic_count'] = $topicCount;
    $body='<header class="home-heading"><div><h1>讨论</h1></div>'.($viewer?'<a class="feed-create" href="/new">发布主题</a>':'<a class="feed-create" href="/login">登录</a>').'</header>'.extension_slot('home.feed.before',$homeView).'<section class="topic-feed" aria-label="主题列表">';
    if(!$rows)$body.='<div class="topic-empty"><h2>暂无主题</h2><a href="'.($viewer?'/new':'/login').'">'.($viewer?'发布主题':'登录后发布').' →</a></div>';
    foreach ($rows as $topic) $body .= topic_feed_item_html($topic, $viewer, 'home', true);
    $pagination = ['context'=>'home','page_size'=>$pageSize,'first_url'=>'/','current_page'=>$numberedPage,'has_more'=>$hasMore,'next_url'=>$nextUrl];
    $pagination += \LiteBBS\Application\Pagination::forView($numberedPage, $selection === null ? $topicCount : null, $pageSize, '/', '/forum');
    $paginationHtml = theme_render_standard('pagination',['pagination'=>$pagination],static fn(array $view): string => template_pagination_fallback($view['pagination']));
    $body.='</section>'.extension_slot('home.feed.after',$homeView).$paginationHtml;
    $coreBody = $body;
    $body = theme_render_page('home', ['topics'=>$rows, 'viewer'=>$viewer, 'pagination'=>ThemeTrustedHtml::fromCore($paginationHtml)], static fn(array $view): string => $coreBody);
    ob_start();
    page($numberedPage === 1 ? '首页' : '更多讨论', $body, '最新社区讨论', true);
    $html=(string)ob_get_clean();
    if($cachePage){page_cache_write($pageCacheKey,[$html],120);html_mirror_store(request_raw_path(),$pageEtag,$html,$versions);}
    return new \LiteBBS\Framework\Response($html);
});
register_application_routes($kernel->router);
// Load only the extension that owns the requested public route. Plugin
// management is dispatched inside the shared /admin/plugins controller.
if (($publicPlugin = extension_public_route_plugin($path)) !== null) extension_runtime_register_routes($kernel->router, $publicPlugin);
$frameworkResponse = $kernel->handle($request, static fn(): \LiteBBS\Framework\Response => litebbs_not_found_response());
if ($frameworkResponse instanceof \LiteBBS\Framework\Response) {
    $frameworkResponse->send(); exit;
}
exit;
