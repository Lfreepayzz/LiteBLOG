<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require dirname(__DIR__).'/app/kernel.php';

function check_performance(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

use LiteBBS\Application\NumericPageCursor;
use LiteBBS\Application\Pagination;
use LiteBBS\Framework\ResponseHalt;

putenv('LITEBBS_REDIS_HOST');
putenv('LITEBBS_HTML_MIRROR_TTL=0');
putenv('LITEBBS_PAGE_CACHE_WAIT_MS=0');

$offset = new ReflectionMethod(NumericPageCursor::class, 'boundaryOffset');
check_performance($offset->invoke(null, 2, 30) === 29, 'Page two has an incorrect boundary.');
check_performance($offset->invoke(null, 25, 100) === 2399, 'The compatibility scan exceeds the expected bound.');
$pagination = Pagination::forView(25, 900000, 30, '/', '/forum');
check_performance($pagination['page_count'] === 25 && end($pagination['pages'])['url'] === '/forum-25', 'Pagination exposed unsupported URLs.');

$_SERVER['HTTP_IF_NONE_MATCH'] = 'W/"'.substr(hash('sha256', 'old'), 0, 32).'"';
check_performance(page_cache_respond('old', [], 'HIT') === false && http_response_code() === 304, 'Unchanged HTML did not revalidate.');
http_response_code(200);
check_performance(page_cache_respond('new', [], 'MISS') && http_response_code() === 200, 'Changed HTML incorrectly returned 304.');

$key = 'performance-fixture:'.bin2hex(random_bytes(16));
$file = dirname(__DIR__).'/cache/'.hash('sha256', 'value:v2:'.$key).'.cache';
try {
    check_performance(page_cache_read($key, 120, true) === null, 'A cold key unexpectedly hit.');
    $state =& request_cache_state();
    $owner = $state['@page-lock:'.$key] ?? null;
    check_performance(is_array($owner), 'File single-flight lock was not acquired.');
    unset($state['@page-lock:'.$key]);
    try {
        page_cache_read($key, 120, true);
        throw new LogicException('An anonymous contender was allowed to refresh a locked page.');
    } catch (ResponseHalt $halt) {
        check_performance($halt->response->status === 503, 'Backpressure returned the wrong status.');
    } finally {
        $state['@page-lock:'.$key] = $owner;
    }
    page_cache_write($key, [''], 15);
    reset_request_scoped_cache();
    check_performance(page_cache_read($key, 120) === [''], 'A negative cache entry was lost.');
    file_put_contents($file, json_encode(['written'=>time() - 16, 'expires'=>time() - 1, 'value'=>['expired']]));
    reset_request_scoped_cache();
    check_performance(read_cache($key, 120) === null, 'A reader extended an expired cache entry.');
    file_put_contents($file, json_encode(['written'=>time() - 20, 'expires'=>time() + 60, 'value'=>['older']]));
    check_performance(read_cache($key, 10) === null && read_cache($key, 120) === ['older'], 'Cache reads ignored the requested maximum age.');
} finally {
    reset_request_scoped_cache();
    if (is_file($file)) unlink($file);
}

echo "Performance regression checks passed.\n";
