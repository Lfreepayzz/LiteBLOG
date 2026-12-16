<?php
declare(strict_types=1);

namespace IntegrityAudit;

use PDO;
use RuntimeException;
use Throwable;

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

// --offline and --help return before bootstrapping, connecting, or creating files.
function path(string $relative): string
{
    $root = (string)realpath(__DIR__."/..");
    if (!preg_match('~^(?:cache/performance-audit|app|database|scripts|404\.php)(?:/[A-Za-z0-9_.-]+)*$~D', $relative)
        || in_array('..', explode('/', $relative), true)) throw new RuntimeException('Invalid audit path.');
    $result = $root;
    foreach (explode('/', $relative) as $part) {
        $result .= DIRECTORY_SEPARATOR.$part;
        if (is_link($result) || (file_exists($result) && strcasecmp((string)realpath($result), $result) !== 0)) {
            throw new RuntimeException('Audit paths cannot contain links or escape their location.');
        }
    }
    return $result;
}

function json_read(string $file): array
{
    return json_decode((string)file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
}

function json_text(mixed $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
}

function json_write(string $file, array $value): void
{
    $text = json_text($value);
    $temporary = $file.'.tmp';
    if (file_put_contents($temporary, $text, LOCK_EX) !== strlen($text) || !rename($temporary, $file)) {
        throw new RuntimeException('Cannot publish audit evidence.');
    }
}

function stage(array &$report, string $name): void
{
    global $resultFile, $started;
    $report['stage'] = $name;
    $report['progress'][] = ['stage'=>$name, 'elapsed_ms'=>round((hrtime(true)-$started)/1e6, 3), 'at'=>gmdate('c')];
    fwrite(STDERR, '[integrity '.getmypid().'] '.$name.' '.end($report['progress'])['elapsed_ms']."ms\n");
    fflush(STDERR);
    // Evidence I/O must never prevent a finally block from rolling back/reaping.
    if ($resultFile !== null) {
        try { json_write($resultFile, $report); }
        catch (Throwable $error) { $report['progress_write_error'] = $error->getMessage(); }
    }
}

function sql(PDO $pdo, string $query, array $args = []): \PDOStatement
{
    $statement = $pdo->prepare($query);
    $statement->execute($args);
    return $statement;
}

function check(array &$report, string $name, bool $passed, mixed $evidence = null): void
{
    $report['assertions'][] = ['name'=>$name, 'passed'=>$passed, 'evidence'=>$evidence];
    if (!$passed) throw new RuntimeException('Assertion failed: '.$name);
}

function error_detail(Throwable $error, array $context): array
{
    $message = $error->getMessage();
    $fixture = $context['fixture'] ?? [];
    $secrets = [$fixture['database']['pass'] ?? '', $fixture['admin']['pass'] ?? '', $context['config']['key'] ?? ''];
    foreach ($fixture['accounts'] ?? [] as $account) foreach (['password','csrf','session_cookie'] as $key) $secrets[] = $account[$key] ?? '';
    foreach ($secrets as $secret) if (is_string($secret) && $secret !== '') $message = str_replace($secret, '[redacted]', $message);
    return ['class'=>$error::class, 'message'=>$message, 'line'=>$error->getLine()]
        + ($error instanceof \PDOException ? ['sqlstate'=>$error->errorInfo[0] ?? $error->getCode(), 'driver_code'=>$error->errorInfo[1] ?? null] : []);
}

function fingerprints(): array
{
    $hashes = [];
    foreach (['app/kernel.php','app/core.php','app/admin.php','app/plugin.php','app/template.php','app/share.php',
        'app/version.php','404.php','database/schema.sql'] as $relative) {
        $hashes[$relative] = ['site'=>hash_file('sha256', path('cache/performance-audit/site/'.$relative)),
            'current'=>hash_file('sha256', path($relative))];
    }
    return $hashes;
}

function admin_declarations_only(string $file): void
{
    $depth = 0;
    $header = false;
    $declare = false;
    foreach (token_get_all((string)file_get_contents($file), TOKEN_PARSE) as $token) {
        if (is_array($token) && in_array($token[0], [T_CURLY_OPEN,T_DOLLAR_OPEN_CURLY_BRACES], true)) { $depth++; continue; }
        if ($token === '{') { $depth++; $header = false; continue; }
        if ($token === '}') { $depth--; continue; }
        if ($depth > 0) continue;
        if (is_array($token) && in_array($token[0], [T_OPEN_TAG,T_WHITESPACE,T_COMMENT,T_DOC_COMMENT], true)) continue;
        if (is_array($token) && $token[0] === T_DECLARE) { $declare = true; continue; }
        if ($declare) { if ($token === ';') $declare = false; continue; }
        if (is_array($token) && in_array($token[0], [T_FUNCTION,T_CLASS,T_FINAL], true)) { $header = true; continue; }
        if (!$header) throw new RuntimeException('admin.php has executable top-level code; refusing to require it.');
    }
    if ($depth !== 0 || $header || $declare) throw new RuntimeException('Unexpected admin.php declaration structure.');
}

function inputs(): array
{
    $runtime = path('cache/performance-audit/runtime-db');
    $site = path('cache/performance-audit/site');
    $fixture = json_read(path('cache/performance-audit/runtime-db/fixture.json'));
    $database = $fixture['database'] ?? [];
    if (empty($fixture['ready']) || strcasecmp((string)($fixture['site'] ?? ''), $site) !== 0
        || ($database['host'] ?? '') !== '127.0.0.1' || (string)($database['port'] ?? '') !== '13387'
        || !preg_match('/^audit_[A-Za-z0-9_]+$/D', (string)($database['name'] ?? ''))) {
        throw new RuntimeException('Only the registered loopback:13387 audit_ fixture site is allowed.');
    }
    $configFile = path('cache/performance-audit/site/database/config.php');
    foreach (token_get_all((string)file_get_contents($configFile), TOKEN_PARSE) as $token) {
        if (is_array($token) ? (!in_array($token[0], [T_OPEN_TAG,T_RETURN,T_ARRAY,T_WHITESPACE,T_CONSTANT_ENCAPSED_STRING,
            T_LNUMBER,T_DNUMBER,T_DOUBLE_ARROW,T_COMMENT,T_DOC_COMMENT], true)
            && !($token[0] === T_STRING && in_array(strtolower($token[1]), ['true','false','null'], true))) : !str_contains('[](),;', $token)) {
            throw new RuntimeException('Fixture config must be a literal returned array.');
        }
    }
    $config = require $configFile;
    foreach (['host','port','name','user','pass'] as $key) {
        if (!isset($database[$key], $config[$key]) || (string)$database[$key] !== (string)$config[$key]) throw new RuntimeException('Fixture/config database mismatch.');
    }
    $admin = $fixture['admin'] ?? [];
    if (($admin['host'] ?? '') !== '127.0.0.1' || (string)($admin['port'] ?? '') !== '13387') throw new RuntimeException('Invalid observer endpoint.');
    $process = json_read(path('cache/performance-audit/runtime-db/process.json'));
    $executable = str_replace('\\', '/', (string)($process['executable'] ?? ''));
    $runtimeUnix = str_replace('\\', '/', $runtime);
    if (($process['endpoint'] ?? '') !== '127.0.0.1:13387'
        || strcasecmp((string)($process['defaults_file'] ?? ''), path('cache/performance-audit/runtime-db/my.ini')) !== 0
        || !preg_match('~^'.preg_quote($runtimeUnix, '~').'/mariadb-[A-Za-z0-9.-]+/bin/mariadbd\.exe$~iD', $executable)) {
        throw new RuntimeException('Expected the owned portable MariaDB registry.');
    }
    $portable = path('cache/performance-audit/runtime-db/'.basename(dirname(dirname($executable))));
    if (!is_file(path('cache/performance-audit/runtime-db/'.basename($portable).'/bin/mariadbd.exe'))
        || !is_file(path('cache/performance-audit/php/php.exe'))) throw new RuntimeException('Portable runtime is missing.');
    admin_declarations_only(path('cache/performance-audit/site/app/admin.php'));
    return compact('runtime','site','fixture','config','portable') + ['sources'=>fingerprints(),
        'fixture_sha256'=>hash_file('sha256', path('cache/performance-audit/runtime-db/fixture.json'))];
}

function server_identity(PDO $pdo, array $context): array
{
    $server = $pdo->query('SELECT CONNECTION_ID() connection_id,DATABASE() database_name,@@port port,@@hostname hostname,
        @@datadir datadir,@@tmpdir tmpdir,@@basedir basedir,VERSION() version,@@tx_isolation isolation_level')->fetch();
    if ($server['database_name'] !== $context['config']['name'] || (int)$server['port'] !== 13387
        || stripos((string)$server['version'], 'MariaDB') === false) throw new RuntimeException('Wrong live database server.');
    foreach (['datadir'=>$context['runtime'].'/data', 'tmpdir'=>$context['runtime'].'/tmp', 'basedir'=>$context['portable']] as $key=>$expected) {
        if (strcasecmp((string)realpath((string)$server[$key]), (string)realpath($expected)) !== 0 || !is_dir($expected)) {
            throw new RuntimeException('Live MariaDB '.$key.' does not match the portable fixture.');
        }
    }
    if ($pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES) || $pdo->getAttribute(PDO::ATTR_PERSISTENT)) throw new RuntimeException('Nonpersistent native prepares are required.');
    return $server + ['native_prepares'=>true, 'persistent'=>false,
        'fingerprint_sha256'=>hash('sha256', json_encode($server, JSON_THROW_ON_ERROR))];
}

function bootstrap(array $context, string $work): PDO
{
    foreach ($context['sources'] as $hash) if ($hash['site'] !== $hash['current']) throw new RuntimeException('Refresh the isolated site to current source before running.');
    putenv('LITEBBS_REDIS_HOST=');
    putenv('LITEBBS_DB_PERSISTENT=0');
    putenv('LITEBBS_ALLOW_TRUSTED_PLUGINS=1');
    ini_set('open_basedir', (string)realpath(__DIR__."/.."));
    ini_set('session.save_handler', 'files');
    ini_set('session.save_path', $work);
    ini_set('session.gc_probability', '0');
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    ini_set('error_log', $work.'/php-error.log');
    date_default_timezone_set('UTC');
    if (!defined('LITEBBS_FRAMEWORK_DISPATCH')) define('LITEBBS_FRAMEWORK_DISPATCH', true);
    require_once $context['site'].'/app/kernel.php';
    require_once $context['site'].'/app/admin.php';
    foreach (['host','port','name','user','pass'] as $key) if ((string)\load_config()[$key] !== (string)$context['config'][$key]) throw new RuntimeException('Config changed during bootstrap.');
    $pdo = \db();
    server_identity($pdo, $context);
    $pdo->exec('SET SESSION innodb_lock_wait_timeout=4,max_statement_time=120');
    return $pdo;
}

// Hash actual pre-existing business rows, including bodies and balances, in PK order.
function snapshot(PDO $pdo, ?array $before = null): array
{
    $result = [];
    $buffered = $pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    try {
        foreach (['users'=>'id','sessions'=>'id','categories'=>'id','topics'=>'id','posts'=>'id','post_revisions'=>'id',
            'post_attachments'=>'id','point_ledger'=>'id','notifications'=>'id','notification_outbox'=>'id','outbox_events'=>'id',
            'failed_outbox_events'=>'id','extension_jobs'=>'id','extension_job_failures'=>'id','audit_logs'=>'id','reports'=>'id','private_messages'=>'id',
            'bookmarks'=>'user_id,topic_id','topic_subscriptions'=>'user_id,topic_id','topic_participants'=>'topic_id,user_id',
            'reactions'=>'user_id,post_id,reaction','plugins'=>'name','settings'=>'setting_key'] as $table=>$order) {
            $column = $order === 'id' ? 'id' : ($table === 'reactions' ? 'post_id' : (str_contains($order, 'topic_id') ? 'topic_id' : null));
            $ceiling = $column === null ? null : ($before[$table]['ceiling'] ?? (int)$pdo->query('SELECT COALESCE(MAX('.$column.'),0) FROM '.$table)->fetchColumn());
            $rows = sql($pdo, 'SELECT * FROM '.$table.($column === null ? '' : ' WHERE '.$column.'<=?').' ORDER BY '.$order, $column === null ? [] : [$ceiling]);
            $hash = hash_init('sha256');
            $count = 0;
            while ($row = $rows->fetch()) { hash_update($hash, json_encode($row, JSON_THROW_ON_ERROR)."\n"); $count++; }
            $rows->closeCursor();
            $result[$table] = ['ceiling'=>$ceiling, 'rows'=>$count, 'sha256'=>hash_final($hash)];
        }
    } finally {
        if (isset($rows)) $rows->closeCursor();
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered);
    }
    return $result;
}

