<?php
declare(strict_types=1);

use LiteBBS\Application\AccountRegistrationController;
use LiteBBS\Application\DuplicateAccountIdentity;
use LiteBBS\Application\PasswordPolicy;

final class NotificationList
{
    public static function recent(int $userId): array
    {
        // Start with the recipient's ordered range. A small users table can
        // otherwise drive the join and force a sort of the entire inbox.
        return h('SELECT n.id,n.actor_id,n.topic_id,n.post_id,n.kind,n.read_at,n.created_at,u.username,u.display_name,t.title
            FROM notifications n STRAIGHT_JOIN users u ON u.id=n.actor_id
            LEFT JOIN topics t ON t.id=n.topic_id LEFT JOIN categories c ON c.id=t.category_id
            WHERE n.user_id=? AND (n.kind="message" OR (n.kind LIKE "plugin.%" AND n.topic_id IS NULL)
                OR (t.status="normal" AND c.is_visible=1))
            ORDER BY n.created_at DESC,n.id DESC LIMIT 30', [$userId])->fetchAll();
    }
}

final class LiteBBSAccountController
{
    public static function dispatch(\LiteBBS\Framework\Request $request): void
    {

        $query = $request->query;
        $post = $request->post;
        if ($request->path === '/logout' && $request->method === 'POST') {
            require_post();
            if ($user = current_user()) h('DELETE FROM sessions WHERE id=? AND user_id=?', [$_SESSION['sid'], $user['id']]);
            // Signed-in mirrors are keyed by this session's cookie; drop them with it.
            user_mirror_purge((string)($_COOKIE[session_name()] ?? ''));
            start_session();
            $_SESSION = [];
            session_destroy();
            clear_session_cookie();
            redirect('/');
        }

        if ($request->path === '/register' && in_array($request->method, ['GET', 'POST'], true)) {
            (new AccountRegistrationController())($request);
            return;
        }

        if ($request->path === '/me' && in_array($request->method, ['GET', 'POST'], true)) {
            $user = current_user();
            if (!$user) redirect('/login');
            $tab = (string)($query['tab'] ?? 'overview');
            if ($request->method === 'POST') {
                require_post();
                $action = (string)($post['action'] ?? 'profile');
                if ($action === 'password') {
                    $current = (string)($post['current_password'] ?? '');
                    $new = $post['new_password'] ?? '';
                    $hash = (string)h('SELECT password_hash FROM users WHERE id=?', [$user['id']])->fetchColumn();
                    if (!password_verify($current, $hash) || !is_string($new) || !PasswordPolicy::accepts($new)) fail(400, '当前密码不正确，或新密码长度不符合要求');
                    \LiteBBS\Application\transaction_manager()->run(static function () use ($new, $user): void {
                        h('UPDATE users SET password_hash=? WHERE id=?', [password_hash($new, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT), $user['id']]);
                        h('DELETE FROM sessions WHERE user_id=?', [$user['id']]);
                        audit('account.password.changed', 'user', (int)$user['id']);
                    });
                    login_user((int)$user['id']);
                    redirect('/me?tab=security');
                }
                if ($action === 'profile') {
                    $email = trim((string)($post['email'] ?? ''));
                    $bio = trim((string)($post['bio'] ?? ''));
                    $locale = (string)($post['locale'] ?? 'zh-CN');
                    $displayName = trim((string)($post['display_name'] ?? ''));
                    $currentDisplayName = trim((string)($user['display_name'] ?? ''));
                    if ($displayName !== '' && $displayName !== $currentDisplayName && preg_match('/\A[\pL\pN]{2,10}\z/u', $displayName) !== 1) fail(400, '用户名称需为 2 至 10 个中文、字母或数字，不能包含空格、下划线、短横线或其他符号');
                    $draft = extension_apply_profile_command(new UserProfileDraft($email, $bio, $locale), ['user'=>$user]);
                    $email = $draft->email;
                    $bio = $draft->bio;
                    $locale = $draft->locale;
                    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || text_length($bio) > 500 || !in_array($locale, ['zh-CN', 'en-US'], true)) fail(400, '资料格式无效');
                    $displayNameChanged = $currentDisplayName !== $displayName;
                    try { h('UPDATE users SET display_name=?,email=?,bio=?,locale=? WHERE id=?', [$displayName, $email, $bio, $locale, $user['id']]); }
                    catch (PDOException $error) {
                        if (!DuplicateAccountIdentity::matches($error)) throw $error;
                        fail(409, '该邮箱已被使用');
                    }
                    extension_event_async('user.profile.updated', ['user_id'=>(int)$user['id']]);
                    invalidate_user_cache((int)$user['id']);
                    invalidate('profile-user:'.$user['id']);
                    if ($displayNameChanged) {
                        invalidate('users');
                        $topicIds = array_merge(
                            array_map('intval', h('SELECT id FROM topics WHERE user_id=?', [$user['id']])->fetchAll(PDO::FETCH_COLUMN)),
                            array_map('intval', h('SELECT DISTINCT topic_id FROM posts WHERE user_id=?', [$user['id']])->fetchAll(PDO::FETCH_COLUMN))
                        );
                        $categoryIds = array_map('intval', h('SELECT id FROM categories')->fetchAll(PDO::FETCH_COLUMN));
                        invalidate_content_caches($topicIds, $categoryIds, ['home-feed', 'topics', 'site-stats', 'admin-dashboard']);
                    }
                    redirect('/me?tab=profile');
                }
                if ($action === 'notifications-read') {
                    h('UPDATE notifications SET read_at=UTC_TIMESTAMP(6),coalesce_topic_id=NULL WHERE user_id=? AND read_at IS NULL', [$user['id']]);
                    invalidate_user_cache((int)$user['id']);
                    redirect('/me?tab=notifications');
                }
                if ($action === 'notifications-clear') {
                    h('DELETE FROM notifications WHERE user_id=?', [$user['id']]);
                    invalidate_user_cache((int)$user['id']);
                    redirect('/me?tab=notifications');
                }
                fail(400, '操作无效');
            }
            // current_user() already selected this row (including bio/created_at);
            // avoid a second users roundtrip on every member-center request.
            $pluginTabs = extension_profile_tabs();
            $tabs = MemberNavigation::labels($pluginTabs);
            $activePluginTab = MemberNavigation::find($pluginTabs, $tab);
            if (!isset($tabs[$tab])) fail(404, '会员中心标签不存在');
            $themeViewer = ['id'=>(int)$user['id'],'username'=>(string)$user['username'],'display_name'=>(string)($user['display_name'] ?? ''),'role'=>(string)$user['role'],'points'=>(int)$user['points'],'locale'=>(string)$user['locale'],'created_at'=>(string)$user['created_at']];
            $themeTabs = [];
            $themeOverview = ['unread_notifications'=>0,'unread_messages'=>0,'bookmark_count'=>0,'recent_posts'=>[]];
            $body = MemberNavigation::start($tab, $user, $tabs, $themeTabs);
            $themeMemberContent = theme_extension_member_content($tab, $user);
            if ($themeMemberContent !== null) {
                $body .= $themeMemberContent;
            } elseif ($activePluginTab !== null) {
                $body .= MemberNavigation::renderTab($activePluginTab, 'profile', $user);
            } elseif ($tab === 'profile') $body .= '<h2>个人资料</h2><form class="member-form" method="post"><input type="hidden" name="csrf" value="'.e(csrf()).'"><input type="hidden" name="action" value="profile"><label>用户名称<input name="display_name" maxlength="10" value="'.e((string)($user['display_name'] ?? '')).'"><small>2 至 10 个中文、字母或数字，不能包含空格、下划线、短横线或其他符号；留空时显示登录账号。</small></label><label>登录账号<input value="'.e($user['username']).'" disabled></label><label>邮箱<input type="email" name="email" maxlength="254" value="'.e($user['email']).'" required></label><label>个人介绍<textarea name="bio" maxlength="500" rows="5">'.e($user['bio']).'</textarea></label><label>界面语言<select name="locale"><option value="zh-CN"'.($user['locale'] === 'zh-CN' ? ' selected' : '').'>简体中文</option><option value="en-US"'.($user['locale'] === 'en-US' ? ' selected' : '').'>English</option></select></label>'.extension_slot('member.profile.form.after', ['user'=>$user]).'<button class="primary">保存资料</button></form><form id="avatar-form" class="member-form avatar-form" method="post" action="/avatar/upload" enctype="multipart/form-data"><input type="hidden" name="csrf" value="'.e(csrf()).'"><label>头像<input type="file" name="avatar" accept="image/jpeg,image/png,image/gif,image/webp" required></label><button>上传头像</button></form>';
            elseif ($tab === 'security') $body .= '<h2>修改密码</h2><form class="member-form" method="post"><input type="hidden" name="csrf" value="'.e(csrf()).'"><input type="hidden" name="action" value="password"><label>当前密码<input type="password" name="current_password" autocomplete="current-password" required></label><label>新密码<input type="password" name="new_password" minlength="'.PasswordPolicy::MIN_CHARACTERS.'" maxlength="'.PasswordPolicy::MAX_CHARACTERS.'" autocomplete="new-password" required><small>'.PasswordPolicy::MIN_CHARACTERS.' 至 '.PasswordPolicy::MAX_CHARACTERS.' 个字符。保存后会退出其他设备。</small></label><button class="primary">更新密码</button></form>';
            elseif ($tab === 'notifications') {
                $notificationTabs = extension_notification_tabs();
                $notificationBox = (string)($query['box'] ?? 'all');
                $activeNotificationTab = MemberNavigation::find($notificationTabs, $notificationBox);
                if ($notificationBox !== 'all' && $activeNotificationTab === null) fail(404, '通知标签不存在');
                $body .= '<h2>通知</h2><nav class="member-tabs" aria-label="通知标签"><a href="/me?tab=notifications"'.($notificationBox === 'all' ? ' aria-current="page"' : '').'>全部</a>';
                foreach ($notificationTabs as $entry) $body .= '<a href="/me?tab=notifications&amp;box='.rawurlencode($entry['tab']->id).'"'.($notificationBox === $entry['tab']->id ? ' aria-current="page"' : '').'>'.e($entry['tab']->label).'</a>';
                $body .= '</nav>';
                if ($activeNotificationTab !== null) {
                    $body .= MemberNavigation::renderTab($activeNotificationTab, 'notification', $user);
                } else {
                $rows = NotificationList::recent((int)$user['id']);
                extension_preload('notification.list', ['notifications'=>$rows, 'recipient'=>$user]);
                $body .= '<div class="member-actions"><form method="post"><input type="hidden" name="csrf" value="'.e(csrf()).'"><input type="hidden" name="action" value="notifications-read"><button>全部标记为已读</button></form><form class="member-clear-notifications" method="post"><input type="hidden" name="csrf" value="'.e(csrf()).'"><input type="hidden" name="action" value="notifications-clear"><button>清空通知</button></form></div><div class="member-list">';
                $renderedNotifications = 0;
                foreach ($rows as $row) {
                    $presentation = str_starts_with((string)$row['kind'], 'plugin.') ? extension_notification_presentation($row, $user) : null;
                    if (str_starts_with((string)$row['kind'], 'plugin.') && $presentation === null) continue;
                    $href = $presentation?->href ?? ($row['kind'] === 'message' ? '/messages?to='.rawurlencode($row['username']) : topic_url(['topic_id'=>(int)$row['topic_id']]).'#p'.(int)$row['post_id']);
                    $title = $presentation?->title ?? (user_display_name($row).' '.($row['kind'] === 'message' ? '给你发送了私信' : ($row['kind'] === 'mention' ? '在帖子中提及了你' : '回复了你的主题')));
                    $summary = $presentation?->summary ?? (string)($row['title'] ?? '');
                    $body .= '<a class="member-row" href="'.e($href).'"><span>'.e($title).'</span><span>'.e($summary).'</span><time>'.e(substr((string)$row['created_at'], 0, 16)).'</time></a>';
                    $renderedNotifications++;
                }
                $body .= $renderedNotifications > 0 ? '' : '<p class="empty-state">暂无通知</p>';
                $body .= '</div>';
                }
            } elseif ($tab === 'bookmarks') {
                $rows = h('SELECT t.id,t.title,t.reply_count,t.last_post_at FROM bookmarks b JOIN topics t ON t.id=b.topic_id JOIN categories c ON c.id=t.category_id WHERE b.user_id=? AND t.status="normal" AND c.is_visible=1 ORDER BY b.created_at DESC LIMIT 50', [$user['id']])->fetchAll();
                $body .= '<h2>收藏的主题</h2><div class="member-list">';
                foreach ($rows as $row) $body .= '<a class="member-row" href="'.e(topic_url($row)).'"><strong>'.e($row['title']).'</strong><span>'.(int)$row['reply_count'].' 条回复</span><time>'.e(substr((string)$row['last_post_at'], 0, 16)).'</time></a>';
                $body .= $rows ? '' : '<p class="empty-state">还没有收藏主题</p>';
                $body .= '</div>';
            } elseif ($tab === 'blocks') {
                $rows = h('SELECT u.id,u.username,u.display_name FROM user_blocks b JOIN users u ON u.id=b.blocked_user_id WHERE b.user_id=? ORDER BY b.created_at DESC', [$user['id']])->fetchAll();
                $body .= '<h2>屏蔽用户</h2><div class="member-list">';
                foreach ($rows as $row) $body .= '<div class="member-row"><a href="'.e(user_url((string)$row['username'])).'">'.e(user_display_name($row)).'</a><form method="post" action="/user/'.(int)$row['id'].'/unblock"><input type="hidden" name="csrf" value="'.e(csrf()).'"><button>取消屏蔽</button></form></div>';
                $body .= $rows ? '' : '<p class="empty-state">没有屏蔽用户</p>';
                $body .= '</div>';
            } else {
                $posts = recent_visible_posts((int)$user['id']);
                [$unreadNotifications,$unreadMessages] = unread_counts((int)$user['id']);
                $bookmarks = (int)h('SELECT COUNT(*) FROM bookmarks WHERE user_id=?', [$user['id']])->fetchColumn();
                $body .= '<div class="member-stats"><a href="/me?tab=notifications"><strong>'.$unreadNotifications.'</strong><span>未读通知</span></a><a href="/me?tab=bookmarks"><strong>'.$bookmarks.'</strong><span>收藏主题</span></a><a href="/messages"><strong>'.$unreadMessages.'</strong><span>未读私信</span></a></div><h2>最近发帖</h2><div class="member-list">';
                $recent = [];
                foreach ($posts as $post) {
                    $topic = ['id'=>(int)$post['topic_id'], 'title'=>(string)$post['title'], 'href'=>topic_url(['topic_id'=>(int)$post['topic_id']])];
                    $excerpt = text_slice((string)$post['body_markdown'], 0, 100);
                    $edit = post_edit_url((int)$post['id']);
                    $recent[] = ['topic'=>$topic, 'excerpt'=>$excerpt, 'created_at'=>(string)$post['created_at'], 'edit_href'=>$edit];
                    $body .= '<article class="member-row"><a href="'.e($topic['href']).'">'.e($topic['title']).'</a><span>'.e($excerpt).'</span><a href="'.e($edit).'">编辑</a></article>';
                }
                if ($tab === 'overview') $themeOverview = ['unread_notifications'=>$unreadNotifications,'unread_messages'=>$unreadMessages,'bookmark_count'=>$bookmarks,'recent_posts'=>$recent];
                $body .= $posts ? '' : '<p class="empty-state">还没有发布内容</p>';
                $body .= '</div>';
            }
            $coreBody = $body.'</div></section>';
            $body = theme_render_page('member', ['viewer'=>$themeViewer, 'tabs'=>$themeTabs, 'active_tab'=>['id'=>$tab,'label'=>(string)$tabs[$tab]], 'overview'=>$themeOverview, 'content'=>ThemeTrustedHtml::fromCore($coreBody)], static fn(array $view): string => $coreBody);
            page_with_user_mirror('会员中心', $body, '轻量、开放的社区讨论', false, ['users'], 'member');
            return;
        }

