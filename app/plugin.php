<?php
declare(strict_types=1);

require_once __DIR__.'/version.php';
require_once __DIR__.'/mirror.php';

spl_autoload_register(static function (string $class): void {
    static $runtimeClasses = [
        'pluginbootregistrar' => true,
        'plugincontext' => true,
        'pluginsurfaceregistrar' => true,
        'pluginurlgenerator' => true,
        'corereadrepository' => true,
        'contentdraft' => true,
        'userprofiledraft' => true,
        'postupdatedraft' => true,
        'deleterequest' => true,
        'plugincommandregistrar' => true,
        'pluginpolicyregistrar' => true,
        'postaction' => true,
        'pluginnavigationregistrar' => true,
        'pluginpreloadcontext' => true,
        'postactionprovider' => true,
        'pluginpostviewregistrar' => true,
        'pluginpostactionregistrar' => true,
        'plugintopiclistregistrar' => true,
        'publicprofiletab' => true,
        'publicprofilepagerequest' => true,
        'publicprofilepage' => true,
        'pluginpublicprofileregistrar' => true,
        'profiletab' => true,
        'pluginprofileregistrar' => true,
        'notificationtab' => true,
        'pluginnotificationtabregistrar' => true,
        'notificationview' => true,
        'notificationpresenter' => true,
        'pluginnotificationpresenterregistrar' => true,
        'avatarprovider' => true,
        'pluginavatarregistrar' => true,
        'seocontribution' => true,
        'pluginseoregistrar' => true,
        'pluginauthenticationregistrar' => true,
        'plugincommandpipeline' => true,
        'pluginrouteregistrar' => true,
        'pluginrequestregistrar' => true,
        'pluginslotregistrar' => true,
        'plugineventregistrar' => true,
        'pluginsignalregistrar' => true,
        'pluginpreloadregistrar' => true,
        'pluginassetregistrar' => true,
        'plugincontentregistrar' => true,
        'pluginfilterregistrar' => true,
        'pluginsettings' => true,
        'plugincache' => true,
        'plugindatabase' => true,
        'pluginlogger' => true,
        'extensionassetbundle' => true,
        'pluginadminregistrar' => true,
        'pluginform' => true,
        'pluginforms' => true,
        'plugintaskregistrar' => true,
        'plugintaskcontext' => true,
        'pluginmetrics' => true,
        'pluginuploads' => true,
        'pluginnotifications' => true,
        'pluginsearchregistrar' => true,
        'pluginuserfields' => true,
    ];
    if (!isset($runtimeClasses[strtolower($class)])) return;
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
});


/**
 * Versioned trusted plugin runtime.
 * This is the only supported plugin entry point for web, admin, install, and CLI.
 */

// ===== extensions-security.php =====

function extension_manifest_admin_path(array $manifest, string $id): ?string {
    if (!array_key_exists('admin_path', $manifest)) return null;
    $path = $manifest['admin_path'];
    if (!is_string($path) || !preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $path)) {
        throw new RuntimeException('Invalid plugin admin path.');
    }
    return $path;
}

/** Built-in first path segments that can never be used as a V2 plugin route prefix. */
function extension_reserved_route_prefixes(): array {
    static $reserved = ['admin','plugin','plugin-assets','assets','uploads','install','login','logout','register','me','new','search','market','robots','sitemap','t','c','u','p','avatar','messages','topic','post','report','user'];
    return $reserved;
}

function extension_manifest_public_route_prefix(array $manifest): ?string {
    if (!array_key_exists('public_route_prefix', $manifest)) return null;
    $prefix = (string)$manifest['public_route_prefix'];
    if (!preg_match('/^[a-z][a-z0-9-]{1,63}$/', $prefix) || in_array($prefix, extension_reserved_route_prefixes(), true) || preg_match('~^(?:forum|topic|category)-[0-9]+(?:-[0-9]+)?$~D', $prefix)) throw new RuntimeException('Invalid public plugin route prefix.');
    return $prefix;
}

function extension_validate_directory(string $directory, string $kind, string $name): void {
    if (!in_array($kind, ['plugin', 'theme'], true) || !preg_match('/^[a-z][a-z0-9_-]{1,31}$/', $name) || !is_dir($directory)) {
        throw new RuntimeException('扩展目录或类型无效');
    }

    if ($kind === 'plugin') {
        if (!is_file($directory.'/plugin.json')) throw new RuntimeException('插件必须使用 plugin.json OOP 清单。');
        extension_validate_v2_plugin($directory, $name);
        return;
    }
    // Themes use the runtime validator too, so marketplace and runtime rules cannot drift.
    if (!function_exists('theme_validate_package')) throw new RuntimeException('Theme runtime is unavailable.');
    theme_validate_package($directory, $name);
}

function extension_validate_v2_plugin(string $directory, string $name): void
{
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    LiteBBSExtensionRuntime::extension_validate_v2_plugin($directory, $name);
}

function extension_v2_entry_file(string $directory, string $entry): ?string {
    // Validate the manifest path and its resolved target. A regex alone accepts
    // `src/../...`, which can escape the plugin directory when it is required.
    if (!preg_match('~^src/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+\.php$~', $entry)) return null;
    return extension_secure_runtime_file($directory, $entry);
}

function extension_validate_migration_source(string $source, string $relative, string $prefix): void {
    // Declarative migration guard: only literal SQL arrays reach schema execution.
    // This prevents code from changing schema before the SQL ownership checks run.
    foreach (token_get_all($source) as $token) {
        if (!is_array($token)) {
            if (!in_array($token, ['(', ')', '=', ';', '[', ']', ','], true)) throw new RuntimeException($relative.' 迁移只能返回 SQL 字符串数组');
            continue;
        }
        [$type, $value] = $token;
        if ($type === T_WHITESPACE || $type === T_OPEN_TAG || $type === T_DECLARE || $type === T_RETURN || $type === T_CONSTANT_ENCAPSED_STRING || $type === T_LNUMBER) continue;
        if ($type === T_STRING && $value === 'strict_types') continue;
        throw new RuntimeException($relative.' 迁移只能返回 SQL 字符串数组');
    }
    if (preg_match_all('~["\']([A-Za-z0-9_]+)["\']~', $source, $matches)) foreach ($matches[1] as $identifier) {
        if (str_starts_with($identifier, 'plg_') && !str_starts_with($identifier, $prefix)) throw new RuntimeException($relative.' 引用了其他插件的数据表前缀');
    }
}

function extension_market_manifest(string $directory, string $kind, string $expectedName): array {
    extension_validate_directory($directory, $kind, $expectedName);
    $file=$directory.($kind === 'plugin' ? '/plugin.json' : '/theme.json');
    $manifest=json_decode((string)file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
    $name=(string)($kind === 'plugin' ? ($manifest['id'] ?? '') : ($manifest['name'] ?? ''));
    $version=(string)($manifest['version'] ?? '');
    if ($name !== $expectedName || !preg_match('/^\d+\.\d+\.\d+$/', $version)) throw new RuntimeException('包清单身份或版本无效');
    return ['kind'=>$kind,'name'=>$name,'version'=>$version,'manifest_json'=>json_encode($manifest, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)];
}

function extension_class_name_valid(string $class): bool {
    $parts = explode('\\', $class);
    if (!$parts || in_array('', $parts, true)) return false;
    foreach ($parts as $part) if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $part)) return false;
    return true;
}

function extension_manifest_autoload(array $manifest, string $directory): array
{
    if (!array_key_exists('autoload', $manifest)) return [];
    $autoload = $manifest['autoload'];
    if (!is_array($autoload) || count($autoload) > 16) throw new RuntimeException('Plugin autoload declaration is invalid.');
    $validated = [];
    foreach ($autoload as $namespace=>$path) {
        if (!is_string($namespace) || !str_ends_with($namespace, '\\') || !extension_class_name_valid(rtrim($namespace, '\\')) || !is_string($path) || !preg_match('~^src(?:/[A-Za-z0-9_-]+)*/$~', $path)) {
            throw new RuntimeException('Plugin autoload declaration is invalid.');
        }
        $resolved = realpath($directory.'/'.rtrim($path, '/'));
        if ($resolved === false || !is_dir($resolved) || is_link($resolved)) throw new RuntimeException('Plugin autoload directory is unavailable.');
        $validated[$namespace] = rtrim($path, '/').'/';
    }
    return $validated;
}

function extension_register_plugin_autoloader(string $id, string $directory, array $manifest): void
{
    static $registered = [];
    if (isset($registered[$id])) return;
    $autoload = extension_manifest_autoload($manifest, $directory);
    if (!$autoload) { $registered[$id] = true; return; }
    spl_autoload_register(static function (string $class) use ($autoload, $directory): void {
        foreach ($autoload as $namespace=>$basePath) {
            if (!str_starts_with($class, $namespace)) continue;
            $relative = substr($class, strlen($namespace));
            if ($relative === '' || !preg_match('~^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$~', $relative)) return;
            $file = extension_secure_runtime_file($directory, $basePath.str_replace('\\', '/', $relative).'.php');
            if ($file !== null) require_once $file;
            return;
        }
    });
    $registered[$id] = true;
}

function extension_validate_theme_pagination(array $manifest): void {
    $pagination = $manifest['pagination'] ?? [];
    if (!is_array($pagination)) throw new RuntimeException('Invalid theme pagination declaration.');
    foreach ($pagination as $context=>$size) {
        if ($context === 'home_path' && $size === 'forum') continue;
        if (!in_array($context, ['home','category','topic'], true) || !is_int($size) || $size < 1 || $size > 100) throw new RuntimeException('Invalid theme pagination size.');
    }
}

function extension_runtime_file_map(string $root, ?array $write = null): array {
    // Without APCu every request would repeat the realpath/is_link walk for each
    // theme view, asset and plugin entry. Keep one resolution map per root on
    // disk so a request costs a single cache read instead of N walks. The map
    // holds only previously validated absolute paths. Unknown relative names
    // still fall through to the realpath walk, so new files are visible
    // immediately; the TTL only bounds how long a deleted path stays mapped.
    static $maps = [], $dirty = [];
    if ($write !== null) {
        $maps[$root] = $write;
        if (!$dirty && function_exists('write_cache')) {
            register_shutdown_function(static function () use (&$dirty, &$maps): void {
                foreach ($dirty as $mapRoot => $_) {
                    write_cache('runtime-file-map:v1:'.hash('sha256', (string)$mapRoot), $maps[$mapRoot], extension_live_ttl());
                }
            });
        }
        $dirty[$root] = true;
        return $write;
    }
    if (isset($maps[$root])) return $maps[$root];
    $map = [];
    if (function_exists('read_cache')) {
        $stored = read_cache('runtime-file-map:v1:'.hash('sha256', $root), extension_live_ttl());
        if (is_array($stored)) {
            foreach ($stored as $key => $value) if (is_string($key) && is_string($value)) $map[$key] = $value;
        }
    }
    return $maps[$root] = $map;
}

