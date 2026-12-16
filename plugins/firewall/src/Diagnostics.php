<?php
declare(strict_types=1);

namespace LiteWaf;

use LiteBBS\Framework\Request;
use LiteBBS\Framework\Response;

final class Diagnostics
{
    public static function checks(Request $request, array $config): array
    {
        $checks = [];
        $opcache = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
        $opcacheText = is_array($opcache) && !empty($opcache['opcache_enabled']) ? ' · OPcache 已启用' : '';
        $missingExt = [];
        foreach (['mbstring'=>'mbstring', 'pdo'=>'PDO'] as $ext=>$label) {
            if (!extension_loaded($ext)) $missingExt[] = $label;
        }
        if (!extension_loaded('pdo_sqlite') && !extension_loaded('pdo_mysql')) $missingExt[] = 'pdo_sqlite / pdo_mysql';
        $phpOk = PHP_VERSION_ID >= 80100 && function_exists('inet_pton') && function_exists('inet_ntop') && !$missingExt;
        $checks[] = [
            'name'=>'PHP 运行环境',
            'state'=>$phpOk ? 'ok' : 'fail',
            'detail'=>'PHP '.PHP_VERSION.' · '.PHP_SAPI.' · '
                .($missingExt ? '缺少扩展：'.implode('、', $missingExt) : 'mbstring / PDO 可用')
                .' · '.(function_exists('inet_pton') && function_exists('inet_ntop') ? 'IP/CIDR 函数可用' : '缺少 inet_pton/inet_ntop').$opcacheText,
        ];
        $checks[] = [
            'name'=>'PHP 安全选项',
            'state'=>'ok',
            'detail'=>'display_errors='.(ini_get('display_errors') ? (string)ini_get('display_errors') : 'Off')
                .' · expose_php='.((string)ini_get('expose_php') === '' ? 'Off' : (string)ini_get('expose_php'))
                .' · memory_limit='.((string)ini_get('memory_limit') === '' ? '未设置' : (string)ini_get('memory_limit'))
                .' · 推荐值见页面下方 PHP 独立配置。',
        ];

        $disabled = array_map('intval', is_array($config['disabled'] ?? null) ? $config['disabled'] : []);
        $enabled = [];
        foreach (Rules::GROUPS as $id => $meta) {
            if (!in_array($id, $disabled, true)) $enabled[] = $meta['name'];
        }
        $checks[] = [
            'name'=>'内置规则组',
            'state'=>$enabled ? 'ok' : 'fail',
            'detail'=>$enabled
                ? count($enabled).' / '.count(Rules::GROUPS).' 组启用 · 检测级别 L'.max(1, min(4, (int)($config['level'] ?? 1))).' · 请求体'.(!empty($config['scanBody']) ? '扫描' : '不扫描').' · 请求头'.(!empty($config['scanHeaders']) ? '扫描' : '不扫描').' · Cookie'.(!empty($config['scanCookies']) ? '扫描' : '不扫描')
                : '所有内置攻击规则组已停用；仅保留基础访问控制。',
        ];

        $checks[] = self::counterCheck((string)($config['counter'] ?? 'auto'));
        $checks[] = self::earlyFileCheck();
        foreach (self::serverChecks($request) as $check) $checks[] = $check;

        foreach (self::selfTest() as $name=>$ok) {
            $checks[] = [
                'name'=>'内置自检 · '.$name,
                'state'=>$ok ? 'ok' : 'fail',
                'detail'=>$ok ? '拦截结果符合预期' : '未通过，请检查内置规则组、检测级别与防火墙配置。',
            ];
        }
        return $checks;
    }

