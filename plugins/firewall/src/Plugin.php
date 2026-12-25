<?php
declare(strict_types=1);

namespace LiteWaf;

use LiteBBS\Framework\Request;
use LiteBBS\Framework\Response;

final class Plugin implements \LiteBBSPlugin
{
    public const PAGES = [
        'screen'=>'防御大屏', 'defense'=>'防御管理', 'rules'=>'规则管理', 'ip'=>'IP 名单',
        'cc'=>'CC 防护', 'events'=>'防御事件', 'status'=>'服务器配置',
    ];

    public const DEFAULTS = [
        'mode'=>'block', 'logs'=>true, 'methods'=>true, 'private'=>true, 'controls'=>true,
        'maxUri'=>8192, 'maxBody'=>32, 'paths'=>[], 'agents'=>[], 'deny'=>[], 'allow'=>[],
        'counter'=>'auto', 'window'=>60, 'limit'=>180, 'sensitive'=>20,
        'level'=>1, 'disabled'=>[], 'scanBody'=>true, 'scanHeaders'=>true, 'scanCookies'=>true,
        'revision'=>0,
    ];

    private static string $probe = '';

    public static function probeToken(): string
    {
        return self::$probe;
    }

    public function boot(\PluginContext $context): void
    {
        $stored = $context->settings()->get();
        $config = array_replace(self::DEFAULTS, $stored);
        foreach (['deny','allow'] as $key) $config[$key] = Networks::compile($config[$key]);
        $config['counter'] = Counter::resolve((string)$config['counter']);
        $probe = is_string($stored['probe'] ?? null) ? $stored['probe'] : '';
        if (!preg_match('/^[a-f0-9]{32}$/D', $probe)) {
            $probe = bin2hex(random_bytes(16));
            try {
                $persisted = $stored;
                $persisted['probe'] = $probe;
                $context->settings()->save($persisted);
            } catch (\Throwable) {
                // The route still works for this request if the one-time write fails.
            }
        }
        self::$probe = $probe;
        try {
            self::syncEarlyFiles($config);
        } catch (\Throwable) {
            // Early files are an optional acceleration layer; the middleware remains authoritative.
        }
        $config['_earlyRulesVerified'] = defined('LITEWAF_EARLY_PASSED');
        $context->routes()->front('GET', '~^/firewall-check/'.$probe.'$~', static function (): Response {
            return (new Response('firewall-probe', 200))
                ->header('Content-Type', 'text/plain; charset=utf-8')
                ->header('Cache-Control', 'private, no-store')
                ->header('X-Firewall-Probe', 'passed');
        });
        $context->requests()->before(static function (Request $request) use ($config): ?Response {
            $response = null;
            if ($config['mode'] !== 'off') {
                try {
                    $response = Firewall::check($request, $config);
                } catch (\Throwable) {
                    $response = null;
                }
            }
            if ($response === null && $request->method === 'POST'
                && rtrim((string)$request->path, '/') === '/admin/plugins'
                && ($request->post['action'] ?? '') === 'disable'
                && ($request->post['name'] ?? '') === 'firewall'
                && function_exists('current_user') && function_exists('verify_csrf_token')) {
                $user = current_user();
                if (is_array($user) && ($user['role'] ?? '') === 'admin'
                    && verify_csrf_token((string)($request->post['csrf'] ?? ''))) {
                    try {
                        (new self())->onDisable();
                    } catch (\Throwable) {
                    }
                }
            }
            return $response;
        }, 900);
        $context->assets()->css('assets/admin.css', ['admin']);
        $context->assets()->js('assets/admin.js', ['admin']);
        foreach (self::PAGES as $page=>$label) {
            $context->admin()->page($page, $label, static fn(Request $request): array =>
                Admin::page($request, $context, $page), ['default'=>$page === 'screen']);
        }
    }

