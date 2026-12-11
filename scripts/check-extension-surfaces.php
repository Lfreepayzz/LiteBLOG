<?php
declare(strict_types=1);

// Use --plugin-fixtures to isolate persistence and health dependencies from core.
if (($argv[1] ?? '') === '--plugin-fixtures') {
    final class SurfaceRuntimeCache
    {
        public static array $values = [];
        public static function get(string $key, mixed &$value): bool
        {
            if (!array_key_exists($key, self::$values)) return false;
            $value = self::$values[$key];
            return true;
        }
        public static function put(string $key, mixed $value, int $ttl): void { self::$values[$key] = $value; }
    }
    class_alias(SurfaceRuntimeCache::class, 'LiteBBS\\Framework\\RuntimeCache');

    final class SurfaceRequest
    {
        public function __construct(
            public string $method, public string $path, public array $query, public array $post,
            public array $files, public array $cookies, public array $server, public array $headers
        ) {}
    }
    final class SurfaceResponse
    {
        private array $headers = [];
        public function __construct(public string $body = '', public int $status = 200) {}
        public function header(string $name, string $value): self { $this->headers[$name] = $value; return $this; }
        public function headers(): array { return $this->headers; }
    }
    final class SurfaceResponseHalt extends RuntimeException
    {
        public function __construct(public SurfaceResponse $response) { parent::__construct('Request completed.'); }
    }
    class_alias(SurfaceRequest::class, 'LiteBBS\\Framework\\Request');
    class_alias(SurfaceResponse::class, 'LiteBBS\\Framework\\Response');
    class_alias(SurfaceResponseHalt::class, 'LiteBBS\\Framework\\ResponseHalt');

    function &request_cache_state(): array { static $state = []; return $state; }
    function cache_versions(array $keys): array
    {
        $state =& request_cache_state();
        $versions = [];
        foreach ($keys as $key) $versions[$key] = $state['@fixture-versions'][$key] ?? 1;
        return $versions;
    }
    function cache_version(string $key): int { return cache_versions([$key])[$key]; }
    function invalidate(string $key): void
    {
        $state =& request_cache_state();
        $state['@fixture-versions'][$key] = cache_version($key) + 1;
    }
    function read_cache(string $key, int $ttl = 300): ?array
    {
        $state =& request_cache_state();
        $state['@fixture-reads'][] = [$key, $ttl];
        return $state['@fixture-cache'][$key] ?? null;
    }
    function write_cache(string $key, array $value, int $ttl = 300): void
    {
        $state =& request_cache_state();
        $state['@fixture-cache'][$key] = $value;
    }
    function cached(string $key, int $ttl, callable $loader): array
    {
        $value = read_cache($key, $ttl);
        if ($value !== null) return $value;
        $state =& request_cache_state();
        $publish = $state['@fixture-publish'] ?? null;
        unset($state['@fixture-publish']);
        if ($publish !== null) $publish($key);
        // Model the cache owner's second read after acquiring the single-flight lock.
        $value = read_cache($key, $ttl);
        if ($value !== null) return $value;
        $value = $loader();
        write_cache($key, $value, $ttl);
        return $value;
    }
    function redis_cache_client(): ?object { return request_cache_state()['@fixture-redis'] ?? null; }
    function shared_cache_key(string $key): string { return $key; }
    function cache_error(string $message): void { throw new RuntimeException($message); }
    function theme_view_contracts(): array { return []; }
    function text_length(string $value): int { return strlen($value); }
    function e(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    function audit(string $action, string $type, ?int $id, array $meta = []): void
    {
        if (!empty(request_cache_state()['@fixture-audit-failure'])) throw new RuntimeException('Fixture audit failure.');
    }
    function h(string $sql, array $args = []): object
    {
        $state =& request_cache_state();
        $rows = [];
        if ($sql === 'UPDATE plugins SET config_json=? WHERE name=? AND enabled=1') {
            if (!empty($state['@fixture-plugins'][$args[1]]['enabled'])) $state['@fixture-plugins'][$args[1]]['config_json'] = $args[0];
        } elseif ($sql === 'SELECT 1 FROM plugins WHERE name=? AND enabled=1') {
            if (!empty($state['@fixture-plugins'][$args[0]]['enabled'])) $rows = [[1]];
        } elseif ($sql === 'SELECT name,version,enabled FROM plugins WHERE name=?') {
            if (isset($state['@fixture-plugins'][$args[0]])) $rows = [$state['@fixture-plugins'][$args[0]]];
        } elseif ($sql === 'SELECT name,version,enabled FROM plugins') {
            $rows = array_values($state['@fixture-plugins'] ?? []);
        } elseif ($sql === 'UPDATE plugins SET enabled=? WHERE name=?') {
            $state['@fixture-plugins'][$args[1]]['enabled'] = (bool)$args[0];
        } elseif (in_array($sql, ['SELECT GET_LOCK(?,30)', 'SELECT RELEASE_LOCK(?)'], true)) {
            $rows = [[1]];
        } elseif (!in_array($sql, ['DELETE FROM extension_jobs WHERE plugin_name=?', 'DELETE FROM extension_job_failures WHERE plugin_name=?'], true)) {
            throw new LogicException('Unexpected fixture SQL: '.$sql);
        }
        return new class($rows) {
            public function __construct(private array $rows) {}
            public function fetch(): mixed { return $this->rows[0] ?? false; }
            public function fetchAll(): array { return $this->rows; }
            public function fetchColumn(): mixed { return isset($this->rows[0]) ? reset($this->rows[0]) : false; }
        };
    }
    final class SurfaceStatement extends PDOStatement
    {
        private object $result;
        public function __construct(private string $sql) {}
        public function execute(?array $params = null): bool { $this->result = h($this->sql, $params ?? []); return true; }
        public function fetchColumn(int $column = 0): mixed { return $this->result->fetchColumn(); }
    }
    final class SurfacePdo extends PDO
    {
        public function __construct() {}
        public function prepare(string $query, array $options = []): PDOStatement|false { return new SurfaceStatement($query); }
    }
    function db(): PDO { static $pdo; return $pdo ??= new SurfacePdo(); }

    require (string)realpath(__DIR__."/..").'/app/version.php';
    require (string)realpath(__DIR__."/..").'/app/plugin.php';

    final class SurfaceFixturePlugin implements LiteBBSPlugin
    {
        public function boot(PluginContext $context): void
        {
            if (!empty($context->config()['fail_boot'])) {
                $state =& request_cache_state();
                $state['@fixture-boot-failures'][] = $context->id();
                throw new RuntimeException('Fixture boot failure.');
            }
            foreach ([-20, 30, 0] as $priority) {
                $label = $context->id().':'.$priority;
                $context->postViews()->decorate(static fn(PostView $view, PostViewDraft $draft): PostViewDraft => $draft->withBodyHtml($draft->bodyHtml.'|'.$label), $priority);
                $context->topicLists()->titleSuffix(static fn(): string => '|'.$label, $priority);
                $context->postActions()->provide(new PostActionProvider(static fn(): array => [new PostAction('action-'.str_replace(':', '-', $label), $label, '/fixture')], $priority));
                $context->filters()->add('post.row', static fn(string $html): string => $html, $priority);
            }
            $result = static function (string $key): mixed {
                $value = request_cache_state()[$key] ?? null;
                if ($value instanceof Throwable) throw $value;
                return $value;
            };
            $context->policies()->allow('user.can_speak', static fn(): mixed => $result('@fixture-policy'));
            $context->authentication()->afterPassword(static fn(): mixed => $result('@fixture-authentication'));
        }
    }

    $state =& request_cache_state();
    $activate = static function (array $manifests) use (&$state): void {
        invalidate('plugins');
        $generation = cache_version('plugins');
        $records = [];
        foreach ($manifests as $id=>$manifest) {
            $records[$id] = ['name'=>$id, 'version'=>$manifest['version'], 'enabled'=>true, 'config_json'=>json_encode($manifest['fixture_config'] ?? [], JSON_THROW_ON_ERROR)];
            SurfaceRuntimeCache::$values['plugin-manifest:'.$generation.':'.$id] = $manifest;
        }
        $state['@fixture-plugins'] = $records;
        write_cache('extensions:v1:'.$generation, array_values($records));
    };
    $manifest = ['schema'=>1, 'version'=>'1.0.0', 'requires'=>['core'=>'>=1.0 <2.0'], 'entry'=>'src/Plugin.php', 'class'=>SurfaceFixturePlugin::class, 'permissions'=>['views', 'security']];

    $settingsRegistry = ['plugins'=>['cache-alpha'=>['config'=>['counter'=>1]]]];
    $settings = new PluginSettings('cache-alpha', $settingsRegistry);
    $state['@fixture-plugins'] = ['cache-alpha'=>['name'=>'cache-alpha', 'version'=>'1.0.0', 'enabled'=>true, 'config_json'=>'{}']];
    $alpha = new PluginCache('cache-alpha');
    $beta = new PluginCache('cache-beta');
    $state['@fixture-reads'] = [];
    check_surface($alpha->remember('counter', 120, static fn(): int => 1) === 1 && count($state['@fixture-reads']) === 2, 'A cold PluginCache lookup performed an extra pre-read.');
    $state['@fixture-reads'] = [];
    $mustNotLoad = static function (): never { throw new LogicException('A warm cache called its loader.'); };
    check_surface($alpha->remember('counter', 120, $mustNotLoad) === 1 && count($state['@fixture-reads']) === 1, 'A warm PluginCache lookup performed an extra read.');
    foreach ([null, false] as $value) {
        $key = $value === null ? 'null-value' : 'false-value';
        check_surface($alpha->remember($key, 120, static fn(): mixed => $value) === $value && $alpha->remember($key, 120, $mustNotLoad) === $value, 'Null/false plugin cache values did not survive a hit.');
    }
    $state['@fixture-publish'] = static fn(string $key) => write_cache($key, ['value'=>'published']);
    check_surface($alpha->remember('published', 120, $mustNotLoad) === 'published', 'A single-flight publication was missed.');
    check_surface($state['@plugin-cache-misses:cache-alpha'] === 3 && $state['@plugin-cache-hits:cache-alpha'] === 4, 'Cache hit/miss metrics did not follow actual loader execution.');
    try {
        $alpha->remember('invalid', 120, static fn(): object => new stdClass());
        throw new LogicException('A non-JSON plugin cache value was accepted.');
    } catch (RuntimeException) {
        check_surface($state['@plugin-cache-misses:cache-alpha'] === 4 && $state['@plugin-cache-hits:cache-alpha'] === 4, 'A failed loader was counted as a hit.');
    }
    check_surface($beta->remember('counter', 120, static fn(): int => 10) === 10, 'The second plugin cache was not primed.');
    $alpha->forget('counter');
    check_surface($alpha->remember('counter', 120, static fn(): int => 2) === 2, 'Explicit plugin cache invalidation failed.');
    $betaGeneration = cache_version('plugin-config:cache-beta');
    $settings->save(['counter'=>3]);
    check_surface($settings->get() === ['counter'=>3] && json_decode($state['@fixture-plugins']['cache-alpha']['config_json'], true) === ['counter'=>3], 'Settings were not persisted and updated in the registry.');
    check_surface($alpha->remember('counter', 120, static fn(): int => 3) === 3, 'Settings save reused this plugin\'s old cache generation.');
    check_surface($beta->remember('counter', 120, $mustNotLoad) === 10 && cache_version('plugin-config:cache-beta') === $betaGeneration, 'Saving one plugin cleared another plugin\'s cache.');
    $state['@fixture-audit-failure'] = true;
    try {
        $settings->save(['counter'=>4]);
        throw new LogicException('The audit failure fixture did not run.');
    } catch (RuntimeException $error) {
        check_surface($error->getMessage() === 'Fixture audit failure.', 'Settings failed before the audit fixture.');
    }
    unset($state['@fixture-audit-failure']);
    check_surface($alpha->remember('counter', 120, static fn(): int => 4) === 4, 'A committed settings update kept stale cache after an audit failure.');
    $state['@fixture-plugins']['cache-alpha']['enabled'] = false;
    $generation = cache_version('plugin-config:cache-alpha');
    try {
        $settings->save(['counter'=>5]);
        throw new LogicException('Disabled plugin settings were saved.');
    } catch (RuntimeException) {
        check_surface($settings->get() === ['counter'=>4] && cache_version('plugin-config:cache-alpha') === $generation, 'A rejected settings update changed config or cache generation.');
    }
    $state['@fixture-plugins']['cache-alpha']['enabled'] = true;
    foreach (['disable', 'uninstall'] as $action) {
        $generation = cache_version('plugin-config:cache-alpha');
        extension_apply_plugin_lifecycle('cache-alpha', $action, true, true);
        check_surface(cache_version('plugin-config:cache-alpha') > $generation && $beta->remember('counter', 120, $mustNotLoad) === 10, 'Lifecycle invalidation was not isolated to the affected plugin.');
    }

    $activate([]);
    foreach (ReadSelection::SURFACES as $surface) check_surface(!extension_dynamic_read_page_compute($surface) && !extension_dynamic_read_page($surface), 'Plugin-free read pages became dynamic.');
    check_surface(extension_permits('user.can_speak', []) && extension_authentication_decision(['id'=>1], [])->state === 'allow', 'Plugin-free security defaults changed.');
    foreach (['middleware'=>'request.before', 'boot'=>'request.start'] as $kind=>$hook) {
        $activate(['request-fixture'=>['id'=>'request-fixture', 'hooks'=>[$kind=>[$hook]]] + $manifest]);
        foreach (ReadSelection::SURFACES as $surface) {
            foreach (['v1', 'v2'] as $format) {
                $oldKey = 'extension-dynamic-page:'.$format.':'.cache_version('plugins').':'.cache_version('extension-read-pages').':'.$surface;
                write_cache($oldKey, [false]);
                SurfaceRuntimeCache::put($oldKey, false, 30);
            }
            check_surface(extension_dynamic_read_page_compute($surface) && extension_dynamic_read_page($surface), 'Request hooks were bypassed by a cached anonymous read page.');
        }
    }
    foreach (['post_views'=>['topic'], 'topic_lists'=>['home', 'category'], 'seo_providers'=>ReadSelection::SURFACES] as $flag=>$dynamicSurfaces) {
        $activate(['display-fixture'=>['id'=>'display-fixture', 'extensions'=>[$flag=>true]] + $manifest]);
        foreach (ReadSelection::SURFACES as $surface) {
            foreach (['v1', 'v2'] as $format) {
                $oldKey = 'extension-dynamic-page:'.$format.':'.cache_version('plugins').':'.cache_version('extension-read-pages').':'.$surface;
                write_cache($oldKey, [false]);
                SurfaceRuntimeCache::put($oldKey, false, 30);
            }
            $expected = in_array($surface, $dynamicSurfaces, true);
            check_surface(extension_dynamic_read_page_compute($surface) === $expected && extension_dynamic_read_page($surface) === $expected, 'Display provider cache bypass has the wrong scope or reused an old false: '.$flag.'/'.$surface);
        }
    }
    $safeSlot = ['id'=>'slot-fixture', 'hooks'=>['slots'=>['home.feed.before']], 'anonymous_cache_slots'=>['home.feed.before']] + $manifest;
    $activate(['slot-fixture'=>$safeSlot]);
    check_surface(!extension_dynamic_read_page_compute('home'), 'An explicitly cache-safe slot disabled page caching.');
    unset($safeSlot['anonymous_cache_slots']);
    $activate(['slot-fixture'=>$safeSlot]);
    check_surface(extension_dynamic_read_page_compute('home'), 'An undeclared anonymous slot entered the page cache.');

    $runtime =& extension_registry();
    $emptyRuntime = $runtime;
    $fixture = ['id'=>'site-stats', 'hooks'=>['filters'=>['post.row']], 'policies'=>['user.can_speak'], 'extensions'=>['post_views'=>true, 'topic_lists'=>true, 'post_actions'=>true, 'authentication_providers'=>true]] + $manifest;
    $activate(['site-stats'=>$fixture]);
    $tie = new PluginContext('zz-fixture', ['views'], $runtime);
    $tie->postViews()->decorate(static fn(PostView $view, PostViewDraft $draft): PostViewDraft => $draft->withBodyHtml($draft->bodyHtml.'|zz-fixture:30'), 30);
    $tie->topicLists()->titleSuffix(static fn(): string => '|zz-fixture:30', 30);
    $tie->postActions()->provide(new PostActionProvider(static fn(): array => [new PostAction('zz-fixture-action', 'zz-fixture:30', '/fixture')], 30));
    extension_runtime_load();
    check_surface(isset($runtime['plugins']['site-stats']), 'The real runtime loader rejected valid flat registrations.');
    $healthyRuntime = $runtime;
    $order = '|site-stats:30|zz-fixture:30|site-stats:0|site-stats:-20';
    $post = new PostView(['body_html'=>'body'], [], null, 1, true);
    check_surface(extension_decorate_post($post)->bodyHtml === 'body'.$order, 'Post view callbacks lost their structure or priority order.');
    check_surface(extension_topic_title_suffix(new TopicListItem([], null, 'home')) === $order, 'Topic suffix callbacks lost their structure or priority order.');
    $actions = extension_render_post_actions($post);
    $offset = -1;
    foreach (explode('|', ltrim($order, '|')) as $label) {
        $position = strpos($actions, '>'.$label.'</a>');
        check_surface($position !== false && $position > $offset, 'PostActionProvider object priorities were not respected.');
        $offset = $position;
    }
    check_surface(array_column($runtime['filters']['post.row'], 'priority') === [30, 0, -20], 'Grouped hook priority ordering regressed.');

    $request = new SurfaceRequest('GET', '/fixture', [], [], [], [], ['REMOTE_ADDR'=>'127.0.0.1'], []);
    $health = new class {
        public int $failures = 0;
        public bool $degraded = false;
        public function get(string $key): bool { return $this->degraded; }
        public function incr(string $key): int { $this->failures++; return 1; }
        public function expire(string $key, int $ttl): void {}
    };
    $state['@fixture-redis'] = $health;
    $requestContext = new PluginContext('site-stats', ['views', 'security'], $runtime);
    $handler = static function (): mixed {
        $state =& request_cache_state();
        $state['@fixture-request-calls']++;
        $result = $state['@fixture-request-result'] ?? null;
        if ($result instanceof Throwable) throw $result;
        return $result;
    };
    $tail = static function (): void { $state =& request_cache_state(); $state['@fixture-request-tail']++; };
    $requestContext->requests()->before($handler);
    $requestContext->requests()->before($tail);
    $requestContext->lifecycle()->onRequest($handler);
    $requestContext->lifecycle()->onRequest($tail);
    foreach (['extension_request_before', 'extension_request_boot'] as $dispatch) {
        foreach ([new SurfaceResponse('Forbidden', 403), (new SurfaceResponse('', 303))->header('Location', '/login')] as $response) {
            $halt = new SurfaceResponseHalt($response);
            $state['@fixture-request-result'] = $halt;
            $state['@fixture-request-calls'] = $state['@fixture-request-tail'] = 0;
            $errors = extension_metric_snapshot('site-stats')['errors'];
            $failures = $health->failures;
            try {
                $dispatch($request);
                throw new LogicException('A request hook swallowed ResponseHalt: '.$dispatch);
            } catch (SurfaceResponseHalt $caught) {
                check_surface($caught === $halt && $caught->response === $response, 'A request hook changed the halted response.');
            }
            check_surface($state['@fixture-request-calls'] === 1 && $state['@fixture-request-tail'] === 0 && extension_metric_snapshot('site-stats')['errors'] === $errors && $health->failures === $failures, 'A deliberate response continued dispatch or counted as a plugin failure.');
        }
        foreach ([new RuntimeException('Fixture request failure.'), new Error('Fixture request error.')] as $failure) {
            $state['@fixture-request-result'] = $failure;
            $state['@fixture-request-tail'] = 0;
            $errors = extension_metric_snapshot('site-stats')['errors'];
            $failures = $health->failures;
            try {
                $dispatch($request);
                throw new LogicException('A security request hook failed open: '.$dispatch);
            } catch (RuntimeException $caught) {
                check_surface($caught->getPrevious() === $failure, 'A security hook lost the original failure.');
            }
            check_surface($state['@fixture-request-tail'] === 0 && extension_metric_snapshot('site-stats')['errors'] === $errors + 1 && $health->failures === $failures + 1, 'Security failure reporting or short-circuiting changed.');
        }
        $health->degraded = true;
        extension_plugin_degraded('site-stats', true);
        $state['@fixture-request-calls'] = $state['@fixture-request-tail'] = 0;
        try {
            $dispatch($request);
            throw new LogicException('A degraded security request hook failed open: '.$dispatch);
        } catch (RuntimeException) {
            check_surface($state['@fixture-request-calls'] === 0 && $state['@fixture-request-tail'] === 0, 'A degraded security hook still ran callbacks.');
        }
        $health->degraded = false;
        extension_plugin_degraded('site-stats', true);
        $state['@fixture-request-result'] = null;
        $dispatch($request);
        check_surface($state['@fixture-request-tail'] === 1, 'A healthy request hook did not continue dispatch.');
    }
    $response = new SurfaceResponse('Blocked', 429);
    $state['@fixture-request-result'] = $response;
    $state['@fixture-request-tail'] = 0;
    check_surface(extension_request_before($request) === $response && $state['@fixture-request-tail'] === 0, 'Middleware no longer short-circuits with its returned response.');
    $state['@fixture-request-result'] = 'invalid';
    try {
        extension_request_before($request);
        throw new LogicException('An invalid middleware result failed open.');
    } catch (RuntimeException) {
        check_surface($state['@fixture-request-tail'] === 0, 'Invalid middleware continued dispatch.');
    }
    $activate(['site-stats'=>['permissions'=>['views']] + $fixture]);
    $state['@fixture-request-result'] = new RuntimeException('Fixture optional boot failure.');
    extension_request_boot($request);
    check_surface($state['@fixture-request-tail'] === 1, 'An optional lifecycle failure interrupted the request.');
    unset($state['@fixture-redis']);
    extension_plugin_degraded('site-stats', true);
    $runtime = $healthyRuntime;

    $slots = ['page.main.before', 'topic.header.after', 'post.before', 'post.after-body', 'post.after'];
    $preloads = ['home.feed.items', 'category.feed.items', 'topic.replies', 'notification.list', 'post.after-body', 'post.after'];
    $activate(['site-stats'=>['hooks'=>['slots'=>[...$slots, 'body.end'], 'preloads'=>$preloads]] + $fixture]);
    $context = new PluginContext('site-stats', ['views'], $runtime);
    foreach ($slots as $slot) $context->slots()->add($slot, static fn(array $view): string => json_encode($view, JSON_THROW_ON_ERROR));
    $views = [['post'=>['id'=>10, 'body_html'=>'first'], 'topic'=>['id'=>20, 'title'=>'Topic'], 'floor'=>1, 'viewer'=>null]];
    $views[] = array_replace($views[0], ['viewer'=>['id'=>1, 'role'=>'member']]);
    $views[] = array_replace($views[0], ['post'=>['id'=>10, 'body_html'=>'updated']]);
    $views[] = array_replace($views[0], ['topic'=>['id'=>21, 'title'=>'Other topic']]);
    $views[] = array_replace($views[0], ['floor'=>2]);
    $views[] = $views[0];
    foreach ($slots as $slot) foreach ($views as $view) {
        check_surface(extension_slot($slot, $view) === json_encode($view, JSON_THROW_ON_ERROR), 'A slot reused HTML from another context: '.$slot);
    }
    $context->slots()->add('body.end', static fn(array $view): string => ($view['render'])());
    check_surface(extension_slot('body.end', ['render'=>static fn(): string => 'first']) === 'first' && extension_slot('body.end', ['render'=>static fn(): string => 'second']) === 'second', 'Slots lost contexts containing closures.');
    foreach ($preloads as $slot) {
        $context->preloads()->add($slot, static function (array $view, PluginPreloadContext $preload): void { $preload->put('view', $view); });
        $field = match ($slot) { 'home.feed.items', 'category.feed.items'=>'topics', 'notification.list'=>'notifications', default=>'posts' };
        $views = [['topic'=>['id'=>20], $field=>[['id'=>1], ['id'=>2], ['id'=>4]], 'viewer'=>null, 'recipient'=>['id'=>1], 'cursor'=>null]];
        $views[] = array_replace($views[0], [$field=>[['id'=>1], ['id'=>3], ['id'=>4]]]);
        $views[] = array_replace($views[0], [$field=>[['id'=>1], ['id'=>2, 'body_html'=>'updated'], ['id'=>4]]]);
        $views[] = array_replace($views[0], ['viewer'=>['id'=>1, 'role'=>'member']]);
        $views[] = array_replace($views[0], ['recipient'=>['id'=>2]]);
        $views[] = array_replace($views[0], ['cursor'=>['after_id'=>10]]);
        $views[] = $views[0];
        foreach ($views as $view) {
            extension_preload($slot, $view);
            check_surface((new PluginPreloadContext('site-stats', $slot, []))->get('view') === $view, 'A preload skipped a changed or revisited context: '.$slot);
        }
    }
    $runtime = $healthyRuntime;
    $activate(['site-stats'=>$fixture]);

    $state['@fixture-policy'] = PolicyDecision::Abstain;
    $state['@fixture-authentication'] = AuthenticationDecision::allow();
    $user = ['id'=>1, 'username'=>'fixture', 'role'=>'member'];
    check_surface(extension_permits('user.can_speak', []) && extension_authentication_decision($user, [])->state === 'allow', 'Healthy security providers no longer allow valid requests.');
    foreach ([false, 'invalid', new RuntimeException('Fixture policy failure.')] as $decision) {
        $state['@fixture-policy'] = $decision;
        check_surface(!extension_permits('user.can_speak', []), 'An invalid, denying, or throwing policy allowed the request.');
    }
    foreach ([AuthenticationDecision::deny(), 'invalid', new RuntimeException('Fixture authentication failure.')] as $decision) {
        $state['@fixture-authentication'] = $decision;
        check_surface(extension_authentication_decision($user, [])->state === 'deny', 'An invalid, denying, or throwing authentication provider allowed login.');
    }
    $state['@fixture-policy'] = PolicyDecision::Allow;
    $state['@fixture-authentication'] = AuthenticationDecision::allow();
    $state['@fixture-redis'] = new class { public function get(string $key): bool { return $key === 'plugin-degraded:site-stats'; } };
    check_surface(extension_plugin_degraded('site-stats', true), 'The degraded provider fixture was not active.');
    check_surface(!extension_permits('user.can_speak', []) && extension_authentication_decision($user, [])->state === 'deny', 'A degraded security provider was skipped and allowed the request.');
    unset($state['@fixture-redis']);
    extension_plugin_degraded('site-stats', true);

    foreach (['boot-failure', 'missing-entry', 'ineligible', 'missing-manifest'] as $failure) {
        $runtime = $emptyRuntime;
        $id = $failure === 'boot-failure' ? 'markdown' : $failure.'-fixture';
        $broken = ['id'=>$id, 'fixture_config'=>['fail_boot'=>true]] + $fixture;
        if ($failure === 'ineligible') $broken['requires']['core'] = '>=9.0 <10.0';
        $activate([$id=>$broken]);
        if ($failure === 'missing-manifest') SurfaceRuntimeCache::$values['plugin-manifest:'.cache_version('plugins').':'.$id] = null;
        check_surface(!extension_permits('user.can_speak', []) && extension_authentication_decision($user, [])->state === 'deny', 'A security provider load failure allowed a request: '.$failure);
        if ($failure === 'boot-failure') check_surface(in_array($id, $state['@fixture-boot-failures'] ?? [], true), 'The boot failure test did not reach plugin boot.');
        if ($failure === 'ineligible') check_surface(extension_runtime_plugins() === [], 'The eligibility failure test did not reject the plugin.');
        if ($failure === 'missing-manifest') check_surface(extension_plugin_manifest($id) === null, 'The missing manifest fixture was unexpectedly readable.');
    }
    $runtime = $healthyRuntime;
    foreach ([[], ['schema'=>1, 'id'=>'empty-fixture', 'version'=>'1.0.0']] as $incomplete) {
        $activate(['empty-fixture'=>['version'=>'1.0.0'] + $incomplete]);
        check_surface(!extension_permits('user.can_speak', []) && extension_authentication_decision($user, [])->state === 'deny', 'An incomplete enabled manifest bypassed security.');
    }
    $activate(['site-stats'=>$fixture, 'late-fixture'=>['id'=>'late-fixture'] + $fixture]);
    check_surface(!extension_permits('user.can_speak', []) && extension_authentication_decision($user, [])->state === 'deny', 'A healthy provider bypassed another declared provider that failed to load.');

    $activate(['other-fixture'=>['id'=>'other-fixture', 'version'=>'1.5.0', 'conflicts'=>['target-fixture'=>'>=2.0 <3.0']] + $manifest]);
    $installed = ['other-fixture'=>['version'=>'1.5.0', 'enabled'=>true]];
    foreach (['1.9.9'=>true, '2.0.0'=>false, '2.9.9'=>false, '3.0.0'=>true] as $version=>$ok) {
        check_surface(extension_dependency_report('target-fixture', ['version'=>$version], true, $installed)['ok'] === $ok, 'Reverse conflict version boundaries changed.');
    }
    $installed['other-fixture']['enabled'] = false;
    check_surface(extension_dependency_report('target-fixture', ['version'=>'2.0.0'], true, $installed)['ok'], 'A disabled plugin imposed a reverse conflict.');
    $installed['other-fixture']['enabled'] = true;
    $report = extension_dependency_report('target-fixture', ['version'=>'2.0.0', 'conflicts'=>['other-fixture'=>'^1.0']], true, $installed);
    check_surface(!$report['ok'] && count($report['errors']) === 1, 'A mutual conflict was missed or reported twice.');
    check_surface(!extension_dependency_report('target-fixture', ['version'=>'1.0.0', 'conflicts'=>['other-fixture'=>'~1.5']], true, $installed)['ok'], 'Forward conflict constraint semantics changed.');
    check_surface(extension_dependency_report('target-fixture', ['version'=>'1.0.0', 'conflicts'=>['other-fixture'=>'>=1.6']], true, $installed)['ok'], 'A nonmatching forward conflict was rejected.');
    $activate(['other-fixture'=>['id'=>'other-fixture', 'conflicts'=>['target-fixture']] + $manifest]);
    check_surface(!extension_dependency_report('target-fixture', ['version'=>'1.0.0'], false, $installed)['ok'], 'A wildcard reverse conflict was missed during lifecycle validation.');
    $activate(['site-stats'=>['id'=>'site-stats'] + $manifest, 'other-fixture'=>['id'=>'other-fixture', 'conflicts'=>['site-stats']] + $manifest]);
    $state['@fixture-plugins']['site-stats']['enabled'] = false;
    try {
        extension_apply_plugin_lifecycle('site-stats', 'enable', true, true);
        throw new LogicException('Enable ignored another plugin\'s conflict declaration.');
    } catch (RuntimeException $error) {
        check_surface(str_contains($error->getMessage(), 'other-fixture') && !$state['@fixture-plugins']['site-stats']['enabled'], 'Enable did not reject the reverse conflict before changing state.');
    }
    echo "Plugin runtime regression fixtures passed.\n";
    exit;
}

require (string)realpath(__DIR__."/..").'/app/kernel.php';

function check_surface(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$state =& request_cache_state();
foreach (['{}', '[]', '{"nested":{"flag":false,"items":[1,null,3.5]}}', '{"big":9223372036854775808}',
    '0', '1', 'null', 'true', 'false', '"text"', '', '   ', '{broken', "{\"bad\":\"\xb1\"}",
    str_repeat('[', 513).str_repeat(']', 513)] as $json) {
    $decoded = json_decode($json, true);
    $expected = is_array($decoded) ? $decoded : [];
    $expectedError = json_last_error();
    $expectedMessage = json_last_error_msg();
    for ($repeat = 0; $repeat < 2; $repeat++) {
        json_decode('[');
        check_surface(extension_config_decode($json) === $expected
            && json_last_error() === $expectedError && json_last_error_msg() === $expectedMessage,
            'Config decoding changed its result or JSON error state.');
    }
    if ($json === '' || $expectedError !== JSON_ERROR_NONE) {
        check_surface(!array_key_exists($json, $state['@extension-config-decoded']), 'Empty or invalid JSON was retained.');
    }
}
$json = '{"nested":{"flag":false}}';
$config = extension_config_decode($json);
$config['nested']['flag'] = true;
check_surface(extension_config_decode($json) === ['nested'=>['flag'=>false]]
    && extension_config_decode('{"nested":{"flag":true}}') === ['nested'=>['flag'=>true]],
    'Config cache leaked a caller mutation or reused different JSON.');
$atLimit = json_encode(['payload'=>str_repeat('x', 16370)], JSON_THROW_ON_ERROR);
check_surface(strlen($atLimit) === 16384 && extension_config_decode($atLimit) === ['payload'=>str_repeat('x', 16370)]
    && isset($state['@extension-config-decoded'][$atLimit]), 'A 16 KiB config was not cached correctly.');
$oversize = json_encode(['payload'=>str_repeat('x', 16371)], JSON_THROW_ON_ERROR);
check_surface(extension_config_decode($oversize) === ['payload'=>str_repeat('x', 16371)]
    && !array_key_exists($oversize, $state['@extension-config-decoded']), 'An oversized config changed result or entered the cache.');
for ($i = 1; $i <= 256; $i++) extension_config_decode((string)$i);
check_surface(array_keys($state['@extension-config-decoded']) === range(129, 256), 'Config FIFO eviction exceeded capacity or renumbered JSON keys.');

$metadataManifest = ['id'=>'metadata-fixture', 'version'=>'1.0.0', 'metadata_revision'=>1,
    'hooks'=>['slots'=>['body.end'], 'filters'=>['post.row']], 'dependencies'=>['metadata-core'=>'^1.0'],
    'signals'=>['subscribes'=>['metadata-core.changed']], 'commands'=>['topic.create'],
    'policies'=>['category.view'], 'services'=>['topic-view-counter'], 'extensions'=>['tasks'=>true]];
foreach (['slot'=>['body.end'], 'filter'=>['post.row'], 'event'=>[], 'signals'=>['metadata-core.changed'],
    'commands'=>['topic.create'], 'policies'=>['category.view'], 'services'=>['topic-view-counter'], 'tasks'=>['registered']] as $kind=>$expected) {
    check_surface(extension_manifest_hooks($metadataManifest, $kind) === $expected
        && extension_manifest_hooks($metadataManifest, $kind) === $expected, 'Cold/warm manifest metadata differs: '.$kind);
}
$originalRelations = extension_manifest_relationships($metadataManifest);
check_surface($originalRelations['dependencies'] === ['metadata-core'=>'^1.0'], 'Initial relationships are incorrect.');
$originalFingerprint = $state['@extension-manifest-metadata']['metadata-fixture']['fingerprint'];
$typeChanged = $metadataManifest;
$typeChanged['metadata_revision'] = '1';
extension_manifest_relationships($typeChanged);
check_surface($state['@extension-manifest-metadata']['metadata-fixture']['fingerprint'] === hash('sha256', serialize($typeChanged))
    && $state['@extension-manifest-metadata']['metadata-fixture']['fingerprint'] !== $originalFingerprint,
    'A type-only manifest change reused its fingerprint.');
$replacement = $metadataManifest;
$replacement['hooks']['slots'] = ['page.main.after'];
$replacement['dependencies'] = ['metadata-other'=>'~2.0'];
check_surface(extension_manifest_hooks($replacement, 'slot') === ['page.main.after']
    && extension_manifest_relationships($replacement)['dependencies'] === ['metadata-other'=>'~2.0']
    && extension_manifest_hooks($metadataManifest, 'slot') === ['body.end']
    && extension_manifest_relationships($metadataManifest) === $originalRelations,
    'A same-ID/version replacement or revisit returned stale metadata.');
foreach (['hooks', 'relationships', 'kind'] as $failure) {
    $invalid = $metadataManifest;
    if ($failure === 'hooks') $invalid['hooks']['slots'] = ['body.end', 'body.end'];
    if ($failure === 'relationships') $invalid['dependencies'] = ['metadata-core'=>[]];
    for ($repeat = 0; $repeat < 2; $repeat++) {
        $rejected = false;
        try {
            if ($failure === 'relationships') extension_manifest_relationships($invalid);
            else extension_manifest_hooks($invalid, $failure === 'kind' ? 'unknown-kind' : 'slot');
        } catch (RuntimeException|InvalidArgumentException) { $rejected = true; }
        check_surface($rejected, 'Cached metadata bypassed validation: '.$failure);
    }
}
check_surface(extension_manifest_hooks(['hooks'=>['slots'=>['body.end']]], 'slot') === ['body.end']
    && extension_manifest_hooks(['hooks'=>['slots'=>['page.main.after']]], 'slot') === ['page.main.after'],
    'Manifests without an ID shared stale metadata.');
for ($i = 0; $i < 512; $i++) {
    $manifest = ['id'=>'metadata-fixture-'.$i] + $metadataManifest;
    check_surface(extension_manifest_hooks($manifest, 'slot') === ['body.end']
        && extension_manifest_relationships($manifest) === $originalRelations, 'Metadata eviction changed results.');
}
check_surface(count($state['@extension-manifest-metadata']) === 128
    && !isset($state['@extension-manifest-metadata']['metadata-fixture'])
    && count($state['@extension-manifest-metadata']['metadata-fixture-511']['values']) === 2,
    'Manifest fingerprints and their outputs were not evicted together.');
reset_request_scoped_cache();
check_surface(!isset($state['@extension-manifest-metadata']) && !isset($state['@extension-config-decoded']),
    'Metadata caches survived a request reset.');
check_surface(extension_manifest_hooks($metadataManifest, 'slot') === ['body.end']
    && extension_config_decode($json) === ['nested'=>['flag'=>false]], 'Metadata caches failed to rebuild after reset.');

$selection = new ReadSelection('home', 2);
check_surface($selection->accepts([]) && $selection->accepts([1, 2]), 'Valid ID selections were rejected.');
foreach ([[1, 1], [0], ['1'], [1, 2, 3], ['id'=>1]] as $invalid) {
    check_surface(!$selection->accepts($invalid), 'An invalid ID selection was accepted.');
}

$profileDraft = new UserProfileDraft('before@example.test', 'before', 'zh-CN');
$updatedProfileDraft = $profileDraft->with('after@example.test', 'after', 'en-US');
check_surface(
    $updatedProfileDraft instanceof UserProfileDraft
    && $updatedProfileDraft->email === 'after@example.test'
    && $updatedProfileDraft->bio === 'after'
    && $updatedProfileDraft->locale === 'en-US'
    && $profileDraft->email === 'before@example.test',
    'Profile command drafts must be immutable and retain supplied values.'
);

$migrationSource = "<?php\ndeclare(strict_types=1);\nreturn ['CREATE TABLE plg_surface_test_items (id INT)'];\n";
extension_validate_migration_source($migrationSource, 'migrations/20261127_0001_surface.php', 'plg_surface_test_');
try {
    extension_validate_migration_source("<?php\ndb()->query('CREATE TABLE users (id INT)');\nreturn ['CREATE TABLE plg_surface_test_items (id INT)'];\n", 'migrations/20261127_0001_surface.php', 'plg_surface_test_');
    throw new LogicException('Executable plugin migration source was accepted.');
} catch (RuntimeException) {
}

$profilePageRequest = new PublicProfilePageRequest([], null, 2, 20);
$profilePage = new PublicProfilePage([['id'=>1]], true);
check_surface($profilePageRequest->page === 2 && $profilePage->hasMore(), 'Public profile pagination must use a page number and hasMore flag.');

check_surface(extension_avatar_url_valid('https://avatars.example.test/user.png'), 'A valid HTTPS avatar URL was rejected.');
check_surface(!extension_avatar_url_valid('http://avatars.example.test/user.png') && !extension_avatar_url_valid('javascript:alert(1)'), 'An unsafe avatar URL was accepted.');
check_surface(extension_seo_canonical_valid('https://forum.example.test/topic') && !extension_seo_canonical_valid('http://forum.example.test/topic'), 'SEO canonical URL validation is invalid.');
check_surface(AuthenticationDecision::allow()->state === 'allow' && AuthenticationDecision::deny()->state === 'deny', 'Authentication decisions are invalid.');

$policyRegistry = [];
$policyContext = new PluginContext('policy-test', ['views'], $policyRegistry);
$policyContext->policies()->allow('category.view', static fn(PolicyContext $context): string => PolicyDecision::Abstain);
check_surface(isset($policyRegistry['policies']['category.view']), 'Category read policies were not registered.');

$registry = [];
$context = new PluginContext('surface-test', ['views'], $registry);
$context->readSelections()->provide('home', static fn(ReadSelection $view): array => []);
$context->readSelections()->provide('topic', static fn(ReadSelection $view): array => [11, 20, 30]);
$context->readTransforms()->provide('topic', static fn(ReadSelection $view, array $rows): ?array => null);
$context->views()->provide('layout', static fn(PluginView $view): ?string => null);
foreach (['selection'=>'home', 'read_transform'=>'topic', 'view'=>'layout'] as $kind => $surface) {
    $key = extension_manifest_hook_keys()[$kind];
    $declared = extension_manifest_hooks(['hooks'=>[$key=>$kind === 'selection' ? [$surface, 'topic'] : [$surface]]], $kind);
    check_surface($declared === array_keys($registry[$key]), 'Manifest declarations and runtime registrations differ.');
}

$replySelection = new ReadSelection('topic', 3, 1, ['after_id'=>10, 'after_floor'=>3]);
check_surface($replySelection->accepts($registry['selections']['topic'][0]['handler']($replySelection)), 'Reply providers must accommodate one lookahead ID.');

$assets = extension_manifest_assets(['assets'=>[['path'=>'assets/common.css', 'common'=>true], 'assets/standalone.js']]);
check_surface($assets[0]['common'] && !$assets[1]['common'], 'Common assets must be explicitly declared.');
try {
    extension_manifest_assets(['assets'=>[['path'=>'assets/common.css', 'common'=>true, 'pages'=>['manual']]]]);
    throw new LogicException('A manual asset was accepted into the common bundle.');
} catch (RuntimeException $error) {
    check_surface($error->getMessage() === 'Common assets must be declared for all pages.', 'Unexpected manifest error.');
}
check_surface(ExtensionAssetBundle::canBundleCss('body { color: red; }'), 'Standalone CSS should be bundleable.');
foreach (['@import "child.css";', 'body { background: url(icon.svg); }', "\xef\xbb\xbf".'body {}'] as $source) {
    check_surface(!ExtensionAssetBundle::canBundleCss($source), 'CSS with source dependencies must keep its individual URL.');
}

$_SERVER['HTTP_IF_NONE_MATCH'] = '"fixture"';
$notModified = extension_asset_http_response('css', 'fixture', static function (): never {
    throw new LogicException('A conditional cache hit must skip reading the asset body.');
});
unset($_SERVER['HTTP_IF_NONE_MATCH']);
check_surface($notModified->status === 304 && $notModified->body === '', 'Conditional assets must return 304 without a body.');

$link = new ExtensionLink('profile.header.after', 'test-link', 'Test', '/directory?tab=profile#user', 0, 'member', ['name'=>'profile_username']);
check_surface($link->url([]) === null, 'A link resolved without its required context.');
check_surface($link->url(['profile_username'=>'a & b']) === '/directory?tab=profile&name=a%20%26%20b#user', 'The link query was encoded incorrectly.');
check_surface(!ExtensionLink::validHref('//example.test') && !ExtensionLink::validHref('/\\example.test'), 'Non-local links were accepted.');

foreach (['/forum-2'=>'home', '/category-1-2'=>'category', '/topic-1-2'=>'topic.view'] as $path => $surface) {
    check_surface(extension_asset_matches(['pages'=>[$surface]], $path), 'A numbered route did not match its asset scope.');
}

$pagination = \LiteBBS\Application\Pagination::forView(2, null, 20, '/', '/forum');
check_surface($pagination === ['current_page'=>2, 'page_count'=>2, 'pages'=>[]], 'Cursor-only pagination changed the theme contract.');

check_surface(
    new SynchronousTopicViewCounter() instanceof TopicViewCounter
    && new BufferedTopicViewCounter() instanceof TopicViewCounter,
    'Topic view counter implementations must retain their replaceable service contract.'
);
$viewRecord = new TopicViewRecord(10, 20);
check_surface($viewRecord->topicId === 10 && $viewRecord->currentViews === 20, 'Topic view record contract is invalid.');
$viewContainer = new \LiteBBS\Framework\Container();
$viewCounter = new BufferedTopicViewCounter();
$viewContainer->set(TopicViewCounter::class, $viewCounter);
check_surface($viewContainer->has(TopicViewCounter::class) && $viewContainer->get(TopicViewCounter::class) === $viewCounter, 'Topic view counter service replacement failed.');
$serviceRegistry = ['services'=>[]];
$serviceContext = new PluginContext('service-test', ['services'], $serviceRegistry);
$serviceContext->services()->replace('topic-view-counter', static fn(): TopicViewCounter => new BufferedTopicViewCounter());
check_surface(isset($serviceRegistry['services']['topic-view-counter'][0]), 'Plugin service replacement was not registered.');
check_surface(extension_manifest_services(['services'=>['topic-view-counter']]) === ['topic-view-counter'], 'Plugin service manifest declaration is invalid.');

$partials = new ThemePartials(null);
check_surface($partials->render('shared.card') === '', 'Core fallback must not resolve theme partials.');
try {
    $partials->render('../unsafe');
    throw new LogicException('An unsafe theme partial name was accepted.');
} catch (InvalidArgumentException) {
}

echo "Extension surface checks passed.\n";
