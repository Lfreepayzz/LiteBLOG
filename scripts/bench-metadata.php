<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

// CLI only: load one real kernel per process; never dispatch HTTP or touch site data.
$root = (string)realpath(__DIR__."/..");
$mode = $argv[1] ?? 'current';
$label = $argv[2] ?? gmdate('Ymd-His');
$pluginCount = (int)($argv[3] ?? 60);
$target = $argv[4] ?? ($mode === 'baseline' ? 'isolatedsite' : 'root');
if (!in_array($mode, ['baseline', 'current'], true)
    || !preg_match('/^[a-z0-9-]{1,48}$/D', $label)
    || $pluginCount < 20 || $pluginCount > 100
    || !in_array($target, ['root', 'isolatedsite'], true)) {
    throw new InvalidArgumentException('Usage: bench-metadata.php baseline|current LABEL [20..100] [root|isolatedsite]');
}
$audit = $root.'/cache/performance-audit';
if (!is_dir($audit)) throw new RuntimeException('The performance audit parent directory must exist.');
$directory = $audit.'/metadata-'.$label;
if (!is_dir($directory) && !mkdir($directory, 0700)) throw new RuntimeException('Cannot create metadata audit directory.');
$resultFile = $directory.'/'.$mode.'-'.$pluginCount.'-'.$target.'.json';
if (is_file($resultFile)) throw new RuntimeException('Refusing to overwrite benchmark results: '.$resultFile);
$report = ['status'=>'running', 'scope'=>'CLI metadata microbenchmark, not HTTP or whole-site throughput.',
    'mode'=>$mode, 'target'=>$target, 'php'=>PHP_VERSION, 'php_binary'=>PHP_BINARY,
    'opcache_cli'=>(bool)ini_get('opcache.enable_cli'), 'started_at'=>gmdate(DATE_ATOM),
    'plugins'=>$pluginCount, 'samples'=>31, 'passes_per_sample'=>10, 'measurements'=>[]];
register_shutdown_function(static function () use (&$report, $resultFile): void {
    if ($report['status'] === 'running') {
        $report['status'] = 'failed';
        $report['error'] = error_get_last() ?? 'Benchmark terminated before completion.';
    }
    $report['process_peak_bytes'] = memory_get_peak_usage(true);
    $encoded = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n";
    if (file_put_contents($resultFile, $encoded, LOCK_EX) === false) fwrite(STDERR, 'Cannot persist results: '.$resultFile."\n");
    fwrite(STDOUT, $encoded);
    fwrite(STDOUT, 'Results: '.$resultFile."\n");
});

function metadata_benchmark_summary(array $values): array
{
    sort($values, SORT_NUMERIC);
    return ['p50'=>$values[(int)ceil(count($values) * 0.5) - 1],
        'p95'=>$values[(int)ceil(count($values) * 0.95) - 1], 'min'=>$values[0], 'max'=>max($values)];
}

