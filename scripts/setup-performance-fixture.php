<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

$root = realpath(__DIR__."/..");
if ($root === false) throw new RuntimeException('Project root is unavailable.');
$options = getopt('', ['topics:', 'refresh-only']);
$topicCount = filter_var($options['topics'] ?? 10000, FILTER_VALIDATE_INT);
if ($topicCount === false || $topicCount < 10000 || $topicCount > 100000) {
    throw new InvalidArgumentException('--topics must be between 10000 and 100000.');
}

function fixture_path(string $relative, bool $directory = false): string
{
    global $root;
    if (!preg_match('~^(?:cache/performance-audit/(?:site|runtime-db))(?:/[A-Za-z0-9_.-]+)*$~D', $relative)
        || in_array('..', explode('/', $relative), true)) throw new RuntimeException('Fixture path is outside its owned directories.');
    $path = $root;
    $parts = explode('/', $relative);
    foreach ($parts as $index => $part) {
        $path .= DIRECTORY_SEPARATOR.$part;
        $mustBeDirectory = $directory || $index < count($parts) - 1;
        if (is_link($path)) throw new RuntimeException('Fixture paths cannot contain links.');
        if ($mustBeDirectory && !is_dir($path)) {
            if (!is_dir(dirname($path)) || !mkdir($path, 0700)) throw new RuntimeException('Cannot create fixture directory.');
        }
        if (file_exists($path)) {
            $resolved = realpath($path);
            if ($resolved === false || strcasecmp($resolved, $path) !== 0) throw new RuntimeException('Fixture realpath escaped its target.');
        }
    }
    return $path;
}

function fixture_write(string $relative, string $contents): void
{
    $path = fixture_path($relative);
    if (file_put_contents($path, $contents, LOCK_EX) === false) throw new RuntimeException('Cannot write fixture artifact.');
    @chmod($path, 0600);
}

$runtime = fixture_path('cache/performance-audit/runtime-db', true);
$site = fixture_path('cache/performance-audit/site', true);
if (strcasecmp((string)realpath($site), $root.DIRECTORY_SEPARATOR.'cache'.DIRECTORY_SEPARATOR.'performance-audit'.DIRECTORY_SEPARATOR.'site') !== 0) {
    throw new RuntimeException('Only the isolated performance-audit/site target is supported.');
}
foreach (['tmp', 'sessions', 'logs', 'results'] as $directory) fixture_path('cache/performance-audit/runtime-db/'.$directory, true);
foreach (['cache', 'database', 'uploads', 'logs'] as $directory) fixture_path('cache/performance-audit/site/'.$directory, true);
putenv('TEMP='.$runtime.'/tmp');
putenv('TMP='.$runtime.'/tmp');
putenv('TMPDIR='.$runtime.'/tmp');
putenv('LITEBBS_REDIS_HOST=');
putenv('LITEBBS_DB_PERSISTENT=0');
putenv('LITEBBS_ALLOW_TRUSTED_PLUGINS=1');
ini_set('open_basedir', $root);
ini_set('session.save_path', $runtime.'/sessions');
ini_set('upload_tmp_dir', $runtime.'/tmp');
ini_set('error_log', $runtime.'/logs/php-error.log');
ini_set('date.timezone', 'UTC');
date_default_timezone_set('UTC');

$manifestFile = fixture_path('cache/performance-audit/runtime-db/fixture.json');
$previous = is_file($manifestFile) ? json_decode((string)file_get_contents($manifestFile), true, 64, JSON_THROW_ON_ERROR) : null;
if (isset($options['refresh-only']) && empty($previous['ready'])) throw new RuntimeException('Create a fixture before --refresh-only.');

