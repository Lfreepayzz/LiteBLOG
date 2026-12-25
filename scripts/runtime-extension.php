<?php
declare(strict_types=1);

// Loaded on demand for plugin API types and cold extension runtime paths.

final class PluginBootRegistrar
{
    use PluginRegistryBinding;
    public function onRequest(callable $handler, int $priority = 0): void { extension_validate_priority($priority); $this->registry['boot']['request.start'][] = ['plugin'=>$this->id, 'priority'=>$priority, 'handler'=>$handler]; }
}

final class PluginContext
{
    private array $registry;

    public function __construct(private string $id, private array $permissions, array &$registry) { $this->registry =& $registry; }

    public function id(): string { return $this->id; }

    public function routes(): PluginRouteRegistrar { $this->requirePermission('routes'); return new PluginRouteRegistrar($this->id, $this->registry); }
    public function requests(): PluginRequestRegistrar { $this->requirePermission('security'); return new PluginRequestRegistrar($this->id, $this->registry); }
    public function lifecycle(): PluginBootRegistrar { return new PluginBootRegistrar($this->id, $this->registry); }
    public function slots(): PluginSlotRegistrar { $this->requirePermission('views'); return new PluginSlotRegistrar($this->id, $this->registry); }
    public function preloads(): PluginPreloadRegistrar { $this->requirePermission('views'); return new PluginPreloadRegistrar($this->id, $this->registry); }
    public function events(): PluginEventRegistrar { return new PluginEventRegistrar($this->id, $this->registry); }
    public function signals(): PluginSignalRegistrar { return new PluginSignalRegistrar($this->id, $this->registry); }
    public function assets(): PluginAssetRegistrar { $this->requirePermission('assets'); return new PluginAssetRegistrar($this->id, $this->registry); }
    public function content(): PluginContentRegistrar { $this->requirePermission('views'); return new PluginContentRegistrar($this->id, $this->registry); }
    public function filters(): PluginFilterRegistrar { $this->requirePermission('views'); return new PluginFilterRegistrar($this->id, $this->registry); }
    /** Return up to ReadSelection::limit candidate IDs, including a pagination lookahead, or null for core loading. */
    public function readSelections(): PluginSurfaceRegistrar { $this->requirePermission('views'); return new PluginSurfaceRegistrar($this->id, 'selection', $this->registry); }
    public function readTransforms(): PluginSurfaceRegistrar { $this->requirePermission('views'); return new PluginSurfaceRegistrar($this->id, 'read_transform', $this->registry); }
    public function views(): PluginSurfaceRegistrar { $this->requirePermission('views'); return new PluginSurfaceRegistrar($this->id, 'view', $this->registry); }
    public function database(): PluginDatabase { $this->requirePermission('database'); return new PluginDatabase($this->id); }
    public function logger(): PluginLogger { return new PluginLogger($this->id); }
    public function settings(): PluginSettings { $this->requirePermission('database'); return new PluginSettings($this->id, $this->registry); }
    public function cache(): PluginCache { return new PluginCache($this->id); }
    public function admin(): PluginAdminRegistrar { $this->requirePermission('views'); return new PluginAdminRegistrar($this->id, $this->registry); }
    public function forms(): PluginForms { return new PluginForms(); }
    public function tasks(): PluginTaskRegistrar { $this->requirePermission('database'); return new PluginTaskRegistrar($this->id, $this->registry); }
    public function metrics(): PluginMetrics { return new PluginMetrics($this->id); }
    public function uploads(): PluginUploads { $this->requirePermission('storage'); return new PluginUploads($this->id); }
    public function notifications(): PluginNotifications { $this->requirePermission('database'); return new PluginNotifications($this->id); }
    public function search(): PluginSearchRegistrar { $this->requirePermission('database'); return new PluginSearchRegistrar($this->id, $this->registry); }
    public function userFields(): PluginUserFields { $this->requirePermission('database'); return new PluginUserFields($this->id, $this->registry); }
    public function commands(): PluginCommandRegistrar { $this->requirePermission('views'); return new PluginCommandRegistrar($this->id, $this->registry); }
    public function policies(): PluginPolicyRegistrar { $this->requirePermission('views'); return new PluginPolicyRegistrar($this->id, $this->registry); }
    public function postActions(): PluginPostActionRegistrar { $this->requirePermission('views'); return new PluginPostActionRegistrar($this->id, $this->registry); }
    public function navigation(): PluginNavigationRegistrar { $this->requirePermission('views'); return new PluginNavigationRegistrar($this->id, $this->registry); }
    public function postViews(): PluginPostViewRegistrar { $this->requirePermission('views'); return new PluginPostViewRegistrar($this->id, $this->registry); }
    public function topicLists(): PluginTopicListRegistrar { $this->requirePermission('views'); return new PluginTopicListRegistrar($this->id, $this->registry); }
    public function publicProfiles(): PluginPublicProfileRegistrar { $this->requirePermission('views'); return new PluginPublicProfileRegistrar($this->id, $this->registry); }
    public function profiles(): PluginProfileRegistrar { $this->requirePermission('views'); return new PluginProfileRegistrar($this->id, $this->registry); }
    public function notificationTabs(): PluginNotificationTabRegistrar { $this->requirePermission('views'); return new PluginNotificationTabRegistrar($this->id, $this->registry); }
    public function notificationPresenters(): PluginNotificationPresenterRegistrar { $this->requirePermission('views'); return new PluginNotificationPresenterRegistrar($this->id, $this->registry); }
    public function avatars(): PluginAvatarRegistrar { $this->requirePermission('views'); return new PluginAvatarRegistrar($this->id, $this->registry); }
    public function seo(): PluginSeoRegistrar { $this->requirePermission('views'); return new PluginSeoRegistrar($this->id, $this->registry); }
    public function authentication(): PluginAuthenticationRegistrar { $this->requirePermission('security'); return new PluginAuthenticationRegistrar($this->id, $this->registry); }
    public function services(): PluginServiceRegistrar { $this->requirePermission('services'); return new PluginServiceRegistrar($this->id, $this->registry); }
    public function read(): CoreReadRepository { return new CoreReadRepository(); }
    public function urls(): PluginUrlGenerator { return new PluginUrlGenerator($this->id); }
    public function config(): array { return $this->registry['plugins'][$this->id]['config'] ?? []; }

    private function requirePermission(string $permission): void
    {
        if (!in_array($permission, $this->permissions, true)) throw new RuntimeException('Plugin '.$this->id.' must declare the '.$permission.' permission.');
    }
}

final class PluginSurfaceRegistrar
{
    private array $registry;

    public function __construct(private string $id, private string $kind, array &$registry)
    {
        $this->registry =& $registry;
    }

    public function provide(string $surface, callable $handler, int $priority = 0): void
    {
        $key = extension_manifest_hook_keys()[$this->kind] ?? null;
        if ($key === null || !extension_hook_contract($this->kind, $surface)) throw new InvalidArgumentException('Unknown extension surface.');
        extension_validate_priority($priority);
        if (isset($this->registry[$key][$surface])) throw new LogicException('Duplicate plugin surface provider.');
        $this->registry[$key][$surface][] = ['plugin'=>$this->id, 'handler'=>$handler, 'priority'=>$priority];
    }
}

final class PluginUrlGenerator
{
    public function __construct(private string $plugin) {}
    public function route(string $path = '', array $query = []): string
    {
        if ($path !== '' && !preg_match('~^[a-z0-9/_-]{1,120}$~', $path)) throw new InvalidArgumentException('Invalid plugin route path.');
        foreach ($query as $key=>$value) if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{0,31}$/', $key) || !is_scalar($value)) throw new InvalidArgumentException('Invalid plugin route query.');
        $manifest = extension_plugin_manifest($this->plugin);
        $prefix = is_array($manifest) ? extension_manifest_public_route_prefix($manifest) : null;
        if ($prefix === null) throw new RuntimeException('Plugin does not declare a public route prefix.');
        $url = '/'.$prefix.($path === '' ? '' : '/'.trim($path, '/'));
        return $query ? $url.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986) : $url;
    }
}

final class CoreReadRepository
{
    public function topic(int $id): ?array
    {
        if ($id < 1) return null;
        $row = h('SELECT t.id,t.category_id,t.user_id,t.title,t.reply_count,t.view_count,t.created_at,t.last_post_at,c.title AS category,u.username,u.display_name FROM topics t JOIN categories c ON c.id=t.category_id JOIN users u ON u.id=t.user_id WHERE t.id=? AND t.status="normal" AND c.is_visible=1', [$id])->fetch();
        return is_array($row) ? $row : null;
    }
    public function topics(int $limit = 20, ?int $afterId = null): array
    {
        $limit = max(1, min(100, $limit));
        $sql = 'SELECT t.id,t.category_id,t.user_id,t.title,t.reply_count,t.view_count,t.created_at,t.last_post_at,c.title AS category,u.username,u.display_name FROM topics t JOIN categories c ON c.id=t.category_id JOIN users u ON u.id=t.user_id WHERE t.status="normal" AND c.is_visible=1';
        $args = [];
        if ($afterId !== null && $afterId > 0) { $sql .= ' AND t.id<?'; $args[] = $afterId; }
        return h($sql.' ORDER BY t.id DESC LIMIT '.$limit, $args)->fetchAll();
    }
    public function user(string $username): ?array
    {
        if ($username === '') return null;
        $row = h('SELECT id,username,display_name,points,bio,avatar_path,created_at FROM users WHERE username=? AND status="active"', [$username])->fetch();
        return is_array($row) ? $row : null;
    }
    public function category(int $id): ?array
    {
        if ($id < 1) return null;
        $row = h('SELECT id,slug,title,description,position FROM categories WHERE id=? AND is_visible=1', [$id])->fetch();
        return is_array($row) ? $row : null;
    }
}

final class ContentDraft
{
    public function __construct(public readonly string $kind, public readonly string $title, public readonly string $body, public readonly int $categoryId) {}
    public function with(string $title, string $body, int $categoryId): self { return new self($this->kind, $title, $body, $categoryId); }
}

final class UserProfileDraft
{
    public function __construct(public readonly string $email, public readonly string $bio, public readonly string $locale) {}
    public function with(string $email, string $bio, string $locale): self { return new self($email, $bio, $locale); }
}

final class PostUpdateDraft
{
    public function __construct(public readonly int $postId, public readonly int $topicId, public readonly int $revision, public readonly bool $isTopic, public readonly string $title, public readonly string $body, public readonly int $categoryId) {}
    public function with(string $title, string $body, int $categoryId): self { return new self($this->postId, $this->topicId, $this->revision, $this->isTopic, $title, $body, $categoryId); }
}

final class DeleteRequest
{
    public function __construct(public readonly string $targetType, public readonly int $targetId, public readonly int $topicId, public readonly int $categoryId, public readonly int $actorId, public readonly string $mode, public readonly string $reason) {}
    public function with(string $mode, string $reason): self { return new self($this->targetType, $this->targetId, $this->topicId, $this->categoryId, $this->actorId, $mode, $reason); }
}

final class PluginCommandRegistrar
{
    use PluginRegistryBinding;
    public function filter(string $command, callable $handler, int $priority = 0): void
    {
        if (!in_array($command, PluginApiCapabilities::COMMANDS, true)) throw new InvalidArgumentException('Unknown plugin command.');
        extension_validate_priority($priority);
        $this->registry['commands'][$command][] = ['plugin'=>$this->id, 'priority'=>$priority, 'handler'=>$handler];
    }
}

final class PluginPolicyRegistrar
{
    use PluginRegistryBinding;
    public function allow(string $ability, callable $handler, int $priority = 0): void
    {
        if (!in_array($ability, PluginApiCapabilities::POLICIES, true)) throw new InvalidArgumentException('Unknown plugin policy.');
        extension_validate_priority($priority);
        $this->registry['policies'][$ability][] = ['plugin'=>$this->id, 'priority'=>$priority, 'handler'=>$handler];
    }
}

final class PostAction
{
    public function __construct(public readonly string $id, public readonly string $label, public readonly string $href, public readonly string $placement = 'primary', public readonly int $priority = 0) {}
}

final class PluginNavigationRegistrar
{
    use PluginRegistryBinding;

    public function add(NavigationLink $link): void
    {
        if (!str_starts_with($link->id, $this->id.'-') || !preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $link->id) || $link->label === '' || text_length($link->label) > 80 || !ExtensionLink::validHref($link->href) || !in_array($link->surface, PluginApiCapabilities::NAVIGATION_LINK_SURFACES, true) || $link->priority < -1000 || $link->priority > 1000 || isset($this->registry['navigation_links'][$link->surface][$link->id])) {
            throw new InvalidArgumentException('Invalid plugin navigation link.');
        }
        $this->registry['navigation_links'][$link->surface][$link->id] = ['plugin'=>$this->id, 'link'=>$link];
    }
}