function extension_secure_runtime_file(string $root, string $relative): ?string {
    if ($relative === '' || str_contains($relative, "\0") || str_contains($relative, "\n") || str_contains($relative, "\r")) return null;
    $relative = str_replace('\\', '/', $relative);
    // Asset URLs, theme views, and manifests resolve the same handful of paths
    // repeatedly during one render. Memoise successful resolutions so the hot
    // path performs one realpath/stat walk per file instead of per call.
    // Negative results are intentionally not cached: installers create files
    // later in the same request and must observe them immediately.
    static $resolvedFiles = [];
    $memoKey = $root."\0".$relative;
    if (isset($resolvedFiles[$memoKey])) return $resolvedFiles[$memoKey];
    // Walk costs ~0.2 ms on Windows and repeats for every theme view, asset and
    // manifest on every request. The per-root map is one shared lookup and
    // covers the files a page actually uses, so a warm request resolves every
    // include through a single cache read. A replaced file keeps the same
    // resolved path, while fresh installs use new relative names and fall
    // through to the walk.
    $fileMap = extension_runtime_file_map($root);
    if (isset($fileMap[$relative])) return $resolvedFiles[$memoKey] = $fileMap[$relative];
    $rootReal = realpath($root);
    if ($rootReal === false || !is_dir($rootReal) || str_starts_with($relative, '/') || preg_match('~(?:^|/)\.\.(?:/|$)~', $relative)) return null;
    $parts = preg_split('~/+~', $relative, -1, PREG_SPLIT_NO_EMPTY);
    if (!$parts) return null;
    $current = $rootReal;
    foreach ($parts as $part) {
        if ($part === '.' || $part === '' || is_link($current.'/'.$part)) return null;
        $current .= DIRECTORY_SEPARATOR.$part;
    }
    $resolved = realpath($current);
    if ($resolved === false || !is_file($resolved) || is_link($resolved)) return null;
    $prefix = rtrim($rootReal, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
    if (DIRECTORY_SEPARATOR === '\\') {
        if (!str_starts_with(strtolower($resolved), strtolower($prefix))) return null;
    } elseif (!str_starts_with($resolved, $prefix)) {
        return null;
    }
    $fileMap[$relative] = $resolved;
    extension_runtime_file_map($root, $fileMap);
    return $resolvedFiles[$memoKey] = $resolved;
}

function extension_supports_core(string $range): bool {
    static $cache = [];
    if (array_key_exists($range, $cache)) return $cache[$range];
    if (!preg_match('/^>=([0-9]+\.[0-9]+(?:\.[0-9]+)?)\s+<([0-9]+\.[0-9]+(?:\.[0-9]+)?)$/', $range, $match)) return $cache[$range] = false;
    return $cache[$range] = version_compare(LITEBBS_VERSION, $match[1], '>=') && version_compare(LITEBBS_VERSION, $match[2], '<');
}

// This rejects unsupported package shapes; it does not sandbox or establish PHP safety.
function extension_structure_preflight_php(string $source, string $relative, ?array $tokens = null): void {
    static $forbiddenTokens = [T_EVAL, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE, T_EXIT, T_GLOBAL];
    static $forbiddenCalls = ['assert', 'exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen', 'pcntl_exec', 'curl_exec', 'curl_multi_exec', 'fsockopen', 'stream_socket_client', 'putenv', 'ini_set', 'set_error_handler', 'register_shutdown_function', 'get_defined_vars', 'reflectionclass', 'reflectionfunction', 'class_alias'];
    static $forbiddenVariables = ['$GLOBALS', '$_ENV', '$_SERVER'];
    foreach (($tokens ?? token_get_all($source)) as $token) {
        if (!is_array($token)) continue;
        if (in_array($token[0], $forbiddenTokens, true)) throw new RuntimeException($relative.' 使用了受禁止的 PHP 语法');
        if ($token[0] === T_VARIABLE && in_array($token[1], $forbiddenVariables, true)) throw new RuntimeException($relative.' 直接读取了请求或全局变量');
        if ($token[0] === T_STRING && in_array(strtolower($token[1]), $forbiddenCalls, true)) throw new RuntimeException($relative.' 调用了受禁止的系统、文件或网络 API');
    }
}


// ===== extension-hooks.php =====

const LITEBBS_HOOK_REGISTRY_VERSION = 5;

function extension_hook_registry(): array
{
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    return LiteBBSExtensionRuntime::extension_hook_registry();
}

function extension_hook_contract(string $kind,string $name): ?array
{
    static $cache = [];
    $key = $kind."\0".$name;
    if (array_key_exists($key, $cache)) return $cache[$key];
    return $cache[$key] = extension_hook_registry()[$kind][$name]??null;
}

function extension_safe_uploads(array $files): array
{
    $uploads=[];
    foreach($files as $field=>$file){
        if(!is_string($field)||!is_array($file)||is_array($file['name']??null))continue;
        $uploads[]=['field'=>$field,'name'=>basename(str_replace('\\','/',(string)($file['name']??''))),'type'=>(string)($file['type']??''),'size'=>(int)($file['size']??0),'error'=>(int)($file['error']??UPLOAD_ERR_NO_FILE)];
    }
    return $uploads;
}

function extension_validate_hook_payload(string $name,array $payload): void
{
    $contract=extension_hook_contract('event',$name);
    if(!is_array($contract)||empty($contract['strict']))return;
    $fields=$contract['fields']??[];
    $required=array_keys(array_filter($fields,static fn(string $type):bool=>!str_starts_with($type,'optional_')));
    if(array_diff(array_keys($payload),array_keys($fields))||array_diff($required,array_keys($payload)))throw new InvalidArgumentException('Invalid extension event payload fields: '.$name);
    foreach($fields as $field=>$type){if(!array_key_exists($field,$payload)&&str_starts_with($type,'optional_'))continue;$value=$payload[$field];$valid=match($type){'int'=>is_int($value)&&$value>=0,'string','optional_string'=>is_string($value),'bool'=>is_bool($value),'int_list'=>is_array($value)&&array_reduce($value,static fn(bool $ok,mixed $item):bool=>$ok&&is_int($item)&&$item>=0,true),'uploads'=>is_array($value)&&array_reduce($value,static fn(bool $ok,mixed $upload):bool=>$ok&&is_array($upload)&&!array_diff(array_keys($upload),['field','name','type','size','error'])&&!array_diff(['field','name','type','size','error'],array_keys($upload))&&is_string($upload['field'])&&is_string($upload['name'])&&is_string($upload['type'])&&is_int($upload['size'])&&$upload['size']>=0&&is_int($upload['error']),true),default=>false};if(!$valid)throw new InvalidArgumentException('Invalid extension event payload type: '.$name.'.'.$field);}
}

function extension_validate_async_event_payload(string $name,array $payload):void
{
    $contract=extension_hook_contract('event',$name);
    if(!is_array($contract)||empty($contract['async'])||empty($contract['strict'])||!isset($contract['version']))throw new InvalidArgumentException('Async extension event requires a strict versioned contract: '.$name);
    extension_validate_hook_payload($name,$payload);
}


// ===== extension-framework.php =====

const LITEBBS_EXTENSION_API_VERSION = '2.7';
const LITEBBS_EXTENSION_PRELOAD_MAX_QUERIES = 5;
const LITEBBS_EXTENSION_PRELOAD_MAX_BYTES = 1048576;
const LITEBBS_EXTENSION_PROFILE_PAGE_SIZE = 30;
const LITEBBS_EXTENSION_SYNC_CALLBACK_MAX_SECONDS = 0.01;

interface LiteBBSPlugin
{
    public function boot(PluginContext $context): void;
}

final class PluginApiCapabilities
{
    public const REGISTRARS = [
        'routes','requests','lifecycle','slots','preloads','events','signals','assets','content','filters',
        'readSelections','readTransforms','views','database','settings','cache','admin','forms','tasks','metrics',
        'uploads','notifications','search','userFields','commands','policies','postActions','navigation','postViews',
        'topicLists','publicProfiles','profiles','notificationTabs','notificationPresenters','avatars','seo',
        'authentication','services','read','urls',
    ];
    public const COMMANDS = ['topic.create', 'reply.create', 'topic.update', 'post.update', 'post.delete', 'user.profile.update'];
    public const UPDATE_COMMANDS = ['topic.update', 'post.update'];
    public const SPEAKING_ACTIONS = ['topic.create', 'topic.reply', 'topic.edit', 'post.edit'];
    public const POLICIES = ['category.view', 'topic.view', 'attachment.download', 'topic.create', 'topic.reply', 'topic.edit', 'post.edit', 'topic.delete', 'post.delete', 'profile.view', 'user.username_reserved', 'user.can_speak'];
    public const EXTENSION_FLAGS = ['post_actions', 'post_views', 'topic_lists', 'profile_tabs', 'public_profile_tabs', 'notification_tabs', 'notification_presenters', 'avatar_providers', 'seo_providers', 'authentication_providers', 'navigation_links', 'search', 'tasks'];
    public const NAVIGATION_LINK_SURFACES = ['navigation.primary', 'admin.navigation'];
    public const SERVICES = ['topic-view-counter'];
}

interface TopicViewCounter
{
    public function record(TopicViewRecord $view): ?int;
}

final class TopicViewRecord
{
    public function __construct(public readonly int $topicId, public readonly int $currentViews)
    {
        if ($topicId < 1 || $currentViews < 0) throw new \InvalidArgumentException('Invalid topic view record.');
    }
}

final class SynchronousTopicViewCounter implements TopicViewCounter
{
    public function record(TopicViewRecord $view): ?int
    {
        if (!\topic_view_is_new($view->topicId)) return $view->currentViews;
        try {
            $updated = \h('UPDATE topics AS t JOIN categories c ON c.id=t.category_id SET t.view_count=LAST_INSERT_ID(t.view_count+1) WHERE t.id=? AND t.status="normal" AND c.is_visible=1', [$view->topicId]);
        } catch (Throwable $error) {
            \forget_topic_view_claim($view->topicId);
            throw $error;
        }
        if ($updated->rowCount() !== 1) { \forget_topic_view_claim($view->topicId); return null; }
        \remember_topic_view($view->topicId);
        return (int)\db()->lastInsertId();
    }
}

final class BufferedTopicViewCounter implements TopicViewCounter
{
    public function record(TopicViewRecord $view): ?int { \count_topic_view($view->topicId); return $view->currentViews; }
}

function topic_view_counter_from_environment(): TopicViewCounter
{
    return match (strtolower(trim((string)(getenv('LITEBBS_TOPIC_VIEW_MODE') ?: 'sync')))) {
        'sync' => new SynchronousTopicViewCounter(),
        'buffered' => new BufferedTopicViewCounter(),
        default => throw new RuntimeException('LITEBBS_TOPIC_VIEW_MODE must be sync or buffered.'),
    };
}

final class TopicViewController
{
    public function __construct(private ?TopicViewCounter $views = null) {}
    public function __invoke(\LiteBBS\Framework\Request $request, \LiteBBS\Framework\Container $container, array $params): \LiteBBS\Framework\Response
    {
        $topicId = (int)($params['topicId'] ?? 0);
        if ($topicId < 1) return new \LiteBBS\Framework\Response('', 404);
        $source = (string)($request->server['HTTP_ORIGIN'] ?? $request->server['HTTP_REFERER'] ?? '');
        $expected = trim((string)(load_config()['url'] ?? ''));
        if ($expected === '') $expected = install_request_origin();
        if ($source === '' || $expected === '' || !same_request_origin($source, $expected)) return new \LiteBBS\Framework\Response('', 403);
        $hasPolicies = extension_candidate_plugins('policies', 'category.view') !== []
            || extension_candidate_plugins('policies', 'topic.view') !== [];
        $fields = $hasPolicies
            ? 't.id,t.category_id,t.user_id,t.title,t.reply_count,t.view_count,t.created_at,t.last_post_at,t.is_pinned,t.is_locked,c.title category'
            : 't.id,t.category_id,t.view_count';
        $topic = \h('SELECT '.$fields.' FROM topics t JOIN categories c ON c.id=t.category_id WHERE t.id=? AND t.status="normal" AND c.is_visible=1', [$topicId])->fetch();
        if (!$topic) return new \LiteBBS\Framework\Response('', 404);
        if ($hasPolicies) {
            $viewer = current_user();
            if (!extension_permits('category.view', ['actor'=>$viewer,'category'=>['id'=>(int)$topic['category_id'],'title'=>(string)$topic['category']]]) || !extension_permits('topic.view', ['actor'=>$viewer,'topic'=>$topic])) return new \LiteBBS\Framework\Response('', 404);
        }
        $counter = $this->views ?? $container->get(TopicViewCounter::class);
        if (!$counter instanceof TopicViewCounter) throw new RuntimeException('Topic view counter service is invalid.');
        $views = $counter->record(new TopicViewRecord($topicId, (int)$topic['view_count']));
        return $views === null ? new \LiteBBS\Framework\Response('', 404) : (new \LiteBBS\Framework\Response())->json(['views'=>$views])->header('Cache-Control','no-store');
    }
}

trait PluginRegistryBinding
{
    private array $registry;

    public function __construct(private string $id, array &$registry)
    {
        $this->registry =& $registry;
    }
}





final class PluginServiceRegistrar
{
    use PluginRegistryBinding;
    public function replace(string $service, callable $factory, int $priority = 0): void { $this->add($service, 'replace', $factory, $priority); }
    public function decorate(string $service, callable $decorator, int $priority = 0): void { $this->add($service, 'decorate', $decorator, $priority); }
    private function add(string $service, string $mode, callable $factory, int $priority): void
    {
        extension_service_contract($service);
        extension_validate_priority($priority);
        foreach ($this->registry['services'][$service] ?? [] as $entry) if ($entry['plugin'] === $this->id && $entry['mode'] === $mode) throw new LogicException('Duplicate plugin service registration.');
        $this->registry['services'][$service][] = ['plugin'=>$this->id,'mode'=>$mode,'factory'=>$factory,'priority'=>$priority];
    }
}

final class ReadSelection
{
    public const SURFACES = ['home', 'category', 'topic'];

    public function __construct(
        public readonly string $surface,
        public readonly int $limit,
        public readonly ?int $subjectId = null,
        public readonly ?array $cursor = null,
        public readonly ?int $viewerId = null,
    ) {}

    public function accepts(mixed $ids): bool
    {
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > $this->limit) return false;
        $seen = [];
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1 || isset($seen[$id])) return false;
            $seen[$id] = true;
        }
        return true;
    }

}

