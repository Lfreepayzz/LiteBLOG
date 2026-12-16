<?php
declare(strict_types=1);

namespace LiteBBS\Application;

final class Pagination
{
    /** @return array{current_page: int, page_count: int, pages: list<array{number: int, url: string, current: bool}>} */
    public static function forView(int $currentPage, ?int $itemCount, int $pageSize, string $firstUrl, string $numberedPath, ?string $nextUrl = null): array
    {
        if ($itemCount === null) return ['current_page'=>$currentPage, 'page_count'=>$currentPage, 'pages'=>[]];
        $pageCount = NumericPageCursor::pageCount((int)$itemCount, $pageSize);
        $currentPage = min(max(1, $currentPage), $pageCount);
        if ($pageCount <= 5) {
            $numbers = range(1, $pageCount);
        } elseif ($currentPage <= 4) {
            $numbers = range(1, 5);
        } else {
            // Keep page 1 anchored so the strip always starts at the first page,
            // then slide the remaining four slots with the current page.
            $start = min($currentPage - 1, $pageCount - 3);
            $numbers = array_merge([1], range($start, $start + 3));
        }
        sort($numbers, SORT_NUMERIC);
        $pages = [];
        foreach ($numbers as $number) {
            // The adjacent page behind the "next" number carries the keyset URL,
            // so every theme gets O(1) forward navigation without template edits.
            $url = $number === 1 ? $firstUrl : $numberedPath.'-'.$number;
            if ($nextUrl !== null && $number === $currentPage + 1) $url = $nextUrl;
            $pages[] = ['number' => $number, 'url' => $url, 'current' => $number === $currentPage];
        }

        return ['current_page' => $currentPage, 'page_count' => $pageCount, 'pages' => $pages];
    }
}

final class NumericPageCursor
{
    private const DIRECT_SCAN_ROWS = 2500;

    public static function pageCount(int $itemCount, int $pageSize): int
    {
        return max(1, (int)ceil(max(0, $itemCount) / max(1, $pageSize)));
    }

    private static function boundaryOffset(int $page, int $pageSize): int
    {
        if ($page < 1) \fail(404, '页面不存在');
        return ($page - 1) * max(1, min(100, $pageSize)) - 1;
    }

    private static function feedKey(int $page, int $pageSize, ?int $categoryId): string
    {
        $scope = $categoryId === null ? 'home' : 'category:'.$categoryId;
        $versions = $categoryId === null
            ? \cache_versions(['topics', 'categories', 'home-feed'])
            : \cache_versions(['categories', 'category-topics:'.$categoryId, 'category-feed:'.$categoryId]);
        ksort($versions);
        return 'numeric-page:v4:'.$scope.':'.$pageSize.':'.$page.':'.implode(':', $versions);
    }

    public static function feed(int $page, int $pageSize, ?int $categoryId = null, ?int $itemCount = null): string
    {
        if ($page < 2) return '';
        // Bound deep scans before multiplying an untrusted page number.
        if ($page - 1 > intdiv(self::DIRECT_SCAN_ROWS, max(1, $pageSize))) $itemCount ??= \cached_topic_count('pagination', $categoryId);
        if ($itemCount !== null && $page > self::pageCount($itemCount, $pageSize)) return '';
        $offset = self::boundaryOffset($page, $pageSize);
        $cacheKey = self::feedKey($page, $pageSize, $categoryId);
        $cached = \page_cache_read($cacheKey, 120);
        if ($cached !== null) return (string)($cached[0] ?? '');
        try {
            // Keep the visibility filter on the ordered index, without a categories join.
            if ($categoryId === null) {
                $visibleIds = \visible_category_ids();
                if ($visibleIds === []) {
                    \page_cache_write($cacheKey, [''], 15);
                    return '';
                }
                $where = ' AND t.category_id IN ('.implode(',', array_fill(0, count($visibleIds), '?')).')';
                $join = ' FORCE INDEX (ix_topics_activity)';
                $args = $visibleIds;
            } else {
                $where = ' AND t.category_id=?';
                $join = ' FORCE INDEX (ix_topics_category_activity)';
                $args = [$categoryId];
            }
            // Near the end of the feed, walk the ordered index from the oldest
            // side instead: the boundary row is then only a few entries away and
            // the page stays O(1) even when the head offset is very large.
            $tailStart = $itemCount === null ? null : $itemCount - 2 - $offset;
            if ($tailStart !== null && $tailStart >= 0 && $tailStart < $offset + 1) {
                $rows = \h('SELECT t.id,t.is_pinned,t.last_post_at FROM topics t'.$join.' WHERE t.status="normal"'.$where.' ORDER BY t.is_pinned ASC,t.last_post_at ASC,t.id ASC LIMIT 2 OFFSET '.$tailStart, $args)->fetchAll();
                $exists = count($rows) === 2;
                if ($exists) $rows = [$rows[1]];
            } else {
                $rows = \h('SELECT t.id,t.is_pinned,t.last_post_at FROM topics t'.$join.' WHERE t.status="normal"'.$where.' ORDER BY t.is_pinned DESC,t.last_post_at DESC,t.id DESC LIMIT 2 OFFSET '.$offset, $args)->fetchAll();
                $exists = count($rows) === 2;
            }
            $result = $exists ? [FeedCursor::fromTopic($rows[0], $page)] : [''];
            // Positive cursors stay cached for the full window. A "page does not
            // exist" negative is cached only briefly, so a boundary change (a new
            // topic/reply that grows the listing into this page) is observed
            // within seconds instead of being stuck behind a 120s stale negative.
            \page_cache_write($cacheKey, $result, $exists ? 120 : 15);
            return (string)($result[0] ?? '');
        } finally {
            \page_cache_release('@page-lock:'.$cacheKey);
        }
    }

