<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

$root = (string)realpath(__DIR__."/..");
$mode = $argv[1] ?? 'current';
if ($mode === '--owner') {
    $fixture = realpath((string)($argv[2] ?? ''));
    $base = realpath($root.'/cache/performance-audit');
    if ($fixture === false || $base === false || !str_starts_with($fixture, $base.DIRECTORY_SEPARATOR)) exit(1);
    require $fixture.'/app/core.php';
    putenv('LITEBBS_REDIS_HOST');
    $key = (string)$argv[3];
    if (page_cache_read($key, 60) !== null) exit(1);
    fwrite(STDOUT, "ready\n");
    fflush(STDOUT);
    if (trim((string)fgets(STDIN)) !== 'publish') exit(1);
    $publishStarted = hrtime(true);
    usleep(2000);
    page_cache_write($key, ['published'], 60);
    fwrite(STDERR, (string)((hrtime(true) - $publishStarted) / 1e6));
    fwrite(STDOUT, "published\n");
    exit;
}
if (!in_array($mode, ['baseline', 'current'], true)) throw new InvalidArgumentException('Use baseline or current.');
$label = $argv[2] ?? $mode;
if (!preg_match('/^[a-z0-9-]{1,40}$/D', $label)) throw new InvalidArgumentException('Invalid result label.');
$fixture = $root.'/cache/performance-audit/cache-'.$label;
if (is_file($fixture.'/results.json')) throw new RuntimeException('Benchmark results already exist: '.$fixture);
foreach ([$fixture.'/app', $fixture.'/cache'] as $directory) {
    if (!is_dir($directory) && !mkdir($directory, 0700, true)) throw new RuntimeException('Cannot create benchmark directory.');
}
$coreSource = $mode === 'baseline' ? $root.'/cache/performance-audit/cache-baseline/app/core.php' : $root.'/app/core.php';
if (!is_file($coreSource)) throw new RuntimeException('Baseline core snapshot is missing; refusing to label current code as baseline.');
foreach (['core.php', 'version.php', 'mirror.php', 'plugin.php', 'template.php'] as $file) {
    $target = $fixture.'/app/'.$file;
    $source = in_array($file, ['plugin.php', 'template.php'], true) ? $root.'/app/'.$file : dirname($coreSource).'/'.$file;
    if ($source !== $target && !copy($source, $target)) throw new RuntimeException('Cannot snapshot '.$file);
}
require $fixture.'/app/core.php';
// A timed-out reader renders a themed 503 before throwing ResponseHalt.
require $fixture.'/app/plugin.php';
require $fixture.'/app/template.php';
require $root.'/404.php';
define('LITEBBS_FRAMEWORK_DISPATCH', true);
putenv('LITEBBS_REDIS_HOST');
$budget = filter_var($argv[3] ?? 15, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0,'max_range'=>1000]]);
if ($budget === false) throw new InvalidArgumentException('Wait budget must be 0..1000 ms.');
putenv('LITEBBS_PAGE_CACHE_WAIT_MS='.$budget);

function cache_benchmark_summary(array $values): array
{
    sort($values, SORT_NUMERIC);
    $result = ['samples'=>count($values)];
    foreach (['median'=>0.5, 'p95'=>0.95, 'p99'=>0.99] as $name=>$fraction) {
        $result[$name.'_ms'] = round($values[max(0, (int)ceil(count($values) * $fraction) - 1)], 4);
    }
    $result['max_ms'] = round(max($values), 4);
    return $result;
}

