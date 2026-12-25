<?php
declare(strict_types=1);

namespace LiteWaf;

use LiteBBS\Framework\Request;

final class Admin
{
    public static function page(Request $request, \PluginContext $context, string $page): array
    {
        $config = array_replace(Plugin::DEFAULTS, $context->settings()->get());
        foreach (['deny','allow'] as $key) $config[$key] = Networks::toLines($config[$key] ?? []);
        foreach (['paths','agents'] as $key) {
            $config[$key] = array_values(array_filter(is_array($config[$key]) ? $config[$key] : [], 'is_string'));
        }
        $config['disabled'] = array_values(array_unique(array_map('intval', is_array($config['disabled']) ? $config['disabled'] : [])));
        $saved = '';
        $error = '';
        if ($request->method === 'POST') {
            try {
                $action = (string)($request->post['action'] ?? 'save');
                if ($page === 'status') redirect(self::url('status'));
                if ($action === 'delete-event') {
                    h('DELETE FROM plg_firewall_events WHERE slot=?', [(int)($request->post['slot'] ?? -1)]);
                    audit('firewall.event.deleted', 'plugin_event', null);
                    redirect(self::url($page));
                }
                if ($action === 'clear-events') {
                    h('DELETE FROM plg_firewall_events');
                    Events::clearEarly(Plugin::earlyHitsDirectory());
                    audit('firewall.events.cleared', 'plugin_event', null);
                    redirect(self::url($page));
                }
                $next = self::save($request, $config, $page);
                $context->settings()->save($next);
                try {
                    Plugin::syncEarlyFiles($next);
                    Plugin::writeEarlySnapshot($next);
                } catch (\Throwable) {
                    // 独立提前防御文件刷新失败不影响配置保存与内置防火墙。
                }
                $config = $next;
                $saved = '配置已保存。防护名单与计数策略会从下一请求开始生效。';
            } catch (\LiteBBS\Framework\ResponseHalt $halt) {
                throw $halt;
            } catch (\Throwable $exception) {
                $error = $exception instanceof \InvalidArgumentException ? $exception->getMessage() : '保存失败，请检查日志并稍后重试。';
            }
        }
        $dot = $config['mode'] === 'block' ? 'on' : ($config['mode'] === 'monitor' ? '' : 'off');
        $body = '<section class="lw"><header class="lw-hero"><div><p class="lw-kicker">LITEBBS SECURITY</p><h2>'.e(Plugin::PAGES[$page]).'</h2><p>'.($page === 'status'
            ? '查看运行状态；插件自动生成独立提前防御文件，PHP / .htaccess / Nginx 只需选对应环境加载，全部可选。'
            : ($page === 'screen'
                ? '实时汇总内置规则引擎与独立提前防御层的拦截态势、来源分布和 24 小时趋势。'
                : ($page === 'events'
                    ? '查看防御命中的时间、方法、路径、规则组、真实来源 IP、攻击详情与处置结果，支持筛选与分页。'
                    : '全部防御规则内置于插件 PHP 引擎：请求进入业务代码前直接检测 SQL 注入、XSS、命令注入、文件包含、路径穿越、协议攻击和恶意扫描器，不依赖服务器安装任何模块。'))).'</p></div><div class="lw-state"><span class="lw-dot '.$dot.'"></span><strong>'.e(['block'=>'拦截','monitor'=>'仅记录','off'=>'已关闭'][$config['mode']]).'</strong><small>内置规则引擎</small></div></header>';
        if ($saved !== '') $body .= '<p class="lw-notice good" role="status">'.e($saved).'</p>';
        if ($error !== '') $body .= '<p class="lw-notice bad" role="alert">'.e($error).'</p>';
        $body .= self::tabs($page);
        if ($request->method !== 'POST' && in_array($page, ['screen', 'events'], true)) {
            try {
                Events::ingestEarly(Plugin::earlyHitsDirectory());
            } catch (\Throwable) {
                // Early hit files are auxiliary telemetry; display remains available if ingestion fails.
            }
        }
        $body .= match ($page) {
            'screen'=>self::screen($config),
            'defense'=>self::defense($config),
            'rules'=>self::rules($config),
            'ip'=>self::ip($config),
            'cc'=>self::cc($config),
            'status'=>self::status($request, $config),
            'events'=>self::eventsPage($request),
        };
        return ['title'=>'防火墙 · '.Plugin::PAGES[$page], 'body'=>$body.'</section>'];
    }

    private static function url(string $page): string
    {
        return '/admin/plugins?plugin=firewall&page='.rawurlencode($page);
    }

    private static function tabs(string $active): string
    {
        $html = '<nav class="lw-tabs" aria-label="防火墙管理">';
        foreach (Plugin::PAGES as $page=>$label) $html .= '<a href="'.e(self::url($page)).'"'.($active === $page ? ' aria-current="page"' : '').'>'.e($label).'</a>';
        return $html.'</nav>';
    }

    private static function formOpen(string $page): string
    {
        return '<form method="post" action="'.e(self::url($page)).'" class="lw-form"><input type="hidden" name="csrf" value="'.e(csrf()).'"><input type="hidden" name="action" value="save">';
    }

    private static function select(string $name, string $label, array $options, string $value, string $hint = ''): string
    {
        $html = '<label class="lw-field"><span>'.e($label).'</span><select name="'.e($name).'">';
        foreach ($options as $key=>$text) $html .= '<option value="'.e((string)$key).'"'.((string)$key === (string)$value ? ' selected' : '').'>'.e($text).'</option>';
        return $html.'</select>'.($hint !== '' ? '<small>'.e($hint).'</small>' : '').'</label>';
    }

    private static function number(string $name, string $label, int $value, int $min, int $max, string $hint = ''): string
    {
        return '<label class="lw-field"><span>'.e($label).'</span><input type="number" name="'.e($name).'" value="'.$value.'" min="'.$min.'" max="'.$max.'" required>'.($hint !== '' ? '<small>'.e($hint).'</small>' : '').'</label>';
    }

    private static function check(string $name, string $label, bool $checked, string $hint = ''): string
    {
        return '<label class="lw-check"><input type="checkbox" name="'.e($name).'" value="1"'.($checked ? ' checked' : '').'><span><strong>'.e($label).'</strong>'.($hint !== '' ? '<small>'.e($hint).'</small>' : '').'</span></label>';
    }

    private static function textarea(string $name, string $label, string $value, string $hint = ''): string
    {
        return '<label class="lw-field lw-wide"><span>'.e($label).'</span><textarea name="'.e($name).'" rows="5" spellcheck="false">'.e($value).'</textarea>'.($hint !== '' ? '<small>'.e($hint).'</small>' : '').'</label>';
    }

    private static function panel(string $title, string $description, string $body): string
    {
        return '<section class="lw-panel"><header><h3>'.e($title).'</h3><p>'.e($description).'</p></header>'.$body.'</section>';
    }

