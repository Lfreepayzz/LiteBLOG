<?php
declare(strict_types=1);

/**
 * Runtime preflight for millisecond-level serving.
 *
 * Usage (on the web server, from the project root):
 *   php scripts/preflight.php
 *
 * Exit code 0 means every required item passed. WARN items do not block
 * startup but will keep anonymous requests in the tens of milliseconds.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require (string)realpath(__DIR__."/..").'/app/kernel.php';

final class Preflight
{
    private int $failures = 0;
    private int $warnings = 0;

    public function pass(string $label, string $detail = ''): void
    {
        $this->line('PASS', $label, $detail);
    }

    public function warn(string $label, string $detail = ''): void
    {
        $this->warnings++;
        $this->line('WARN', $label, $detail);
    }

    public function fail(string $label, string $detail = ''): void
    {
        $this->failures++;
        $this->line('FAIL', $label, $detail);
    }

    public function check(bool $ok, string $label, string $detail = '', bool $required = true): void
    {
        if ($ok) {
            $this->pass($label, $detail);
            return;
        }
        if ($required) {
            $this->fail($label, $detail);
        } else {
            $this->warn($label, $detail);
        }
    }

    public function summary(): int
    {
        fwrite(STDOUT, sprintf("\n%d failure(s), %d warning(s)\n", $this->failures, $this->warnings));
        if ($this->failures === 0) {
            fwrite(STDOUT, "Required runtime checks passed.\n");
            return 0;
        }
        fwrite(STDOUT, "Fix every FAIL item before benchmarking.\n");
        return 1;
    }

    private function line(string $status, string $label, string $detail): void
    {
        fwrite(STDOUT, sprintf("[%s] %s%s\n", $status, $label, $detail === '' ? '' : ' - '.$detail));
    }
}

$check = new Preflight();
$root = (string)realpath(__DIR__."/..");

$check->check(version_compare(PHP_VERSION, '8.1.0', '>='), 'PHP 8.1+', PHP_VERSION);

$opcache = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
$opcacheOn = is_array($opcache) && !empty($opcache['opcache_enabled']);
$check->check($opcacheOn, 'OPcache enabled');
if ($opcacheOn) {
    $check->check(
        (string)ini_get('opcache.validate_timestamps') === '0',
        'OPcache validate_timestamps=0',
        'current='.((string)ini_get('opcache.validate_timestamps') ?: '1'),
        false
    );
}

$redisHost = (string)(getenv('LITEBBS_REDIS_HOST') ?: '');
$apcu = function_exists('apcu_enabled') && apcu_enabled();
if ($apcu) {
    $check->pass('APCu enabled');
} elseif ($redisHost !== '') {
    $check->warn('APCu missing', 'theme/plugin L1 caches disabled; Redis still serves shared caches');
} else {
    $check->fail('APCu missing', 'install APCu or configure LITEBBS_REDIS_HOST');
}

if ($redisHost !== '') {
    $redisOk = false;
    $redisDetail = '';
    if (!class_exists(Redis::class)) {
        $redisDetail = 'ext-redis is unavailable';
    } else {
        try {
            $redis = new Redis();
            $timeout = (float)(getenv('LITEBBS_REDIS_TIMEOUT') ?: 0.5);
            if (!$redis->connect($redisHost, (int)(getenv('LITEBBS_REDIS_PORT') ?: 6379), $timeout)) {
                throw new RuntimeException('connect failed');
            }
            $password = getenv('LITEBBS_REDIS_PASSWORD');
            if ($password !== false && $password !== '' && !$redis->auth($password)) {
                throw new RuntimeException('authentication failed');
            }
            $database = (int)(getenv('LITEBBS_REDIS_DATABASE') ?: 0);
            if ($database !== 0 && !$redis->select($database)) {
                throw new RuntimeException('database selection failed');
            }
            if (!$redis->ping()) {
                throw new RuntimeException('ping failed');
            }
            $redisOk = true;
        } catch (Throwable $error) {
            $redisDetail = $error->getMessage();
        }
    }
    $check->check($redisOk, 'Redis reachable', $redisDetail);
    $check->check(
        getenv('LITEBBS_REDIS_PERSISTENT') !== '0',
        'Redis persistent connections',
        'set LITEBBS_REDIS_PERSISTENT=0 only if the extension rejects pconnect',
        false
    );
} else {
    $check->warn('Redis not configured', 'page/object caches fall back to APCu/file');
}

try {
    $config = load_config();
} catch (Throwable $error) {
    $config = null;
    $check->fail('Database configuration', $error->getMessage());
}

if (is_array($config)) {
    $driver = strtolower((string)($config['driver'] ?? 'mysql'));
    if ($driver === 'sqlite') {
        $path = (string)($config['path'] ?? '');
        $check->check($path !== '' && is_file($path), 'Database configuration present', $path);
        $check->check(extension_loaded('pdo_sqlite'), 'pdo_sqlite extension');
        if ($path !== '' && is_file($path) && extension_loaded('pdo_sqlite')) {
            try {
                $pdo = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]);
                $pdo->query('SELECT 1');
                $check->pass('Database reachable', 'SQLite '.(string)$pdo->query('SELECT sqlite_version()')->fetchColumn());
            } catch (Throwable $error) {
                $check->fail('Database reachable', $error->getMessage());
            }
        }
    } else {
        $database = (string)($config['name'] ?? '');
        $check->check($database !== '', 'Database configuration present', $database);
        $check->check(extension_loaded('pdo_mysql'), 'pdo_mysql extension');
        if ($database !== '' && extension_loaded('pdo_mysql')) {
            try {
                $dsn = 'mysql:host='.(string)($config['host'] ?? 'localhost')
                    .';port='.(int)($config['port'] ?? 3306)
                    .';dbname='.$database.';charset=utf8mb4';
                $pdo = new PDO($dsn, (string)($config['user'] ?? ''), (string)($config['pass'] ?? ''), [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_TIMEOUT => 3,
                ]);
                $pdo->query('SELECT 1');
                $check->pass('Database reachable', (string)$pdo->getAttribute(PDO::ATTR_SERVER_VERSION));
            } catch (Throwable $error) {
                $check->fail('Database reachable', $error->getMessage());
            }
        }
        $check->check(
            getenv('LITEBBS_DB_PERSISTENT') === '1',
            'Persistent database connections',
            'set LITEBBS_DB_PERSISTENT=1',
            false
        );
    }
}

$cacheDir = $root.'/cache';
$cacheOk = is_dir($cacheDir) || @mkdir($cacheDir, 0700, true);
$probe = $cacheOk ? @tempnam($cacheDir, 'preflight-') : false;
$cacheOk = $probe !== false;
if ($probe !== false) {
    @unlink($probe);
}
$check->check($cacheOk, 'Cache directory writable', $cacheDir);

$scripts = ['cleanup.php', 'outbox-worker.php', 'notifications-worker.php', 'extension-worker.php', 'flush-topic-views.php'];
$missing = array_values(array_filter(
    $scripts,
    static fn(string $name): bool => !is_file($root.'/scripts/'.$name)
));
$check->check($missing === [], 'Background scripts present', $missing === [] ? '5/5' : 'missing: '.implode(', ', $missing));

$check->check(
    getenv('LITEBBS_TIMING_HEADERS') === '0',
    'Timing headers disabled in production',
    'set LITEBBS_TIMING_HEADERS=0 after verification',
    false
);

$sessionHandler = (string)ini_get('session.save_handler');
if ($sessionHandler === 'redis') {
    $savePath = (string)ini_get('session.save_path');
    $check->check(
        str_contains($savePath, 'persistent=1'),
        'Redis session persistent connection',
        'add persistent=1 to session.save_path',
        false
    );
} else {
    $check->warn('Session handler', 'current='.($sessionHandler !== '' ? $sessionHandler : 'files').'; multi-node deployments should use Redis');
}

exit($check->summary());
