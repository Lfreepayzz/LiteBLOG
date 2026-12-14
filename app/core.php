<?php
declare(strict_types=1);

/**
 * Core bootstrap, routing, and shared services.
 *
 * EXTENSION BOUNDARY FOR AI AND DEVELOPERS:
 * - Do not modify this file to add plugin or theme extension APIs.
 * - Add or change plugin extension APIs only in app/plugin.php.
 * - Add or change theme extension APIs only in app/template.php.
 * - This file may call those stable APIs at domain integration points, but must
 *   not contain extension registrars, manifests, capability declarations, or
 *   package-specific behavior.
 */

namespace {
require_once __DIR__.'/version.php';
require_once __DIR__.'/mirror.php';
function config_directory(): string
{
    static $dir = null;
    if ($dir !== null) return $dir;
    $dir = LITEBBS_ROOT.'/database';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('无法创建 database 配置目录');
    }
    return $dir;
}

function config_file(): string { return config_directory().'/config.php'; }

function &config_runtime_cache(): array
{
    static $state = ['loaded' => false, 'data' => []];
    return $state;
}

function install_lock_file(): string
{
    return config_directory().'/install.lock';
}

function write_install_lock(): void
{
    $dir = config_directory();
    if (function_exists('chmod')) @chmod($dir, 0700);
    $path = $dir.'/install.lock';
    $tmp = $path.'.'.bin2hex(random_bytes(8)).'.tmp';
    if (@file_put_contents($tmp, bin2hex(random_bytes(32))."\n", LOCK_EX) === false) throw new RuntimeException('无法写入 database 安装锁');
    if (function_exists('chmod')) @chmod($tmp, 0600);
    if (!@rename($tmp, $path)) { @unlink($tmp); throw new RuntimeException('无法原子写入 database 安装锁'); }
    if (function_exists('chmod')) @chmod($path, 0600);
}

function load_config(): array
{
    $state =& config_runtime_cache();
    if ($state['loaded']) return $state['data'];
    $file = config_file();
    if (!is_file($file)) { $state = ['loaded' => true, 'data' => []]; return []; }
    $data = require $file;
    if (!is_array($data)) throw new RuntimeException('站点配置格式无效');
    $state = ['loaded' => true, 'data' => $data];
    return $data;
}

function write_config(array $config): void
{
    $dir = config_directory();
    if (function_exists('chmod')) @chmod($dir, 0700);
    $path = $dir.'/config.php';
    $tmp = $dir.'/config.php.'.bin2hex(random_bytes(8)).'.tmp';
    $contents = "<?php\nreturn ".var_export($config, true).";\n";
    if (@file_put_contents($tmp, $contents, LOCK_EX) === false) throw new RuntimeException('配置写入失败');
    if (function_exists('chmod')) @chmod($tmp, 0600);
    if (!@rename($tmp, $path)) { @unlink($tmp); throw new RuntimeException('配置原子替换失败'); }
    if (function_exists('chmod')) @chmod($path, 0600);
    clearstatcache(true, $path);
    if (function_exists('opcache_invalidate')) @opcache_invalidate($path, true);
    $state =& config_runtime_cache();
    $state = ['loaded' => true, 'data' => $config];
    invalidate('page-shell');
}

}

namespace LiteBBS\Database {

use PDO;
use RuntimeException;

final class Migration
{
    public static function run(PDO $pdo, string $name, callable $apply): bool
    {
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 5)');
        $lock->execute([$name]);
        if (!$lock->fetchColumn()) throw new RuntimeException('数据库优化正在由另一项任务执行，请稍后重试。');
        try {
            return $apply($pdo);
        } finally {
            try {
                $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
            } catch (\Throwable $error) {
                \cache_error('database migration lock release failed: '.$error->getMessage());
            }
        }
    }

    public static function record(PDO $pdo, string $version): void
    {
        $pdo->prepare('INSERT IGNORE INTO schema_migrations(version,applied_at) VALUES(?,UTC_TIMESTAMP(6))')->execute([$version]);
    }

    public static function replaceSqliteIndex(PDO $pdo, string $index, string $create): void
    {
        $owned = !$pdo->inTransaction();
        if ($owned) $pdo->beginTransaction();
        try {
            $pdo->exec('DROP INDEX IF EXISTS "'.str_replace('"', '""', $index).'"');
            $pdo->exec($create);
            if ($owned) $pdo->commit();
        } catch (\Throwable $error) {
            if ($owned && $pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }
}

spl_autoload_register(static function (string $class): void {
    if (in_array(strtolower($class), ['litebbs\\database\\sqldialect', 'litebbs\\database\\advisorylockmanager', 'litebbs\\database\\databaseconnection'], true)) {
        require_once __DIR__.'/../scripts/runtime-sqlite.php';
    }
});

}

namespace LiteBBS\Framework {
final class ResponseHalt extends \RuntimeException {
    public function __construct(public Response $response) { parent::__construct('Request completed.'); }
}

final class Request {
    public string $method;
    public string $path;
    public array $query;
    public array $post;
    public array $files;
    public array $cookies;
    public array $server;
    public array $headers;

    public function __construct(
        string $method,
        string $path,
        array $query,
        array $post,
        array $files,
        array $cookies,
        array $server,
        array $headers
    ) {
        $this->method = $method;
        $this->path = $path;
        $this->query = $query;
        $this->post = $post;
        $this->files = $files;
        $this->cookies = $cookies;
        $this->server = $server;
        $this->headers = $headers;
    }

    public static function fromGlobals(): self {
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH);
        $headers = function_exists('getallheaders') ? (getallheaders() ?: []) : [];
        return new self(
            strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            rtrim(is_string($path) ? $path : '/', '/') ?: '/',
            $_GET,
            $_POST,
            $_FILES,
            $_COOKIE,
            $_SERVER,
            is_array($headers) ? $headers : []
        );
    }

    public function context(mixed $user = null, ?\PDO $pdo = null): array {
        return [
            'method'=>$this->method,
            'path'=>$this->path,
            'request_uri'=>(string)($this->server['REQUEST_URI'] ?? $this->path),
            'query'=>$this->query,
            'post'=>$this->post,
            'files'=>$this->files,
            'cookies'=>$this->cookies,
            'server'=>$this->server,
            'headers'=>$this->headers,
            'user'=>$user,
            'pdo'=>$pdo,
        ];
    }

    public function input(string $key, mixed $default = null): mixed {
        return $this->post[$key] ?? $this->query[$key] ?? $default;
    }

    public function isSafeMethod(): bool {
        return in_array($this->method, ['GET', 'HEAD', 'OPTIONS'], true);
    }
}

final class Response {
    private array $headers = [];
    private ?\Closure $stream = null;
    public string $body;
    public int $status;

    public function __construct(string $body = '', int $status = 200) {
        $this->body = $body;
        $this->status = $status;
    }

    public function header(string $name, string $value): self {
        // Header names are a small, stable set; validate each distinct name
        // once per process and use plain substring checks for the value.
        static $validNames = [];
        if (!isset($validNames[$name])) {
            if (!preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/', $name)) {
                throw new \InvalidArgumentException('Invalid response header.');
            }
            $validNames[$name] = true;
        }
        if (str_contains($value, "\r") || str_contains($value, "\n")) {
            throw new \InvalidArgumentException('Invalid response header.');
        }
        $this->headers[$name] = $value;
        return $this;
    }

    public function json(array $data): self {
        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->body = $encoded;
        return $this->header('Content-Type', 'application/json; charset=utf-8');
    }

    public function stream(callable $stream): self {
        $this->stream = \Closure::fromCallable($stream);
        return $this;
    }

    public function headers(): array { return $this->headers; }

    public function send(): void {
        http_response_code($this->status);
        foreach ($this->headers as $name=>$value) header($name.': '.$value, true);
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD') return;
        if ($this->stream !== null) ($this->stream)();
        else echo $this->body;
    }
}

final class Container {
    private array $bindings = [];
    private array $instances = [];

    public function set(string $id, mixed $value, bool $shared = true): void {
        $this->bindings[$id] = [$value, $shared];
        unset($this->instances[$id]);
    }

    public function has(string $id): bool {
        return array_key_exists($id, $this->instances) || array_key_exists($id, $this->bindings);
    }

    public function get(string $id): mixed {
        if (array_key_exists($id, $this->instances)) return $this->instances[$id];
        if (!isset($this->bindings[$id])) throw new \RuntimeException('Service not registered: '.$id);
        [$factory, $shared] = $this->bindings[$id];
        $value = $factory instanceof \Closure ? $factory($this) : $factory;
        if ($shared) $this->instances[$id] = $value;
        return $value;
    }
}

/** Optional process-shared L1 cache; callers keep their Redis/file fallback. */
final class RuntimeCache
{
    private static function available(): bool
    {
        static $available;
        if ($available !== null) return $available;
        if (!function_exists('apcu_fetch') || !function_exists('apcu_store')) return $available = false;
        return $available = !function_exists('apcu_enabled') || apcu_enabled();
    }

    private static function key(string $key): string
    {
        static $prefix;
        $prefix ??= 'litebbs:'.substr(hash('sha256', LITEBBS_ROOT), 0, 16).':';
        return $prefix.hash('sha256', $key);
    }

    public static function get(string $key, mixed &$value): bool
    {
        if (!self::available()) return false;
        $success = false;
        $cached = apcu_fetch(self::key($key), $success);
        if (!$success) return false;
        $value = $cached;
        return true;
    }

    public static function put(string $key, mixed $value, int $ttl): void
    {
        if (self::available()) apcu_store(self::key($key), $value, max(1, $ttl));
    }
}

interface Middleware {
    public function process(Request $request, callable $next, Container $container): ?Response;
}

final class Router
{
    /** @var array<string, array{0: string[], 1: string, 2: callable, 3: string}[]> Routes indexed by HTTP method for O(1) dispatch lookup. */
    private array $routesByMethod = [];
    /** @var array{0: string[], 1: string, 2: callable, 3: string}[] Catch-all routes that match any method ("*"). */
    private array $wildcardRoutes = [];
    /** @var array<string, array{0: string[], 1: string, 2: callable, 3: string}[]> Merged method+wildcard candidate lists, built once after route registration. */
    private array $candidatesByMethod = [];

    public function add(string|array $methods, string $pattern, callable $handler): self
    {
        $methods = array_map('strtoupper', (array)$methods);
        $entry = [$methods, $pattern, $handler, self::literalPrefix($pattern)];
        foreach ($methods as $m) {
            if ($m === '*') {
                $this->wildcardRoutes[] = $entry;
            } else {
                $this->routesByMethod[$m][] = $entry;
            }
        }
        // Routes are registered during bootstrap; dropping the memo here keeps
        // later programmatic registrations correct without rebuilding per request.
        $this->candidatesByMethod = [];
        return $this;
    }

    /**
     * Longest literal run after "^". Any path matching the pattern must start
     * with it, so dispatch can reject most routes with a cheap string check
     * instead of running the regex. Empty when the pattern starts with a group.
     */
    private static function literalPrefix(string $pattern): string
    {
        // Only prefilter an anchored, case-sensitive subset. Other valid PCRE
        // patterns retain their full matching semantics through preg_match().
        $delimiter = $pattern[0] ?? '';
        $end = $delimiter === '' ? false : strrpos($pattern, $delimiter);
        if (!in_array($delimiter, ['~', '#', '/', '%', '!'], true) || $end === false
            || substr($pattern, 1, 1) !== '^'
            || strspn(substr($pattern, $end + 1), 'Du') !== strlen($pattern) - $end - 1
            || str_contains($pattern, '|') || str_contains($pattern, '(?')) return '';
        $start = 2;
        $length = strspn($pattern, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-/', $start);
        if (in_array($pattern[$start + $length] ?? '', ['?', '*', '{'], true)) return '';
        return $length > 0 ? substr($pattern, $start, $length) : '';
    }

    private static function matchesPath(array $routes, string $path): bool
    {
        foreach ($routes as [, $pattern, , $prefix]) {
            if ($prefix !== '' && !str_starts_with($path, $prefix)) continue;
            if (preg_match($pattern, $path) === 1) return true;
        }
        return false;
    }

    public function dispatch(Request $request, Container $container): ?Response
    {
        $method = $request->method;
        $path = $request->path;
        $headFallback = $method === 'HEAD'
            && !self::matchesPath($this->routesByMethod['HEAD'] ?? [], $path)
            && !self::matchesPath($this->wildcardRoutes, $path);
        $dispatchMethod = $headFallback ? 'GET' : $method;

        $allowed = [];
        // array_merge (not the + union) is required here: both arrays use
        // numeric keys, and + would silently drop every wildcard route whose
        // index already exists in the method index. The merged list only
        // depends on the registered routes, so build it at most once per method.
        if ($this->wildcardRoutes === []) {
            $candidates = $this->routesByMethod[$dispatchMethod] ?? [];
        } else {
            $candidates = $this->candidatesByMethod[$dispatchMethod]
                ??= array_merge($this->routesByMethod[$dispatchMethod] ?? [], $this->wildcardRoutes);
        }
        foreach ($candidates as [$methods, $pattern, $handler, $prefix]) {
            // Cheap literal pre-filter before the regex; most routes are
            // rejected here on any given path.
            if ($prefix !== '' && !str_starts_with($path, $prefix)) continue;
            if (!preg_match($pattern, $path, $matches)) {
                continue;
            }
            $params = [];
            foreach ($matches as $key => $value) {
                if (is_string($key)) {
                    $params[$key] = $value;
                }
            }
            $originalMethod = $request->method;
            if ($headFallback) $request->method = 'GET';
            try {
                $response = $handler($request, $container, $params);
            } finally {
                $request->method = $originalMethod;
            }
            if ($response instanceof Response) {
                return $response;
            }
            if (is_string($response)) {
                return new Response($response);
            }
            return null;
        }
        // Only unsuccessful dispatches pay for matching the other methods.
        foreach ($this->routesByMethod as $registeredMethod => $routes) {
            if ($registeredMethod === $dispatchMethod) continue;
            if (self::matchesPath($routes, $path)) $allowed[] = $registeredMethod;
        }
        if (in_array('GET', $allowed, true)) $allowed[] = 'HEAD';
        return $allowed
            ? (new Response('Method Not Allowed', 405))->header('Allow', implode(', ', array_unique($allowed)))
            : null;
    }
}


final class Kernel
{
    private array $middleware = [];
    public Container $container;
    public Router $router;

    public function __construct(?Container $container = null, ?Router $router = null)
    {
        $this->container = $container ?: new Container();
        $this->router = $router ?: new Router();
    }

    public function middleware(Middleware $middleware): self
    {
        $this->middleware[] = $middleware;
        return $this;
    }

    public function handle(Request $request, ?callable $fallback = null): ?Response
    {
        $destination = fn(Request $request): ?Response => $this->router->dispatch($request, $this->container)
            ?? ($fallback ? $fallback($request) : null);
        foreach (array_reverse($this->middleware) as $middleware) {
            $next = $destination;
            $destination = fn(Request $request): ?Response => $middleware->process($request, $next, $this->container);
        }
        try {
            return $destination($request);
        } catch (ResponseHalt $halt) {
            return $halt->response;
        } catch (\Throwable $error) {
            error_log('unhandled request error path='.$request->path.' type='.$error::class.' error='.$error->getMessage());
            return (new Response('Internal Server Error', 500))
                ->header('Content-Type', 'text/plain; charset=utf-8')
                ->header('Cache-Control', 'private, no-store');
        }
    }
}

}

namespace LiteBBS\Application {
use LiteBBS\Framework\Container;
use LiteBBS\Framework\Middleware;
use LiteBBS\Framework\Request;
use LiteBBS\Framework\Response;
use LiteBBS\Framework\ResponseHalt;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class SitemapController
{
    private const CHUNK_SIZE = 45000;
    private const XML = '<?xml version="1.0" encoding="UTF-8"?>';
    private const NS = ' xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"';

    public function __invoke(Request $request, Container $container, array $params): Response
    {
        if (!\seo_indexing_enabled()) return (new Response('Not Found', 404))->header('X-Robots-Tag', 'noindex');
        $base = \public_site_base();
        $page = (int)($params['page'] ?? 0);
        if ($page > 0 && $page > self::pages()) return new Response('Not Found', 404);
        $index = $request->path === '/sitemap.xml';
        $prefix = $index ? 'index:v2' : ($page ? 'topics:v3:'.$page : 'static:v3');
        $versions = \cache_versions(['topics', 'categories', 'sitemap']);
        $key = 'sitemap:'.$prefix.':'.implode(':', $versions).':'.hash('sha256', $base);
        $document = \public_cached($key, 3600, static fn(): array => [self::xml($base, $index, $page)]);
        $body = (string)($document[0] ?? '');
        $type = 'application/xml; charset=utf-8';
        $cache = 'public, max-age=600';
        \mirror_public_document($request->path, $body, ['topics', 'categories', 'sitemap', 'page-shell'], $type, $cache, $page ? 500 : 60, 600);
        return (new Response($body))->header('Content-Type', $type)->header('Cache-Control', $cache);
    }

    private static function pages(): int
    {
        return max(1, (int)ceil(\cached_sitemap_max_topic_id() / self::CHUNK_SIZE));
    }

    private static function xml(string $base, bool $index, int $page): string
    {
        if ($index) {
            $xml = self::XML.'<sitemapindex'.self::NS.'><sitemap><loc>'.\e($base.'/sitemap-static.xml').'</loc></sitemap>';
            $pages = self::pages();
            for ($i = 1; $i <= $pages; $i++) $xml .= '<sitemap><loc>'.\e($base.'/sitemap-topics-'.$i.'.xml').'</loc></sitemap>';
            return $xml.'</sitemapindex>';
        }
        $xml = self::XML.'<urlset'.self::NS.'>';
        if ($page === 0) {
            $xml .= '<url><loc>'.\e($base.'/').'</loc></url>';
            foreach (\h('SELECT id,slug FROM categories WHERE is_visible=1 ORDER BY id') as $category) {
                $xml .= '<url><loc>'.\e($base.\category_url(['id'=>(int)$category['id'],'slug'=>(string)$category['slug']])).'</loc></url>';
            }
        } else {
            $upper = $page * self::CHUNK_SIZE;
            $rows = \h('SELECT t.id,t.slug,t.created_at,t.category_id,c.slug category_slug,u.username,t.last_post_at FROM topics t JOIN categories c ON c.id=t.category_id JOIN users u ON u.id=t.user_id WHERE t.id>? AND t.id<=? AND t.status="normal" AND c.is_visible=1 ORDER BY t.id ASC', [$upper - self::CHUNK_SIZE, $upper]);
            while ($topic = $rows->fetch()) $xml .= '<url><loc>'.\e($base.\topic_url($topic)).'</loc><lastmod>'.\e(substr((string)$topic['last_post_at'], 0, 10)).'</lastmod></url>';
        }
        return $xml.'</urlset>';
    }
}

/**
 * Coordinates database writes so every migrated use case has identical
 * commit/rollback behavior. It deliberately reuses the request PDO.
 */
final class TransactionManager
{
    public function __construct(private ?PDO $connection = null)
    {
    }

    public function run(callable $operation): mixed
    {
        $database = $this->connection ?? \db();
        $ownsTransaction = !$database->inTransaction();

        if ($ownsTransaction) {
            $database->beginTransaction();
        }

        try {
            $result = $operation($database);
            if ($ownsTransaction) {
                $database->commit();
            }
            return $result;
        } catch (Throwable $error) {
            if ($ownsTransaction && $database->inTransaction()) {
                $database->rollBack();
            }
            throw $error;
        }
    }
}

final class AuditLogger
{
    public function record(string $action, string $targetType, ?int $targetId, array $metadata = []): void
    {
        $actor = \current_user();
        \h(
            'INSERT INTO audit_logs(actor_id,action,target_type,target_id,metadata_json,ip_prefix_hash,created_at) VALUES(?,?,?,?,?,?,UTC_TIMESTAMP(6))',
            [$actor['id'] ?? null, $action, $targetType, $targetId, json_encode($metadata, JSON_UNESCAPED_UNICODE), hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? ''))]
        );
    }
}

/** Serializes a single preference toggle without locking missing index gaps. */
final class RelationshipToggleService
{
    public function toggle(string $kind, int $userId, int $targetId): bool
    {
        [$table, $column] = match ($kind) {
            'bookmark' => ['bookmarks', 'topic_id'],
            'subscribe' => ['topic_subscriptions', 'topic_id'],
            'like' => ['reactions', 'post_id'],
            default => throw new \InvalidArgumentException('Invalid relationship toggle.'),
        };
        $database = \db();
        if ($database->inTransaction()) throw new RuntimeException('Preference toggle requires its own transaction.');
        $lock = 'litebbs:toggle:'.substr(hash('sha256', $kind.':'.$userId.':'.$targetId), 0, 48);
        if ((string)\h('SELECT GET_LOCK(?,2)', [$lock])->fetchColumn() !== '1') \fail(503, '操作繁忙，请稍后重试');
        try {
            $database->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            return transaction_manager()->run(static function () use ($kind, $userId, $targetId, $table, $column): bool {
                $where = 'user_id=? AND '.$column.'=?'.($kind === 'like' ? ' AND reaction="like"' : '');
                $exists = (bool)\h('SELECT 1 FROM '.$table.' WHERE '.$where.' FOR UPDATE', [$userId, $targetId])->fetchColumn();
                if ($exists) \h('DELETE FROM '.$table.' WHERE '.$where, [$userId, $targetId]);
                elseif ($kind === 'like') \h('INSERT INTO reactions(user_id,post_id,reaction,created_at) VALUES(?,?,"like",UTC_TIMESTAMP(6))', [$userId, $targetId]);
                else \h('INSERT INTO '.$table.'(user_id,'.$column.',created_at) VALUES(?,?,UTC_TIMESTAMP(6))', [$userId, $targetId]);
                return $exists;
            });
        } finally {
            \h('SELECT RELEASE_LOCK(?)', [$lock])->fetchColumn();
        }
    }
}

final class PasswordPolicy
{
    public const MIN_CHARACTERS = 6;
    public const MAX_CHARACTERS = 12;
    public const MAX_BYTES = 48;

    public static function accepts(string $password): bool
    {
        return strlen($password) <= self::MAX_BYTES
            && !str_contains($password, "\0")
            && preg_match('/\A.{'.self::MIN_CHARACTERS.','.self::MAX_CHARACTERS.'}\z/su', $password) === 1;
    }
}

final class DuplicateAccountIdentity extends RuntimeException
{
    public static function matches(PDOException $error): bool
    {
        $info = $error->errorInfo;
        // MySQL can qualify the index with the table name. MariaDB can return just the index name.
        return ($info[0] ?? null) === '23000'
            && (int)($info[1] ?? 0) === 1062
            && preg_match("~\\bfor key ['`](?:users\\.)?(?:username|email)['`]\\s*$~i", (string)($info[2] ?? '')) === 1;
    }
}

/** Owns the atomic persistence boundary for public account registration. */
final class AccountRegistrationService
{
    public function register(string $username, string $email, string $password): int
    {
        $hash = password_hash($password, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT);
        return transaction_manager()->run(static function (PDO $database) use ($username, $email, $hash): int {
            try {
                \h(
                    'INSERT INTO users(username,email,password_hash,created_at) VALUES(?,?,?,UTC_TIMESTAMP(6))',
                    [$username, $email, $hash]
                );
            } catch (PDOException $error) {
                if (!DuplicateAccountIdentity::matches($error)) {
                    throw $error;
                }
                throw new DuplicateAccountIdentity('Username or email is already in use.', 0, $error);
            }
            return (int)$database->lastInsertId();
        });
    }
}

/** Owns the small, asynchronous write made after a visitor has opened a topic. */
final class AttachmentService
{
    public function markPostsDeleted(array $postIds): array
    {
        $postIds = array_values(array_unique(array_filter(array_map('intval', $postIds), static fn(int $id): bool => $id > 0)));
        if (!$postIds) return [];

        $files = [];
        foreach (array_chunk($postIds, 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            foreach (\h(
                'SELECT storage_name FROM post_attachments WHERE post_id IN ('.$marks.') AND status<>"deleted" FOR UPDATE',
                $chunk
            )->fetchAll(PDO::FETCH_COLUMN) as $file) $files[] = $file;
            \h(
                'UPDATE post_attachments SET post_id=NULL,status="deleted",deleted_at=UTC_TIMESTAMP(6) WHERE post_id IN ('.$marks.') AND status<>"deleted"',
                $chunk
            );
        }
        return array_values(array_filter(array_map('strval', $files), static fn(string $file): bool => $file !== ''));
    }

}

final class AccountRegistrationController
{
    public function __construct(private AccountRegistrationService $registration = new AccountRegistrationService())
    {
    }

    public function __invoke(Request $request): void
    {
        if (\setting('registration', '1') !== '1') {
            \fail(403, '本站当前未开放注册。');
        }

        $message = '加入这个社区';
        $passwordHint = PasswordPolicy::MIN_CHARACTERS.' 至 '.PasswordPolicy::MAX_CHARACTERS.' 个字符';
        if ($request->method === 'POST') {
            \require_post();
            \limit_action('register', 3, 3600, hash('sha256', (string)($request->server['REMOTE_ADDR'] ?? '')));

            $username = $request->post['username'] ?? null;
            $username = is_string($username) ? trim($username) : '';
            $email = $request->post['email'] ?? null;
            $email = is_string($email) ? trim($email) : '';
            $password = $request->post['password'] ?? '';
            if (!preg_match('/\A[\pL\pN_-]{3,32}\z/u', $username)
                || !filter_var($email, FILTER_VALIDATE_EMAIL)
                || !is_string($password) || !PasswordPolicy::accepts($password)) {
                $message = '请检查用户名、邮箱和密码。密码'.$passwordHint.'。';
            } else {
                try {
                    \extension_authorize('user.username_reserved', ['actor'=>null, 'username'=>$username, 'operation'=>'registration']);
                    $registeredId = $this->registration->register($username, $email, $password);
                } catch (DuplicateAccountIdentity) {
                    http_response_code(409);
                    $message = '用户名或邮箱已使用。';
                }

                if (isset($registeredId)) {
                    \extension_event_async('user.registered', ['user_id'=>$registeredId]);
                    \invalidate('users');
                    \login_user($registeredId);
                    \redirect('/');
                }
            }
        }

        $formFields = \input('username', '用户名（3-32 字符）', 'text', 'minlength="3" maxlength="32"')
            .\input('email', '邮箱', 'email', 'maxlength="254"')
            .\input('password', '密码（'.$passwordHint.'）', 'password', 'minlength="'.PasswordPolicy::MIN_CHARACTERS.'" maxlength="'.PasswordPolicy::MAX_CHARACTERS.'" autocomplete="new-password"');
        $coreBody = '<p class="error">'.\e($message).'</p>'.\form('/register', '创建账户',
            $formFields.\extension_slot('register.form.fields.after', []),
            '注册').\extension_slot('register.form.after', []);
        $body = \theme_render_page('account.register', ['viewer'=>\current_user(), 'content'=>\ThemeTrustedHtml::fromCore($coreBody)], static fn(array $view): string => $coreBody);
        \page('注册', $body);
    }
}

/** Applies authorization once for the complete administration route space. */
final class AdminAuthorizationMiddleware implements Middleware
{
    public function process(Request $request, callable $next, Container $container): ?Response
    {
        if ($request->path !== '/admin' && !str_starts_with($request->path, '/admin/')) {
            return $next($request);
        }

        $user = \current_user();
        if ($user === null) {
            if ($request->path === '/admin') {
                require_once __DIR__.'/admin.php';
                return (new \AdminLoginController())->handle($request);
            }
            \redirect('/admin');
        }
        if (($user['role'] ?? '') !== 'admin') {
            \fail(403, '无权访问');
        }

        return $next($request);
    }
}

/** Records only failed or slow requests, keeping the common path allocation-free. */
final class RequestObservabilityMiddleware implements Middleware
{
    public function process(Request $request, callable $next, Container $container): ?Response
    {
        $dispatchStartedAt = microtime(true);
        $requestStartedAt = defined('LITEBBS_REQUEST_STARTED_AT') ? (float)LITEBBS_REQUEST_STARTED_AT : $dispatchStartedAt;
        try {
            $response = $next($request);
            if ($response instanceof Response) \request_timing_headers($response, $dispatchStartedAt);
            \request_observe($request, $response?->status ?? 404, $requestStartedAt);
            return $response;
        } catch (ResponseHalt $halt) {
            \request_timing_headers($halt->response, $dispatchStartedAt);
            \request_observe($request, $halt->response->status, $requestStartedAt);
            throw $halt;
        } catch (Throwable $error) {
            \request_observe($request, 500, $requestStartedAt);
            error_log('request failed path='.$request->path.' error='.$error->getMessage());
            throw $error;
        }
    }
}

/**
 * Transitional adapter: legacy handlers retain their response contract while
 * route registration and output ownership move into an object boundary.
 */
final class LegacyActionController
{
    public function __construct(private string $file, private string $handler)
    {
    }