    private static function defense(array $c): string
    {
        $body = self::formOpen('defense');
        $body .= self::panel('运行模式', '先以仅记录模式校准误报，再切换拦截；关闭后不会执行内置规则、IP 和 CC 检查。',
            '<div class="lw-grid">'.self::select('mode','防火墙运行模式',['off'=>'关闭','monitor'=>'仅记录、不拦截','block'=>'拦截'],''.$c['mode'])
            .self::select('counter','CC 计数后端',['auto'=>'自动（Redis → APCu → 关闭）','off'=>'关闭','redis'=>'Redis（推荐，多节点共享）','apcu'=>'APCu（单节点、本机计数）','database'=>'数据库（跨节点；增加写入）'],(string)$c['counter'],'仅保存选择值；自动模式在请求时按 PHP 扩展与 Redis 环境配置解析。')
            .self::number('maxUri','最大 URI 字节', (int)$c['maxUri'],512,65536)
            .self::number('maxBody','最大请求体 MiB',(int)$c['maxBody'],1,256)
            .'</div>'.self::check('logs','记录防御事件',(bool)$c['logs'],'启用后最多保留 512 个脱敏摘要。'));
        $body .= self::panel('基础防护', '这些硬性边界用固定操作和路径前缀完成检查。',
            self::check('methods','限制请求方法',(bool)$c['methods'],'GET、HEAD、POST、OPTIONS。框架已有 HEAD 回退处理。')
            .self::check('private','屏蔽应用内部目录',(bool)$c['private'],'拦截 app、database、cache、logs、uploads、plugins、scripts、源码仓库等路径。')
            .self::check('controls','拦截路径控制字符',(bool)$c['controls'],'检查已解码路径中的 ASCII 控制字符。'));
        return $body.'<div class="lw-submit"><button class="lw-primary" type="submit">保存防御配置</button></div></form>';
    }

    private static function rules(array $c): string
    {
        $body = self::formOpen('rules');
        $body .= self::panel('内置检测引擎', '全部规则在插件 PHP 内运行，不依赖服务器安装任何模块；请求体仅在文本类型且存在正文时读取前 256 KiB。',
            '<div class="lw-grid">'.self::select('level','检测严格度',['1'=>'1 · 基础（低误报）','2'=>'2 · 增强','3'=>'3 · 严格','4'=>'4 · 最严格'],(string)$c['level'],'级别越高规则越多；建议先用仅记录模式观察误报。').'</div>'
            .self::check('scanBody','扫描请求体',(bool)$c['scanBody'],'扫描表单字段与 JSON/XML/文本请求体。')
            .self::check('scanHeaders','扫描请求头与 User-Agent',(bool)$c['scanHeaders'],'检测 Referer、UA 等头中的攻击载荷与扫描器。')
            .self::check('scanCookies','扫描 Cookie',(bool)$c['scanCookies'],'检测 Cookie 值中的注入载荷。'));
        $body .= self::panel('内置防御规则组', '勾选即启用；每组规则直接编译进 PHP 检测引擎，命中后在“防御事件”记录摘要。',
            '<div class="lw-grid lw-groups">'.self::groupChecks($c['disabled']).'</div>');
        $body .= self::panel('站点自定义规则', '一行一项，使用固定路径前缀和客户端子串。',
            self::textarea('paths','拦截路径前缀',implode("\n",$c['paths']),'例：/xmlrpc.php；不以 / 开头的会自动补全，根路径 / 不允许。')
            .self::textarea('agents','拦截的 User-Agent 子串',implode("\n",$c['agents']),'只阻止确认的恶意工具，不要匹配通用浏览器名称。'));
        return $body.'<div class="lw-submit"><button class="lw-primary" type="submit">保存规则设置</button></div></form>';
    }

    private static function groupChecks(array $disabled): string
    {
        $html = '';
        foreach (Rules::GROUPS as $id=>$meta) {
            $checked = !in_array($id, $disabled, true);
            $html .= '<label class="lw-check"><input type="checkbox" name="enabled[]" value="'.$id.'"'.($checked ? ' checked' : '').'><span><strong>'.e($meta['name']).'</strong><small>'.e($meta['hint']).'</small></span></label>';
        }
        return $html;
    }

    private static function ip(array $c): string
    {
        $body = self::formOpen('ip');
        $body .= self::panel('IP 黑名单', '支持 IPv4、IPv6 和 CIDR 网段。拒绝名单优先于放行名单；每份名单最多 512 行。',
            self::textarea('deny','拒绝 IP / CIDR',implode("\n",$c['deny']),'例如 192.0.2.8 或 2001:db8::/32'));
        $body .= self::panel('IP 白名单', '可信 IP 绕过 PHP CC 计数；不绕过黑名单、方法、URI、正文大小和自定义路径检查。',
            self::textarea('allow','放行 IP / CIDR',implode("\n",$c['allow']),'仅添加您确认的固定来源地址。不要直接信任未经代理层校验的 X-Forwarded-For。'));
        return $body.'<div class="lw-submit"><button class="lw-primary" type="submit">保存 IP 名单</button></div></form>';
    }

    private static function cc(array $c): string
    {
        $body = self::formOpen('cc');
        $body .= self::panel('请求频率', '为避免缓存穿透和请求放大，窗口按 UTC Unix 时间桶计算，不保存逐请求日志。',
            '<div class="lw-grid">'.self::number('window','统计窗口（秒）',(int)$c['window'],10,3600)
            .self::number('limit','每个 IP 每窗口通用请求上限',(int)$c['limit'],1,100000)
            .self::number('sensitive','登录、注册、管理 POST 上限',(int)$c['sensitive'],1,10000).'</div>');
        return $body.'<div class="lw-submit"><button class="lw-primary" type="submit">保存 CC 配置</button></div></form>';
    }

    private static function status(Request $request, array $config): string
    {
        return self::serverConfigReference($request);
    }

