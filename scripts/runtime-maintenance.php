<?php
declare(strict_types=1);

final class LiteBBSMaintenance
{
    public static function migrate_topic_last_post_pointer(?PDO $pdo=null): bool {
        return \LiteBBS\Database\Migration::run($pdo ?? db(), 'litebbs:topic-last-post-pointer', static function (PDO $pdo): bool {
            $column=$pdo->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name="topics" AND column_name="last_post_id" LIMIT 1');$column->execute();
            $applied=$pdo->prepare('SELECT 1 FROM schema_migrations WHERE version=? LIMIT 1');$applied->execute(['3.2.0-last-post-pointer']);
            $hasColumn=(bool)$column->fetchColumn();
            // The ledger is the completion marker, not the column: a crashed upgrade
            // can leave the column in place before the backfill runs, and reruns must
            // still repair the data instead of reporting success.
            if ($hasColumn && $applied->fetchColumn()) { write_cache('schema:topics:last-post-pointer',[true],300); return false; }
            if (!$hasColumn) $pdo->exec('ALTER TABLE topics ADD COLUMN last_post_id BIGINT UNSIGNED NULL AFTER view_count');
            // Correlated form keeps the backfill valid on both MySQL and SQLite.
            $pdo->exec('UPDATE topics SET last_post_id=(SELECT MAX(p.id) FROM posts p WHERE p.topic_id=topics.id AND p.status="normal")');
            \LiteBBS\Database\Migration::record($pdo, '3.2.0-last-post-pointer');
            write_cache('schema:topics:last-post-pointer',[true],300);
            return true;
        });
    }
    public static function private_messages_sender_index_available(?PDO $pdo=null): bool {
        return database_index_available($pdo ?? db(), 'private_messages', 'ix_messages_sender');
    }
    public static function migrate_private_messages_sender_index(?PDO $pdo=null): bool {
        return \LiteBBS\Database\Migration::run($pdo ?? db(), 'litebbs:private-messages-sender-index', static function (PDO $pdo): bool {
            if (private_messages_sender_index_available($pdo)) return false;
            $pdo->exec('ALTER TABLE private_messages ADD INDEX ix_messages_sender (sender_id,id)');
            \LiteBBS\Database\Migration::record($pdo, '3.3.0-private-messages-sender-index');
            return true;
        });
    }
    public static function private_messages_conversation_reverse_index_available(?PDO $pdo=null): bool {
        return database_index_available($pdo ?? db(), 'private_messages', 'ix_messages_conversation_reverse');
    }
    public static function migrate_private_messages_conversation_reverse_index(?PDO $pdo=null): bool {
        return \LiteBBS\Database\Migration::run($pdo ?? db(), 'litebbs:private-messages-conversation-reverse-index', static function (PDO $pdo): bool {
            if (private_messages_conversation_reverse_index_available($pdo)) return false;
            $pdo->exec('ALTER TABLE private_messages ADD INDEX ix_messages_conversation_reverse (recipient_id,sender_id,id)');
            \LiteBBS\Database\Migration::record($pdo, '3.6.0-message-conversation-index');
            return true;
        });
    }
    public static function user_display_name_available(?PDO $pdo=null): bool {
        $column=($pdo ?? db())->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name="users" AND column_name="display_name" LIMIT 1');
        $column->execute();
        return (bool)$column->fetchColumn();
    }
    public static function migrate_user_display_name(?PDO $pdo=null): bool {
        return \LiteBBS\Database\Migration::run($pdo ?? db(), 'litebbs:user-display-name', static function (PDO $pdo): bool {
            if (self::user_display_name_available($pdo)) return false;
            $pdo->exec('ALTER TABLE users ADD COLUMN display_name VARCHAR(32) NOT NULL DEFAULT \'\'');
            \LiteBBS\Database\Migration::record($pdo, '4.2.0-user-display-name');
            return true;
        });
    }
    public static function user_tracking_columns_available(?PDO $pdo=null): bool {
        $statement=($pdo ?? db())->prepare('SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name="users" AND column_name IN ("register_ip","last_login_at")');
        $statement->execute();
        $columns=array_map('strtolower',$statement->fetchAll(PDO::FETCH_COLUMN));
        return count(array_intersect(['register_ip','last_login_at'],$columns))===2;
    }
    public static function migrate_user_tracking_columns(?PDO $pdo=null): bool {
        return \LiteBBS\Database\Migration::run($pdo ?? db(), 'litebbs:user-tracking-columns', static function (PDO $pdo): bool {
            $statement=$pdo->prepare('SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name="users"');
            $statement->execute();
            $existing=array_map('strtolower',$statement->fetchAll(PDO::FETCH_COLUMN));
            $changed=false;
            if(!in_array('register_ip',$existing,true)){$pdo->exec('ALTER TABLE users ADD COLUMN register_ip VARCHAR(45) NOT NULL DEFAULT \'\'');$changed=true;}
            if(!in_array('last_login_at',$existing,true)){$pdo->exec('ALTER TABLE users ADD COLUMN last_login_at DATETIME(6) NULL');$changed=true;}
            if($changed)\LiteBBS\Database\Migration::record($pdo,'4.4.0-user-register-login');
            return $changed;
        });
    }
    public static function migrate_performance_indexes(?PDO $pdo=null): array {
        $pdo=$pdo??db();
        $changed = [
            'user_display_name'=>self::migrate_user_display_name($pdo),
            'user_tracking_columns'=>self::migrate_user_tracking_columns($pdo),
            'last_post_pointer'=>migrate_topic_last_post_pointer($pdo),
            'private_messages_sender_index'=>migrate_private_messages_sender_index($pdo),
            'private_messages_conversation_reverse_index'=>migrate_private_messages_conversation_reverse_index($pdo),
            'topic_participants'=>migrate_topic_participants($pdo),
            'topic_search_prefix_index'=>migrate_topic_search_prefix_index($pdo),
            'topic_activity_cover_index'=>migrate_topic_activity_cover_index($pdo),
            'queue_cleanup_indexes'=>migrate_queue_cleanup_indexes($pdo),
            'users_status_created_index'=>migrate_users_status_created_index($pdo),
            'topic_participants_duplicate_index_removed'=>migrate_topic_participants_duplicate_index($pdo),
            'topic_participants_feed_index'=>migrate_topic_participants_feed_index($pdo),
            'message_review_indexes'=>migrate_message_review_indexes($pdo),
        ];
        return $changed;
    }

