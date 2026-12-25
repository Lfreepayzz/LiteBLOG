<?php
declare(strict_types=1);

use LiteBBS\Framework\Request;
use LiteBBS\Framework\Response;

final class FriendLinksPlugin implements LiteBBSPlugin
{
    public function boot(PluginContext $context): void
    {
        $context->assets()->css('assets/style.css');
        $context->slots()->add('sidebar.sections', static fn(array $view): string => friend_links_is_homepage($view) ? friend_links_render_sidebar() : '');
        $context->routes()->front('GET', '~^/friend-links/apply$~', static function (Request $request): Response {
            return friend_links_application_response($request);
        });
        $context->routes()->front('POST', '~^/friend-links/apply$~', static function (Request $request): Response {
            return friend_links_application_response($request);
        }, ['csrf'=>true]);
        $context->admin()->page('links', '友情链接管理', static function (Request $request): array {
            return friend_links_admin_page($request);
        }, [
            'default' => true,
            'navigation' => '友情链接',
        ]);
    }
}

function friend_links_is_homepage(array $view): bool
{
    // Only the first page of the feed renders the widget. The framework hands
    // plugins a request context (method, query, first-page flag); plugins may
    // not read superglobals directly. Older layouts that call the slot with a
    // bare path fall back to the structural check.
    if (array_key_exists('home_first_page', $view)) return (bool)$view['home_first_page'];
    return (string)($view['path'] ?? '') === '/' && (string)($view['method'] ?? 'GET') !== 'POST';
}

function friend_links_render_sidebar(): string
{
    $cacheKey = 'plugin:friend-links:sidebar';
    $links = cached($cacheKey.':'.cache_version($cacheKey), 60, static fn(): array => h('SELECT title,url,description FROM plg_friend_links_links WHERE status="active" ORDER BY created_at DESC,id DESC LIMIT 20')->fetchAll(), 3600);
    $html = '<div class="friend-links-sidebar"><div class="friend-links-heading"><h2>友情链接</h2><a href="/friend-links/apply">申请</a></div>';
    if (!$links) return $html.'<p class="friend-links-help">暂无友情链接。</p></div>';
    $html .= '<div class="friend-links-list">';
    foreach ($links as $link) {
        $html .= '<a href="'.e($link['url']).'" target="_blank" rel="nofollow noopener noreferrer"><span class="friend-links-item"><strong>'.e($link['title']).'</strong>';
        if ((string)$link['description'] !== '') $html .= '<small>'.e($link['description']).'</small>';
        $html .= '</span></a>';
    }
    return $html.'</div></div>';
}

