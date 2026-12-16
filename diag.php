<?php
declare(strict_types=1);

/**
 * LiteBBS standalone diagnostics.
 * Upload to the site root (next to index.php), open https://<domain>/diag.php,
 * send the output back, then DELETE this file from the server.
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
while (ob_get_level() > 0) { @ob_end_clean(); }
ob_start();
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$GLOBALS['diag'] = [
    'root' => __DIR__,
    'lines' => [],
    'errors' => [],
    'failures' => 0,
    'rendered' => false,
    'log' => null,
    'pdo' => null,
    'cfg' => null,
];

function diag_out(string $line = ''): void
{
    $GLOBALS['diag']['lines'][] = $line;
}

function diag_section(string $title): void
{
    diag_out();
    diag_out('==== '.$title.' ====');
}

function diag_preview(string $value, int $max = 240): string
{
    $value = (string)preg_replace('/\s+/', ' ', $value);
    $value = (string)preg_replace('/[\x00-\x1F\x7F]/', '?', $value);
    if (function_exists('mb_substr')) return mb_strlen($value) > $max ? mb_substr($value, 0, $max).'...' : $value;
    return strlen($value) > $max ? substr($value, 0, $max).'...' : $value;
}

function diag_path_info(string $path): string
{
    if (is_link($path)) return 'symlink -> '.@readlink($path);
    if (is_dir($path)) return 'dir writable='.(is_writable($path) ? 'yes' : 'NO');
    if (is_file($path)) {
        return 'file size='.@filesize($path)
            .' readable='.(is_readable($path) ? 'yes' : 'NO')
            .' writable='.(is_writable($path) ? 'yes' : 'NO')
            .' mtime='.date('Y-m-d H:i:s', (int)@filemtime($path));
    }
    return 'MISSING';
}

function diag_drain_errors(int $from): void
{
    $errors = $GLOBALS['diag']['errors'];
    for ($i = $from, $n = count($errors); $i < $n; $i++) {
        $e = $errors[$i];
        diag_out('       [PHP '.$e['label'].'] '.$e['message'].' @ '.$e['file'].':'.$e['line']);
    }
}

function diag_step(string $label, callable $fn): mixed
{
    $before = count($GLOBALS['diag']['errors']);
    $t0 = microtime(true);
    try {
        $result = $fn();
        diag_out(sprintf('[ OK ] %s (%.1f ms)', $label, (microtime(true) - $t0) * 1000));
        diag_drain_errors($before);
        return $result;
    } catch (\Throwable $e) {
        $GLOBALS['diag']['failures']++;
        diag_out(sprintf('[FAIL] %s (%.1f ms)', $label, (microtime(true) - $t0) * 1000));
        diag_out('       '.get_class($e).': '.$e->getMessage());
        diag_out('       at '.$e->getFile().':'.$e->getLine());
        if (class_exists('LiteBBS\\Framework\\ResponseHalt', false) && $e instanceof \LiteBBS\Framework\ResponseHalt) {
            $response = $e->response;
            diag_out('       ResponseHalt status='.$response->status.' bytes='.strlen($response->body).' body='.diag_preview($response->body, 200));
        }
        diag_drain_errors($before);
        return null;
    }
}

function diag_tail(string $file, int $bytes = 4000): string
{
    $size = @filesize($file);
    if (!is_int($size) || $size <= 0) return '';
    $handle = @fopen($file, 'rb');
    if ($handle === false) return '';
    @fseek($handle, max(0, $size - $bytes));
    $data = (string)stream_get_contents($handle);
    fclose($handle);
    return $data;
}

register_shutdown_function(static function (): void {
    if (!empty($GLOBALS['diag']['rendered'])) return;
    $error = error_get_last();
    $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];
    if (is_array($error) && in_array((int)$error['type'], $fatalTypes, true)) {
        $GLOBALS['diag']['lines'][] = '';
        $GLOBALS['diag']['lines'][] = '!!!! FATAL / CRASH !!!!';
        $GLOBALS['diag']['lines'][] = 'message: '.$error['message'];
        $GLOBALS['diag']['lines'][] = 'file: '.$error['file'].':'.$error['line'];
    }
    $logFile = $GLOBALS['diag']['log'] ?? null;
    if (is_string($logFile) && is_file($logFile)) {
        $logText = trim((string)@file_get_contents($logFile));
        if ($logText !== '') {
            $GLOBALS['diag']['lines'][] = '';
            $GLOBALS['diag']['lines'][] = '---- error_log ----';
            $GLOBALS['diag']['lines'][] = $logText;
        }
    }
    $body = implode("\n", $GLOBALS['diag']['lines'])."\n";
    while (ob_get_level() > 0) { @ob_end_clean(); }
    if (!headers_sent()) {
        http_response_code(200);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
    }
    echo $body;
});

set_error_handler(static function (int $errno, string $errstr, string $file = '', int $line = 0): bool {
    if (!(error_reporting() & $errno)) return false;
    $labels = [
        E_WARNING => 'WARNING',
        E_NOTICE => 'NOTICE',
        E_DEPRECATED => 'DEPRECATED',
        E_USER_WARNING => 'USER_WARNING',
        E_USER_NOTICE => 'USER_NOTICE',
        E_USER_DEPRECATED => 'USER_DEPRECATED',
        E_RECOVERABLE_ERROR => 'RECOVERABLE',
    ];
    $GLOBALS['diag']['errors'][] = [
        'label' => $labels[$errno] ?? ('E'.$errno),
        'message' => $errstr,
        'file' => $file,
        'line' => $line,
    ];
    return true;
});

$diagRoot = __DIR__;
$diagOriginalErrorLog = (string)ini_get('error_log');

// Capture the application's error_log() output for this request.
$logCandidates = [
    rtrim((string)sys_get_temp_dir(), '/\\').'/litebbs-diag-'.getmypid().'.log',
    $diagRoot.'/cache/litebbs-diag.log',
];
foreach ($logCandidates as $candidate) {
    if (@file_put_contents($candidate, '') !== false) {
        if (@ini_set('error_log', $candidate) !== false) $GLOBALS['diag']['log'] = $candidate;
        break;
    }
}

diag_section('LiteBBS 独立诊断');
diag_out('请将本页完整内容反馈；诊断完成后请立即从服务器删除 diag.php。');
diag_out('time='.date('c').' diag_file='.__FILE__);

diag_section('1. PHP 与请求环境');
diag_out('php='.PHP_VERSION.' sapi='.PHP_SAPI.' os='.PHP_OS.' int_size='.PHP_INT_SIZE);
diag_out('server='.($_SERVER['SERVER_SOFTWARE'] ?? '').' https='.(!empty($_SERVER['HTTPS']) ? 'on' : 'off'));
diag_out('host='.($_SERVER['HTTP_HOST'] ?? '').' uri='.($_SERVER['REQUEST_URI'] ?? ''));
diag_out('document_root='.($_SERVER['DOCUMENT_ROOT'] ?? '').' script='.($_SERVER['SCRIPT_FILENAME'] ?? ''));
foreach ([
    'memory_limit', 'max_execution_time', 'display_errors', 'error_reporting', 'log_errors', 'error_log',
    'open_basedir', 'disable_functions', 'session.save_handler', 'session.save_path', 'upload_tmp_dir',
    'date.timezone', 'zlib.output_compression', 'opcache.enable', 'apc.enabled', 'user_ini.filename',
] as $iniKey) {
    diag_out('ini '.$iniKey.' = '.(string)ini_get($iniKey));
}
$extensions = ['mbstring', 'pdo', 'pdo_sqlite', 'pdo_mysql', 'sqlite3', 'session', 'json', 'hash', 'filter', 'openssl', 'curl', 'zip', 'iconv', 'intl', 'gd', 'fileinfo', 'apcu', 'Zend OPcache', 'redis'];
$loaded = [];
$missing = [];
foreach ($extensions as $ext) {
    if (extension_loaded($ext)) $loaded[] = $ext; else $missing[] = $ext;
}
diag_out('extensions loaded = '.implode(', ', $loaded));
diag_out('extensions missing = '.implode(', ', $missing));

diag_section('2. 关键文件与目录');
$keyPaths = [
    'index.php', 'install.php', '404.php', '.htaccess', '.gitignore',
    'app/version.php', 'app/core.php', 'app/kernel.php', 'app/plugin.php', 'app/template.php', 'app/share.php', 'app/mirror.php',
    'scripts/runtime-sqlite.php', 'scripts/runtime-login.php', 'scripts/runtime-assets.php',
    'database', 'database/.htaccess', 'database/config.php', 'database/install.lock', 'database/schema.sql', 'database/schema.sqlite.sql',
    'cache', 'uploads', 'templates/defaultbbs/layout.php',
];
foreach ($keyPaths as $relative) {
    $full = $diagRoot.'/'.$relative;
    diag_out(sprintf('%-36s %s', $relative, diag_path_info($full)));
}
$sqliteFiles = glob($diagRoot.'/database/*.sqlite') ?: [];
foreach ($sqliteFiles as $sqliteFile) {
    diag_out(sprintf('%-36s %s', 'database/'.basename($sqliteFile), diag_path_info($sqliteFile)));
    foreach (['-wal', '-shm'] as $suffix) {
        if (is_file($sqliteFile.$suffix)) diag_out(sprintf('%-36s %s', 'database/'.basename($sqliteFile).$suffix, diag_path_info($sqliteFile.$suffix)));
    }
}

diag_section('3. .htaccess 当前内容');
foreach ([$diagRoot.'/.htaccess', $diagRoot.'/database/.htaccess'] as $htFile) {
    diag_out('---- '.$htFile.' ----');
    if (is_file($htFile)) {
        $raw = (string)@file_get_contents($htFile);
        diag_out('bytes='.strlen($raw).' crlf='.substr_count($raw, "\r").' bom='.(substr($raw, 0, 3) === "\xEF\xBB\xBF" ? 'yes' : 'no'));
        diag_out(rtrim($raw));
    } else {
        diag_out('MISSING');
    }
}

diag_section('4. database/config.php（敏感值已隐藏）');
$configFile = $diagRoot.'/database/config.php';
$cfg = null;
if (is_file($configFile)) {
    try {
        $loadedConfig = require $configFile;
        if (is_array($loadedConfig)) {
            $cfg = $loadedConfig;
            $GLOBALS['diag']['cfg'] = $cfg;
            $masked = $cfg;
            foreach (['pass', 'key', 'market_signing_key', 'market_public_key'] as $secretKey) {
                if (array_key_exists($secretKey, $masked)) {
                    $masked[$secretKey] = is_string($masked[$secretKey]) ? '(hidden, length='.strlen($masked[$secretKey]).')' : '(hidden)';
                }
            }
            diag_out(print_r($masked, true));
        } else {
            diag_out('[FAIL] config.php 未返回数组，实际类型: '.gettype($loadedConfig));
            $GLOBALS['diag']['failures']++;
        }
    } catch (\Throwable $e) {
        diag_out('[FAIL] 读取 config.php 失败: '.get_class($e).': '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine());
        $GLOBALS['diag']['failures']++;
    }
} else {
    diag_out('MISSING: database/config.php');
}
if (is_array($cfg)) {
    $driver = strtolower((string)($cfg['driver'] ?? 'mysql'));
    diag_out('driver='.$driver.' theme='.(string)($cfg['theme'] ?? ''));
    if ($driver === 'sqlite') {
        $path = (string)($cfg['path'] ?? '');
        diag_out('sqlite path='.$path);
        diag_out('sqlite is_file='.(is_file($path) ? 'yes' : 'NO').' readable='.(is_readable($path) ? 'yes' : 'NO').' writable='.(is_writable($path) ? 'yes' : 'NO').' link='.(is_link($path) ? 'yes' : 'no'));
        diag_out('sqlite dirname_realpath='.var_export(realpath(dirname($path)), true));
        diag_out('database_realpath='.var_export(realpath($diagRoot.'/database'), true));
        if (is_file($path)) {
            $head = (string)@file_get_contents($path, false, null, 0, 16);
            diag_out('sqlite header='.bin2hex($head).' valid_magic='.(str_starts_with($head, "SQLite format 3") ? 'yes' : 'no'));
        }
    } elseif ($driver === 'mysql') {
        diag_out('mysql host='.(string)($cfg['host'] ?? '').' port='.(int)($cfg['port'] ?? 0).' dbname='.(string)($cfg['name'] ?? '').' user='.(string)($cfg['user'] ?? ''));
    }
}

diag_section('5. 缓存与 Session 写入');
diag_step('cache 目录可创建并可写', static function () use ($diagRoot): string {
    $dir = $diagRoot.'/cache';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('无法创建 cache 目录: '.$dir);
    $file = $dir.'/.diag-'.bin2hex(random_bytes(4)).'.tmp';
    if (@file_put_contents($file, 'ok') === false) throw new RuntimeException('cache 目录不可写: '.$dir);
    @unlink($file);
    return $dir;
});
diag_step('database 目录可写', static function () use ($diagRoot): void {
    $dir = $diagRoot.'/database';
    if (!is_dir($dir)) throw new RuntimeException('database 目录不存在');
    $file = $dir.'/.diag-'.bin2hex(random_bytes(4)).'.tmp';
    if (@file_put_contents($file, 'ok') === false) throw new RuntimeException('database 目录不可写: '.$dir);
    @unlink($file);
});
diag_step('session_start / session_write_close', static function (): string {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        if (!@session_start()) throw new RuntimeException('session_start() 返回 false');
    }
    $id = session_id();
    if ($id === '') throw new RuntimeException('session_id() 为空');
    $_SESSION['diag'] = 1;
    session_write_close();
    return $id;
});
$sessionPath = (string)ini_get('session.save_path');
if ($sessionPath === '') $sessionPath = (string)sys_get_temp_dir();
diag_out('session.save_path 实际='.$sessionPath.' writable='.(is_writable($sessionPath) ? 'yes' : 'NO'));

diag_section('6. 数据库直连测试（不经过框架）');
diag_step('建立 PDO 连接', static function () use ($cfg): PDO {
    if (!is_array($cfg)) throw new RuntimeException('无 config，跳过');
    $driver = strtolower((string)($cfg['driver'] ?? 'mysql'));
    if (!extension_loaded('pdo')) throw new RuntimeException('缺少 pdo 扩展');
    if ($driver === 'sqlite') {
        if (!extension_loaded('pdo_sqlite')) throw new RuntimeException('缺少 pdo_sqlite 扩展');
        $path = (string)($cfg['path'] ?? '');
        $pdo = new PDO('sqlite:'.$path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 5,
        ]);
    } elseif ($driver === 'mysql') {
        if (!extension_loaded('pdo_mysql')) throw new RuntimeException('缺少 pdo_mysql 扩展');
        $dsn = 'mysql:host='.(string)($cfg['host'] ?? '').';port='.(int)($cfg['port'] ?? 3306).';dbname='.(string)($cfg['name'] ?? '').';charset=utf8mb4';
        $pdo = new PDO($dsn, (string)($cfg['user'] ?? ''), (string)($cfg['pass'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 5,
        ]);
    } else {
        throw new RuntimeException('未知 driver: '.$driver);
    }
    $GLOBALS['diag']['pdo'] = $pdo;
    return $pdo;
});
diag_step('读取版本、用户、分类与设置', static function (): void {
    $pdo = $GLOBALS['diag']['pdo'];
    if (!$pdo instanceof PDO) throw new RuntimeException('无可用连接');
    $driver = strtolower((string)($GLOBALS['diag']['cfg']['driver'] ?? 'mysql'));
    $version = (string)$pdo->query($driver === 'sqlite' ? 'SELECT sqlite_version()' : 'SELECT VERSION()')->fetchColumn();
    $users = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $categories = (int)$pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn();
    $settings = (int)$pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn();
    diag_out('       db_version='.diag_preview($version, 80).' users='.$users.' categories='.$categories.' settings='.$settings);
    $stmt = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key=?');
    $stmt->execute(['permalink_structures']);
    $perm = $stmt->fetchColumn();
    diag_out('       permalink_structures='.var_export($perm, true));
    $tables = (int)$pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
    diag_out('       schema_migrations rows='.$tables);
});
diag_step('写锁事务测试', static function (): void {
    $pdo = $GLOBALS['diag']['pdo'];
    if (!$pdo instanceof PDO) throw new RuntimeException('无可用连接');
    $driver = strtolower((string)($GLOBALS['diag']['cfg']['driver'] ?? 'mysql'));
    if ($driver === 'sqlite') {
        $pdo->exec('BEGIN IMMEDIATE');
        $pdo->exec('ROLLBACK');
    } else {
        $pdo->exec('START TRANSACTION');
        $pdo->exec('ROLLBACK');
    }
});

diag_section('7. 服务器上已有的日志文件（末尾片段）');
$existingLogs = array_filter(array_unique([
    $diagOriginalErrorLog,
    $diagRoot.'/phperror.log',
    $diagRoot.'/php_errorlog',
    $diagRoot.'/error_log',
    $diagRoot.'/logs/error.log',
    $diagRoot.'/cache/error.log',
    dirname($diagRoot).'/phperror.log',
    dirname($diagRoot).'/logs/error.log',
    dirname($diagRoot).'/domains/'.preg_replace('/[^A-Za-z0-9._-]/', '', (string)($_SERVER['HTTP_HOST'] ?? '')).'/phperror.log',
]), static fn($v): bool => is_string($v) && $v !== '');
$foundExistingLog = false;
foreach ($existingLogs as $logPath) {
    if (!is_file($logPath) || !is_readable($logPath)) continue;
    $tail = trim(diag_tail($logPath, 4000));
    if ($tail === '') continue;
    $foundExistingLog = true;
    diag_out('---- '.$logPath.' ----');
    diag_out($tail);
}
if (!$foundExistingLog) diag_out('(未发现可读的 PHP 错误日志文件；可查看 serv00 面板 Logs 或 domains/<domain>/logs/)');

diag_section('8. LiteBBS 启动流程模拟（GET /login）');
diag_out('说明：按 index.php 的顺序执行；LITEBBS_FRAMEWORK_DISPATCH 预先定义，避免 db() 失败时直接 exit，便于捕获错误。');

$bootState = ['loaded' => false];
$kernelLoaded = diag_step('require app/kernel.php', static function () use ($diagRoot, &$bootState): bool {
    require_once $diagRoot.'/app/kernel.php';
    $bootState['loaded'] = true;
    return true;
});
if ($bootState['loaded']) {
    $originalServer = $_SERVER;
    $originalGet = $_GET;
    $originalPost = $_POST;
    $originalCookie = $_COOKIE;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/login';
    $_SERVER['QUERY_STRING'] = '';
    $_GET = [];
    $_POST = [];
    $_COOKIE = [];

    $state = [];
    diag_step('define LITEBBS_FRAMEWORK_DISPATCH', static function (): void {
        if (!defined('LITEBBS_FRAMEWORK_DISPATCH')) define('LITEBBS_FRAMEWORK_DISPATCH', true);
    });
    diag_step('reset_request_scoped_cache()', static function (): void {
        reset_request_scoped_cache();
    });
    diag_step('configure_session()', static function (): void {
        configure_session();
    });
    diag_step('Request::fromGlobals()', static function () use (&$state): void {
        $state['request'] = \LiteBBS\Framework\Request::fromGlobals();
    });
    diag_step('UTF-8 请求数据校验', static function () use (&$state): void {
        $request = $state['request'];
        if (!request_values_utf8_valid($request->query) || !request_values_utf8_valid($request->post) || !request_values_utf8_valid($request->cookies)) {
            throw new RuntimeException('请求包含无效的 UTF-8 数据');
        }
    });
    diag_step('is_file(install_lock_file())', static function (): void {
        if (!is_file(install_lock_file())) throw new RuntimeException('install.lock 不存在: '.install_lock_file());
    });
    diag_step('request_internal_path() [含数据库/缓存访问]', static function () use (&$state): void {
        $request = $state['request'];
        $request->path = request_internal_path();
        diag_out('       internal_path='.$request->path);
    });
    diag_step('new Kernel()', static function () use (&$state): void {
        $state['kernel'] = new \LiteBBS\Framework\Kernel();
    });
    diag_step('extension_bind_core_services()', static function () use (&$state): void {
        extension_bind_core_services($state['kernel']->container);
    });
    diag_step('theme_extension_boot()', static function (): void {
        theme_extension_boot();
    });
    diag_step('注册中间件', static function () use (&$state): void {
        $state['kernel']->middleware(new \LiteBBS\Application\RequestObservabilityMiddleware());
        $state['kernel']->middleware(new \LiteBBS\Application\PluginRequestMiddleware());
        $state['kernel']->middleware(new \LiteBBS\Application\AdminAuthorizationMiddleware());
    });
    diag_step('register_application_routes()', static function () use (&$state): void {
        register_application_routes($state['kernel']->router);
    });
    diag_step('extension_public_route_plugin()', static function () use (&$state): void {
        $path = $state['request']->path;
        $owner = extension_public_route_plugin($path);
        diag_out('       plugin_owner='.var_export($owner, true));
        if ($owner !== null) extension_runtime_register_routes($state['kernel']->router, $owner);
    });
    diag_step('theme_extension_register_routes()', static function () use (&$state): void {
        theme_extension_register_routes($state['kernel']->router);
    });
    diag_step('Kernel::handle(GET /login)', static function () use (&$state): void {
        $request = $state['request'];
        $kernel = $state['kernel'];
        $response = $kernel->handle($request, static fn(): \LiteBBS\Framework\Response => litebbs_not_found_response());
        if (!$response instanceof \LiteBBS\Framework\Response) throw new RuntimeException('Kernel::handle() 未返回 Response');
        diag_out('       status='.$response->status.' bytes='.strlen($response->body));
        diag_out('       headers='.json_encode($response->headers(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        diag_out('       body_preview='.diag_preview($response->body, 300));
        if ($response->status >= 500) throw new RuntimeException('应用返回 HTTP '.$response->status);
    });

    $_SERVER = $originalServer;
    $_GET = $originalGet;
    $_POST = $originalPost;
    $_COOKIE = $originalCookie;
} else {
    diag_out('(app/kernel.php 未能加载，跳过启动模拟)');
}

diag_section('9. 本次诊断期间应用 error_log 输出');
$diagLogFile = $GLOBALS['diag']['log'] ?? null;
if (is_string($diagLogFile) && is_file($diagLogFile)) {
    $captured = trim((string)@file_get_contents($diagLogFile));
    diag_out($captured !== '' ? $captured : '(无 error_log 输出)');
    @unlink($diagLogFile);
} else {
    diag_out('(未能创建临时 error_log 文件)');
}

diag_section('10. 汇总');
$failures = (int)$GLOBALS['diag']['failures'];
$errorCount = count($GLOBALS['diag']['errors']);
diag_out('失败步骤数='.$failures.' PHP 警告/提示数='.$errorCount);
if ($failures === 0 && $errorCount === 0) {
    diag_out('所有检查通过：若站点仍 500，请检查 Web 服务器 .htaccess 与访问日志。');
} else {
    diag_out('请把上方 [FAIL] / [PHP ...] / FATAL / error_log 段落发给开发者。');
}

$GLOBALS['diag']['rendered'] = true;
while (ob_get_level() > 0) { @ob_end_clean(); }
if (!headers_sent()) {
    http_response_code(200);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
}
echo implode("\n", $GLOBALS['diag']['lines'])."\n";