// Copy only application inputs, never the installed root database directory.
$sourceHashes = [];
foreach (['app', 'assets', 'templates', 'plugins'] as $directory) {
    if (is_link($root.'/'.$directory)) throw new RuntimeException('Source links are forbidden.');
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    fixture_path('cache/performance-audit/site/'.$directory, true);
    foreach ($iterator as $entry) {
        if ($entry->isLink()) throw new RuntimeException('Source links are forbidden.');
        $source = $entry->getPathname();
        $relative = str_replace('\\', '/', substr($source, strlen($root) + 1));
        $destination = fixture_path('cache/performance-audit/site/'.$relative, $entry->isDir());
        if ($entry->isFile()) {
            if (!copy($source, $destination)) throw new RuntimeException('Application copy failed.');
            $sourceHashes[$relative] = hash_file('sha256', $destination);
        }
    }
}
$modules = glob($root.'/scripts/runtime-*.php');
fixture_path('cache/performance-audit/site/scripts', true);
foreach (['index.php', '404.php', 'database/schema.sql', ...array_map(static fn(string $file): string => 'scripts/'.basename($file), $modules)] as $relative) {
    $source = $root.'/'.$relative;
    if (is_link($source) || !is_file($source)) throw new RuntimeException('Missing application input.');
    $destination = fixture_path('cache/performance-audit/site/'.$relative);
    if (!copy($source, $destination)) throw new RuntimeException('Application copy failed.');
    $sourceHashes[$relative] = hash_file('sha256', $destination);
}
ksort($sourceHashes);
// A new database must never reuse the preceding fixture's object/page cache.
$cache = fixture_path('cache/performance-audit/site/cache', true);
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cache, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($iterator as $entry) {
    $relative = str_replace('\\', '/', substr($entry->getPathname(), strlen($root) + 1));
    $path = fixture_path($relative, $entry->isDir());
    if ($entry->isDir() ? !rmdir($path) : !unlink($path)) throw new RuntimeException('Cannot clear isolated cache.');
}