    private static function serverConfigReference(Request $request): string
    {
        $early = Plugin::earlyScriptPath();
        $nginxConf = Plugin::nginxConfigPath();
        $userIni = Plugin::userIniPath();
        $htaccess = Plugin::rootPath().'/.htaccess';
        $earlyExists = is_file($early);
        $iniSource = is_file($userIni) ? (string)@file_get_contents($userIni) : '';
        $iniReady = str_contains($iniSource, 'auto_prepend_file') && str_contains($iniSource, 'firewall-early.php');
        $nginxReady = is_file($nginxConf);
        $htaccessReady = is_file($htaccess);
        $loaded = defined('LITEWAF_EARLY_LOADED');
        $earlyPassed = defined('LITEWAF_EARLY_PASSED');
        if ($loaded) {
            $phpState = $earlyPassed ? ['ok', '已最先加载'] : ['unknown', '已加载'];
            $topState = $earlyPassed ? ['ok', '独立提前防御层已生效'] : ['unknown', '独立层已加载'];
        } elseif ($earlyExists && $iniReady) {
            $phpState = ['unknown', '已生成 · 待生效'];
            $topState = ['unknown', '独立层等待生效'];
        } elseif ($earlyExists) {
            $phpState = ['unknown', '已生成 · 未加载'];
            $topState = ['unknown', '独立层未加载'];
        } else {
            $phpState = ['unknown', '未生成'];
            $topState = ['unknown', '独立层尚未生成'];
        }
        $htState = $htaccessReady ? ['ok', '独立文件已存在'] : ['unknown', '按需创建'];
        $ngState = $nginxReady ? ['ok', '独立文件已生成'] : ['unknown', '未生成'];
        $php = implode("\n", [
            '; 独立提前防御文件（插件自动生成，第一时间执行内置规则）',
            'auto_prepend_file = "'.$early.'"',
            '',
            '; 推荐：PHP-FPM / CGI 会自动读取站点根目录的独立配置（插件已自动生成）：',
            '; '.$userIni,
            '; 若改 php.ini，写入上面 auto_prepend_file 一行并重启 PHP 服务即可。',
            '',
            '; 以下为 LiteBBS 运行环境建议',
            'memory_limit = 256M',
            'upload_max_filesize = 20M',
            'post_max_size = 24M',
            'max_execution_time = 60',
            'expose_php = Off',
            'display_errors = Off',
            'log_errors = On',
            'realpath_cache_size = 4096k',
            'realpath_cache_ttl = 600',
            'opcache.enable = 1',
            'opcache.memory_consumption = 128',
            'opcache.interned_strings_buffer = 16',
            'opcache.max_accelerated_files = 20000',
        ]);
        $htaccessCode = implode("\n", [
            '# 仅用于 Apache mod_php 环境加载独立提前防御文件',
            '# 请追加到站点原有 .htaccess（保留原有伪静态/重写规则），不要覆盖整个文件。',
            '# PHP-FPM / CGI 环境由站点根目录 .user.ini 自动加载，无需修改 .htaccess。',
            '# 其余所有防御规则均内置在插件 PHP 防火墙中，不占用 .htaccess / RewriteRule。',
            '<IfModule mod_php.c>',
            '  php_value auto_prepend_file "'.$early.'"',
            '</IfModule>',
            '<IfModule mod_php7.c>',
            '  php_value auto_prepend_file "'.$early.'"',
            '</IfModule>',
        ]);
        $nginx = implode("\n", [
            '# Nginx 独立提前防御文件（插件自动生成）',
            '# 文件位置：'.$nginxConf,
            '# 在现有 LiteBBS 站点的 server { ... } 第一行加入下面一行（放在其他 location 之前）：',
            'include "'.$nginxConf.'";',
            '',
            '# PHP-FPM 会通过站点根目录 .user.ini 自动最先加载独立 PHP 防御文件：',
            '# '.$early,
            '# 如服务器禁用了 .user.ini，请在 php.ini 加入：',
            '# auto_prepend_file = "'.$early.'"',
            '',
            '# 全新站点完整 server 示例见根目录 nginx.conf.example。',
        ]);
        $server = trim((string)($request->server['SERVER_SOFTWARE'] ?? ''));
        $isNginx = stripos($server, 'nginx') !== false;
        $isApache = stripos($server, 'apache') !== false || function_exists('apache_get_modules');
        $envKey = $isNginx ? 'nginx' : ($isApache ? 'apache' : 'php');
        $envLabel = $isNginx ? 'Nginx' : ($isApache ? 'Apache' : ($server !== '' ? $server : 'PHP 通用环境'));
        $htSource = $htaccessReady ? (string)@file_get_contents($htaccess) : '';
        $htMarked = $htaccessReady && str_contains($htSource, 'auto_prepend_file') && str_contains($htSource, 'firewall-early.php');
        $htConfigured = $htMarked || ($isApache && $loaded);
        $htState = $htConfigured ? ['ok', '已配置'] : ['unknown', '按需追加'];
        $ngState = $nginxReady ? ['ok', '独立文件已生成'] : ['unknown', '未生成'];
        $alerts = [];
        if ($isNginx) {
            if (!$earlyExists || !$nginxReady) {
                $alerts[] = ['warn', '检测到 Nginx 环境：独立提前防御文件尚未生成，请保存一次插件设置自动生成。'];
            } elseif (!$loaded) {
                $alerts[] = ['warn', '检测到 Nginx 环境：独立层尚未生效（.user.ini '.($iniReady ? '已写入，等待生效或重启 PHP' : '未配置').'）；请在 server { } 第一行加入 include "'.$nginxConf.'"; 并重载 Nginx。'];
            } else {
                $alerts[] = ['info', 'Nginx 环境：请在现有 server { } 首行加入 include "'.$nginxConf.'"; 并重载 Nginx。'];
            }
        } elseif ($isApache) {
            if (!$earlyExists) {
                $alerts[] = ['warn', '检测到 Apache 环境：独立提前防御文件尚未生成，请保存一次插件设置自动生成。'];
            } elseif (!$loaded && !$htConfigured) {
                $alerts[] = ['warn', '检测到 Apache 环境：尚未配置独立提前防御；如为 mod_php，请把下方加载片段追加到现有 .htaccess（保留原伪静态规则，不要覆盖）或使用 .user.ini。'];
            } elseif (!$loaded) {
                $alerts[] = ['warn', '检测到 Apache 环境：配置已写入，但独立提前文件尚未在本请求加载；请等待 .user.ini 生效或重启服务。'];
            }
        } else {
            if (!$earlyExists) {
                $alerts[] = ['warn', '独立提前防御文件尚未生成，请保存一次插件设置自动生成。'];
            } elseif (!$loaded) {
                $alerts[] = ['warn', '自动检测环境：'.$envLabel.'；独立提前文件尚未最先加载，请确认 .user.ini 可生效或在 php.ini 加入 auto_prepend_file。'];
            }
        }
        $shield = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2.5 4.5 5.7v5.6c0 4.6 3.1 8.8 7.5 10.2 4.4-1.4 7.5-5.6 7.5-10.2V5.7L12 2.5Z" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="m8.6 12.1 2.3 2.3 4.5-4.8" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>';
        $stateClass = $topState[0] === 'ok' ? 'is-on' : 'is-wait';
        $rootDir = rtrim(str_replace('\\', '/', dirname($early)), '/');
        $nginxInclude = 'include "'.$nginxConf.'";';
        $html = '<div class="lw-setup-head"><div class="lw-setup-brand"><span class="lw-setup-shield">'.$shield.'</span>'
            .'<div class="lw-setup-heading"><p class="lw-kicker">EARLY DEFENSE</p><h3>独立提前防御文件</h3>'
            .'<p>自动识别服务器环境并检查接入配置；未启用独立层时，插件内置防火墙仍会在业务请求前执行全部规则。</p></div></div>'
            .'<div class="lw-setup-state '.$stateClass.'"><span class="lw-setup-state-ring"><i></i></span><div class="lw-setup-state-copy"><strong>'.e($topState[1]).'</strong><small>'.e($envLabel).' · PHP '.e(PHP_SAPI).'</small></div></div></div>';
        $html .= '<div class="lw-setup-facts">'
            .'<div class="lw-fact"><span>自动检测环境</span><strong><i class="lw-env-dot '.($loaded ? 'ok' : 'warn').'"></i>'.e($envLabel).'</strong></div>'
            .'<div class="lw-fact"><span>PHP SAPI</span><strong>'.e(PHP_SAPI).'</strong></div>'
            .'<div class="lw-fact lw-fact-path"><span>站点根目录</span><code title="'.e($rootDir).'">'.e($rootDir).'</code></div>'
            .'</div>';
        foreach ($alerts as [$tone, $message]) {
            $html .= '<div class="lw-setup-alert '.e($tone).'"><span class="lw-setup-alert-icon" aria-hidden="true">'.($tone === 'warn' ? '!' : 'i').'</span><span>'.e($message).'</span></div>';
        }
        $iPhp = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m8 8-4 4 4 4m8-8 4 4-4 4M14 6l-4 12" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>';
        $iApache = '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="4" width="16" height="6" rx="1.8" fill="none" stroke="currentColor" stroke-width="1.7"/><rect x="4" y="14" width="16" height="6" rx="1.8" fill="none" stroke="currentColor" stroke-width="1.7"/><path d="M8 7h.01M8 17h.01" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>';
        $iNginx = '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8.2" fill="none" stroke="currentColor" stroke-width="1.7"/><path d="M4 12h16M12 3.8c2.5 2.4 3.7 5.2 3.7 8.2s-1.2 5.8-3.7 8.2c-2.5-2.4-3.7-5.2-3.7-8.2S9.5 6.2 12 3.8Z" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>';
        $copyIcon = '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="9" width="11" height="11" rx="2" fill="none" stroke="currentColor" stroke-width="1.7"/><path d="M5 15V6a2 2 0 0 1 2-2h9" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>';
        $card = static function (string $tone, string $icon, string $title, string $meta, bool $current, string $badgeState, string $badgeLabel, string $desc, array $paths, string $preId, string $config) use ($copyIcon): string {
            $pathsHtml = '';
            foreach ($paths as [$label, $state, $ok, $full, $shown]) {
                $pathsHtml .= '<div class="lw-file-row"><div class="lw-file-info"><span class="lw-file-k">'.e((string)$label).'</span><code title="'.e((string)$full).'">'.e((string)$shown).'</code></div><em class="lw-file-state '.($ok ? 'is-ok' : 'is-miss').'">'.e((string)$state).'</em></div>';
            }
            return '<article class="lw-setup-card tone-'.e($tone).($current ? ' is-current' : '').'">'
                .'<div class="lw-setup-card-head"><span class="lw-setup-icon">'.$icon.'</span><div class="lw-setup-card-title"><div class="lw-setup-card-name"><h4>'.$title.'</h4>'.($current ? '<em class="lw-current">当前环境</em>' : '').'</div><span class="lw-setup-meta">'.$meta.'</span></div><span class="lw-badge '.e($badgeState).'"><i></i>'.e($badgeLabel).'</span></div>'
                .'<p class="lw-setup-desc">'.$desc.'</p>'
                .'<div class="lw-setup-paths">'.$pathsHtml.'</div>'
                .'<div class="lw-setup-actions"><button type="button" class="lw-config-toggle" data-lw-toggle="'.e($preId).'" aria-expanded="false" aria-controls="'.e($preId).'" data-label-open="收起配置">查看配置</button>'
                .'<button type="button" class="lw-setup-copy" data-lw-copy="#'.e($preId).'">'.$copyIcon.'<span>复制配置</span></button></div>'
                .'<pre class="lw-config-code" id="'.e($preId).'" hidden>'.e($config).'</pre>'
                .'</article>';
        };
        $html .= '<div class="lw-setup-grid">';
        $html .= $card('php', $iPhp, 'PHP 独立文件', '通用方式 · .user.ini', $envKey === 'php', $phpState[0], $phpState[1],
            '根目录 <code>.user.ini</code> 自动生成，并由 PHP-FPM / CGI 最先加载。',
            [
                ['独立文件', $earlyExists ? '已生成' : '待生成', $earlyExists, $early, basename($early)],
                ['.user.ini 自动配置', $iniReady ? '已配置' : '未配置', $iniReady, $userIni, basename($userIni)],
            ],
            'lw-cfg-php', $php);
        $html .= $card('apache', $iApache, 'Apache · .htaccess', '仅加载独立文件 · 不改写伪静态', $envKey === 'apache', $htState[0], $htState[1],
            '只追加 <code>auto_prepend_file</code> 片段，不写入任何重写或伪静态规则；FPM / CGI 沿用 <code>.user.ini</code>。',
            [
                ['.htaccess 加载片段', $htConfigured ? '已配置' : ($htaccessReady ? '待追加' : '按需追加'), $htConfigured, $htaccess, basename($htaccess)],
                ['独立文件', $earlyExists ? '已生成' : '待生成', $earlyExists, $early, basename($early)],
            ],
            'lw-cfg-htaccess', $htaccessCode);
        $html .= $card('nginx', $iNginx, 'Nginx 独立文件', 'Web 层 · include 一行', $envKey === 'nginx', $ngState[0], $ngState[1],
            '独立文件位于站点根目录；在现有 <code>server { }</code> 首行引入一行即可。',
            [
                ['独立文件', $nginxReady ? '已生成' : '待生成', $nginxReady, $nginxConf, basename($nginxConf)],
                ['引入指令', '一行', true, $nginxInclude, 'include "…/'.basename($nginxConf).'";'],
            ],
            'lw-cfg-nginx', $nginx);
        $html .= '</div><div class="lw-setup-flow"><span class="lw-setup-flow-label">请求加载顺序</span>'
            .'<ol><li><i>1</i><span><strong>Web 层</strong><small>Nginx / .htaccess 最先拦截</small></span></li>'
            .'<li><i>2</i><span><strong>PHP 独立提前文件</strong><small>.user.ini 自动 prepend</small></span></li>'
            .'<li><i>3</i><span><strong>插件内置防火墙</strong><small>业务请求前执行全部防御规则</small></span></li></ol></div>';
        return '<section class="lw-setup">'.$html.'</section>';

    }