    public function __invoke(Request $request): Response
    {
        $bufferLevel = ob_get_level();
        ob_start();
        try {
            if ($this->file === 'admin.php' && !function_exists($this->handler)) require_once __DIR__.'/admin.php';
            ($this->handler)($request);
            while (ob_get_level() > $bufferLevel + 1) ob_end_flush();
            $body = (string)ob_get_clean();
            return new Response($body, http_response_code() ?: 200);
        } catch (ResponseHalt $halt) {
            return $halt->response;
        } finally {
            while (ob_get_level() > $bufferLevel) ob_end_clean();
        }
    }
}

function transaction_manager(): TransactionManager
{
    static $manager;
    return $manager ??= new TransactionManager();
}

function audit_logger(): AuditLogger
{
    static $logger;
    return $logger ??= new AuditLogger();
}

}

namespace LiteBBS\Application {
final class AccountAuthenticator
{
    public function verify(\LiteBBS\Framework\Request $request): ?array
    {
        $identity = trim((string)($request->post['account'] ?? ''));
        $password = (string)($request->post['password'] ?? '');
        $normalized = function_exists('mb_strtolower') ? mb_strtolower($identity, 'UTF-8') : strtolower($identity);
        \limit_action('login-ip', 10, 900, hash('sha256', (string)($request->server['REMOTE_ADDR'] ?? '')));
        \limit_action('login-account', 5, 900, hash('sha256', $normalized));
        $identityColumn = filter_var($identity, FILTER_VALIDATE_EMAIL) ? 'email' : 'username';
        $user = \h('SELECT id,password_hash,status,role FROM users WHERE '.$identityColumn.'=? LIMIT 1', [$identity])->fetch();
        if (!is_array($user) || $user['status'] !== 'active' || !password_verify($password, (string)$user['password_hash'])) return null;
        if (password_needs_rehash((string)$user['password_hash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT)) {
            \h('UPDATE users SET password_hash=? WHERE id=?', [password_hash($password, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT), $user['id']]);
        }
        return $user;
    }
}

/** Runs declared security plugins before authorization and route dispatch. */
final class PluginRequestMiddleware implements \LiteBBS\Framework\Middleware
{
    public function process(\LiteBBS\Framework\Request $request, callable $next, \LiteBBS\Framework\Container $container): ?\LiteBBS\Framework\Response
    {
        // Dedicated asset handlers already enforce their package manifests.
        if (str_starts_with($request->path, '/theme-assets/') || str_starts_with($request->path, '/plugin-assets/')) {
            return $next($request);
        }
        \extension_request_boot($request);
        $response = \extension_request_before($request);
        return $response ?? $next($request);
    }
}
}

namespace {
// ===== core.php =====




function e($value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function text_slice(string $value, int $start, int $length): string { return function_exists('mb_substr') ? mb_substr($value, $start, $length, 'UTF-8') : substr($value, $start, $length); }
function text_length(string $value): int { return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value); }
function request_values_utf8_valid(array $values): bool {
    foreach ($values as $value) {
        if (is_array($value)) {
            if (!request_values_utf8_valid($value)) return false;
        } elseif (is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
            return false;
        }
    }
    return true;
}
function &session_runtime_state(): array { static $state=['migrate_legacy_cookie'=>false];return $state; }
function session_cookie_is_secure(): bool { if(request_is_https())return true;if(!is_file(config_file()))return false;$scheme=parse_url((string)(load_config()['url']??''),PHP_URL_SCHEME);return is_string($scheme)&&strtolower($scheme)==='https'; }
// PHP resends its session cache-limiter headers whenever a session restarts during
// rendering (e.g. csrf()), overwriting the response Cache-Control chosen by the page.
// Per-request session GC is disabled as well: the files handler scans the whole
// save_path on ~1% of requests, and with a populated directory that scan showed up
// as 300-350ms latency outliers. scripts/cleanup.php (cron, every 10 minutes)
// removes expired session files instead.
// PHP also emits this cookie on its own (first visit, strict-mode ID rejection,
// legacy migration). Without a lifetime those Set-Cookie headers are browser
// session cookies, so closing the browser would sign the user out again.
function configure_session(): void { static $configured=false;if($configured)return;if(session_status()===PHP_SESSION_ACTIVE)throw new RuntimeException('Session was started before LiteBBS configured it');$secure=session_cookie_is_secure();ini_set('session.use_only_cookies','1');ini_set('session.use_strict_mode','1');ini_set('session.use_trans_sid','0');ini_set('session.gc_probability','0');ini_set('session.gc_maxlifetime',(string)LITEBBS_SESSION_LIFETIME);ini_set('session.cache_limiter','');$name=$secure?'__Host-lbbs':'lbbs';session_name($name);session_set_cookie_params(['lifetime'=>LITEBBS_SESSION_LIFETIME,'secure'=>$secure,'httponly'=>true,'samesite'=>'Lax','path'=>'/']);if($secure&&!isset($_COOKIE[$name])&&isset($_COOKIE['lbbs'])&&is_string($_COOKIE['lbbs'])&&preg_match('/^[A-Za-z0-9,-]{1,128}$/',$_COOKIE['lbbs'])){$_COOKIE[$name]=$_COOKIE['lbbs'];$state=&session_runtime_state();$state['migrate_legacy_cookie']=true;}$configured=true; }
function start_session(): void { if (session_status() !== PHP_SESSION_ACTIVE) { configure_session();$host=getenv('LITEBBS_REDIS_HOST');if($host!==false&&$host!==''){if(!class_exists(Redis::class))throw new RuntimeException('Redis session storage is configured but ext-redis is unavailable');$port=(int)(getenv('LITEBBS_REDIS_PORT')?:6379);$path='tcp://'.$host.':'.$port;$options=['timeout=0.25','read_timeout=0.25'];if(getenv('LITEBBS_REDIS_PERSISTENT')!=='0')$options[]='persistent=1';$password=getenv('LITEBBS_REDIS_PASSWORD');if($password!==false&&$password!=='')$options[]='auth='.rawurlencode($password);$database=(int)(getenv('LITEBBS_REDIS_DATABASE')?:0);if($database)$options[]='database='.$database;$prefix=getenv('LITEBBS_REDIS_PREFIX')?:'litebbs';$options[]='prefix='.rawurlencode($prefix.':session:');$path.='?'.implode('&',$options);ini_set('session.save_handler','redis');ini_set('session.save_path',$path); }if(!session_start()||session_id()==='')throw new RuntimeException('PHP session_start failed');$state=&session_runtime_state();if($state['migrate_legacy_cookie']){$params=session_get_cookie_params();setcookie(session_name(),session_id(),['expires'=>session_auth_state($_SESSION)==='complete'?time()+LITEBBS_SESSION_LIFETIME:0,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);setcookie('lbbs','',['expires'=>time()-3600,'path'=>'/','secure'=>(bool)($params['secure']??true),'httponly'=>true,'samesite'=>'Lax']);unset($_COOKIE['lbbs']);$state['migrate_legacy_cookie']=false;} } }
function release_session(): void { if (session_status() === PHP_SESSION_ACTIVE && !session_write_close()) throw new RuntimeException('PHP session write failed'); }
function clear_session_cookie(): void { $params=session_get_cookie_params();setcookie(session_name(),'', ['expires'=>time()-3600,'path'=>(string)($params['path']??'/'),'secure'=>(bool)($params['secure']??false),'httponly'=>(bool)($params['httponly']??true),'samesite'=>(string)($params['samesite']??'Lax')]); }
function request_is_https(): bool { return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (PHP_SAPI !== 'cli' && getenv('LITEBBS_HTTPS') === '1'); }
function database_driver(): string
{
    static $driver = null;
    return $driver ??= strtolower((string)(load_config()['driver'] ?? 'mysql'));
}
/**
 * Predicate and bound arguments for one keyset step over (date,id).
 * SQLite keeps its index range only with the row-value spelling, MariaDB only
 * with the OR spelling (row values degrade to a full ref scan there), so the
 * dialect decides the SQL text and the argument count together.
 *
 * @return array{0:string,1:list<mixed>}
 */
function keyset_after(string $dateColumn, string $idColumn, string $date, int $id): array
{
    return database_driver() === 'sqlite'
        ? ['('.$dateColumn.','.$idColumn.')<(?,?)', [$date, $id]]
        : ['('.$dateColumn.'<? OR ('.$dateColumn.'=? AND '.$idColumn.'<?))', [$date, $date, $id]];
}
/** @return array{0:string,1:list<mixed>} */
function keyset_after_pinned(string $pinnedColumn, string $dateColumn, string $idColumn, int $pinned, string $date, int $id): array
{
    return database_driver() === 'sqlite'
        ? ['('.$pinnedColumn.','.$dateColumn.','.$idColumn.')<(?,?,?)', [$pinned, $date, $id]]
        : ['('.$pinnedColumn.'<? OR ('.$pinnedColumn.'=? AND ('.$dateColumn.'<? OR ('.$dateColumn.'=? AND '.$idColumn.'<?))))', [$pinned, $pinned, $date, $date, $id]];
}
function database_error_message(PDOException $error, string $driver = 'mysql'): string {
    if ($driver === 'sqlite') {
        $message = strtolower($error->getMessage());
        return match (true) {
            str_contains($message, 'unable to open database file') => 'SQLite 数据库文件无法打开：请检查 database/ 目录与数据库文件的路径、权限。',
            str_contains($message, 'readonly') => 'SQLite 数据库文件为只读：请检查 database/ 目录与数据库文件的写权限。',
            str_contains($message, 'database is locked'), str_contains($message, 'table is locked') => 'SQLite 数据库繁忙：请稍后重试；高并发站点建议使用 MySQL / MariaDB。',
            str_contains($message, 'no such table'), str_contains($message, 'no such column') => 'SQLite 数据库结构不完整：请在后台执行受控数据库升级。',
            default => 'SQLite 数据库不可用：请检查数据库文件是否存在且可读写。',
        };
    }
    $info=$error->errorInfo;$driverCode=(int)($info[1]??$error->getCode());return match($driverCode){1045,1698=>'数据库认证失败：请检查数据库用户名、密码，以及该用户是否允许从当前 Web 服务器连接。',1049=>'数据库不存在：请先创建填写的数据库，或更正数据库名称。',1044,1142,1143=>'数据库权限不足：该账户需要访问目标数据库并创建表、索引和初始数据。',default=>'数据库不可用：请检查数据库主机、端口、网络访问和服务状态。'}; }
function db_persistence_enabled(): bool
{
    // Persistent connections remove the TCP+auth handshake (measured ~15 ms per
    // request on Windows) from every request; the idle pool is bounded by the
    // number of PHP workers, never by request volume. Opt out on hosts whose
    // MySQL proxy resets idle sessions more aggressively than the pool timeout.
    return getenv('LITEBBS_DB_PERSISTENT') !== '0';
}
function db(): PDO
{
    static $pdo;
    if ($pdo instanceof PDO) return $pdo;

    $startedAt = hrtime(true);
    try {
        $config = load_config();
        if (database_driver() === 'sqlite') {
            $path = (string)($config['path'] ?? '');
            if ($path === '' || !is_file($path) || is_link($path) || !preg_match('/\.sqlite\z/i', $path) || realpath(dirname($path)) !== realpath(config_directory())) {
                throw new PDOException('SQLite database file is unavailable.');
            }
            $sqliteOptions = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => max(1, min(10, (int)(getenv('LITEBBS_DB_CONNECT_TIMEOUT') ?: 5))),
            ];
            if (db_persistence_enabled()) $sqliteOptions[PDO::ATTR_PERSISTENT] = true;
            $connection = new \LiteBBS\Database\DatabaseConnection('sqlite:'.$path, null, null, $sqliteOptions);
            if (db_persistence_enabled()) {
                // A pooled handle may be reused after a fatal error left a write
                // transaction open; SQLite would then hold the write lock forever.
                try { $connection->exec('ROLLBACK'); } catch (Throwable) {}
            }
            return $pdo = $connection;
        }
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => max(1, min(10, (int)(getenv('LITEBBS_DB_CONNECT_TIMEOUT') ?: 2))),
        ];
        $dsn = 'mysql:host='.$config['host'].';port='.$config['port'].';dbname='.$config['name'].';charset=utf8mb4';
        $connection = null;
        if (db_persistence_enabled()) {
            try {
                $options[PDO::ATTR_PERSISTENT] = true;
                $connection = new PDO($dsn, $config['user'], $config['pass'], $options);
                // A pooled connection may be reused after a fatal error left a
                // transaction or advisory lock open. These statements are also a
                // cheap liveness probe: after a server restart the pooled socket
                // is dead and the probe fails, which drops it for this request.
                $connection->exec('ROLLBACK');
                $connection->query('SELECT RELEASE_ALL_LOCKS()')->fetchColumn();
            } catch (Throwable $error) {
                $connection = null;
                error_log('persistent database connection unusable; using a fresh connection for this request');
            }
        }
        if (!$connection) {
            unset($options[PDO::ATTR_PERSISTENT]);
            $connection = new PDO($dsn, $config['user'], $config['pass'], $options);
        }
        return $pdo = $connection;
    } catch (PDOException $error) {
        if (PHP_SAPI === 'cli') throw $error;
        error_log('database connection failed code='.(string)$error->getCode());
        // The themed error page may depend on the same database.
        $response = (new \LiteBBS\Framework\Response('数据库暂不可用，请稍后重试。', 503))
            ->header('Content-Type', 'text/plain; charset=utf-8')
            ->header('Cache-Control', 'private, no-store');
        if (defined('LITEBBS_FRAMEWORK_DISPATCH')) throw new \LiteBBS\Framework\ResponseHalt($response);
        $response->send();
        exit;
    } finally {
        $state =& request_cache_state();
        $state['@db-connect-ms'] = (float)($state['@db-connect-ms'] ?? 0) + (hrtime(true) - $startedAt) / 1e6;
    }
}
function database_host_is_valid(string $host): bool {
    $host=trim($host);
    if ($host==='' || strlen($host)>253 || preg_match('~[\x00-\x20\\\\/]~',$host)) return false;
    if (strcasecmp($host,'localhost')===0) return true;
    if (filter_var($host,FILTER_VALIDATE_IP)) return true;
    if (!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/i',$host)) return false;
    return true;
}
function h(string $sql, array $args = []): PDOStatement
{
    // Reuse prepared statements per request. With emulated prepares disabled
    // the server keeps the prepared statement on the connection, so repeated
    // executions of the same SQL skip the extra prepare round trip.
    static $statements = [];
    $pdo = db();
    $startedAt = hrtime(true);
    try {
        $statement = $statements[$sql] ?? null;
        if (!$statement instanceof PDOStatement) {
            $statement = $pdo->prepare($sql);
            if (count($statements) < 128) $statements[$sql] = $statement;
        }
        $statement->execute($args);
        return $statement;
    } finally {
        $state =& request_cache_state();
        $state['@sql-count'] = (int)($state['@sql-count'] ?? 0) + 1;
        $milliseconds = (hrtime(true) - $startedAt) / 1e6;
        $state['@sql-ms'] = (float)($state['@sql-ms'] ?? 0) + $milliseconds;
    }
}
function redirect(string $to, int $status=303): void { $location=(str_starts_with($to,'/')&&!str_starts_with($to,'//')&&!preg_match('/[\\\\\x00-\x1f\x7f]/',$to))?$to:'/';if(defined('LITEBBS_FRAMEWORK_DISPATCH'))throw new \LiteBBS\Framework\ResponseHalt((new \LiteBBS\Framework\Response('', $status))->header('Location',$location));header('Location: '.$location,true,$status);exit; }
function csrf(): string { $state=&request_cache_state();if(isset($state['@csrf'])&&is_string($state['@csrf']))return $state['@csrf'];start_session();if(empty($_SESSION['csrf']))$_SESSION['csrf']=bin2hex(random_bytes(32));$token=(string)$_SESSION['csrf'];release_session();$state['@csrf']=$token;return $token; }
function verify_csrf_token(string $submitted): bool { start_session();$stored=$_SESSION['csrf']??null;$valid=is_string($stored)&&$stored!==''&&$submitted!==''&&hash_equals($stored,$submitted);if(!$valid)error_log('csrf rejected: '.(!isset($_COOKIE[session_name()])?'session cookie missing':(!is_string($stored)||$stored===''?'session token missing':'token mismatch')));release_session();return $valid; }
function confirmation_token(string $action,string $subject): string {
    start_session();
    try {
        $now=time();
        $tokens=&$_SESSION['confirmations'];
        $tokens??=[];
        foreach($tokens as $key=>$item) {
            if(($item['expires']??0)<$now) unset($tokens[$key]);
        }
        $token=bin2hex(random_bytes(32));
        $tokens[$token]=['action'=>$action,'subject'=>$subject,'expires'=>$now+300];
        return $token;
    } finally { release_session(); }
}
function require_confirmation(string $action,string $subject,string $token): void { start_session();$item=$_SESSION['confirmations'][$token]??null;unset($_SESSION['confirmations'][$token]);release_session();if(!is_array($item)||($item['expires']??0)<time()||!hash_equals((string)($item['action']??''),$action)||!hash_equals((string)($item['subject']??''),$subject))fail(403,'确认令牌无效或已过期'); }
function setting(string $key, string $default=''): string { $state=&request_cache_state();$current=cache_version('settings');$memo=$state['@settings']??null;if(!is_array($memo)||($memo['version']??null)!==$current){$values=cached('settings:all:'.$current,60,static function(): array {$out=[];foreach(h('SELECT setting_key,setting_value FROM settings')->fetchAll() as $row)$out[$row['setting_key']]=$row['setting_value'];return $out;});$memo=['version'=>$current,'values'=>$values];$state['@settings']=$memo;}return (string)($memo['values'][$key]??$default); }
function install_token(): string { start_session();$token=time().'.'.bin2hex(random_bytes(16));$_SESSION['install_token']=$token;release_session();return $token; }
function verify_install_token(string $token): bool { start_session();$valid=isset($_SESSION['install_token']) && hash_equals($_SESSION['install_token'],$token) && abs(time()-(int)explode('.',$token)[0])<3600;release_session();return $valid; }
function request_url_parts(string $url): ?array { if($url===''||preg_match('/[\x00-\x20\\\\@]/',$url))return null;$parts=parse_url($url);if(!is_array($parts)||isset($parts['user'])||isset($parts['pass'])||strtolower((string)($parts['scheme']??''))!=='https'||!isset($parts['host']))return null;$host=strtolower((string)$parts['host']);if($host===''||strlen($host)>253)return null;$port=(int)($parts['port']??443);if($port<1||$port>65535)return null;return ['scheme'=>'https','host'=>$host,'port'=>$port]; }
function request_origin_parts(string $url): ?array { if($url===''||preg_match('/[\x00-\x20\\\\@]/',$url))return null;$parts=parse_url($url);$scheme=strtolower((string)($parts['scheme']??''));if(!is_array($parts)||isset($parts['user'])||isset($parts['pass'])||!in_array($scheme,['http','https'],true)||!isset($parts['host']))return null;$host=strtolower((string)$parts['host']);$defaultPort=$scheme==='https'?443:80;$port=(int)($parts['port']??$defaultPort);if($host===''||strlen($host)>253||$port<1||$port>65535)return null;return ['scheme'=>$scheme,'host'=>$host,'port'=>$port]; }
function same_request_origin(string $source,string $expected): bool { $actual=request_origin_parts($source);$target=request_origin_parts($expected);return $actual!==null&&$target!==null&&$actual===$target; }
function install_request_origin(): ?string { $host=(string)($_SERVER['HTTP_HOST']??'');if($host===''||preg_match('/[\x00-\x20\\\\\/\?\#@]/',$host))return null;$scheme=request_is_https()?'https':'http';return request_origin_parts($scheme.'://'.$host)!==null?$scheme.'://'.$host:null; }
function require_post(): void { if(($_SERVER['REQUEST_METHOD']??'')!=='POST')fail(405,'只接受 POST 请求');$requestPath=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);$install=in_array($requestPath,['/install','/install.php'],true);if($install){if(!verify_install_token((string)($_POST['install_token']??'')))fail(403,'安装 nonce 无效');}elseif(!verify_csrf_token((string)($_POST['csrf']??'')))fail(403,'CSRF token 无效');$source=(string)($_SERVER['HTTP_ORIGIN']??$_SERVER['HTTP_REFERER']??'');$configuredUrl=$install?'':trim((string)(load_config()['url']??''));$expected=$install?install_request_origin():($configuredUrl!==''?$configuredUrl:install_request_origin());if($source===''||$expected===''||!same_request_origin($source,$expected))fail(403,'来源校验失败');if($install){start_session();unset($_SESSION['install_token']);release_session();} }
function fail(int $status, string $message): never
{
    if (defined('LITEBBS_FRAMEWORK_DISPATCH')) {
        throw new \LiteBBS\Framework\ResponseHalt(litebbs_error_response($status, $message));
    }

    (new \LiteBBS\Framework\Response($message, $status))
        ->header('Content-Type', 'text/plain; charset=utf-8')
        ->header('Cache-Control', 'private, no-store')
        ->send();
    exit;
}
function session_auth_state(array $session): string { $present=array_map(static fn(string $key):bool=>array_key_exists($key,$session),['sid','uid','token']);if(!in_array(true,$present,true))return 'anonymous';return !in_array(false,$present,true)&&(int)$session['sid']>0&&(int)$session['uid']>0&&is_string($session['token'])&&$session['token']!==''?'complete':'invalid'; }
function current_user(): ?array {
    // Memoized per request in request_cache_state(), which
    // reset_request_scoped_cache() clears at the start of every request.
    // A process-static memo would leak the authenticated user across requests
    // handled by the same PHP-FPM worker.
    $state =& request_cache_state();
    if (isset($state['@current-user:loaded'])) return $state['@current-user:user'] ?? null;
    $state['@current-user:loaded'] = true;
    $state['@current-user:user'] = null;
    if(!is_file(install_lock_file())||!is_file(config_file())||empty($_COOKIE[session_name()]))return null;

    start_session();
    $authState=session_auth_state($_SESSION);
    if($authState==='anonymous'){
        if(!empty($_SESSION['csrf'])&&is_string($_SESSION['csrf']))$state['@csrf']=$_SESSION['csrf'];
        release_session();
        return null;
    }
    $sid=(int)($_SESSION['sid']??0);
    $uid=(int)($_SESSION['uid']??0);
    $token=(string)($_SESSION['token']??'');
    if($authState==='invalid'){
        $_SESSION=[];
        release_session();
        clear_session_cookie();
        return null;
    }
    // Release the per-browser PHP session lock before authentication queries.
    // This permits parallel reads from the same signed-in browser.
    if(!empty($_SESSION['csrf'])&&is_string($_SESSION['csrf']))$state['@csrf']=$_SESSION['csrf'];
    release_session();

    $user=h('SELECT u.id,u.username,u.email,u.role,u.is_developer,u.points,u.locale,u.avatar_path,u.bio,u.created_at,s.user_agent_hash,s.last_seen_at FROM sessions s JOIN users u ON u.id=s.user_id WHERE s.id=? AND s.user_id=? AND s.token_hash=? AND s.expires_at>UTC_TIMESTAMP(6) AND u.status="active"',[$sid,$uid,hash('sha256',$token)])->fetch()?:null;
    if(!$user){
        start_session();
        $_SESSION=[];
        release_session();
        clear_session_cookie();
        return null;
    }
    $ua=hash('sha256',substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,200));
    if(!hash_equals((string)$user['user_agent_hash'],$ua)){
        h('DELETE FROM sessions WHERE id=?',[$sid]);
        start_session();
        $_SESSION=[];
        release_session();
        clear_session_cookie();
        return null;
    }
    // last_seen_at is stored in UTC; parse it as UTC regardless of the PHP
    // default timezone, otherwise the comparison is always true outside UTC and
    // every signed-in request performs a session write.
    // The SQL guard keeps parallel tabs from queueing identical writes: the
    // PHP check decides whether to attempt the refresh, the WHERE clause makes
    // the first committed refresh win and every later probe a no-op.
    if(strtotime((string)$user['last_seen_at'].' UTC')<time()-300)h('UPDATE sessions SET last_seen_at=UTC_TIMESTAMP(6) WHERE id=? AND last_seen_at<DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 300 SECOND)',[$sid]);
    unset($user['user_agent_hash'],$user['last_seen_at']);
    $state['@current-user:user'] = $user;
    return $user;
}
function login_user(int $id): void { start_session();if(!session_regenerate_id(true))throw new RuntimeException('PHP session ID regeneration failed');$_COOKIE[session_name()]=session_id();$cookie=session_get_cookie_params();setcookie(session_name(),session_id(),['expires'=>time()+LITEBBS_SESSION_LIFETIME,'path'=>(string)($cookie['path']??'/'),'secure'=>(bool)($cookie['secure']??false),'httponly'=>(bool)($cookie['httponly']??true),'samesite'=>(string)($cookie['samesite']??'Lax')]);$token=bin2hex(random_bytes(32));$ip=(string)($_SERVER['REMOTE_ADDR']??'');$prefix=strpos($ip,':')!==false?substr($ip,0,strrpos($ip,':')):$ip;h('INSERT INTO sessions(user_id,token_hash,expires_at,last_seen_at,user_agent_hash,ip_prefix_hash) VALUES(?,?,DATE_ADD(UTC_TIMESTAMP(6),INTERVAL '.LITEBBS_SESSION_LIFETIME.' SECOND),UTC_TIMESTAMP(6),?,?)',[$id,hash('sha256',$token),hash('sha256',substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,200)),hash('sha256',$prefix)]);$_SESSION=['uid'=>$id,'sid'=>(int)db()->lastInsertId(),'token'=>$token,'csrf'=>bin2hex(random_bytes(32))];release_session(); }
function admin(): array { $u=current_user();if(!$u)redirect('/login');if($u['role']!=='admin')fail(403,'无权访问');return $u; }
function enforce_post_interval(int $userId, bool $lockUser = false): void { $interval=(int)setting('post_interval','0');if($interval<=0)return;if($lockUser)h('SELECT id FROM users WHERE id=? FOR UPDATE',[$userId])->fetchColumn();$last=h('SELECT created_at FROM posts WHERE user_id=? ORDER BY created_at DESC,id DESC LIMIT 1',[$userId])->fetchColumn();if(!is_string($last)||$last==='')return;$remaining=$interval-(time()-(int)strtotime($last.' UTC'));if($remaining>0)fail(429,'发帖间隔尚未结束，请在 '.$remaining.' 秒后重试'); }
function enforce_content_rate_limit(string $kind,int $userId): void { if(!in_array($kind,['topic','reply'],true))throw new InvalidArgumentException('Unknown content rate-limit kind.');$max=(int)setting($kind.'_rate_max','0');if($max<=0)return;$window=max(1,(int)setting($kind.'_rate_window','300'));$label=$kind==='topic'?'发布主题':'回复';limit_action($kind.'-create:configured:'.$max.':'.$window,$max,$window,'user:'.$userId,$label.'操作过于频繁，请稍后再试'); }
function limit_action(string $action,int $max,int $seconds,string $identity,string $message='操作过于频繁，请稍后再试'): void { $max=max(1,min(1000000,$max));$seconds=max(1,min(86400,$seconds));$bucket=hash('sha256',$action.'|'.$identity);$redis=redis_cache_client();if($redis){try{$key=shared_cache_key('rate:'.$bucket);$count=(int)$redis->eval("local n=redis.call('INCR',KEYS[1]); if n==1 then redis.call('EXPIRE',KEYS[1],ARGV[1]); end; return n",[$key,(string)$seconds],1);if($count>$max)fail(429,$message);return;}catch(\LiteBBS\Framework\ResponseHalt $halt){throw $halt;}catch(Throwable $error){cache_error('Redis rate limit failed: '.$error->getMessage());if((getenv('LITEBBS_REDIS_HOST')?:'')!=='')throw new RuntimeException('Shared Redis rate limiting is unavailable',0,$error);}}elseif((getenv('LITEBBS_REDIS_HOST')?:'')!=='')throw new RuntimeException('Shared Redis rate limiting is unavailable');$pdo=db();$ownsTransaction=!$pdo->inTransaction();if($ownsTransaction)$pdo->beginTransaction();try{h('INSERT INTO rate_limits(bucket,counter,reset_at) VALUES(?,1,DATE_ADD(UTC_TIMESTAMP(6),INTERVAL '.$seconds.' SECOND)) ON DUPLICATE KEY UPDATE counter=IF(reset_at<=UTC_TIMESTAMP(6),1,counter+1),reset_at=IF(reset_at<=UTC_TIMESTAMP(6),DATE_ADD(UTC_TIMESTAMP(6),INTERVAL '.$seconds.' SECOND),reset_at)',[$bucket]);$count=(int)h('SELECT counter FROM rate_limits WHERE bucket=? FOR UPDATE',[$bucket])->fetchColumn();if($ownsTransaction)$pdo->commit();}catch(Throwable $error){if($ownsTransaction&&$pdo->inTransaction())$pdo->rollBack();throw $error;}if($count>$max)fail(429,$message); }
function unread_counts(int $userId): array { return cached('unread:v1:'.$userId.':'.cache_version('unread-user:'.$userId),60,static function()use($userId):array{$counts=h('SELECT (SELECT COUNT(*) FROM notifications WHERE user_id=? AND read_at IS NULL) notifications,(SELECT COUNT(*) FROM private_messages WHERE recipient_id=? AND read_at IS NULL) messages',[$userId,$userId])->fetch()?:[];return [(int)($counts['notifications']??0),(int)($counts['messages']??0)];}); }
function render_md(string $text): string { $lines=preg_split('/\R/u',$text)?:[];$html='';$quote=[];$flush=function()use(&$html,&$quote):void{if($quote){$html.='<blockquote>'.nl2br(e(implode("\n",$quote)),false).'</blockquote>';$quote=[];}};foreach($lines as $index=>$line){if(str_starts_with($line,'> ')){$quote[]=substr($line,2);continue;}$flush();$html.=e($line);if($index<count($lines)-1)$html.='<br>';} $flush();return $html; }
function form(string $action,string $title,string $fields,string $submitLabel='保存'): string { $token=in_array($action,['/install','/install.php'],true)?'<input type="hidden" name="install_token" value="'.e(install_token()).'">':'<input type="hidden" name="csrf" value="'.e(csrf()).'">';return '<form class="form" method="post" action="'.e($action).'"><h1>'.e($title).'</h1>'.$token.$fields.'<button class="primary">'.e($submitLabel).'</button></form>'; }
function input(string $name,string $label,string $type='text',string $attrs=''): string { return '<label>'.e($label).'<input name="'.e($name).'" type="'.e($type).'" '.$attrs.' required></label>'; }
function audit(string $action,string $type,?int $id,array $meta=[]): void { \LiteBBS\Application\audit_logger()->record($action,$type,$id,$meta); }
function remove_tree(string $path): void { if (is_link($path)) { @unlink($path); return; } if (!is_dir($path)) return; foreach (scandir($path) ?: [] as $item) { if ($item === '.' || $item === '..') continue; $child = $path.'/'.$item; if (is_dir($child) && !is_link($child)) remove_tree($child); else @unlink($child); } @rmdir($path); }
function permanently_delete_topic(int $id): void
{
    $categoryId = 0;
    $actorId = (int)(current_user()['id'] ?? 0);
    \LiteBBS\Application\transaction_manager()->run(static function () use ($id, &$categoryId, $actorId): void {
        $topic = h('SELECT id,category_id,user_id FROM topics WHERE id=? FOR UPDATE', [$id])->fetch();
        if (!$topic) fail(404, '主题不存在或已删除');
        extension_authorize('topic.delete', ['actor'=>current_user(), 'topic'=>$topic]);
        $categoryId = (int)$topic['category_id'];
        // Keep the lifecycle payload contract, but never expand it into SQL parameters.
        $postIds = array_map('intval', h('SELECT id FROM posts WHERE topic_id=? ORDER BY id FOR UPDATE', [$id])->fetchAll(PDO::FETCH_COLUMN));
        (new \LiteBBS\Application\AttachmentService())->markPostsDeleted($postIds);
        $payload = ['topic_id'=>$id, 'category_id'=>$categoryId, 'actor_id'=>$actorId, 'post_ids'=>$postIds];
        extension_event_sync('topic.deleting', $payload);
        extension_event_sync('topic.deleting.v2', $payload);
        $deltas = [];
        $queries = [
            'SELECT user_id,SUM(delta) AS delta FROM point_ledger WHERE ref_type="topic" AND ref_id=? GROUP BY user_id FOR UPDATE',
            'SELECT l.user_id,SUM(l.delta) AS delta FROM posts p STRAIGHT_JOIN point_ledger l ON l.ref_type="post" AND l.ref_id=p.id WHERE p.topic_id=? GROUP BY l.user_id FOR UPDATE',
        ];
        foreach ($queries as $sql) {
            foreach (h($sql, [$id])->fetchAll() as $delta) {
                $userId = (int)$delta['user_id'];
                $deltas[$userId] = ($deltas[$userId] ?? 0) + (int)$delta['delta'];
            }
        }
        ksort($deltas, SORT_NUMERIC);
        foreach ($deltas as $userId => $delta) h('UPDATE users SET points=points-? WHERE id=?', [$delta, $userId]);
        h('DELETE FROM point_ledger WHERE ref_type="topic" AND ref_id=?', [$id]);
        h('DELETE l FROM posts p STRAIGHT_JOIN point_ledger l ON l.ref_type="post" AND l.ref_id=p.id WHERE p.topic_id=?', [$id]);
        h('DELETE FROM notifications WHERE topic_id=?', [$id]);
        h('DELETE n FROM notifications n JOIN posts p ON p.id=n.post_id WHERE p.topic_id=?', [$id]);
        h('DELETE r FROM post_revisions r JOIN posts p ON p.id=r.post_id WHERE p.topic_id=?', [$id]);
        h('UPDATE post_attachments a JOIN posts p ON p.id=a.post_id SET a.post_id=NULL WHERE p.topic_id=?', [$id]);
        h('DELETE FROM posts WHERE topic_id=?', [$id]);
        h('DELETE FROM topics WHERE id=?', [$id]);
        audit('topic.permanently_deleted', 'topic', $id);
        extension_enqueue_async_event('topic.deleted', $payload);
    });
    invalidate('topic:'.$id);
    invalidate_topic_listing_cache($categoryId, true);
    invalidate('admin-dashboard');
    search_remove_topics([$id]);
}
function moderate_topic(int $id,string $column,int $value,string $action): void { if($id<1||!in_array($column,['is_pinned','is_locked'],true)||!in_array($value,[0,1],true))fail(400,'操作无效');$topic=h('SELECT category_id FROM topics WHERE id=?',[$id])->fetch();if(!$topic)fail(404,'主题不存在或已删除');h('UPDATE topics SET '.$column.'=? WHERE id=?',[$value,$id]);audit('topic.'.$action,'topic',$id);extension_event_async('topic.moderated',['topic_id'=>$id,'category_id'=>(int)$topic['category_id'],'action'=>$action,'value'=>$value,'actor_id'=>(int)(current_user()['id']??0)]);if($column==='is_locked')invalidate_topic_read_cache($id,(int)$topic['category_id']);else invalidate_topic_listing_cache((int)$topic['category_id']); }
function cache_error(string $message): void {
    $state =& request_cache_state();
    if (!isset($state['@cache-errors'][$message]) && count($state['@cache-errors'] ?? []) < 5) {
        $state['@cache-errors'][$message] = true;
        error_log('cache: '.$message);
    }
}
function request_observe(\LiteBBS\Framework\Request $request, int $status, float $startedAt): void {
    $duration = round((microtime(true) - $startedAt) * 1000, 1);
    $state =& request_cache_state();
    $slowMilliseconds = max(1, (int)(getenv('LITEBBS_SLOW_REQUEST_MS') ?: 300));
    if ($status < 500 && $duration < $slowMilliseconds && empty($state['@cache-wait-timeouts'])) return;
    error_log('request method='.$request->method.' path='.$request->path.' status='.$status.' duration_ms='.$duration.' sql_count='.(int)($state['@sql-count'] ?? 0).' sql_ms='.round((float)($state['@sql-ms'] ?? 0), 1).' cache_wait_ms='.round((float)($state['@cache-wait-ms'] ?? 0), 1).' cache_wait_timeouts='.(int)($state['@cache-wait-timeouts'] ?? 0).' peak_bytes='.memory_get_peak_usage(true).' request_bytes='.(int)($_SERVER['CONTENT_LENGTH'] ?? 0));
}
function request_timing_headers(\LiteBBS\Framework\Response $response, float $startedAt): void {
    // Diagnostics can be switched off in production; sampling opcache status
    // and the hostname on every request is pure overhead when nobody reads it.
    if (getenv('LITEBBS_TIMING_HEADERS') === '0') return;
    $state =& request_cache_state();
    // Only the node label is expensive (gethostname is a syscall on Windows
    // and never changes for a machine), so it is the only part cached. Cache
    // backend and OPcache state are probed per request: persisting them in the
    // shared file cache let one process started with a different php.ini
    // misreport the whole node for five minutes.
    $node = '';
    // read_cache() probes APCu first, so a separate RuntimeCache entry for the
    // same value only added a second lookup and a guaranteed cold-start miss.
    $storedNode = read_cache('diagnostics:node', 300);
    if (is_string($storedNode[0] ?? null) && preg_match('/^[a-f0-9]{8}$/D', $storedNode[0]) === 1) $node = $storedNode[0];
    if ($node === '') {
        $node = substr(hash('sha256', (string)@gethostname().'|'.LITEBBS_ROOT), 0, 8);
        write_cache('diagnostics:node', [$node], 300);
    }
    $cache = getenv('LITEBBS_REDIS_HOST') ? 'redis' : ((function_exists('apcu_enabled') && apcu_enabled()) ? 'apcu' : 'file');
    $opcache = function_exists('opcache_get_status') && @opcache_get_status(false) !== false ? 'on' : 'off';
    $now = microtime(true);
    $dispatch = max(0.0, ($now - $startedAt) * 1000);
    $requestStartedAt = defined('LITEBBS_REQUEST_STARTED_AT') ? (float)LITEBBS_REQUEST_STARTED_AT : $startedAt;
    $php = max($dispatch, ($now - $requestStartedAt) * 1000);
    // Keep app as the complete PHP duration for older performance-check pages.
    $response->header('Server-Timing', 'php;dur='.round($php, 1).', app;dur='.round($php, 1).', dispatch;dur='.round($dispatch, 1).', db;dur='.round((float)($state['@sql-ms'] ?? 0), 1).';desc="'.(int)($state['@sql-count'] ?? 0).' queries", connect;dur='.round((float)($state['@db-connect-ms'] ?? 0), 1).', cachewait;dur='.round((float)($state['@cache-wait-ms'] ?? 0), 1).', cache;desc="'.$cache.'", opcache;desc="'.$opcache.'", node;desc="'.$node.'"');
}
function asset_version(string $file): string { static $versions=[];if(isset($versions[$file]))return $versions[$file];$modified=@filemtime($file);$size=@filesize($file);if($modified===false||$size===false)throw new RuntimeException('Asset is unavailable.');$key='asset-version:v1:'.hash('sha256',$file.'|'.$modified.'|'.$size);$value=cached($key,86400,static function()use($file):array{$hash=hash_file('sha256',$file);if($hash===false)throw new RuntimeException('Cannot hash asset.');return [substr($hash,0,12)];});return $versions[$file]=(string)($value[0]??''); }
function redis_circuit_flag_path(): string { return LITEBBS_ROOT.'/cache/redis-down.flag'; }
function redis_circuit_is_open(): bool
{
    // A shared flag short-circuits connection attempts for a few seconds after
    // a Redis outage, so every request does not pay the 250ms connect timeout.
    static $open = null;
    if ($open !== null) return $open;
    $modified = @filemtime(redis_circuit_flag_path());
    return $open = $modified !== false && $modified >= time() - 5;
}
function redis_circuit_trip(): void
{
    $file = redis_circuit_flag_path();
    $dir = dirname($file);
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    @file_put_contents($file, (string)time(), LOCK_EX);
}
function redis_circuit_reset(): void
{
    @unlink(redis_circuit_flag_path());
}
function redis_cache_client(): ?Redis {
    static $client = false;
    if ($client instanceof Redis) {
        $state =& request_cache_state();
        if (!empty($state['@redis-failed'])) return null;
    }
    if ($client !== false) return $client;
    $host = getenv('LITEBBS_REDIS_HOST');
    if ($host === false || $host === '') return $client = null;
    if (redis_circuit_is_open()) return $client = null;
    if (!class_exists(Redis::class)) { cache_error('Redis is configured but ext-redis is unavailable'); return $client = null; }
    try {
        $redis = new Redis();
        $timeout = (float)(getenv('LITEBBS_REDIS_TIMEOUT') ?: 0.25);
        if ($timeout <= 0 || $timeout > 5) $timeout = 0.25;
        $port = (int)(getenv('LITEBBS_REDIS_PORT') ?: 6379);
        $connected = getenv('LITEBBS_REDIS_PERSISTENT') === '0'
            ? $redis->connect($host, $port, $timeout)
            : $redis->pconnect($host, $port, $timeout);
        if (!$connected) throw new RuntimeException('connect failed');
        $redis->setOption(Redis::OPT_READ_TIMEOUT, $timeout);
        $password = getenv('LITEBBS_REDIS_PASSWORD');
        if ($password !== false && $password !== '' && !$redis->auth($password)) throw new RuntimeException('authentication failed');
        $database = (int)(getenv('LITEBBS_REDIS_DATABASE') ?: 0);
        if ($database !== 0 && !$redis->select($database)) throw new RuntimeException('database selection failed');
        redis_circuit_reset();
        return $client = $redis;
    } catch (Throwable $error) { redis_circuit_trip(); $state=&request_cache_state();$state['@redis-failed']=true;cache_error('Redis unavailable: '.$error->getMessage()); return $client = null; }
}
function shared_cache_key(string $key): string { return (getenv('LITEBBS_REDIS_PREFIX') ?: 'litebbs').':'.hash('sha256', $key); }
function &request_cache_state(): array { static $state=[];return $state; }
/**
 * Clears per-request memoized state at the start of every request.
 *
 * PHP-FPM already resets userland statics at request shutdown. This explicit
 * reset also supports callers that reuse the core cache helpers in one process;
 * it is not a complete reset of every plugin, theme, or database service.
 * Release owned page locks before discarding their handles.
 */
