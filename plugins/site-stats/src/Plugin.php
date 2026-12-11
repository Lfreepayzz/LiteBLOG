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
    // Reply writes change reply_count but must not force the aggregate on every
    // homepage rebuild. The key follows only rare generations (topic creation,
    // registration, category changes); the 60s TTL converges reply totals, so a
    // write-heavy feed recomputes at most once per minute instead of once per
    // reply. The aggregate scans every visible topic (tens of ms on 100k rows),
    // so expired values are served stale for up to an hour while one request
    // rebuilds them through the single-flight lock.
    $versions = cache_versions(['categories', 'site-stats', 'users']);
    $data = cached('plugin:site-stats:sidebar:v5:'.implode(':', $versions), 60, static function (): array {
        $stats = h('SELECT COUNT(*) AS topics, COALESCE(SUM(t.reply_count),0) AS replies, (SELECT COUNT(*) FROM users WHERE status="active") AS users FROM topics t JOIN categories c ON c.id=t.category_id WHERE t.status="normal" AND c.is_visible=1')->fetch() ?: ['topics'=>0, 'replies'=>0, 'users'=>0];
        $users = h('SELECT username FROM users WHERE status="active" ORDER BY created_at DESC,id DESC LIMIT 10')->fetchAll();
        return ['stats'=>$stats, 'users'=>$users];
    }, 3600);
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