    public function onDisable(): void
    {
        $ini = self::userIniPath();
        if (is_file($ini) || is_link($ini)) {
            $current = @file_get_contents($ini);
            if (is_string($current)) {
                $begin = '; FIREWALL-MANAGED-BEGIN';
                $end = '; FIREWALL-MANAGED-END';
                if (str_contains($current, $begin) && str_contains($current, $end)) {
                    $remaining = (string)preg_replace('~'.preg_quote($begin, '~').'.*?'.preg_quote($end, '~').'~s', '', $current, 1);
                    $remaining = (string)preg_replace('/^; [^\r\n]*PHP 独立配置（自动生成）[ \t]*\R?/m', '', $remaining);
                    $remaining = trim($remaining);
                    if ($remaining === '') {
                        if (!@unlink($ini)) error_log('firewall cleanup failed: '.$ini);
                    } elseif (@file_put_contents($ini, $remaining."\n", LOCK_EX) === false) {
                        error_log('firewall cleanup failed: '.$ini);
                    }
                }
            }
        }
        foreach ([self::earlyScriptPath(), self::nginxConfigPath(), self::earlySnapshotPath(), self::rootPath().'/cache/firewall-early.stamp'] as $file) {
            if (!is_file($file) && !is_link($file)) continue;
            if (!@unlink($file)) error_log('firewall cleanup failed: '.$file);
        }
    }

    public static function rootPath(): string
    {
        $root = defined('LITEBBS_ROOT') ? LITEBBS_ROOT : dirname(__DIR__, 2);
        return rtrim(str_replace('\\', '/', $root), '/');
    }

    public static function earlyScriptPath(): string
    {
        // Kept outside cache so clearing runtime cache cannot break .user.ini auto_prepend_file.
        return self::rootPath().'/firewall-early.php';
    }

    public static function nginxConfigPath(): string
    {
        // Kept outside cache so clearing runtime cache cannot break the Nginx include.
        return self::rootPath().'/firewall-nginx.conf';
    }

    public static function earlySnapshotPath(): string
    {
        return self::rootPath().'/cache/firewall-early.json';
    }

    public static function earlyHitsDirectory(): string
    {
        return self::rootPath().'/cache/firewall-early-hits';
    }

    public static function userIniPath(): string
    {
        return self::rootPath().'/.user.ini';
    }

    public static function syncEarlyFiles(array $config): void
    {
        $cache = self::rootPath().'/cache';
        if (!is_dir($cache)) return;
        $script = self::earlyScriptPath();
        $nginx = self::nginxConfigPath();
        $stamp = $cache.'/firewall-early.stamp';
        $fresh = is_file($script) && is_file($nginx) && is_file($stamp)
            && time() - (int)@filemtime($stamp) < 30;
        if (!$fresh) {
            @file_put_contents($script, self::earlyScriptSource(), LOCK_EX);
            @file_put_contents($nginx, self::nginxConfigSource(), LOCK_EX);
            @touch($stamp);
        }
        self::syncUserIni();
        $snapshot = self::earlySnapshotPath();
        if (!is_file($snapshot) || time() - (int)@filemtime($snapshot) > 30) {
            self::writeEarlySnapshot($config);
        }
    }

