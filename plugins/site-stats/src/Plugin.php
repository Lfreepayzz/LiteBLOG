<?php
declare(strict_types=1);

final class SiteStatsPlugin implements LiteBBSPlugin
{
    public function boot(PluginContext $context): void
    {
        $context->assets()->css('assets/style.css');
        $context->slots()->add('sidebar.sections', static fn(array $view): string => ($view['path'] ?? '') === '/' ? site_stats_render_sidebar() : '', 100);
    }
}

function site_stats_render_sidebar(): string
{
    // 回复写入会持续推进 site-stats 代际；若把该代际纳入缓存键，每次回复后
    // 的首个页面都会重跑一次全表聚合（COUNT topics JOIN categories + SUM
    // reply_count + COUNT users）。统计侧栏不要求实时，改由 60 秒 TTL 收敛，
    // 仅主题新增/用户注册/分区变化时立即失效，避免写多读少的放大效应。
    $versions = cache_versions(['categories', 'topics', 'users']);
    $data = cached('plugin:site-stats:sidebar:v4:'.implode(':', $versions), 60, static function (): array {
        $stats = h('SELECT COUNT(*) AS topics, COALESCE(SUM(t.reply_count),0) AS replies, (SELECT COUNT(*) FROM users WHERE status="active") AS users FROM topics t JOIN categories c ON c.id=t.category_id WHERE t.status="normal" AND c.is_visible=1')->fetch() ?: ['topics'=>0, 'replies'=>0, 'users'=>0];
        $users = h('SELECT username FROM users WHERE status="active" ORDER BY created_at DESC,id DESC LIMIT 10')->fetchAll();
        return ['stats'=>$stats, 'users'=>$users];
    });
    $stats = is_array($data['stats'] ?? null) ? $data['stats'] : ['topics'=>0, 'replies'=>0, 'users'=>0];
    $users = is_array($data['users'] ?? null) ? $data['users'] : [];
    $html = '<aside class="site-stats-sidebar"><div class="site-stats-heading"><h2>站点统计</h2></div><dl class="site-stats-summary">';
    foreach ([['主题', $stats['topics']], ['回复', $stats['replies']], ['用户', $stats['users']]] as [$label, $value]) {
        $html .= '<div class="site-stats-item"><dt>'.$label.'</dt><dd>'.number_format((int)$value).'</dd></div>';
    }
    $html .= '</dl><h3>最新用户</h3>';
    if (!$users) return $html.'<p class="site-stats-empty">暂无用户。</p></aside>';

    $html .= '<ul class="site-stats-users">';
    foreach ($users as $user) $html .= '<li><span aria-hidden="true">'.e(text_slice((string)$user['username'], 0, 1)).'</span><a href="/u/'.rawurlencode((string)$user['username']).'">'.e((string)$user['username']).'</a></li>';
    return $html.'</ul></aside>';
}
