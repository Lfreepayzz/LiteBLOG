<?php
declare(strict_types=1);

/**
 * Shared prologue for CLI workers: refuse web access, enforce the PHP floor,
 * boot the kernel and require an installed database. Job-specific messages and
 * argument parsing stay in each worker.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
if (version_compare(PHP_VERSION, '8.1.0', '<')) exit("PHP 8.1+ is required.\n");
require (string)realpath(__DIR__.'/..').'/app/kernel.php';
if (!is_file(config_file())) exit("Database configuration is missing.\n");

/** Workers rely on atomic upserts and skip-locked queue reads. */
function worker_require_server_version(string $label): void
{
    $serverVersion = (string)db()->getAttribute(PDO::ATTR_SERVER_VERSION);
    $maria = str_contains(strtolower($serverVersion), 'mariadb');
    $numeric = preg_match('/[0-9]+(?:\.[0-9]+){1,2}/', $serverVersion, $match) ? $match[0] : '0.0.0';
    if ((!$maria && version_compare($numeric, '8.0.0', '<')) || ($maria && version_compare($numeric, '10.6.0', '<'))) {
        exit($label." require MySQL 8.0+ or MariaDB 10.6+.\n");
    }
}
