<?php
declare(strict_types=1);

final class LiteBBSPublishingController
{
    public static function create(\LiteBBS\Framework\Request $request): void
    {

        $path = $request->path;
        $method = $request->method;
        $post = $request->post;
        $files = $request->files;
        if ($path !== '/new' || !in_array($method, ['GET', 'POST'], true)) return;
        $user = current_user();
        if (!$user) {
            $returnTo = (string)($request->server['REQUEST_URI'] ?? '/new');
            if (!preg_match('~^/new(?:\?[^#\r\n]{0,14000})?$~D', $returnTo)) $returnTo = '/new';
            redirect('/login?return_to='.rawurlencode($returnTo));
        }
        $categories = h('SELECT id,title FROM categories WHERE is_visible=1 ORDER BY position,id')->fetchAll();
        if ($method === 'POST') {
            require_post();
            $title = trim((string)($post['title'] ?? ''));
            $body = trim((string)($post['body'] ?? ''));
            $category = (int)($post['category'] ?? 0);
            extension_authorize_speaking($user, 'topic.create', ['category_id'=>$category]);
            extension_authorize('topic.create', ['actor'=>$user, 'category_id'=>$category]);
            $draft = extension_apply_command('topic.create', new ContentDraft('topic', $title, $body, $category), ['actor'=>$user]);
            $title = $draft->title;
            $body = $draft->body;
            $category = $draft->categoryId;
            $categoryIds = array_map('intval', array_column($categories, 'id'));
            if (text_length($title) < 4 || text_length($title) > 120 || text_length($body) < 5 || text_length($body) > LITEBBS_BODY_MAX_CHARS || !in_array($category, $categoryIds, true)) fail(400, '标题、正文或分区无效');
            // Upload inspection runs before the transaction so extension file work does
            // not extend category and quota locks during topic creation.
            extension_event_sync('topic.create.preflight', ['post'=>$post, 'files'=>$files, 'user'=>$user]);
            extension_event_sync('topic.create.preflight.v2', ['actor_id'=>(int)$user['id'],'title'=>$title,'body'=>$body,'category_id'=>$category,'uploads'=>extension_safe_uploads($files)]);
            enforce_content_rate_limit('topic', (int)$user['id']);
            $body = extension_preprocess_post_markdown($body, ['actor_id'=>(int)$user['id'],'kind'=>'topic']);
            if (text_length($body) < 5 || text_length($body) > LITEBBS_BODY_MAX_CHARS) fail(400, '主题正文无效');
            $bodyHtml = extension_render_post_body($body, ['actor_id'=>(int)$user['id'],'kind'=>'topic']);
            [$topicId, $postId] = \LiteBBS\Application\transaction_manager()->run(static function (PDO $pdo) use ($category, $user, $title, $body, $bodyHtml, $post, $files): array {
                enforce_post_interval((int)$user['id'], true);
                // A shared lock prevents a concurrent hide without serializing topic
                // creators in the same visible category.
                $categoryRow = h('SELECT id FROM categories WHERE id=? AND is_visible=1 LOCK IN SHARE MODE', [$category])->fetch();
                if (!$categoryRow) {
                    fail(400, '分区已隐藏或无效');
                }
                topic_slug_write($title, null, static function (string $slug) use ($category, $user, $title): void {
                    h('INSERT INTO topics(category_id,user_id,slug,title,created_at,last_post_at) VALUES(?,?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))', [$category,$user['id'],$slug,$title]);
                });
                $topicId = (int)$pdo->lastInsertId();
                h('INSERT INTO posts(topic_id,user_id,body_markdown,body_html,created_at) VALUES(?,?,?,?,UTC_TIMESTAMP(6))', [$topicId,$user['id'],$body,$bodyHtml]);
                $postId = (int)$pdo->lastInsertId();
                if (topic_last_post_pointer_available()) h('UPDATE topics SET last_post_id=? WHERE id=?', [$postId,$topicId]);
                if (topic_participants_available()) h('INSERT INTO topic_participants(topic_id,user_id,last_post_id) VALUES(?,?,?) ON DUPLICATE KEY UPDATE last_post_id=GREATEST(last_post_id,VALUES(last_post_id))', [$topicId,$user['id'],$postId]);
                h('INSERT INTO notification_outbox(topic_id,post_id,actor_id,pending_topic_id,created_at) VALUES(?,?,?,?,UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE created_at=IF(VALUES(post_id)>post_id,VALUES(created_at),created_at),post_id=GREATEST(post_id,VALUES(post_id))', [$topicId,$postId,(int)$user['id'],$topicId]);
                // Creation plugins are part of the domain write: a requested upload
                // must either persist with its post or fail the entire submission.
                extension_event_or_fail('topic.created', ['topic_id'=>$topicId, 'post_id'=>$postId, 'actor_id'=>(int)$user['id'], 'post'=>$post, 'files'=>$files, 'user'=>$user]);
                extension_event_or_fail('topic.created.v2', ['topic_id'=>$topicId,'post_id'=>$postId,'actor_id'=>(int)$user['id'],'title'=>$title,'body'=>$body,'category_id'=>$category,'uploads'=>extension_safe_uploads($files)]);
                theme_extension_topic_save('create', $topicId, $postId, $post, $user);
                extension_enqueue_async_event('topic.created.async', ['topic_id'=>$topicId, 'post_id'=>$postId, 'actor_id'=>(int)$user['id']]);
                return [$topicId, $postId];
            });
            invalidate_many(['topic:'.$topicId, 'site-stats']);
            invalidate_topic_listing_cache($category, true);
            search_index_topics([$topicId]);
            redirect('/t/'.$topicId);
        }
        $options = '';
        foreach ($categories as $category) $options .= '<option value="'.(int)$category['id'].'">'.e($category['title']).'</option>';
            $draftTitle = trim((string)($request->query['title'] ?? ''));
            $draftBody = trim((string)($request->query['body'] ?? ''));
            if (text_length($draftTitle) > 120) $draftTitle = '';
            if (text_length($draftBody) > LITEBBS_BODY_MAX_CHARS) $draftBody = '';
            page('发布主题','<form class="form" method="post" action="/new" enctype="multipart/form-data"><h1>发布一个主题</h1><input type="hidden" name="csrf" value="'.e(csrf()).'"><label>标题<input name="title" minlength="4" maxlength="120" value="'.e($draftTitle).'" required></label><label>分区<select name="category">'.$options.'</select></label><label>正文<textarea name="body" rows="12" maxlength="'.LITEBBS_BODY_MAX_CHARS.'" required>'.e($draftBody).'</textarea></label>'.extension_slot('topic.create.fields', ['user'=>$user]).theme_extension_topic_fields(['mode'=>'create','topic'=>null,'post'=>null,'user'=>$user,'categories'=>$categories]).extension_slot('topic.create.sidebar', ['user'=>$user]).'<button class="primary">发布主题</button></form>');
            return;
    }

