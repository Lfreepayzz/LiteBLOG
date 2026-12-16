<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$root = realpath(__DIR__."/..");
if ($root === false) throw new RuntimeException('Project root is unavailable.');
$runtime = $root.'/cache/performance-audit/runtime-db';
$site = $root.'/cache/performance-audit/site';
foreach ([$runtime, $runtime.'/results', $site, $site.'/database', $site.'/app'] as $path) {
    if (is_link($path) || strcasecmp((string)realpath($path), str_replace('/', DIRECTORY_SEPARATOR, $path)) !== 0) throw new RuntimeException('The audit target must resolve to the isolated site/runtime.');
}
ini_set('open_basedir', $root);
ini_set('error_log', $runtime.'/logs/php-error.log');
ini_set('date.timezone', 'UTC');
date_default_timezone_set('UTC');
putenv('TEMP='.$runtime.'/tmp');
putenv('TMP='.$runtime.'/tmp');
putenv('TMPDIR='.$runtime.'/tmp');
putenv('LITEBBS_REDIS_HOST=');
putenv('LITEBBS_DB_PERSISTENT=0');
$fixture = json_decode((string)file_get_contents($runtime.'/fixture.json'), true, 64, JSON_THROW_ON_ERROR);
$configuration = require $site.'/database/config.php';
if (empty($fixture['ready']) || $configuration['host'] !== '127.0.0.1' || (int)$configuration['port'] !== 13387
    || !preg_match('/^audit_[a-zA-Z0-9_]+$/D', $configuration['name']) || $configuration['name'] !== $fixture['database']['name']) {
    throw new RuntimeException('Refusing to check a non-fixture database.');
}
$pdoOptions = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT=>2];
$worker = in_array('--worker', $argv, true);
$resultFile = $runtime.'/results/database-worker.json';