function reset_request_scoped_cache(): void
{
    $state =& request_cache_state();
    foreach (array_keys($state) as $key) {
        if (is_string($key) && str_starts_with($key, '@page-lock:')) page_cache_release($key);
    }
    $state = [];

    $config =& config_runtime_cache();
    $config = ['loaded' => false, 'data' => []];

    $session =& session_runtime_state();
    $session = ['migrate_legacy_cookie' => false];
}
/**
 * Encode a cache entry as valid UTF-8 JSON. Legacy rows may hold non-UTF-8
 * bytes (e.g. an imported GBK title); one such value must not disable the
 * shared cache for an entire page. The renderer already substitutes those
 * bytes through e(), so substituting here keeps cache and render consistent.
 */
function cache_json_encode(array $entry, string $key, bool &$substituted = false): ?string
{
    $substituted = false;
    try {
        return json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        static $reported = [];
        try {
            $encoded = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            cache_error('cannot encode cache value for key='.$key);
            return null;
        }
        if (!isset($reported[$key])) {
            $reported[$key] = true;
            cache_error('cache value for key='.$key.' contained invalid UTF-8; substituted');
        }
        $substituted = true;
        return $encoded;
    }
}
/**
 * The entry to publish to every tier: when the encoder substituted invalid
 * UTF-8, returning the decoded copy keeps Redis/APCu/request state/file
 * byte-identical instead of letting an L1 hit bypass the substitution.
 */
function cache_entry_published(array $entry, string $encoded): array
{
    $decoded = json_decode($encoded, true);
    return is_array($decoded) && is_array($decoded['value'] ?? null) ? $decoded : $entry;
}
function write_cache(string $key, array $data, int $ttl = 300): void
{
    $ttl = max(1, $ttl);
    maybe_clean_cache_files();
    $now = time();
    $entry = ['written'=>$now, 'expires'=>$now + $ttl, 'value'=>$data];
    $substituted = false;
    $encoded = cache_json_encode($entry, $key, $substituted);
    if ($encoded === null) return;
    if ($substituted) $entry = cache_entry_published($entry, $encoded);
    $state =& request_cache_state();
    $state[$key] = $entry;
    if ($redis = redis_cache_client()) {
        try {
            if ($redis->setex(shared_cache_key('value:v2:'.$key), $ttl, $encoded)) {
                \LiteBBS\Framework\RuntimeCache::put('redis:value:v2:'.$key, $entry, min(2, $ttl));
                return;
            }
            throw new RuntimeException('SETEX failed');
        } catch (Throwable $error) {
            $state['@redis-failed'] = true;
            redis_circuit_trip();
            cache_error('Redis write failed; using local cache: '.$error->getMessage());
        }
    }
    \LiteBBS\Framework\RuntimeCache::put('value:v2:'.$key, $entry, $ttl);
    $dir = LITEBBS_ROOT.'/cache';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) { cache_error('cannot create cache directory'); return; }
    $path = $dir.'/'.hash('sha256', 'value:v2:'.$key).'.cache';
    $tmp = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
    if (@file_put_contents($tmp, $encoded) !== false) {
        // Readers on other workers can briefly hold the target open; on Windows
        // replacing such a file fails, so retry briefly before falling back to a
        // direct locked write (a torn read decodes as a miss, never as bad data).
        for ($attempt = 0; $attempt < 3; $attempt++) {
            if (@rename($tmp, $path)) return;
            usleep(1000);
        }
        if (@file_put_contents($path, $encoded, LOCK_EX) !== false) { @unlink($tmp); return; }
        @unlink($tmp);
    }
    cache_error('cannot publish cache file');
}
function read_cache(string $key, int $ttl = 300): ?array
{
    $entry = read_cache_entry($key, $ttl);
    return is_array($entry) && $entry['fresh'] ? $entry['value'] : null;
}
/**
 * Read one cache entry in a single storage pass. With $staleTtl > 0 an expired
 * entry is still returned (fresh=false) while it remains inside the stale
 * window, which lets page_cache_read() serve stale content during refresh.
 */
function read_cache_entry(string $key, int $ttl, int $staleTtl = 0): ?array
{
    $state =& request_cache_state();
    $now = time();
    $staleTtl = max(0, $staleTtl);
    $oldest = $now - max(1, $ttl) - $staleTtl;
    if (isset($state[$key])) {
        $entry = $state[$key];
        if (($entry['expires'] ?? 0) > $now - $staleTtl && ($entry['written'] ?? 0) > $oldest) {
            return ['value'=>$entry['value'], 'fresh'=>$entry['expires'] > $now, 'expires'=>$entry['expires']];
        }
        unset($state[$key]);
    }
    $storageKey = 'value:v2:'.$key;
    $redis = redis_cache_client();
    do {
        $runtimeKey = $redis ? 'redis:'.$storageKey : $storageKey;
        $entry = null;
        if (\LiteBBS\Framework\RuntimeCache::get($runtimeKey, $entry) && ($entry['expires'] ?? 0) > $now - $staleTtl && ($entry['written'] ?? 0) > $oldest) {
            $state[$key] = $entry;
            return ['value'=>$entry['value'], 'fresh'=>$entry['expires'] > $now, 'expires'=>$entry['expires']];
        }
        if (!$redis) {
            $raw = @file_get_contents(LITEBBS_ROOT.'/cache/'.hash('sha256', $storageKey).'.cache');
            break;
        }
        try {
            $raw = $redis->get(shared_cache_key($storageKey));
            break;
        } catch (Throwable $error) {
            $state['@redis-failed'] = true;
            redis_circuit_trip();
            cache_error('Redis read failed; using local cache: '.$error->getMessage());
            $redis = null;
        }
    } while (true);
    $entry = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($entry['value'] ?? null) || !is_int($entry['expires'] ?? null) || $entry['expires'] <= $now - $staleTtl
        || !is_int($entry['written'] ?? null) || $entry['written'] <= $oldest) return null;
    $fresh = $entry['expires'] > $now;
    // A local copy must never extend the lifetime chosen by the writer.
    $remaining = $entry['expires'] - $now;
    \LiteBBS\Framework\RuntimeCache::put($runtimeKey, $entry, max(1, $redis ? min(2, $remaining) : $remaining));
    $state[$key] = $entry;
    return ['value'=>$entry['value'], 'fresh'=>$fresh, 'expires'=>$entry['expires']];
}
function public_cached(string $key,int $ttl,callable $load,int $staleTtl=0): array { return cached($key,$ttl,$load,$staleTtl); }
function cached(string $key, int $ttl, callable $load, int $staleTtl = 0): array
{
    // $staleTtl > 0 enables stale-while-revalidate: after $ttl most callers get
    // the expired value immediately and roughly one in eight rebuilds it through
    // the single-flight lock. Only opt in for aggregates whose key is already
    // generation-scoped (or where a short extra delay is acceptable).
    $value = page_cache_read($key, $ttl, false, $staleTtl);
    if ($value !== null) return $value;

    try {
        $value = $load();
        if (!is_array($value)) throw new RuntimeException('Cache loader must return an array.');
        page_cache_write($key, $value, $ttl, $staleTtl);
        return $value;
    } finally {
        page_cache_release('@page-lock:'.$key);
    }
}
function cache_lock_path(string $key): string {
    return LITEBBS_ROOT.'/cache/refresh-v2-'.hash('sha256', $key).'.lock';
}
function clean_old_cache_locks(): int {
    $removed=0;$cacheDir=LITEBBS_ROOT.'/cache';
    if(!is_dir($cacheDir))return 0;
    $now=time();
    // Data files become unreachable as soon as a version is bumped; their only
    // job is to survive the longest TTL, so 24h is already conservative.
    $dataCutoff=$now-86400;
    $lockCutoff=$now-172800;
    foreach(new DirectoryIterator($cacheDir) as $file){
        if($removed>=2000)break;
        if(!$file->isFile()||$file->isLink())continue;
        $name=$file->getFilename();
        $isLock=(bool)preg_match('/^refresh-v2-([a-f0-9]{64})\.lock$/',$name,$lockMatch);
        // Versioned cache keys are never reused after an invalidation, so their
        // stale data files would otherwise accumulate forever. Remove expired
        // data files together with old single-flight locks.
        $isData=(bool)preg_match('/^(?:[a-f0-9]{64}\.cache(?:\.page)?|mirror-(?:v[234]-)?[a-f0-9]{64}\.html(?:\.g)?)$/',$name);
        if(!$isLock&&!$isData)continue;
        if($file->getMTime()>($isData?$dataCutoff:$lockCutoff))continue;
        if($isData){
            // Drop the guard sidecar with its mirror so neither half lingers.
            if(str_ends_with($name,'.html'))@unlink($file->getPathname().'.g');
            if(@unlink($file->getPathname()))$removed++;
            continue;
        }
        // Acquisition holds the matching guard until its lock handle is owned
        // or closed. Cleanup cannot unlink an inode another caller will lock.
        $guard=@fopen($cacheDir.'/refresh-guard-'.substr($lockMatch[1],0,2).'.lock','c');
        if(!$guard)continue;
        try {
            if(!flock($guard,LOCK_EX|LOCK_NB))continue;
            $lock=@fopen($file->getPathname(),'r+');
            if(!$lock)continue;
            $idle=flock($lock,LOCK_EX|LOCK_NB);
            fclose($lock);
            if($idle&&@unlink($file->getPathname()))$removed++;
        } finally { fclose($guard); }
    }
    return $removed;
}
/** Remove expired 404 negative-cache markers and idle shared 404 bodies. */
function clean_negative_404_cache(): int {
    $dir=LITEBBS_ROOT.'/cache/negative';
    if(!is_dir($dir))return 0;
    $now=time();$removed=0;
    foreach(new DirectoryIterator($dir) as $file){
        if($removed>=1000)break;
        if(!$file->isFile()||$file->isLink())continue;
        $name=$file->getFilename();
        if(preg_match('/^m-[a-f0-9]{64}\.json$/',$name))$cutoff=$now-300;
        elseif(preg_match('/^b-[a-f0-9]{32}(?:-[a-f0-9]{16})?\.html$/',$name))$cutoff=$now-3600;
        else continue;
        if($file->getMTime()>$cutoff)continue;
        if(@unlink($file->getPathname()))$removed++;
    }
    return $removed;
}
/**
 * Front-end cache maintenance. Runs at most once an hour, under a non-blocking
 * lock, on a request that was already writing a cache entry; every other
 * request pays a single stat().
 */
function maybe_clean_cache_files(): void {
    static $checked=false;
    if($checked)return;$checked=true;
    $dir=LITEBBS_ROOT.'/cache';
    if(!is_dir($dir))return;
    $marker=$dir.'/cleanup-cache-locks.lock';
    $last=@filemtime($marker);
    if($last!==false&&$last>time()-3600)return;
    $handle=@fopen($marker,'c');
    if(!$handle)return;
    try{
        if(!flock($handle,LOCK_EX|LOCK_NB))return;
        clearstatcache(true,$marker);
        $last=@filemtime($marker);
        if($last!==false&&$last>time()-3600)return;
        clean_old_cache_locks();
        clean_negative_404_cache();
        user_mirror_prune(1800);
        @touch($marker);
    }finally{flock($handle,LOCK_UN);fclose($handle);}
}
function page_cache_etag(string $html): string
{
    return '"'.substr(hash('sha256', $html), 0, 32).'"';
}
function page_cache_respond(string $html, array $versions, string $status, ?string $etag = null): bool
{
    // Cached pages store their ETag next to the body, so a HIT avoids hashing
    // the whole page again; callers without a stored ETag keep the old cost.
    $etag ??= page_cache_etag($html);
    header('Cache-Control: '.page_cache_control_value());
    header('Vary: Cookie');
    header('ETag: '.$etag);
    if ($status === 'MISS') html_mirror_store(request_raw_path(), $etag, $html, $versions);
    if (page_cache_not_modified($etag)) {
        header('X-LiteBBS-Page-Cache: REVALIDATED');
        http_response_code(304);
        return false;
    }
    header('X-LiteBBS-Page-Cache: '.$status);
    // The full body is already built: an explicit length lets nginx forward it
    // without chunked framing instead of waiting on trailer/connection events.
    header('Content-Length: '.strlen($html));
    return true;
}
function page_cache_browser_ttl(): int {
    // Browser (and shared-cache) TTL for cached anonymous pages. Defaults to 120s
    // to match the server-side page_cache_read() window, so repeat visitors do not
    // revalidate every few seconds. Override with LITEBBS_PAGE_MAX_AGE if needed.
    static $ttl = null;
    if ($ttl === null) {
        $v = (int)getenv('LITEBBS_PAGE_MAX_AGE');
        $ttl = $v > 0 ? $v : 120;
    }
    return $ttl;
}
function page_cache_control_value(): string {
    // max-age: serve from local cache without any network round-trip.
    // stale-while-revalidate: once max-age elapses, keep serving the cached copy
    // instantly while a background request refreshes it, so visitors on a slow
    // (e.g. cross-border) link never block on a revalidate. Default window 90s;
    // override with LITEBBS_PAGE_SWR (0 disables SWR entirely).
    $ttl = page_cache_browser_ttl();
    $raw = getenv('LITEBBS_PAGE_SWR');
    $swr = $raw === false ? 90 : max(0, (int)$raw);
    return $swr > 0
        ? 'public, max-age='.$ttl.', stale-while-revalidate='.$swr.', s-maxage='.$ttl
        : 'public, max-age='.$ttl.', s-maxage='.$ttl;
}
/**
 * Shared page-cache key component: everything that changes the HTML shell
 * (site identity, theme assets, shell/settings/permalink generations). Routes
 * append their own content versions to the full key.
 */