function friend_links_application_response(Request $request): Response
{
    $site = friend_links_site_info();
    $message = '';
    if ($request->method === 'POST') {
        limit_action('friend-links-apply', 3, 3600, hash('sha256', (string)($request->server['REMOTE_ADDR'] ?? '')), '申请过于频繁，请一小时后再试。');
        $title = trim((string)($request->post['title'] ?? ''));
        $url = friend_links_normalize_url((string)($request->post['url'] ?? ''));
        $sourceUrl = friend_links_normalize_url((string)($request->post['source_url'] ?? ''));
        $description = trim((string)($request->post['description'] ?? ''));
        if (text_length($title) < 2 || text_length($title) > 100) fail(400, '网站名称应为 2 至 100 个字符。');
        if ($url === null || $sourceUrl === null) fail(400, '请填写有效的 HTTPS 网站地址和本站链接所在页。');
        if (text_length($description) > 255) fail(400, '网站简介不能超过 255 个字符。');
        if ($site === null) fail(400, '本站地址尚未配置，暂时无法自动核验友情链接。');
        $applicantHost = friend_links_url_host($url);
        $sourceHost = friend_links_url_host($sourceUrl);
        if ($applicantHost === null || friend_links_same_site($applicantHost, $site['host'])) fail(400, '不能将本站地址作为友情链接申请。');
        if ($sourceHost === null || !friend_links_same_site($sourceHost, $applicantHost)) fail(400, '“本站链接所在页”必须是您提交的网站域名下的页面。');
        $verification = friend_links_verify_pages(array_values(array_unique([$sourceUrl, $url])), $site);
        if ($verification === 'not_found') fail(400, '未在您提供的页面中检测到本站链接，请先在贵站添加本站链接后再提交申请。');
        if ($verification !== 'found') fail(400, '无法访问您提供的页面，请确认页面可公开访问后重试。');
        try {
            h('INSERT INTO plg_friend_links_links(title,url,url_hash,description,source_url,status,verified_at,last_checked_at,created_at,updated_at) VALUES(?,?,?,?,?,"active",UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))', [$title, $url, hash('sha256', $url), $description, $sourceUrl]);
        } catch (PDOException $error) {
            if ((int)($error->errorInfo[1] ?? 0) === 1062) fail(409, '该网站已经是友情链接。');
            throw $error;
        }
        friend_links_invalidate_sidebar();
        audit('friend_links.applied', 'plugin_friend_link', null, ['url' => $url, 'source_url' => $sourceUrl, 'status' => 'active']);
        $message = '申请成功！已在您提供的页面检测到本站链接，友情链接已启用并在侧边栏展示。';
    }

    $siteNote = $site !== null ? '<p class="friend-links-site-url">需要添加的本站链接地址：<button type="button" class="friend-links-copy-value" data-friend-links-copy="'.e($site['url']).'">'.e($site['url']).'</button> · 本站名称：<button type="button" class="friend-links-copy-value" data-friend-links-copy="'.e($site['name']).'">'.e($site['name']).'</button></p>' : '';
    $body = '<section class="friend-links-application"><header class="friend-links-application-header"><span class="friend-links-eyebrow">LINK EXCHANGE</span><h1>申请友情链接</h1><p>先在贵站放置本站链接，再提交申请。系统会自动访问您提供的页面检测是否包含指向本站的链接，检测通过后立即启用；未检测到链接时将无法通过申请。</p>'.$siteNote.'</header><ol class="friend-links-steps"><li><span>01</span><div><strong>添加本站链接</strong><small>在贵站公开页面放置指向本站的 HTML 超链接。</small></div></li><li><span>02</span><div><strong>提交网站信息</strong><small>填写网站地址和本站链接所在的具体页面。</small></div></li><li><span>03</span><div><strong>自动检测并启用</strong><small>系统检测到本站链接后，友情链接立即生效。</small></div></li></ol>';
    if ($message !== '') $body .= '<p class="friend-links-message">'.e($message).'</p>';
    $body .= '<form class="form friend-links-form" method="post" action="/friend-links/apply"><input type="hidden" name="csrf" value="'.e(csrf()).'"><h2>网站信息</h2><label>网站名称<input name="title" maxlength="100" placeholder="例如：示例社区" required><small>用于侧边栏显示，2 至 100 个字符。</small></label><label>友情链接地址<input type="url" name="url" maxlength="2048" placeholder="https://example.com/" required><small>访客点击后将前往此地址。</small></label><label>本站链接所在页<input type="url" name="source_url" maxlength="2048" placeholder="https://example.com/links" required><small>请填写已经放置本站链接的具体公开页面。</small></label><label>网站简介 <em>可选</em><textarea name="description" maxlength="255" rows="3" placeholder="用一句话介绍您的网站内容与定位。"></textarea><small>最多 255 个字符。</small></label><footer class="friend-links-submit"><span>提交后系统会自动检测页面中的本站链接。</span><button class="primary" type="submit">提交友情链接申请</button></footer></form></section>';
    ob_start();
    page('申请友情链接', $body);
    return new Response((string)ob_get_clean());
}

function friend_links_site_info(): ?array
{
    $raw = trim((string)(load_config()['url'] ?? ''));
    $parts = parse_url($raw);
    if (!is_array($parts) || empty($parts['host']) || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)) return null;
    $host = friend_links_url_host($raw);
    if ($host === null) return null;
    $name = trim((string)(load_config()['site'] ?? ''));
    return ['url' => rtrim($raw, '/'), 'name' => $name !== '' ? $name : 'LiteBBS', 'host' => $host, 'path' => rtrim((string)($parts['path'] ?? ''), '/')];
}

function friend_links_url_host(string $url): ?string
{
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host'])) return null;
    $host = preg_replace('/^www\./', '', strtolower(rtrim((string)$parts['host'], '.')));
    return is_string($host) && $host !== '' ? $host : null;
}

function friend_links_same_site(string $first, string $second): bool
{
    if ($first === '' || $second === '') return false;
    return $first === $second || str_ends_with($first, '.'.$second) || str_ends_with($second, '.'.$first);
}

