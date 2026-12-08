<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__.'/bench-business.php';

function soak_growth(array $baseline, array $tail, array $limits, int $required): array {
    if (count($tail) < $required) return [];
    $failed = [];
    foreach ($limits as $metric=>$limit) {
        $exceeded = true;
        foreach ($tail as $window) $exceeded = $exceeded && $window[$metric] - $baseline[$metric] > $limit;
        if ($exceeded) $failed[] = $metric;
    }
    return $failed;
}
function soak_db_slot(float $elapsed, float $next): array {
    $late = max(0.0, $elapsed - $next);
    $missed = (int)floor($late);
    return ['lateness'=>$late, 'missed'=>$missed, 'next'=>$next + $missed + 1];
}
function soak_stability(bool $violation, bool $telemetry, bool $enough): ?bool {
    return $violation ? false : ($telemetry && $enough ? true : null);
}
function soak_classify_sample(array $sample): array {
    if ($sample['curl_result'] === CURLE_ABORTED_BY_CALLBACK) {
        $sample['cancellation'] = true;
        $sample['observed_status'] = $sample['status'] ?: null;
        $sample['status'] = 'cancelled';
        $sample['reasons'] = ['harness_cancellation'];
    }
    return $sample;
}
function soak_database(array $ctx): array {
    $fixture = $ctx['fixture']; $admin = $fixture['admin'] ?? [];
    if (($admin['host'] ?? '') !== '127.0.0.1' || (int)($admin['port'] ?? 0) !== 13387 || empty($admin['user']) || !isset($admin['pass'])) throw new RuntimeException('Only owned fixture admin credentials are accepted.');
    $pdo = new PDO('mysql:host=127.0.0.1;port=13387;dbname='.$fixture['database']['name'].';charset=utf8mb4', $admin['user'], $admin['pass'],
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT=>2, PDO::ATTR_PERSISTENT=>false]);
    $server = $pdo->query('SELECT DATABASE() AS db,@@port AS port,@@datadir AS datadir,@@tmpdir AS tmpdir,@@pid_file AS pid_file,@@max_connections AS max_connections,VERSION() AS version,CONNECTION_ID() AS observer_connection_id')->fetch();
    if ($server['db'] !== $fixture['database']['name'] || (int)$server['port'] !== 13387 || !str_contains($server['version'], 'MariaDB')) throw new RuntimeException('Refusing a non-fixture database server.');
    $runtime = audit_path('cache/performance-audit/runtime-db');
    foreach (['datadir','tmpdir','pid_file'] as $key) if (!str_starts_with(strtolower((string)realpath($server[$key])), strtolower($runtime.DIRECTORY_SEPARATOR))) throw new RuntimeException('Database files are outside owned runtime-db.');
    $registry = json_decode((string)file_get_contents(local_input('cache/performance-audit/runtime-db/process.json')), true, 32, JSON_THROW_ON_ERROR);
    if (trim((string)file_get_contents($server['pid_file'])) !== (string)$registry['pid']) throw new RuntimeException('Database PID file and registry differ.');
    $pdo->exec('SET SESSION max_statement_time=10');
    $countStarted = hrtime(true);
    $counts = $pdo->query('SELECT (SELECT COUNT(*) FROM topics) AS topics,(SELECT COUNT(*) FROM posts) AS posts,(SELECT COUNT(*) FROM users) AS users')->fetch();
    foreach (['topics','posts','users'] as $key) if ((int)$counts[$key] !== (int)($fixture['counts'][$key] ?? -1)) throw new RuntimeException('Real fixture counts differ from manifest; no fixture refresh is performed.');
    $countMilliseconds = (hrtime(true) - $countStarted) / 1e6;
    $pdo->exec('SET SESSION max_statement_time=1');
    unset($server['datadir'], $server['tmpdir'], $server['pid_file']);
    return [$pdo, $server + ['counts'=>$counts, 'count_check_ms'=>$countMilliseconds, 'observer'=>'One independent nonpersistent admin PDO, read-only sampling; excluded from fixture-scoped counts. GLOBAL STATUS includes this observer and other clients.']];
}
function soak_statement_timeout(PDOException $error): bool {
    return ($error->errorInfo[0] ?? null) === '70100' && (int)($error->errorInfo[1] ?? 0) === 1969;
}
function soak_db_query(PDO $pdo, string $source, string $sql, string $evidence, array $context): array {
    $started = hrtime(true);
    $cost = $context + ['source'=>$source,'query'=>$sql,'started_utc'=>gmdate('c'),'completed'=>false,'rows'=>null,'recoverable_timeout'=>false];
    $rows = null;
    try {
        $statement = $pdo->query($sql);
        try { $rows = $statement->fetchAll(PDO::FETCH_ASSOC); }
        finally { $statement->closeCursor(); }
        $cost['completed'] = true; $cost['rows'] = count($rows);
    } catch (PDOException $error) {
        $rows = null;
        $cost['sqlstate'] = $error->errorInfo[0] ?? (string)$error->getCode();
        $cost['driver_code'] = $error->errorInfo[1] ?? null;
        $cost['recoverable_timeout'] = soak_statement_timeout($error);
        if (!$cost['recoverable_timeout']) throw $error;
    } finally {
        $cost['query_ms'] = (hrtime(true) - $started) / 1e6;
        $cost['cost_scope'] = 'Client monotonic wall time: PDO query, full fetch and cursor close; includes server, transport and scheduling, excludes evidence append.';
        audit_event($evidence, $cost);
    }
    return ['rows'=>$rows,'cost'=>$cost];
}
function soak_db_sample(PDO $pdo, string $name, int $observerId, string $output, string $phase, ?float $elapsed = null): array {
    $started = hrtime(true); $startedUtc = gmdate('c');
    $statusKeys = ['Threads_connected','Threads_running','Connections','Aborted_clients','Aborted_connects','Innodb_deadlocks','Innodb_row_lock_current_waits','Innodb_row_lock_time','Com_commit','Com_rollback','Uptime'];
    $metrics = array_fill_keys(array_merge(['fixture_connections','fixture_active_threads','fixture_transactions','fixture_oldest_transaction_seconds'], array_map('strtolower', $statusKeys)), null);
    $context = ['phase'=>$phase,'elapsed_seconds'=>$elapsed,'statement_limit_seconds'=>1,'non_atomic'=>true,'snapshot'=>'SHOW PROCESSLIST, connection-ID-filtered INNODB_TRX, then GLOBAL STATUS; no simultaneous-peak claim'];
    $costs = []; $connections = null; $missing = []; $queryMs = 0.0; $fatal = null;
    try {
        foreach (['processlist','transactions','global_status'] as $source) {
            if ($source === 'transactions' && $connections === null) { $missing[] = $source; continue; }
            $sql = match ($source) {
                'processlist' => 'SHOW PROCESSLIST',
                'transactions' => 'SELECT trx_id,trx_mysql_thread_id,TIMESTAMPDIFF(SECOND,trx_started,NOW()) AS age_seconds FROM information_schema.INNODB_TRX WHERE trx_mysql_thread_id IN ('.($connections === [] ? '0' : implode(',', array_keys($connections))).')',
                'global_status' => "SHOW GLOBAL STATUS WHERE Variable_name IN ('".implode("','", $statusKeys)."')",
            };
            $observation = soak_db_query($pdo, $source, $sql, $output.'/db_queries.jsonl', $context);
            $costs[$source] = $observation['cost']; $queryMs += $observation['cost']['query_ms'];
            if ($observation['rows'] === null) { $missing[] = $source; continue; }
            if ($source === 'processlist') {
                $connections = []; $active = 0;
                foreach ($observation['rows'] as $row) if ($row['db'] === $name && (int)$row['Id'] !== $observerId) {
                    $connections[(int)$row['Id']] = true;
                    if ($row['Command'] !== 'Sleep') $active++;
                }
                $metrics['fixture_connections'] = count($connections); $metrics['fixture_active_threads'] = $active;
            } elseif ($source === 'transactions') {
                $transactions = 0; $oldest = 0;
                foreach ($observation['rows'] as $row) if (isset($connections[(int)$row['trx_mysql_thread_id']])) {
                    $transactions++; $oldest = max($oldest, (int)$row['age_seconds']);
                }
                $metrics['fixture_transactions'] = $transactions; $metrics['fixture_oldest_transaction_seconds'] = $oldest;
            } else {
                $global = array_column($observation['rows'], 'Value', 'Variable_name');
                foreach ($statusKeys as $key) {
                    if (!isset($global[$key])) throw new RuntimeException('A required database status counter is unavailable.');
                    $metrics[strtolower($key)] = (int)$global[$key];
                }
            }
        }
    } catch (Throwable $error) {
        $fatal = business_failure($error);
        throw $error;
    } finally {
        if ($fatal !== null) $missing = array_values(array_unique(array_merge($missing, array_filter(['processlist','transactions','global_status'], static fn(string $source): bool => !($costs[$source]['completed'] ?? false)))));
        $metrics['sample_query_ms'] = $fatal === null ? $queryMs : null;
        $metrics['sample_ms'] = (hrtime(true) - $started) / 1e6;
        $metrics['sample_overhead_ms'] = $fatal === null ? $metrics['sample_ms'] - $queryMs : null;
        foreach (['processlist','transactions','global_status'] as $source) $metrics[$source.'_ms'] = $costs[$source]['query_ms'] ?? null;
        $complete = $fatal === null && $missing === [];
        audit_event($output.'/db_observer.jsonl', $context + ['started_utc'=>$startedUtc,'complete'=>$complete,'missing_sources'=>$missing,'metrics'=>$metrics,'fatal'=>$fatal]);
        if (!$complete) audit_event($output.'/telemetry_gaps.jsonl', $context + ['time_utc'=>gmdate('c'),'scope'=>'database','reason'=>$fatal === null ? 'statement_timeout_missing_sample' : 'fatal_observer_failure','missing_samples'=>1,'missing_sources'=>$missing,'missing_metrics'=>array_keys(array_filter($metrics, static fn($value): bool => $value === null)),'fatal'=>$fatal]);
    }
    return ['metrics'=>$metrics,'complete'=>$complete,'non_atomic'=>true,'missing_sources'=>$missing,'query_costs'=>$costs];
}

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) return;