    private static function screen(array $c): string
    {
        $events = Events::all();
        $stats = self::stats($events);
        $mode = (string)$c['mode'];
        $modeText = ['block'=>'拦截模式','monitor'=>'仅记录模式','off'=>'已关闭'][$mode] ?? $mode;
        $disabled = array_map('intval', is_array($c['disabled'] ?? null) ? $c['disabled'] : []);
        $enabledGroups = count(array_diff(array_keys(Rules::GROUPS), $disabled));
        $earlyValue = defined('LITEWAF_EARLY_PASSED') ? '已加载' : (defined('LITEWAF_EARLY_LOADED') ? '待生效' : '未加载');
        $earlySub = defined('LITEWAF_EARLY_PASSED')
            ? '本请求已最先加载并完成规则检测'
            : (defined('LITEWAF_EARLY_LOADED') ? '已加载，当前仅记录或未进入拦截' : '未加载，内置防火墙仍在生效');
        $latest = (int)$stats['latest'];
        $html = '<div class="lw-soc" data-lw-screen data-lw-refresh="20">'
            .'<div class="lw-soc-top"><div><span class="lw-soc-kicker">LITEBBS SECURITY OPERATIONS</span><h2>实时防御态势</h2>'
            .'<p>内置规则引擎与独立提前防御层数据汇总 · <span data-lw-refresh-label>20 秒后自动刷新</span></p></div>'
            .'<div class="lw-soc-pills"><span class="lw-soc-pill '.($mode === 'block' ? 'on' : ($mode === 'monitor' ? 'warn' : 'off')).'">'.e($modeText).'</span>'
            .'<span class="lw-soc-pill">L'.max(1, min(4, (int)$c['level'])).' 检测级别</span>'
            .'<span class="lw-soc-pill">'.$enabledGroups.' / '.count(Rules::GROUPS).' 规则组</span>'
            .'<span class="lw-soc-pill">'.(!empty($c['logs']) ? '事件记录开启' : '事件记录关闭').'</span></div></div>';
        if (empty($c['logs'])) {
            $html .= '<p class="lw-soc-warn">事件记录已关闭：大屏和防御事件页不会新增数据。请前往 <a href="'.e(self::url('defense')).'">防御管理</a> 开启“记录防御事件”。</p>';
        }
        $kpis = [
            ['累计命中', number_format($stats['total']), '拦截 '.number_format($stats['blocked']).' · 仅记录 '.number_format($stats['monitor']), 'teal'],
            ['近 24 小时命中', number_format($stats['hits24']), $stats['events'] > 0 ? '事件摘要 '.number_format($stats['events']).' 条' : '暂无防御事件', 'red'],
            ['来源 IP 数', number_format(count($stats['sources'])), '新事件记录真实来源 IP，旧事件保留摘要', 'amber'],
            ['命中规则种类', number_format(count($stats['rules'])), '内置 '.count(Rules::GROUPS).' 个检测规则组', 'blue'],
            ['最近事件', $latest > 0 ? gmdate('H:i:s', $latest).' UTC' : '—', $latest > 0 ? gmdate('Y-m-d', $latest).' UTC' : '等待首次事件记录', 'slate'],
            ['独立提前防御', $earlyValue, $earlySub, 'violet'],
        ];
        $html .= '<div class="lw-soc-kpis">';
        foreach ($kpis as [$label, $value, $sub, $tone]) {
            $html .= '<div class="lw-soc-kpi tone-'.e($tone).'"><span>'.e($label).'</span><strong>'.e($value).'</strong><small>'.e($sub).'</small></div>';
        }
        $html .= '</div><div class="lw-soc-grid">';
        $html .= '<section class="lw-soc-card lw-span-8"><header><h3>近 24 小时命中趋势</h3><span>按 UTC 小时汇总命中次数</span></header>'
            .self::trendChart($stats['hours'])
            .($stats['hits24'] === 0 ? '<p class="lw-soc-empty">近 24 小时暂无命中记录。</p>' : '')
            .'</section>';
        $maxGroup = $stats['groups'] ? max(array_values($stats['groups'])) : 1;
        $html .= '<section class="lw-soc-card lw-span-4"><header><h3>规则组命中分布</h3><span>按内置规则组统计</span></header><div class="lw-soc-list">';
        if (!$stats['groups']) {
            $html .= '<p class="lw-soc-empty">暂无规则组命中。</p>';
        } else {
            $shown = 0;
            foreach ($stats['groups'] as $gid => $hits) {
                if ($shown++ >= 7) break;
                $html .= '<div class="lw-soc-row"><div class="lw-soc-row-head"><span>'.e(self::groupLabel((int)$gid)).'</span><strong>'.number_format((int)$hits).'</strong></div>'
                    .self::meter((int)$hits, (int)$maxGroup, 'teal').'</div>';
            }
        }
        $html .= '</div></section>';
        $maxRule = $stats['rules'] ? max(array_values($stats['rules'])) : 1;
        $html .= '<section class="lw-soc-card lw-span-6"><header><h3>高频命中规则</h3><span>按规则标识统计</span></header><div class="lw-soc-list">';
        if (!$stats['rules']) {
            $html .= '<p class="lw-soc-empty">暂无规则命中。</p>';
        } else {
            $shown = 0;
            foreach ($stats['rules'] as $rule => $hits) {
                if ($shown++ >= 8) break;
                $ruleName = (string)$rule;
                $html .= '<div class="lw-soc-row"><div class="lw-soc-row-head"><span>'.e(self::ruleLabel($ruleName)).' <code>'.e($ruleName).'</code></span><strong>'.number_format((int)$hits).'</strong></div>'
                    .self::meter((int)$hits, (int)$maxRule, 'red').'</div>';
            }
        }
        $html .= '</div></section>';
        $maxSource = 1;
        foreach ($stats['sources'] as $source) {
            if ((int)$source['hits'] > $maxSource) $maxSource = (int)$source['hits'];
        }
        $html .= '<section class="lw-soc-card lw-span-6"><header><h3>高频来源 IP</h3><span>按客户端地址聚合（旧事件为摘要）</span></header><div class="lw-soc-list">';
        if (!$stats['sources']) {
            $html .= '<p class="lw-soc-empty">暂无来源记录。</p>';
        } else {
            $shown = 0;
            foreach ($stats['sources'] as $sourceKey => $source) {
                if ($shown++ >= 8) break;
                $sourceKey = (string)$sourceKey;
                $url = '/admin/plugins?plugin=firewall&page=events&source='.rawurlencode($sourceKey);
                $html .= '<div class="lw-soc-row"><div class="lw-soc-row-head"><a href="'.e($url).'"><code>'.e($sourceKey).'</code></a><strong>'.number_format((int)$source['hits']).'</strong></div>'
                    .'<div class="lw-soc-row-foot"><span>最近 '.((int)$source['seen'] > 0 ? gmdate('m-d H:i:s', (int)$source['seen']).' UTC' : '—').'</span>'
                    .self::meter((int)$source['hits'], $maxSource, 'amber').'</div></div>';
            }
        }
        $html .= '</div></section></div>';
        $html .= '<section class="lw-soc-card lw-soc-recent"><header><h3>最新防御事件</h3><span><a href="'.e(self::url('events')).'">查看详细事件 →</a></span></header>';
        if (!$events) {
            $html .= '<p class="lw-soc-empty">暂无防御事件。规则命中后会显示在这里，并在“防御事件”页提供来源 IP、请求路径、方法、状态码与攻击详情。</p>';
        } else {
            $html .= '<div class="lw-table-wrap"><table class="lw-table"><thead><tr><th>ID</th><th>UTC 时间</th><th>来源 IP</th><th>方法</th><th>路径</th><th>规则</th><th>攻击详情</th><th>动作</th><th>命中</th></tr></thead><tbody>';
            foreach (array_slice($events, 0, 8) as $event) {
                $detail = (string)($event['detail'] ?? '');
                $ipCell = $event['ip'] !== ''
                    ? '<code>'.e($event['ip']).'</code>'
                    : '<code title="旧事件未记录 IP，来源摘要：'.e($event['source_hash']).'">'.e($event['source_hash']).'</code>';
                $html .= '<tr><td><code>'.$event['slot'].'</code></td><td>'.gmdate('Y-m-d H:i:s', $event['seen']).'</td>'
                    .'<td class="lw-cell-ip">'.$ipCell.'</td>'
                    .'<td>'.($event['method'] !== '' ? e($event['method']) : '—').'</td>'
                    .'<td class="lw-cell-path">'.($event['path'] !== '' ? '<span title="'.e($event['path']).'">'.e($event['path']).'</span>' : '—').'</td>'
                    .'<td><span class="lw-badge">'.e(self::ruleLabel($event['rule_name'])).'</span></td>'
                    .'<td class="lw-cell-detail">'.($detail !== '' ? '<span title="'.e($detail).'">'.e($detail).'</span>' : '—').'</td>'
                    .'<td>'.self::decisionBadge($event['decision']).'</td>'
                    .'<td>'.number_format($event['hits']).'</td></tr>';
            }
            $html .= '</tbody></table></div>';
        }
        return $html.'</section></div>';
    }

