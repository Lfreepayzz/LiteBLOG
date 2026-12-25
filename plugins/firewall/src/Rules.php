<?php
declare(strict_types=1);

namespace LiteWaf;

final class Rules
{
    public const GROUPS = [
        913 => ['name'=>'恶意扫描器识别', 'hint'=>'sqlmap、Nikto、Nuclei、目录扫描器等客户端特征'],
        920 => ['name'=>'协议与编码攻击', 'hint'=>'空字节、控制字符、CRLF 注入与编码绕过'],
        921 => ['name'=>'目录穿越', 'hint'=>'../、..\\ 与编码目录穿越'],
        930 => ['name'=>'本地文件包含 (LFI)', 'hint'=>'php://、file://、phar:// 与系统敏感文件'],
        931 => ['name'=>'远程文件包含 (RFI)', 'hint'=>'文件、模板参数指向远程 URL'],
        932 => ['name'=>'命令注入 (RCE)', 'hint'=>'Shell 分隔符、命令替换、下载执行与反弹 Shell'],
        933 => ['name'=>'PHP 注入 / WebShell', 'hint'=>'eval、base64_decode、超全局变量与 PHP 标签'],
        941 => ['name'=>'跨站脚本 (XSS)', 'hint'=>'script/iframe 标签、事件处理器与 javascript:'],
        942 => ['name'=>'SQL 注入 (SQLi)', 'hint'=>'联合查询、布尔/时间盲注、文件读写、注释截断与 NoSQL 注入'],
        944 => ['name'=>'敏感文件探测', 'hint'=>'.env、.git、配置/备份文件与 phpMyAdmin 等路径'],
        945 => ['name'=>'危险文件上传 / WebShell', 'hint'=>'上传 PHP、JSP、ASP、可执行脚本等危险扩展名'],
        946 => ['name'=>'XXE 实体注入', 'hint'=>'DOCTYPE/ENTITY、外部实体与 SYSTEM 协议读取'],
        947 => ['name'=>'SSRF 服务端请求伪造', 'hint'=>'内网地址、云元数据与 gopher/dict/ldap 等协议'],
        948 => ['name'=>'反序列化与模板注入', 'hint'=>'PHP/Java 反序列化对象与 SSTI/OGNL 表达式'],
    ];

    public const KEYS = [
        913 => 'scanner',
        920 => 'protocol',
        921 => 'traversal',
        930 => 'lfi',
        931 => 'rfi',
        932 => 'rce',
        933 => 'phpinj',
        941 => 'xss',
        942 => 'sqli',
        944 => 'sensitive',
        945 => 'upload',
        946 => 'xxe',
        947 => 'ssrf',
        948 => 'deser',
    ];

    private const BODY_LIMIT = 262144;
    private const TEXT_LIMIT = 393216;

    /** @var array<string, string> */
    private static array $compiled = [];
    private static string $lastDetail = '';

    public static function lastDetail(): string
    {
        return self::$lastDetail;
    }

    public static function clearDetail(): void
    {
        self::$lastDetail = '';
    }

