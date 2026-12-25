<?php
declare(strict_types=1);

final class LiteBBSMarketController
{
    public static function dispatch(\LiteBBS\Framework\Request $request): void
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
            }, 3600);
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
}