    private static function eventsPage(Request $request): string
    {
        $all = Events::all();
        $filters = [
            'rule' => (string)($request->query['rule'] ?? ''),
            'decision' => (string)($request->query['decision'] ?? ''),
            'source' => strtolower((string)($request->query['source'] ?? '')),
            'method' => strtoupper((string)($request->query['method'] ?? '')),
            'q' => trim((string)($request->query['q'] ?? '')),
        ];
        if ($filters['rule'] !== '' && !isset(Firewall::REASONS[$filters['rule']])) $filters['rule'] = '';
        if (!in_array($filters['decision'], ['', 'block', 'monitor', 'fail-open'], true)) $filters['decision'] = '';
        if ($filters['source'] !== '' && !preg_match('/^[0-9a-f:.]{1,45}$/D', $filters['source'])) $filters['source'] = '';
        if ($filters['method'] !== '' && !preg_match('/^[A-Z]{1,8}$/D', $filters['method'])) $filters['method'] = '';
        if (strlen($filters['q']) > 64) $filters['q'] = substr($filters['q'], 0, 64);
        $filtered = array_values(array_filter($all, static function (array $event) use ($filters): bool {
            if ($filters['rule'] !== '' && $event['rule_name'] !== $filters['rule']) return false;
            if ($filters['decision'] !== '' && $event['decision'] !== $filters['decision']) return false;
            if ($filters['source'] !== '' && !str_contains(strtolower($event['source_hash'].' '.$event['ip']), $filters['source'])) return false;
            if ($filters['method'] !== '' && $event['method'] !== $filters['method']) return false;
            if ($filters['q'] !== '' && stripos($event['path'], $filters['q']) === false
                && stripos($event['detail'], $filters['q']) === false && stripos($event['ip'], $filters['q']) === false) return false;
            return true;
        }));
        $perPage = 40;
        $total = count($filtered);
        $pages = max(1, (int)ceil($total / $perPage));
        $page = min($pages, max(1, (int)($request->query['p'] ?? 1)));
        $rows = array_slice($filtered, ($page - 1) * $perPage, $perPage);
        $filteredHits = 0;
        $filteredSources = [];
        $blockedHits = 0;
        foreach ($filtered as $event) {
            $filteredHits += $event['hits'];
            $filteredSources[$event['ip'] !== '' ? $event['ip'] : $event['source_hash']] = true;
            if ($event['decision'] === 'block') $blockedHits += $event['hits'];
        }
        $eventsUrl = static function (array $extra = []) use ($filters): string {
            $query = ['plugin' => 'firewall', 'page' => 'events'];
            foreach ($filters as $key => $value) {
                if ($value !== '') $query[$key] = $value;
            }
            foreach ($extra as $key => $value) {
                if ($value !== '' && $value !== null) $query[$key] = $value;
            }
            return '/admin/plugins?'.http_build_query($query);
        };
        $html = '<div class="lw-event-summary">'
            .'<div><strong>'.number_format($filteredHits).'</strong><span>筛选命中次数</span></div>'
            .'<div><strong>'.number_format($total).'</strong><span>筛选事件摘要</span></div>'
            .'<div><strong>'.number_format($blockedHits).'</strong><span>其中已拦截命中</span></div>'
            .'<div><strong>'.number_format(count($filteredSources)).'</strong><span>筛选来源 IP</span></div>'
            .'</div>';
        $html .= '<form method="get" action="/admin/plugins" class="lw-filters">'
            .'<input type="hidden" name="plugin" value="firewall"><input type="hidden" name="page" value="events">'
            .'<label class="lw-field"><span>规则</span><select name="rule"><option value="">全部规则</option>';
        foreach (Firewall::REASONS as $key => $label) {
            $html .= '<option value="'.e($key).'"'.($filters['rule'] === $key ? ' selected' : '').'>'.e($label).' ('.e($key).')</option>';
        }
        $html .= '</select></label><label class="lw-field"><span>动作</span><select name="decision"><option value="">全部动作</option>';
        foreach (['block'=>'已拦截', 'monitor'=>'仅记录', 'fail-open'=>'计数异常·放行'] as $key => $label) {
            $html .= '<option value="'.e($key).'"'.($filters['decision'] === $key ? ' selected' : '').'>'.e($label).'</option>';
        }
        $html .= '</select></label>'
            .'<label class="lw-field"><span>方法</span><input type="text" name="method" maxlength="8" placeholder="GET / POST" value="'.e($filters['method']).'"></label>'
            .'<label class="lw-field"><span>来源 IP / 摘要</span><input type="text" name="source" maxlength="45" placeholder="IP 或 16 位摘要" value="'.e($filters['source']).'"></label>'
            .'<label class="lw-field lw-wide"><span>路径 / 详情关键词</span><input type="text" name="q" maxlength="64" placeholder="/login、payload 片段等" value="'.e($filters['q']).'"></label>'
            .'<div class="lw-filter-actions"><button type="submit">筛选</button><a class="lw-link lw-clear" href="'.e(self::url('events')).'">重置</a></div></form>';
        $html .= '<div class="lw-event-actions"><span class="lw-event-count">共 '.number_format($total).' 条摘要 · 第 '.$page.' / '.$pages.' 页</span>'
            .'<form method="post" action="'.e(self::url('events')).'"><input type="hidden" name="csrf" value="'.e(csrf()).'"><input type="hidden" name="action" value="clear-events"><button class="lw-secondary" type="submit">清空事件</button></form></div>';
        $footnote = '<p class="lw-status-footnote">事件摘要保存在有限环形槽位中，仅后台可见；新事件记录真实来源 IP、请求方法/路径、状态码与命中攻击详情，密码/令牌/CSRF 等字段自动脱敏。旧版本事件缺少 IP 与详情，执行升级迁移后产生的新事件会完整记录。</p>';
        if (!$rows) {
            return $html.self::panel('防御事件', '记录来源 IP、请求信息、规则命中与攻击详情；旧版本事件仅保留基础摘要。',
                '<p class="lw-empty">'.($all ? '当前筛选条件没有匹配的事件，请调整条件或重置筛选。' : '暂无事件。开启事件记录且规则命中后会在这里显示详细信息。').'</p>').$footnote;
        }
        $html .= '<div class="lw-table-wrap"><table class="lw-table lw-event-table"><thead><tr><th>ID</th><th>UTC 时间</th><th>来源 IP</th><th>方法</th><th>路径</th><th>规则与规则组</th><th>攻击详情</th><th>动作</th><th>状态码</th><th>命中</th><th></th></tr></thead><tbody>';
        foreach ($rows as $event) {
            $groupText = self::groupLabel($event['rule_group']);
            $detail = (string)($event['detail'] ?? '');
            $ipCell = $event['ip'] !== ''
                ? '<code>'.e($event['ip']).'</code><small>摘要 '.e($event['source_hash']).'</small>'
                : '<code>—</code><small>旧事件摘要 '.e($event['source_hash']).'</small>';
            $html .= '<tr><td><code>'.$event['slot'].'</code></td><td>'.gmdate('Y-m-d H:i:s', $event['seen']).'</td>'
                .'<td class="lw-cell-ip">'.$ipCell.'</td>'
                .'<td>'.($event['method'] !== '' ? e($event['method']) : '—').'</td>'
                .'<td class="lw-cell-path">'.($event['path'] !== '' ? '<span title="'.e($event['path']).'">'.e($event['path']).'</span>' : '—').'</td>'
                .'<td><strong>'.e(self::ruleLabel($event['rule_name'])).'</strong><small>'.e($event['rule_name']).' · '.e($groupText).'</small></td>'
                .'<td class="lw-cell-detail">'.($detail !== '' ? '<span title="'.e($detail).'">'.e($detail).'</span>' : '—').'</td>'
                .'<td>'.self::decisionBadge($event['decision']).'</td>'
                .'<td>'.($event['status'] > 0 ? (string)$event['status'] : '—').'</td>'
                .'<td>'.number_format($event['hits']).'</td>'
                .'<td><form method="post" action="'.e(self::url('events')).'"><input type="hidden" name="csrf" value="'.e(csrf()).'"><input type="hidden" name="action" value="delete-event"><input type="hidden" name="slot" value="'.$event['slot'].'"><button class="lw-icon" type="submit" aria-label="删除事件摘要">删除</button></form></td></tr>';
        }
        $html .= '</tbody></table></div>'.$footnote;
        if ($pages > 1) {
            $numbers = [1 => true];
            foreach (range(max(2, $page - 5), min($pages, $page + 5)) as $number) $numbers[$number] = true;
            $html .= '<nav class="dashboard-actions admin-pagination lw-pager" aria-label="事件分页">';
            if ($page > 1) $html .= '<a rel="prev" href="'.e($eventsUrl(['p' => $page - 1])).'">上一页</a> ';
            $previousNumber = 0;
            foreach (array_keys($numbers) as $number) {
                if ($previousNumber > 0 && $number > $previousNumber + 1) $html .= '<span class="admin-pagination-gap" aria-hidden="true">…</span> ';
                $html .= $number === $page
                    ? '<span aria-current="page">'.$number.'</span> '
                    : '<a href="'.e($eventsUrl(['p' => $number])).'">'.$number.'</a> ';
                $previousNumber = $number;
            }
            if ($page < $pages) $html .= '<a rel="next" href="'.e($eventsUrl(['p' => $page + 1])).'">下一页</a>';
            return $html.'</nav>';
        }
        return $html;
    }