    public static function detect(object $request, array $c): ?string
    {
        self::$lastDetail = '';
        $level = max(1, min(4, (int)($c['level'] ?? 1)));
        $disabled = array_map('intval', is_array($c['disabled'] ?? null) ? $c['disabled'] : []);
        $enabled = [];
        foreach (self::GROUPS as $id => $meta) {
            if (!in_array($id, $disabled, true)) $enabled[$id] = true;
        }
        if (!$enabled) return null;

        $scanBody = !array_key_exists('scanBody', $c) || (bool)$c['scanBody'];
        $scanHeaders = !array_key_exists('scanHeaders', $c) || (bool)$c['scanHeaders'];
        $scanCookies = !array_key_exists('scanCookies', $c) || (bool)$c['scanCookies'];

        $meta = [];
        $body = [];
        $remaining = self::TEXT_LIMIT;
        $rawUri = substr((string)($request->server['REQUEST_URI'] ?? $request->path), 0, 65536);
        $decodedUri = urldecode($rawUri);
        self::append($meta, $decodedUri, $remaining);
        $twice = $decodedUri;
        if (str_contains($decodedUri, '%')) {
            $twice = urldecode($decodedUri);
            self::append($meta, $twice, $remaining);
        }

        if (isset($enabled[920])) {
            if (str_contains($decodedUri, "\r") || str_contains($decodedUri, "\n")
                || str_contains($twice, "\r") || str_contains($twice, "\n")
                || preg_match('~%(?:0d|0a)~i', $rawUri)) {
                self::$lastDetail = '请求地址包含异常换行或控制字符：'.self::clipContext($rawUri);
                return 'protocol';
            }
        }
        if (isset($enabled[944])) {
            $uriPath = $twice;
            $qpos = strpos($uriPath, '?');
            if ($qpos !== false) $uriPath = substr($uriPath, 0, $qpos);
            if (self::matchOne('944', $uriPath, $level)) return self::KEYS[944];
        }
        if (isset($enabled[945]) && $request->files) {
            $uploadParts = [];
            $uploadRemaining = 65536;
            self::flatten($request->files, $uploadParts, $uploadRemaining, 0);
            if ($uploadParts && self::matchOne('945', implode("\n", $uploadParts), $level)) return self::KEYS[945];
        }

        $ua = substr((string)($request->server['HTTP_USER_AGENT'] ?? ($request->headers['User-Agent'] ?? $request->headers['user-agent'] ?? '')), 0, 2048);
        if ($scanHeaders) {
            if (isset($enabled[913]) && self::matchOne('913', $ua, $level)) return self::KEYS[913];
            if ($ua !== '') self::append($meta, $ua, $remaining);
            $count = 0;
            foreach ($request->headers as $name => $value) {
                if (!is_string($value)) continue;
                $lower = strtolower((string)$name);
                if ($lower === 'cookie' || $lower === 'user-agent') continue;
                if (++$count > 32 || $remaining <= 0) break;
                self::append($meta, $value, $remaining);
            }
        }

        if ($request->query) self::flatten($request->query, $meta, $remaining, 0);
        if ($scanCookies && $request->cookies) self::flatten($request->cookies, $meta, $remaining, 0);
        if ($scanBody) {
            if ($request->post) self::flatten($request->post, $body, $remaining, 0);
            $type = strtolower((string)($request->server['CONTENT_TYPE'] ?? ''));
            $hasBody = !in_array($request->method, ['GET', 'HEAD', 'OPTIONS'], true);
            $textual = $type === '' || str_contains($type, 'json') || str_contains($type, 'xml')
                || str_starts_with($type, 'text/') || str_contains($type, 'graphql') || str_contains($type, 'javascript');
            $skip = str_contains($type, 'multipart/form-data')
                || (str_contains($type, 'application/x-www-form-urlencoded') && (bool)$request->post);
            if ($hasBody && $textual && !$skip && $remaining > 0) {
                $rawBody = @file_get_contents('php://input', false, null, 0, self::BODY_LIMIT);
                if (is_string($rawBody) && $rawBody !== '') {
                    self::append($body, $rawBody, $remaining);
                    if (str_contains($rawBody, '\\u00')) {
                        $norm = str_ireplace(
                            ['\\u003c','\\u003e','\\u0022','\\u0027','\\u002f','\\u0028','\\u0029','\\u003b','\\u003d'],
                            ['<','>','"',"'",'/','(',')',';','='],
                            $rawBody
                        );
                        if ($norm !== $rawBody) self::append($body, $norm, $remaining);
                    }
                    if (str_contains($rawBody, '%')) self::append($body, rawurldecode($rawBody), $remaining);
                }
            }
        }

        if ($meta) {
            $hit = self::matchCombined(implode("\n", $meta), $enabled, $level, false);
            if ($hit !== null) return $hit;
        }
        if ($body) {
            $hit = self::matchCombined(implode("\n", $body), $enabled, $level, true);
            if ($hit !== null) return $hit;
        }
        return null;
    }

    private static function append(array &$parts, string $value, int &$remaining): void
    {
        if ($value === '' || $remaining <= 0) return;
        if (strlen($value) > $remaining) $value = substr($value, 0, $remaining);
        $remaining -= strlen($value);
        $parts[] = $value;
    }

    private static function flatten(array $values, array &$parts, int &$remaining, int $depth): void
    {
        $count = 0;
        foreach ($values as $key => $value) {
            if (++$count > 512 || $remaining <= 0) break;
            if (is_string($key) && $key !== '') self::append($parts, substr($key, 0, 1024), $remaining);
            if (is_array($value)) {
                if ($depth < 3 && $value) self::flatten($value, $parts, $remaining, $depth + 1);
                continue;
            }
            if (is_string($value) || is_int($value) || is_float($value)) {
                self::append($parts, substr((string)$value, 0, 65536), $remaining);
            }
        }
    }

    private static function matchOne(string $id, string $text, int $level): bool
    {
        $regex = self::groupRegex($id, $level);
        $match = [];
        if ($regex === '' || preg_match($regex, $text, $match, PREG_OFFSET_CAPTURE) !== 1) return false;
        $matched = is_array($match[0] ?? null) ? (string)$match[0][0] : '';
        $offset = is_array($match[0] ?? null) ? (int)$match[0][1] : 0;
        self::$lastDetail = self::context($text, $matched, $offset);
        return true;
    }

