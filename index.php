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
foreach ($securityHeaders as $header) header($header);

$uriPath = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if (!is_string($uriPath) || $uriPath === '') {
    $uriPath = '/';
}
$assetMethod = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
require_once __DIR__.'/app/mirror.php';
$readOnly = $assetMethod === 'GET' || $assetMethod === 'HEAD';
if ($readOnly && (str_starts_with($uriPath, '/assets/') || str_starts_with($uriPath, '/theme-assets/'))) {
    require_once __DIR__.'/scripts/runtime-assets.php';
    serve_static_asset($uriPath, $assetMethod);
}

$userTtl = getenv('LITEBBS_USER_MIRROR_TTL');
if ($userTtl === false) {
    $accelerated = (extension_loaded('Zend OPcache') && (int)ini_get('opcache.enable') === 1)
        || (extension_loaded('apcu') && (int)ini_get('apc.enabled') === 1);
    $userTtl = $accelerated ? 0 : 10;
}
if (!defined('LITEBBS_USER_MIRROR_TTL')) define('LITEBBS_USER_MIRROR_TTL', max(0, (int)$userTtl));
$privateMirror = isset($_COOKIE['lbbs']) || isset($_COOKIE['__Host-lbbs']);
$mirrorTtl = $privateMirror ? max(0, (int)$userTtl) : HtmlMirror::publicTtl();
if ($mirrorTtl > 0 && $readOnly
    && (string)getenv('LITEBBS_REDIS_HOST') === ''
    && stripos((string)($_SERVER['HTTP_CACHE_CONTROL'] ?? ''), 'no-cache') === false
    && stripos((string)($_SERVER['HTTP_PRAGMA'] ?? ''), 'no-cache') === false
    && ($mirrorQuery = HtmlMirror::canonicalQuery($uriPath, $_GET)) !== null
    && is_file(__DIR__.'/database/install.lock')) {
    $cookie = $_COOKIE['lbbs'] ?? null;
    if (!is_string($cookie) || empty($cookie)) $cookie = $_COOKIE['__Host-lbbs'] ?? null;
    if (!$privateMirror || (is_string($cookie) && !empty($cookie))) {
        $file = HtmlMirror::path($uriPath, $mirrorQuery, $cookie);
        HtmlMirror::serve($file, $privateMirror ? 'USER-MIRROR' : 'MIRROR', !$privateMirror, $mirrorTtl, $privateMirror ? $mirrorTtl : 3600);
        if (!$privateMirror) define('LITEBBS_PUBLIC_MIRROR_MISS', true);
    }
}

require_once __DIR__.'/404.php';
if (litebbs_negative_404_lookup($uriPath, $assetMethod)) exit;

require __DIR__.'/app/kernel.php';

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
$method = $request->method;
if (!is_file(install_lock_file()) && !in_array($path, ['/install', '/install.php', '/assets/css/install.css'], true)) redirect('/install.php');

$rawRequestPath = $uriPath;
if (in_array($method, ['GET','HEAD'], true) && preg_match('~^/(?:t/\d+(?:-[^/]+)?|c/\d+|u/[^/]+|forum-(?:[2-9]|[1-9][0-9]+)|topic-\d+(?:-\d+)?|category-\d+(?:-\d+)?)/+$~', $rawRequestPath)) {
    $query = parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_QUERY);
    redirect(rtrim($rawRequestPath, '/').(is_string($query) && $query !== '' ? '?'.$query : ''), 301);
}

// Resolve custom permalinks once before routing and theme selection.
$request->path = request_internal_path();

define('LITEBBS_FRAMEWORK_DISPATCH',true);
$kernel = new \LiteBBS\Framework\Kernel();
extension_bind_core_services($kernel->container);
theme_extension_boot();
$kernel->middleware(new \LiteBBS\Application\RequestObservabilityMiddleware());
$kernel->middleware(new \LiteBBS\Application\PluginRequestMiddleware());
$kernel->middleware(new \LiteBBS\Application\AdminAuthorizationMiddleware());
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
