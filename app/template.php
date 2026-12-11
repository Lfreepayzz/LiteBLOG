<?php
declare(strict_types=1);

require_once __DIR__.'/version.php';

/**
 * Versioned, single-file template discovery and rendering runtime.
 */

const LITEBBS_THEME_VIEW_API_VERSION = 4;

final class ThemeApiCapabilities
{
    public const SURFACES = ['all','admin','home','category','topic.view','topic.create','post.edit','account.login','account.register','member','profile','search','messages'];
    public const CORE_ASSETS = ['topic.create'=>'share-draft.js'];
    public const OVERRIDABLE_VIEWS = ['layout','pagination','account.login','account.register','member','profile','search','messages','home','category','topic'];
}

function theme_pagination_manifest(string $theme): array
{
    static $cache = [];
    if (array_key_exists($theme, $cache)) return $cache[$theme];
    return $cache[$theme] = theme_effective_package($theme)['manifest'] ?? [];
}

function theme_manifest_capability(string $capability): bool
{
    static $cache = [];
    if (array_key_exists($capability, $cache)) return $cache[$capability];
    $declared = theme_effective_package((string)(load_config()['theme'] ?? 'default'))['manifest']['capabilities'] ?? [];
    return $cache[$capability] = is_array($declared) && in_array($capability, $declared, true);
}

function theme_page_size(string $theme, string $context): int
{
    $defaults = ['home'=>30, 'category'=>30, 'topic'=>20];
    if (!isset($defaults[$context])) throw new InvalidArgumentException('Invalid pagination context.');
    static $cache = [];
    $key = $theme.':'.$context;
    if (array_key_exists($key, $cache)) return $cache[$key];
    return $cache[$key] = theme_pagination_manifest($theme)['pagination'][$context] ?? $defaults[$context];
}

function theme_manifest_settings(array $manifest): array
{
    $definitions = $manifest['settings'] ?? [];
    if (!is_array($definitions) || count($definitions) > 32) throw new RuntimeException('Theme settings declaration is invalid.');
    $validated = [];
    foreach ($definitions as $key=>$definition) {
        if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{0,31}$/', $key) || !is_array($definition)) throw new RuntimeException('Theme setting name is invalid.');
        $type = $definition['type'] ?? '';
        $label = $definition['label'] ?? '';
        if (!in_array($type, ['text','textarea','select','checkbox','color'], true) || !is_string($label) || $label === '' || text_length($label) > 80) throw new RuntimeException('Theme setting definition is invalid.');
        $item = ['type'=>$type,'label'=>$label,'default'=>$definition['default'] ?? ($type === 'checkbox' ? false : '')];
        if (in_array($type, ['text','textarea'], true)) {
            $item['max'] = max(1, min(2000, (int)($definition['max'] ?? ($type === 'textarea' ? 500 : 120))));
            if (!is_string($item['default']) || text_length($item['default']) > $item['max']) throw new RuntimeException('Theme setting default is invalid.');
        } elseif ($type === 'color') {
            if (!is_string($item['default']) || !preg_match('/^#[0-9a-fA-F]{6}$/', $item['default'])) throw new RuntimeException('Theme color default is invalid.');
        } elseif ($type === 'checkbox') {
            if (!is_bool($item['default'])) throw new RuntimeException('Theme checkbox default is invalid.');
        } else {
            $options = $definition['options'] ?? [];
            if (!is_array($options) || !$options || count($options) > 32 || !is_string($item['default'])) throw new RuntimeException('Theme select setting is invalid.');
            $item['options'] = [];
            foreach ($options as $value=>$optionLabel) {
                if (!is_string($value) || !preg_match('/^[a-z0-9_-]{1,32}$/', $value) || !is_string($optionLabel) || $optionLabel === '' || text_length($optionLabel) > 80) throw new RuntimeException('Theme select option is invalid.');
                $item['options'][$value] = $optionLabel;
            }
            if (!array_key_exists($item['default'], $item['options'])) throw new RuntimeException('Theme select default is invalid.');
        }
        $validated[$key] = $item;
    }
    return $validated;
}

function theme_settings_from_input(array $input, array $definitions): array
{
    $values = [];
    foreach ($definitions as $key=>$definition) {
        $value = $input['theme_setting_'.$key] ?? null;
        if ($definition['type'] === 'checkbox') { $values[$key] = $value === '1'; continue; }
        if (!is_string($value)) throw new InvalidArgumentException('Theme setting input is invalid.');
        $value = trim($value);
        if (in_array($definition['type'], ['text','textarea'], true) && text_length($value) <= $definition['max']) $values[$key] = $value;
        elseif ($definition['type'] === 'color' && preg_match('/^#[0-9a-fA-F]{6}$/', $value)) $values[$key] = $value;
        elseif ($definition['type'] === 'select' && isset($definition['options'][$value])) $values[$key] = $value;
        else throw new InvalidArgumentException('Theme setting value is invalid.');
    }
    return $values;
}

function theme_settings(string $theme): array
{
    $package = theme_runtime_package($theme);
    $definitions = $package['settings'] ?? [];
    if (!$definitions) return [];
    $version = cache_version('theme-settings:'.$theme);
    // Views and the layout resolve the same settings on every render. Reuse the
    // validated value inside the request instead of re-validating per call; the
    // version/signature pair keeps it correct after settings or theme edits.
    $memoKey = $theme."\0".(string)($package['signature'] ?? '')."\0".$version;
    static $memo = [];
    if (isset($memo[$memoKey])) return $memo[$memoKey];
    $cached = cached('theme-settings:v1:'.$theme.':'.$version, 300, static function () use ($theme): array {
        $json = h('SELECT config_json FROM themes WHERE name=?', [$theme])->fetchColumn();
        $values = is_string($json) ? json_decode($json, true) : [];
        return [is_array($values) ? $values : []];
    });
    $stored = is_array($cached[0] ?? null) ? $cached[0] : [];
    $values = [];
    foreach ($definitions as $key=>$definition) {
        $value = $stored[$key] ?? $definition['default'];
        $valid = match($definition['type']) {
            'text','textarea' => is_string($value) && text_length($value) <= $definition['max'],
            'color' => is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/', $value),
            'checkbox' => is_bool($value),
            'select' => is_string($value) && isset($definition['options'][$value]),
        };
        $values[$key] = $valid ? $value : $definition['default'];
    }
    return $memo[$memoKey] = $values;
}