    private static function counterCheck(string $requested): array
    {
        $resolved = $requested === 'auto' ? Counter::resolve('auto') : $requested;
        $prefix = $requested === 'auto' ? '自动选择结果：'.$resolved.'。' : '';
        if ($resolved === 'off') {
            return [
                'name'=>'CC 计数后端',
                'state'=>'ok',
                'detail'=>$prefix.($requested === 'auto' ? '未发现可用的 Redis/APCu，因此 CC 自动关闭；内置规则与访问控制仍生效。可选 database 或部署 APCu/Redis。' : 'CC 计数已按配置关闭。'),
            ];
        }
        if ($resolved === 'redis') {
            $hasExt = class_exists(\Redis::class);
            $host = (string)getenv('LITEBBS_REDIS_HOST');
            if (!$hasExt) return ['name'=>'CC 计数后端','state'=>'fail','detail'=>$prefix.'未加载 phpredis 扩展，Redis 计数不可用。'];
            if ($host === '') return ['name'=>'CC 计数后端','state'=>'fail','detail'=>$prefix.'未设置 LITEBBS_REDIS_HOST，Redis 计数不可用。'];
            return ['name'=>'CC 计数后端','state'=>'ok','detail'=>$prefix.'Redis 扩展已加载，LITEBBS_REDIS_HOST 已设置；连通性由实际请求验证（故障时 fail-open）。'];
        }
        if ($resolved === 'apcu') {
            $ok = function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_inc');
            return ['name'=>'CC 计数后端','state'=>$ok ? 'ok' : 'fail','detail'=>$prefix.($ok ? 'APCu 计数函数已启用。' : 'APCu 未启用或缺少 apcu_inc；CLI/FPM 需分别确认 APCu 配置。')];
        }
        try {
            h('SELECT 1 FROM rate_limits LIMIT 0');
            return ['name'=>'CC 计数后端','state'=>'ok','detail'=>$prefix.'数据库计数表可读；计数写入会增加数据库写入开销。'];
        } catch (\Throwable) {
            return ['name'=>'CC 计数后端','state'=>'fail','detail'=>$prefix.'无法读取 rate_limits 表，请检查数据库连接与迁移。'];
        }
    }

    private static function earlyFileCheck(): array
    {
        $early = Plugin::earlyScriptPath();
        $nginx = Plugin::nginxConfigPath();
        $userIni = Plugin::userIniPath();
        $exists = is_file($early);
        $loaded = defined('LITEWAF_EARLY_LOADED');
        $active = defined('LITEWAF_EARLY_ACTIVE');
        $iniSource = is_file($userIni) ? @file_get_contents($userIni) : '';
        $userIniReady = is_string($iniSource) && str_contains($iniSource, 'auto_prepend_file')
            && str_contains($iniSource, 'firewall-early.php');
        $nginxReady = is_file($nginx);
        if (!$exists) {
            return [
                'name'=>'独立提前防御文件',
                'state'=>'unknown',
                'detail'=>'尚未生成；插件首次处理请求后会自动生成 '.$early.'、'.$nginx.'，并在站点根目录生成 .user.ini。',
            ];
        }
        if ($loaded) {
            return [
                'name'=>'独立提前防御文件',
                'state'=>'ok',
                'detail'=>'已在本请求最先加载：'.$early
                    .($active ? ' · 内置规则提前拦截已启用' : ' · 当前未启用提前拦截（仅记录/关闭或快照刷新中）')
                    .' · Nginx 独立文件'.($nginxReady ? '已生成' : '未生成')
                    .' · .user.ini '.($userIniReady ? '已配置' : '未配置').'。',
            ];
        }
        return [
            'name'=>'独立提前防御文件',
            'state'=>'unknown',
            'detail'=>'已生成：'.$early.'，但本请求未最先加载。PHP-FPM/CGI 请等待 .user.ini 生效（默认最多 5 分钟）或重启 PHP；也可在 php.ini 加 auto_prepend_file="'.$early.'"。不加载不影响插件内置防火墙。',
        ];
    }