function friend_links_verify_pages(array $pages, array $site): string
{
    $fetched = false;
    foreach ($pages as $page) {
        $html = friend_links_fetch_html($page);
        if ($html === null) continue;
        $fetched = true;
        if (friend_links_page_links_to_site($html, $site)) return 'found';
    }
    return $fetched ? 'not_found' : 'unreachable';
}

function friend_links_fetch_html(string $url): ?string
{
    if (!filter_var((string)ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) return null;
    $current = $url;
    for ($redirects = 0; $redirects <= 3; $redirects++) {
        if (friend_links_normalize_url($current) === null) return null;
        $host = friend_links_url_host($current);
        if ($host === null || !friend_links_host_is_public($host)) return null;
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 5,
                'follow_location' => 0,
                'max_redirects' => 0,
                'ignore_errors' => true,
                'user_agent' => 'Mozilla/5.0 (compatible; LiteBBS-FriendLinks/1.0)',
                'header' => "Accept: text/html,application/xhtml+xml;q=0.9,*/*;q=0.1\r\nConnection: close\r\n",
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
            ],
        ]);
        $http_response_header = null;
        $body = @file_get_contents($current, false, $context, 0, 524288);
        $headers = is_array($http_response_header) ? $http_response_header : [];
        if ($body === false || !$headers) return null;
        $status = 0;
        $location = '';
        foreach ($headers as $line) {
            if ($status === 0 && preg_match('~^HTTP/\S+\s+([0-9]{3})~i', (string)$line, $match)) { $status = (int)$match[1]; continue; }
            if ($location === '' && preg_match('~^Location:\s*(.+)$~i', (string)$line, $match)) $location = trim($match[1]);
        }
        if (in_array($status, [301, 302, 303, 307, 308], true)) {
            $next = friend_links_resolve_url($current, $location);
            if ($next === null) return null;
            $current = $next;
            continue;
        }
        if ($status < 200 || $status >= 300) return null;
        return (string)$body;
    }
    return null;
}

function friend_links_resolve_url(string $base, string $location): ?string
{
    $location = trim(html_entity_decode($location, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($location === '' || str_starts_with($location, '#')) return null;
    if (str_starts_with($location, '//')) return 'https:'.$location;
    if (preg_match('~^https?://~i', $location)) return $location;
    $parts = parse_url($base);
    if (!is_array($parts) || empty($parts['host'])) return null;
    $origin = (string)($parts['scheme'] ?? 'https').'://'.(string)$parts['host'].(isset($parts['port']) ? ':'.(int)$parts['port'] : '');
    if (str_starts_with($location, '/')) return $origin.$location;
    if (str_starts_with($location, '?')) {
        $path = (string)($parts['path'] ?? '/');
        return $origin.($path !== '' ? $path : '/').$location;
    }
    $path = (string)($parts['path'] ?? '/');
    $slash = strrpos($path, '/');
    $directory = $slash === false ? '/' : substr($path, 0, $slash + 1);
    return $origin.$directory.$location;
}

function friend_links_host_is_public(string $host): bool
{
    if (filter_var($host, FILTER_VALIDATE_IP)) return friend_links_ip_is_public($host);
    $ips = [];
    if (function_exists('dns_get_record')) {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (!empty($record['ip'])) $ips[] = (string)$record['ip'];
                if (!empty($record['ipv6'])) $ips[] = (string)$record['ipv6'];
            }
        }
    }
    if (!$ips) {
        $ipv4 = @gethostbynamel($host);
        if (is_array($ipv4)) $ips = $ipv4;
    }
    if (!$ips) return false;
    foreach ($ips as $ip) if (!friend_links_ip_is_public($ip)) return false;
    return true;
}

function friend_links_ip_is_public(string $ip): bool
{
    $lower = strtolower($ip);
    if (str_starts_with($lower, '::ffff:')) $ip = substr($lower, 7);
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) return false;
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}

