<?php
declare(strict_types=1);

namespace UploadResourceFixture {
    const FILEINFO_MIME_TYPE = 16;
    interface LiteBBSPlugin { public function boot(PluginContext $context): void; }
    final class PluginPreloadContext {
        public array $values = [];
        public function put(string $key, mixed $value): void { $this->values[$key] = $value; }
    }
    final class finfo { public function __construct(int $flags) {} public function file(string $path): string { return 'image/png'; } }
    function require_post(): void {}
    function current_user(): array { return ['id'=>1]; }
    function limit_action(mixed ...$args): void {}
    function extension_event_async(mixed ...$args): void { $GLOBALS['uploadEvents']++; }
    function invalidate_user_cache(int $id): void { invalidate('unread-user:'.$id); }
    function invalidate(string $key): void { $GLOBALS['uploadInvalidations'][] = $key; }
    function db(): \PDO { return \db(); }
    function h(string $sql, array $args = []): \PDOStatement { return \h($sql, $args); }
    function fail(int $status, string $message): never { throw new \RuntimeException($message, $status); }
    function redirect(string $url): never { throw new \UploadRedirect($url); }
    function error_log(string $message): bool { $GLOBALS['uploadLogs'][] = $message; return true; }
    function is_uploaded_file(string $path): bool { return is_file($path); }
    function move_uploaded_file(string $from, string $to): bool { return rename($from, $to); }
    function register_shutdown_function(callable $callback, mixed ...$args): void { $GLOBALS['uploadShutdown'][] = static fn() => $callback(...$args); }
    function getimagesize(string $path): array { return [1, 1]; }
    function function_exists(string $name): bool { return in_array($name, ['imagecreatefromstring', 'imagepng'], true) || \function_exists($name); }
    function imagecreatefromstring(string $contents): int { return 1; }
    function imagesx(int $image): int { return 1; }
    function imagesy(int $image): int { return 1; }
    function imagecreatetruecolor(int $width, int $height): int { return 1; }
    function imagealphablending(int $image, bool $enabled): bool { return true; }
    function imagesavealpha(int $image, bool $enabled): bool { return true; }
    function imagecopyresampled(mixed ...$args): bool { return true; }
    function imagedestroy(int $image): bool { return true; }
    function imagepng(int $image, string $path, int $quality): bool {
        file_put_contents($path, 'fixture PNG');
        return empty($GLOBALS['uploadSaveFailure']);
    }
}

namespace {
    if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
    if (!extension_loaded('pdo_sqlite')) throw new RuntimeException('Run with the project-local pdo_sqlite extension enabled.');

    final class UploadRedirect extends RuntimeException {}
    function upload_check(bool $condition, string $message): void {
        if (!$condition) throw new RuntimeException($message);
        $GLOBALS['uploadChecks']++;
    }