    public static function database_maintenance_report(?PDO $pdo=null): array {
        $pdo=$pdo??db();
        $checks=[
            '用户昵称字段'=>self::user_display_name_available($pdo),
            '用户注册IP与最近登录字段'=>self::user_tracking_columns_available($pdo),
            '主题最后回复指针'=>topic_last_post_pointer_available($pdo),
            '用户状态索引'=>users_status_created_index_available($pdo),
            '私信发送者索引'=>private_messages_sender_index_available($pdo),
            '私信会话反向索引'=>private_messages_conversation_reverse_index_available($pdo),
            '私信收件箱和审核队列索引'=>message_review_indexes_available($pdo),
            '主题参与者表'=>topic_participants_available($pdo),
            '主题搜索索引'=>topic_search_prefix_index_available($pdo),
            '主题活动覆盖索引'=>topic_activity_cover_index_available($pdo),
            '队列清理索引'=>queue_cleanup_indexes_available($pdo),
            '重复索引已移除'=>topic_participants_duplicate_index_removed($pdo),
            '主题参与者列表索引'=>topic_participants_feed_index_available($pdo),
        ];
        $legacy=array_keys(legacy_database_table_pairs($pdo));
        return ['checks'=>$checks,'legacy_tables'=>$legacy,'plugin_orphan_tables'=>self::plugin_orphan_tables($pdo),'ready'=>!in_array(false,$checks,true)];
    }
    public static function plugin_table_names(?PDO $pdo=null): array {
        $pdo=$pdo??db();
        try {
            if (database_driver()==='sqlite') {
                $statement=$pdo->query("SELECT name FROM sqlite_master WHERE type='table'");
                $rows=$statement->fetchAll(PDO::FETCH_COLUMN);
            } else {
                $statement=$pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE'");
                $rows=$statement->fetchAll(PDO::FETCH_COLUMN);
            }
            $statement->closeCursor();
            unset($statement);
        } catch (Throwable) {
            return [];
        }
        $tables=[];
        foreach ($rows as $name) {
            $name=(string)$name;
            if (preg_match('/\Aplg_[a-z][a-z0-9_]{0,58}\z/D',$name)) $tables[]=$name;
        }
        return $tables;
    }
    public static function plugin_orphan_tables(?PDO $pdo=null): array {
        $tables=self::plugin_table_names($pdo);
        if (!$tables) return [];
        $protectedPrefixes=[];$protectedTables=[];
        $root=LITEBBS_ROOT.'/plugins';
        if (is_dir($root)) {
            foreach (new DirectoryIterator($root) as $entry) {
                if (!$entry->isDir() || $entry->isDot()) continue;
                $id=$entry->getFilename();
                if (!preg_match('/\A[a-z][a-z0-9_-]{1,31}\z/',$id)) continue;
                $protectedPrefixes[]='plg_'.str_replace('-','_',$id).'_';
                $file=$entry->getPathname().'/plugin.json';
                $manifest=is_file($file)?json_decode((string)@file_get_contents($file),true):null;
                if (!is_array($manifest)||!is_array($manifest['database_tables']??null)) continue;
                foreach ($manifest['database_tables'] as $declared) if (is_string($declared)) $protectedTables[$declared]=true;
            }
        }
        $orphans=[];
        foreach ($tables as $table) {
            if (isset($protectedTables[$table])) continue;
            $owned=false;
            foreach ($protectedPrefixes as $prefix) {
                if (str_starts_with($table,$prefix)) { $owned=true; break; }
            }
            if (!$owned) $orphans[]=$table;
        }
        return $orphans;
    }
    public static function cleanup_plugin_orphan_tables(?PDO $pdo=null): array {
        $pdo=$pdo??db();$removed=[];
        if (function_exists('reset_prepared_statements')) reset_prepared_statements();
        foreach (self::plugin_orphan_tables($pdo) as $table) {
            $pdo->exec('DROP TABLE `'.$table.'`');$removed[]=$table;
        }
        $registrations=0;$tables=self::plugin_table_names($pdo);$root=LITEBBS_ROOT.'/plugins';
        $registered=$pdo->query('SELECT name FROM plugins');
        $pluginRows=$registered->fetchAll(PDO::FETCH_COLUMN);
        $registered->closeCursor();
        unset($registered);
        foreach ($pluginRows as $id) {
            $id=(string)$id;
            if (!preg_match('/\A[a-z][a-z0-9_-]{1,31}\z/',$id)||is_dir($root.'/'.$id)) continue;
            $prefix='plg_'.str_replace('-','_',$id).'_';$remaining=false;
            foreach ($tables as $table) if (str_starts_with($table,$prefix)) { $remaining=true; break; }
            if ($remaining) continue;
            $cleanup=$pdo->prepare('DELETE FROM plugin_migrations WHERE plugin_name=?');$cleanup->execute([$id]);
            foreach (['extension_jobs','extension_job_failures','plugin_user_field_values','plugin_search_documents'] as $table) {
                $cleanup=$pdo->prepare('DELETE FROM '.$table.' WHERE plugin_name=?');$cleanup->execute([$id]);
            }
            $cleanup=$pdo->prepare('DELETE FROM plugins WHERE name=?');$cleanup->execute([$id]);
            try { invalidate('plugin-config:'.$id); } catch (Throwable) {}
            $registrations++;
        }
        if ($registrations) { try { extension_invalidate('plugins'); } catch (Throwable) {} }
        return ['tables'=>$removed,'registrations'=>$registrations];
    }
    public static function legacy_database_table_pairs(?PDO $pdo=null): array {
        $pdo=$pdo??db();
        $tables=$pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name LIKE 'plugin!_%' ESCAPE '!'")->fetchAll(PDO::FETCH_COLUMN);
        $available=array_fill_keys(array_map('strval',$tables),true);$pairs=[];
        $protected=[];
        foreach($pdo->query('SELECT name FROM plugins WHERE enabled=1')->fetchAll(PDO::FETCH_COLUMN) as $plugin){
            $name=(string)$plugin;$directory=LITEBBS_ROOT.'/plugins/'.$name;
            foreach(['/plugin.json'] as $manifestPath){
                $file=$directory.$manifestPath;if(!is_file($file))continue;
                $manifest=json_decode((string)file_get_contents($file),true);
                foreach(is_array($manifest)?($manifest['database_tables']??[]):[] as $table){
                    if(!is_string($table)||!preg_match('/^[a-zA-Z0-9_]{1,64}$/',$table))continue;
                    $protected[$table]=true;
                    if(str_starts_with($table,'plg_'))$protected['plugin_'.substr($table,4)]=true;
                    if(str_starts_with($table,'plugin_'))$protected['plg_'.substr($table,7)]=true;
                }
                break;
            }
        }
        foreach($tables as $table){
            $table=(string)$table;
            if(!preg_match('/^plugin_[a-z0-9_]+$/',$table))continue;
            $current='plg_'.substr($table,7);
            if(isset($available[$current])&&!isset($protected[$table])&&!isset($protected[$current]))$pairs[$table]=$current;
        }
        return $pairs;
    }
    public static function cleanup_legacy_database_tables(?PDO $pdo=null): array {
        $pdo=$pdo??db();$removed=[];
        foreach(legacy_database_table_pairs($pdo) as $legacy=>$current){
            $exists=$pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
            $exists->execute([$legacy]);if(!$exists->fetchColumn())continue;
            $exists->execute([$current]);if(!$exists->fetchColumn())throw new RuntimeException('新附件表不存在，拒绝删除 '.$legacy);
            $oldCount=(int)$pdo->query('SELECT COUNT(*) FROM `'.$legacy.'`')->fetchColumn();
            $newCount=(int)$pdo->query('SELECT COUNT(*) FROM `'.$current.'`')->fetchColumn();
            if($newCount<$oldCount)throw new RuntimeException('新附件表数据少于旧表，拒绝删除 '.$legacy);
            $pdo->exec('DROP TABLE `'.$legacy.'`');$removed[]=$legacy;
        }
        return $removed;
    }
    public static function database_index_available(PDO $pdo,string $table,string $index): bool {
        $statement=$pdo->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=? LIMIT 1');
        $statement->execute([$table,$index]);
        return (bool)$statement->fetchColumn();
    }
    public static function message_review_indexes(): array {
        return [
            'private_messages'=>['ix_messages_recipient_id','recipient_id,id'],
            'reports'=>['ix_reports_status_id','status,id'],
            'market_submissions'=>['ix_market_status','status,id'],
        ];
    }
    public static function message_review_indexes_available(PDO $pdo): bool {
        foreach(message_review_indexes() as $table=>[$index]){
            if(!database_index_available($pdo,$table,$index))return false;
        }
        return true;
    }
    public static function migrate_message_review_indexes(PDO $pdo): bool {
        return \LiteBBS\Database\Migration::run($pdo, 'litebbs:migrate', static function (PDO $pdo): bool {
            $changed=false;
            foreach(message_review_indexes() as $table=>[$index,$columns]){
                if(database_index_available($pdo,$table,$index))continue;
                $pdo->exec('ALTER TABLE `'.$table.'` ADD INDEX `'.$index.'` ('.$columns.')');
                $changed=true;
            }
            \LiteBBS\Database\Migration::record($pdo, '3.9.0-message-review-indexes');
            return $changed;
        });
    }
    public static function users_status_created_index_available(?PDO $pdo=null): bool {
        return database_index_available($pdo??db(),'users','ix_users_status_created');
    }
    public static function migrate_users_status_created_index(?PDO $pdo=null): bool {
        return \LiteBBS\Database\Migration::run($pdo ?? db(), 'litebbs:users-status-created-index', static function (PDO $pdo): bool {
            if(users_status_created_index_available($pdo))return false;
            $pdo->exec('ALTER TABLE users ADD INDEX ix_users_status_created (status,created_at,id)');
            \LiteBBS\Database\Migration::record($pdo, '3.8.0-runtime-performance');
            return true;
        });
    }
    public static function topic_participants_duplicate_index_removed(?PDO $pdo=null): bool {
        return !database_index_available($pdo??db(),'topic_participants','ix_topic_participants_topic_user');
    }
    public static function migrate_topic_participants_duplicate_index(?PDO $pdo=null): bool {
        return \LiteBBS\Database\Migration::run($pdo ?? db(), 'litebbs:topic-participants-duplicate-index', static function (PDO $pdo): bool {
            if(topic_participants_duplicate_index_removed($pdo))return false;
            $pdo->exec('ALTER TABLE topic_participants DROP INDEX ix_topic_participants_topic_user');
            \LiteBBS\Database\Migration::record($pdo, '3.8.0-runtime-performance');
            return true;
        });
    }
    public static function queue_cleanup_indexes_available(?PDO $pdo=null): bool {
        $pdo=$pdo??db();
        foreach(['outbox_events'=>'ix_outbox_claim_ready','failed_outbox_events'=>'ix_failed_outbox_event_failed','extension_jobs'=>'ix_extension_jobs_claim_ready','extension_job_failures'=>'ix_extension_job_failures_failed'] as $table=>$index)if(!database_index_available($pdo,$table,$index))return false;
        return true;
    }
    public static function migrate_queue_cleanup_indexes(?PDO $pdo=null): bool {
        return \LiteBBS\Database\Migration::run($pdo ?? db(), 'litebbs:queue-cleanup-indexes', static function (PDO $pdo): bool {
            $indexes=['outbox_events'=>['ix_outbox_claim_ready'=>'processed_at,lease_until,available_at,id','ix_outbox_processed'=>'processed_at,id'],'failed_outbox_events'=>['ix_failed_outbox_event_failed'=>'failed_at,id'],'extension_jobs'=>['ix_extension_jobs_claim_ready'=>'completed_at,lease_until,available_at,id','ix_extension_jobs_completed'=>'completed_at,id'],'extension_job_failures'=>['ix_extension_job_failures_failed'=>'failed_at,id']];
            $changed=false;
            foreach($indexes as $table=>$list)foreach($list as $name=>$columns)if(!database_index_available($pdo,$table,$name)){$pdo->exec('ALTER TABLE `'.$table.'` ADD INDEX `'.$name.'` ('.$columns.')');$changed=true;}
            \LiteBBS\Database\Migration::record($pdo, '3.7.0-queue-cleanup-indexes');
            return $changed;
        });
    }
    public static function topic_search_prefix_index_available(?PDO $pdo=null): bool {
        $pdo=$pdo??db();
        if (database_driver()==='sqlite') {
            // SQLite only range-scans LIKE 'prefix%' when the indexed title uses
            // NOCASE; a BINARY index scans every normal-status row instead.
            foreach ($pdo->query('PRAGMA index_xinfo("ix_topics_search_prefix")')->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ((string)($row['name']??'')==='title') return strtoupper((string)($row['coll']??''))==='NOCASE';
            }
            return false;
        }
        $index=$pdo->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name="topics" AND index_name="ix_topics_search_prefix" LIMIT 1');
        $index->execute();
        return (bool)$index->fetchColumn();
    }
    /**
     * Home-feed visibility filtering cannot be pushed into the ordered part of the
     * activity index, so the filter column must live in the index to stay covering
     * (MariaDB otherwise re-checks every scanned row against the table).
     */
    public static function topic_activity_cover_index_available(?PDO $pdo=null): bool {
        $pdo=$pdo??db();
        if (database_driver()==='sqlite') {
            foreach ($pdo->query('PRAGMA index_info("ix_topics_activity")')->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (strtolower((string)($row['name']??''))==='category_id') return true;
            }
            return false;
        }
        $index=$pdo->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name="topics" AND index_name="ix_topics_activity" AND column_name="category_id" LIMIT 1');
        $index->execute();
        return (bool)$index->fetchColumn();
    }
    public static function migrate_topic_activity_cover_index(?PDO $pdo=null): bool {
        return \LiteBBS\Database\Migration::run($pdo ?? db(), 'litebbs:topic-activity-cover', static function (PDO $pdo): bool {
            if (topic_activity_cover_index_available($pdo)) return false;
            // One statement on MySQL keeps the old index visible until the new
            // definition is ready; readers forcing the name never see a gap.
            if (database_driver()==='sqlite') {
                \LiteBBS\Database\Migration::replaceSqliteIndex($pdo, 'ix_topics_activity', 'CREATE INDEX ix_topics_activity ON topics(status,is_pinned,last_post_at,id,category_id)');
            } else {
                $pdo->exec('ALTER TABLE topics DROP INDEX ix_topics_activity, ADD INDEX ix_topics_activity (status,is_pinned,last_post_at,id,category_id)');
            }
            \LiteBBS\Database\Migration::record($pdo, '4.0.0-topic-activity-cover');
            return true;
        });
    }
    public static function migrate_topic_search_prefix_index(?PDO $pdo=null): bool {
        return \LiteBBS\Database\Migration::run($pdo ?? db(), 'litebbs:topic-search-prefix-index', static function (PDO $pdo): bool {
            if (topic_search_prefix_index_available($pdo)) return false;
            if (database_driver()==='sqlite') {
                \LiteBBS\Database\Migration::replaceSqliteIndex($pdo, 'ix_topics_search_prefix', 'CREATE INDEX ix_topics_search_prefix ON topics(status,title COLLATE NOCASE)');
            } else {
                $pdo->exec('ALTER TABLE topics ADD INDEX ix_topics_search_prefix (status,title)');
            }
            \LiteBBS\Database\Migration::record($pdo, '4.1.0-topic-search-prefix-nocase');
            return true;
        });
    }