    public static function writeEarlySnapshot(array $config): void
    {
        $cache = self::rootPath().'/cache';
        if (!is_dir($cache)) return;
        $paths = [];
        foreach (is_array($config['paths'] ?? null) ? $config['paths'] : [] as $value) {
            if (!is_string($value)) continue;
            $value = trim($value);
            if ($value !== '') $paths[] = $value;
        }
        $agents = [];
        foreach (is_array($config['agents'] ?? null) ? $config['agents'] : [] as $value) {
            if (!is_string($value)) continue;
            $value = trim($value);
            if ($value !== '') $agents[] = $value;
        }
        $snapshot = [
            'version'=>1,
            'updated'=>time(),
            'mode'=>(string)($config['mode'] ?? 'block'),
            'methods'=>(bool)($config['methods'] ?? true),
            'private'=>(bool)($config['private'] ?? true),
            'controls'=>(bool)($config['controls'] ?? true),
            'maxUri'=>(int)($config['maxUri'] ?? 8192),
            'maxBody'=>(int)($config['maxBody'] ?? 32),
            'paths'=>$paths,
            'agents'=>$agents,
            'deny'=>Networks::toLines($config['deny'] ?? []),
            'level'=>max(1, min(4, (int)($config['level'] ?? 1))),
            'disabled'=>array_values(array_map('intval', is_array($config['disabled'] ?? null) ? $config['disabled'] : [])),
            'scanBody'=>(bool)($config['scanBody'] ?? true),
            'scanHeaders'=>(bool)($config['scanHeaders'] ?? true),
            'scanCookies'=>(bool)($config['scanCookies'] ?? true),
            'logs'=>(bool)($config['logs'] ?? true),
            'ruleGroups'=>Events::ruleGroups(),
        ];
        $json = json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (is_string($json)) @file_put_contents(self::earlySnapshotPath(), $json, LOCK_EX);
    }

    private static function syncUserIni(): void
    {
        $path = self::userIniPath();
        $begin = '; FIREWALL-MANAGED-BEGIN';
        $end = '; FIREWALL-MANAGED-END';
        $block = $begin."\nauto_prepend_file = \"".self::earlyScriptPath()."\"\n".$end;
        if (!is_file($path)) {
            @file_put_contents($path, "; 防火墙 PHP 独立配置（自动生成）\n".$block."\n", LOCK_EX);
            return;
        }
        $current = @file_get_contents($path);
        if (!is_string($current)) return;
        if (!str_contains($current, $begin) || !str_contains($current, $end)) {
            if (!preg_match('~;\s*[A-Z0-9_-]+-MANAGED-BEGIN.*?;\s*[A-Z0-9_-]+-MANAGED-END~s', $current, $matched)
                || !str_contains($matched[0], 'auto_prepend_file')) return;
            $current = str_replace($matched[0], $block, $current);
            $current = (string)preg_replace('/^; [^\r\n]*PHP 独立配置（自动生成）\R/', "; 防火墙 PHP 独立配置（自动生成）\n", $current, 1);
            @file_put_contents($path, $current, LOCK_EX);
            return;
        }
        $current = (string)preg_replace('/^; [^\r\n]*PHP 独立配置（自动生成）\R/', "; 防火墙 PHP 独立配置（自动生成）\n", $current, 1);
        $pattern = '~'.preg_quote($begin, '~').'.*?'.preg_quote($end, '~').'~s';
        $updated = preg_replace_callback($pattern, static fn(): string => $block, $current, 1);
        if (is_string($updated) && $updated !== $current) @file_put_contents($path, $updated, LOCK_EX);
    }

    private static function nginxConfigSource(): string
    {
        $nginx = self::nginxConfigPath();
        return implode("\n", [
            '# 防火墙独立 Nginx 配置（插件自动生成，请勿手工修改）',
            '# 用法：在 LiteBBS 站点的 server { ... } 第一行加入：',
            '#   include "'.$nginx.'";',
            '# 本文件在 Nginx 层最先拦截目录探测、敏感文件与明显攻击请求；完整规则仍由插件内置 PHP 防火墙执行。',
            '',
            '# 明显攻击查询串与恶意扫描器（最早一层）',
            'if ($request_uri ~* "(?:\\.\\./|%2e%2e|/\\.(?:env|git|svn)|wp-config\\.php|xmlrpc\\.php|phpinfo\\.php)") { return 403; }',
            'if ($args ~* "(?:union(?:\\s+|%20|\\+)(?:all(?:\\s+|%20|\\+))?select|%3cscript|javascript:|(?:file|page|include|path)=(?:php|file|phar|zip|data|expect):)") { return 403; }',
            'if ($http_user_agent ~* "(?:sqlmap|nikto|nuclei|wpscan|dirbuster|gobuster|wfuzz|ffuf|masscan|zgrab|nmap|acunetix|appscan|netsparker|openvas|nessus|havij)") { return 403; }',
            '',
            '# 模板资源放行，其余模板目录拒绝',
            'location ~ ^/templates/[a-z][a-z0-9_-]{1,31}/assets/[A-Za-z0-9][A-Za-z0-9._-]*\\.(?:png|jpe?g|gif|webp|svg)$ { try_files $uri =404; }',
            'location ~ ^/templates/ { return 404; }',
            '# 内部目录与敏感路径拒绝',
            'location ~ ^/(?:app|languages|database|cache|logs|uploads|plugins|scripts|market-packages|share-packages)(?:/|$) { return 404; }',
            'location ~ ^/(?:\\.git|\\.svn)(?:/|$) { return 404; }',
            'location ~ (?:^|/)\\.(?!well-known/) { return 404; }',
            'location ~* /[^/]+\\.(?:sql|tmp|md|ps1|sh|ini|conf|bak|old|orig|swp|zip|tar|gz|tgz|rar|7z)$ { return 404; }',
            '',
        ]);
    }