    // Execute production definitions with only filesystem roots and external I/O
    // substituted. No application bootstrap, live config, or source assertions.
    function upload_fixture_code(string $source, string $directory, ?int $kind = null, string $name = ''): string {
        $tokens = token_get_all($source);
        $start = 0; $end = count($tokens);
        if ($kind !== null) {
            $start = -1;
            foreach ($tokens as $index=>$token) {
                if (!is_array($token) || $token[0] !== $kind) continue;
                $next = $index + 1;
                while (isset($tokens[$next]) && is_array($tokens[$next]) && $tokens[$next][0] === T_WHITESPACE) $next++;
                if (($tokens[$next][1] ?? '') === $name) { $start = $index; break; }
            }
            if ($start < 0) throw new RuntimeException('Missing production definition: '.$name);
            $depth = 0; $opened = false;
            for ($index = $start; $index < $end; $index++) {
                if ($tokens[$index] === '{') { $depth++; $opened = true; }
                elseif (is_array($tokens[$index]) && in_array($tokens[$index][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) $depth++;
                elseif ($tokens[$index] === '}' && --$depth === 0 && $opened) { $end = $index + 1; break; }
            }
        }
        $result = '';
        for ($index = $start; $index < $end; $index++) {
            $token = $tokens[$index];
            if (!is_array($token)) $result .= $token;
            elseif ($token[0] === T_DIR) $result .= var_export($directory, true);
            elseif ($token[0] === T_DECLARE) { while ($tokens[$index] !== ';') $index++; }
            elseif ($token[0] !== T_OPEN_TAG) $result .= $token[1];
        }
        return $result;
    }

    final class UploadPdo extends PDO {
        public static ?self $userLock = null;
        public array $queries = [];
        public bool $pauseAvatarRead = false;
        public bool $failUpdate = false;
        public bool $failInsert = false;
        public bool $failProbe = false;
        public string $commitMode = '';

        public function __construct(string $file) {
            parent::__construct('sqlite:'.$file, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
            $this->exec('PRAGMA temp_store=MEMORY');
            $this->sqliteCreateFunction('fixture_utc', static fn(): string => '2026-12-07 00:00:00');
            $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [UploadStatement::class, [$this]]);
        }
        public function prepare(string $query, array $options = []): PDOStatement|false {
            $marks = substr_count($query, '?');
            if ($marks > 501) throw new RuntimeException('Unbounded native prepare: '.$marks.' placeholders.');
            $statement = parent::prepare(str_replace([' FOR UPDATE', 'UTC_TIMESTAMP(6)'], ['', 'fixture_utc()'], $query), $options);
            $statement->original = $query;
            return $statement;
        }
        public function commit(): bool {
            if ($this->commitMode === 'throw-before') throw new RuntimeException('Commit rejected before completion.');
            $result = parent::commit();
            if (self::$userLock === $this) self::$userLock = null;
            if ($this->commitMode === 'throw-after') throw new RuntimeException('Commit acknowledgement lost.');
            return $this->commitMode === 'false-after' ? false : $result;
        }
        public function rollBack(): bool {
            $result = parent::rollBack();
            if (self::$userLock === $this) self::$userLock = null;
            return $result;
        }
    }
    final class UploadStatement extends PDOStatement {
        public string $original = '';
        protected function __construct(private UploadPdo $database) {}
        public function execute(?array $params = null): bool {
            $sql = $this->original ?: $this->queryString;
            $this->database->queries[] = [$sql, count($params ?? [])];
            if ($this->database->failUpdate && str_starts_with($sql, 'UPDATE users SET avatar_path=')) throw new RuntimeException('Avatar write failed.');
            if ($this->database->failInsert && str_starts_with($sql, 'INSERT INTO plg_zip_remote_attachments_files')) throw new RuntimeException('ZIP insert failed.');
            if ($this->database->failProbe && str_starts_with($sql, 'SELECT 1 FROM plg_zip_remote_attachments_files WHERE post_id=')) throw new RuntimeException('ZIP reference lookup unavailable.');
            if (str_starts_with($sql, 'SELECT avatar_path FROM users') && str_ends_with($sql, ' FOR UPDATE')) {
                upload_check($this->database->inTransaction(), 'Avatar lock ran outside a transaction.');
                while (UploadPdo::$userLock !== null && UploadPdo::$userLock !== $this->database) Fiber::suspend('waiting');
                UploadPdo::$userLock = $this->database;
            }
            return parent::execute($params);
        }
        public function fetchColumn(int $column = 0): mixed {
            $result = parent::fetchColumn($column);
            if ($this->database->pauseAvatarRead && str_starts_with($this->original, 'SELECT avatar_path FROM users')) {
                $this->database->pauseAvatarRead = false;
                Fiber::suspend('read');
            }
            return $result;
        }
    }
    function db(): PDO { return $GLOBALS['uploadDatabase']; }
    function h(string $sql, array $args = []): PDOStatement {
        $statement = db()->prepare($sql); $statement->execute($args); return $statement;
    }
    function upload_avatar_request(): void {
        $request = new \LiteBBS\Framework\Request('POST', '/avatar/upload', [], [], ['avatar'=>['tmp_name'=>$GLOBALS['uploadRoot'].'/input.png', 'size'=>11, 'error'=>UPLOAD_ERR_OK]], [], [], []);
        try { \UploadResourceFixture\handle_community_routes($request); }
        catch (UploadRedirect $redirect) { upload_check($redirect->getMessage() === '/me?tab=profile', 'Avatar redirect changed.'); }
    }
    function upload_run_shutdown(): void {
        // The ZIP listener retains a destructor guard in the plugin request
        // cache until teardown instead of registering a shutdown callback.
        $cache =& \UploadResourceFixture\zip_attachment_request_cache();
        $guards = $cache['upload_cleanup'] ?? [];
        $cache['upload_cleanup'] = [];
        unset($guards);
        gc_collect_cycles();
        $callbacks = $GLOBALS['uploadShutdown']; $GLOBALS['uploadShutdown'] = [];
        foreach ($callbacks as $callback) $callback();
    }
    function upload_reset_avatar(UploadPdo $database): void {
        $GLOBALS['uploadDatabase'] = $database;
        $database->commitMode = ''; $database->failUpdate = false;
        foreach (glob($GLOBALS['uploadRoot'].'/uploads/avatars/*') as $file) unlink($file);
        file_put_contents($GLOBALS['uploadRoot'].'/uploads/avatars/old.png', 'old');
        $database->exec('UPDATE users SET avatar_path="old.png" WHERE id=1');
        $GLOBALS['uploadEvents'] = 0;
    }
    function upload_zip_create(int $postId): string {
        $tmp = $GLOBALS['uploadRoot'].'/zip-'.$postId;
        file_put_contents($tmp, 'fixture ZIP');
        $event = ['post_id'=>$postId, 'user'=>['id'=>1], 'post'=>[], 'files'=>['plugin_zip_attachment'=>['tmp_name'=>$tmp]]];
        $cache =& \UploadResourceFixture\zip_attachment_request_cache();
        $cache['prepared'][\UploadResourceFixture\zip_attachment_prepare_key($event)] = ['kind'=>'upload', 'remote'=>'', 'name'=>'test.zip', 'size'=>11, 'hash'=>hash('sha256', 'fixture ZIP'), 'mode'=>'login', 'points'=>0, 'tmp_name'=>$tmp];
        \UploadResourceFixture\zip_attachment_create($event);
        return (string)h('SELECT storage_name FROM plg_zip_remote_attachments_files WHERE post_id=?', [$postId])->fetchColumn();
    }
    function upload_remove_fixture(string $directory): void {
        foreach (new DirectoryIterator($directory) as $entry) {
            if ($entry->isDot()) continue;
            if ($entry->isDir() && !$entry->isLink()) upload_remove_fixture($entry->getPathname());
            else unlink($entry->getPathname());
        }
        rmdir($directory);
    }

    $root = (string)realpath(__DIR__."/..");
    $fixture = $root.'/cache/upload-resources-'.bin2hex(random_bytes(8));
    if (!is_dir($root.'/cache')) throw new RuntimeException('Project cache directory is missing.');
    mkdir($fixture, 0700);
    $GLOBALS['uploadRoot'] = $fixture;
    $GLOBALS['uploadShutdown'] = []; $GLOBALS['uploadLogs'] = []; $GLOBALS['uploadChecks'] = 0; $GLOBALS['uploadEvents'] = 0;
    $database = null; $second = null;
    try {
        mkdir($fixture.'/uploads'); mkdir($fixture.'/uploads/avatars');
        // The plugin resolves its upload root through __DIR__/../../..; the
        // synthetic tree must exist or realpath() silently yields C:\uploads.
        mkdir($fixture.'/plugins/zip-remote-attachments/src', 0700, true);
        file_put_contents($fixture.'/input.png', 'fixture PNG');
        $core = file_get_contents($root.'/app/core.php');
        eval('namespace LiteBBS\\Framework; '.upload_fixture_code($core, $fixture.'/app', T_CLASS, 'Request'));
        eval('namespace LiteBBS\\Application; use PDO; '.upload_fixture_code($core, $fixture.'/app', T_CLASS, 'AttachmentService'));
        $imports = 'namespace UploadResourceFixture; use PDO; use Throwable; use RuntimeException; const LITEBBS_ROOT = '.var_export($fixture, true).'; ';
        eval($imports.upload_fixture_code($core, $fixture.'/app', T_FUNCTION, 'handle_community_routes'));
        $pluginImports = 'namespace UploadResourceFixture; use PDO; use Throwable; use RuntimeException; ';
        eval($pluginImports.upload_fixture_code(file_get_contents($root.'/plugins/zip-remote-attachments/src/Plugin.php'), $fixture.'/plugins/zip-remote-attachments/src'));

        $database = new UploadPdo($fixture.'/fixture.sqlite');
        $GLOBALS['uploadDatabase'] = $database;
        $database->exec('CREATE TABLE users(id INTEGER PRIMARY KEY,avatar_path TEXT); INSERT INTO users VALUES(1,"old.png")');
        $database->exec('CREATE TABLE post_attachments(id INTEGER PRIMARY KEY,post_id INTEGER,storage_name TEXT,status TEXT,deleted_at TEXT)');
        $database->exec('CREATE TABLE plg_zip_remote_attachments_files(id INTEGER PRIMARY KEY AUTOINCREMENT,post_id INTEGER,user_id INTEGER,source_kind TEXT,storage_name TEXT,remote_url TEXT,original_name TEXT,file_size INTEGER,sha256 TEXT,access_mode TEXT,point_cost INTEGER,status TEXT DEFAULT "active",created_at TEXT)');
        $database->exec('CREATE INDEX zip_post_status ON plg_zip_remote_attachments_files(post_id,status)');
        $database->exec('CREATE TABLE plg_zip_remote_attachments_grants(user_id INTEGER,attachment_id INTEGER)');

        upload_reset_avatar($database);
        $second = new UploadPdo($fixture.'/fixture.sqlite');
        $database->pauseAvatarRead = true;
        $GLOBALS['uploadInvalidations'] = [];
        $firstRequest = new Fiber(static function () use ($database): void { $GLOBALS['uploadDatabase'] = $database; upload_avatar_request(); });
        $secondRequest = new Fiber(static function () use ($second): void { $GLOBALS['uploadDatabase'] = $second; upload_avatar_request(); });
        upload_check($firstRequest->start() === 'read', 'First avatar request did not reach its locked read.');
        upload_check($secondRequest->start() === 'waiting', 'Concurrent avatar replacement did not wait for the user lock.');
        upload_check(is_file($fixture.'/uploads/avatars/old.png'), 'Old avatar was removed before commit.');
        $GLOBALS['uploadDatabase'] = $database; $firstRequest->resume();
        $firstAvatar = (string)$database->query('SELECT avatar_path FROM users WHERE id=1')->fetchColumn();
        upload_check(is_file($fixture.'/uploads/avatars/'.$firstAvatar), 'First committed avatar is missing.');
        $GLOBALS['uploadDatabase'] = $second; $secondRequest->resume();
        $finalAvatar = (string)$second->query('SELECT avatar_path FROM users WHERE id=1')->fetchColumn();
        upload_check($firstRequest->isTerminated() && $secondRequest->isTerminated() && $firstAvatar !== $finalAvatar, 'Concurrent avatar requests did not finish.');
        upload_check(array_map('basename', glob($fixture.'/uploads/avatars/*')) === [$finalAvatar], 'Concurrent avatar replacements left an orphan.');
        upload_check(array_count_values($GLOBALS['uploadInvalidations']) === ['unread-user:1'=>2, 'profile-user:1'=>2], 'Committed avatars did not refresh both user caches.');

        foreach (['write-failure', 'throw-before', 'throw-after', 'false-after'] as $mode) {
            upload_reset_avatar($database);
            $database->failUpdate = $mode === 'write-failure';
            $database->commitMode = $mode;
            try { upload_avatar_request(); throw new LogicException('Avatar failure was not injected.'); }
            catch (RuntimeException $error) { if ($error instanceof LogicException) throw $error; }
            $avatar = (string)$database->query('SELECT avatar_path FROM users WHERE id=1')->fetchColumn();
            upload_check(is_file($fixture.'/uploads/avatars/'.$avatar), 'Failure cleanup deleted a referenced avatar: '.$mode);
            upload_check(is_file($fixture.'/uploads/avatars/old.png') && $GLOBALS['uploadEvents'] === 0, 'Failed upload deleted the old avatar or emitted success.');
            upload_check(count(glob($fixture.'/uploads/avatars/*')) === (in_array($mode, ['throw-after', 'false-after'], true) ? 2 : 1), 'Avatar rollback/uncertain-commit cleanup changed: '.$mode);
        }
        upload_reset_avatar($database);
        $GLOBALS['uploadSaveFailure'] = true;
        try { upload_avatar_request(); throw new LogicException('PNG failure was not injected.'); }
        catch (RuntimeException $error) { if ($error instanceof LogicException) throw $error; }
        $GLOBALS['uploadSaveFailure'] = false;
        upload_check(count(glob($fixture.'/uploads/avatars/*')) === 1, 'Failed PNG encoding left a partial file.');
        $database->beginTransaction();
        try { upload_avatar_request(); throw new LogicException('Nested avatar transaction was accepted.'); }
        catch (RuntimeException $error) { if ($error instanceof LogicException) throw $error; }
        upload_check($database->inTransaction() && count(glob($fixture.'/uploads/avatars/*')) === 1, 'Avatar upload disturbed the outer transaction.');
        $database->rollBack();
        echo "Avatar concurrency and failure checks passed.\n";

        $ids = array_merge(range(1, 66010), [0, -1, 500, '501']);
        foreach ([[1,'same','active'], [500,'','active'], [501,'same','active'], [1001,null,'active'], [66010,'tail','active'], [66009,'deleted','deleted'], [70000,'outside','active']] as $row) h('INSERT INTO post_attachments(post_id,storage_name,status) VALUES(?,?,?)', $row);
        $service = new \LiteBBS\Application\AttachmentService();
        upload_check($service->markPostsDeleted([0,-1]) === [], 'Empty attachment deletion changed.');
        $database->beginTransaction();
        $files = $service->markPostsDeleted($ids);
        upload_check($files === ['same','same','tail'], 'Chunked deletion lost duplicate/nonempty storage names.');
        upload_check((int)$database->query('SELECT COUNT(*) FROM post_attachments WHERE post_id IS NULL AND status="deleted"')->fetchColumn() === 5 && $database->inTransaction(), 'Attachment rows were not detached inside the caller transaction.');
        $database->rollBack();
        upload_check((int)$database->query('SELECT COUNT(*) FROM post_attachments WHERE status="active"')->fetchColumn() === 6, 'Attachment rollback did not restore rows.');
        $database->beginTransaction(); $service->markPostsDeleted($ids); $database->commit();
        upload_check((int)h('SELECT COUNT(*) FROM post_attachments WHERE post_id=? AND status="active"', [70000])->fetchColumn() === 1, 'Chunked deletion touched an unrequested post.');
        echo "66,010-ID attachment deletion checks passed.\n";

        foreach (['commit', 'commit-uncertain', 'outer-rollback', 'active-transaction', 'lookup-failure'] as $index=>$mode) {
            $postId = 80000 + $index;
            $database->beginTransaction();
            $storage = upload_zip_create($postId);
            $path = $fixture.'/uploads/plugin-zip/'.$storage;
            $guards =& \UploadResourceFixture\zip_attachment_request_cache();
            upload_check(is_file($path) && count($guards['upload_cleanup'] ?? []) === 1, 'ZIP listener did not retain and track its moved file: storage='.var_export($storage, true).' exists='.(is_file($path) ? 'yes' : 'no').' guards='.count($guards['upload_cleanup'] ?? []).' logs='.implode(' | ', $GLOBALS['uploadLogs']));
            if ($mode === 'commit') $database->commit();
            elseif ($mode === 'commit-uncertain') {
                $database->commitMode = 'throw-after';
                try { $database->commit(); throw new LogicException('ZIP commit uncertainty was not injected.'); }
                catch (RuntimeException) {}
                $database->commitMode = '';
            }
            elseif ($mode === 'outer-rollback' || $mode === 'lookup-failure') $database->rollBack();
            $database->failProbe = $mode === 'lookup-failure';
            upload_run_shutdown();
            upload_check(is_file($path) === ($mode !== 'outer-rollback'), 'ZIP cleanup removed a live/uncertain file or retained a confirmed orphan: '.$mode);
            $database->failProbe = false;
            if ($database->inTransaction()) $database->rollBack();
            if (is_file($path)) unlink($path);
            h('DELETE FROM plg_zip_remote_attachments_files WHERE post_id=?', [$postId]);
        }
        $database->beginTransaction(); $database->failInsert = true;
        try { upload_zip_create(81000); throw new LogicException('ZIP insert failure was not injected.'); }
        catch (RuntimeException $error) { if ($error instanceof LogicException) throw $error; }
        $database->failInsert = false;
        upload_check(count(glob($fixture.'/uploads/plugin-zip/*')) === 1, 'ZIP callback cleaned up before its enclosing rollback.');
        $database->rollBack(); upload_run_shutdown();
        upload_check(glob($fixture.'/uploads/plugin-zip/*') === [] && count($GLOBALS['uploadLogs']) === 1, 'ZIP insertion rollback or fail-safe logging changed.');
        echo "ZIP outer rollback, commit, and uncertainty checks passed.\n";

        foreach ([[1,'first'], [501,'middle'], [66010,'last'], [70000,'outside']] as [$postId,$storage]) {
            file_put_contents($fixture.'/uploads/plugin-zip/'.$storage, $storage);
            h('INSERT INTO plg_zip_remote_attachments_files(post_id,user_id,source_kind,storage_name,access_mode) VALUES(?,1,"upload",?,"login")', [$postId,$storage]);
        }
        $grantId = (int)h('SELECT id FROM plg_zip_remote_attachments_files WHERE post_id=?', [66010])->fetchColumn();
        h('INSERT INTO plg_zip_remote_attachments_grants(user_id,attachment_id) VALUES(1,?)', [$grantId]);
        $view = ['posts'=>array_map(static fn(int $id): array => ['id'=>$id], range(1,66010)), 'viewer'=>['id'=>1]];
        $preload = new \UploadResourceFixture\PluginPreloadContext();
        \UploadResourceFixture\zip_attachment_preload($view, $preload);
        upload_check(array_keys($preload->values['attachments']['files']) === [1,501,66010] && $preload->values['attachments']['grants'] === [$grantId=>true], 'Chunked ZIP preloads lost attachments or grants.');
        $database->beginTransaction(); \UploadResourceFixture\zip_attachment_mark_posts_removed($ids); $database->rollBack();
        upload_check((int)$database->query('SELECT COUNT(*) FROM plg_zip_remote_attachments_files WHERE status="active"')->fetchColumn() === 4 && is_file($fixture.'/uploads/plugin-zip/first'), 'ZIP marking did not roll back independently of physical deletion.');
        $database->beginTransaction(); \UploadResourceFixture\zip_attachment_mark_posts_removed($ids); $database->commit();
        $database->beginTransaction(); \UploadResourceFixture\zip_attachment_delete_removed_files($ids); $database->commit();
        upload_check(array_map('basename', glob($fixture.'/uploads/plugin-zip/*')) === ['outside'] && (int)$database->query('SELECT COUNT(*) FROM plg_zip_remote_attachments_files')->fetchColumn() === 1, 'ZIP deletion missed a chunk or deleted an unrequested file.');
        \UploadResourceFixture\zip_attachment_delete_removed_files($ids);
        upload_check((int)$database->query('SELECT COUNT(*) FROM plg_zip_remote_attachments_files')->fetchColumn() === 1, 'Retried ZIP deletion changed unrelated rows.');
        echo "66,010-ID ZIP preload, deletion, and retry checks passed.\n";
        echo 'Upload resource checks passed ('.$GLOBALS['uploadChecks']." assertions).\n";
    } finally {
        $GLOBALS['uploadShutdown'] = [];
        foreach ([$database, $second] as $connection) if ($connection instanceof PDO && $connection->inTransaction()) $connection->rollBack();
        unset($connection, $firstRequest, $secondRequest, $preload, $service, $error);
        $GLOBALS['uploadDatabase'] = null; UploadPdo::$userLock = null;
        $database = null; $second = null;
        gc_collect_cycles();
        if (is_dir($fixture)) upload_remove_fixture($fixture);
    }
}
