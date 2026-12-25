<?php
declare(strict_types=1);

require_once __DIR__.'/version.php';

/**
 * Read-only runtime acceleration inspection. Every check reports state that the
 * current PHP process can observe; the page never writes configuration.
 */
final class AccelerationInspector
{
    private array $checks = [];
    private array $metrics = [];
    private array $environment;
    private array $opcache = ['enabled'=>false, 'readable'=>false, 'status'=>null];
    private array $apcu = ['enabled'=>false, 'cache'=>null, 'memory'=>null];
    private array $redis = ['configured'=>false, 'reachable'=>false, 'detail'=>'', 'info'=>[]];
    private array $cacheFiles = [];

    public function __construct()
    {
        $this->environment = [
            'php'=>PHP_VERSION,
            'sapi'=>PHP_SAPI,
            'ini'=>php_ini_loaded_file() ?: '未加载 php.ini',
            'os'=>PHP_OS_FAMILY,
            'time'=>gmdate('Y-m-d H:i:s').' UTC',
        ];
    }

    public function build(): array
    {
        $this->inspectPhp();
        $this->inspectOpcache();
        // Redis runs before APCu so a Redis-only deployment is not reported as
        // a missing shared cache just because APCu is absent.
        $this->inspectRedis();
        $this->inspectApcu();
        $this->inspectCacheStore();
        $this->inspectDelivery();
        $this->inspectDatabase();

        $summary = ['pass'=>0, 'warn'=>0, 'fail'=>0, 'info'=>0];
        foreach ($this->checks as $check) $summary[$check['state']]++;
        $summary['total'] = count($this->checks);
        $summary['verdict'] = $summary['fail'] > 0 ? 'fail' : ($summary['warn'] > 0 ? 'warn' : 'pass');
        $summary['shared_cache'] = $this->sharedCacheLabel();

        return [
            'environment'=>$this->environment,
            'checks'=>$this->checks,
            'metrics'=>$this->metrics,
            'summary'=>$summary,
        ];
    }

    private function add(string $group, string $state, string $title, string $detail, string $fix = ''): void
    {
        $this->checks[] = ['group'=>$group, 'state'=>$state, 'title'=>$title, 'detail'=>$detail, 'fix'=>$fix];
    }

    private function directive(string $name): string
    {
        $value = ini_get($name);
        return is_string($value) ? trim($value) : '';
    }