    public static function migrate_topic_participants(?PDO $pdo=null): bool {
        return \LiteBBS\Database\Migration::run($pdo ?? db(), 'litebbs:topic-participants', static function (PDO $pdo): bool {
            // Do not consult the cached availability probe here: it is a request-path
            // cache and a stale true would skip the backfill for a fresh table.
            $table=$pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name="topic_participants" LIMIT 1');$table->execute();
            $applied=$pdo->prepare('SELECT 1 FROM schema_migrations WHERE version=? LIMIT 1');$applied->execute(['3.4.0-topic-participants']);
            $exists=(bool)$table->fetchColumn();
            if ($exists && $applied->fetchColumn()) return false;
            if (!$exists) $pdo->exec('CREATE TABLE topic_participants(topic_id BIGINT UNSIGNED NOT NULL,user_id BIGINT UNSIGNED NOT NULL,last_post_id BIGINT UNSIGNED NOT NULL,PRIMARY KEY(topic_id,user_id),FOREIGN KEY(topic_id) REFERENCES topics(id) ON DELETE CASCADE,FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
            $pdo->exec('INSERT INTO topic_participants(topic_id,user_id,last_post_id) SELECT topic_id,user_id,MAX(id) FROM posts WHERE status="normal" GROUP BY topic_id,user_id ON DUPLICATE KEY UPDATE last_post_id=GREATEST(last_post_id,VALUES(last_post_id))');
            \LiteBBS\Database\Migration::record($pdo, '3.4.0-topic-participants');
            write_cache('schema:topic-participants',[true],300);
            return true;
        });
    }
    public static function topic_participants_feed_index_available(?PDO $pdo=null): bool {
        return database_index_available($pdo ?? db(), 'topic_participants', 'ix_topic_participants_feed');
    }
    public static function migrate_topic_participants_feed_index(?PDO $pdo=null): bool {
        return \LiteBBS\Database\Migration::run($pdo ?? db(), 'litebbs:topic-participants-feed-index', static function (PDO $pdo): bool {
            if (topic_participants_feed_index_available($pdo)) return false;
            $pdo->exec('ALTER TABLE topic_participants ADD INDEX ix_topic_participants_feed (topic_id,last_post_id)');
            \LiteBBS\Database\Migration::record($pdo, '3.9.0-topic-participants-feed-index');
            return true;
        });
    }
}
