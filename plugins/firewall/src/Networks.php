<?php
declare(strict_types=1);

namespace LiteWaf;

final class Networks
{
    public static function address(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed === false) return '';
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return substr($packed, 12);
        }
        return $packed;
    }

    private static function network(string $packed, int $bits): string
    {
        $bytes = intdiv($bits, 8);
        $result = substr($packed, 0, $bytes);
        if ($bits % 8) $result .= chr(ord($packed[$bytes]) & (255 << (8 - $bits % 8)));
        return str_pad($result, strlen($packed), "\0");
    }

    public static function parse(string $text): array
    {
        $map = [];
        $count = 0;
        foreach (explode("\n", str_replace("\r\n", "\n", $text)) as $line) {
            $line = trim($line);
            if ($line === '') continue;
            if (++$count > 512) throw new \InvalidArgumentException('每份名单最多 512 行。');
            [$ip, $prefix] = array_pad(explode('/', $line, 2), 2, null);
            $packed = self::address($ip);
            $width = strlen($packed) * 8;
            if (!$width || ($prefix !== null && (!preg_match('/^(?:0|[1-9][0-9]{0,2})$/D', $prefix)
                || (int)$prefix > $width || ($width === 32 && str_contains($ip, ':'))))) {
                throw new \InvalidArgumentException('第 '.$count.' 个地址或 CIDR 前缀无效。');
            }
            $bits = (int)($prefix ?? $width);
            $map[$width][$bits][self::network($packed, $bits)] = true;
        }
        return $map;
    }

    public static function normalize(string $text): array
    {
        return self::lines(self::parse($text));
    }

    public static function matches(array $map, string $packed): bool
    {
        $width = strlen($packed) * 8;
        foreach ($map[$width] ?? [] as $bits=>$addresses) {
            if (isset($addresses[self::network($packed, (int)$bits)])) return true;
        }
        return false;
    }

    public static function lines(array $map): array
    {
        $lines = [];
        foreach ($map as $width=>$groups) {
            if (!is_array($groups)) continue;
            foreach ($groups as $bits=>$addresses) {
                if (!is_array($addresses)) continue;
                foreach ($addresses as $packed=>$_) {
                    if (!is_string($packed)) continue;
                    $address = @inet_ntop($packed);
                    if ($address === false) continue;
                    $lines[] = $address.((int)$bits === (int)$width ? '' : '/'.$bits);
                }
            }
        }
        sort($lines, SORT_STRING);
        return $lines;
    }

    /** @return list<string> */
    public static function toLines(mixed $value): array
    {
        if (!is_array($value)) return [];
        if (array_is_list($value)) {
            $unique = [];
            foreach ($value as $line) {
                if (!is_string($line)) continue;
                $line = trim($line);
                if ($line === '') continue;
                $unique[$line] = true;
                if (count($unique) >= 512) break;
            }
            $lines = array_keys($unique);
            sort($lines, SORT_STRING);
            return $lines;
        }
        try {
            return self::lines($value);
        } catch (\Throwable) {
            return [];
        }
    }

    /** Compiles stored network lines into the runtime lookup map. */
    public static function compile(mixed $value): array
    {
        $lines = self::toLines($value);
        if (!$lines) return [];
        try {
            return self::parse(implode("\n", $lines));
        } catch (\Throwable) {
            $map = [];
            foreach ($lines as $line) {
                try {
                    $one = self::parse($line);
                } catch (\Throwable) {
                    continue;
                }
                foreach ($one as $width=>$groups) {
                    foreach ($groups as $bits=>$addresses) {
                        foreach ($addresses as $packed=>$_) $map[$width][$bits][$packed] = true;
                    }
                }
            }
            return $map;
        }
    }
}
