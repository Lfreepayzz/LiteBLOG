<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
if (!extension_loaded('curl')) throw new RuntimeException('ext-curl is required.');
$root = (string)realpath(__DIR__."/..");
$output = $root.'/cache/performance-audit/http';
if (!is_dir($output) && !mkdir($output, 0700, true)) throw new RuntimeException('Cannot create result directory.');
$port = (int)($argv[1] ?? 18987);
$requests = max(100, min(100000, (int)($argv[2] ?? 2000)));
$concurrency = max(1, min(100, (int)($argv[3] ?? 10)));
if ($port < 1024 || $port > 65535) throw new InvalidArgumentException('Invalid port.');
$runtime = dirname(PHP_BINARY);
$server = proc_open([PHP_BINARY, '-n', '-d', 'extension_dir='.$runtime.'/ext', '-d', 'extension=mbstring',
    '-d', 'zend_extension='.$runtime.'/ext/php_opcache.dll', '-d', 'opcache.enable_cli=1',
    '-S', '127.0.0.1:'.$port, 'index.php'],
    [['pipe', 'r'], ['file', $output.'/server.log', 'a'], ['file', $output.'/server-errors.log', 'a']], $pipes, $root,
    null, ['bypass_shell'=>true]);
if (!is_resource($server)) throw new RuntimeException('Cannot start local HTTP server.');
$url = 'http://127.0.0.1:'.$port.'/assets/index.svg';
$expected = hash_file('sha256', $root.'/assets/index.svg');
$multi = curl_multi_init();
$handles = [];
$ttfb = [];
$durations = [];
$errors = 0;
$statusCounts = [];
$issued = 0;
try {
    fclose($pipes[0]);
    $ready = false;
    $deadline = microtime(true) + 5;
    do {
        $probe = curl_init($url);
        curl_setopt_array($probe, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT_MS=>200, CURLOPT_PROXY=>'']);
        $body = curl_exec($probe);
        $ready = is_string($body) && curl_getinfo($probe, CURLINFO_RESPONSE_CODE) === 200 && hash('sha256', $body) === $expected;
        curl_close($probe);
        if (!$ready) usleep(10000);
    } while (!$ready && microtime(true) < $deadline);
    if (!$ready) throw new RuntimeException('HTTP server did not return the expected asset.');
    $initialStatus = proc_get_status($server);
    $started = hrtime(true);
    $enqueue = static function () use (&$issued, &$handles, $requests, $url, $multi): void {
        if ($issued >= $requests) return;
        $handle = curl_init($url);
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT_MS=>3000, CURLOPT_PROXY=>'']);
        $handles[spl_object_id($handle)] = $handle;
        curl_multi_add_handle($multi, $handle);
        $issued++;
    };
    for ($i = 0; $i < $concurrency; $i++) $enqueue();
    do {
        if (curl_multi_exec($multi, $active) !== CURLM_OK) throw new RuntimeException('HTTP load generator failed.');
        while ($completed = curl_multi_info_read($multi)) {
            $handle = $completed['handle'];
            $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $body = curl_multi_getcontent($handle);
            $statusCounts[$status] = ($statusCounts[$status] ?? 0) + 1;
            if ($completed['result'] !== CURLE_OK || $status !== 200 || hash('sha256', $body) !== $expected) $errors++;
            $ttfb[] = curl_getinfo($handle, CURLINFO_STARTTRANSFER_TIME) * 1000;
            $durations[] = curl_getinfo($handle, CURLINFO_TOTAL_TIME) * 1000;
            curl_multi_remove_handle($multi, $handle);
            unset($handles[spl_object_id($handle)]);
            curl_close($handle);
            $enqueue();
        }
        if ($handles) curl_multi_select($multi, 0.05);
    } while ($handles);
    $seconds = (hrtime(true) - $started) / 1e9;
    $summarize = static function (array $values): array {
        sort($values, SORT_NUMERIC);
        return ['median_ms'=>round($values[(int)ceil(count($values) * 0.5) - 1], 3),
            'p95_ms'=>round($values[(int)ceil(count($values) * 0.95) - 1], 3),
            'p99_ms'=>round($values[(int)ceil(count($values) * 0.99) - 1], 3), 'max_ms'=>round(max($values), 3)];
    };
    $result = ['scope'=>'Real HTTP static asset fast path only; no application, session, database or FPM capacity claim.',
        'php'=>PHP_VERSION, 'server'=>'Windows PHP built-in server, one worker, OPcache enabled', 'server_pid'=>$initialStatus['pid'],
        'requests'=>$requests, 'concurrency'=>$concurrency, 'seconds'=>round($seconds, 3), 'requests_per_second'=>round($requests / $seconds, 2),
        'errors'=>$errors, 'http_statuses'=>$statusCounts, 'ttfb'=>$summarize($ttfb), 'total'=>$summarize($durations)];
    $json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    file_put_contents($output.'/results-c'.$concurrency.'-n'.$requests.'.json', $json);
    fwrite(STDOUT, $json);
} finally {
    foreach ($handles as $handle) { curl_multi_remove_handle($multi, $handle); curl_close($handle); }
    curl_multi_close($multi);
    proc_terminate($server);
    proc_close($server);
}