    private static function stats(array $events): array
    {
        $now = time();
        $dayAgo = $now - 86400;
        $hourNow = intdiv($now, 3600) * 3600;
        $hours = [];
        for ($i = 23; $i >= 0; $i--) $hours[$hourNow - $i * 3600] = 0;
        $stats = [
            'total' => 0, 'hits24' => 0, 'events' => count($events), 'sources' => [],
            'rules' => [], 'groups' => [], 'hours' => $hours, 'blocked' => 0,
            'monitor' => 0, 'failOpen' => 0, 'latest' => 0,
        ];
        foreach ($events as $event) {
            $hits = (int)$event['hits'];
            $seen = (int)$event['seen'];
            $rule = (string)$event['rule_name'];
            $source = (string)$event['source_hash'];
            $stats['total'] += $hits;
            if ($seen >= $dayAgo) $stats['hits24'] += $hits;
            if ($seen > $stats['latest']) $stats['latest'] = $seen;
            if ($event['decision'] === 'block') $stats['blocked'] += $hits;
            elseif ($event['decision'] === 'monitor') $stats['monitor'] += $hits;
            elseif ($event['decision'] === 'fail-open') $stats['failOpen'] += $hits;
            $sourceKey = (string)($event['ip'] ?? '') !== '' ? (string)$event['ip'] : $source;
            if (!isset($stats['sources'][$sourceKey])) $stats['sources'][$sourceKey] = ['hits' => 0, 'seen' => 0];
            $stats['sources'][$sourceKey]['hits'] += $hits;
            if ($seen > $stats['sources'][$sourceKey]['seen']) $stats['sources'][$sourceKey]['seen'] = $seen;
            $stats['rules'][$rule] = ($stats['rules'][$rule] ?? 0) + $hits;
            $gid = (int)$event['rule_group'];
            $stats['groups'][$gid] = ($stats['groups'][$gid] ?? 0) + $hits;
            $bucket = intdiv($seen, 3600) * 3600;
            if (array_key_exists($bucket, $stats['hours'])) $stats['hours'][$bucket] += $hits;
        }
        uasort($stats['sources'], static fn(array $a, array $b): int => $b['hits'] <=> $a['hits']);
        arsort($stats['rules']);
        arsort($stats['groups']);
        return $stats;
    }