final class ThemeTrustedHtml
{
    private function __construct(private string $html) {}
    public static function fromCore(string $html): self { return new self($html); }
    public function __toString(): string { return $this->html; }
}

function theme_view_contracts(): array
{
    return [
        'home'=>['topics'=>'array','viewer'=>'nullable_array','pagination'=>'html'],
        'category'=>['category'=>'array','topics'=>'array','viewer'=>'nullable_array','pagination'=>'html'],
        'topic'=>['topic'=>'array','posts'=>'array','viewer'=>'nullable_array','content'=>'html','pagination'=>'html'],
        'pagination'=>['pagination'=>'array'],
        'account.login'=>['viewer'=>'nullable_array','content'=>'html'],
        'account.register'=>['viewer'=>'nullable_array','content'=>'html'],
        'profile'=>['profile'=>'array','viewer'=>'nullable_array','tabs'=>'array','active_tab'=>'nullable_array','posts'=>'array','content'=>'html'],
        'search'=>['viewer'=>'nullable_array','search'=>'array','results'=>'array','content'=>'html'],
        'member'=>['viewer'=>'array','tabs'=>'array','active_tab'=>'array','overview'=>'array','content'=>'html'],
        'messages'=>['viewer'=>'array','mode'=>'string','conversation'=>'nullable_array','conversations'=>'array','messages'=>'array','content'=>'html'],
    ];
}

/** Renders validated, theme-local partials without exposing filesystem paths. */
final class ThemePartials
{
    private int $depth = 0;

    public function __construct(private ?array $package) {}

    public function render(string $name, array $variables = []): string
    {
        if (!preg_match('/^[a-z][a-z0-9_-]*(?:\.[a-z0-9_-]+)*$/D', $name) || strlen($name) > 64) {
            throw new InvalidArgumentException('Invalid theme partial.');
        }
        if ($this->package === null) return '';
        $relative = 'partials/'.str_replace('.', '/', $name).'.php';
        if (!isset($this->package['php'][$relative])) return '';
        $file = theme_verified_php_file($this->package, $relative);
        if ($file === null) return '';
        if ($this->depth >= 16) throw new RuntimeException('Theme partial nesting limit exceeded.');
        $variables['partials'] = $this;
        ++$this->depth;
        try {
            return theme_include_view($file, $variables);
        } finally {
            --$this->depth;
        }
    }
}

function theme_view_variables(string $view, array $variables, ?array $package): array
{
    $contract=theme_view_contracts()[$view]??null;
    if(!is_array($contract))throw new InvalidArgumentException('Unknown standard theme view.');
    if(array_diff(array_keys($variables),array_keys($contract))||array_diff(array_keys($contract),array_keys($variables)))throw new InvalidArgumentException('Invalid theme variables for '.$view.'.');
    $theme = $package['name'] ?? 'default';
    $safe=['theme_api_version'=>LITEBBS_THEME_VIEW_API_VERSION, 'theme'=>$theme, 'safe'=>$theme, 'settings'=>$package === null ? [] : theme_settings($theme), 'partials'=>new ThemePartials($package)];
    foreach($contract as $name=>$type){$value=$variables[$name];$valid=match($type){'array'=>is_array($value),'nullable_array'=>$value===null||is_array($value),'string'=>is_string($value),'html'=>$value instanceof ThemeTrustedHtml,default=>false};if(!$valid)throw new InvalidArgumentException('Invalid theme variable '.$view.'.'.$name.'.');$safe[$name]=$value;}
    return $safe;
}

function theme_render_standard(string $view,array $variables,string|callable $fallback): string
{
    $package = theme_effective_package((string)(load_config()['theme'] ?? 'default'));
    if (extension_candidate_plugins('view', $view)) {
        // A plugin view override is a first-class theme participant: it receives
        // the same versioned theme context as a package view so it can reuse
        // settings and partials instead of re-reading configuration.
        $data = $variables;
        if (isset($data['viewer'])) $data['viewer'] = plugin_viewer_summary($data['viewer']);
        $data['theme_api_version'] = LITEBBS_THEME_VIEW_API_VERSION;
        $data['theme'] = $data['safe'] = $package['name'] ?? 'default';
        $data['settings'] = $package === null ? [] : theme_settings($package['name']);
        $data['partials'] = new ThemePartials($package);
        $html = extension_view_html($view, $data);
        if ($html !== null) return $html;
    }
    $variables = theme_view_variables($view, $variables, $package);
    $file = theme_package_view($package, $view);
    if ($file !== null) return theme_include_view($file, $variables);
    if (is_callable($fallback)) return $fallback($variables);
    return theme_include_view(theme_core_view($fallback), $variables);
}

/**
 * Supplies layouts with the same versioned theme metadata as standard views
 * while retaining the core layout variables used by existing packages.
 */
function theme_layout_variables(array $variables, ?array $package, array $slots, string $assets, string $styles, string $scripts): array
{
    $theme = $package['name'] ?? 'default';
    $variables['theme_api_version'] = LITEBBS_THEME_VIEW_API_VERSION;
    $variables['theme'] = $theme;
    $variables['settings'] = $package === null ? [] : theme_settings($theme);
    $variables['theme_slots'] = $slots;
    $variables['theme_assets'] = $assets;
    $variables['plugin_stylesheets'] = $styles;
    $variables['plugin_javascripts'] = $scripts;
    $variables['partials'] = new ThemePartials($package);
    return $variables;
}

