<?php
declare(strict_types=1);

namespace LiteBBS\Application {
use PDO;

final class PrivateMessageService
{
    public function __construct(private TransactionManager $transactions, private AuditLogger $audit)
    {
    }

    public function send(int $senderId, int $recipientId, string $body): int
    {
        if ($senderId === $recipientId) \fail(400, '不能给自己发送私信');

        $messageId = $this->transactions->run(function (PDO $db) use ($senderId, $recipientId, $body): int {
            $accounts = \h('SELECT id,status FROM users WHERE id IN (?,?) ORDER BY id FOR UPDATE',
                [min($senderId, $recipientId), max($senderId, $recipientId)])->fetchAll();
            if (count($accounts) !== 2 || array_column($accounts, 'status') !== ['active', 'active']) {
                \fail(404, '发件人或收件人不可用');
            }
            if (\h('SELECT 1 FROM user_blocks WHERE (user_id=? AND blocked_user_id=?) OR (user_id=? AND blocked_user_id=?) LIMIT 1',
                [$senderId, $recipientId, $recipientId, $senderId])->fetchColumn()) {
                \fail(403, '你与该用户之间无法发送私信');
            }
            \h('INSERT INTO private_messages(sender_id,recipient_id,body,created_at) VALUES(?,?,?,UTC_TIMESTAMP(6))', [$senderId, $recipientId, $body]);
            $id = (int)$db->lastInsertId();
            \extension_create_notification($recipientId, $senderId, 'message');
            $this->audit->record('message.sent', 'private_message', $id, ['recipient_id'=>$recipientId]);
            return $id;
        });
        \invalidate_user_cache($recipientId);
        \invalidate_user_cache($senderId);
        return $messageId;
    }
}

}

namespace {
final class MemberNavigation
{
    public static function labels(array $plugins): array
    {
        $tabs = ['overview'=>'概览','profile'=>'个人资料','security'=>'账户安全','notifications'=>'通知','messages'=>'私信','bookmarks'=>'收藏','blocks'=>'屏蔽用户'];
        foreach (theme_extension_member_tabs() as $id=>$label) $tabs[$id] = $label;
        foreach ($plugins as $entry) $tabs[$entry['tab']->id] = $entry['tab']->label;
        return $tabs;
    }

    public static function find(array $entries, string $id): ?array
    {
        foreach ($entries as $entry) if ($entry['tab']->id === $id) return $entry;
        return null;
    }

    public static function renderTab(array $entry, string $kind, array $user): string
    {
        $context = new PluginPreloadContext($entry['plugin'], $kind.'-tab', ['user'=>$user]);
        $html = extension_item_callback($entry['plugin'], $kind.' tab renderer', $entry['tab']->renderer,
            [['user'=>$user, 'viewer'=>$user, 'tab'=>$entry['tab']->id], $context]);
        return is_string($html) && strlen($html) <= 1048576 ? $html : '';
    }

    public static function start(string $activeTab, array $user, array $tabs, ?array &$models = null): string
    {
        $displayName = user_display_name($user);
        $html = '<section class="member-center"><header class="member-hero"><span class="member-avatar">'.e(text_slice($displayName, 0, 1)).'</span><div><p class="eyebrow">ACCOUNT CENTER</p><h1>'.e($displayName).'</h1><p>'.e($user['email'] ?? '').' · 积分 '.(int)($user['points'] ?? 0).'</p></div><a href="/u/'.rawurlencode($user['username']).'">公开资料</a></header><nav class="member-tabs" aria-label="会员中心">';
        foreach ($tabs as $key=>$label) {
            $href = $key === 'messages' ? '/messages' : '/me?tab='.rawurlencode($key);
            $active = $activeTab === $key;
            if ($models !== null) $models[] = ['id'=>$key,'label'=>$label,'href'=>$href,'active'=>$active];
            $html .= '<a href="'.$href.'"'.($active ? ' aria-current="page"' : '').'>'.e($label).'</a>';
        }
        return $html.'</nav><div class="member-panel">';
    }
}

function member_center_start(string $activeTab, array $user): string
{
    return MemberNavigation::start($activeTab, $user, MemberNavigation::labels(extension_profile_tabs()));
}

final class PrivateMessageList
{
    public static function participant(string $name, string $displayName = ''): array
    {
        $encoded = rawurlencode($name);
        $display = trim($displayName) !== '' ? trim($displayName) : $name;
        return ['participant'=>['username'=>$name,'display_name'=>$display,'profile_href'=>'/u/'.$encoded], 'href'=>'/messages?to='.$encoded];
    }

    public static function recent(int $viewer, ?int $peer = null): array
    {
        $thread = $peer !== null;
        $sent = $thread ? 'sender_id=? AND recipient_id=?' : 'sender_id=?';
        $received = $thread ? $sent : 'recipient_id=?';
        $args = $thread ? [$viewer, $peer, $peer, $viewer] : [$viewer, $viewer];
        // Threads cap the combined ID window before timestamp ordering; inboxes cap each direction.
        $ids = 'SELECT id FROM (SELECT id FROM private_messages WHERE '.$sent.' ORDER BY id DESC LIMIT 100) outgoing
            UNION ALL SELECT id FROM (SELECT id FROM private_messages WHERE '.$received.' ORDER BY id DESC LIMIT 100) incoming'
            .($thread ? ' ORDER BY id DESC LIMIT 100' : '');
        $sql = 'SELECT m.id message_id,m.sender_id,m.recipient_id,m.body,m.created_at,s.username sender_name,s.display_name sender_display_name'
            .($thread ? '' : ',m.read_at,r.username recipient_name,r.display_name recipient_display_name')
            .' FROM ('.$ids.') recent STRAIGHT_JOIN private_messages m ON m.id=recent.id'
            .' STRAIGHT_JOIN users s ON s.id=m.sender_id'
            .($thread ? '' : ' STRAIGHT_JOIN users r ON r.id=m.recipient_id')
            .' ORDER BY m.created_at DESC,m.id DESC LIMIT 100';
        return h($sql, $args)->fetchAll();
    }
}

}