    public static function edit(\LiteBBS\Framework\Request $request): void
    {

        $path = $request->path;
        $method = $request->method;
        $postInput = $request->post;
        if (!preg_match('~^/p/(\d+)/edit$~', $path, $match) || !in_array($method, ['GET', 'POST'], true)) return;

        $user = current_user();
        if (!$user) redirect('/login');

        $post = h(
            'SELECT p.*,t.status topic_status,t.title topic_title,t.category_id,c.is_visible,(SELECT MIN(fp.id) FROM posts fp WHERE fp.topic_id=p.topic_id AND fp.status="normal") original_post_id FROM posts p JOIN topics t ON t.id=p.topic_id JOIN categories c ON c.id=t.category_id WHERE p.id=? AND p.status="normal"',
            [(int)$match[1]]
        )->fetch();
        if (!$post || $post['topic_status'] !== 'normal' || (!(int)$post['is_visible'] && $user['role'] !== 'admin')) fail(404, '帖子不存在');
        if ((int)$post['user_id'] !== (int)$user['id'] && $user['role'] !== 'admin') fail(403, '无权编辑');
        $editAbility = (int)$post['id'] === (int)$post['original_post_id'] ? 'topic.edit' : 'post.edit';
        $speakPost = ['id'=>(int)$post['id'],'topic_id'=>(int)$post['topic_id'],'user_id'=>(int)$post['user_id'],'is_topic'=>$editAbility === 'topic.edit'];
        extension_authorize_speaking($user, $editAbility, ['post'=>$speakPost]);
        extension_authorize($editAbility, ['actor'=>$user, 'post'=>$post]);

        $isOriginalPost = (int)$post['id'] === (int)$post['original_post_id'];
        $categories = $isOriginalPost
            ? h('SELECT id,title FROM categories WHERE is_visible=1 ORDER BY position,id')->fetchAll()
            : [];

        if ($method === 'POST') {
            require_post();
            $body = trim((string)($postInput['body'] ?? ''));
            $revision = (int)($postInput['revision'] ?? 0);
            if (text_length($body) < 1 || text_length($body) > LITEBBS_BODY_MAX_CHARS || $revision < 1) fail(400, '回复内容或版本无效');

            $title = (string)$post['topic_title'];
            $categoryId = (int)$post['category_id'];
            if ($isOriginalPost) {
                $title = trim((string)($postInput['title'] ?? ''));
                $categoryId = (int)($postInput['category'] ?? 0);
                $categoryIds = array_map('intval', array_column($categories, 'id'));
                if (text_length($title) < 4 || text_length($title) > 120 || !in_array($categoryId, $categoryIds, true)) fail(400, '标题或分区无效');
            }

            $draft = extension_apply_update_command(
                $isOriginalPost ? 'topic.update' : 'post.update',
                new PostUpdateDraft((int)$post['id'], (int)$post['topic_id'], $revision, $isOriginalPost, $title, $body, $categoryId),
                ['actor'=>$user, 'post'=>$post]
            );
            $title = $draft->title;
            $body = $draft->body;
            $categoryId = $draft->categoryId;
            if (text_length($body) < 1 || text_length($body) > LITEBBS_BODY_MAX_CHARS || ($isOriginalPost && (text_length($title) < 4 || text_length($title) > 120 || !in_array($categoryId, array_map('intval', array_column($categories, 'id')), true)))) fail(400, '编辑内容无效');

            $oldCategoryId = (int)$post['category_id'];
            $body = extension_preprocess_post_markdown($body, ['topic_id'=>(int)$post['topic_id'],'post_id'=>(int)$post['id'],'actor_id'=>(int)$user['id'],'kind'=>'edit']);
            if (text_length($body) < 1 || text_length($body) > LITEBBS_BODY_MAX_CHARS) fail(400, '编辑内容无效');
            $bodyHtml = extension_render_post_body($body, ['topic_id'=>(int)$post['topic_id'],'post_id'=>(int)$post['id'],'actor_id'=>(int)$user['id'],'kind'=>'edit']);
            $eventPost = $postInput;
            $eventPost['body'] = $body;
            \LiteBBS\Application\transaction_manager()->run(static function () use ($post, $user, $isOriginalPost, $categoryId, $oldCategoryId, $title, $body, $bodyHtml, $eventPost, $revision): void {
                $topic = h('SELECT category_id FROM topics WHERE id=? AND status="normal" FOR UPDATE', [$post['topic_id']])->fetch();
                if (!$topic) fail(404, '帖子不存在');
                if ((int)$topic['category_id'] !== $oldCategoryId) fail(409, '主题分区已变化，请刷新后重试');
                if ($user['role'] !== 'admin' && !h('SELECT id FROM categories WHERE id=? AND is_visible=1 LOCK IN SHARE MODE', [$oldCategoryId])->fetchColumn()) {
                    fail(404, '帖子不存在');
                }
                if ($isOriginalPost) {
                    if (!h('SELECT id FROM categories WHERE id=? AND is_visible=1 LOCK IN SHARE MODE', [$categoryId])->fetch()) fail(400, '分区已隐藏或无效');
                    topic_slug_write($title, (int)$post['topic_id'], static function (string $slug) use ($title, $categoryId, $post): void {
                        h('UPDATE topics SET title=?,slug=?,category_id=? WHERE id=? AND status="normal"', [$title,$slug,$categoryId,$post['topic_id']]);
                    });
                }
                h('INSERT INTO post_revisions(post_id,editor_id,body_markdown,created_at) VALUES(?,?,?,UTC_TIMESTAMP(6))', [$post['id'],$user['id'],$post['body_markdown']]);
                $updated = h(
                    'UPDATE posts SET body_markdown=?,body_html=?,revision=revision+1,updated_at=UTC_TIMESTAMP(6) WHERE id=? AND revision=? AND status="normal"',
                    [$body,$bodyHtml,$post['id'],$revision]
                );
                if ($updated->rowCount() !== 1) {
                    fail(409, '帖子已被其他人修改，请刷新后重试');
                }
                audit('post.edited', 'post', (int)$post['id']);
                if ($isOriginalPost && ($title !== (string)$post['topic_title'] || $categoryId !== $oldCategoryId)) {
                    audit('topic.edited', 'topic', (int)$post['topic_id'], ['old_category_id'=>$oldCategoryId,'category_id'=>$categoryId]);
                    $topicUpdatedEvent = [
                        'topic_id'=>(int)$post['topic_id'],
                        'actor_id'=>(int)$user['id'],
                        'title'=>$title,
                        'category_id'=>$categoryId,
                        'previous_title'=>(string)$post['topic_title'],
                        'previous_category_id'=>$oldCategoryId,
                    ];
                    extension_enqueue_async_event('topic.updated.async', $topicUpdatedEvent);
                }
                extension_event_or_fail('post.updated', ['topic_id'=>(int)$post['topic_id'],'post_id'=>(int)$post['id'],'actor_id'=>(int)$user['id'],'post'=>$eventPost,'previous_body_markdown'=>(string)$post['body_markdown'],'user'=>$user]);
                extension_event_or_fail('post.updated.v2', ['topic_id'=>(int)$post['topic_id'],'post_id'=>(int)$post['id'],'actor_id'=>(int)$user['id'],'body'=>$body,'previous_body_markdown'=>(string)$post['body_markdown']]);
                if ($isOriginalPost) theme_extension_topic_save('edit', (int)$post['topic_id'], (int)$post['id'], $eventPost, $user);
            });
            $categoryChanged = $isOriginalPost && $categoryId !== $oldCategoryId;
            $titleChanged = $isOriginalPost && $title !== (string)$post['topic_title'];
            invalidate_topic_read_cache((int)$post['topic_id'], $categoryId, $categoryChanged || $titleChanged);
            if ($categoryChanged) {
                invalidate_topic_listing_cache($oldCategoryId, true);
                invalidate_topic_listing_cache($categoryId, true);
            }
            search_index_topics([(int)$post['topic_id']]);
            redirect('/t/'.(int)$post['topic_id'].'#p'.(int)$post['id']);
        }

        $fields = '<input type="hidden" name="revision" value="'.(int)$post['revision'].'">';
        if ($isOriginalPost) {
            $options = '';
            foreach ($categories as $category) {
                $selected = (int)$category['id'] === (int)$post['category_id'] ? ' selected' : '';
                $options .= '<option value="'.(int)$category['id'].'"'.$selected.'>'.e($category['title']).'</option>';
            }
            $fields .= '<label>标题<input name="title" minlength="4" maxlength="120" value="'.e($post['topic_title']).'" required></label>'.
                '<label>分区<select name="category" required>'.$options.'</select></label>';
        }
        $formKind = $isOriginalPost ? 'topic' : 'reply';
        $fields .= '<label>正文<textarea name="body" rows="12" maxlength="'.LITEBBS_BODY_MAX_CHARS.'" required>'.e($post['body_markdown']).'</textarea></label>'.
            ($isOriginalPost ? theme_extension_topic_fields(['mode'=>'edit','topic'=>['id'=>(int)$post['topic_id']],'post'=>$post,'user'=>$user,'original'=>$isOriginalPost]) : '').
            extension_slot($formKind.'.edit.fields', ['post'=>$post,'user'=>$user]).
            extension_slot('post.edit.fields', ['post'=>$post,'user'=>$user]).
            extension_slot($formKind.'.edit.sidebar', ['post'=>$post,'user'=>$user]).
            extension_slot('post.edit.form.after', ['post'=>$post,'user'=>$user]);
        page('编辑帖子', form('/p/'.(int)$post['id'].'/edit', '编辑帖子', $fields));
        return;
    }