function theme_manifest_assets(array $manifest): array
{
    $assets = $manifest['assets'] ?? [];
    if (!is_array($assets) || count($assets) > 64) throw new RuntimeException('Theme asset declaration is invalid.');
    $allowedPages = ThemeApiCapabilities::SURFACES;
    $valid = [];
    foreach ($assets as $asset) {
        if (!is_array($asset) || array_diff(array_keys($asset), ['path','pages'])) throw new RuntimeException('Theme asset declaration is invalid.');
        $path = $asset['path'] ?? '';
        $pages = $asset['pages'] ?? null;
        if (!is_string($path) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*\.(css|js)$/D', $path) || !is_array($pages) || !$pages || count($pages) > 16 || isset($valid[$path])) throw new RuntimeException('Theme asset declaration is invalid.');
        $seen = [];
        foreach ($pages as $page) {
            if (!in_array($page, $allowedPages, true) || isset($seen[$page])) throw new RuntimeException('Theme asset declaration is invalid.');
            $seen[$page] = true;
        }
        $valid[$path] = ['path'=>$path, 'type'=>strtolower((string)pathinfo($path, PATHINFO_EXTENSION)), 'pages'=>array_values($pages)];
    }
    return array_values($valid);
}

/**
 * Builds the request context handed to every extension slot. Plugins cannot
 * read $_SERVER/$_GET directly (extension preflight forbids it), so the method,
 * query string and a derived first-page flag travel with the view instead.
 * Templates calling extension_slot() themselves may omit the request keys;
 * renderers must then fall back to structural checks (see bundled plugins).
 */
function theme_slot_context(array $variables): array
{
    $user = is_array($variables['user'] ?? null) ? $variables['user'] : null;
    $path = (string)($variables['requestPath'] ?? '/');
    $query = is_array($variables['requestQuery'] ?? null) ? $variables['requestQuery'] : [];
    return [
        'title'=>(string)($variables['title'] ?? ''),
        'user'=>$user,
        'path'=>$path,
        'is_admin'=>(($user['role'] ?? '') === 'admin'),
        'method'=>strtoupper((string)($variables['requestMethod'] ?? 'GET')),
        'query'=>$query,
        'home_first_page'=>$path === '/' && $query === [],
    ];
}

/**
 * Supplies the same stable extension points to package layouts and the core
 * fallback layout. Themes render these values instead of calling plugin APIs.
 */
function theme_layout_slots(array $variables): array
{
    $empty = ['head'=>'', 'navigation'=>'', 'header_after'=>'', 'content_before'=>'', 'content_after'=>'', 'main_before'=>'', 'main_after'=>'', 'sidebar'=>'', 'footer'=>'', 'footer_before'=>'', 'body_end'=>''];
    // Without an enabled plugin no slot can produce output; skip the runtime
    // lookup for every global slot on the common, plugin-less deployment.
    if (!function_exists('extension_slot') || (function_exists('extension_runtime_plugins') && extension_runtime_plugins() === [])) return $empty;
    // Cross-plugin layouts receive the same page context for every slot, so a
    // renderer never has to re-parse the request to learn the current page.
    $context = theme_slot_context($variables);
    // page.main.* are framework slots; fold them into the content slots every
    // bundled layout already prints, so no layout file has to know their names.
    $mainBefore = extension_slot('page.main.before', $context);
    $mainAfter = extension_slot('page.main.after', $context);
    return [
        'head'=>extension_slot('head.assets', $context),
        'navigation'=>extension_slot('navigation.primary', $context),
        'header_after'=>extension_slot('page.header.after', $context),
        'content_before'=>$mainBefore.extension_slot('page.content.before', $context),
        'content_after'=>extension_slot('page.content.after', $context).$mainAfter,
        'main_before'=>'',
        'main_after'=>'',
        'sidebar'=>extension_slot('sidebar.sections', $context),
        'footer_before'=>extension_slot('page.footer.before', $context),
        'footer'=>extension_slot('footer.before', $context),
        'body_end'=>extension_slot('body.end', $context),
    ];
}

/**
 * Uses a theme page when present and otherwise retains the core page markup.
 * A theme can therefore override only the screens it owns.
 */
function theme_render_page(string $view, array $variables, callable $fallback): string
{
    return theme_render_standard($view, $variables, $fallback);
}

/** Resolves one package identity, without substituting a fallback package. */
function theme_runtime_package(string $name, ?string $root = null): ?array
{
    $root ??= LITEBBS_ROOT.'/templates';
    if (!preg_match('/^[a-z][a-z0-9_-]{1,31}$/D', $name)) return null;
    static $packages = [];
    $key = $root.'/'.$name;
    if (array_key_exists($key, $packages)) return $packages[$key];
    if (!is_dir($root) || is_link($root)) return $packages[$key] = null;

    if (!is_dir($key) && !is_link($key)) return $packages[$key] = null;
    try {
        return $packages[$key] = theme_validate_package($key, $name);
    } catch (Throwable $error) {
        error_log('theme '.$name.' failed validation: '.$error->getMessage());
        return $packages[$key] = null;
    }
}

function theme_effective_package(string $name, ?string $root = null): ?array
{
    $fallback = 'defaultbbs';
    if ($name === 'default') $name = $fallback;
    return theme_runtime_package($name, $root) ?? ($name === $fallback ? null : theme_runtime_package($fallback, $root));
}

function theme_read_manifest(string $directory): ?array
{
    if (is_link($directory) || is_link(dirname($directory))) return null;
    $file = extension_secure_runtime_file($directory, 'theme.json');
    $source = $file !== null ? @file_get_contents($file, false, null, 0, 2097153) : false;
    $manifest = is_string($source) && strlen($source) <= 2097152 ? json_decode($source, true, 32) : null;
    return is_array($manifest) ? $manifest : null;
}

function theme_validate_package(string $directory, string $name): array
{
    if (!preg_match('/^[a-z][a-z0-9_-]{1,31}$/D', $name) || !is_dir($directory) || is_link($directory) || is_link(dirname($directory))) {
        throw new RuntimeException('Theme directory is invalid.');
    }
    // Fast path: theme.json is the only signal that a package definition
    // changed. When its stat is unchanged, reuse the validated manifest,
    // settings and asset list instead of re-reading and re-validating them on
    // every request. The short TTL matches the validated-package cache below,
    // so live edits stay bounded by the same window as before.
    $manifestFile = extension_secure_runtime_file($directory, 'theme.json');
    $manifestStat = $manifestFile === null ? false : @stat($manifestFile);
    $preludeKey = is_array($manifestStat)
        ? 'theme-prelude:v1:'.hash('sha256', $directory."\0".$name."\0".(int)$manifestStat['mtime']."\0".(int)$manifestStat['ctime']."\0".(int)$manifestStat['size'])
        : null;
    $manifest = null;
    $settings = null;
    $assets = null;
    if ($preludeKey !== null) {
        $prelude = null;
        // Without APCu the prelude must still survive between requests;
        // otherwise the manifest read plus per-asset path validation runs on
        // every page. Same 5s window as the validated-package cache below.
        if (!\LiteBBS\Framework\RuntimeCache::get($preludeKey, $prelude)) {
            $prelude = read_cache($preludeKey, 5);
        }
        if (is_array($prelude)
            && is_array($prelude['manifest'] ?? null)
            && is_array($prelude['settings'] ?? null)
            && is_array($prelude['assets'] ?? null)) {
            $manifest = $prelude['manifest'];
            $settings = $prelude['settings'];
            $assets = $prelude['assets'];
        }
    }
    if ($manifest === null) {
        $manifest = theme_read_manifest($directory);
        if (!is_array($manifest) || ($manifest['name'] ?? null) !== $name
            || !is_string($manifest['version'] ?? null) || !preg_match('/^\d+\.\d+\.\d+$/D', $manifest['version'])
            || ($manifest['entry'] ?? 'layout.php') !== 'layout.php') {
            throw new RuntimeException('Theme manifest must match the package name and declare a version and fixed entry.');
        }
        if (!is_string($manifest['requires'] ?? null) || !extension_supports_core($manifest['requires'])) {
            throw new RuntimeException('Theme requires an incompatible core version.');
        }
        foreach (['title', 'author'] as $field) {
            if (isset($manifest[$field]) && !is_string($manifest[$field])) throw new RuntimeException('Invalid theme metadata.');
        }
        extension_validate_theme_pagination($manifest);
        $settings = theme_manifest_settings($manifest);
        $assets = theme_manifest_assets($manifest);
        foreach ($assets as $asset) {
            if (extension_secure_runtime_file($directory, 'assets/'.$asset['path']) === null) throw new RuntimeException('Declared theme asset is unavailable: '.$asset['path']);
        }
        if ($preludeKey !== null) {
            $prelude = ['manifest'=>$manifest, 'settings'=>$settings, 'assets'=>$assets];
            \LiteBBS\Framework\RuntimeCache::put($preludeKey, $prelude, 5);
            write_cache($preludeKey, $prelude, 5);
        }
    }

    // A package version is immutable. Cache the expensive recursive scan and
    // token parsing across requests; individual views are still hash-checked
    // immediately before include, so stale metadata cannot execute changed PHP.
    $manifestSignature = hash('sha256', serialize($manifest));
    $metadataKey = 'theme-package:v1:'.hash('sha256', $directory."\0".$name."\0".$manifestSignature);
    $runtimePackage = null;
    if (\LiteBBS\Framework\RuntimeCache::get('validated:'.$metadataKey, $runtimePackage)
        && is_array($runtimePackage) && ($runtimePackage['name'] ?? null) === $name) {
        return $runtimePackage;
    }
    // Short-lived shared cache of the fully validated package, so that without
    // APCu the per-request stat sweep over every theme PHP file is skipped. The
    // metadata key is content-addressed (manifest signature), and the 5s TTL
    // matches the RuntimeCache window that already bounds live-edit visibility.
    $validatedShort = read_cache('theme-validated:'.$metadataKey, 5);
    if (isset($validatedShort[0]) && is_array($validatedShort[0]) && ($validatedShort[0]['name'] ?? null) === $name) {
        \LiteBBS\Framework\RuntimeCache::put('validated:'.$metadataKey, $validatedShort[0], 5);
        return $validatedShort[0];
    }
    $cachedMetadata = read_cache($metadataKey, 86400);
    if (is_array($cachedMetadata) && is_array($cachedMetadata[0] ?? null) && is_string($cachedMetadata[1] ?? null) && is_array($cachedMetadata[2] ?? null) && is_array($cachedMetadata[3] ?? null)) {
        $cachedPhp = $cachedMetadata[0];
        $cachedStats = $cachedMetadata[2];
        $cachedDirectories = $cachedMetadata[3];
        $valid = isset($cachedPhp['layout.php']) && count($cachedPhp) === count($cachedStats) && preg_match('/^[a-f0-9]{64}$/D', (string)$cachedMetadata[1]);
        foreach ($cachedDirectories as $relative=>$modified) {
            $path = $relative === '' ? $directory : $directory.'/'.$relative;
            if (!is_string($relative) || !is_int($modified) || !is_dir($path) || is_link($path) || (int)@filemtime($path) !== $modified) {
                $valid = false;
                break;
            }
        }
        foreach ($cachedPhp as $relative=>$hash) {
            if (!is_string($relative) || !is_string($hash) || !preg_match('~^(?:layout\.php|template\.php|(?:views|partials)/[A-Za-z0-9._/-]+\.php)$~D', $relative) || !preg_match('/^[a-f0-9]{64}$/D', $hash)) {
                $valid = false;
                break;
            }
            $file = extension_secure_runtime_file($directory, $relative);
            $stat = $file === null ? false : @stat($file);
            $expected = $cachedStats[$relative] ?? null;
            if (!is_array($stat) || !is_array($expected) || (int)$stat['mtime'] !== (int)($expected[0] ?? -1) || (int)$stat['ctime'] !== (int)($expected[1] ?? -1) || (int)$stat['size'] !== (int)($expected[2] ?? -1)) {
                $valid = false;
                break;
            }
        }
        if ($valid) {
            $package = ['name'=>$name, 'directory'=>$directory, 'manifest'=>$manifest, 'settings'=>$settings, 'assets'=>$assets,
                'php'=>$cachedPhp, 'signature'=>(string)$cachedMetadata[1]];
            write_cache('theme-validated:'.$metadataKey, [$package], 5);
            \LiteBBS\Framework\RuntimeCache::put('validated:'.$metadataKey, $package, 5);
            return $package;
        }
    }

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    $allowedExtensions = ['json', 'php', 'css', 'js', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'txt', 'md', 'map'];
    $php = [];
    $phpStats = [];
    $directories = [''=>(int)@filemtime($directory)];
    $count = 0;
    foreach ($files as $entry) {
        $relative = str_replace('\\', '/', substr($entry->getPathname(), strlen($directory) + 1));
        if (++$count > 200 || $entry->isLink() || str_starts_with($relative, '.') || str_contains($relative, '/.')
            || in_array(explode('/', $relative, 2)[0], ['vendor', 'node_modules'], true)) {
            throw new RuntimeException('Invalid theme package path: '.$relative);
        }
        if ($entry->isDir()) { $directories[$relative] = $entry->getMTime(); continue; }
        $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
        if (!$entry->isFile() || $entry->getSize() > 2097152 || !in_array($extension, $allowedExtensions, true)) {
            throw new RuntimeException('Invalid theme package file: '.$relative);
        }
        if ($extension !== 'php') continue;
        if ($relative !== 'layout.php' && $relative !== 'template.php' && !preg_match('~^(?:views|partials)/[A-Za-z0-9._/-]+\.php$~D', $relative)) {
            throw new RuntimeException('Unexpected theme PHP file: '.$relative);
        }
        $path = extension_secure_runtime_file($directory, $relative);
        $code = $path === null ? false : @file_get_contents($path);
        if ($code === false) throw new RuntimeException('Theme PHP file is unreadable: '.$relative);
        try { token_get_all($code, TOKEN_PARSE); }
        catch (ParseError $error) { throw new RuntimeException('Invalid PHP syntax in '.$relative, 0, $error); }
        extension_structure_preflight_php($code, $relative);
        $php[$relative] = hash('sha256', $code);
        $phpStats[$relative] = [$entry->getMTime(), $entry->getCTime(), $entry->getSize()];
    }
    if (!isset($php['layout.php'])) throw new RuntimeException('Theme layout.php is unavailable.');
    ksort($php);
    ksort($phpStats);
    ksort($directories);
    $signature = hash('sha256', serialize([$manifest, $php]));
    write_cache($metadataKey, [$php, $signature, $phpStats, $directories], 86400);
    $package = ['name'=>$name, 'directory'=>$directory, 'manifest'=>$manifest, 'settings'=>$settings, 'assets'=>$assets,
        'php'=>$php, 'signature'=>$signature];
    write_cache('theme-validated:'.$metadataKey, [$package], 5);
    \LiteBBS\Framework\RuntimeCache::put('validated:'.$metadataKey, $package, 5);
    return $package;
}

function theme_package_view(?array $package, string $view): ?string
{
    if (!preg_match('/^[a-z][a-z0-9_-]*(?:\.[a-z0-9_-]+)*$/D', $view) || strlen($view) > 64) throw new InvalidArgumentException('Invalid theme view.');
    $relative = $view === 'layout' ? 'layout.php' : 'views/'.str_replace('.', '/', $view).'.php';
    return $package === null ? null : theme_verified_php_file($package, $relative);
}

function theme_verified_php_file(array $package, string $relative): ?string
{
    $expected = $package['php'][$relative] ?? null;
    $signature = $package['signature'] ?? null;
    if (!is_string($expected) || !is_string($signature)) return null;
    $file = extension_secure_runtime_file((string)$package['directory'], $relative);
    if ($file === null) return null;
    // One page may include the layout, a view and the same partial several
    // times; hashing each file again per include costs more than the template
    // render itself. The result is cached against the file stat: any content
    // change updates mtime/ctime/size and forces a re-hash, and the 5s window
    // matches the validated-package cache's own live-edit visibility.
    static $verified = [];
    $stat = @stat($file);
    // A file touched within the cache window may have same-second, same-size
    // content replacement that stat cannot distinguish; hash it again.
    $recent = !is_array($stat) || (time() - (int)$stat['mtime']) < 5;
    if (!$recent && ($verified[$file] ?? null) === $expected) return $file;
    $cacheKey = is_array($stat) && !$recent
        ? 'theme-verified:v1:'.hash('sha256', $relative."\0".$expected."\0".(int)$stat['mtime']."\0".(int)$stat['ctime']."\0".(int)$stat['size'])
        : null;
    if ($cacheKey !== null && read_cache($cacheKey, 5) !== null) return $verified[$file] = $file;
    if (!hash_equals($expected, (string)@hash_file('sha256', $file))) return null;
    if ($cacheKey !== null) write_cache($cacheKey, ['verified'=>true], 5);
    return $verified[$file] = $file;
}

function theme_include_view(string $file, array $variables): string
{
    // Keep buffer bookkeeping outside the template's variable scope.
    $include = static function (string $file, array $variables): void {
        extract($variables, EXTR_SKIP);
        include $file;
    };

    $level = ob_get_level();
    ob_start();
    try {
        $include($file, $variables);
        while (ob_get_level() > $level + 1) ob_end_flush();
        return (string)ob_get_clean();
    } catch (Throwable $error) {
        while (ob_get_level() > $level) ob_end_clean();
        throw $error;
    }
}

function theme_core_view(string $fallback): string
{
    $root = str_replace('\\', '/', LITEBBS_ROOT).'/';
    $path = str_replace('\\', '/', $fallback);
    $relative = substr($path, strlen($root));
    if (str_starts_with($path, $root) && !preg_match('~^templates(?:/|$)~i', $relative)) {
        $file = extension_secure_runtime_file($root, $relative);
        if ($file !== null) return $file;
    }
    throw new RuntimeException('Theme view unavailable.');
}

function theme_asset_surface(string $path): string
{
    return match (true) {
        $path === '/' || preg_match('~^/forum-[1-9][0-9]*$~D', $path) === 1 => 'home',
        preg_match('~^/(?:c/\d+|category-\d+(?:-\d+)?)$~D', $path) === 1 => 'category',
        preg_match('~^/(?:t/\d+|topic-\d+(?:-\d+)?)$~D', $path) === 1 => 'topic.view',
        $path === '/new' => 'topic.create',
        preg_match('~^/p/\d+/edit$~D', $path) === 1 => 'post.edit',
        $path === '/login' => 'account.login',
        $path === '/register' => 'account.register',
        $path === '/me' => 'member',
        str_starts_with($path, '/u/') => 'profile',
        $path === '/search' => 'search',
        $path === '/messages' => 'messages',
        default => 'all',
    };
}

function theme_runtime_assets(string $theme, string $surface): string
{
    if (!preg_match('/^[a-z][a-z0-9_-]{1,31}$/', $theme) || !in_array($surface, ThemeApiCapabilities::SURFACES, true)) return '';
    $package = theme_effective_package($theme);
    if ($package === null) return '';
    $html = '';
    foreach ($package['assets'] as $asset) {
        $sharedFront = $surface !== 'admin' && in_array('all', $asset['pages'], true);
        if (!$sharedFront && !in_array($surface, $asset['pages'], true)) continue;
        $file = extension_secure_runtime_file($package['directory'], 'assets/'.$asset['path']);
        if ($file === null) continue;
        $url = '/theme-assets/'.rawurlencode($package['name']).'/'.rawurlencode($asset['path']).'?v='.asset_version($file);
        $html .= $asset['type'] === 'css' ? '<link rel="stylesheet" href="'.$url.'">' : '<script src="'.$url.'" defer></script>';
    }
    return $html;
}

function core_page_assets(string $surface): string
{
    $asset = ThemeApiCapabilities::CORE_ASSETS[$surface] ?? null;
    if ($asset === null) return '';
    $file = LITEBBS_ROOT.'/assets/js/'.$asset;
    return is_file($file) ? '<script src="/assets/js/'.rawurlencode($asset).'?v='.asset_version($file).'" defer></script>' : '';
}

function theme_asset_signature(string $theme): string
{
    $package = theme_effective_package($theme);
    if ($package === null) return 'core';
    // This runs before every anonymous page-cache lookup. Without memoisation a
    // single page view performs one stat pair plus one cache read per declared
    // asset, which can cost more than reading the page cache itself. The
    // aggregate value only depends on the immutable package signature and the
    // theme-settings generation, so cache it briefly (live asset edits are
    // already bounded by the page-cache TTL).
    static $memo = [];
    $settingsVersion = (string)cache_version('theme-settings:'.$package['name']);
    $memoKey = $package['name']."\0".(string)$package['signature']."\0".$settingsVersion;
    if (isset($memo[$memoKey])) return $memo[$memoKey];
    $runtimeKey = 'theme-asset-signature:v1:'.hash('sha256', $memoKey);
    $runtimeSignature = null;
    if (\LiteBBS\Framework\RuntimeCache::get($runtimeKey, $runtimeSignature) && is_string($runtimeSignature)) {
        return $memo[$memoKey] = $runtimeSignature;
    }
    // Shared file/Redis fallback so that, without APCu, the per-asset loop is
    // not re-run before every anonymous page-cache lookup. The key is
    // content-addressed (package signature + settings generation).
    $storedSignature = read_cache($runtimeKey, 5);
    if (isset($storedSignature[0]) && is_string($storedSignature[0])) {
        \LiteBBS\Framework\RuntimeCache::put($runtimeKey, $storedSignature[0], 5);
        return $memo[$memoKey] = $storedSignature[0];
    }
    $parts = [(string)$package['signature'], $settingsVersion];
    foreach ($package['assets'] as $asset) {
        $file = extension_secure_runtime_file($package['directory'], 'assets/'.$asset['path']);
        $parts[] = $asset['path'].':'.($file === null ? 'missing' : asset_version($file));
    }
    $signature = hash('sha256', implode("\0", $parts));
    write_cache($runtimeKey, [$signature], 5);
    \LiteBBS\Framework\RuntimeCache::put($runtimeKey, $signature, 5);
    return $memo[$memoKey] = $signature;
}

function theme_asset_response(string $theme, string $asset): \LiteBBS\Framework\Response
{
    if (!preg_match('/^[a-z][a-z0-9_-]{1,31}$/', $theme) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*\.(css|js)$/', $asset)) return new \LiteBBS\Framework\Response('Not Found', 404);
    $package = theme_runtime_package($theme);
    if ($package === null) return new \LiteBBS\Framework\Response('Not Found', 404);
    $entry = null;
    foreach ($package['assets'] as $declared) if ($declared['path'] === $asset) { $entry = $declared; break; }
    $file = $entry === null ? null : extension_secure_runtime_file($package['directory'], 'assets/'.$asset);
    if ($file === null) return new \LiteBBS\Framework\Response('Not Found', 404);
    $etag = '"'.asset_version($file).'"';
    $versioned = isset($_GET['v']) && is_string($_GET['v']) && hash_equals(trim($etag, '"'), $_GET['v']);
    $cacheControl = $versioned ? 'public, max-age=31536000, immutable' : 'public, max-age=0, must-revalidate';
    if (hash_equals($etag, (string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''))) return (new \LiteBBS\Framework\Response('', 304))->header('ETag', $etag)->header('Cache-Control', $cacheControl);
    $body = file_get_contents($file);
    if (!is_string($body)) return new \LiteBBS\Framework\Response('Not Found', 404);
    return (new \LiteBBS\Framework\Response($body))->header('Content-Type', $entry['type'] === 'css' ? 'text/css; charset=utf-8' : 'application/javascript; charset=utf-8')->header('ETag', $etag)->header('Cache-Control', $cacheControl)->header('X-Content-Type-Options', 'nosniff');
}

function template_pagination_fallback(array $pagination): string
{
    if (empty($pagination['has_more'])) return '';
    $label = ($pagination['context'] ?? '') === 'topic' ? '更多回复' : '加载更多';
    $aria = ($pagination['context'] ?? '') === 'topic' ? ' aria-label="回复分页"' : '';
    return '<nav class="pagination"'.$aria.'><a class="pagination-next" href="'.e((string)($pagination['next_url'] ?? '')).'">'.$label.'</a></nav>';
}

/**
 * Mutable registry populated by a package's root template.php during boot.
 * A theme can add public routes, admin pages, member-center tabs and the
 * topic pricing/download fields without changing core files per feature.
 */
final class ThemeExtensionRegistry
{
    public ?string $loadedTheme = null;
    /** @var array<int, array{0: string[], 1: string, 2: callable}> */
    public array $routes = [];
    /** @var array<string, array{label: string, renderer: callable, order: int}> */
    public array $memberTabs = [];
    /** @var array<int, callable> */
    public array $topicFields = [];
    /** @var array<int, callable> */
    public array $topicSaves = [];
    /** @var array<string, array{title: string, renderer: callable, breadcrumbs: array, icon: string}> */
    public array $adminPages = [];
    public ?array $adminGroup = null;
    /** @var array<int, callable> */
    public array $activation = [];
    /** @var array<int, callable> */
    public array $contentPreviews = [];

    public function reset(): void
    {
        $this->routes = [];
        $this->memberTabs = [];
        $this->topicFields = [];
        $this->topicSaves = [];
        $this->adminPages = [];
        $this->adminGroup = null;
        $this->activation = [];
        $this->contentPreviews = [];
    }
}

final class ThemeExtensionApi
{
    public function __construct(private ThemeExtensionRegistry $registry, private array $package) {}

    public function route(string|array $methods, string $pattern, callable $handler): void
    {
        $methods = array_values(array_unique(array_map('strtoupper', (array)$methods)));
        if (!$methods || array_diff($methods, ['GET','POST','HEAD','PUT','PATCH','DELETE']) || strlen($pattern) > 320 || @preg_match($pattern, '/') === false) {
            throw new InvalidArgumentException('Invalid theme route declaration.');
        }
        $this->registry->routes[] = [$methods, $pattern, $handler];
    }

    public function adminGroup(string $label, string $icon = 'extension', string $path = ''): void
    {
        if ($label === '' || text_length($label) > 40 || !preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $icon)) throw new InvalidArgumentException('Invalid theme admin group.');
        if ($path !== '' && (!preg_match('~^/admin/[a-z0-9][a-z0-9_/-]{0,120}$~D', $path) || str_contains($path, '//') || str_contains($path, '..'))) throw new InvalidArgumentException('Invalid theme admin group path.');
        $this->registry->adminGroup = ['label'=>$label, 'icon'=>$icon, 'path'=>$path];
    }

    public function adminPage(string $path, string $title, callable $renderer, array $breadcrumbs = [], string $icon = 'shop'): void
    {
        if (!preg_match('~^/admin/[a-z0-9][a-z0-9_/-]{0,120}$~D', $path) || str_contains($path, '//') || str_contains($path, '..')) throw new InvalidArgumentException('Invalid theme admin path.');
        if ($title === '' || text_length($title) > 80 || !preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $icon)) throw new InvalidArgumentException('Invalid theme admin page.');
        if (isset($this->registry->adminPages[$path])) throw new InvalidArgumentException('Duplicate theme admin page.');
        $clean = [];
        foreach ($breadcrumbs as $label=>$url) {
            if (!is_string($label) || $label === '' || !(is_string($url) || $url === null)) throw new InvalidArgumentException('Invalid theme breadcrumbs.');
            $clean[$label] = $url;
        }
        $this->registry->adminPages[$path] = ['title'=>$title, 'renderer'=>$renderer, 'breadcrumbs'=>$clean, 'icon'=>$icon];
    }

    public function memberTab(string $id, string $label, callable $renderer, int $order = 50): void
    {
        if (!preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $id) || $label === '' || text_length($label) > 40 || isset($this->registry->memberTabs[$id])) throw new InvalidArgumentException('Invalid theme member tab.');
        $this->registry->memberTabs[$id] = ['label'=>$label, 'renderer'=>$renderer, 'order'=>max(0, min(999, $order))];
    }

    public function topicFields(callable $renderer): void
    {
        $this->registry->topicFields[] = $renderer;
    }

    public function topicSave(callable $handler): void
    {
        $this->registry->topicSaves[] = $handler;
    }

    public function activate(callable $handler): void
    {
        $this->registry->activation[] = $handler;
    }

    public function contentPreview(callable $renderer): void
    {
        $this->registry->contentPreviews[] = $renderer;
    }
}