final class PluginPreloadContext
{
    public function __construct(private string $plugin, private string $surface, private array $view, private bool $writable = false) {}
    public function view(): array { return $this->view; }
    public function put(string $key, mixed $value): void
    {
        if (!$this->writable) throw new LogicException('Preload values are read-only outside a preloader.');
        if (!preg_match('/^[a-z][a-z0-9._-]{0,63}$/', $key) || !extension_config_value_valid($value)) throw new InvalidArgumentException('Invalid preload value.');
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($encoded) > LITEBBS_EXTENSION_PRELOAD_MAX_BYTES) throw new RuntimeException('Preload value exceeds the request limit.');
        $state =& request_cache_state();
        $storeKey = '@extension-preloads:'.$this->plugin.':'.$this->surface;
        $store = $state[$storeKey] ?? ['bytes'=>0, 'values'=>[]];
        $previous = isset($store['values'][$key]) ? strlen(json_encode($store['values'][$key], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '') : 0;
        $bytes = $store['bytes'] - $previous + strlen($encoded);
        if ($bytes > LITEBBS_EXTENSION_PRELOAD_MAX_BYTES) throw new RuntimeException('Preload store exceeds the request limit.');
        $store['bytes'] = $bytes;
        $store['values'][$key] = $value;
        $state[$storeKey] = $store;
    }
    public function get(string $key, mixed $default = null): mixed
    {
        if (!preg_match('/^[a-z][a-z0-9._-]{0,63}$/', $key)) throw new InvalidArgumentException('Invalid preload key.');
        $state =& request_cache_state();
        return $state['@extension-preloads:'.$this->plugin.':'.$this->surface]['values'][$key] ?? $default;
    }
}

final class PostActionProvider
{
    public readonly Closure $provider;
    public function __construct(callable $provider, public readonly int $priority = 0) { $this->provider = Closure::fromCallable($provider); }
}

final class PluginPostViewRegistrar
{
    use PluginRegistryBinding;
    public function decorate(callable $handler, int $priority = 0): void
    {
        if ($priority < -1000 || $priority > 1000) throw new InvalidArgumentException('Invalid post view priority.');
        $this->registry['post_views'][] = ['plugin'=>$this->id, 'priority'=>$priority, 'handler'=>$handler];
    }
}

final class PluginPostActionRegistrar
{
    use PluginRegistryBinding;
    public function add(PostAction $action): void
    {
        extension_validate_post_action($action);
        $this->registry['post_actions'][] = ['plugin'=>$this->id, 'action'=>$action];
    }
    public function provide(PostActionProvider $provider): void
    {
        if ($provider->priority < -1000 || $provider->priority > 1000) throw new InvalidArgumentException('Invalid post action provider.');
        $this->registry['post_action_providers'][] = ['plugin'=>$this->id, 'provider'=>$provider];
    }
}

final class PluginTopicListRegistrar
{
    use PluginRegistryBinding;
    public function titleSuffix(callable $renderer, int $priority = 0): void
    {
        if ($priority < -1000 || $priority > 1000) throw new InvalidArgumentException('Invalid topic list priority.');
        $this->registry['topic_title_suffixes'][] = ['plugin'=>$this->id, 'priority'=>$priority, 'renderer'=>$renderer];
    }
    public function column(TopicListColumn $column): void
    {
        if (!str_starts_with($column->id, $this->id.'-') || !preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $column->id) || $column->label === '' || text_length($column->label) > 80 || $column->priority < -1000 || $column->priority > 1000 || isset($this->registry['topic_list_columns'][$column->id])) throw new InvalidArgumentException('Invalid topic list column.');
        $this->registry['topic_list_columns'][$column->id] = ['plugin'=>$this->id, 'column'=>$column];
    }
}

final class PublicProfileTab
{
    public readonly Closure $allowed;
    public readonly Closure $renderer;
    public readonly ?Closure $loader;
    public function __construct(public readonly string $id, public readonly string $label, callable $allowed, callable $renderer, public readonly int $priority = 0, ?callable $loader = null) { $this->allowed = Closure::fromCallable($allowed); $this->renderer = Closure::fromCallable($renderer); $this->loader = $loader === null ? null : Closure::fromCallable($loader); }
}

final class PublicProfilePageRequest
{
    public function __construct(public readonly array $profile, public readonly ?array $viewer, public readonly int $page, public readonly int $pageSize)
    {
        if ($page < 1 || $page > 200) throw new InvalidArgumentException('Invalid public profile page.');
    }
}

final class PublicProfilePage
{
    public function __construct(public readonly array $items, public readonly bool $hasMore = false)
    {
        if (!extension_config_value_valid($items)) throw new InvalidArgumentException('Invalid public profile page.');
    }
    public function hasMore(): bool { return $this->hasMore; }
}

final class PluginPublicProfileRegistrar
{
    use PluginRegistryBinding;
    public function tab(PublicProfileTab $tab): void
    {
        if (!str_starts_with($tab->id, $this->id.'-') || !preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $tab->id) || $tab->label === '' || text_length($tab->label) > 80 || $tab->priority < -1000 || $tab->priority > 1000 || isset($this->registry['public_profile_tabs'][$tab->id])) throw new InvalidArgumentException('Invalid public profile tab.');
        $this->registry['public_profile_tabs'][$tab->id] = ['plugin'=>$this->id, 'tab'=>$tab];
    }
}

final class ProfileTab
{
    public readonly Closure $renderer;
    public function __construct(public readonly string $id, public readonly string $label, callable $renderer, public readonly int $priority = 0) { $this->renderer = Closure::fromCallable($renderer); }
}

final class PluginProfileRegistrar
{
    use PluginRegistryBinding;
    public function tab(ProfileTab $tab): void
    {
        if (!str_starts_with($tab->id, $this->id.'-') || !preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $tab->id) || $tab->label === '' || text_length($tab->label) > 80 || $tab->priority < -1000 || $tab->priority > 1000 || isset($this->registry['profile_tabs'][$tab->id])) throw new InvalidArgumentException('Invalid profile tab.');
        $this->registry['profile_tabs'][$tab->id] = ['plugin'=>$this->id, 'tab'=>$tab];
    }
}

final class NotificationTab
{
    public readonly Closure $renderer;
    public function __construct(public readonly string $id, public readonly string $label, callable $renderer, public readonly int $priority = 0) { $this->renderer = Closure::fromCallable($renderer); }
}

final class PluginNotificationTabRegistrar
{
    use PluginRegistryBinding;
    public function tab(NotificationTab $tab): void
    {
        if (!str_starts_with($tab->id, $this->id.'-') || !preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $tab->id) || $tab->label === '' || text_length($tab->label) > 80 || $tab->priority < -1000 || $tab->priority > 1000 || isset($this->registry['notification_tabs'][$tab->id])) throw new InvalidArgumentException('Invalid notification tab.');
        $this->registry['notification_tabs'][$tab->id] = ['plugin'=>$this->id, 'tab'=>$tab];
    }
}

final class NotificationView
{
    public function __construct(public readonly array $notification, public readonly array $recipient) {}
}

final class NotificationPresenter
{
    public readonly Closure $renderer;
    public function __construct(public readonly string $kind, callable $renderer) { $this->renderer = Closure::fromCallable($renderer); }
}

final class PluginNotificationPresenterRegistrar
{
    use PluginRegistryBinding;
    public function add(NotificationPresenter $presenter): void
    {
        $prefix = 'plugin.'.$this->id.'.';
        if (!str_starts_with($presenter->kind, $prefix) || strlen($presenter->kind) > 96 || !preg_match('/^plugin\.[a-z][a-z0-9_-]{1,31}\.[a-z][a-z0-9._-]{1,31}$/', $presenter->kind) || isset($this->registry['notification_presenters'][$presenter->kind])) throw new InvalidArgumentException('Invalid notification presenter.');
        $this->registry['notification_presenters'][$presenter->kind] = ['plugin'=>$this->id, 'presenter'=>$presenter];
    }
}

final class AvatarProvider
{
    public readonly Closure $resolver;
    public function __construct(callable $resolver, public readonly int $priority = 0) { $this->resolver = Closure::fromCallable($resolver); }
}

final class PluginAvatarRegistrar
{
    use PluginRegistryBinding;
    public function provide(AvatarProvider $provider): void
    {
        if ($provider->priority < -1000 || $provider->priority > 1000 || isset($this->registry['avatar_providers'][$this->id])) throw new InvalidArgumentException('Invalid avatar provider.');
        $this->registry['avatar_providers'][$this->id] = ['plugin'=>$this->id, 'provider'=>$provider];
    }
}

final class SeoContribution
{
    public function __construct(public readonly ?string $canonical = null, public readonly ?string $robots = null, public readonly array $jsonLd = [])
    {
        if (($canonical !== null && !extension_seo_canonical_valid($canonical)) || ($robots !== null && !in_array($robots, ['index,follow', 'noindex,follow', 'noindex,nofollow'], true)) || !extension_config_value_valid($jsonLd)) throw new InvalidArgumentException('Invalid SEO contribution.');
    }
}

final class PluginSeoRegistrar
{
    use PluginRegistryBinding;
    public function contribute(callable $provider, int $priority = 0): void
    {
        if ($priority < -1000 || $priority > 1000 || isset($this->registry['seo_providers'][$this->id])) throw new InvalidArgumentException('Invalid SEO provider.');
        $this->registry['seo_providers'][$this->id] = ['plugin'=>$this->id, 'priority'=>$priority, 'provider'=>Closure::fromCallable($provider)];
    }
}

final class PluginAuthenticationRegistrar
{
    use PluginRegistryBinding;
    public function afterPassword(callable $provider, int $priority = 0): void
    {
        if ($priority < -1000 || $priority > 1000 || isset($this->registry['authentication_providers'][$this->id])) throw new InvalidArgumentException('Invalid authentication provider.');
        $this->registry['authentication_providers'][$this->id] = ['plugin'=>$this->id, 'priority'=>$priority, 'provider'=>Closure::fromCallable($provider)];
    }
}

final class PluginCommandPipeline
{
    public static function apply(string $command, ContentDraft|UserProfileDraft|PostUpdateDraft|DeleteRequest $draft, array $context): object
    {
        extension_runtime_load(null, 'commands', $command);
        $type = $draft::class;
        foreach (extension_registry()['commands'][$command] ?? [] as $entry) {
            if (extension_plugin_degraded($entry['plugin'])) continue;
            $next = extension_critical_callback($entry['plugin'], 'command.'.$command, $entry['handler'], [$draft, $context], 1);
            if ($next === null) continue;
            if ($next === false && $draft instanceof DeleteRequest) fail(403, '插件拒绝此删除操作');
            if (!$next instanceof $type) throw new RuntimeException(match ($type) {
                ContentDraft::class => 'Plugin command filter must return ContentDraft or null.',
                UserProfileDraft::class => 'Plugin profile command filter must return UserProfileDraft or null.',
                PostUpdateDraft::class => 'Plugin update command filter must return PostUpdateDraft or null.',
                DeleteRequest::class => 'Plugin delete command filter must return DeleteRequest, false, or null.',
            });
            $draft = $next;
        }
        return $draft;
    }
}

final class PluginRouteRegistrar
{
    use PluginRegistryBinding;

    public function add(string|array $methods, string $pattern, callable $handler, array $options = []): void
    {
        $this->front($methods, $pattern, $handler, $options);
    }

    public function front(string|array $methods, string $pattern, callable $handler, array $options = []): void
    {
        $methods = array_map('strtoupper', (array)$methods);
        extension_validate_public_plugin_route($this->id, $methods, $pattern);
        $options = extension_route_options($methods, $options);
        foreach ($this->registry['routes'] as $route) {
            if ($route['plugin'] === $this->id && $route['pattern'] === $pattern && array_intersect($route['methods'], $methods)) {
                throw new LogicException('Duplicate plugin route registration.');
            }
        }
        $this->registry['routes'][] = ['plugin'=>$this->id, 'methods'=>$methods, 'pattern'=>$pattern, 'handler'=>$handler, 'options'=>$options];
    }
}

final class PluginRequestRegistrar
{
    use PluginRegistryBinding;

    public function before(callable $handler, int $priority = 0): void
    {
        extension_validate_priority($priority);
        $this->registry['middleware']['request.before'][] = ['plugin'=>$this->id, 'priority'=>$priority, 'handler'=>$handler];
    }
}

final class PluginSlotRegistrar
{
    use PluginRegistryBinding;

    public function add(string $slot, callable $renderer, int $priority = 0): void
    {
        if (!preg_match('/^[a-z][a-z0-9._-]{1,63}$/', $slot)) throw new InvalidArgumentException('Invalid plugin slot.');
        if (!extension_hook_contract('slot', $slot)) throw new InvalidArgumentException('Unknown plugin slot.');
        extension_validate_priority($priority);
        $this->registry['slots'][$slot][] = ['plugin'=>$this->id, 'priority'=>$priority, 'renderer'=>$renderer];
    }
}

final class PluginEventRegistrar
{
    use PluginRegistryBinding;

    public function listen(string $event, callable $listener): void
    {
        if (!preg_match('/^[a-z][a-z0-9._-]{1,63}$/', $event)) throw new InvalidArgumentException('Invalid plugin event.');
        if (!extension_hook_contract('event', $event)) throw new InvalidArgumentException('Unknown plugin event.');
        $this->registry['events'][$event][] = ['plugin'=>$this->id, 'listener'=>$listener];
    }
}

final class PluginSignalRegistrar
{
    use PluginRegistryBinding;

    public function emit(string $signal, array $payload = []): void
    {
        extension_emit_signal($this->id, $signal, $payload);
    }

    public function listen(string $signal, callable $listener): void
    {
        $manifest = extension_plugin_manifest($this->id);
        if (!is_array($manifest) || !in_array($signal, extension_manifest_signals($manifest, $this->id)['subscribes'], true)) {
            throw new InvalidArgumentException('Plugin signal subscription is not declared in the manifest.');
        }
        $this->registry['signals'][$signal][] = ['plugin'=>$this->id, 'listener'=>$listener];
    }
}