    private static function trendChart(array $hours): string
    {
        $max = max(1, ...array_values($hours));
        $width = 720;
        $height = 196;
        $left = 10;
        $right = 10;
        $top = 14;
        $bottom = 34;
        $plotW = $width - $left - $right;
        $plotH = $height - $top - $bottom;
        $count = max(1, count($hours));
        $gap = 5;
        $barW = max(2, ($plotW - $gap * ($count - 1)) / $count);
        $svg = '<svg class="lw-trend" viewBox="0 0 '.$width.' '.$height.'" role="img" aria-label="近 24 小时命中趋势">';
        for ($g = 0; $g <= 3; $g++) {
            $y = $top + $plotH - $plotH * $g / 3;
            $svg .= '<line x1="'.$left.'" y1="'.round($y, 1).'" x2="'.($width - $right).'" y2="'.round($y, 1).'" class="lw-trend-grid"/>';
        }
        $i = 0;
        $labels = [];
        foreach ($hours as $bucket => $hits) {
            $x = $left + $i * ($barW + $gap);
            $barH = $hits > 0 ? max(3, (int)round($hits / $max * $plotH)) : 2;
            $y = $top + $plotH - $barH;
            $label = gmdate('m-d H:00', (int)$bucket);
            $svg .= '<rect x="'.round($x, 1).'" y="'.$y.'" width="'.round($barW, 1).'" height="'.$barH.'" rx="4" class="lw-trend-bar'.($hits > 0 ? ' has' : '').'"><title>'.e($label.' · '.$hits.' 次命中').'</title></rect>';
            if ($i % 4 === 0 || $i === $count - 1) $labels[] = [$x + $barW / 2, gmdate('H:00', (int)$bucket)];
            $i++;
        }
        foreach ($labels as [$cx, $text]) {
            $svg .= '<text x="'.round($cx, 1).'" y="'.($height - 12).'" text-anchor="middle" class="lw-trend-label">'.e($text).'</text>';
        }
        return $svg.'</svg>';
    }

