param(
    [int[]]$ProcessIds = @(),
    [ValidateRange(0, 2147483647)][int]$GeneratorId = 0,
    [ValidateRange(1, 90000)][int]$DurationSeconds = 60,
    [ValidateRange(100, 60000)][int]$IntervalMilliseconds = 1000,
    [ValidateRange(1, 3600)][int]$WindowSeconds = 60,
    [ValidateRange(2, 30)][int]$TrendWindows = 3,
    [ValidateRange(0, 1048576)][double]$MaxRssGrowthMB = 64,
    [ValidateRange(0, 1048576)][double]$MaxPrivateGrowthMB = 32,
    [ValidateRange(0, 65536)][double]$MaxThreadGrowth = 2,
    [ValidateRange(0, 1048576)][double]$MaxHandleGrowth = 128,
    [ValidateRange(0, 1024)][double]$MaxCpuGrowthCores = 0.25,
    [string]$Output = '',
    [switch]$Append,
    [switch]$CheckOnly,
    [switch]$SelfTest,
    [switch]$Help
)
$ErrorActionPreference = 'Stop'
$culture = [Globalization.CultureInfo]::InvariantCulture
$project = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..'))
$audit = Join-Path $project 'cache\performance-audit'

function Test-SustainedGrowth($Baseline, [object[]]$Tail, $Limits, [int]$Required) {
    if ($Tail.Count -lt $Required) { return }
    foreach ($key in $Limits.Keys) {
        $exceeded = @($Tail | Where-Object { [double]$_[$key] - [double]$Baseline[$key] -gt [double]$Limits[$key] })
        if ($exceeded.Count -eq $Required) { $key }
    }
}
function Get-SamplingSlot([double]$Elapsed, [double]$Next, [double]$Interval) {
    $late = [Math]::Max(0.0, $Elapsed - $Next)
    $missed = if ($late -gt $Interval) { [long][Math]::Floor($late / $Interval) } else { 0 }
    return @{lateness=$late;missed=$missed;next=($Next + ($missed + 1) * $Interval)}
}
function Get-StabilityVerdict([bool]$Violation, [bool]$Telemetry, [bool]$Enough) {
    if ($Violation) { return $false }
    if ($Telemetry -and $Enough) { return $true }
    return $null
}
if ($Help) {
    @'
Usage: powershell.exe -NoProfile -File scripts/monitor-performance.ps1 [options]
  -CheckOnly                     Validate registry, isolated site, PID/start time, roles and listeners; no writes.
  -SelfTest                      Offline growth assertions only; no process reads/writes.
  -ProcessIds @(...)              Optional registered subset. Default: all web workers plus fixture MariaDB.
  -GeneratorId PID               Also track the explicitly supplied PHP CLI generator.
  -DurationSeconds 1800 -IntervalMilliseconds 1000 -WindowSeconds 60 -TrendWindows 3
  -Output cache/performance-audit/http-business/unique.csv
                                  Or process.csv inside an existing soak/data/<unique>/ directory.
  -MaxRssGrowthMB 64 -MaxPrivateGrowthMB 32 -MaxThreadGrowth 2 -MaxHandleGrowth 128 -MaxCpuGrowthCores 0.25
  -Append                        Append matching CSV schema; sidecars describe only this new segment.
CSV contains cumulative CPU AND interval delta/span/rate; one core=100%, machine percent is separate.
Sidecars: <stem>.windows.jsonl, <stem>.json. Growth compares full-window means to the first full window.
Exceeding any allowed increment in ALL of the last TrendWindows full windows is a sticky failure.
At least TrendWindows+1 full windows are required; shorter observations give stability_passed=null.
Missing/reused/dead PIDs, late samples and counter failures fail telemetry. PIDs are never replaced.
Late samples record missed_intervals/gap_events/max_lateness_seconds and continue without catch-up bursts.
Incomplete telemetry gives stability_passed=null unless observed growth violations require false.
Optional <stem>.stop ends monitoring; intended for the owning soak generator after its drain.
No executable paths/modules/process files are read; no server or database settings are changed.
'@
    return
}
if ($SelfTest) {
    $baseline = @{ private_bytes = 100; cpu_rate_cores = 0.5 }
    $limits = @{ private_bytes = 10; cpu_rate_cores = 0.25 }
    $bad = @(@{private_bytes=111;cpu_rate_cores=0.8}, @{private_bytes=112;cpu_rate_cores=0.8}, @{private_bytes=113;cpu_rate_cores=0.8})
    if (@(Test-SustainedGrowth $baseline $bad $limits 3).Count -ne 2) { throw 'Sustained growth self-test failed.' }
    $bad[1].private_bytes = 110
    if ((@(Test-SustainedGrowth $baseline $bad $limits 3) -join ',') -ne 'cpu_rate_cores') { throw 'Inclusive boundary self-test failed.' }
    if (@(Test-SustainedGrowth $baseline @($bad[0]) $limits 3).Count -ne 0) { throw 'Short observation self-test failed.' }
    $slot = Get-SamplingSlot 3.4 1.0 1.0
    if ($slot.missed -ne 2 -or $slot.next -ne 4 -or [Math]::Abs($slot.lateness - 2.4) -gt 0.000001) { throw 'Missed-slot scheduling self-test failed.' }
    if ((Get-SamplingSlot 4.0 $slot.next 1.0).missed -ne 0 -or (Get-SamplingSlot 2.0 1.0 1.0).missed -ne 0) { throw 'Sampling boundary self-test failed.' }
    if ($null -ne (Get-StabilityVerdict $false $false $true) -or (Get-StabilityVerdict $true $false $true) -ne $false -or (Get-StabilityVerdict $false $true $true) -ne $true) { throw 'Telemetry/stability self-test failed.' }
    'Offline monitor self-test passed; no process reads or writes.'
    return
}
function Assert-AuditPath([string]$Path) {
    if (-not [IO.Path]::IsPathRooted($Path)) { $Path = Join-Path $project $Path }
    $full = [IO.Path]::GetFullPath($Path)
    if (-not $full.StartsWith($audit + '\', [StringComparison]::OrdinalIgnoreCase)) { throw 'Only owned performance-audit paths are allowed.' }
    $current = $full
    while ($current.Length -gt $project.Length) {
        if ((Test-Path -LiteralPath $current) -and (([IO.File]::GetAttributes($current) -band [IO.FileAttributes]::ReparsePoint) -ne 0)) { throw 'Audit path cannot contain links.' }
        $current = [IO.Path]::GetDirectoryName($current)
    }
    return $full
}
function Save-Json([string]$Path, $Value) {
    [IO.File]::WriteAllText($Path, ($Value | ConvertTo-Json -Depth 12) + "`n", (New-Object Text.UTF8Encoding($false)))
}
function Format-Number([double]$Value) { $Value.ToString('F6', $culture) }

$registry = [IO.File]::ReadAllText((Assert-AuditPath 'cache/performance-audit/runtime-web/processes.json'), [Text.Encoding]::UTF8) | ConvertFrom-Json
$site = Assert-AuditPath 'cache/performance-audit/site'
if (-not $registry.document_root -or [IO.Path]::GetFullPath([string]$registry.document_root) -ne $site) { throw 'Registered document root must be the isolated audit site.' }
$entries = @($registry.processes)
$workers = @($entries | Where-Object role -eq 'php-cgi')
if ($workers.Count -lt 4 -or $workers.Count -gt 8 -or @($entries | Where-Object role -eq 'nginx').Count -ne 1 -or $entries.Count -ne $workers.Count + 1) { throw 'Expected the registered fixed Nginx/PHP-CGI pool.' }
$db = [IO.File]::ReadAllText((Assert-AuditPath 'cache/performance-audit/runtime-db/process.json'), [Text.Encoding]::UTF8) | ConvertFrom-Json
if ($db.endpoint -ne '127.0.0.1:13387') { throw 'Only the owned fixture database listener is allowed.' }
$entries += [pscustomobject]@{pid=[int]$db.pid; role='mariadbd'; port=13387; start_ticks=([DateTime]::Parse([string]$db.started_at, $culture).ToUniversalTime().Ticks.ToString())}
if ($GeneratorId -gt 0) { $entries += [pscustomobject]@{pid=$GeneratorId;role='load-generator';port=0;start_ticks=''} }
$registeredPorts = @($entries | Where-Object { [int]$_.port -gt 0 } | ForEach-Object { [int]$_.port } | Sort-Object -Unique)
$ownedListeners = @(Get-NetTCPConnection -State Listen -LocalPort $registeredPorts -ErrorAction Stop)
$identities = @(); $seen = @{}
foreach ($entry in $entries) {
    $processId = [int]$entry.pid
    if ($processId -le 0 -or $seen.ContainsKey($processId)) { throw 'Invalid/duplicate registered PID.' }
    $seen[$processId] = $true
    if ($entry.role -eq 'php-cgi' -and ([int]$entry.port -lt 19000 -or [int]$entry.port -gt 19007)) { throw 'Unexpected CGI listener.' }
    if ($entry.role -eq 'nginx' -and [int]$entry.port -ne [int]$registry.nginx_port) { throw 'Nginx port mismatch.' }
    $process = Get-Process -Id $processId -ErrorAction Stop
    try {
        $ticks = $process.StartTime.ToUniversalTime().Ticks.ToString()
        $name = if ($entry.role -eq 'load-generator') { 'php' } else { [string]$entry.role }
        if ($process.ProcessName -ne $name -or ($entry.start_ticks -and [string]$entry.start_ticks -ne $ticks)) { throw 'Registered PID/start identity/role changed.' }
        if ([int]$entry.port -gt 0) {
            $listeners = @($ownedListeners | Where-Object { [int]$_.LocalPort -eq [int]$entry.port })
            if ($listeners.Count -eq 0 -or @($listeners | Where-Object { [int]$_.OwningProcess -ne $processId -or $_.LocalAddress -ne '127.0.0.1' }).Count -gt 0) { throw 'Listener does not belong exclusively to the owned loopback PID.' }
        }
        $identities += [ordered]@{pid=$processId;role=[string]$entry.role;port=[int]$entry.port;start_ticks=$ticks}
    } finally { $process.Dispose() }
}
if ($ProcessIds.Count -gt 0) {
    foreach ($processId in $ProcessIds) { if (-not $seen.ContainsKey($processId)) { throw 'Only registered processes or GeneratorId may be monitored.' } }
    $identities = @($identities | Where-Object { $ProcessIds -contains [int]$_.pid -or [int]$_.pid -eq $GeneratorId })
}
if ($CheckOnly) {
    [ordered]@{passed=$true;identities=$identities;logical_processors=[Environment]::ProcessorCount;identity_check='PID plus creation time, role and exclusive loopback listener ownership'} | ConvertTo-Json -Depth 8
    return
}
if ($IntervalMilliseconds -gt $WindowSeconds * 1000) { throw 'Sampling interval cannot exceed the window.' }
$owned = Assert-AuditPath 'cache/performance-audit/http-business'
if (-not (Test-Path -LiteralPath (Split-Path -Parent $owned) -PathType Container)) { throw 'Performance-audit parent missing.' }
if (-not (Test-Path -LiteralPath $owned)) { [void][IO.Directory]::CreateDirectory($owned) }
if ($Output -eq '') { $Output = Join-Path $owned ('process-' + [DateTime]::UtcNow.ToString('yyyyMMdd-HHmmss-fff') + '.csv') }
$Output = Assert-AuditPath $Output
$parent = [IO.Path]::GetDirectoryName($Output)
$soak = Assert-AuditPath 'cache/performance-audit/soak/data'
if ([IO.Path]::GetExtension($Output) -ne '.csv' -or ($parent -ne $owned -and [IO.Path]::GetDirectoryName($parent) -ne $soak) -or -not (Test-Path -LiteralPath $parent -PathType Container)) { throw 'CSV must be directly in http-business or in an existing soak/data/<run>.' }
if ((Test-Path -LiteralPath $Output) -and -not $Append) { throw 'Output exists; choose another filename.' }
$stem = $Output.Substring(0, $Output.Length - 4)
if ($Append) { $stem += '-segment-' + [DateTime]::UtcNow.ToString('yyyyMMdd-HHmmss-fff') }
$summaryPath = Assert-AuditPath ($stem + '.json')
$windowsPath = Assert-AuditPath ($stem + '.windows.jsonl')
$stopPath = Assert-AuditPath ($stem + '.stop')
foreach ($path in @($summaryPath,$windowsPath,$stopPath)) { if (Test-Path -LiteralPath $path) { throw 'Monitor sidecar already exists.' } }
$header = 'time_utc,elapsed_seconds,pid,process_start_ticks,alive,rss_bytes,private_bytes,cpu_seconds,threads,handles,cpu_delta_seconds,cpu_span_seconds,cpu_rate_cores,cpu_percent_one_core,cpu_percent_machine,lateness_seconds'
if ($Append -and (Test-Path -LiteralPath $Output)) {
    $reader = [IO.File]::OpenText($Output)
    try { if ($reader.ReadLine() -ne $header) { throw 'Cannot append a different CSV schema.' } } finally { $reader.Dispose() }
}
$limits = @{rss_bytes=$MaxRssGrowthMB*1MB;private_bytes=$MaxPrivateGrowthMB*1MB;threads=$MaxThreadGrowth;handles=$MaxHandleGrowth;cpu_rate_cores=$MaxCpuGrowthCores}
$states = @{}
foreach ($entry in $identities) { $states[[int]$entry.pid] = @{identity=$entry;cpu=$null;time=$null;baseline=$null;tail=@();violations=@();samples=0} }
$metadata = [ordered]@{state='starting';passed=$false;telemetry_passed=$false;stability_passed=$null;started_utc=[DateTime]::UtcNow.ToString('o');csv=$Output;windows_jsonl=$windowsPath;identities=$identities;duration_seconds=$DurationSeconds;interval_milliseconds=$IntervalMilliseconds;window_seconds=$WindowSeconds;trend_windows=$TrendWindows;allowed_growth=$limits;growth_rule='All last N full-window means exceed first full-window mean plus allowance; violations are sticky.';cpu='delta CPU seconds / monotonic elapsed span; 1 core=100%; machine percent divides by logical processors';logical_processors=[Environment]::ProcessorCount;powershell=$PSVersionTable.PSVersion.ToString();harness_sha256=(Get-FileHash -LiteralPath $PSCommandPath -Algorithm SHA256).Hash.ToLowerInvariant();append_segment=[bool]$Append}
$metadata.missed_intervals = 0; $metadata.gap_events = 0; $metadata.max_lateness_seconds = 0.0
Save-Json $summaryPath $metadata
$writer = $null; $windowWriter = $null; $clock = $null; $failure = $null; $rows = 0; $fullWindows = 0; $window = @{}; $windowStart = 0.0; $stopped = $false
function Publish-Window([double]$End, [bool]$Full) {
    $reports = @()
    foreach ($key in $states.Keys) {
        $state = $states[$key]; $samples = $window[$key]
        if ($null -eq $samples -or $samples.count -eq 0) { continue }
        $means = @{}
        foreach ($metric in @('rss_bytes','private_bytes','threads','handles')) { $means[$metric] = $samples[$metric] / $samples.count }
        $means.cpu_rate_cores = if ($samples.span -gt 0) { $samples.cpu / $samples.span } else { 0.0 }
        if ($Full) {
            if ($null -eq $state.baseline) { $state.baseline = $means } else {
                $state.tail += $means
                if ($state.tail.Count -gt $TrendWindows) { $state.tail = @($state.tail[($state.tail.Count-$TrendWindows)..($state.tail.Count-1)]) }
                $state.violations = @(@($state.violations) + @(Test-SustainedGrowth $state.baseline $state.tail $limits $TrendWindows) | Sort-Object -Unique)
            }
        }
        $reports += [ordered]@{pid=$key;role=$state.identity.role;samples=$samples.count;mean=$means;max=$samples.max;baseline=$state.baseline;growth_violations=@($state.violations)}
    }
    $windowWriter.WriteLine(([ordered]@{start_seconds=$windowStart;end_seconds=$End;full=$Full;processes=$reports;missed_intervals=$metadata.missed_intervals;gap_events=$metadata.gap_events;max_lateness_seconds=$metadata.max_lateness_seconds} | ConvertTo-Json -Depth 10 -Compress))
    $windowWriter.Flush()
}
try {
    $writer = New-Object IO.StreamWriter($Output, [bool]$Append, (New-Object Text.UTF8Encoding($false)))
    $windowWriter = New-Object IO.StreamWriter($windowsPath, $false, (New-Object Text.UTF8Encoding($false)))
    if (-not $Append -or $writer.BaseStream.Length -eq 0) { $writer.WriteLine($header) }
    $clock = [Diagnostics.Stopwatch]::StartNew(); $next = 0.0
    do {
        if (Test-Path -LiteralPath $stopPath) { $stopped = $true; break }
        $elapsed = $clock.Elapsed.TotalSeconds
        $slot = Get-SamplingSlot $elapsed $next ($IntervalMilliseconds / 1000.0)
        $lateness = $slot.lateness
        $metadata.max_lateness_seconds = [Math]::Max($metadata.max_lateness_seconds, $lateness)
        if ($slot.missed -gt 0) { $metadata.missed_intervals += $slot.missed; $metadata.gap_events++ }
        while ($elapsed -ge $windowStart + $WindowSeconds) {
            Publish-Window ($windowStart + $WindowSeconds) $true
            $fullWindows++; $window = @{}; $windowStart += $WindowSeconds
        }
        foreach ($processId in @($states.Keys | Sort-Object)) {
            $state = $states[$processId]; $process = $null
            $prefix = '{0},{1},{2},{3}' -f [DateTime]::UtcNow.ToString('o'),(Format-Number $clock.Elapsed.TotalSeconds),$processId,$state.identity.start_ticks
            try {
                $process = Get-Process -Id $processId -ErrorAction Stop
                if ($process.StartTime.ToUniversalTime().Ticks.ToString() -ne [string]$state.identity.start_ticks) { throw 'PID reused.' }
                $process.Refresh(); $now = $clock.Elapsed.TotalSeconds; $cpu = $process.TotalProcessorTime.TotalSeconds
                $span = 0.0; $delta = 0.0; $rate = 0.0
                if ($null -ne $state.time) {
                    $span = $now - $state.time; $delta = $cpu - $state.cpu
                    if ($span -le 0 -or $delta -lt 0) { throw 'Invalid CPU counter interval.' }
                    $rate = $delta / $span
                }
                $values = @{rss_bytes=$process.WorkingSet64;private_bytes=$process.PrivateMemorySize64;threads=$process.Threads.Count;handles=$process.HandleCount}
                $writer.WriteLine(('{0},1,{1},{2},{3},{4},{5},{6},{7},{8},{9},{10},{11}' -f $prefix,$values.rss_bytes,$values.private_bytes,(Format-Number $cpu),$values.threads,$values.handles,(Format-Number $delta),(Format-Number $span),(Format-Number $rate),(Format-Number ($rate*100)),(Format-Number ($rate*100/[Environment]::ProcessorCount)),(Format-Number $lateness)))
                if (-not $window.ContainsKey($processId)) { $window[$processId] = @{count=0;rss_bytes=0.0;private_bytes=0.0;threads=0.0;handles=0.0;cpu=0.0;span=0.0;max=@{}} }
                $sample = $window[$processId]; $sample.count++; $sample.cpu += $delta; $sample.span += $span
                foreach ($metric in $values.Keys) { $sample[$metric] += $values[$metric]; $sample.max[$metric] = [Math]::Max([double]$sample.max[$metric], [double]$values[$metric]) }
                $sample.max.cpu_rate_cores = [Math]::Max([double]$sample.max.cpu_rate_cores, $rate)
                $state.cpu = $cpu; $state.time = $now; $state.samples++
            } catch {
                $writer.WriteLine($prefix + ',0,,,,,,,,,,,')
                throw "Explicit PID $processId missing, reused or unreadable."
            } finally { if ($null -ne $process) { $process.Dispose() } }
            $rows++
        }
        $writer.Flush()
        if ($metadata.state -eq 'starting' -or $slot.missed -gt 0) { $metadata.state = 'sampling'; Save-Json $summaryPath $metadata }
        $next = $slot.next
        if ($clock.Elapsed.TotalSeconds -ge $DurationSeconds) { break }
        while ($clock.Elapsed.TotalSeconds -lt [Math]::Min($next, $DurationSeconds)) {
            Start-Sleep -Milliseconds ([int][Math]::Min(100, [Math]::Max(1, ([Math]::Min($next,$DurationSeconds) - $clock.Elapsed.TotalSeconds)*1000)))
            if (Test-Path -LiteralPath $stopPath) { break }
        }
    } while ($true)
    $end = $clock.Elapsed.TotalSeconds
    while ($end -ge $windowStart + $WindowSeconds) { Publish-Window ($windowStart + $WindowSeconds) $true; $fullWindows++; $window = @{}; $windowStart += $WindowSeconds }
    Publish-Window $end $false
} catch { $failure = $_.Exception.Message }
finally {
    if ($null -ne $writer) { $writer.Dispose() }
    if ($null -ne $windowWriter) { $windowWriter.Dispose() }
    $violations = @($states.Values | Where-Object { $_.violations.Count -gt 0 } | ForEach-Object { [ordered]@{pid=$_.identity.pid;metrics=@($_.violations)} })
    $metadata.state = 'finished'; $metadata.telemetry_passed = $null -eq $failure -and $metadata.missed_intervals -eq 0
    $metadata.stability_passed = Get-StabilityVerdict ($violations.Count -gt 0) $metadata.telemetry_passed ($fullWindows -ge $TrendWindows + 1)
    $metadata.passed = $metadata.telemetry_passed -and $metadata.stability_passed -ne $false
    $metadata.finished_utc = [DateTime]::UtcNow.ToString('o'); $metadata.rows = $rows; $metadata.full_windows = $fullWindows; $metadata.stopped_by_owner = $stopped; $metadata.failure = $failure; $metadata.growth_violations = $violations
    $metadata.elapsed_seconds = if ($null -ne $clock) { $clock.Elapsed.TotalSeconds } else { 0.0 }
    Save-Json $summaryPath $metadata
}
$metadata | ConvertTo-Json -Depth 12
if (-not $metadata.passed) { exit 1 }
