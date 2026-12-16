<?php
declare(strict_types=1);

namespace LiteWaf;

final class Events
{
    private const DETAIL_COLUMNS = 'slot,seen,rule_name,source_hash,ip,decision,method,path,rule_group,status,detail,hits';
    private const LEGACY_COLUMNS = 'slot,seen,rule_name,source_hash,decision,method,path,rule_group,status,hits';
    private const BASIC_COLUMNS = 'slot,seen,rule_name,source_hash,decision';

    public static function groupOf(string $rule): int
    {
        $id = array_search($rule, Rules::KEYS, true);
        return $id === false ? 0 : (int)$id;
    }

    /** @return array<string, int> */
    public static function ruleGroups(): array
    {
        $map = [];
        foreach (Rules::KEYS as $id => $key) $map[$key] = (int)$id;
        return $map;
    }

    public static function log(array $c, string $ip, string $rule, string $decision, int $status, string $method, string $path, string $detail = ''): void
    {
        $now = time();
        $hash = substr(hash('sha256', $ip), 0, 16);
        $slot = crc32($hash.'|'.$rule.'|'.intdiv($now, 60)) & 511;
        $method = self::cleanMethod($method);
        $safePath = self::cleanPath($path);
        $safeIp = self::cleanIp($ip);
        $safeDetail = self::cleanDetail($detail);
        $group = self::groupOf($rule);
        try {
            h('INSERT INTO plg_firewall_events(slot,seen,rule_name,source_hash,ip,decision,method,path,rule_group,status,detail,hits) VALUES(?,?,?,?,?,?,?,?,?,?,?,1) ON DUPLICATE KEY UPDATE seen=VALUES(seen),rule_name=VALUES(rule_name),source_hash=VALUES(source_hash),ip=VALUES(ip),decision=VALUES(decision),method=VALUES(method),path=VALUES(path),rule_group=VALUES(rule_group),status=VALUES(status),detail=VALUES(detail),hits=hits+VALUES(hits)',
                [$slot, $now, $rule, $hash, $safeIp, $decision, $method, $safePath, $group, $status, $safeDetail]);
            return;
        } catch (\Throwable) {
        }
        try {
            h('INSERT INTO plg_firewall_events(slot,seen,rule_name,source_hash,decision,method,path,rule_group,status,hits) VALUES(?,?,?,?,?,?,?,?,?,1) ON DUPLICATE KEY UPDATE seen=VALUES(seen),rule_name=VALUES(rule_name),source_hash=VALUES(source_hash),decision=VALUES(decision),method=VALUES(method),path=VALUES(path),rule_group=VALUES(rule_group),status=VALUES(status),hits=hits+VALUES(hits)',
                [$slot, $now, $rule, $hash, $decision, $method, $safePath, $group, $status]);
            return;
        } catch (\Throwable) {
        }
        try {
            h('INSERT INTO plg_firewall_events(slot,seen,rule_name,source_hash,decision) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE seen=VALUES(seen),rule_name=VALUES(rule_name),source_hash=VALUES(source_hash),decision=VALUES(decision)',
                [$slot, $now, $rule, $hash, $decision]);
        } catch (\Throwable) {
            // Event storage must never change the firewall decision.
        }
    }