    private static function meter(int $value, int $max, string $tone): string
    {
        $pct = $max > 0 ? max(0, min(100, (int)round($value / $max * 100))) : 0;
        return '<svg class="lw-meter" viewBox="0 0 120 8" aria-hidden="true"><rect width="120" height="8" rx="4" class="lw-meter-bg"/><rect width="'.round($pct * 1.2, 1).'" height="8" rx="4" class="lw-meter-fill '.e($tone).'"/></svg>';
    }

    private static function ruleLabel(string $rule): string
    {
        return (string)(Firewall::REASONS[$rule] ?? $rule);
    }

    private static function groupLabel(int $group): string
    {
        return $group > 0 && isset(Rules::GROUPS[$group]) ? $group.' · '.Rules::GROUPS[$group]['name'] : '基础访问控制';
    }

    private static function decisionBadge(string $decision): string
    {
        $labels = ['block'=>'已拦截', 'monitor'=>'仅记录', 'fail-open'=>'计数异常·放行'];
        $classes = ['block'=>'dec-block', 'monitor'=>'dec-monitor', 'fail-open'=>'dec-fail-open'];
        return '<span class="lw-badge '.($classes[$decision] ?? 'dec-monitor').'">'.e($labels[$decision] ?? $decision).'</span>';
    }

    private static function save(Request $request, array $old, string $page): array
    {
        $p = $request->post;
        $next = $old;
        $text = static function (string $key, int $max) use ($p): string {
            $value = (string)($p[$key] ?? '');
            if (strlen($value) > $max) throw new \InvalidArgumentException($key.' 字段过长。');
            return $value;
        };
        $number = static function (string $key, int $min, int $max) use ($p): int {
            $value = filter_var($p[$key] ?? null, FILTER_VALIDATE_INT);
            if ($value === false || $value < $min || $value > $max) throw new \InvalidArgumentException($key.' 数值超出范围。');
            return $value;
        };
        switch ($page) {
            case 'defense':
                $mode = (string)($p['mode'] ?? '');
                if (!in_array($mode, ['off','monitor','block'], true)) throw new \InvalidArgumentException('防护模式无效。');
                $counter = (string)($p['counter'] ?? '');
                if (!in_array($counter, ['auto','off','redis','apcu','database'], true)) throw new \InvalidArgumentException('计数后端无效。');
                $next['mode'] = $mode;
                $next['counter'] = $counter;
                $next['maxUri'] = $number('maxUri',512,65536);
                $next['maxBody'] = $number('maxBody',1,256);
                foreach (['methods','private','controls','logs'] as $flag) $next[$flag] = isset($p[$flag]);
                break;
            case 'rules':
                $next['paths'] = self::prefixes($text('paths',16384));
                $next['agents'] = self::lines($text('agents',16384),256,'客户端规则');
                $next['level'] = $number('level',1,4);
                foreach (['scanBody','scanHeaders','scanCookies'] as $flag) $next[$flag] = isset($p[$flag]);
                $groups = array_map('intval', (array)($p['enabled'] ?? []));
                $allowedGroups = array_keys(Rules::GROUPS);
                if (array_diff($groups, $allowedGroups)) throw new \InvalidArgumentException('规则组无效。');
                $next['disabled'] = array_values(array_diff($allowedGroups, array_unique($groups)));
                $next['disabled'] = array_map('intval', $next['disabled']);
                $next['disabled'] = array_values(array_intersect($allowedGroups, $next['disabled']));
                break;
            case 'ip':
                $next['deny'] = Networks::normalize($text('deny',32768));
                $next['allow'] = Networks::normalize($text('allow',32768));
                break;
            case 'cc':
                $next['window'] = $number('window',10,3600);
                $next['limit'] = $number('limit',1,100000);
                $next['sensitive'] = $number('sensitive',1,10000);
                break;
            default:
                throw new \InvalidArgumentException('此页面不接受配置修改。');
        }
        $next['revision'] = (int)$old['revision'] + 1;
        return $next;
    }

    private static function prefixes(string $text): array
    {
        $items = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') continue;
            if ($line[0] !== '/') $line = '/'.$line;
            $line = rtrim($line, '/');
            if ($line === '') throw new \InvalidArgumentException('路径前缀不能是根路径 /。');
            if (strlen($line) > 255 || preg_match('/[\x00-\x20\x7f?#]/', $line)) throw new \InvalidArgumentException('路径前缀含无效字符或超长。');
            $items[$line] = true;
            if (count($items) > 128) throw new \InvalidArgumentException('路径前缀最多 128 项。');
        }
        $result = array_keys($items);
        sort($result, SORT_STRING);
        return $result;
    }

    private static function lines(string $text, int $itemMax, string $label): array
    {
        $items = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') continue;
            if (strlen($line) > $itemMax || preg_match('/[\x00-\x20\x7f]/', $line)) throw new \InvalidArgumentException($label.'含无效字符或超长项目。');
            $items[$line] = true;
            if (count($items) > 512) throw new \InvalidArgumentException($label.'最多 512 项。');
        }
        return array_keys($items);
    }
}