$waits = [];
$publishes = [];
$timeouts = 0;
for ($sample = 0; $sample < 30; $sample++) {
    $key = 'contended:'.bin2hex(random_bytes(8));
    $ownerLog = $fixture.'/owner-'.$sample.'.log';
    $ownerErrors = $fixture.'/owner-'.$sample.'.err';
    $process = proc_open([PHP_BINARY, '-n', 'scripts/bench-cache.php', '--owner', 'cache/performance-audit/cache-'.$label, $key],
        [['pipe', 'r'], ['file', $ownerLog, 'w'], ['file', $ownerErrors, 'w']], $pipes, $root, null, ['bypass_shell'=>true]);
    if (!is_resource($process)) throw new RuntimeException('Owner failed to start.');
    try {
        $deadline = microtime(true) + 5;
        while (trim((string)@file_get_contents($ownerLog)) !== 'ready') {
            if (microtime(true) >= $deadline) throw new RuntimeException('Owner readiness timed out.');
            if (!proc_get_status($process)['running']) throw new RuntimeException('Owner failed: '.@file_get_contents($ownerErrors));
            usleep(1000);
        }
        reset_request_scoped_cache();
        fwrite($pipes[0], "publish\n");
        fflush($pipes[0]);
        fclose($pipes[0]);
        unset($pipes[0]);
        $started = hrtime(true);
        try { $value = page_cache_read($key, 60, true); }
        catch (\LiteBBS\Framework\ResponseHalt $error) {
            if ($error->response->status !== 503) throw $error;
            $timeouts++;
            $value = null;
        }
        $waits[] = (hrtime(true) - $started) / 1e6;
        if ($value !== null && $value !== ['published']) throw new RuntimeException('Contender received incorrect content.');
        $deadline = microtime(true) + 5;
        do {
            $ownerStatus = proc_get_status($process);
            if (!$ownerStatus['running']) break;
            if (microtime(true) >= $deadline) throw new RuntimeException('Owner publication timed out.');
            usleep(1000);
        } while (true);
        $ownerOutput = trim((string)file_get_contents($ownerLog));
        $ownerError = (string)file_get_contents($ownerErrors);
        if ($ownerStatus['exitcode'] !== 0 || $ownerOutput !== "ready\npublished") throw new RuntimeException('Owner failed: '.$ownerOutput.' '.$ownerError);
        $publishes[] = (float)$ownerError;
        if (read_cache($key, 60) !== ['published']) throw new RuntimeException('Published content is missing.');
    } finally {
        foreach ($pipes as $pipe) fclose($pipe);
        if (proc_get_status($process)['running']) proc_terminate($process);
        proc_close($process);
        @unlink($ownerLog);
        @unlink($ownerErrors);
    }
}

write_cache('warm', [str_repeat('x', 16384)], 60);
$warm = [];
for ($sample = 0; $sample < 2000; $sample++) {
    reset_request_scoped_cache();
    $started = hrtime(true);
    $value = read_cache('warm', 60);
    $warm[] = (hrtime(true) - $started) / 1e6;
    if (strlen($value[0] ?? '') !== 16384) throw new RuntimeException('Warm cache content is invalid.');
}
$result = ['php'=>PHP_VERSION, 'backend'=>'file', 'opcache'=>function_exists('opcache_get_status') && opcache_get_status(false) !== false,
    'scope'=>'Cache microbenchmark and replay of legacy/current template algorithm; not whole application or HTTP/database latency.',
    'source_sha256'=>['core'=>hash_file('sha256', $fixture.'/app/core.php'), 'plugin'=>hash_file('sha256', $root.'/app/plugin.php'),
        'template'=>hash_file('sha256', $root.'/app/template.php'), 'benchmark'=>hash_file('sha256', __FILE__)],
    'owner_requested_sleep_us'=>2000, 'wait_budget_ms'=>$budget, 'contended_read'=>cache_benchmark_summary($waits),
    'contended_503_count'=>$timeouts, 'owner_delay_and_publish'=>cache_benchmark_summary($publishes),
    'warm_16k_read'=>cache_benchmark_summary($warm), 'peak_bytes'=>memory_get_peak_usage(true)];

$directory = $root.'/templates/defaultbbs';
$expected = hash_file('sha256', $directory.'/layout.php');
$legacyVerify = static function (array $package, string $relative): ?string {
    $cacheKey = 'theme-php:'.$package['signature'].':'.$relative;
    $cached = null;
    if (\LiteBBS\Framework\RuntimeCache::get($cacheKey, $cached) && is_string($cached)) return $cached;
    $stored = read_cache($cacheKey, 2);
    if (isset($stored[0]) && is_string($stored[0]) && is_file($stored[0])) return $stored[0];
    $file = extension_secure_runtime_file((string)$package['directory'], $relative);
    if ($file === null || !hash_equals($package['php'][$relative], (string)@hash_file('sha256', $file))) return null;
    write_cache($cacheKey, [$file], 2);
    \LiteBBS\Framework\RuntimeCache::put($cacheKey, $file, 2);
    return $file;
};
$verify = $mode === 'baseline' ? $legacyVerify : 'theme_verified_php_file';
$coldViews = [];
for ($sample = 0; $sample < 30; $sample++) {
    reset_request_scoped_cache();
    $package = ['directory'=>$directory, 'signature'=>hash('sha256', $mode.':'.$sample), 'php'=>['layout.php'=>$expected]];
    $started = hrtime(true);
    if ($verify($package, 'layout.php') !== realpath($directory.'/layout.php')) throw new RuntimeException('Template validation failed.');
    $coldViews[] = (hrtime(true) - $started) / 1e6;
}
$result['uncached_template_verification'] = cache_benchmark_summary($coldViews);
$result['peak_bytes'] = memory_get_peak_usage(true);
$encoded = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
file_put_contents($fixture.'/results.json', $encoded);
fwrite(STDOUT, $encoded);