    private static function serverChecks(Request $request): array
    {
        $server = trim((string)($request->server['SERVER_SOFTWARE'] ?? ''));
        $isNginx = stripos($server, 'nginx') !== false;
        $isApache = stripos($server, 'apache') !== false || function_exists('apache_get_modules');
        $checks = [];
        $checks[] = [
            'name'=>'Web 服务器类型',
            'state'=>$server !== '' ? 'ok' : 'unknown',
            'detail'=>$server !== '' ? 'SERVER_SOFTWARE：'.$server : 'PHP 未提供 SERVER_SOFTWARE，无法识别 Web 服务器。',
        ];
        if (function_exists('apache_get_modules')) {
            $modules = array_map('strtolower', @apache_get_modules() ?: []);
            $rewrite = in_array('mod_rewrite', $modules, true) || in_array('rewrite_module', $modules, true);
            $checks[] = [
                'name'=>'Apache mod_rewrite',
                'state'=>$rewrite ? 'ok' : 'fail',
                'detail'=>$rewrite ? 'mod_rewrite 已加载；插件 .htaccess 片段只加载独立提前防御文件，不会改动站点原有伪静态规则。' : '未发现 mod_rewrite，站点原有伪静态规则不会生效；插件内置防火墙本身不依赖 mod_rewrite。',
            ];
        } elseif ($isApache) {
            $checks[] = ['name'=>'Apache mod_rewrite','state'=>'unknown','detail'=>'检测到 Apache，但 PHP 未以 Apache 模块方式运行，无法读取模块列表；请在服务器执行 apachectl -M 检查 rewrite_module。'];
        }
        if ($isNginx) {
            $checks[] = ['name'=>'Nginx 配置与模块','state'=>'unknown','detail'=>'检测到 Nginx；此项为可选部署检查，不影响插件内置防火墙。PHP-FPM 无法读取 Nginx 活动配置，请在服务器执行 nginx -t 校验配置，并用 nginx -T 检查已加载模块。'];
            $checks[] = ['name'=>'.htaccess 生效状态','state'=>'ok','detail'=>'当前为 Nginx，不读取 .htaccess；内置防火墙无需依赖 .htaccess 即可工作。'];
        } else {
            $checks[] = self::htaccessCheck();
        }
        return $checks;
    }

    private static function htaccessCheck(): array
    {
        $path = LITEBBS_ROOT.'/.htaccess';
        if (!is_file($path)) {
            return ['name'=>'.htaccess 独立加载','state'=>'unknown','detail'=>'未配置 .htaccess（可选）；PHP-FPM/CGI 由 .user.ini 加载独立提前文件，插件内置防火墙不依赖该文件。'];
        }
        if (!is_readable($path)) {
            return ['name'=>'.htaccess 独立加载','state'=>'unknown','detail'=>'.htaccess 存在，但 PHP 进程不可读；此项为可选检查，不影响内置防火墙，请从服务器侧检查文件权限与内容。'];
        }
        $source = @file_get_contents($path, false, null, 0, 131072);
        if (!is_string($source)) {
            return ['name'=>'.htaccess 独立加载','state'=>'unknown','detail'=>'.htaccess 存在但读取失败；此项为可选检查，不影响内置防火墙，请从服务器侧检查文件内容。'];
        }
        if (preg_match('/^\s*php_value\s+auto_prepend_file\s+.*firewall-early\.php/mi', $source)) {
            return ['name'=>'.htaccess 独立加载','state'=>'ok','detail'=>'已检测到独立提前防御文件加载配置；其余防御规则全部在内置 PHP 防火墙内执行，不依赖 .htaccess 重写规则。'];
        }
        return ['name'=>'.htaccess 独立加载','state'=>'unknown','detail'=>'文件可读，但未检测到 firewall-early.php 加载片段；若使用 PHP-FPM 的 .user.ini 或 php.ini 加载可忽略；Apache mod_php 请追加 auto_prepend_file 片段（不要覆盖原有伪静态规则）。'];
    }