final class PluginPreloadRegistrar
{
    use PluginRegistryBinding;

    public function add(string $slot, callable $loader): void
    {
        if (!preg_match('/^[a-z][a-z0-9._-]{1,63}$/', $slot)) throw new InvalidArgumentException('Invalid plugin preload slot.');
        if (!extension_hook_contract('preload', $slot)) throw new InvalidArgumentException('Unknown plugin preload slot.');
        $this->registry['preloads'][$slot][] = ['plugin'=>$this->id, 'loader'=>$loader];
    }
}

final class PluginAssetRegistrar
{
    use PluginRegistryBinding;

    public function css(string $path, array $pages = ['all']): void
    {
        if (!preg_match('~^[A-Za-z0-9_-]+(?:/[A-Za-z0-9._-]+)*\.css$~', $path)) throw new InvalidArgumentException('Invalid plugin CSS asset.');
        $this->registry['assets'][] = ['plugin'=>$this->id, 'path'=>$path, 'type'=>'css', 'pages'=>extension_asset_pages($pages)];
    }

    public function js(string $path, array $pages = ['all']): void
    {
        if (!preg_match('~^[A-Za-z0-9_-]+(?:/[A-Za-z0-9._-]+)*\.js$~', $path)) throw new InvalidArgumentException('Invalid plugin JavaScript asset.');
        $this->registry['assets'][] = ['plugin'=>$this->id, 'path'=>$path, 'type'=>'js', 'pages'=>extension_asset_pages($pages)];
    }

    /** Request a declared asset only when the plugin actually rendered it. */
    public function require(string $path): void
    {
        extension_require_asset($this->id, $path);
    }

    public function json(array $data): \LiteBBS\Framework\Response
    {
        $assets = extension_asset_handles(null, $this->id);
        if ($assets) $data['assets'] = $assets;
        return (new \LiteBBS\Framework\Response())->json($data)->header('Cache-Control', 'private, no-store');
    }
}

final class PluginContentRegistrar
{
    use PluginRegistryBinding;

    public function markdown(callable $renderer, int $priority = 0): void
    {
        extension_validate_priority($priority);
        $this->registry['renderers']['post.markdown'][] = ['plugin'=>$this->id, 'priority'=>$priority, 'renderer'=>$renderer];
    }
}

final class PluginFilterRegistrar
{
    use PluginRegistryBinding;

    public function add(string $filter, callable $handler, int $priority = 0): void
    {
        if (!preg_match('/^[a-z][a-z0-9._-]{1,63}$/', $filter)) throw new InvalidArgumentException('Invalid plugin filter.');
        if (!extension_hook_contract('filter', $filter)) throw new InvalidArgumentException('Unknown plugin filter.');
        extension_validate_priority($priority);
        $this->registry['filters'][$filter][] = ['plugin'=>$this->id, 'priority'=>$priority, 'handler'=>$handler];
    }
}

final class PluginSettings
{
    use PluginRegistryBinding;

    public function get(): array { return $this->registry['plugins'][$this->id]['config'] ?? []; }

    public function values(array $schema): array
    {
        return extension_plugin_config_values($this->get(), $schema);
    }

    public function save(array $config): void
    {
        if (!extension_config_value_valid($config)) throw new InvalidArgumentException('Plugin configuration must contain JSON-compatible scalar values, arrays, and objects only.');
        $json = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($json) > 65535) throw new InvalidArgumentException('Plugin configuration exceeds 64 KiB.');
        h('UPDATE plugins SET config_json=? WHERE name=? AND enabled=1', [$json, $this->id]);
        if (!h('SELECT 1 FROM plugins WHERE name=? AND enabled=1', [$this->id])->fetchColumn()) throw new RuntimeException('Plugin configuration could not be saved.');
        $this->registry['plugins'][$this->id]['config'] = $config;
        invalidate('plugin-config:'.$this->id);
        extension_invalidate('plugins');
        audit('plugin.config.updated', 'plugin', null, ['name'=>$this->id]);
    }
}

final class PluginCache
{
    public function __construct(private string $id) {}

    public function remember(string $key, int $ttl, callable $loader): mixed
    {
        $baseKey = $this->key($key);
        $configKey = 'plugin-config:'.$this->id;
        $versions = cache_versions([$configKey, $baseKey]);
        $key = $baseKey.':'.$versions[$configKey].':'.$versions[$baseKey];
        $state =& request_cache_state();
        $miss = false;
        $value = cached($key, max(1, min(86400, $ttl)), function () use ($loader, &$miss, &$state): array {
            $miss = true;
            $state['@plugin-cache-misses:'.$this->id] = ((int)($state['@plugin-cache-misses:'.$this->id] ?? 0)) + 1;
            $loaded = $loader();
            if (!extension_config_value_valid($loaded)) throw new RuntimeException('Plugin cache values must be JSON-compatible.');
            return ['value'=>$loaded];
        });
        if (!$miss) $state['@plugin-cache-hits:'.$this->id] = ((int)($state['@plugin-cache-hits:'.$this->id] ?? 0)) + 1;
        return $value['value'] ?? null;
    }

    public function forget(string $key): void { invalidate($this->key($key)); }

    private function key(string $key): string
    {
        if (!preg_match('/^[a-z][a-z0-9._:-]{0,95}$/', $key)) throw new InvalidArgumentException('Invalid plugin cache key.');
        return 'plugin:'.$this->id.':'.$key;
    }
}

final class PluginDatabase
{
    private string $prefix;

    public function __construct(string $id) { $this->prefix = 'plg_'.str_replace('-', '_', $id).'_'; }

    public function table(string $name): string
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,55}$/', $name)) throw new InvalidArgumentException('Invalid plugin table name.');
        return $this->prefix.$name;
    }

    public function query(string $sql, array $parameters = []): PDOStatement
    {
        $normalized = trim($sql);
        if (str_contains($normalized, ';') || preg_match('~(?:--|/\*|\*/)~', $normalized) || !preg_match('/^(SELECT|INSERT|UPDATE|DELETE)\b/i', $normalized) || preg_match('/\b(?:ALTER|CREATE|DROP|TRUNCATE|GRANT|REVOKE|RENAME|CALL|LOAD|INTO\s+OUTFILE|INTO\s+DUMPFILE)\b/i', $normalized)) throw new RuntimeException('Plugin queries must be a single comment-free DML statement on plugin tables; use migrations for schema changes.');
        preg_match_all('/\b(?:FROM|JOIN|INTO)\s+(`?[a-zA-Z0-9_]+`?)/i', $normalized, $matches);
        $tables = array_map(static fn(string $table): string => trim($table, '`'), $matches[1] ?? []);
        if (preg_match('/^UPDATE\s+(`?[a-zA-Z0-9_]+`?)/i', $normalized, $update)) $tables[] = trim($update[1], '`');
        $tables = array_values(array_unique($tables));
        if (!$tables) throw new RuntimeException('Plugin query must reference a plugin table.');
        foreach ($tables as $table) if (!str_starts_with($table, $this->prefix)) throw new RuntimeException('Plugin queries may only reference the plugin table prefix.');
        return h($normalized, $parameters);
    }

}

final class PluginLogger
{
    public function __construct(private string $id) {}
    public function error(string $message): void { error_log('plugin['.$this->id.'] '.$message); }
}

final class ExtensionAssetBundle
{
    public const TYPES = ['css', 'js'];
    private const FORMAT_VERSION = 'v1';
    private const MAX_BYTES = 1048576;
    private const CACHE_TTL = 3600;
    private array $sources = [];
    private string $version = '';

    private function __construct(private string $type)
    {
        $versions = [];
        $bytes = 0;
        $assets = array_filter(extension_declared_assets(), static fn(array $asset): bool => $asset['common'] && $asset['type'] === $type);
        usort($assets, static fn(array $a, array $b): int => strcmp($a['plugin'], $b['plugin']));
        foreach ($assets as $asset) {
            $file = extension_secure_runtime_file(LITEBBS_ROOT.'/plugins/'.$asset['plugin'], $asset['path']);
            if ($file === null) continue;
            $size = filesize($file);
            if ($size === false || $bytes + $size > self::MAX_BYTES) continue;
            $version = asset_version($file);
            $key = $asset['plugin'].'/'.$asset['path'];
            if ($type === 'css') {
                [$eligible] = cached('common-css:v1:'.$version, self::CACHE_TTL, static function () use ($file): array {
                    $source = file_get_contents($file, false, null, 0, self::MAX_BYTES + 1);
                    return [is_string($source) && self::canBundleCss($source)];
                });
                if (!$eligible) continue;
            }
            $this->sources[$key] = $file;
            $versions[$key] = $version;
            $bytes += $size;
        }
        if ($versions) $this->version = hash('sha256', json_encode([self::FORMAT_VERSION, $type, $versions], JSON_THROW_ON_ERROR));
    }

    public static function forType(string $type): self
    {
        if (!in_array($type, self::TYPES, true)) throw new InvalidArgumentException('Invalid common asset type.');
        static $bundles = [];
        $key = cache_version('plugins').':'.$type;
        return $bundles[$key] ??= new self($type);
    }

    public static function canBundleCss(string $source): bool
    {
        // Keep files with URL or encoding dependencies at their original URLs.
        return !str_contains($source, '\\') && !str_starts_with($source, "\xef\xbb\xbf")
            && !preg_match('/@(?:import|charset|namespace)\b|\b(?:url|(?:-webkit-)?image-set|src)\s*\(/i', $source);
    }

    public function contains(array $asset): bool
    {
        return isset($this->sources[$asset['plugin'].'/'.$asset['path']]);
    }

    public function url(): ?string
    {
        return $this->version === '' ? null : '/plugin-assets/_common/assets.'.$this->type.'?v='.$this->version;
    }

    public function response(): \LiteBBS\Framework\Response
    {
        if ($this->version === '') return new \LiteBBS\Framework\Response('Not Found', 404);
        return extension_asset_http_response($this->type, $this->version, function (): ?string {
            [$body] = cached('common-asset:'.$this->version, self::CACHE_TTL, fn(): array => [$this->build()]);
            return $body;
        }, 'public, no-cache');
    }

    private function build(): ?string
    {
        $chunks = [];
        $bytes = 0;
        foreach ($this->sources as $file) {
            $source = file_get_contents($file, false, null, 0, self::MAX_BYTES - $bytes + 1);
            if (!is_string($source)) return null;
            $bytes += strlen($source);
            if ($bytes > self::MAX_BYTES || ($this->type === 'css' && !self::canBundleCss($source))) return null;
            $chunks[] = $this->type === 'css' ? $source : ";try { (function () {\n".$source."\n}).call(window); } catch (error) { console.error(error); }";
        }
        return implode("\n", $chunks);
    }
}

final class PluginAdminRegistrar
{
    use PluginRegistryBinding;
    public function page(string $path, string $title, callable $handler, array $options = []): void
    {
        $pluginPage = preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $path) === 1;
        if (!$pluginPage) throw new InvalidArgumentException('Plugin admin pages must use a page name inside /admin/plugins.');
        $managementPage = $path;
        $path = '/admin/plugins?plugin='.rawurlencode($this->id).'&page='.rawurlencode($path);
        $unknown = array_diff(array_keys($options), ['navigation','breadcrumbs','permission','audit','default']);
        if ($unknown) throw new InvalidArgumentException('Unknown plugin admin page option.');
        $permission = (string)($options['permission'] ?? 'admin');
        if (!in_array($permission, ['moderator','admin'], true)) throw new InvalidArgumentException('Invalid plugin admin permission.');
        if ($permission !== 'admin') throw new InvalidArgumentException('Plugin management pages require administrator permission.');
        foreach ($this->registry['admin_pages'] as $registered) if (($registered['plugin'] ?? '') === $this->id && (($registered['management_page'] ?? null) === $managementPage || $registered['path'] === $path)) throw new InvalidArgumentException('Duplicate plugin admin page path.');
        if (!empty($options['default'])) foreach ($this->registry['admin_pages'] as $registered) if ($registered['plugin'] === $this->id && !empty($registered['plugin_management_default'])) throw new InvalidArgumentException('Duplicate default plugin management page.');
        $breadcrumbs = (array)($options['breadcrumbs'] ?? []);
        if (!$breadcrumbs) $breadcrumbs = ['插件管理'=>'/admin/plugins', $title=>null];
        $this->registry['admin_pages'][] = ['plugin'=>$this->id,'path'=>$path,'management_page'=>$managementPage,'title'=>$title,'handler'=>$handler,'navigation'=>(string)($options['navigation']??$title),'breadcrumbs'=>$breadcrumbs,'permission'=>$permission,'audit'=>(string)($options['audit']??''),'plugin_management'=>true,'plugin_management_default'=>!empty($options['default'])];
    }
}

