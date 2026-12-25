<?php
declare(strict_types=1);

final class LiteBBSPluginLifecycle
{
    public static function migrate(PDO $pdo,string $id,string $pluginDirectory,array $manifest,?callable $logger=null,?bool $enabledAfter=null,bool $allowPending=false,bool $approvedByAdmin=false): array
    {

        if (!$approvedByAdmin) plugin_require_trusted_execution();
        if(!preg_match('/\A[a-z][a-z0-9_-]{1,31}\z/',$id)||($manifest['id']??'')!==$id||!preg_match('/\A\d+\.\d+\.\d+\z/',(string)($manifest['version']??'')))throw new RuntimeException('Plugin manifest is invalid.');
        if (is_link($pluginDirectory) || is_link($pluginDirectory.'/migrations')) throw new RuntimeException('Plugin migration directories cannot be symbolic links.');
        extension_validate_directory($pluginDirectory,'plugin',$id);
        $migrationDirectory=$pluginDirectory.'/migrations';
        $files=is_dir($migrationDirectory)?glob($migrationDirectory.'/*.php'):[];
        if ($files === false) throw new RuntimeException('Cannot list plugin migrations.');
        sort($files,SORT_STRING);
        $lockName=LITEBBS_PLUGIN_LIFECYCLE_LOCK;
        $lock=$pdo->prepare('SELECT GET_LOCK(?,30)');$lock->execute([$lockName]);
        if(!(bool)$lock->fetchColumn())throw new RuntimeException('Could not acquire plugin migration lock.');
        $applied=[];
        try{
            $existing = $pdo->prepare('SELECT name,version,enabled FROM plugins WHERE name=?');
            $existing->execute([$id]);
            $registration = $existing->fetch(PDO::FETCH_ASSOC);
            if ($registration && $registration['name'] !== $id) throw new RuntimeException('Plugin ID does not match its database registration.');
            if ($registration && version_compare($manifest['version'], $registration['version'], '<')) throw new RuntimeException('Plugin downgrades are not supported.');
            $prefix = 'plg_'.str_replace('-', '_', $id).'_';
            $tables = $manifest['database_tables'] ?? [];
            if (!is_array($tables)) throw new RuntimeException('Plugin database table declaration is invalid.');
            foreach ($tables as $table) {
                if (!is_string($table) || strlen($table) > 64 || !preg_match('/\A'.preg_quote($prefix, '/').'[a-z][a-z0-9_]*\z/', $table)) throw new RuntimeException('Plugin database table declaration is invalid.');
            }

            $recorded = $pdo->prepare('SELECT migration_id,checksum FROM plugin_migrations WHERE plugin_name=?');
            $recorded->execute([$id]);
            $checksums = $recorded->fetchAll(PDO::FETCH_KEY_PAIR);
            // An explicit admin upgrade is the trust boundary for a changed migration
            // file: the migration is already applied and will not run again, so refresh
            // its ledger checksum instead of blocking the upgrade forever.
            $rebased = [];
            $allowChecksumRebase = $approvedByAdmin && $registration && version_compare((string)$manifest['version'], (string)$registration['version'], '>');
            $pending = [];
            foreach ($files as $file) {
                $migrationId = basename($file, '.php');
                if (strlen($migrationId) > 128 || !preg_match('/\A\d{8}_\d{4}_[a-z0-9_]+\z/', $migrationId)) throw new RuntimeException('Invalid migration file: '.basename($file));
                $relative = 'migrations/'.basename($file);
                $resolved = extension_secure_runtime_file($pluginDirectory, $relative);
                $source = $resolved === null ? false : file_get_contents($resolved);
                if (!is_string($source)) throw new RuntimeException('Cannot read migration: '.$migrationId);
                $checksum = hash('sha256', $source);
                if (isset($checksums[$migrationId])) {
                    if (!hash_equals($checksums[$migrationId], $checksum)) {
                        if (!$allowChecksumRebase) throw new RuntimeException('Applied migration checksum changed: '.$migrationId);
                        error_log('plugin migration checksum re-baselined: '.$id.'/'.$migrationId);
                        $rebased[$migrationId] = $checksum;
                    }
                    continue;
                }
                extension_validate_migration_source($source, $relative, $prefix);
                $pending[$migrationId] = [$resolved, $checksum];
            }
            if ($pending && !$approvedByAdmin) throw new RuntimeException('Pending migrations require administrator approval.');

            $targetEnabled = $enabledAfter ?? (bool)($registration['enabled'] ?? false);
            // Do not disable an existing plugin until its pending migrations have
            // completed. A failed upgrade must leave the previously working state intact.
            $register=$pdo->prepare('INSERT INTO plugins(name,version,enabled,config_json,installed_at) VALUES(?,?,0,JSON_OBJECT(),UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE name=VALUES(name)');
            $register->execute([$id,(string)$manifest['version']]);
            foreach($pending as $migrationId => [$file, $checksum]){
                // Migrations execute as trusted PHP code before their returned SQL is checked.
                $currentChecksum = hash_file('sha256', $file);
                if (!is_string($currentChecksum) || !hash_equals($checksum, $currentChecksum)) throw new RuntimeException('Migration changed before execution: '.$migrationId);
                $statements=require $file;
                $executedChecksum=hash_file('sha256',$file);if(!is_string($executedChecksum)||!hash_equals($checksum,$executedChecksum))throw new RuntimeException('Migration changed while being executed: '.$migrationId);
                if(!is_array($statements)||!$statements||array_filter($statements,static fn(mixed $sql):bool=>!is_string($sql)||trim($sql)===''))throw new RuntimeException('Migration must return non-empty SQL statement array: '.$migrationId);
                $executableStatements = [];
                foreach($statements as $sql){
                    $normalized=preg_replace('/\s+/',' ',trim($sql));
                    if(!is_string($normalized)||str_contains($normalized,';')||preg_match('~/\*|--|#~',$normalized)||preg_match('/\b(?:DROP|RENAME|TRUNCATE|GRANT|REVOKE|LOAD DATA|INTO OUTFILE|INTO DUMPFILE)\b/i',$normalized))throw new RuntimeException('Plugin migration contains an unsafe SQL statement: '.$migrationId);
                    $ownedTable = '(?:'.preg_quote($prefix,'/').'[a-z][a-z0-9_]*)';
                    $isCreateTable = preg_match('/^CREATE TABLE\s+(?:IF NOT EXISTS\s+)?`?('.$ownedTable.')`?\s*\(/i',$normalized,$targetCreate) === 1;
                    $isAddColumn = preg_match('/^ALTER TABLE\s+`?('.$ownedTable.')`?\s+ADD(?: COLUMN)?\s+`?(?!INDEX\b|KEY\b|PRIMARY\b|UNIQUE\b|FULLTEXT\b|CONSTRAINT\b|FOREIGN\b|CHECK\b)[a-z][a-z0-9_]{0,63}`?\s+/i',$normalized,$targetColumn) === 1;
                    $isCreateIndex = preg_match('/^CREATE (?:UNIQUE )?INDEX\s+`?[a-z][a-z0-9_]{0,63}`?\s+ON\s+`?('.$ownedTable.')`?\s*\(/i',$normalized,$targetIndex) === 1;
                    if (!$isCreateTable && !$isAddColumn && !$isCreateIndex) throw new RuntimeException('Plugin migration may only create a table, add a column, or create an index on a plugin-owned table: '.$migrationId);
                    $migrationTable = $isCreateTable ? ($targetCreate[1] ?? '') : ($isAddColumn ? ($targetColumn[1] ?? '') : ($targetIndex[1] ?? ''));
                    if (!in_array($migrationTable, $tables, true)) throw new RuntimeException('Migration changes an undeclared table: '.$migrationId);
                    preg_match_all('/\bREFERENCES\s+`?([a-zA-Z0-9_]+)`?/i',$normalized,$references);
                    foreach($references[1]??[] as $identifier)if(!str_starts_with(strtolower($identifier),$prefix))throw new RuntimeException('Migration references an out-of-scope table: '.$migrationId);
                    $executable = $isCreateTable ? preg_replace('/^\s*CREATE\s+TABLE\s+(?!IF\s+NOT\s+EXISTS\b)/i','CREATE TABLE IF NOT EXISTS ',$sql,1) : $sql;
                    $object = null;
                    if ($isAddColumn && preg_match('/^ALTER TABLE\s+`?'.$ownedTable.'`?\s+ADD(?: COLUMN)?\s+`?((?!INDEX\b|KEY\b|PRIMARY\b|UNIQUE\b|FULLTEXT\b|CONSTRAINT\b|FOREIGN\b|CHECK\b)[a-z][a-z0-9_]{0,63})`?\s+/i', $normalized, $objectMatch)) $object = $objectMatch[1];
                    if ($isCreateIndex && preg_match('/^CREATE (?:UNIQUE )?INDEX\s+`?([a-z][a-z0-9_]{0,63})`?\s+ON\s+/i', $normalized, $objectMatch)) $object = $objectMatch[1];
                    $executableStatements[] = ['sql'=>is_string($executable) ? $executable : $sql, 'table'=>$migrationTable, 'object'=>$object, 'type'=>$isAddColumn ? 'column' : ($isCreateIndex ? 'index' : 'table')];
                }
                $objectExists = $pdo->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=? UNION ALL SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=? LIMIT 1');
                foreach ($executableStatements as $statement) {
                    if ($statement['type'] !== 'table') {
                        $column = $statement['type'] === 'column' ? $statement['object'] : '__none__';
                        $index = $statement['type'] === 'index' ? $statement['object'] : '__none__';
                        $objectExists->execute([$statement['table'],$column,$statement['table'],$index]);
                        if ($objectExists->fetchColumn()) continue;
                    }
                    $pdo->exec($statement['sql']);
                }
                $insert=$pdo->prepare('INSERT INTO plugin_migrations(plugin_name,migration_id,checksum,applied_at) VALUES(?,?,?,UTC_TIMESTAMP(6))');$insert->execute([$id,$migrationId,$checksum]);
                $applied[]=$migrationId;if($logger)$logger($migrationId);
            }
            $tableExists=$pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
            foreach($tables as $table){$tableExists->execute([$table]);if(!$tableExists->fetchColumn())throw new RuntimeException('Plugin migration did not create declared table: '.$table);}
            if ($rebased) {
                $updateChecksum=$pdo->prepare('UPDATE plugin_migrations SET checksum=? WHERE plugin_name=? AND migration_id=?');
                foreach ($rebased as $migrationId=>$sum) $updateChecksum->execute([$sum,$id,$migrationId]);
            }
            $finish=$pdo->prepare('UPDATE plugins SET version=?,enabled=? WHERE name=?');$finish->execute([(string)$manifest['version'],$targetEnabled?1:0,$id]);
        }finally{$release=$pdo->prepare('SELECT RELEASE_LOCK(?)');$release->execute([$lockName]);}
        if ($allowPending) {
            invalidate('plugin-config:'.$id);
            extension_invalidate('plugins');
        }
        return $applied;
    }

