<?php
$s = $theme_slots;
$auth = in_array($requestPath, ['/login','/register'], true);
?>
<!doctype html>
<html lang="<?= e($c['locale']) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?= $theme_assets, $plugin_stylesheets, $s['head'] ?>
</head>
<body>
<header class="wrap">
<div class="bar">
<a class="brand" href="/"><svg width="42" height="42" viewBox="0 0 42 42" aria-hidden="true"><circle fill="currentColor" cx="21" cy="21" r="21"/><path fill="#fcf9f1" d="M4 29 17 11l6 10 5-6 11 14-12-9-4 6-7-8z"/></svg><?= e($c['site']) ?></a>
<?= $s['navigation'] ?>
<form class="lookup" action="/search" role="search"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="10" cy="10" r="7"/><path d="m15 15 6 6"/></svg><input name="q" aria-label="搜索文章" placeholder="搜索文章" maxlength="60" required></form>
<a class="mobile-search" href="/search">搜索</a>
<?php if ($user): ?>
<a href="/new">写文章</a><details class="account"><summary><?= e(user_display_name($user)) ?></summary><div>
<a href="/me">会员中心</a><a href="/messages">消息</a>
<?php if ($user['role'] === 'admin'): ?><a href="/admin">管理后台</a><?php endif ?>
<form action="/logout" method="post"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><button>退出登录</button></form>
</div></details>
<?php else: ?><a href="/login">登录</a><a class="primary" href="/register">注册</a><?php endif ?>
</div>
<nav class="sections" aria-label="专栏"><a class="<?= $isHomePage ? 'active' : '' ?>" href="/">全部文章</a><?= $nav ?></nav>
</header>
<?= $s['header_after'] ?>
<main class="wrap<?= $auth ? ' auth' : '' ?>">
<?= $s['content_before'] ?>
<?php if ($isHomePage && empty($requestQuery['after'])): ?>
<svg class="landscape" viewBox="0 0 520 326" aria-hidden="true">
<defs><linearGradient id="dawn" x2="0" y2="1"><stop stop-color="#ebdab9"/><stop offset=".65" stop-color="#faf1d7"/><stop offset="1" stop-color="#bec4aa"/></linearGradient>
<path id="pine" d="M0 0-7 16-3 14-11 28-5 26-14 42-2 39-2 50H2V39L14 42 6 26 11 28 4 14 7 16Z"/></defs>
<path fill="url(#dawn)" d="M0 0h520v326H0z"/><circle fill="#cd6238" cx="340" cy="104" r="49"/>
<path fill="#d1bc93" d="M0 95 50 124 126 84 160 105 172 103 215 129 248 121 299 146 355 119 410 140 520 83V201H0"/>
<path fill="#f7e8c7" d="M76 128q114-9 215 11l-90-4zm233-15 211-16v10z"/>
<path fill="#9ca58c" d="M0 112 79 159 115 145 157 156 214 132 246 154 316 174 387 144 412 149 520 105v92H0"/>
<path fill="#677f71" d="M0 97 57 119 93 161 127 167 170 185 253 201H0m520-61-74 24-18 17-47 6-37 10h176"/>
<path fill="#3f6258" d="M0 150q93 54 147 64l74 6H0m520-51-18 6-38 28-65 8h121"/>
<path stroke="#fff4d8" stroke-width="2" d="M249 209h85m-22 9h43m-87 16h72m-129-8h84m-72 18h133m-22 11h101m-277 14h144m-16 12h80"/>
<g fill="#253f39"><path d="M0 211q24 2 82 33t105 26l98 12L0 312m520-116q-40 17-51 40t-133 45L0 313v13h520"/>
<use href="#pine" transform="translate(21 129) scale(2.3)"/><use href="#pine" transform="translate(55 172) scale(1.6)"/><use href="#pine" transform="translate(89 202) scale(1.1)"/><use href="#pine" x="116" y="217"/><use href="#pine" x="145" y="224"/>
<use href="#pine" transform="translate(505 108) scale(2.6)"/><use href="#pine" transform="translate(472 151) scale(2.1)"/><use href="#pine" transform="translate(435 202) scale(1.4)"/><use href="#pine" x="405" y="219"/>
<path d="M263 214h34l-7 5h-20zm16-2V186l-12 26zm3 0v-16l10 16z"/></g>
<path fill="none" stroke="#514b38" stroke-width="2" d="M180 58q9-1 14 6 2-8 12-10m10-11q7-1 10 4 4-6 9-7m-18 39q6-2 9 3 4-7 10-6"/></svg>
<?php endif ?>
<?= $body, $s['content_after'] ?>
<?php if (theme_asset_surface($requestPath) === 'category'): ?>
<div class="topic-empty category-empty">本专栏还没有文章。<a class="primary" href="/">阅读其他文章</a></div>
<?php endif ?>
</main>
<?php if ($s['sidebar']): ?><aside class="wrap"><?= $s['sidebar'] ?></aside><?php endif ?>
<?= $s['footer_before'] ?>
<footer class="wrap"><?= $s['footer'] ?>© <?= e($c['site']) ?> · Powered by LiteBBS</footer>
<?= $plugin_javascripts, $s['body_end'] ?>
</body></html>
