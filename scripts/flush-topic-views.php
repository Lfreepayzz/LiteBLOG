<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require (string)realpath(__DIR__."/..").'/app/kernel.php';
if (!is_file(config_file())) {
    fwrite(STDERR, "Database configuration is missing.\n");
    exit(1);
}

$flushed = 0;
$failed = false;
$flushViews = static function (iterable $views, string $batch, ?callable $renewLease = null) use (&$flushed): void {
    if (!preg_match('/^[a-f0-9]{64}$/D', $batch)) throw new RuntimeException('Topic view batch metadata is invalid.');
    if ($renewLease !== null) $renewLease();
    $database = db();
    $update = static function (array $chunk) use ($database, $renewLease): void {
        if ($renewLease !== null) $renewLease();
        $cases = [];
        $ids = [];
        $args = [];
        foreach ($chunk as $id=>$count) {
            $cases[] = 'WHEN ? THEN ?';
            $args[] = $id;
            $args[] = $count;
            $ids[] = $id;
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $statement = $database->prepare(
            'UPDATE topics AS t '
            .'SET t.view_count=t.view_count+CASE t.id '.implode(' ', $cases).' ELSE 0 END '
            .'WHERE t.id IN ('.$marks.')'
        );
        if (!$statement->execute(array_merge($args, $ids))) throw new RuntimeException('Cannot update topic view counts.');
        if ($renewLease !== null) $renewLease();
    };
    try {
        if (!$database->beginTransaction()) throw new RuntimeException('Cannot begin topic view transaction.');
        $alreadyCommitted = h('SELECT batch_key FROM topic_view_flush_batches WHERE batch_key=? FOR UPDATE', [$batch])->fetchColumn();
        $pending = 0;
        if ($alreadyCommitted === false) {
            $chunk = [];
            foreach ($views as $id=>$count) {
                $id = (int)$id;
                $count = (int)$count;
                if ($id <= 0 || $count <= 0) continue;
                $chunk[$id] = ($chunk[$id] ?? 0) + $count;
                $pending += $count;
                if (count($chunk) === 500) {
                    $update($chunk);
                    $chunk = [];
                }
            }
            if ($chunk) $update($chunk);
            h('INSERT INTO topic_view_flush_batches(batch_key,flushed_at) VALUES(?,UTC_TIMESTAMP(6))', [$batch]);
        }
        if ($renewLease !== null) $renewLease();
        if (!$database->commit()) throw new RuntimeException('Cannot commit topic view transaction.');
        $flushed += $pending;
    } catch (Throwable $error) {
        if ($database->inTransaction()) $database->rollBack();
        throw $error;
    }
};

try {
    $redis = redis_cache_client();
    if ($redis) {
        $key = shared_cache_key('topic-views');
        $processing = shared_cache_key('topic-views:processing');
        $lock = shared_cache_key('topic-views:flush-lock');
        $lockToken = bin2hex(random_bytes(16));
        if (!$redis->set($lock, $lockToken, ['nx', 'ex' => 300])) {
            fwrite(STDOUT, "Another Redis topic view flush is running.\n");
        } else {
            try {
            $claim = $redis->eval(
                "if redis.call('GET', KEYS[3]) ~= ARGV[1] then return -1 end " .
                "if redis.call('EXISTS', KEYS[2]) == 1 then return 2 end " .
                "if redis.call('EXISTS', KEYS[1]) == 0 then return 0 end " .
                "redis.call('RENAME', KEYS[1], KEYS[2]); " .
                "redis.call('HSET', KEYS[2], '_batch_key', ARGV[2]); return 1",
                [$key, $processing, $lock, $lockToken, bin2hex(random_bytes(32))],
                3
            );
            if ($claim === false || (int)$claim < 0) throw new RuntimeException('Cannot claim Redis topic view batch: lock lost or Redis error.');
            if ((int)$claim !== 0) {
                $batch = (string)$redis->hGet($processing, '_batch_key');
                $renewLease = static function () use ($redis, $lock, $lockToken, $processing, $batch): void {
                    $renewed = $redis->eval(
                        "if redis.call('GET', KEYS[1]) == ARGV[1] and redis.call('HGET', KEYS[2], '_batch_key') == ARGV[2] " .
                        "then return redis.call('EXPIRE', KEYS[1], 300) end return 0",
                        [$lock, $processing, $lockToken, $batch],
                        2
                    );
                    if ((int)$renewed !== 1) throw new RuntimeException('Redis topic view batch lease was lost.');
                };
                $views = (static function () use ($redis, $processing, $renewLease): iterable {
                    $cursor = null;
                    // SCAN may repeat fields; batch idempotency alone does not
                    // prevent counting a repeated field twice inside one transaction.
                    $seen = [];
                    do {
                        $renewLease();
                        $redis->clearLastError();
                        $page = $redis->hScan($processing, $cursor, null, 500);
                        if ($page === false && $redis->getLastError() !== null) throw new RuntimeException('Cannot scan Redis topic view batch: '.$redis->getLastError());
                        foreach ($page ?: [] as $id=>$count) {
                            if ($id === '_batch_key' || isset($seen[$id])) continue;
                            $seen[$id] = true;
                            yield $id => $count;
                        }
                    } while ((int)$cursor !== 0);
                })();
                $flushViews($views, $batch, $renewLease);
                // A worker whose lease expired must not delete its successor's batch.
                $deleted = $redis->eval(
                    "if redis.call('GET', KEYS[1]) == ARGV[1] and redis.call('HGET', KEYS[2], '_batch_key') == ARGV[2] " .
                    "then return redis.call('DEL', KEYS[2]) end return 0",
                    [$lock, $processing, $lockToken, $batch],
                    2
                );
                if ((int)$deleted !== 1) throw new RuntimeException('Cannot clean up Redis topic view batch: lease or batch changed.');
            }
            } finally {
                try { $redis->eval("if redis.call('GET',KEYS[1])==ARGV[1] then return redis.call('DEL',KEYS[1]) end return 0", [$lock, $lockToken], 1); }
                catch (Throwable $error) { $failed = true; fwrite(STDERR, 'Topic view Redis lock release failed: '.$error->getMessage()."\n"); }
            }
        }
    }
} catch (Throwable $error) {
    $failed = true;
    fwrite(STDERR, 'Redis topic view flush failed: '.$error->getMessage()."\n");
}

try {
    $cache = (string)realpath(__DIR__."/..").'/cache';
    $current = $cache.'/topic-views';
    if (!is_dir($current) && !@mkdir($current, 0700, true) && !is_dir($current)) throw new RuntimeException('Topic view cache is unavailable.');
    $localFlushLock = @fopen($cache.'/topic-views-flush.lock', 'c');
    if (!$localFlushLock) throw new RuntimeException('Local topic view flush lock is unavailable.');
    try {
        $wouldBlock = 0;
        if (flock($localFlushLock, LOCK_EX | LOCK_NB, $wouldBlock)) {
            $processing = null;
            foreach (new DirectoryIterator($cache) as $candidate) {
                if ($candidate->isDir() && strpos($candidate->getFilename(), 'topic-views-processing-') === 0) {
                    $processing = $candidate->getPathname();
                    break;
                }
            }
            unset($candidate);
            if ($processing === null) {
                $claimLock = @fopen($cache.'/topic-views.lock', 'c');
                if (!$claimLock) throw new RuntimeException('Topic view cache lock is unavailable.');
                try {
                    if (!flock($claimLock, LOCK_EX)) throw new RuntimeException('Cannot lock topic view cache.');
                    $hasViews = false;
                    foreach (new DirectoryIterator($current) as $file) {
                        if (!$file->isFile() || substr($file->getFilename(), -6) !== '.cache') continue;
                        $hasViews = true;
                        break;
                    }
                    // Release the directory handle before renaming on Windows.
                    unset($file);
                    if ($hasViews) {
                        $processing = $cache.'/topic-views-processing-'.bin2hex(random_bytes(32));
                        if (!@rename($current, $processing) || (!@mkdir($current, 0700, true) && !is_dir($current))) throw new RuntimeException('Cannot claim local topic view batch.');
                    }
                } finally {
                    flock($claimLock, LOCK_UN);
                    fclose($claimLock);
                }
            }
            if ($processing !== null) {
                $batch = substr(basename($processing), strlen('topic-views-processing-'));
                $views = (static function () use ($processing): iterable {
                    foreach (new DirectoryIterator($processing) as $file) {
                        if (!$file->isFile() || !preg_match('/^(\d+)(?:-[0-9]|-1[0-5])?\.cache$/D', $file->getFilename(), $match)) continue;
                        $count = $file->getSize();
                        if ($count === false) throw new RuntimeException('Cannot read local topic view count.');
                        yield $match[1] => $count;
                    }
                })();
                $flushViews($views, $batch);
                foreach (new DirectoryIterator($processing) as $file) {
                    if (!$file->isDot() && !@unlink($file->getPathname())) throw new RuntimeException('Cannot remove local topic view cache file.');
                }
                unset($file);
                if (!@rmdir($processing)) throw new RuntimeException('Cannot remove local topic view batch directory.');
            }
        } elseif ($wouldBlock) {
            fwrite(STDOUT, "Another local topic view flush is running.\n");
        } else {
            throw new RuntimeException('Cannot acquire local topic view flush lock.');
        }
    } finally {
        fclose($localFlushLock);
    }
} catch (Throwable $error) {
    $failed = true;
    fwrite(STDERR, 'Local topic view flush failed: '.$error->getMessage()."\n");
}

fwrite(STDOUT, "Flushed {$flushed} topic views.\n");
if ($failed) exit(1);
