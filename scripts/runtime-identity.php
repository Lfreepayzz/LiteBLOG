<?php
declare(strict_types=1);

namespace LiteBBS\Application;

use LiteBBS\Framework\Request;
use PDO;
use PDOException;
use RuntimeException;

final class PasswordPolicy
{
    public const MIN_CHARACTERS = 6;
    public const MAX_CHARACTERS = 12;
    public const MAX_BYTES = 48;

    public static function accepts(string $password): bool
    {
        return strlen($password) <= self::MAX_BYTES
            && !str_contains($password, "\0")
            && preg_match('/\A.{'.self::MIN_CHARACTERS.','.self::MAX_CHARACTERS.'}\z/su', $password) === 1;
    }
}

final class DuplicateAccountIdentity extends RuntimeException
{
    public static function matches(PDOException $error): bool
    {
        $info = $error->errorInfo;
        // MySQL can qualify the index with the table name. MariaDB can return just the index name.
        return ($info[0] ?? null) === '23000'
            && (int)($info[1] ?? 0) === 1062
            && preg_match("~\\bfor key ['`](?:users\\.)?(?:username|email)['`]\\s*$~i", (string)($info[2] ?? '')) === 1;
    }
}

/** Owns the atomic persistence boundary for public account registration. */
final class AccountRegistrationService
{
    public function register(string $username, string $email, string $password): int
    {
        $hash = password_hash($password, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT);
        return transaction_manager()->run(static function (PDO $database) use ($username, $email, $hash): int {
            try {
                \h(
                    'INSERT INTO users(username,email,password_hash,created_at) VALUES(?,?,?,UTC_TIMESTAMP(6))',
                    [$username, $email, $hash]
                );
            } catch (PDOException $error) {
                if (!DuplicateAccountIdentity::matches($error)) {
                    throw $error;
                }
                throw new DuplicateAccountIdentity('Username or email is already in use.', 0, $error);
            }
            return (int)$database->lastInsertId();
        });
    }
}

final class AccountRegistrationController
{
    public function __construct(private AccountRegistrationService $registration = new AccountRegistrationService())
    {
    }

    public function __invoke(Request $request): void
    {
        if (\setting('registration', '1') !== '1') {
            \fail(403, '本站当前未开放注册。');
        }

        $message = '加入这个社区';
        $passwordHint = PasswordPolicy::MIN_CHARACTERS.' 至 '.PasswordPolicy::MAX_CHARACTERS.' 个字符';
        if ($request->method === 'POST') {
            \require_post();
            \limit_action('register', 3, 3600, hash('sha256', (string)($request->server['REMOTE_ADDR'] ?? '')));

            $username = $request->post['username'] ?? null;
            $username = is_string($username) ? trim($username) : '';
            $email = $request->post['email'] ?? null;
            $email = is_string($email) ? trim($email) : '';
            $password = $request->post['password'] ?? '';
            if (!preg_match('/\A[\pL\pN_-]{3,32}\z/u', $username)
                || !filter_var($email, FILTER_VALIDATE_EMAIL)
                || !is_string($password) || !PasswordPolicy::accepts($password)) {
                $message = '请检查用户名、邮箱和密码。密码'.$passwordHint.'。';
            } else {
                try {
                    \extension_authorize('user.username_reserved', ['actor'=>null, 'username'=>$username, 'operation'=>'registration']);
                    $registeredId = $this->registration->register($username, $email, $password);
                } catch (DuplicateAccountIdentity) {
                    http_response_code(409);
                    $message = '用户名或邮箱已使用。';
                }

                if (isset($registeredId)) {
                    \extension_event_async('user.registered', ['user_id'=>$registeredId]);
                    \invalidate('users');
                    \login_user($registeredId);
                    \redirect('/');
                }
            }
        }

        $formFields = \input('username', '用户名（3-32 字符）', 'text', 'minlength="3" maxlength="32"')
            .\input('email', '邮箱', 'email', 'maxlength="254"')
            .\input('password', '密码（'.$passwordHint.'）', 'password', 'minlength="'.PasswordPolicy::MIN_CHARACTERS.'" maxlength="'.PasswordPolicy::MAX_CHARACTERS.'" autocomplete="new-password"');
        $coreBody = '<p class="error">'.\e($message).'</p>'.\form('/register', '创建账户',
            $formFields.\extension_slot('register.form.fields.after', []),
            '注册').\extension_slot('register.form.after', []);
        $body = \theme_render_page('account.register', ['viewer'=>\current_user(), 'content'=>\ThemeTrustedHtml::fromCore($coreBody)], static fn(array $view): string => $coreBody);
        \page('注册', $body);
    }
}

final class AccountAuthenticator
{
    public function verify(\LiteBBS\Framework\Request $request): ?array
    {
        $identity = trim((string)($request->post['account'] ?? ''));
        $password = (string)($request->post['password'] ?? '');
        $normalized = function_exists('mb_strtolower') ? mb_strtolower($identity, 'UTF-8') : strtolower($identity);
        \limit_action('login-ip', 10, 900, hash('sha256', (string)($request->server['REMOTE_ADDR'] ?? '')));
        \limit_action('login-account', 5, 900, hash('sha256', $normalized));
        $identityColumn = filter_var($identity, FILTER_VALIDATE_EMAIL) ? 'email' : 'username';
        $user = \h('SELECT id,password_hash,status,role FROM users WHERE '.$identityColumn.'=? LIMIT 1', [$identity])->fetch();
        if (!is_array($user) || $user['status'] !== 'active' || !password_verify($password, (string)$user['password_hash'])) return null;
        if (password_needs_rehash((string)$user['password_hash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT)) {
            \h('UPDATE users SET password_hash=? WHERE id=?', [password_hash($password, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT), $user['id']]);
        }
        return $user;
    }
}