final class PluginView
{
    public function __construct(public readonly string $surface, public readonly array $data) {}
}



function extension_surface_value(string $kind, string $surface, ReadSelection|PluginView $context, callable $accept, bool $allowSql = false): mixed
{
    extension_runtime_load(null, $kind, $surface);
    $key = extension_manifest_hook_keys()[$kind];
    foreach (extension_registry()[$key][$surface] ?? [] as $entry) {
        if (extension_plugin_degraded($entry['plugin'])) continue;
        $value = extension_item_callback($entry['plugin'], $kind.'.'.$surface, static function () use ($entry, $context, $accept): mixed {
            $value = ($entry['handler'])($context);
            if ($value !== null && !$accept($value)) throw new UnexpectedValueException('Invalid extension provider result.');
            return $value;
        }, [], $allowSql);
        if ($value !== null) return $value;
    }
    return null;
}

function extension_select_ids(ReadSelection $context): ?array
{
    return extension_surface_value('selection', $context->surface, $context, $context->accepts(...), true);
}

function extension_transform_rows(ReadSelection $context, array $rows, ?int $protectedId = null): array
{
    if (!$rows) return $rows;
    extension_runtime_load(null, 'read_transform', $context->surface);
    $entries = extension_registry()['read_transforms'][$context->surface] ?? [];
    if (!$entries) return $rows;

    $byId = array_column($rows, null, 'id');
    foreach ($entries as $entry) {
        if (extension_plugin_degraded($entry['plugin'])) continue;
        $ids = extension_item_callback($entry['plugin'], 'read_transform.'.$context->surface, static function () use ($entry, $context, $byId): ?array {
            $ids = ($entry['handler'])($context, array_values($byId));
            if ($ids !== null && (!$context->accepts($ids) || array_diff_key(array_fill_keys($ids, true), $byId))) {
                throw new UnexpectedValueException('Read transform returned rows outside the visible page.');
            }
            return $ids;
        }, []);
        if ($ids === null) continue;
        if ($protectedId !== null && isset($byId[$protectedId])) array_unshift($ids, $protectedId);
        $ordered = [];
        foreach ($ids as $id) $ordered[$id] = $byId[$id];
        $byId = $ordered;
    }
    if ($context->surface === 'topic') return array_filter($rows, static fn(array $row): bool => isset($byId[(int)$row['id']]));
    return array_values($byId);
}

function extension_view_html(string $surface, array $data): ?string
{
    return extension_surface_value('view', $surface, new PluginView($surface, $data), static fn(mixed $html): bool => is_string($html) && strlen($html) <= 1048576);
}

function plugin_viewer_summary(?array $viewer): ?array
{
    return $viewer === null ? null : array_intersect_key($viewer, ['id'=>true, 'username'=>true, 'display_name'=>true, 'role'=>true]);
}

function extension_dynamic_read_page(string $surface): bool
{
    $versions = cache_versions(['plugins', 'extension-read-pages']);
    $key = 'extension-dynamic-page:v3:'.$versions['plugins'].':'.$versions['extension-read-pages'].':'.$surface;
    // read_cache already checks request memory and APCu before shared storage.
    $ttl = extension_live_ttl();
    $cached = read_cache($key, $ttl);
    if (is_bool($cached[0] ?? null)) return $cached[0];
    $dynamic = extension_dynamic_read_page_compute($surface);
    write_cache($key, [$dynamic], $ttl);
    return $dynamic;
}

/** Uncached source of truth for {@see extension_dynamic_read_page()}. */
function extension_dynamic_read_page_compute(string $surface): bool
{
    return extension_candidate_plugins('middleware', 'request.before') !== []
        || extension_candidate_plugins('boot', 'request.start') !== []
        || extension_candidate_plugins('selection', $surface) !== []
        || extension_candidate_plugins('read_transform', $surface) !== []
        || extension_candidate_plugins('view', $surface) !== []
        || extension_candidate_plugins('view', 'pagination') !== []
        || extension_candidate_plugins('view', 'layout') !== []
        || extension_candidate_plugins('policies', 'category.view') !== []
        || extension_candidate_plugins('policies', 'topic.view') !== []
        || extension_candidate_plugins('seo_providers', 'seo_providers') !== []
        || ($surface === 'topic' && extension_candidate_plugins('post_views', 'post_views') !== [])
        || (in_array($surface, ['home', 'category'], true) && extension_candidate_plugins('topic_lists', 'topic_lists') !== [])
        || extension_has_active_slots($surface)
        || ($surface === 'topic' && extension_candidate_plugins('filter', 'post.row') !== [])
        || extension_candidate_plugins('filter', 'view.document') !== [];
}

/** Undeclared slot output can be request-specific, so it must not enter a public page cache. */
function extension_has_active_slots(string $surface): bool
{
    $slots = match ($surface) {
        'home' => ['home.feed.before', 'home.feed.after'],
        'category' => ['category.header.after', 'category.feed.before', 'category.feed.after'],
        'topic' => ['topic.header.after', 'topic.actions.after', 'topic.thread.before', 'topic.thread.after', 'post.before', 'post.after-body', 'post.after', 'reply.create.fields', 'reply.create.sidebar', 'reply.form.after'],
        default => [],
    };
    // Layout slots can render on every public read page.
    $slots = array_merge($slots, ['head.assets', 'navigation.primary', 'page.content.before', 'page.content.after', 'page.main.before', 'page.main.after', 'page.header.after', 'page.footer.before', 'footer.before', 'body.end', 'sidebar.sections']);
    foreach ($slots as $slot) {
        foreach (extension_candidate_plugins('slot', $slot) as $record) {
            $manifest = extension_plugin_manifest((string)($record['name'] ?? ''));
            if (!is_array($manifest) || !in_array($slot, extension_manifest_anonymous_cache_slots($manifest), true)) return true;
        }
    }
    return false;
}













final class PolicyDecision
{
    public const Allow = 'allow';
    public const Deny = 'deny';
    public const Abstain = 'abstain';
}

/** Read-only policy input passed to every declared business policy. */
final class PolicyContext implements ArrayAccess
{
    public function __construct(public readonly string $ability, private array $values) {}
    public function actor(): ?array { $actor = $this->values['actor'] ?? null; return is_array($actor) ? $actor : null; }
    public function subject(string $name): mixed { return $this->values[$name] ?? null; }
    public function all(): array { return $this->values; }
    public function offsetExists(mixed $offset): bool { return is_string($offset) && array_key_exists($offset, $this->values); }
    public function offsetGet(mixed $offset): mixed { return is_string($offset) ? ($this->values[$offset] ?? null) : null; }
    public function offsetSet(mixed $offset, mixed $value): void { throw new LogicException('Policy context is read-only.'); }
    public function offsetUnset(mixed $offset): void { throw new LogicException('Policy context is read-only.'); }
}







/** A framework-owned navigation item that does not depend on theme markup. */
final class NavigationLink
{
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly string $href,
        public readonly string $surface = 'navigation.primary',
        public readonly int $priority = 0
    ) {}
}



/** Immutable data available while rendering one stored post. */
final class PostView
{
    public function __construct(
        public readonly array $post,
        public readonly array $topic,
        public readonly ?array $viewer,
        public readonly int $floor,
        public readonly bool $isOriginal
    ) {}
}

/** Request-only, plugin-namespaced preload data for zero-query item renderers. */


/** A constrained display-only replacement for a PostView. */
final class PostViewDraft
{
    public function __construct(public readonly string $bodyHtml) {}
    public function withBodyHtml(string $bodyHtml): self { return new self($bodyHtml); }
}







function extension_validate_post_action(PostAction $action): void
{
    if (!preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $action->id) || $action->label === '' || text_length($action->label) > 80 || !preg_match('~^/(?!/)~', $action->href) || !in_array($action->placement, ['primary', 'menu'], true) || $action->priority < -1000 || $action->priority > 1000) throw new InvalidArgumentException('Invalid post action.');
}

final class TopicListItem
{
    public function __construct(public readonly array $topic, public readonly ?array $viewer, public readonly string $surface) {}
}

final class TopicListColumn
{
    public readonly Closure $renderer;
    public function __construct(public readonly string $id, public readonly string $label, callable $renderer, public readonly int $priority = 0) { $this->renderer = Closure::fromCallable($renderer); }
}















function extension_profile_tabs(): array
{
    static $cached = null;
    if ($cached !== null) return $cached;
    extension_runtime_load(null, 'profile_tabs', 'profile_tabs');
    $tabs = array_values(extension_registry()['profile_tabs']);
    usort($tabs, static fn(array $a, array $b): int => ($b['tab']->priority <=> $a['tab']->priority) ?: ($a['tab']->id <=> $b['tab']->id));
    return $cached = $tabs;
}







final class NotificationPresentation
{
    public function __construct(public readonly string $title, public readonly string $summary, public readonly string $href)
    {
        if ($title === '' || text_length($title) > 160 || text_length($summary) > 500 || !preg_match('~^/(?!/)~', $href)) throw new InvalidArgumentException('Invalid notification presentation.');
    }
}









function extension_avatar_url(array $user): ?string
{
    $id = (int)($user['id'] ?? 0);
    if ($id < 1) return null;
    extension_runtime_load(null, 'avatar_providers', 'avatar_providers');
    $providers = array_values(extension_registry()['avatar_providers']);
    usort($providers, static fn(array $a, array $b): int => ($b['provider']->priority <=> $a['provider']->priority) ?: ($a['plugin'] <=> $b['plugin']));
    foreach ($providers as $entry) {
        if (extension_plugin_degraded($entry['plugin'])) continue;
        $url = extension_item_callback($entry['plugin'], 'avatar provider', $entry['provider']->resolver, [[
            'id'=>$id, 'username'=>(string)($user['username'] ?? ''), 'avatar_path'=>(string)($user['avatar_path'] ?? ''),
        ]]);
        if ($url === null) continue;
        if (!is_string($url) || !extension_avatar_url_valid($url)) throw new RuntimeException('Avatar provider returned an invalid URL.');
        return $url;
    }
    $path = (string)($user['avatar_path'] ?? '');
    return $path !== '' && preg_match('/^[a-f0-9]{48}\.png$/', $path) ? '/avatar/'.$id.'?v='.rawurlencode($path) : null;
}

function extension_avatar_url_valid(string $url): bool
{
    if (strlen($url) > 2048 || preg_match('/[\x00-\x20\\\\]/', $url)) return false;
    if (preg_match('~^/avatar/[1-9][0-9]*\?v=[a-f0-9]{48}\.png$~', $url)) return true;
    $parts = parse_url($url);
    return is_array($parts) && strtolower((string)($parts['scheme'] ?? '')) === 'https'
        && isset($parts['host']) && !isset($parts['user'], $parts['pass'], $parts['fragment']);
}



function extension_seo_canonical_valid(string $url): bool
{
    $parts = parse_url($url);
    return strlen($url) <= 2048 && is_array($parts) && strtolower((string)($parts['scheme'] ?? '')) === 'https'
        && isset($parts['host']) && !isset($parts['user'], $parts['pass'], $parts['fragment']);
}



function extension_seo_contributions(array $page): array
{
    // No enabled plugin can contribute; skip the runtime lookup entirely. Seo
    // providers run on every rendered page, so this is the common fast path.
    if (extension_runtime_plugins() === []) return [];
    extension_runtime_load(null, 'seo_providers', 'seo_providers');
    $providers = array_values(extension_registry()['seo_providers']);
    usort($providers, 'extension_compare_priority');
    $result = [];
    foreach ($providers as $entry) {
        if (extension_plugin_degraded($entry['plugin'])) continue;
        $value = extension_item_callback($entry['plugin'], 'SEO provider', $entry['provider'], [$page]);
        if ($value === null) continue;
        if (!$value instanceof SeoContribution) throw new RuntimeException('SEO provider must return SeoContribution or null.');
        $result[] = $value;
    }
    return $result;
}

final class AuthenticationDecision
{
    private function __construct(public readonly string $state, public readonly string $challengeUrl = '') {}
    public static function allow(): self { return new self('allow'); }
    public static function deny(): self { return new self('deny'); }
    public static function challenge(string $url): self
    {
        if (!preg_match('~^/(?!/)~', $url)) throw new InvalidArgumentException('Invalid authentication challenge URL.');
        return new self('challenge', $url);
    }
}