        if (preg_match('~^/u/([^/]+)(?:/tab-([a-z][a-z0-9_-]{0,63})-([2-9]|[1-9][0-9]+))?$~', $request->path, $match) && $request->method === 'GET') {
            $name = rawurldecode($match[1]);
            $profile = h('SELECT id,username,display_name,points,bio,avatar_path,created_at FROM users WHERE username=? AND status="active"', [$name])->fetch();
            if (!$profile) fail(404, '用户不存在');
            $viewer = current_user();
            extension_authorize('profile.view', ['actor'=>$viewer, 'profile'=>$profile]);
            if (array_diff(array_keys($query), ['tab'])) fail(400, '公开资料标签分页参数无效');
            $profileTab = (string)($match[2] ?? $query['tab'] ?? 'posts');
            $profilePageNumber = isset($match[3]) ? (int)$match[3] : 1;
            if (isset($match[3]) && $query) fail(400, '公开资料标签分页参数无效');
            $profileTabs = extension_public_profile_tabs($profile, $viewer);
            $activeProfileTab = MemberNavigation::find($profileTabs, $profileTab);
            if ($profileTab !== 'posts' && $activeProfileTab === null) fail(404, '公开资料标签不存在');
            $posts = [];
            $profilePage = null;
            if ($activeProfileTab === null) {
                $posts = recent_visible_posts((int)$profile['id']);
            } else {
                $profilePage = extension_public_profile_page($activeProfileTab, new PublicProfilePageRequest($profile, $viewer, $profilePageNumber, LITEBBS_EXTENSION_PROFILE_PAGE_SIZE));
            }
            $avatarUrl = extension_avatar_url($profile);
            $profileName = user_display_name($profile);
            $avatar = $avatarUrl !== null ? '<img src="'.e($avatarUrl).'" alt="">' : e(text_slice($profileName, 0, 1));
            $body = '<section class="member-center"><header class="member-hero"><span class="member-avatar">'.$avatar.'</span><div><h1>'.e($profileName).'</h1><p>积分 '.(int)$profile['points'].' · 加入于 '.e(substr((string)$profile['created_at'], 0, 10)).'</p></div></header>'.extension_slot('profile.header.after', ['profile'=>$profile, 'viewer'=>$viewer]).'<p class="public-bio">'.nl2br(e((string)$profile['bio'])).'</p>';
            if ($viewer && (int)$viewer['id'] !== (int)$profile['id']) $body .= '<div class="topic-actions"><a href="/messages?to='.rawurlencode($profile['username']).'">发送私信</a><form method="post" action="/user/'.(int)$profile['id'].'/block"><input type="hidden" name="csrf" value="'.e(csrf()).'"><button>屏蔽用户</button></form><details class="report-control"><summary>举报用户</summary><form method="post" action="/report"><input type="hidden" name="csrf" value="'.e(csrf()).'"><input type="hidden" name="target_type" value="user"><input type="hidden" name="target_id" value="'.(int)$profile['id'].'"><textarea name="reason" minlength="5" maxlength="1000" placeholder="请填写举报原因" required></textarea><button>提交举报</button></form></details></div>';
            $tabModels = [['id'=>'posts','label'=>'最近发布','active'=>$profileTab === 'posts']];
            if ($profileTabs) {
                $body .= '<nav class="member-tabs" aria-label="公开资料标签"><a href="/u/'.rawurlencode($profile['username']).'"'.($profileTab === 'posts' ? ' aria-current="page"' : '').'>最近发布</a>';
                foreach ($profileTabs as $entry) {
                    $item = $entry['tab'];
                    $active = $profileTab === $item->id;
                    $tabModels[] = ['id'=>$item->id,'label'=>$item->label,'active'=>$active];
                    $body .= '<a href="/u/'.rawurlencode($profile['username']).'?tab='.rawurlencode($item->id).'"'.($active ? ' aria-current="page"' : '').'>'.e($item->label).'</a>';
                }
                $body .= '</nav>';
            }
            if ($activeProfileTab !== null) {
                $content = extension_item_callback($activeProfileTab['plugin'], 'public profile tab renderer', $activeProfileTab['tab']->renderer, [['profile'=>$profile, 'viewer'=>$viewer, 'tab'=>$profileTab, 'page'=>$profilePage], new PluginPreloadContext($activeProfileTab['plugin'], 'public-profile-tab', ['profile'=>$profile, 'viewer'=>$viewer])]);
                if ($content === null) $content = '';
                if (!is_string($content) || strlen($content) > 1048576) throw new RuntimeException('Public profile tab returned invalid output.');
                $body .= $content;
                if ($profilePage instanceof PublicProfilePage && $profilePage->hasMore()) $body .= '<nav class="pagination"><a class="pagination-next" href="/u/'.rawurlencode($profile['username']).'/tab-'.rawurlencode($profileTab).'-'.($profilePageNumber + 1).'">加载更多</a></nav>';
            } else {
                $body .= '<h2>最近发布</h2>';
                foreach ($posts as $post) $body .= '<article class="member-post"><a href="/t/'.(int)$post['topic_id'].'">'.e($post['title']).'</a><p>'.e(text_slice($post['body_markdown'], 0, 180)).'</p></article>';
            }
            $coreBody = $body.extension_slot('profile.content.after', ['profile'=>$profile, 'viewer'=>$viewer]).'</section>';
            $body = theme_render_page('profile', ['profile'=>$profile, 'viewer'=>$viewer, 'tabs'=>$tabModels, 'active_tab'=>$activeProfileTab === null ? null : ['id'=>$activeProfileTab['tab']->id,'label'=>$activeProfileTab['tab']->label], 'posts'=>$posts, 'content'=>ThemeTrustedHtml::fromCore($coreBody)], static fn(array $view): string => $coreBody);
            if ($activeProfileTab === null) {
                $profileMirrorTheme = (string)(load_config()['theme'] ?? 'default');
                page_with_user_mirror($profileName, $body, '轻量、开放的社区讨论', false, ['topics', 'categories', 'profile-user:'.$profile['id'], 'page-shell', 'settings', 'theme-settings:'.$profileMirrorTheme, 'plugins', 'extension-read-pages'], 'profile');
            } else {
                // Plugin-rendered profile tabs are never mirrored: their content can
                // change without a core cache generation.
                page($profileName, $body, '轻量、开放的社区讨论', false);
            }
            return;
        }

