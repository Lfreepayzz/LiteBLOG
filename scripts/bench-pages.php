<?php
declare(strict_types=1);

/**
 * Millisecond budget verifier for a running LiteBBS server.
 *
 * Usage (from the project root, on the machine that serves the site):
 *   php scripts/bench-pages.php [base-url] [rounds]
 *   LITEBBS_BENCH_COOKIE='lbbs=...' php scripts/bench-pages.php
 *
 * Without a cookie every route measures the anonymous mirror/page-cache path.
 * Set LITEBBS_BENCH_COOKIE to a valid session cookie to measure the dynamic
 * (BYPASS) path that logged-in browsers hit. Sessions are bound to the
 * User-Agent, so pass the same LITEBBS_BENCH_UA the session was created with;
 * otherwise the server treats the cookie as stolen and signs it out. The
 * budget defaults to p95<=20ms and can be changed with LITEBBS_BENCH_BUDGET_MS.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}
if (!extension_loaded('curl')) {
    throw new RuntimeException('ext-curl is required.');
}
require (string)realpath(__DIR__."/..").'/app/kernel.php';

$base = rtrim((string)($argv[1] ?? (getenv('LITEBBS_BENCH_BASE') ?: 'http://127.0.0.1:8080')), '/');
if (!preg_match('~^https?://[^/]+$~', $base)) {
    throw new InvalidArgumentException('Base URL must look like http://host:port.');
}
$rounds = max(10, min(1000, (int)($argv[2] ?? 300)));
$budgetMs = max(1.0, (float)(getenv('LITEBBS_BENCH_BUDGET_MS') ?: 20));
$cookie = trim((string)getenv('LITEBBS_BENCH_COOKIE'));
$userAgent = (string)(getenv('LITEBBS_BENCH_UA') ?: '');

$handle = curl_init();
$requestHeaders = [];
if ($cookie !== '') $requestHeaders[] = 'Cookie: '.$cookie;
if ($userAgent !== '') $requestHeaders[] = 'User-Agent: '.$userAgent;
curl_setopt_array($handle, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT_MS => 5000,
    CURLOPT_PROXY => '',
    CURLOPT_ENCODING => '',
    CURLOPT_HTTPHEADER => $requestHeaders,
    CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers): int {
        $parts = explode(':', $line, 2);
        if (count($parts) === 2) $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
        return strlen($line);
    },
]);
$request = static function (string $url) use ($handle, &$headers): array {
    $headers = [];
    curl_setopt($handle, CURLOPT_URL, $url);
    $body = curl_exec($handle);
    return [
        'code' => (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
        'ms' => (float)curl_getinfo($handle, CURLINFO_TOTAL_TIME) * 1000,
        'body' => is_string($body) ? $body : '',
        'cache' => (string)($headers['x-litebbs-page-cache'] ?? ''),
        'timing' => (string)($headers['server-timing'] ?? ''),
    ];
};

$home = $request($base.'/');
if ($home['code'] !== 200) {
    fwrite(STDERR, "Homepage returned HTTP {$home['code']}; is the server running at {$base}?\n");
    exit(1);
}
$routing = h('SELECT t.id,t.category_id FROM topics t JOIN categories c ON c.id=t.category_id WHERE t.status="normal" AND c.is_visible=1 ORDER BY t.last_post_at DESC LIMIT 1')->fetch();
$routes = ['主页首页' => '/'];
if (is_array($routing)) {
    $routes['文章页'] = '/t/'.(int)$routing['id'];
    $routes['分区首页'] = '/c/'.(int)$routing['category_id'];
}
$routes['主页第2页'] = '/forum-2';
$routes['搜索页'] = '/search';
$routes['登录页'] = '/login';
$routes['静态资源'] = '/assets/index.svg';
if (preg_match('~href="(/theme-assets/[^"]+\.css\?v=[a-f0-9]+)"~', $home['body'], $match)) {
    $routes['主题样式'] = html_entity_decode($match[1], ENT_QUOTES);
}

// The mirror fast path exits before the framework can emit Server-Timing, so
// probe a dynamic route to report the runtime's OPcache/cache backend.
$probe = $request($base.'/login');
$timing = str_contains($probe['timing'], 'opcache') ? $probe['timing'] : $home['timing'];
$opcache = preg_match('~opcache;desc="?(on|off)"?~', $timing, $match) ? $match[1] : 'unknown';
$backend = preg_match('~cache;desc="?([^",]+)"?~', $timing, $match) ? $match[1] : 'unknown';
printf("base=%s rounds=%d budget=p95<=%.0fms opcache=%s cache=%s session=%s\n\n", $base, $rounds, $budgetMs, $opcache, $backend, $cookie === '' ? 'none' : 'cookie');

$table = [];
$failed = false;
foreach ($routes as $label => $path) {
    for ($i = 0; $i < 3; $i++) $request($base.$path);
    $times = [];
    $codes = [];
    $states = [];
    for ($i = 0; $i < $rounds; $i++) {
        $sample = $request($base.$path);
        $codes[$sample['code']] = ($codes[$sample['code']] ?? 0) + 1;
        if ($sample['code'] !== 200) continue;
        $times[] = $sample['ms'];
        $state = preg_split('~\s*;\s*~', $sample['cache'])[0] ?? '';
        $state = $state !== '' ? $state : 'dynamic';
        $states[$state] = ($states[$state] ?? 0) + 1;
    }
    if ($times === []) {
        printf("%-10s FAIL (http: %s)\n", $label, json_encode($codes, JSON_UNESCAPED_UNICODE));
        $failed = true;
        continue;
    }
    sort($times, SORT_NUMERIC);
    $pick = static fn(float $q): float => $times[max(0, (int)ceil(count($times) * $q) - 1)];
    $row = ['route' => $label, 'path' => $path, 'requests' => count($times), 'p50_ms' => round($pick(0.50), 2),
        'p95_ms' => round($pick(0.95), 2), 'p99_ms' => round($pick(0.99), 2), 'max_ms' => round(max($times), 2),
        'cache' => $states, 'http' => $codes];
    $table[] = $row;
    $ok = count($times) === $rounds && $row['p95_ms'] <= $budgetMs;
    if (count($times) !== $rounds) printf("%s HTTP: %s\n", $label, json_encode($codes));
    if (!$ok) $failed = true;
    printf("%-10s p50 %6.2f  p95 %6.2f  p99 %6.2f  max %7.2f  %s  %s\n", $label,
        $row['p50_ms'], $row['p95_ms'], $row['p99_ms'], $row['max_ms'], $ok ? 'PASS' : 'FAIL',
        implode(',', array_keys($states)));
}
$directory = (string)realpath(__DIR__."/..").'/cache/performance-audit';
if (!is_dir($directory)) @mkdir($directory, 0700, true);
$json = json_encode(['base' => $base, 'rounds' => $rounds, 'budget_ms' => $budgetMs, 'opcache' => $opcache,
    'cache_backend' => $backend, 'session_cookie' => $cookie !== '', 'routes' => $table], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if (is_string($json)) @file_put_contents($directory.'/pages-'.substr(hash('sha256', $base), 0, 8).'.json', $json."\n");
fwrite(STDOUT, $failed ? "\nBudget missed on at least one route.\n" : "\nEvery route stayed within the millisecond budget.\n");
exit($failed ? 1 : 0);