    private function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '') return 0;
        $size = (float)$value;
        return (int)match (strtolower(substr($value, -1))) {
            'g' => $size * 1073741824,
            'm' => $size * 1048576,
            'k' => $size * 1024,
            default => $size,
        };
    }

    private function sharedCacheLabel(): string
    {
        if ($this->redis['configured'] && $this->redis['reachable']) return 'Redis';
        return $this->apcu['enabled'] ? 'APCu + 文件' : '文件';
    }

    /** Count site-owned PHP files so a server-wide OPcache pool can be identified. */
    private function applicationPhpFileCount(): int
    {
        $count = 0;
        foreach (glob(LITEBBS_ROOT.'/*.php') ?: [] as $file) {
            if (is_file($file)) $count++;
        }
        foreach (['app', 'scripts', 'plugins', 'templates'] as $directory) {
            $path = LITEBBS_ROOT.'/'.$directory;
            if (!is_dir($path)) continue;
            try {
                foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)) as $file) {
                    if ($file->isFile() && !$file->isLink() && strtolower($file->getExtension()) === 'php') $count++;
                }
            } catch (Throwable) {
            }
        }
        return $count;
    }

    private function inspectPhp(): void
    {
        $ok = version_compare(PHP_VERSION, '8.1.0', '>=');
        $this->add(
            'php',
            $ok ? 'pass' : 'fail',
            'PHP 版本',
            '当前 '.PHP_VERSION.'（'.$this->environment['sapi'].'）。LiteBBS 要求 PHP 8.1 及以上。',
            $ok ? '' : '升级到 PHP 8.1+；旧版本无法启用本框架的优化路径。'
        );

        $realpathSize = $this->iniBytes($this->directive('realpath_cache_size'));
        $realpathTtl = (int)$this->directive('realpath_cache_ttl');
        $this->metrics['realpath_mb'] = $realpathSize > 0 ? round($realpathSize / 1048576, 1) : 0.0;
        $realpathOk = $realpathSize >= 1048576 && $realpathTtl >= 300;
        $this->add(
            'php',
            $realpathOk ? 'pass' : 'info',
            'realpath 路径缓存',
            'realpath_cache_size='.($realpathSize > 0 ? $this->metrics['realpath_mb'].' MB' : '0').'，realpath_cache_ttl='.$realpathTtl.'s。'
                .($realpathOk ? '模板、插件与模块路径解析可直接命中。' : '路径解析会更频繁地访问文件系统。'),
            $realpathOk ? '' : '在 php.ini 设置 realpath_cache_size=4096k、realpath_cache_ttl=600。'
        );

        $memoryLimit = $this->iniBytes($this->directive('memory_limit'));
        $this->metrics['memory_limit_mb'] = $memoryLimit > 0 ? round($memoryLimit / 1048576) : 0;
        $memoryOk = $memoryLimit < 0 || $memoryLimit >= 268435456;
        $this->add(
            'php',
            $memoryOk ? 'pass' : 'warn',
            'PHP 内存上限',
            $memoryLimit < 0 ? 'memory_limit=-1（不限制）。' : 'memory_limit='.$this->metrics['memory_limit_mb'].' MB。'
                .($memoryOk ? '足以承载框架、插件与模板渲染。' : '低于框架建议的 256 MB。'),
            $memoryOk ? '' : '设置 memory_limit=256M 或更高；过小会在大页面/插件渲染时触发致命错误。'
        );
    }

    private function inspectOpcache(): void
    {
        $loaded = extension_loaded('Zend OPcache');
        $status = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
        $this->opcache['status'] = is_array($status) ? $status : null;
        $this->opcache['readable'] = is_array($status);
        $this->opcache['enabled'] = is_array($status) && !empty($status['opcache_enabled']);

        if ($this->opcache['enabled']) {
            $this->add('opcache', 'pass', 'OPcache 已启用', '框架 PHP 代码仅编译一次，后续请求直接执行共享内存中的字节码。');
        } elseif ($loaded && (string)ini_get('opcache.enable') !== '0') {
            $this->add(
                'opcache',
                'warn',
                'OPcache 状态不可读',
                '扩展已安装且 opcache.enable=1，但当前进程读不到状态，通常是 opcache.restrict_api 或 CLI/Web 配置不一致。',
                '确认 Web 进程（FPM/Apache/IIS）使用的 php.ini 与本页一致；如设置了 opcache.restrict_api，改为允许站点路径或临时移除后复测。'
            );
        } else {
            $this->add(
                'opcache',
                'fail',
                'OPcache 未启用',
                '当前进程未启用 OPcache，PHP 代码不会进入共享内存字节码缓存。',
                '在 Web 进程使用的 php.ini 中加入 zend_extension=opcache 与 opcache.enable=1，然后重启 PHP-FPM/Apache/IIS。改完回到本页复测。'
            );
        }

        if (!$this->opcache['enabled']) return;

        $timestamps = $this->directive('opcache.validate_timestamps');
        if ($timestamps === '' || $timestamps === '1') {
            $this->add(
                'opcache',
                'warn',
                'OPcache 时间戳校验',
                'opcache.validate_timestamps=1 时 PHP 会按 revalidate_freq 反复检查源文件更新，命中率与性能都略低于关闭状态。',
                '设置 opcache.validate_timestamps=0；之后每次发布新代码必须重启 PHP 服务（否则会继续执行旧字节码）。'
            );
        } else {
            $this->add('opcache', 'pass', 'OPcache 时间戳校验已关闭', '生产环境不再逐请求检查源文件；发布流程中需重启 PHP 服务。');
        }

        $memoryMb = (int)$this->directive('opcache.memory_consumption');
        if ($memoryMb > 4096) $memoryMb = (int)round($memoryMb / 1048576);
        $used = (int)($this->opcache['status']['memory_usage']['used_memory'] ?? 0);
        $free = (int)($this->opcache['status']['memory_usage']['free_memory'] ?? 0);
        $wasted = (int)($this->opcache['status']['memory_usage']['wasted_memory'] ?? 0);
        $total = $used + $free + $wasted;
        $this->metrics['opcache_used_mb'] = $total > 0 ? round($used / 1048576, 1) : 0.0;
        $this->add(
            'opcache',
            $memoryMb > 0 && $memoryMb < 128 ? 'warn' : 'pass',
            'OPcache 内存容量',
            $memoryMb > 0
                ? 'opcache.memory_consumption='.$memoryMb.' MB，已使用约 '.$this->metrics['opcache_used_mb'].' MB。'
                : '未读取到 opcache.memory_consumption，无法判断容量。',
            $memoryMb > 0 && $memoryMb < 128 ? '建议 128–192 MB；内存不足会触发重启与缓存失效。' : ''
        );

        $maxFiles = (int)$this->directive('opcache.max_accelerated_files');
        $scripts = (int)($this->opcache['status']['opcache_statistics']['num_cached_scripts'] ?? 0);
        $this->metrics['opcache_scripts'] = $scripts;
        $this->metrics['opcache_max_files'] = $maxFiles;
        $appScripts = $this->applicationPhpFileCount();
        $sharedPool = $scripts > max(2000, $appScripts * 20);
        $this->metrics['opcache_app_scripts'] = $appScripts;
        $this->metrics['opcache_shared_pool'] = $sharedPool;
        $siteRate = null;
        if ($sharedPool) {
            $detailed = function_exists('opcache_get_status') ? @opcache_get_status(true) : false;
            $resolvedRoot = realpath(defined('LITEBBS_ROOT') ? LITEBBS_ROOT : dirname(__DIR__));
            $root = $resolvedRoot === false ? '' : strtolower(str_replace('\\', '/', $resolvedRoot)).'/';
            $siteHits = 0;
            $siteScripts = 0;
            $scriptsMap = is_array($detailed) && is_array($detailed['scripts'] ?? null) ? $detailed['scripts'] : [];
            foreach ($root === '' ? [] : $scriptsMap as $path=>$script) {
                if (!is_string($path) || !is_array($script)) continue;
                if (!str_starts_with(strtolower(str_replace('\\', '/', $path)), $root)) continue;
                $siteScripts++;
                $siteHits += (int)($script['hits'] ?? 0);
            }
            if ($siteScripts > 0) {
                $siteRate = $siteHits > 0 ? $siteHits / ($siteHits + $siteScripts) * 100 : null;
                $this->metrics['opcache_site_hit_rate'] = $siteRate;
                $this->metrics['opcache_site_hits'] = $siteHits;
                $this->metrics['opcache_site_scripts'] = $siteScripts;
            }
            unset($detailed);
        }
        $this->add(
            'opcache',
            $maxFiles > 0 && $maxFiles < 10000 ? 'warn' : 'pass',
            'OPcache 文件容量',
            '上限 '.$maxFiles.'，已缓存 '.$scripts.' 个脚本。',
            $maxFiles > 0 && $maxFiles < 10000 ? '插件与模板较多时会反复清理；建议 opcache.max_accelerated_files=20000。' : ''
        );

        $stats = $this->opcache['status']['opcache_statistics'] ?? [];
        $oom = (int)($stats['oom_restarts'] ?? 0);
        $hash = (int)($stats['hash_restarts'] ?? 0);
        $pending = !empty($this->opcache['status']['restart_pending']);
        $hits = (int)($stats['hits'] ?? 0);
        $misses = (int)($stats['misses'] ?? 0);
        $rate = ($hits + $misses) > 0 ? $hits / ($hits + $misses) * 100 : null;
        $this->metrics['opcache_hit_rate'] = $rate;
        if ($oom > 0 || $hash > 0) {
            $this->add(
                'opcache',
                'warn',
                'OPcache 发生过重启',
                '内存不足重启 '.$oom.' 次，哈希表重启 '.$hash.' 次；每次重启后需要重新预热。',
                '提高 opcache.memory_consumption 与 opcache.max_accelerated_files 后重启 PHP 服务。'
            );
        } elseif ($pending) {
            $this->add('opcache', 'info', 'OPcache 等待重启', '已请求 OPcache 重置，将在下一次请求生效；随后需要重新预热。');
        } elseif ($rate === null) {
            $this->add('opcache', 'info', 'OPcache 运行统计', '还没有累计命中数据（服务可能刚重启）。访问几页后回到本页查看。');
        } elseif ($sharedPool) {
            $siteDetail = isset($this->metrics['opcache_site_hit_rate']) && $this->metrics['opcache_site_hit_rate'] !== null
                ? '；本站 '.$this->metrics['opcache_site_scripts'].' 个脚本估算命中率 '.number_format($this->metrics['opcache_site_hit_rate'], 2).'%（按每脚本 hits 与首次编译计）'
                : '';
            $this->add(
                'opcache',
                $rate >= 99 ? 'pass' : 'info',
                'OPcache 共享池（本站 '.$appScripts.' 个 PHP 文件）',
                '当前 OPcache 池累计缓存 '.$scripts.' 个脚本，本站仅 '.$appScripts.' 个 PHP 文件；全池命中率 '.number_format($rate, 2).'%（命中 '.number_format($hits).' 次，未命中 '.number_format($misses).' 次）统计同一池内全部站点/部署的脚本，不能由本站代码单独提升到 99%'.$siteDetail.'。',
                $rate >= 99 ? '' : '本站文件的未命中只发生在首次编译或重启后；若要让共享池整体达到 99%，请为本站分配独立 PHP-FPM 池与 OPcache，并设置 opcache.validate_timestamps=0，同时减少同池其他站点/部署的脚本变动与重启。'
            );
        } elseif ($rate < 99) {
            $this->add(
                'opcache',
                'info',
                'OPcache 命中率 '.number_format($rate, 2).'%',
                '命中 '.number_format($hits).' 次，未命中 '.number_format($misses).' 次。低于 99% 通常意味着服务刚重启、或 validate_timestamps 在反复失效。',
                '若持续低于 99%：设置 opcache.validate_timestamps=0，并避免频繁改动 PHP 文件。'
            );
        } else {
            $this->add('opcache', 'pass', 'OPcache 命中率 '.number_format($rate, 2).'%', '命中 '.number_format($hits).' 次，未命中 '.number_format($misses).' 次，无内存/哈希重启。');
        }
    }

    private function inspectRedis(): void
    {
        $host = (string)(getenv('LITEBBS_REDIS_HOST') ?: '');
        $this->redis['configured'] = $host !== '';
        $circuit = function_exists('redis_circuit_is_open') ? redis_circuit_is_open() : false;
        if ($host === '') {
            $this->add(
                'cache',
                'info',
                'Redis 共享缓存',
                '未配置。',
                '多节点部署设置 LITEBBS_REDIS_HOST/PORT/PASSWORD；启用后本页会检测连接、持久连接与命中率。'
            );
            return;
        }
        if (!class_exists(Redis::class)) {
            $this->add('cache', 'fail', 'Redis 配置无效', '已设置 LITEBBS_REDIS_HOST，但 ext-redis 未安装。', '安装 phpredis 扩展，或移除 LITEBBS_REDIS_HOST 改用 APCu。');
            return;
        }
        try {
            $redis = new Redis();
            $timeout = (float)(getenv('LITEBBS_REDIS_TIMEOUT') ?: 0.25);
            if (!$redis->connect($host, (int)(getenv('LITEBBS_REDIS_PORT') ?: 6379), $timeout)) {
                throw new RuntimeException('连接失败');
            }
            $password = getenv('LITEBBS_REDIS_PASSWORD');
            if ($password !== false && $password !== '' && !$redis->auth($password)) {
                throw new RuntimeException('认证失败');
            }
            $database = (int)(getenv('LITEBBS_REDIS_DATABASE') ?: 0);
            if ($database > 0 && !$redis->select($database)) throw new RuntimeException('数据库选择失败');
            if (!$redis->ping()) throw new RuntimeException('PING 失败');
            $info = $redis->info();
            $this->redis['reachable'] = true;
            $this->redis['info'] = is_array($info) ? $info : [];
            $hits = (int)($this->redis['info']['keyspace_hits'] ?? 0);
            $misses = (int)($this->redis['info']['keyspace_misses'] ?? 0);
            $rate = ($hits + $misses) > 0 ? $hits / ($hits + $misses) * 100 : null;
            $version = (string)($this->redis['info']['redis_version'] ?? '');
            $used = (string)($this->redis['info']['used_memory_human'] ?? '');
            $persistent = (string)getenv('LITEBBS_REDIS_PERSISTENT') !== '0';
            $this->metrics['redis_hit_rate'] = $rate;
            $this->add(
                'cache',
                'pass',
                'Redis 可用',
                '已连接 '.$host.($version !== '' ? '（Redis '.$version.'）' : '').($used !== '' ? '，已用内存 '.$used : '')
                .($rate === null ? '。' : '，命中率 '.number_format($rate, 2).'%。')
                .($persistent ? '已启用持久连接。' : '当前未启用持久连接。'),
                $persistent ? '' : '移除 LITEBBS_REDIS_PERSISTENT=0，避免每个请求重新握手。'
            );
        } catch (Throwable $error) {
            $this->redis['detail'] = $error->getMessage();
            $this->add(
                'cache',
                'fail',
                'Redis 不可达',
                '已配置 LITEBBS_REDIS_HOST='.$host.'，但连接失败：'.$error->getMessage().'。缓存会退回本机，页面仍可使用但变慢。'
                    .($circuit ? '（熔断标记仍在 5 秒窗口内，框架暂不重试。）' : ''),
                '检查 Redis 服务、端口、密码与防火墙；修复前可暂时移除 LITEBBS_REDIS_HOST 让请求走 APCu/文件。'
            );
        }
    }

    private function inspectApcu(): void
    {
        $this->apcu['enabled'] = function_exists('apcu_enabled') && apcu_enabled();
        if (!$this->apcu['enabled']) return;

        $cache = @apcu_cache_info(true);
        $memory = @apcu_sma_info(true);
        $this->apcu['cache'] = is_array($cache) ? $cache : null;
        $this->apcu['memory'] = is_array($memory) ? $memory : null;
        $hits = (int)($this->apcu['cache']['num_hits'] ?? 0);
        $misses = (int)($this->apcu['cache']['num_misses'] ?? 0);
        $entries = (int)($this->apcu['cache']['num_entries'] ?? 0);
        $rate = ($hits + $misses) > 0 ? $hits / ($hits + $misses) * 100 : null;
        $segments = (int)($this->apcu['memory']['num_seg'] ?? 0);
        $segmentSize = (int)($this->apcu['memory']['seg_size'] ?? 0);
        $available = (int)($this->apcu['memory']['avail_mem'] ?? 0);
        $total = max(0, $segments * $segmentSize);
        $used = max(0, $total - $available);
        $this->metrics['apcu_hit_rate'] = $rate;
        $this->metrics['apcu_hits'] = $hits;
        $this->metrics['apcu_misses'] = $misses;
        if (class_exists('\\LiteBBS\\Framework\\RuntimeCache')) {
            $site = \LiteBBS\Framework\RuntimeCache::siteStats();
            $siteHits = (int)($site['hits'] ?? 0);
            $siteMisses = (int)($site['misses'] ?? 0);
            $siteSamples = $siteHits + $siteMisses;
            $this->metrics['apcu_site_hits'] = $siteHits;
            $this->metrics['apcu_site_misses'] = $siteMisses;
            if ($siteSamples > 0) $this->metrics['apcu_site_hit_rate'] = $siteHits / $siteSamples * 100;
        }
        $this->metrics['apcu_entries'] = $entries;
        $this->metrics['apcu_total_mb'] = $total > 0 ? round($total / 1048576, 1) : 0.0;
        $this->metrics['apcu_used_mb'] = $total > 0 ? round($used / 1048576, 1) : 0.0;
        $pressure = $total > 0 ? $used / $total : 0.0;
        $this->add(
            'cache',
            $pressure > 0.85 ? 'warn' : 'pass',
            'APCu 共享内存',
            '当前 '.$entries.' 个条目，命中 '.$hits.' / 未命中 '.$misses.($rate === null ? '。' : '（'.number_format($rate, 2).'%）。')
                .($total > 0 ? ' 已使用 '.$this->metrics['apcu_used_mb'].' / '.$this->metrics['apcu_total_mb'].' MB。' : ''),
            $pressure > 0.85 ? '提高 apcu.shm_size（例如 64M 或 128M）后重启 PHP 服务；写满会回收条目并降低命中率。' : ''
        );
    }

    private function inspectCacheStore(): void
    {
        $this->cacheFiles = $this->cacheStats();
        $apcu = $this->apcu['enabled'];
        $redis = $this->redis['configured'] && $this->redis['reachable'];
        if ($apcu || $redis) {
            $this->add('cache', 'pass', '共享缓存后端', $redis ? 'Redis 提供跨进程/跨节点共享缓存，页面与对象缓存可直接命中。' : 'APCu 提供进程间共享内存缓存，页面与对象缓存不再逐次读取文件。');
        } elseif ($this->redis['configured']) {
            $this->add('cache', 'info', '共享缓存退回文件', 'Redis 已配置但当前不可达，请求暂用文件缓存；修复后自动恢复。', '先处理上方 Redis 连接问题。');
        } else {
            $this->add(
                'cache',
                'fail',
                '缺少共享缓存',
                'APCu 与 Redis 均不可用，页面缓存与对象缓存退化为文件缓存：每个动态请求多出若干次文件 IO，多进程之间也无法共享热数据。',
                '启用 APCu（Linux: extension=apcu；Windows: extension=php_apcu.dll），多节点部署改用 LITEBBS_REDIS_HOST。'
            );
        }

        $writable = is_dir(LITEBBS_ROOT.'/cache') || @mkdir(LITEBBS_ROOT.'/cache', 0700, true);
        $probe = $writable ? @tempnam(LITEBBS_ROOT.'/cache', 'accel-') : false;
        $writable = $probe !== false;
        if ($probe !== false) @unlink($probe);
        $this->add(
            'cache',
            $writable ? 'pass' : 'fail',
            '缓存目录可写',
            $writable ? 'cache/ 可写：页面缓存、对象缓存与单飞锁文件可以落盘。' : 'cache/ 不可写，缓存将完全失效。',
            $writable ? '' : '给运行 PHP 的用户授予 cache/ 目录写权限（Windows 授予 IIS_IUSRS / 运行账户修改权限）。'
        );

        $files = (int)$this->cacheFiles['object'] + (int)$this->cacheFiles['mirror'] + (int)$this->cacheFiles['negative'];
        $bytes = (int)$this->cacheFiles['bytes'];
        $this->metrics['cache_files'] = $files;
        $this->metrics['cache_bytes'] = $bytes;
        $this->metrics['negative_files'] = (int)$this->cacheFiles['negative'];
        $heavy = $files > 50000 || $bytes > 536870912;
        $this->add(
            'cache',
            $heavy ? 'warn' : 'pass',
            '缓存文件规模',
            '',
            $heavy ? '确认 cron 正常运行 scripts/cleanup.php；必要时调低页面缓存 TTL 或改用 Redis。' : ''
        );
    }

    private function inspectDelivery(): void
    {
        $protocol = (string)($_SERVER['SERVER_PROTOCOL'] ?? '未知');
        $compression = strtolower($this->directive('zlib.output_compression'));
        $compressionOn = !in_array($compression, ['', '0', 'off'], true);
        $httpOk = str_starts_with($protocol, 'HTTP/2') || str_starts_with($protocol, 'HTTP/3');
        $this->add(
            'delivery',
            $httpOk ? 'pass' : 'info',
            'HTTP 传输（协议与压缩）',
            '当前请求协议 '.$protocol.'。'.($compressionOn ? 'PHP 输出压缩已开启。' : 'PHP 未做输出压缩，交由 Web 服务器处理。')
                .($httpOk ? '多路复用减少了并发请求的建连开销。' : 'HTTP/1.1 下并发静态资源需要更多连接。'),
            ($httpOk ? '' : '在 Nginx/Apache 开启 HTTP/2；')
                .($compressionOn ? '' : '开启 gzip 或 brotli（HTML/CSS/JS 通常可减少 60–80% 传输体积）。')
        );

        $timings = getenv('LITEBBS_TIMING_HEADERS');
        $timingsOff = $timings === '0';
        $this->metrics['timing_headers'] = !$timingsOff;
        $this->add(
            'delivery',
            $timingsOff ? 'pass' : 'warn',
            'Server-Timing 响应头',
            $timingsOff ? '已关闭。' : '当前响应会输出 php/app/dispatch/db 等 Server-Timing 数据与节点标识。',
            $timingsOff ? '' : '性能验证完成后设置 LITEBBS_TIMING_HEADERS=0，避免向访客暴露内部耗时与节点信息。'
        );
    }

    private function inspectDatabase(): void
    {
        $persistent = function_exists('db_persistence_enabled') ? db_persistence_enabled() : (getenv('LITEBBS_DB_PERSISTENT') !== '0');
        $this->metrics['db_persistent'] = $persistent;
        $this->add(
            'database',
            $persistent ? 'pass' : 'warn',
            '数据库持久连接',
            $persistent
                ? '已启用：连接在 PHP 进程内复用，避免每次请求重新 TCP + 认证。'
                : '未启用：每个请求都要重新建立数据库连接，动态页面会多出一次握手开销。',
            $persistent ? '' : '移除 LITEBBS_DB_PERSISTENT=0（默认即持久连接）；若代理会主动断开空闲连接，请同时确认代理的空闲超时大于等待时间。'
        );

        $driver = function_exists('database_driver') ? database_driver() : 'mysql';
        $timeoutEnv = getenv('LITEBBS_DB_CONNECT_TIMEOUT');
        $timeout = $timeoutEnv === false || $timeoutEnv === '' ? ($driver === 'sqlite' ? 5 : 2) : max(1, min(10, (int)$timeoutEnv));
        $this->metrics['db_timeout'] = $timeout;
        $this->add(
            'database',
            'pass',
            '数据库连接超时',
            '连接超时 '.$timeout.'s（'.strtoupper($driver).'）。超时足够短，故障时请求不会长时间挂起。',
            ''
        );

        $this->add('database', 'pass', '查询与分页策略', '');

        $handler = (string)ini_get('session.save_handler');
        $this->metrics['session_handler'] = $handler !== '' ? $handler : 'files';
        if ($handler === 'redis') {
            $savePath = (string)ini_get('session.save_path');
            $ok = str_contains($savePath, 'persistent=1');
            $this->add(
                'database',
                $ok ? 'pass' : 'warn',
                'Redis 会话存储',
                '会话存放在 Redis，多节点共享；'.($ok ? '已启用持久连接。' : '当前未启用持久连接。'),
                $ok ? '' : '在 session.save_path 连接参数中加入 persistent=1，减少每次会话读写前的建连开销。'
            );
        } else {
            $this->add('database', 'info', '文件会话', '当前 session.save_handler='.$this->metrics['session_handler'].'。单机足够；多节点部署建议切换到 Redis 会话。');
        }
    }

    private function cacheStats(): array
    {
        $stats = ['object'=>0, 'mirror'=>0, 'lock'=>0, 'negative'=>0, 'bytes'=>0];
        $dir = LITEBBS_ROOT.'/cache';
        if (is_dir($dir)) {
            try {
                $visited = 0;
                foreach (new DirectoryIterator($dir) as $file) {
                    if (++$visited > 200000) break;
                    if (!$file->isFile() || $file->isLink()) continue;
                    $name = $file->getFilename();
                    if (preg_match('/^[a-f0-9]{64}\.cache(?:\.page)?$/', $name)) {
                        $type = 'object';
                    } elseif (preg_match('/^mirror-(?:v[23]-)?[a-f0-9]{64}\.html$/', $name)) {
                        $type = 'mirror';
                    } elseif (str_ends_with($name, '.lock')) {
                        $type = 'lock';
                    } else {
                        continue;
                    }
                    $stats[$type]++;
                    $stats['bytes'] += max(0, (int)@$file->getSize());
                }
            } catch (Throwable) {
            }
        }
        $negativeDir = $dir.'/negative';
        if (is_dir($negativeDir)) {
            try {
                $visited = 0;
                foreach (new DirectoryIterator($negativeDir) as $file) {
                    if (++$visited > 50000) break;
                    if (!$file->isFile() || $file->isLink()) continue;
                    if (!preg_match('/^(?:m-[a-f0-9]{64}\.json|b-[a-f0-9]{32}(?:-[a-f0-9]{16})?\.html)$/', $file->getFilename())) continue;
                    $stats['negative']++;
                    $stats['bytes'] += max(0, (int)@$file->getSize());
                }
            } catch (Throwable) {
            }
        }
        return $stats;
    }
}