        if ($request->path === '/search' && $request->method === 'GET') {
            $term = trim((string)($query['q'] ?? ''));
            if (text_length($term) > 60) fail(400, '搜索词不能超过 60 个字符');
            $body = '<form class="search"><label>搜索主题标题<input name="q" maxlength="60" value="'.e($term).'"></label><button>搜索</button></form>';
            $searchResults = [];
            $fuzzy = false;
            $viewer = current_user();
            if ($term !== '') {
                if (text_length($term) < 3) $body .= '<p>请输入至少三个字符。</p>';
                else {
                    limit_action('search', 10, 300, $viewer ? 'user:'.$viewer['id'] : 'ip:'.($request->server['REMOTE_ADDR'] ?? ''));
                    $rows = null;
                    $provider = search_provider();
                    if ($provider !== null) {
                        try {
                            // Fuzzy search: Meilisearch handles typos, prefixes and CJK
                            // segmentation; ids are hydrated below to keep relevance order.
                            $rows = search_topic_rows_by_ids($provider->search($term, 50));
                            $fuzzy = true;
                        } catch (Throwable $error) {
                            search_log_error($error);
                        }
                    }
                    if ($rows === null) {
                        $ascii = preg_match('/^[\x00-\x7F]+$/', $term) === 1;
                        $fulltext = $ascii && database_driver() !== 'sqlite';
                        $mysql = database_driver() === 'mysql';
                        // Dense terms need a different MySQL plan: walking
                        // ix_topics_activity (status,is_pinned,last_post_at) in recency
                        // order lets LIMIT 50 stop after a few hundred rows, while a
                        // title range has to sort every match (perf%: 0.2-0.35s on 100k
                        // topics). Sampling the newest 500 titles costs ~1ms and keeps
                        // rare terms on the 0.5ms ix_topics_search_prefix range.
                        $dense = static function (string $predicate, string $arg) use ($mysql): bool {
                            static $seen = [];
                            $key = $predicate."\0".$arg;
                            if (!isset($seen[$key])) {
                                $seen[$key] = $mysql && (int)h('SELECT COUNT(*) FROM (SELECT t.title FROM topics t FORCE INDEX (ix_topics_activity) WHERE t.status="normal" ORDER BY t.is_pinned DESC,t.last_post_at DESC LIMIT 500) x WHERE '.$predicate, [$arg])->fetchColumn() >= 25;
                            }
                            return $seen[$key];
                        };
                        $searchRows = static function (string $match, string $arg, ?string $sampleMatch = null, ?string $sampleArg = null) use ($dense): array {
                            if ($sampleMatch !== null && $dense($sampleMatch, $sampleArg ?? $arg)) {
                                return h('SELECT t.id,t.title,t.reply_count,t.last_post_at,c.id category_id,c.title category,u.username FROM (SELECT t.id,t.category_id,t.user_id,t.reply_count,t.title,t.last_post_at,t.is_pinned FROM topics t FORCE INDEX (ix_topics_activity) WHERE t.status="normal" AND '.$match.' ORDER BY t.is_pinned DESC,t.last_post_at DESC LIMIT 50) t JOIN categories c ON c.id=t.category_id JOIN users u ON u.id=t.user_id WHERE c.is_visible=1 ORDER BY t.last_post_at DESC LIMIT 50', [$arg])->fetchAll();
                            }
                            return h('SELECT t.id,t.title,t.reply_count,t.last_post_at,c.id category_id,c.title category,u.username FROM topics t JOIN categories c ON c.id=t.category_id JOIN users u ON u.id=t.user_id WHERE t.status="normal" AND c.is_visible=1 AND '.$match.' ORDER BY t.last_post_at DESC LIMIT 50', [$arg])->fetchAll();
                        };
                        $like = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
                        $loadRows = static function () use ($term, $like, $ascii, $fulltext, $searchRows): array {
                            // Prefix first: ix_topics_search_prefix(status,title) answers
                            // "perf%" with an index range even on 100k+ titles.
                            $rows = $searchRows("t.title LIKE ? ESCAPE '!'", $like.'%', "x.title LIKE ? ESCAPE '!'");
                            if ($fulltext && $rows === []) $rows = $searchRows('MATCH(t.title) AGAINST (? IN NATURAL LANGUAGE MODE)', $term);
                            // Latin typos run before the substring scan: a one-character
                            // edit still leaves a true prefix after deleting the wrong
                            // character (BBB -> BB, SZS -> SS). Those prefixes stay
                            // index-backed, and candidates are verified by edit distance
                            // so BBQ cannot come back for BBB.
                            if ($rows === [] && $ascii && preg_match('/^[A-Za-z0-9]{3,}$/', $term) === 1) {
                                $wanted = strtolower($term);
                                $seen = [];
                                $variants = [];
                                for ($i = 0, $n = min(16, strlen($term)); $i < $n; $i++) {
                                    $variant = substr($term, 0, $i).substr($term, $i + 1);
                                    if (strlen($variant) >= 2) $variants[$variant] = true;
                                }
                                $examined = 0;
                                foreach (array_keys($variants) as $variant) {
                                    foreach ($searchRows("t.title LIKE ? ESCAPE '!'", $variant.'%', "x.title LIKE ? ESCAPE '!'") as $candidate) {
                                        if (++$examined > 300) break 2;
                                        $id = (int)$candidate['id'];
                                        if (isset($seen[$id])) continue;
                                        if (preg_match('/^[A-Za-z0-9]+/', (string)$candidate['title'], $word) !== 1) continue;
                                        if (levenshtein($wanted, strtolower($word[0])) > 1) continue;
                                        $seen[$id] = true;
                                        $rows[] = $candidate;
                                    }
                                    if (count($rows) >= 50) break;
                                }
                            }
                            // Substring still covers CJK and SQLite partial matches. On
                            // MySQL, Latin terms already got whole-word matching from
                            // FULLTEXT, so skipping the full LIKE scan there avoids the
                            // ~200ms zero-result scan on a 100k-topic table.
                            if ($rows === [] && (!$fulltext || !$ascii)) $rows = $searchRows("t.title LIKE ? ESCAPE '!'", '%'.$like.'%');
                            return $rows;
                        };
                        $hasCategoryPolicy = extension_candidate_plugins('policies', 'category.view') !== [];
                        if ($hasCategoryPolicy) {
                            $rows = $loadRows();
                        } else {
                            $versions = cache_versions(['topics', 'categories']);
                            $rows = cached('search:v7:'.hash('sha256', ($fulltext ? 'fulltext:' : 'prefix:').$term).':'.(int)$versions['topics'].':'.(int)$versions['categories'], 30, $loadRows);
                        }
                    }
                    $visibleRows = [];
                    foreach ($rows as $row) {
                        $category = ['id'=>(int)$row['category_id'],'title'=>(string)$row['category']];
                        if (!extension_permits('category.view', ['actor'=>$viewer,'category'=>$category])) continue;
                        $visibleRows[] = $row;
                        $searchResults[] = ['source'=>'core','title'=>(string)$row['title'],'excerpt'=>'','href'=>'/t/'.(int)$row['id'],'category'=>$category];
                        $body .= '<article class="topic"><a href="/c/'.(int)$row['category_id'].'">'.e($row['category']).'</a><h2><a href="/t/'.(int)$row['id'].'">'.e($row['title']).'</a></h2></article>';
                    }
                    foreach (extension_search($term, max(1, 50 - count($visibleRows))) as $result) {
                        $searchResults[] = ['source'=>(string)$result['plugin'],'title'=>(string)$result['title'],'excerpt'=>(string)($result['excerpt'] ?? ''),'href'=>(string)$result['url'],'category'=>null];
                        $body .= '<article class="topic extension-search-result"><span>'.e((string)$result['plugin']).'</span><h2><a href="'.e((string)$result['url']).'">'.e((string)$result['title']).'</a></h2><p>'.e((string)($result['excerpt'] ?? '')).'</p></article>';
                    }
                    if (!$searchResults) $body .= '<p>没有找到匹配的主题。</p>';
                }
            }
            $coreBody = $body;
            $body = theme_render_page('search', ['viewer'=>$viewer, 'search'=>['term'=>$term,'submitted'=>$term !== ''], 'results'=>$searchResults, 'content'=>ThemeTrustedHtml::fromCore($coreBody)], static fn(array $view): string => $coreBody);
            $searchDescription = $fuzzy ? '支持模糊搜索：错字容错、前缀与中文分词匹配；仅检索公开主题标题。' : '仅搜索公开主题标题；英文标题支持共享前缀的 1 个字符容错，MySQL 下另含分词检索。';
            if (extension_candidate_plugins('search', 'search') === [] && !extension_dynamic_read_page('search')) {
                $searchMirrorTheme = (string)(load_config()['theme'] ?? 'default');
                page_with_user_mirror('搜索讨论', $body, $searchDescription, false, ['topics', 'categories', 'plugins', 'page-shell', 'settings', 'theme-settings:'.$searchMirrorTheme, 'extension-read-pages'], 'search');
            } else {
                // A plugin search provider or view transform can change without a core
                // generation bump, so leave its results live.
                page('搜索讨论', $body, $searchDescription);
            }
        }
    }