function theme_extension_registry(): ThemeExtensionRegistry
{
    static $registry = null;
    return $registry ??= new ThemeExtensionRegistry();
}

function theme_extension_include(string $theme, ThemeExtensionRegistry $registry): bool
{
    if ($registry->loadedTheme !== null) return false;
    $registry->loadedTheme = $theme;
    $package = theme_runtime_package($theme);
    if ($package === null) return false;
    $file = theme_verified_php_file($package, 'template.php');
    if ($file === null) return true;
    $api = new ThemeExtensionApi($registry, $package);
    $loader = static function (string $__themeTemplateFile, ThemeExtensionApi $themeExtension): mixed {
        return include $__themeTemplateFile;
    };
    try {
        $result = $loader($file, $api);
        if (is_callable($result)) $result($api);
    } catch (Throwable $error) {
        error_log('theme template.php failed theme='.$theme.' error='.$error->getMessage());
        $registry->reset();
    }
    return true;
}

function theme_extension_boot(): void
{
    static $booted = false;
    if ($booted) return;
    $booted = true;
    try {
        $theme = (string)(load_config()['theme'] ?? 'default');
        theme_extension_include($theme, theme_extension_registry());
    } catch (Throwable $error) {
        error_log('theme extension boot failed: '.$error->getMessage());
    }
}

