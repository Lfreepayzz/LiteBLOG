<?php
declare(strict_types=1);

namespace ConcurrencyAudit;

use PDO;
use RuntimeException;
use Throwable;

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

$root = (string)realpath(dirname(__DIR__));
$options = getopt('', ['help', 'label:', 'base-url:', 'requests:', 'concurrency:', 'reply-rounds:',
    'toggle-rounds:', 'timeout-ms:', 'worker-seconds:', 'snapshot-note:', 'preflight', 'cleanup:',
    'worker:', 'worker-id:', 'compact']);
if (isset($options['help'])) {
    echo <<<'HELP'
Usage: cache/performance-audit/php/php.exe -n -d extension_dir=cache/performance-audit/php/ext -d extension=pdo_mysql -d extension=mbstring -d extension=curl scripts/check-concurrency.php [options]
  --label=unique-name              Never overwrites an existing run.
  --base-url=http://127.0.0.1:18990 Must match the registered Nginx pool (not a built-in server).
  --requests=60 --concurrency=60   At least 50 simultaneous repeated replies per wave.
  --reply-rounds=2                Waves for EACH of same-actor and mixed-actor topics.
  --toggle-rounds=20              Double bookmark/like pairs from absent AND present states.
  --timeout-ms=20000 --worker-seconds=45
  --snapshot-note=fixture-not-refreshed  Metadata only; never refreshes the site.
  --preflight                     Validate DB, HTTP authentication and pool without fixtures/load.
  --compact                       Print summary JSON; full report.json is always written.
  --cleanup=previous-label        Recover only a previous run's prefix-owned DB rows.

All harness files are under cache/performance-audit/concurrency/<label>/.
Reads credentials from runtime-db/fixture.json; never prints passwords, cookies or CSRF.
Uses real sessions verified at /me, with fixture User-Agent and configured POST Origin.
Does not change application source, settings, seed rows, server configuration or processes.
Notification children require the isolated site kernel, call process_notification_outbox(100),
and have a deadline plus parent termination/reaping. HTTP requests have no retries/redirects.
Every run writes report.json, requests.jsonl, owned.json and worker/evidence JSON files.
Exit 0: every required assertion passed. Exit 1: failed/incomplete, with cleanup attempted.
HELP;
    echo "\n";
    exit(0);
}

function local_path(string $relative, bool $exists = true): string {
    global $root;
    if ($relative === '' || str_contains($relative, "\0") || str_contains($relative, '\\')
        || preg_match('~^(?:[A-Za-z]:|/)~', $relative) || in_array('..', explode('/', $relative), true)) {
        throw new RuntimeException('Paths must stay project-relative.');
    }
    $path = $root;
    foreach (explode('/', $relative) as $part) {
        if ($part === '' || $part === '.') throw new RuntimeException('Invalid path component.');
        $path .= DIRECTORY_SEPARATOR.$part;
        if (is_link($path)) throw new RuntimeException('Links are not supported in audit paths.');
        if (file_exists($path) && strcasecmp((string)realpath($path), $path) !== 0) throw new RuntimeException('Audit path escaped its location.');
    }
    if ($exists && !file_exists($path)) throw new RuntimeException('Required project path is missing: '.$relative);
    return $path;
}

