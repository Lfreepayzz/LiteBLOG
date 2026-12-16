<?php
declare(strict_types=1);

const LITEBBS_VERSION = '1.2.6';
/** Maximum characters accepted for a topic or reply body (markdown source). */
const LITEBBS_BODY_MAX_CHARS = 50000;
/**
 * Login lifetime in seconds (30 days). The browser cookie, the PHP session
 * store (gc_maxlifetime) and the `sessions` row written by login_user() all
 * use this window, so closing the browser no longer ends a signed-in session.
 */
const LITEBBS_SESSION_LIFETIME = 2592000;

/**
 * Freshness window for extension metadata that only changes on install/update.
 * Five seconds made every cache entry expire between ordinary page views, so a
 * low-traffic host paid the full resolution cost on every request (and APCu
 * reported a permanently cold cache). Set LITEBBS_EXT_DEV=1 while editing
 * theme or plugin files on disk to restore the 5s live-edit window.
 */
function extension_live_ttl(int $seconds = 300): int
{
    static $development = null;
    $development ??= getenv('LITEBBS_EXT_DEV') === '1';
    return $development ? 5 : max(5, $seconds);
}

/**
 * Shared runtime root path.
 *
 * Computed with realpath() at runtime instead of dirname(__DIR__) because
 * OPcache constant folding mangles non-ASCII installation paths on Windows.
 * It lives here (not in a separate file) so installs updating from releases
 * without app/root.php keep booting.
 */
if (!defined('LITEBBS_ROOT')) {
    define('LITEBBS_ROOT', (string)(realpath(__DIR__.'/..') ?: __DIR__.'/..'));
}