function extension_authentication_decision(array $user, array $request): AuthenticationDecision
{
    try {
        $candidates = extension_candidate_plugins('authentication_providers', 'authentication_providers');
        $loaded = extension_runtime_load(null, 'authentication_providers', 'authentication_providers');
        foreach ($candidates as $record) {
            $id = (string)$record['name'];
            if (!isset($loaded[$id]) || extension_plugin_degraded($id)) return AuthenticationDecision::deny();
        }
    } catch (Throwable $error) {
        return AuthenticationDecision::deny();
    }
    $providers = array_values(extension_registry()['authentication_providers']);
    usort($providers, 'extension_compare_priority');
    foreach ($providers as $entry) {
        if (extension_plugin_degraded($entry['plugin'])) return AuthenticationDecision::deny();
        $payload = [
            'user'=>plugin_viewer_summary($user),
            'request'=>[
                'ip'=>(string)($request['ip'] ?? ''),
                'user_agent'=>(string)($request['user_agent'] ?? ''),
            ],
        ];
        try {
            $decision = extension_critical_callback($entry['plugin'], 'authentication provider', $entry['provider'], [$payload], 0);
            if ($decision !== null && !$decision instanceof AuthenticationDecision) throw new RuntimeException('Authentication provider must return AuthenticationDecision or null.');
        } catch (Throwable $error) {
            return AuthenticationDecision::deny();
        }
        if ($decision === null) continue;
        if ($decision->state === 'challenge') extension_authentication_begin_challenge($entry['plugin'], (int)$user['id'], $decision->challengeUrl);
        return $decision;
    }
    return AuthenticationDecision::allow();
}

function extension_authentication_begin_challenge(string $plugin, int $userId, string $url): never
{
    $manifest = extension_plugin_manifest($plugin);
    $prefix = is_array($manifest) ? extension_manifest_public_route_prefix($manifest) : null;
    if ($prefix === null || !str_starts_with($url, '/'.$prefix.'/')) throw new RuntimeException('Authentication challenges must use the owning plugin public route.');
    start_session();
    $_SESSION['extension_authentication'] = ['plugin'=>$plugin, 'user_id'=>$userId, 'expires_at'=>time() + 300];
    release_session();
    redirect($url);
}

function extension_authentication_pending(string $plugin): ?array
{
    if (!preg_match('/^[a-z][a-z0-9_-]{1,31}$/', $plugin)) throw new InvalidArgumentException('Invalid authentication challenge provider.');
    start_session();
    $pending = $_SESSION['extension_authentication'] ?? null;
    release_session();
    if (!is_array($pending) || !hash_equals((string)($pending['plugin'] ?? ''), $plugin) || (int)($pending['expires_at'] ?? 0) < time() || (int)($pending['user_id'] ?? 0) < 1) return null;
    return ['user_id'=>(int)$pending['user_id'], 'expires_at'=>(int)$pending['expires_at']];
}

function extension_authentication_complete(string $plugin): never
{
    if (!preg_match('/^[a-z][a-z0-9_-]{1,31}$/', $plugin)) throw new InvalidArgumentException('Invalid authentication challenge provider.');
    start_session();
    $pending = $_SESSION['extension_authentication'] ?? null;
    unset($_SESSION['extension_authentication']);
    if (!is_array($pending) || !hash_equals((string)($pending['plugin'] ?? ''), $plugin) || (int)($pending['expires_at'] ?? 0) < time() || (int)($pending['user_id'] ?? 0) < 1) {
        release_session();
        fail(403, '认证挑战无效或已过期');
    }
    login_user((int)$pending['user_id']);
    redirect('/');
}

function extension_notification_presentation(array $notification, array $recipient): ?NotificationPresentation
{
    extension_runtime_load(null, 'notification_presenters', 'notification_presenters');
    $entry = extension_registry()['notification_presenters'][(string)($notification['kind'] ?? '')] ?? null;
    if (!is_array($entry) || extension_plugin_degraded($entry['plugin'])) return null;
    $result = extension_item_callback($entry['plugin'], 'notification presenter', $entry['presenter']->renderer, [new NotificationView($notification, $recipient), new PluginPreloadContext($entry['plugin'], 'notification.list', ['recipient'=>$recipient])]);
    if ($result === null) return null;
    if (!$result instanceof NotificationPresentation) throw new RuntimeException('Notification presenter must return NotificationPresentation.');
    return $result;
}

function extension_create_notification(int $recipientId, int $actorId, string $kind, ?int $topicId = null, ?int $postId = null): int
{
    if ($recipientId < 1 || $actorId < 1 || !preg_match('/^[a-z][a-z0-9._-]{1,95}$/', $kind)) throw new InvalidArgumentException('Invalid notification.');
    h('INSERT INTO notifications(user_id,actor_id,topic_id,post_id,kind,created_at) VALUES(?,?,?,?,?,UTC_TIMESTAMP(6))', [$recipientId, $actorId, $topicId, $postId, $kind]);
    $notificationId = (int)db()->lastInsertId();
    if ($notificationId < 1) throw new RuntimeException('Notification could not be created.');
    extension_enqueue_async_event('notification.created', ['notification_id'=>$notificationId,'recipient_id'=>$recipientId,'actor_id'=>$actorId,'kind'=>$kind,'topic_id'=>$topicId ?? 0,'post_id'=>$postId ?? 0]);
    return $notificationId;
}

function extension_notification_tabs(): array
{
    static $cached = null;
    if ($cached !== null) return $cached;
    extension_runtime_load(null, 'notification_tabs', 'notification_tabs');
    $tabs = array_values(extension_registry()['notification_tabs']);
    usort($tabs, static fn(array $a, array $b): int => ($b['tab']->priority <=> $a['tab']->priority) ?: ($a['tab']->id <=> $b['tab']->id));
    return $cached = $tabs;
}

function extension_post_actions(): array
{
    if (extension_runtime_plugins() === []) return [];
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    return LiteBBSExtensionRuntime::extension_post_actions();
}

function extension_render_post_actions(?PostView $view = null): string
{
    if (extension_runtime_plugins() === []) return '';
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    return LiteBBSExtensionRuntime::extension_render_post_actions($view);
}

function extension_normalize_legacy_post_html(string $html): string
{
    // 旧版 Markdown 插件把表格对齐写成行内 style，严格 CSP 会拦截；读取时统一迁移为 class。
    static $map = [
        'style="text-align:left"' => 'class="md-align-left"',
        'style="text-align:center"' => 'class="md-align-center"',
        'style="text-align:right"' => 'class="md-align-right"',
    ];
    return strtr($html, $map);
}

function extension_decorate_post(PostView $view): PostViewDraft
{
    $draft = new PostViewDraft(extension_normalize_legacy_post_html((string)($view->post['body_html'] ?? '')));
    if (extension_runtime_plugins() === []) return $draft;
    extension_runtime_load(null, 'post_views', 'post_views');
    foreach (extension_registry()['post_views'] as $entry) {
        if (extension_plugin_degraded($entry['plugin'])) continue;
        $next = extension_item_callback($entry['plugin'], 'post view decorator', $entry['handler'], [$view, $draft, new PluginPreloadContext($entry['plugin'], 'topic.replies', [])]);
        if ($next !== null && !$next instanceof PostViewDraft) throw new RuntimeException('Post view decorator must return PostViewDraft or null.');
        if ($next instanceof PostViewDraft) $draft = $next;
    }
    return $draft;
}

function extension_topic_title_suffix(TopicListItem $item): string
{
    // Runs once per feed row; plugin-less installs must not pay a runtime lookup.
    if (extension_runtime_plugins() === []) return '';
    extension_runtime_load(null, 'topic_lists', 'topic_lists');
    $html = '';
    foreach (extension_registry()['topic_title_suffixes'] as $entry) {
        if (extension_plugin_degraded($entry['plugin'])) continue;
        $output = extension_item_callback($entry['plugin'], 'topic title suffix', $entry['renderer'], [$item, new PluginPreloadContext($entry['plugin'], $item->surface === 'home' ? 'home.feed.items' : 'category.feed.items', [])]);
        if ($output === null) continue;
        if (!is_string($output) || strlen($output) > 8192) throw new RuntimeException('Topic title suffix must return at most 8 KiB of HTML.');
        $html .= $output;
    }
    return $html;
}

function extension_topic_list_columns(TopicListItem $item): string
{
    // Runs once per feed row; plugin-less installs must not pay a runtime lookup.
    if (extension_runtime_plugins() === []) return '';
    extension_runtime_load(null, 'topic_lists', 'topic_lists');
    $html = '';
    foreach (extension_registry()['topic_list_columns'] as $entry) {
        if (extension_plugin_degraded($entry['plugin'])) continue;
        $column = $entry['column'];
        $output = extension_item_callback($entry['plugin'], 'topic list column', $column->renderer, [$item, new PluginPreloadContext($entry['plugin'], $item->surface === 'home' ? 'home.feed.items' : 'category.feed.items', [])]);
        if ($output === null) continue;
        if (!is_string($output) || strlen($output) > 8192) throw new RuntimeException('Topic list column must return at most 8 KiB of HTML.');
        $html .= '<span class="extension-topic-column extension-topic-column-'.e($column->id).'">'.$output.'</span>';
    }
    return $html;
}

function extension_public_profile_tabs(array $profile, ?array $viewer): array
{
    static $loaded = false;
    if (!$loaded) { extension_runtime_load(null, 'public_profile_tabs', 'public_profile_tabs'); $loaded = true; }
    $tabs = [];
    foreach (extension_registry()['public_profile_tabs'] as $entry) {
        if (extension_plugin_degraded($entry['plugin'])) continue;
        $allowed = extension_item_callback($entry['plugin'], 'public profile tab policy', $entry['tab']->allowed, [['profile'=>$profile, 'viewer'=>$viewer]]);
        if ($allowed === null) continue;
        if (!is_bool($allowed)) throw new RuntimeException('Public profile tab policy must return bool.');
        if ($allowed) $tabs[] = $entry;
    }
    usort($tabs, static fn(array $a, array $b): int => ($b['tab']->priority <=> $a['tab']->priority) ?: ($a['tab']->id <=> $b['tab']->id));
    return $tabs;
}

function extension_public_profile_page(array $entry, PublicProfilePageRequest $request): PublicProfilePage
{
    $loader = $entry['tab']->loader;
    if ($loader === null) return new PublicProfilePage([]);
    $plugin = (string)$entry['plugin'];
    $started = microtime(true);
    $beforeSql = (int)(request_cache_state()['@sql-count'] ?? 0);
    try {
        $page = $loader($request, new PluginPreloadContext($plugin, 'public-profile-tab', ['profile'=>$request->profile, 'viewer'=>$request->viewer], true));
        $queries = (int)(request_cache_state()['@sql-count'] ?? 0) - $beforeSql;
        if (!$page instanceof PublicProfilePage || count($page->items) > $request->pageSize || $queries > LITEBBS_EXTENSION_PRELOAD_MAX_QUERIES || (microtime(true) - $started) > LITEBBS_EXTENSION_SYNC_CALLBACK_MAX_SECONDS) throw new RuntimeException('Public profile tab loader returned an invalid or over-budget result.');
        extension_metric_observe($plugin, 'preload.public-profile-tab', (microtime(true) - $started) * 1000, $queries, false);
        return $page;
    } catch (Throwable $error) {
        extension_metric_observe($plugin, 'preload.public-profile-tab', (microtime(true) - $started) * 1000, (int)(request_cache_state()['@sql-count'] ?? 0) - $beforeSql, true);
        error_log('plugin public profile tab '.$plugin.' failed: '.$error->getMessage());
        extension_plugin_failure($plugin);
        return new PublicProfilePage([]);
    }
}



function extension_apply_command(string $command, ContentDraft $draft, array $context): ContentDraft
{
    return PluginCommandPipeline::apply($command, $draft, $context);
}

function extension_apply_profile_command(UserProfileDraft $draft, array $context): UserProfileDraft
{
    return PluginCommandPipeline::apply('user.profile.update', $draft, $context);
}

function extension_apply_update_command(string $command, PostUpdateDraft $draft, array $context): PostUpdateDraft
{
    if (!in_array($command, PluginApiCapabilities::UPDATE_COMMANDS, true)) throw new InvalidArgumentException('Unknown update command.');
    return PluginCommandPipeline::apply($command, $draft, $context);
}

function extension_apply_delete_command(DeleteRequest $request, array $context): DeleteRequest
{
    $request = PluginCommandPipeline::apply('post.delete', $request, $context);
    if ($request->targetType !== (string)($context['target_type'] ?? '') || $request->targetId !== (int)($context['target_id'] ?? 0) || !in_array($request->mode, ['soft', 'permanent'], true) || text_length($request->reason) > 255) throw new RuntimeException('Plugin delete command returned an invalid request.');
    return $request;
}

function extension_permits(string $ability, array|PolicyContext $context): bool
{
    try {
        if (extension_runtime_plugins() === [] && extension_enabled_plugins() === []) return true;
    } catch (Throwable $error) {
        return false;
    }
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    return LiteBBSExtensionRuntime::extension_permits($ability, $context);
}