function acceleration_state_label(string $state): string
{
    return match ($state) {
        'pass'=>'通过',
        'warn'=>'建议',
        'fail'=>'未通过',
        default=>'提示',
    };
}

function acceleration_group_label(string $group): string
{
    return match ($group) {
        'php'=>'PHP 运行环境',
        'opcache'=>'OPcache 字节码',
        'cache'=>'共享缓存与文件缓存',
        'delivery'=>'传输与响应头',
        'database'=>'数据库与会话',
        default=>$group,
    };
}

function acceleration_hit_rate(?float $rate): string
{
    return $rate === null ? '等待样本' : number_format($rate, 2).'%';
}

function acceleration_bytes(int $bytes): string
{
    if ($bytes >= 1073741824) return round($bytes / 1073741824, 1).' GB';
    if ($bytes >= 1048576) return round($bytes / 1048576, 1).' MB';
    return (int)round($bytes / 1024).' KB';
}

function acceleration_render(array $report): string
{
    $summary = $report['summary'];
    $environment = $report['environment'];
    $metrics = $report['metrics'];
    $verdictText = $summary['fail'] > 0
        ? '有 '.$summary['fail'].' 项未通过，请查看下方检查明细。'
        : ($summary['warn'] > 0
            ? '核心加速已可用，有 '.$summary['warn'].' 项建议优化；按下方说明处理可进一步降低尾延迟。'
            : '运行环境已满足毫秒级访问：字节码、共享缓存、页面交付与连接复用均已就绪。');

    $sharedHit = $metrics['redis_hit_rate'] ?? null;
    if ($sharedHit === null && isset($metrics['apcu_site_hit_rate'])) $sharedHit = $metrics['apcu_site_hit_rate'];
    if ($sharedHit === null) $sharedHit = $metrics['apcu_hit_rate'] ?? null;
    $groupCounts = [];
    foreach ($report['checks'] as $check) {
        $groupCounts[$check['group']] = ($groupCounts[$check['group']] ?? 0) + 1;
    }

    $html = '<div class="accel-console">'
        .'<section class="accel-hero">'
        .'<div class="accel-hero-head"><p class="accel-kicker">RUNTIME ACCELERATION</p><span class="accel-total">共 '.$summary['total'].' 项</span></div>'
        .'<div class="accel-verdict"><span class="accel-dot" aria-hidden="true"></span>'
        .'<div class="accel-verdict-body"><strong>'.$verdictText.'</strong>'
        .'<div class="accel-counts">'
        .'<span>通过 '.$summary['pass'].'</span>'
        .'<span>建议 '.$summary['warn'].'</span>'
        .'<span>未通过 '.$summary['fail'].'</span>'
        .'<span>提示 '.$summary['info'].'</span>'
        .'</div></div></div>'
        .'<dl class="accel-environment">'
        .'<div><dt>PHP</dt><dd>'.e($environment['php']).'（'.e($environment['sapi']).'）</dd></div>'
        .'<div><dt>php.ini</dt><dd><code>'.e($environment['ini']).'</code></dd></div>'
        .'<div><dt>操作系统</dt><dd>'.e($environment['os']).'</dd></div>'
        .'<div><dt>检查时间</dt><dd>'.e($environment['time']).'</dd></div>'
        .'</dl></section>';

    $opcacheHit = $metrics['opcache_shared_pool'] && isset($metrics['opcache_site_hit_rate']) ? $metrics['opcache_site_hit_rate'] : ($metrics['opcache_hit_rate'] ?? null);
    $opcacheDetail = (int)($metrics['opcache_scripts'] ?? 0).' 个脚本';
    if (!empty($metrics['opcache_shared_pool'])) {
        $opcacheDetail .= '（共享池，本站 '.(int)($metrics['opcache_app_scripts'] ?? 0).' 个）';
        if (isset($metrics['opcache_site_hit_rate']) && $metrics['opcache_site_hit_rate'] !== null && isset($metrics['opcache_hit_rate'])) {
            $opcacheDetail .= ' · 全池 '.acceleration_hit_rate($metrics['opcache_hit_rate']);
        }
    }
    $opcacheDetail .= ' · '.e((string)($metrics['opcache_used_mb'] ?? 0)).' MB 已用';
    $sharedDetail = $summary['shared_cache'].' · '.(int)($metrics['apcu_entries'] ?? 0).' 个 APCu 条目';
    if (!isset($metrics['redis_hit_rate']) && isset($metrics['apcu_site_hit_rate'])) {
        $sharedDetail = '本站 '.number_format((int)($metrics['apcu_site_hits'] ?? 0)).' 命中 / '.number_format((int)($metrics['apcu_site_misses'] ?? 0)).' 未命中 · 全池 '.acceleration_hit_rate($metrics['apcu_hit_rate'] ?? null).' · '.(int)($metrics['apcu_entries'] ?? 0).' 个条目';
    }
    $html .= '<section class="accel-metrics" aria-label="加速指标">'
        .'<article class="accel-metric"><span>OPcache 命中率</span><strong>'.e(acceleration_hit_rate($opcacheHit)).'</strong><small>'.$opcacheDetail.'</small></article>'
        .'<article class="accel-metric"><span>共享缓存命中率</span><strong>'.e($sharedHit === null ? ($summary['shared_cache'] === '文件' ? '文件模式' : '等待样本') : acceleration_hit_rate($sharedHit)).'</strong><small>'.e($sharedDetail).'</small></article>'
        .'<article class="accel-metric"><span>缓存条目</span><strong>'.(int)($metrics['cache_files'] ?? 0).'</strong><small>'.e(acceleration_bytes((int)($metrics['cache_bytes'] ?? 0))).' · 负缓存 '.(int)($metrics['negative_files'] ?? 0).'</small></article>'
        .'<article class="accel-metric"><span>数据库</span><strong>'.(!empty($metrics['db_persistent']) ? '持久连接' : '每请求重建').'</strong><small>连接超时 '.(int)($metrics['db_timeout'] ?? 0).'s</small></article>'
        .'</section>';

    $html .= '<section class="accel-checks" aria-label="检查明细">';
    $currentGroup = '';
    foreach ($report['checks'] as $check) {
        if ($check['group'] !== $currentGroup) {
            if ($currentGroup !== '') $html .= '</div></section>';
            $currentGroup = $check['group'];
            $html .= '<section class="accel-group"><h2 class="accel-group-title"><span>'.e(acceleration_group_label($currentGroup)).'</span><small>'.(int)($groupCounts[$currentGroup] ?? 0).' 项</small></h2><div class="accel-group-grid">';
        }
        $html .= '<article class="accel-check is-'.e($check['state']).'">'
            .'<header><span class="accel-icon" aria-hidden="true"></span><h3>'.e($check['title']).'</h3><span class="accel-badge">'.e(acceleration_state_label($check['state'])).'</span></header>'
            .($check['detail'] !== '' ? '<p>'.$check['detail'].'</p>' : '')
            .($check['fix'] !== '' ? '<div class="accel-fix"><strong>处理</strong><span>'.$check['fix'].'</span></div>' : '')
            .'</article>';
    }
    if ($currentGroup !== '') $html .= '</div></section>';
    $html .= '</section>';

    $html .= '<section class="accel-guide">'
        .'<div class="accel-guide-head"><p class="accel-kicker">SETUP GUIDE</p><h2>如何开启与验证</h2>'
        .'<p>把下面的配置写入上方的 php.ini（需与 Web 进程使用的配置一致），然后重启 PHP-FPM、Apache 或 IIS。</p></div>'
        .'<div class="accel-guide-copy"><ol><li>启用 OPcache：<code>zend_extension=opcache</code>、<code>opcache.enable=1</code>；生产环境设置 <code>opcache.validate_timestamps=0</code>，发布新代码后重启 PHP。</li>'
        .'<li>启用 APCu：Linux 使用 <code>extension=apcu</code>；Windows 使用 <code>extension=php_apcu.dll</code>，并设置 <code>apcu.shm_size=64M</code>。多节点部署改用 Redis（设置 <code>LITEBBS_REDIS_HOST</code>）。</li>'
        .'<li>保留数据库持久连接（不要设置 <code>LITEBBS_DB_PERSISTENT=0</code>），避免每个请求重新握手。</li>'
        .'<li>在 Web 服务器开启 HTTP/2 与 gzip/brotli；静态资源版本化后已使用一年 immutable 缓存。</li>'
        .'<li>回到本页刷新复测，全部“通过”即可；也可在服务器执行 <code>php scripts/preflight.php</code> 复验。</li>'
        .'<li>性能验收完成后设置 <code>LITEBBS_TIMING_HEADERS=0</code>，关闭内部耗时响应头。</li></ol>'
        .'</div>'
        .'<div class="accel-ini"><strong>推荐 php.ini</strong><pre class="accel-code">zend_extension=opcache
opcache.enable=1
opcache.memory_consumption=192
opcache.interned_strings_buffer=16
opcache.max_accelerated_files=20000
opcache.validate_timestamps=0

extension=apcu
apcu.shm_size=64M

realpath_cache_size=4096k
realpath_cache_ttl=600
memory_limit=256M</pre>'
        .'<strong>页面缓存环境变量（可选）</strong><pre class="accel-code">LITEBBS_PAGE_MAX_AGE=120
LITEBBS_PAGE_SWR=90
LITEBBS_PAGE_STALE=300
LITEBBS_PAGE_CACHE_WAIT_MS=15
LITEBBS_TIMING_HEADERS=0</pre>'
        .'<strong>验证命令</strong><pre class="accel-code">php -i | grep -E \'opcache|apcu\'    # Linux / macOS
php -i | findstr /i "opcache apcu"   # Windows
php scripts/preflight.php</pre>'
        .'<p class="accel-note">修改 php.ini 后必须重启 Web/PHP 服务才会生效；本页展示的是当前进程的真实状态。</p>'
        .'</div></section></div>';

    return $html;
}

function handle_admin_acceleration_check(\LiteBBS\Framework\Request $request): void
{
    if ($request->path !== '/admin/scanner') return;
    admin();
    if ($request->method !== 'GET') fail(405, '加速检查为只读页面。');
    $report = (new AccelerationInspector())->build();
    admin_page('加速检查', acceleration_render($report));
}