    public static function reply(\LiteBBS\Framework\Request $request, int $topicId): never
    {

        require_post();
        $input = $request->post;
        $files = $request->files;
        $user=current_user();
        if(!$user)redirect('/login');
        $body=trim((string)($input['body']??''));
        $replyTo=(int)($input['reply_to_post']??0);
        if($replyTo){
            $target=h('SELECT p.body_markdown,p.topic_id,u.username,u.display_name,t.id AS visible_topic_id,c.id AS visible_category_id,c.title AS visible_category FROM posts p JOIN topics t ON t.id=p.topic_id JOIN categories c ON c.id=t.category_id JOIN users u ON u.id=p.user_id WHERE p.id=? AND p.status="normal" AND t.status="normal" AND c.is_visible=1',[$replyTo])->fetch();
            if(!$target||(int)$target['topic_id']!==$topicId)fail(400,'回复目标无效');
            if(!extension_permits('category.view',['actor'=>$user,'category'=>['id'=>(int)$target['visible_category_id'],'title'=>(string)$target['visible_category']]])||!extension_permits('topic.view',['actor'=>$user,'topic'=>['id'=>(int)$target['visible_topic_id'],'category_id'=>(int)$target['visible_category_id']]]))fail(404,'回复目标不存在');
            $quoted=preg_split('/\R/u',(string)$target['body_markdown'])?:[];
            $body='回复 '.user_display_name($target)."：\n> ".implode("\n> ",$quoted)."\n\n".$body;
        }
        if(text_length($body)<1||text_length($body)>LITEBBS_BODY_MAX_CHARS)fail(400,'回复长度无效');
        enforce_content_rate_limit('reply',(int)$user['id']);
        $topic=h('SELECT t.id,t.category_id,t.user_id FROM topics t JOIN categories c ON c.id=t.category_id WHERE t.id=? AND t.status="normal" AND t.is_locked=0 AND c.is_visible=1',[$topicId])->fetch();
        if(!$topic)fail(404,'主题不存在、分区已隐藏或主题已锁定');
        extension_authorize_speaking($user, 'topic.reply', ['topic'=>$topic]);
        extension_authorize('topic.reply', ['actor'=>$user, 'topic'=>$topic]);
        theme_extension_reply_gate($user, $topic);
        $draft = extension_apply_command('reply.create', new ContentDraft('reply', '', $body, (int)$topic['category_id']), ['actor'=>$user, 'topic'=>$topic]);
        $body = $draft->body;
        if(text_length($body)<1||text_length($body)>LITEBBS_BODY_MAX_CHARS)fail(400,'回复长度无效');
        $body = extension_preprocess_post_markdown($body, ['topic_id'=>$topicId,'actor_id'=>(int)$user['id'],'kind'=>'reply']);
        if(text_length($body)<1||text_length($body)>LITEBBS_BODY_MAX_CHARS)fail(400,'回复长度无效');
        $bodyHtml=extension_render_post_body($body, ['topic_id'=>$topicId,'actor_id'=>(int)$user['id'],'kind'=>'reply']);
        $hasLastPostPointer = topic_last_post_pointer_available();
        $hasParticipants = topic_participants_available();
        $uploads = extension_safe_uploads($files);
        [$topic, $postId, $topicAuthorId] = \LiteBBS\Application\transaction_manager()->run(static function (PDO $pdo) use ($topicId, $user, $body, $bodyHtml, $input, $files, $uploads, $hasLastPostPointer, $hasParticipants): array {
            $topic=h('SELECT t.id,t.category_id,t.user_id FROM topics t WHERE t.id=? AND t.status="normal" AND t.is_locked=0 FOR UPDATE',[$topicId])->fetch();
            if(!$topic)fail(404,'主题不存在、分区已隐藏或主题已锁定');
            enforce_post_interval((int)$user['id'], true);
            if(!h('SELECT id FROM categories WHERE id=? AND is_visible=1 LOCK IN SHARE MODE',[(int)$topic['category_id']])->fetch()) fail(404,'主题不存在、分区已隐藏或主题已锁定');
            h('INSERT INTO posts(topic_id,user_id,body_markdown,body_html,created_at) VALUES(?,?,?,?,UTC_TIMESTAMP(6))',[$topic['id'],$user['id'],$body,$bodyHtml]);
            $postId=(int)$pdo->lastInsertId();
            $topicAuthorId=(int)$topic['user_id'];
            if($topicAuthorId!==(int)$user['id'])extension_create_notification($topicAuthorId,(int)$user['id'],'reply',$topicId,$postId);
            if ($hasParticipants) h('INSERT INTO topic_participants(topic_id,user_id,last_post_id) VALUES(?,?,?) ON DUPLICATE KEY UPDATE last_post_id=GREATEST(last_post_id,VALUES(last_post_id))', [$topicId,$user['id'],$postId]);
            h('INSERT INTO notification_outbox(topic_id,post_id,actor_id,pending_topic_id,created_at) VALUES(?,?,?,?,UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE actor_id=IF(VALUES(post_id)>post_id,VALUES(actor_id),actor_id),created_at=IF(VALUES(post_id)>post_id,VALUES(created_at),created_at),post_id=GREATEST(post_id,VALUES(post_id))',[$topicId,$postId,(int)$user['id'],$topicId]);
            $updated=$hasLastPostPointer
                ? h('UPDATE topics SET reply_count=reply_count+1,last_post_id=GREATEST(COALESCE(last_post_id,0),?),last_post_at=UTC_TIMESTAMP(6) WHERE id=? AND category_id=? AND status="normal" AND is_locked=0',[$postId,$topicId,(int)$topic['category_id']])
                : h('UPDATE topics SET reply_count=reply_count+1,last_post_at=UTC_TIMESTAMP(6) WHERE id=? AND category_id=? AND status="normal" AND is_locked=0',[$topicId,(int)$topic['category_id']]);
            if($updated->rowCount()!==1)fail(409,'主题状态已变化，请刷新后重试');
            extension_event_or_fail('post.created', ['topic_id'=>$topicId, 'post_id'=>$postId, 'actor_id'=>(int)$user['id'], 'post'=>$input, 'files'=>$files, 'user'=>$user]);
            extension_event_or_fail('post.created.v2', ['topic_id'=>$topicId,'post_id'=>$postId,'actor_id'=>(int)$user['id'],'body'=>$body,'uploads'=>$uploads]);
            extension_enqueue_async_event('post.created.async', ['topic_id'=>$topicId, 'post_id'=>$postId, 'actor_id'=>(int)$user['id']]);
            return [$topic, $postId, $topicAuthorId];
        });
        theme_extension_reply_saved($user, $topic, $postId);
        // Lists and numbered-page boundaries must observe the same ordering generation.
        // 'site-stats' intentionally stays out: reply totals converge through that
        // plugin's 60s TTL instead of re-running a full-table aggregate per reply.
        $keys = array_merge(['topic:'.$topicId, 'sitemap'], topic_listing_cache_keys((int)$topic['category_id']));
        if ($topicAuthorId !== (int)$user['id']) $keys[] = 'unread-user:'.$topicAuthorId;
        invalidate_many($keys);
        search_index_topics([$topicId]);
        redirect('/t/'.$topicId.'#p'.$postId);
    }
}