    /**
     * A loaded page already contains the boundary row of the next page, so the
     * next numbered page resolves from cache instead of walking the feed again.
     */
    public static function rememberNext(?int $categoryId, int $page, int $pageSize, array $lastTopic): void
    {
        if (!isset($lastTopic['id'], $lastTopic['is_pinned'], $lastTopic['last_post_at'])) return;
        $key = self::feedKey($page + 1, $pageSize, $categoryId);
        self::prefetch($key, 120, static fn() => FeedCursor::fromTopic($lastTopic, $page + 1));
    }

    public static function rememberTopicNext(int $topicId, int $page, int $pageSize, int $lastPostId): void
    {
        if ($lastPostId < 1) return;
        $key = self::topicKey($topicId, $page + 1, $pageSize);
        self::prefetch($key, 300, static fn() => $lastPostId);
    }

    /** Speculative work never waits for another request or takes over its lock. */
    private static function prefetch(string $key, int $ttl, callable $boundary): void
    {
        $lock = '@page-lock:'.$key;
        $state =& \request_cache_state();
        if (isset($state[$lock]) || \page_cache_read($key, $ttl, wait: false) !== null || !isset($state[$lock])) return;
        try {
            \page_cache_write($key, [$boundary()], $ttl);
        } finally {
            \page_cache_release($lock);
        }
    }

    private static function topicKey(int $topicId, int $page, int $pageSize): string
    {
        return 'numeric-topic-page:v2:'.$topicId.':'.$pageSize.':'.$page.':'.\cache_version('topic:'.$topicId);
    }

    public static function topicAfter(int $topicId, int $page, int $pageSize, ?int $itemCount = null): int
    {
        if ($page < 2) return 0;
        $offset = self::boundaryOffset($page, $pageSize);
        $tailStart = $itemCount === null ? null : $itemCount - 2 - $offset;
        $useTail = $tailStart !== null && $tailStart >= 0 && $tailStart < $offset + 1;
        $cached = \cached(self::topicKey($topicId, $page, $pageSize), 300, static function () use ($topicId, $offset, $tailStart, $useTail): array {
            if ($useTail) {
                // Reversed walk: rows are [first post of the page, boundary post].
                $ids = \h('SELECT id FROM posts WHERE topic_id=? AND status="normal" ORDER BY id DESC LIMIT 2 OFFSET '.$tailStart, [$topicId])->fetchAll(\PDO::FETCH_COLUMN);
                return [count($ids) === 2 ? (int)$ids[1] : 0];
            }
            $ids = \h('SELECT id FROM posts WHERE topic_id=? AND status="normal" ORDER BY id LIMIT 2 OFFSET '.$offset, [$topicId])->fetchAll(\PDO::FETCH_COLUMN);
            return [count($ids) === 2 ? (int)$ids[0] : 0];
        });
        return (int)($cached[0] ?? 0);
    }
}