final class PluginForm
{
    private array $fields = [];
    private array $errors = [];
    private array $values = [];
    public function field(string $name, string $type, string $label, array $rules = []): self
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/', $name) || !in_array($type, ['text','email','number','textarea','select','checkbox','url'], true)) throw new InvalidArgumentException('Invalid form field.');
        $this->fields[$name] = ['type'=>$type,'label'=>$label,'rules'=>$rules];
        return $this;
    }
    public function validate(array $input): bool
    {
        $this->errors=[];$this->values=[];
        foreach ($this->fields as $name=>$field) {
            $raw=$input[$name]??null;$rules=$field['rules'];$type=$field['type'];
            $value=$type==='checkbox'?in_array($raw,[true,1,'1','on'],true):trim(is_scalar($raw)?(string)$raw:'');
            if (($rules['required']??false) && ($value==='' || $value===false)) $this->errors[$name]='此字段必填';
            elseif (is_string($value) && isset($rules['max']) && text_length($value)>(int)$rules['max']) $this->errors[$name]='内容过长';
            elseif (is_string($value) && isset($rules['min']) && text_length($value)<(int)$rules['min']) $this->errors[$name]='内容过短';
            elseif ($type==='email' && $value!=='' && !filter_var($value,FILTER_VALIDATE_EMAIL)) $this->errors[$name]='邮箱格式无效';
            elseif ($type==='url' && $value!=='' && request_url_parts($value)===null) $this->errors[$name]='必须是有效 HTTPS 地址';
            elseif ($type==='number' && $value!=='' && !filter_var($value,FILTER_VALIDATE_INT)) $this->errors[$name]='必须是整数';
            elseif ($type==='select' && !in_array($value,(array)($rules['choices']??[]),true)) $this->errors[$name]='选项无效';
            $this->values[$name]=$type==='number'&&$value!==''?(int)$value:$value;
        }
        return !$this->errors;
    }
    public function values(): array { return $this->values; }
    public function errors(): array { return $this->errors; }
    public function render(string $action, string $submit = '保存'): string
    {
        $html='<form class="form" method="post" action="'.e($action).'"><input type="hidden" name="csrf" value="'.e(csrf()).'">';
        foreach($this->fields as $name=>$field){$value=$this->values[$name]??'';$error=$this->errors[$name]??'';$type=$field['type'];$html.='<label>'.e($field['label']);if($type==='textarea')$html.='<textarea name="'.e($name).'">'.e($value).'</textarea>';elseif($type==='select'){$html.='<select name="'.e($name).'">';foreach((array)($field['rules']['choices']??[]) as $choice)$html.='<option'.((string)$value===(string)$choice?' selected':'').'>'.e($choice).'</option>';$html.='</select>';}else{$html.='<input type="'.e($type).'" name="'.e($name).'" value="'.e($type==='checkbox'?'1':$value).'"'.($type==='checkbox'&&$value?' checked':'').'>';}$html.=$error!==''?'<small class="error">'.e($error).'</small>':'';$html.='</label>';}
        return $html.'<button class="primary">'.e($submit).'</button></form>';
    }
}

final class PluginForms { public function create(): PluginForm { return new PluginForm(); } }

final class PluginTaskRegistrar
{
    use PluginRegistryBinding;
    public function register(string $name, callable $handler, array $options = []): void
    {
        if(!preg_match('/^[a-z][a-z0-9._-]{1,63}$/',$name))throw new InvalidArgumentException('Invalid plugin task name.');
        $unknown=array_diff(array_keys($options),['retries','lease','every','payload']);if($unknown)throw new InvalidArgumentException('Unknown plugin task option.');
        $every=(int)($options['every']??0);if($every!==0&&($every<60||$every>2592000))throw new InvalidArgumentException('Recurring task interval must be between 60 seconds and 30 days.');
        $payload=$options['payload']??[];if(!is_array($payload)||!extension_config_value_valid($payload))throw new InvalidArgumentException('Recurring task payload must be JSON-compatible.');
        $this->registry['tasks'][$this->id.'.'.$name]=['plugin'=>$this->id,'name'=>$name,'handler'=>$handler,'retries'=>max(1,min(25,(int)($options['retries']??10))),'lease'=>max(30,min(3600,(int)($options['lease']??300))),'every'=>$every,'payload'=>$payload];
    }
    public function enqueue(string $name,array $payload=[],string $idempotencyKey='',int $delaySeconds=0): void
    {
        if (!isset($this->registry['tasks'][$this->id.'.'.$name])) throw new InvalidArgumentException('Plugin task is not registered.');
        if(!extension_config_value_valid($payload))throw new InvalidArgumentException('Task payload must be JSON-compatible.');
        $key=$idempotencyKey!==''?hash('sha256',$this->id.'|'.$name.'|'.$idempotencyKey):hash('sha256',$this->id.'|'.$name.'|'.json_encode($payload).'|'.bin2hex(random_bytes(8)));
        h('INSERT IGNORE INTO extension_jobs(plugin_name,task_name,idempotency_key,payload_json,available_at,created_at) VALUES(?,?,?,?,DATE_ADD(UTC_TIMESTAMP(6),INTERVAL ? SECOND),UTC_TIMESTAMP(6))',[$this->id,$name,$key,json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),max(0,min(86400,$delaySeconds))]);
    }
}

final class PluginTaskContext
{
    public function __construct(private int $jobId, private string $leaseToken, private int $leaseSeconds) {}
    public function touchLease(): bool
    {
        return h('UPDATE extension_jobs SET lease_until=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL ? SECOND) WHERE id=? AND lease_token=? AND completed_at IS NULL', [$this->leaseSeconds, $this->jobId, $this->leaseToken])->rowCount() === 1;
    }

}

final class PluginMetrics
{
    public function __construct(private string $id) {}
    public function observe(string $operation,float $milliseconds,int $sqlCount=0,bool $error=false): void { extension_metric_observe($this->id,$operation,$milliseconds,$sqlCount,$error); }
    public function status(string $status): void { if(!in_array($status,['healthy','degraded','disabled'],true))throw new InvalidArgumentException('Invalid plugin status.');$redis=redis_cache_client();if($redis)$redis->setex(shared_cache_key('plugin-status:'.$this->id),3600,$status); }
    public function snapshot(): array { return extension_metric_snapshot($this->id); }
}

final class PluginUploads
{
    public function __construct(private string $id) {}
    public function store(array $file,array $allowedMime,int $maxBytes=5242880): array
    {
        if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file((string)($file['tmp_name']??'')))throw new RuntimeException('Upload is invalid.');$size=(int)($file['size']??0);if($size<1||$size>$maxBytes)throw new RuntimeException('Upload size is invalid.');$mime=(new finfo(FILEINFO_MIME_TYPE))->file((string)$file['tmp_name']);if(!is_string($mime)||!in_array($mime,$allowedMime,true))throw new RuntimeException('Upload type is not allowed.');$extensions=['image/jpeg'=>'jpg','image/png'=>'png','image/gif'=>'gif','image/webp'=>'webp','application/pdf'=>'pdf','text/plain'=>'txt','application/zip'=>'zip'];if(!isset($extensions[$mime]))throw new RuntimeException('Upload type has no safe storage mapping.');$name=bin2hex(random_bytes(20)).'.'.$extensions[$mime];$relative='plugin/'.$this->id.'/'.$name;$directory=LITEBBS_ROOT.'/uploads/plugin/'.$this->id;if(!is_dir($directory)&&!mkdir($directory,0700,true))throw new RuntimeException('Upload directory is unavailable.');if(!move_uploaded_file((string)$file['tmp_name'],$directory.'/'.$name))throw new RuntimeException('Upload could not be stored.');return ['path'=>$relative,'name'=>basename((string)$file['name']),'mime'=>$mime,'size'=>$size];
    }
}

final class PluginNotifications
{
    public function __construct(private string $id) {}
    public function send(int $userId,int $actorId,string $kind,?int $topicId=null,?int $postId=null): int
    {
        $qualified='plugin.'.$this->id.'.'.$kind;if($userId<1||$actorId<1||!preg_match('/^[a-z][a-z0-9._-]{1,31}$/',$kind)||strlen($qualified)>96)throw new InvalidArgumentException('Invalid notification.');$create=static fn():int=>extension_create_notification($userId,$actorId,$qualified,$topicId,$postId);$id=db()->inTransaction()?$create():\LiteBBS\Application\transaction_manager()->run($create);invalidate_user_cache($userId);return $id;
    }
}

final class PluginSearchRegistrar
{
    private array $registry;
    public function __construct(private string $id,array &$registry){$this->registry =& $registry;}
    public function provider(string $name,callable $search):void{if(!preg_match('/^[a-z][a-z0-9_-]{1,31}$/',$name))throw new InvalidArgumentException('Invalid search provider.');$this->registry['search'][$this->id.'.'.$name]=['plugin'=>$this->id,'handler'=>$search];}
    public function index(string $documentId,string $title,string $body,string $url):void{if(!preg_match('/^[A-Za-z0-9._:-]{1,128}$/',$documentId)||text_length($title)>200||text_length($body)>20000||!preg_match('~^/(?!/)~',$url))throw new InvalidArgumentException('Invalid search document.');h('INSERT INTO plugin_search_documents(plugin_name,document_id,title,body,url,updated_at) VALUES(?,?,?,?,?,UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE title=VALUES(title),body=VALUES(body),url=VALUES(url),updated_at=VALUES(updated_at)',[$this->id,$documentId,$title,$body,$url]);$this->invalidate();}
    public function remove(string $documentId):void{h('DELETE FROM plugin_search_documents WHERE plugin_name=? AND document_id=?',[$this->id,$documentId]);$this->invalidate();}
    public function invalidate():void{invalidate('plugin-search:'.$this->id);}
}

final class PluginUserFields
{
    private array $registry;
    public function __construct(private string $id,array &$registry){$this->registry =& $registry;}
    public function register(string $name,string $label,array $rules=[]):void{if(!preg_match('/^[a-z][a-z0-9_]{0,31}$/',$name))throw new InvalidArgumentException('Invalid user field.');$this->registry['user_fields'][$this->id.'.'.$name]=['plugin'=>$this->id,'name'=>$name,'label'=>$label,'rules'=>$rules];}
    public function get(int $userId,string $name):mixed{$json=h('SELECT value_json FROM plugin_user_field_values WHERE plugin_name=? AND field_name=? AND user_id=?',[$this->id,$name,$userId])->fetchColumn();return is_string($json)?json_decode($json,true):null;}
    public function set(int $userId,string $name,mixed $value):void{$field=$this->registry['user_fields'][$this->id.'.'.$name]??null;if(!is_array($field)||!extension_config_value_valid($value))throw new InvalidArgumentException('Invalid user field value.');$rules=$field['rules'];if(isset($rules['max'])&&is_string($value)&&text_length($value)>(int)$rules['max'])throw new InvalidArgumentException('User field value is too long.');$json=json_encode($value,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);if(strlen($json)>4096)throw new InvalidArgumentException('User field value is too large.');h('INSERT INTO plugin_user_field_values(plugin_name,field_name,user_id,value_json,updated_at) VALUES(?,?,?,?,UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE value_json=VALUES(value_json),updated_at=VALUES(updated_at)',[$this->id,$name,$userId,$json]);}
}

final class LiteBBSExtensionRuntime
{
public static function extension_validate_v2_plugin(string $directory, string $name): void {
    $manifest = json_decode((string)file_get_contents($directory.'/plugin.json'), true);
    $entry = is_array($manifest) ? (string)($manifest['entry'] ?? '') : '';
    $class = is_array($manifest) ? (string)($manifest['class'] ?? '') : '';
    if (!is_array($manifest) || ($manifest['schema'] ?? null) !== 1 || ($manifest['id'] ?? '') !== $name || !preg_match('/^\d+\.\d+\.\d+$/', (string)($manifest['version'] ?? '')) || !is_array($manifest['requires'] ?? null) || !extension_supports_core((string)($manifest['requires']['core'] ?? '')) || !extension_v2_entry_file($directory, $entry) || !extension_class_name_valid($class)) throw new RuntimeException('新插件清单无效');
    $prefix = 'plg_'.str_replace('-', '_', $name).'_';
    $tables = $manifest['database_tables'] ?? [];
    if (!is_array($tables) || count($tables) > 100 || count($tables) !== count(array_unique($tables))) throw new RuntimeException('新插件 database_tables 必须是无重复的有效数组');
    foreach ($tables as $table) if (!is_string($table) || !preg_match('/^'.preg_quote($prefix, '/').'[a-z][a-z0-9_]{0,55}$/', $table)) throw new RuntimeException('新插件数据表必须以 '.$prefix.' 开头');
    extension_manifest_admin_path($manifest, $name);
    extension_manifest_public_route_prefix($manifest);
    extension_manifest_permissions($manifest);
    extension_manifest_links($manifest);
    extension_manifest_entry_defaults($manifest);
    extension_manifest_named_capabilities($manifest, 'commands', PluginApiCapabilities::COMMANDS);
    extension_manifest_named_capabilities($manifest, 'policies', PluginApiCapabilities::POLICIES);
    extension_manifest_services($manifest);
    extension_manifest_extension_flags($manifest);
    extension_manifest_signals($manifest, $name);
    extension_manifest_anonymous_cache_slots($manifest);
    extension_manifest_autoload($manifest, $directory);
    foreach (extension_manifest_hook_keys() as $kind => $key) extension_manifest_hooks($manifest, $kind);
    foreach (extension_manifest_assets($manifest) ?? [] as $asset) {
        if (extension_secure_runtime_file($directory, (string)$asset['path']) === null) throw new RuntimeException('新插件声明的资源文件不存在：'.$asset['path']);
    }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    $count = 0;
    foreach ($files as $file) {
        if (++$count > 300 || $file->isLink() || !$file->isFile() || $file->getSize() > 2097152) throw new RuntimeException('新插件包含过多文件、链接或超限文件');
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($directory) + 1));
        $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
        if (!in_array($extension, ['json','php','css','js','png','jpg','jpeg','gif','webp','svg','txt','md','map'], true) || str_starts_with($relative, '.') || str_contains($relative, '/.')) throw new RuntimeException('新插件包含不允许的文件：'.$relative);
        if ($extension === 'php' && !str_starts_with($relative, 'src/') && !str_starts_with($relative, 'migrations/')) throw new RuntimeException('新插件 PHP 文件必须位于 src 或 migrations 目录');
        if ($extension === 'php') extension_structure_preflight_php((string)file_get_contents($file->getPathname()), $relative);
        if (str_starts_with($relative, 'migrations/')) {
            if (!preg_match('~^migrations/[0-9]{8}_[0-9]{4}_[a-z0-9_]+\.php$~', $relative)) throw new RuntimeException('新插件迁移文件名无效');
            extension_validate_migration_source((string)file_get_contents($file->getPathname()), $relative, $prefix);
        }
    }
    if ($prefix === '') throw new RuntimeException('插件数据表前缀无效');
}

