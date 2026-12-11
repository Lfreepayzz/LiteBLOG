<?php
declare(strict_types=1);

/**
 * Build or repair the Meilisearch topic index.
 *
 * Usage:
 *   php scripts/search-reindex.php            # upsert every public topic
 *   php scripts/search-reindex.php --fresh    # clear the index first
 *   php scripts/search-reindex.php --batch=1000
 *
 * Documents are streamed in id order with keyset paging (no OFFSET), then the
 * final indexing task is awaited so "indexed" means "queryable".
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
if (version_compare(PHP_VERSION, '8.1.0', '<')) exit("PHP 8.1+ is required.\n");
require (string)realpath(__DIR__."/..").'/app/kernel.php';
if (!is_file(config_file())) exit("Database configuration is missing.\n");

$fresh = in_array('--fresh', $argv, true);
$batch = 500;
foreach ($argv as $argument) {
    if (preg_match('/^--batch=(\d{1,5})$/', $argument, $match)) $batch = max(50, min(5000, (int)$match[1]));
}

$provider = search_provider();
if ($provider === null) {
    exit("Meilisearch is not enabled. Set 搜索驱动=Meilisearch and the endpoint in /admin/settings first.\n");
}
$config = search_meili_config();
@set_time_limit(0);

try {
    $provider->ensureIndex(5000);
    if ($fresh) {
        $provider->clearDocuments(10000, 30);
        fwrite(STDOUT, "Cleared index {$config['index']}.\n");
    }
    $lastId = 0;
    $total = 0;
    $lastTask = null;
    do {
        $rows = h('SELECT t.id,t.title,t.category_id FROM topics t JOIN categories c ON c.id=t.category_id WHERE t.status="normal" AND c.is_visible=1 AND t.id>? ORDER BY t.id ASC LIMIT '.$batch, [$lastId])->fetchAll();
        if ($rows === []) break;
        $documents = [];
        foreach ($rows as $row) {
            $documents[] = ['id'=>(int)$row['id'], 'title'=>(string)$row['title'], 'category_id'=>(int)$row['category_id']];
            $lastId = (int)$row['id'];
        }
        $lastTask = $provider->indexTopics($documents, 15000);
        $total += count($documents);
        fwrite(STDOUT, "Indexed {$total} topics (last id {$lastId}).\n");
    } while (true);
    if ($lastTask !== null) $provider->waitForTask($lastTask, 120);
    fwrite(STDOUT, "Done. {$total} public topics are searchable in index {$config['index']}.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Reindex failed: '.$error->getMessage()."\n");
    exit(1);
}