function friend_links_page_links_to_site(string $html, array $site): bool
{
    if ($html === '' || !preg_match_all('~<a\b[^>]*?\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))~i', $html, $matches, PREG_SET_ORDER)) return false;
    foreach ($matches as $match) {
        $href = (string)($match[1] ?? '');
        if ($href === '') $href = (string)($match[2] ?? '');
        if ($href === '') $href = (string)($match[3] ?? '');
        $href = trim(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($href === '' || str_starts_with($href, '#')) continue;
        $lower = strtolower($href);
        if (str_starts_with($lower, 'javascript:') || str_starts_with($lower, 'mailto:') || str_starts_with($lower, 'tel:')) continue;
        if (str_starts_with($href, '//')) $href = 'https:'.$href;
        $parts = parse_url($href);
        if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) continue;
        if (!in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)) continue;
        $host = preg_replace('/^www\./', '', strtolower(rtrim((string)$parts['host'], '.')));
        if ($host !== $site['host']) continue;
        if ($site['path'] !== '') {
            $path = rtrim((string)($parts['path'] ?? ''), '/');
            if ($path !== $site['path'] && !str_starts_with($path, $site['path'].'/')) continue;
        }
        return true;
    }
    return false;
}

function friend_links_admin_page(Request $request): array
{
    if ($request->method === 'POST') {
        $action = (string)($request->post['action'] ?? '');
        if ($action === 'add') {
            $title = trim((string)($request->post['title'] ?? ''));
            $url = friend_links_normalize_url((string)($request->post['url'] ?? ''));
            $description = trim((string)($request->post['description'] ?? ''));
            if (text_length($title) < 2 || text_length($title) > 100 || $url === null || text_length($description) > 255) fail(400, '友情链接信息无效。');
            try {
                h('INSERT INTO plg_friend_links_links(title,url,url_hash,description,status,verified_at,last_checked_at,created_at,updated_at) VALUES(?,?,?,?,"active",UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))', [$title, $url, hash('sha256', $url), $description]);
            } catch (PDOException $error) {
                if ((int)($error->errorInfo[1] ?? 0) === 1062) fail(409, '该网站已经是友情链接。');
                throw $error;
            }
            friend_links_invalidate_sidebar();
            audit('friend_links.added', 'plugin_friend_link', null, ['url' => $url]);
        } elseif (in_array($action, ['approve', 'toggle', 'delete'], true)) {
            $id = (int)($request->post['id'] ?? 0);
            $link = $id > 0 ? h('SELECT id,status,url FROM plg_friend_links_links WHERE id=?', [$id])->fetch() : false;
            if (!$link) fail(404, '友情链接不存在。');
            if ($action === 'approve') {
                if ((string)$link['status'] !== 'pending') fail(409, '该友情链接不是待审核状态。');
                h('UPDATE plg_friend_links_links SET status="active",verified_at=UTC_TIMESTAMP(6),last_checked_at=UTC_TIMESTAMP(6),updated_at=UTC_TIMESTAMP(6) WHERE id=?', [$id]);
                friend_links_invalidate_sidebar();
                audit('friend_links.confirmed', 'plugin_friend_link', $id, ['url' => $link['url']]);
            } elseif ($action === 'toggle') {
                $status = (string)$link['status'] === 'active' ? 'disabled' : 'active';
                h('UPDATE plg_friend_links_links SET status=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?', [$status, $id]);
                friend_links_invalidate_sidebar();
                audit('friend_links.status_changed', 'plugin_friend_link', $id, ['status' => $status, 'url' => $link['url']]);
            } else {
                h('DELETE FROM plg_friend_links_links WHERE id=?', [$id]);
                friend_links_invalidate_sidebar();
                audit('friend_links.deleted', 'plugin_friend_link', $id, ['url' => $link['url']]);
            }
        } else {
            fail(400, '友情链接管理操作无效。');
        }
        redirect('/admin/plugins?plugin=friend-links&page=links');
    }

    $links = h('SELECT id,title,url,description,source_url,status,verified_at,last_checked_at,created_at FROM plg_friend_links_links ORDER BY created_at DESC,id DESC')->fetchAll();
    $counts = ['pending' => 0, 'active' => 0, 'disabled' => 0];
    foreach ($links as $link) $counts[(string)$link['status']]++;
    $body = '<section class="friend-links-admin"><header class="friend-links-admin-hero"><div><p class="friend-links-eyebrow">PARTNER DIRECTORY</p><h2>友情链接管理</h2><p>新申请会自动检测对方页面是否包含本站链接，通过后立即启用；您可以在此手工新增、停用或删除链接。</p></div><div class="friend-links-admin-stats"><span><strong>'.(int)$counts['pending'].'</strong> 待核验</span><span><strong>'.(int)$counts['active'].'</strong> 已启用</span><span><strong>'.(int)$counts['disabled'].'</strong> 已停用</span></div></header><section class="friend-links-admin-create"><div class="friend-links-admin-section-heading"><span>+</span><div><h3>手工新增</h3><p>直接添加一个已确认的友情链接，保存后会立即在侧边栏展示。</p></div></div><form method="post"><input type="hidden" name="csrf" value="'.e(csrf()).'"><input type="hidden" name="action" value="add"><label>网站名称<input name="title" maxlength="100" placeholder="例如：示例社区" required></label><label>网站地址<input type="url" name="url" maxlength="2048" placeholder="https://example.com/" required></label><label class="friend-links-admin-description">网站简介 <em>可选</em><textarea name="description" maxlength="255" rows="3" placeholder="用一句话说明网站内容与定位。"></textarea></label><div class="friend-links-admin-create-footer"><span>新增链接默认启用，并记录为已核验。</span><button class="primary" type="submit">新增并启用</button></div></form></section><section class="friend-links-admin-directory"><div class="friend-links-admin-directory-heading"><div><h3>链接目录</h3><p>'.count($links).' 条记录</p></div></div><div class="friend-links-admin-list">';
    if (!$links) $body .= '<p class="friend-links-help">尚未添加友情链接。</p>';
    foreach ($links as $link) {
        $status = (string)$link['status'];
        $active = $status === 'active';
        $pending = $status === 'pending';
        $statusLabel = $active ? '已启用' : ($pending ? '待核验' : '已停用');
        $body .= '<article class="friend-links-admin-row is-'.e($status).'"><div class="friend-links-admin-row-main"><div class="friend-links-admin-row-title"><h3>'.e($link['title']).'</h3><span class="friend-links-status'.($active ? '' : ($pending ? ' is-pending' : ' is-disabled')).'">'.$statusLabel.'</span></div><p class="friend-links-admin-url"><a href="'.e($link['url']).'" target="_blank" rel="noopener noreferrer">'.e($link['url']).'</a></p>';
        if ((string)$link['description'] !== '') $body .= '<p>'.e($link['description']).'</p>';
        if ((string)($link['source_url'] ?? '') !== '') $body .= '<p class="friend-links-meta">互链验证页：<a href="'.e($link['source_url']).'" target="_blank" rel="noopener noreferrer">'.e($link['source_url']).'</a></p>';
        if ((string)($link['verified_at'] ?? '') !== '') $body .= '<p class="friend-links-meta">最近验证：'.e((string)$link['last_checked_at']).'</p>';
        $body .= '</div><div class="friend-links-admin-actions">'.($pending ? '<form method="post"><input type="hidden" name="csrf" value="'.e(csrf()).'"><input type="hidden" name="action" value="approve"><input type="hidden" name="id" value="'.(int)$link['id'].'"><button class="primary friend-links-action-approve" type="submit">确认并启用</button></form>' : '').'<form method="post"><input type="hidden" name="csrf" value="'.e(csrf()).'"><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="'.(int)$link['id'].'"><button class="friend-links-action-toggle" type="submit">'.($active ? '停用' : '启用').'</button></form><form method="post"><input type="hidden" name="csrf" value="'.e(csrf()).'"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="'.(int)$link['id'].'"><button class="friend-links-action-delete" type="submit">删除</button></form></div></article>';
    }
    return ['title' => '友情链接管理', 'body' => $body.'</div></section></section></section>'];
}

function friend_links_invalidate_sidebar(): void
{
    invalidate('plugin:friend-links:sidebar');
}

function friend_links_normalize_url(string $value): ?string
{
    $value = trim($value);
    if ($value === '' || strlen($value) > 2048 || preg_match('/[\x00-\x20\\\\]/', $value)) return null;
    $parts = parse_url($value);
    if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) return null;
    $host = strtolower(rtrim((string)($parts['host'] ?? ''), '.'));
    $port = (int)($parts['port'] ?? 443);
    if ($host === '' || $port !== 443 || !preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host)) return null;
    $path = (string)($parts['path'] ?? '/');
    if ($path === '' || $path[0] !== '/') $path = '/'.$path;
    return 'https://'.$host.$path.(isset($parts['query']) ? '?'.$parts['query'] : '');
}