public static function extension_manifest_permissions(array $manifest): array
{
    static $cache = [];
    $key = hash('sha256', serialize($manifest['permissions'] ?? []));
    if (array_key_exists($key, $cache)) return $cache[$key];
    $permissions = $manifest['permissions'] ?? null;
    if (!is_array($permissions) || count($permissions) > 16) throw new RuntimeException('Plugin permissions must be a valid array.');
    foreach ($permissions as $permission) {
        if (!is_string($permission) || !in_array($permission, ['database', 'storage', 'routes', 'views', 'assets', 'security', 'services'], true)) {
            throw new RuntimeException('Plugin permissions contain an invalid value.');
        }
    }
    if (count($permissions) !== count(array_unique($permissions))) throw new RuntimeException('Plugin permissions must not contain duplicates.');
    return $cache[$key] = $permissions;
}

public static function extension_manifest_links(array $manifest): array
{
    $links = $manifest['links'] ?? [];
    if (!is_array($links) || count($links) > 64) throw new RuntimeException('Plugin links declaration is invalid.');
    $valid = [];
    foreach ($links as $link) {
        if (!is_array($link)) throw new RuntimeException('Plugin link declaration is invalid.');
        $surface = (string)($link['surface'] ?? '');
        $id = (string)($link['id'] ?? '');
        $label = (string)($link['label'] ?? '');
        $href = (string)($link['href'] ?? '');
        $priority = (int)($link['priority'] ?? 0);
        $when = $link['when'] ?? 'all';
        if (!in_array($surface, ExtensionLink::SURFACES, true) || !preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $id) || $label === '' || text_length($label) > 80 || !ExtensionLink::validHref($href) || !in_array($when, ['all','guest','member','admin'], true) || $priority < -1000 || $priority > 1000 || isset($valid[$surface.'|'.$id])) throw new RuntimeException('Plugin link declaration is invalid.');
        $parameters = $link['parameters'] ?? [];
        if (!is_array($parameters) || count($parameters) > count(ExtensionLink::CONTEXT_KEYS)) throw new RuntimeException('Invalid plugin link parameters.');
        foreach ($parameters as $name => $source) {
            if (!is_string($name) || !preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $name) || !in_array($source, ExtensionLink::CONTEXT_KEYS, true)) {
                throw new RuntimeException('Invalid plugin link parameter.');
            }
        }
        $valid[$surface.'|'.$id] = new ExtensionLink($surface, $id, $label, $href, $priority, $when, $parameters);
    }
    return array_values($valid);
}

public static function extension_manifest_entry_defaults(array $manifest): array
{
    $entries = $manifest['entries'] ?? [];
    if (!is_array($entries) || count($entries) > 64) throw new RuntimeException('Plugin entries declaration is invalid.');
    foreach ($entries as $id=>$enabled) if (!is_string($id) || !preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $id) || !is_bool($enabled)) throw new RuntimeException('Plugin entries declaration is invalid.');
    return $entries;
}

public static function extension_manifest_named_capabilities(array $manifest, string $field, array $allowed): array
{
    static $cache = [];
    $key = $field."\0".hash('sha256', serialize($manifest[$field] ?? []));
    if (array_key_exists($key, $cache)) return $cache[$key];
    $items = $manifest[$field] ?? [];
    if (!is_array($items) || array_diff($items, $allowed) || count($items) !== count(array_unique($items))) throw new RuntimeException('Plugin '.$field.' declaration is invalid.');
    return $cache[$key] = array_values($items);
}

public static function extension_manifest_services(array $manifest): array
{
    static $cache = [];
    $raw = array_key_exists('services', $manifest) ? $manifest['services'] : '__none__';
    $key = hash('sha256', serialize($raw));
    if (array_key_exists($key, $cache)) return $cache[$key];
    $services = $manifest['services'] ?? [];
    if (!is_array($services) || !array_is_list($services) || count($services) > 32 || count($services) !== count(array_unique($services))) throw new RuntimeException('Plugin services declaration is invalid.');
    foreach ($services as $service) {
        if (!is_string($service)) throw new RuntimeException('Plugin services declaration is invalid.');
        extension_service_contract($service);
    }
    return $cache[$key] = $services;
}

public static function extension_manifest_extension_flags(array $manifest): array
{
    static $cache = [];
    $raw = array_key_exists('extensions', $manifest) ? $manifest['extensions'] : '__none__';
    $key = hash('sha256', serialize($raw));
    if (array_key_exists($key, $cache)) return $cache[$key];
    $flags = $manifest['extensions'] ?? [];
    if (!is_array($flags)) throw new RuntimeException('Plugin extensions declaration is invalid.');
    $allowed = PluginApiCapabilities::EXTENSION_FLAGS;
    if (array_diff(array_keys($flags), $allowed)) throw new RuntimeException('Plugin extensions declaration is invalid.');
    foreach ($flags as $enabled) if (!is_bool($enabled)) throw new RuntimeException('Plugin extensions declaration is invalid.');
    return $cache[$key] = $flags + array_fill_keys($allowed, false);
}

public static function extension_manifest_signals(array $manifest, string $id): array
{
    static $cache = [];
    $raw = array_key_exists('signals', $manifest) ? $manifest['signals'] : '__none__';
    $key = $id."\0".hash('sha256', serialize($raw));
    if (array_key_exists($key, $cache)) return $cache[$key];
    $signals = $manifest['signals'] ?? [];
    if (!is_array($signals) || array_diff(array_keys($signals), ['publishes', 'subscribes'])) throw new RuntimeException('Plugin signals declaration is invalid.');
    $valid = ['publishes'=>[], 'subscribes'=>[]];
    foreach (['publishes', 'subscribes'] as $kind) {
        $declared = $signals[$kind] ?? [];
        if (!is_array($declared) || count($declared) > 64) throw new RuntimeException('Plugin signals declaration is invalid.');
        foreach ($declared as $signal) {
            if (!is_string($signal) || !preg_match('/^[a-z][a-z0-9_-]{1,31}\.[a-z][a-z0-9._-]{0,63}$/', $signal)) throw new RuntimeException('Plugin signal name is invalid.');
            if ($kind === 'publishes' && !str_starts_with($signal, $id.'.')) throw new RuntimeException('Published plugin signals must use the plugin ID prefix.');
            if (in_array($signal, $valid[$kind], true)) throw new RuntimeException('Plugin signals declaration must not contain duplicates.');
            $valid[$kind][] = $signal;
        }
    }
    return $cache[$key] = $valid;
}

public static function extension_manifest_relationships(array $manifest): array
{
    $metadata =& extension_manifest_metadata($manifest);
    $cache =& $metadata['values'];
    $key = $metadata['fingerprint'];
    if (array_key_exists($key, $cache)) return $cache[$key];
    $result = ['dependencies'=>[], 'conflicts'=>[], 'integrations'=>[], 'capabilities'=>[]];
    foreach (array_keys($result) as $k) {
        $items = $manifest[$k] ?? [];
        if (!is_array($items) || count($items) > 64) throw new RuntimeException('Invalid plugin '.$k.' declaration.');
        foreach ($items as $id=>$constraint) {
            if (is_int($id)) { $id = (string)$constraint; $constraint = '*'; }
            if (!is_string($id) || !preg_match('/^[a-z][a-z0-9._-]{1,63}$/', $id) || !is_string($constraint)) throw new RuntimeException('Invalid plugin '.$k.' declaration.');
            if ($constraint !== '*' && !extension_version_satisfies('999999.0.0', $constraint) && !preg_match('/^(?:\^|~|>=|<=|>|<|=)?\d+\.\d+(?:\.\d+)?(?:\s+(?:>=|<=|>|<|=)\d+\.\d+(?:\.\d+)?)*$/', $constraint)) throw new RuntimeException('Invalid version constraint for '.$id.'.');
            $result[$k][$id] = $constraint;
        }
    }
    return $cache[$key] = $result;
}

public static function extension_dependency_report(string $id, array $manifest, bool $requireEnabled = true, ?array $installed = null, bool $checkReverseConflicts = true): array
{
    $relations = extension_manifest_relationships($manifest);
    $installed ??= extension_installed_plugin_versions();
    $errors = [];
    $optional = [];
    foreach ($relations['dependencies'] as $dependency=>$constraint) {
        $record = $installed[$dependency] ?? null;
        if (!$record || ($requireEnabled && !$record['enabled'])) $errors[] = '缺少依赖 '.$dependency;
        elseif ($constraint !== '*' && !extension_version_satisfies($record['version'], $constraint)) $errors[] = '依赖 '.$dependency.' 版本不满足 '.$constraint;
    }
    foreach ($relations['conflicts'] as $conflict=>$constraint) {
        $record = $installed[$conflict] ?? null;
        if ($record && $record['enabled'] && ($constraint === '*' || extension_version_satisfies($record['version'], $constraint))) $errors[] = '与已启用插件 '.$conflict.' 冲突';
    }
    // Lifecycle mutations check both directions. Runtime eligibility already
    // evaluates each installed manifest, so repeating the reverse scan is quadratic.
    foreach ($checkReverseConflicts ? $installed : [] as $other=>$record) {
        if ($other === $id || !$record['enabled']) continue;
        $constraint = extension_manifest_relationships(extension_plugin_manifest($other) ?? [])['conflicts'][$id] ?? null;
        if ($constraint !== null && ($constraint === '*' || extension_version_satisfies((string)($manifest['version'] ?? ''), $constraint))) {
            $message = '与已启用插件 '.$other.' 冲突';
            if (!in_array($message, $errors, true)) $errors[] = $message;
        }
    }
    $capabilities = extension_core_capabilities();
    foreach ($relations['capabilities'] as $capability=>$constraint) {
        if (!isset($capabilities[$capability]) || ($constraint !== '*' && !extension_version_satisfies($capabilities[$capability], $constraint))) $errors[] = '核心能力不可用：'.$capability;
    }
    foreach ($relations['integrations'] as $integration=>$constraint) {
        $record = $installed[$integration] ?? null;
        $optional[$integration] = (bool)($record && $record['enabled'] && ($constraint === '*' || extension_version_satisfies($record['version'], $constraint)));
    }
    return ['ok'=>$errors === [], 'errors'=>$errors, 'integrations'=>$optional];
}