    private static function earlyScriptSource(): string
    {
        return <<<'PHP'
<?php
declare(strict_types=1);

(static function (): void {
    if (PHP_SAPI !== 'cli') {
        $script = isset($_SERVER['SCRIPT_FILENAME']) ? realpath((string)$_SERVER['SCRIPT_FILENAME']) : false;
        if (is_string($script) && $script === __FILE__) {
            http_response_code(404);
            exit;
        }
    }
    if (!defined('LITEWAF_EARLY_LOADED')) define('LITEWAF_EARLY_LOADED', true);

    $snapshotPath = __DIR__.'/cache/firewall-early.json';
    if (!is_file($snapshotPath) || time() - (int)@filemtime($snapshotPath) > 120) return;
    $raw = @file_get_contents($snapshotPath);
    if (!is_string($raw)) return;
    $snapshot = json_decode($raw, true);
    if (!is_array($snapshot) || (int)($snapshot['version'] ?? 0) !== 1 || ($snapshot['mode'] ?? 'off') !== 'block') return;

    $root = __DIR__;
    $networksFile = $root.'/plugins/firewall/src/Networks.php';
    $rulesFile = $root.'/plugins/firewall/src/Rules.php';
    if (!is_file($networksFile) || !is_file($rulesFile)) return;
    require_once $networksFile;
    require_once $rulesFile;
    if (!defined('LITEWAF_EARLY_ACTIVE')) define('LITEWAF_EARLY_ACTIVE', true);

    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    $path = parse_url($uri, PHP_URL_PATH);
    if (!is_string($path) || $path === '') $path = '/';
    $path = rtrim($path, '/') ?: '/';
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $redact = static function (string $text): string {
        if ($text === '') return $text;
        foreach ([$_GET, $_POST] as $source) {
            if (!is_array($source)) continue;
            foreach ($source as $key => $value) {
                if (!is_scalar($value)) continue;
                if (!preg_match('/pass(?:word|wd)?|pwd|token|secret|csrf|session/i', (string)$key)) continue;
                $secret = (string)$value;
                if (strlen($secret) < 3) continue;
                $text = str_replace([$secret, rawurlencode($secret)], '***', $text);
            }
        }
        return $text;
    };
    $describe = static function (string $extra = '') use ($uri, $redact): string {
        $parts = [];
        if ($extra !== '') $parts[] = $extra;
        $clip = strlen($uri) > 420 ? substr($uri, 0, 420).'…' : $uri;
        $clip = $redact($clip);
        if ($clip !== '' && $clip !== '/') $parts[] = 'URI：'.$clip;
        if (!empty($_POST)) {
            $bits = [];
            $count = 0;
            foreach ($_POST as $key => $value) {
                if (++$count > 8) {
                    $bits[] = '…';
                    break;
                }
                if (is_array($value)) continue;
                $name = (string)$key;
                $text = (string)$value;
                if (preg_match('/pass(?:word|wd)?|pwd|token|secret|csrf|session/i', $name)) $text = '***';
                if (strlen($text) > 140) $text = function_exists('mb_strcut') ? mb_strcut($text, 0, 140, 'UTF-8') : substr($text, 0, 140);
                $bits[] = $name.'='.$text;
            }
            if ($bits) $parts[] = 'POST：'.implode('; ', $bits);
        }
        return substr(implode(' · ', $parts), 0, 1000);
    };

    $block = static function (string $rule, int $status, string $detail = '') use ($snapshot, $method, $path, $ip): void {
        $safeIp = filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : substr((string)preg_replace('/[^0-9a-fA-F:.%]/', '', $ip), 0, 45);
        $safeDetail = trim((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', $detail));
        if (strlen($safeDetail) > 1000) $safeDetail = function_exists('mb_strcut') ? mb_strcut($safeDetail, 0, 1000, 'UTF-8') : substr($safeDetail, 0, 1000);
        if (!empty($snapshot['logs'])) {
            try {
                $now = time();
                $hash = substr(hash('sha256', $ip), 0, 16);
                $slot = crc32($hash.'|'.$rule.'|'.intdiv($now, 60)) & 511;
                $logDir = __DIR__.'/cache/firewall-early-hits';
                if (!is_dir($logDir)) @mkdir($logDir, 0700, true);
                if (is_dir($logDir)) {
                    $file = $logDir.'/'.$slot.'.json';
                    $hits = 1;
                    if (is_file($file)) {
                        $old = json_decode((string)@file_get_contents($file), true);
                        if (is_array($old) && ($old['rule_name'] ?? '') === $rule && ($old['source_hash'] ?? '') === $hash
                            && intdiv((int)($old['seen'] ?? 0), 60) === intdiv($now, 60)) {
                            $hits = max(1, (int)($old['hits'] ?? 1)) + 1;
                        }
                    }
                    $entry = [
                        'seen'=>$now,
                        'rule_name'=>$rule,
                        'source_hash'=>$hash,
                        'ip'=>$safeIp,
                        'decision'=>'block',
                        'method'=>substr((string)preg_replace('/[^\x21-\x7e]/', '', $method), 0, 8),
                        'path'=>substr((string)preg_replace('/[\x00-\x1f\x7f]/', '', $path), 0, 255),
                        'rule_group'=>(int)($snapshot['ruleGroups'][$rule] ?? 0),
                        'status'=>$status,
                        'detail'=>$safeDetail,
                        'hits'=>$hits,
                    ];
                    @file_put_contents($file, json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
                }
            } catch (\Throwable) {
            }
        }
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: private, no-store');
            header('X-Content-Type-Options: nosniff');
            header('Referrer-Policy: no-referrer');
            header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; img-src data:; base-uri 'none'; form-action 'none'");
            header('X-Firewall-Rule: '.$rule);
            if ($status === 405) header('Allow: GET, HEAD, POST, OPTIONS');
        }
        if ($method !== 'HEAD') {
            $pageFile = __DIR__.'/plugins/firewall/src/BlockPage.php';
            if (!class_exists(\LiteWaf\BlockPage::class, false) && is_file($pageFile)) require_once $pageFile;
            echo class_exists(\LiteWaf\BlockPage::class, false)
                ? \LiteWaf\BlockPage::render($status, 0, (string)($_SERVER['HTTP_HOST'] ?? ''), $rule)
                : '请求未通过站点安全检查。';
        }
        exit;
    };

    try {
        $config = [
            'mode'=>'block',
            'methods'=>(bool)($snapshot['methods'] ?? true),
            'private'=>(bool)($snapshot['private'] ?? true),
            'controls'=>(bool)($snapshot['controls'] ?? true),
            'maxUri'=>(int)($snapshot['maxUri'] ?? 8192),
            'maxBody'=>(int)($snapshot['maxBody'] ?? 32),
            'paths'=>array_values(array_filter(is_array($snapshot['paths'] ?? null) ? $snapshot['paths'] : [], 'is_string')),
            'agents'=>array_values(array_filter(is_array($snapshot['agents'] ?? null) ? $snapshot['agents'] : [], 'is_string')),
            'level'=>max(1, min(4, (int)($snapshot['level'] ?? 1))),
            'disabled'=>array_values(array_map('intval', is_array($snapshot['disabled'] ?? null) ? $snapshot['disabled'] : [])),
            'scanBody'=>(bool)($snapshot['scanBody'] ?? true),
            'scanHeaders'=>(bool)($snapshot['scanHeaders'] ?? true),
            'scanCookies'=>(bool)($snapshot['scanCookies'] ?? true),
            'allow'=>[],
            'deny'=>[],
            'counter'=>'off',
        ];
        $denyLines = [];
        foreach (is_array($snapshot['deny'] ?? null) ? $snapshot['deny'] : [] as $line) {
            if (is_string($line) && trim($line) !== '') $denyLines[] = trim($line);
        }
        if ($denyLines) {
            $deny = \LiteWaf\Networks::parse(implode("\n", $denyLines));
            $address = \LiteWaf\Networks::address((string)($_SERVER['REMOTE_ADDR'] ?? ''));
            if ($address !== '' && \LiteWaf\Networks::matches($deny, $address)) $block('deny', 403, $describe('来源 '.$ip.' 命中 IP 黑名单'));
        }

        if ($config['methods'] && !in_array($method, ['GET', 'HEAD', 'POST', 'OPTIONS'], true)) $block('method', 405, $describe('请求方法 '.$method.' 不被允许'));
        if (strlen($uri) > $config['maxUri']) $block('uri', 414, $describe('请求地址长度 '.strlen($uri).' 超过限制 '.$config['maxUri']));
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $config['maxBody'] * 1048576) $block('body', 413, $describe('请求体大小 '.$_SERVER['CONTENT_LENGTH'].' 超过限制'));

        $decodedPath = rawurldecode($path);
        if ($config['controls'] && preg_match('/[\x00-\x1f\x7f]/', $decodedPath)) $block('control', 403, $describe('路径包含控制字符'));
        if ($config['private'] && preg_match('~^/+(?:app|languages|database|cache|logs|uploads|plugins|scripts|market-packages|share-packages|\.git|\.svn)(?:/|$)~i', $decodedPath)) $block('private', 403, $describe('访问受限内部目录'));
        foreach ($config['paths'] as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix.'/')) $block('path', 403, $describe('命中自定义路径前缀 '.$prefix));
        }
        if ($config['agents']) {
            $agent = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 2048);
            foreach ($config['agents'] as $word) {
                if ($word !== '' && stripos($agent, $word) !== false) $block('agent', 403, $describe('User-Agent：'.$agent.' · 命中关键字 '.$word));
            }
        }

        $headers = function_exists('getallheaders') ? (getallheaders() ?: []) : [];
        $request = new stdClass();
        $request->method = $method;
        $request->path = $path;
        $request->server = $_SERVER;
        $request->headers = is_array($headers) ? $headers : [];
        $request->query = $_GET;
        $request->post = $_POST;
        $request->files = $_FILES;
        $request->cookies = $_COOKIE;
        $rule = \LiteWaf\Rules::detect($request, $config);
        if (is_string($rule) && $rule !== '') {
            $detail = $describe();
            $matched = $redact((string)\LiteWaf\Rules::lastDetail());
            if ($matched !== '') $detail .= ' · 命中：'.$matched;
            $block($rule, 403, substr($detail, 0, 1000));
        }
        if (!defined('LITEWAF_EARLY_PASSED')) define('LITEWAF_EARLY_PASSED', true);
    } catch (\Throwable) {
        return;
    }
})();
PHP;
    }
}