try { $options = business_options(['help','self-test','base-url:','fixture:','label:','duration:','window:','concurrency:','warmup:','timeout-ms:','expect-mirror:','fresh-login','p95-ms:','p99-ms:','max-error-rate:',
    'trend-windows:','max-rss-growth-mb:','max-private-growth-mb:','max-thread-growth:','max-handle-growth:','max-cpu-growth-cores:',
    'max-db-connection-growth:','max-db-thread-growth:','max-db-transaction-growth:','max-transaction-age:']); }
catch (InvalidArgumentException $error) { fwrite(STDERR, $error->getMessage()."\n"); exit(1); }
if (isset($options['help'])) {
    echo <<<'HELP'
Usage (project root): php -n -d extension_dir=cache/performance-audit/php/ext -d extension=curl -d extension=pdo_mysql scripts/soak-performance.php [options]
  --duration=1800 --concurrency=6|10 --window=60 --warmup=6 --timeout-ms=10000 --label=unique
  --base-url=http://127.0.0.1:PORT  Must match the live owned audit-site Nginx registry.
  --expect-mirror=off|on|any       Default off. Never changes/invalidates caches or runtime config.
  --p95-ms=20 --p99-ms=40 --max-error-rate=0  Always enforced, per case, warmup AND window.
  --fresh-login                  Otherwise validate owned real-login session by HTTP /me; no refresh retry.
  --trend-windows=3               Consecutive full-window means above first full window + allowance fail.
  --max-rss-growth-mb=64 --max-private-growth-mb=32 --max-thread-growth=2
  --max-handle-growth=128 --max-cpu-growth-cores=0.25
  --max-db-connection-growth=2 --max-db-thread-growth=2 --max-db-transaction-growth=1
  --max-transaction-age=30        Seconds; any sampled fixture transaction older than this fails.
  --self-test                    Offline shared HTTP/threshold/histogram/growth assertions; no traffic/writes.
Eight equally submitted round-robin cases reuse bench-business.php's curl_multi loop, real HTTP
login and full body/login/public/private/cache/SQL timing validation. No redirects/proxy/retries.
Warmup is separate, retained and gated. Every failed response (also cancelled in-flight requests)
is retained in failures.jsonl; failures stay in latency statistics. No response bodies/secrets logged.
Harness cancellations stay in attempt/error/latency totals but use status=cancelled, not HTTP 0.
Output: cache/performance-audit/soak/data/<new-label>/{run,results,status}.json,
time_windows.jsonl (overall/per-case P50/P95/P99, throughput/errors/cache/SQL), db.csv,
process.csv and process.{json,windows.jsonl}. Existing runs are never overwritten.
The independent PDO samples fixture PROCESSLIST/INNODB_TRX and GLOBAL STATUS once per second.
SHOW PROCESSLIST and connection-ID-filtered INNODB_TRX are merged in PHP; snapshots are non-atomic.
db_queries.jsonl records each query's source, cost and outcome; db_observer.jsonl retains partial samples.
Only MariaDB 70100/1969 statement timeouts continue without retry/reconnect; missing values stay null.
Timeouts fail telemetry acceptance while HTTP load continues; server disconnects remain fatal.
Sampled simultaneous connections are not cumulative Connections and are not an exact peak.
monitor-performance.ps1 tracks every owned server plus the generator, without replacing PIDs.
Histograms: fixed 0.1ms bins to 10000ms, overflow quantiles use true max; memory is bounded.
Each in-flight response is capped at 2MiB body / 64KiB headers; oversize responses fail.
Synchronous PDO observer cost/lateness is recorded. This is closed-loop, not an open-loop SLO.
Late process/DB samples record gaps and continue, skipping missed slots without catch-up bursts.
Any missing telemetry still fails acceptance; stability is null unless an observed violation fails it.
Create stop.request in this run for an incomplete/failed early stop; servers are never terminated.
passed requires >=1800s, all gates, unchanged source/config and sufficient complete telemetry.
Short --duration=60 exercises the harness: smoke_passed is separate; stability may be null and
passed remains false. Minimum stability evidence is (trend-windows+1)*window seconds.
Exit 0=full sustained acceptance passed; 1=failed, incomplete, or short smoke only.
HELP;
    echo "\n"; exit(0);
}
$output = null; $monitor = null; $dbWriter = null; $environment = null; $pdo = null; $completed = false;
$results = ['passed'=>false, 'smoke_passed'=>false, 'correctness_passed'=>false, 'latency_passed'=>false, 'stability_passed'=>null];
$measured = $windowStats = $warmStats = [];
try {
    if (isset($options['self-test'])) {
        business_self_test();
        if (soak_growth(['connections'=>1], [['connections'=>4],['connections'=>4],['connections'=>4]], ['connections'=>2], 3) !== ['connections'] || soak_growth(['connections'=>1], [['connections'=>3],['connections'=>4],['connections'=>4]], ['connections'=>2], 3) !== []) throw new RuntimeException('Offline database growth self-test failed.');
        $stats = business_stats(true);
        business_record($stats, ['status'=>503,'curl_result'=>0,'total_ms'=>50.01,'ttfb_ms'=>40.01,'page_cache'=>'BUSY','timing'=>[],'server_timing_present'=>false,'edge_cache_present'=>false,'reasons'=>['status:503']]);
        $report = business_report($stats, 1, business_thresholds([], true));
        if ($report['errors'] !== 1 || $report['total_ms']['p99'] !== 50.1 || $report['valid_total_ms']['count'] !== 0 || $report['passed']) throw new RuntimeException('Failed-response retention self-test failed.');
        $slot = soak_db_slot(3.4, 1.0);
        if ($slot['missed'] !== 2 || $slot['next'] !== 4.0 || soak_db_slot(4.0, $slot['next'])['missed'] !== 0 || soak_db_slot(2.0, 1.0)['missed'] !== 1) throw new RuntimeException('Missed DB slot self-test failed.');
        if (soak_stability(false, false, true) !== null || soak_stability(true, false, true) !== false || soak_stability(false, true, true) !== true) throw new RuntimeException('Telemetry/stability self-test failed.');
        foreach ([['70100',1969,true],['70100',1317,false],['HY000',2006,false],['HY000',2013,false],['08S01',2013,false]] as [$state,$code,$recoverable]) {
            $error = new PDOException('Offline database error'); $error->errorInfo = [$state,$code,'redacted'];
            if (soak_statement_timeout($error) !== $recoverable) throw new RuntimeException('Statement timeout/disconnect classification self-test failed.');
        }
        $cancelled = soak_classify_sample(['status'=>0,'curl_result'=>CURLE_ABORTED_BY_CALLBACK,'total_ms'=>50.01,'ttfb_ms'=>0.0,'page_cache'=>'','timing'=>[],'server_timing_present'=>false,'edge_cache_present'=>false,'reasons'=>['status:0']]);
        $stats = business_stats(); business_record($stats, $cancelled);
        if ($cancelled['observed_status'] !== null || $stats['http_statuses'] !== ['cancelled'=>1] || $stats['errors'] !== 1 || business_report($stats, 1, business_thresholds([], true))['total_ms']['p99'] !== 50.01) throw new RuntimeException('Cancellation attribution self-test failed.');
        echo "Offline soak self-test passed; no HTTP, PDO, monitoring or writes.\n"; exit(0);
    }
    if (!extension_loaded('curl') || !extension_loaded('pdo_mysql')) throw new RuntimeException('ext-curl and pdo_mysql required.');
    $duration = numeric_option($options, 'duration', 1800, 1, 86400); $windowSeconds = numeric_option($options, 'window', 60, 1, 3600);
    $concurrency = numeric_option($options, 'concurrency', 6, 6, 10);
    if (!in_array($concurrency, [6,10], true)) throw new InvalidArgumentException('Soak concurrency must be 6 or 10.');
    $warmup = numeric_option($options, 'warmup', $concurrency, 0, 10000); $trend = numeric_option($options, 'trend-windows', 3, 2, 30);
    $thresholds = business_thresholds($options, true);
    $processOptions = ['max-rss-growth-mb'=>['MaxRssGrowthMB',64], 'max-private-growth-mb'=>['MaxPrivateGrowthMB',32], 'max-thread-growth'=>['MaxThreadGrowth',2], 'max-handle-growth'=>['MaxHandleGrowth',128], 'max-cpu-growth-cores'=>['MaxCpuGrowthCores',.25]];
    foreach ($processOptions as $key=>&$value) $value[1] = decimal_option($options, $key, (float)$value[1], 0, $key === 'max-cpu-growth-cores' ? 1024 : ($key === 'max-thread-growth' ? 65536 : 1048576));
    unset($value);
    $connectionGrowth = decimal_option($options, 'max-db-connection-growth', 2, 0, 1000000); $threadGrowth = decimal_option($options, 'max-db-thread-growth', 2, 0, 1000000);
    $dbLimits = ['fixture_connections'=>$connectionGrowth, 'threads_connected'=>$connectionGrowth, 'fixture_active_threads'=>$threadGrowth, 'threads_running'=>$threadGrowth, 'fixture_transactions'=>decimal_option($options, 'max-db-transaction-growth', 1, 0, 1000000)];
    $maxTransactionAge = decimal_option($options, 'max-transaction-age', 30, 0, 86400);
    $options['expect-mirror'] ??= 'off'; $ctx = business_context($options); $ctx['max_body_bytes'] = 2 * 1024 * 1024; $cases = business_cases();
    $output = business_output($options, 'cache/performance-audit/soak/data', 'soak-c'.$concurrency);
    $relative = str_replace('\\', '/', substr($output, strlen($ctx['root']) + 1));
    ini_set('error_log', $output.'/php-error.log');
    $environment = business_environment($ctx, $cases, $thresholds) + ['duration_seconds'=>$duration, 'concurrency'=>$concurrency, 'warmup_per_path'=>$warmup, 'window_seconds'=>$windowSeconds, 'timeout_ms'=>$ctx['timeout'], 'expect_mirror'=>$ctx['mirror'],
        'allowed_process_growth'=>$processOptions, 'allowed_db_growth'=>$dbLimits, 'max_transaction_age_seconds'=>$maxTransactionAge, 'trend_windows'=>$trend,
        'histogram'=>'0.1ms upper-bound nearest-rank, fixed 100001 uint32 bins per distribution; overflow rank uses true maximum, not the 10000ms cap.', 'load_model'=>'Eight equal round-robin submissions, closed-loop; completion-time windows; final drain retained. No coordinated-omission compensation.',
        'error_scope'=>'All failed attempts, including harness cancellations, remain in request/error/latency totals. Cancellation uses status=cancelled, reason=harness_cancellation; observed_status is the partial HTTP status or null, not an application HTTP 0.',
        'database_sampling'=>['method'=>'SHOW PROCESSLIST, INNODB_TRX filtered by exact observed connection IDs, PHP merge, SHOW GLOBAL STATUS','non_atomic'=>true,'snapshot'=>'Transactions may change between queries; exact IDs, no simultaneous-peak claim','statement_limit_seconds'=>1,'timeout_policy'=>'Only SQLSTATE 70100 / MariaDB 1969 continues, with missing telemetry; no retry or reconnect. Other PDO failures remain fatal.','cost_evidence'=>'db_queries.jsonl: each executed query, source, SQL, full-fetch client wall cost and outcome; sample_query_ms sums query costs; sample_ms includes query evidence and PHP merge, excluding final sample/gap append; sample_overhead_ms is sample_ms minus sample_query_ms. CSV nulls are empty, never fabricated zeros.']];
    write_json($output.'/run.json', $environment); write_json($output.'/status.json', ['state'=>'preflight','updated_utc'=>gmdate('c')]);
    [$pdo, $environment['database_observer']] = soak_database($ctx);
    [$cookie, $results['http_login']] = business_login($ctx, $options, $output.'/failures.jsonl');
    foreach (array_merge(['overall'], array_column($cases, 'name')) as $name) $warmStats[$name] = business_stats();
    $warmStart = hrtime(true);
    if ($warmup > 0) business_load($ctx, $cases, $cookie, $concurrency, $warmup * count($cases), 0, static function (array $case, array $sample, int $sequence) use (&$warmStats, $output): void {
        $sample = soak_classify_sample($sample);
        business_record($warmStats['overall'], $sample); business_record($warmStats[$case['name']], $sample);
        if ($sample['reasons'] !== []) audit_event($output.'/failures.jsonl', ['time_utc'=>gmdate('c'), 'phase'=>'warmup','case'=>$case['name'],'sequence'=>$sequence] + $sample);
    });
    $warmReports = [];
    $warmSeconds = (hrtime(true) - $warmStart) / 1e9;
    foreach ($warmStats as $name=>$stats) $warmReports[$name] = business_report($stats, $warmSeconds, $thresholds, $warmup > 0);
    unset($warmStats, $stats);
    $results['warmup'] = $warmReports;
    write_json($output.'/results.json', $results);
    $arguments = ['-GeneratorId',(string)getmypid(),'-DurationSeconds',(string)($duration + (int)ceil($ctx['timeout']/1000) + 60),'-WindowSeconds',(string)$windowSeconds,'-TrendWindows',(string)$trend,'-Output',$relative.'/process.csv'];
    foreach ($processOptions as [$key, $value]) { $arguments[] = '-'.$key; $arguments[] = (string)$value; }
    [$monitor] = business_spawn($arguments, [0=>['file','NUL','r'], 1=>['file',$relative.'/monitor-stdout.log','a'], 2=>['file',$relative.'/monitor-stderr.log','a']]);
    $readyDeadline = hrtime(true) + 20_000_000_000;
    do {
        $processStatus = proc_get_status($monitor);
        $monitorState = null;
        if (is_file($output.'/process.json')) { try { $monitorState = json_decode((string)file_get_contents($output.'/process.json'), true, 64, JSON_THROW_ON_ERROR); } catch (JsonException) {} }
        if (($monitorState['state'] ?? '') === 'sampling') break;
        if (!$processStatus['running']) throw new RuntimeException('Owned process monitor failed before measurement; inspect monitor-stderr.log.');
        usleep(10000);
    } while (hrtime(true) < $readyDeadline);
    if (($monitorState['state'] ?? '') !== 'sampling') throw new RuntimeException('Owned process monitor did not become ready.');
    $environment['measurement_started_utc'] = gmdate('c'); write_json($output.'/run.json', $environment);
    foreach (array_merge(['overall'], array_column($cases, 'name')) as $name) { $measured[$name] = business_stats(true); $windowStats[$name] = business_stats(true); }
    $dbObservation = soak_db_sample($pdo, $ctx['fixture']['database']['name'], (int)$environment['database_observer']['observer_connection_id'], $output, 'initial');
    $dbInitial = $dbObservation['metrics']; $dbPrevious = $dbInitial;
    $environment['database_initial_sample'] = $dbObservation; write_json($output.'/run.json', $environment);
    $dbWriter = fopen($output.'/db.csv', 'xb');
    if ($dbWriter === false) throw new RuntimeException('Cannot create database samples.');
    if (fputcsv($dbWriter, array_merge(['time_utc','elapsed_seconds','lateness_seconds','sample_complete'], array_keys($dbInitial)), ',', '"', '') === false) throw new RuntimeException('Cannot persist database CSV header.');
    $dbWindow = ['samples'=>0,'sum'=>[],'min'=>[],'max'=>[],'first'=>null,'last'=>null];
    $dbSampling = ['attempts'=>0,'samples'=>0,'missing_samples'=>0,'initial_sample_complete'=>$dbObservation['complete'],'missed_intervals'=>0,'gap_events'=>$dbObservation['complete'] ? 0 : 1,'max_lateness_seconds'=>0.0,'observer_ms'=>0.0,'max_observer_ms'=>0.0,'query_costs'=>[]];
    $dbBaseline = null; $dbTail = []; $dbViolations = []; $fullWindows = 0; $windowStart = 0.0; $nextDb = 0.0; $nextStatus = 0.0;
    $windowsPassed = $windowsCorrect = $windowsLatency = true; $dbTelemetry = $dbObservation['complete']; $lastWindow = null; $lastElapsed = 0.0;
    $publish = static function (float $end, bool $full) use (&$windowStats, &$dbWindow, &$dbSampling, &$dbBaseline, &$dbTail, &$dbViolations, &$fullWindows, &$windowStart, &$windowsPassed, &$windowsCorrect, &$windowsLatency, &$lastWindow, &$dbTelemetry, $trend, $dbLimits, $thresholds, $ctx, $cases, $output): void {
        $reports = []; $span = $end - $windowStart;
        if ($span <= 0) return;
        foreach ($windowStats as $name=>$stats) {
            $reports[$name] = business_report($stats, $span, $thresholds, $full || $stats['requests'] > 0);
            if ($full || $stats['requests'] > 0) {
                $windowsPassed = $windowsPassed && $reports[$name]['passed']; $windowsCorrect = $windowsCorrect && $reports[$name]['correctness_passed']; $windowsLatency = $windowsLatency && $reports[$name]['latency_passed'] !== false;
            }
        }
        if ($ctx['mirror'] === 'on') foreach ($cases as $case) if (!$case['auth'] && ($reports[$case['name']]['requests'] > 0) && !isset($reports[$case['name']]['header_distributions']['page_cache']['MIRROR'])) {
            $reports[$case['name']]['mirror_passed'] = false; $windowsPassed = $windowsCorrect = false;
        }
        $dbReport = ['non_atomic'=>true,'samples'=>$dbWindow['samples'],'sampling_totals'=>$dbSampling,'mean'=>[],'min'=>$dbWindow['min'],'max'=>$dbWindow['max'],'first'=>$dbWindow['first'],'last'=>$dbWindow['last']];
        foreach ($dbWindow['sum'] as $key=>$value) $dbReport['mean'][$key] = $value / max(1, $dbWindow['samples']);
        if ($dbWindow['samples'] < max($full ? 1 : 0, (int)floor($span) - 1)) $dbTelemetry = false;
        if ($full) {
            $fullWindows++;
            if ($dbWindow['samples'] > 0 && $dbBaseline === null) $dbBaseline = $dbReport['mean'];
            elseif ($dbWindow['samples'] > 0 && $dbBaseline !== null) {
                $dbTail[] = $dbReport['mean']; if (count($dbTail) > $trend) array_shift($dbTail);
                $dbViolations = array_values(array_unique(array_merge($dbViolations, soak_growth($dbBaseline, $dbTail, $dbLimits, $trend))));
            }
        }
        $dbReport['growth_violations'] = $dbViolations;
        $lastWindow = ['start_seconds'=>$windowStart,'end_seconds'=>$end,'full'=>$full,'business'=>$reports,'database'=>$dbReport,'php_memory_bytes'=>memory_get_usage(true),'php_peak_memory_bytes'=>memory_get_peak_usage(true)];
        audit_event($output.'/time_windows.jsonl', $lastWindow);
        foreach (array_keys($windowStats) as $name) $windowStats[$name] = business_stats(true);
        $dbWindow = ['samples'=>0,'sum'=>[],'min'=>[],'max'=>[],'first'=>null,'last'=>null]; $windowStart = $end;
    };
    $tick = static function (float $elapsed) use (&$lastElapsed, &$nextDb, &$nextStatus, &$dbWindow, &$dbSampling, &$dbPrevious, &$dbTelemetry, &$dbViolations, &$lastWindow, &$windowStart, &$measured, $windowSeconds, $publish, $pdo, $ctx, $dbInitial, $dbWriter, $maxTransactionAge, $output, $monitor, $environment): void {
        $lastElapsed = $elapsed;
        if (file_exists($output.'/stop.request')) throw new RuntimeException('Owner requested early stop; incomplete run.');
        $state = proc_get_status($monitor);
        if (!$state['running']) throw new RuntimeException('Owned process monitor exited during load.');
        while ($elapsed >= $windowStart + $windowSeconds) $publish($windowStart + $windowSeconds, true);
        if ($elapsed >= $nextDb) {
            $slot = soak_db_slot($elapsed, $nextDb); $late = $slot['lateness'];
            $dbSampling['max_lateness_seconds'] = max($dbSampling['max_lateness_seconds'], $late);
            if ($slot['missed'] > 0) {
                $dbTelemetry = false; $dbSampling['missed_intervals'] += $slot['missed']; $dbSampling['gap_events']++;
                audit_event($output.'/telemetry_gaps.jsonl', ['time_utc'=>gmdate('c'),'scope'=>'database','elapsed_seconds'=>$elapsed,'scheduled_seconds'=>$nextDb,'missed_intervals'=>$slot['missed'],'lateness_seconds'=>$late]);
            }
            $dbSampling['attempts']++; $nextDb = $slot['next'];
            $observation = soak_db_sample($pdo, $ctx['fixture']['database']['name'], (int)$environment['database_observer']['observer_connection_id'], $output, 'measured', $elapsed);
            $sample = $observation['metrics'];
            $dbSampling['observer_ms'] += $sample['sample_ms']; $dbSampling['max_observer_ms'] = max($dbSampling['max_observer_ms'], $sample['sample_ms']);
            foreach ($observation['query_costs'] as $source=>$cost) {
                $totals = $dbSampling['query_costs'][$source] ?? ['attempts'=>0,'completed'=>0,'timeouts'=>0,'total_ms'=>0.0,'max_ms'=>0.0];
                $totals['attempts']++; $totals['completed'] += (int)$cost['completed']; $totals['timeouts'] += (int)$cost['recoverable_timeout'];
                $totals['total_ms'] += $cost['query_ms']; $totals['max_ms'] = max($totals['max_ms'], $cost['query_ms']);
                $dbSampling['query_costs'][$source] = $totals;
            }
            if (!$observation['complete']) { $dbTelemetry = false; $dbSampling['missing_samples']++; $dbSampling['gap_events']++; }
            if ($sample['uptime'] !== null && $dbPrevious['uptime'] !== null && $sample['uptime'] < $dbPrevious['uptime']) throw new RuntimeException('Fixture database restarted during measurement.');
            foreach (['aborted_clients','aborted_connects','innodb_deadlocks'] as $key) if ($sample[$key] !== null && $dbInitial[$key] !== null && $sample[$key] > $dbInitial[$key]) { $dbTelemetry = false; $dbViolations[] = $key.'_increased'; }
            if ($sample['fixture_oldest_transaction_seconds'] !== null && $sample['fixture_oldest_transaction_seconds'] > $maxTransactionAge) $dbViolations[] = 'fixture_transaction_age';
            $dbViolations = array_values(array_unique($dbViolations));
            if (fputcsv($dbWriter, array_merge([gmdate('c'),round($elapsed,6),round($late,6),(int)$observation['complete']], array_values($sample)), ',', '"', '') === false || !fflush($dbWriter)) throw new RuntimeException('Cannot persist database sample.');
            if ($observation['complete']) {
                $dbWindow['samples']++; $dbWindow['first'] ??= $sample; $dbWindow['last'] = $sample;
                foreach ($sample as $key=>$value) {
                    $dbWindow['sum'][$key] = ($dbWindow['sum'][$key] ?? 0) + $value;
                    $dbWindow['min'][$key] = min($dbWindow['min'][$key] ?? $value, $value); $dbWindow['max'][$key] = max($dbWindow['max'][$key] ?? $value, $value);
                }
                $dbSampling['samples']++;
            }
            if ($sample['uptime'] !== null) $dbPrevious['uptime'] = $sample['uptime'];
        }
        if ($elapsed >= $nextStatus) {
            write_json($output.'/status.json', ['state'=>'measuring','updated_utc'=>gmdate('c'),'elapsed_seconds'=>$elapsed,'requests_completed'=>$measured['overall']['requests'],'request_errors'=>$measured['overall']['errors'],'last_window'=>$lastWindow,'db_telemetry_passed'=>$dbTelemetry,'db_sampling'=>$dbSampling,'php_memory_bytes'=>memory_get_usage(true)]);
            $nextStatus += 10;
        }
    };
    $load = business_load($ctx, $cases, $cookie, $concurrency, 0, $duration, static function (array $case, array $sample, int $sequence, float $elapsed) use (&$measured, &$windowStats, &$windowStart, &$lastElapsed, $windowSeconds, $publish, $output): void {
        $sample = soak_classify_sample($sample);
        $lastElapsed = $elapsed;
        while ($elapsed >= $windowStart + $windowSeconds) $publish($windowStart + $windowSeconds, true);
        business_record($measured['overall'], $sample); business_record($measured[$case['name']], $sample);
        business_record($windowStats['overall'], $sample); business_record($windowStats[$case['name']], $sample);
        if ($sample['reasons'] !== []) audit_event($output.'/failures.jsonl', ['time_utc'=>gmdate('c'),'phase'=>'measured','case'=>$case['name'],'sequence'=>$sequence,'elapsed_seconds'=>$elapsed] + $sample);
    }, $tick);
    $lastElapsed = $load['seconds'];
    $publish($lastElapsed, false);
    $completed = $load['issued'] === $load['completed'] && $load['seconds'] >= $duration;
    $results['load'] = $load;
} catch (Throwable $error) {
    if ($error instanceof PDOException) $dbTelemetry = false;
    if (!empty($warmStats) && isset($warmStart, $thresholds)) {
        foreach ($warmStats as $name=>$stats) $warmReports[$name] = business_report($stats, (hrtime(true) - $warmStart) / 1e9, $thresholds, $warmup > 0);
        $results['warmup_incomplete'] = true;
    }
    $results['failure'] = business_failure($error);
    if ($output !== null) audit_event($output.'/failures.jsonl', ['time_utc'=>gmdate('c'),'phase'=>'harness','reason'=>$results['failure']]);
    fwrite(STDERR, $results['failure']."\n");
} finally {
    if (isset($publish, $windowStats['overall']) && $windowStats['overall']['requests'] > 0) { try { $publish($lastElapsed, false); } catch (Throwable) { $completed = false; } }
    if (is_resource($dbWriter)) fclose($dbWriter);
    if (is_resource($monitor)) {
        write_json($output.'/process.stop', ['owner_finished_utc'=>gmdate('c')]);
        $deadline = hrtime(true) + 15_000_000_000;
        do { $status = proc_get_status($monitor); if (!$status['running']) break; usleep(10000); } while (hrtime(true) < $deadline);
        if ($status['running']) { proc_terminate($monitor); $results['monitor_failure'] = 'Owned monitor did not stop before its deadline.'; $completed = false; }
        proc_close($monitor);
    }
    $pdo = null;
    if ($environment !== null) {
        try {
            $environment['hashes_after'] = business_hashes(); $environment['source_config_stable'] = $environment['hashes_before'] === $environment['hashes_after'];
            business_process_check();
        } catch (Throwable $error) {
            $environment['source_config_stable'] = false;
            $environment['process_check_failure'] = business_failure($error);
            $results['failure'] ??= $environment['process_check_failure'];
        }
        $environment['finished_utc'] = gmdate('c'); write_json($output.'/run.json', $environment);
    }
}
if ($output !== null) {
    $businessPassed = $correct = $latency = true;
    $reports = [];
    foreach ($measured as $name=>$stats) $reports[$name] = business_report($stats, max(.000001, $lastElapsed), $thresholds);
    foreach (array_merge(array_values($reports), array_values($warmReports ?? [])) as $report) {
        $businessPassed = $businessPassed && $report['passed']; $correct = $correct && $report['correctness_passed']; $latency = $latency && $report['latency_passed'] !== false;
    }
    $results['measured'] = $reports; $results['warmup'] = $warmReports ?? [];
    $results['completed'] = $completed; $results['correctness_passed'] = $reports !== [] && $correct && ($windowsCorrect ?? false);
    $results['latency_passed'] = $reports !== [] && $latency && ($windowsLatency ?? false);
    $results['db_growth_violations'] = $dbViolations ?? [];
    $dbStable = soak_stability(!empty($dbViolations), $dbTelemetry ?? false, ($fullWindows ?? 0) >= $trend + 1);
    $processReport = is_file($output.'/process.json') ? json_decode((string)file_get_contents($output.'/process.json'), true) : null;
    $processStable = $processReport['stability_passed'] ?? null;
    $results['db_stability_passed'] = $dbStable; $results['process_stability_passed'] = $processStable;
    $results['telemetry_passed'] = ($dbTelemetry ?? false) && ($processReport['telemetry_passed'] ?? false) && ($processReport['state'] ?? '') === 'finished';
    $results['stability_passed'] = soak_stability($dbStable === false || $processStable === false, $results['telemetry_passed'], $dbStable === true && $processStable === true);
    $results['sampling'] = ['database'=>$dbSampling ?? null,'process'=>array_intersect_key($processReport ?? [], array_flip(['missed_intervals','gap_events','max_lateness_seconds','elapsed_seconds']))];
    $results['cancellations'] = ['warmup'=>$warmReports['overall']['http_statuses']->cancelled ?? 0,'measured'=>$reports['overall']['http_statuses']->cancelled ?? 0];
    $results['source_config_stable'] = $environment['source_config_stable'] ?? false;
    $results['smoke_passed'] = $completed && $businessPassed && ($windowsPassed ?? false) && $results['source_config_stable'] && $results['telemetry_passed'] && $results['stability_passed'] !== false;
    $results['passed'] = $results['smoke_passed'] && $duration >= 1800 && $results['stability_passed'] === true;
    $results['output_directory'] = $output;
    write_json($output.'/results.json', $results); write_json($output.'/status.json', ['state'=>'finished','updated_utc'=>gmdate('c')] + array_intersect_key($results, array_flip(['passed','smoke_passed','completed','correctness_passed','latency_passed','stability_passed','telemetry_passed','failure'])));
}
echo json_encode(array_intersect_key($results, array_flip(['passed','smoke_passed','completed','correctness_passed','latency_passed','stability_passed','telemetry_passed','sampling','cancellations','failure','output_directory'])), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n";
exit($results['passed'] ? 0 : 1);