public static function extension_hook_registry(): array
{
    static $surfaces;
    if ($surfaces !== null) return $surfaces;
    $html = ['version'=>1,'strict'=>false,'return'=>'html'];
    $htmlV2 = ['version'=>2,'strict'=>false,'return'=>'html'];
    $read = array_fill_keys(ReadSelection::SURFACES, ['version'=>1,'strict'=>true,'return'=>'id_list_or_null']);
    $surfaces = [
        'boot'=>[
            'request.start'=>['version'=>1,'strict'=>true,'return'=>'void'],
        ],
        'slot'=>[
            ...array_fill_keys([
                'head.assets','navigation.primary','page.content.before','page.content.after',
                'login.form.fields.after','login.form.after','register.form.fields.after','register.form.after',
                'member.profile.form.after','page.main.before','page.main.after',
            ], $html),
            ...array_fill_keys(['page.header.after','page.footer.before','sidebar.sections'], $htmlV2),
            'footer.before'=>$html,
            'body.end'=>$html,
            ...array_fill_keys(['home.feed.before','home.feed.after','category.header.after','category.feed.before','category.feed.after'], $htmlV2),
            ...array_fill_keys(['topic.create.fields','topic.create.sidebar','topic.edit.fields','topic.edit.sidebar','topic.header.after','topic.actions.after'], $html),
            ...array_fill_keys(['topic.thread.before','topic.thread.after'], $htmlV2),
            ...array_fill_keys([
                'post.before','reply.create.fields','reply.create.sidebar','reply.edit.fields','reply.edit.sidebar',
                'reply.form.after','post.edit.fields','post.edit.form.after','profile.header.after','profile.content.after',
                'post.after-body','post.after','admin.head','admin.navigation','admin.content.before','admin.content.after',
            ], $html),
        ],
        'middleware'=>[
            'request.before'=>['version'=>1,'strict'=>true,'return'=>'response_or_null'],
        ],
        'preload'=>array_fill_keys(['home.feed.items','category.feed.items','topic.replies','notification.list','post.after-body','post.after'],
            ['version'=>1,'strict'=>false,'return'=>'void']),
        'renderer'=>[
            'post.markdown'=>['version'=>1,'strict'=>false,'return'=>'html'],
        ],
        'filter'=>[
            'post.markdown.source'=>['version'=>1,'strict'=>true,'return'=>'markdown'],
            'post.rendered'=>['version'=>1,'strict'=>false,'return'=>'html'],
            'post.row'=>['version'=>1,'strict'=>true,'return'=>'html_or_null'],
            'view.document'=>['version'=>1,'strict'=>true,'return'=>'html_or_null'],
        ],
        'event'=>[
            ...array_fill_keys(['topic.create.preflight','topic.created','post.created','post.updated','topic.deleting'],
                ['version'=>1,'strict'=>false,'sync'=>true,'sensitive'=>true,'deprecated_since'=>'1.1']),
            'topic.create.preflight.v2'=>['version'=>2,'strict'=>true,'sync'=>true,'fields'=>['actor_id'=>'int','title'=>'string','body'=>'string','category_id'=>'int','uploads'=>'uploads']],
            'topic.deleting.v2'=>['version'=>2,'strict'=>true,'sync'=>true,'fields'=>['topic_id'=>'int','category_id'=>'int','actor_id'=>'int','post_ids'=>'int_list']],
            'topic.created.v2'=>['version'=>2,'strict'=>true,'sync'=>true,'fields'=>['topic_id'=>'int','post_id'=>'int','actor_id'=>'int','title'=>'string','body'=>'string','category_id'=>'int','uploads'=>'uploads']],
            'post.created.v2'=>['version'=>2,'strict'=>true,'sync'=>true,'fields'=>['topic_id'=>'int','post_id'=>'int','actor_id'=>'int','body'=>'string','uploads'=>'uploads']],
            'post.updated.v2'=>['version'=>2,'strict'=>true,'sync'=>true,'fields'=>['topic_id'=>'int','post_id'=>'int','actor_id'=>'int','body'=>'string','previous_body_markdown'=>'string']],
            'post.deleting.v2'=>['version'=>2,'strict'=>true,'sync'=>true,'fields'=>['post_id'=>'int','topic_id'=>'int','category_id'=>'int','actor_id'=>'int','reason'=>'string']],
            'topic.updated.async'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['topic_id'=>'int','actor_id'=>'int','title'=>'string','category_id'=>'int','previous_title'=>'string','previous_category_id'=>'int']],
            'topic.created.async'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['topic_id'=>'int','post_id'=>'int','actor_id'=>'int']],
            'post.created.async'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['topic_id'=>'int','post_id'=>'int','actor_id'=>'int']],
            'notification.created'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['notification_id'=>'int','recipient_id'=>'int','actor_id'=>'int','kind'=>'string','topic_id'=>'int','post_id'=>'int']],
            'topic.deleted'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['topic_id'=>'int','category_id'=>'int','post_ids'=>'int_list','actor_id'=>'int','reason'=>'optional_string']],
            'post.deleted'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['post_id'=>'int','topic_id'=>'int','actor_id'=>'int','reason'=>'optional_string']],
            'topic.moderated'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['topic_id'=>'int','category_id'=>'int','action'=>'string','value'=>'int','actor_id'=>'int']],
            'category.created'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['category_id'=>'int','actor_id'=>'int']],
            'category.updated'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['category_id'=>'int','actor_id'=>'int']],
            'category.visibility.updated'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['category_id'=>'int','visible'=>'bool','actor_id'=>'int']],
            'reaction.created'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['post_id'=>'int','topic_id'=>'int','actor_id'=>'int','reaction'=>'string']],
            'reaction.deleted'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['post_id'=>'int','topic_id'=>'int','actor_id'=>'int','reaction'=>'string']],
            'bookmark.created'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['topic_id'=>'int','actor_id'=>'int']],
            'bookmark.deleted'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['topic_id'=>'int','actor_id'=>'int']],
            'subscription.created'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['topic_id'=>'int','actor_id'=>'int']],
            'subscription.deleted'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['topic_id'=>'int','actor_id'=>'int']],
            'report.created'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['report_id'=>'int','target_type'=>'string','target_id'=>'int','actor_id'=>'int']],
            'report.reviewed'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['report_id'=>'int','target_type'=>'string','target_id'=>'int','status'=>'string','actor_id'=>'int']],
            'user.registered'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['user_id'=>'int']],
            'user.updated'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['user_id'=>'int','actor_id'=>'int','role'=>'string','status'=>'string','is_developer'=>'int']],
            'user.deleted'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['user_id'=>'int','actor_id'=>'int','username'=>'string']],
            'user.profile.updated'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['user_id'=>'int']],
            'user.avatar.updated'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['user_id'=>'int']],
            'user.blocked'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['actor_id'=>'int','user_id'=>'int']],
            'user.unblocked'=>['version'=>1,'strict'=>true,'async'=>true,'fields'=>['actor_id'=>'int','user_id'=>'int']],
        ],
        'selection'=>$read,
        'read_transform'=>$read,
        'view'=>array_fill_keys(['layout', ...array_keys(theme_view_contracts())], ['version'=>1,'strict'=>true,'return'=>'html_or_null']),
    ];
    return $surfaces;
}

public static function extension_manifest_hooks(array $manifest, string $kind): array
{
    $metadata =& extension_manifest_metadata($manifest);
    $cache =& $metadata['values'];
    $key = $kind."\0".$metadata['fingerprint'];
    if (array_key_exists($key, $cache)) return $cache[$key];
    if ($kind === 'signals') return $cache[$key] = extension_manifest_signals($manifest, (string)($manifest['id'] ?? ''))['subscribes'];
    if ($kind === 'commands') return $cache[$key] = extension_manifest_named_capabilities($manifest, 'commands', PluginApiCapabilities::COMMANDS);
    if ($kind === 'policies') return $cache[$key] = extension_manifest_named_capabilities($manifest, 'policies', PluginApiCapabilities::POLICIES);
    if ($kind === 'services') return $cache[$key] = extension_manifest_services($manifest);
    if (in_array($kind, PluginApiCapabilities::EXTENSION_FLAGS, true)) return $cache[$key] = !empty(extension_manifest_extension_flags($manifest)[$kind]) ? [$kind === 'tasks' ? 'registered' : $kind] : [];
    $hk = extension_manifest_hook_keys()[$kind] ?? throw new InvalidArgumentException('Invalid plugin hook kind.');
    $declarations = $manifest['hooks'] ?? [];
    if (!is_array($declarations) || array_diff_key($declarations, array_flip(extension_manifest_hook_keys()))) throw new RuntimeException('Unknown or invalid plugin hook declaration.');
    $hooks = array_key_exists($hk, $declarations) ? $declarations[$hk] : [];
    if (!is_array($hooks) || !array_is_list($hooks)) throw new RuntimeException('Plugin '.$hk.' declaration must be a list.');
    foreach ($hooks as $hook) {
        if (!is_string($hook) || !preg_match('/^[a-z][a-z0-9._-]{1,63}$/', $hook)) throw new RuntimeException('Invalid plugin '.$hk.' declaration.');
        if (!extension_hook_contract($kind, $hook)) throw new RuntimeException('Unknown plugin '.$hk.' declaration: '.$hook);
    }
    if (count($hooks) !== count(array_unique($hooks))) throw new RuntimeException('Duplicate plugin '.$hk.' declaration.');
    return $cache[$key] = $hooks;
}

public static function extension_manifest_assets(array $manifest): ?array
{
    static $cache = [];
    $raw = array_key_exists('assets', $manifest) ? $manifest['assets'] : '__none__';
    $key = hash('sha256', serialize($raw));
    if (array_key_exists($key, $cache)) return $cache[$key];
    if (!array_key_exists('assets', $manifest)) return $cache[$key] = null;
    if (!is_array($manifest['assets'])) throw new RuntimeException('Plugin assets declaration must be an array.');
    $assets = [];
    foreach ($manifest['assets'] as $asset) {
        if (is_string($asset)) $asset = ['path'=>$asset];
        if (!is_array($asset)) throw new RuntimeException('Invalid plugin asset declaration.');
        $path = $asset['path'] ?? '';
        if (!is_string($path) || !preg_match('~^[A-Za-z0-9_-]+(?:/[A-Za-z0-9._-]+)*\.(css|js)$~D', $path, $match)) throw new RuntimeException('Invalid plugin asset declaration.');
        $pages = extension_asset_pages($asset['pages'] ?? ['all']);
        $common = $asset['common'] ?? false;
        if (!is_bool($common) || ($common && $pages !== ['all'])) throw new RuntimeException('Common assets must be declared for all pages.');
        if (isset($assets[$path]) && $assets[$path]['common'] !== $common) throw new RuntimeException('Conflicting common asset declarations.');
        $pages = array_values(array_unique(array_merge($assets[$path]['pages'] ?? [], $pages)));
        $assets[$path] = ['path'=>$path, 'type'=>$match[1], 'pages'=>$pages, 'common'=>$common];
    }
    return $cache[$key] = array_values($assets);
}

public static function extension_plugin_manifest(string $id): ?array
{
    static $cache = [];
    if (!preg_match('/\A[a-z][a-z0-9_-]{1,31}\z/', $id)) return null;
    $generation = cache_version('plugins');
    // This manifest is resolved many times per request (indexes, assets,
    // routes, slots). Once validated for the current plugin generation, reuse
    // it without repeating APCu reads and file stat calls.
    if (($cache[$id]['generation'] ?? null) === $generation && is_array($cache[$id]['manifest'] ?? null)) {
        return $cache[$id]['manifest'];
    }
    $runtimeManifest = null;
    if (\LiteBBS\Framework\RuntimeCache::get('plugin-manifest:'.$generation.':'.$id, $runtimeManifest) && is_array($runtimeManifest)) {
        $cache[$id] = ['generation'=>$generation, 'signature'=>'runtime', 'manifest'=>$runtimeManifest];
        return $runtimeManifest;
    }
    $directory = LITEBBS_ROOT.'/plugins/'.$id;
    $file = is_link($directory) ? null : extension_secure_runtime_file($directory, 'plugin.json');
    if ($file === null) return null;
    $signature = (string)@filemtime($file).':'.(string)@filectime($file).':'.(string)@filesize($file);
    if (($cache[$id]['signature'] ?? null) === $signature) {
        $cache[$id]['generation'] = $generation;
        return $cache[$id]['manifest'];
    }
    try {
        $shared = read_cache('plugin-manifest:v1:'.$id.':'.hash('sha256', $signature), 3600);
        if (isset($shared[0]) && is_array($shared[0])) {
            $cache[$id] = ['generation'=>$generation, 'signature'=>$signature, 'manifest'=>$shared[0]];
            \LiteBBS\Framework\RuntimeCache::put('plugin-manifest:'.$generation.':'.$id, $shared[0], extension_live_ttl());
            return $cache[$id]['manifest'];
        }
        $manifest = json_decode((string)file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
        $cache[$id] = ['generation'=>$generation, 'signature'=>$signature, 'manifest'=>is_array($manifest) ? $manifest : null];
        if (is_array($manifest)) {
            write_cache('plugin-manifest:v1:'.$id.':'.hash('sha256', $signature), [$manifest], 3600);
            \LiteBBS\Framework\RuntimeCache::put('plugin-manifest:'.$generation.':'.$id, $manifest, extension_live_ttl());
        }
        return $cache[$id]['manifest'];
    } catch (Throwable $error) {
        error_log('extension manifest '.$id.' failed: '.$error->getMessage());
        $cache[$id] = ['generation'=>$generation, 'signature'=>$signature, 'manifest'=>null];
        return null;
    }
}

public static function extension_plugin_config_values(array $config, array $schema): array
{
    if (count($schema) > 64) throw new InvalidArgumentException('Plugin configuration schema is too large.');
    $values = [];
    foreach ($schema as $key=>$definition) {
        if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key) || !is_array($definition)) throw new InvalidArgumentException('Plugin configuration schema is invalid.');
        $type = (string)($definition['type'] ?? '');
        $default = $definition['default'] ?? null;
        $value = $config[$key] ?? $default;
        $valid = match($type) {
            'bool' => is_bool($value),
            'int' => is_int($value) && $value >= (int)($definition['min'] ?? PHP_INT_MIN) && $value <= (int)($definition['max'] ?? PHP_INT_MAX),
            'string' => is_string($value) && text_length($value) <= max(0, min(4096, (int)($definition['max_length'] ?? 255))),
            'enum' => is_string($value) && in_array($value, is_array($definition['values'] ?? null) ? $definition['values'] : [], true),
            default => false,
        };
        if (!$valid) {
            $defaultValid = match($type) {
                'bool' => is_bool($default),
                'int' => is_int($default) && $default >= (int)($definition['min'] ?? PHP_INT_MIN) && $default <= (int)($definition['max'] ?? PHP_INT_MAX),
                'string' => is_string($default) && text_length($default) <= max(0, min(4096, (int)($definition['max_length'] ?? 255))),
                'enum' => is_string($default) && in_array($default, is_array($definition['values'] ?? null) ? $definition['values'] : [], true),
                default => false,
            };
            if (!$defaultValid) throw new InvalidArgumentException('Plugin configuration schema default is invalid.');
            $value = $default;
        }
        $values[$key] = $value;
    }
    return $values;
}

