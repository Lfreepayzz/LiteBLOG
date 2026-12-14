<?php
declare(strict_types=1);

final class LiteBBSDiscussionController
{
    public static function read(\LiteBBS\Framework\Request $request): void
    {

        if ($request->method !== 'GET') return;
        $path = $request->path;
        $query = $request->query;
        $cookies = $request->cookies;
        if (!preg_match('~^/(?:(t|c)/(\d+)|(topic|category)-(\d+)(?:-(\d+))?)$~', $path, $match)) return;
        $numbered = $match[1] === '';
        $topicRoute = $numbered ? $match[3] === 'topic' : $match[1] === 't';
        $id = (int)($numbered ? $match[4] : $match[2]);
        $numericPage = (int)($match[5] ?? 1);
        $first = ($topicRoute ? '/t/' : '/c/').$id;
        if (!$numbered && $path !== $first) redirect($first, 301);
        if ($numbered) {
            $kind = $topicRoute ? 'topic' : 'category';
            if ($numericPage <= 1) {
                if (\LiteBBS\Application\Permalink::isDefault($kind)) redirect($first, 301);
                $sql = $topicRoute
                    ? 'SELECT t.id,t.slug,t.created_at,t.category_id,c.slug category_slug,u.username FROM topics t JOIN categories c ON c.id=t.category_id JOIN users u ON u.id=t.user_id WHERE t.id=?'
                    : 'SELECT id,slug FROM categories WHERE id=?';
                $row = h($sql, [$id])->fetch();
                redirect($row ? ($topicRoute ? topic_url($row) : category_url($row)) : $first, 301);
            }
            $canonical = '/'.$kind.'-'.$id.'-'.$numericPage;
            if ($path !== $canonical) redirect($canonical, 301);
        }
        if ($topicRoute) {
            $config = load_config();
            $theme = (string)($config['theme'] ?? 'default');
            $pageSize = theme_page_size($theme, 'topic');
            // Cursor links carry the keyset boundary (post id) plus the display page;
            // numbered paths remain as the compatibility surface.
            $cursorToken = $query['after'] ?? null;
            $displayPage = $numericPage;
            $afterId = 0;
            $topicItemCount = null;
            if ($cursorToken !== null) {
                if (!is_string($cursorToken) || array_diff(array_keys($query), ['after', 'page']) !== [] || $numbered) fail(400, '分页参数无效');
                $cursorAfterId = filter_var($cursorToken, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
                if ($cursorAfterId === false) fail(400, '分页游标无效');
                $afterId = (int)$cursorAfterId;
                $displayPage = min(1000000, max(2, (int)($query['page'] ?? 2)));
            } elseif ($numericPage > 1) {
                $replyCount = h('SELECT reply_count FROM topics WHERE id=? AND status="normal"', [$id])->fetchColumn();
                if ($replyCount !== false) {
                    $topicItemCount = (int)$replyCount + 1;
                    if ($numericPage > \LiteBBS\Application\NumericPageCursor::pageCount($topicItemCount, $pageSize)) fail(404, '页面不存在');
                }
                $afterId = \LiteBBS\Application\NumericPageCursor::topicAfter($id, $numericPage, $pageSize, $topicItemCount);
                if ($afterId === 0) fail(404, '页面不存在');
            }
            $topicViewer = empty($cookies[session_name()]) ? null : current_user();
            $anonymous = $topicViewer === null;
            // Numbered topic paths (/topic-N-M) are canonical URLs, so they cache like
            // page 1; only cursor views (?after=) and sessions bypass the shared cache.
            $cachePage = $anonymous && empty($cookies[session_name()]) && ($afterId === 0 || $numbered) && theme_effective_package($theme) !== null && !extension_dynamic_read_page('topic');
            // Signed-in readers cannot use the shared page cache, so skip the version
            // reads and asset-signature hashing that only the cache key needs.
            $pageCacheKey = '';
            if ($cachePage) {
                $versions = cache_versions(['topic:'.$id,'extension-read-pages','categories','plugins','theme-settings:'.$theme,'page-shell','settings','permalink']);
                $pageCacheKey = 'topic-page:v9:'.$pageSize.':'.$id.':'.$afterId.':'.hash('sha256', public_host_scope()."\0".request_raw_path()).':'.page_shell_signature($config, $theme, $versions).':'.(int)$versions['topic:'.$id].':'.(int)$versions['categories'].':'.(int)$versions['extension-read-pages'].':'.(int)$versions['plugins'].':'.(int)$versions['theme-settings:'.$theme];
            } else {
                page_cache_bypass($anonymous && empty($cookies[session_name()]) ? 'request' : 'session');
            }
            if ($cachePage && ($cachedPage = page_cache_read($pageCacheKey, 120, true, page_cache_stale_seconds())) !== null) {
                $html = (string)($cachedPage[0] ?? '');
                if (page_cache_respond($html, $versions, 'HIT', is_string($cachedPage[1] ?? null) ? $cachedPage[1] : null)) echo $html;
                return;
            }

            // Logged-in readers get the bookmark/subscription flags in the same row
            // as the topic, avoiding a dedicated preferences query per view.
            $viewerFlags = '';
            $topicArgs = [];
            if ($topicViewer !== null) {
                $viewerFlags = ',EXISTS(SELECT 1 FROM bookmarks vb WHERE vb.user_id=? AND vb.topic_id=t.id) AS viewer_bookmarked,EXISTS(SELECT 1 FROM topic_subscriptions vs WHERE vs.user_id=? AND vs.topic_id=t.id) AS viewer_subscribed';
                $topicArgs[] = (int)$topicViewer['id'];
                $topicArgs[] = (int)$topicViewer['id'];
            }
            $topicArgs[] = $id;
            $topic = h('SELECT t.*,c.id category_id,c.title category,c.slug category_slug,u.username,(SELECT MIN(p.id) FROM posts p WHERE p.topic_id=t.id AND p.status="normal") original_post_id'.$viewerFlags.' FROM topics t JOIN categories c ON c.id=t.category_id JOIN users u ON u.id=t.user_id WHERE t.id=? AND t.status="normal" AND c.is_visible=1', $topicArgs)->fetch();
            if (!$topic) fail(404, '主题不存在');
            if (!extension_permits('category.view', ['actor'=>$topicViewer, 'category'=>['id'=>(int)$topic['category_id'], 'title'=>(string)$topic['category']]]) || !extension_permits('topic.view', ['actor'=>$topicViewer, 'topic'=>$topic])) fail(404, '主题不存在');

            $afterFloor = 0;
            if ($afterId > 0) {
                $cursorPost = h('SELECT id FROM posts WHERE id=? AND topic_id=? AND status="normal"', [$afterId, $id])->fetchColumn();
                if (!$cursorPost) fail(404, '页面不存在');
                $afterFloor = ($displayPage - 1) * $pageSize;
            }
            $user = $topicViewer;
            $originalId = (int)$topic['original_post_id'];
            // Providers return candidate IDs with one lookahead. Core hydrates only visible posts.
            $readContext = new ReadSelection('topic', $pageSize + 1, $id, [
                'after_id'=>$afterId, 'after_floor'=>$afterFloor, 'original_post_id'=>$originalId,
            ], isset($user['id']) ? (int)$user['id'] : null);
            $selection = $displayPage > 1 ? null : extension_select_ids($readContext);
            // Read pages render the stored HTML. Markdown is only needed by write paths;
            // selecting a MEDIUMTEXT column for every post made any enabled plugin costly.
            $fields = 'p.id,p.user_id,p.body_html,p.created_at,u.username';
            $where = 'p.topic_id=? AND p.status="normal"';
            $args = [$id];
            if ($afterId > 0) {
                $where .= ' AND p.id>?';
                $args[] = $afterId;
            }
            if ($selection !== null) {
                if ($afterId === 0 && $originalId > 0 && !in_array($originalId, $selection, true)) $selection[] = $originalId;
                if ($selection) {
                    $where .= ' AND p.id IN ('.implode(',', array_fill(0, count($selection), '?')).')';
                    array_push($args, ...$selection);
                    $fields .= ',(SELECT COUNT(*) FROM posts visible WHERE visible.topic_id=p.topic_id AND visible.status="normal" AND visible.id<=p.id) AS reply_floor';
                }
            }
            // STRAIGHT_JOIN pins the page-first posts range; otherwise a small users
            // table makes MariaDB scan every post of the topic to join back to users
            // (measured 4.9ms vs 0.2ms on an 800-reply thread).
            $rows = $selection === [] ? [] : h('SELECT '.$fields.' FROM posts p STRAIGHT_JOIN users u ON u.id=p.user_id WHERE '.$where.' ORDER BY p.id LIMIT '.($pageSize+1), $args)->fetchAll();
            $hasMore = count($rows) > $pageSize;
            if ($hasMore) array_pop($rows);
            $lastRow = $hasMore ? end($rows) : null;
            $nextAfter = (int)($lastRow['id'] ?? 0);
            $rows = extension_transform_rows($readContext, $rows, $originalId);
                $replyView = ['posts'=>$rows, 'topic'=>$topic, 'viewer'=>$user];
                extension_preload('topic.replies', $replyView);
                extension_preload('post.after-body', $replyView);
                extension_preload('post.after', $replyView);
                $viewerState = topic_page_viewer_state($rows, $id, $user, $user === null ? null : [
                    'bookmarked' => !empty($topic['viewer_bookmarked']),
                    'subscribed' => !empty($topic['viewer_subscribed']),
                ]);
                foreach ($rows as &$post) {
                    if (empty($viewerState['blocked'][(int)$post['user_id']])) continue;
                    $post['body_html'] = '<p class="blocked-post">你已屏蔽该用户的内容。</p>';
                    if (isset($post['body_markdown'])) $post['body_markdown'] = '';
                }
                unset($post);
                $createdAt = (string)$topic['created_at'];
                $lastPostAt = (string)$topic['last_post_at'];
                $canEditTopic = !empty($topic['original_post_id']) && $user && ((int)$user['id'] === (int)$topic['user_id'] || $user['role'] === 'admin');
                $bookmarked=$viewerState['bookmarked'];
                $subscribed=$viewerState['subscribed'];
                 $threadView=['topic'=>$topic,'posts'=>$rows,'viewer'=>$user,'after_id'=>$afterId];
                $body = '<header class="topic-page-heading" data-topic-id="'.(int)$topic['id'].'"><div class="topic-heading-topline"><a class="topic-category" href="'
                    .e(category_url(['id'=>(int)$topic['category_id'], 'slug'=>(string)($topic['category_slug'] ?? '')])).'">'.e($topic['category']).'</a>'
                    .'<span class="topic-state'.(!empty($topic['is_locked']) ? ' is-locked' : '').'">'.(!empty($topic['is_locked']) ? '已锁定' : '开放讨论').'</span></div>'
                    .'<div class="topic-title-row"><h1>'.e($topic['title']).'</h1>'.($canEditTopic ? '<a class="post-edit" href="'.e(post_edit_url((int)$topic['original_post_id'])).'">编辑</a>' : '').'</div>'
                    .'<div class="topic-page-meta"><span class="topic-owner-avatar" aria-hidden="true">'.e(text_slice($topic['username'], 0, 1)).'</span><a href="'.e(user_url((string)$topic['username'])).'">'.e($topic['username']).'</a>'
                    .'<time class="aurora-time-ready" datetime="'.e(str_replace(' ', 'T', substr($createdAt, 0, 19))).'" title="发布于 '.e(substr($createdAt, 0, 16)).'">'.e(relative_time_label($createdAt)).'</time>'
                    .'<span class="topic-views" aria-label="'.(int)$topic['view_count'].' 次浏览"><i aria-hidden="true"></i>'.(int)$topic['view_count'].'</span><span class="topic-meta-count">'.(int)$topic['reply_count'].' 条回复</span>'
                    .($topic['reply_count'] ? '<time class="aurora-time-ready" datetime="'.e(str_replace(' ', 'T', substr($lastPostAt, 0, 19))).'" title="最近更新 '.e(substr($lastPostAt, 0, 16)).'">最近更新 '.e(relative_time_label($lastPostAt)).'</time>' : '')
                    .'</div>'.extension_slot('topic.header.after', ['topic'=>$topic, 'viewer'=>$user])
                    .($user ? '<div class="topic-actions"><form method="post" action="/topic/'.$id.'/bookmark"><input type="hidden" name="csrf" value="'.e(csrf()).'"><button>'.($bookmarked ? '取消收藏' : '收藏主题').'</button></form>'
                        .'<form method="post" action="/topic/'.$id.'/subscribe"><input type="hidden" name="csrf" value="'.e(csrf()).'"><button>'.($subscribed ? '取消订阅' : '订阅回复').'</button></form>'
                        .'<details class="report-control"><summary>举报主题</summary><form method="post" action="/report"><input type="hidden" name="csrf" value="'.e(csrf()).'"><input type="hidden" name="target_type" value="topic"><input type="hidden" name="target_id" value="'.$id.'"><textarea name="reason" minlength="5" maxlength="1000" placeholder="请填写举报原因" required></textarea><button>提交举报</button></form></details></div>' : '')
                    .'</header><section class="topic-thread" id="replies">';
                 $body = extension_slot('topic.thread.before', $threadView).$body;
                 $body .= extension_slot('topic.actions.after', ['topic'=>$topic, 'viewer'=>$user]);
                $filterPostRows = extension_candidate_plugins('filter', 'post.row') !== [];
                $showReplyHeading = $afterFloor < 2;
                foreach ($rows as $index => $post) {
                    $floor = (int)($post['reply_floor'] ?? ($afterFloor + $index + 1));
                    $kind = $floor === 1 ? 'post-original' : 'post-reply';
                    if ($floor > 1 && $showReplyHeading) {
                        $body .= '<h2 class="replies-heading">回复 <span>'.(int)$topic['reply_count'].'</span></h2>';
                        $showReplyHeading = false;
                    }
                    $postCreatedAt = (string)$post['created_at'];
                    $canEditPost = $user && ((int)$user['id'] === (int)$post['user_id'] || $user['role'] === 'admin');
                    $liked=!empty($viewerState['liked'][(int)$post['id']]);
                    $postView = new PostView($post, $topic, $user, $floor, $floor === 1);
                    $postDraft = extension_decorate_post($postView);
                    $post['body_html'] = $postDraft->bodyHtml;
                    $canDeletePost = $floor > 1 && $canEditPost;
                    $body .= extension_slot('post.before', ['post'=>$post, 'topic'=>$topic, 'viewer'=>$user, 'floor'=>$floor]);
                    if ($filterPostRows) $rowStart = strlen($body);
                    $body .= '<article class="post '.$kind.'" id="p'.(int)$post['id'].'">';
                    if ($floor > 1) $body .= '<div class="reply-author"><span class="reply-avatar" aria-hidden="true">'.e(text_slice($post['username'], 0, 1)).'</span><div class="reply-author-meta"><a href="'.e(user_url((string)$post['username'])).'">'.e($post['username']).'</a><time class="aurora-time-ready" datetime="'.e(str_replace(' ', 'T', substr($postCreatedAt, 0, 19))).'" title="'.e(substr($postCreatedAt, 0, 16)).'">'.e(relative_time_label($postCreatedAt)).'</time></div>'.($canEditPost?'<a class="post-edit" href="'.e(post_edit_url((int)$post['id'])).'">编辑</a>':'').($canDeletePost?'<form class="post-delete" method="post" action="/post/'.(int)$post['id'].'/delete"><input type="hidden" name="csrf" value="'.e(csrf()).'"><button type="submit">删除</button></form>':'').'<button class="reply-floor" type="button" data-floor="'.(int)$floor.'" aria-label="回复 '.$floor.' 楼">回复</button></div>';
                    $body .= '<div class="body">'.$post['body_html'].'</div>';
                    $body .= extension_slot('post.after-body', ['post'=>$post, 'topic'=>$topic, 'viewer'=>$user]);
                     if($user && $floor > 1){$likes=(int)($viewerState['likes'][(int)$post['id']]??0);$body.='<div class="post-tools"><form method="post" action="/post/'.(int)$post['id'].'/like"><input type="hidden" name="csrf" value="'.e(csrf()).'"><button>'.($liked?'已点赞':'点赞').' · '.$likes.'</button></form><details class="report-control"><summary>举报</summary><form method="post" action="/report"><input type="hidden" name="csrf" value="'.e(csrf()).'"><input type="hidden" name="target_type" value="post"><input type="hidden" name="target_id" value="'.(int)$post['id'].'"><textarea name="reason" minlength="5" maxlength="1000" placeholder="请填写举报原因" required></textarea><button>提交举报</button></form></details><form method="post" action="/user/'.(int)$post['user_id'].'/block"><input type="hidden" name="csrf" value="'.e(csrf()).'"><button>屏蔽用户</button></form>'.extension_render_post_actions($postView).'</div>';}
                    $body .= '</article>';
                    if ($filterPostRows) {
                        $row = extension_filter('post.row', substr($body, $rowStart), ['post'=>$post, 'topic'=>$topic, 'viewer'=>plugin_viewer_summary($user), 'floor'=>$floor]);
                        $body = substr_replace($body, $row, $rowStart);
                    }
                    $body .= extension_slot('post.after', ['post'=>$post, 'topic'=>$topic, 'viewer'=>$user, 'floor'=>$floor]);
                }
                $body .= '</section>'.extension_slot('topic.thread.after',$threadView);
                $currentPage = $displayPage;
                $nextUrl = '';
                if ($nextAfter > 0) {
                    $nextUrl = '/topic-'.$id.'-'.($displayPage + 1);
                    \LiteBBS\Application\NumericPageCursor::rememberTopicNext($id, $currentPage, $pageSize, $nextAfter);
                }
                $pagination = ['context'=>'topic','page_size'=>$pageSize,'first_url'=>topic_url($topic),'current_page'=>$currentPage,'has_more'=>$nextUrl !== '','next_url'=>$nextUrl];
                $pagination += \LiteBBS\Application\Pagination::forView($currentPage, $selection === null ? (int)$topic['reply_count'] + 1 : null, $pageSize, topic_url($topic), '/topic-'.$id);
                $paginationHtml = theme_render_standard('pagination', ['pagination'=>$pagination], static fn(array $view): string => template_pagination_fallback($view['pagination']));
                $body .= $paginationHtml;
                if (!empty($topic['is_locked'])) $body .= '<p class="locked-note">该主题已锁定，暂不能回复。</p>';
                elseif ($user) $body .= '<section class="reply-composer" id="reply-composer" aria-labelledby="reply-composer-title"><div class="reply-composer-heading"><div><p class="eyebrow">YOUR REPLY</p><h2 id="reply-composer-title">参与讨论</h2></div><span>以 '.e($user['username']).' 的身份回复</span></div><div class="reply-quote-note" hidden><strong></strong><blockquote></blockquote></div><form method="post" action="/t/'.$id.'/reply"><input type="hidden" name="csrf" value="'.e(csrf()).'"><input type="hidden" id="reply-to-post" name="reply_to_post" value=""><label class="reply-editor" for="reply-body"><span>回复内容</span><textarea id="reply-body" name="body" maxlength="'.LITEBBS_BODY_MAX_CHARS.'" rows="7" placeholder="写下清晰、友善且有帮助的回复…" required></textarea></label>'.extension_slot('reply.create.fields', ['topic'=>$topic, 'user'=>$user]).extension_slot('reply.create.sidebar', ['topic'=>$topic, 'user'=>$user]).'<div class="reply-composer-actions"><small>支持换行纯文本，最多 '.number_format(LITEBBS_BODY_MAX_CHARS).' 字</small><button class="primary">发布回复</button></div>'.extension_slot('reply.form.after', ['topic'=>$topic, 'user'=>$user]).'</form></section>';
                else $body .= '<section class="reply-composer is-guest" id="reply-composer" aria-labelledby="reply-composer-title"><div class="reply-composer-heading"><div><p class="eyebrow">YOUR REPLY</p><h2 id="reply-composer-title">参与讨论</h2></div><span>登录后参与回复</span></div><div class="reply-quote-note" hidden><strong></strong><blockquote></blockquote></div><input type="hidden" id="reply-to-post" value=""><div class="reply-editor"><label for="reply-body">回复内容</label><div class="reply-guest-frame"><textarea id="reply-body" rows="7" readonly aria-label="登录后即可回复本帖"></textarea><div class="reply-guest-cta"><a class="primary" href="/login?return_to='.e(rawurlencode(topic_url($topic))).'">登录回复</a></div></div></div></section>';
                $coreBody = $body;
                $body = theme_render_page('topic', ['topic'=>$topic, 'posts'=>array_values($rows), 'viewer'=>$user, 'content'=>ThemeTrustedHtml::fromCore($coreBody), 'pagination'=>ThemeTrustedHtml::fromCore($paginationHtml)], static fn(array $view): string => $coreBody);

            $topicPageTitle = $topic['title'].($displayPage > 1 ? ' · 第 '.$displayPage.' 页' : '');
            render_feed_page($topicPageTitle, $body, '讨论主题：'.$topic['title'], $cachePage ? $pageCacheKey : null,
                $cachePage ? $versions : [], $user !== null, 'topic', 'topic:'.$id);
        } else {
            $config = load_config();
            $theme = (string)($config['theme'] ?? 'default');
            $pageSize = theme_page_size($theme, 'category');
            $feed = new \LiteBBS\Application\FeedPage($query, $numericPage, $pageSize, $id);
            $displayPage = $feed->number;
            $categoryCursor = $feed->cursor;
            $viewer = empty($cookies[session_name()]) ? null : current_user();
            $anonymous = $viewer === null;
            $cachePage = $anonymous && empty($cookies[session_name()]) && theme_effective_package($theme) !== null && !extension_dynamic_read_page('category');
            // Same rule as the topic route: only the shared page-cache key needs the
            // plugin/theme generations and the asset signature; the feed object key does not.
            $versions = cache_versions($cachePage
                ? ['categories','category-feed:'.$id,'extension-read-pages','plugins','theme-settings:'.$theme,'page-shell','settings','permalink']
                : ['categories','category-feed:'.$id,'extension-read-pages']);
            $pageCacheKey = '';
            if ($cachePage) {
                $pageCacheKey = 'category-page:v10:'.$pageSize.':'.$id.':'.hash('sha256',public_host_scope()."\0".$categoryCursor."\0".request_raw_path()).':'.page_shell_signature($config, $theme, $versions).':'.(int)$versions['categories'].':'.(int)$versions['category-feed:'.$id].':'.(int)$versions['extension-read-pages'].':'.(int)$versions['plugins'].':'.(int)$versions['theme-settings:'.$theme];
            } else {
                page_cache_bypass($anonymous && empty($cookies[session_name()]) ? 'request' : 'session');
            }
            if ($cachePage && ($cachedPage = page_cache_read($pageCacheKey, 120, true, page_cache_stale_seconds())) !== null) {
                $html = (string)($cachedPage[0] ?? '');
                if (page_cache_respond($html, $versions, 'HIT', is_string($cachedPage[1] ?? null) ? $cachedPage[1] : null)) echo $html;
                return;
            }
            $category = h('SELECT id,title,description FROM categories WHERE id=? AND is_visible=1', [$id])->fetch();
            if (!$category) fail(404, '分区不存在');
            if (!extension_permits('category.view', ['actor'=>$viewer, 'category'=>$category])) fail(404, '分区不存在');
            [$rows, $hasMore, $standard] = $feed->load($viewer, $cachePage, $versions, $numbered);
            $categoryView=['category'=>$category,'topics'=>$rows,'viewer'=>$viewer,'next_page'=>$hasMore ? $displayPage + 1 : null];
            extension_preload('category.feed.items', $categoryView);
            $paginationHtml = $feed->pagination($hasMore, $standard);
            $body = theme_render_page('category', ['category'=>$category, 'topics'=>$rows, 'viewer'=>$viewer, 'pagination'=>ThemeTrustedHtml::fromCore($paginationHtml)], static function () use ($category, $rows, $viewer, $categoryView, $paginationHtml): string {
                $body = '<p class="eyebrow">SPACE / '.e($category['title']).'</p><h1>'.e($category['title']).'</h1><p>'.e($category['description']).'</p>'.extension_slot('category.header.after', $categoryView).extension_slot('category.feed.before', $categoryView);
                foreach ($rows as $topic) $body .= topic_feed_item_html($topic, $viewer, 'category', false);
                return $body.extension_slot('category.feed.after', $categoryView).$paginationHtml;
            });
            $title = $category['title'].($displayPage > 1 ? ' · 第 '.$displayPage.' 页' : '');
            render_feed_page($title, $body, $category['description'], $cachePage ? $pageCacheKey : null,
                $cachePage ? $versions : [], $viewer !== null, 'category', 'category-feed:'.$id);
            return;
        }
    }
}