    public static function setEnabled(PDO $pdo,string $id,bool $enabled): void
    {

        $lockName=LITEBBS_PLUGIN_LIFECYCLE_LOCK;$lock=$pdo->prepare('SELECT GET_LOCK(?,30)');$lock->execute([$lockName]);if(!(bool)$lock->fetchColumn())throw new RuntimeException('Could not acquire plugin state lock.');
        try{$statement=$pdo->prepare('UPDATE plugins SET enabled=? WHERE name=?');$statement->execute([$enabled?1:0,$id]);}finally{$release=$pdo->prepare('SELECT RELEASE_LOCK(?)');$release->execute([$lockName]);}
    }

    public static function run(string $id, string $action, bool $preserveData = true, bool $approvedByAdmin = false): void
    {

        if (!preg_match('/\A[a-z][a-z0-9_-]{1,31}\z/', $id) || !in_array($action, ['install','upgrade','enable','disable','uninstall'], true)) throw new InvalidArgumentException('Invalid plugin lifecycle operation.');
        if (!h('SELECT GET_LOCK(?,30)', [LITEBBS_PLUGIN_LIFECYCLE_LOCK])->fetchColumn()) throw new RuntimeException('Could not acquire plugin lifecycle lock.');
        try {
            extension_apply_plugin_lifecycle($id, $action, $preserveData, $approvedByAdmin);
        } finally {
            h('SELECT RELEASE_LOCK(?)', [LITEBBS_PLUGIN_LIFECYCLE_LOCK]);
        }
    }