function read_json(string $path): array {
    return json_decode((string)file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
}

function json_text(mixed $value): string {
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n";
}

function write_json(string $path, mixed $value): void {
    if (file_put_contents($path, json_text($value), LOCK_EX) === false) throw new RuntimeException('Cannot write audit JSON.');
}

function number(array $options, string $key, int $default, int $min, int $max): int {
    $value = filter_var($options[$key] ?? $default, FILTER_VALIDATE_INT);
    if ($value === false || $value < $min || $value > $max) throw new RuntimeException('Invalid --'.$key.' ('.$min.'..'.$max.').');
    return $value;
}

function percentiles(array $values): array {
    if (!$values) return ['count'=>0, 'p50'=>null, 'p95'=>null, 'p99'=>null, 'min'=>null, 'mean'=>null, 'max'=>null];
    sort($values, SORT_NUMERIC);
    $n = count($values);
    return ['count'=>$n, 'p50'=>round($values[(int)ceil($n*.50)-1], 3), 'p95'=>round($values[(int)ceil($n*.95)-1], 3),
        'p99'=>round($values[(int)ceil($n*.99)-1], 3), 'min'=>round($values[0], 3),
        'mean'=>round(array_sum($values)/$n, 3), 'max'=>round($values[$n-1], 3)];
}

$secrets = [];
function redact(string $text): string {
    global $secrets;
    foreach ($secrets as $secret) if (is_string($secret) && strlen($secret) >= 8) $text = str_replace($secret, '[redacted]', $text);
    $text = (string)preg_replace('~((?:lbbs|__Host-lbbs)=)[A-Za-z0-9,-]+~', '$1[redacted]', $text);
    return (string)preg_replace('~(name="(?:csrf|confirm_token|password)"[^>]*value=")[^"]*~i', '$1[redacted]', $text);
}

function sql(PDO $pdo, string $query, array $args = []): \PDOStatement {
    $statement = $pdo->prepare($query);
    $statement->execute($args);
    return $statement;
}

function hashes(string $site): array {
    global $root;
    $out = [];
    foreach (['app/core.php', 'app/plugin.php', 'app/admin.php', 'app/template.php', 'app/kernel.php', 'index.php'] as $relative) {
        $out[$relative] = ['site'=>hash_file('sha256', $site.'/'.$relative), 'current'=>hash_file('sha256', $root.'/'.$relative)];
    }
    return $out;
}

function check(array &$report, string $name, bool $passed, mixed $evidence = null): bool {
    $report['assertions'][] = ['name'=>$name, 'passed'=>$passed, 'evidence'=>$evidence];
    if (!$passed) fwrite(STDERR, 'FAIL '.$name."\n");
    return $passed;
}

function database(array $fixture, string $runtime, string $site): array {
    global $secrets;
    if (empty($fixture['ready'])) throw new RuntimeException('Fixture is not ready.');
    $config = require $site.'/database/config.php';
    $expected = $fixture['database'];
    foreach (['host', 'port', 'name', 'user', 'pass'] as $key) {
        if ((string)($config[$key] ?? '') !== (string)($expected[$key] ?? '')) throw new RuntimeException('Site/fixture database mismatch.');
    }
    if ($expected['host'] !== '127.0.0.1' || (int)$expected['port'] !== 13387
        || !preg_match('/^audit_[A-Za-z0-9_]+$/D', $expected['name'])) throw new RuntimeException('Refusing a non-audit database.');
    $secrets[] = $expected['pass'];
    $secrets[] = $fixture['admin']['pass'] ?? '';
    $secrets[] = $config['key'] ?? '';
    foreach ($fixture['accounts'] as $account) {
        foreach (['password', 'csrf', 'session_cookie'] as $key) $secrets[] = $account[$key] ?? '';
    }
    require_once $site.'/app/kernel.php';
    $pdo = \db();
    $pdo->exec('SET SESSION innodb_lock_wait_timeout=4');
    $server = sql($pdo, 'SELECT DATABASE() db,@@port port,@@datadir datadir,@@tmpdir tmpdir,VERSION() version,@@tx_isolation isolation_level')->fetch();
    if ($server['db'] !== $expected['name'] || (int)$server['port'] !== 13387 || stripos($server['version'], 'MariaDB') === false) throw new RuntimeException('Wrong database server.');
    foreach (['datadir', 'tmpdir'] as $key) {
        $path = realpath((string)$server[$key]);
        if ($path === false || !str_starts_with(strtolower($path), strtolower($runtime.DIRECTORY_SEPARATOR))) throw new RuntimeException('MariaDB files are outside the project fixture.');
    }
    return [$pdo, $server];
}

function diagnostics(PDO $admin): array {
    $values = [];
    foreach ($admin->query("SHOW GLOBAL STATUS WHERE Variable_name IN ('Innodb_deadlocks','Innodb_row_lock_waits','Innodb_row_lock_time')")->fetchAll() as $row) {
        $values[$row['Variable_name']] = (int)$row['Value'];
    }
    return $values;
}

function deadlock(PDO $admin, string $run, string $label): ?string {
    $row = $admin->query('SHOW ENGINE INNODB STATUS')->fetch();
    $status = (string)($row['Status'] ?? '');
    if (!preg_match('~LATEST DETECTED DEADLOCK\R-+\R(.*?)(?=\R-+\RTRANSACTIONS\R)~s', $status, $match)) return null;
    $file = 'deadlock-'.$label.'.txt';
    file_put_contents($run.'/'.$file, redact("LATEST DETECTED DEADLOCK\n".$match[1]), LOCK_EX);
    return $file;
}

function header_value(array $response, string $name): string {
    return implode(', ', $response['headers'][strtolower($name)] ?? []);
}

function http(array $context, string $path, ?array $session = null, ?array $form = null, array $extraHeaders = [], bool $loginCookies = false): array {
    $capture = (object)['headers'=>[], 'body'=>''];
    $handle = curl_init($context['base'].$path);
    $headers = array_merge(['Accept: text/html', 'Expect:'], $extraHeaders);
    if ($session !== null) $headers[] = 'Cookie: '.$session['cookie'];
    if ($form !== null) {
        $headers[] = 'Origin: '.$context['origin'];
        $headers[] = 'Referer: '.$context['origin'].$path;
        if ($session !== null) $form['csrf'] = $session['csrf'];
    }
    curl_setopt_array($handle, [CURLOPT_USERAGENT=>$context['ua'], CURLOPT_HTTPHEADER=>$headers,
        CURLOPT_PROXY=>'', CURLOPT_FOLLOWLOCATION=>false, CURLOPT_TIMEOUT_MS=>$context['timeout'],
        CURLOPT_CONNECTTIMEOUT_MS=>2000, CURLOPT_HTTP_VERSION=>CURL_HTTP_VERSION_1_1,
        CURLOPT_ENCODING=>'', CURLOPT_NOSIGNAL=>true,
        CURLOPT_HEADERFUNCTION=>static function ($handle, string $line) use ($capture): int {
            if (str_starts_with($line, 'HTTP/')) $capture->headers = [];
            elseif (($colon = strpos($line, ':')) !== false) $capture->headers[strtolower(substr($line, 0, $colon))][] = trim(substr($line, $colon+1));
            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION=>static function ($handle, string $chunk) use ($capture): int {
            if (strlen($capture->body) + strlen($chunk) > 8*1024*1024) return 0;
            $capture->body .= $chunk;
            return strlen($chunk);
        }]);
    if ($form !== null) curl_setopt_array($handle, [CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>http_build_query($form)]);
    if ($loginCookies) curl_setopt($handle, CURLOPT_COOKIEFILE, '');
    curl_exec($handle);
    $info = curl_getinfo($handle);
    $response = ['status'=>(int)$info['http_code'], 'headers'=>$capture->headers, 'body'=>$capture->body,
        'curl_code'=>curl_errno($handle), 'curl_error'=>curl_error($handle), 'total_ms'=>(float)$info['total_time']*1000];
    if ($loginCookies) $response['cookies'] = curl_getinfo($handle, CURLINFO_COOKIELIST);
    curl_close($handle);
    return $response;
}

function csrf(string $body, string $field = 'csrf'): string {
    if (!preg_match('~name="'.preg_quote($field, '~').'"\s+value="([a-f0-9]+)"~', $body, $match)) throw new RuntimeException('Missing '.$field.' in real HTTP response.');
    return $match[1];
}

function authenticate(array $context, array $fixture, PDO $pdo, int $uid, int $count, array &$report): array {
    global $root, $secrets;
    $account = null;
    foreach ($fixture['accounts'] as $candidate) if ((int)$candidate['user_id'] === $uid) $account = $candidate;
    if (!$account || empty($account['password'])) throw new RuntimeException('Fixture account credentials missing.');
    $email = (string)sql($pdo, 'SELECT email FROM users WHERE id=?', [$uid])->fetchColumn();
    $candidates = [];
    foreach (glob($root.'/cache/performance-audit/runtime-web/sessions/sess_*') ?: [] as $file) {
        if (is_link($file) || !preg_match('/^sess_([A-Za-z0-9,-]{1,128})$/D', basename($file), $match)) continue;
        $payload = (string)file_get_contents($file, false, null, 0, 16384);
        if (!preg_match('~(?:^|;)uid\|i:'.$uid.';~', $payload) || !preg_match('~csrf\|s:64:"([a-f0-9]{64})";~', $payload, $token)) continue;
        $candidates[] = ['cookie'=>'lbbs='.$match[1], 'csrf'=>$token[1], 'uid'=>$uid, 'source'=>'existing-runtime-web'];
    }
    $sessions = [];
    $rejected = 0;
    foreach ($candidates as $candidate) {
        $probe = http($context, '/me', $candidate);
        if ($probe['status'] !== 200 || !str_contains($probe['body'], $email)
            || !str_contains($probe['body'], 'action="/logout"') || !str_contains(header_value($probe, 'cache-control'), 'no-store')) { $rejected++; continue; }
        $candidate['csrf'] = csrf($probe['body']);
        $sessions[] = $candidate;
        if (count($sessions) >= $count) break;
    }
    while (count($sessions) < $count) {
        $get = http($context, '/login', null, null, [], true);
        if ($get['status'] !== 200) throw new RuntimeException('GET /login failed: '.$get['status']);
        $cookie = '';
        foreach ($get['cookies'] as $line) {
            $parts = explode("\t", $line);
            if (count($parts) === 7 && $parts[5] === 'lbbs') $cookie = 'lbbs='.$parts[6];
        }
        if ($cookie === '') throw new RuntimeException('GET /login did not issue a session.');
        $temporary = ['cookie'=>$cookie, 'csrf'=>csrf($get['body'])];
        $post = http($context, '/login', $temporary, ['account'=>$account['username'], 'password'=>$account['password']]);
        if ($post['status'] !== 303 || header_value($post, 'location') !== '/') throw new RuntimeException('Real POST /login failed: '.$post['status'].' (check rate limit/Origin).');
        $cookie = '';
        foreach ($post['headers']['set-cookie'] ?? [] as $line) if (preg_match('~^lbbs=([A-Za-z0-9,-]+);~', $line, $match)) $cookie = 'lbbs='.$match[1];
        if ($cookie === '') throw new RuntimeException('Real login did not rotate the session cookie.');
        $candidate = ['uid'=>$uid, 'cookie'=>$cookie, 'csrf'=>'', 'source'=>'real-http-login'];
        $probe = http($context, '/me', $candidate);
        if ($probe['status'] !== 200 || !str_contains($probe['body'], $email) || !str_contains($probe['body'], 'action="/logout"')) throw new RuntimeException('Session is not authenticated at /me.');
        $candidate['csrf'] = csrf($probe['body']);
        $sessions[] = $candidate;
    }
    foreach ($sessions as $index=>&$session) {
        $session['name'] = 'actor-'.$uid.'-session-'.$index;
        $secrets[] = $session['cookie'];
        $secrets[] = substr($session['cookie'], 5);
        $secrets[] = $session['csrf'];
        $report['authentication'][] = ['actor_id'=>$uid, 'session'=>$session['name'], 'source'=>$session['source'],
            'http_me_status'=>200, 'identity_marker_verified'=>true, 'csrf_from_http'=>true, 'rejected_candidates'=>$rejected];
    }
    unset($session);
    if (count(array_unique(array_column($sessions, 'cookie'))) !== $count) throw new RuntimeException('Independent sessions are required.');
    return $sessions;
}

function wave(array $context, array $requests, int $concurrency, string $name, array &$report, PDO $admin): array {
    $multi = curl_multi_init();
    curl_multi_setopt($multi, CURLMOPT_MAX_TOTAL_CONNECTIONS, $concurrency);
    curl_multi_setopt($multi, CURLMOPT_MAX_HOST_CONNECTIONS, $concurrency);
    $handles = $responses = [];
    $issued = $maxActive = 0;
    $start = microtime(true);
    $before = diagnostics($admin);
    $enqueue = static function () use (&$issued, &$handles, $requests, $multi, $context): void {
        $request = $requests[$issued++];
        $capture = (object)['headers'=>[], 'body'=>'', 'request'=>$request, 'sequence'=>$issued, 'submitted'=>microtime(true)];
        $session = $request['session'];
        $headers = ['Accept: text/html', 'Expect:', 'Cookie: '.$session['cookie'], 'Origin: '.$context['origin'], 'Referer: '.$context['origin'].$request['path']];
        $form = ($request['form'] ?? []) + ['csrf'=>$session['csrf']];
        $handle = curl_init($context['base'].$request['path']);
        curl_setopt_array($handle, [CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>http_build_query($form),
            CURLOPT_USERAGENT=>$context['ua'], CURLOPT_HTTPHEADER=>$headers, CURLOPT_PROXY=>'', CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_TIMEOUT_MS=>$context['timeout'], CURLOPT_CONNECTTIMEOUT_MS=>3000, CURLOPT_ENCODING=>'',
            CURLOPT_HTTP_VERSION=>CURL_HTTP_VERSION_1_1, CURLOPT_NOSIGNAL=>true,
            CURLOPT_HEADERFUNCTION=>static function ($handle, string $line) use ($capture): int {
                if (str_starts_with($line, 'HTTP/')) $capture->headers = [];
                elseif (($colon = strpos($line, ':')) !== false) $capture->headers[strtolower(substr($line, 0, $colon))][] = trim(substr($line, $colon+1));
                return strlen($line);
            }, CURLOPT_WRITEFUNCTION=>static function ($handle, string $chunk) use ($capture): int {
                if (strlen($capture->body)+strlen($chunk) > 2*1024*1024) return 0;
                $capture->body .= $chunk;
                return strlen($chunk);
            }]);
        $handles[spl_object_id($handle)] = [$handle, $capture];
        if (curl_multi_add_handle($multi, $handle) !== CURLM_OK) throw new RuntimeException('Cannot enqueue request.');
    };
    try {
        for ($i=0; $i<min($concurrency, count($requests)); $i++) $enqueue();
        do {
            $maxActive = max($maxActive, count($handles));
            if (curl_multi_exec($multi, $active) !== CURLM_OK) throw new RuntimeException('curl_multi failed.');
            while (($message = curl_multi_info_read($multi)) !== false) {
                $handle = $message['handle'];
                [, $capture] = $handles[spl_object_id($handle)];
                $info = curl_getinfo($handle);
                $location = implode(', ', $capture->headers['location'] ?? []);
                $failures = [];
                if ($message['result'] !== CURLE_OK) $failures[] = 'curl:'.curl_strerror($message['result']);
                if ((int)$info['http_code'] !== 303) $failures[] = 'expected_303';
                if (!preg_match($capture->request['location'], $location)) $failures[] = 'wrong_redirect';
                if (preg_match('~(?:^|/)login(?:[?#]|$)~', $location)) $failures[] = 'login_redirect';
                if (implode(', ', $capture->headers['x-performance-audit'] ?? []) !== 'nginx-php-cgi-no-edge-cache') $failures[] = 'not_audit_nginx';
                if (preg_match('~SQLSTATE|\b1213\b|Deadlock found|Fatal error~i', $capture->body)) $failures[] = 'database_or_php_error';
                $response = ['case'=>$name, 'sequence'=>$capture->sequence, 'actor_id'=>$capture->request['session']['uid'],
                    'session'=>$capture->request['session']['name'], 'path'=>$capture->request['path'],
                    'submitted_at'=>$capture->submitted, 'completed_at'=>microtime(true), 'status'=>(int)$info['http_code'],
                    'location'=>$location, 'valid'=>$failures === [], 'failures'=>$failures,
                    'curl_code'=>$message['result'], 'total_ms'=>round((float)$info['total_time']*1000, 3),
                    'ttfb_ms'=>round((float)$info['starttransfer_time']*1000, 3),
                    'server_timing'=>implode(', ', $capture->headers['server-timing'] ?? []),
                    'body_bytes'=>strlen($capture->body), 'body_sha256'=>hash('sha256', $capture->body)];
                if ($failures) {
                    $response['error_excerpt'] = redact(substr(trim((string)preg_replace('/\s+/', ' ', strip_tags($capture->body))), 0, 1600));
                    if (!isset($evidence)) $evidence = deadlock($admin, $context['run'], $name);
                }
                $responses[] = $response;
                file_put_contents($context['run'].'/requests.jsonl', json_encode($response, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
                curl_multi_remove_handle($multi, $handle);
                unset($handles[spl_object_id($handle)]);
                curl_close($handle);
                if ($issued < count($requests)) $enqueue();
            }
            if ($handles && curl_multi_select($multi, .02) === -1) usleep(1000);
        } while ($handles);
    } finally {
        foreach ($handles as [$handle]) { curl_multi_remove_handle($multi, $handle); curl_close($handle); }
        curl_multi_close($multi);
    }
    $after = diagnostics($admin);
    if (($after['Innodb_deadlocks'] ?? 0) > ($before['Innodb_deadlocks'] ?? 0)) $evidence = deadlock($admin, $context['run'], $name);
    $statuses = [];
    foreach ($responses as $response) $statuses[$response['status']] = ($statuses[$response['status']] ?? 0)+1;
    $result = ['name'=>$name, 'requests'=>count($requests), 'concurrency'=>$concurrency, 'max_client_in_flight'=>$maxActive,
        'started_at'=>$start, 'finished_at'=>microtime(true), 'seconds'=>round(microtime(true)-$start, 3),
        'statuses'=>(object)$statuses, 'errors'=>count(array_filter($responses, static fn(array $r): bool => !$r['valid'])),
        'total_ms'=>percentiles(array_column($responses, 'total_ms')), 'ttfb_ms'=>percentiles(array_column($responses, 'ttfb_ms')),
        'database_status_before'=>$before, 'database_status_after'=>$after, 'deadlock_evidence'=>$evidence ?? null];
    $report['http_waves'][] = $result;
    check($report, $name.':http', $result['errors'] === 0, $result);
    fwrite(STDERR, $name.': '.($result['errors'] ? 'FAIL' : 'PASS').' n='.count($requests).' p95='.$result['total_ms']['p95'].' p99='.$result['total_ms']['p99']." ms\n");
    return $responses;
}

function save_owned(array $context, array $owned): void { write_json($context['run'].'/owned.json', $owned); }

function seed_topic(PDO $pdo, array $context, array &$owned, string $suffix, int $category, int $posts = 1,
    int $pinned = 0, string $date = '2026-06-01 00:00:00.000000', string $status = 'normal', bool $pending = false): array {
    $name = $owned['prefix'].'-'.$suffix;
    $pdo->beginTransaction();
    try {
        sql($pdo, 'INSERT INTO topics(category_id,user_id,slug,title,is_pinned,status,created_at,last_post_at) VALUES(?,1,?,?,?,?,?,?)', [$category, $name, $name, $pinned, $status, $date, $date]);
        $id = (int)$pdo->lastInsertId();
        $postIds = [];
        for ($i=0; $i<$posts; $i++) {
            $actor = $i === 0 ? 1 : 2+($i%2);
            $body = $name.' original-'.$i;
            sql($pdo, 'INSERT INTO posts(topic_id,user_id,body_markdown,body_html,created_at) VALUES(?,?,?,?,DATE_ADD(?,INTERVAL ? MICROSECOND))', [$id, $actor, $body, '<p>'.$body.'</p>', $date, $i]);
            $postIds[] = (int)$pdo->lastInsertId();
        }
        sql($pdo, 'UPDATE topics SET reply_count=?,last_post_id=?,last_post_at=(SELECT created_at FROM posts WHERE id=?) WHERE id=?', [$posts-1, end($postIds), end($postIds), $id]);
        sql($pdo, 'INSERT INTO topic_participants(topic_id,user_id,last_post_id) SELECT topic_id,user_id,MAX(id) FROM posts WHERE topic_id=? AND status="normal" GROUP BY topic_id,user_id', [$id]);
        if ($pending) {
            sql($pdo, 'INSERT INTO topic_subscriptions(user_id,topic_id,created_at) SELECT id,?,UTC_TIMESTAMP(6) FROM users WHERE id BETWEEN 4 AND 30', [$id]);
            foreach ([2,3] as $actor) {
                $last = (int)sql($pdo, 'SELECT MAX(id) FROM posts WHERE topic_id=? AND user_id=?', [$id, $actor])->fetchColumn();
                sql($pdo, 'INSERT INTO notification_outbox(topic_id,post_id,actor_id,pending_topic_id,created_at) VALUES(?,?,?,?,UTC_TIMESTAMP(6))', [$id,$last,$actor,$id]);
            }
        }
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    $topic = ['id'=>$id, 'suffix'=>$suffix, 'category_id'=>$category, 'post_ids'=>$postIds];
    $owned['topics'][] = $topic;
    save_owned($context, $owned);
    return $topic;
}

function topic_state(PDO $pdo, int $id): array {
    $topic = sql($pdo, 'SELECT id,reply_count,last_post_id,last_post_at FROM topics WHERE id=?', [$id])->fetch();
    $posts = sql($pdo, 'SELECT id,user_id,status,created_at FROM posts WHERE topic_id=? ORDER BY id', [$id])->fetchAll();
    $normal = array_values(array_filter($posts, static fn(array $p): bool => $p['status'] === 'normal'));
    $participants = sql($pdo, 'SELECT user_id,last_post_id FROM topic_participants WHERE topic_id=? ORDER BY user_id', [$id])->fetchAll();
    $actual = $expected = [];
    foreach ($normal as $post) $expected[(int)$post['user_id']] = (int)$post['id'];
    foreach ($participants as $row) $actual[(int)$row['user_id']] = (int)$row['last_post_id'];
    ksort($actual); ksort($expected);
    $last = $normal ? end($normal) : null;
    return ['topic'=>$topic, 'total_posts'=>count($posts), 'normal_posts'=>count($normal), 'deleted_posts'=>count($posts)-count($normal),
        'max_normal_post_id'=>(int)($last['id'] ?? 0), 'latest_post_created_at'=>$last['created_at'] ?? null,
        'participants_actual'=>$actual, 'participants_expected'=>$expected,
        'consistent'=>$topic && (int)$topic['reply_count'] === max(0,count($normal)-1)
            && (int)$topic['last_post_id'] === (int)($last['id'] ?? 0) && $actual === $expected
            && (string)$topic['last_post_at'] >= (string)($last['created_at'] ?? '')];
}

function workers_start(array $context, array $owned, string $group, int $seconds): array {
    global $root;
    $topicIds = array_column($owned['topics'], 'id');
    write_json($context['run'].'/'.$group.'-input.json', ['database'=>$owned['database'], 'prefix'=>$owned['prefix'], 'topic_ids'=>$topicIds]);
    $children = [];
    try {
        for ($i=0; $i<2; $i++) {
            $id = $group.'-'.$i;
            // Keep argv ASCII: Windows PHP's proc_open otherwise mangles UTF-8 project paths.
            $command = ['cache/performance-audit/php/php.exe', '-n', '-d', 'extension_dir=cache/performance-audit/php/ext',
                '-d', 'extension=pdo_mysql', '-d', 'extension=mbstring', '-d', 'extension=curl',
                '-d', 'sys_temp_dir='.$context['relative'].'/tmp', 'scripts/check-concurrency.php', '--worker='.$context['relative'],
                '--worker-id='.$id, '--worker-seconds='.$seconds];
            $process = proc_open($command, [0=>['pipe','r'],1=>['file',$context['run'].'/'.$id.'-stdout.log','a'],
                2=>['file',$context['run'].'/'.$id.'-stderr.log','a']], $pipes, $root, null, ['bypass_shell'=>true]);
            if (!is_resource($process)) throw new RuntimeException('Cannot launch notification worker.');
            fclose($pipes[0]);
            $children[] = ['process'=>$process, 'id'=>$id, 'group'=>$group, 'pid'=>proc_get_status($process)['pid']];
        }
        $deadline = microtime(true)+12;
        do {
            $ready = true;
            foreach ($children as $child) {
                if (!proc_get_status($child['process'])['running']) throw new RuntimeException('Notification worker exited during startup.');
                clearstatcache(true, $context['run'].'/'.$child['id'].'-ready.json');
                $ready = $ready && is_file($context['run'].'/'.$child['id'].'-ready.json');
            }
            if ($ready) break;
            usleep(10000);
        } while (microtime(true)<$deadline);
        if (!$ready) throw new RuntimeException('Notification worker readiness deadline exceeded.');
        file_put_contents($context['run'].'/'.$group.'-go', 'go', LOCK_EX);
        return $children;
    } catch (Throwable $error) {
        $ignored = null;
        workers_stop($context, $children, $ignored);
        throw $error;
    }
}

function workers_stop(array $context, array &$children, ?array &$report): array {
    foreach ($children as $child) file_put_contents($context['run'].'/'.$child['group'].'-stop', 'stop', LOCK_EX);
    $results = [];
    $deadline = microtime(true)+8;
    foreach ($children as $child) {
        do {
            $status = proc_get_status($child['process']);
            if (!$status['running']) break;
            usleep(10000);
        } while (microtime(true)<$deadline);
        $terminated = $status['running'];
        if ($terminated) proc_terminate($child['process']);
        $exit = $status['exitcode'];
        $closed = proc_close($child['process']);
        if ($exit < 0) $exit = $closed;
        $path = $context['run'].'/'.$child['id'].'-result.json';
        $result = is_file($path) ? read_json($path) : ['error'=>'Missing worker result JSON.'];
        $result += ['id'=>$child['id'], 'pid'=>$child['pid']];
        $result['exit_code'] = $exit;
        $result['terminated_by_parent'] = $terminated;
        $result['reaped'] = true;
        $results[] = $result;
        if ($report !== null) {
            $report['workers'][] = $result;
            check($report, $child['id'].':clean_exit', !$terminated && $exit === 0 && empty($result['error']) && empty($result['deadline_reached']), $result);
        }
    }
    $children = [];
    return $results;
}

function worker_main(string $root, array $options): int {
    global $secrets;
    $relative = (string)$options['worker'];
    if (!preg_match('~^cache/performance-audit/concurrency/[A-Za-z0-9][A-Za-z0-9_.-]{0,99}$~D', $relative)) throw new RuntimeException('Invalid worker directory.');
    $run = local_path($relative);
    $id = (string)($options['worker-id'] ?? '');
    if (!preg_match('/^([a-z][a-z-]*)-[01]$/D', $id, $match)) throw new RuntimeException('Invalid worker identity.');
    $group = $match[1];
    $seconds = number($options, 'worker-seconds', 45, 5, 120);
    $result = ['id'=>$id, 'pid'=>getmypid(), 'batch_limit'=>100, 'started_at'=>microtime(true), 'calls'=>[], 'processed_batches'=>0];
    try {
        $input = read_json($run.'/'.$group.'-input.json');
        $fixture = read_json(local_path('cache/performance-audit/runtime-db/fixture.json'));
        [$pdo] = database($fixture, local_path('cache/performance-audit/runtime-db'), local_path('cache/performance-audit/site'));
        if ($fixture['database']['name'] !== $input['database']) throw new RuntimeException('Worker database changed.');
        $pdo->exec('SET SESSION innodb_lock_wait_timeout=2');
        write_json($run.'/'.$id.'-ready.json', ['pid'=>getmypid(), 'ready'=>true]);
        $deadline = microtime(true)+$seconds;
        while (!is_file($run.'/'.$group.'-go') && microtime(true)<$deadline) { clearstatcache(); usleep(5000); }
        while (microtime(true)<$deadline) {
            clearstatcache();
            if (is_file($run.'/'.$group.'-stop')) break;
            $pending = sql($pdo, 'SELECT id,topic_id FROM notification_outbox WHERE processed_at IS NULL ORDER BY id LIMIT 128')->fetchAll();
            foreach ($pending as $row) if (!in_array((int)$row['topic_id'], $input['topic_ids'], true)) throw new RuntimeException('Unowned pending outbox appeared; worker stopped before fanout.');
            $start = microtime(true);
            $processed = \process_notification_outbox(100);
            $result['processed_batches'] += $processed;
            if ($processed || count($result['calls']) < 2) $result['calls'][] = ['started_at'=>$start, 'finished_at'=>microtime(true),
                'processed'=>$processed, 'pending_topic_ids'=>array_values(array_unique(array_map('intval', array_column($pending, 'topic_id'))))];
            usleep($processed ? 1000 : 5000);
        }
        $result['deadline_reached'] = microtime(true)>=$deadline;
    } catch (Throwable $error) {
        $result['error'] = redact($error->getMessage());
        $result['error_class'] = $error::class;
        if ($error instanceof \PDOException) $result['pdo_error_info'] = $error->errorInfo;
    }
    $result['finished_at'] = microtime(true);
    write_json($run.'/'.$id.'-result.json', $result);
    return isset($result['error']) ? 1 : 0;
}

function drain(PDO $pdo, array $owned, int $seconds = 8): int {
    $ids = array_column($owned['topics'], 'id');
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $deadline = microtime(true)+$seconds;
    do {
        $pending = (int)sql($pdo, 'SELECT COUNT(*) FROM notification_outbox WHERE processed_at IS NULL AND topic_id IN ('.$marks.')', $ids)->fetchColumn();
        if (!$pending) break;
        usleep(10000);
    } while (microtime(true)<$deadline);
    return $pending;
}

function feed_ids(string $body): array {
    preg_match_all('~\bdata-topic-id="([0-9]+)"~', $body, $matches);
    return array_map('intval', $matches[1]);
}

function post_ids(string $body): array {
    preg_match_all('~<article\b[^>]*\bid="p([0-9]+)"~', $body, $matches);
    return array_map('intval', $matches[1]);
}

function expected_feed(PDO $pdo, int $size, ?int $category = null): array {
    $where = $category === null ? '' : ' AND t.category_id='.(int)$category;
    return array_map('intval', sql($pdo, 'SELECT t.id FROM topics t JOIN categories c ON c.id=t.category_id WHERE t.status="normal" AND c.is_visible=1'.$where.' ORDER BY t.is_pinned DESC,t.last_post_at DESC,t.id DESC LIMIT '.($size*2))->fetchAll(PDO::FETCH_COLUMN));
}

function seed_guard(PDO $pdo, ?array $before = null): array {
    $result = [];
    foreach (['topics'=>'id,category_id,user_id,slug,title,reply_count,last_post_id,is_pinned,is_locked,status,created_at,last_post_at',
        'posts'=>'id,topic_id,user_id,status,revision,body_markdown,body_html,created_at,updated_at',
        'categories'=>'id,slug,title,description,position,is_visible'] as $table=>$columns) {
        $max = $before[$table]['max_id'] ?? (int)sql($pdo, 'SELECT COALESCE(MAX(id),0) FROM '.$table)->fetchColumn();
        $rows = sql($pdo, 'SELECT '.$columns.' FROM '.$table.' WHERE id<=? ORDER BY id', [$max]);
        $hash = hash_init('sha256'); $count = 0;
        while ($row = $rows->fetch()) { hash_update($hash, json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n"); $count++; }
        $result[$table] = ['max_id'=>$max, 'rows'=>$count, 'sha256'=>hash_final($hash)];
    }
    return $result;
}

function cleanup(PDO $pdo, array $context, array $owned): array {
    if (!preg_match('/^cca-[a-z0-9-]+$/D', $owned['prefix']) || \load_config()['name'] !== $owned['database']) throw new RuntimeException('Cleanup ownership mismatch.');
    $ids = array_map('intval', array_column($owned['topics'], 'id'));
    $categories = array_map('intval', $owned['categories']);
    $counts = [];
    $pdo->beginTransaction();
    try {
        if ($ids) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            foreach (sql($pdo, 'SELECT id,slug FROM topics WHERE id IN ('.$marks.') FOR UPDATE', $ids)->fetchAll() as $row) {
                if (!str_starts_with($row['slug'], $owned['prefix'].'-')) throw new RuntimeException('Refusing to clean an unowned topic.');
            }
            $postIds = array_map('intval', sql($pdo, 'SELECT id FROM posts WHERE topic_id IN ('.$marks.')', $ids)->fetchAll(PDO::FETCH_COLUMN));
            foreach ($owned['topics'] as $topic) array_push($postIds, ...array_map('intval', $topic['post_ids']));
            $postIds = array_values(array_unique($postIds));
            $postMarks = implode(',', array_fill(0, count($postIds), '?'));
            $ref = '(ref_type="topic" AND ref_id IN ('.$marks.'))'; $refArgs = $ids;
            if ($postIds) { $ref .= ' OR (ref_type="post" AND ref_id IN ('.$postMarks.'))'; array_push($refArgs, ...$postIds); }
            foreach (sql($pdo, 'SELECT user_id,SUM(delta) delta FROM point_ledger WHERE '.$ref.' GROUP BY user_id', $refArgs)->fetchAll() as $row) sql($pdo, 'UPDATE users SET points=points-? WHERE id=?', [(int)$row['delta'],(int)$row['user_id']]);
            $counts['point_ledger'] = sql($pdo, 'DELETE FROM point_ledger WHERE '.$ref, $refArgs)->rowCount();
            $counts['notifications'] = sql($pdo, 'DELETE FROM notifications WHERE topic_id IN ('.$marks.') OR coalesce_topic_id IN ('.$marks.')', [...$ids,...$ids])->rowCount();
            $counts['notification_outbox'] = sql($pdo, 'DELETE FROM notification_outbox WHERE topic_id IN ('.$marks.')', $ids)->rowCount();
            $eventWhere = 'CAST(JSON_UNQUOTE(JSON_EXTRACT(payload_json,"$.topic_id")) AS UNSIGNED) IN ('.$marks.')';
            foreach (['outbox_events','failed_outbox_events','extension_jobs','extension_job_failures'] as $table) $counts[$table] = sql($pdo, 'DELETE FROM '.$table.' WHERE '.$eventWhere, $ids)->rowCount();
            $auditWhere = '(target_type="topic" AND target_id IN ('.$marks.')) OR CAST(JSON_UNQUOTE(JSON_EXTRACT(metadata_json,"$.topic_id")) AS UNSIGNED) IN ('.$marks.')';
            $auditArgs = [...$ids,...$ids];
            if ($postIds) { $auditWhere .= ' OR (target_type="post" AND target_id IN ('.$postMarks.'))'; array_push($auditArgs,...$postIds); }
            $counts['audit_logs'] = sql($pdo, 'DELETE FROM audit_logs WHERE '.$auditWhere, $auditArgs)->rowCount();
            if ($postIds) {
                if ((int)sql($pdo, 'SELECT COUNT(*) FROM post_attachments WHERE post_id IN ('.$postMarks.')', $postIds)->fetchColumn() !== 0) throw new RuntimeException('Unexpected attachments on owned fixture; refusing untracked file cleanup.');
                $counts['post_revisions'] = sql($pdo, 'DELETE FROM post_revisions WHERE post_id IN ('.$postMarks.')', $postIds)->rowCount();
                $counts['reactions'] = sql($pdo, 'DELETE FROM reactions WHERE post_id IN ('.$postMarks.')', $postIds)->rowCount();
                $counts['post_notifications'] = sql($pdo, 'DELETE FROM notifications WHERE post_id IN ('.$postMarks.')', $postIds)->rowCount();
            }
            foreach (['bookmarks','topic_subscriptions','topic_participants'] as $table) $counts[$table] = sql($pdo, 'DELETE FROM '.$table.' WHERE topic_id IN ('.$marks.')', $ids)->rowCount();
            $counts['posts'] = sql($pdo, 'DELETE FROM posts WHERE topic_id IN ('.$marks.')', $ids)->rowCount();
            $counts['topics'] = sql($pdo, 'DELETE FROM topics WHERE id IN ('.$marks.')', $ids)->rowCount();
        }
        foreach ($categories as $id) {
            $slug = sql($pdo, 'SELECT slug FROM categories WHERE id=? FOR UPDATE', [$id])->fetchColumn();
            if ($slug !== false && !str_starts_with((string)$slug, $owned['prefix'].'-')) throw new RuntimeException('Refusing to clean an unowned category.');
            $counts['categories'] = ($counts['categories'] ?? 0)+sql($pdo, 'DELETE FROM categories WHERE id=?', [$id])->rowCount();
        }
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    $keys = ['topics','categories','home-feed','site-stats','sitemap','admin-dashboard'];
    foreach ($categories as $id) array_push($keys, 'category-feed:'.$id, 'category-topics:'.$id);
    foreach ($ids as $id) $keys[] = 'topic:'.$id;
    \invalidate_many($keys);
    \invalidate_user_caches([1,2,3]);
    $remaining = (int)sql($pdo, 'SELECT COUNT(*) FROM topics WHERE LEFT(slug,?)=?', [strlen($owned['prefix'])+1,$owned['prefix'].'-'])->fetchColumn();
    return ['passed'=>$remaining === 0, 'rows_removed'=>$counts, 'remaining_owned_topics'=>$remaining,
        'uploaded_fixture_files'=>0, 'file_cleanup'=>'No attachments/uploads created; derived read caches invalidated through application APIs. Report/evidence files retained.'];
}

$run = '';
$report = ['schema_version'=>1, 'passed'=>false, 'status'=>'starting', 'started_utc'=>gmdate('c'),
    'assertions'=>[], 'http_waves'=>[], 'workers'=>[], 'authentication'=>[], 'cases'=>[]];
$children = [];
$owned = null;
$pdo = $admin = null;
$logOffsets = [];

try {
    foreach (['curl','pdo_mysql','mbstring'] as $extension) if (!extension_loaded($extension)) throw new RuntimeException('Missing extension: '.$extension);
    $runtime = local_path('cache/performance-audit/runtime-db');
    $site = local_path('cache/performance-audit/site');
    $output = local_path('cache/performance-audit/concurrency', false);
    if (!is_dir($output) && !mkdir($output, 0700)) throw new RuntimeException('Cannot create concurrency output directory.');
    if (isset($options['worker'])) {
        $run = local_path((string)$options['worker']);
    } else {
        $label = (string)($options['cleanup'] ?? $options['label'] ?? gmdate('Ymd-His').'-'.bin2hex(random_bytes(3)));
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,99}$/D', $label) || str_contains($label, '..')) throw new RuntimeException('Invalid run label.');
        $run = local_path('cache/performance-audit/concurrency/'.$label, false);
        if (isset($options['cleanup'])) {
            if (!is_dir($run)) throw new RuntimeException('Cleanup run is missing.');
        } elseif (file_exists($run) || !mkdir($run, 0700)) throw new RuntimeException('Run already exists or cannot be created.');
    }
    if (!is_dir($run.'/tmp') && !mkdir($run.'/tmp', 0700)) throw new RuntimeException('Cannot create local temp directory.');
    foreach (['TEMP','TMP','TMPDIR'] as $key) putenv($key.'='.$run.'/tmp');
    putenv('LITEBBS_REDIS_HOST='); putenv('LITEBBS_DB_PERSISTENT=0'); putenv('LITEBBS_ALLOW_TRUSTED_PLUGINS=1');
    ini_set('open_basedir', $root); ini_set('display_errors','0'); ini_set('log_errors','1');
    ini_set('error_log', $run.'/'.(isset($options['worker']) ? $options['worker-id'] : 'harness').'-php-error.log');
    ini_set('session.save_path', $run.'/tmp'); ini_set('session.gc_probability','0');
    ini_set('date.timezone','UTC'); date_default_timezone_set('UTC');
    if (isset($options['worker'])) exit(worker_main($root, $options));

    $fixture = read_json(local_path('cache/performance-audit/runtime-db/fixture.json'));
    [$pdo, $server] = database($fixture, $runtime, $site);
    $adminCredentials = $fixture['admin'];
    if ($adminCredentials['host'] !== '127.0.0.1' || (int)$adminCredentials['port'] !== 13387) throw new RuntimeException('Unexpected diagnostics endpoint.');
    $admin = new PDO('mysql:host=127.0.0.1;port=13387;dbname='.$fixture['database']['name'].';charset=utf8mb4', $adminCredentials['user'], $adminCredentials['pass'],
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES=>false, PDO::ATTR_TIMEOUT=>2]);
    $registry = read_json(local_path('cache/performance-audit/runtime-web/processes.json'));
    if (strcasecmp((string)realpath($registry['document_root']), $site) !== 0 || count($registry['backend_ports'] ?? []) !== 6) throw new RuntimeException('Expected the registered isolated six-worker Nginx pool.');
    $base = rtrim((string)($options['base-url'] ?? 'http://127.0.0.1:'.$registry['nginx_port']), '/');
    if ($base !== 'http://127.0.0.1:'.$registry['nginx_port'] || in_array((int)$registry['nginx_port'], [18988,18989], true)) throw new RuntimeException('Capacity/concurrency tests require Nginx, not a built-in server.');
    $origin = rtrim((string)$fixture['base_url'], '/');
    if ($origin !== 'http://127.0.0.1:18988') throw new RuntimeException('Configured fixture POST Origin changed.');
    $context = ['base'=>$base,'origin'=>$origin,'ua'=>(string)$fixture['user_agent'], 'run'=>$run,
        'relative'=>'cache/performance-audit/concurrency/'.$label, 'timeout'=>number($options,'timeout-ms',20000,1000,60000)];
    if (isset($options['cleanup'])) {
        $recovery = cleanup($pdo, $context, read_json($run.'/owned.json'));
        write_json($run.'/cleanup-recovery-'.gmdate('Ymd-His').'.json', $recovery);
        echo json_text($recovery); exit($recovery['passed'] ? 0 : 1);
    }
    $requests = number($options,'requests',60,50,1000);
    $concurrency = number($options,'concurrency',60,50,128);
    if ($requests < $concurrency) throw new RuntimeException('Requests must cover the full concurrency.');
    $rounds = number($options,'reply-rounds',2,1,10);
    $toggleRounds = number($options,'toggle-rounds',20,1,200);
    $workerSeconds = number($options,'worker-seconds',45,5,120);
    $sourceBefore = hashes($site);
    $report += ['label'=>$label, 'snapshot_note'=>(string)($options['snapshot-note'] ?? 'fixture-not-refreshed; logic validation, not a refreshed baseline'),
        'output_directory'=>$context['relative'], 'base_url'=>$base, 'post_origin'=>$origin, 'user_agent'=>$context['ua'],
        'fixture_refreshed_at'=>$fixture['refreshed_at'] ?? null, 'source_hashes_before'=>$sourceBefore, 'harness_sha256'=>hash_file('sha256',__FILE__),
        'environment'=>['php'=>PHP_VERSION, 'curl'=>curl_version()['version'], 'database'=>$server, 'pool'=>$registry],
        'load_model'=>['requests_per_reply_wave'=>$requests, 'client_concurrency'=>$concurrency, 'reply_rounds_per_actor_mode'=>$rounds,
            'toggle_rounds_per_initial_state'=>$toggleRounds, 'percentile_method'=>'nearest rank; no HTTP retries, redirects or warmup samples',
            'worker_limit'=>100, 'worker_deadline_seconds'=>$workerSeconds, 'http_timeout_ms'=>$context['timeout'],
            'capacity_scope'=>'Six PHP workers; 50+ client requests queue at Nginx. Built-in servers are not used.']];
    foreach (['runtime-web/logs/php-error.log','runtime-web/logs/error.log','runtime-db/logs/php-error.log'] as $relative) {
        $file = local_path('cache/performance-audit/'.$relative, false);
        $logOffsets[$file] = is_file($file) ? (int)filesize($file) : 0;
    }
    $report['database_status_before'] = diagnostics($admin);
    $sessions2 = authenticate($context,$fixture,$pdo,2,2,$report);
    $sessions3 = authenticate($context,$fixture,$pdo,3,1,$report);
    $sessions1 = authenticate($context,$fixture,$pdo,1,1,$report);
    check($report,'two_independent_real_sessions_same_actor',$sessions2[0]['cookie'] !== $sessions2[1]['cookie']);
    $probe = http($context,'/');
    check($report,'registered_nginx_http',$probe['status'] === 200 && header_value($probe,'x-performance-audit') === 'nginx-php-cgi-no-edge-cache');
    $settings = [];
    foreach (['reply_rate_max','reply_rate_window','topic_rate_max','post_interval'] as $key) $settings[$key] = \setting($key,'0');
    $report['effective_content_limits'] = $settings;
    check($report,'reply_rate_limit_and_interval_disabled',(int)$settings['reply_rate_max'] === 0 && (int)$settings['post_interval'] === 0,$settings);
    if ((int)$settings['reply_rate_max'] !== 0 || (int)$settings['post_interval'] !== 0) throw new RuntimeException('Configured content limit prevents a valid reply concurrency test. No settings were changed.');
    if (!isset($options['preflight'])) {
        $seedBefore = seed_guard($pdo);
        $report['protected_seed_before'] = $seedBefore;
        $owned = ['prefix'=>'cca-'.strtolower(gmdate('YmdHis')).'-'.bin2hex(random_bytes(4)), 'database'=>$fixture['database']['name'], 'categories'=>[], 'topics'=>[]];
        save_owned($context,$owned);
        foreach (['visible'=>1,'hidden'=>0] as $name=>$visible) {
            sql($pdo,'INSERT INTO categories(slug,title,description,position,is_visible) VALUES(?,?,?,1000,?)',[$owned['prefix'].'-'.$name,$owned['prefix'].' '.$name,'Owned concurrency fixture',$visible]);
            $owned['categories'][$name] = (int)$pdo->lastInsertId(); save_owned($context,$owned);
        }
        $category = $owned['categories']['visible'];
        $same = seed_topic($pdo,$context,$owned,'same-actor',$category);
        $mixed = seed_topic($pdo,$context,$owned,'mixed-actors',$category);
        \invalidate_many(['topics','categories','home-feed','category-feed:'.$category,'category-topics:'.$category]);

        foreach (['same-actor'=>$same,'mixed-actors'=>$mixed] as $mode=>$topic) {
            if ($mode === 'mixed-actors') $children = workers_start($context,$owned,'reply-worker',$workerSeconds);
            $responses = [];
            $body = $owned['prefix'].' repeated '.$mode.' identical payload';
            for ($round=0;$round<$rounds;$round++) {
                $items = [];
                for ($i=0;$i<$requests;$i++) $items[] = ['path'=>'/t/'.$topic['id'].'/reply','session'=>$mode === 'same-actor' ? $sessions2[$i%2] : ($i%2 ? $sessions2[0] : $sessions3[0]),
                    'form'=>['body'=>$body], 'location'=>'~^/t/'.$topic['id'].'#p[0-9]+$~D'];
                array_push($responses,...wave($context,$items,$concurrency,$mode.'-round-'.($round+1),$report,$admin));
            }
            if ($children) {
                check($report,$mode.':outbox_drained',drain($pdo,$owned) === 0);
                workers_stop($context,$children,$report);
            }
            $state = topic_state($pdo,$topic['id']);
            $actual = sql($pdo,'SELECT id,user_id,body_markdown FROM posts WHERE topic_id=? AND id<>? ORDER BY id',[$topic['id'],$topic['post_ids'][0]])->fetchAll();
            $redirectIds = [];
            foreach ($responses as $response) if (preg_match('~#p([0-9]+)$~',$response['location'],$m)) $redirectIds[] = (int)$m[1];
            sort($redirectIds,SORT_NUMERIC);
            $byActor = [];
            foreach ($actual as $post) $byActor[$post['user_id']] = ($byActor[$post['user_id']] ?? 0)+1;
            $evidence = ['state'=>$state, 'expected_replies'=>$requests*$rounds, 'rows_by_actor'=>$byActor,
                'redirect_ids'=>$redirectIds, 'database_post_ids'=>array_map('intval',array_column($actual,'id'))];
            $report['cases'][$mode] = $evidence;
            check($report,$mode.':posts_counts_last_post_participants',$state['consistent'] && count($actual) === $requests*$rounds,$state);
            check($report,$mode.':all_303_map_to_distinct_committed_posts',$redirectIds === array_map('intval',array_column($actual,'id')) && count(array_unique($redirectIds)) === $requests*$rounds,$evidence);
            check($report,$mode.':identical_body_and_actor_totals',count(array_filter($actual,static fn(array $p): bool => $p['body_markdown'] !== $body)) === 0
                && ($mode === 'same-actor' ? ($byActor[2] ?? 0) === $requests*$rounds : ($byActor[2] ?? 0) === intdiv($requests,2)*$rounds && ($byActor[3] ?? 0) === (int)ceil($requests/2)*$rounds),$byActor);
            write_json($run.'/report.json',$report);
        }

        $toggle = seed_topic($pdo,$context,$owned,'toggles',$category,2);
        $pairs = [];
        foreach (['bookmark','like'] as $kind) {
            $path = $kind === 'bookmark' ? '/topic/'.$toggle['id'].'/bookmark' : '/post/'.$toggle['post_ids'][1].'/like';
            $table = $kind === 'bookmark' ? 'bookmarks' : 'reactions';
            $column = $kind === 'bookmark' ? 'topic_id' : 'post_id';
            $target = $kind === 'bookmark' ? $toggle['id'] : $toggle['post_ids'][1];
            foreach ([0,1] as $initial) for ($round=0;$round<$toggleRounds;$round++) {
                sql($pdo,'DELETE FROM '.$table.' WHERE user_id=2 AND '.$column.'=?',[$target]);
                if ($initial) sql($pdo,'INSERT INTO '.$table.'(user_id,'.$column.',created_at) VALUES(2,?,UTC_TIMESTAMP(6))',[$target]);
                $items = [];
                foreach ($sessions2 as $session) $items[] = ['path'=>$path,'session'=>$session,'location'=>'~^/t/'.$toggle['id'].($kind === 'like' ? '#p'.$target : '').'$~D'];
                $name = $kind.'-initial-'.$initial.'-round-'.($round+1);
                $responses = wave($context,$items,2,$name,$report,$admin);
                $final = (int)sql($pdo,'SELECT COUNT(*) FROM '.$table.' WHERE user_id=2 AND '.$column.'=?',[$target])->fetchColumn();
                $pair = ['kind'=>$kind,'round'=>$round+1,'initial'=>$initial,'final'=>$final,'statuses'=>array_column($responses,'status'),'responses_valid'=>!array_filter($responses,static fn(array $r): bool => !$r['valid'])];
                $pairs[] = $pair;
                check($report,$name.':two_toggles_restore_initial',$final === $initial && $pair['responses_valid'],$pair);
            }
        }
        $report['cases']['double-toggles'] = $pairs;
        write_json($run.'/report.json',$report);

        $deleteRequests = $softTopics = $hardTopics = $deletedPostIds = [];
        for ($i=0;$i<12;$i++) {
            $topic = seed_topic($pdo,$context,$owned,'soft-delete-'.$i,$category,31,0,'2026-06-01 00:00:00.000000','normal',true);
            $softTopics[] = $topic;
            foreach ([29,30] as $index) {
                $pid = $topic['post_ids'][$index]; $deletedPostIds[] = $pid;
                $deleteRequests[] = ['path'=>'/post/'.$pid.'/delete','session'=>$index%2 ? $sessions3[0] : $sessions2[0], 'location'=>'~^/t/'.$topic['id'].'#replies$~D'];
            }
        }
        for ($i=0;$i<8;$i++) {
            $topic = seed_topic($pdo,$context,$owned,'hard-delete-'.$i,$category,31,0,'2026-06-01 00:00:00.000000','normal',true);
            $hardTopics[] = $topic;
            $confirmation = http($context,'/admin/content',$sessions1[0],['action'=>'delete','id'=>$topic['id']]);
            if ($confirmation['status'] !== 200) throw new RuntimeException('Delete confirmation failed: '.$confirmation['status']);
            $token = csrf($confirmation['body'],'confirm_token'); $secrets[] = $token;
            $deleteRequests[] = ['path'=>'/admin/content','session'=>$sessions1[0], 'form'=>['action'=>'delete','id'=>$topic['id'],'confirm_token'=>$token], 'location'=>'~^/admin/content$~D'];
        }
        $children = workers_start($context,$owned,'delete-worker',$workerSeconds);
        $deletions = wave($context,$deleteRequests,32,'delete-notification-overlap',$report,$admin);
        $pending = drain($pdo,$owned);
        $workerResults = workers_stop($context,$children,$report);
        $overlap = false;
        foreach ($workerResults as $worker) foreach ($worker['calls'] ?? [] as $call) if ($call['processed'] > 0) {
            foreach ($deletions as $response) if ($call['started_at'] < $response['completed_at'] && $call['finished_at'] > $response['submitted_at']) $overlap = true;
        }
        $deleteState = [];
        foreach ($softTopics as $topic) {
            $state = topic_state($pdo,$topic['id']); $deleteState[] = $state;
            check($report,'post-delete-'.$topic['id'].':invariants',$state['consistent'] && $state['normal_posts'] === 29 && $state['deleted_posts'] === 2,$state);
        }
        $hardIds = array_column($hardTopics,'id'); $hardMarks = implode(',',array_fill(0,count($hardIds),'?'));
        $remainingHard = (int)sql($pdo,'SELECT COUNT(*) FROM topics WHERE id IN ('.$hardMarks.')',$hardIds)->fetchColumn();
        $staleNotifications = (int)sql($pdo,'SELECT COUNT(*) FROM notifications n JOIN posts p ON p.id=n.post_id WHERE p.status<>"normal" AND p.topic_id IN ('.implode(',',array_fill(0,count($softTopics),'?')).')',array_column($softTopics,'id'))->fetchColumn();
        $staleOutbox = (int)sql($pdo,'SELECT COUNT(*) FROM notification_outbox WHERE processed_at IS NULL AND post_id IN ('.implode(',',array_fill(0,count($deletedPostIds),'?')).')',$deletedPostIds)->fetchColumn();
        check($report,'delete-worker:actual_processing_overlaps_http',$overlap,['processed_batches'=>array_sum(array_column($workerResults,'processed_batches'))]);
        check($report,'delete-worker:no_pending_or_deleted_post_notifications',$pending === 0 && $remainingHard === 0 && $staleNotifications === 0 && $staleOutbox === 0,
            ['pending'=>$pending,'remaining_hard_topics'=>$remainingHard,'deleted_post_notifications'=>$staleNotifications,'deleted_post_pending_outbox'=>$staleOutbox]);
        $report['cases']['delete-notification-overlap'] = ['real_http_overlap'=>$overlap,'soft_topic_states'=>$deleteState,'permanently_deleted_topic_ids'=>$hardIds,'workers'=>$workerResults];

        $theme = (string)(\load_config()['theme'] ?? 'default');
        $pageSize = \theme_page_size($theme,'home');
        $categorySize = \theme_page_size($theme,'category');
        $topicSize = \theme_page_size($theme,'topic');
        $cacheTopics = [];
        $fixtureCount = 2*max($pageSize,$categorySize)+6;
        for ($i=0;$i<$fixtureCount;$i++) {
            $date = gmdate('Y-m-d H:i:s', strtotime('2026-07-01 12:00:00 UTC')-$i).'.000000';
            $cacheTopics[] = seed_topic($pdo,$context,$owned,'cache-order-'.$i,$category,1,1,$date);
        }
        $hidden = seed_topic($pdo,$context,$owned,'hidden-category',$owned['categories']['hidden'],1,1,'2030-01-01 00:00:00.000000');
        $deleted = seed_topic($pdo,$context,$owned,'deleted-topic',$category,1,1,'2031-01-01 00:00:00.000000','deleted');
        $target = $cacheTopics[$pageSize+2];
        \invalidate_many(['topics','categories','home-feed','category-feed:'.$category,'category-topics:'.$category]);
        $paths = ['home-first'=>'/','home-second'=>'/forum-2','category-first'=>'/c/'.$category,'category-second'=>'/category-'.$category.'-2'];
        $beforePages = [];
        foreach ($paths as $name=>$path) {
            http($context,$path);
            $response = http($context,$path);
            $size = str_starts_with($name,'home') ? $pageSize : $categorySize;
            $expected = expected_feed($pdo,$size,str_starts_with($name,'home') ? null : $category);
            $ids = feed_ids($response['body']);
            $expected = array_slice($expected,str_ends_with($name,'second') ? $size : 0,$size);
            $beforePages[$name] = ['status'=>$response['status'],'ids'=>$ids,'expected_ids'=>$expected,'etag'=>header_value($response,'etag'),
                'page_cache'=>header_value($response,'x-litebbs-page-cache')];
            check($report,'cache-warm-'.$name,$response['status'] === 200 && $ids === $expected && in_array(header_value($response,'x-litebbs-page-cache'),['HIT','MIRROR'],true),$beforePages[$name]);
        }
        check($report,'cache-target-begins-on-second-page',in_array($target['id'],$beforePages['home-second']['ids'],true) && !in_array($target['id'],$beforePages['home-first']['ids'],true),$target);
        $keys = ['home-feed','category-feed:'.$category,'topic:'.$target['id']];
        $readVersions = static function () use ($site,$keys): array {
            $out = []; foreach ($keys as $key) $out[$key] = max(1,(int)@file_get_contents($site.'/cache/version-'.hash('sha256',$key))); return $out;
        };
        $versionsBefore = $readVersions();
        $reply = wave($context,[['path'=>'/t/'.$target['id'].'/reply','session'=>$sessions2[0], 'form'=>['body'=>$owned['prefix'].' cache generation reply'], 'location'=>'~^/t/'.$target['id'].'#p[0-9]+$~D']],1,'single-reply-cache-invalidation',$report,$admin);
        $replyCompleted = $reply[0]['completed_at'];
        $versionsAfter = $readVersions();
        $afterPages = [];
        foreach ($paths as $name=>$path) {
            $immediate = http($context,$path,null,null,['If-None-Match: '.$beforePages[$name]['etag']]);
            $ids = feed_ids($immediate['body']);
            $size = str_starts_with($name,'home') ? $pageSize : $categorySize;
            $expected = array_slice(expected_feed($pdo,$size,str_starts_with($name,'home') ? null : $category),str_ends_with($name,'second') ? $size : 0,$size);
            $afterPages[$name] = ['status'=>$immediate['status'],'ids'=>$ids,'expected_ids'=>$expected,'etag'=>header_value($immediate,'etag'),
                'page_cache'=>header_value($immediate,'x-litebbs-page-cache'),'elapsed_since_reply_ms'=>round((microtime(true)-$replyCompleted)*1000,3)];
            check($report,'immediate-cache-'.$name,$immediate['status'] === 200 && $ids === $expected && header_value($immediate,'etag') !== $beforePages[$name]['etag'],$afterPages[$name]);
        }
        check($report,'reply-advances-all-read-generations',!array_filter($keys,static fn(string $key): bool => $versionsAfter[$key] <= $versionsBefore[$key]),['before'=>$versionsBefore,'after'=>$versionsAfter]);
        check($report,'keyset-first-second-no-duplicate-or-hidden',!array_intersect($afterPages['home-first']['ids'],$afterPages['home-second']['ids'])
            && !array_intersect([$hidden['id'],$deleted['id']],array_merge($afterPages['home-first']['ids'],$afterPages['home-second']['ids'],$afterPages['category-first']['ids'],$afterPages['category-second']['ids'])));
        $cursorEvidence = [];
        foreach ([null,$category] as $categoryId) {
            \reset_request_scoped_cache();
            $size = $categoryId === null ? $pageSize : $categorySize;
            $cursor = \LiteBBS\Application\NumericPageCursor::feed(2,$size,$categoryId);
            $decoded = \LiteBBS\Application\FeedCursor::decode($cursor);
            $rows = \read_feed_rows($decoded,$size,$categoryId,null,null);
            $expected = array_slice(expected_feed($pdo,$size,$categoryId),$size,$size);
            $actual = array_map('intval',array_column(array_slice($rows,0,$size),'id'));
            $cursorEvidence[] = ['category_id'=>$categoryId,'cursor'=>$decoded,'actual_ids'=>$actual,'expected_ids'=>$expected];
            check($report,'real-data-keyset-'.($categoryId ?? 'home'),$actual === $expected,end($cursorEvidence));
        }
        $thread = $mixed['id'];
        $expectedPosts = array_map('intval',sql($pdo,'SELECT id FROM posts WHERE topic_id=? AND status="normal" ORDER BY id LIMIT '.($topicSize*2),[$thread])->fetchAll(PDO::FETCH_COLUMN));
        $topicPages = [];
        foreach (['/t/'.$thread,'/topic-'.$thread.'-2'] as $index=>$path) {
            $response = http($context,$path);
            $actual = post_ids($response['body']);
            $expected = array_slice($expectedPosts,$index*$topicSize,$topicSize);
            $topicPages[] = ['path'=>$path,'status'=>$response['status'],'ids'=>$actual,'expected_ids'=>$expected];
            check($report,'topic-real-data-keyset-page-'.($index+1),$response['status'] === 200 && $actual === $expected,end($topicPages));
        }
        $report['cases']['cache-and-keyset'] = ['page_sizes'=>['home'=>$pageSize,'category'=>$categorySize,'topic'=>$topicSize],
            'target_topic_id'=>$target['id'],'hidden_topic_id'=>$hidden['id'],'deleted_topic_id'=>$deleted['id'],
            'before'=>$beforePages,'immediate_after'=>$afterPages,'generations_before'=>$versionsBefore,'generations_after'=>$versionsAfter,
            'real_keysets'=>$cursorEvidence,'topic_pages'=>$topicPages];
    }
    $report['status'] = 'completed';
} catch (Throwable $error) {
    $report['status'] = 'failed';
    $report['fatal_error'] = ['class'=>$error::class,'message'=>redact($error->getMessage()),'file'=>str_replace($root.DIRECTORY_SEPARATOR,'',$error->getFile()),'line'=>$error->getLine()];
    if ($error instanceof \PDOException) $report['fatal_error']['pdo_error_info'] = $error->errorInfo;
    fwrite(STDERR,redact($error->getMessage())."\n");
} finally {
    if ($children && isset($context)) workers_stop($context,$children,$report);
    if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    if ($owned !== null && $pdo instanceof PDO && isset($context)) {
        try { $report['cleanup'] = cleanup($pdo,$context,$owned); check($report,'owned_fixture_cleanup',$report['cleanup']['passed'],$report['cleanup']); }
        catch (Throwable $error) { $report['cleanup'] = ['passed'=>false,'error'=>redact($error->getMessage())]; check($report,'owned_fixture_cleanup',false,$report['cleanup']); }
    }
    if (isset($seedBefore) && $pdo instanceof PDO) {
        try { $report['protected_seed_after'] = seed_guard($pdo,$seedBefore); check($report,'seed_topics_posts_categories_unchanged',$report['protected_seed_after'] === $seedBefore,$report['protected_seed_after']); }
        catch (Throwable $error) { check($report,'seed_guard_available',false,redact($error->getMessage())); }
    }
    if ($admin instanceof PDO && isset($report['database_status_before'])) {
        $report['database_status_after'] = diagnostics($admin);
        $newDeadlocks = ($report['database_status_after']['Innodb_deadlocks'] ?? 0)-($report['database_status_before']['Innodb_deadlocks'] ?? 0);
        check($report,'no_new_innodb_deadlocks',$newDeadlocks === 0,['delta'=>$newDeadlocks,'scope'=>'MariaDB global counter; correlate request/worker logs and latest deadlock SQL.']);
        if ($newDeadlocks) $report['last_deadlock_evidence'] = deadlock($admin,$run,'final');
    }
    $logs = [];
    foreach ($logOffsets as $file=>$offset) {
        clearstatcache(true,$file);
        $size = is_file($file) ? (int)filesize($file) : 0;
        $text = $size > $offset ? (string)file_get_contents($file,false,null,$offset,min(4*1024*1024,$size-$offset)) : '';
        $lines = [];
        foreach (preg_split('/\R/',$text) ?: [] as $line) if (preg_match('~1213|1205|deadlock|SQLSTATE|Fatal error|Uncaught|upstream.*(?:failed|timed out)~i',$line)) $lines[] = redact($line);
        $logs[] = ['path'=>str_replace('\\','/',substr($file,strlen($root)+1)),'offset_before'=>$offset,'bytes_after'=>$size,'error_lines'=>$lines,'truncated'=>$size-$offset > 4*1024*1024];
    }
    $report['new_log_evidence'] = $logs;
    if ($run !== '' && is_dir($run)) write_json($run.'/log-evidence.json',$logs);
    if (isset($sourceBefore,$site)) {
        $report['source_hashes_after'] = hashes($site);
        check($report,'source_stable_during_run',$sourceBefore === $report['source_hashes_after']);
    }
    $allResponses = [];
    foreach ($report['http_waves'] as $item) $allResponses[$item['name']] = ['requests'=>$item['requests'],'errors'=>$item['errors'],'total_ms'=>$item['total_ms'],'statuses'=>$item['statuses']];
    $report['http_summary'] = ['measured_requests'=>array_sum(array_column($report['http_waves'],'requests')),
        'validation_errors'=>array_sum(array_column($report['http_waves'],'errors')),'waves'=>$allResponses];
    $groups = [];
    if ($run !== '' && is_file($run.'/requests.jsonl')) {
        $stream = fopen($run.'/requests.jsonl','rb');
        while (($line = fgets($stream)) !== false) {
            $response = json_decode($line,true,32,JSON_THROW_ON_ERROR);
            $group = (string)preg_replace('/(?:-initial-[01])?-round-[0-9]+$/','',$response['case']);
            $groups[$group] ??= ['requests'=>0,'errors'=>0,'statuses'=>[],'total_samples'=>[],'ttfb_samples'=>[],'login_redirects'=>0];
            $groups[$group]['requests']++;
            $groups[$group]['errors'] += $response['valid'] ? 0 : 1;
            $groups[$group]['statuses'][$response['status']] = ($groups[$group]['statuses'][$response['status']] ?? 0)+1;
            $groups[$group]['total_samples'][] = $response['total_ms'];
            $groups[$group]['ttfb_samples'][] = $response['ttfb_ms'];
            $groups[$group]['login_redirects'] += in_array('login_redirect',$response['failures'],true) ? 1 : 0;
        }
        fclose($stream);
        foreach ($groups as &$group) {
            $group['total_ms'] = percentiles($group['total_samples']); $group['ttfb_ms'] = percentiles($group['ttfb_samples']);
            $group['statuses'] = (object)$group['statuses'];
            unset($group['total_samples'],$group['ttfb_samples']);
        }
        unset($group);
    }
    $report['http_summary']['groups'] = $groups;
    $report['finished_utc'] = gmdate('c');
    $report['passed'] = $report['status'] === 'completed' && $report['assertions'] !== []
        && !array_filter($report['assertions'],static fn(array $a): bool => !$a['passed']);
    $report['failed_assertions'] = array_values(array_map(static fn(array $a): string => $a['name'],array_filter($report['assertions'],static fn(array $a): bool => !$a['passed'])));
    if ($run !== '' && is_dir($run)) write_json($run.'/report.json',$report);
}

echo json_text(isset($options['compact']) ? ['report'=>($report['output_directory'] ?? $run).'/report.json',
    'passed'=>$report['passed'],'status'=>$report['status'],'fatal_error'=>$report['fatal_error'] ?? null,
    'failed_assertions'=>$report['failed_assertions'],'groups'=>$report['http_summary']['groups'],
    'cleanup'=>$report['cleanup'] ?? null,'last_deadlock_evidence'=>$report['last_deadlock_evidence'] ?? null] : $report);
exit($report['passed'] ? 0 : 1);