    public static function messages(\LiteBBS\Framework\Request $request): void
    {

        $path = $request->path;
        $method = $request->method;
        $query = $request->query;
        $post = $request->post;
        if ($path !== '/messages' || !in_array($method, ['GET', 'POST'], true)) return;

        $user = current_user();
        if (!$user) redirect('/login');
        $viewerId = (int)$user['id'];
        $recipientName = trim((string)($query['to'] ?? $post['to'] ?? ''));

        if ($method === 'POST') {
            require_post();
            $action = (string)($post['action'] ?? 'send');
            if ($action === 'mark_read') {
                if ($recipientName === '' || text_length($recipientName) > 32) fail(400, '私信会话无效');
                $recipient = h('SELECT id,username FROM users WHERE username=? AND status="active"', [$recipientName])->fetch();
                if (!$recipient || (int)$recipient['id'] === $viewerId) fail(404, '用户不存在');
                h('UPDATE private_messages SET read_at=UTC_TIMESTAMP(6) WHERE sender_id=? AND recipient_id=? AND read_at IS NULL', [(int)$recipient['id'], $viewerId]);
                invalidate_user_cache($viewerId);
                redirect('/messages?to='.rawurlencode((string)$recipient['username']));
            }
            if ($action !== 'send') fail(400, '私信操作无效');
            $body = trim((string)($post['body'] ?? ''));
            if ($recipientName === '' || text_length($recipientName) > 32 || text_length($body) < 1 || text_length($body) > 100) fail(400, '私信内容无效');
            limit_action('message-send', 10, 300, 'user:'.$viewerId);
            $recipient = h('SELECT id,username FROM users WHERE username=? AND status="active"', [$recipientName])->fetch();
            if (!$recipient) fail(404, '收件人不存在');
            $recipientId = (int)$recipient['id'];
            $service = new \LiteBBS\Application\PrivateMessageService(\LiteBBS\Application\transaction_manager(), \LiteBBS\Application\audit_logger());
            $service->send($viewerId, $recipientId, $body);
            redirect('/messages?to='.rawurlencode((string)$recipient['username']));
        }

        $messages = [];
        $conversations = [];
        if ($recipientName !== '') {
            $recipient = h('SELECT id,username,display_name FROM users WHERE username=? AND status="active"', [$recipientName])->fetch();
            if (!$recipient) fail(404, '用户不存在');
            $recipientId = (int)$recipient['id'];
            if ($recipientId === $viewerId) fail(400, '不能查看与自己的私信');
            $recipientDisplayName = user_display_name($recipient);
            $rows = array_reverse(PrivateMessageList::recent($viewerId, $recipientId));
            $conversation = PrivateMessageList::participant($recipient['username'], $recipientDisplayName);
            $body = member_center_start('messages', $user).'<a class="messages-back" href="/messages">返回私信列表</a><h2>与 '.e($recipientDisplayName).' 的私信</h2><div class="message-thread">';
            foreach ($rows as $message) {
                $sent = (int)$message['sender_id'] === $viewerId;
                $name = (string)$message['sender_name'];
                $messages[] = ['id'=>(int)$message['message_id'], 'sender'=>['username'=>$name,'display_name'=>(string)($message['sender_display_name'] ?? ''),'profile_href'=>'/u/'.rawurlencode($name)],
                    'body'=>(string)$message['body'], 'created_at'=>(string)$message['created_at'], 'sent_by_viewer'=>$sent];
                $body .= '<article class="message'.($sent ? ' message-sent' : '').'"><strong>'.e(user_display_name($message, 'sender_name', 'sender_display_name')).'</strong><p>'.nl2br(e($message['body'])).'</p><time>'.e(substr((string)$message['created_at'], 0, 16)).'</time></article>';
            }
            if (!$messages) $body .= '<p class="empty-state">还没有私信，发一条消息开始对话。</p>';
            $body .= '</div><form method="post" action="/messages"><input type="hidden" name="csrf" value="'.e(csrf()).'"><input type="hidden" name="action" value="mark_read"><input type="hidden" name="to" value="'.e($recipient['username']).'"><button type="submit">标记会话已读</button></form><form class="message-compose member-form" method="post"><input type="hidden" name="csrf" value="'.e(csrf()).'"><input type="hidden" name="action" value="send"><input type="hidden" name="to" value="'.e($recipient['username']).'"><label>发送给 '.e($recipientDisplayName).'<textarea name="body" maxlength="100" rows="4" required></textarea><small>最多 100 字</small></label><button class="primary">发送私信</button></form></div></section>';
        } else {
            $conversation = null;
            $body = member_center_start('messages', $user).'<h2>私信</h2><div class="member-list">';
            foreach (PrivateMessageList::recent($viewerId) as $message) {
                $sent = (int)$message['sender_id'] === $viewerId;
                $otherId = (int)$message[$sent ? 'recipient_id' : 'sender_id'];
                if (isset($conversations[$otherId])) continue;
                $name = (string)$message[$sent ? 'recipient_name' : 'sender_name'];
                $displayName = user_display_name($message, $sent ? 'recipient_name' : 'sender_name', $sent ? 'recipient_display_name' : 'sender_display_name');
                $unread = (int)$message['recipient_id'] === $viewerId && $message['read_at'] === null;
                $item = PrivateMessageList::participant($name, $displayName) + ['preview'=>text_slice((string)$message['body'], 0, 100), 'updated_at'=>(string)$message['created_at'], 'unread'=>$unread];
                $conversations[$otherId] = $item;
                $body .= '<a class="member-row" href="'.$item['href'].'"><span><strong>'.e($displayName).'</strong>'.($unread ? ' <b class="message-unread">未读</b>' : '').'</span><span>'.e($item['preview']).'</span><time>'.e(substr($item['updated_at'], 0, 16)).'</time></a>';
            }
            if (!$conversations) $body .= '<p class="empty-state">暂无私信。可在用户主页选择“发送私信”。</p>';
            $body .= '</div></div></section>';
        }
        $body = theme_render_page('messages', [
            'viewer'=>['id'=>$viewerId,'username'=>(string)$user['username'],'display_name'=>(string)($user['display_name'] ?? '')], 'mode'=>$conversation === null ? 'inbox' : 'thread',
            'conversation'=>$conversation, 'conversations'=>array_values($conversations), 'messages'=>$messages,
            'content'=>ThemeTrustedHtml::fromCore($body),
        ], static fn(array $view): string => $body);
        page_with_user_mirror('私信', $body, '轻量、开放的社区讨论', false, ['users'], 'messages');
    }
}