    public static function apply(string $id, string $action, bool $preserveData, bool $approvedByAdmin): void
    {

        $directory = LITEBBS_ROOT.'/plugins/'.$id;
        $manifest = extension_plugin_manifest($id);
        if (in_array($action, ['install','upgrade','enable'], true)) {
            if (!is_array($manifest)) throw new RuntimeException('Plugin manifest is unavailable.');
            extension_validate_directory($directory, 'plugin', $id);
        }
        $record = h('SELECT name,version,enabled FROM plugins WHERE name=?', [$id])->fetch() ?: null;
        if ($record && $record['name'] !== $id) throw new RuntimeException('Plugin ID does not match its database registration.');
        if ($action === 'install' && $record && (bool)$record['enabled']) throw new RuntimeException('Plugin is already installed.');
        if (in_array($action, ['upgrade','enable','disable','uninstall'], true) && !$record) throw new RuntimeException('Plugin is not installed.');
        if ($action === 'install') {
            $report = extension_dependency_report($id, $manifest, false);
            if (!$report['ok']) throw new RuntimeException(implode('；', $report['errors']));
            plugin_apply_migrations(db(), $id, $directory, $manifest, enabledAfter: false, approvedByAdmin: $approvedByAdmin);
        } elseif ($action === 'upgrade') {
            if (!version_compare((string)$manifest['version'], (string)$record['version'], '>')) throw new RuntimeException('Upgrade version must be newer than the installed version.');
            $report = extension_dependency_report($id, $manifest, false);
            if (!$report['ok']) throw new RuntimeException(implode('；', $report['errors']));
            plugin_apply_migrations(db(), $id, $directory, $manifest, approvedByAdmin: $approvedByAdmin);
        } elseif ($action === 'enable') {
            if ($manifest['version'] !== $record['version']) throw new RuntimeException('Register the deployed version before enabling it.');
            $report = extension_dependency_report($id, $manifest, true);
            if (!$report['ok']) throw new RuntimeException(implode('；', $report['errors']));
            plugin_apply_migrations(db(), $id, $directory, $manifest, enabledAfter: true, approvedByAdmin: $approvedByAdmin);
        } elseif ($action === 'disable') {
            extension_disable_plugin($id);
        } else {
            if (!$preserveData) {
                extension_purge_plugin($id, deleteDirectory: false, requireDisabled: is_dir($directory));
            } else {
                if ((bool)$record['enabled']) throw new RuntimeException('Uninstall requires the plugin to be disabled first.');
                h('DELETE FROM extension_jobs WHERE plugin_name=?', [$id]);
                h('DELETE FROM extension_job_failures WHERE plugin_name=?', [$id]);
                // Keep the migration ledger so retained tables are not migrated twice.
                plugin_set_enabled_state(db(), $id, false);
            }
        }
        invalidate('plugin-config:'.$id);
        extension_invalidate('plugins');
        audit('plugin.'.$action, 'plugin', null, ['name'=>$id, 'preserve_data'=>$preserveData]);
    }

