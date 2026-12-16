<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require (string)realpath(__DIR__."/..").'/app/kernel.php';
// Mirror the web dispatch contract so fail() surfaces as ResponseHalt and the
// backpressure assertions below can catch it instead of terminating the run.
if (!defined('LITEBBS_FRAMEWORK_DISPATCH')) define('LITEBBS_FRAMEWORK_DISPATCH', true);

function check_performance(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

use LiteBBS\Application\NumericPageCursor;
use LiteBBS\Application\Pagination;
use LiteBBS\Application\RequestObservabilityMiddleware;
use LiteBBS\Framework\Container;
use LiteBBS\Framework\Kernel;
use LiteBBS\Framework\Request;
use LiteBBS\Framework\Response;
use LiteBBS\Framework\ResponseHalt;
use LiteBBS\Framework\Router;
use LiteBBS\Framework\RuntimeCache;

putenv('LITEBBS_REDIS_HOST');
putenv('LITEBBS_HTML_MIRROR_TTL=0');
putenv('LITEBBS_PAGE_CACHE_WAIT_MS=0');

if (($argv[1] ?? '') === '--advance-local-version') {
    $key = (string)($argv[2] ?? '');
    check_performance(preg_match('/^performance-version:[a-f0-9]{32}$/D', $key) === 1, 'Invalid version fixture key.');
    echo advance_local_cache_version($key)."\n";
    exit;
}

$offset = new ReflectionMethod(NumericPageCursor::class, 'boundaryOffset');
check_performance($offset->invoke(null, 2, 30) === 29, 'Page two has an incorrect boundary.');
check_performance($offset->invoke(null, 25, 100) === 2399, 'The compatibility scan exceeds the expected bound.');
$pagination = Pagination::forView(25, 900000, 30, '/', '/forum');
check_performance($pagination['page_count'] === 30000 && end($pagination['pages'])['url'] === '/forum-27', 'Pagination exposed unsupported URLs.');
$cursorPagination = Pagination::forView(25, 900000, 30, '/', '/forum', '?after=cursor-token');
$cursorUrls = array_column($cursorPagination['pages'], 'url', 'number');
check_performance(($cursorUrls[26] ?? '') === '?after=cursor-token' && ($cursorUrls[27] ?? '') === '/forum-27', 'Pagination did not route the next page through the cursor URL.');

$_SERVER['HTTP_IF_NONE_MATCH'] = 'W/"'.substr(hash('sha256', 'old'), 0, 32).'"';
check_performance(page_cache_respond('old', [], 'HIT') === false && http_response_code() === 304, 'Unchanged HTML did not revalidate.');
http_response_code(200);
check_performance(page_cache_respond('new', [], 'MISS') && http_response_code() === 200, 'Changed HTML incorrectly returned 304.');
check_performance(page_cache_respond('old', [], 'HIT', page_cache_etag('old')) === false && http_response_code() === 304, 'A stored ETag did not revalidate.');
http_response_code(200);

$key = 'performance-fixture:'.bin2hex(random_bytes(16));
$expiredKey = $key.':expired';
$ageKey = $key.':age';
$files = array_map(static fn(string $key): string => (string)realpath(__DIR__."/..").'/cache/'.hash('sha256', 'value:v2:'.$key).'.cache', [$key, $expiredKey, $ageKey]);
$lockFile = cache_lock_path($key);
$themeFixture = (string)realpath(__DIR__."/..").'/cache/performance-theme-'.bin2hex(random_bytes(8));
try {
    check_performance(page_cache_read($key, 120, true) === null, 'A cold key unexpectedly hit.');
    $state =& request_cache_state();
    $owner = $state['@page-lock:'.$key] ?? null;
    check_performance(is_array($owner), 'File single-flight lock was not acquired.');
    unset($state['@page-lock:'.$key]);
    try {
        page_cache_read($key, 120, true);
        throw new LogicException('An anonymous contender was allowed to refresh a locked page.');
    } catch (ResponseHalt $halt) {
        check_performance($halt->response->status === 503, 'Backpressure returned the wrong status.');
    } finally {
        $state['@page-lock:'.$key] = $owner;
    }
    unset($state['@page-lock:'.$key]);
    $state['@entries'][$key] = ['written'=>time()-16, 'expires'=>time()-1, 'value'=>['stale']];
    $waitBefore = $state['@cache-wait-ms'] ?? 0;
    for ($i = 0; $i < 256; $i++) {
        check_performance(page_cache_read($key, 15, true, 60) === ['stale'], 'A stale contender missed the retained value.');
    }
    check_performance(page_cache_was_stale($key) && ($state['@cache-wait-ms'] ?? 0) === $waitBefore, 'A stale contender waited for the owner.');
    $state['@page-lock:'.$key] = $owner;
    page_cache_release('@page-lock:'.$key);
    define('LITEBBS_PUBLIC_MIRROR_MISS', true);
    check_performance(page_cache_read($key, 15, true, 60) === null && isset($state['@page-lock:'.$key]), 'The first stale mirror reader did not take ownership.');
    page_cache_write($key, [''], 15);
    check_performance(page_cache_read($key, 15) === [''] && !page_cache_was_stale($key), 'A refreshed page retained its stale marker.');
    reset_request_scoped_cache();
    check_performance(page_cache_read($key, 120) === [''], 'A negative cache entry was lost.');
    file_put_contents($files[1], json_encode(['written'=>time() - 16, 'expires'=>time() - 1, 'value'=>['expired']]));
    reset_request_scoped_cache();
    check_performance(read_cache($expiredKey, 120) === null, 'A reader extended an expired cache entry.');
    file_put_contents($files[2], json_encode(['written'=>time() - 20, 'expires'=>time() + 60, 'value'=>['older']]));
    check_performance(read_cache($ageKey, 10) === null && read_cache($ageKey, 120) === ['older'], 'Cache reads ignored the requested maximum age.');
    check_performance(read_cache_entry($ageKey, 10, 60)['fresh'] === false, 'A longer writer TTL hid stale data from a short-lived reader.');

    cached($expiredKey, 120, static function () use ($expiredKey): array {
        $inner = cached($expiredKey, 120, static fn(): array => ['inner']);
        check_performance($inner === ['inner'] && isset(request_cache_state()['@page-lock:'.$expiredKey]), 'Nested load released the outer lock.');
        return ['outer'];
    });
    reset_request_scoped_cache();
    check_performance(read_cache($expiredKey, 120) === ['outer'], 'Nested load replaced the published result.');

    mkdir($themeFixture, 0700);
    mkdir($themeFixture.'/first', 0700);
    mkdir($themeFixture.'/second', 0700);
    $code = '<?php echo "first";';
    file_put_contents($themeFixture.'/first/layout.php', $code);
    file_put_contents($themeFixture.'/second/layout.php', $code);
    $package = ['directory'=>$themeFixture.'/first', 'signature'=>hash('sha256', $key), 'php'=>['layout.php'=>hash('sha256', $code)]];
    check_performance(theme_verified_php_file($package, 'layout.php') === realpath($themeFixture.'/first/layout.php'), 'A valid theme file was rejected.');
    $package['directory'] = $themeFixture.'/second';
    check_performance(theme_verified_php_file($package, 'layout.php') === realpath($themeFixture.'/second/layout.php'), 'Theme verification reused another package root.');
    file_put_contents($themeFixture.'/second/layout.php', '<?php echo "other";');
    check_performance(theme_verified_php_file($package, 'layout.php') === null, 'A changed theme file bypassed verification.');
} finally {
    reset_request_scoped_cache();
    foreach (array_merge($files, [$lockFile, cache_lock_path($expiredKey)]) as $file) if (is_file($file)) unlink($file);
    if (is_dir($themeFixture)) remove_tree($themeFixture);
}

$regressions = [];
$regressions['Extension TTL per call'] = static function (): void {
    $dev = getenv('LITEBBS_EXT_DEV') === '1';
    foreach ([300, 60, 1, 300] as $seconds) {
        check_performance(extension_live_ttl($seconds) === ($dev ? 5 : max(5, $seconds)), 'Extension TTL leaked across calls.');
    }
};

$regressions['Conditional responses'] = static function (): void {
    $original = $_SERVER['HTTP_IF_NONE_MATCH'] ?? null;
    try {
        foreach (['*', '"old", W/"fresh"', '"fresh"'] as $header) {
            $_SERVER['HTTP_IF_NONE_MATCH'] = $header;
            check_performance(page_cache_not_modified('"fresh"'), 'HTML revalidation failed.');
            $response = extension_asset_http_response('js', 'fresh', static fn() => throw new RuntimeException('Unexpected asset read.'));
            check_performance($response->status === 304 && $response->body === '', 'Conditional asset returned a body.');
        }
        $_SERVER['HTTP_IF_NONE_MATCH'] = '"stale"';
        check_performance(!page_cache_not_modified('"fresh"'), 'Unrelated ETag matched.');
    } finally {
        if ($original === null) unset($_SERVER['HTTP_IF_NONE_MATCH']);
        else $_SERVER['HTTP_IF_NONE_MATCH'] = $original;
    }
};

$regressions['Mirror scope and freshness'] = static function (): void {
    check_performance(HtmlMirror::canonicalQuery('/search', ['q'=>' a b ']) === 'q=a%20b', 'Search key changed.');
    check_performance(HtmlMirror::canonicalQuery('/me', ['tab'=>'profile']) === 'tab=profile', 'Member tab not recognized.');
    check_performance(HtmlMirror::canonicalQuery('/messages', ['to'=>'alice']) === 'to=alice', 'Message query not recognized.');
    foreach ([['q'=>[]], ['q'=>'a', 'page'=>'2'], ['tab'=>'profile']] as $query) {
        check_performance(HtmlMirror::canonicalQuery('/search', $query) === null, 'Unexpected mirror query.');
    }
    $key = 'performance-mirror:'.bin2hex(random_bytes(16));
    $file = HtmlMirror::path('/'.$key, '');
    $path = LITEBBS_ROOT.'/cache/version-'.hash('sha256', $key);
    try {
        check_performance($file !== HtmlMirror::path('/'.$key, '', 'private'), 'Public and member mirrors overlap.');
        $versions = cache_versions([$key]);
        $expires = time() - 1;
        mirror_write_file($file, '/'.$key, '"example"', 'body', $versions, 10, 'text/html', 'public', 120, expiresAt: $expires);
        $metadata = json_decode(explode("\n", (string)file_get_contents($file), 2)[0], true);
        check_performance(($metadata['until'] ?? null) === $expires, 'Restored mirror lost the page expiry.');
        $returned = false;
        register_shutdown_function(static function () use (&$returned): void {
            check_performance($returned, 'Expired mirror was served after page expiry.');
        });
        HtmlMirror::serve($file, 'MIRROR', true, 120, 3600);
        $returned = true;
        $hint = HtmlMirror::guardHint($file);
        check_performance($hint !== '' && $hint === HtmlMirror::guard(), 'Missing embedded mirror generation.');
        $matches = new ReflectionMethod(HtmlMirror::class, 'versionsMatch');
        advance_local_cache_version($key);
        check_performance(!$matches->invoke(null, $file, $versions, $hint), 'Stale mirror reused after invalidation.');
        check_performance(HtmlMirror::verifiedGuard($versions) === '', 'Stale render accepted for publication.');
        check_performance($matches->invoke(null, $file, cache_versions([$key]), null), 'Current versions rejected.');
        check_performance(!$matches->invoke(null, $file, $versions, null), 'Sidecar reused across different generations.');
    } finally {
        foreach ([$path, $file, $file.'.g'] as $item) if (is_file($item)) unlink($item);
    }
};

foreach ([
    'optional trailing slash' => ['~^/demo/?$~', '/demo'],
    'trailing slash present' => ['~^/demo/?$~', '/demo/'],
    'case-insensitive modifier' => ['~^/demo$~i', '/DEMO'],
    'multiline modifier' => ['~^/demo$~m', "/before\n/demo"],
    'inline case-insensitive modifier' => ['~(?i)^/demo$~', '/DEMO'],
    'scoped case-insensitive modifier' => ['~^/(?i:demo)$~', '/DEMO'],
    'top-level alternation' => ['~^/first$|^/demo$~', '/demo'],
    'unanchored alternative' => ['~unanchored|^/demo$~', '/unanchored'],
    'optional literal' => ['~^/demos?$~', '/demo'],
    'zero-repeat literal' => ['~^/demo/*$~', '/demo'],
    'bounded quantifier' => ['~^/demos{0,2}$~', '/demo'],
    'ungreedy modifier' => ['~^/demo/?$~U', '/demo'],
    'inline ungreedy modifier' => ['~(?U)^/demos?$~', '/demo'],
    'lazy quantifier' => ['~^/demos??$~', '/demo'],
    'escaped delimiter' => ['/^\/demo\/?$/', '/demo'],
    'named capture' => ['#^/demo/(?P<slug>[a-z]+)$#', '/demo/topic', ['slug'=>'topic']],
] as $label => $case) {
    [$pattern, $path] = $case;
    $params = $case[2] ?? [];
    $regressions['Router '.$label] = static function () use ($pattern, $path, $params): void {
        $router = new Router();
        $container = new Container();
        $router->add('GET', $pattern, static fn(Request $request, Container $container, array $params): Response =>
            new Response(json_encode($params, JSON_THROW_ON_ERROR)));
        $response = $router->dispatch(new Request('GET', $path, [], [], [], [], [], []), $container);
        check_performance($response?->status === 200 && $response->body === json_encode($params, JSON_THROW_ON_ERROR), 'A valid route was filtered out or lost named parameters: '.$pattern);
        check_performance($router->dispatch(new Request('GET', '/unmatched', [], [], [], [], [], []), $container) === null, 'An unmatched path dispatched a handler: '.$pattern);
    };
}

$regressions['Router method handling'] = static function (): void {
    $router = new Router();
    $container = new Container();
    $router->add('GET', '~^/demo$~', static fn(Request $request): string => 'get:'.$request->method);
    $head = new Request('HEAD', '/demo', [], [], [], [], [], []);
    check_performance($router->dispatch($head, $container)?->body === 'get:GET' && $head->method === 'HEAD', 'HEAD did not fall back to GET and restore the request method.');

    $router->add('*', '~^/(?:wild|demo)$~', static fn(Request $request): string => 'wild:'.$request->method);
    foreach (['GET', 'HEAD', 'POST', 'CUSTOM'] as $method) {
        check_performance($router->dispatch(new Request($method, '/wild', [], [], [], [], [], []), $container)?->body === 'wild:'.$method, 'Wildcard routing lost the '.$method.' method.');
    }
    check_performance($router->dispatch($head, $container)?->body === 'wild:HEAD', 'HEAD wildcard handling was replaced by GET fallback.');
    $router->add('HEAD', '~^/demo$~', static fn(Request $request): string => 'head:'.$request->method);
    check_performance($router->dispatch($head, $container)?->body === 'head:HEAD' && $head->method === 'HEAD', 'An explicit HEAD route did not take priority over GET and wildcard routes.');
    $router->add('GET', '~^/later$~', static fn(): string => 'later');
    check_performance($router->dispatch(new Request('GET', '/later', [], [], [], [], [], []), $container)?->body === 'later', 'Late registration did not invalidate merged route candidates.');
};

$regressions['Router 405 Allow'] = static function (): void {
    $router = new Router();
    $container = new Container();
    $called = false;
    $router->add('GET', '~^/demo$~', static function () use (&$called): string { $called = true; return 'unexpected'; });
    $router->add('DELETE', '~^/other$~', static fn(): string => 'other');
    $response = $router->dispatch(new Request('POST', '/demo', [], [], [], [], [], []), $container);
    check_performance($response?->status === 405 && !$called, 'POST to a GET route did not return 405 without running the handler.');
    $allowed = array_map('trim', explode(',', $response->headers()['Allow'] ?? ''));
    sort($allowed);
    check_performance($allowed === ['GET', 'HEAD'], 'Allow must include GET and implicit HEAD, without unrelated methods or duplicates.');
    check_performance($router->dispatch(new Request('POST', '/missing', [], [], [], [], [], []), $container) === null, 'An unknown path incorrectly returned 405.');
};

$regressions['Cache version order and duplicates'] = static function (): void {
    $prefix = 'performance-versions:'.bin2hex(random_bytes(16));
    $a = $prefix.':a';
    $b = $prefix.':b';
    $paths = array_map(static fn(string $key): string => (string)realpath(__DIR__."/..").'/cache/version-'.hash('sha256', $key), [$a, $b]);
    try {
        foreach ($paths as $path) check_performance(file_put_contents($path, '17') !== false, 'Cannot seed a version fixture.');
        check_performance(cache_versions([$a, $b, $a, '', null, 7, $b]) === [$a=>17, $b=>17], 'A cold version batch did not retain distinct keys and deduplicate repeated keys.');
        reset_request_scoped_cache();
        check_performance(cache_version($b) === 17, 'Cannot memoize the second version key.');
        check_performance(cache_versions([$a, $b]) === [$a=>17, $b=>17], 'A memoized second key reordered the version batch or equal versions lost a key.');
        reset_request_scoped_cache();
        cache_version($b);
        check_performance(cache_versions([$a, $b, $a, '', null, 7, $b]) === [$a=>17, $b=>17], 'Duplicate version keys were not deduplicated in first-occurrence order.');
        check_performance(cache_versions([]) === [], 'An empty version batch returned entries.');
        check_performance(cache_version('') === 1, 'An empty version key must return the default generation.');
        $state =& request_cache_state();
        $state['@entries']['123'] = ['value'=>['numeric']];
        forget_request_cache_entries(['unrelated']);
        check_performance(isset($state['@entries']['123']), 'Unrelated invalidation removed a numeric cache key.');
        forget_request_cache_entries(['123']);
        check_performance(!isset($state['@entries']['123']), 'Numeric cache key was not invalidated.');
        $state['456'] = ['value'=>['numeric']];
    } finally {
        reset_request_scoped_cache();
        foreach ($paths as $path) if (is_file($path)) unlink($path);
    }
};

$regressions['Local version file authority across requests'] = static function (): void {
    $key = 'performance-version:'.bin2hex(random_bytes(16));
    $path = (string)realpath(__DIR__."/..").'/cache/version-'.hash('sha256', $key);
    $process = null;
    $pipes = [];
    try {
        $before = advance_local_cache_version($key);
        // Relative argv avoids Windows code-page conversion of non-ASCII checkout paths.
        $root = str_replace('\\', '/', (string)realpath(__DIR__."/.."));
        $binary = str_replace('\\', '/', PHP_BINARY);
        if (str_starts_with($binary, $root.'/')) $binary = substr($binary, strlen($root) + 1);
        $process = proc_open([$binary, '-n', 'scripts/check-performance.php', '--advance-local-version', $key],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, (string)realpath(__DIR__."/.."), null, ['bypass_shell'=>true]);
        check_performance(is_resource($process), 'Cannot start the local version writer.');
        fclose($pipes[0]);
        $deadline = microtime(true) + 5;
        do {
            $status = proc_get_status($process);
            if (!$status['running']) break;
            check_performance(microtime(true) < $deadline, 'The local version writer timed out.');
            usleep(10000);
        } while (true);
        $output = trim((string)stream_get_contents($pipes[1]));
        $errors = trim((string)stream_get_contents($pipes[2]));
        check_performance($status['exitcode'] === 0 && ctype_digit($output), 'The local version writer failed: '.$errors.' '.$output);
        $after = (int)$output;
        check_performance($after > $before && (int)file_get_contents($path) === $after, 'The child did not advance the authoritative version file.');
        check_performance(local_cache_version($key) === $before, 'The current request unexpectedly lost its memoized version.');
        foreach (['local_cache_version', 'cache_version'] as $reader) {
            // Force a stale APCu entry without depending on its short production TTL.
            RuntimeCache::put('version:'.$key, $before, 60);
            reset_request_scoped_cache();
            check_performance($reader($key) === $after, $reader.' read a stale local version instead of the child-written file in a new request.');
        }
    } finally {
        if (is_resource($process)) {
            if (proc_get_status($process)['running']) proc_terminate($process);
        }
        foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
        if (is_resource($process)) proc_close($process);
        reset_request_scoped_cache();
        // Full-key files belong to this fixture; version-write/refresh-guard stripes are shared.
        foreach (array_merge([$path, $path.'.lock'], glob($path.'.*.tmp') ?: []) as $file) if (is_file($file)) unlink($file);
    }
};

$regressions['Old cache lock cleanup'] = static function (): void {
    $prefix = 'performance-lock:'.bin2hex(random_bytes(16));
    $heldKey = $prefix.':held';
    $stateKey = '@page-lock:'.$heldKey;
    $idle = cache_lock_path($prefix.':idle');
    $held = cache_lock_path($heldKey);
    $recent = cache_lock_path($prefix.':recent');
    $unrelated = (string)realpath(__DIR__."/..").'/cache/performance-lock-'.bin2hex(random_bytes(16)).'.lock';
    $guard = (string)realpath(__DIR__."/..").'/cache/refresh-guard-'.substr(hash('sha256', $heldKey), 0, 2).'.lock';
    try {
        foreach ([$idle, $recent, $unrelated] as $file) check_performance(file_put_contents($file, '') !== false, 'Cannot create a lock fixture.');
        check_performance(acquire_local_cache_lock($heldKey, $stateKey) === true, 'Cannot hold the cleanup lock fixture.');
        foreach ([$idle, $held, $unrelated] as $file) check_performance(touch($file, time() - 259200), 'Cannot age a lock fixture.');
        $removed = clean_old_cache_locks();
        clearstatcache();
        check_performance($removed >= 1 && !is_file($idle), 'An old idle cache lock was not deleted.');
        check_performance(is_file($held), 'Cleanup deleted a cache lock while its handle was locked.');
        check_performance(is_file($recent) && is_file($unrelated), 'Cleanup deleted a recent lock or an unrelated filename.');
        check_performance(is_file($guard), 'Cleanup deleted a shared striped acquisition guard.');
        page_cache_release($stateKey);
        clean_old_cache_locks();
        clearstatcache();
        check_performance(!is_file($held), 'An old cache lock remained after its owner released it.');
    } finally {
        page_cache_release($stateKey);
        foreach ([$idle, $held, $recent, $unrelated] as $file) if (is_file($file)) unlink($file);
    }
};

$regressions['ResponseHalt timing headers'] = static function (): void {
    $timingHeaders = getenv('LITEBBS_TIMING_HEADERS');
    try {
        putenv('LITEBBS_TIMING_HEADERS=1');
        $kernel = (new Kernel())->middleware(new RequestObservabilityMiddleware());
        $normal = new Response('normal');
        $halted = (new Response('busy', 429))->header('Retry-After', '1');
        $kernel->router->add('GET', '~^/performance-ok$~', static fn(): Response => $normal);
        $kernel->router->add('GET', '~^/performance-halt$~', static function () use ($halted): never { throw new ResponseHalt($halted); });
        foreach (['/performance-ok'=>$normal, '/performance-halt'=>$halted] as $path => $expected) {
            $response = $kernel->handle(new Request('GET', $path, [], [], [], [], [], []));
            check_performance($response === $expected, 'Observability replaced the response for '.$path);
            $timing = $response->headers()['Server-Timing'] ?? '';
            check_performance(preg_match('/(?:^|, )php;dur=\d+(?:\.\d+)?(?:,|$)/', $timing) === 1
                && preg_match('/(?:^|, )dispatch;dur=\d+(?:\.\d+)?(?:,|$)/', $timing) === 1, 'Missing or invalid Server-Timing on '.$path);
        }
        check_performance($halted->status === 429 && $halted->body === 'busy' && ($halted->headers()['Retry-After'] ?? '') === '1', 'Timing instrumentation changed the halted response.');
    } finally {
        putenv($timingHeaders === false ? 'LITEBBS_TIMING_HEADERS' : 'LITEBBS_TIMING_HEADERS='.$timingHeaders);
    }
};

$regressions['Legacy non-UTF-8 cache values'] = static function (): void {
    $key = 'performance-utf8:'.bin2hex(random_bytes(16));
    $path = (string)realpath(__DIR__."/..").'/cache/'.hash('sha256', 'value:v2:'.$key).'.cache';
    try {
        write_cache($key, ['title'=>"\xd0\xd4\xc4\xdc"], 60);
        check_performance(is_file($path), 'A cache entry with invalid UTF-8 was not published.');
        reset_request_scoped_cache();
        $read = read_cache($key, 60);
        check_performance(is_array($read) && is_string($read['title'] ?? null) && mb_check_encoding($read['title'], 'UTF-8'), 'Invalid UTF-8 was not substituted in the cache entry.');
    } finally {
        reset_request_scoped_cache();
        if (is_file($path)) unlink($path);
    }
};

$regressions['Cache value and generation isolation'] = static function (): void {
    $name = 'test:'.bin2hex(random_bytes(12));
    $key = '@version:'.$name;
    $path = LITEBBS_ROOT.'/cache/'.hash('sha256', 'value:v2:'.$key).'.cache';
    try {
        $version = cache_version($name);
        write_cache($key, ['value'], 60);
        check_performance(cache_version($name) === $version && read_cache($key) === ['value'], 'Data collided with generation metadata.');
    } finally {
        @unlink($path);
    }
};

$regressions['Request UTF-8 validation'] = static function (): void {
    check_performance(request_values_utf8_valid(['q'=>"\xe6\x80\xa7\xe8\x83\xbd", 'nested'=>['value'=>"\xe5\x80\xbc"]]), 'Valid UTF-8 request values were rejected.');
    check_performance(!request_values_utf8_valid(['q'=>"\xd6\xd8"]), 'Invalid UTF-8 in a query value was accepted.');
    check_performance(!request_values_utf8_valid(['nested'=>['body'=>"\xff"]]), 'Invalid UTF-8 in a nested request value was accepted.');
};

$failures = 0;
foreach ($regressions as $label => $regression) {
    try {
        $regression();
    } catch (Throwable $error) {
        $failures++;
        fwrite(STDERR, $label.': '.$error->getMessage()."\n");
    } finally {
        reset_request_scoped_cache();
    }
}
if ($failures > 0) {
    fwrite(STDERR, $failures." performance regression group(s) failed.\n");
    exit(1);
}

echo "Performance regression checks passed.\n";