function new_user(PDO $pdo, string $username, string $role = 'member'): int
{
    sql($pdo, 'INSERT INTO users(username,email,password_hash,role,points,created_at) VALUES(?,?,?,?,100,UTC_TIMESTAMP(6))',
        [$username, $username.'@example.test', '!audit-no-login', $role]);
    return (int)$pdo->lastInsertId();
}

function deletion_case(PDO $pdo, array $context, string $prefix, array &$report): void
{
    $pdo->beginTransaction();
    try {
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_USER_AGENT'] = (string)$context['fixture']['user_agent'];
        $account = $context['fixture']['accounts'][0];
        $adminId = (int)$account['user_id'];
        $admin = sql($pdo, 'SELECT username,role,status FROM users WHERE id=?', [$adminId])->fetch();
        check($report, 'fixture_admin_identity', $admin && $admin['username'] === $account['username'] && $admin['role'] === 'admin' && $admin['status'] === 'active');
        \login_user($adminId);
        $_COOKIE[session_name()] = session_id();
        \reset_request_scoped_cache();
        check($report, 'real_session_current_user', (int)(\current_user()['id'] ?? 0) === $adminId);
        $author = new_user($pdo, $prefix.'-author');
        $replier = new_user($pdo, $prefix.'-reply');
        sql($pdo, 'INSERT INTO categories(slug,title) VALUES(?,?)', [$prefix, $prefix]);
        $category = (int)$pdo->lastInsertId();
        sql($pdo, 'INSERT INTO topics(category_id,user_id,slug,title,created_at,last_post_at) VALUES(?,?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))', [$category,$author,$prefix.'-control',$prefix.' control']);
        $control = (int)$pdo->lastInsertId();
        sql($pdo, 'INSERT INTO posts(topic_id,user_id,body_markdown,body_html,created_at) VALUES(?,?,?,?,UTC_TIMESTAMP(6))', [$control,$author,$prefix,'<p>control</p>']);
        $controlPost = (int)$pdo->lastInsertId();
        sql($pdo, 'INSERT INTO point_ledger(user_id,delta,reason,ref_type,ref_id,event_key,created_at) VALUES(?,7,?,"post",?,?,UTC_TIMESTAMP(6))', [$author,$prefix,$controlPost,$prefix.'-control']);
        sql($pdo, 'UPDATE users SET points=points+7 WHERE id=?', [$author]);
        sql($pdo, 'INSERT INTO post_attachments(post_id,user_id,storage_name,original_name,mime_type,file_size,status,created_at,attached_at) VALUES(?,?,SHA2(?,256),?,"application/octet-stream",0,"attached",UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))', [$controlPost,$author,$prefix.'-control',$prefix.'-control']);
        sql($pdo, 'INSERT INTO post_revisions(post_id,editor_id,body_markdown,created_at) VALUES(?,?,?,UTC_TIMESTAMP(6))', [$controlPost,$author,$prefix]);
        sql($pdo, 'INSERT INTO notifications(user_id,actor_id,topic_id,post_id,kind,created_at) VALUES(?,?,?,?,?,UTC_TIMESTAMP(6))', [$replier,$author,$control,$controlPost,$prefix.'-control']);
        stage($report, 'deletion.snapshot_control_before');
        $protected = snapshot($pdo);

        // Only listener availability is a fixture. Payload construction and enqueue stay real.
        // A private generation keeps this declaration out of other requests' plugin caches.
        $plugins = \extension_runtime_plugins();
        $generation = random_int(1_000_000_000_000, 2_000_000_000_000);
        $listener = 'friend-links';
        if (isset($plugins[$listener])) throw new RuntimeException('The listener fixture requires the unused deployed friend-links manifest.');
        $manifestFile = path('cache/performance-audit/site/plugins/'.$listener.'/plugin.json');
        $manifest = json_read($manifestFile);
        $manifest['hooks'] = ['events'=>['topic.deleted']];
        $manifestSignature = filemtime($manifestFile).':'.filectime($manifestFile).':'.filesize($manifestFile);
        $state =& \request_cache_state();
        $state['@version:plugins'] = ['expires'=>PHP_INT_MAX, 'value'=>$generation];
        $state['@entries']['runtime-plugins:v1:'.$generation] = ['written'=>time(), 'expires'=>time()+600,
            'value'=>[$plugins + [$listener=>['name'=>$listener,'version'=>$manifest['version'],'config_json'=>'{}']]]];
        $state['@entries']['plugin-manifest:v1:'.$listener.':'.hash('sha256', $manifestSignature)] =
            ['written'=>time(), 'expires'=>time()+600, 'value'=>[$manifest]];
        check($report, 'real_async_enqueue_enabled', \extension_has_listeners('event', 'topic.deleted'));

        sql($pdo, 'INSERT INTO topics(category_id,user_id,slug,title,reply_count,created_at,last_post_at) VALUES(?,?,?,?,65999,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))', [$category,$author,$prefix.'-victim',$prefix.' victim']);
        $topic = (int)$pdo->lastInsertId();
        stage($report, 'deletion.seed_66000_posts');
        sql($pdo, 'INSERT INTO posts(topic_id,user_id,body_markdown,body_html,status,created_at)
            SELECT ?,IF(MOD(seq,2)=1,?,?),CONCAT(?,seq),"<p>owned</p>",IF(MOD(seq,11)=0,"deleted","normal"),UTC_TIMESTAMP(6) FROM seq_1_to_66000', [$topic,$author,$replier,$prefix]);
        $ids = array_map('intval', sql($pdo, 'SELECT id FROM posts WHERE topic_id=? ORDER BY id', [$topic])->fetchAll(PDO::FETCH_COLUMN));
        check($report, '66000_real_posts_over_native_parameter_limit', count($ids) === 66000 && count($ids) > 65535, ['posts'=>count($ids)]);
        sql($pdo, 'UPDATE topics SET last_post_id=? WHERE id=?', [end($ids),$topic]);
        stage($report, 'deletion.seed_relations');
        sql($pdo, 'INSERT INTO point_ledger(user_id,delta,reason,ref_type,ref_id,event_key,created_at)
            SELECT user_id,IF(user_id=?,3,-2),?,"post",id,CONCAT(?,id),UTC_TIMESTAMP(6) FROM posts WHERE topic_id=?', [$author,$prefix,$prefix.'-victim-post-',$topic]);
        sql($pdo, 'INSERT INTO point_ledger(user_id,delta,reason,ref_type,ref_id,event_key,created_at) VALUES(?,11,?,"topic",?,?,UTC_TIMESTAMP(6))', [$author,$prefix,$topic,$prefix.'-victim-topic']);
        $deltas = sql($pdo, 'SELECT user_id,SUM(delta) delta FROM point_ledger WHERE reason=? AND event_key<>? GROUP BY user_id ORDER BY user_id', [$prefix,$prefix.'-control'])->fetchAll();
        check($report, 'independent_fixture_ledger_totals', array_map('intval', array_column($deltas, 'delta')) === [99011,-66000], $deltas);
        sql($pdo, 'UPDATE users SET points=points+99011 WHERE id=?', [$author]);
        sql($pdo, 'UPDATE users SET points=points-66000 WHERE id=?', [$replier]);
        sql($pdo, 'INSERT INTO post_revisions(post_id,editor_id,body_markdown,created_at) SELECT id,user_id,?,UTC_TIMESTAMP(6) FROM posts WHERE topic_id=?', [$prefix,$topic]);
        sql($pdo, 'INSERT INTO notifications(user_id,actor_id,topic_id,post_id,kind,created_at)
            SELECT ?,?,IF(MOD(id,2)=0,NULL,topic_id),id,?,UTC_TIMESTAMP(6) FROM posts WHERE topic_id=?', [$replier,$author,$prefix.'-victim',$topic]);
        sql($pdo, 'INSERT INTO notifications(user_id,actor_id,topic_id,kind,created_at) VALUES(?,?,?,?,UTC_TIMESTAMP(6))', [$replier,$author,$topic,$prefix.'-victim']);
        sql($pdo, 'INSERT INTO post_attachments(post_id,user_id,storage_name,original_name,mime_type,file_size,status,created_at,attached_at,deleted_at)
            SELECT id,user_id,SHA2(CONCAT(?,id),256),?,"application/octet-stream",0,
                IF(MOD(id,3)=0,"deleted",IF(MOD(id,3)=1,"temp","attached")),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),IF(MOD(id,3)=0,UTC_TIMESTAMP(6),NULL)
            FROM posts WHERE topic_id=? AND (MOD(id,500) IN (0,1) OR id IN (?,?))', [$prefix,$prefix.'-victim',$topic,$ids[0],end($ids)]);
        foreach (['bookmarks','topic_subscriptions'] as $table) sql($pdo, 'INSERT INTO '.$table.'(user_id,topic_id,created_at) VALUES(?,?,UTC_TIMESTAMP(6))', [$replier,$topic]);
        sql($pdo, 'INSERT INTO topic_participants(topic_id,user_id,last_post_id) SELECT topic_id,user_id,MAX(id) FROM posts WHERE topic_id=? GROUP BY topic_id,user_id', [$topic]);
        sql($pdo, 'INSERT INTO reactions(user_id,post_id,created_at) VALUES(?,?,UTC_TIMESTAMP(6)),(?,?,UTC_TIMESTAMP(6))', [$replier,$ids[0],$author,end($ids)]);
        sql($pdo, 'INSERT INTO notification_outbox(topic_id,post_id,actor_id,pending_topic_id,created_at) VALUES(?,?,?,?,UTC_TIMESTAMP(6))', [$topic,end($ids),$author,$topic]);
        $attachmentCount = (int)sql($pdo, 'SELECT COUNT(*) FROM post_attachments WHERE original_name=?', [$prefix.'-victim'])->fetchColumn();
        $seeded = [
            'ledger'=>(int)sql($pdo, 'SELECT COUNT(*) FROM point_ledger WHERE reason=? AND event_key<>?', [$prefix,$prefix.'-control'])->fetchColumn(),
            'revisions'=>(int)sql($pdo, 'SELECT COUNT(*) FROM post_revisions r JOIN posts p ON p.id=r.post_id WHERE p.topic_id=?', [$topic])->fetchColumn(),
            'notifications'=>(int)sql($pdo, 'SELECT COUNT(*) FROM notifications WHERE kind=?', [$prefix.'-victim'])->fetchColumn(),
        ];
        check($report, 'real_associated_fixture_rows', $seeded === ['ledger'=>66001,'revisions'=>66000,'notifications'=>66001], $seeded);
        $report['cases']['deletion'] += ['topic_id'=>$topic,'user_ids'=>[$author,$replier],'posts'=>count($ids),
            'ledger_rows'=>66001,'revision_rows'=>66000,'notification_rows'=>66001,'attachment_rows'=>$attachmentCount,
            'ledger_deltas'=>$deltas,'listener_fixture'=>'In-process topic.deleted declaration using the unused friend-links manifest and a private cache generation; no plugin row/file or application function changed; no async consumer run.'];
        check($report, 'nonempty_attachment_metadata', $attachmentCount >= 264, ['rows'=>$attachmentCount]);

        stage($report, 'deletion.call');
        $started = hrtime(true);
        try { \permanently_delete_topic($topic); }
        finally { $report['cases']['deletion']['call_wall_ms'] = round((hrtime(true)-$started)/1e6, 3); }
        stage($report, 'deletion.assert_relations');
        check($report, 'complete_permanently_delete_topic_native_sql_succeeded', $pdo->inTransaction(), ['outer_transaction_still_open'=>$pdo->inTransaction()]);
        $remaining = [];
        foreach (['topics'=>'id','posts'=>'topic_id','bookmarks'=>'topic_id','topic_subscriptions'=>'topic_id',
            'topic_participants'=>'topic_id','notification_outbox'=>'topic_id'] as $table=>$column) {
            $remaining[$table] = (int)sql($pdo, 'SELECT COUNT(*) FROM '.$table.' WHERE '.$column.'=?', [$topic])->fetchColumn();
        }
        $remaining['revisions'] = (int)sql($pdo, 'SELECT COUNT(*) FROM post_revisions WHERE editor_id IN (?,?) AND post_id<>?', [$author,$replier,$controlPost])->fetchColumn();
        $remaining['reactions'] = (int)sql($pdo, 'SELECT COUNT(*) FROM reactions WHERE user_id IN (?,?)', [$author,$replier])->fetchColumn();
        $remaining['ledger'] = (int)sql($pdo, 'SELECT COUNT(*) FROM point_ledger WHERE user_id IN (?,?) AND event_key<>?', [$author,$replier,$prefix.'-control'])->fetchColumn();
        $remaining['notifications'] = (int)sql($pdo, 'SELECT COUNT(*) FROM notifications WHERE topic_id=? OR (user_id=? AND kind=?)', [$topic,$replier,$prefix.'-victim'])->fetchColumn();
        check($report, 'all_owned_topic_relations_removed', array_sum($remaining) === 0, $remaining);
        $attachments = sql($pdo, 'SELECT COUNT(*) total,SUM(post_id IS NOT NULL) referenced,SUM(status<>"deleted") not_deleted,SUM(deleted_at IS NULL) missing_deleted_at FROM post_attachments WHERE original_name=?', [$prefix.'-victim'])->fetch();
        check($report, 'attachments_deleted_and_all_references_null', (int)$attachments['total'] === $attachmentCount
            && (int)$attachments['referenced'] === 0 && (int)$attachments['not_deleted'] === 0 && (int)$attachments['missing_deleted_at'] === 0, $attachments);
        $balances = sql($pdo, 'SELECT id,points FROM users WHERE id IN (?,?) ORDER BY id', [$author,$replier])->fetchAll();
        check($report, 'point_balances_restore_and_control_ledger_survives', array_map('intval', array_column($balances, 'points')) === [107,100], $balances);
        $eventRows = sql($pdo, 'SELECT payload_json,processed_at,attempts FROM outbox_events WHERE event_name="topic.deleted" AND id>? AND JSON_EXTRACT(payload_json,"$.topic_id")=?', [$protected['outbox_events']['ceiling'],$topic])->fetchAll();
        check($report, 'one_real_async_event', count($eventRows) === 1, ['count'=>count($eventRows)]);
        $payload = json_decode($eventRows[0]['payload_json'], true, 32, JSON_THROW_ON_ERROR);
        $expected = ['topic_id'=>$topic,'category_id'=>$category,'actor_id'=>$adminId,'post_ids'=>$ids];
        ksort($payload);
        ksort($expected);
        check($report, 'async_payload_all_66000_ids_and_actor', $payload === $expected && $eventRows[0]['processed_at'] === null && (int)$eventRows[0]['attempts'] === 0,
            ['post_ids'=>count($payload['post_ids'] ?? []),'post_ids_sha256'=>hash('sha256', json_encode($ids, JSON_THROW_ON_ERROR)),
                'payload_bytes'=>strlen($eventRows[0]['payload_json']),'payload_sha256'=>hash('sha256', $eventRows[0]['payload_json'])]);
        check($report, 'real_admin_audit_record', (int)sql($pdo, 'SELECT COUNT(*) FROM audit_logs WHERE action="topic.permanently_deleted" AND target_type="topic" AND target_id=? AND actor_id=?', [$topic,$adminId])->fetchColumn() === 1);
        stage($report, 'deletion.snapshot_control_after');
        check($report, 'all_preexisting_and_control_business_rows_unchanged', snapshot($pdo, $protected) === $protected);
    } finally {
        stage($report, 'deletion.rollback');
        if ($pdo->inTransaction()) $pdo->rollBack();
        stage($report, 'deletion.rollback_complete');
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if (session_id() !== '') { \start_session(); session_destroy(); }
        $_SESSION = $_COOKIE = [];
        \reset_request_scoped_cache();
        $report['cases']['deletion']['outer_transaction_rolled_back'] = !$pdo->inTransaction();
    }
}

function wait_for(string $file, float $deadline, ?string $cancel = null): void
{
    do {
        clearstatcache();
        if (is_file($file)) return;
        if ($cancel !== null && is_file($cancel)) throw new RuntimeException('Parent cancelled the worker.');
        usleep(10000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Barrier deadline exceeded: '.basename($file));
}

function worker(array $context, string $relative, string $id): int
{
    $work = path($relative);
    $started = hrtime(true);
    $result = ['id'=>$id,'pid'=>getmypid(),'passed'=>false];
    $pdo = null;
    try {
        $input = json_read($work.'/input.json');
        if ($input['database'] !== $context['config']['name'] || $input['sources'] !== $context['sources']
            || !preg_match('/^ia-[a-f0-9]{12}$/D', $input['prefix']) || $input['deadline'] <= microtime(true)
            || $input['deadline'] > microtime(true)+45) throw new RuntimeException('Worker input/target changed.');
        $pdo = bootstrap($context, $work);
        $pdo->exec('SET SESSION max_statement_time=8,innodb_lock_wait_timeout=3');
        $owned = sql($pdo, 'SELECT id,username FROM users WHERE id IN (?,?) ORDER BY id', $input['users'])->fetchAll();
        if (array_column($owned, 'username') !== [$input['prefix'].'-a',$input['prefix'].'-b']) throw new RuntimeException('Worker may only modify its two owned users.');
        $result['connection'] = server_identity($pdo, $context);
        $result['sources'] = $context['sources'];
        json_write($work.'/'.$id.'-ready.json', $result);
        wait_for($work.'/'.$id.'-go', $input['deadline'], $work.'/stop');
        json_write($work.'/'.$id.'-attempting.json', ['at'=>microtime(true)]);
        $seen = (new \AdminUserRoleService())->run(static function (array $active) use ($pdo,$work,$id,$input): array {
            $active = array_map('intval', $active);
            json_write($work.'/'.$id.'-entered.json', ['active'=>$active,'in_transaction'=>$pdo->inTransaction(),'at'=>microtime(true)]);
            if ($id === 'A') wait_for($work.'/A-release', $input['deadline'], $work.'/stop');
            $index = $id === 'A' ? 0 : 1;
            $set = $id === 'A' ? 'role="member"' : 'status="disabled"';
            if (sql($pdo, 'UPDATE users SET '.$set.' WHERE id=? AND username=?', [$input['users'][$index],$input['prefix'].($id === 'A' ? '-a' : '-b')])->rowCount() !== 1) throw new RuntimeException('Owned role change did not affect one row.');
            return $active;
        });
        json_write($work.'/'.$id.'-done.json', ['active'=>$seen,'in_transaction'=>$pdo->inTransaction(),'at'=>microtime(true)]);
        if ($id === 'A') {
            wait_for($work.'/A-throw', $input['deadline'], $work.'/stop');
            $probe = new RuntimeException('Owned rollback probe.');
            $caught = false;
            try {
                (new \AdminUserRoleService())->run(static function (array $active) use ($pdo,$input,$probe): void {
                    sql($pdo, 'UPDATE users SET status="disabled" WHERE id=? AND username=?', [$input['users'][0],$input['prefix'].'-a']);
                    throw $probe;
                });
            } catch (Throwable $error) { if ($error !== $probe) throw $error; $caught = true; }
            json_write($work.'/A-throw-done.json', ['caught'=>$caught,'in_transaction'=>$pdo->inTransaction(),
                'status'=>sql($pdo, 'SELECT status FROM users WHERE id=?', [$input['users'][0]])->fetchColumn()]);
        }
        if ($id === 'A') {
            wait_for($work.'/pm-start', $input['deadline'], $work.'/stop');
            $pdo->beginTransaction();
            // Pause between the two user locks without replacing the real send implementation.
            sql($pdo, 'SELECT id FROM users WHERE id=? FOR UPDATE', [$input['users'][0]])->fetchColumn();
            json_write($work.'/pm-low-locked.json', ['user_id'=>$input['users'][0],'in_transaction'=>$pdo->inTransaction()]);
            wait_for($work.'/pm-send', $input['deadline'], $work.'/stop');
            $message = (new \LiteBBS\Application\PrivateMessageService(\LiteBBS\Application\transaction_manager(), \LiteBBS\Application\audit_logger()))
                ->send($input['users'][0], $input['users'][1], $input['prefix'].' lock-order message');
            $pdo->commit();
            json_write($work.'/pm-done.json', ['message_id'=>$message,'in_transaction'=>$pdo->inTransaction(),'at'=>microtime(true)]);
        } else {
            wait_for($work.'/role-pm-start', $input['deadline'], $work.'/stop');
            (new \AdminUserRoleService())->run(static function (array $active) use ($pdo,$input,$work): void {
                json_write($work.'/role-pm-entered.json', ['active'=>array_map('intval', $active),'in_transaction'=>$pdo->inTransaction()]);
                sql($pdo, 'SELECT role,status FROM users WHERE id=? FOR UPDATE', [$input['users'][0]])->fetch();
                if (sql($pdo, 'UPDATE users SET role="moderator" WHERE id=? AND username=?', [$input['users'][0],$input['prefix'].'-a'])->rowCount() !== 1) {
                    throw new RuntimeException('Owned PM/role target was not updated.');
                }
            });
            json_write($work.'/role-pm-done.json', ['in_transaction'=>$pdo->inTransaction(),'at'=>microtime(true)]);
        }
        // Stay connected so process exit cannot conceal a missing service finally/release.
        wait_for($work.'/stop', $input['deadline']);
        $result['passed'] = true;
    } catch (Throwable $error) { $result['error'] = error_detail($error, $context); }
    finally { if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack(); }
    $result['wall_ms'] = round((hrtime(true)-$started)/1e6, 3);
    $result['peak_memory_bytes'] = memory_get_peak_usage(true);
    json_write($work.'/'.$id.'-result.json', $result);
    return $result['passed'] ? 0 : 1;
}

function roles_case(PDO $pdo, array $context, string $prefix, string $relative, array &$report): void
{
    $work = path($relative);
    $children = [];
    $owned = [];
    $observer = null;
    try {
        $credentials = $context['fixture']['admin'];
        $observer = new PDO('mysql:host=127.0.0.1;port=13387;dbname='.$context['config']['name'].';charset=utf8mb4', $credentials['user'], $credentials['pass'],
            [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_TIMEOUT=>2]);
        $report['cases']['roles']['observer_connection'] = server_identity($observer, $context);
        stage($report, 'roles.seed_users');
        $activeBefore = array_map('intval', sql($pdo, 'SELECT id FROM users WHERE role="admin" AND status="active" ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        $pdo->beginTransaction();
        $owned[] = new_user($pdo, $prefix.'-a', 'admin');
        $owned[] = new_user($pdo, $prefix.'-b', 'admin');
        $pdo->commit();
        $report['cases']['roles']['owned_user_ids'] = $owned;
        stage($report, 'roles.start_workers');
        json_write($work.'/input.json', ['database'=>$context['config']['name'],'sources'=>$context['sources'],
            'prefix'=>$prefix,'users'=>$owned,'deadline'=>microtime(true)+45]);
        foreach (['A','B'] as $id) {
            // Inherit cwd; only ASCII relative paths cross PHP's Windows process boundary.
            $command = ['cache/performance-audit/php/php.exe','-n','-d','extension_dir=cache/performance-audit/php/ext',
                '-d','extension=pdo_mysql','-d','extension=mbstring','-d','memory_limit=256M',
                'scripts/check-audit-integrity.php','--worker='.$id,'--run='.$relative];
            $process = proc_open($command, [0=>['pipe','r'],1=>['file',$relative.'/'.$id.'-stdout.log','a'],
                2=>['file',$relative.'/'.$id.'-stderr.log','a']], $pipes, null, null, ['bypass_shell'=>true]);
            if (!is_resource($process)) throw new RuntimeException('Cannot start role worker.');
            fclose($pipes[0]);
            $children[$id] = $process;
        }
        stage($report, 'roles.wait_ready');
        foreach (['A','B'] as $id) wait_for($work.'/'.$id.'-ready.json', microtime(true)+8);
        $a = json_read($work.'/A-ready.json');
        $b = json_read($work.'/B-ready.json');
        check($report, 'two_independent_worker_connections', $a['pid'] !== $b['pid']
            && $a['connection']['connection_id'] !== $b['connection']['connection_id']
            && $a['connection']['connection_id'] !== $report['connection']['connection_id']
            && $b['connection']['connection_id'] !== $report['connection']['connection_id']);
        file_put_contents($work.'/A-go', 'go');
        wait_for($work.'/A-entered.json', microtime(true)+5);
        $entered = json_read($work.'/A-entered.json');
        check($report, 'A_inside_real_service_transaction', $entered['in_transaction'] && $entered['active'] === [...$activeBefore,...$owned], $entered);
        file_put_contents($work.'/B-go', 'go');
        stage($report, 'roles.observe_B_contention');
        wait_for($work.'/B-attempting.json', microtime(true)+2);
        $deadline = microtime(true)+2;
        $waiting = false;
        do {
            $processRow = sql($observer, 'SELECT ID,DB,STATE,INFO FROM information_schema.PROCESSLIST WHERE ID=?', [$b['connection']['connection_id']])->fetch();
            if ($processRow && strcasecmp((string)$processRow['STATE'], 'User lock') === 0
                && preg_match("/GET_LOCK\s*\(\s*'([^']+)'/i", (string)$processRow['INFO'], $match)) { $waiting = true; break; }
            clearstatcache();
            if (is_file($work.'/B-entered.json') || is_file($work.'/B-result.json')) break;
            usleep(10000);
        } while (microtime(true)<$deadline);
        check($report, 'B_observed_waiting_on_service_lock_before_A_release', $waiting && $processRow['DB'] === $context['config']['name'], $processRow);
        $lockName = $match[1];
        check($report, 'service_lock_owned_by_A', (int)sql($observer, 'SELECT IS_USED_LOCK(?)', [$lockName])->fetchColumn() === (int)$a['connection']['connection_id']);
        stage($report, 'roles.release_A');
        file_put_contents($work.'/A-release', 'release');
        foreach (['A','B'] as $id) wait_for($work.'/'.$id.'-done.json', microtime(true)+6);
        $bDone = json_read($work.'/B-done.json');
        check($report, 'B_received_new_active_set_after_A_commit', $bDone['active'] === [...$activeBefore,$owned[1]] && !$bDone['in_transaction'], $bDone);
        check($report, 'successful_service_finally_releases_while_workers_alive', (int)sql($observer, 'SELECT IS_FREE_LOCK(?)', [$lockName])->fetchColumn() === 1
            && proc_get_status($children['A'])['running'] && proc_get_status($children['B'])['running']);
        file_put_contents($work.'/A-throw', 'throw');
        stage($report, 'roles.exception_probe');
        wait_for($work.'/A-throw-done.json', microtime(true)+6);
        $throw = json_read($work.'/A-throw-done.json');
        check($report, 'throwing_operation_rolls_back_and_finally_releases_while_alive', $throw['caught'] && !$throw['in_transaction'] && $throw['status'] === 'active'
            && (int)sql($observer, 'SELECT IS_FREE_LOCK(?)', [$lockName])->fetchColumn() === 1 && proc_get_status($children['A'])['running'], $throw);
        $roles = sql($pdo, 'SELECT id,role,status FROM users WHERE id IN (?,?) ORDER BY id', $owned)->fetchAll();
        check($report, 'both_owned_changes_committed_without_deadlock', array_column($roles, 'role') === ['member','admin']
            && array_column($roles, 'status') === ['active','disabled'], $roles);
        $report['cases']['roles'] += ['barrier'=>$processRow,'service_lock'=>$lockName,'A_entered'=>$entered,'B_done'=>$bDone,
            'exception_probe'=>$throw,'last_active_admin_handler_protection'=>'Not tested; fixture admins were never modified.'];

        $pmStarted = hrtime(true);
        $report['cases']['roles_pm'] = ['passed'=>false,'small_user_id'=>$owned[0],'large_admin_id'=>$owned[1],
            'services'=>['PrivateMessageService::send','AdminUserRoleService::run'],'body'=>$prefix.' lock-order message',
            'scope'=>'Real service calls; explicit first-user lock provides the PM barrier. Private messages have a body and no subject field.'];
        try {
            stage($report, 'roles_pm.restore_owned_admin');
            (new \AdminUserRoleService())->run(static function () use ($pdo,$owned,$prefix): void {
                sql($pdo, 'UPDATE users SET status="active" WHERE id=? AND username=?', [$owned[1],$prefix.'-b']);
            });
            $accounts = sql($pdo, 'SELECT id,role,status FROM users WHERE id IN (?,?) ORDER BY id', $owned)->fetchAll();
            check($report, 'pm_small_member_precedes_large_active_admin', $owned[0] < $owned[1]
                && array_column($accounts, 'role') === ['member','admin'] && array_column($accounts, 'status') === ['active','active'], $accounts);
            $deadlocksBefore = (int)$observer->query('SHOW GLOBAL STATUS LIKE "Innodb_deadlocks"')->fetch()['Value'];
            file_put_contents($work.'/pm-start', 'go');
            wait_for($work.'/pm-low-locked.json', microtime(true)+3);
            $low = json_read($work.'/pm-low-locked.json');
            check($report, 'pm_holds_small_user_transaction_at_barrier', $low['in_transaction'] && $low['user_id'] === $owned[0], $low);
            file_put_contents($work.'/role-pm-start', 'go');
            wait_for($work.'/role-pm-entered.json', microtime(true)+3);
            $roleEntered = json_read($work.'/role-pm-entered.json');
            check($report, 'role_service_enters_with_large_admin_active', $roleEntered['in_transaction']
                && $roleEntered['active'] === [...$activeBefore,$owned[1]], $roleEntered);
            stage($report, 'roles_pm.observe_low_target_wait');
            $deadline = microtime(true)+2;
            do {
                $wait = sql($observer, 'SELECT r.trx_mysql_thread_id waiting_connection,b.trx_mysql_thread_id blocking_connection,
                    r.trx_query waiting_sql,l.lock_table,l.lock_index,l.lock_data FROM information_schema.INNODB_LOCK_WAITS w
                    JOIN information_schema.INNODB_TRX r ON r.trx_id=w.requesting_trx_id
                    JOIN information_schema.INNODB_TRX b ON b.trx_id=w.blocking_trx_id
                    JOIN information_schema.INNODB_LOCKS l ON l.lock_id=w.requested_lock_id
                    WHERE r.trx_mysql_thread_id=? AND b.trx_mysql_thread_id=?', [$b['connection']['connection_id'],$a['connection']['connection_id']])->fetch();
                if ($wait) break;
                usleep(10000);
            } while (microtime(true)<$deadline);
            $report['cases']['roles_pm']['lock_wait'] = $wait;
            check($report, 'real_role_wait_for_pm_small_user_observed', $wait && $wait['lock_index'] === 'PRIMARY'
                && (int)$wait['lock_data'] === $owned[0] && str_ends_with($wait['lock_table'], '.`users`')
                && (int)sql($observer, 'SELECT IS_USED_LOCK(?)', [$lockName])->fetchColumn() === (int)$b['connection']['connection_id'], $wait);
            stage($report, 'roles_pm.release_real_send');
            file_put_contents($work.'/pm-send', 'send');
            wait_for($work.'/pm-done.json', microtime(true)+5);
            wait_for($work.'/role-pm-done.json', microtime(true)+5);
            $pmDone = json_read($work.'/pm-done.json');
            $roleDone = json_read($work.'/role-pm-done.json');
            $message = sql($pdo, 'SELECT sender_id,recipient_id,body FROM private_messages WHERE id=?', [$pmDone['message_id']])->fetch();
            check($report, 'real_pm_committed_body_notification_and_audit', !$pmDone['in_transaction'] && $message
                && (int)$message['sender_id'] === $owned[0] && (int)$message['recipient_id'] === $owned[1] && $message['body'] === $prefix.' lock-order message'
                && (int)sql($pdo, 'SELECT COUNT(*) FROM notifications WHERE actor_id=? AND user_id=? AND kind="message"', $owned)->fetchColumn() === 1
                && (int)sql($pdo, 'SELECT COUNT(*) FROM audit_logs WHERE action="message.sent" AND target_type="private_message" AND target_id=?', [$pmDone['message_id']])->fetchColumn() === 1, $pmDone);
            $deadlocksAfter = (int)$observer->query('SHOW GLOBAL STATUS LIKE "Innodb_deadlocks"')->fetch()['Value'];
            check($report, 'role_continues_after_pm_commit_without_deadlock_and_releases_lock', !$roleDone['in_transaction']
                && sql($pdo, 'SELECT role FROM users WHERE id=?', [$owned[0]])->fetchColumn() === 'moderator'
                && $deadlocksAfter === $deadlocksBefore && (int)sql($observer, 'SELECT IS_FREE_LOCK(?)', [$lockName])->fetchColumn() === 1
                && proc_get_status($children['A'])['running'] && proc_get_status($children['B'])['running'],
                ['role_done'=>$roleDone,'deadlocks_before'=>$deadlocksBefore,'deadlocks_after'=>$deadlocksAfter]);
            $report['cases']['roles_pm'] += ['pm_done'=>$pmDone,'role_done'=>$roleDone];
            $report['cases']['roles_pm']['passed'] = true;
        } catch (Throwable $error) { $report['cases']['roles_pm']['error'] = error_detail($error, $context); throw $error; }
        finally {
            $report['cases']['roles_pm']['wall_ms'] = round((hrtime(true)-$pmStarted)/1e6, 3);
            $report['cases']['roles_pm']['peak_memory_bytes'] = memory_get_peak_usage(true);
        }
    } finally {
        stage($report, 'roles.reap_workers');
        file_put_contents($work.'/stop', 'stop');
        $deadline = microtime(true)+3;
        foreach ($children as $id=>$process) {
            do { $status = proc_get_status($process); if (!$status['running']) break; usleep(10000); } while (microtime(true)<$deadline);
            $terminated = $status['running'];
            if ($terminated) {
                proc_terminate($process);
                $killDeadline = microtime(true)+2;
                do { $status = proc_get_status($process); if (!$status['running']) break; usleep(10000); } while (microtime(true)<$killDeadline);
            }
            $reaped = !$status['running'];
            $closed = $reaped ? proc_close($process) : -1;
            $exit = $status['exitcode'] >= 0 ? $status['exitcode'] : $closed;
            $result = ['passed'=>false];
            try { if (is_file($work.'/'.$id.'-result.json')) $result = json_read($work.'/'.$id.'-result.json'); }
            catch (Throwable $error) { $result['error'] = error_detail($error, $context); }
            $report['cases']['roles']['workers'][$id] = $result + ['exit_code'=>$exit,'terminated'=>$terminated,'reaped'=>$reaped];
        }
        stage($report, 'roles.cleanup_users');
        if ($pdo->inTransaction()) $pdo->rollBack();
        $pdo->beginTransaction();
        try {
            if (count($owned) === 2) {
                sql($pdo, 'DELETE FROM audit_logs WHERE target_type="private_message" AND target_id IN (SELECT id FROM private_messages WHERE sender_id=? AND recipient_id=?)', $owned);
                sql($pdo, 'DELETE FROM outbox_events WHERE event_name="notification.created" AND JSON_EXTRACT(payload_json,"$.actor_id")=? AND JSON_EXTRACT(payload_json,"$.recipient_id")=?', $owned);
                sql($pdo, 'DELETE FROM notifications WHERE actor_id=? AND user_id=?', $owned);
                sql($pdo, 'DELETE FROM private_messages WHERE sender_id=? AND recipient_id=?', $owned);
            }
            foreach ($owned as $index=>$uid) sql($pdo, 'DELETE FROM users WHERE id=? AND username=?', [$uid,$prefix.($index === 0 ? '-a' : '-b')]);
            $pdo->commit();
        } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
        $report['cases']['roles']['owned_users_remaining'] = (int)sql($pdo, 'SELECT COUNT(*) FROM users WHERE username IN (?,?)', [$prefix.'-a',$prefix.'-b'])->fetchColumn();
        if (isset($report['cases']['roles_pm']) && count($owned) === 2) {
            $report['cases']['roles_pm']['remaining_messages'] = (int)sql($pdo, 'SELECT COUNT(*) FROM private_messages WHERE sender_id=? OR recipient_id=?', $owned)->fetchColumn();
        }
    }
    foreach ($report['cases']['roles']['workers'] ?? [] as $id=>$result) check($report, $id.'_worker_deadline_clean_exit_and_reaped',
        $result['passed'] && $result['exit_code'] === 0 && !$result['terminated'] && $result['reaped'], $result);
    check($report, 'owned_role_users_cleaned', $report['cases']['roles']['owned_users_remaining'] === 0);
    check($report, 'owned_pm_rows_cleaned', ($report['cases']['roles_pm']['remaining_messages'] ?? -1) === 0);
}

$started = hrtime(true);
$context = [];
$report = ['passed'=>false,'status'=>'starting','pid'=>getmypid(),'started_utc'=>gmdate('c'),
    'started_unix'=>microtime(true),'assertions'=>[],'cases'=>[]];
$resultFile = null;
$pdo = null;
try {
    $options = [];
    foreach (array_slice($argv, 1) as $argument) {
        if (!preg_match('~^--(help|offline|preflight|worker=[AB]|run=cache/performance-audit/runtime-db/tmp/integrity-[a-f0-9]{12})$~D', $argument)) throw new RuntimeException('Unknown option or target override. Use --help.');
        [$key,$value] = array_pad(explode('=', substr($argument, 2), 2), 2, true);
        if (isset($options[$key])) throw new RuntimeException('Duplicate option.');
        $options[$key] = $value;
    }
    if (isset($options['help'])) {
        echo "Usage: cache/performance-audit/php/php.exe -n -d extension_dir=cache/performance-audit/php/ext -d extension=pdo_mysql -d extension=mbstring -d memory_limit=256M scripts/check-audit-integrity.php [--offline|--preflight]\n"
            ."Run from the project root, after refreshing the isolated site. No target overrides.\n"
            ."--offline: read-only fixture/config/source checks; no bootstrap, DB, workers, or files written.\n"
            ."--preflight: bootstrap and read-only DB identity/owned-prefix checks; no business snapshots, fixtures, or workers.\n"
            ."Default: real 66000-post deletion rolled back; two bounded role-service workers plus PM/role lock interleaving; owned rows deleted in finally.\n"
            ."Full runs can exceed 60 seconds, including rollback. Use a background process and observe PID/start time plus stage checkpoints; do not kill at 60 seconds.\n"
            ."Results: cache/performance-audit/runtime-db/results/integrity-<unique>.json (never overwritten).\n";
        exit(0);
    }
    if (isset($options['worker']) !== isset($options['run']) || ((isset($options['offline']) || isset($options['preflight'])) && count($options) !== 1)) throw new RuntimeException('Invalid mode combination.');
    if (!isset($options['offline']) && !isset($options['worker'])) {
        if (strcasecmp((string)realpath((string)getcwd()), (string)realpath(__DIR__."/..")) !== 0) throw new RuntimeException('Run from the project root.');
        $unique = bin2hex(random_bytes(6));
        $prefix = 'ia-'.$unique;
        $relative = 'cache/performance-audit/runtime-db/tmp/integrity-'.$unique;
        $work = path($relative);
        $candidate = path('cache/performance-audit/runtime-db/results/integrity-'.gmdate('Ymd-His').'-'.$unique.'.json');
        if (file_exists($candidate) || file_exists($work) || !is_dir(dirname($candidate)) || !is_dir(dirname($work)) || !mkdir($work, 0700)) throw new RuntimeException('Cannot allocate a unique owned run.');
        $resultFile = $candidate;
        $report += ['mode'=>isset($options['preflight']) ? 'preflight' : 'full','prefix'=>$prefix,'evidence_directory'=>$relative];
        json_write($resultFile, $report);
        stage($report, 'validating_inputs');
    }
    $context = inputs();
    if (isset($options['offline'])) {
        echo json_text(['passed'=>true,'mode'=>'offline','database_connected'=>false,'files_written'=>0,'admin_require'=>'Declarations only',
            'target'=>['host'=>'127.0.0.1','port'=>13387,'database'=>$context['config']['name']],
            'site_matches_current'=>!array_filter($context['sources'], static fn(array $hash): bool => $hash['site'] !== $hash['current']),
            'sources'=>$context['sources'],'fixture_sha256'=>$context['fixture_sha256']]);
        exit(0);
    }
    foreach (['pdo_mysql','mbstring'] as $extension) if (!extension_loaded($extension)) throw new RuntimeException('Missing extension: '.$extension);
    if (strcasecmp((string)realpath((string)getcwd()), (string)realpath(__DIR__."/..")) !== 0) throw new RuntimeException('Run from the project root.');
    if (isset($options['worker'])) exit(worker($context, $options['run'], $options['worker']));
    $report += ['source_hashes_before'=>$context['sources'],
        'fixture_sha256'=>$context['fixture_sha256'],'fixture_source_signature'=>$context['fixture']['source_signature'] ?? null,
        'harness_sha256'=>hash_file('sha256', __FILE__),'php'=>PHP_VERSION,
        'peak_memory_scope'=>'Process lifetime high-water mark; worker peaks are recorded separately.',
        'scope'=>'Isolated portable MariaDB only; derived cache writes allowed; no source, seed, schema or global server changes.'];
    $report['status'] = 'running';
    stage($report, 'bootstrap');
    $pdo = bootstrap($context, $work);
    $report['connection'] = server_identity($pdo, $context);
    stage($report, 'database_verified');
    if (isset($options['preflight'])) {
        $pdo->exec('SET SESSION TRANSACTION READ ONLY');
        $report['preflight'] = ['database_writes'=>0,'business_snapshots'=>0,'workers_started'=>0,
            'tx_read_only'=>(int)$pdo->query('SELECT @@tx_read_only')->fetchColumn(),
            'existing_integrity_users'=>sql($pdo, 'SELECT id,username FROM users WHERE username LIKE "ia-%" ORDER BY username')->fetchAll(),
            'existing_integrity_topics'=>sql($pdo, 'SELECT id,slug FROM topics WHERE slug LIKE "ia-%" ORDER BY slug')->fetchAll(),
            'existing_integrity_categories'=>sql($pdo, 'SELECT id,slug FROM categories WHERE slug LIKE "ia-%" ORDER BY slug')->fetchAll()];
        check($report, 'preflight_read_only_and_real_service_loaded', $report['preflight']['tx_read_only'] === 1 && class_exists('AdminUserRoleService', false));
        check($report, 'preflight_no_prior_owned_rows', !$report['preflight']['existing_integrity_users']
            && !$report['preflight']['existing_integrity_topics'] && !$report['preflight']['existing_integrity_categories']);
        $report['passed'] = true;
    } else {
        $engines = $pdo->query('SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE="BASE TABLE"')->fetchAll();
        check($report, 'transactional_fixture_tables', !array_filter($engines, static fn(array $row): bool => strcasecmp((string)$row['ENGINE'], 'InnoDB') !== 0));
        stage($report, 'snapshot_baseline');
        $before = snapshot($pdo);
        $report['business_rows_before'] = $before;
        foreach (['deletion','roles'] as $case) {
            $report['cases'][$case] = ['passed'=>false];
            $caseStarted = hrtime(true);
            stage($report, $case.'.starting');
            try {
                if ($case === 'deletion') deletion_case($pdo, $context, $prefix, $report);
                else roles_case($pdo, $context, $prefix, $relative, $report);
                $report['cases'][$case]['passed'] = true;
            } catch (Throwable $error) { $report['cases'][$case]['error'] = error_detail($error, $context); }
            $report['cases'][$case]['wall_ms'] = round((hrtime(true)-$caseStarted)/1e6, 3);
            $report['cases'][$case]['peak_memory_bytes'] = memory_get_peak_usage(true);
            stage($report, $case.'.complete');
        }
        stage($report, 'snapshot_after_cleanup');
        $report['business_rows_after'] = snapshot($pdo);
        check($report, 'all_business_rows_restored_after_finally', $report['business_rows_after'] === $before);
        $report['source_hashes_after'] = fingerprints();
        check($report, 'sources_stable_during_run', $report['source_hashes_after'] === $context['sources']);
        $report['passed'] = !array_filter($report['cases'], static fn(array $case): bool => !$case['passed']);
    }
} catch (Throwable $error) { $report['error'] = error_detail($error, $context); }
finally {
    if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    $report['wall_ms'] = round((hrtime(true)-$started)/1e6, 3);
    $report['peak_memory_bytes'] = memory_get_peak_usage(true);
    $report['finished_utc'] = gmdate('c');
    $report['status'] = $report['passed'] ? 'passed' : 'failed';
    $report['stage'] = 'finished';
    if ($resultFile !== null) json_write($resultFile, $report);
}
echo json_text($report + ['result_file'=>$resultFile]);
exit($report['passed'] ? 0 : 1);