try {
    $site = $target === 'root' ? $root : $audit.'/site';
    $kernel = $site.'/app/kernel.php';
    if (!is_file($kernel)) throw new RuntimeException('Kernel is missing: '.$kernel);
    foreach (['kernel', 'core', 'plugin', 'template'] as $source) {
        $report['source_sha256'][$source] = hash_file('sha256', $site.'/app/'.$source.'.php');
    }
    $report['source_sha256']['benchmark'] = hash_file('sha256', __FILE__);
    $report['kernel'] = $kernel;
    require $kernel;
    reset_request_scoped_cache();

    $manifests = $configs = [];
    $kinds = [...array_keys(extension_manifest_hook_keys()), 'signals', 'commands', 'policies', 'services', 'post_views', 'topic_lists', 'tasks'];
    for ($i = 0; $i < $pluginCount; $i++) {
        $id = 'metadata-'.$pluginCount.'-'.$i;
        $entries = $assets = $links = $rules = [];
        for ($j = 0; $j < 2 + $i % 12; $j++) {
            $entries['feature-'.$j] = $j % 2 === 0;
            $assets[] = ['path'=>'assets/feature-'.$j.'.css', 'pages'=>['topic.view', 'home']];
            $links[] = ['surface'=>'navigation.primary', 'id'=>'feature-'.$j, 'label'=>'Feature '.$j,
                'href'=>'/plugin/'.$id.'/feature-'.$j, 'when'=>'always'];
            $rules[] = ['name'=>'rule-'.$j, 'enabled'=>$j % 2 === 0, 'limit'=>20 + $i + $j,
                'categories'=>[1, 3, 5], 'label'=>'Plugin '.$i.' rule '.$j];
        }
        $manifests[] = ['schema'=>1, 'id'=>$id, 'version'=>'1.0.'.($i % 7),
            'title'=>'Metadata benchmark plugin '.$i, 'description'=>str_repeat('Plugin metadata. ', 2 + $i % 5),
            'entry'=>'src/Plugin.php', 'class'=>'MetadataPlugin'.$i, 'requires'=>['core'=>'>=1.0 <2.0'],
            'permissions'=>['views', 'assets', 'database', 'services'],
            'hooks'=>['boot'=>['request.start'], 'middleware'=>[],
                'slots'=>array_slice(['sidebar.sections', 'body.end', 'topic.header.after'], 0, 1 + $i % 3),
                'preloads'=>['topic.replies'], 'events'=>['topic.created.v2', 'post.created.async'],
                'renderers'=>['post.markdown'], 'filters'=>['post.row'],
                'selections'=>['home', 'category'], 'read_transforms'=>['topic'], 'views'=>['layout']],
            'signals'=>['publishes'=>[$id.'.updated'], 'subscribes'=>['metadata-source.changed']],
            'commands'=>array_slice(PluginApiCapabilities::COMMANDS, 0, 1 + $i % 3),
            'policies'=>['category.view', 'topic.view'], 'services'=>$i % 2 ? ['topic-view-counter'] : [],
            'extensions'=>['post_views'=>true, 'topic_lists'=>$i % 2 === 0, 'tasks'=>true],
            'dependencies'=>['metadata-core'=>'>=1.0 <2.0'], 'conflicts'=>['metadata-old'=>'<1.0'],
            'integrations'=>['metadata-extra'=>'^1.0'], 'capabilities'=>['theme.views'=>'>=1.0'],
            'assets'=>$assets, 'entries'=>$entries, 'links'=>$links,
            'database_tables'=>['plg_'.str_replace('-', '_', $id).'_items']];
        $configs[] = json_encode(['plugin'=>$id, 'enabled'=>true, 'limit'=>20 + $i,
            '_entries'=>$entries, 'rules'=>$rules], JSON_THROW_ON_ERROR);
    }
    $report['hook_kinds'] = $kinds;
    $report['manifest_serialized_bytes'] = metadata_benchmark_summary(array_map(static fn(array $m): int => strlen(serialize($m)), $manifests));
    $report['config_json_bytes'] = metadata_benchmark_summary(array_map('strlen', $configs));
    $workloads = [
        'hooks'=>[static function (int $passes) use ($manifests, $kinds): int {
            $sink = 0;
            for ($pass = 0; $pass < $passes; $pass++) foreach ($manifests as $manifest) foreach ($kinds as $kind) {
                $sink += count(extension_manifest_hooks($manifest, $kind));
            }
            return $sink;
        }, $pluginCount * count($kinds)],
        'relationships'=>[static function (int $passes) use ($manifests): int {
            $sink = 0;
            for ($pass = 0; $pass < $passes; $pass++) foreach ($manifests as $manifest) {
                $sink += count(extension_manifest_relationships($manifest)['dependencies']);
            }
            return $sink;
        }, $pluginCount],
        'config_decode'=>[static function (int $passes) use ($configs): int {
            $sink = 0;
            for ($pass = 0; $pass < $passes; $pass++) foreach ($configs as $json) {
                $sink += count(extension_config_decode($json));
            }
            return $sink;
        }, $pluginCount],
    ];
    foreach ($workloads as $name=>[$work, $callsPerPass]) {
        $started = hrtime(true);
        $coldSink = $work(1);
        $coldMs = (hrtime(true) - $started) / 1e6;
        $times = [];
        $sink = 0;
        for ($sample = 0; $sample < $report['samples']; $sample++) {
            $started = hrtime(true);
            $sink += $work($report['passes_per_sample']);
            $times[] = (hrtime(true) - $started) / 1e6;
        }
        if ($sink !== $coldSink * $report['samples'] * $report['passes_per_sample']) throw new RuntimeException('Unstable results: '.$name);
        $summary = metadata_benchmark_summary($times);
        $callsPerSample = $callsPerPass * $report['passes_per_sample'];
        $report['measurements'][$name] = ['first_sweep_calls'=>$callsPerPass, 'first_sweep_ms'=>$coldMs,
            'calls_per_sample'=>$callsPerSample, 'warm_calls'=>$callsPerSample * $report['samples'],
            'warm_total_ms'=>array_sum($times), 'batch_ms'=>$summary,
            'p50_ns_per_call'=>$summary['p50'] * 1e6 / $callsPerSample,
            'p95_ns_per_call'=>$summary['p95'] * 1e6 / $callsPerSample,
            'samples_ms'=>$times, 'checksum'=>$sink];
    }
    $report['measured_peak_bytes'] = memory_get_peak_usage(true);

    $original = $manifests[0];
    $changed = $original;
    $changed['hooks']['slots'] = ['page.main.after'];
    $changed['dependencies'] = ['metadata-replacement'=>'~2.0'];
    $before = [extension_manifest_hooks($original, 'slot'), extension_manifest_relationships($original)['dependencies']];
    $after = [extension_manifest_hooks($changed, 'slot'), extension_manifest_relationships($changed)['dependencies']];
    $revisited = [extension_manifest_hooks($original, 'slot'), extension_manifest_relationships($original)['dependencies']];
    $report['same_id_version_replacement'] = ['id'=>$original['id'], 'version'=>$original['version'],
        'before'=>$before, 'after'=>$after, 'revisited'=>$revisited,
        'passed'=>$after === [['page.main.after'], ['metadata-replacement'=>'~2.0']] && $revisited === $before];
    if (!$report['same_id_version_replacement']['passed']) throw new RuntimeException('Same-ID/version replacement returned stale metadata.');

    $retainedBefore = memory_get_usage(false);
    for ($i = 0; $i < 2048; $i++) {
        $churn = $manifests[$i % $pluginCount];
        $churn['id'] = 'metadata-churn-'.$i;
        extension_manifest_hooks($churn, 'slot');
        extension_manifest_relationships($churn);
        extension_config_decode('{"iteration":'.$i.'}');
    }
    $state =& request_cache_state();
    $report['cli_churn'] = ['distinct_manifests'=>2048, 'distinct_configs'=>2048,
        'retained_growth_bytes'=>memory_get_usage(false) - $retainedBefore,
        'manifest_entries'=>isset($state['@extension-manifest-metadata']) ? count($state['@extension-manifest-metadata']) : null,
        'config_entries'=>isset($state['@extension-config-decoded']) ? count($state['@extension-config-decoded']) : null];
    reset_request_scoped_cache();
    $report['request_reset_cleared_metadata'] = !isset($state['@extension-manifest-metadata']) && !isset($state['@extension-config-decoded']);
    if (!$report['request_reset_cleared_metadata']) throw new RuntimeException('Metadata survived a request reset.');
    $report['sources_unchanged'] = true;
    foreach (['kernel', 'core', 'plugin', 'template'] as $source) {
        if (hash_file('sha256', $site.'/app/'.$source.'.php') !== $report['source_sha256'][$source]) $report['sources_unchanged'] = false;
    }
    if (!$report['sources_unchanged']) throw new RuntimeException('Loaded source changed during this benchmark; keep this run for diagnosis.');
    $report['status'] = 'passed';
} catch (Throwable $error) {
    $report['status'] = 'failed';
    $report['error'] = (string)$error;
    exit(1);
}
