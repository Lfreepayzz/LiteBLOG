<?php
declare(strict_types=1);

namespace LiteWaf;

use LiteBBS\Framework\Request;
use LiteBBS\Framework\Response;

final class Firewall
{
    public const REASONS = [
        'deny'=>'IP 黑名单', 'method'=>'请求方法', 'uri'=>'地址长度', 'body'=>'请求体大小',
        'private'=>'私有目录', 'control'=>'路径控制字符', 'path'=>'路径规则', 'agent'=>'客户端规则',
        'cc'=>'访问频率', 'write'=>'敏感提交频率', 'storage'=>'计数器不可用',
        'scanner'=>'恶意扫描器', 'protocol'=>'协议攻击', 'traversal'=>'目录穿越',
        'lfi'=>'本地文件包含', 'rfi'=>'远程文件包含', 'rce'=>'命令注入',
        'phpinj'=>'PHP 注入', 'xss'=>'跨站脚本', 'sqli'=>'SQL 注入', 'sensitive'=>'敏感文件探测',
        'upload'=>'危险文件上传', 'xxe'=>'XXE 实体注入', 'ssrf'=>'SSRF 服务端请求伪造', 'deser'=>'反序列化与模板注入',
    ];

    public static function check(Request $request, array $c): ?Response
    {
        Rules::clearDetail();
        $ip = (string)($request->server['REMOTE_ADDR'] ?? '');
        $address = '';
        if ($c['allow'] || $c['deny'] || $c['counter'] !== 'off') {
            $address = Networks::address($ip);
            if (Networks::matches($c['deny'], $address)) return self::hit($c, $request, $ip, 'deny');
        }
        if ($c['methods'] && !in_array($request->method, ['GET','POST','HEAD','OPTIONS'], true)) {
            return self::hit($c, $request, $ip, 'method', 405);
        }
        if (strlen((string)($request->server['REQUEST_URI'] ?? $request->path)) > $c['maxUri']) return self::hit($c, $request, $ip, 'uri', 414);
        if ((int)($request->server['CONTENT_LENGTH'] ?? 0) > $c['maxBody'] * 1048576) return self::hit($c, $request, $ip, 'body', 413);
        $path = rawurldecode($request->path);
        if ($c['controls'] && preg_match('/[\x00-\x1f\x7f]/', $path)) return self::hit($c, $request, $ip, 'control');
        if ($c['private'] && preg_match('~^/+(?:app|languages|database|cache|logs|uploads|plugins|scripts|market-packages|share-packages|\.git|\.svn)(?:/|$)~i', $path)) {
            return self::hit($c, $request, $ip, 'private');
        }
        foreach ($c['paths'] as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix.'/')) return self::hit($c, $request, $ip, 'path');
        }
        if ($c['agents']) {
            $agent = substr((string)($request->server['HTTP_USER_AGENT'] ?? ''), 0, 2048);
            foreach ($c['agents'] as $word) if (stripos($agent, $word) !== false) return self::hit($c, $request, $ip, 'agent');
        }
        if ($c['mode'] !== 'off' && empty($c['_earlyRulesVerified'])) {
            $rule = Rules::detect($request, $c);
            if ($rule !== null) return self::hit($c, $request, $ip, $rule);
        }
        if ($c['counter'] === 'off' || Networks::matches($c['allow'], $address)) return null;
        $sensitive = $request->method === 'POST' && ($request->path === '/login' || $request->path === '/register'
            || $request->path === '/admin' || str_starts_with($request->path, '/admin/'));
        $now = time();
        $window = $c['window'];
        $retry = $window - $now % $window;
        $key = hash('sha256', 'lite-waf|'.$window.'|'.intdiv($now, $window).'|'.($sensitive ? 'write' : 'general').'|'.$address);
        try {
            $count = self::increment($c['counter'], $key, $retry);
        } catch (\Throwable) {
            return self::hit($c, $request, $ip, 'storage', 503, 5);
        }
        if ($count > ($sensitive ? $c['sensitive'] : $c['limit'])) {
            return self::hit($c, $request, $ip, $sensitive ? 'write' : 'cc', 429, $retry);
        }
        return null;
    }

    private static function increment(string $store, string $key, int $ttl): int
    {
        if ($store === 'redis') {
            $redis = redis_cache_client();
            if (!$redis) throw new \RuntimeException('Redis unavailable');
            $name = shared_cache_key('firewall:'.$key);
            $count = $redis->eval("local n=redis.call('INCR',KEYS[1]); if n==1 then redis.call('EXPIRE',KEYS[1],ARGV[1]); end; return n", [$name, (string)($ttl + 1)], 1);
            if ($count === false) throw new \RuntimeException('Redis counter failed');
            return (int)$count;
        }
        if ($store === 'apcu') {
            $ok = false;
            $count = apcu_inc('lite-waf:'.LITEBBS_ROOT.':'.$key, 1, $ok, $ttl + 1);
            if (!$ok) throw new \RuntimeException('APCu counter failed');
            return $count;
        }
        h('INSERT INTO rate_limits(bucket,counter,reset_at) VALUES(?,1,DATE_ADD(UTC_TIMESTAMP(6),INTERVAL '.($ttl + 1).' SECOND)) ON DUPLICATE KEY UPDATE counter=counter+1', [$key]);
        return (int)h('SELECT counter FROM rate_limits WHERE bucket=?', [$key])->fetchColumn();
    }

    private static function hit(array $c, Request $request, string $ip, string $rule, int $status = 403, int $retry = 0): ?Response
    {
        // Counter storage errors fail open so a Redis/DB outage cannot take the site down; all other block-mode rules still block.
        $block = $c['mode'] === 'block' && $rule !== 'storage';
        $decision = $block ? 'block' : ($rule === 'storage' ? 'fail-open' : 'monitor');
        if ($c['logs'] || $c['mode'] === 'monitor' || $rule === 'storage') {
            Events::log($c, $ip, $rule, $decision, $status, $request->method, $request->path, self::detail($request, $rule));
        }
        if (!$block) return null;
        $response = (new Response(BlockPage::render($status, $status === 429 ? $retry : 0, (string)($request->server['HTTP_HOST'] ?? ''), $rule), $status))
            ->header('Content-Type', 'text/html; charset=utf-8')
            ->header('Cache-Control', 'private, no-store')
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; img-src data:; base-uri 'none'; form-action 'none'")
            ->header('X-Firewall-Rule', $rule);
        if ($retry && $status !== 503) $response->header('Retry-After', (string)$retry);
        if ($status === 405) $response->header('Allow', 'GET, HEAD, POST, OPTIONS');
        return $response;
    }

    private static function detail(Request $request, string $rule): string
    {
        $parts = [];
        $uri = self::redactSensitive((string)($request->server['REQUEST_URI'] ?? ''), array_replace($request->query, $request->post));
        if ($uri !== '' && ($uri !== $request->path || in_array($rule, ['method', 'uri', 'protocol', 'private', 'control', 'path', 'agent'], true))) {
            $parts[] = 'URI：'.$uri;
        }
        $matched = self::redactSensitive(Rules::lastDetail(), $request->post);
        if ($matched !== '') $parts[] = '命中：'.$matched;
        if ($request->post) {
            $summary = self::summarize($request->post);
            if ($summary !== '') $parts[] = 'POST：'.$summary;
        }
        if ($request->files) {
            $names = [];
            self::fileNames($request->files, $names, 0);
            if ($names) $parts[] = '上传：'.implode('、', array_slice($names, 0, 6));
        }
        $agent = (string)($request->server['HTTP_USER_AGENT'] ?? '');
        if ($agent !== '' && in_array($rule, ['scanner', 'agent'], true)) $parts[] = 'UA：'.$agent;
        return self::clipDetail(implode(' · ', $parts), 1000);
    }

    /** @param array<string|int, mixed> $data */
    private static function summarize(array $data, string $prefix = '', int $depth = 0): string
    {
        if ($depth > 2) return '';
        $out = [];
        $count = 0;
        foreach ($data as $key => $value) {
            if (++$count > 12) {
                $out[] = '…';
                break;
            }
            $name = $prefix !== '' ? $prefix.'['.$key.']' : (string)$key;
            if (is_array($value)) {
                $nested = self::summarize($value, $name, $depth + 1);
                if ($nested !== '') $out[] = $nested;
                continue;
            }
            if (!is_scalar($value)) continue;
            $text = (string)$value;
            if (preg_match('/pass(?:word|wd)?|pwd|token|secret|csrf|session/i', (string)$key)) $text = '***';
            if (strlen($text) > 160) $text = function_exists('mb_strcut') ? mb_strcut($text, 0, 160, 'UTF-8') : substr($text, 0, 160);
            $out[] = $name.'='.$text;
        }
        return implode('; ', $out);
    }

    /** @param array<string|int, mixed> $files @param list<string> $names */
    private static function fileNames(array $files, array &$names, int $depth): void
    {
        if ($depth > 3) return;
        foreach ($files as $key => $value) {
            if ($key === 'name' && is_string($value) && $value !== '') {
                $names[] = $value;
                continue;
            }
            if (is_array($value)) self::fileNames($value, $names, $depth + 1);
        }
    }

    private static function redactSensitive(string $text, array $data): string
    {
        if ($text === '' || !$data) return $text;
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $text = self::redactSensitive($text, $value);
                continue;
            }
            if (!is_scalar($value)) continue;
            if (!preg_match('/pass(?:word|wd)?|pwd|token|secret|csrf|session/i', (string)$key)) continue;
            $secret = (string)$value;
            if (strlen($secret) < 3) continue;
            $text = str_replace([$secret, rawurlencode($secret)], '***', $text);
        }
        return $text;
    }

    private static function clipDetail(string $text, int $max): string
    {
        $text = trim((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', $text));
        if (strlen($text) > $max) $text = function_exists('mb_strcut') ? mb_strcut($text, 0, $max, 'UTF-8') : substr($text, 0, $max);
        return $text;
    }
}