function extension_authorize(string $ability, array|PolicyContext $context): void
{
    if (!extension_permits($ability, $context)) fail(403, '插件策略拒绝此操作');
}

function extension_authorize_speaking(array $actor, string $action, array $subject = []): void
{
    if (!in_array($action, PluginApiCapabilities::SPEAKING_ACTIONS, true)) throw new InvalidArgumentException('Invalid speaking action.');
    extension_authorize('user.can_speak', ['actor'=>$actor, 'action'=>$action] + $subject);
}

function extension_manifest_permissions(array $manifest): array
{
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    return LiteBBSExtensionRuntime::extension_manifest_permissions($manifest);
}

final class ExtensionLink
{
    public const SURFACES = ['navigation.primary', 'admin.navigation', 'sidebar.sections', 'page.header.after', 'page.footer.before', 'profile.header.after', 'home.feed.before', 'category.header.after', 'topic.actions.after'];
    public const CONTEXT_KEYS = ['viewer_id', 'topic_id', 'category_id', 'profile_username'];

    public function __construct(public readonly string $surface, public readonly string $id, public readonly string $label, public readonly string $href, public readonly int $priority, public readonly string $when = 'all', public readonly array $parameters = []) {}

    public static function validHref(string $href): bool
    {
        return preg_match('~^/(?!/)~', $href) === 1 && !str_contains($href, "\\") && !preg_match('/[\x00-\x20\x7f]/', $href);
    }

    public function url(array $context): ?string
    {
        if (!$this->parameters) return $this->href;
        $query = [];
        foreach ($this->parameters as $name => $source) {
            if (!isset($context[$source])) return null;
            $query[$name] = $context[$source];
        }
        $parts = explode('#', $this->href, 2);
        return $parts[0].(str_contains($parts[0], '?') ? '&' : '?')
            .http_build_query($query, '', '&', PHP_QUERY_RFC3986).(isset($parts[1]) ? '#'.$parts[1] : '');
    }
}

function extension_manifest_links(array $manifest): array
{
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    return LiteBBSExtensionRuntime::extension_manifest_links($manifest);
}

function extension_manifest_entry_defaults(array $manifest): array
{
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    return LiteBBSExtensionRuntime::extension_manifest_entry_defaults($manifest);
}

function extension_manifest_named_capabilities(array $manifest, string $field, array $allowed): array
{
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    return LiteBBSExtensionRuntime::extension_manifest_named_capabilities($manifest, $field, $allowed);
}

function extension_service_contract(string $service): string
{
    static $cache = [];
    if (array_key_exists($service, $cache)) return $cache[$service];
    return $cache[$service] = match ($service) {
        'topic-view-counter' => TopicViewCounter::class,
        default => throw new InvalidArgumentException('Unknown plugin service: '.$service),
    };
}

function extension_manifest_services(array $manifest): array
{
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    return LiteBBSExtensionRuntime::extension_manifest_services($manifest);
}

function extension_manifest_extension_flags(array $manifest): array
{
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    return LiteBBSExtensionRuntime::extension_manifest_extension_flags($manifest);
}

function extension_manifest_signals(array $manifest, string $id): array
{
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    return LiteBBSExtensionRuntime::extension_manifest_signals($manifest, $id);
}

function extension_declared_links(string $surface): array
{
    static $cache = [];
    if (!in_array($surface, ExtensionLink::SURFACES, true)) return [];
    $key = cache_version('plugins');
    if (isset($cache[$key])) return $cache[$key][$surface] ?? [];
    $links = [];
    foreach (extension_runtime_plugins() as $record) {
        $id = (string)($record['name'] ?? '');
        try {
            $manifest = extension_plugin_manifest($id);
            if (!is_array($manifest)) continue;
            $defaults = extension_manifest_entry_defaults($manifest);
            $config = extension_config_decode((string)($record['config_json'] ?? '{}'));
            foreach (extension_manifest_links($manifest) as $link) {
                $enabled = $config['_entries'][$link->id] ?? ($defaults[$link->id] ?? true);
                if ($enabled === true) $links[$link->surface][] = $link;
            }
        } catch (Throwable $error) { error_log('extension links '.$id.' failed: '.$error->getMessage()); }
    }
    $cache[$key] = $links;
    return $links[$surface] ?? [];
}

function extension_render_links(string $surface, ?array $viewer = null, array $view = []): string
{
    $html = '';
    $links = [];
    foreach (extension_declared_links($surface) as $link) {
        $visible = match ($link->when) {
            'guest' => $viewer === null,
            'member' => $viewer !== null,
            'admin' => ($viewer['role'] ?? null) === 'admin',
            default => true,
        };
        if (!$visible) continue;
        $links[$link->id] ??= $link;
    }
    if (in_array($surface, ['navigation.primary','admin.navigation'], true)) {
        extension_runtime_load(null, 'navigation_links', 'navigation_links');
        foreach (extension_registry()['navigation_links'][$surface] ?? [] as $entry) {
            if (!extension_plugin_degraded($entry['plugin'])) $links[$entry['link']->id] ??= $entry['link'];
        }
    }
    uasort($links, static fn(ExtensionLink|NavigationLink $a, ExtensionLink|NavigationLink $b): int => ($b->priority <=> $a->priority) ?: ($a->id <=> $b->id));
    $context = [
        'viewer_id'=>$viewer['id'] ?? null,
        'topic_id'=>$view['topic']['id'] ?? null,
        'category_id'=>$view['category']['id'] ?? $view['topic']['category_id'] ?? null,
        'profile_username'=>$view['profile']['username'] ?? null,
    ];
    foreach ($links as $link) {
        $href = $link instanceof ExtensionLink ? $link->url($context) : $link->href;
        if ($href !== null) $html .= '<a class="extension-link extension-link-'.e($link->id).'" href="'.e($href).'">'.e($link->label).'</a>';
    }
    return $html;
}









/** Namespaced, manifest-declared plugin-to-plugin events. */


















function &extension_registry(): array
{
    static $registry;
    $registry ??= array_fill_keys(array_values(extension_manifest_hook_keys()), []) + [
        'plugins'=>[], 'routes'=>[], 'signals'=>[], 'assets'=>[], 'commands'=>[], 'policies'=>[], 'services'=>[],
        'post_actions'=>[], 'post_action_providers'=>[], 'post_views'=>[], 'topic_title_suffixes'=>[],
        'topic_list_columns'=>[], 'profile_tabs'=>[], 'public_profile_tabs'=>[], 'notification_tabs'=>[],
        'notification_presenters'=>[], 'avatar_providers'=>[], 'seo_providers'=>[], 'authentication_providers'=>[], 'navigation_links'=>[], 'admin_pages'=>[], 'tasks'=>[], 'search'=>[], 'user_fields'=>[],
    ];
    return $registry;
}

function extension_config_decode(string $json): array
{
    $cacheable = $json !== '' && strlen($json) <= 16384;
    $state =& request_cache_state();
    $cache =& $state['@extension-config-decoded'];
    $cache ??= [];
    if ($cacheable && isset($cache[$json])) {
        // A successful decode also clears an earlier JSON error.
        if (json_last_error() !== JSON_ERROR_NONE) json_decode('null', true);
        return $cache[$json];
    }
    $config = json_decode($json, true);
    $config = is_array($config) ? $config : [];
    if ($cacheable && json_last_error() === JSON_ERROR_NONE) {
        $cache[$json] = $config;
        if (count($cache) > 128) unset($cache[array_key_first($cache)]);
    }
    return $config;
}

/** @internal One bounded owner for manifest fingerprints and their derived metadata. */
function &extension_manifest_metadata(array $manifest): array
{
    $state =& request_cache_state();
    $cache =& $state['@extension-manifest-metadata'];
    $cache ??= [];
    $id = is_string($manifest['id'] ?? null) ? $manifest['id'] : '';
    // The ID selects a bucket only; live replacements must compare the complete array.
    if (isset($cache[$id]) && $cache[$id]['manifest'] === $manifest) return $cache[$id];
    $cache[$id] = ['manifest'=>$manifest, 'fingerprint'=>hash('sha256', serialize($manifest)), 'values'=>[]];
    if (count($cache) > 128) unset($cache[array_key_first($cache)]);
    return $cache[$id];
}

function extension_manifest_hook_keys(): array
{
    static $map = ['boot'=>'boot', 'middleware'=>'middleware', 'slot'=>'slots', 'preload'=>'preloads', 'event'=>'events', 'renderer'=>'renderers', 'filter'=>'filters', 'selection'=>'selections', 'read_transform'=>'read_transforms', 'view'=>'views'];
    return $map;
}

function extension_validate_priority(int $priority): void
{
    if ($priority < -1000 || $priority > 1000) throw new InvalidArgumentException('Invalid plugin priority.');
}

/**
 * Shared ordering for registry entries: higher priority first, then plugin id
 * as a stable tiebreaker. Centralised so every registrar sorts identically.
 */
function extension_compare_priority(array $a, array $b): int
{
    return ($b['priority'] <=> $a['priority']) ?: (($a['plugin'] ?? '') <=> ($b['plugin'] ?? ''));
}

function extension_manifest_hooks(array $manifest, string $kind): array
{
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    return LiteBBSExtensionRuntime::extension_manifest_hooks($manifest, $kind);
}

/** Slots explicitly safe to include in an anonymous public-page cache. */
function extension_manifest_anonymous_cache_slots(array $manifest): array
{
    $slots = $manifest['anonymous_cache_slots'] ?? [];
    if (!is_array($slots) || !array_is_list($slots) || count($slots) > 64) {
        throw new RuntimeException('Plugin anonymous_cache_slots declaration must be a list.');
    }
    $declared = extension_manifest_hooks($manifest, 'slot');
    foreach ($slots as $slot) {
        if (!is_string($slot) || !in_array($slot, $declared, true)) {
            throw new RuntimeException('Anonymous cache slot must also be declared as a plugin slot.');
        }
    }
    if (count($slots) !== count(array_unique($slots))) throw new RuntimeException('Duplicate anonymous cache slot declaration.');
    return $slots;
}

function extension_manifest_assets(array $manifest): ?array
{
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    return LiteBBSExtensionRuntime::extension_manifest_assets($manifest);
}

function extension_asset_pages(array $pages): array
{
    static $allowed = ['all','manual','home','category','topic.view','topic.create','post.edit','account.login','account.register','profile','member','search','messages','plugin','admin'];
    if (!$pages || count($pages) > 16) throw new InvalidArgumentException('Invalid plugin asset page declaration.');
    foreach ($pages as $page) if (!is_string($page) || !in_array($page, $allowed, true)) throw new InvalidArgumentException('Invalid plugin asset page declaration.');
    return array_values(array_unique($pages));
}

function extension_asset_matches(array $asset, string $path): bool
{
    $surfaces = ['all'];
    if ($path === '/new') $surfaces[] = 'topic.create';
    elseif (preg_match('~^/p/[0-9]+/edit$~', $path)) $surfaces[] = 'post.edit';
    elseif (str_starts_with($path, '/plugin/') || extension_public_route_plugin($path) !== null) $surfaces[] = 'plugin';
    elseif ($path === '/admin' || str_starts_with($path, '/admin/')) $surfaces[] = 'admin';
    else $surfaces[] = theme_asset_surface($path);
    return (bool)array_intersect($asset['pages'] ?? ['all'], $surfaces);
}

function extension_declared_assets(?string $onlyPlugin = null): array
{
    static $assets = [];
    $version = cache_version('plugins');
    $key = $version.':'.($onlyPlugin ?? '*');
    if (!isset($assets[$key])) {
        $declared = [];
        foreach (extension_runtime_plugins() as $record) {
            $id = (string)($record['name'] ?? '');
            if ($onlyPlugin !== null && $id !== $onlyPlugin) continue;
            if (!preg_match('/^[a-z][a-z0-9_-]{1,31}$/', $id)) continue;
            try {
                $manifest = extension_plugin_manifest($id);
                if ($manifest === null) continue;
                foreach (extension_manifest_assets($manifest) ?? [] as $asset) {
                    $declared[] = ['plugin'=>$id] + $asset;
                }
            } catch (Throwable $error) {
                error_log('extension assets '.$id.' failed: '.$error->getMessage());
            }
        }
        $assets[$key] = array_values($declared);
    }
    return $assets[$key];
}

function extension_config_value_valid(mixed $value, int $depth = 0): bool
{
    if ($depth > 12) return false;
    if ($value === null || is_bool($value) || is_int($value) || is_float($value) || is_string($value)) return true;
    if (!is_array($value)) return false;
    foreach ($value as $key => $item) if ((!is_int($key) && (!is_string($key) || strlen($key) > 128)) || !extension_config_value_valid($item, $depth + 1)) return false;
    return true;
}