function page_shell_signature(array $config, string $theme, array $versions): string
{
    return hash('sha256', implode("\0", [
        (string)($config['site'] ?? ''),
        (string)($config['url'] ?? ''),
        (string)($config['theme'] ?? 'default'),
        (string)($config['locale'] ?? 'zh-CN'),
        json_encode($config['seo'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '',
        theme_asset_signature($theme),
        (string)$versions['page-shell'], (string)$versions['settings'], (string)$versions['permalink'],
    ]));
}
/** Mark a response as uncacheable, naming the surface that forced a live render. */
function page_cache_bypass(string $reason): void
{
    header('Cache-Control: private, no-store');
    header('X-LiteBBS-Page-Cache: BYPASS; reason='.$reason);
}
function page_cache_not_modified(string $etag): bool
{
    $header = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
    if ($header === '') return false;
    foreach (explode(',', $header) as $candidate) {
        $candidate = trim($candidate);
        if ($candidate === $etag || $candidate === 'W/'.$etag) return true;
    }
    return false;
}
function page_cache_read(string $key, int $ttl, bool $shedLoad = false, int $staleTtl = 0): ?array {
    $entry=read_cache_entry($key,$ttl,$staleTtl);
    if ($entry !== null && $entry['fresh']) return $entry['value'];
    $state =& request_cache_state();
    $stateKey = '@page-lock:'.$key;
    if (isset($state[$stateKey])) return null;
    if ($entry !== null && random_int(1, 8) !== 1) return page_cache_serve_stale($key, $entry);
    $redis = redis_cache_client();
    $contended = false;
    if ($redis) {
        $lockKey = shared_cache_key('page-lock:'.$key);
        $token = bin2hex(random_bytes(16));
        try {
            if ($redis->set($lockKey, $token, ['nx','ex'=>10])) {
                $state[$stateKey] = ['redis'=>$redis, 'key'=>$lockKey, 'token'=>$token];
            } else $contended = true;
        } catch (Throwable $error) {
            $state['@redis-failed'] = true;
            redis_circuit_trip();
            cache_error('page cache single-flight failed; using local lock: '.$error->getMessage());
            $contended = acquire_local_cache_lock($key, $stateKey) === false;
        }
    } else {
        $contended = acquire_local_cache_lock($key, $stateKey) === false;
    }

    if (isset($state[$stateKey])) page_cache_register_shutdown();
    if ($contended) {
        if ($entry !== null) return page_cache_serve_stale($key, $entry);
        $value = null;
        // Only cold misses need to wait for publication.
        $configuredWait = getenv('LITEBBS_PAGE_CACHE_WAIT_MS');
        $waitMilliseconds = $configuredWait === false || $configuredWait === '' ? ($shedLoad ? 500 : 15) : (int)$configuredWait;
        $waitMilliseconds = max(0, min(1000, $waitMilliseconds));
        $deadline = hrtime(true) + ($waitMilliseconds * 1000000);
        $waitStartedAt = hrtime(true);
        do {
            $remaining = $deadline - hrtime(true);
            if ($remaining <= 0) break;
            usleep((int)min(10000, max(1000, intdiv($remaining, 1000))));
            $value = read_cache($key, $ttl);
            if ($value !== null) break;
            if (!$redis || !empty($state['@redis-failed'])) {
                if (acquire_local_cache_lock($key, $stateKey) === true) {
                    page_cache_register_shutdown();
                    $value = read_cache($key, $ttl);
                    if ($value !== null) page_cache_release($stateKey);
                    break;
                }
            }
        } while (hrtime(true) < $deadline);
        $state['@cache-wait-ms'] = (float)($state['@cache-wait-ms'] ?? 0) + (hrtime(true) - $waitStartedAt) / 1e6;
        if ($value !== null || isset($state[$stateKey])) return $value;
        if ($staleTtl > 0) {
            $entry = read_cache_entry($key, $ttl, $staleTtl);
            if ($entry !== null) return $entry['fresh'] ? $entry['value'] : page_cache_serve_stale($key, $entry);
        }
        if ($shedLoad) fail(503, '页面生成繁忙，请稍后重试');
        $state['@cache-wait-timeouts'] = (int)($state['@cache-wait-timeouts'] ?? 0) + 1;
        return null;
    }
    $value = read_cache($key, $ttl);
    if ($value !== null && isset($state[$stateKey])) page_cache_release($stateKey);
    return $value;
}
function page_cache_serve_stale(string $key, array $entry): array {
    $state =& request_cache_state();
    $state['@page-stale:'.$key] = true;
    $state['@cache-stale-serves'] = ($state['@cache-stale-serves'] ?? 0) + 1;
    return $entry['value'];
}
function page_cache_was_stale(string $key): bool { $state=&request_cache_state();return !empty($state['@page-stale:'.$key]); }
function page_cache_stale_seconds(): int {
    $raw = getenv('LITEBBS_PAGE_STALE');
    if ($raw === false || $raw === '') return 300;
    return max(0, min(3600, (int)$raw));
}
function page_cache_register_shutdown(): void {
    static $registered=false;
    if($registered)return;
    $registered=true;
    register_shutdown_function(static function():void {
        $state=&request_cache_state();
        foreach(array_keys($state) as $key)if(str_starts_with($key,'@page-lock:'))page_cache_release($key);
    });
}
function page_cache_release(string $stateKey): void {
    $state=&request_cache_state();$lock=$state[$stateKey]??null;unset($state[$stateKey]);
    if(!is_array($lock))return;
    if(isset($lock['redis'])){try{$lock['redis']->eval("if redis.call('GET',KEYS[1])==ARGV[1] then return redis.call('DEL',KEYS[1]) end return 0",[$lock['key'],$lock['token']],1);}catch(Throwable $error){cache_error('page cache lock release failed: '.$error->getMessage());}}
    elseif(isset($lock['file'])&&is_resource($lock['file'])){flock($lock['file'],LOCK_UN);fclose($lock['file']);}
}
function page_cache_write(string $key, array $data, int $ttl, int $retainSeconds = 0): void {
    $state=&request_cache_state();$stateKey='@page-lock:'.$key;
    // A request that timed out waiting for the cache owner must not replace its result.
    if (!isset($state[$stateKey])) return;
    $ttl = max(1, $ttl - ($ttl >= 30 ? random_int(0, intdiv($ttl, 10)) : 0));
    $lock = $state[$stateKey];
    try {
        if (isset($lock['redis'])) {
            $now = time();
            $entry = ['written'=>$now, 'expires'=>$now + $ttl, 'value'=>$data];
            $substituted = false;
            $encoded = cache_json_encode($entry, $key, $substituted);
            if ($encoded === null) return;
            if ($substituted) $entry = cache_entry_published($entry, $encoded);
            // Keep the Redis key past its logical expiry so stale readers can
            // serve it while the single-flight owner rebuilds the page.
            $storedTtl = $ttl + max(0, $retainSeconds);
            $published = $lock['redis']->eval("if redis.call('GET',KEYS[1])==ARGV[1] then redis.call('SETEX',KEYS[2],ARGV[2],ARGV[3]); redis.call('DEL',KEYS[1]); return 1 end; return 0", [$lock['key'], shared_cache_key('value:v2:'.$key), $lock['token'], (string)$storedTtl, $encoded], 2);
            if ($published === 1) {
                $state[$key] = $entry;
                unset($state[$stateKey]);
            }
        } else {
            write_cache($key, $data, $ttl);
        }
    } catch (Throwable $error) {
        cache_error('Cache publish failed: '.$error->getMessage());
        $state['@redis-failed'] = true;
        redis_circuit_trip();
    } finally {
        page_cache_release($stateKey);
    }
}


function mirror_write_file(string $file, string $path, string $etag, string $html, array $versions, int $ttl, string $contentType, ?string $cacheControl, int $ttlCeil, bool $ownerOnly = false): void
{
    $versionStamp = [];
    foreach ($versions as $versionKey => $versionValue) {
        if (is_string($versionKey) && is_numeric($versionValue) && (int)$versionValue > 0) {
            $versionStamp[$versionKey] = (int)$versionValue;
        }
    }
    if (!$versionStamp) return;
    if (!HtmlMirror::validContentType($contentType)) $contentType = 'text/html; charset=UTF-8';
    $meta = ['e'=>$etag, 'v'=>$versionStamp, 'h'=>public_host_scope()];
    if ($cacheControl !== null) $meta['c'] = $cacheControl;
    if ($ttl <= 0) $ttl = HtmlMirror::ttl($path);
    if ($ttl > 0) $meta['t'] = min($ttlCeil, $ttl);
    if ($contentType !== 'text/html; charset=UTF-8') $meta['ct'] = $contentType;
    $meta = json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($meta)) return;
    $dir = dirname($file);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return;
    $tmp = $file.'.'.bin2hex(random_bytes(4)).'.tmp';
    if (@file_put_contents($tmp, $meta."\n".$html, LOCK_EX) === false) { @unlink($tmp); return; }
    if ($ownerOnly) @chmod($tmp, 0600);
    // A reader can hold the mirror open, so retry briefly. The write must stay
    // atomic; a torn mirror would be served as HTML, so there is no direct-write
    // fallback here.
    for ($attempt = 0; $attempt < 3; $attempt++) {
        if (@rename($tmp, $file)) return;
        usleep(1000);
    }
    @unlink($tmp);
}
function html_mirror_store(string $path, string $etag, string $html, array $versions = [], int $ttl = 0, string $contentType = 'text/html; charset=UTF-8', ?string $cacheControl = null): void
{
    if ((string)getenv('LITEBBS_REDIS_HOST') !== '' || HtmlMirror::publicTtl() === 0) return;
    if ($path === '' || $path[0] !== '/' || $etag === '' || $html === '') return;
    $canonicalQuery = HtmlMirror::canonicalQuery($path, $_GET);
    if ($canonicalQuery === null) return;
    // The key is host-neutral; meta 'h' carries the scope so the pre-boot
    // reader can enforce it without loading database/config.php.
    mirror_write_file(LITEBBS_ROOT.'/cache/mirror-v4-'.HtmlMirror::key('', $path, $canonicalQuery).'.html',
        $path, $etag, $html, $versions, $ttl, $contentType, $cacheControl ?? page_cache_control_value(), 3600);
}
function user_mirror_enabled(): bool
{
    $ttl = getenv('LITEBBS_USER_MIRROR_TTL');
    if ($ttl === false && defined('LITEBBS_USER_MIRROR_TTL')) $ttl = LITEBBS_USER_MIRROR_TTL;
    return (int)$ttl > 0 && (string)getenv('LITEBBS_REDIS_HOST') === '';
}
function user_mirror_store(string $path, string $etag, string $html, array $versions = [], int $ttl = 0, string $contentType = 'text/html; charset=UTF-8'): void
{
    if (!user_mirror_enabled()) return;
    if ($path === '' || $path[0] !== '/' || $etag === '' || $html === '') return;
    $canonicalQuery = HtmlMirror::canonicalQuery($path, $_GET);
    if ($canonicalQuery === null) return;
    // Routes release the session before rendering, so read the cookie rather
    // than session_status(); callers only invoke this for a resolved viewer.
    $cookie = (string)($_COOKIE[session_name()] ?? '');
    if ($cookie === '') return;
    // A Set-Cookie response (new or rotated session) must reach the browser
    // before its render can be replayed from disk.
    foreach (headers_list() as $header) if (str_starts_with(strtolower($header), 'set-cookie:')) return;
    mirror_write_file(LITEBBS_ROOT.'/cache/umirror-v1/'.hash('sha256', 'user-mirror:'.$cookie)
        .'/'.HtmlMirror::key('', $path, $canonicalQuery).'.html',
        $path, $etag, $html, $versions, $ttl, $contentType, null, 120, true);
}

function render_feed_page(string $title, string $body, string $description, ?string $key, array $versions, bool $member, string $surface, string $generation): void
{
    if ($key === null) {
        if ($member) page_with_user_mirror($title, $body, $description, true, [$generation, 'categories'], $surface);
        else page($title, $body, $description, true);
        return;
    }
    ob_start();
    page($title, $body, $description, true);
    $html = (string)ob_get_clean();
    $etag = page_cache_etag($html);
    page_cache_write($key, [$html, $etag], 120, page_cache_stale_seconds());
    if (page_cache_respond($html, $versions, 'MISS', $etag)) echo $html;
}
function page_with_user_mirror(string $title, string $body, string $description = '轻量、开放的社区讨论', bool $indexable = false, array $versionKeys = [], string $surface = ''): void
{
    $path = request_raw_path();
    $member = current_user() !== null;
    $enabled = $member ? user_mirror_enabled() : (HtmlMirror::publicTtl() > 0 && (string)getenv('LITEBBS_REDIS_HOST') === '');
    if (!$enabled || HtmlMirror::canonicalQuery($path, $_GET) === null || ($surface !== '' && extension_dynamic_read_page($surface))) {
        page($title, $body, $description, $indexable);
        return;
    }
    ob_start();
    page($title, $body, $description, $indexable);
    $html = (string)ob_get_clean();
    $etag = page_cache_etag($html);
    if ($member) user_mirror_store($path, $etag, $html, user_mirror_versions($versionKeys));
    else html_mirror_store($path, $etag, $html, cache_versions($versionKeys));
    echo $html;
}
/**
 * Mirror a non-page document (robots.txt, sitemap XML) built by a route
 * closure. The caller supplies the document's own Cache-Control and content
 * type; $minAge throttles rewrites so a large sitemap is not re-hashed on
 * every crawl while its mirror is still fresh.
 */
function mirror_public_document(string $path, string $body, array $versionKeys, string $contentType, string $cacheControl, int $minAge = 60, int $ttl = 0): void
{
    if ($body === '') return;
    $canonicalQuery = HtmlMirror::canonicalQuery($path, $_GET);
    if ($canonicalQuery === null) return;
    // The key is host-neutral; meta 'h' carries the scope so the pre-boot
    // reader can enforce it without loading database/config.php.
    $file = LITEBBS_ROOT.'/cache/mirror-v4-'.HtmlMirror::key('', $path, $canonicalQuery).'.html';
    // Skip the rewrite only while the file is young AND no cache version has
    // moved since it was verified; otherwise a content write would keep this
    // document live for the whole age window instead of refreshing its mirror.
    $guard = HtmlMirror::guard();
    $fresh = is_file($file) && (int)@filemtime($file) > time() - max(1, $minAge)
        && $guard !== '' && $guard === HtmlMirror::guardHint($file);
    if ($fresh) return;
    html_mirror_store($path, page_cache_etag($body), $body, cache_versions($versionKeys), $ttl, $contentType, $cacheControl);
}
function user_mirror_versions(array $keys): array
{
    $viewer = current_user();
    if ($viewer === null) return [];
    $keys[] = 'unread-user:'.(int)$viewer['id'];
    return cache_versions($keys);
}
function user_mirror_purge(string $cookie): void
{
    if ($cookie === '') return;
    $dir = LITEBBS_ROOT.'/cache/umirror-v1/'.hash('sha256', 'user-mirror:'.$cookie);
    if (!is_dir($dir)) return;
    foreach (new \DirectoryIterator($dir) as $file) {
        if ($file->isFile()) @unlink($file->getPathname());
    }
    @rmdir($dir);
}
function user_mirror_prune(int $maxAge = 1800): void
{
    $root = LITEBBS_ROOT.'/cache/umirror-v1';
    if (!is_dir($root)) return;
    $cutoff = time() - max(300, $maxAge);
    foreach (new \DirectoryIterator($root) as $dir) {
        if ($dir->isDot() || !$dir->isDir() || $dir->getMTime() > $cutoff) continue;
        foreach (new \DirectoryIterator($dir->getPathname()) as $file) {
            if ($file->isFile()) @unlink($file->getPathname());
        }
        @rmdir($dir->getPathname());
    }
}
function cached_topic_count(string $scope, ?int $categoryId = null, ?int $maximum = null): int
{
    $maximum = $maximum === null ? null : max(1, min(2500, $maximum));
    $versions = cache_versions($categoryId === null ? ['topics', 'categories'] : ['category-topics:'.$categoryId]);
    $key = 'topic-count:v3:'.$scope.':'.($categoryId ?? 'all').':'.($maximum ?? 'exact').':'.implode(':', $versions);
    // Pagination only needs a page count; its key is already generation-scoped,
    // so a longer freshness window avoids re-counting a large feed every 30s.
    $ttl = str_starts_with($scope, 'pagination') ? 300 : 30;
    // The key embeds the generation that changes whenever the count can change,
    // so serving an expired value while one request refreshes stays correct.
    $values = cached($key, $ttl, static function () use ($categoryId, $maximum): array {
        if ($categoryId === null) {
            // An IN list of visible ids counts through the activity index prefix;
            // the categories join made SQLite scan the join for every count.
            $visibleIds = visible_category_ids();
            if ($visibleIds === []) return [0];
            $from = 'FROM topics t WHERE t.status="normal" AND t.category_id IN ('.implode(',', array_fill(0, count($visibleIds), '?')).')';
            $args = $visibleIds;
        } else {
            $from = 'FROM topics t WHERE t.category_id=? AND t.status="normal"';
            $args = [$categoryId];
        }
        // Pagination only needs to know whether the last supported page exists.
        // Exact totals remain available to callers that omit the maximum.
        $sql = $maximum === null ? 'SELECT COUNT(*) '.$from
            : 'SELECT COUNT(*) FROM (SELECT t.id '.$from.' LIMIT '.$maximum.') AS page_topics';
        return [(int)h($sql, $args)->fetchColumn()];
    }, 3600);
    return (int)($values[0] ?? 0);
}
/**
 * Pagination item count for a keyset page without scanning the feed.
 * A cursor page only proves that the next page exists. Page 1 additionally
 * probes at most five pages so the number strip stays full; the probe caps the
 * index range at 5 × pageSize rows instead of counting the whole table.
 */
function feed_pagination_count(int $page, bool $hasMore, int $pageSize, ?int $categoryId = null): int
{
    if ($page <= 1) return cached_topic_count('pagination', $categoryId, max(1, $pageSize) * 5);
    return $hasMore ? ($page + 1) * max(1, $pageSize) : $page * max(1, $pageSize);
}
function cached_sitemap_max_topic_id(): int { $versions=cache_versions(['topics','categories','sitemap']);$key='sitemap:max-topic-id:v1:'.(int)$versions['topics'].':'.(int)$versions['categories'].':'.(int)$versions['sitemap'];$value=public_cached($key,3600,static function():array{return [(int)h('SELECT COALESCE(MAX(t.id),0) FROM topics t JOIN categories c ON c.id=t.category_id WHERE t.status="normal" AND c.is_visible=1')->fetchColumn()];});return (int)($value[0]??0); }
function topic_last_post_pointer_available(): bool { $value=cached('schema:topics:last-post-pointer',300,static function():array{return [(bool)h('SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name="topics" AND column_name="last_post_id" LIMIT 1')->fetchColumn()];});return !empty($value[0]); }
function migrate_topic_last_post_pointer(?PDO $pdo=null): bool {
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
function private_messages_sender_index_available(?PDO $pdo=null): bool {
    return database_index_available($pdo ?? db(), 'private_messages', 'ix_messages_sender');
}
function migrate_private_messages_sender_index(?PDO $pdo=null): bool {
    return \LiteBBS\Database\Migration::run($pdo ?? db(), 'litebbs:private-messages-sender-index', static function (PDO $pdo): bool {
        if (private_messages_sender_index_available($pdo)) return false;
        $pdo->exec('ALTER TABLE private_messages ADD INDEX ix_messages_sender (sender_id,id)');
        \LiteBBS\Database\Migration::record($pdo, '3.3.0-private-messages-sender-index');
        return true;
    });
}
function private_messages_conversation_reverse_index_available(?PDO $pdo=null): bool {
    return database_index_available($pdo ?? db(), 'private_messages', 'ix_messages_conversation_reverse');
}
function migrate_private_messages_conversation_reverse_index(?PDO $pdo=null): bool {
    return \LiteBBS\Database\Migration::run($pdo ?? db(), 'litebbs:private-messages-conversation-reverse-index', static function (PDO $pdo): bool {
        if (private_messages_conversation_reverse_index_available($pdo)) return false;
        $pdo->exec('ALTER TABLE private_messages ADD INDEX ix_messages_conversation_reverse (recipient_id,sender_id,id)');
        \LiteBBS\Database\Migration::record($pdo, '3.6.0-message-conversation-index');
        return true;
    });
}
function migrate_performance_indexes(?PDO $pdo=null): array {
    $pdo=$pdo??db();
    $changed = [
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
function acquire_local_cache_lock(string $key, string $stateKey): ?bool {
    $dir = LITEBBS_ROOT.'/cache';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return null;
    $path = cache_lock_path($key);
    $guard = @fopen($dir.'/refresh-guard-'.substr(hash('sha256', $key), 0, 2).'.lock', 'c');
    if (!$guard) return null;
    try {
        if (!flock($guard, LOCK_SH | LOCK_NB)) return false;
        $lock = @fopen($path, 'c');
        if (!$lock) return null;
        if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) { fclose($lock); return $wouldBlock ? false : null; }
        if ((int)@filemtime($path) < time() - 60) @touch($path);
        $state =& request_cache_state();
        $state[$stateKey] = ['file'=>$lock];
        return true;
    } finally { fclose($guard); }
}
function database_maintenance_report(?PDO $pdo=null): array {
    $pdo=$pdo??db();
    $checks=[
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
    return ['checks'=>$checks,'legacy_tables'=>$legacy,'ready'=>!in_array(false,$checks,true)];
}
function legacy_database_table_pairs(?PDO $pdo=null): array {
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
function cleanup_legacy_database_tables(?PDO $pdo=null): array {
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
function database_index_available(PDO $pdo,string $table,string $index): bool {
    $statement=$pdo->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=? LIMIT 1');
    $statement->execute([$table,$index]);
    return (bool)$statement->fetchColumn();
}
function message_review_indexes(): array {
    return [
        'private_messages'=>['ix_messages_recipient_id','recipient_id,id'],
        'reports'=>['ix_reports_status_id','status,id'],
        'market_submissions'=>['ix_market_status','status,id'],
    ];
}
function message_review_indexes_available(PDO $pdo): bool {
    foreach(message_review_indexes() as $table=>[$index]){
        if(!database_index_available($pdo,$table,$index))return false;
    }
    return true;
}
function migrate_message_review_indexes(PDO $pdo): bool {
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
function users_status_created_index_available(?PDO $pdo=null): bool {
    return database_index_available($pdo??db(),'users','ix_users_status_created');
}
function migrate_users_status_created_index(?PDO $pdo=null): bool {
    return \LiteBBS\Database\Migration::run($pdo ?? db(), 'litebbs:users-status-created-index', static function (PDO $pdo): bool {
        if(users_status_created_index_available($pdo))return false;
        $pdo->exec('ALTER TABLE users ADD INDEX ix_users_status_created (status,created_at,id)');
        \LiteBBS\Database\Migration::record($pdo, '3.8.0-runtime-performance');
        return true;
    });
}
function topic_participants_duplicate_index_removed(?PDO $pdo=null): bool {
    return !database_index_available($pdo??db(),'topic_participants','ix_topic_participants_topic_user');
}
function migrate_topic_participants_duplicate_index(?PDO $pdo=null): bool {
    return \LiteBBS\Database\Migration::run($pdo ?? db(), 'litebbs:topic-participants-duplicate-index', static function (PDO $pdo): bool {
        if(topic_participants_duplicate_index_removed($pdo))return false;
        $pdo->exec('ALTER TABLE topic_participants DROP INDEX ix_topic_participants_topic_user');
        \LiteBBS\Database\Migration::record($pdo, '3.8.0-runtime-performance');
        return true;
    });
}
function queue_cleanup_indexes_available(?PDO $pdo=null): bool {
    $pdo=$pdo??db();
    foreach(['outbox_events'=>'ix_outbox_claim_ready','failed_outbox_events'=>'ix_failed_outbox_event_failed','extension_jobs'=>'ix_extension_jobs_claim_ready','extension_job_failures'=>'ix_extension_job_failures_failed'] as $table=>$index)if(!database_index_available($pdo,$table,$index))return false;
    return true;
}
function migrate_queue_cleanup_indexes(?PDO $pdo=null): bool {
    return \LiteBBS\Database\Migration::run($pdo ?? db(), 'litebbs:queue-cleanup-indexes', static function (PDO $pdo): bool {
        $indexes=['outbox_events'=>['ix_outbox_claim_ready'=>'processed_at,lease_until,available_at,id','ix_outbox_processed'=>'processed_at,id'],'failed_outbox_events'=>['ix_failed_outbox_event_failed'=>'failed_at,id'],'extension_jobs'=>['ix_extension_jobs_claim_ready'=>'completed_at,lease_until,available_at,id','ix_extension_jobs_completed'=>'completed_at,id'],'extension_job_failures'=>['ix_extension_job_failures_failed'=>'failed_at,id']];
        $changed=false;
        foreach($indexes as $table=>$list)foreach($list as $name=>$columns)if(!database_index_available($pdo,$table,$name)){$pdo->exec('ALTER TABLE `'.$table.'` ADD INDEX `'.$name.'` ('.$columns.')');$changed=true;}
        \LiteBBS\Database\Migration::record($pdo, '3.7.0-queue-cleanup-indexes');
        return $changed;
    });
}
function topic_search_prefix_index_available(?PDO $pdo=null): bool {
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
function topic_activity_cover_index_available(?PDO $pdo=null): bool {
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
function migrate_topic_activity_cover_index(?PDO $pdo=null): bool {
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
function migrate_topic_search_prefix_index(?PDO $pdo=null): bool {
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
function topic_participants_available(?PDO $pdo=null): bool {
    $pdo=$pdo??db();
    $value=cached('schema:topic-participants',300,static function() use($pdo): array {$table=$pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name="topic_participants" LIMIT 1');$table->execute();return [(bool)$table->fetchColumn()];});
    return !empty($value[0]);
}
function migrate_topic_participants(?PDO $pdo=null): bool {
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
function topic_participants_feed_index_available(?PDO $pdo=null): bool {
    return database_index_available($pdo ?? db(), 'topic_participants', 'ix_topic_participants_feed');
}
function migrate_topic_participants_feed_index(?PDO $pdo=null): bool {
    return \LiteBBS\Database\Migration::run($pdo ?? db(), 'litebbs:topic-participants-feed-index', static function (PDO $pdo): bool {
        if (topic_participants_feed_index_available($pdo)) return false;
        $pdo->exec('ALTER TABLE topic_participants ADD INDEX ix_topic_participants_feed (topic_id,last_post_id)');
        \LiteBBS\Database\Migration::record($pdo, '3.9.0-topic-participants-feed-index');
        return true;
    });
}
function topic_last_post_join_sql(): string { static $join = null; if ($join !== null) return $join; return $join = topic_last_post_pointer_available() ? 'LEFT JOIN posts rp ON rp.id=t.last_post_id' : 'LEFT JOIN posts rp ON rp.id=(SELECT MAX(p.id) FROM posts p WHERE p.topic_id=t.id AND p.status="normal")'; }

function visible_category_ids(): array
{
    return cached('categories:visible-ids:'.cache_version('categories'), 300, static function (): array {
        return array_map('intval', h('SELECT id FROM categories WHERE is_visible=1 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    });
}
function read_feed_rows(?array $cursor, int $pageSize, ?int $categoryId, ?array $selectedIds, ?array $viewer = null): array
{
    if ($selectedIds === []) return [];
    $visibleIds = $categoryId === null && $selectedIds === null ? visible_category_ids() : null;
    if ($visibleIds === []) return [];
    $scope = 't.status="normal"';
    $scopeArgs = [];
    if ($categoryId !== null) {
        $scope .= ' AND t.category_id=?';
        $scopeArgs[] = $categoryId;
    }
    if ($visibleIds !== null) {
        $scope .= ' AND t.category_id IN ('.implode(',', array_fill(0, count($visibleIds), '?')).')';
        array_push($scopeArgs, ...$visibleIds);
    }
    // The pin/activity range predicate makes the optimizer look past the ordered
    // index and rescan the whole feed (measured 35-53ms vs 0.6ms with the hint).
    // An explicit id list reads through the primary key instead; never force there.
    $hint = $selectedIds !== null ? '' : ($categoryId === null ? ' FORCE INDEX (ix_topics_activity)' : ' FORCE INDEX (ix_topics_category_activity)');
    $joins = ' JOIN categories c ON c.id=t.category_id JOIN users u ON u.id=t.user_id '.topic_last_post_join_sql().' LEFT JOIN users ru ON ru.id=rp.user_id';
    $from = ' FROM topics t'.$hint.$joins;
    $fields = 't.id,t.title,t.reply_count,t.view_count,t.created_at,t.last_post_at,t.is_pinned,t.slug,c.id category_id,c.title category,c.slug category_slug,u.username,ru.username reply_username,rp.created_at reply_created_at';
    $topicFields = 't.id,t.title,t.reply_count,t.view_count,t.created_at,t.last_post_at,t.is_pinned,t.slug,t.category_id,t.user_id,t.last_post_id';
    $order = ' ORDER BY t.is_pinned DESC,t.last_post_at DESC,t.id DESC LIMIT '.($pageSize + 1);
    if ($selectedIds !== null) {
        $args = $scopeArgs;
        $scope .= ' AND t.id IN ('.implode(',', array_fill(0, count($selectedIds), '?')).')';
        array_push($args, ...$selectedIds);
        if ($cursor !== null) {
            ['p'=>$pinned, 'd'=>$date, 'i'=>$id] = $cursor;
            [$boundary, $boundaryArgs] = keyset_after_pinned('t.is_pinned', 't.last_post_at', 't.id', $pinned, $date, $id);
            $scope .= ' AND '.$boundary;
            array_push($args, ...$boundaryArgs);
        }
        $stmt = h('SELECT '.$fields.$from.' WHERE '.$scope.' AND c.is_visible=1'.$order, $args);
    } elseif ($cursor === null) {
        if ($visibleIds !== null || $categoryId !== null) {
            // MariaDB filesorts the whole feed when the ordered table is not
            // first in the join (measured 280ms vs 1ms on a 100k-topic
            // category). Select the limited page from the ordered index first,
            // then join the ≤ pageSize+1 rows by primary key.
            $sql = 'SELECT '.$fields.' FROM (SELECT '.$topicFields.' FROM topics t'.$hint.' WHERE '.$scope.$order.') t'.$joins
                .($categoryId !== null ? ' WHERE c.is_visible=1' : '')
                .' ORDER BY t.is_pinned DESC,t.last_post_at DESC,t.id DESC';
        } else {
            $sql = 'SELECT '.$fields.$from.' WHERE '.$scope.' AND c.is_visible=1'.$order;
        }
        $stmt = h($sql, $scopeArgs);
    } else {
        // The dialect picks the spelling that keeps the ordered index range:
        // row values on SQLite, OR terms on MariaDB.
        ['p'=>$pinned, 'd'=>$date, 'i'=>$id] = $cursor;
        [$range, $rangeArgs] = keyset_after('t.last_post_at', 't.id', $date, $id);
        $pageLimit = $pageSize + 1;
        $pageOrder = ' ORDER BY t.last_post_at DESC,t.id DESC LIMIT '.$pageLimit;
        if ($pinned === 0) {
            $sql = 'SELECT '.$fields.' FROM (SELECT '.$topicFields.' FROM topics t'.$hint
                .' WHERE '.$scope.' AND t.is_pinned=0 AND '.$range.$pageOrder.') t'.$joins
                .' ORDER BY t.is_pinned DESC,t.last_post_at DESC,t.id DESC LIMIT '.$pageLimit;
            $stmt = h($sql, array_merge($scopeArgs, $rangeArgs));
        } else {
            $sql = 'SELECT '.$fields.' FROM ('
                .'SELECT * FROM (SELECT '.$topicFields.' FROM topics t'.$hint
                .' WHERE '.$scope.' AND t.is_pinned=1 AND '.$range.$pageOrder.') pinned_recent'
                .' UNION ALL '
                .'SELECT * FROM (SELECT '.$topicFields.' FROM topics t'.$hint
                .' WHERE '.$scope.' AND t.is_pinned=0'.$pageOrder.') normal_recent'
                .') t'.$joins.' ORDER BY t.is_pinned DESC,t.last_post_at DESC,t.id DESC LIMIT '.$pageLimit;
            $stmt = h($sql, array_merge($scopeArgs, $rangeArgs, $scopeArgs));
        }
    }
    $rows = $stmt->fetchAll();
    if (extension_candidate_plugins('policies', 'category.view') !== []) {
        $rows = array_values(array_filter($rows, static fn(array $row): bool => extension_permits('category.view', ['actor'=>$viewer, 'category'=>['id'=>(int)$row['category_id'], 'title'=>(string)$row['category']]])));
    }
    $rows = topic_feed_rows_with_participants($rows);
    return $rows;
}
/**
 * Attaches the most recent repliers of each listed topic in one round trip.
 * At most 11 are kept per topic so the renderer can tell whether a tenth
 * avatar needs an ellipsis, without paying for full participant lists.
 * Only themes that declare the feed_participants capability run this query.
 */
function topic_feed_rows_with_participants(array $rows): array
{
    if ($rows === [] || !theme_manifest_capability('feed_participants') || !topic_participants_available()) return $rows;
    $ids = array_map(static fn(array $row): int => (int)$row['id'], $rows);
    // ROW_NUMBER over one IN-list beats a UNION ALL of per-topic LIMIT branches
    // (measured 2.0ms vs 5.4ms for 31 topics on MySQL, 0.7ms vs 1.0ms on SQLite)
    // and keeps the SQL text stable per page size for statement reuse.
    $participants = [];
    $participantStmt = h(
        'SELECT topic_id,user_id,username FROM ('
        // STRAIGHT_JOIN: with a small users table MariaDB instead scans users
        // and probes the participants table, turning a 1ms index read into a
        // 12ms full scan (measured on 100k topics / 2 users). The IN-list is
        // always the selective side, so pin it first.
        .'SELECT p.topic_id,p.user_id,u.username,ROW_NUMBER() OVER (PARTITION BY p.topic_id ORDER BY p.last_post_id DESC) rn '
        .'FROM topic_participants p STRAIGHT_JOIN users u ON u.id=p.user_id '
        .'WHERE p.topic_id IN ('.implode(',', array_fill(0, count($ids), '?')).')'
        .') recent_participants WHERE rn<=11 ORDER BY topic_id,rn',
        $ids
    );
    foreach ($participantStmt->fetchAll() as $participant) {
        $participants[(int)$participant['topic_id']][] = ['id'=>(int)$participant['user_id'], 'username'=>(string)$participant['username']];
    }
    foreach ($rows as &$row) $row['participants'] = $participants[(int)$row['id']] ?? [];
    unset($row);
    return $rows;
}
function topic_view_cookie_payload(): array {
    $raw = (string)($_COOKIE['lbbs_topic_views'] ?? '');
    $separator = strrpos($raw, '.');
    if ($separator === false) return [];
    $payload = substr($raw, 0, $separator);
    $signature = substr($raw, $separator + 1);
    $key = (string)(load_config()['key'] ?? '');
    if ($key === '' || !preg_match('/^[a-f0-9]{64}$/D', $signature) || !hash_equals(hash_hmac('sha256', $payload, $key), $signature)) return [];
    $now = time();
    $seen = [];
    foreach (explode(',', $payload) as $entry) {
        [$seenId, $expiresAt] = array_pad(explode(':', $entry, 2), 2, '');
        if (ctype_digit($seenId) && ctype_digit($expiresAt) && (int)$expiresAt > $now) $seen[(int)$seenId] = (int)$expiresAt;
    }
    return $seen;
}
function topic_view_is_new(int $topicId): bool {
    $identity = topic_view_identity();
    if ($redis = redis_cache_client()) {
        try {
            $result = $redis->eval(
                "if redis.call('SET',KEYS[1],'1','NX','EX',60) then return 1 end return 0",
                [shared_cache_key('topic-view-seen:'.$topicId.':'.$identity)],
                1
            );
            if ($result === 1 || $result === '1') return true;
            if ($result === 0 || $result === '0') return false;
            cache_error('topic view deduplication returned an unexpected Redis result');
        }
        catch (Throwable $error) { cache_error('topic view deduplication failed: '.$error->getMessage()); }
    }
    return !isset(topic_view_cookie_payload()[$topicId]);
}
function topic_view_identity(): string { return hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? '').'|'.substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200)); }
function forget_topic_view_claim(int $topicId): void {
    if ($redis = redis_cache_client()) {
        try { $redis->del(shared_cache_key('topic-view-seen:'.$topicId.':'.topic_view_identity())); }
        catch (Throwable $error) { cache_error('topic view claim release failed: '.$error->getMessage()); }
    }
}
function recent_visible_posts(int $userId): array
{
    // Keep the ordered posts range first; small category tables otherwise trigger a full filesort.
    return h('SELECT p.id,p.topic_id,p.body_markdown,p.created_at,t.title FROM posts p FORCE INDEX (ix_posts_user_status)
        STRAIGHT_JOIN topics t ON t.id=p.topic_id STRAIGHT_JOIN categories c FORCE INDEX (PRIMARY) ON c.id=t.category_id
        WHERE p.user_id=? AND p.status="normal" AND t.status="normal" AND c.is_visible=1 ORDER BY p.id DESC LIMIT 20', [$userId])->fetchAll();
}
function remember_topic_view(int $topicId): void {
    $now = time();
    $seen = topic_view_cookie_payload();
    $seen[$topicId] = $now + 60;
    arsort($seen, SORT_NUMERIC);
    $seen = array_slice($seen, 0, 20, true);
    $payload = implode(',', array_map(static fn(int $id, int $expiresAt): string => $id.':'.$expiresAt, array_keys($seen), $seen));
    $key = (string)(load_config()['key'] ?? '');
    $value = $payload.'.'.hash_hmac('sha256', $payload, $key);
    setcookie('lbbs_topic_views', $value, ['expires'=>$now + 60, 'path'=>'/', 'secure'=>session_cookie_is_secure(), 'httponly'=>true, 'samesite'=>'Lax']);
}
function anonymous_topic_view_is_new(int $topicId): bool { if(!topic_view_is_new($topicId))return false;remember_topic_view($topicId);return true; }
function count_topic_view(int $id): void {
    $redis=redis_cache_client();
    if($redis){
        try{
            $redis->eval(
                "if redis.call('SET',KEYS[1],'1','NX','EX',60) then redis.call('HINCRBY',KEYS[2],ARGV[1],1); return 1 end return 0",
                [shared_cache_key('topic-view-seen:'.$id.':'.topic_view_identity()),shared_cache_key('topic-views'),(string)$id],
                2
            );
            return;
        }catch(Throwable $error){cache_error('topic view increment failed: '.$error->getMessage());}
    }
    if(!anonymous_topic_view_is_new($id))return;
    $cache=LITEBBS_ROOT.'/cache';
    $dir=$cache.'/topic-views';
    if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir)){cache_error('topic view cache is unavailable');return;}
    $lock=@fopen($cache.'/topic-views.lock','c');
    if(!$lock||!flock($lock,LOCK_SH)){if(is_resource($lock))fclose($lock);cache_error('topic view cache lock is unavailable');return;}
    try{
        $shard=(getmypid()^$id)&15;
        if(@file_put_contents($dir.'/'.$id.'-'.$shard.'.cache','x',FILE_APPEND|LOCK_EX)===false)cache_error('topic view cache write failed');
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}
function local_cache_version(string $key): int
{
    $state = &request_cache_state();
    $memoKey = '@version:'.$key;
    if (isset($state[$memoKey]) && is_array($state[$memoKey])) return (int)($state[$memoKey]['value'] ?? 1);
    $path = LITEBBS_ROOT.'/cache/version-'.hash('sha256', $key);
    $version = max(1, (int)@file_get_contents($path));
    // CLI workers and distinct APCu regions must observe the same authority.
    $state[$memoKey] = ['expires'=>PHP_INT_MAX, 'value'=>$version];
    return $version;
}

function advance_local_cache_version(string $key): int
{
    $dir = LITEBBS_ROOT.'/cache';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('Cache directory is unavailable.');
    $path = $dir.'/version-'.hash('sha256', $key);
    $lock = @fopen($dir.'/version-write-'.substr(hash('sha256', $key), 0, 2).'.lock', 'c');
    if (!$lock) throw new RuntimeException('Cache version lock is unavailable.');
    try {
        if (!flock($lock, LOCK_EX)) throw new RuntimeException('Cache version lock failed.');
        // Time-based generations keep a new Redis key from reusing a previous key after eviction.
        $version = max((int)@file_get_contents($path) + 1, (int)(microtime(true) * 1000000));
        $temporary = $path.'.'.bin2hex(random_bytes(6)).'.tmp';
        if (@file_put_contents($temporary, (string)$version) === false || !@rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('Cache version write failed.');
        }
        // Rotate the mirror guard only after the new version is visible: a
        // reader that saw this guard during its version check must also have
        // seen the new version, and any reader that missed it keeps failing
        // the hint check until it re-validates.
        HtmlMirror::bumpGuard();
        $state = &request_cache_state();
        $state['@version:'.$key] = ['expires'=>PHP_INT_MAX, 'value'=>$version];
        return $version;
    } finally {
        fclose($lock);
    }
}

function cache_versions(array $keys): array
{
    $state =& request_cache_state();
    $versions = [];
    $missing = [];
    foreach ($keys as $key) {
        if (!is_string($key) || $key === '' || isset($versions[$key])) continue;
        $version = $state['@version:'.$key]['value'] ?? null;
        if ($version === null) $missing[] = $key;
        $versions[$key] = (int)($version ?? 1);
    }
    if (!$missing) return $versions;

    $values = [];
    $redis = redis_cache_client();
    if ($redis) {
        try {
            $sharedKeys = array_map(static fn(string $key): string => shared_cache_key('@version:v2:'.$key), $missing);
            $values = $redis->mGet($sharedKeys);
            if (!is_array($values)) throw new RuntimeException('Unexpected Redis MGET response.');

            // Idle shared generations expire. A new time-based seed keeps old
            // payloads unreachable without reading local version files.
            $absent = [];
            foreach ($missing as $index => $key) {
                if (!is_numeric($values[$index] ?? null) || (int)$values[$index] < 1) $absent[$index] = $key;
            }
            if ($absent) {
                $pipeline = $redis->multi(Redis::PIPELINE);
                // Seed with a time-based generation so a recreated key can never
                // collide with page-cache data written under an older version.
                $seed = max(1, (int)(microtime(true) * 1000000));
                foreach (array_keys($absent) as $index) $pipeline->set($sharedKeys[$index], (string)$seed, ['nx', 'ex'=>1209600]);
                $pipeline->mGet(array_values(array_intersect_key($sharedKeys, $absent)));
                $result = $pipeline->exec();
                $initialized = $result[count($absent)] ?? null;
                if (!is_array($initialized)) throw new RuntimeException('Unexpected Redis version initialization response.');
                foreach (array_keys($absent) as $position => $index) $values[$index] = $initialized[$position] ?? null;
            }
        } catch (Throwable $error) {
            $values = [];
            $state['@redis-failed'] = true;
            redis_circuit_trip();
            cache_error('Redis version batch read failed: '.$error->getMessage());
        }
    }
    foreach ($missing as $index => $key) {
        $sharedVersion = $values[$index] ?? null;
        if (is_numeric($sharedVersion) && (int)$sharedVersion > 0) {
            $versions[$key] = (int)$sharedVersion;
            $state['@version:'.$key] = ['expires'=>PHP_INT_MAX, 'value'=>$versions[$key]];
        } else {
            $versions[$key] = local_cache_version($key);
        }
    }
    return $versions;
}
function cache_version(string $key): int
{
    if ($key === '') return 1;
    $state =& request_cache_state();
    return $state['@version:'.$key]['value'] ?? cache_versions([$key])[$key];
}
function invalidate(string $key): void
{
    $state = &request_cache_state();
    if ($redis = redis_cache_client()) {
        try {
            // Redis is authoritative for shared versions, so skip the local
            // version file write entirely and only advance the shared key.
            $next = (int)(microtime(true) * 1000000);
            $versionKey = shared_cache_key('@version:v2:'.$key);
            $shared = $redis->eval("local current=redis.call('GET',KEYS[1]); if not current or tonumber(current)<tonumber(ARGV[1]) then redis.call('SETEX',KEYS[1],1209600,ARGV[1]); return ARGV[1] end; local next=redis.call('INCR',KEYS[1]); redis.call('EXPIRE',KEYS[1],1209600); return next", [$versionKey, (string)$next], 1);
            if (!is_numeric($shared)) throw new RuntimeException('Unexpected Redis version write response.');
            $version = (int)$shared;
        } catch (Throwable $error) {
            $state['@redis-failed'] = true;
            redis_circuit_trip();
            cache_error('Redis version write failed; using local invalidation: '.$error->getMessage());
        }
    }
    $state['@version:'.$key] = ['expires'=>PHP_INT_MAX, 'value'=>$version ?? advance_local_cache_version($key)];
    forget_request_cache_entries([$key]);
}

/**
 * Advance several versions in one Redis pipeline (or one local pass). Topic
 * writes touch four or more keys at once; batching keeps the write path from
 * paying one lock/file/round-trip per key.
 */
function invalidate_many(array $keys): void
{
    $keys = array_values(array_unique(array_filter($keys, static fn($key): bool => is_string($key) && $key !== '')));
    if (!$keys) return;
    if (count($keys) === 1) { invalidate($keys[0]); return; }
    $state = &request_cache_state();
    if ($redis = redis_cache_client()) {
        try {
            $pipeline = $redis->multi(Redis::PIPELINE);
            $seed = max(1, (int)(microtime(true) * 1000000));
            foreach ($keys as $key) {
                $versionKey = shared_cache_key('@version:v2:'.$key);
                $pipeline->set($versionKey, (string)$seed, ['nx', 'ex'=>1209600]);
                $pipeline->incr($versionKey);
                $pipeline->expire($versionKey, 1209600);
            }
            $results = $pipeline->exec();
            if (!is_array($results)) throw new RuntimeException('Redis version batch write returned no result.');
            foreach ($keys as $index => $key) {
                $shared = $results[$index * 3 + 1] ?? null;
                if (!is_numeric($shared) || (int)$shared < 2) throw new RuntimeException('Unexpected Redis version write response.');
                $state['@version:'.$key] = ['expires'=>PHP_INT_MAX, 'value'=>(int)$shared];
            }
        } catch (Throwable $error) {
            $state['@redis-failed'] = true;
            redis_circuit_trip();
            cache_error('Redis version batch write failed; using local invalidation: '.$error->getMessage());
            foreach ($keys as $key) invalidate($key);
            return;
        }
    } else {
        foreach ($keys as $key) {
            $state['@version:'.$key] = ['expires'=>PHP_INT_MAX, 'value'=>advance_local_cache_version($key)];
        }
    }
    forget_request_cache_entries($keys);
}
function forget_request_cache_entries(array $keys): void
{
    $state =& request_cache_state();
    foreach (array_keys($state) as $cacheKey) {
        $name = (string)$cacheKey;
        if (str_starts_with($name, '@')) continue;
        foreach ($keys as $key) {
            if (str_contains($name, $key)) { unset($state[$cacheKey]); break; }
        }
    }
}
function invalidate_user_cache(int $userId): void { invalidate('unread-user:'.$userId); }
function invalidate_user_caches(array $userIds, bool $allowTtlFallback=false): void {
    $userIds=array_values(array_unique(array_filter(array_map('intval',$userIds),static fn(int $id):bool=>$id>0)));
    if(!$userIds)return;
    if(count($userIds)===1){invalidate_user_cache($userIds[0]);return;}
    // The unread value already expires after 10 seconds; do not create hundreds
    // of local version files for fan-out when the caller permits TTL fallback.
    if ($allowTtlFallback && !redis_cache_client()) return;
    invalidate_many(array_map(static fn(int $id): string => 'unread-user:'.$id, $userIds));
}
function topic_listing_cache_keys(int $categoryId, bool $countChanged=false): array { $keys=['home-feed'];if($categoryId>0){$keys[]='category-feed:'.$categoryId;if($countChanged)$keys[]='category-topics:'.$categoryId;}if($countChanged)$keys[]='topics';return $keys; }
function invalidate_topic_listing_cache(int $categoryId, bool $countChanged=false): void { invalidate_many(topic_listing_cache_keys($categoryId, $countChanged)); }
function invalidate_topic_read_cache(int $topicId, ?int $categoryId = null, bool $invalidateListings = true, bool $invalidateSitemap = true): void { static $categoryCache = []; if ($categoryId === null) { if (isset($categoryCache[$topicId])) { $categoryId = $categoryCache[$topicId]; } else { $categoryId = (int)h('SELECT category_id FROM topics WHERE id=?', [$topicId])->fetchColumn(); $categoryCache[$topicId] = $categoryId; } } $keys=['topic:'.$topicId]; if ($invalidateSitemap) $keys[]='sitemap'; if ($invalidateListings) $keys=array_merge($keys, topic_listing_cache_keys($categoryId)); invalidate_many($keys); }
function slug(string $s): string { $lower=function_exists('mb_strtolower')?mb_strtolower($s,'UTF-8'):strtolower($s);$s=trim((string)preg_replace('/[^\pL\pN]+/u','-',$lower),'-');return $s?:'topic'; }
/** topic slug 是唯一键：同名标题或并发提交不能变成 500。 */
function unique_topic_slug(string $title, ?int $topicId = null): string {
    $base = slug($title);
    $candidate = $base;
    for ($suffix = 2; $suffix <= 32; $suffix++) {
        $taken = $topicId === null
            ? h('SELECT 1 FROM topics WHERE slug=? LIMIT 1', [$candidate])->fetchColumn()
            : h('SELECT 1 FROM topics WHERE slug=? AND id<>? LIMIT 1', [$candidate, $topicId])->fetchColumn();
        if (!$taken) return $candidate;
        $candidate = $base.'-'.$suffix;
    }
    return $base.'-'.bin2hex(random_bytes(4));
}
/** 检查后再写入仍可能与并发请求竞争，唯一键冲突时带随机后缀重试一次。 */
function topic_slug_write(string $title, ?int $topicId, callable $write): void {
    try {
        $write(unique_topic_slug($title, $topicId));
    } catch (PDOException $error) {
        if (($error->errorInfo[0] ?? null) !== '23000') throw $error;
        $write(slug($title).'-'.bin2hex(random_bytes(3)));
    }
}
function template_unavailable_document(array $variables): string {
    $stylesheet = '/assets/css/template-unavailable.css';
    $file = LITEBBS_ROOT.$stylesheet;
    if (is_file($file)) $stylesheet .= '?v='.asset_version($file);
    $site = (string)($variables['c']['site'] ?? 'LiteBBS');
    $locale = (string)($variables['c']['locale'] ?? 'zh-CN');
    return '<!doctype html><html lang="'.e($locale).'" class="template-unavailable"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>模板不可用 · '.e($site).'</title><link rel="stylesheet" href="'.e($stylesheet).'"></head><body class="template-unavailable-body"><main class="template-notice"><div class="template-notice-mark" aria-hidden="true">!</div><h1>前台模板不可用</h1><p>未找到可用的前台模板，请管理员安装或启用模板后重试。</p></main></body></html>';
}
function render_core_layout(array $variables, bool $allowPlugins = true): string {
    $activeTheme = (string)($variables['c']['theme'] ?? 'default');
    $requestPath = (string)($variables['requestPath'] ?? '/');
    $package = theme_effective_package($activeTheme);
    if ($package === null) return template_unavailable_document($variables);
    $slots = theme_layout_slots($variables);
    $styles = function_exists('extension_stylesheets') ? extension_stylesheets($requestPath) : '';
    $scripts = function_exists('extension_javascripts') ? extension_javascripts($requestPath) : '';
    $override = $allowPlugins && extension_candidate_plugins('view', 'layout') ? extension_view_html('layout', [
        'title'=>(string)($variables['title'] ?? ''),
        'path'=>$requestPath,
        'site'=>$variables['c'],
        'viewer'=>plugin_viewer_summary($variables['user'] ?? null),
        'content'=>ThemeTrustedHtml::fromCore((string)($variables['body'] ?? '')),
        'navigation'=>ThemeTrustedHtml::fromCore((string)($variables['nav'] ?? '')),
        'slots'=>array_map(ThemeTrustedHtml::fromCore(...), $slots),
        'styles'=>ThemeTrustedHtml::fromCore($styles),
        'scripts'=>ThemeTrustedHtml::fromCore($scripts),
    ]) : null;
    if ($override !== null) return $override;
    $layout = theme_package_view($package, 'layout');
    if ($layout === null) return template_unavailable_document($variables);
    $variables['c']['theme'] = $variables['safe'] = $package['name'];
    $surface = (string)($variables['themeSurface'] ?? theme_asset_surface($requestPath));
    // Layouts that call extension_slot() directly (aurora does for its sidebar)
    // reuse this context so slot renderers still see method/query/first-page.
    $variables['slotContext'] = theme_slot_context($variables);
    $variables = theme_layout_variables(
        $variables,
        $package,
        $slots,
        theme_runtime_assets($package['name'], $surface).core_page_assets($surface),
        $styles,
        $scripts
    );
    return theme_include_view($layout, $variables);
}
function page(string $title, string $body, string $description='轻量、开放的社区讨论', bool $indexable=false): void {
    $installed = is_file(install_lock_file()) && is_file(config_file());
    $config = $installed ? load_config() : ['site'=>'LiteBBS', 'theme'=>'default', 'url'=>''];

    $theme = (string)($config['theme'] ?? 'default');
    if (theme_effective_package($theme) === null) {
        echo template_unavailable_document([
            'c'=>[
                'site'=>(string)($config['site'] ?? 'LiteBBS'),
                'locale'=>(string)($config['locale'] ?? 'zh-CN'),
            ],
        ]);
        return;
    }

    $user = $installed ? current_user() : null;
    if ($user || !$indexable) header('Cache-Control: private, no-store');

    // $rawPath is the public URL the visitor requested (e.g. /t/19.html) — it
    // drives the canonical link and the view.document filter so plugins see the
    // real URL. $internalPath is the permalink-rewritten default shape (/t/19)
    // used for theme surface matching, nav active-state and the requestPath
    // variable handed to layouts; anchored regexes (theme_asset_surface, the
    // topic.* asset binding) only match the default shape, so feeding them the
    // raw .html path made /t/19.html miss topic.css/topic.js/editor.* entirely.
    $rawPath = request_raw_path();
    $internalPath = request_internal_path();
    $canonical = public_site_base().$rawPath;
    $nav = '';
    if ($installed) {
        $version = cache_version('categories');
        $categories = cached('categories:nav:'.$version, 60, static function(): array {
            return h('SELECT id,title FROM categories WHERE is_visible=1 ORDER BY position,id')->fetchAll();
        });
        foreach ($categories as $category) {
            if (!extension_permits('category.view', ['actor'=>$user, 'category'=>$category])) continue;
            $id = (int)$category['id'];
            $nav .= '<a class="nav-item'.($internalPath === '/c/'.$id ? ' active' : '').'" href="/c/'.$id.'"><span>'.e($category['title']).'</span></a>';
        }
    }

    $variables = [
        'title'=>$title,
        'body'=>$body,
        'description'=>$description,
        'indexable'=>$indexable,
        'canonical'=>$canonical,
        'requestPath'=>$internalPath,
        'requestMethod'=>(string)($_SERVER['REQUEST_METHOD'] ?? 'GET'),
        'requestQuery'=>$_GET,
        'c'=>[
            'site'=>(string)($config['site'] ?? 'LiteBBS'),
            'url'=>(string)($config['url'] ?? ''),
            'theme'=>$theme,
            'locale'=>(string)($config['locale'] ?? 'zh-CN'),
        ],
        'isHomePage'=>$internalPath === '/',
        'isTopicPage'=>preg_match('~^/t/\d+~', $internalPath) === 1,
        'user'=>$user,
        'safe'=>$theme,
        'nav'=>$nav,
        'left'=>$nav,
    ];

    $html = render_core_layout($variables, $installed);
    if ($installed) $html = extension_filter('view.document', $html, ['path'=>$rawPath, 'title'=>$title, 'viewer'=>plugin_viewer_summary($user)]);
    echo seo_inject_head($html, $variables);
}

}

namespace {
// ===== seo.php =====
function seo_normalize_path(string $path): string
{
    $path = parse_url($path, PHP_URL_PATH) ?: '/';
    if (!str_starts_with($path, '/')) $path = '/';
    return rtrim($path, '/') ?: '/';
}

function public_site_base(): string
{
    $configured = rtrim(trim((string)(load_config()['url'] ?? '')), '/');
    if ($configured !== '') return $configured;
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    // Canonical tags embed the Host, so an unconfigured site must not share
    // cache entries between hosts (public_host_scope() keys those separately).
    if ($host === '' || preg_match('/[\x00-\x20\\\\\/\?\#@]/', $host)) $host = 'localhost';
    return (request_is_https() ? 'https' : 'http').'://'.$host;
}

function public_host_scope(): string
{
    return trim((string)(load_config()['url'] ?? '')) === '' ? (string)($_SERVER['HTTP_HOST'] ?? '') : '';
}

function seo_normalize_canonical(string $canonical): string
{
    $parts = parse_url($canonical);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) return $canonical;
    $port = isset($parts['port']) ? ':'.(int)$parts['port'] : '';
    $path = seo_normalize_path((string)($parts['path'] ?? '/'));
    $query = [];
    if (isset($parts['query'])) parse_str((string)$parts['query'], $query);
    elseif ($path === seo_normalize_path((string)($_SERVER['REQUEST_URI'] ?? '/'))) $query = $_GET;
    return strtolower((string)$parts['scheme']).'://'.strtolower((string)$parts['host']).$port.$path;
}

function seo_indexing_enabled(): bool
{
    $config = load_config();
    $seo = is_array($config['seo'] ?? null) ? $config['seo'] : [];
    return (string)($seo['indexing'] ?? '1') !== '0';
}

function seo_inject_head(string $html, array $page): string
{
    // Scan only the document head instead of the whole rendered page. Layouts
    // already emit robots/title tags, so this avoids a full-document regex on
    // every render while preserving the injection fallback for other themes.
    $headEnd = stripos($html, '</head');
    if ($headEnd === false) return $html;
    $headPortion = substr($html, 0, $headEnd);
    if (preg_match('~<meta\s+[^>]*name\s*=\s*["\']robots["\']~i', $headPortion)) return $html;
    $head = seo_head(
        (string)($page['title'] ?? ''),
        (string)($page['description'] ?? ''),
        !empty($page['indexable']),
        (string)($page['canonical'] ?? ''),
        is_array($page['c'] ?? null) ? $page['c'] : []
    );
    if (preg_match('~<title\b~i', $headPortion)) $head = (string)preg_replace('~<title>.*?</title>\s*~s', '', $head, 1);
    return substr_replace($html, $head."\n", $headEnd, 0);
}

function seo_head(string $title, string $description, bool $indexable, string $canonical, array $site): string
{
    $config = load_config();
    $seo = is_array($config['seo'] ?? null) ? $config['seo'] : [];
    $siteName = (string)($site['site'] ?? 'LiteBBS');
    $fullTitle = $title === '' || $title === $siteName ? $siteName : $title.' · '.$siteName;
    $canonicalPath = seo_normalize_path($canonical);
    if ($canonicalPath === '/' && trim((string)($seo['home_description'] ?? '')) !== '') $description = (string)$seo['home_description'];
    $indexable = $indexable && seo_indexing_enabled();
    $contributions = is_file(install_lock_file()) && is_file(config_file())
        ? extension_seo_contributions(['title'=>$title, 'description'=>$description, 'canonical'=>$canonical, 'indexable'=>$indexable, 'site'=>$site])
        : [];
    $jsonLd = [];
    $robots = $indexable ? 'index,follow' : 'noindex,follow';
    foreach ($contributions as $contribution) {
        if ($contribution->canonical !== null) $canonical = $contribution->canonical;
        if ($contribution->robots !== null) { $robots = $contribution->robots; $indexable = $robots === 'index,follow'; }
        if ($contribution->jsonLd) $jsonLd[] = $contribution->jsonLd;
    }
    $summary = trim((string)preg_replace('/\s+/u', ' ', strip_tags($description)));
    $summary = text_slice($summary, 0, 220);
    $html = '<meta name="description" content="'.e($summary).'">'."\n";
    $html .= '<meta name="robots" content="'.e($robots).'">'."\n";
    $html .= '<title>'.e($fullTitle).'</title>';
    foreach (['google-site-verification'=>'google_verification','msvalidate.01'=>'bing_verification','baidu-site-verification'=>'baidu_verification','yandex-verification'=>'yandex_verification','naver-site-verification'=>'naver_verification'] as $name=>$key) {
        $value = trim((string)($seo[$key] ?? ''));
        if ($value !== '') $html .= "\n".'<meta name="'.e($name).'" content="'.e($value).'">';
    }
    if (!$indexable) return $html;

    $canonical = seo_normalize_canonical($canonical);
    $parts = parse_url($canonical);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) return $html;
    $origin = strtolower((string)$parts['scheme']).'://'.strtolower((string)$parts['host']).(isset($parts['port']) ? ':'.(int)$parts['port'] : '');
    $locale = str_replace('-', '_', (string)($site['locale'] ?? 'zh-CN'));
    $page = ['@type'=>'WebPage','@id'=>$canonical.'#webpage','url'=>$canonical,'name'=>$fullTitle,'description'=>$summary,'isPartOf'=>['@id'=>$origin.'/#website']];
    $isTopicDocument = preg_match('~^/t/[1-9][0-9]*$~', (string)($parts['path'] ?? '')) === 1;
    if ($isTopicDocument) {
        $page['mainEntity'] = ['@type'=>'DiscussionForumPosting','@id'=>$canonical.'#discussion','url'=>$canonical,'headline'=>$title,'description'=>$summary];
    }
    $schema = ['@context'=>'https://schema.org','@graph'=>[
        ['@type'=>'WebSite','@id'=>$origin.'/#website','url'=>$origin.'/','name'=>$siteName],
        $page,
    ]];
    $schemaJson = json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    $html .= "\n".'<link rel="canonical" href="'.e($canonical).'">';
    $html .= "\n".'<meta property="og:type" content="'.($isTopicDocument ? 'article' : 'website').'">';
    $html .= "\n".'<meta property="og:locale" content="'.e($locale).'">';
    $html .= "\n".'<meta property="og:site_name" content="'.e($siteName).'">';
    $html .= "\n".'<meta property="og:title" content="'.e($fullTitle).'">';
    $html .= "\n".'<meta property="og:description" content="'.e($summary).'">';
    $html .= "\n".'<meta property="og:url" content="'.e($canonical).'">';
    $html .= "\n".'<meta name="twitter:card" content="summary">';
    $html .= "\n".'<meta name="twitter:title" content="'.e($fullTitle).'">';
    $html .= "\n".'<meta name="twitter:description" content="'.e($summary).'">';
    if (is_string($schemaJson)) $html .= "\n".'<script type="application/ld+json">'.$schemaJson.'</script>';
    foreach ($jsonLd as $item) {
        $encoded = json_encode($item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        if (is_string($encoded)) $html .= "\n".'<script type="application/ld+json">'.$encoded.'</script>';
    }
    return $html;
}

function seo_breadcrumb_jsonld(string $canonical, string $title): string
{
    $canonical = seo_normalize_canonical($canonical);
    $parts = parse_url($canonical);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) return '';
    if (seo_normalize_path($canonical) === '/') return '';
    $name = trim($title);
    if ($name === '') return '';
    $origin = strtolower((string)$parts['scheme']).'://'.strtolower((string)$parts['host']).(isset($parts['port']) ? ':'.(int)$parts['port'] : '');
    $schema = ['@context'=>'https://schema.org','@type'=>'BreadcrumbList','itemListElement'=>[
        ['@type'=>'ListItem','position'=>1,'name'=>'首页','item'=>$origin.'/'],
        ['@type'=>'ListItem','position'=>2,'name'=>$name,'item'=>$canonical],
    ]];
    $json = json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    return is_string($json) ? '<script type="application/ld+json">'.$json.'</script>' : '';
}
}

namespace {
// ===== outbox.php =====
function enqueue_outbox_event(string $name, array $payload, int $delaySeconds = 0): void
{
    if (!preg_match('/^[a-z][a-z0-9._-]{1,95}$/', $name)) throw new InvalidArgumentException('Invalid outbox event name.');
    $delaySeconds = max(0, min(86400, $delaySeconds));
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    // Each committed domain action is an event. Reusing a payload must not
    // suppress a later action from the same user or aggregate.
    $key = hash('sha256', $name.'|'.bin2hex(random_bytes(32)));
    h('INSERT IGNORE INTO outbox_events(event_name,event_key,payload_json,available_at,created_at) VALUES(?,?,?,DATE_ADD(UTC_TIMESTAMP(6),INTERVAL ? SECOND),UTC_TIMESTAMP(6))', [$name, $key, $json, $delaySeconds]);
}

function enqueue_outbox_events(string $name, array $payloads, int $delaySeconds = 0): void
{
    if (!$payloads) return;
    if (!preg_match('/^[a-z][a-z0-9._-]{1,95}$/', $name)) throw new InvalidArgumentException('Invalid outbox event name.');
    $delaySeconds = max(0, min(86400, $delaySeconds));
    foreach (array_chunk($payloads, 200) as $batch) {
        $values = [];
        $parameters = [];
        foreach ($batch as $payload) {
            if (!is_array($payload)) throw new InvalidArgumentException('Invalid outbox event payload.');
            $values[] = '(?,?,?,DATE_ADD(UTC_TIMESTAMP(6),INTERVAL ? SECOND),UTC_TIMESTAMP(6))';
            array_push($parameters, $name, hash('sha256', $name.'|'.bin2hex(random_bytes(32))), json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $delaySeconds);
        }
        h('INSERT IGNORE INTO outbox_events(event_name,event_key,payload_json,available_at,created_at) VALUES '.implode(',', $values), $parameters);
    }
}

function process_outbox_events(int $limit = 100): int
{
    require_once __DIR__.'/../scripts/runtime-jobs.php';
    return LiteBBSQueueWorker::outbox($limit);
}

}

namespace {
// ===== notifications.php =====
function process_notification_outbox(int $limit = 1): int
{
    require_once __DIR__.'/../scripts/runtime-jobs.php';
    return LiteBBSQueueWorker::notifications($limit);
}

}

namespace {
// ===== read-model.php =====
function topic_page_viewer_state(array $posts, int $topicId, ?array $viewer, ?array $topicFlags = null): array
{
    $state = ['bookmarked'=>false, 'subscribed'=>false, 'likes'=>[], 'liked'=>[], 'blocked'=>[]];
    if (!$viewer) return $state;
    $viewerId = (int)$viewer['id'];
    if ($topicFlags !== null) {
        // Bookmark/subscription flags arrive with the topic row, so logged-in
        // topic views save one query on the read path.
        $state['bookmarked'] = !empty($topicFlags['bookmarked']);
        $state['subscribed'] = !empty($topicFlags['subscribed']);
    } else {
        $preferences = h('SELECT EXISTS(SELECT 1 FROM bookmarks WHERE user_id=? AND topic_id=?) AS bookmarked,EXISTS(SELECT 1 FROM topic_subscriptions WHERE user_id=? AND topic_id=?) AS subscribed', [$viewerId, $topicId, $viewerId, $topicId])->fetch();
        $state['bookmarked'] = !empty($preferences['bookmarked']);
        $state['subscribed'] = !empty($preferences['subscribed']);
    }
    if (!$posts) return $state;
    $postIds = array_values(array_unique(array_map(static fn(array $post): int => (int)$post['id'], $posts)));
    $authorIds = array_values(array_unique(array_map(static fn(array $post): int => (int)$post['user_id'], $posts)));
    $postMarks = implode(',', array_fill(0, count($postIds), '?'));
    $authorMarks = implode(',', array_fill(0, count($authorIds), '?'));
    // Reactions and blocks are independent of each other; one UNION round trip
    // replaces two sequential queries with the same parameter shape.
    $sql = 'SELECT "reaction" AS kind,post_id AS id,COUNT(*) AS total,MAX(user_id=?) AS liked FROM reactions WHERE reaction="like" AND post_id IN ('.$postMarks.') GROUP BY post_id'
        .' UNION ALL '
        .'SELECT "block" AS kind,blocked_user_id AS id,0 AS total,0 AS liked FROM user_blocks WHERE user_id=? AND blocked_user_id IN ('.$authorMarks.')';
    foreach (h($sql, array_merge([$viewerId], $postIds, [$viewerId], $authorIds))->fetchAll() as $row) {
        if ($row['kind'] === 'block') { $state['blocked'][(int)$row['id']] = true; continue; }
        $postId = (int)$row['id'];
        $state['likes'][$postId] = (int)$row['total'];
        if (!empty($row['liked'])) $state['liked'][$postId] = true;
    }
    return $state;
}

}

namespace {
// ===== account-routes.php =====
function handle_account_routes(\LiteBBS\Framework\Request $request): void
{
    require_once __DIR__.'/../scripts/runtime-account.php';
    LiteBBSAccountController::dispatch($request);
}

}

namespace {
// ===== community.php =====
function handle_community_routes(\LiteBBS\Framework\Request $request): void
{
$path = $request->path;
$method = $request->method;
$post = $request->post;
$files = $request->files;
if ($path === '/avatar/upload' && $method === 'POST') {
    require_post(); $user = current_user(); if (!$user) redirect('/login');
    limit_action('avatar-upload', 5, 3600, 'user:'.$user['id']);
    $file = $files['avatar'] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name']) || (int)$file['size'] > 2097152) fail(400, '头像无效或超过 2 MiB');
    $info = @getimagesize((string)$file['tmp_name']); $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string)$file['tmp_name']) ?: '';
    if (!$info || !in_array($mime, ['image/jpeg','image/png','image/gif','image/webp'], true) || $info[0] < 1 || $info[1] < 1 || $info[0] > 2048 || $info[1] > 2048 || $info[0] * $info[1] > 4194304) fail(400, '头像必须是 2048px 内的 JPG、PNG、GIF 或 WebP 图片');
    if (!function_exists('imagecreatefromstring') || !function_exists('imagepng')) fail(503, '头像图片处理组件不可用');
    $image = @imagecreatefromstring((string)file_get_contents((string)$file['tmp_name']));
    if (!$image) fail(400, '头像图片无法解码');
    $width = imagesx($image); $height = imagesy($image); $scale = min(1, 512 / max($width, $height));
    $resized = imagecreatetruecolor(max(1, (int)floor($width * $scale)), max(1, (int)floor($height * $scale)));
    if (!$resized) { imagedestroy($image); fail(500, '头像图片处理失败'); }
    imagealphablending($resized, false); imagesavealpha($resized, true);
    imagecopyresampled($resized, $image, 0, 0, 0, 0, imagesx($resized), imagesy($resized), $width, $height);
    $dir = LITEBBS_ROOT.'/uploads/avatars'; if (!is_dir($dir) && !mkdir($dir, 0750, true)) { imagedestroy($resized); imagedestroy($image); fail(500, '头像目录不可用'); }
    $name = bin2hex(random_bytes(24)); $target = $dir.'/'.$name.'.png';
    $saved = imagepng($resized, $target, 6); imagedestroy($resized); imagedestroy($image);
    if (!$saved) { @unlink($target); fail(500, '头像保存失败'); }
    $db = null; $ownsTransaction = false; $commitAttempted = false;
    try {
        $db = db();
        if ($db->inTransaction()) throw new RuntimeException('Avatar upload requires its own transaction.');
        if (!$db->beginTransaction()) throw new RuntimeException('Unable to start avatar transaction.');
        $ownsTransaction = true;
        $previous = h('SELECT avatar_path FROM users WHERE id=? FOR UPDATE', [$user['id']])->fetchColumn();
        if ($previous === false) fail(404, '用户不存在');
        $old = (string)$previous;
        h('UPDATE users SET avatar_path=? WHERE id=?', [$name.'.png', $user['id']]);
        $commitAttempted = true;
        if (!$db->commit()) throw new RuntimeException('Unable to commit avatar transaction.');
    } catch (Throwable $error) {
        $rolledBack = false;
        try { if ($ownsTransaction && $db->inTransaction()) $rolledBack = $db->rollBack(); }
        catch (Throwable $rollbackError) { error_log('avatar rollback failed: '.$rollbackError->getMessage()); }
        // A failed COMMIT may already have published the new avatar.
        if (!$commitAttempted || $rolledBack) @unlink($target);
        throw $error;
    }
    if ($old !== '' && $old !== $name.'.png') @unlink($dir.'/'.basename($old)); extension_event_async('user.avatar.updated',['user_id'=>(int)$user['id']]); invalidate_user_cache((int)$user['id']); invalidate('profile-user:'.(int)$user['id']); redirect('/me?tab=profile');
}
if (preg_match('~^/topic/(\d+)/(bookmark|subscribe)$~', $path, $match) && $method === 'POST') {
    require_post(); $user = current_user(); if (!$user) redirect('/login'); $topicId = (int)$match[1];
    if (!h('SELECT t.id FROM topics t JOIN categories c ON c.id=t.category_id WHERE t.id=? AND t.status="normal" AND c.is_visible=1', [$topicId])->fetch()) fail(404, '主题不存在');
    $exists = (new \LiteBBS\Application\RelationshipToggleService())->toggle($match[2], (int)$user['id'], $topicId);
    invalidate_user_cache((int)$user['id']);
    extension_event_async($match[2] === 'bookmark' ? ($exists ? 'bookmark.deleted' : 'bookmark.created') : ($exists ? 'subscription.deleted' : 'subscription.created'), ['topic_id'=>$topicId,'actor_id'=>(int)$user['id']]);
    redirect('/t/'.$topicId);
}
if (preg_match('~^/post/(\d+)/like$~', $path, $match) && $method === 'POST') {
    require_post(); $user = current_user(); if (!$user) redirect('/login'); $postId = (int)$match[1];
    $post = h('SELECT p.id,p.topic_id FROM posts p JOIN topics t ON t.id=p.topic_id JOIN categories c ON c.id=t.category_id WHERE p.id=? AND p.status="normal" AND t.status="normal" AND c.is_visible=1', [$postId])->fetch();
    if (!$post) fail(404, '回复不存在');
    $exists = (new \LiteBBS\Application\RelationshipToggleService())->toggle('like', (int)$user['id'], $postId);
    invalidate_user_cache((int)$user['id']);
    extension_event_async($exists ? 'reaction.deleted' : 'reaction.created', ['post_id'=>$postId,'topic_id'=>(int)$post['topic_id'],'actor_id'=>(int)$user['id'],'reaction'=>'like']);
    redirect('/t/'.(int)$post['topic_id'].'#p'.$postId);
}
if (preg_match('~^/post/(\d+)/delete$~', $path, $match) && $method === 'POST') {
    require_post(); $user = current_user(); if (!$user) redirect('/login'); $postId = (int)$match[1]; $db = db(); $db->beginTransaction();
    try {
        $parentId = h('SELECT topic_id FROM posts WHERE id=?', [$postId])->fetchColumn();
        if ($parentId === false || h('SELECT id FROM topics WHERE id=? FOR UPDATE', [(int)$parentId])->fetchColumn() === false) fail(404, '回复不存在');
        h('SELECT id FROM notification_outbox WHERE post_id=? AND processed_at IS NULL FOR UPDATE', [$postId])->fetchAll();
        $post = h('SELECT p.id,p.topic_id,p.user_id,t.category_id,c.is_visible,(SELECT MIN(fp.id) FROM posts fp WHERE fp.topic_id=p.topic_id AND fp.status="normal") AS original_post_id FROM posts p JOIN topics t ON t.id=p.topic_id JOIN categories c ON c.id=t.category_id WHERE p.id=? AND p.status="normal" AND t.status="normal" FOR UPDATE', [$postId])->fetch();
        if (!$post || (!(int)$post['is_visible'] && $user['role'] !== 'admin')) fail(404, '回复不存在');
        if ((int)$post['user_id'] !== (int)$user['id'] && ($user['role'] ?? '') !== 'admin') fail(403, '无权删除此回复');
        if ((int)$post['id'] === (int)$post['original_post_id']) fail(400, '主题首帖不能在此删除');
        extension_authorize('post.delete', ['actor'=>$user, 'post'=>$post]);
        $delete = extension_apply_delete_command(new DeleteRequest('post', $postId, (int)$post['topic_id'], (int)$post['category_id'], (int)$user['id'], 'soft', 'user'), ['target_type'=>'post','target_id'=>$postId,'actor'=>$user,'post'=>$post]);
        extension_event_sync('post.deleting.v2', ['post_id'=>$postId,'topic_id'=>(int)$post['topic_id'],'category_id'=>(int)$post['category_id'],'actor_id'=>(int)$user['id'],'reason'=>$delete->reason]);
        if (h('UPDATE posts SET status="deleted" WHERE id=? AND status="normal"', [$postId])->rowCount() !== 1) fail(409, '回复状态已变化，请刷新后重试');
        (new \LiteBBS\Application\AttachmentService())->markPostsDeleted([$postId]);
        if (topic_participants_available()) {
            $lastParticipantPostId = h('SELECT id FROM posts WHERE topic_id=? AND user_id=? AND status="normal" ORDER BY id DESC LIMIT 1', [(int)$post['topic_id'],(int)$post['user_id']])->fetchColumn();
            if ($lastParticipantPostId === false) h('DELETE FROM topic_participants WHERE topic_id=? AND user_id=?', [(int)$post['topic_id'],(int)$post['user_id']]);
            else h('UPDATE topic_participants SET last_post_id=? WHERE topic_id=? AND user_id=?', [(int)$lastParticipantPostId,(int)$post['topic_id'],(int)$post['user_id']]);
        }
        if (topic_last_post_pointer_available()) h('UPDATE topics SET reply_count=IF(reply_count>0,reply_count-1,0),last_post_id=(SELECT id FROM posts WHERE topic_id=? AND status="normal" ORDER BY id DESC LIMIT 1),last_post_at=COALESCE((SELECT created_at FROM posts WHERE topic_id=? AND status="normal" ORDER BY id DESC LIMIT 1),created_at) WHERE id=?', [(int)$post['topic_id'],(int)$post['topic_id'],(int)$post['topic_id']]);
        else h('UPDATE topics SET reply_count=IF(reply_count>0,reply_count-1,0) WHERE id=?', [(int)$post['topic_id']]);
        h('DELETE FROM notifications WHERE post_id=?', [$postId]);
        h('DELETE FROM notification_outbox WHERE post_id=? AND processed_at IS NULL', [$postId]);
        audit('post.deleted', 'post', $postId, ['topic_id'=>(int)$post['topic_id'],'mode'=>$delete->mode,'reason'=>$delete->reason]);
        extension_enqueue_async_event('post.deleted', ['post_id'=>$postId,'topic_id'=>(int)$post['topic_id'],'actor_id'=>(int)$user['id'],'reason'=>$delete->reason]);
        $db->commit();
    } catch (Throwable $error) { if ($db->inTransaction()) $db->rollBack(); throw $error; }
    invalidate_topic_read_cache((int)$post['topic_id'], (int)$post['category_id'], true, false);
    invalidate('site-stats');
    redirect('/t/'.(int)$post['topic_id'].'#replies');
}
if ($path === '/report' && $method === 'POST') {
    require_post(); $user = current_user(); if (!$user) redirect('/login'); limit_action('report', 10, 300, 'user:'.$user['id']); limit_action('report-ip', 30, 3600, hash('sha256',(string)($request->server['REMOTE_ADDR'] ?? ''))); $type = (string)($post['target_type'] ?? ''); $target = (int)($post['target_id'] ?? 0); $reason = trim((string)($post['reason'] ?? ''));
    if (!in_array($type, ['topic','post','user'], true) || $target < 1 || text_length($reason) < 5 || text_length($reason) > 1000) fail(400, '举报信息无效'); $table = ['topic'=>'topics','post'=>'posts','user'=>'users'][$type]; if (!h('SELECT id FROM '.$table.' WHERE id=?', [$target])->fetch()) fail(404, '举报目标不存在');
    h('INSERT INTO reports(reporter_id,target_type,target_id,reason,created_at) VALUES(?,?,?,?,UTC_TIMESTAMP(6))', [$user['id'],$type,$target,$reason]); $reportId = (int)db()->lastInsertId(); audit('report.created', 'report', $reportId, ['target_type'=>$type,'target_id'=>$target]); extension_event_async('report.created',['report_id'=>$reportId,'target_type'=>$type,'target_id'=>$target,'actor_id'=>(int)$user['id']]); page('举报已提交', '<section class="community-message"><h1>举报已提交</h1><p>举报编号 #'. $reportId .'，管理员会审核这条举报。</p><a href="/">返回首页</a></section>'); return;
}
if (preg_match('~^/user/(\d+)/(block|unblock)$~', $path, $match) && $method === 'POST') {
    require_post(); $user = current_user(); if (!$user) redirect('/login'); $blocked = (int)$match[1];
    if ($blocked === (int)$user['id']) fail(400, '不能屏蔽自己');
    $changed = \LiteBBS\Application\transaction_manager()->run(static function () use ($user, $blocked, $match): bool {
        $firstId = min((int)$user['id'], $blocked);
        $secondId = max((int)$user['id'], $blocked);
        $users = h('SELECT id,status FROM users WHERE id IN (?,?) ORDER BY id FOR UPDATE', [$firstId, $secondId])->fetchAll();
        $byId = [];
        foreach ($users as $lockedUser) $byId[(int)$lockedUser['id']] = (string)$lockedUser['status'];
        if (($byId[$blocked] ?? '') !== 'active') fail(404, '用户不存在');
        return $match[2] === 'block'
            ? h('INSERT IGNORE INTO user_blocks(user_id,blocked_user_id,created_at) VALUES(?,?,UTC_TIMESTAMP(6))', [$user['id'], $blocked])->rowCount() === 1
            : h('DELETE FROM user_blocks WHERE user_id=? AND blocked_user_id=?', [$user['id'], $blocked])->rowCount() === 1;
    });
    if ($changed) extension_event_async($match[2] === 'block' ? 'user.blocked' : 'user.unblocked', ['actor_id'=>(int)$user['id'],'user_id'=>$blocked]);
    if ($changed) invalidate_user_cache((int)$user['id']);
    redirect('/me?tab=blocks');
}
}

}

namespace {
// ===== market.php =====
function handle_market(\LiteBBS\Framework\Request $request): void
{
$path = $request->path;
$method = $request->method;
$query = $request->query;
$post = $request->post;
$files = $request->files;
    if ($path === '/market/index.json' && $method === 'GET') {
    header('Content-Type: application/json; charset=utf-8');
    $envelope = cached('market:index:v1:'.cache_version('market'), 60, static function (): array {
        $items=h('SELECT id,kind,package_name,title,version,summary,sha256 FROM market_submissions WHERE status="approved" ORDER BY id LIMIT 5000')->fetchAll();
        $data=['schema'=>1,'generated'=>gmdate('c'),'items'=>$items];
        $json=json_encode($data,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $private=market_signing_key();
        $signature='';if($private&&openssl_sign($json,$raw,$private,OPENSSL_ALGO_SHA256))$signature=base64_encode($raw);
        return ['payload'=>$data,'signature'=>$signature,'algorithm'=>'RSA-SHA256'];
    });
    echo json_encode($envelope,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);return;
}
if ($path === '/market' && $method === 'GET') {
    $items = h('SELECT id,kind,package_name,title,version,summary,sha256 FROM market_submissions WHERE status="approved" ORDER BY id DESC LIMIT 100')->fetchAll();
    $user = current_user();
    $body = '<header class="market-heading"><div><h1>开发者</h1><p>发现社区开发者提交的插件与主题。所有作品均经过管理员审核后公开。</p></div><a class="primary market-submit-link" href="'.($user ? '/market/submit' : '/login').'">'.($user ? '发布作品' : '登录后发布').'</a></header><section class="market-grid" aria-label="已审核开发者作品">';
    if (!$items) $body .= '<div class="market-empty"><h2>还没有公开作品</h2><p>成为第一个向社区分享插件或主题的开发者。</p>'.($user ? '<a href="/market/submit">提交一个作品</a>' : '<a href="/login">登录后提交</a>').'</div>';
    foreach ($items as $item) {
        $kind = $item['kind'] === 'theme' ? '主题' : '插件';
        $body .= '<article class="market-card"><div class="market-card-top"><span class="market-kind">'.e($kind).'</span><span class="market-version">v'.e($item['version']).'</span></div><h2>'.e($item['title']).'</h2><p class="market-package">'.e($item['package_name']).'</p><p>'.e($item['summary']).'</p><a class="market-download" href="/market/package/'.(int)$item['id'].'">下载作品 <span aria-hidden="true">↓</span></a></article>';
    }
    $body .= '</section>';
    $marketMirrorTheme = (string)(load_config()['theme'] ?? 'default');
    page_with_user_mirror('开发者', $body, '社区开发者作品', false, ['market', 'page-shell', 'settings', 'theme-settings:'.$marketMirrorTheme], 'market');
    return;
}
if ($path === '/market/submit' && in_array($method,['GET','POST'],true)) {
    $user=current_user();
    if (!$user) redirect('/login');
    if($method==='POST'){
        require_post();limit_action('market-submit',3,3600,'user:'.$user['id']);limit_action('market-submit-ip',10,3600,hash('sha256',(string)($request->server['REMOTE_ADDR']??'')));
        $kind=(string)($post['kind']??'');$name=(string)($post['package_name']??'');$title=trim((string)($post['title']??''));$version=trim((string)($post['version']??''));$summary=trim((string)($post['summary']??''));$upload=$files['package']??null;
        if(!in_array($kind,['plugin','theme'],true)||!preg_match('/^[a-z][a-z0-9_-]{1,31}$/',$name)||!preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/',$version)||text_length($title)<2||text_length($title)>100||text_length($summary)>500||!is_array($upload)||($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||($upload['size']??0)>5242880||!is_uploaded_file($upload['tmp_name'])||strtolower(pathinfo((string)$upload['name'],PATHINFO_EXTENSION))!=='zip')fail(400,'提交信息无效，ZIP 文件上限为 5 MiB');
         if((int)h('SELECT COUNT(*) FROM market_submissions WHERE user_id=? AND status="pending"',[$user['id']])->fetchColumn()>=10) fail(429,'待审核提交数量已达上限');
          $dir=__DIR__.'/../market-packages';if(!is_dir($dir)&&!mkdir($dir,0750,true))fail(500,'市场存储目录不可写');$stored=bin2hex(random_bytes(24)).'.zip';$target=$dir.'/'.$stored;if(!move_uploaded_file($upload['tmp_name'],$target))fail(500,'无法保存扩展包');try{$tmp=LITEBBS_ROOT.'/cache/inspect-'.bin2hex(random_bytes(8));try{$root=market_unpack($target,$tmp);$metadata=extension_market_manifest($root,$kind,$name);}finally{remove_tree($tmp);}if((string)$metadata['version']!==$version)throw new RuntimeException('提交版本必须与清单一致');$hash=hash_file('sha256',$target);$db=db();$db->beginTransaction();h('INSERT INTO market_submissions(user_id,kind,package_name,title,version,summary,manifest_json,package_file,sha256,status,created_at) VALUES(?,?,?,?,?,?,?,?,?,"pending",UTC_TIMESTAMP(6))',[$user['id'],$kind,$name,$title,$version,$summary,$metadata['manifest_json'],$stored,$hash]);$id=(int)$db->lastInsertId();audit('market.submitted','market',$id,['kind'=>$kind,'name'=>$name,'version'=>$version]);$db->commit();}catch(Throwable $e){if(isset($db)&&$db instanceof PDO&&$db->inTransaction())$db->rollBack();@unlink($target);error_log('market submission failed: '.$e->getMessage());fail(400,'扩展包无效，请检查后重试');}redirect('/market/submit');
    }
    $rows=h('SELECT kind,title,version,status,review_note,created_at FROM market_submissions WHERE user_id=? ORDER BY id DESC LIMIT 50',[$user['id']])->fetchAll();
    $fields='<label>类型<select name="kind"><option value="plugin">插件</option><option value="theme">主题</option></select></label><label>作品 ID<input name="package_name" pattern="[a-z][a-z0-9_-]{1,31}" required></label><label>显示名称<input name="title" maxlength="100" required></label><label>版本（x.y.z）<input name="version" pattern="[0-9]+\\.[0-9]+\\.[0-9]+" required></label><label>简介<input name="summary" maxlength="500"></label><label>ZIP 包<input type="file" name="package" accept=".zip" required></label>';
    $body='<section class="market-submit"><a class="market-back" href="/market">← 返回开发者</a><h1>发布作品</h1><p>提交插件或主题后，管理员会进行审核。审核通过后会显示在开发者页面。ZIP 文件上限为 5 MiB，作品代码会以 PHP 进程权限运行，请只提交自己审查过的代码。</p><form class="form" method="post" enctype="multipart/form-data" action="/market/submit"><input type="hidden" name="csrf" value="'.e(csrf()).'">'.$fields.'<button class="primary">提交审核</button></form><h2>我的提交</h2>';
    if (!$rows) $body .= '<p class="admin-intro">你还没有提交过作品。</p>';
     foreach ($rows as $r) { $status = ['pending'=>'审核中','approved'=>'已通过','rejected'=>'已拒绝','revoked'=>'已撤销'][$r['status']] ?? $r['status']; $body .= '<p class="market-submission">'.e($r['title']).' · '.e($r['version']).' · '.e($status).($r['review_note'] !== '' ? ' · '.e($r['review_note']) : '').'</p>'; }
    page('发布作品',$body.'</section>');
}

}

function market_package_hash_valid(string $file, string $expectedHash): bool {
    $modified=@filemtime($file);$size=@filesize($file);
    if($modified===false||$size===false||!preg_match('/^[a-f0-9]{64}$/i',$expectedHash))return false;
    $key='market-package-hash:v1:'.strtolower($expectedHash).':'.$modified.':'.$size;
    $result=cached($key,300,static function()use($file,$expectedHash):array{$hash=hash_file('sha256',$file);return [$hash!==false&&hash_equals(strtolower($expectedHash),strtolower($hash))];});
    return !empty($result[0]);
}
function market_signing_key(): string {
    static $key = null;
    if ($key !== null) return $key;
    $config = load_config();
    if (!empty($config['market_signing_key'])) return $key = (string)$config['market_signing_key'];
    $legacy = (string)h('SELECT setting_value FROM settings WHERE setting_key="market_signing_key"')->fetchColumn();
    if ($legacy === '') return $key = '';
    $config['market_signing_key'] = $legacy;
    write_config($config);
    h('DELETE FROM settings WHERE setting_key="market_signing_key"');
    return $key = $legacy;
}
function market_unpack(string $archive,string $out):string{
    if(!class_exists('ZipArchive'))throw new RuntimeException('启用 PHP zip 扩展后才能处理扩展包');$z=new ZipArchive();if($z->open($archive)!==true)throw new RuntimeException('ZIP 包不可读');if($z->numFiles<1||$z->numFiles>200){$z->close();throw new RuntimeException('ZIP 文件数量超限');}$entries=[];$total=0;
    for($i=0;$i<$z->numFiles;$i++){$s=$z->statIndex($i);$path=(string)($s['name']??'');$size=(int)($s['size']??0);$directory=str_ends_with($path,'/');$normalized=$directory?rtrim($path,'/'):$path;$parts=explode('/',$normalized);$opsys=0;$attrs=0;$z->getExternalAttributesIndex($i,$opsys,$attrs);$unixMode=($attrs>>16)&0170000;$type=$unixMode&0170000;$total+=$size;if($normalized===''||strpos($path,'\\')!==false||preg_match('~(^/|^[A-Za-z]:|(^|/)\.\.?(/|$)|//)~',$path)||count($parts)>16||isset($entries[$normalized])||$size>2097152||$total>10485760||($opsys===ZipArchive::OPSYS_UNIX&&$type!==0&&$type!==0100000&&$type!==0040000)){$z->close();throw new RuntimeException('ZIP 含重复路径、特殊文件、路径穿越或超出解压限额');}$entries[$normalized]=['directory'=>$directory,'size'=>$size,'index'=>$i];}
    foreach($entries as $path=>$entry){$parts=explode('/',$path);for($i=1;$i<count($parts);$i++){$parent=implode('/',array_slice($parts,0,$i));if(isset($entries[$parent])&&!$entries[$parent]['directory']){$z->close();throw new RuntimeException('ZIP 文件与目录路径冲突');}}if(!$entry['directory'])foreach($entries as $other=>$candidate)if($candidate['directory']&&str_starts_with($other,$path.'/')){$z->close();throw new RuntimeException('ZIP 文件与目录路径冲突');}}
    if(!mkdir($out,0700,true)){$z->close();throw new RuntimeException('临时目录创建失败');}foreach($entries as $path=>$entry){if($entry['directory'])continue;$parent=dirname($out.'/'.$path);if(!is_dir($parent)&&!mkdir($parent,0700,true)){$z->close();throw new RuntimeException('无法创建包目录');}$stat=$z->statIndex($entry['index']);$stream=$z->getStream($stat['name']);if(!$stream){$z->close();throw new RuntimeException('ZIP 文件项无法读取');}$data=stream_get_contents($stream,2097153);fclose($stream);if($data===false||strlen($data)!==$entry['size']){$z->close();throw new RuntimeException('ZIP 文件项大小不一致');}if(file_put_contents($out.'/'.$path,$data,LOCK_EX)===false){$z->close();throw new RuntimeException('无法写入扩展文件');}}$z->close();$children=array_values(array_diff(scandir($out)?:[],['.','..']));return count($children)===1&&is_dir($out.'/'.$children[0])?$out.'/'.$children[0]:$out;
}

}

namespace {
function avatar_response(\LiteBBS\Framework\Request $request, int $userId): \LiteBBS\Framework\Response {
    $avatar=h('SELECT avatar_path FROM users WHERE id=? AND status="active"',[$userId])->fetchColumn();$file=$avatar?LITEBBS_ROOT.'/uploads/avatars/'.basename((string)$avatar):'';if(!$file||!is_file($file))fail(404,'头像不存在');
    $version=(string)($request->query['v']??'');$versioned=$version!==''&&hash_equals((string)$avatar,$version);$type=(new finfo(FILEINFO_MIME_TYPE))->file($file)?:'image/png';
    $response=(new \LiteBBS\Framework\Response())->header('Content-Type',$type)->header('Content-Length',(string)filesize($file))->header('X-Content-Type-Options','nosniff')->header('Cache-Control',$versioned?'public, max-age=86400, immutable':'no-cache');
    if(getenv('LITEBBS_X_ACCEL_REDIRECT')==='1')return $response->header('X-Accel-Redirect','/__litebbs-uploads/avatars/'.rawurlencode(basename((string)$avatar)));
    return $response->stream(static function()use($file):void{readfile($file);});
}
function market_package_response(\LiteBBS\Framework\Request $request, int $submissionId): \LiteBBS\Framework\Response {
    $item=h('SELECT package_file,sha256,package_name FROM market_submissions WHERE id=? AND status="approved"',[$submissionId])->fetch();if(!$item)fail(404,'审核通过的扩展不存在');
    if(!preg_match('/^[a-f0-9]{48}\.zip$/',(string)$item['package_file']))fail(404,'扩展包不存在');$file=__DIR__.'/../market-packages/'.$item['package_file'];if(!is_file($file)||!market_package_hash_valid($file,(string)$item['sha256']))fail(410,'扩展包校验失败');
    $etag='"'.strtolower((string)$item['sha256']).'"';$response=(new \LiteBBS\Framework\Response())->header('Cache-Control','private, no-store, no-cache, must-revalidate')->header('ETag',$etag)->header('X-Content-Type-Options','nosniff');
    if(hash_equals($etag,(string)($request->server['HTTP_IF_NONE_MATCH']??''))){$response->status=304;return $response->header('Content-Length','0');}
    $response->header('Content-Type','application/zip')->header('Content-Disposition','attachment; filename="'.basename((string)$item['package_name']).'.zip"')->header('Content-Length',(string)filesize($file));
    if(getenv('LITEBBS_X_ACCEL_REDIRECT')==='1')return $response->header('X-Accel-Redirect','/__litebbs-market-packages/'.rawurlencode((string)$item['package_file']));
    return $response->stream(static function()use($file):void{readfile($file);});
}
}

namespace {
// ===== messages.php =====

final class MemberNavigation
{
    public static function labels(array $plugins): array
    {
        $tabs = ['overview'=>'概览','profile'=>'个人资料','security'=>'账户安全','notifications'=>'通知','messages'=>'私信','bookmarks'=>'收藏','blocks'=>'屏蔽用户'];
        foreach (theme_extension_member_tabs() as $id=>$label) $tabs[$id] = $label;
        foreach ($plugins as $entry) $tabs[$entry['tab']->id] = $entry['tab']->label;
        return $tabs;
    }

    public static function find(array $entries, string $id): ?array
    {
        foreach ($entries as $entry) if ($entry['tab']->id === $id) return $entry;
        return null;
    }

    public static function renderTab(array $entry, string $kind, array $user): string
    {
        $context = new PluginPreloadContext($entry['plugin'], $kind.'-tab', ['user'=>$user]);
        $html = extension_item_callback($entry['plugin'], $kind.' tab renderer', $entry['tab']->renderer,
            [['user'=>$user, 'viewer'=>$user, 'tab'=>$entry['tab']->id], $context]);
        return is_string($html) && strlen($html) <= 1048576 ? $html : '';
    }

    public static function start(string $activeTab, array $user, array $tabs, ?array &$models = null): string
    {
        $html = '<section class="member-center"><header class="member-hero"><span class="member-avatar">'.e(text_slice($user['username'], 0, 1)).'</span><div><p class="eyebrow">ACCOUNT CENTER</p><h1>'.e($user['username']).'</h1><p>'.e($user['email'] ?? '').' · 积分 '.(int)($user['points'] ?? 0).'</p></div><a href="/u/'.rawurlencode($user['username']).'">公开资料</a></header><nav class="member-tabs" aria-label="会员中心">';
        foreach ($tabs as $key=>$label) {
            $href = $key === 'messages' ? '/messages' : '/me?tab='.rawurlencode($key);
            $active = $activeTab === $key;
            if ($models !== null) $models[] = ['id'=>$key,'label'=>$label,'href'=>$href,'active'=>$active];
            $html .= '<a href="'.$href.'"'.($active ? ' aria-current="page"' : '').'>'.e($label).'</a>';
        }
        return $html.'</nav><div class="member-panel">';
    }
}

function member_center_start(string $activeTab, array $user): string
{
    return MemberNavigation::start($activeTab, $user, MemberNavigation::labels(extension_profile_tabs()));
}

final class PrivateMessageList
{
    public static function participant(string $name): array
    {
        $encoded = rawurlencode($name);
        return ['participant'=>['username'=>$name,'profile_href'=>'/u/'.$encoded], 'href'=>'/messages?to='.$encoded];
    }

    public static function recent(int $viewer, ?int $peer = null): array
    {
        // Preserve the per-direction ID windows before sorting the selected messages by timestamp.
        $thread = $peer !== null;
        if ($thread) {
            $sql = 'SELECT id FROM private_messages WHERE sender_id=? AND recipient_id=? ORDER BY id DESC LIMIT 100';
            $sent = h($sql, [$viewer, $peer])->fetchAll(PDO::FETCH_COLUMN);
            $received = h($sql, [$peer, $viewer])->fetchAll(PDO::FETCH_COLUMN);
        } else {
            $sent = h('SELECT id FROM private_messages WHERE sender_id=? ORDER BY id DESC LIMIT 100', [$viewer])->fetchAll(PDO::FETCH_COLUMN);
            $received = h('SELECT id FROM private_messages WHERE recipient_id=? ORDER BY id DESC LIMIT 100', [$viewer])->fetchAll(PDO::FETCH_COLUMN);
        }
        if (!$sent && !$received) return [];
        $ids = array_map('intval', array_merge($sent, $received));
        if ($thread) {
            rsort($ids);
            $ids = array_slice($ids, 0, 100);
        }
        $sql = 'SELECT m.id message_id,m.sender_id,m.recipient_id,m.body,m.created_at,s.username sender_name'
            .($thread ? '' : ',m.read_at,r.username recipient_name')
            .' FROM private_messages m JOIN users s ON s.id=m.sender_id'
            .($thread ? '' : ' JOIN users r ON r.id=m.recipient_id')
            .' WHERE m.id IN ('.implode(',', $ids).') ORDER BY m.created_at DESC,m.id DESC LIMIT 100';
        return h($sql)->fetchAll();
    }
}

function handle_messages(\LiteBBS\Framework\Request $request): void
{
    require_once __DIR__.'/../scripts/runtime-account.php';
    LiteBBSAccountController::messages($request);
}

}

namespace {
// ===== plugin-topic.php =====
function handle_topic_create(\LiteBBS\Framework\Request $request): void
{
    require_once __DIR__.'/../scripts/runtime-publishing.php';
    LiteBBSPublishingController::create($request);
}

}

namespace {
// ===== post-edit.php =====
function handle_post_edit(\LiteBBS\Framework\Request $request): void
{
    require_once __DIR__.'/../scripts/runtime-publishing.php';
    LiteBBSPublishingController::edit($request);
}

}

namespace {
// ===== read-pages.php =====

/**
 * Server-rendered relative time label. Mirrors the client-side formatting the
 * aurora theme used to apply after paint, so timestamps keep a stable width on
 * first paint instead of shifting the meta row when JS replaces the text.
 * Topic timestamps are stored in UTC.
 */
function relative_time_label(string $utcDateTime): string
{
    $stamp = substr($utcDateTime, 0, 19);
    $time = strtotime($stamp.' UTC');
    if ($time === false) $time = strtotime($stamp);
    $elapsed = max(0, time() - $time);
    $minutes = (int)floor($elapsed / 60);
    if ($minutes < 1) return '刚刚';
    if ($minutes < 60) return $minutes.' 分钟前';
    if ($minutes < 1440) return ((int)floor($minutes / 60)).' 小时前';
    return ((int)floor($minutes / 1440)).' 天前';
}

/**
 * Renders one feed row. Shared by the home and category feeds so both surfaces
 * keep identical markup; only the category label differs between them.
 */
function topic_feed_item_html(array $topic, ?array $viewer, string $context, bool $withCategory): string
{
    $created = (string)$topic['created_at'];
    $replied = (string)$topic['reply_created_at'];
    $item = new TopicListItem($topic, $viewer, $context);
    $topicHref = topic_url($topic);
    $participants = '';
    if (!empty($topic['participants']) && theme_manifest_capability('feed_participants')) {
        $avatars = '';
        foreach (array_slice($topic['participants'], 0, 10) as $participant) {
            $tone = ((int)$participant['id'] % 8) + 1;
            $avatars .= '<span class="topic-participant tone-'.$tone.'" title="'.e((string)$participant['username']).'">'.e(text_slice((string)$participant['username'], 0, 1)).'</span>';
        }
        if (count($topic['participants']) > 10) $avatars .= '<span class="topic-participant-more" title="更多参与者">…</span>';
        $participants = '<div class="topic-participants" aria-hidden="true">'.$avatars.'</div>';
    }
    return '<article class="topic topic-feed-item'.($topic['is_pinned'] ? ' is-pinned' : '').'" data-topic-id="'.(int)$topic['id'].'">'
        .'<span class="topic-avatar" aria-hidden="true">'.e(text_slice($topic['username'], 0, 1)).'</span>'
        .'<div class="topic-feed-main"><h2><a href="'.e($topicHref).'">'.e($topic['title']).'</a>'.extension_topic_title_suffix($item).'</h2>'
        .'<div class="topic-feed-meta">'
        .($withCategory ? '<a class="topic-category" href="'.e(category_url(['id'=>(int)$topic['category_id'],'slug'=>(string)($topic['category_slug'] ?? '')])).'">'.e($topic['category']).'</a>' : '')
        .($topic['is_pinned'] ? '<span class="topic-pinned">置顶</span>' : '')
        .'<a class="topic-author" href="'.e(user_url((string)$topic['username'])).'">'.e($topic['username']).'</a>'
        .'<span class="topic-views" aria-label="'.(int)$topic['view_count'].' 次浏览"><i aria-hidden="true"></i>'.(int)$topic['view_count'].'</span>'
        .'<time class="topic-created aurora-time-ready" datetime="'.e(str_replace(' ', 'T', substr($created, 0, 19))).'" title="'.e(substr($created, 0, 16)).'">'.e(relative_time_label($created)).'</time>'
        .((int)$topic['reply_count'] > 0
            ? '<a class="topic-reply-author" href="'.e(user_url((string)$topic['reply_username'])).'">'.e((string)$topic['reply_username']).'</a><span class="topic-activity">回复</span><time class="topic-replied aurora-time-ready" datetime="'.e(str_replace(' ', 'T', substr($replied, 0, 19))).'" title="'.e(substr($replied, 0, 16)).'">'.e(relative_time_label($replied)).'</time>'
            : '')
        .extension_topic_list_columns($item).$participants.'</div></div><a class="topic-replies" href="'.e($topicHref).'#replies" aria-label="'.(int)$topic['reply_count'].' 条回复"><strong>'.(int)$topic['reply_count'].'</strong><span>回复</span></a></article>';
}




function handle_read_pages(\LiteBBS\Framework\Request $request): void
{
    require_once __DIR__.'/../scripts/runtime-discussion.php';
    LiteBBSDiscussionController::read($request);
}

}

namespace {
// ===== reply-handler.php =====
function handle_topic_reply(\LiteBBS\Framework\Request $request, int $topicId): never
{
    require_once __DIR__.'/../scripts/runtime-publishing.php';
    LiteBBSPublishingController::reply($request, $topicId);
}

}

namespace {
// ===== application-routes.php =====
function register_application_routes(\LiteBBS\Framework\Router $router): void
{
    $handler = static function (string $file, string $function): callable {
        return new \LiteBBS\Application\LegacyActionController($file, $function);
    };

    $account = $handler('account-routes.php', 'handle_account_routes');
    $router->add(['GET', 'POST'], '~^/new$~', $handler('plugin-topic.php', 'handle_topic_create'));
    $router->add(['GET', 'POST'], '~^/(?:login|register|me|u/[^/]+(?:/tab-[a-z][a-z0-9_-]{0,63}-(?:[2-9]|[1-9][0-9]+))?)$~', $account);
    $router->add('POST', '~^/logout$~', $account);
    $router->add('GET', '~^/search$~', $account);
    $market = $handler('market.php', 'handle_market');
    $backend = $handler('admin.php', 'handle_backend_routes');
    $router->add(['GET', 'POST'], '~^/admin(?:/(?:categories|market|extensions|themes|plugins|scanner|users|users/edit|settings|content|reports|audit))?$~', $backend);
    $router->add('POST', '~^/admin/extension-share$~', $backend);
    $router->add('GET', '~^/extension-download/(?P<token>[a-f0-9]{48})$~', static function (\LiteBBS\Framework\Request $request, \LiteBBS\Framework\Container $container, array $params): \LiteBBS\Framework\Response {
        return \ExtensionShareService::downloadResponse((string)$params['token']);
    });
    $router->add('GET', '~^/extension-draft/(?P<token>[a-f0-9]{48})$~', static function (\LiteBBS\Framework\Request $request, \LiteBBS\Framework\Container $container, array $params): \LiteBBS\Framework\Response {
        return \ExtensionShareService::draftResponse((string)$params['token']);
    });
    $router->add('GET', '~^/market(?:/index\.json)?$~', $market);
    $router->add(['GET', 'POST'], '~^/market/submit$~', $market);
    $router->add('GET', '~^/market/package/(?P<submissionId>[0-9]+)$~', static function (\LiteBBS\Framework\Request $request, \LiteBBS\Framework\Container $container, array $params): \LiteBBS\Framework\Response {
        return market_package_response($request, (int)$params['submissionId']);
    });

    $router->add(['GET', 'POST'], '~^/messages$~', $handler('messages.php', 'handle_messages'));
    $community = $handler('community.php', 'handle_community_routes');
    $router->add('POST', '~^/avatar/upload$~', $community);
    $router->add('GET', '~^/avatar/(?P<userId>[0-9]+)$~', static function (\LiteBBS\Framework\Request $request, \LiteBBS\Framework\Container $container, array $params): \LiteBBS\Framework\Response {
        return avatar_response($request, (int)$params['userId']);
    });
    $router->add('POST', '~^/(?:topic/[0-9]+/(?:bookmark|subscribe)|post/[0-9]+/(?:like|delete)|report|user/[0-9]+/(?:block|unblock))$~', $community);
    $router->add(['GET', 'POST'], '~^/p/[0-9]+/edit$~', $handler('post-edit.php', 'handle_post_edit'));
    $router->add('GET', '~^/(?:t/[0-9]+|c/[0-9]+|topic-[0-9]+(?:-[0-9]+)?|category-[0-9]+(?:-[0-9]+)?)$~', $handler('read-pages.php', 'handle_read_pages'));
}

}

namespace LiteBBS\Application {
final class FeedPage
{
    public readonly int $number;
    public readonly string $cursor;
    private readonly ?array $boundary;
    private readonly string $surface;

    public function __construct(array $query, int $page, private int $size, private ?int $category = null)
    {
        $this->surface = $category === null ? 'home' : 'category';
        if (isset($query['page']) && ($category !== null || $page === 1)) {
            $value = $query['page'];
            if (!is_string($value) || !preg_match('~^[1-9][0-9]{0,6}$~', $value) || count($query) !== 1) \fail(400, '分页参数无效');
            \redirect($value === '1' ? $this->firstUrl() : $this->prefix().'-'.$value, 301);
        }
        $token = $query['after'] ?? null;
        if ($token !== null) {
            if (!is_string($token) || count($query) !== 1 || $page > 1) \fail(400, '分页参数无效');
        } elseif ($page > 1) {
            $count = \cached_topic_count('pagination', $category);
            if ($page > NumericPageCursor::pageCount($count, $size)) \fail(404, '页面不存在');
            $token = NumericPageCursor::feed($page, $size, $category, $count);
            if ($token === '') \fail(404, '页面不存在');
        }
        $this->cursor = $token ?? '';
        try {
            $this->boundary = $token === null ? null : FeedCursor::decode($token);
        } catch (\InvalidArgumentException) {
            if ($category === null) \fail(400, '分页游标无效');
            \fail(404, '页面不存在');
        }
        $this->number = $page > 1 ? $page : ($this->boundary['n'] ?? 1);
    }

    private function firstUrl(): string { return $this->category === null ? '/' : '/c/'.$this->category; }
    private function prefix(): string { return $this->category === null ? '/forum' : '/category-'.$this->category; }

    public function load(?array $viewer, bool $cachePage, array $versions, bool $numbered): array
    {
        $context = new \ReadSelection($this->surface, $this->size + 1, $this->category, $this->boundary, isset($viewer['id']) ? (int)$viewer['id'] : null);
        $selection = $this->number > 1 ? null : \extension_select_ids($context);
        $policies = \extension_candidate_plugins('policies', 'category.view');
        $load = fn(): array => \read_feed_rows($this->boundary, $this->size, $this->category, $selection, $viewer);
        if (!$cachePage && $this->boundary === null && $selection === null && !$policies) {
            $generation = $this->category === null ? 'home-feed' : 'category-feed:'.$this->category;
            $prefix = $this->surface.':v8:'.$this->size.':'.($this->category === null ? '' : $this->category.':');
            $key = $prefix.hash('sha256', $this->cursor).':'.$versions[$generation].':'.$versions['categories'].':'.$versions['extension-read-pages'];
            $rows = \cached($key, 120, $load);
        } else {
            $rows = $load();
        }
        $more = count($rows) > $this->size;
        if ($more) array_pop($rows);
        if ($more && $numbered && $selection === null) NumericPageCursor::rememberNext($this->category, $this->number, $this->size, end($rows));
        return [\extension_transform_rows($context, $rows), $more, $selection === null];
    }

    public function pagination(bool $more, bool $standard): string
    {
        $first = $this->firstUrl();
        $prefix = $this->prefix();
        $count = $standard ? \feed_pagination_count($this->number, $more, $this->size, $this->category) : null;
        $pagination = ['context'=>$this->surface, 'page_size'=>$this->size, 'first_url'=>$first, 'current_page'=>$this->number,
            'has_more'=>$more, 'next_url'=>$more ? $prefix.'-'.($this->number + 1) : ''];
        $pagination += Pagination::forView($this->number, $count, $this->size, $first, $prefix);
        return \theme_render_standard('pagination', ['pagination'=>$pagination], static fn(array $view): string => \template_pagination_fallback($view['pagination']));
    }
}

final class FeedCursor
{
    /** @return array{p: int, d: string, i: int, n: int} */
    public static function decode(mixed $value): array
    {
        if (!is_string($value) || strlen($value) > 256) {
            throw new \InvalidArgumentException('Invalid feed cursor.');
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        $data = is_string($decoded) ? json_decode($decoded, true) : null;
        if (!is_array($data) || !in_array($data['p'] ?? null, [0, 1], true)
            || !is_string($data['d'] ?? null)
            || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?$/D', $data['d'])
            || !is_int($data['i'] ?? null) || $data['i'] < 1) {
            throw new \InvalidArgumentException('Invalid feed cursor.');
        }

        $page = $data['n'] ?? 2;
        if (!is_int($page) || $page < 2 || $page > 1000000) {
            throw new \InvalidArgumentException('Invalid feed cursor.');
        }

        return ['p' => $data['p'], 'd' => $data['d'], 'i' => $data['i'], 'n' => $page];
    }

    public static function fromTopic(array $topic, int $page = 2): string
    {
        $data = json_encode([
            'p' => (int)$topic['is_pinned'],
            'd' => (string)$topic['last_post_at'],
            'i' => (int)$topic['id'],
            'n' => max(2, $page),
        ], JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}

}

namespace LiteBBS\Application {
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
    // Numbered routes are compatibility URLs. The page count is derived from
    // content; the bound exists so an arbitrary path cannot request an
    // unbounded keyset reconstruction.
    public static function pageCount(int $itemCount, int $pageSize): int
    {
        return max(1, (int)ceil(max(0, $itemCount) / max(1, $pageSize)));
    }

    private static function boundaryOffset(int $page, int $pageSize): int
    {
        if ($page < 1) \fail(404, '页面不存在');
        return ($page - 1) * max(1, min(100, $pageSize)) - 1;
    }

    public static function feed(int $page, int $pageSize, ?int $categoryId = null, ?int $itemCount = null): string
    {
        if ($page < 2) return '';
        $offset = self::boundaryOffset($page, $pageSize);
        $scope = $categoryId === null ? 'home' : 'category:'.$categoryId;
        $versions = $categoryId === null
            ? \cache_versions(['topics', 'categories', 'home-feed'])
            : \cache_versions(['categories', 'category-topics:'.$categoryId, 'category-feed:'.$categoryId]);
        ksort($versions);
        $cacheKey = 'numeric-page:v4:'.$scope.':'.$pageSize.':'.$page.':'.implode(':', $versions);
        $cached = \page_cache_read($cacheKey, 120);
        if ($cached !== null) return (string)($cached[0] ?? '');
        try {
            // Callers pass the content-derived item count, which bounds the walk
            // to a valid page; the second row confirms that the page still exists.
            // Visibility must not be filtered through a categories join: any join makes
            // MariaDB abandon the ordered index scan and filesort the whole feed. An IN
            // list of visible ids keeps a single ordered range scan that stops at the offset.
            $args = [];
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
        $scope = $categoryId === null ? 'home' : 'category:'.$categoryId;
        $versions = $categoryId === null
            ? \cache_versions(['topics', 'categories', 'home-feed'])
            : \cache_versions(['categories', 'category-topics:'.$categoryId, 'category-feed:'.$categoryId]);
        ksort($versions);
        $cacheKey = 'numeric-page:v4:'.$scope.':'.$pageSize.':'.($page + 1).':'.implode(':', $versions);
        \page_cache_write($cacheKey, [FeedCursor::fromTopic($lastTopic, $page + 1)], 120);
    }

    public static function rememberTopicNext(int $topicId, int $page, int $pageSize, int $lastPostId): void
    {
        if ($lastPostId < 1) return;
        \cached('numeric-topic-page:v1:'.$topicId.':'.$pageSize.':'.($page + 1).':'. \cache_version('topic:'.$topicId), 300, static fn(): array => [$lastPostId]);
    }

    public static function topicAfter(int $topicId, int $page, int $pageSize, ?int $itemCount = null): int
    {
        if ($page < 2) return 0;
        $offset = self::boundaryOffset($page, $pageSize);
        $version = \cache_version('topic:'.$topicId);
        $tailStart = $itemCount === null ? null : $itemCount - 2 - $offset;
        $useTail = $tailStart !== null && $tailStart >= 0 && $tailStart < $offset + 1;
        $cached = \cached('numeric-topic-page:v1:'.$topicId.':'.$pageSize.':'.$page.':'.$version, 300, static function () use ($topicId, $offset, $tailStart, $useTail): array {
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

}

namespace LiteBBS\Application {

/** A compiled permalink template: a URL generator plus a request-path matcher. */
final class PermalinkRule {
    public string $kind;
    public string $template;
    public string $regex;
    /** @var list<string> Ordered tags present in the template. */
    public array $tags;
    public function __construct(string $kind, string $template, string $regex, array $tags) {
        $this->kind = $kind;
        $this->template = $template;
        $this->regex = $regex;
        $this->tags = $tags;
    }
}

/**
 * Configurable permalink engine (WordPress-style structures, native design).
 *
 * Caching contract: every read goes through \cached(), whose request-level memo
 * lives in request_cache_state() and is cleared by reset_request_scoped_cache().
 * This class therefore holds NO static state of its own, so long-lived PHP-FPM
 * workers never leak structures across requests, memory stays flat, and warm
 * cache hits run zero SQL. Compilation is pure CPU (preg_quote + concat) and is
 * only paid for non-default structures during request-path matching.
 */
final class Permalink {
    // Default structures reproduce the existing hard-coded URLs byte-for-byte.
    private const DEFAULTS = [
        'topic'     => '/t/%post_id%',
        'category'  => '/c/%category_id%',
        'user'      => '/u/%author%',
        'home'      => '/forum-%page%',
        'post_edit' => '/p/%post_id%/edit',
    ];

    // Named captures used when matching a request path. Identifiers/pages stay
    // strict numeric; slug/author match a single non-slash segment so encoded or
    // non-ASCII values still resolve.
    private const MATCHERS = [
        'post_id'     => '(?P<post_id>[1-9][0-9]*)',
        'category_id' => '(?P<category_id>[1-9][0-9]*)',
        'page'        => '(?P<page>[1-9][0-9]*)',
        'postname'    => '(?P<postname>[^/]+)',
        'category'    => '(?P<category>[^/]+)',
        'author'      => '(?P<author>[^/]+)',
        'year'        => '(?P<year>[0-9]{4})',
        'monthnum'    => '(?P<monthnum>(?:0[1-9]|1[0-2]))',
        'day'         => '(?P<day>(?:0[1-9]|[12][0-9]|3[01]))',
        'hour'        => '(?P<hour>(?:[01][0-9]|2[0-3]))',
        'minute'      => '(?P<minute>[0-5][0-9])',
        'second'      => '(?P<second>[0-5][0-9])',
    ];

    // Tags that can uniquely locate a resource when matching a path.
    private const IDENTIFIERS = [
        'topic'     => ['post_id', 'postname'],
        'category'  => ['category_id', 'category'],
        'user'      => ['author'],
        'home'      => ['page'],
        'post_edit' => ['post_id'],
    ];

    public static function defaults(): array { return self::DEFAULTS; }

    /** @return array<string,string> all structures with settings overrides applied. */
    public static function structures(): array {
        $cached = \cached('permalink:structures:v2:'.\cache_version('permalink'), 300, static function (): array {
            $row = \h('SELECT setting_value FROM settings WHERE setting_key="permalink_structures"')->fetchColumn();
            $overrides = is_string($row) ? (json_decode($row, true) ?: []) : [];
            $structures = self::DEFAULTS;
            foreach ((array)$overrides as $kind => $template) {
                if (isset(self::DEFAULTS[$kind]) && is_string($template) && $template !== '') $structures[$kind] = $template;
            }
            return [$structures];
        });
        return (array)($cached[0] ?? self::DEFAULTS);
    }

    public static function structure(string $kind): string {
        $structures = self::structures();
        return $structures[$kind] ?? self::DEFAULTS[$kind] ?? '';
    }

    public static function isDefault(string $kind): bool {
        return self::structure($kind) === (self::DEFAULTS[$kind] ?? '');
    }

    /** Fast path: true when every kind still uses its default structure. */
    public static function allDefault(): bool {
        $structures = self::structures();
        foreach (self::DEFAULTS as $kind => $template) {
            if (($structures[$kind] ?? $template) !== $template) return false;
        }
        return true;
    }

    /** Validate a template. Returns an error message, or null when acceptable. */
    public static function validate(string $kind, string $template): ?string {
        if (!isset(self::DEFAULTS[$kind])) return '未知资源类型';
        if ($template === '' || $template[0] !== '/') return '结构必须以 / 开头';
        if (strlen($template) > 200) return '结构过长';
        if (str_contains($template, '?') || str_contains($template, '#')) return '结构不能包含查询串或锚点';
        if (str_contains($template, '..')) return '结构不能包含目录穿越';
        if (!preg_match_all('/%([a-z_]+)%/', $template, $m)) return '结构必须包含标签';
        $tags = $m[1];
        foreach ($tags as $tag) if (!isset(self::MATCHERS[$tag])) return '不支持的标签 %'.$tag.'%';
        if (count($tags) !== count(array_unique($tags))) return '同一标签不能重复使用';
        $hasIdentifier = false;
        foreach (self::IDENTIFIERS[$kind] as $idTag) if (in_array($idTag, $tags, true)) { $hasIdentifier = true; break; }
        if (!$hasIdentifier) {
            $allowed = implode('、', array_map(static fn(string $t): string => '%'.$t.'%', self::IDENTIFIERS[$kind]));
            return '结构必须包含可唯一定位的标签（'.$allowed.'）';
        }
        return null;
    }

    /** Compile a template into a matcher rule. Throws on invalid templates. */
    public static function compile(string $kind, string $template): PermalinkRule {
        if (($error = self::validate($kind, $template)) !== null) throw new \InvalidArgumentException($error);
        $regex = '';
        $offset = 0;
        preg_match_all('/%([a-z_]+)%/', $template, $m, PREG_OFFSET_CAPTURE);
        $tags = [];
        foreach ($m[0] as $i => $whole) {
            [$text, $pos] = $whole;
            $tag = $m[1][$i][0];
            $regex .= preg_quote(substr($template, $offset, $pos - $offset), '~');
            $regex .= self::MATCHERS[$tag];
            $tags[] = $tag;
            $offset = $pos + strlen($text);
        }
        $regex .= preg_quote(substr($template, $offset), '~');
        return new PermalinkRule($kind, $template, '~^'.$regex.'$~D', $tags);
    }

    /** Build a resource URL. Pure string substitution, never queries. */
    public static function url(string $kind, array $context): string {
        $template = self::structure($kind);
        if ($template === '') return '/';
        return preg_replace_callback('/%([a-z_]+)%/', static function (array $m) use ($context): string {
            $value = $context[$m[1]] ?? '';
            if (is_int($value) || (is_string($value) && $value !== '' && ctype_digit($value))) return (string)$value;
            return rawurlencode((string)$value);
        }, $template) ?? '/';
    }

    /** Match a request path against a kind's structure. Returns params or null. */
    public static function match(string $kind, string $path): ?array {
        $template = self::structure($kind);
        if ($template === '' || $template === (self::DEFAULTS[$kind] ?? '')) return null;
        try { $rule = self::compile($kind, $template); } catch (\InvalidArgumentException) { return null; }
        if (!preg_match($rule->regex, $path, $m)) return null;
        $params = [];
        foreach ($rule->tags as $tag) if (isset($m[$tag]) && $m[$tag] !== '') $params[$tag] = $m[$tag];
        return $params;
    }

    /** Resolve a topic id from matched params (post_id direct, postname via cached slug lookup). */
    public static function resolveTopicId(array $params): int {
        if (!empty($params['post_id'])) return (int)$params['post_id'];
        // Path segments arrive percent-encoded; the slug column stores raw
        // values, so decode before the lookup and before hashing the cache key
        // so encoded/raw variants share one cache entry.
        $slug = rawurldecode((string)($params['postname'] ?? ''));
        if ($slug === '') return 0;
        $cached = \cached('permalink:topic-slug:v1:'.\cache_version('topics').':'.hash('sha256', $slug), 300, static function () use ($slug): array {
            return [(int)(\h('SELECT id FROM topics WHERE slug=? LIMIT 1', [$slug])->fetchColumn() ?: 0)];
        });
        return (int)($cached[0] ?? 0);
    }

    /** Resolve a category id from matched params (category_id direct, slug via cached lookup). */
    public static function resolveCategoryId(array $params): int {
        if (!empty($params['category_id'])) return (int)$params['category_id'];
        $slug = rawurldecode((string)($params['category'] ?? ''));
        if ($slug === '') return 0;
        $cached = \cached('permalink:category-slug:v1:'.\cache_version('categories').':'.hash('sha256', $slug), 300, static function () use ($slug): array {
            return [(int)(\h('SELECT id FROM categories WHERE slug=? LIMIT 1', [$slug])->fetchColumn() ?: 0)];
        });
        return (int)($cached[0] ?? 0);
    }
}

}

namespace {

/** Build a topic URL. Default structure needs only the id (no extra fields). */
function topic_url(array $topic): string {
    $id = (int)($topic['id'] ?? $topic['topic_id'] ?? 0);
    if (\LiteBBS\Application\Permalink::isDefault('topic')) return '/t/'.$id;
    $context = [
        'post_id'     => $id,
        'postname'    => (string)($topic['slug'] ?? ''),
        'category'    => (string)($topic['category_slug'] ?? ''),
        'category_id' => (int)($topic['category_id'] ?? 0),
        'author'      => (string)($topic['author'] ?? $topic['username'] ?? ''),
    ];
    if (!empty($topic['created_at'])) {
        $ts = strtotime((string)$topic['created_at'].' UTC');
        if ($ts) $context += ['year'=>date('Y',$ts),'monthnum'=>date('m',$ts),'day'=>date('d',$ts),'hour'=>date('H',$ts),'minute'=>date('i',$ts),'second'=>date('s',$ts)];
    }
    return \LiteBBS\Application\Permalink::url('topic', $context);
}

/** Build a category URL. Default structure needs only the id. */
function category_url(array $category): string {
    $id = (int)($category['id'] ?? $category['category_id'] ?? 0);
    if (\LiteBBS\Application\Permalink::isDefault('category')) return '/c/'.$id;
    return \LiteBBS\Application\Permalink::url('category', [
        'category_id' => $id,
        'category'    => (string)($category['slug'] ?? $category['category_slug'] ?? ''),
    ]);
}

/** Build a user profile URL from a username. */
function user_url(string $username): string {
    if (\LiteBBS\Application\Permalink::isDefault('user')) return '/u/'.rawurlencode($username);
    return \LiteBBS\Application\Permalink::url('user', ['author' => $username]);
}

/** Build a home feed page URL. Page 1 is always the root, matching current behavior. */
function home_page_url(int $page): string {
    if ($page < 2) return '/';
    if (\LiteBBS\Application\Permalink::isDefault('home')) return '/forum-'.$page;
    return \LiteBBS\Application\Permalink::url('home', ['page' => $page]);
}

/** Build a post edit URL. */
function post_edit_url(int $postId): string {
    if (\LiteBBS\Application\Permalink::isDefault('post_edit')) return '/p/'.$postId.'/edit';
    return \LiteBBS\Application\Permalink::url('post_edit', ['post_id' => $postId]);
}

/**
 * Resolve custom-permalink requests in one place. When every structure is the
 * default this returns immediately, so a stock install is byte-for-byte
 * unchanged. With a custom structure active it (a) 301-redirects the legacy
 * default URL to the new canonical URL, and (b) rewrites a request matching the
 * custom structure to its default internal path so the existing read pipeline
 * renders it unchanged. Redirects are skipped when the target equals the current
 * path, preventing self-redirect loops. Runs only for GET read pages.
 */
function permalink_resolve_custom_request(string &$path): void {
    if (\LiteBBS\Application\Permalink::allDefault()) return;

    if (!\LiteBBS\Application\Permalink::isDefault('topic')) {
        if (preg_match('~^/t/(\d+)$~', $path, $m)) {
            $t = h('SELECT t.id,t.slug,t.created_at,t.category_id,c.slug category_slug,u.username FROM topics t JOIN categories c ON c.id=t.category_id JOIN users u ON u.id=t.user_id WHERE t.id=?', [(int)$m[1]])->fetch();
            if ($t) { $target = topic_url($t); if ($target !== $path) redirect($target, 301); return; }
        } elseif (($p = \LiteBBS\Application\Permalink::match('topic', $path)) !== null) {
            $id = \LiteBBS\Application\Permalink::resolveTopicId($p);
            if ($id > 0) { $path = '/t/'.$id; return; }
        }
    }

    if (!\LiteBBS\Application\Permalink::isDefault('category')) {
        if (preg_match('~^/c/(\d+)$~', $path, $m)) {
            $c = h('SELECT id,slug FROM categories WHERE id=?', [(int)$m[1]])->fetch();
            if ($c) { $target = category_url($c); if ($target !== $path) redirect($target, 301); return; }
        } elseif (($p = \LiteBBS\Application\Permalink::match('category', $path)) !== null) {
            $id = \LiteBBS\Application\Permalink::resolveCategoryId($p);
            if ($id > 0) { $path = '/c/'.$id; return; }
        }
    }

    if (!\LiteBBS\Application\Permalink::isDefault('user')) {
        if (preg_match('~^/u/([^/]+)$~', $path, $m)) {
            $target = user_url(rawurldecode($m[1]));
            if ($target !== $path) redirect($target, 301);
            return;
        }
        if (($p = \LiteBBS\Application\Permalink::match('user', $path)) !== null && !empty($p['author'])) {
            $path = '/u/'.rawurlencode((string)$p['author']);
            return;
        }
    }

    if (!\LiteBBS\Application\Permalink::isDefault('home')) {
        // Page 1 is always the root (/); only page 2+ has a /forum-N path.
        if (preg_match('~^/forum-([2-9]|[1-9][0-9]+)$~', $path, $m)) {
            $target = home_page_url((int)$m[1]);
            if ($target !== $path) redirect($target, 301);
            return;
        }
        if (($p = \LiteBBS\Application\Permalink::match('home', $path)) !== null && !empty($p['page'])) {
            $page = (int)$p['page'];
            if ($page >= 2) { $path = '/forum-'.$page; return; }
        }
    }

    if (!\LiteBBS\Application\Permalink::isDefault('post_edit')) {
        if (preg_match('~^/p/([1-9][0-9]*)/edit$~', $path, $m)) {
            $target = post_edit_url((int)$m[1]);
            if ($target !== $path) redirect($target, 301);
            return;
        }
        if (($p = \LiteBBS\Application\Permalink::match('post_edit', $path)) !== null && !empty($p['post_id'])) {
            $id = (int)$p['post_id'];
            if ($id > 0) { $path = '/p/'.$id.'/edit'; return; }
        }
    }
}

/**
 * Raw path component of the current request URL, before any permalink rewrite.
 * Memoized per request in request_cache_state() — cleared every request by
 * reset_request_scoped_cache() — so it is computed once and cannot leak across
 * PHP-FPM worker requests. This is the public URL path; use it for canonical
 * links, the view.document filter, and HTML-mirror keys (the pre-boot mirror
 * reader derives its key from $_SERVER['REQUEST_URI'], so writes must match).
 */
function request_raw_path(): string
{
    $state =& request_cache_state();
    if (isset($state['@raw-path'])) return (string)$state['@raw-path'];
    $path = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if (!is_string($path) || $path === '') $path = '/';
    return $state['@raw-path'] = $path;
}

/**
 * Request path rewritten to its default internal form (/t/N, /c/N, /u/name,
 * /forum-N, /p/N/edit) so route dispatch, theme surface matching, and nav
 * active-state all see the shapes their regexes are anchored on. Idempotent
 * and cached per request: the entry point and page()/render_core_layout share
 * one resolution. Non-GET/HEAD methods are left untouched so POST form actions
 * keep the exact path they submit to (the router only accepts default shapes,
 * and forms must post to the default action, not the custom canonical URL).
 */
function request_internal_path(): string
{
    $state =& request_cache_state();
    if (isset($state['@internal-path'])) return (string)$state['@internal-path'];
    $path = request_raw_path();
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method === 'GET' || $method === 'HEAD') {
        permalink_resolve_custom_request($path);
    }
    return $state['@internal-path'] = $path;
}

}

namespace LiteBBS\Application {
use PDO;

final class PrivateMessageService
{
    public function __construct(private TransactionManager $transactions, private AuditLogger $audit)
    {
    }

    public function send(int $senderId, int $recipientId, string $body): int
    {
        if ($senderId === $recipientId) \fail(400, '不能给自己发送私信');

        $messageId = $this->transactions->run(function (PDO $db) use ($senderId, $recipientId, $body): int {
            $accounts = \h('SELECT id,status FROM users WHERE id IN (?,?) ORDER BY id FOR UPDATE',
                [min($senderId, $recipientId), max($senderId, $recipientId)])->fetchAll();
            if (count($accounts) !== 2 || array_column($accounts, 'status') !== ['active', 'active']) {
                \fail(404, '发件人或收件人不可用');
            }
            if (\h('SELECT 1 FROM user_blocks WHERE (user_id=? AND blocked_user_id=?) OR (user_id=? AND blocked_user_id=?) LIMIT 1',
                [$senderId, $recipientId, $recipientId, $senderId])->fetchColumn()) {
                \fail(403, '你与该用户之间无法发送私信');
            }
            \h('INSERT INTO private_messages(sender_id,recipient_id,body,created_at) VALUES(?,?,?,UTC_TIMESTAMP(6))', [$senderId, $recipientId, $body]);
            $id = (int)$db->lastInsertId();
            \extension_create_notification($recipientId, $senderId, 'message');
            $this->audit->record('message.sent', 'private_message', $id, ['recipient_id'=>$recipientId]);
            return $id;
        });
        \invalidate_user_cache($recipientId);
        \invalidate_user_cache($senderId);
        return $messageId;
    }
}

}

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

namespace {

/** Current search configuration (driver + Meilisearch endpoint/key/index). */
function search_meili_config(): array
{
    return [
        'driver' => strtolower((string)setting('search_driver', 'sql')),
        'url' => trim((string)setting('search_meili_url', '')),
        'key' => trim((string)setting('search_meili_key', '')),
        'index' => trim((string)setting('search_meili_index', \LiteBBS\Search\MeilisearchProvider::DEFAULT_INDEX)),
    ];
}

function search_provider(): ?\LiteBBS\Search\MeilisearchProvider
{
    return \LiteBBS\Search\MeilisearchProvider::fromSettings();
}

/**
 * Hydrate search hits back into full topic rows, preserving Meilisearch's
 * relevance order. Only public, visible-category rows survive; ids that were
 * deleted or hidden between indexing and querying simply drop out.
 */
function search_topic_rows_by_ids(array $ids): array
{
    $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0))), 0, 200);
    if ($ids === []) return [];
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $rows = h('SELECT t.id,t.title,t.reply_count,t.last_post_at,c.id category_id,c.title category,u.username FROM topics t JOIN categories c ON c.id=t.category_id JOIN users u ON u.id=t.user_id WHERE t.status="normal" AND c.is_visible=1 AND t.id IN ('.$marks.')', $ids)->fetchAll();
    $byId = [];
    foreach ($rows as $row) $byId[(int)$row['id']] = $row;
    $ordered = [];
    foreach ($ids as $id) if (isset($byId[$id])) $ordered[] = $byId[$id];
    return $ordered;
}

/**
 * Push the current public state of the given topics into Meilisearch. Rows
 * that are no longer public are removed from the index in the same call so a
 * stale document can never resurface through the search route.
 */
function search_index_topics(array $topicIds): void
{
    $provider = search_provider();
    if ($provider === null) return;
    $topicIds = array_slice(array_values(array_unique(array_filter(array_map('intval', $topicIds), static fn(int $id): bool => $id > 0))), 0, 200);
    if ($topicIds === []) return;
    try {
        $marks = implode(',', array_fill(0, count($topicIds), '?'));
        $rows = h('SELECT t.id,t.title,t.category_id FROM topics t JOIN categories c ON c.id=t.category_id WHERE t.status="normal" AND c.is_visible=1 AND t.id IN ('.$marks.')', $topicIds)->fetchAll();
        $documents = [];
        foreach ($rows as $row) $documents[] = ['id'=>(int)$row['id'],'title'=>(string)$row['title'],'category_id'=>(int)$row['category_id']];
        $present = [];
        foreach ($documents as $document) $present[$document['id']] = true;
        $stale = array_values(array_filter($topicIds, static fn(int $id): bool => !isset($present[$id])));
        if ($documents !== []) $provider->indexTopics($documents);
        if ($stale !== []) $provider->deleteTopics($stale);
    } catch (Throwable $error) {
        search_log_error($error);
    }
}

function search_remove_topics(array $topicIds): void
{
    $provider = search_provider();
    if ($provider === null) return;
    try {
        $provider->deleteTopics($topicIds);
    } catch (Throwable $error) {
        search_log_error($error);
    }
}

function search_log_error(Throwable $error): void
{
    error_log('search: '.$error->getMessage());
}

}