public static function extension_emit_signal(string $publisher, string $signal, array $payload = []): void
{
    if (!preg_match('/^[a-z][a-z0-9_-]{1,31}$/', $publisher) || !str_starts_with($signal, $publisher.'.')) throw new InvalidArgumentException('Plugin signal publisher is invalid.');
    if (!extension_config_value_valid($payload) || strlen(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) > 65535) throw new InvalidArgumentException('Plugin signal payload is invalid.');
    $manifest = extension_plugin_manifest($publisher);
    if (!is_array($manifest) || !in_array($signal, extension_manifest_signals($manifest, $publisher)['publishes'], true)) throw new InvalidArgumentException('Plugin signal publication is not declared in the manifest.');

    $state =& request_cache_state();
    $stack = $state['@extension-signal-stack'] ?? [];
    if (!is_array($stack) || count($stack) >= 8 || in_array($signal, $stack, true)) throw new RuntimeException('Plugin signal recursion is not allowed.');
    $stack[] = $signal;
    $state['@extension-signal-stack'] = $stack;
    try {
        extension_runtime_load(null, 'signals', $signal);
        foreach (extension_registry()['signals'][$signal] ?? [] as $entry) {
            if (extension_plugin_degraded($entry['plugin'])) continue;
            $started = microtime(true);
            try {
                ($entry['listener'])($payload);
                if ((microtime(true) - $started) > LITEBBS_EXTENSION_SYNC_CALLBACK_MAX_SECONDS) throw new RuntimeException('Plugin signal exceeded the execution budget.');
            } catch (Throwable $error) {
                error_log('plugin signal '.$entry['plugin'].' failed: '.$error->getMessage());
                extension_plugin_failure($entry['plugin']);
            }
        }
    } finally {
        array_pop($stack);
        $state['@extension-signal-stack'] = $stack;
    }
}

public static function extension_preload(string $slot, array $view = []): void
{
    // A later call can replace the surface's preload store, even for the same row IDs.
    if (extension_candidate_plugins('preload', $slot) === []) return;
    extension_runtime_load(null, 'preload', $slot);
    foreach (extension_registry()['preloads'][$slot] ?? [] as $entry) {
        if (extension_plugin_degraded($entry['plugin'])) continue;
        $started = microtime(true);
        $beforeSql = (int)(request_cache_state()['@sql-count'] ?? 0);
        try {
            ($entry['loader'])($view, new PluginPreloadContext($entry['plugin'], $slot, $view, true));
            $queries = (int)(request_cache_state()['@sql-count'] ?? 0) - $beforeSql;
            if ($queries > LITEBBS_EXTENSION_PRELOAD_MAX_QUERIES) throw new RuntimeException('Plugin preload exceeded the query limit.');
            if ((microtime(true) - $started) > LITEBBS_EXTENSION_SYNC_CALLBACK_MAX_SECONDS) throw new RuntimeException('Plugin preload exceeded the 10ms budget.');
            extension_metric_observe($entry['plugin'], 'preload.'.$slot, (microtime(true) - $started) * 1000, $queries, false);
        } catch (Throwable $error) {
            extension_metric_observe($entry['plugin'], 'preload.'.$slot, (microtime(true) - $started) * 1000, (int)(request_cache_state()['@sql-count'] ?? 0) - $beforeSql, true);
            error_log('plugin preload '.$entry['plugin'].' failed: '.$error->getMessage());
            extension_plugin_failure($entry['plugin']);
        }
    }
}

public static function extension_post_actions(): array
{
    static $cached = null;
    if ($cached !== null) return $cached;
    if (extension_runtime_plugins() === []) return $cached = [];
    extension_runtime_load(null, 'post_actions', 'post_actions');
    $items = [];
    foreach (extension_registry()['post_actions'] as $entry) if (!extension_plugin_degraded($entry['plugin'])) $items[] = $entry['action'];
    usort($items, static fn(PostAction $a, PostAction $b): int => ($b->priority <=> $a->priority) ?: ($a->id <=> $b->id));
    return $cached = $items;
}

public static function extension_render_post_actions(?PostView $view = null): string
{
    // Called once per reply for signed-in readers; short-circuit on plugin-less sites.
    if (extension_runtime_plugins() === []) return '';
    $primary = '';
    $menu = '';
    foreach (extension_post_actions() as $action) {
        $item = '<a class="extension-post-action extension-post-action-'.e($action->id).'" href="'.e($action->href).'">'.e($action->label).'</a>';
        if ($action->placement === 'primary') $primary .= $item; else $menu .= $item;
    }
    if ($view !== null) {
        extension_runtime_load(null, 'post_actions', 'post_actions');
        foreach (extension_registry()['post_action_providers'] as $entry) {
            if (extension_plugin_degraded($entry['plugin'])) continue;
            $provided = extension_item_callback($entry['plugin'], 'post action provider', $entry['provider']->provider, [$view, new PluginPreloadContext($entry['plugin'], 'topic.replies', [])]);
            if ($provided === null) continue;
            if (!is_array($provided)) throw new RuntimeException('Post action provider must return PostAction values.');
            foreach ($provided as $action) {
                if (!$action instanceof PostAction) throw new RuntimeException('Post action provider must return PostAction values.');
                extension_validate_post_action($action);
                $item = '<a class="extension-post-action extension-post-action-'.e($action->id).'" href="'.e($action->href).'">'.e($action->label).'</a>';
                if ($action->placement === 'primary') $primary .= $item; else $menu .= $item;
            }
        }
    }
    return $primary.($menu === '' ? '' : '<details class="extension-post-action-menu"><summary>更多</summary>'.$menu.'</details>');
}

public static function extension_filter(string $filter, string $value, array $context = []): string
{
    // Filters include the whole rendered document; skip all bookkeeping when
    // the deployment has no enabled plugins.
    if (extension_runtime_plugins() === []) return $value;
    extension_runtime_load(null, 'filter', $filter);
    $contract = extension_hook_contract('filter', $filter);
    $strict = !empty($contract['strict']);
    $nullable = ($contract['return'] ?? null) === 'html_or_null';
    foreach (extension_registry()['filters'][$filter] ?? [] as $entry) {
        if (extension_plugin_degraded($entry['plugin'])) continue;
        $started = microtime(true);
        $beforeSql = (int)(request_cache_state()['@sql-count'] ?? 0);
        try {
            $filtered = ($entry['handler'])($value, $context);
            $unchanged = $filtered === null && $nullable;
            if (!$unchanged && (!is_string($filtered) || strlen($filtered) > 1048576)) throw new RuntimeException('Plugin filter returned invalid output.');
            $queries = (int)(request_cache_state()['@sql-count'] ?? 0) - $beforeSql;
            if (($strict && $queries !== 0) || (microtime(true) - $started) > ($strict ? LITEBBS_EXTENSION_SYNC_CALLBACK_MAX_SECONDS : 0.1)) throw new RuntimeException('Plugin filter exceeded its execution budget.');
            if (!$unchanged) $value = $filtered;
            extension_metric_observe($entry['plugin'], 'filter.'.$filter, (microtime(true) - $started) * 1000, $queries, false);
        } catch (Throwable $error) {
            extension_metric_observe($entry['plugin'], 'filter.'.$filter, (microtime(true) - $started) * 1000, (int)(request_cache_state()['@sql-count'] ?? 0) - $beforeSql, true);
            error_log('plugin filter '.$entry['plugin'].' failed: '.$error->getMessage());
            extension_plugin_failure($entry['plugin']);
        }
    }
    return $value;
}

public static function extension_request_before(\LiteBBS\Framework\Request $request): ?\LiteBBS\Framework\Response
{
    if (extension_runtime_plugins() === []) return null;
    extension_runtime_load(null, 'middleware', 'request.before');
    foreach (extension_registry()['middleware']['request.before'] ?? [] as $entry) {
        if (extension_plugin_degraded($entry['plugin'])) throw new RuntimeException('Plugin request middleware temporarily unavailable.');
        $started = microtime(true);
        try {
            $response = ($entry['handler'])($request, [
                'method'=>$request->method,
                'path'=>$request->path,
                'query'=>$request->query,
                'headers'=>$request->headers,
                'ip'=>(string)($request->server['REMOTE_ADDR'] ?? ''),
            ]);
            if ($response !== null && !$response instanceof \LiteBBS\Framework\Response) throw new RuntimeException('Request middleware must return Response or null.');
            $elapsed = (microtime(true) - $started) * 1000;
            extension_metric_observe($entry['plugin'], 'middleware.request.before', $elapsed, 0, false);
            if ($elapsed > 10) {
                error_log('plugin request middleware '.$entry['plugin'].' exceeded 10ms budget');
                extension_plugin_failure($entry['plugin']);
            }
            if ($response instanceof \LiteBBS\Framework\Response) return $response;
        } catch (\LiteBBS\Framework\ResponseHalt $halt) {
            extension_metric_observe($entry['plugin'], 'middleware.request.before', (microtime(true) - $started) * 1000);
            throw $halt;
        } catch (Throwable $error) {
            extension_metric_observe($entry['plugin'], 'middleware.request.before', (microtime(true) - $started) * 1000, 0, true);
            error_log('plugin request middleware '.$entry['plugin'].' failed: '.$error->getMessage());
            extension_plugin_failure($entry['plugin']);
            throw new RuntimeException('Plugin request middleware failed.', 0, $error);
        }
    }
    return null;
}

public static function extension_request_boot(\LiteBBS\Framework\Request $request): void
{
    if (extension_runtime_plugins() === []) return;
    extension_runtime_load(null, 'boot', 'request.start');
    foreach (extension_registry()['boot']['request.start'] ?? [] as $entry) {
        $security = in_array('security', extension_plugin_manifest($entry['plugin'])['permissions'] ?? [], true);
        if (extension_plugin_degraded($entry['plugin'])) {
            if ($security) throw new RuntimeException('Plugin request boot temporarily unavailable.');
            continue;
        }
        $started = microtime(true);
        try {
            ($entry['handler'])(['method'=>$request->method, 'path'=>$request->path, 'query'=>$request->query]);
            $elapsed = (microtime(true) - $started) * 1000;
            extension_metric_observe($entry['plugin'], 'boot.request.start', $elapsed);
            if ($elapsed > 10) extension_plugin_failure($entry['plugin']);
        } catch (\LiteBBS\Framework\ResponseHalt $halt) {
            extension_metric_observe($entry['plugin'], 'boot.request.start', (microtime(true) - $started) * 1000);
            throw $halt;
        } catch (Throwable $error) {
            extension_metric_observe($entry['plugin'], 'boot.request.start', (microtime(true) - $started) * 1000, 0, true);
            error_log('plugin boot '.$entry['plugin'].' failed: '.$error->getMessage());
            extension_plugin_failure($entry['plugin']);
            if ($security) throw new RuntimeException('Plugin request boot failed.', 0, $error);
        }
    }
}