function extension_plugin_manifest(string $id): ?array
{
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    return LiteBBSExtensionRuntime::extension_plugin_manifest($id);
}

function extension_enabled_plugins(): array
{
    return cached('extensions:v1:'.cache_version('plugins'), 60, static function (): array {
        return h('SELECT name,version,config_json FROM plugins WHERE enabled=1')->fetchAll();
    });
}

function extension_runtime_plugins(): array
{
    static $eligible = [];
    $generation = cache_version('plugins');
    if (isset($eligible[$generation])) return $eligible[$generation];
    $runtimeKey = 'runtime-plugins:v1:'.$generation;
    $shared = read_cache($runtimeKey, extension_live_ttl());
    if (is_array($shared) && is_array($shared[0] ?? null)) return $eligible[$generation] = $shared[0];
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    return $eligible[$generation] = LiteBBSExtensionRuntime::extension_runtime_plugins();
}

function extension_candidate_plugins(string $kind, ?string $hook): array
{
    if ($hook === null) return extension_runtime_plugins();
    $security = in_array($kind, ['policies', 'authentication_providers'], true);
    if ($security ? extension_enabled_plugins() === [] : extension_runtime_plugins() === []) return [];
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    return LiteBBSExtensionRuntime::extension_candidate_plugins($kind, $hook);
}

function extension_has_slot_plugins(string ...$slots): bool
{
    foreach ($slots as $slot) {
        if (extension_candidate_plugins('slot', $slot) !== []) return true;
    }
    return false;
}

function extension_validate_public_plugin_route(string $id, array $methods, string $pattern): void
{
    if (!$methods || array_diff($methods, ['GET','HEAD','POST','PUT','PATCH','DELETE','OPTIONS']) || count($methods) !== count(array_unique($methods))) throw new InvalidArgumentException('Invalid plugin route methods.');
    if (str_contains($pattern, "\0") || preg_match('/[\r\n]/', $pattern) || !preg_match('~^(.)(.*)\\1([a-z]*)$~sD', $pattern, $match)) throw new InvalidArgumentException('Invalid plugin route pattern.');
    $manifest = extension_plugin_manifest($id);
    $prefix = is_array($manifest) ? extension_manifest_public_route_prefix($manifest) : null;
    if ($prefix === null) throw new InvalidArgumentException('Plugin must declare a public_route_prefix before registering front-end routes.');
    $body = $match[2];
    if (!preg_match('~^\^/'.preg_quote($prefix, '~').'(?:/|\$)~', $body) || !str_ends_with($body, '$') || str_contains($body, '|') || @preg_match($pattern, '') === false) throw new InvalidArgumentException('Plugin routes must be exact routes within their declared public prefix.');
}

function extension_public_route_plugin(string $path): ?string
{
    if (preg_match('~^/(?:forum-[0-9]+|(?:topic|category)-[0-9]+(?:-[0-9]+)?)$~D', $path)) return null;
    if (!preg_match('~^/([a-z][a-z0-9-]{1,63})(?:/|$)~', $path, $match)) return null;
    $prefix = $match[1];
    // These built-in namespaces can never be valid V2 plugin prefixes. Avoid
    // loading the enabled-plugin registry on every normal forum request.
    if (in_array($prefix, extension_reserved_route_prefixes(), true)) return null;
    static $maps = [];
    $version = cache_version('plugins');
    if (!isset($maps[$version])) {
        $maps[$version] = (static function (): array {
            $map = [];
            foreach (extension_runtime_plugins() as $record) {
                $id = (string)($record['name'] ?? '');
                if (!preg_match('/^[a-z][a-z0-9_-]{1,31}$/', $id)) continue;
                try {
                    $manifest = extension_plugin_manifest($id);
                    $declared = is_array($manifest) ? extension_manifest_public_route_prefix($manifest) : null;
                    if ($declared === null) continue;
                    if (isset($map[$declared])) {
                        error_log('duplicate public plugin route prefix: '.$declared);
                        $map[$declared] = '';
                    } else $map[$declared] = $id;
                } catch (Throwable $error) {
                    error_log('extension manifest '.$id.' failed: '.$error->getMessage());
                }
            }
            return $map;
        })();
    }
    $owner = (string)($maps[$version][$prefix] ?? '');
    return $owner !== '' ? $owner : null;
}

function extension_plugin_asset_response(string $plugin, string $asset): \LiteBBS\Framework\Response
{
    if (!preg_match('/^[a-z][a-z0-9_-]{1,31}$/', $plugin) || $asset === '' || str_contains($asset, "\0")) return new \LiteBBS\Framework\Response('Not Found', 404);
    if (!isset(extension_runtime_plugins()[$plugin])) return new \LiteBBS\Framework\Response('Not Found', 404);

    $manifest = extension_plugin_manifest($plugin);
    if (!is_array($manifest) || ($manifest['schema'] ?? null) !== 1 || ($manifest['id'] ?? '') !== $plugin) return new \LiteBBS\Framework\Response('Not Found', 404);
    $assets = extension_manifest_assets($manifest);
    $type = null;
    foreach ($assets ?? [] as $entry) {
        if (($entry['path'] ?? '') === $asset && in_array($entry['type'] ?? '', ['css', 'js'], true)) { $type = $entry['type']; break; }
    }
    if ($type === null) return new \LiteBBS\Framework\Response('Not Found', 404);

    $file = extension_secure_runtime_file(LITEBBS_ROOT.'/plugins/'.$plugin, $asset);
    if ($file === null) return new \LiteBBS\Framework\Response('Not Found', 404);
    return extension_asset_http_response($type, asset_version($file), static fn() => file_get_contents($file));
}

function extension_resolve_service(string $service, callable $defaultFactory, \LiteBBS\Framework\Container $container): object
{
    $contract = extension_service_contract($service);
    extension_runtime_load(null, 'services', $service);
    $entries = extension_registry()['services'][$service] ?? [];
    if (count($entries) > 1) usort($entries, 'extension_compare_priority');
    $replacements = array_values(array_filter($entries, static fn(array $entry):bool => $entry['mode'] === 'replace'));
    if (count($replacements) > 1) throw new RuntimeException('Multiple plugins replace service '.$service.': '.implode(', ', array_column($replacements, 'plugin')));
    $instance = $replacements ? ($replacements[0]['factory'])($container) : $defaultFactory($container);
    if (!$instance instanceof $contract) throw new RuntimeException('Service '.$service.' must implement '.$contract.'.');
    foreach (array_reverse(array_values(array_filter($entries, static fn(array $entry):bool => $entry['mode'] === 'decorate'))) as $entry) {
        $instance = ($entry['factory'])($instance, $container);
        if (!$instance instanceof $contract) throw new RuntimeException('Service decorator '.$entry['plugin'].' must return '.$contract.'.');
    }
    return $instance;
}

function extension_bind_core_services(\LiteBBS\Framework\Container $container): void
{
    $bindings = [
        TopicViewCounter::class => ['topic-view-counter', static fn(): TopicViewCounter => topic_view_counter_from_environment()],
    ];
    foreach ($bindings as $contract=>[$service, $defaultFactory]) {
        if ($container->has($contract)) continue;
        $container->set($contract, static fn(\LiteBBS\Framework\Container $container): object => extension_resolve_service($service, $defaultFactory, $container));
    }
}

function extension_asset_http_response(string $type, string $version, callable $read, string $unversionedCache = 'public, max-age=3600'): \LiteBBS\Framework\Response
{
    $etag = '"'.$version.'"';
    $cacheControl = isset($_GET['v']) && is_string($_GET['v']) && hash_equals($version, $_GET['v'])
        ? 'public, max-age=31536000, immutable'
        : $unversionedCache;
    if (request_etag_matches($etag)) {
        return (new \LiteBBS\Framework\Response('', 304))
            ->header('ETag', $etag)
            ->header('Cache-Control', $cacheControl);
    }
    $body = $read();
    if (!is_string($body)) return new \LiteBBS\Framework\Response('Not Found', 404);
    return (new \LiteBBS\Framework\Response($body))
        ->header('Content-Type', $type === 'js' ? 'application/javascript; charset=utf-8' : 'text/css; charset=utf-8')
        ->header('ETag', $etag)
        ->header('Cache-Control', $cacheControl)
        ->header('X-Content-Type-Options', 'nosniff');
}

function extension_route_options(array $methods, array $options): array
{
    $unknown = array_diff(array_keys($options), ['auth', 'csrf']);
    if ($unknown) throw new InvalidArgumentException('Unknown plugin route option.');
    $auth = (string)($options['auth'] ?? 'public');
    if (!in_array($auth, ['public', 'user', 'moderator', 'admin'], true)) throw new InvalidArgumentException('Invalid plugin route authorization.');
    $unsafeMethods = array_diff($methods, ['GET', 'HEAD', 'OPTIONS']);
    if ($unsafeMethods && $methods !== ['POST']) throw new InvalidArgumentException('Plugin state-changing routes must be POST-only.');
    $csrf = $unsafeMethods ? true : (bool)($options['csrf'] ?? false);
    if ($csrf && $methods !== ['POST']) throw new InvalidArgumentException('Plugin CSRF enforcement requires a POST-only route.');
    return ['auth'=>$auth, 'csrf'=>$csrf];
}

function extension_authorize_route(array $options): void
{
    $auth = (string)($options['auth'] ?? 'public');
    if ($auth === 'admin') {
        admin();
    } elseif ($auth !== 'public') {
        $user = current_user();
        if (!$user) redirect('/login');
        if ($auth === 'moderator' && !in_array((string)($user['role'] ?? ''), ['moderator', 'admin'], true)) fail(403, '无权访问');
    }
    if (!empty($options['csrf'])) require_post();
}

function extension_runtime_load(?string $onlyPlugin = null, ?string $hookKind = null, ?string $hook = null): array
{
    if (extension_runtime_plugins() === []) return extension_registry()['plugins'];
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    return LiteBBSExtensionRuntime::extension_runtime_load($onlyPlugin, $hookKind, $hook);
}

function extension_runtime_register_routes(\LiteBBS\Framework\Router $router, ?string $onlyPlugin = null): void
{
    extension_runtime_load($onlyPlugin);
    $registry =& extension_registry();
    if (!$registry['routes'] && !$registry['admin_pages']) return;
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    LiteBBSExtensionRuntime::extension_runtime_register_routes($router, $onlyPlugin);
}

function extension_plugin_config_values(array $config, array $schema): array
{
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    return LiteBBSExtensionRuntime::extension_plugin_config_values($config, $schema);
}

function extension_require_asset(string $plugin, string $path): void
{
    if (!preg_match('/^[a-z][a-z0-9_-]{1,31}$/', $plugin) || !preg_match('~^[A-Za-z0-9_-]+(?:/[A-Za-z0-9._-]+)*\.(?:css|js)$~', $path)) {
        throw new InvalidArgumentException('Invalid required plugin asset.');
    }
    foreach (extension_declared_assets($plugin) as $asset) {
        if (($asset['plugin'] ?? '') !== $plugin || ($asset['path'] ?? '') !== $path) continue;
        $state =& request_cache_state();
        $state['@extension-assets:'.$plugin.'|'.$path] = true;
        return;
    }
    throw new RuntimeException('Plugin asset must be declared before it can be required.');
}

function extension_asset_required(string $plugin, string $path): bool
{
    $state =& request_cache_state();
    return !empty($state['@extension-assets:'.$plugin.'|'.$path]);
}

function extension_request_before(\LiteBBS\Framework\Request $request): ?\LiteBBS\Framework\Response
{
    if (extension_runtime_plugins() === []) return null;
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    return LiteBBSExtensionRuntime::extension_request_before($request);
}

function extension_request_boot(\LiteBBS\Framework\Request $request): void
{
    if (extension_runtime_plugins() === []) return;
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    LiteBBSExtensionRuntime::extension_request_boot($request);
}

function extension_plugin_management_path(string $id, ?string $declaredPath = null): ?string
{
    $page = extension_plugin_management_page($id, null, $declaredPath);
    if ($page === null) return null;
    return '/admin/plugins?plugin='.rawurlencode($id).'&page='.rawurlencode((string)$page['management_page']);
}

function extension_plugin_management_page(string $id, ?string $pageName = null, ?string $declaredPath = null): ?array
{
    if (!preg_match('/^[a-z][a-z0-9_-]{1,31}$/', $id)) return null;
    if ($pageName !== null && !preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $pageName)) return null;
    if (!isset(extension_runtime_load($id)[$id])) return null;
    $fallback = null;
    foreach (extension_registry()['admin_pages'] as $page) {
        if (($page['plugin'] ?? '') !== $id || empty($page['plugin_management'])) continue;
        if ($declaredPath !== null && (($page['management_page'] ?? '') === $declaredPath || ($page['path'] ?? '') === $declaredPath)) return $page;
        if ($pageName !== null && ($page['management_page'] ?? '') === $pageName) return $page;
        if (!empty($page['plugin_management_default'])) $fallback = $page;
        elseif ($fallback === null) $fallback = $page;
    }
    if ($declaredPath !== null) throw new RuntimeException('Plugin admin_path is not registered through the management page API.');
    return $pageName === null ? $fallback : null;
}

