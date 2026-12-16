<?php
declare(strict_types=1);

namespace LiteWaf;

final class Counter
{
    public static function resolve(string $requested): string
    {
        if ($requested !== 'auto') return $requested;
        if ((string)getenv('LITEBBS_REDIS_HOST') !== '' && class_exists(\Redis::class)) return 'redis';
        if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_inc')) return 'apcu';
        return 'off';
    }
}
