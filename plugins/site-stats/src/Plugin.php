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
    $versions = cache_versions(['categories', 'site-stats', 'users']);
    $topicKey = 'plugin:site-stats:topics:v1:'.(int)$versions['categories'].':'.(int)$versions['site-stats'];
    $topicStats = cached($topicKey, 60, static function (): array {
        $ids = visible_category_ids();
        if (!$ids) return [0, 0];
        $visible = 't.category_id IN ('.implode(',', array_fill(0, count($ids), '?')).')';
        $stats = h('SELECT COUNT(*) AS topics, COALESCE(SUM(t.reply_count),0) AS replies FROM topics t WHERE t.status="normal" AND '.$visible, $ids)->fetch();
        return [(int)($stats['topics'] ?? 0), (int)($stats['replies'] ?? 0)];
    });
    $userKey = 'plugin:site-stats:users:v1:'.(int)$versions['users'];
    $userStats = cached($userKey, 60, static function (): array {
        $users = h('SELECT COUNT(*) FROM users WHERE status="active"')->fetchColumn();
        $latest = h('SELECT username FROM users WHERE status="active" ORDER BY created_at DESC,id DESC LIMIT 10')->fetchAll(PDO::FETCH_COLUMN);
        return [(int)$users, array_values($latest)];
    });
    $stats = ['topics'=>(int)($topicStats[0] ?? 0), 'replies'=>(int)($topicStats[1] ?? 0), 'users'=>(int)($userStats[0] ?? 0)];
    $users = array_map(static fn(string $username): array => ['username'=>$username], is_array($userStats[1] ?? null) ? $userStats[1] : []);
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