function theme_extension_route_controller(callable $handler): callable
{
    return static function (\LiteBBS\Framework\Request $request, \LiteBBS\Framework\Container $container, array $params) use ($handler): \LiteBBS\Framework\Response {
        $level = ob_get_level();
        ob_start();
        try {
            $result = $handler($request, $params);
            $html = '';
            while (ob_get_level() > $level) $html = (string)ob_get_clean().$html;
            if ($result instanceof \LiteBBS\Framework\Response) return $result;
            if (is_string($result)) $html .= $result;
            return new \LiteBBS\Framework\Response($html);
        } catch (\LiteBBS\Framework\ResponseHalt $halt) {
            while (ob_get_level() > $level) ob_end_clean();
            return $halt->response;
        } catch (Throwable $error) {
            while (ob_get_level() > $level) ob_end_clean();
            error_log('theme route failed path='.$request->path.' error='.$error->getMessage());
            return (new \LiteBBS\Framework\Response('商城功能暂时不可用，请稍后重试。', 500))
                ->header('Content-Type', 'text/plain; charset=utf-8')
                ->header('Cache-Control', 'private, no-store');
        }
    };
}

function theme_extension_register_routes(\LiteBBS\Framework\Router $router): void
{
    $registry = theme_extension_registry();
    if ($registry->loadedTheme === null) return;
    foreach ($registry->routes as [$methods, $pattern, $handler]) {
        $router->add($methods, $pattern, theme_extension_route_controller($handler));
    }
}

