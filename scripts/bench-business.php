<?php
declare(strict_types=1);

// Shared HTTP assertions and load loop are also used by soak-performance.php.
function business_options(array $specification, ?array $arguments = null): array {
    $known = [];
    foreach ($specification as $spec) $known[rtrim($spec, ':')] = str_ends_with($spec, ':');
    $arguments ??= array_slice($_SERVER['argv'], 1);
    $options = [];
    for ($i = 0; $i < count($arguments); $i++) {
        if (!str_starts_with($arguments[$i], '--')) throw new InvalidArgumentException('Use named --options only.');
        $parts = explode('=', substr($arguments[$i], 2), 2); $key = $parts[0];
        if (!array_key_exists($key, $known) || array_key_exists($key, $options)) throw new InvalidArgumentException('Unknown or duplicate option; see --help.');
        if ($known[$key]) {
            $value = $parts[1] ?? ($arguments[++$i] ?? '');
            if ($value === '' || str_starts_with($value, '--')) throw new InvalidArgumentException('Missing --'.$key.' value.');
            $options[$key] = $value;
        } else {
            if (count($parts) !== 1) throw new InvalidArgumentException('Flag --'.$key.' does not accept a value.');
            $options[$key] = false;
        }
    }
    return $options;
}
function audit_path(string $relative, bool $directory = false): string {
    $root = (string)realpath(__DIR__."/..");
    if (!preg_match('~^cache/performance-audit(?:/[A-Za-z0-9_.-]+)+$~D', $relative) || in_array('..', explode('/', $relative), true)) throw new RuntimeException('Only owned audit paths are allowed.');
    $path = $root;
    foreach (explode('/', $relative) as $part) {
        $path .= DIRECTORY_SEPARATOR.$part;
        if (is_link($path) || (file_exists($path) && strcasecmp((string)realpath($path), $path) !== 0)) throw new RuntimeException('Audit paths cannot contain links.');
    }
    if ($directory && !is_dir($path)) {
        if (!is_dir(dirname($path)) || !mkdir($path, 0700)) throw new RuntimeException('Audit parent missing or directory cannot be created.');
    }
    return $path;
}
function local_input(string $relative): string {
    $path = audit_path($relative);
    if (!is_file($path)) throw new RuntimeException('Required audit input is missing.');
    return $path;
}
function numeric_option(array $options, string $key, int $default, int $min, int $max): int {
    $number = filter_var($options[$key] ?? $default, FILTER_VALIDATE_INT);
    if ($number === false || $number < $min || $number > $max) throw new InvalidArgumentException("Invalid --$key ($min..$max).");
    return $number;
}
function decimal_option(array $options, string $key, float $default, float $min, float $max): float {
    $number = filter_var($options[$key] ?? $default, FILTER_VALIDATE_FLOAT);
    if ($number === false || !is_finite($number) || $number < $min || $number > $max) throw new InvalidArgumentException("Invalid --$key ($min..$max).");
    return $number;
}
function business_failure(Throwable $error): string {
    if ($error instanceof PDOException) return 'Fixture PDO failed; SQLSTATE '.preg_replace('/[^A-Z0-9]/i', '', (string)$error->getCode()).' (details redacted).';
    if ($error instanceof JsonException) return 'Invalid audit JSON (details redacted).';
    if ($error instanceof RuntimeException || $error instanceof InvalidArgumentException) return $error->getMessage();
    return 'Harness '.get_class($error).' at line '.$error->getLine().' (details redacted).';
}
function write_json(string $file, array $value): void {
    $encoded = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n";
    $temporary = $file.'.tmp-'.bin2hex(random_bytes(4));
    if (file_put_contents($temporary, $encoded, LOCK_EX) !== strlen($encoded) || !@rename($temporary, $file)) {
        @unlink($temporary);
        throw new RuntimeException('Cannot atomically publish result JSON.');
    }
}
function audit_event(string $file, array $value): void {
    $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n";
    if (file_put_contents($file, $encoded, FILE_APPEND | LOCK_EX) !== strlen($encoded)) throw new RuntimeException('Cannot append audit evidence.');
}
function increment(array &$counts, string $value): void {
    if (!isset($counts[$value]) && count($counts) >= 128) $value = '(other)';
    $counts[$value] = ($counts[$value] ?? 0) + 1;
}
function summary(array $values): array {
    if ($values === []) return ['count'=>0, 'p50'=>null, 'p90'=>null, 'p95'=>null, 'p99'=>null, 'min'=>null, 'mean'=>null, 'max'=>null];
    sort($values, SORT_NUMERIC);
    $count = count($values);
    return ['count'=>$count, 'p50'=>round($values[(int)ceil($count * .50) - 1], 3), 'p90'=>round($values[(int)ceil($count * .90) - 1], 3),
        'p95'=>round($values[(int)ceil($count * .95) - 1], 3),
        'p99'=>round($values[(int)ceil($count * .99) - 1], 3), 'min'=>round($values[0], 3), 'mean'=>round(array_sum($values) / $count, 3), 'max'=>round($values[$count - 1], 3)];
}
function business_thresholds(array $options, bool $soak = false): array {
    return ['latency_enforced'=>$soak || isset($options['enforce-latency']) || isset($options['p95-ms']) || isset($options['p99-ms']),
        'p95_ms'=>decimal_option($options, 'p95-ms', 20, .1, 120000), 'p99_ms'=>decimal_option($options, 'p99-ms', 40, .1, 120000),
        'max_error_rate'=>decimal_option($options, 'max-error-rate', 0, 0, 1), 'error_rate_unit'=>'fraction; inclusive upper bound, applied separately to every path, phase and window'];
}
function business_verdict(array $stats, array $thresholds): array {
    $count = $stats['requests'];
    $latency = !$thresholds['latency_enforced'] ? null : ($count > 0 && $stats['total_ms']['p95'] <= $thresholds['p95_ms'] && $stats['total_ms']['p99'] <= $thresholds['p99_ms']);
    $error = $count > 0 && $stats['errors'] / $count <= $thresholds['max_error_rate'];
    return ['correctness_passed'=>$count > 0 && $stats['errors'] === 0, 'latency_passed'=>$latency, 'error_rate_passed'=>$error, 'passed'=>$error && $latency !== false];
}
function business_cases(array $options = []): array {
    $cases = [
        ['name'=>'home', 'path'=>'/', 'expect'=>['LiteBBS Performance Audit', 'Audit Topic ']],
        ['name'=>'category', 'path'=>'/c/1', 'expect'=>['Audit Category 1', 'Audit Topic ']],
        ['name'=>'topic', 'path'=>'/t/1', 'expect'=>['Audit Topic 1', 'Fixture post 1']],
        ['name'=>'pagination', 'path'=>'/forum-25', 'expect'=>['Audit Topic ', '/forum-25"']],
        ['name'=>'auth-home', 'path'=>'/', 'auth'=>true, 'expect'=>['Audit Topic ', 'action="/logout"']],
        ['name'=>'auth-topic', 'path'=>'/t/1', 'auth'=>true, 'expect'=>['Audit Topic 1', 'Fixture post 1', 'action="/logout"']],
        ['name'=>'auth-pagination', 'path'=>'/forum-25', 'auth'=>true, 'expect'=>['Audit Topic ', '/forum-25"', 'action="/logout"']],
        ['name'=>'auth-me', 'path'=>'/me', 'auth'=>true, 'expect_page_cache'=>'', 'expect'=>['audit2@example.test', 'action="/logout"']],
    ];
    if (isset($options['suite'])) $cases = json_decode((string)file_get_contents(local_input((string)$options['suite'])), true, 64, JSON_THROW_ON_ERROR)['cases'] ?? [];
    if (isset($options['cases'])) {
        $selected = explode(',', (string)$options['cases']);
        $cases = array_values(array_filter($cases, static fn(array $case): bool => in_array($case['name'], $selected, true)));
        if (array_diff($selected, array_column($cases, 'name'))) throw new InvalidArgumentException('Unknown case selected.');
    }
    if ($cases === []) throw new InvalidArgumentException('At least one business case is required.');
    $names = [];
    foreach ($cases as &$case) {
        $case['auth'] = (bool)($case['auth'] ?? false);
        $case['method'] = strtoupper((string)($case['method'] ?? 'GET'));
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', (string)($case['name'] ?? '')) || isset($names[$case['name']])) throw new InvalidArgumentException('Case names must be unique filename-safe names.');
        $names[$case['name']] = true;
        if (!preg_match('~^/(?!/)[^\x00-\x20\\\\#]*$~D', (string)($case['path'] ?? '')) || !in_array($case['method'], ['GET', 'POST'], true)) throw new InvalidArgumentException('Invalid business path or method.');
        if (preg_match('~^/(?:assets|theme-assets|plugin-assets|templates|app|database|cache|scripts|uploads)(?:/|$)~i', rawurldecode($case['path']))) throw new InvalidArgumentException('A static/private path is not a business page.');
        if (!is_array($case['expect'] ?? null) || $case['expect'] === []) throw new InvalidArgumentException('Every case needs expected HTML markers.');
        foreach ($case['expect'] as $marker) if (!is_string($marker) || $marker === '') throw new InvalidArgumentException('Markers must be nonempty literal strings.');
        foreach (($case['headers'] ?? []) as $header) if (!is_string($header) || preg_match('/[\r\n]/', $header) || preg_match('/^(?:Cookie|Host|User-Agent|Authorization|Proxy-Authorization):/i', $header)) throw new InvalidArgumentException('Invalid case header.');
    }
    unset($case);
    return $cases;
}
function business_spawn(array $arguments, array $descriptors) {
    $root = (string)realpath(__DIR__."/..");
    if (strcasecmp((string)realpath((string)getcwd()), $root) !== 0) throw new RuntimeException('Run from the project root.');
    local_input('cache/performance-audit/runtime-web/processes.json');
    $temp = 'cache/performance-audit/runtime-web/temp';
    if (!is_dir(audit_path($temp))) throw new RuntimeException('Owned runtime temp directory missing.');
    $system = rtrim((string)getenv('SystemRoot'), '/\\');
    $powershell = $system.'\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
    if (!is_file($powershell)) throw new RuntimeException('System PowerShell executable missing.');
    // CreateProcess can hang with this project's Unicode cwd. Only ASCII crosses
    // that boundary; PowerShell resolves the UTF-8 project path inside the child.
    $script = "\$ErrorActionPreference = 'Stop'; \$PSDefaultParameterValues = @{'Out-File:Encoding'='utf8'}; \$global:LASTEXITCODE = 0; \$auditProject = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('".base64_encode($root)."')); \$env:TEMP = \$auditProject + '\\cache\\performance-audit\\runtime-web\\temp'; \$env:TMP = \$env:TEMP; \$env:TMPDIR = \$env:TEMP;";
    foreach ([1=>'auditOut',2=>'auditErr'] as $number=>$variable) {
        $path = $descriptors[$number][1];
        if (!preg_match('~^[A-Za-z]:~', $path)) $path = $root.'/'.$path;
        $script .= ' $'.$variable." = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('".base64_encode($path)."'));";
    }
    $script .= " try { & (\$auditProject + '\\scripts\\monitor-performance.ps1')";
    foreach ($arguments as $argument) {
        if (!is_string($argument) || preg_match('/[^\x20-\x7e]/', $argument)) throw new RuntimeException('Process arguments must be ASCII.');
        if (str_starts_with($argument, '-')) {
            if (!preg_match('/^-[A-Za-z][A-Za-z0-9]*$/D', $argument)) throw new RuntimeException('Invalid process option.');
            $script .= ' '.$argument;
        } else $script .= " '".str_replace("'", "''", $argument)."'";
    }
    $script .= ' 1> $auditOut 2> $auditErr; exit $LASTEXITCODE } catch { $_ | Out-File -FilePath $auditErr -Encoding utf8; exit 1 }';
    $unicode = '';
    for ($i = 0; $i < strlen($script); $i++) $unicode .= $script[$i]."\0";
    // Preserve PHP's parent CRT environment; putenv(TEMP/COMSPEC) here can make
    // CreateProcess fail with error 5. Configure only the PowerShell child above.
    error_clear_last();
    $process = @proc_open([$powershell, '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-EncodedCommand', base64_encode($unicode)], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, $system, null, ['bypass_shell'=>true]);
    if (!is_resource($process)) {
        $warning = error_get_last()['message'] ?? '';
        $code = preg_match('/error code[:= ]*(-?\d+)/i', $warning, $match) ? ' (Windows error '.$match[1].')' : '';
        throw new RuntimeException('Cannot start owned PowerShell check/monitor'.$code.'.');
    }
    foreach ($pipes as $pipe) fclose($pipe);
    return [$process, []];
}
function business_console(array $command): string {
    $system = rtrim((string)getenv('SystemRoot'), '/\\');
    error_clear_last();
    $process = @proc_open($command, [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, $system, null, ['bypass_shell'=>true]);
    if (!is_resource($process)) throw new RuntimeException('Cannot run native audit utility '.basename($command[0]).'.');
    fclose($pipes[0]);
    $stdout = (string)stream_get_contents($pipes[1]);
    $stderr = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    if ($exit !== 0) throw new RuntimeException('Native audit utility '.basename($command[0]).' exited '.$exit.': '.trim($stderr));
    return $stdout;
}
function business_process_ticks(int $pid): ?int {
    static $kernel32 = null;
    if ($kernel32 === null) {
        $kernel32 = FFI::cdef('typedef unsigned long DWORD; typedef void* HANDLE;
            typedef struct { DWORD low; DWORD high; } FILETIME;
            HANDLE OpenProcess(DWORD, int, DWORD);
            int GetProcessTimes(HANDLE, FILETIME*, FILETIME*, FILETIME*, FILETIME*);
            int CloseHandle(HANDLE);', 'kernel32.dll');
    }
    $handle = $kernel32->OpenProcess(0x1000, 0, $pid);
    if (!$handle) return null;
    try {
        $creation = $kernel32->new('FILETIME'); $exited = $kernel32->new('FILETIME');
        $kernel = $kernel32->new('FILETIME'); $user = $kernel32->new('FILETIME');
        if (!$kernel32->GetProcessTimes($handle, FFI::addr($creation), FFI::addr($exited), FFI::addr($kernel), FFI::addr($user))) return null;
        return (int)($creation->high * 4294967296 + $creation->low + 504911232000000000);
    } finally { $kernel32->CloseHandle($handle); }
}
function business_iso_ticks(string $value): string {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,7}))?Z$/D', $value, $match)) throw new RuntimeException('Invalid registered database start time.');
    $seconds = gmmktime((int)$match[4], (int)$match[5], (int)$match[6], (int)$match[2], (int)$match[3], (int)$match[1]);
    return (string)(($seconds + 62135596800) * 10000000 + (int)str_pad($match[7] ?? '0', 7, '0'));
}
// Host security software can deny CreateProcess of script hosts from PHP. When the
// monitor cannot start, verify the same invariants with kernel32 start ticks, the
// OS task list and socket ownership instead of skipping the check.
function business_process_check_native(string $relative, string $powerShellError): array {
    if (!extension_loaded('ffi')) throw new RuntimeException('PowerShell cannot start ('.$powerShellError.') and ext-ffi is unavailable for the equivalent native process check.');
    $evidence = audit_path($relative.'.json');
    $system = rtrim((string)getenv('SystemRoot'), '/\\');
    try {
        $site = (string)realpath(audit_path('cache/performance-audit/site'));
        $registry = json_decode((string)file_get_contents(audit_path('cache/performance-audit/runtime-web/processes.json')), true, 64, JSON_THROW_ON_ERROR);
        if (strcasecmp((string)realpath((string)($registry['document_root'] ?? '')), $site) !== 0) throw new RuntimeException('Registered document root must be the isolated audit site.');
        $registered = $registry['processes'] ?? [];
        if (!is_array($registered)) throw new RuntimeException('Invalid process registry.');
        $workers = array_values(array_filter($registered, static fn($entry): bool => is_array($entry) && ($entry['role'] ?? '') === 'php-cgi'));
        $nginx = array_values(array_filter($registered, static fn($entry): bool => is_array($entry) && ($entry['role'] ?? '') === 'nginx'));
        if (count($workers) < 4 || count($workers) > 8 || count($nginx) !== 1 || count($registered) !== count($workers) + 1) throw new RuntimeException('Expected the registered fixed Nginx/PHP-CGI pool.');
        $database = json_decode((string)file_get_contents(audit_path('cache/performance-audit/runtime-db/process.json')), true, 32, JSON_THROW_ON_ERROR);
        if (($database['endpoint'] ?? '') !== '127.0.0.1:13387') throw new RuntimeException('Only the owned fixture database listener is allowed.');
        $entries = [];
        foreach ($registered as $entry) $entries[] = ['pid'=>(int)$entry['pid'],'role'=>(string)$entry['role'],'port'=>(int)$entry['port'],'start_ticks'=>(string)$entry['start_ticks']];
        $entries[] = ['pid'=>(int)$database['pid'],'role'=>'mariadbd','port'=>13387,'start_ticks'=>business_iso_ticks((string)$database['started_at'])];
        $listeners = [];
        foreach (preg_split('/\R/', business_console([$system.'\\System32\\NETSTAT.EXE','-ano','-p','tcp'])) as $line) {
            if (preg_match('~^\s*TCP\s+(\S+):(\d+)\s+\S+\s+LISTENING\s+(\d+)\s*$~i', $line, $match)) $listeners[(int)$match[2]][] = ['address'=>$match[1],'pid'=>(int)$match[3]];
        }
        $executables = ['php-cgi'=>'php-cgi.exe','nginx'=>'nginx.exe','mariadbd'=>'mariadbd.exe'];
        $identities = [];
        $seen = [];
        foreach ($entries as $entry) {
            $pid = $entry['pid'];
            if ($pid <= 0 || isset($seen[$pid])) throw new RuntimeException('Invalid/duplicate registered PID.');
            $seen[$pid] = true;
            if (!isset($executables[$entry['role']])) throw new RuntimeException('Unexpected registered role.');
            if ($entry['role'] === 'php-cgi' && ($entry['port'] < 19000 || $entry['port'] > 19007)) throw new RuntimeException('Unexpected CGI listener.');
            if ($entry['role'] === 'nginx' && $entry['port'] !== (int)$registry['nginx_port']) throw new RuntimeException('Nginx port mismatch.');
            $fields = str_getcsv(trim(business_console([$system.'\\System32\\tasklist.exe','/FI','PID eq '.$pid,'/FO','CSV','/NH'])));
            if (count($fields) < 2 || strcasecmp((string)$fields[0], $executables[$entry['role']]) !== 0) throw new RuntimeException('Registered PID/role changed.');
            $ticks = business_process_ticks($pid);
            if ($ticks === null || (string)$ticks !== $entry['start_ticks']) throw new RuntimeException('Registered PID/start identity changed.');
            if ($entry['port'] > 0) {
                $owned = $listeners[$entry['port']] ?? [];
                if ($owned === [] || count(array_filter($owned, static fn(array $listener): bool => $listener['address'] !== '127.0.0.1' || $listener['pid'] !== $pid)) > 0) throw new RuntimeException('Listener does not belong exclusively to the owned loopback PID.');
            }
            $identities[] = ['pid'=>$pid,'role'=>$entry['role'],'port'=>$entry['port'],'start_ticks'=>$entry['start_ticks']];
        }
        $result = ['passed'=>true,'identities'=>$identities,'logical_processors'=>(int)getenv('NUMBER_OF_PROCESSORS') ?: null,
            'identity_check'=>'Kernel32 creation ticks, OS image name and exclusive loopback listener ownership via netstat','method'=>'native-ffi-netstat-tasklist','powerShell_error'=>$powerShellError];
        write_json($evidence, ['state'=>'finished','passed'=>true,'finished_utc'=>gmdate('c')] + $result);
        return $result + ['evidence'=>$relative.'.json'];
    } catch (Throwable $error) {
        write_json($evidence, ['state'=>'finished','passed'=>false,'method'=>'native-ffi-netstat-tasklist','powerShell_error'=>$powerShellError,'failure'=>$error->getMessage(),'finished_utc'=>gmdate('c')]);
        throw $error;
    }
}
function business_process_check(): array {
    $relative = 'cache/performance-audit/runtime-web/logs/process-check-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(4));
    $evidence = audit_path($relative.'.json');
    write_json($evidence, ['state'=>'starting','started_utc'=>gmdate('c')]);
    // Windows anonymous pipes do not reliably honor stream_set_blocking(false).
    try {
        [$process] = business_spawn(['-CheckOnly'], [0=>['file','NUL','r'], 1=>['file',audit_path($relative.'-stdout.log'),'a'], 2=>['file',audit_path($relative.'-stderr.log'),'a']]);
    } catch (RuntimeException $error) {
        if (!str_starts_with($error->getMessage(), 'Cannot start owned PowerShell check/monitor')) throw $error;
        return business_process_check_native($relative, $error->getMessage());
    }
    $deadline = hrtime(true) + 30_000_000_000;
    do {
        $status = proc_get_status($process);
        if (!$status['running']) break;
        usleep(10000);
    } while (hrtime(true) < $deadline);
    if ($status['running']) proc_terminate($process);
    $exit = proc_close($process);
    $exit = $status['exitcode'] >= 0 ? $status['exitcode'] : $exit;
    write_json($evidence, ['state'=>'finished','passed'=>!$status['running'] && $exit === 0,'timed_out'=>$status['running'],'exit_code'=>$exit,'finished_utc'=>gmdate('c')]);
    if ($status['running'] || $exit !== 0) throw new RuntimeException('Audit process/listener check failed; evidence: '.$relative.'.json');
    $stdout = (string)file_get_contents(audit_path($relative.'-stdout.log'));
    if (str_starts_with($stdout, "\xEF\xBB\xBF")) $stdout = substr($stdout, 3);
    $result = json_decode($stdout, true, 64, JSON_THROW_ON_ERROR);
    return $result + ['evidence'=>$relative.'.json'];
}
function business_context(array $options): array {
    $site = audit_path('cache/performance-audit/site');
    $registry = json_decode((string)file_get_contents(local_input('cache/performance-audit/runtime-web/processes.json')), true, 64, JSON_THROW_ON_ERROR);
    if (empty($registry['processes']) || strcasecmp((string)realpath((string)($registry['document_root'] ?? '')), $site) !== 0) throw new RuntimeException('Only the registered isolated audit site is allowed; runtime is not started/restarted by this tool.');
    $base = 'http://127.0.0.1:'.(int)$registry['nginx_port'];
    if ((isset($options['base-url']) && rtrim((string)$options['base-url'], '/') !== $base) || (int)$registry['nginx_port'] < 1024 || (int)$registry['nginx_port'] > 65535) throw new RuntimeException('Endpoint must match the owned audit Nginx registry.');
    $fixtureRelative = (string)($options['fixture'] ?? 'cache/performance-audit/runtime-db/fixture.json');
    if ($fixtureRelative !== 'cache/performance-audit/runtime-db/fixture.json') throw new RuntimeException('Only the owned fixture manifest is allowed.');
    $fixture = json_decode((string)file_get_contents(local_input($fixtureRelative)), true, 64, JSON_THROW_ON_ERROR);
    $db = $fixture['database'] ?? [];
    if (empty($fixture['ready']) || strcasecmp((string)realpath((string)($fixture['site'] ?? '')), $site) !== 0 || ($db['host'] ?? '') !== '127.0.0.1' || (int)($db['port'] ?? 0) !== 13387 || !preg_match('/^audit_[A-Za-z0-9_]+$/D', (string)($db['name'] ?? ''))) throw new RuntimeException('Refusing a non-audit fixture/database.');
    $configFile = local_input('cache/performance-audit/site/database/config.php');
    // The generated config is data, never an application bootstrap or root config.
    foreach (token_get_all((string)file_get_contents($configFile)) as $token) {
        if (is_array($token) ? (!in_array($token[0], [T_OPEN_TAG,T_RETURN,T_ARRAY,T_WHITESPACE,T_CONSTANT_ENCAPSED_STRING,T_LNUMBER,T_DNUMBER,T_DOUBLE_ARROW,T_COMMENT], true) && !($token[0] === T_STRING && in_array(strtolower($token[1]), ['true','false','null'], true))) : !str_contains('[](),;', $token)) throw new RuntimeException('Audit config must contain only a literal returned array.');
    }
    $config = require $configFile;
    foreach (['host','port','name','user','pass'] as $key) if ((string)($config[$key] ?? '') !== (string)($db[$key] ?? '') || !isset($db[$key])) throw new RuntimeException('Site config and fixture database differ.');
    $runtimeenv = json_decode((string)file_get_contents(local_input('cache/performance-audit/runtime-web/runtimeenv.json')), true, 32, JSON_THROW_ON_ERROR);
    if (!array_key_exists('LITEBBS_REDIS_HOST', $runtimeenv) || $runtimeenv['LITEBBS_REDIS_HOST'] !== '') throw new RuntimeException('Isolation requires explicit empty Redis host.');
    $nginx = (string)file_get_contents(local_input('cache/performance-audit/runtime-web/nginx.conf'));
    $siteUnix = str_replace('\\', '/', $site);
    if (!str_contains($nginx, 'root "'.$siteUnix.'";') || !str_contains($nginx, 'SCRIPT_FILENAME "'.$siteUnix.'/index.php";') || !str_contains($nginx, 'listen 127.0.0.1:'.$registry['nginx_port'].';')) throw new RuntimeException('Nginx config does not target the owned audit site.');
    foreach ($runtimeenv as $key=>$value) {
        if (!preg_match('/^LITEBBS_[A-Z0-9_]+$/D', (string)$key) || !is_scalar($value) || preg_match('/["\\\\$\r\n;]/', (string)$value) || !str_contains($nginx, 'fastcgi_param '.$key.' "'.$value.'";')) throw new RuntimeException('Runtime environment and Nginx config differ.');
    }
    $mirror = (string)($options['expect-mirror'] ?? 'any');
    if (!in_array($mirror, ['any','on','off'], true)) throw new InvalidArgumentException('Invalid --expect-mirror.');
    $userAgent = (string)($fixture['user_agent'] ?? 'LiteBBS-Performance-Audit/1.0');
    if (preg_match('/[\x00-\x1f\x7f]/', $userAgent)) throw new RuntimeException('Invalid fixture User-Agent.');
    return ['root'=>(string)realpath(__DIR__."/.."), 'site'=>$site, 'base'=>$base, 'fixture'=>$fixture, 'registry'=>$registry, 'runtimeenv'=>$runtimeenv,
        'identities'=>business_process_check(), 'mirror'=>$mirror, 'user_agent'=>$userAgent, 'timeout'=>numeric_option($options, 'timeout-ms', 10000, 100, 120000)];
}
function business_hashes(): array {
    $hashes = [];
    $prefix = 'cache/performance-audit/site/';
    foreach (['app','assets','templates','plugins'] as $directory) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(audit_path($prefix.$directory), FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $entry) {
            $relative = str_replace('\\', '/', substr($entry->getPathname(), strlen((string)realpath(__DIR__."/..")) + 1));
            // Source names may contain Unicode; realpath must still stay inside site.
            if ($entry->isLink() || !str_starts_with(strtolower((string)$entry->getRealPath()), strtolower(audit_path('cache/performance-audit/site').DIRECTORY_SEPARATOR))) throw new RuntimeException('Source tree escaped audit site.');
            if ($entry->isFile()) $hashes[$relative] = hash_file('sha256', $entry->getPathname());
        }
    }
    foreach (['site/index.php','site/404.php','site/database/config.php','site/database/schema.sql','runtime-web/processes.json','runtime-web/nginx.conf','runtime-web/php.ini','runtime-web/runtimeenv.json','runtime-db/fixture.json','runtime-db/process.json','runtime-db/my.ini'] as $file) $hashes['cache/performance-audit/'.$file] = hash_file('sha256', local_input('cache/performance-audit/'.$file));
    foreach (['bench-business.php','monitor-performance.ps1','soak-performance.php'] as $file) if (is_file((string)realpath(__DIR__."/..").'/scripts/'.$file)) $hashes['scripts/'.$file] = hash_file('sha256', (string)realpath(__DIR__."/..").'/scripts/'.$file);
    ksort($hashes);
    return $hashes;
}
function business_environment(array $ctx, array $cases, array $thresholds): array {
    $publicCases = [];
    foreach ($cases as $case) $publicCases[] = array_intersect_key($case, array_flip(['name','path','method','auth','expect_page_cache'])) + ['definition_sha256'=>hash('sha256', json_encode($case, JSON_THROW_ON_ERROR))];
    return ['started_utc'=>gmdate('c'), 'base_url'=>$ctx['base'], 'scope'=>'Isolated fixture Nginx/PHP-CGI HTML only; closed-loop, no redirects/proxy/retries/subresources.',
        'thresholds'=>$thresholds, 'latency_note'=>'All responses, including failures. Warmup is separate and independently gated. Bench uses exact nearest rank; soak uses conservative 0.1ms histogram bounds.',
        'timing_missing_note'=>'Missing Server-Timing, including MIRROR responses, is counted as missing, never as zero SQL/wait. Only parsed observations enter timing summaries.',
        'database_name'=>$ctx['fixture']['database']['name'], 'fixture_counts'=>$ctx['fixture']['counts'] ?? [], 'fixture_source_signature'=>$ctx['fixture']['source_signature'] ?? null,
        'fixture_refreshed_utc'=>$ctx['fixture']['refreshed_at'] ?? null, 'runtime_processes'=>$ctx['registry'], 'process_preflight'=>$ctx['identities'],
        'runtimeenv'=>array_intersect_key($ctx['runtimeenv'], array_flip(['LITEBBS_HTML_MIRROR_TTL','LITEBBS_TIMING_HEADERS','LITEBBS_DB_PERSISTENT','LITEBBS_DB_CONNECT_TIMEOUT','LITEBBS_REDIS_HOST','LITEBBS_ALLOW_TRUSTED_PLUGINS'])),
        'php_client'=>PHP_VERSION, 'os'=>PHP_OS_FAMILY, 'extensions'=>get_loaded_extensions(), 'curl'=>curl_version()['version'], 'memory_limit'=>ini_get('memory_limit'),
        'response_limits'=>['body_bytes'=>$ctx['max_body_bytes'] ?? 8 * 1024 * 1024, 'header_bytes'=>65536],
        'cases'=>$publicCases, 'hashes_before'=>business_hashes(), 'secrets'=>'No credentials, cookies, CSRF, response bodies or custom request bodies/headers are written to results.'];
}
function business_handle(array $ctx, array $case, string $cookie, $handle = null): array {
    $handle ??= curl_init();
    curl_reset($handle);
    $capture = (object)['headers'=>[], 'body'=>'', 'header_bytes'=>0];
    $bodyLimit = $ctx['max_body_bytes'] ?? 8 * 1024 * 1024;
    $headers = array_merge(['Accept: text/html', 'Expect:'], $case['headers'] ?? []);
    if ($case['auth']) $headers[] = 'Cookie: '.$cookie;
    curl_setopt_array($handle, [CURLOPT_URL=>$ctx['base'].$case['path'], CURLOPT_USERAGENT=>$ctx['user_agent'], CURLOPT_HTTPHEADER=>$headers, CURLOPT_PROXY=>'',
        CURLOPT_FOLLOWLOCATION=>false, CURLOPT_TIMEOUT_MS=>$ctx['timeout'], CURLOPT_CONNECTTIMEOUT_MS=>min(2000, $ctx['timeout']), CURLOPT_HTTP_VERSION=>CURL_HTTP_VERSION_1_1, CURLOPT_ENCODING=>'', CURLOPT_NOSIGNAL=>true,
        CURLOPT_HEADERFUNCTION=>static function ($handle, string $line) use ($capture): int {
            $capture->header_bytes += strlen($line);
            if ($capture->header_bytes > 65536) return 0;
            if (str_starts_with($line, 'HTTP/')) $capture->headers = [];
            elseif (($colon = strpos($line, ':')) !== false) $capture->headers[strtolower(substr($line, 0, $colon))][] = trim(substr($line, $colon + 1));
            return strlen($line);
        }, CURLOPT_WRITEFUNCTION=>static function ($handle, string $chunk) use ($capture, $bodyLimit): int {
            if (strlen($capture->body) + strlen($chunk) > $bodyLimit) return 0;
            $capture->body .= $chunk;
            return strlen($chunk);
        }]);
    if ($case['method'] === 'POST') curl_setopt_array($handle, [CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>(string)($case['body'] ?? '')]);
    return [$handle, $capture];
}
function business_validate(array $case, object $capture, int $status, int $curlCode, string $mirror): array {
    $header = static fn(string $name): string => implode(', ', $capture->headers[$name] ?? []);
    $pageCache = $header('x-litebbs-page-cache');
    $cacheControl = strtolower($header('cache-control'));
    $failures = [];
    if ($curlCode !== CURLE_OK) $failures[] = 'curl:'.$curlCode;
    if ($status !== 200) $failures[] = 'status:'.$status;
    if (!str_contains(strtolower($header('content-type')), 'text/html')) $failures[] = 'not_html_content_type';
    if (stripos($capture->body, '<html') === false || stripos($capture->body, '</html>') === false) $failures[] = 'not_complete_html';
    foreach ($case['expect'] as $index=>$marker) if (!str_contains($capture->body, $marker)) $failures[] = 'missing_marker:'.$index;
    if ($header('x-performance-audit') !== 'nginx-php-cgi-no-edge-cache') $failures[] = 'not_audit_nginx';
    if (preg_match('/(?:HIT|STALE|UPDATING)/i', $header('x-litebbs-cache'))) $failures[] = 'unexpected_edge_cache';
    if ($case['auth']) {
        if (!str_contains($capture->body, 'action="/logout"')) $failures[] = 'not_signed_in';
        if ($pageCache !== ($case['expect_page_cache'] ?? 'BYPASS; reason=session')) $failures[] = 'session_not_bypassing_public_cache';
        if (!str_contains($cacheControl, 'private') || !str_contains($cacheControl, 'no-store') || str_contains($cacheControl, 'public')) $failures[] = 'session_cache_control';
    } else {
        if (!in_array($pageCache, ['HIT','MISS','REVALIDATED','MIRROR'], true)) $failures[] = 'unexpected_public_page_cache';
        if (!str_contains($cacheControl, 'public') || str_contains($cacheControl, 'private') || !preg_match('/(?:^|[,\s])Cookie(?:$|[,\s])/i', $header('vary'))) $failures[] = 'public_cache_control';
        if (str_contains($capture->body, 'action="/logout"') || preg_match('/(?:^|,\s*)(?:lbbs|__Host-lbbs)=/i', $header('set-cookie'))) $failures[] = 'anonymous_session_leak';
    }
    if ($mirror === 'off' && $pageCache === 'MIRROR') $failures[] = 'mirror_not_disabled';
    if ($pageCache !== 'MIRROR' && !preg_match('/(?:^|,\s*)db;dur=[\d.]+;desc="\d+ queries"/', $header('server-timing'))) $failures[] = 'missing_sql_timing';
    if ($pageCache !== 'MIRROR' && !preg_match('/(?:^|,\s*)cachewait;dur=[\d.]+/', $header('server-timing'))) $failures[] = 'missing_wait_timing';
    return $failures;
}
function business_sample(array $ctx, array $case, $handle, object $capture, int $curlCode): array {
    $info = curl_getinfo($handle);
    $pageCache = implode(', ', $capture->headers['x-litebbs-page-cache'] ?? []);
    $timing = implode(', ', $capture->headers['server-timing'] ?? []);
    $parsed = [];
    foreach (['php','app','dispatch','db','connect','cachewait'] as $metric) if (preg_match('/(?:^|,\s*)'.$metric.';dur=(\d+(?:\.\d+)?)/', $timing, $match)) $parsed[$metric] = (float)$match[1];
    if (preg_match('/(?:^|,\s*)db;dur=[\d.]+;desc="(\d+) queries"/', $timing, $match)) $parsed['sql_queries'] = (int)$match[1];
    return ['status'=>(int)$info['http_code'], 'curl_result'=>$curlCode, 'total_ms'=>(float)$info['total_time'] * 1000, 'ttfb_ms'=>(float)$info['starttransfer_time'] * 1000,
        'page_cache'=>in_array($pageCache, ['HIT','MISS','REVALIDATED','MIRROR','BUSY','BYPASS; reason=session',''], true) ? $pageCache : '(unexpected)',
        'timing'=>$parsed, 'server_timing_present'=>$timing !== '', 'edge_cache_present'=>isset($capture->headers['x-litebbs-cache']),
        'reasons'=>business_validate($case, $capture, (int)$info['http_code'], $curlCode, $ctx['mirror']), 'bytes'=>strlen($capture->body), 'body_sha256'=>hash('sha256', $capture->body)];
}
function business_login(array $ctx, array $options, string $failures): array {
    $sessionFile = audit_path('cache/performance-audit/runtime-web/load-session.json');
    $cookie = '';
    if (!isset($options['fresh-login']) && is_file($sessionFile)) {
        $saved = json_decode((string)file_get_contents($sessionFile), true, 16, JSON_THROW_ON_ERROR);
        if (($saved['user_agent'] ?? '') !== $ctx['user_agent'] || !preg_match('/^(?:lbbs|__Host-lbbs)=[A-Za-z0-9,-]{1,128}$/D', (string)($saved['cookie'] ?? ''))) throw new RuntimeException('Owned saved session invalid; explicitly use --fresh-login to replace it.');
        $cookie = $saved['cookie'];
    }
    $newLogin = $cookie === '';
    if ($newLogin) {
        $account = $ctx['fixture']['accounts'][1] ?? [];
        if (($account['username'] ?? '') !== 'audit_user_2' || empty($account['password'])) throw new RuntimeException('Fixture account 2 missing.');
        $loginCase = ['path'=>'/login', 'auth'=>false, 'method'=>'GET'];
        [$handle, $capture] = business_handle($ctx, $loginCase, '');
        curl_setopt($handle, CURLOPT_COOKIEFILE, '');
        try {
            curl_exec($handle);
            if (curl_errno($handle) !== 0 || curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200 || ($capture->headers['x-performance-audit'][0] ?? '') !== 'nginx-php-cgi-no-edge-cache' || !preg_match('/name="csrf"\s+value="([a-f0-9]+)"/', $capture->body, $csrf)) {
                audit_event($failures, ['phase'=>'login', 'step'=>'GET', 'status'=>curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'curl_result'=>curl_errno($handle), 'body_sha256'=>hash('sha256', $capture->body)]);
                throw new RuntimeException('Real GET /login failed or CSRF missing.');
            }
            $origin = rtrim((string)$ctx['fixture']['base_url'], '/');
            if (!preg_match('~^http://127\.0\.0\.1:[0-9]{4,5}$~D', $origin)) throw new RuntimeException('Fixture login Origin is not loopback.');
            $capture->headers = []; $capture->body = ''; $capture->header_bytes = 0;
            curl_setopt_array($handle, [CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>http_build_query(['account'=>$account['username'], 'password'=>$account['password'], 'csrf'=>$csrf[1]]), CURLOPT_HTTPHEADER=>['Origin: '.$origin, 'Referer: '.$origin.'/login']]);
            curl_exec($handle);
            if (curl_errno($handle) !== 0 || curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 303 || ($capture->headers['x-performance-audit'][0] ?? '') !== 'nginx-php-cgi-no-edge-cache') {
                audit_event($failures, ['phase'=>'login', 'step'=>'POST', 'status'=>curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'curl_result'=>curl_errno($handle), 'body_sha256'=>hash('sha256', $capture->body)]);
                throw new RuntimeException('Real POST /login failed; check fixture Origin or login rate limit. No retry.');
            }
            foreach (curl_getinfo($handle, CURLINFO_COOKIELIST) as $line) {
                $parts = explode("\t", $line);
                if (count($parts) === 7 && in_array($parts[5], ['lbbs','__Host-lbbs'], true)) $cookie = $parts[5].'='.$parts[6];
            }
            if (!preg_match('/^(?:lbbs|__Host-lbbs)=[A-Za-z0-9,-]{1,128}$/D', $cookie)) throw new RuntimeException('Real login did not issue a valid session cookie.');
        } finally { curl_close($handle); }
    }
    $me = business_cases()[7];
    [$handle, $capture] = business_handle($ctx, $me, $cookie);
    try { curl_exec($handle); $sample = business_sample($ctx, $me, $handle, $capture, curl_errno($handle)); }
    finally { curl_close($handle); }
    if ($sample['reasons'] !== []) {
        audit_event($failures, ['phase'=>'login', 'step'=>'GET /me'] + $sample);
        throw new RuntimeException('Real /me session validation failed. No session scanning or refresh retry.');
    }
    if ($newLogin) {
        write_json($sessionFile, ['cookie'=>$cookie, 'user_agent'=>$ctx['user_agent'], 'account'=>'audit_user_2', 'validated_utc'=>gmdate('c')]);
        @chmod($sessionFile, 0600);
    }
    return [$cookie, ['new_login'=>$newLogin, 'session_source'=>$newLogin ? 'real GET/POST /login' : 'owned saved real-login session', 'verified_by'=>'HTTP GET /me, full body/cache assertions', 'probe_total_ms'=>$sample['total_ms'], 'cookie_redacted'=>true]];
}