$pdoOptions = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT=>2];
$admin = null;
$pdo = null;
$fixture = $previous ?? [];
try {
    if (!isset($options['refresh-only'])) {
        $adminCredentials = $previous['admin'] ?? ['host'=>'127.0.0.1', 'port'=>13387, 'user'=>'root', 'pass'=>''];
        if ($adminCredentials['host'] !== '127.0.0.1' || (int)$adminCredentials['port'] !== 13387) throw new RuntimeException('Unexpected admin endpoint.');
        $admin = new PDO('mysql:host=127.0.0.1;port=13387;charset=utf8mb4', $adminCredentials['user'], $adminCredentials['pass'], $pdoOptions);
        if (!str_contains((string)$admin->query('SELECT VERSION()')->fetchColumn(), 'MariaDB')) throw new RuntimeException('Expected the portable MariaDB instance.');
        $serverPaths = $admin->query('SELECT @@datadir AS datadir,@@tmpdir AS tmpdir,@@port AS port')->fetch();
        foreach (['datadir', 'tmpdir'] as $key) {
            $path = realpath((string)$serverPaths[$key]);
            if ($path === false || !str_starts_with(strtolower($path), strtolower($runtime.DIRECTORY_SEPARATOR))) throw new RuntimeException('Database files are outside runtime-db.');
        }
        if ($adminCredentials['pass'] === '') {
            $adminCredentials['pass'] = bin2hex(random_bytes(24));
            $fixture = ['ready'=>false, 'admin'=>$adminCredentials];
            fixture_write('cache/performance-audit/runtime-db/fixture.json', json_encode($fixture, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            $admin->exec('SET PASSWORD = PASSWORD('.$admin->quote($adminCredentials['pass']).')');
        }
        $name = 'audit_'.gmdate('Ymd_His').'_'.bin2hex(random_bytes(5));
        $dbUser = 'audit_'.bin2hex(random_bytes(5));
        $dbPassword = bin2hex(random_bytes(24));
        $admin->exec('CREATE DATABASE `'.$name.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $account = $admin->quote($dbUser)."@'127.0.0.1'";
        $admin->exec('CREATE USER '.$account.' IDENTIFIED BY '.$admin->quote($dbPassword));
        $admin->exec('GRANT ALL PRIVILEGES ON `'.str_replace('_', '\\_', $name).'`.* TO '.$account);
        $database = ['host'=>'127.0.0.1', 'port'=>13387, 'name'=>$name, 'user'=>$dbUser, 'pass'=>$dbPassword];
        $fixture = ['ready'=>false, 'created_at'=>gmdate('c'), 'admin'=>$adminCredentials, 'database'=>$database, 'site'=>$site];
        fixture_write('cache/performance-audit/runtime-db/fixture.json', json_encode($fixture, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $pdo = new PDO('mysql:host=127.0.0.1;port=13387;dbname='.$name.';charset=utf8mb4', $dbUser, $dbPassword, $pdoOptions);
        foreach (file($site.'/database/schema.sql', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $sql) {
            if (!preg_match('/^(?:CREATE TABLE|INSERT INTO)\s+.+;$/i', $sql) || substr_count($sql, ';') !== 1) throw new RuntimeException('Unexpected schema SQL.');
            $pdo->exec(substr($sql, 0, -1));
        }
        $password = bin2hex(random_bytes(20));
        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost'=>10]);
        $pdo->beginTransaction();
        $user = $pdo->prepare('INSERT INTO users(id,username,email,password_hash,role,created_at) VALUES(?,?,?,?,?,UTC_TIMESTAMP(6))');
        for ($id = 1; $id <= 30; $id++) $user->execute([$id, 'audit_user_'.$id, 'audit'.$id.'@example.test', $hash, $id === 1 ? 'admin' : 'member']);
        $category = $pdo->prepare('INSERT INTO categories(id,slug,title,description,position,is_visible) VALUES(?,?,?,?,?,?)');
        for ($id = 1; $id <= 10; $id++) $category->execute([$id, 'audit-category-'.$id, 'Audit Category '.$id, 'Isolated performance fixture', $id, $id === 10 ? 0 : 1]);
        $pdo->exec('INSERT INTO topics(id,category_id,user_id,slug,title,reply_count,view_count,last_post_id,is_pinned,is_locked,status,created_at,last_post_at)
            SELECT seq,1+MOD(seq-1,10),1+MOD(seq-1,30),CONCAT("audit-topic-",seq),CONCAT("Audit Topic ",seq),2,MOD(seq,1000),seq*3,
            IF(MOD(seq,499)=0,1,0),IF(MOD(seq,233)=0,1,0),IF(MOD(seq,97)=0,"deleted","normal"),
            DATE_ADD("2026-01-01",INTERVAL seq*3 SECOND),DATE_ADD("2026-01-01",INTERVAL seq*3+2 SECOND) FROM seq_1_to_'.$topicCount);
        $postCount = $topicCount * 3;
        $pdo->exec('INSERT INTO posts(id,topic_id,user_id,body_markdown,body_html,status,created_at)
            SELECT seq,1+FLOOR((seq-1)/3),1+MOD(FLOOR((seq-1)/3)+MOD(seq-1,3),30),CONCAT("Fixture post ",seq),
            CONCAT("<p>Fixture post ",seq,"</p>"),"normal",DATE_ADD("2026-01-01",INTERVAL (1+FLOOR((seq-1)/3))*3+MOD(seq-1,3) SECOND) FROM seq_1_to_'.$postCount);
        $pdo->exec('INSERT INTO topic_participants(topic_id,user_id,last_post_id) SELECT topic_id,user_id,MAX(id) FROM posts WHERE status="normal" GROUP BY topic_id,user_id');
        $pdo->exec('INSERT INTO notifications(user_id,actor_id,topic_id,coalesce_topic_id,post_id,kind,read_at,created_at)
            SELECT 1+MOD(seq-1,30),1+MOD(seq+4,30),1+MOD(seq-1,'.$topicCount.'),IF(MOD(seq,4)=0,NULL,1+MOD(seq-1,'.$topicCount.')),
            (1+MOD(seq-1,'.$topicCount.'))*3,"reply",IF(MOD(seq,4)=0,"2026-02-01",NULL),DATE_ADD("2026-02-01",INTERVAL seq SECOND) FROM seq_1_to_30000');
        $setting = $pdo->prepare('INSERT INTO settings(setting_key,setting_value,updated_at) VALUES(?,?,UTC_TIMESTAMP(6))');
        foreach (['post_interval'=>'0', 'topic_rate_max'=>'0', 'reply_rate_max'=>'0', 'registration_enabled'=>'0'] as $key=>$value) $setting->execute([$key, $value]);
        $theme = json_decode((string)file_get_contents($site.'/templates/defaultbbs/theme.json'), true, 32, JSON_THROW_ON_ERROR);
        $pdo->prepare('INSERT INTO themes(name,version,enabled,config_json) VALUES(?,?,1,JSON_OBJECT())')->execute(['defaultbbs', $theme['version']]);
        $pdo->commit();
        $config = $database + ['site'=>'LiteBBS Performance Audit', 'url'=>'http://127.0.0.1:18988', 'theme'=>'defaultbbs', 'locale'=>'zh-CN', 'key'=>bin2hex(random_bytes(32))];
        fixture_write('cache/performance-audit/site/database/config.php', "<?php\nreturn ".var_export($config, true).";\n");
        fixture_write('cache/performance-audit/site/database/install.lock', bin2hex(random_bytes(32))."\n");
        $fixture['counts'] = ['topics'=>$topicCount, 'posts'=>$postCount, 'users'=>30, 'notifications'=>30000];
        $fixture['accounts'] = [];
        foreach ([1, 2, 3] as $id) $fixture['accounts'][] = ['user_id'=>$id, 'username'=>'audit_user_'.$id, 'password'=>$password];
    }

    require $site.'/app/kernel.php';
    $pdo = db();
    $config = load_config();
    if ($config['host'] !== '127.0.0.1' || (int)$config['port'] !== 13387 || !preg_match('/^audit_[a-zA-Z0-9_]+$/D', $config['name'])) throw new RuntimeException('Refusing a non-audit database.');
    $fixture['core_migrations'] = migrate_performance_indexes($pdo);
    foreach (['markdown', 'site-stats'] as $id) {
        $manifest = json_decode((string)file_get_contents($site.'/plugins/'.$id.'/plugin.json'), true, 32, JSON_THROW_ON_ERROR);
        $fixture['plugin_migrations'][$id] = plugin_apply_migrations($pdo, $id, $site.'/plugins/'.$id, $manifest, null, true, true, true);
    }
    invalidate_many(['plugins', 'topics', 'categories', 'home-feed', 'settings', 'users']);
    reset_request_scoped_cache();
    extension_runtime_load();
    foreach (['markdown', 'site-stats'] as $id) if (!isset(extension_registry()['plugins'][$id])) throw new RuntimeException('Fixture plugin failed to boot: '.$id);
    $fixture['user_agent'] = 'LiteBBS-Performance-Audit/1.0';
    $fixture['session_save_path'] = $runtime.'/sessions';
    $fixture['base_url'] = $config['url'];
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_SERVER['HTTP_USER_AGENT'] = $fixture['user_agent'];
    configure_session();
    foreach ($fixture['accounts'] as &$account) {
        session_id('');
        $_COOKIE = [];
        login_user((int)$account['user_id']);
        $account['session_cookie'] = session_name().'='.session_id();
        $account['csrf'] = (string)$_SESSION['csrf'];
        $_COOKIE[session_name()] = session_id();
        reset_request_scoped_cache();
        if ((int)(current_user()['id'] ?? 0) !== (int)$account['user_id']) throw new RuntimeException('Fixture session did not authenticate.');
    }
    unset($account);
    $fixture['ready'] = true;
    $fixture['refreshed_at'] = gmdate('c');
    $fixture['source_hashes'] = $sourceHashes;
    $fixture['source_signature'] = hash('sha256', json_encode($sourceHashes, JSON_THROW_ON_ERROR));
    fixture_write('cache/performance-audit/runtime-db/fixture.json', json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    $summary = array_intersect_key($fixture, array_flip(['ready', 'created_at', 'refreshed_at', 'site', 'counts', 'source_signature', 'core_migrations', 'plugin_migrations', 'base_url']));
    $summary['database_name'] = $config['name'];
    $summary['credentials_file'] = $manifestFile;
    fixture_write('cache/performance-audit/runtime-db/results/fixture-summary.json', json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    echo json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
} finally {
    if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $pdo = null;
    $admin = null;
}