public static function extension_runtime_load(?string $onlyPlugin = null, ?string $hookKind = null, ?string $hook = null): array
{
    static $loaded = [];
    $registry =& extension_registry();
    $runtimePlugins = extension_runtime_plugins();
    if (!$runtimePlugins || ($onlyPlugin !== null && isset($loaded[$onlyPlugin]))) return $registry['plugins'];
    $enabled = $hookKind === null || $hook === null ? $runtimePlugins : extension_candidate_plugins($hookKind, $hook);
    if (!$enabled) return $registry['plugins'];

    $root = LITEBBS_ROOT.'/plugins/';
    $registryChanged = false;
    foreach ($enabled as $record) {
        $id = (string)($record['name'] ?? '');
        if ($onlyPlugin !== null && $id !== $onlyPlugin) continue;
        if (!isset($runtimePlugins[$id])) continue;
        if (isset($loaded[$id])) continue;
        $loaded[$id] = true;
        if (!preg_match('/^[a-z][a-z0-9_-]{1,31}$/', $id)) continue;
        try {
            $manifest = extension_plugin_manifest($id);
            if (!is_array($manifest)) throw new RuntimeException('Invalid plugin manifest.');
            $entry = (string)($manifest['entry'] ?? '');
            $class = (string)($manifest['class'] ?? '');
            $entryFile = extension_v2_entry_file($root.$id, $entry);
            if (($manifest['schema'] ?? null) !== 1 || ($manifest['id'] ?? '') !== $id || $entryFile === null || !extension_class_name_valid($class)) throw new RuntimeException('Invalid plugin manifest.');
            $permissions = extension_manifest_permissions($manifest);
            extension_register_plugin_autoloader($id, $root.$id, $manifest);
            $declaredHooks = [];
            foreach (extension_manifest_hook_keys() as $kind => $key) $declaredHooks[$key] = extension_manifest_hooks($manifest, $kind);
            $manifestAssets = extension_manifest_assets($manifest) ?? [];
            extension_manifest_admin_path($manifest, $id);
            extension_manifest_public_route_prefix($manifest);
            $declaredHooks['signals'] = extension_manifest_signals($manifest, $id)['subscribes'];
            $declaredHooks['commands'] = extension_manifest_named_capabilities($manifest, 'commands', PluginApiCapabilities::COMMANDS);
            $declaredHooks['policies'] = extension_manifest_named_capabilities($manifest, 'policies', PluginApiCapabilities::POLICIES);
            $declaredHooks['services'] = extension_manifest_services($manifest);
            $declaredExtensions = extension_manifest_extension_flags($manifest);
            require_once $entryFile;
            $plugin = new $class();
            if (!$plugin instanceof LiteBBSPlugin) throw new RuntimeException('Plugin entry must implement LiteBBSPlugin.');
            $config = extension_config_decode((string)($record['config_json'] ?? '{}'));
            $temporary = array_fill_keys(array_keys($registry), []);
            $temporary['plugins'][$id] = ['config'=>$config];
            $context = new PluginContext($id, $permissions, $temporary);
            $outputLevel = ob_get_level();
            ob_start();
            try { $plugin->boot($context); $bootOutput = (string)ob_get_clean(); }
            catch (Throwable $error) { while (ob_get_level() > $outputLevel) ob_end_clean(); throw $error; }
            if ($bootOutput !== '') throw new RuntimeException('Plugin boot must not produce output.');
            foreach ($declaredHooks as $key => $declared) {
                $registered = array_keys($temporary[$key]);
                if ($registered === $declared) continue;
                if (array_diff($registered, $declared) || array_diff($declared, $registered)) {
                    $label = ['signals'=>'signal','commands'=>'command','policies'=>'policy','services'=>'service'][$key] ?? $key;
                    throw new RuntimeException('Plugin '.$label.' registrations must exactly match its manifest declaration.');
                }
            }
            foreach (PluginApiCapabilities::EXTENSION_FLAGS as $extension) {
                $registered = $extension === 'post_actions' ? !empty($temporary['post_actions']) || !empty($temporary['post_action_providers']) : ($extension === 'topic_lists' ? !empty($temporary['topic_title_suffixes']) || !empty($temporary['topic_list_columns']) : !empty($temporary[$extension]));
                if ((bool)$declaredExtensions[$extension] !== $registered) throw new RuntimeException('Plugin '.$extension.' registrations must match its manifest declaration.');
            }
            $declaredAssets = [];
            foreach ($manifestAssets as $asset) $declaredAssets[$asset['path']] = $asset;
            foreach ($temporary['assets'] as $asset) {
                $declared = $declaredAssets[$asset['path']] ?? null;
                if ($declared === null || $declared['type'] !== $asset['type'] || array_diff($asset['pages'], $declared['pages'])) throw new RuntimeException('Plugin asset registration is missing from the manifest declaration.');
            }
            foreach ($temporary as $key => $registrations) {
                if ($key === 'plugins' || !$registrations) continue;
                if (isset($declaredHooks[$key]) || $key === 'navigation_links') {
                    foreach ($registrations as $slot => $entries) $registry[$key][$slot] = array_merge($registry[$key][$slot] ?? [], $entries);
                } else {
                    $registry[$key] = array_merge($registry[$key], $registrations);
                }
            }
            $registry['plugins'][$id] = ['manifest'=>$manifest, 'plugin'=>$plugin, 'config'=>$config];
            $registryChanged = true;
        } catch (Throwable $error) {
            error_log('extension plugin '.$id.' disabled: '.$error->getMessage());
        }
    }
    if ($registryChanged) {
        foreach (['boot','middleware','slots','renderers','filters','selections','read_transforms','views','commands','policies'] as $kind) {
            foreach ($registry[$kind] as &$entries) {
                if (count($entries) > 1) usort($entries, 'extension_compare_priority');
            }
            unset($entries);
        }
        foreach (['post_views', 'topic_title_suffixes'] as $kind) {
            if (count($registry[$kind]) > 1) usort($registry[$kind], 'extension_compare_priority');
        }
        if (count($registry['post_action_providers']) > 1) {
            usort($registry['post_action_providers'], static fn(array $a, array $b): int => ($b['provider']->priority <=> $a['provider']->priority) ?: ($a['plugin'] <=> $b['plugin']));
        }
        if (count($registry['topic_list_columns']) > 1) {
            uasort($registry['topic_list_columns'], static fn(array $a, array $b): int => ($b['column']->priority <=> $a['column']->priority) ?: ($a['column']->id <=> $b['column']->id));
        }
        foreach ($registry['signals'] as &$entries) {
            if (count($entries) > 1) usort($entries, static fn(array $a, array $b): int => $a['plugin'] <=> $b['plugin']);
        }
        unset($entries);
    }
    return $registry['plugins'];
}

public static function extension_runtime_register_routes(\LiteBBS\Framework\Router $router, ?string $onlyPlugin = null): void
{
    extension_runtime_load($onlyPlugin);
    foreach (extension_registry()['routes'] as $route) {
        if ($onlyPlugin !== null && $route['plugin'] !== $onlyPlugin) continue;
        $router->add($route['methods'], $route['pattern'], static function (\LiteBBS\Framework\Request $request, \LiteBBS\Framework\Container $container, array $params) use ($route): \LiteBBS\Framework\Response {
            try {
                extension_authorize_route($route['options'] ?? []);
                $outputLevel = ob_get_level();
                ob_start();
                try { $result = ($route['handler'])($request, $params); $output = (string)ob_get_clean(); }
                catch (Throwable $error) { while (ob_get_level() > $outputLevel) ob_end_clean(); throw $error; }
                if ($result instanceof \LiteBBS\Framework\Response) {
                    if ($output !== '') $result->body = $output.$result->body;
                    return $result;
                }
                return new \LiteBBS\Framework\Response($output.(is_string($result) ? $result : ''));
            } catch (Throwable $error) {
                if ($error instanceof \LiteBBS\Framework\ResponseHalt) return $error->response;
                error_log('plugin route '.$route['plugin'].' failed: '.$error->getMessage());
                return new \LiteBBS\Framework\Response('Plugin temporarily unavailable.', 503);
            }
        });
    }
    foreach (extension_registry()['admin_pages'] as $adminPage) {
        if ($onlyPlugin !== null && $adminPage['plugin'] !== $onlyPlugin) continue;
        if (!empty($adminPage['plugin_management'])) continue;
        $router->add(['GET','POST'], '~^'.preg_quote($adminPage['path'], '~').'$~', static function (\LiteBBS\Framework\Request $request) use ($adminPage): \LiteBBS\Framework\Response {
            try {
                $user = current_user();
                if (!$user) redirect('/login');
                if ($adminPage['permission'] === 'admin' && ($user['role'] ?? '') !== 'admin') fail(403, '无权访问');
                if ($adminPage['permission'] === 'moderator' && !in_array((string)($user['role'] ?? ''), ['moderator','admin'], true)) fail(403, '无权访问');
                if ($request->method === 'POST') require_post();
                $result = ($adminPage['handler'])($request);
                if (!is_array($result) || !isset($result['body'])) throw new RuntimeException('Admin page handler must return a body array.');
                if ($request->method === 'POST' && $adminPage['audit'] !== '') audit($adminPage['audit'], 'plugin', null, ['name'=>$adminPage['plugin']]);
                require_once LITEBBS_ROOT.'/app/admin.php';
                ob_start();
                admin_page((string)($result['title'] ?? $adminPage['title']), (string)$result['body']);
                return new \LiteBBS\Framework\Response((string)ob_get_clean());
            } catch (\LiteBBS\Framework\ResponseHalt $halt) { return $halt->response; }
            catch (Throwable $error) { error_log('plugin admin '.$adminPage['plugin'].' failed: '.$error->getMessage()); return new \LiteBBS\Framework\Response('Plugin temporarily unavailable.', 503); }
        });
    }
}

public static function extension_runtime_plugins(): array
{
    static $eligible = [];
    $generation = cache_version('plugins');
    if (isset($eligible[$generation])) return $eligible[$generation];

    // Eligibility depends only on the plugin generation and on-disk manifests.
    // Manifests are themselves cached for the same window, so a matching TTL
    // lets a busy worker skip re-resolving dependencies, core-version checks and
    // the per-request skip logging on every request. Admin enable/disable/upgrade
    // bumps the generation (immediate recompute); manual disk edits stay bounded
    // by LITEBBS_EXT_DEV (5s) or the production extension TTL (300s).
    $runtimeKey = 'runtime-plugins:v1:'.$generation;
    // 共享缓存兜底：未启用 APCu 时，仅靠 RuntimeCache 会让每个请求都重新
    // 读取全部插件清单并重跑依赖/版本校验。这里补一层按插件代际隔离的
    // 共享缓存；命中后单请求只付出一次缓存读取，而不是与插件数量成正比的
    // 清单读取。
    $shared = read_cache($runtimeKey, extension_live_ttl());
    if (is_array($shared) && is_array($shared[0] ?? null)) {
        return $eligible[$generation] = $shared[0];
    }

    $enabled = array_column(extension_enabled_plugins(), null, 'name');
    $versions = [];
    foreach ($enabled as $id => $record) $versions[$id] = ['version'=>(string)$record['version'], 'enabled'=>true];
    $plugins = [];
    $dependencies = [];
    foreach ($enabled as $id => $record) {
        try {
            $manifest = extension_plugin_manifest($id);
            $version = $manifest['version'] ?? null;
            $core = $manifest['requires']['core'] ?? null;
            if (($manifest['schema'] ?? null) !== 1 || ($manifest['id'] ?? null) !== $id || !is_string($version)
                || !preg_match('/\A\d+\.\d+\.\d+\z/', $version) || $version !== $record['version']) {
                throw new RuntimeException('Deployed plugin manifest must match the installed ID and version (deployed '.($manifest['id'] ?? '?').' '.(is_string($version) ? $version : '?').', installed '.$id.' '.(string)$record['version'].').');
            }
            if (!is_string($core) || !extension_supports_core($core)) throw new RuntimeException('Plugin is incompatible with this core version.');
            $report = extension_dependency_report($id, $manifest, true, $versions, false);
            if (!$report['ok']) throw new RuntimeException(implode('；', $report['errors']));
            $dependencies[$id] = extension_manifest_relationships($manifest)['dependencies'];
            $plugins[$id] = $record;
        } catch (Throwable $error) {
            error_log('extension plugin '.$id.' skipped: '.$error->getMessage());
        }
    }
    // A dependency can be enabled in the database yet ineligible on disk.
    do {
        $changed = false;
        foreach ($plugins as $id => $record) {
            if (!array_diff_key($dependencies[$id], $plugins)) continue;
            unset($plugins[$id]);
            $changed = true;
            error_log('extension plugin '.$id.' skipped: a dependency is unavailable at runtime.');
        }
    } while ($changed);
    write_cache($runtimeKey, [$plugins], extension_live_ttl());
    return $eligible[$generation] = $plugins;
}

public static function extension_candidate_plugins(string $kind, ?string $hook): array
{
    if ($hook === null) return extension_runtime_plugins();
    static $indexes = [];
    $scanKey = cache_version('plugins').':'.$kind;
    if (!isset($indexes[$scanKey])) {
        $built = [];
        // Security declarations remain mandatory even when runtime eligibility fails.
        $security = in_array($kind, ['policies', 'authentication_providers'], true);
        foreach (($security ? extension_enabled_plugins() : extension_runtime_plugins()) as $record) {
            $id = (string)$record['name'];
            try {
                $manifest = extension_plugin_manifest($id);
                if (!is_array($manifest)) throw new RuntimeException('Invalid plugin manifest.');
                if ($security && (($manifest['schema'] ?? null) !== 1 || ($manifest['id'] ?? null) !== $id
                    || ($manifest['version'] ?? null) !== ($record['version'] ?? null)
                    || !is_array($manifest['requires'] ?? null) || !is_string($manifest['requires']['core'] ?? null)
                    || !is_string($manifest['entry'] ?? null) || !is_string($manifest['class'] ?? null)
                    || !is_array($manifest['permissions'] ?? null))) {
                    throw new RuntimeException('Enabled security manifest is incomplete or does not match its registration.');
                }
                $hooks = extension_manifest_hooks($manifest, $kind);
                foreach ($hooks as $declaredHook) $built[$declaredHook][] = $record;
            } catch (Throwable $error) {
                error_log('extension manifest '.$id.' failed: '.$error->getMessage());
                if ($security) {
                    // An unreadable enabled manifest cannot prove the absence of a security provider.
                    foreach (($kind === 'policies' ? PluginApiCapabilities::POLICIES : ['authentication_providers']) as $declaredHook) $built[$declaredHook][] = $record;
                }
            }
        }
        $indexes[$scanKey] = $built;
    }
    return $indexes[$scanKey][$hook] ?? [];
}

public static function extension_permits(string $ability, array|PolicyContext $context): bool
{
    try {
        if (extension_runtime_plugins() === [] && extension_enabled_plugins() === []) return true;
        $candidates = extension_candidate_plugins('policies', $ability);
        $loaded = extension_runtime_load(null, 'policies', $ability);
        foreach ($candidates as $record) {
            $id = (string)$record['name'];
            if (!isset($loaded[$id]) || extension_plugin_degraded($id)) return false;
        }
    } catch (Throwable $error) {
        return false;
    }
    $context = $context instanceof PolicyContext ? $context : new PolicyContext($ability, $context);
    foreach (extension_registry()['policies'][$ability] ?? [] as $entry) {
        if (extension_plugin_degraded($entry['plugin'])) return false;
        try {
            $decision = extension_critical_callback($entry['plugin'], 'policy.'.$ability, $entry['handler'], [$context], 0);
            if (!in_array($decision, [null, true, false, PolicyDecision::Allow, PolicyDecision::Deny, PolicyDecision::Abstain], true)) {
                throw new RuntimeException('Plugin policy must return PolicyDecision, bool, or null.');
            }
        } catch (Throwable $error) {
            // Authorization must fail closed when an extension is unhealthy.
            return false;
        }
        if ($decision === false || $decision === PolicyDecision::Deny) return false;
    }
    return true;
}
}