    private static function selfTest(): array
    {
        $base = array_replace(Plugin::DEFAULTS, [
            'mode'=>'block','counter'=>'off','logs'=>false,'deny'=>[],'allow'=>[],'paths'=>[],'agents'=>[],
            'methods'=>true,'private'=>true,'controls'=>true,'maxUri'=>8192,'maxBody'=>32,
            'level'=>1,'disabled'=>[],'scanBody'=>true,'scanHeaders'=>true,'scanCookies'=>true,
        ]);
        $request = static fn(string $method, string $path, string $ip='198.51.100.7', string $agent='', ?string $uri=null): Request => new Request(
            $method, $path, [], [], [], [],
            ['REMOTE_ADDR'=>$ip,'REQUEST_URI'=>$uri ?? $path,'CONTENT_LENGTH'=>'0','HTTP_USER_AGENT'=>$agent],
            []
        );
        $blocked = static fn(?Response $response, int $status = 403): bool => $response instanceof Response && $response->status === $status;

        $deny = Firewall::check($request('GET', '/', '192.0.2.8'), array_replace($base, [
            'deny'=>Networks::parse('192.0.2.8'), 'allow'=>[],
        ]));
        $private = Firewall::check($request('GET', '/app/config.php'), $base);
        $method = Firewall::check($request('TRACE', '/'), $base);
        $uri = Firewall::check($request('GET', '/'.str_repeat('a', 600)), array_replace($base, ['maxUri'=>512]));
        $prefix = Firewall::check($request('GET', '/blocked/secret'), array_replace($base, ['paths'=>['/blocked']]));
        $agent = Firewall::check($request('GET', '/', '198.51.100.7', 'Example BadAgent/1.0'), array_replace($base, ['agents'=>['BadAgent']]));
        $sqli = Firewall::check($request('GET', '/', '198.51.100.10', '', '/?id='.rawurlencode("1' OR '1'='1")), $base);
        $xss = Firewall::check($request('GET', '/', '198.51.100.11', '', '/?q='.rawurlencode('<script>alert(1)</script>')), $base);
        $rce = Firewall::check($request('GET', '/', '198.51.100.12', '', '/?cmd=1;id'), $base);
        $lfi = Firewall::check($request('GET', '/', '198.51.100.13', '', '/?file='.rawurlencode('php://filter/convert.base64-encode/resource=index.php')), $base);
        $traversal = Firewall::check($request('GET', '/', '198.51.100.14', '', '/?f='.rawurlencode('../../app/config.php')), $base);
        $scanner = Firewall::check($request('GET', '/', '198.51.100.15', 'sqlmap/1.7'), $base);
        $sensitive = Firewall::check($request('GET', '/.env', '198.51.100.16'), $base);
        $bodyRequest = new Request(
            'POST', '/post', [], ['content'=>'<script>alert(1)</script>'], [], [],
            ['REMOTE_ADDR'=>'198.51.100.17','REQUEST_URI'=>'/post','CONTENT_LENGTH'=>'34','CONTENT_TYPE'=>'application/x-www-form-urlencoded','HTTP_USER_AGENT'=>''], []
        );
        $body = Firewall::check($bodyRequest, $base);
        $uploadRequest = new Request(
            'POST', '/upload', [], [], ['file'=>['name'=>'avatar.php','type'=>'application/x-php','tmp_name'=>'/tmp/php123','error'=>0,'size'=>100]], [],
            ['REMOTE_ADDR'=>'198.51.100.18','REQUEST_URI'=>'/upload','CONTENT_LENGTH'=>'0','CONTENT_TYPE'=>'multipart/form-data; boundary=x','HTTP_USER_AGENT'=>''], []
        );
        $upload = Firewall::check($uploadRequest, $base);
        $xxe = Firewall::check($request('GET', '/', '198.51.100.19', '', '/?xml='.rawurlencode('<!DOCTYPE foo [<!ENTITY xxe SYSTEM "x">]>')), $base);
        $ssrf = Firewall::check($request('GET', '/', '198.51.100.20', '', '/?proxy='.rawurlencode('http://127.0.0.1:6379/')), $base);
        $deser = Firewall::check($request('GET', '/', '198.51.100.21', '', '/?data='.rawurlencode('O:8:"stdClass":0:{}')), $base);

        return [
            'IP 黑名单'=>$blocked($deny),
            '内部路径保护'=>$blocked($private),
            '危险请求方法'=>$blocked($method, 405),
            'URI 长度限制'=>$blocked($uri, 414),
            '自定义路径前缀'=>$blocked($prefix),
            'User-Agent 规则'=>$blocked($agent),
            'SQL 注入'=>$blocked($sqli),
            '跨站脚本 XSS'=>$blocked($xss),
            '命令注入 RCE'=>$blocked($rce),
            '本地文件包含 LFI'=>$blocked($lfi),
            '目录穿越'=>$blocked($traversal),
            '恶意扫描器'=>$blocked($scanner),
            '敏感文件探测'=>$blocked($sensitive),
            '请求体 XSS 扫描'=>$blocked($body),
            '危险文件上传'=>$blocked($upload),
            'XXE 实体注入'=>$blocked($xxe),
            'SSRF 服务端请求'=>$blocked($ssrf),
            '反序列化与模板注入'=>$blocked($deser),
            'IPv4 CIDR 解析'=>Networks::matches(Networks::parse('192.0.2.0/24'), Networks::address('192.0.2.8')),
            'IPv6 CIDR 解析'=>Networks::matches(Networks::parse('2001:db8::/32'), Networks::address('2001:db8::1')),
        ];
    }
}