if (!$worker) {
    // Observe a separate PHP process so static PDO/statement caches are actually destroyed.
    $admin = $fixture['admin'];
    if ($admin['host'] !== '127.0.0.1' || (int)$admin['port'] !== 13387) throw new RuntimeException('Unexpected monitor endpoint.');
    $monitor = new PDO('mysql:host=127.0.0.1;port=13387;charset=utf8mb4', $admin['user'], $admin['pass'], $pdoOptions);
    $snapshot = static function () use ($monitor, $configuration): array {
        $status = $monitor->query('SHOW GLOBAL STATUS WHERE Variable_name IN ("Threads_connected","Threads_running","Connections","Max_used_connections")')->fetchAll(PDO::FETCH_KEY_PAIR);
        $statement = $monitor->prepare('SELECT ID,USER,DB,COMMAND FROM information_schema.PROCESSLIST WHERE DB=? OR USER=? ORDER BY ID');
        $statement->execute([$configuration['name'], $configuration['user']]);
        return ['status'=>array_map('intval', $status), 'fixture_connections'=>$statement->fetchAll()];
    };
    $before = $snapshot();
    if (is_link($resultFile) || (is_file($resultFile) && !unlink($resultFile))) throw new RuntimeException('Cannot clear the preceding worker artifact.');
    // ASCII arguments avoid Windows CLI code-page conversion of the project name.
    $command = ['cache/performance-audit/php/php.exe', '-n', '-d', 'extension_dir=cache/performance-audit/php/ext', '-d', 'extension=pdo_mysql', '-d', 'extension=mbstring',
        '-d', 'open_basedir=.', '-d', 'sys_temp_dir=cache/performance-audit/runtime-db/tmp', '-d', 'upload_tmp_dir=cache/performance-audit/runtime-db/tmp',
        '-d', 'session.save_path=cache/performance-audit/runtime-db/sessions', '-d', 'error_log=cache/performance-audit/runtime-db/logs/php-error.log',
        '-d', 'log_errors=1', '-d', 'display_errors=0', '-d', 'date.timezone=UTC', '-d', 'memory_limit=256M', 'scripts/check-database.php', '--worker'];
    $process = null;
    $pipes = [];
    $errors = '';
    $peak = $before['status']['Threads_connected'];
    $exitCode = -1;
    $failure = null;
    $stdoutFile = $runtime.'/logs/database-worker.stdout.log';
    $stderrFile = $runtime.'/logs/database-worker.stderr.log';
    foreach ([$stdoutFile, $stderrFile] as $path) if (is_link($path)) throw new RuntimeException('Worker log links are forbidden.');
    try {
        // Windows anonymous pipes can block reads even after stream_set_blocking(false).
        $process = proc_open($command, [0=>['pipe','r'], 1=>['file',$stdoutFile,'w'], 2=>['file',$stderrFile,'w']], $pipes, $root, null, ['bypass_shell'=>true]);
        if (!is_resource($process)) throw new RuntimeException('Cannot start the database test worker.');
        fclose($pipes[0]);
        $deadline = microtime(true) + 90;
        do {
            $state = proc_get_status($process);
            $sample = $snapshot();
            $peak = max($peak, $sample['status']['Threads_connected']);
            if (!$state['running']) { $exitCode = (int)$state['exitcode']; break; }
            if (microtime(true) > $deadline) throw new RuntimeException('Database test worker exceeded 90 seconds.');
            usleep(50000);
        } while (true);
    } catch (Throwable $error) {
        $failure = $error->getMessage();
    } finally {
        if (is_resource($process)) {
            if ((proc_get_status($process)['running'] ?? false)) proc_terminate($process);
            foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
            proc_close($process);
        }
    }
    if (is_file($stderrFile)) $errors = (string)file_get_contents($stderrFile);
    $after = $snapshot();
    $report = $failure === null && is_file($resultFile) ? json_decode((string)file_get_contents($resultFile), true, 64, JSON_THROW_ON_ERROR) : ['passed'=>false, 'error'=>$failure ?? 'Worker did not write a result.'];
    $report['connections'] = ['before'=>$before, 'peak_threads_connected'=>$peak, 'after'=>$after, 'worker_exit_code'=>$exitCode,
        'released'=>count($after['fixture_connections']) <= count($before['fixture_connections'])];
    $report['passed'] = !empty($report['passed']) && $exitCode === 0 && $report['connections']['released'];
    if ($errors !== '') $report['worker_stderr'] = $errors;
    $report['finished_at'] = gmdate('c');
    $latest = $runtime.'/results/database-check.json';
    $archive = $runtime.'/results/database-check-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3)).'.json';
    $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    foreach ([$latest, $archive] as $path) if (is_link($path) || file_put_contents($path, $json, LOCK_EX) === false) throw new RuntimeException('Cannot write database report.');
    $monitor = null;
    echo json_encode(['passed'=>$report['passed'], 'database'=>$configuration['name'], 'results'=>$latest, 'archive'=>$archive,
        'checks'=>array_map(static fn(array $check): string => $check['status'], $report['checks'] ?? []), 'connections'=>$report['connections'],
        'pending'=>$report['pending'] ?? []], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    exit($report['passed'] ? 0 : 1);
}

require $site.'/app/kernel.php';
require_once $site.'/app/admin.php';
$pdo = db();
$second = null;
$report = ['passed'=>true, 'started_at'=>gmdate('c'), 'database'=>$configuration['name'], 'site'=>$site,
    'fixture_counts'=>$fixture['counts'], 'source_signature'=>$fixture['source_signature'], 'checks'=>[], 'queries'=>[],
    'pending'=>['Concurrent HTTP replies through handle_topic_reply() FOR UPDATE, including repeat same-topic replies, are assigned to the main agent.',
        'Avatar and large-deletion HTTP regressions are assigned to the main agent.', 'Deployment/FPM/Redis and sustained HTTP load are outside this portable database check.']];
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$check = static function (string $name, callable $test) use (&$report): void {
    $start = hrtime(true);
    try { $evidence = $test(); $report['checks'][$name] = ['status'=>'passed', 'evidence'=>$evidence]; }
    catch (Throwable $error) { $report['passed'] = false; $report['checks'][$name] = ['status'=>'failed', 'error'=>$error->getMessage(), 'trace'=>array_slice(array_map(static fn(array $frame): string => ($frame['file'] ?? '?').':'.($frame['line'] ?? '?').' '.($frame['function'] ?? ''), $error->getTrace()), 0, 4)]; }
    $report['checks'][$name]['duration_ms'] = (hrtime(true) - $start) / 1e6;
};
$explain = static function (string $name, string $sql, array $arguments, array $rows, float $readMs) use ($pdo, &$report): array {
    $entry = ['sql'=>$sql, 'arguments'=>$arguments, 'read_ms'=>$readMs, 'row_count'=>count($rows), 'read_results'=>$rows];
    foreach (['explain'=>'EXPLAIN ', 'explain_json'=>'EXPLAIN FORMAT=JSON ', 'analyze'=>'ANALYZE FORMAT=JSON '] as $key=>$prefix) {
        $statement = null;
        try {
            $statement = $pdo->prepare($prefix.$sql);
            $statement->execute($arguments);
            $value = $statement->fetchAll();
            $entry[$key] = $key === 'explain' ? $value : json_decode((string)array_values($value[0])[0], true, 64, JSON_THROW_ON_ERROR);
        } catch (Throwable $error) {
            $entry['error'] = $prefix.trim($error->getMessage());
            $entry['error_arguments'] = count($arguments);
            $entry['error_placeholders'] = substr_count($sql, '?');
            $report['queries'][$name] = $entry;
            throw $error;
        } finally { if ($statement !== null) $statement->closeCursor(); }
    }
    $report['queries'][$name] = $entry;
    return $entry['explain'];
};
$capture = static function (callable $read, string $prefix): array {
    $reflection = new ReflectionFunction('h');
    $before = array_keys($reflection->getStaticVariables()['statements'] ?? []);
    $started = hrtime(true);
    $rows = $read();
    $milliseconds = (hrtime(true) - $started) / 1e6;
    $after = array_keys($reflection->getStaticVariables()['statements'] ?? []);
    $matches = array_values(array_filter(array_diff($after, $before), static fn(string $sql): bool => str_starts_with($sql, $prefix)));
    if (count($matches) !== 1) throw new RuntimeException('Could not capture the production SQL unambiguously.');
    return [$matches[0], $rows, $milliseconds];
};

try {
    $pdo->exec('SET SESSION max_statement_time=10');
    $pdo->exec('SET SESSION innodb_lock_wait_timeout=3');
    $report['server'] = $pdo->query('SELECT VERSION() AS version,@@port AS port,@@datadir AS datadir,@@tmpdir AS tmpdir,@@max_connections AS max_connections,@@innodb_buffer_pool_size AS innodb_buffer_pool_size')->fetch();
    $report['analyze_tables'] = $pdo->query('ANALYZE TABLE topics,posts,users,categories,notifications,topic_participants')->fetchAll();
    $check('fixture_integrity', static function () use ($pdo, $fixture, $assert): array {
        $actual = [];
        foreach (['topics', 'posts', 'users', 'notifications'] as $table) {
            $actual[$table] = (int)$pdo->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();
            $assert($actual[$table] === $fixture['counts'][$table], 'Fixture count differs for '.$table);
        }
        $pointers = (int)$pdo->query('SELECT COUNT(*) FROM topics t LEFT JOIN (SELECT topic_id,MAX(id) AS last_id,COUNT(*) AS total FROM posts WHERE status="normal" GROUP BY topic_id) p ON p.topic_id=t.id WHERE NOT(t.last_post_id <=> p.last_id) OR t.reply_count<>GREATEST(COALESCE(p.total,0)-1,0)')->fetchColumn();
        $missing = (int)$pdo->query('SELECT COUNT(*) FROM (SELECT topic_id,user_id,MAX(id) AS last_id FROM posts WHERE status="normal" GROUP BY topic_id,user_id) p LEFT JOIN topic_participants tp ON tp.topic_id=p.topic_id AND tp.user_id=p.user_id WHERE tp.last_post_id IS NULL OR tp.last_post_id<>p.last_id')->fetchColumn();
        $extra = (int)$pdo->query('SELECT COUNT(*) FROM topic_participants tp LEFT JOIN (SELECT topic_id,user_id,MAX(id) AS last_id FROM posts WHERE status="normal" GROUP BY topic_id,user_id) p ON p.topic_id=tp.topic_id AND p.user_id=tp.user_id WHERE p.last_id IS NULL OR tp.last_post_id<>p.last_id')->fetchColumn();
        $assert($pointers === 0 && $missing === 0 && $extra === 0, 'Last-post pointers, reply counts or participants are inconsistent.');
        return $actual + ['pointer_mismatches'=>$pointers, 'missing_participants'=>$missing, 'extra_participants'=>$extra];
    });
    $check('production_feed_plans', static function () use ($capture, $explain, $assert, $pdo): array {
        $pageSize = theme_page_size((string)load_config()['theme'], 'home');
        $prefix = 'SELECT t.id,t.title,t.reply_count';
        [$sql, $home, $ms] = $capture(static fn(): array => read_feed_rows(null, $pageSize, null, null), $prefix);
        $explain('homepage', $sql, visible_category_ids(), $home, $ms);
        [$sql, $category, $ms] = $capture(static fn(): array => read_feed_rows(null, $pageSize, 1, null), $prefix);
        $explain('category', $sql, [1], $category, $ms);
        invalidate('home-feed');
        reset_request_scoped_cache();
        [$boundarySql, $boundary, $boundaryMs] = $capture(static function () use ($pageSize): array {
            $cursor = \LiteBBS\Application\NumericPageCursor::feed(25, $pageSize);
            return $cursor === '' ? [] : [\LiteBBS\Application\FeedCursor::decode($cursor)];
        }, 'SELECT t.id,t.is_pinned,t.last_post_at FROM topics t');
        $assert(count($boundary) === 1, 'Page 25 did not produce a cursor.');
        $assert(\LiteBBS\Application\NumericPageCursor::feed(PHP_INT_MAX, $pageSize) === '', 'An out-of-range page reached the index walk.');
        $statement = $pdo->prepare($boundarySql);
        $statement->execute(visible_category_ids());
        $boundaryRows = $statement->fetchAll();
        $explain('feed_page_25_boundary', $boundarySql, visible_category_ids(), $boundaryRows, $boundaryMs);
        $diagnosticSql = str_replace('FROM topics t JOIN categories c', 'FROM topics t FORCE INDEX (ix_topics_activity) STRAIGHT_JOIN categories c', $boundarySql);
        $started = hrtime(true);
        $statement = $pdo->prepare($diagnosticSql);
        $statement->execute(visible_category_ids());
        $diagnosticRows = $statement->fetchAll();
        $explain('feed_page_25_boundary_topic_first_diagnostic', $diagnosticSql, visible_category_ids(), $diagnosticRows, (hrtime(true) - $started) / 1e6);
        $assert($diagnosticRows === $boundaryRows, 'The read-only topic-first diagnostic changed the boundary.');
        $cursor = $boundary[0];
        [$sql, $page25, $ms] = $capture(static fn(): array => read_feed_rows($cursor, $pageSize, null, null), $prefix);
        // The production keyset helper picks row-value (SQLite) or OR terms
        // (MariaDB) and its own argument count; mirror it instead of hardcoding.
        [, $rangeArgs] = \keyset_after('t.last_post_at', 't.id', (string)$cursor['d'], (int)$cursor['i']);
        $scopeArgs = visible_category_ids();
        $args = (int)$cursor['p'] === 0 ? array_merge($scopeArgs, $rangeArgs) : array_merge($scopeArgs, $rangeArgs, $scopeArgs);
        $explain('feed_page_25', $sql, $args, $page25, $ms);
        $expected = $pdo->query('SELECT t.id FROM topics t JOIN categories c ON c.id=t.category_id WHERE t.status="normal" AND c.is_visible=1 ORDER BY t.is_pinned DESC,t.last_post_at DESC,t.id DESC LIMIT '.($pageSize + 1).' OFFSET '.(24 * $pageSize))->fetchAll(PDO::FETCH_COLUMN);
        $assert(array_map('intval', array_column($page25, 'id')) === array_map('intval', $expected), 'Page 25 does not match the reference ordering.');
        $assert(count($home) === $pageSize + 1 && count($category) === $pageSize + 1, 'A populated feed did not fill its page.');
        foreach ([[$home, null], [$category, 1]] as [$rows, $categoryId]) {
            $last = $rows[$pageSize - 1];
            \LiteBBS\Application\NumericPageCursor::rememberNext($categoryId, 1, $pageSize, $last);
            reset_request_scoped_cache();
            $token = (new \LiteBBS\Application\FeedPage([], 2, $pageSize, $categoryId))->cursor;
            $assert(empty(request_cache_state()['@sql-count']), 'Prefetched boundary required another SQL query.');
            $assert($token === \LiteBBS\Application\FeedCursor::fromTopic($last, 2), 'Prefetched cursor mismatch.');
        }
        return ['page_size'=>$pageSize, 'homepage_rows'=>count($home), 'category_rows'=>count($category), 'page_25_rows'=>count($page25), 'page_25_reference_matches'=>true, 'topic_first_diagnostic_matches'=>true];
    });
    $check('notification_plans', static function () use ($pdo, $site, $assert, $explain, $capture): array {
        require_once $site.'/scripts/runtime-account.php';
        [$sql, $rows, $ms] = $capture(static fn(): array => NotificationList::recent(1), 'SELECT n.id,n.actor_id,');
        $plan = $explain('notification_list', $sql, [1], $rows, $ms);
        $assert($plan[0]['key'] === 'ix_notifications_user_created' && !str_contains((string)$plan[0]['Extra'], 'filesort'), 'Notification list lost its ordered recipient index.');
        $core = file_get_contents($site.'/app/core.php')."\n".file_get_contents($site.'/scripts/runtime-account.php');
        $sql = 'SELECT (SELECT COUNT(*) FROM notifications WHERE user_id=? AND read_at IS NULL) notifications,(SELECT COUNT(*) FROM private_messages WHERE recipient_id=? AND read_at IS NULL) messages';
        $assert(str_contains($core, $sql), 'Unread-count SQL changed.');
        $start = hrtime(true);
        $statement = $pdo->prepare($sql);
        $statement->execute([1, 1]);
        $counts = $statement->fetchAll();
        $explain('notification_unread', $sql, [1, 1], $counts, (hrtime(true) - $start) / 1e6);
        return ['notification_rows'=>count($rows), 'unread'=>$counts[0]];
    });
    $check('cached_topic_count_bounds_and_exact', static function () use ($pdo, $assert, $explain): array {
        $evidence = [];
        $scope = 'database-check:'.bin2hex(random_bytes(8));
        foreach ([null, 1, 10, 999999] as $categoryId) {
            $from = $categoryId === null ? 'FROM topics t JOIN categories c ON c.id=t.category_id WHERE t.status="normal" AND c.is_visible=1' : 'FROM topics t WHERE t.category_id=? AND t.status="normal"';
            $args = $categoryId === null ? [] : [$categoryId];
            $statement = $pdo->prepare('SELECT COUNT(*) '.$from);
            $statement->execute($args);
            $expected = (int)$statement->fetchColumn();
            $exact = cached_topic_count($scope, $categoryId);
            $assert($exact === $expected, 'Exact cached count is incorrect.');
            $row = ['category_id'=>$categoryId, 'exact'=>$exact, 'bounds'=>[]];
            foreach ([0, 1, 30, 750, 2500, 100000] as $maximum) {
                $actual = cached_topic_count($scope, $categoryId, $maximum);
                $limit = max(1, min(2500, $maximum));
                $assert($actual === min($expected, $limit), 'Capped count is incorrect for maximum '.$maximum);
                $row['bounds'][] = ['requested'=>$maximum, 'effective_maximum'=>$limit, 'actual'=>$actual];
            }
            reset_request_scoped_cache();
            $warm = cached_topic_count($scope, $categoryId);
            $sqlCount = (int)(request_cache_state()['@sql-count'] ?? 0);
            $assert($warm === $exact && $sqlCount === 0, 'A warm exact count issued SQL or changed its result.');
            $row['warm_sql_count'] = $sqlCount;
            $evidence[] = $row;
            if ($categoryId === null) {
                foreach (['topic_count_exact'=>'SELECT COUNT(*) '.$from, 'topic_count_capped'=>'SELECT COUNT(*) FROM (SELECT t.id '.$from.' LIMIT 750) AS page_topics'] as $name=>$sql) {
                    $start = hrtime(true);
                    $statement = $pdo->prepare($sql);
                    $statement->execute();
                    $explain($name, $sql, [], $statement->fetchAll(), (hrtime(true) - $start) / 1e6);
                }
            }
        }
        return $evidence;
    });
    $check('count_invalidation_and_rollback', static function () use ($pdo, $assert): array {
        $before = cached_topic_count('rollback-check');
        $categoryBefore = cached_topic_count('rollback-check', 1);
        $pdo->beginTransaction();
        try {
            $changed = $pdo->exec('UPDATE topics SET status="deleted" WHERE id=1 AND status="normal"');
            $assert($changed === 1, 'The rollback fixture topic was unavailable.');
            invalidate_many(['topics', 'category-topics:1']);
            reset_request_scoped_cache();
            $during = cached_topic_count('rollback-check');
            $categoryDuring = cached_topic_count('rollback-check', 1);
            $assert($during === $before - 1 && $categoryDuring === $categoryBefore - 1, 'Count invalidation ignored topic visibility.');
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
            invalidate_many(['topics', 'category-topics:1']);
            reset_request_scoped_cache();
        }
        $after = cached_topic_count('rollback-check');
        $assert($after === $before && cached_topic_count('rollback-check', 1) === $categoryBefore, 'Rollback or count-cache cleanup failed.');
        return ['before'=>$before, 'inside_transaction'=>$during, 'after_rollback'=>$after, 'category_before'=>$categoryBefore, 'category_inside_transaction'=>$categoryDuring];
    });
    $second = new PDO('mysql:host=127.0.0.1;port=13387;dbname='.$configuration['name'].';charset=utf8mb4', $configuration['user'], $configuration['pass'], $pdoOptions);
    $check('two_real_pdo_transactions', static function () use ($pdo, $second, $assert): array {
        $ids = [(int)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn(), (int)$second->query('SELECT CONNECTION_ID()')->fetchColumn()];
        $assert($ids[0] !== $ids[1], 'Expected separate real PDO connections.');
        $before = (int)$second->query('SELECT points FROM users WHERE id=30')->fetchColumn();
        try {
            $pdo->beginTransaction();
            $pdo->exec('UPDATE users SET points=points+17 WHERE id=30');
            $assert((int)$second->query('SELECT points FROM users WHERE id=30')->fetchColumn() === $before, 'A second connection read uncommitted state.');
        } finally { if ($pdo->inTransaction()) $pdo->rollBack(); }
        $assert((int)$second->query('SELECT points FROM users WHERE id=30')->fetchColumn() === $before, 'Transaction rollback left a write behind.');
        return ['connection_ids'=>$ids, 'threads_connected_with_two_pdo'=>(int)$pdo->query('SHOW GLOBAL STATUS LIKE "Threads_connected"')->fetchColumn(1),
            'read_uncommitted_state'=>false, 'rollback_verified'=>true, 'reply_concurrency_tested'=>false];
    });

    foreach (['outbox', 'extension_jobs'] as $kind) {
        $check($kind.'_expired_task_fairness', static function () use ($kind, $pdo, $second, $assert): array {
            $isOutbox = $kind === 'outbox';
            $table = $isOutbox ? 'outbox_events' : 'extension_jobs';
            $completed = $isOutbox ? 'processed_at' : 'completed_at';
            $assert((int)$pdo->query('SELECT COUNT(*) FROM '.$table.' WHERE '.$completed.' IS NULL')->fetchColumn() === 0, 'Pending work exists; refusing to consume another test\'s queue.');
            $registry =& extension_registry();
            $savedTasks = $registry['tasks'];
            if (!$isOutbox) (new PluginTaskRegistrar('site-stats', $registry))->register('audit-fairness', static function (array $payload, string $key, PluginTaskContext $context): void {}, ['retries'=>3, 'lease'=>30]);
            $process = $isOutbox ? 'process_outbox_events' : 'extension_process_jobs';
            $ids = [];
            $ready = [];
            $expired = [];
            $protectedLock = null;
            $activeId = 0;
            $futureId = 0;
            try {
                $sql = $isOutbox
                    ? 'INSERT INTO outbox_events(event_name,event_key,payload_json,available_at,lease_token,lease_until,attempts,created_at) VALUES("user.registered",?,\'{"user_id":1}\',?,?,?,?,UTC_TIMESTAMP(6))'
                    : 'INSERT INTO extension_jobs(plugin_name,task_name,idempotency_key,payload_json,available_at,lease_token,lease_until,attempts,created_at) VALUES("site-stats","audit-fairness",?,\'{}\',?,?,?,?,UTC_TIMESTAMP(6))';
                $insert = $pdo->prepare($sql);
                $now = time();
                $keys = [];
                $pdo->beginTransaction();
                for ($i = 0; $i < 134; $i++) {
                    $key = bin2hex(random_bytes(32));
                    $isExpired = $i >= 128 && $i < 132;
                    $isActive = $i === 132;
                    $isFuture = $i === 133;
                    $token = $isExpired || $isActive ? bin2hex(random_bytes(32)) : null;
                    $lease = $isExpired ? gmdate('Y-m-d H:i:s', $now - 60) : ($isActive ? gmdate('Y-m-d H:i:s', $now + 600) : null);
                    $insert->execute([$key, gmdate('Y-m-d H:i:s', $now + ($isFuture ? 600 : -120)), $token, $lease, $isExpired ? 2 : 0]);
                    $id = (int)$pdo->lastInsertId();
                    $ids[] = $id;
                    $keys[$id] = $key;
                    if ($i < 128) $ready[] = $id;
                    elseif ($isExpired) $expired[] = $id;
                    elseif ($isActive) $activeId = $id;
                    else $futureId = $id;
                }
                $pdo->commit();
                $protectedLock = $isOutbox ? 'litebbs:outbox:'.$expired[0] : 'litebbs:plugin-job:'.substr(hash('sha256', $keys[$expired[0]]), 0, 64 - strlen('litebbs:plugin-job:'));
                $statement = $second->prepare('SELECT GET_LOCK(?,0)');
                $statement->execute([$protectedLock]);
                $assert((int)$statement->fetchColumn() === 1, 'Could not protect the live expired worker.');
                $blocked = $process(1);
                $assert($blocked === 0, 'An expired but advisory-locked task was executed.');
                $statement = $pdo->query('SELECT attempts,lease_token FROM '.$table.' WHERE id='.$expired[0]);
                $protected = $statement->fetch();
                $assert((int)$protected['attempts'] === 2 && $protected['lease_token'] !== null, 'The protected lease was replaced.');
                $pdo->exec('UPDATE '.$table.' SET available_at=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 600 SECOND) WHERE id='.$expired[0]);
                $release = $second->prepare('SELECT RELEASE_LOCK(?)');
                $release->execute([$protectedLock]);
                $protectedLock = null;
                $done = $process(4);
                $processedExpired = (int)$pdo->query('SELECT COUNT(*) FROM '.$table.' WHERE id IN ('.implode(',', $expired).') AND '.$completed.' IS NOT NULL')->fetchColumn();
                $processedReady = (int)$pdo->query('SELECT COUNT(*) FROM '.$table.' WHERE id IN ('.implode(',', $ready).') AND '.$completed.' IS NOT NULL')->fetchColumn();
                $assert($done === 4 && $processedExpired === 2 && $processedReady === 2, 'Ready or expired tasks were starved under a ready backlog.');
                $assert($process(1) === 1, 'A single-item worker did not recover remaining expired work.');
                $recovered = (int)$pdo->query('SELECT COUNT(*) FROM '.$table.' WHERE id IN ('.implode(',', array_slice($expired, 1)).') AND '.$completed.' IS NOT NULL AND attempts=3 AND lease_until IS NULL AND lease_token IS NULL')->fetchColumn();
                $assert($recovered === 3, 'Repeated single-item runs did not recover expired tasks.');
                $untouched = (int)$pdo->query('SELECT COUNT(*) FROM '.$table.' WHERE id IN ('.$activeId.','.$futureId.') AND '.$completed.' IS NULL AND attempts=0')->fetchColumn();
                $assert($untouched === 2, 'Future or live-leased tasks were consumed.');
                return ['ready_backlog'=>128, 'expired_tasks'=>4, 'advisory_locked_expired_skipped'=>true,
                    'four_item_run'=>['completed'=>$done, 'expired'=>$processedExpired, 'ready'=>$processedReady],
                    'subsequent_single_item_recovered_expired'=>true, 'future_and_active_untouched'=>true, 'production_function'=>$process];
            } finally {
                if ($pdo->inTransaction()) $pdo->rollBack();
                if ($second->inTransaction()) $second->rollBack();
                if ($protectedLock !== null) { $release = $second->prepare('SELECT RELEASE_LOCK(?)'); $release->execute([$protectedLock]); }
                if ($ids) {
                    $marks = implode(',', $ids);
                    $pdo->beginTransaction();
                    try {
                        $pdo->exec('DELETE FROM '.($isOutbox ? 'failed_outbox_events WHERE event_id' : 'extension_job_failures WHERE job_id').' IN ('.$marks.')');
                        $pdo->exec('DELETE FROM '.$table.' WHERE id IN ('.$marks.')');
                        $pdo->commit();
                    } finally { if ($pdo->inTransaction()) $pdo->rollBack(); }
                }
                $registry['tasks'] = $savedTasks;
            }
        });
    }
    $check('migration_and_plugin_compatibility', static function () use ($pdo, $assert): array {
        $changes = migrate_performance_indexes($pdo);
        $assert(!in_array(true, $changes, true), 'Performance migrations were not repeatable on the current schema.');
        $schema = admin_schema_sync_report($pdo);
        $assert($schema['ready'], 'The schema checker reports the current database as incomplete: '.json_encode($schema['missing'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $sync = admin_schema_sync($pdo);
        $assert(!$sync['tables'] && !$sync['columns'] && !$sync['indexes'], 'A current database schema should synchronize without changes.');
        extension_runtime_load();
        $plugins = array_keys(extension_registry()['plugins']);
        $assert(in_array('markdown', $plugins, true) && in_array('site-stats', $plugins, true), 'Expected fixture plugins are not running.');
        $markdown = extension_render_post_body('**audit**');
        $assert(str_contains($markdown, '<strong>audit</strong>'), 'The markdown renderer did not run.');
        $sidebar = site_stats_render_sidebar();
        $assert(str_contains($sidebar, 'site-stats-sidebar'), 'The site-stats renderer did not run.');
        return ['migration_changes'=>$changes, 'schema_report_ready'=>$schema['ready'], 'schema_sync_changes'=>$sync, 'plugins'=>$plugins, 'markdown_verified'=>true, 'site_stats_verified'=>true];
    });
} catch (Throwable $error) {
    $report['passed'] = false;
    $report['error'] = $error->getMessage();
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($second instanceof PDO && $second->inTransaction()) $second->rollBack();
    $report['transaction_open_at_exit'] = $pdo->inTransaction() || ($second instanceof PDO && $second->inTransaction());
    $report['peak_php_bytes'] = memory_get_peak_usage(true);
    $report['finished_at'] = gmdate('c');
    $report['query_summary'] = [];
    foreach ($report['queries'] as $name=>$query) {
        $access = [];
        foreach ($query['explain'] as $row) $access[] = ['table'=>$row['table'], 'type'=>$row['type'], 'key'=>$row['key'], 'extra'=>$row['Extra']];
        $report['query_summary'][$name] = ['read_ms'=>$query['read_ms'], 'analyze_ms'=>$query['analyze']['query_block']['r_total_time_ms'] ?? null,
            'row_count'=>$query['row_count'], 'access'=>$access];
    }
    reset_request_scoped_cache();
    $second = null;
    $pdo = null;
    if (is_link($resultFile) || file_put_contents($resultFile, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n", LOCK_EX) === false) throw new RuntimeException('Cannot write worker results.');
}
exit($report['passed'] ? 0 : 1);
