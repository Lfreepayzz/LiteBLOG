<?php
declare(strict_types=1);

const LITEBBS_VERSION = '1.2.6';
/** Maximum characters accepted for a topic or reply body (markdown source). */
const LITEBBS_BODY_MAX_CHARS = 50000;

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
