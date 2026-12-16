<?php
declare(strict_types=1);

namespace LiteBBS\Search {
use RuntimeException;

/**
 * Meilisearch HTTP client used by the public search route and the CLI
 * reindexer. Every call is bounded by an explicit millisecond timeout so a
 * slow or unavailable search node can never stall forum reads or writes;
 * callers fall back to the SQL prefix search on any transport failure.
 */
final class MeilisearchProvider
{
    public const DEFAULT_INDEX = 'topics';

    private function __construct(private string $endpoint, private string $key, private string $index)
    {
    }

    public static function fromSettings(): ?self
    {
        if (strtolower((string)\setting('search_driver', 'sql')) !== 'meilisearch') return null;
        $url = rtrim(trim((string)\setting('search_meili_url', '')), '/');
        if ($url === '' || !preg_match('~^https?://[^\s/]+~i', $url)) return null;
        $index = trim((string)\setting('search_meili_index', self::DEFAULT_INDEX));
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $index) !== 1) $index = self::DEFAULT_INDEX;
        return new self($url, trim((string)\setting('search_meili_key', '')), $index);
    }

    /**
     * Fuzzy title search. Meilisearch applies typo tolerance and prefix
     * matching natively (CJK is segmented), so partial and misspelled terms
     * ("perfromance", "性能优") still match without extra query cost.
     */
    public function search(string $term, int $limit = 50): array
    {
        $payload = json_encode([
            'q' => $term,
            'limit' => max(1, min(200, $limit)),
            'attributesToRetrieve' => ['id'],
        ], JSON_UNESCAPED_UNICODE);
        $result = $this->request('POST', '/indexes/'.$this->index.'/search', (string)$payload, 150);
        $ids = [];
        foreach ((array)($result['hits'] ?? []) as $hit) {
            $id = (int)($hit['id'] ?? 0);
            if ($id > 0 && !isset($ids[$id])) $ids[$id] = true;
        }
        return array_map('intval', array_keys($ids));
    }

    /** Create the index and pin its schema to fuzzy title matching. */
    public function ensureIndex(int $timeoutMs = 1000): void
    {
        try {
            $this->request('POST', '/indexes', (string)json_encode(['uid'=>$this->index,'primaryKey'=>'id']), $timeoutMs);
        } catch (RuntimeException $error) {
            if (!str_contains($error->getMessage(), 'already exists')) throw $error;
        }
        $settings = json_encode([
            'searchableAttributes' => ['title'],
            'displayedAttributes' => ['id', 'title', 'category_id'],
            'typoTolerance' => ['enabled' => true, 'minWordSizeForTypos' => ['oneTypo' => 4, 'twoTypos' => 8]],
            'pagination' => ['maxTotalHits' => 1000],
        ], JSON_UNESCAPED_UNICODE);
        $this->request('PATCH', '/indexes/'.$this->index.'/settings', (string)$settings, $timeoutMs);
    }

    /**
     * Batch-add documents. Synchronous indexing is deliberately not awaited on
     * forum write paths: the task is accepted in a few milliseconds and the
     * index converges asynchronously. Pass $waitSeconds>0 only from the CLI.
     */
    public function indexTopics(array $documents, int $timeoutMs = 120, float $waitSeconds = 0): ?int
    {
        if ($documents === []) return null;
        $payload = json_encode(array_values($documents), JSON_UNESCAPED_UNICODE);
        $result = $this->request('POST', '/indexes/'.$this->index.'/documents?primaryKey=id', (string)$payload, $timeoutMs);
        $task = (int)($result['taskUid'] ?? -1);
        if ($waitSeconds > 0 && $task >= 0) $this->waitForTask($task, $waitSeconds);
        return $task >= 0 ? $task : null;
    }

    /** Drop every document while keeping index settings (used by --fresh reindex). */
    public function clearDocuments(int $timeoutMs = 5000, float $waitSeconds = 0): void
    {
        $result = $this->request('DELETE', '/indexes/'.$this->index.'/documents', null, $timeoutMs);
        $task = (int)($result['taskUid'] ?? -1);
        if ($waitSeconds > 0 && $task >= 0) $this->waitForTask($task, $waitSeconds);
    }

    public function deleteTopics(array $ids, int $timeoutMs = 100, float $waitSeconds = 0): void
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0));
        if ($ids === []) return;
        $result = $this->request('POST', '/indexes/'.$this->index.'/documents/delete-batch', (string)json_encode($ids), $timeoutMs);
        $task = (int)($result['taskUid'] ?? -1);
        if ($waitSeconds > 0 && $task >= 0) $this->waitForTask($task, $waitSeconds);
    }

    public function waitForTask(int $taskUid, float $timeoutSeconds): void
    {
        $deadline = microtime(true) + $timeoutSeconds;
        do {
            $task = $this->request('GET', '/tasks/'.$taskUid, null, 1000);
            $status = (string)($task['status'] ?? '');
            if ($status === 'succeeded') return;
            if ($status === 'failed' || $status === 'canceled') {
                throw new RuntimeException('Meilisearch task failed: '.json_encode($task['error'] ?? $task, JSON_UNESCAPED_UNICODE));
            }
            usleep(50000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException('Meilisearch task '.$taskUid.' timed out');
    }

    private function request(string $method, string $path, ?string $body, int $timeoutMs): array
    {
        $timeoutMs = max(20, $timeoutMs);
        $headers = ['Content-Type: application/json'];
        if ($this->key !== '') $headers[] = 'Authorization: Bearer '.$this->key;
        if (function_exists('curl_init')) {
            $ch = curl_init($this->endpoint.$path);
            if ($ch === false) throw new RuntimeException('Meilisearch cURL initialization failed');
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT_MS => $timeoutMs,
                CURLOPT_CONNECTTIMEOUT_MS => min(100, $timeoutMs),
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            ]);
            if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            $raw = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $failure = curl_error($ch);
            curl_close($ch);
            if (!is_string($raw)) throw new RuntimeException('Meilisearch request failed: '.$failure);
        } else {
            $context = stream_context_create(['http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'content' => $body ?? '',
                'timeout' => max(0.05, $timeoutMs / 1000),
                'ignore_errors' => true,
            ]]);
            $raw = @file_get_contents($this->endpoint.$path, false, $context);
            $status = 0;
            foreach ($http_response_header ?? [] as $line) {
                if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $match)) $status = (int)$match[1];
            }
            if (!is_string($raw)) throw new RuntimeException('Meilisearch request failed (HTTP streams unavailable)');
        }
        if ($status >= 400) {
            $detail = json_decode($raw, true);
            $message = is_array($detail) ? (string)($detail['message'] ?? '') : '';
            throw new RuntimeException('Meilisearch HTTP '.$status.($message !== '' ? ': '.$message : ''));
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }
}

}