    private static function context(string $text, string $matched, int $offset): string
    {
        $start = max(0, $offset - 48);
        $snippet = substr($text, $start, 256);
        if ($start > 0) $snippet = '…'.$snippet;
        if ($offset + strlen($matched) < strlen($text)) $snippet .= '…';
        return self::clipContext($snippet);
    }

    private static function clipContext(string $text): string
    {
        $text = (string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', $text);
        $text = trim($text);
        if (strlen($text) > 240) $text = function_exists('mb_strcut') ? mb_strcut($text, 0, 240, 'UTF-8') : substr($text, 0, 240);
        return $text;
    }

    private static function groupRegex(string $id, int $level): string
    {
        $key = 'one:'.$id.':'.$level;
        if (isset(self::$compiled[$key])) return self::$compiled[$key];
        $tiers = self::tiers();
        $chunks = [];
        foreach ($tiers[(int)$id] ?? [] as [$min, $pattern]) {
            if ($level >= $min) $chunks[] = '(?:'.$pattern.')';
        }
        return self::$compiled[$key] = $chunks ? '~'.implode('|', $chunks).'~i' : '';
    }

    private static function matchCombined(string $text, array $enabled, int $level, bool $content): ?string
    {
        $ids = [];
        foreach (array_keys($enabled) as $id) {
            if ($id === 913 || $id === 944 || $id === 945) continue;
            $ids[] = (int)$id;
        }
        sort($ids, SORT_NUMERIC);
        if (!$ids) return null;
        $key = 'all:'.$level.':'.($content ? 'c' : 'm').':'.implode(',', $ids);
        if (!isset(self::$compiled[$key])) {
            $tiers = self::tiers();
            $branches = [];
            foreach ($ids as $id) {
                $chunks = [];
                foreach ($tiers[$id] ?? [] as $tier) {
                    [$min, $pattern, $scope] = $tier;
                    if ($level < $min) continue;
                    if ($content && $scope === 'req') continue;
                    $chunks[] = '(?:'.$pattern.')';
                }
                if ($chunks) $branches[] = '(?<r'.$id.'>'.implode('|', $chunks).')';
            }
            if (!$branches) return null;
            self::$compiled[$key] = '~'.implode('|', $branches).'~i';
        }
        $match = [];
        if (preg_match(self::$compiled[$key], $text, $match, PREG_UNMATCHED_AS_NULL | PREG_OFFSET_CAPTURE) !== 1) return null;
        $full = $match[0] ?? null;
        if (is_array($full) && ($full[0] ?? null) !== null) {
            self::$lastDetail = self::context($text, (string)$full[0], (int)$full[1]);
        }
        foreach ($match as $name => $value) {
            if (is_string($name) && $name !== '' && $name[0] === 'r' && is_array($value) && ($value[0] ?? null) !== null) {
                $id = (int)substr($name, 1);
                return self::KEYS[$id] ?? null;
            }
        }
        return null;
    }

    /** @return array<int, list<array{int, string, string}>> */
    private static function tiers(): array
    {
        static $tiers;
        if ($tiers !== null) return $tiers;
        $raw = [
            913 => [
                [1, <<<'RE'
\b(?:sqlmap|nikto|nuclei|wpscan|dirbuster|dirsearch|gobuster|feroxbuster|wfuzz|ffuf|httpx|masscan|zgrab|nmap|acunetix|appscan|netsparker|openvas|nessus|qualys|burpsuite|havij|joomscan|whatweb|hydra|medusa|w3af|skipfish|arachni|grabber|zmeu|jorgee|shodan|censys|zoomeye|internetmeasurement|l9explore|l9tcpid|greenbone)\b
RE],
                [2, <<<'RE'
\b(?:python-requests|go-http-client|scrapy|libwww-perl|powershell|winhttp)\b
RE],
            ],
            920 => [
                [1, <<<'RE'
[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]
\xc0\xae|\xc0\xaf|\xc1\x9c|\xe0\x80\xae
%u(?:002e|0000|000a|000d|2215|2216)
RE],
                [2, <<<'RE'
%0d%0a|%252e%252e
RE, 'req'],
                [2, <<<'RE'
%(?:0d|0a)
RE, 'req'],
                [3, <<<'RE'
\b(?:allow_url_include|register_globals|magic_quotes_gpc)\b
RE, 'req'],
            ],
            921 => [
                [1, <<<'RE'
%2e%2e(?:%2f|%5c|[/\\])
|(?:\.%2e|%2e\.)(?:%2f|%5c)
|\.\.[/\\](?:etc|proc|windows|winnt|boot|system32|var|usr|home|root|database)(?:[/\\]|$)
RE],
                [1, <<<'RE'
(?:^|[/\\])\.\.(?:[/\\]|$)
|\.\.[/\\]
|\.\.%c0%af|\.\.%c1%9c|%c0%ae%c0%ae
RE, 'req'],
                [2, <<<'RE'
(?:\.\.|%2e%2e)(?:[/\\]|%2f|%5c)
RE, 'req'],
            ],
            930 => [
                [1, <<<'RE'
\b(?:phar|expect):/{2}
|php://(?:filter|fd)\b
|(?:^|[\s/?&;='"(])(?:/etc/shadow|/etc/ld\.so\.preload|/proc/self/(?:environ|cmdline|fd|maps))
|\b(?:win\.ini|boot\.ini)\b
|(?:^|/)\.ssh/(?:authorized_keys|id_rsa|id_ed25519|config)(?:$|[/?\s])
RE],
                [1, <<<'RE'
\b(?:php|file|phar|zip|expect|glob|ssh2|rar|ogg|zlib|compress\.(?:zlib|bzip2)|data):/{2}
|(?:^|[\s?&;])(?:/etc/(?:passwd|shadow|group|hosts|issue|crontab)|/proc/self/(?:environ|cmdline|status|fd|maps)|/proc/\d{1,6}/(?:environ|cmdline))
|(?:^|[?&;])(?:file|filename|filepath|path|paths|page|pg|include|inc|require|template|tpl|view|load|conf|config|doc|document|dir|folder|root|content|attachment|download|dest|destination|source|src|url|uri|host|site|module|plugin|theme|layout|lib|library|asset|image|img)=(?:/etc/|/var/log/|/var/www/|/usr/local/|/root/|/home/[a-z0-9_-]{1,32}/|[a-z]:\\)
RE, 'req'],
                [2, <<<'RE'
\bwindows\\system32\\(?:config\\(?:sam|system|security)|drivers\\etc\\hosts)\b
RE, 'req'],
                [3, <<<'RE'
(?:^|[\s/?&;=])/(?:proc|sys|dev)/(?:self|fd|\d)
RE, 'req'],
            ],
            931 => [
                [1, <<<'RE'
(?:^|[?&;,\s])(?:file|filename|filepath|path|paths|page|pg|include|inc|require|template|tpl|view|load|url|uri|src|source|img|image|doc|document|dir|folder|conf|config|root|site|host|module|plugin|theme|download|dest|destination|link|resource|layout|lib|library|asset|attachment|webroot)=(?:https?|ftp|smb|gopher|ldap):(?://|%3a%2f%2f)
RE, 'req'],
                [2, <<<'RE'
(?:^|[?&;,\s])[a-z0-9_]{1,32}=(?:https?|ftp):(?://|%3a%2f%2f)[^\s&]{1,512}\.(?:php|phtml|phar|jsp|asp|aspx|cgi|pl|py|sh)(?:$|[?&#\s])
RE, 'req'],
            ],
            932 => [
                [1, <<<'RE'
(?:^|[\s&;=?])cmd(?:\.exe)?\s+/c\s+(?:whoami|net\s+user|powershell|pwsh|certutil|bitsadmin|reg\s+add|reg\s+save|wmic|vssadmin|bcdedit|curl|wget)\b
|\b(?:cat|ls|id|whoami|uname|curl|wget|bash|sh|nc|python[23]?|perl|php)\$\{?IFS\}?
|\$\s*\(\s*(?:/\S*/)?(?:id|whoami|uname|cat|ls|pwd|curl|wget|bash|sh|python|perl|php)\b[^)]{0,128}\)
|\bnc(?:at)?\s+(?:-[a-z]+\s+){0,5}-e\b
|\b(?:powershell|pwsh)(?:\.exe)?\s+(?:-[a-z]+\s+){0,4}(?:-enc(?:odedcommand)?|-e|-c|-command)\b[^\n]{0,512}\b(?:iex|invoke-expression|downloadstring|bypass)\b
|/dev/tcp/
|\$\{jndi:
|\(\)\s*\{\s*:\s*;\s*\}\s*;
|(?:;|\|\||&&)\s*rm\s+-(?:rf|fr|r|f)\b
|(?:;|\|\||&&)\s*(?:/usr/bin/|/bin/)?(?:cat|head|tail|less|more|strings|xxd|od|base64|cp|mv|curl|wget)\s+(?:-[a-z0-9]+\s+){0,4}(?:\/(?:etc|proc|root|home|var\/www)\/|[a-z]:\\windows\\)
RE],
                [1, <<<'RE'
(?:;|\|\||&&)\s*(?:/usr/bin/|/bin/)?(?:cat|ls|id|whoami|uname|ifconfig|ipconfig|nc|ncat|netcat|bash|sh|zsh|cmd(?:\.exe)?|powershell(?:\.exe)?|pwsh(?:\.exe)?|python[23]?|perl|php|ruby|kill|touch|chmod|chown|rm|mv|cp|tar|base64)\b(?![\s,|])
|(?:;|\|\||&&)\s*(?:curl|wget)\s+(?:-[a-z0-9]+\s+){0,5}https?://
RE],
                [1, <<<'RE'
(?:;|\||&&|\|\|)\s*(?:/usr/bin/|/bin/)?(?:cat|ls|id|whoami|uname|ifconfig|ipconfig|curl|wget|nc|ncat|netcat|bash|sh|zsh|cmd(?:\.exe)?|powershell(?:\.exe)?|pwsh(?:\.exe)?|python[23]?|perl|php|ruby|kill|touch|chmod|chown|rm|mv|cp|tar|base64)\b(?!,)
|`[^`\x0a]{0,128}\b(?:id|whoami|uname|cat|ls|pwd|curl|wget|bash|sh|python|perl|php)\b[^`\x0a]{0,128}`
|\b(?:wget|curl)\s+(?:-[a-z0-9]+\s+){0,5}https?://
|(?:/bin/(?:ba|z|k|da)?sh\b|cmd\.exe\b|cmd\s+/c\b|powershell(?:\.exe)?\b|pwsh(?:\.exe)?\b|mshta(?:\.exe)?\b|certutil(?:\.exe)?\b|bitsadmin(?:\.exe)?\b|regsvr32(?:\.exe)?\b|wscript(?:\.exe)?\b|cscript(?:\.exe)?\b)
RE, 'req'],
                [2, <<<'RE'
(?:;|\||&&|\|\|)\s*(?:echo|printf|yes|ping|nslookup|dig|telnet|ssh|scp|docker|kubectl|sudo|su|find|grep|sed|awk|xxd|od|strings|env|printenv|set|export)\b
|\b(?:bash|sh|zsh)\s+-[ic]\b
|\bpython[23]?\s+-c\s+['"]
|\bperl\s+-e\s+['"]
|\bphp\s+-r\s+['"]
RE, 'req'],
            ],
            933 => [
                [1, <<<'RE'
\beval\s*\(\s*(?:base64_decode|@?\$|gzinflate|str_rot13)
|\b(?:assert|eval)\s*\(\s*@?\$_(?:GET|POST|REQUEST|COOKIE|SERVER)
|\b(?:include|require)(?:_once)?\s*\(?\s*\$_(?:GET|POST|REQUEST|COOKIE|SERVER)
|(?<![.>])\b(?:system|exec|shell_exec|passthru|popen|proc_open|pcntl_exec)\s*\(\s*(?:\$_(?:GET|POST|REQUEST|COOKIE|SERVER)\b|['"](?:whoami|id|cat|ls|pwd|uname|rm\s|curl|wget|nc\b|bash|sh\b|cmd\b|powershell|dir\b|type\b|ipconfig|ifconfig|net\s+user))
|\bpreg_replace\s*\(\s*['"][^'"]{0,64}/[a-z]*e[a-z]*['"]
|\b(?:c99shell|r57shell|b374k|filesman|phpspy|weeevely|webshell|wso\s+shell)\b
RE],
                [1, <<<'RE'
\b(?:base64_decode|gzinflate|gzuncompress|str_rot13|convert_uuencode|create_function)\s*\(
|\bphpinfo\s*\(
|\beval\s*\(
|<\?(?:php|=|\s)
|\$_(?:GET|POST|REQUEST|COOKIE|SERVER|FILES)\s*\[
RE, 'req'],
                [2, <<<'RE'
\b(?:file_put_contents|move_uploaded_file|fwrite)\s*\([^)]{0,128}\$_(?:GET|POST|REQUEST|COOKIE|FILES)
|\b(?:call_user_func|call_user_func_array|array_map)\s*\(\s*\$_(?:GET|POST|REQUEST|COOKIE|FILES)\b
RE],
                [3, <<<'RE'
\b(?:include|require)(?:_once)?\s*\(?\s*\$
RE, 'req'],
            ],
            941 => [
                [1, <<<'RE'
<\s*/?\s*(?:script|iframe|object|embed|applet|base)\b
<\s*(?:svg|math)\b[^>]{0,256}(?:\bon(?:abort|animation(?:start|end|iteration)|auxclick|beforeinput|blur|canplay|change|click|contextmenu|copy|cut|dblclick|drag(?:start|end|enter|leave|over|drop)?|drop|durationchange|emptied|ended|error|focus(?:in|out)?|input|invalid|key(?:down|press|up)|load(?:eddata|edmetadata|ed|start)?|mousedown|mouseenter|mouseleave|mousemove|mouseout|mouseover|mouseup|mousewheel|paste|pause|play(?:ing)?|pointer(?:down|up|move|over|out|enter|leave|cancel)|progress|ratechange|reset|resize|scroll|seeked|seeking|select|stalled|submit|suspend|timeupdate|toggle|touch(?:start|move|end|cancel)|transition(?:start|end|run|cancel)|unload|volumechange|waiting|wheel)\s*=|javascript\s*:|<script)
(?:href|src|action|formaction|data|xlink:href)\s*=\s*['"]?\s*(?:javascript|vbscript)\s*:(?!void\s*\(\s*0\s*\)|;)
\bon(?:abort|animation(?:start|end|iteration)|auxclick|beforeinput|blur|canplay|change|click|contextmenu|copy|cut|dblclick|drag(?:start|end|enter|leave|over|drop)?|drop|durationchange|emptied|ended|error|focus(?:in|out)?|input|invalid|key(?:down|press|up)|load(?:eddata|edmetadata|ed|start)?|mousedown|mouseenter|mouseleave|mousemove|mouseout|mouseover|mouseup|mousewheel|paste|pause|play(?:ing)?|pointer(?:down|up|move|over|out|enter|leave|cancel)|progress|ratechange|reset|resize|scroll|seeked|seeking|select|stalled|submit|suspend|timeupdate|toggle|touch(?:start|move|end|cancel)|transition(?:start|end|run|cancel)|unload|volumechange|waiting|wheel)\s*=\s*(?:['"]|[a-z0-9_$]{1,32}\s*\()
data\s*:\s*(?:text/html|image/svg[\s+]xml|application/xhtml\+xml)
(?:&lt;|&#0*60;|&#x0*3c;)\s*/?\s*script\b
url\s*\(\s*['"]?\s*javascript\s*:
srcdoc\s*=
RE],
                [1, <<<'RE'
(?:javascript|vbscript)\s*:(?!void\s*\(\s*0\s*\)|;)
RE, 'req'],
                [2, <<<'RE'
<\s*[a-z][a-z0-9-]{0,20}\b[^>]{0,256}\bon(?:abort|animation(?:start|end|iteration)|auxclick|beforeinput|blur|canplay|change|click|contextmenu|copy|cut|dblclick|drag(?:start|end|enter|leave|over|drop)?|drop|durationchange|emptied|ended|error|focus(?:in|out)?|input|invalid|key(?:down|press|up)|load(?:eddata|edmetadata|ed|start)?|mousedown|mouseenter|mouseleave|mousemove|mouseout|mouseover|mouseup|mousewheel|paste|pause|play(?:ing)?|pointer(?:down|up|move|over|out|enter|leave|cancel)|progress|ratechange|reset|resize|scroll|seeked|seeking|select|stalled|submit|suspend|timeupdate|toggle|touch(?:start|move|end|cancel)|transition(?:start|end|run|cancel)|unload|volumechange|waiting|wheel)\s*=
\bexpression\s*\(
(?:src|href|action|formaction)\s*=\s*['"]?\s*(?:(?:javascript|vbscript)\s*:(?!void\s*\(\s*0\s*\)|;)|data\s*:\s*text/html)
<\s*(?:style|marquee|details|input|img|body|video|audio|source)\b[^>]{0,256}\bon(?:abort|animation(?:start|end|iteration)|auxclick|beforeinput|blur|canplay|change|click|contextmenu|copy|cut|dblclick|drag(?:start|end|enter|leave|over|drop)?|drop|durationchange|emptied|ended|error|focus(?:in|out)?|input|invalid|key(?:down|press|up)|load(?:eddata|edmetadata|ed|start)?|mousedown|mouseenter|mouseleave|mousemove|mouseout|mouseover|mouseup|mousewheel|paste|pause|play(?:ing)?|pointer(?:down|up|move|over|out|enter|leave|cancel)|progress|ratechange|reset|resize|scroll|seeked|seeking|select|stalled|submit|suspend|timeupdate|toggle|touch(?:start|move|end|cancel)|transition(?:start|end|run|cancel)|unload|volumechange|waiting|wheel)\s*=
\b(?:eval|setTimeout|setInterval)\s*\(\s*(?:atob\s*\(|unescape\s*\(|['"][^'"]*(?:document\.|window\.|location\.|fetch\s*\())
\bnew\s+Function\s*\(
RE],
                [2, <<<'RE'
\b(?:alert|prompt|confirm)\s*\(
RE, 'req'],
            ],
            942 => [
                [1, <<<'RE'
\b(?:into\s+(?:outfile|dumpfile)|xp_cmdshell|sp_executesql|dbms_pipe|utl_http)\b
\b(?:or|and)\s+(?:\x27[^\x27]{0,64}(?:\x27|[\s&;)]|$)|\x22[^\x22]{0,64}(?:\x22|[\s&;)]|$))\s*=\s*(?:\x27[^\x27]{0,64}(?:\x27|[\s&;)]|$)|\x22[^\x22]{0,64}(?:\x22|[\s&;)]|$)|\d{1,10})
\x27\s*(?:or|and)\s+(?:\d{1,10}\s*=\s*\d{1,10}\b|\d{1,10}\s*(?:--|#|/\*))
\x27\s*(?:--(?=\s|$|-)|#(?=\s|$)|/\*)
\x27\s*union\s+(?:all\s+)?select\b
\x22\s*union\s+(?:all\s+)?select\b
(?:['";]|\b(?:or|and|select|where|union)\b)\s*(?:sleep|benchmark|pg_sleep|extractvalue|updatexml|load_file)\s*\(
RE],
                [1, <<<'RE'
\bunion(?:\s+all)?\s+select\b
\b(?:sleep|benchmark|pg_sleep|extractvalue|updatexml|load_file)\s*\(
\bfrom\s+(?:information_schema|sqlite_master|mysql\.user|pg_shadow|sysobjects)\b
\b(?:load\s+data\s+local\s+infile|procedure\s+analyse|gtid_subset|randomblob|sqlite_version)\b
(?:['";]|\b(?:and|or)\b)\s*@@(?:version|datadir|basedir|hostname|port)\b
\b(?:or|and)\s+\d{1,10}\s*=\s*(?:\x27[^\x27]{0,64}(?:\x27|[\s&;)]|$)|\x22[^\x22]{0,64}(?:\x22|[\s&;)]|$)|\d{1,10})
RE, 'req'],
                [2, <<<'RE'
;\s*(?:select|insert|update|delete|drop|alter|create|truncate|exec|execute|call|waitfor)\b
\b(?:having|order\s+by)\s+\d{1,4}\s*(?:--|#|/\*|$)
\x27\s*(?:or|and)\s+(?:\x27[^\x27\n]{0,64}\x27\s*(?:=|<>|!=|<|>|like\s*['"(]|in\s*\(|is\s+(?:not\s+)?(?:null\b|true\b|false\b|\d))|\d{1,10}\s*(?:=|<>|!=|<|>|--|#|/\*)|\$|\(|true\b|false\b|not\b)
\x22\s*(?:or|and)\s+(?:\x22[^\x22\n]{0,64}\x22\s*(?:=|<>|!=|<|>|like\s*['"(]|in\s*\(|is\s+(?:not\s+)?(?:null\b|true\b|false\b|\d))|\d{1,10}\s*(?:=|<>|!=|<|>|--|#|/\*)|\$|\(|true\b|false\b|not\b)
(?:\x5b\s*\x22?\$(?:ne|gt|gte|lt|lte|in|nin|regex|where|exists|or|and)\x22?\s*\x5d|\x22\$(?:ne|gt|gte|lt|lte|in|nin|regex|where|exists|or|and)\x22\s*:)
RE],
                [2, <<<'RE'
\b(?:and|or)\s*\(\s*select\b[^\n]{0,128}\bfrom\b
\bunion(?:\s+|/\*[^*]{0,32}\*/)+(?:all(?:\s+|/\*[^*]{0,32}\*/)+)?select\b
(?:['";)]|\b(?:and|or|where|select|having|order|group)\b)\s*(?:concat|group_concat|char|ascii|substring|mid|hex|unhex)\s*\(
RE, 'req'],
            ],
            944 => [
                [1, <<<'RE'
(?:^|/)\.(?:env(?:\.[a-z0-9_-]{1,32})?|git|svn|hg|ds_store|htaccess|htpasswd|aws|kube|ssh|gnupg|docker)(?:/|$)
|(?:^|/)(?:wp-config\.php|xmlrpc\.php|wp-login\.php|phpinfo\.php|info\.php|adminer\.php|web\.config|composer\.(?:json|lock)|package\.json|yarn\.lock)(?:$|[/?])
|(?:^|/)(?:phpmyadmin|myadmin|pma|adminer|server-status|server-info|actuator)(?:/|$)
|(?:^|/)(?:backup|dump|db|database|site|www|web|html|public_html|public|config|settings|install|admin|user|users)[\w.-]{0,32}\.(?:sql|bak|old|orig|save|swp|tar|tgz|gz|zip|rar|7z)(?:$|[/?])
|\.(?:bak|old|orig|save|swp|sql)(?:$|[/?])
|(?:^|/)(?:id_rsa|id_dsa|id_ecdsa|id_ed25519)(?:\.pub)?(?:$|[/?])
|\.(?:pem|key|p12|pfx|jks|keystore)(?:$|[/?])
RE],
                [2, <<<'RE'
(?:^|/)(?:\.idea|\.vscode|docker-compose\.ya?ml|Dockerfile|Makefile|\.envrc|\.npmrc)(?:/|$)
|^/(?:test|tests|debug|tmp|temp|old|backup|bak|private|secret|secrets)(?:/|$)
RE],
            ],
            945 => [
                [1, <<<'RE'
(?:^|[\s/\\])[^/\\\x00-\x1f]{1,200}\.(?:php\d?|phtml|phar|pht|phps|jsp|jspx|asp|aspx|ashx|asmx|cer|asa|cgi|pl|py|sh|bash|exe|bat|cmd|ps1)(?:$|[\s;])
|(?:^|[\s/\\])[^/\\\x00-\x1f]{0,200}\.(?:htaccess|htpasswd|user\.ini|web\.config)(?:$|[\s;])
\.(?:php\d?|phtml|phar|jsp|asp|aspx|cgi|pl|py|sh)\.(?:jpe?g|png|gif|bmp|webp|txt|zip)(?:$|[\s;])
RE],
            ],
            946 => [
                [1, <<<'RE'
<!ENTITY\s+(?:%\s+)?[\w.-]{1,64}\s+(?:SYSTEM|PUBLIC)\b
<!DOCTYPE\b[^>]{0,256}\[\s*(?:<!ENTITY|<!ELEMENT|<!ATTLIST)
\bSYSTEM\s+["'](?:file|php|expect|http|https|ftp|jar):/
RE],
                [1, <<<'RE'
<!ENTITY\b
<!DOCTYPE\b[^>]{0,256}\b(?:SYSTEM|PUBLIC)\b
RE, 'req'],
                [2, <<<'RE'
<!DOCTYPE\b[^>]{0,256}\[
RE, 'req'],
            ],
            947 => [
                [1, <<<'RE'
(?:^|[?&;,"'=])(?:https?|ftp|gopher|dict|ldaps?|tftp|sftp):/{2}(?:169\.254\.\d{1,3}\.\d{1,3}|100\.100\.100\.200|\[?(?:fc|fd)[0-9a-f]{2}:|\[?fe80:|host\.docker\.internal|kubernetes\.default|metadata\.google\.internal)
(?:^|[?&;,"'=])(?:https?|ftp|gopher|dict|ldaps?|tftp|sftp):/{2}(?:0177\.|2130706433|0x7f000001)
(?:^|[?&;,"'=])(?:gopher|dict|ldaps?|tftp|sftp|jar):/{2}
RE],
                [1, <<<'RE'
(?:^|[?&;,"'=])(?:https?|ftp|gopher|dict|ldaps?|tftp|sftp):/{2}(?:127\.\d{1,3}(?:\.\d{1,3}){0,2}|localhost|0\.0\.0\.0|\[::1\]|\[0:0:0:0:0:0:0:1\]|\[::ffff:|10\.\d{1,3}\.\d{1,3}\.\d{1,3}|172\.(?:1[6-9]|2\d|3[01])\.\d{1,3}\.\d{1,3}|192\.168\.\d{1,3}\.\d{1,3}|169\.254\.\d{1,3}\.\d{1,3}|100\.100\.100\.200)
RE, 'req'],
                [2, <<<'RE'
(?:^|[?&;,"'=])(?:file|gopher|dict|ldaps?|tftp|sftp|jar):/{2}
(?:^|[?&;,"'=])https?://(?:[a-z0-9-]+\.)*(?:internal|local|localhost)(?:[:/]|$)
RE, 'req'],
            ],
            948 => [
                [1, <<<'RE'
\b[OC]:\d{1,4}:"[a-z_\\][a-z0-9_\\]{0,64}":\d+:\{
\b(?:rO0AB|aced0005)
\{\{\s*(?:7\s*\*\s*7|config\b|self\b|request\b|session\b|env\b)
\$\{\s*(?:jndi\s*:|applicationScope|sessionScope|requestScope|7\s*\*\s*7)
\*\{\s*7\s*\*\s*7\s*\}
!!(?:python/object|javax\.|com\.sun\.rowset)
@java\.lang\.Runtime@
RE],
                [2, <<<'RE'
\bclass\.module\.classLoader\b
#\{[^}]{0,64}\b(?:7\s*\*\s*7|T\s*\()
#_memberAccess\b|#context\b
"\s*__proto__\s*"\s*:\s*(?:\{|\[)
"constructor"\s*:\s*\{\s*"prototype"
RE],
                [2, <<<'RE'
<%=?[^%]{0,128}%>
%\{[^}]{0,128}\}
RE, 'req'],
                [2, <<<'RE'
\b(?:__wakeup|__destruct|__toString)\s*\(
RE, 'req'],
            ],
        ];
        $tiers = [];
        foreach ($raw as $id => $list) {
            foreach ($list as $tier) {
                $min = (int)$tier[0];
                $scope = (string)($tier[2] ?? '');
                $lines = [];
                foreach (preg_split('/\R/', (string)$tier[1]) ?: [] as $line) {
                    $line = ltrim(trim($line), '|');
                    if ($line !== '') $lines[] = $line;
                }
                $clean = implode('|', $lines);
                if ($clean === '') continue;
                $tiers[$id][] = [$min, $clean, $scope];
            }
        }
        return $tiers;
    }
}