    public static function disable(string $id): void
    {

        $dependents = [];
        foreach (extension_installed_plugin_versions() as $other => $record) {
            if (!$record['enabled'] || $other === $id) continue;
            $dependencies = extension_plugin_manifest($other)['dependencies'] ?? null;
            if (is_array($dependencies) && (array_key_exists($id, $dependencies) || in_array($id, $dependencies, true))) $dependents[] = $other;
        }
        if ($dependents) throw new RuntimeException('以下插件仍依赖它：'.implode('、', $dependents));
        plugin_set_enabled_state(db(), $id, false);
        self::runDisableCleanup($id);
    }

    private static function runDisableCleanup(string $id): void
    {

        $directory = LITEBBS_ROOT.'/plugins/'.$id;
        if (!is_dir($directory)) return;
        try {
            $manifest = extension_plugin_manifest($id);
            if (!is_array($manifest) || ($manifest['schema'] ?? null) !== 1 || ($manifest['id'] ?? '') !== $id) return;
            $entryFile = extension_v2_entry_file($directory, (string)($manifest['entry'] ?? ''));
            $class = (string)($manifest['class'] ?? '');
            if ($entryFile === null || !extension_class_name_valid($class)) return;
            extension_register_plugin_autoloader($id, $directory, $manifest);
            require_once $entryFile;
            if (!class_exists($class, false)) return;
            $plugin = new $class();
            if (!$plugin instanceof LiteBBSPlugin || !method_exists($plugin, 'onDisable')) return;
            $method = new ReflectionMethod($plugin, 'onDisable');
            if (!$method->isPublic() || $method->isStatic() || $method->getNumberOfRequiredParameters() > 0) return;
            $plugin->onDisable();
        } catch (Throwable $error) {
            error_log('plugin '.$id.' disable cleanup failed: '.$error->getMessage());
        }
    }