function extension_slot(string $slot, array $view = []): string
{
    // Fail fast when nothing can render here. Sites without plugin slots then
    // avoid all per-post bookkeeping; declared link surfaces still render.
    $entries = extension_candidate_plugins('slot', $slot);
    $linkSurface = in_array($slot, ExtensionLink::SURFACES, true);
    if ($entries === [] && !$linkSurface) return '';

    $registry =& extension_registry();
    extension_runtime_load(null, 'slot', $slot);
    $entries = $registry['slots'][$slot] ?? [];
    $html = $linkSurface ? extension_render_links($slot, $view['viewer'] ?? $view['user'] ?? null, $view) : '';
    foreach ($entries as $entry) {
        if (extension_plugin_degraded($entry['plugin'])) continue;
        $started = microtime(true);
        $beforeSql=(int)(request_cache_state()['@sql-count']??0);
        try {
            $output = ($entry['renderer'])($view);
            if (!is_string($output)) throw new RuntimeException('Plugin slot must return HTML text.');
            if (strlen($output) > 1048576 || strlen($html) + strlen($output) > 1048576) throw new RuntimeException('Plugin slot output exceeds 1 MiB.');
            $html .= $output;
            if ((microtime(true) - $started) > LITEBBS_EXTENSION_SYNC_CALLBACK_MAX_SECONDS) { error_log('plugin slot '.$entry['plugin'].' exceeded 10ms budget'); extension_plugin_failure($entry['plugin']); }
            extension_metric_observe($entry['plugin'],'slot.'.$slot,(microtime(true)-$started)*1000,(int)(request_cache_state()['@sql-count']??0)-$beforeSql,false);
        } catch (Throwable $error) {
            extension_metric_observe($entry['plugin'],'slot.'.$slot,(microtime(true)-$started)*1000,(int)(request_cache_state()['@sql-count']??0)-$beforeSql,true);
            error_log('plugin slot '.$entry['plugin'].' failed: '.$error->getMessage());
            extension_plugin_failure($entry['plugin']);
        }
    }
    return $html;
}

function extension_preload(string $slot, array $view = []): void
{
    if (extension_candidate_plugins('preload', $slot) === []) return;
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    LiteBBSExtensionRuntime::extension_preload($slot, $view);
}

function extension_emit_signal(string $publisher, string $signal, array $payload = []): void
{
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    LiteBBSExtensionRuntime::extension_emit_signal($publisher, $signal, $payload);
}

// The core write paths call this inside their transaction. Listener errors must escape.
function extension_event_or_fail(string $event, array $payload): void
{
    extension_validate_hook_payload($event,$payload);
    $registry =& extension_registry();
    extension_runtime_load(null, 'event', $event);
    foreach ($registry['events'][$event] ?? [] as $entry) {
        if (extension_plugin_degraded($entry['plugin'])) continue;
        try {
            ($entry['listener'])($payload);
        } catch (Throwable $error) {
            extension_plugin_failure($entry['plugin']);
            throw new RuntimeException('Plugin event '.$entry['plugin'].' failed.', 0, $error);
        }
    }
}

function extension_event_sync(string $event, array $payload): void
{
    extension_validate_hook_payload($event,$payload);
    extension_runtime_load(null, 'event', $event);
    $listeners=extension_registry()['events'][$event] ?? [];
    // Deprecated events only need a warning when a legacy listener still handles
    // them; otherwise the dispatch is a no-op and would flood the log on every delete.
    $contract=extension_hook_contract('event',$event);static $deprecated=[];if($listeners&&!empty($contract['sensitive'])&&!isset($deprecated[$event])){$deprecated[$event]=true;error_log('deprecated sensitive extension event dispatched: '.$event);}
    foreach ($listeners as $entry) {
        if (extension_plugin_degraded($entry['plugin'])) continue;
        $started=microtime(true);
        try { ($entry['listener'])($payload); if((microtime(true)-$started)>LITEBBS_EXTENSION_SYNC_CALLBACK_MAX_SECONDS){error_log('plugin sync event '.$entry['plugin'].' exceeded 10ms budget');extension_plugin_failure($entry['plugin']);} }
        catch (\LiteBBS\Framework\ResponseHalt $error) { extension_plugin_failure($entry['plugin']); throw $error; }
        catch (Throwable $error) { error_log('plugin sync event '.$entry['plugin'].' failed: '.$error->getMessage()); extension_plugin_failure($entry['plugin']); throw new RuntimeException('Plugin event '.$entry['plugin'].' failed.', 0, $error); }
    }
}

function extension_event_async(string $event, array $payload, int $delaySeconds = 0): void
{
    try {
        extension_enqueue_async_event($event, $payload, $delaySeconds);
    } catch (Throwable $error) {
        error_log('plugin async event '.$event.' enqueue failed: '.$error->getMessage());
    }
}

// Use this inside a write transaction when enqueue errors must roll back the write.
function extension_enqueue_async_event(string $event, array $payload, int $delaySeconds = 0): void
{
    extension_validate_async_event_payload($event,$payload);
    
    if (!extension_config_value_valid($payload)) throw new InvalidArgumentException('Async plugin event payload must be JSON-compatible.');
    if (!extension_has_listeners('event', $event)) return;
    enqueue_outbox_event($event, $payload, max(0, min(86400, $delaySeconds)));
}

function extension_enqueue_async_events(string $event, array $payloads, int $delaySeconds = 0): void
{
    if (!$payloads) return;
    foreach ($payloads as $payload) {
        if (!is_array($payload)) throw new InvalidArgumentException('Async plugin event payload must be an array.');
        extension_validate_async_event_payload($event, $payload);
        if (!extension_config_value_valid($payload)) throw new InvalidArgumentException('Async plugin event payload must be JSON-compatible.');
    }
    if (!extension_has_listeners('event', $event)) return;
    enqueue_outbox_events($event, $payloads, max(0, min(86400, $delaySeconds)));
}

function extension_has_listeners(string $kind, string $hook): bool
{
    static $known = [];
    $key = cache_version('plugins').':'.$kind.':'.$hook;
    if (array_key_exists($key, $known)) return $known[$key];
    return $known[$key] = (bool)extension_candidate_plugins($kind, $hook);
}

/**
 * Returns sorted event listeners for a given event. Intended for consumers
 * (core, admin, workers) that must not touch the registry array directly.
 */
function extension_event_listeners(string $event): array
{
    extension_runtime_load(null, 'event', $event);
    return extension_registry()['events'][$event] ?? [];
}

/**
 * Returns admin pages registered by plugins. Intended for consumers (admin)
 * that must not touch the registry array directly.
 */
function extension_admin_pages(): array
{
    extension_runtime_load(null, null, null);
    return extension_registry()['admin_pages'] ?? [];
}

function extension_render_post_body(string $markdown, array $context = []): string
{
    $registry =& extension_registry();
    extension_runtime_load(null, 'renderer', 'post.markdown');
    foreach ($registry['renderers']['post.markdown'] ?? [] as $entry) {
        if (extension_plugin_degraded($entry['plugin'])) continue;
        $started = microtime(true);
        try {
            $html = ($entry['renderer'])($markdown, $context);
            if (!is_string($html) || strlen($html) > 1048576) throw new RuntimeException('Post renderer returned invalid output.');
            if ((microtime(true) - $started) > LITEBBS_EXTENSION_SYNC_CALLBACK_MAX_SECONDS) {
                error_log('plugin renderer '.$entry['plugin'].' exceeded 10ms budget');
                extension_plugin_failure($entry['plugin']);
            }
            return extension_filter('post.rendered', $html, $context + ['markdown'=>$markdown]);
        } catch (Throwable $error) {
            error_log('plugin renderer '.$entry['plugin'].' failed: '.$error->getMessage());
            extension_plugin_failure($entry['plugin']);
        }
    }
    return extension_filter('post.rendered', render_md($markdown), $context + ['markdown'=>$markdown]);
}

function extension_filter(string $filter, string $value, array $context = []): string
{
    if (extension_runtime_plugins() === []) return $value;
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    return LiteBBSExtensionRuntime::extension_filter($filter, $value, $context);
}

function extension_invalidate(string $key): void
{
    invalidate($key);
    invalidate('extension-read-pages');
}

function extension_plugin_degraded(string $id, bool $fresh = false): bool
{
    static $requestState = [];
    if (!$fresh && array_key_exists($id, $requestState)) return $requestState[$id];
    $redis = redis_cache_client();
    if (!$redis) return $requestState[$id] = false;
    try { return $requestState[$id] = (bool)$redis->get(shared_cache_key('plugin-degraded:'.$id)); }
    catch (Throwable $error) { cache_error('plugin health read failed: '.$error->getMessage()); return $requestState[$id] = false; }
}

function extension_plugin_failure(string $id): void
{
    $redis = redis_cache_client();
    if (!$redis) return;
    try { $key=shared_cache_key('plugin-failures:'.$id);$count=(int)$redis->incr($key);if($count===1)$redis->expire($key,60);if($count>=3)$redis->setex(shared_cache_key('plugin-degraded:'.$id),60,'1'); }
    catch (Throwable $error) { cache_error('plugin health write failed: '.$error->getMessage()); }
}

/** With no request path, return only explicitly required assets for a fragment. */
function extension_asset_handles(?string $requestPath, ?string $onlyPlugin = null, ?string $type = null): array
{
    $handles = [];
    $bundleTypes = [];
    foreach (extension_declared_assets($onlyPlugin) as $asset) {
        if ($type !== null && $asset['type'] !== $type) continue;
        if (!extension_asset_required($asset['plugin'], $asset['path']) && ($requestPath === null || !extension_asset_matches($asset, $requestPath))) continue;
        if (($requestPath === null || $onlyPlugin === null) && $asset['common']) {
            $bundle = ExtensionAssetBundle::forType($asset['type']);
            if ($bundle->contains($asset)) {
                $bundleTypes[$asset['type']] = $bundle->url();
                continue;
            }
        }
        $file = extension_secure_runtime_file(LITEBBS_ROOT.'/plugins/'.$asset['plugin'], $asset['path']);
        if ($file === null) continue;
        $url = '/plugin-assets/'.rawurlencode($asset['plugin']).'/'.implode('/', array_map('rawurlencode', explode('/', $asset['path']))).'?v='.asset_version($file);
        $handles[] = ['type'=>$asset['type'], 'url'=>$url];
    }
    $common = [];
    foreach ($bundleTypes as $kind => $url) $common[] = ['type'=>$kind, 'url'=>$url];
    return array_merge($common, $handles);
}



function extension_stylesheets(string $requestPath, ?string $onlyPlugin = null): string
{
    $html = '';
    foreach (extension_asset_handles($requestPath, $onlyPlugin, 'css') as $asset) $html .= '<link rel="stylesheet" href="'.e($asset['url']).'">';
    return $html;
}

function extension_javascripts(string $requestPath, ?string $onlyPlugin = null): string
{
    $html = '';
    foreach (extension_asset_handles($requestPath, $onlyPlugin, 'js') as $asset) $html .= '<script src="'.e($asset['url']).'" defer></script>';
    return $html;
}


// ===== plugin-migrations.php =====

function plugin_require_trusted_execution(): void
{
    if (getenv('LITEBBS_ALLOW_TRUSTED_PLUGINS', true) !== '1') {
        throw new RuntimeException('Set LITEBBS_ALLOW_TRUSTED_PLUGINS=1 after reviewing the plugin PHP code.');
    }
}

// Serialize schema and lifecycle changes because table prefixes can overlap across IDs.
const LITEBBS_PLUGIN_LIFECYCLE_LOCK = 'litebbs:plugin-lifecycle';

function plugin_apply_migrations(PDO $pdo,string $id,string $pluginDirectory,array $manifest,?callable $logger=null,?bool $enabledAfter=null,bool $allowPending=false,bool $approvedByAdmin=false): array
{
    require_once __DIR__.'/../scripts/runtime-plugins.php';
    return LiteBBSPluginLifecycle::migrate($pdo, $id, $pluginDirectory, $manifest, $logger, $enabledAfter, $allowPending, $approvedByAdmin);
}

function plugin_set_enabled_state(PDO $pdo,string $id,bool $enabled): void
{
    require_once __DIR__.'/../scripts/runtime-plugins.php';
    LiteBBSPluginLifecycle::setEnabled($pdo, $id, $enabled);
}


