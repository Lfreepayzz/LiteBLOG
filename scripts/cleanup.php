<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}
require dirname(__DIR__).'/app/kernel.php';
if (!is_file(config_file())) exit("Database configuration is missing.\n");

$sessions = 0; do { $count = h('DELETE FROM sessions WHERE expires_at <= UTC_TIMESTAMP(6) ORDER BY expires_at,id LIMIT 1000')->rowCount(); $sessions += $count; } while ($count === 1000);
$limits = 0; do { $count = h('DELETE FROM rate_limits WHERE reset_at <= UTC_TIMESTAMP(6) ORDER BY reset_at,bucket LIMIT 1000')->rowCount(); $limits += $count; } while ($count === 1000);
$packages = h('SELECT package_file FROM market_submissions WHERE status="rejected" AND created_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 30 DAY)')->fetchAll(PDO::FETCH_COLUMN);
$packageRoot = dirname(__DIR__).'/market-packages';
foreach ($packages as $package) {
    if (preg_match('/^[a-f0-9]{48}\.zip$/', (string)$package)) @unlink($packageRoot.'/'.$package);
}
$rejected = 0; do { $count = h('DELETE FROM market_submissions WHERE status="rejected" AND created_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 30 DAY) ORDER BY created_at,id LIMIT 500')->rowCount(); $rejected += $count; } while ($count === 500);
$outbox = 0; do { $count = h('DELETE FROM outbox_events WHERE processed_at IS NOT NULL AND processed_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 90 DAY) ORDER BY processed_at,id LIMIT 1000')->rowCount(); $outbox += $count; } while ($count === 1000);
$failedOutbox = 0; do { $count = h('DELETE FROM failed_outbox_events WHERE failed_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 180 DAY) ORDER BY failed_at,id LIMIT 1000')->rowCount(); $failedOutbox += $count; } while ($count === 1000);
$viewFlushBatches = 0; do { $count = h('DELETE FROM topic_view_flush_batches WHERE flushed_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 90 DAY) ORDER BY flushed_at,batch_key LIMIT 1000')->rowCount(); $viewFlushBatches += $count; } while ($count === 1000);
$audit = 0; do { $count = h('DELETE FROM audit_logs WHERE created_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 365 DAY) ORDER BY created_at,id LIMIT 1000')->rowCount(); $audit += $count; } while ($count === 1000);
$notifications = 0; do { $count = h('DELETE FROM notifications WHERE read_at IS NOT NULL AND read_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 180 DAY) ORDER BY read_at,id LIMIT 1000')->rowCount(); $notifications += $count; } while ($count === 1000);
$notificationOutbox = 0; do { $count = h('DELETE FROM notification_outbox WHERE processed_at IS NOT NULL AND processed_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 90 DAY) ORDER BY processed_at,id LIMIT 1000')->rowCount(); $notificationOutbox += $count; } while ($count === 1000);
$messages = 0; do { $count = h('DELETE FROM private_messages WHERE created_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 365 DAY) ORDER BY created_at,id LIMIT 1000')->rowCount(); $messages += $count; } while ($count === 1000);
$extensionJobs = 0; do { $count = h('DELETE FROM extension_jobs WHERE completed_at IS NOT NULL AND completed_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 90 DAY) ORDER BY completed_at,id LIMIT 1000')->rowCount(); $extensionJobs += $count; } while ($count === 1000);
$extensionFailures = 0; do { $count = h('DELETE FROM extension_job_failures WHERE failed_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 180 DAY) ORDER BY failed_at,id LIMIT 1000')->rowCount(); $extensionFailures += $count; } while ($count === 1000);
$coreAttachments = 0;
$coreAttachmentRoot = dirname(__DIR__).'/uploads/post-attachments';
do {
    $attachments = h('SELECT id,storage_name FROM post_attachments WHERE status="deleted" ORDER BY id LIMIT 100')->fetchAll();
    $deletedThisPass = 0;
    foreach ($attachments as $attachment) {
        $storage = basename((string)$attachment['storage_name']);
        $path = $storage === '' ? '' : $coreAttachmentRoot.'/'.$storage;
        if ($path !== '' && is_file($path) && !@unlink($path)) continue;
        $deletedThisPass += h('DELETE FROM post_attachments WHERE id=? AND status="deleted"', [(int)$attachment['id']])->rowCount();
    }
    $coreAttachments += $deletedThisPass;
} while (count($attachments) === 100 && $deletedThisPass > 0);
$zipAttachments = 0;
if (h("SHOW TABLES LIKE 'plg_zip_remote_attachments_files'")->fetchColumn()) {
    $zipRoot = dirname(__DIR__).'/uploads/plugin-zip';
    // One-off repair for records left active while the attachment plugin was
    // skipped at runtime: their post no longer exists, so they can never be
    // served again. Mark them removed once, then the normal sweep below deletes
    // the files. The marker keeps later cleanup runs free of a full scan.
    $repairMarker = 'cleanup:zip-orphan-attachments-v1';
    if (!h('SELECT 1 FROM schema_migrations WHERE version=?', [$repairMarker])->fetchColumn()) {
        $lastId = 0;
        do {
            $orphans = h('SELECT f.id FROM plg_zip_remote_attachments_files f LEFT JOIN posts p ON p.id=f.post_id WHERE f.status="active" AND f.id>? AND p.id IS NULL ORDER BY f.id LIMIT 100', [$lastId])->fetchAll(PDO::FETCH_COLUMN);
            if (!$orphans) break;
            $lastId = (int)end($orphans);
            h('UPDATE plg_zip_remote_attachments_files SET status="removed" WHERE status="active" AND id IN ('.implode(',', array_fill(0, count($orphans), '?')).')', array_map('intval', $orphans));
        } while (count($orphans) === 100);
        h('INSERT IGNORE INTO schema_migrations(version,applied_at) VALUES(?,UTC_TIMESTAMP(6))', [$repairMarker]);
    }
    do {
        $attachments = h('SELECT id,storage_name FROM plg_zip_remote_attachments_files WHERE status="removed" ORDER BY id LIMIT 100')->fetchAll();
        $deletedThisPass = 0;
        foreach ($attachments as $attachment) {
            $storage = basename((string)$attachment['storage_name']);
            $path = $storage === '' ? '' : $zipRoot.'/'.$storage;
            if ($path !== '' && is_file($path) && !@unlink($path)) continue;
            $deletedThisPass += h('DELETE FROM plg_zip_remote_attachments_files WHERE id=? AND status="removed"', [(int)$attachment['id']])->rowCount();
        }
        $zipAttachments += $deletedThisPass;
    } while (count($attachments) === 100 && $deletedThisPass > 0);
}
$root = dirname(__DIR__);
$removed = 0;
$cutoff = time() - 86400;
$cacheValueCutoff = time() - 172800;
$cache = $root.'/cache';
if (is_dir($cache)) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cache, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $item) {
        $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($cache) + 1));
        if ($item->isDir() && $item->getMTime() < $cutoff && preg_match('~^(?:inspect|install)-[a-f0-9]+$~', $relative)) {
            if (@rmdir($item->getPathname())) $removed++;
        } elseif ($item->isFile() && $item->getMTime() < $cutoff && preg_match('~^(?:[a-f0-9]{64}\.cache\.[a-f0-9]+\.tmp|mirror-[a-f0-9]{64}\.html\.[a-f0-9]+\.tmp|(?:inspect|install)-[a-f0-9]+/.+)$~', $relative)) {
            if (@unlink($item->getPathname())) $removed++;
        } elseif ($item->isFile() && $item->getMTime() < $cacheValueCutoff && preg_match('~^(?:[a-f0-9]{64}\.cache|mirror-[a-f0-9]{64}\.html|active-lock-[a-f0-9]{3,64}\.lock)$~', $relative)) {
            // Cache keys are content-addressed; no active cache uses a value older
            // than two days, while long-lived asset hashes are rebuilt on demand.
            if (str_starts_with($item->getFilename(), 'active-lock-')) {
                $lock = @fopen($item->getPathname(), 'c');
                if (!$lock) continue;
                try { if (flock($lock, LOCK_EX | LOCK_NB) && @unlink($item->getPathname())) $removed++; }
                finally { flock($lock, LOCK_UN); fclose($lock); }
            } elseif (@unlink($item->getPathname())) $removed++;
        }
    }
}
echo "Deleted {$sessions} sessions, {$limits} rate limits, {$rejected} rejected packages, {$outbox} processed outbox rows, {$failedOutbox} failed outbox rows, {$viewFlushBatches} topic view batch rows, {$audit} audit rows, {$notifications} read notifications, {$notificationOutbox} notification outbox rows, {$messages} private messages, {$extensionJobs} completed extension jobs, {$extensionFailures} extension job failures, {$coreAttachments} core attachments, {$zipAttachments} removed ZIP attachments and {$removed} stale cache files.\n";