    public static function ingestEarly(string $directory): int
    {
        if (!is_dir($directory)) return 0;
        $files = @glob($directory.'/*.json') ?: [];
        $ingested = 0;
        foreach ($files as $file) {
            if (!is_string($file) || !is_file($file)) continue;
            $raw = @file_get_contents($file);
            @unlink($file);
            if (!is_string($raw) || $raw === '') continue;
            $item = json_decode($raw, true);
            if (!is_array($item)) continue;
            $rule = (string)($item['rule_name'] ?? '');
            $hash = (string)($item['source_hash'] ?? '');
            if (!preg_match('/^[a-z0-9_-]{1,32}$/D', $rule) || !preg_match('/^[a-f0-9]{16}$/D', $hash)) continue;
            $seen = (int)($item['seen'] ?? 0);
            if ($seen <= 0) $seen = time();
            $hits = max(1, min(1000000, (int)($item['hits'] ?? 1)));
            $status = max(0, min(599, (int)($item['status'] ?? 403)));
            $group = (int)($item['rule_group'] ?? self::groupOf($rule));
            $method = self::cleanMethod((string)($item['method'] ?? ''));
            $safePath = self::cleanPath((string)($item['path'] ?? ''));
            $safeIp = self::cleanIp((string)($item['ip'] ?? ''));
            $safeDetail = self::cleanDetail((string)($item['detail'] ?? ''));
            $slot = crc32($hash.'|'.$rule.'|'.intdiv($seen, 60)) & 511;
            try {
                h('INSERT INTO plg_firewall_events(slot,seen,rule_name,source_hash,ip,decision,method,path,rule_group,status,detail,hits) VALUES(?,?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE seen=VALUES(seen),rule_name=VALUES(rule_name),source_hash=VALUES(source_hash),ip=VALUES(ip),decision=VALUES(decision),method=VALUES(method),path=VALUES(path),rule_group=VALUES(rule_group),status=VALUES(status),detail=VALUES(detail),hits=hits+VALUES(hits)',
                    [$slot, $seen, $rule, $hash, $safeIp, 'block', $method, $safePath, $group, $status, $safeDetail, $hits]);
                $ingested += $hits;
                continue;
            } catch (\Throwable) {
            }
            try {
                h('INSERT INTO plg_firewall_events(slot,seen,rule_name,source_hash,decision,method,path,rule_group,status,hits) VALUES(?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE seen=VALUES(seen),rule_name=VALUES(rule_name),source_hash=VALUES(source_hash),decision=VALUES(decision),method=VALUES(method),path=VALUES(path),rule_group=VALUES(rule_group),status=VALUES(status),hits=hits+VALUES(hits)',
                    [$slot, $seen, $rule, $hash, 'block', $method, $safePath, $group, $status, $hits]);
                $ingested += $hits;
            } catch (\Throwable) {
                continue;
            }
        }
        return $ingested;
    }

    public static function clearEarly(string $directory): void
    {
        if (!is_dir($directory)) return;
        foreach (@glob($directory.'/*.json') ?: [] as $file) {
            if (is_string($file) && is_file($file)) @unlink($file);
        }
    }

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        $rows = null;
        foreach ([self::DETAIL_COLUMNS, self::LEGACY_COLUMNS, self::BASIC_COLUMNS] as $columns) {
            try {
                $rows = h('SELECT '.$columns.' FROM plg_firewall_events ORDER BY seen DESC')->fetchAll();
                break;
            } catch (\Throwable) {
                $rows = null;
            }
        }
        if (!is_array($rows)) return [];
        $result = [];
        foreach ($rows as $row) {
            $rule = (string)($row['rule_name'] ?? '');
            $result[] = [
                'slot' => (int)($row['slot'] ?? 0),
                'seen' => (int)($row['seen'] ?? 0),
                'rule_name' => $rule,
                'source_hash' => (string)($row['source_hash'] ?? ''),
                'ip' => self::cleanIp((string)($row['ip'] ?? '')),
                'decision' => (string)($row['decision'] ?? 'monitor'),
                'method' => self::cleanMethod((string)($row['method'] ?? '')),
                'path' => self::cleanPath((string)($row['path'] ?? '')),
                'rule_group' => (int)($row['rule_group'] ?? self::groupOf($rule)),
                'status' => (int)($row['status'] ?? 0),
                'detail' => self::cleanDetail((string)($row['detail'] ?? '')),
                'hits' => max(1, (int)($row['hits'] ?? 1)),
            ];
        }
        return $result;
    }

    private static function cleanIp(string $ip): string
    {
        $ip = trim($ip);
        if ($ip === '') return '';
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            $ip = (string)preg_replace('/[^0-9a-fA-F:.%]/', '', $ip);
        }
        return substr($ip, 0, 45);
    }

    private static function cleanDetail(string $detail): string
    {
        $detail = trim((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', $detail));
        if (strlen($detail) > 1000) $detail = function_exists('mb_strcut') ? mb_strcut($detail, 0, 1000, 'UTF-8') : substr($detail, 0, 1000);
        return $detail;
    }

    private static function cleanMethod(string $method): string
    {
        return substr((string)preg_replace('/[^\x21-\x7e]/', '', strtoupper($method)), 0, 8);
    }

    private static function cleanPath(string $path): string
    {
        return substr((string)preg_replace('/[\x00-\x1f\x7f]/', '', $path), 0, 255);
    }
}
