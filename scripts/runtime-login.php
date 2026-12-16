<?php
declare(strict_types=1);

final class LiteBBSLoginController
{
    public static function dispatch(\LiteBBS\Framework\Request $request): void
    {
        $returnTo = (string)($request->post['return_to'] ?? $request->query['return_to'] ?? '');
        if (!preg_match('#^/(?!/)[A-Za-z0-9._~!$&\'()*+,;=:@%/?-]{0,280}$#D', $returnTo)) $returnTo = '';
        if ($request->method === 'POST') {
            require_post();
            $user = (new \LiteBBS\Application\AccountAuthenticator())->verify($request);
            if ($user !== null) {
                $decision = extension_authentication_decision($user, ['ip'=>(string)($request->server['REMOTE_ADDR'] ?? ''), 'user_agent'=>(string)($request->server['HTTP_USER_AGENT'] ?? '')]);
                if ($decision->state === 'deny') fail(403, '认证被拒绝');
                login_user((int)$user['id']);
                redirect($returnTo !== '' ? $returnTo : '/');
            }
            $error = '账号或密码不正确。';
        }
        $loginFields = ($returnTo !== '' ? '<input type="hidden" name="return_to" value="'.e($returnTo).'">' : '').input('account', '用户名或邮箱').input('password', '密码', 'password');
        $coreBody = '<p class="error">'.e($error ?? '欢迎回来。').'</p>'.form('/login', '登录', $loginFields.extension_slot('login.form.fields.after', []), '登录').extension_slot('login.form.after', []);
        $body = theme_render_page('account.login', ['viewer'=>current_user(), 'content'=>ThemeTrustedHtml::fromCore($coreBody)], static fn(array $view): string => $coreBody);
        page('登录', $body);
    }
}