// Soak histograms have fixed memory; an overflow quantile uses the true maximum.
function business_distribution(bool $bounded): array {
    return $bounded ? ['bins'=>str_repeat("\0", 400004), 'count'=>0, 'sum'=>0.0, 'min'=>INF, 'max'=>0.0, 'overflow_count'=>0] : ['values'=>[]];
}
function business_observe(array &$distribution, float $value): void {
    if (isset($distribution['values'])) { $distribution['values'][] = $value; return; }
    $distribution['count']++; $distribution['sum'] += $value;
    $distribution['min'] = min($distribution['min'], $value); $distribution['max'] = max($distribution['max'], $value);
    if ($value > 10000) $distribution['overflow_count']++;
    $offset = min(100000, (int)ceil(max(0, $value) * 10)) * 4;
    for ($i = 0; $i < 4; $i++) {
        $byte = ord($distribution['bins'][$offset + $i]) + 1;
        $distribution['bins'][$offset + $i] = chr($byte & 255);
        if ($byte < 256) break;
    }
    if ($byte >= 256) throw new RuntimeException('Histogram uint32 counter overflow.');
}
function business_quantiles(array $distribution): array {
    if (isset($distribution['values'])) return summary($distribution['values']);
    $count = $distribution['count'];
    if ($count === 0) return summary([]) + ['overflow_count'=>0];
    $result = ['count'=>$count, 'min'=>round($distribution['min'], 3), 'mean'=>round($distribution['sum'] / $count, 3), 'max'=>round($distribution['max'], 3), 'overflow_count'=>$distribution['overflow_count']];
    $rank = 0;
    for ($bin = min(100000, (int)ceil($distribution['min'] * 10)); $bin <= min(100000, (int)ceil($distribution['max'] * 10)); $bin++) {
        $rank += unpack('V', $distribution['bins'], $bin * 4)[1];
        foreach (['p50'=>.50, 'p90'=>.90, 'p95'=>.95, 'p99'=>.99] as $name=>$quantile) if (!isset($result[$name]) && $rank >= (int)ceil($count * $quantile)) $result[$name] = $bin === 100000 ? max(10000, $result['max']) : $bin / 10;
    }
    return $result;
}
function business_stats(bool $bounded = false): array {
    $stats = ['requests'=>0, 'errors'=>0, 'http_statuses'=>[], 'curl_results'=>[], 'validation_failure_reasons'=>[],
        'header_distributions'=>['page_cache'=>[], 'server_timing_presence'=>[], 'sql_queries'=>[], 'edge_cache_presence'=>[]], 'server_timing_ms'=>[]];
    foreach (['total_ms','ttfb_ms','valid_total_ms','valid_ttfb_ms'] as $key) $stats[$key] = business_distribution($bounded);
    foreach (['php','app','dispatch','db','connect','cachewait'] as $key) $stats['server_timing_ms'][$key] = business_distribution($bounded);
    return $stats;
}
function business_record(array &$stats, array $sample): void {
    $stats['requests']++;
    if ($sample['reasons'] !== []) $stats['errors']++;
    foreach (['total_ms','ttfb_ms'] as $key) {
        business_observe($stats[$key], $sample[$key]);
        if ($sample['reasons'] === []) business_observe($stats['valid_'.$key], $sample[$key]);
    }
    increment($stats['http_statuses'], (string)$sample['status']); increment($stats['curl_results'], (string)$sample['curl_result']);
    foreach ($sample['reasons'] as $reason) increment($stats['validation_failure_reasons'], $reason);
    increment($stats['header_distributions']['page_cache'], $sample['page_cache'] ?: '(missing)');
    increment($stats['header_distributions']['server_timing_presence'], $sample['server_timing_present'] ? 'present' : 'missing');
    increment($stats['header_distributions']['edge_cache_presence'], $sample['edge_cache_present'] ? 'present' : 'missing');
    increment($stats['header_distributions']['sql_queries'], isset($sample['timing']['sql_queries']) ? (string)$sample['timing']['sql_queries'] : '(missing)');
    foreach (['php','app','dispatch','db','connect','cachewait'] as $key) if (isset($sample['timing'][$key])) business_observe($stats['server_timing_ms'][$key], $sample['timing'][$key]);
}
function business_report(array $stats, float $seconds, array $thresholds, bool $required = true): array {
    foreach (['total_ms','ttfb_ms','valid_total_ms','valid_ttfb_ms'] as $key) $stats[$key] = business_quantiles($stats[$key]);
    foreach ($stats['server_timing_ms'] as &$distribution) $distribution = business_quantiles($distribution);
    unset($distribution);
    $stats['http_statuses'] = (object)$stats['http_statuses']; $stats['curl_results'] = (object)$stats['curl_results'];
    $stats['header_distributions']['sql_queries'] = (object)$stats['header_distributions']['sql_queries'];
    $stats['seconds'] = round($seconds, 6); $stats['requests_per_second'] = round($stats['requests'] / max(.000001, $seconds), 3);
    $stats['error_rate'] = $stats['requests'] > 0 ? $stats['errors'] / $stats['requests'] : null;
    $verdict = business_verdict($stats, $thresholds);
    if (!$required && $stats['requests'] === 0) $verdict = ['correctness_passed'=>true, 'latency_passed'=>null, 'error_rate_passed'=>true, 'passed'=>true];
    return $stats + $verdict;
}
function business_load(array $ctx, array $cases, string $cookie, int $concurrency, int $count, float $duration, callable $receive, ?callable $tick = null): array {
    $multi = curl_multi_init();
    curl_multi_setopt($multi, CURLMOPT_MAX_TOTAL_CONNECTIONS, $concurrency); curl_multi_setopt($multi, CURLMOPT_MAX_HOST_CONNECTIONS, $concurrency);
    $handles = []; $issued = $completed = 0; $started = hrtime(true); $deadline = $started + (int)($duration * 1e9);
    $enqueue = static function ($handle = null) use (&$issued, &$handles, $multi, $ctx, $cases, $cookie): void {
        $case = $cases[$issued % count($cases)];
        [$handle, $capture] = business_handle($ctx, $case, $cookie, $handle);
        $handles[spl_object_id($handle)] = [$handle, $capture, $case, ++$issued];
        if (curl_multi_add_handle($multi, $handle) !== CURLM_OK) throw new RuntimeException('Cannot add load request.');
    };
    try {
        for ($i = 0; $i < ($count > 0 ? min($concurrency, $count) : $concurrency); $i++) $enqueue();
        do {
            if ($tick !== null) $tick((hrtime(true) - $started) / 1e9);
            if (curl_multi_exec($multi, $active) !== CURLM_OK) throw new RuntimeException('curl_multi execution failed.');
            while (($message = curl_multi_info_read($multi)) !== false) {
                $handle = $message['handle'];
                [, $capture, $case, $sequence] = $handles[spl_object_id($handle)];
                $sample = business_sample($ctx, $case, $handle, $capture, $message['result']);
                curl_multi_remove_handle($multi, $handle); unset($handles[spl_object_id($handle)]); $completed++;
                $receive($case, $sample, $sequence, (hrtime(true) - $started) / 1e9);
                if ($count > 0 ? $issued < $count : hrtime(true) < $deadline) $enqueue($handle); else curl_close($handle);
            }
            if ($handles && curl_multi_select($multi, .02) === -1) usleep(1000);
        } while ($handles);
        return ['issued'=>$issued, 'completed'=>$completed, 'seconds'=>(hrtime(true) - $started) / 1e9];
    } catch (Throwable $error) {
        foreach ($handles as [$handle, $capture, $case, $sequence]) $receive($case, business_sample($ctx, $case, $handle, $capture, CURLE_ABORTED_BY_CALLBACK), $sequence, (hrtime(true) - $started) / 1e9);
        throw $error;
    } finally {
        foreach ($handles as [$handle]) { curl_multi_remove_handle($multi, $handle); curl_close($handle); }
        curl_multi_close($multi);
    }
}
function business_output(array $options, string $parent, string $suffix): string {
    $label = (string)($options['label'] ?? gmdate('Ymd-His').'-'.$suffix.'-'.bin2hex(random_bytes(3)));
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,79}$/D', $label) || str_contains($label, '..')) throw new InvalidArgumentException('Invalid label.');
    audit_path($parent, true);
    $path = audit_path($parent.'/'.$label);
    if (file_exists($path) || !mkdir($path, 0700)) throw new RuntimeException('Run exists or cannot be created.');
    return $path;
}
function business_self_test(): void {
    $check = static function (bool $ok): void { if (!$ok) throw new RuntimeException('Offline business self-test failed.'); };
    $thresholds = business_thresholds(['enforce-latency'=>false]);
    $check(business_verdict(['requests'=>100,'errors'=>0,'total_ms'=>['p95'=>20,'p99'=>40]], $thresholds)['passed']);
    $check(!business_verdict(['requests'=>100,'errors'=>0,'total_ms'=>['p95'=>20.001,'p99'=>40]], $thresholds)['passed']);
    $check(!business_verdict(['requests'=>1,'errors'=>1,'total_ms'=>['p95'=>1,'p99'=>1]], $thresholds)['passed']);
    $tolerant = business_verdict(['requests'=>1000,'errors'=>1,'total_ms'=>['p95'=>1,'p99'=>1]], business_thresholds(['max-error-rate'=>.001]));
    $check($tolerant['passed'] && !$tolerant['correctness_passed'] && $tolerant['latency_passed'] === null);
    $distribution = business_distribution(true);
    foreach ([.01, 20.01, 10001.0] as $value) business_observe($distribution, $value);
    $report = business_quantiles($distribution);
    $check($report['count'] === 3 && $report['p50'] === 20.1 && $report['p99'] === 10001.0 && $report['overflow_count'] === 1);
    $case = business_cases()[0];
    $capture = (object)['body'=>'<html>LiteBBS Performance Audit Audit Topic </html>', 'headers'=>['content-type'=>['text/html'], 'x-performance-audit'=>['nginx-php-cgi-no-edge-cache'], 'x-litebbs-page-cache'=>['HIT'], 'cache-control'=>['public, max-age=30'], 'vary'=>['Cookie'], 'server-timing'=>['db;dur=0;desc="0 queries", cachewait;dur=0']]];
    $check(business_validate($case, $capture, 200, 0, 'off') === []);
    $capture->headers['server-timing'][0] .= ', php;dur=5.1, app;dur=0, dispatch;dur=1.2';
    $handle = curl_init();
    try { $sample = business_sample(['mirror'=>'off'], $case, $handle, $capture, CURLE_OK); }
    finally { curl_close($handle); }
    foreach ([false, true] as $bounded) {
        $stats = business_stats($bounded);
        business_record($stats, $sample);
        $report = business_report($stats, 1, $thresholds);
        foreach (['php'=>5.1, 'app'=>0.0, 'dispatch'=>1.2] as $metric=>$expected) {
            $check($report['server_timing_ms'][$metric]['count'] === 1 && $report['server_timing_ms'][$metric]['mean'] === $expected);
        }
        $check($report['server_timing_ms']['connect']['count'] === 0);
    }
    $capture->body .= 'action="/logout"';
    $check(in_array('anonymous_session_leak', business_validate($case, $capture, 200, 0, 'off'), true));
    $check(business_options(['p95-ms:'], ['--p95-ms=20']) === ['p95-ms'=>'20']);
    foreach ([['--p95-ms'], ['--p95-ms='], ['--p95-mss=20'], ['--p95-ms=20','--p95-ms=30']] as $arguments) {
        $rejected = false;
        try { business_options(['p95-ms:'], $arguments); } catch (InvalidArgumentException) { $rejected = true; }
        $check($rejected);
    }
    foreach (['../database/config.php','cache/performance-audit/../config.php','C:/database/config.php'] as $input) {
        $rejected = false;
        try { audit_path($input); } catch (RuntimeException) { $rejected = true; }
        $check($rejected);
    }
    $check(business_report(business_stats(), 0, $thresholds, false)['passed']);
    $check(!business_report(business_stats(), 0, $thresholds, true)['passed']);
    // Cancel before the first multi_exec: exercise ten slots without any traffic.
    $received = 0; $cancelled = false; $cases = business_cases();
    try {
        business_load(['base'=>'http://127.0.0.1:18988','user_agent'=>'Offline-Self-Test','timeout'=>100,'mirror'=>'off'], $cases, 'lbbs=offline', 10, 20, 0,
            static function (array $case, array $sample, int $sequence) use (&$received, $cases, $check): void {
                $check($case['name'] === $cases[($sequence - 1) % count($cases)]['name'] && $sample['curl_result'] === CURLE_ABORTED_BY_CALLBACK && $sample['reasons'] !== []);
                $received++;
            }, static function (): void { throw new RuntimeException('Offline cancellation'); });
    } catch (RuntimeException $error) { $cancelled = $error->getMessage() === 'Offline cancellation'; }
    $check($cancelled && $received === 10);
    echo "Offline business self-test passed; no HTTP, PDO, process monitoring or writes.\n";
}

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) return;
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
try { $options = business_options(['help','self-test','compact','base-url:','requests:','concurrency:','warmup:','timeout-ms:','label:','suite:','fixture:','cases:','cache-state:','expect-mirror:','fresh-login','enforce-latency','p95-ms:','p99-ms:','max-error-rate:']); }
catch (InvalidArgumentException $error) { fwrite(STDERR, $error->getMessage()."\n"); exit(1); }
if (isset($options['help'])) {
    echo <<<'HELP'
Usage (project root): php -n -d extension_dir=cache/performance-audit/php/ext -d extension=curl scripts/bench-business.php [options]
  --requests=500 --concurrency=6 --warmup=6 --timeout-ms=10000
  --base-url=http://127.0.0.1:PORT  Must match runtime-web/processes.json, isolated site only.
  --enforce-latency               Enforce P95 <=20ms AND P99 <=40ms total HTTP duration.
  --p95-ms=20 --p99-ms=40         Either explicit option also enables latency enforcement.
                                  If host security software blocks PHP from starting the
                                  monitor script, tasklist + kernel32 start ticks + netstat
                                  verify the same invariants (requires -d extension=ffi
                                  -d ffi.enable=1); run.json records the method.
  --max-error-rate=0              Fraction 0..1, inclusive, separately per path AND warmup.
                                  Default zero. Explicit tolerance can pass with correctness_passed=false.
  --cache-state=warm|cold|unspecified  Label only; cold requires --warmup=0. No cache deletion.
  --expect-mirror=any|on|off --label=unique-name --fresh-login
  --cases=home,category,topic,pagination,auth-home,auth-topic,auth-pagination,auth-me
  --suite=cache/performance-audit/.../suite.json  Optional cases; no custom secret headers in results.
  --fixture=cache/performance-audit/runtime-db/fixture.json  Only this owned manifest is accepted.
  --compact                      Keep per-path briefs; omit paths from final console JSON only.
                                  Full results.json and per-path files are always retained.
  --self-test                    Offline assertions, no traffic or writes.
Without latency options, latency_passed=null and passed preserves correctness-only behavior.
Every response, including failures, enters latency statistics. Warmup is independent, retained,
and gated by the same explicit thresholds; it never dilutes measured error rates/percentiles.
All failed samples go to failures.jsonl, with hashes, never bodies/cookies/credentials.
Signed-in body/cache semantics and anonymous cache/session isolation are checked on every response.
run.json records source/config hashes and non-secret environment. No fixture refresh/server lifecycle.
Exit 0=all requested gates and source/config stability passed; 1=failed/incomplete/setup error.
HELP;
    echo "\n"; exit(0);
}
$output = null; $results = ['passed'=>false, 'correctness_passed'=>false, 'latency_passed'=>null, 'paths'=>[]];
try {
    if (isset($options['self-test'])) { business_self_test(); exit(0); }
    if (!extension_loaded('curl')) throw new RuntimeException('ext-curl required.');
    $thresholds = business_thresholds($options);
    $requests = numeric_option($options, 'requests', 500, 1, 1000000); $concurrency = numeric_option($options, 'concurrency', 6, 1, 256);
    $cacheState = (string)($options['cache-state'] ?? 'unspecified');
    if (!in_array($cacheState, ['warm','cold','unspecified'], true)) throw new InvalidArgumentException('Invalid --cache-state.');
    $warmup = numeric_option($options, 'warmup', $cacheState === 'cold' ? 0 : $concurrency, 0, 10000);
    if ($cacheState === 'cold' && $warmup !== 0) throw new InvalidArgumentException('Cold measurement requires --warmup=0.');
    $cases = business_cases($options); $ctx = business_context($options);
    $output = business_output($options, 'cache/performance-audit/http-business', 'c'.$concurrency.'-n'.$requests);
    ini_set('error_log', $output.'/php-error.log');
    $environment = business_environment($ctx, $cases, $thresholds) + ['requests_per_path'=>$requests, 'concurrency'=>$concurrency, 'warmup_per_path'=>$warmup, 'cache_state'=>$cacheState, 'expect_mirror'=>$ctx['mirror'], 'timeout_ms'=>$ctx['timeout']];
    if (isset($options['suite'])) $environment['suite_sha256'] = hash_file('sha256', local_input((string)$options['suite']));
    write_json($output.'/run.json', $environment);
    $cookie = '';
    if (array_filter($cases, static fn(array $case): bool => $case['auth'])) [$cookie, $results['http_login']] = business_login($ctx, $options, $output.'/failures.jsonl');
    $results['thresholds'] = $thresholds; $allPassed = $correct = $latency = true;
    foreach ($cases as $case) {
        $reports = []; $firstWave = [];
        foreach (['warmup'=>$warmup, 'measured'=>$requests] as $phase=>$target) {
            $stats = business_stats(); $phaseStart = hrtime(true);
            if ($target > 0) business_load($ctx, [$case], $cookie, $concurrency, $target, 0, static function (array $case, array $sample, int $sequence) use (&$stats, &$firstWave, $phase, $output, $concurrency): void {
                business_record($stats, $sample);
                if ($phase === 'measured' && $sequence <= $concurrency) $firstWave[] = ['sequence'=>$sequence] + $sample;
                if ($sample['reasons'] !== []) audit_event($output.'/failures.jsonl', ['time_utc'=>gmdate('c'), 'phase'=>$phase, 'case'=>$case['name'], 'sequence'=>$sequence] + $sample);
            });
            $reports[$phase] = business_report($stats, (hrtime(true) - $phaseStart) / 1e9, $thresholds, $target > 0);
        }
        $pathResult = ['name'=>$case['name'], 'path'=>$case['path'], 'method'=>$case['method'], 'authenticated'=>$case['auth'], 'concurrency'=>$concurrency] + $reports['measured'];
        $pathResult['warmup'] = $reports['warmup']; $pathResult['first_wave'] = $firstWave;
        $mirrorPassed = $ctx['mirror'] !== 'on' || $case['auth'] || str_contains($case['path'], '?') || isset($pathResult['header_distributions']['page_cache']['MIRROR']);
        $pathResult['mirror_passed'] = $mirrorPassed;
        $pathResult['correctness_passed'] = $pathResult['correctness_passed'] && $reports['warmup']['correctness_passed'] && $mirrorPassed;
        $pathResult['latency_passed'] = !$thresholds['latency_enforced'] ? null : $pathResult['latency_passed'] && $reports['warmup']['latency_passed'] !== false;
        $pathResult['error_rate_passed'] = $pathResult['error_rate_passed'] && $reports['warmup']['error_rate_passed'];
        $pathResult['passed'] = $pathResult['passed'] && $reports['warmup']['passed'] && $mirrorPassed;
        $allPassed = $allPassed && $pathResult['passed']; $correct = $correct && $pathResult['correctness_passed']; $latency = $latency && $pathResult['latency_passed'] !== false;
        write_json($output.'/'.$case['name'].'.json', $pathResult);
        $results['paths'][] = ['json'=>$case['name'].'.json','warmup_errors'=>$reports['warmup']['errors']] + array_intersect_key($pathResult, array_flip(['name','path','authenticated','passed','correctness_passed','latency_passed','error_rate_passed','errors','error_rate','total_ms','ttfb_ms','warmup']));
        write_json($output.'/results.json', $results);
        fwrite(STDERR, $case['name'].': '.($pathResult['passed'] ? 'PASS' : 'FAIL').' p90='.$pathResult['total_ms']['p90'].'ms p95='.$pathResult['total_ms']['p95'].'ms p99='.$pathResult['total_ms']['p99'].'ms errors='.$pathResult['errors'].'/'.$requests.' warmup_errors='.$pathResult['warmup']['errors']."\n");
    }
    $environment['hashes_after'] = business_hashes(); $environment['source_config_stable'] = $environment['hashes_before'] === $environment['hashes_after'];
    if (isset($options['suite'])) $environment['source_config_stable'] = $environment['source_config_stable'] && $environment['suite_sha256'] === hash_file('sha256', local_input((string)$options['suite']));
    business_process_check();
    $environment['finished_utc'] = gmdate('c');
    $results['correctness_passed'] = $correct; $results['latency_passed'] = $thresholds['latency_enforced'] ? $latency : null;
    $results['error_rate_passed'] = !in_array(false, array_column($results['paths'], 'error_rate_passed'), true);
    $results['passed'] = $allPassed && $environment['source_config_stable']; $results['source_stable'] = $environment['source_config_stable'];
    write_json($output.'/run.json', $environment);
} catch (Throwable $error) {
    $results['passed'] = false;
    $results['failure'] = business_failure($error);
    if (isset($stats, $thresholds, $phaseStart)) $results['incomplete_phase'] = ['case'=>$case['name'], 'phase'=>$phase] + business_report($stats, (hrtime(true) - $phaseStart) / 1e9, $thresholds);
    fwrite(STDERR, $results['failure']."\n");
}
$results['output_directory'] = $output;
if ($output !== null) write_json($output.'/results.json', $results);
$console = $results;
if (isset($options['compact'])) unset($console['paths']);
echo json_encode($console, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n";
exit($results['passed'] ? 0 : 1);