function theme_extension_admin_menu(): ?array
{
    $registry = theme_extension_registry();
    if ($registry->loadedTheme === null || !$registry->adminPages) return null;
    $group = $registry->adminGroup;
    $rootPath = is_array($group) ? (string)($group['path'] ?? '') : '';
    if ($rootPath === '' || !isset($registry->adminPages[$rootPath])) {
        // 分组入口由模板声明；未声明时取已注册页面中的最短路径，核心不写死任何业务路径
        $paths = array_keys($registry->adminPages);
        usort($paths, static fn(string $a, string $b): int => (substr_count($a, '/') <=> substr_count($b, '/')) ?: (strlen($a) <=> strlen($b)) ?: strcmp($a, $b));
        $rootPath = $paths[0];
    }
    $children = [];
    foreach ($registry->adminPages as $path=>$page) {
        if ($path === $rootPath) continue;
        $children[$path] = [$page['title'], $page['icon']];
    }
    $label = is_array($group) && (string)($group['label'] ?? '') !== '' ? (string)$group['label'] : $registry->adminPages[$rootPath]['title'];
    $icon = is_array($group) && (string)($group['icon'] ?? '') !== '' ? (string)$group['icon'] : 'extension';
    return ['path'=>$rootPath, 'label'=>$label, 'icon'=>$icon, 'children'=>$children, 'pages'=>$registry->adminPages];
}