    public static function tablesForPurge(string $id, ?string $installedVersion): array
    {

        $prefix = 'plg_'.str_replace('-', '_', $id).'_';
        $candidates = h('SELECT table_name AS name, table_type AS type FROM information_schema.tables WHERE table_schema=DATABASE() AND LOWER(LEFT(table_name, ?))=?', [strlen($prefix), $prefix])->fetchAll();
        if (!$candidates) return [];

        $manifest = extension_plugin_manifest($id);
        if ($installedVersion === null || ($manifest['schema'] ?? null) !== 1 || ($manifest['id'] ?? null) !== $id || ($manifest['version'] ?? null) !== $installedVersion || !is_array($manifest['database_tables'] ?? null)) {
            throw new RuntimeException('Cannot verify table ownership without a manifest matching the installed plugin.');
        }

        $otherPrefixes = [];
        $known = array_keys(extension_installed_plugin_versions());
        foreach (new DirectoryIterator(LITEBBS_ROOT.'/plugins') as $directory) {
            if ($directory->isDir() && !$directory->isDot()) $known[] = $directory->getFilename();
        }
        foreach ($known as $other) {
            if ($other !== $id && preg_match('/\A[a-z][a-z0-9_-]{1,31}\z/', strtolower($other))) $otherPrefixes[] = 'plg_'.str_replace('-', '_', strtolower($other)).'_';
        }
        $tables = [];
        foreach ($candidates as $candidate) {
            $table = $candidate['name'];
            foreach ($otherPrefixes as $otherPrefix) {
                if (str_starts_with(strtolower($table), $otherPrefix)) throw new RuntimeException('Plugin table ownership is ambiguous: '.$table);
            }
            if ($candidate['type'] !== 'BASE TABLE' || strlen($table) > 64 || !preg_match('/\A'.preg_quote($prefix, '/').'[a-z][a-z0-9_]*\z/', $table) || !in_array($table, $manifest['database_tables'], true)) {
                throw new RuntimeException('Cannot verify ownership of plugin database object: '.$table);
            }
            $tables[] = $table;
        }
        return $tables;
    }

    public static function removeStorage(string $id): void
    {

        if (!preg_match('/^[a-z][a-z0-9_-]{1,31}$/', $id)) throw new InvalidArgumentException('Invalid plugin ID.');
        $directory = LITEBBS_ROOT.'/uploads/plugin/'.$id;
        if (is_dir($directory) || is_link($directory)) remove_tree($directory);
        if (file_exists($directory) || is_link($directory)) throw new RuntimeException('Plugin storage could not be fully removed.');
    }

    public static function purge(string $id, bool $deleteDirectory = true, bool $requireDisabled = false): void
    {

        if (!preg_match('/\A[a-z][a-z0-9_-]{1,31}\z/', $id)) throw new InvalidArgumentException('Invalid plugin ID.');
        if (!h('SELECT GET_LOCK(?,30)', [LITEBBS_PLUGIN_LIFECYCLE_LOCK])->fetchColumn()) throw new RuntimeException('Could not acquire plugin purge lock.');
        try {
            $record = h('SELECT name,version,enabled FROM plugins WHERE name=?', [$id])->fetch();
            if ($record && $record['name'] !== $id) throw new RuntimeException('Plugin ID does not match its database registration.');
            if ($requireDisabled && !empty($record['enabled'])) throw new RuntimeException('Uninstall requires the plugin to be disabled first.');
            $tables = extension_plugin_tables_for_purge($id, $record['version'] ?? null);
            if (!empty($record['enabled'])) extension_disable_plugin($id);
            elseif ($record) self::runDisableCleanup($id);
            if ($tables) h('DROP TABLE '.implode(', ', array_map(static fn(string $table): string => '`'.$table.'`', $tables)));
            extension_remove_plugin_storage($id);
            if ($deleteDirectory) {
                $directory = LITEBBS_ROOT.'/plugins/'.$id;
                remove_tree($directory);
                if (file_exists($directory) || is_link($directory)) throw new RuntimeException('Plugin directory could not be fully removed.');
            }
            $pdo = db();
            $pdo->beginTransaction();
            try {
                h('DELETE FROM extension_jobs WHERE plugin_name=?', [$id]);
                h('DELETE FROM extension_job_failures WHERE plugin_name=?', [$id]);
                h('DELETE FROM plugin_user_field_values WHERE plugin_name=?', [$id]);
                h('DELETE FROM plugin_search_documents WHERE plugin_name=?', [$id]);
                h('DELETE FROM plugins WHERE name=?', [$id]);
                $pdo->commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            }
        } finally {
            h('SELECT RELEASE_LOCK(?)', [LITEBBS_PLUGIN_LIFECYCLE_LOCK]);
        }
        invalidate('plugin-config:'.$id);
        extension_invalidate('plugins');
        if ($deleteDirectory) audit('plugin.purged', 'plugin', null, ['name'=>$id]);
    }
}