// ===== extension-platform.php =====

const LITEBBS_EXTENSION_PLATFORM_VERSION = '2.1';

function extension_semver_valid(string $version): bool
{
    return preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/', $version) === 1;
}

function extension_version_satisfies(string $version, string $constraint): bool
{
    static $cache = [];
    $key = $version."\0".$constraint;
    if (array_key_exists($key, $cache)) return $cache[$key];
    if (!extension_semver_valid($version) || trim($constraint) === '') return $cache[$key] = false;
    foreach (preg_split('/\s+/', trim($constraint)) ?: [] as $term) {
        if (!preg_match('/^(\^|~|>=|<=|>|<|=)?(\d+\.\d+(?:\.\d+)?)$/', $term, $match)) return $cache[$key] = false;
        $operator = $match[1] ?: '=';
        $target = substr_count($match[2], '.') === 1 ? $match[2].'.0' : $match[2];
        if ($operator === '^') {
            $parts = array_map('intval', explode('.', $target));
            $upper = $parts[0] > 0 ? ($parts[0] + 1).'.0.0' : '0.'.($parts[1] + 1).'.0';
            if (!version_compare($version, $target, '>=') || !version_compare($version, $upper, '<')) return $cache[$key] = false;
        } elseif ($operator === '~') {
            $parts = array_map('intval', explode('.', $target));
            if (!version_compare($version, $target, '>=') || !version_compare($version, $parts[0].'.'.($parts[1] + 1).'.0', '<')) return $cache[$key] = false;
        } elseif (!version_compare($version, $target, $operator === '=' ? '==' : $operator)) return $cache[$key] = false;
    }
    return $cache[$key] = true;
}

function extension_core_capabilities(): array
{
    static $caps = [
        'admin.pages'=>'1.1.0', 'admin.plugin-pages'=>'1.0.0', 'forms'=>'1.0.0', 'jobs'=>'1.0.0', 'metrics'=>'1.0.0',
        'uploads'=>'1.0.0', 'notifications'=>'1.0.0', 'search'=>'1.0.0', 'user.fields'=>'1.0.0',
        'theme.views'=>'1.0.0', 'events.strict'=>'1.0.0', 'request.context'=>'1.0.0', 'request.middleware'=>'1.0.0',
        'response.json'=>'1.0.0', 'slots.expanded'=>'1.0.0',
    ];
    return $caps;
}

function extension_manifest_relationships(array $manifest): array
{
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    return LiteBBSExtensionRuntime::extension_manifest_relationships($manifest);
}

function extension_installed_plugin_versions(): array
{
    static $cache = [];
    $v = cache_version('plugins');
    if (isset($cache[$v])) return $cache[$v];
    $versions = [];
    foreach (h('SELECT name,version,enabled FROM plugins')->fetchAll() as $row) $versions[(string)$row['name']] = ['version'=>(string)$row['version'], 'enabled'=>(bool)$row['enabled']];
    return $cache[$v] = $versions;
}

function extension_dependency_report(string $id, array $manifest, bool $requireEnabled = true, ?array $installed = null, bool $checkReverseConflicts = true): array
{
    if (!class_exists(LiteBBSExtensionRuntime::class, false)) require_once __DIR__.'/../scripts/runtime-extension.php';
    return LiteBBSExtensionRuntime::extension_dependency_report($id, $manifest, $requireEnabled, $installed, $checkReverseConflicts);
}

function extension_plugin_lifecycle(string $id, string $action, bool $preserveData = true, bool $approvedByAdmin = false): void
{
    require_once __DIR__.'/../scripts/runtime-plugins.php';
    LiteBBSPluginLifecycle::run($id, $action, $preserveData, $approvedByAdmin);
}

function extension_apply_plugin_lifecycle(string $id, string $action, bool $preserveData, bool $approvedByAdmin): void
{
    require_once __DIR__.'/../scripts/runtime-plugins.php';
    LiteBBSPluginLifecycle::apply($id, $action, $preserveData, $approvedByAdmin);
}

function extension_disable_plugin(string $id): void
{
    require_once __DIR__.'/../scripts/runtime-plugins.php';
    LiteBBSPluginLifecycle::disable($id);
}

function extension_plugin_tables_for_purge(string $id, ?string $installedVersion): array
{
    require_once __DIR__.'/../scripts/runtime-plugins.php';
    return LiteBBSPluginLifecycle::tablesForPurge($id, $installedVersion);
}

function extension_remove_plugin_storage(string $id): void
{
    require_once __DIR__.'/../scripts/runtime-plugins.php';
    LiteBBSPluginLifecycle::removeStorage($id);
}

function extension_preprocess_post_markdown(string $markdown, array $context = []): string
{
    if (str_contains($markdown, "\0") || strlen($markdown) > 48000) throw new InvalidArgumentException('Invalid post markdown source.');
    $markdown = extension_filter('post.markdown.source', $markdown, $context);
    if (str_contains($markdown, "\0") || strlen($markdown) > 48000) throw new RuntimeException('Plugin markdown preprocessing returned invalid source.');
    return $markdown;
}

/** Commands and policies affect writes or authorization, so failures must reach the caller. */
function extension_critical_callback(string $plugin, string $operation, callable $callback, array $arguments, int $maxQueries): mixed
{
    $started = microtime(true);
    $beforeSql = (int)(request_cache_state()['@sql-count'] ?? 0);
    try {
        $value = $callback(...$arguments);
        $queries = (int)(request_cache_state()['@sql-count'] ?? 0) - $beforeSql;
        if ($queries > $maxQueries) throw new RuntimeException('Plugin '.$operation.' exceeded its query budget.');
        if ((microtime(true) - $started) > LITEBBS_EXTENSION_SYNC_CALLBACK_MAX_SECONDS) throw new RuntimeException('Plugin '.$operation.' exceeded the 10ms callback budget.');
        extension_metric_observe($plugin, $operation, (microtime(true) - $started) * 1000, $queries, false);
        return $value;
    } catch (Throwable $error) {
        extension_metric_observe($plugin, $operation, (microtime(true) - $started) * 1000, (int)(request_cache_state()['@sql-count'] ?? 0) - $beforeSql, true);
        extension_plugin_failure($plugin);
        error_log('plugin '.$operation.' '.$plugin.' failed: '.$error->getMessage());
        throw new RuntimeException('Plugin '.$operation.' failed.', 0, $error);
    }
}

/** Rendering callbacks cannot query the database. Read providers may batch one query. */
function extension_item_callback(string $plugin, string $name, callable $callback, array $arguments, bool $allowSql = false): mixed
{
    $started = microtime(true);
    $beforeSql = (int)(request_cache_state()['@sql-count'] ?? 0);
    try {
        $value = $callback(...$arguments);
        $sqlCount = (int)(request_cache_state()['@sql-count'] ?? 0) - $beforeSql;
        if ($sqlCount > (int)$allowSql) throw new RuntimeException('Plugin '.$name.' exceeded its query budget.');
        if ((microtime(true) - $started) > LITEBBS_EXTENSION_SYNC_CALLBACK_MAX_SECONDS) throw new RuntimeException('Plugin '.$name.' exceeded the 10ms callback budget.');
        extension_metric_observe($plugin, 'item.'.$name, (microtime(true) - $started) * 1000, $sqlCount, false);
        return $value;
    } catch (Throwable $error) {
        extension_metric_observe($plugin, 'item.'.$name, (microtime(true) - $started) * 1000, (int)(request_cache_state()['@sql-count'] ?? 0) - $beforeSql, true);
        extension_plugin_failure($plugin);
        error_log('plugin '.$name.' '.$plugin.' failed: '.$error->getMessage());
        return null;
    }
}

function extension_purge_plugin(string $id, bool $deleteDirectory = true, bool $requireDisabled = false): void
{
    require_once __DIR__.'/../scripts/runtime-plugins.php';
    LiteBBSPluginLifecycle::purge($id, $deleteDirectory, $requireDisabled);
}











function extension_schedule_tasks(?int $timestamp=null): int
{
    require_once __DIR__.'/../scripts/runtime-jobs.php';
    return LiteBBSQueueWorker::schedule($timestamp);
}

function extension_process_jobs(int $limit=100): int
{
    require_once __DIR__.'/../scripts/runtime-jobs.php';
    return LiteBBSQueueWorker::process($limit);
}

function extension_replay_failed_job(int $failureId): void
{
    require_once __DIR__.'/../scripts/runtime-jobs.php';
    LiteBBSQueueWorker::replay($failureId);
}



function extension_metric_observe(string $id,string $operation,float $milliseconds,int $sqlCount=0,bool $error=false): void
{
    $state=&request_cache_state();$key='@plugin-metrics:'.$id;$metric=$state[$key]??['calls'=>0,'duration_ms'=>0.0,'sql_count'=>0,'errors'=>0];$metric['calls']++;$metric['duration_ms']+=$milliseconds;$metric['sql_count']+=$sqlCount;$metric['errors']+=$error?1:0;$state[$key]=$metric;
}

function extension_metric_snapshot(string $id): array
{
    $state=&request_cache_state();$metric=$state['@plugin-metrics:'.$id]??['calls'=>0,'duration_ms'=>0.0,'sql_count'=>0,'errors'=>0];$calls=max(1,(int)$metric['calls']);$cacheHits=(int)($state['@plugin-cache-hits:'.$id]??0);$cacheMisses=(int)($state['@plugin-cache-misses:'.$id]??0);$status=extension_plugin_degraded($id)?'degraded':'healthy';$redis=redis_cache_client();if($redis){try{$status=(string)($redis->get(shared_cache_key('plugin-status:'.$id))?:$status);}catch(Throwable $error){cache_error('plugin status read failed: '.$error->getMessage());}}return $metric+['average_ms'=>$metric['duration_ms']/$calls,'error_rate'=>$metric['errors']/$calls,'cache_hit_rate'=>($cacheHits+$cacheMisses)>0?$cacheHits/($cacheHits+$cacheMisses):null,'status'=>$status];
}







function extension_search(string $query,int $limit=20):array
{
    extension_runtime_load(null, 'search', 'search');
    $limit = max(1, min(50, $limit));
    $results = [];
    if (text_length($query) >= 2) {
        // SQLite 没有 MySQL 全文索引，退化为转义通配符后的 LIKE 匹配。
        $rows = \database_driver() === 'sqlite'
            ? h("SELECT plugin_name,title,url,LEFT(body,240) excerpt FROM plugin_search_documents WHERE title LIKE ? ESCAPE '\\' OR body LIKE ? ESCAPE '\\' ORDER BY updated_at DESC LIMIT ".$limit, ['%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query).'%', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query).'%'])->fetchAll()
            : h('SELECT plugin_name,title,url,LEFT(body,240) excerpt FROM plugin_search_documents WHERE MATCH(title,body) AGAINST (? IN NATURAL LANGUAGE MODE) ORDER BY updated_at DESC LIMIT '.$limit, [$query])->fetchAll();
        foreach ($rows as $item) {
            $results[] = ['plugin'=>$item['plugin_name'], 'title'=>$item['title'], 'url'=>$item['url'], 'excerpt'=>$item['excerpt']];
        }
    }
    foreach (extension_registry()['search'] as $provider) {
        if (count($results) >= $limit) break;
        if (extension_plugin_degraded($provider['plugin'])) continue;
        try {
            $items = extension_critical_callback($provider['plugin'], 'search', $provider['handler'], [$query, $limit - count($results)], 1);
            if (!is_array($items)) throw new RuntimeException('Plugin search provider must return an array.');
            foreach (array_slice($items, 0, $limit - count($results)) as $item) {
                if (!is_array($item) || !isset($item['title'], $item['url']) || !is_string($item['title']) || !is_string($item['url']) || text_length($item['title']) > 200 || !ExtensionLink::validHref($item['url'])) {
                    throw new RuntimeException('Plugin search provider returned an invalid result.');
                }
                $results[] = $item + ['plugin'=>$provider['plugin']];
            }
        } catch (Throwable $error) {
            // Search remains available when one optional provider fails.
        }
    }
    return $results;
}



function extension_markdown_renderer_diagnostics(): array
{
    extension_runtime_load(null,'renderer','post.markdown');$entries=extension_registry()['renderers']['post.markdown']??[];$active=null;$items=[];foreach($entries as $index=>$entry){$selected=$active===null&&!extension_plugin_degraded($entry['plugin']);if($selected)$active=$entry['plugin'];$items[]=['plugin'=>$entry['plugin'],'priority'=>$entry['priority'],'selected'=>$selected,'reason'=>$selected?'selected':($index===0?'degraded':'lower_priority')];}return ['active'=>$active,'conflict'=>count($entries)>1,'renderers'=>$items];
}