function theme_extension_admin_page_definition(string $path): ?array
{
    $registry = theme_extension_registry();
    return $registry->loadedTheme === null ? null : ($registry->adminPages[$path] ?? null);
}

function theme_extension_admin_assets(): string
{
    $theme = (string)(load_config()['theme'] ?? 'default');
    return theme_runtime_assets($theme, 'admin');
}

function theme_extension_admin_page(string $title, string $body): void
{
    require_once __DIR__.'/admin.php';
    admin_page($title, $body);
}

function theme_extension_member_tabs(): array
{
    $registry = theme_extension_registry();
    if ($registry->loadedTheme === null || !$registry->memberTabs) return [];
    $tabs = $registry->memberTabs;
    uasort($tabs, static fn(array $a, array $b): int => $a['order'] <=> $b['order']);
    $labels = [];
    foreach ($tabs as $id=>$tab) $labels[$id] = $tab['label'];
    return $labels;
}

function theme_extension_member_content(string $id, array $user): ?string
{
    $registry = theme_extension_registry();
    if ($registry->loadedTheme === null || !isset($registry->memberTabs[$id])) return null;
    $level = ob_get_level();
    ob_start();
    try {
        $html = ($registry->memberTabs[$id]['renderer'])($user, ['tab'=>$id]);
        $extra = '';
        while (ob_get_level() > $level) $extra = (string)ob_get_clean().$extra;
        $html = is_string($html) ? $html.$extra : $extra;
        return strlen($html) <= 1048576 ? $html : '';
    } catch (Throwable $error) {
        while (ob_get_level() > $level) ob_end_clean();
        error_log('theme member tab failed tab='.$id.' error='.$error->getMessage());
        return '<p>该页面暂时不可用。</p>';
    }
}

function theme_extension_topic_fields(array $context): string
{
    $registry = theme_extension_registry();
    if ($registry->loadedTheme === null || !$registry->topicFields) return '';
    $level = ob_get_level();
    ob_start();
    try {
        foreach ($registry->topicFields as $renderer) $renderer($context);
        $html = '';
        while (ob_get_level() > $level) $html = (string)ob_get_clean().$html;
        return strlen($html) <= 262144 ? $html : '';
    } catch (Throwable $error) {
        while (ob_get_level() > $level) ob_end_clean();
        error_log('theme topic fields failed: '.$error->getMessage());
        return '';
    }
}

/**
 * Themes that render shortcodes in published posts register a preview renderer,
 * so the editor preview and the saved page do not disagree.
 */
function theme_extension_post_preview(string $html, array $context = []): string
{
    $registry = theme_extension_registry();
    if ($registry->loadedTheme === null || !$registry->contentPreviews) return $html;
    foreach ($registry->contentPreviews as $renderer) {
        try {
            $next = $renderer($html, $context);
            if (is_string($next) && strlen($next) <= 1048576) $html = $next;
        } catch (Throwable $error) {
            error_log('theme preview renderer failed: '.$error->getMessage());
        }
    }
    return $html;
}

function theme_extension_topic_save(string $mode, int $topicId, int $postId, array $input, array $user): void
{
    $registry = theme_extension_registry();
    if ($registry->loadedTheme === null) return;
    foreach ($registry->topicSaves as $handler) $handler($mode, $topicId, $postId, $input, $user);
}

function theme_extension_render_view(string $view, array $variables): string
{
    if (!preg_match('/^[a-z][a-z0-9_-]*(?:\.[a-z0-9_-]+)*$/D', $view) || strlen($view) > 64) throw new InvalidArgumentException('Invalid theme view.');
    $theme = (string)(load_config()['theme'] ?? 'default');
    $package = theme_effective_package($theme);
    if ($package === null) throw new RuntimeException('Theme package unavailable.');
    $file = theme_package_view($package, $view);
    if ($file === null) throw new RuntimeException('Theme view unavailable.');
    $variables['theme_api_version'] = LITEBBS_THEME_VIEW_API_VERSION;
    $variables['theme'] = $theme;
    $variables['safe'] = $theme;
    $variables['settings'] = theme_settings($theme);
    $variables['partials'] = new ThemePartials($package);
    return theme_include_view($file, $variables);
}

function theme_extension_activate(string $theme): void
{
    if (!preg_match('/^[a-z][a-z0-9_-]{1,31}$/D', $theme)) return;
    $registry = theme_extension_registry();
    if ($registry->loadedTheme === $theme) {
        $target = $registry;
    } else {
        $target = new ThemeExtensionRegistry();
        theme_extension_include($theme, $target);
    }
    foreach ($target->activation as $handler) {
        try { $handler($theme); }
        catch (Throwable $error) { error_log('theme activation failed theme='.$theme.' error='.$error->getMessage()); }
    }
}
