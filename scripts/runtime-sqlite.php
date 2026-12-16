<?php
declare(strict_types=1);

namespace LiteBBS\Database;

use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;

/**
 * 将框架使用的 MySQL 语法翻译为 SQLite 语法。
 * 仅由 SQLite 连接实例化，MySQL 连接完全不经过该类。
 */
final class SqlDialect
{
    /** @var array<string,string> 已知表的唯一键，用于改写 ON DUPLICATE KEY UPDATE */
    private const UPSERT_TARGETS = [
        'settings'=>'setting_key',
        'themes'=>'name',
        'plugins'=>'name',
        'topic_participants'=>'topic_id,user_id',
        'notifications'=>'user_id,coalesce_topic_id,kind',
        'notification_outbox'=>'pending_topic_id,actor_id',
        'rate_limits'=>'bucket',
        'plugin_search_documents'=>'plugin_name,document_id',
        'plugin_user_field_values'=>'plugin_name,field_name,user_id',
        'permalink_aliases'=>'kind,alias',
    ];

    private const REWRITE_PATTERN = '~\A[ \t\n\r\x00\x0B]*\(|UTC_TIMESTAMP|INSERT IGNORE|ON DUPLICATE|FOR UPDATE|LOCK IN SHARE'
        .'|information_schema|DATABASE\(\)|DATE_ADD|DATE_SUB|GET_LOCK|RELEASE_LOCK|STRAIGHT_JOIN|SET TRANSACTION'
        .'|JSON_OBJECT|CREATE TABLE|ALTER TABLE|(?:FORCE|USE|IGNORE) INDEX|AS UNSIGNED|SHOW TABLES|UPDATE |DELETE ~i';

    /** @var array<string,string> */
    private array $cache = [];

    /** @var array<string,string> */
    private array $conflictTargets = [];

    public function __construct(private PDO $connection)
    {
    }

    public function translate(string $sql): string
    {
        if (isset($this->cache[$sql])) return $this->cache[$sql];
        $source = $sql;
        if (strpos($sql, '"') !== false) $sql = $this->normalizeStringLiterals($sql);
        $translated = preg_match(self::REWRITE_PATTERN, $sql) === 0 ? $sql : $this->rewrite($sql);
        if (count($this->cache) < 256) $this->cache[$source] = $translated;
        return $translated;
    }

    /**
     * MySQL 以双引号书写字符串字面量，而禁用了 DQS 的 SQLite 构建会将其解析为列名。
     * 框架 SQL 的标识符统一使用反引号，因此把双引号字面量改写为单引号字面量。
     */
    private function normalizeStringLiterals(string $sql): string
    {
        $length = strlen($sql);
        $result = '';
        $segment = 0;
        for ($index = 0; $index < $length; ++$index) {
            $character = $sql[$index];
            if ($character === "'") {
                for (++$index; $index < $length; ++$index) {
                    if ($sql[$index] !== "'") continue;
                    if ($index + 1 < $length && $sql[$index + 1] === "'") { ++$index; continue; }
                    break;
                }
                continue;
            }
            if ($character === '`') {
                for (++$index; $index < $length; ++$index) {
                    if ($sql[$index] !== '`') continue;
                    if ($index + 1 < $length && $sql[$index + 1] === '`') { ++$index; continue; }
                    break;
                }
                continue;
            }
            if ($character === '-' && ($sql[$index + 1] ?? '') === '-') {
                $newline = strpos($sql, "\n", $index + 2);
                if ($newline === false) break;
                $index = $newline;
                continue;
            }
            if ($character === '/' && ($sql[$index + 1] ?? '') === '*') {
                $close = strpos($sql, '*/', $index + 2);
                if ($close === false) break;
                $index = $close + 1;
                continue;
            }
            if ($character !== '"') continue;
            $result .= substr($sql, $segment, $index - $segment);
            $literal = '';
            for (++$index; $index < $length; ++$index) {
                $inner = $sql[$index];
                if ($inner === '"') {
                    if ($index + 1 < $length && $sql[$index + 1] === '"') { $literal .= '"'; ++$index; continue; }
                    break;
                }
                if ($inner === '\\' && $index + 1 < $length) {
                    $escaped = $sql[$index + 1];
                    if ($escaped === '"' || $escaped === '\\') { $literal .= $escaped; ++$index; continue; }
                    if ($escaped === "'") { $literal .= "''"; ++$index; continue; }
                }
                $literal .= $inner === "'" ? "''" : $inner;
            }
            $result .= "'".$literal."'";
            $segment = $index + 1;
        }
        return $segment === 0 ? $sql : $result.substr($sql, $segment);
    }

    private function rewrite(string $sql): string
    {
        $sql = $this->rewriteCompoundSelect($sql);
        $sql = preg_replace('/^\s*SET\s+TRANSACTION\s+ISOLATION\s+LEVEL\s+[A-Z ]+\s*$/i', 'SELECT 1', $sql) ?? $sql;
        $sql = $this->rewriteJoinedWrites($sql);
        $sql = $this->rewriteInsertIgnore($sql);
        $sql = $this->rewriteUpsert($sql);
        $sql = str_ireplace(
            ['information_schema.statistics','information_schema.columns','information_schema.tables'],
            [
                "(SELECT m.tbl_name AS table_name, m.name AS index_name, 'main' AS table_schema FROM sqlite_master m WHERE m.type='index') AS information_schema_statistics",
                "(SELECT m.name AS table_name, p.name AS column_name, 'main' AS table_schema FROM sqlite_master m JOIN pragma_table_info(m.name) p WHERE m.type='table') AS information_schema_columns",
                "(SELECT name AS table_name, 'BASE TABLE' AS table_type, 'main' AS table_schema FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%') AS information_schema_tables",
            ],
            $sql
        );
        $sql = str_ireplace('DATABASE()', "'main'", $sql);
        $sql = preg_replace('/\bUTC_TIMESTAMP\s*(?:\(\s*\d*\s*\))?/i', 'CURRENT_TIMESTAMP', $sql) ?? $sql;
        $sql = $this->rewriteDateMath($sql, 'DATE_ADD', '+');
        $sql = $this->rewriteDateMath($sql, 'DATE_SUB', '-');
        $sql = preg_replace('/\bFOR\s+UPDATE\s+SKIP\s+LOCKED\b/i', '', $sql) ?? $sql;
        $sql = preg_replace('/\bFOR\s+UPDATE\b/i', '', $sql) ?? $sql;
        $sql = preg_replace('/\bLOCK\s+IN\s+SHARE\s+MODE\b/i', '', $sql) ?? $sql;
        $sql = preg_replace('/\b(?:FORCE|USE|IGNORE)\s+INDEX\s*\([^)]*\)/i', '', $sql) ?? $sql;
        $sql = preg_replace('/\bSTRAIGHT_JOIN\b/i', 'JOIN', $sql) ?? $sql;
        $sql = preg_replace('/\bJSON_OBJECT\s*\(\s*\)/i', "'{}'", $sql) ?? $sql;
        $sql = preg_replace('/CAST\(\s*(.+?)\s+AS\s+UNSIGNED\s*\)/i', 'CAST($1 AS INTEGER)', $sql) ?? $sql;
        $sql = $this->rewriteDeleteWithLimit($sql);
        $sql = $this->rewriteShowTables($sql);
        $sql = $this->rewriteDdl($sql);
        return trim($sql);
    }

    /**
     * MySQL 允许 (SELECT …) UNION (SELECT …)；SQLite 不接受首段括号，
     * 改写为派生表形式以保留各分支的 ORDER BY/LIMIT。
     */
    private function rewriteCompoundSelect(string $sql): string
    {
        $trimmed = ltrim($sql);
        $offset = strlen($sql) - strlen($trimmed);
        if ($trimmed === '' || $trimmed[0] !== '(') return $sql;
        $arms = [];
        $separators = [];
        $position = $offset;
        while (isset($sql[$position]) && $sql[$position] === '(') {
            $end = $this->matchingParenthesis($sql, $position);
            if ($end === null) return $sql;
            $arms[] = trim(substr($sql, $position + 1, $end - $position - 1));
            $position = $end + 1;
            while (isset($sql[$position]) && ctype_space($sql[$position])) ++$position;
            if (stripos(substr($sql, $position, 5), 'UNION') !== 0) break;
            $position += 5;
            $separator = 'UNION';
            if (stripos(substr($sql, $position, 4), ' ALL') === 0) {
                $separator = 'UNION ALL';
                $position += 4;
            }
            $separators[] = $separator;
            while (isset($sql[$position]) && ctype_space($sql[$position])) ++$position;
        }
        if (count($arms) < 2) return $sql;
        $tail = trim(substr($sql, $position));
        $rewritten = 'SELECT * FROM ('.$arms[0].')';
        foreach (array_slice($arms, 1) as $index => $arm) {
            $rewritten .= ' '.$separators[$index].' SELECT * FROM ('.$arm.')';
        }
        return $tail === '' ? $rewritten : $rewritten.' '.$tail;
    }

    private function matchingParenthesis(string $sql, int $open): ?int
    {
        $depth = 0;
        $length = strlen($sql);
        for ($index = $open; $index < $length; ++$index) {
            if ($sql[$index] === '(') ++$depth;
            elseif ($sql[$index] === ')' && --$depth === 0) return $index;
        }
        return null;
    }

    private function rewriteInsertIgnore(string $sql): string
    {
        if (stripos($sql, 'INSERT IGNORE') === false) return $sql;
        return preg_replace('/\bINSERT\s+IGNORE\s+INTO\b/i', 'INSERT OR IGNORE INTO', $sql) ?? $sql;
    }

    private function rewriteUpsert(string $sql): string
    {
        if (stripos($sql, 'ON DUPLICATE KEY UPDATE') === false) return $sql;
        if (!preg_match('/^\s*INSERT\s+(?:OR\s+IGNORE\s+)?INTO\s+`?([A-Za-z0-9_]+)`?/i', $sql, $insert)) return $sql;
        $target = $this->conflictTarget(strtolower($insert[1]));
        return preg_replace_callback('/\s+ON\s+DUPLICATE\s+KEY\s+UPDATE\s+(.+)$/is', static function (array $match) use ($target): string {
            $assignments = preg_replace('/\bVALUES\(\s*([A-Za-z0-9_]+)\s*\)/i', 'excluded.$1', $match[1]) ?? $match[1];
            return ' ON CONFLICT('.$target.') DO UPDATE SET '.$assignments;
        }, $sql, 1) ?? $sql;
    }

    private function conflictTarget(string $table): string
    {
        if (isset(self::UPSERT_TARGETS[$table])) return self::UPSERT_TARGETS[$table];
        if (isset($this->conflictTargets[$table])) return $this->conflictTargets[$table];
        if (!preg_match('/\A[A-Za-z0-9_]+\z/', $table)) throw new RuntimeException('无法为表 '.$table.' 解析 SQLite 冲突目标。');
        $columns = [];
        foreach ($this->connection->query('PRAGMA table_info("'.$table.'")')->fetchAll(PDO::FETCH_ASSOC) as $column) {
            if ((int)($column['pk'] ?? 0) > 0) $columns[(int)$column['pk']] = (string)$column['name'];
        }
        if ($columns) { ksort($columns); return $this->conflictTargets[$table] = implode(',', $columns); }
        foreach ($this->connection->query('PRAGMA index_list("'.$table.'")')->fetchAll(PDO::FETCH_ASSOC) as $index) {
            if ((int)($index['unique'] ?? 0) !== 1) continue;
            $name = (string)($index['name'] ?? '');
            if (!preg_match('/\A[A-Za-z0-9_]+\z/', $name)) continue;
            $indexColumns = [];
            foreach ($this->connection->query('PRAGMA index_info("'.$name.'")')->fetchAll(PDO::FETCH_ASSOC) as $column) {
                $indexColumns[(int)$column['seqno']] = (string)$column['name'];
            }
            if ($indexColumns) { ksort($indexColumns); return $this->conflictTargets[$table] = implode(',', $indexColumns); }
        }
        throw new RuntimeException('SQLite 上的表 '.$table.' 缺少可用于 upsert 的唯一键。');
    }

    /**
     * DATE_ADD/DATE_SUB 的参数可能包含函数调用，按括号配对解析而非正则截断。
     */
    private function rewriteDateMath(string $sql, string $function, string $sign): string
    {
        $needle = $function.'(';
        if (stripos($sql, $needle) === false) return $sql;
        $result = '';
        $offset = 0;
        $length = strlen($sql);
        while (($start = stripos($sql, $needle, $offset)) !== false) {
            $result .= substr($sql, $offset, $start - $offset);
            $open = $start + strlen($needle) - 1;
            $depth = 0;
            $end = $open;
            for (; $end < $length; ++$end) {
                $character = $sql[$end];
                if ($character === '(') ++$depth;
                elseif ($character === ')' && --$depth === 0) break;
            }
            if ($end >= $length) return $result.substr($sql, $start);
            $inner = substr($sql, $open + 1, $end - $open - 1);
            if (preg_match('/^\s*(.+?)\s*,\s*INTERVAL\s+(.+?)\s+(SECOND|MINUTE|HOUR|DAY|MICROSECOND)\s*$/i', $inner, $match)) {
                $argument = trim($match[1]);
                $value = trim($match[2]);
                $unit = strtolower($match[3]);
                if ($unit === 'microsecond') {
                    $modifier = "'".$sign."' || (".$value.") / 1000000.0 || ' seconds'";
                } elseif (preg_match('/^\d+$/', $value)) {
                    $modifier = "'".$sign.$value.' '.$unit."s'";
                } else {
                    $modifier = "'".$sign."' || (".$value.") || ' ".$unit."s'";
                }
                $result .= 'datetime('.$argument.', '.$modifier.')';
                $offset = $end + 1;
                continue;
            }
            $result .= substr($sql, $start, $end - $start + 1);
            $offset = $end + 1;
        }
        return $result.substr($sql, $offset);
    }

    private function rewriteJoinedWrites(string $sql): string
    {
        if (stripos($sql, 'JOIN') === false) return $sql;
        return $this->rewriteDeleteJoin($this->rewriteUpdateJoin($sql));
    }

    private function rewriteUpdateJoin(string $sql): string
    {
        if (!preg_match('/^\s*UPDATE\s+`?([A-Za-z0-9_]+)`?\s+(?:AS\s+)?([A-Za-z0-9_]+)\s+(?:INNER\s+)?JOIN\s+`?([A-Za-z0-9_]+)`?\s+(?:AS\s+)?([A-Za-z0-9_]+)\s+ON\s+(.+?)\s+SET\s+(.+?)\s+WHERE\s+(.+)$/is', $sql, $match)) return $sql;
        $alias = $match[2];
        if (strcasecmp($alias, 'join') === 0 || strcasecmp($alias, 'inner') === 0) return $sql;
        $table = $match[1];
        $joinAlias = $match[4];
        $on = $this->prefixAlias($match[5], $alias, $table);
        $outer = [];
        $inner = [];
        foreach ($this->splitAndTerms($match[7]) as $term) {
            if ($this->referencesAlias($term, $joinAlias)) $inner[] = $this->prefixAlias($term, $alias, $table);
            else $outer[] = $this->stripAlias($term, $alias);
        }
        $outer[] = 'EXISTS (SELECT 1 FROM `'.$match[3].'` '.$joinAlias.' WHERE '.$on.($inner ? ' AND '.implode(' AND ', $inner) : '').')';
        return 'UPDATE `'.$table.'` SET '.$this->stripAlias($match[6], $alias).' WHERE '.implode(' AND ', $outer);
    }

    private function rewriteDeleteJoin(string $sql): string
    {
        if (!preg_match('/^\s*DELETE\s+`?([A-Za-z0-9_]+)`?\s+FROM\s+`?([A-Za-z0-9_]+)`?\s+(?:AS\s+)?([A-Za-z0-9_]+)\s+(?:(?:INNER\s+)?JOIN|STRAIGHT_JOIN)\s+`?([A-Za-z0-9_]+)`?\s+(?:AS\s+)?([A-Za-z0-9_]+)\s+ON\s+(.+?)\s+WHERE\s+(.+)$/is', $sql, $match)) return $sql;
        $deleteAlias = $match[1];
        if (strcasecmp($deleteAlias, $match[3]) === 0) {
            $deleteTable = $match[2];
            $otherTable = $match[4];
            $otherAlias = $match[5];
        } elseif (strcasecmp($deleteAlias, $match[5]) === 0) {
            $deleteTable = $match[4];
            $otherTable = $match[2];
            $otherAlias = $match[3];
        } else {
            return $sql;
        }
        $on = $this->prefixAlias($match[6], $deleteAlias, $deleteTable);
        $where = $this->prefixAlias($match[7], $deleteAlias, $deleteTable);
        return 'DELETE FROM `'.$deleteTable.'` WHERE EXISTS (SELECT 1 FROM `'.$otherTable.'` '.$otherAlias.' WHERE '.$on.' AND '.$where.')';
    }

    private function rewriteDeleteWithLimit(string $sql): string
    {
        if (!preg_match('/^\s*DELETE\s+FROM\s+`?([A-Za-z0-9_]+)`?\s+(WHERE\s+.+?)\s+(ORDER\s+BY\s+.+?)\s+(LIMIT\s+\d+)\s*$/is', $sql, $match)) return $sql;
        return 'DELETE FROM `'.$match[1].'` WHERE rowid IN (SELECT rowid FROM `'.$match[1].'` '.$match[2].' '.$match[3].' '.$match[4].')';
    }

    private function rewriteShowTables(string $sql): string
    {
        if (stripos($sql, 'SHOW TABLES') === false) return $sql;
        return preg_replace('/^\s*SHOW\s+TABLES\s+LIKE\s+\'([^\']*)\'\s*$/i', "SELECT name FROM sqlite_master WHERE type='table' AND name LIKE '$1'", $sql) ?? $sql;
    }

    private function rewriteDdl(string $sql): string
    {
        if (preg_match('/^\s*ALTER\s+TABLE\s+`?([A-Za-z0-9_]+)`?\s+ADD\s+(UNIQUE\s+)?(?:INDEX|KEY)\s+`?([A-Za-z0-9_]+)`?\s*\((.+)\)\s*$/is', $sql, $match)) {
            return 'CREATE '.($match[2] !== '' ? 'UNIQUE ' : '').'INDEX `'.$match[3].'` ON `'.$match[1].'`('.$match[4].')';
        }
        if (preg_match('/^\s*ALTER\s+TABLE\s+`?([A-Za-z0-9_]+)`?\s+DROP\s+INDEX\s+`?([A-Za-z0-9_]+)`?\s*$/is', $sql, $match)) {
            return 'DROP INDEX `'.$match[2].'`';
        }
        if (!preg_match('/^\s*(?:CREATE|ALTER)\s+TABLE\b/i', $sql)) return $sql;
        if (!preg_match('/\bENGINE=|\bAUTO_INCREMENT\b|\bUNSIGNED\b|\bDATETIME\s*\(\s*\d+\s*\)|\bVARCHAR\s*\(|\bENUM\s*\(|\bDEFAULT\s+CHARSET\b|\bBIGINT\b|\bTINYINT\b/i', $sql)) return $sql;
        $sql = preg_replace('/\b(?:BIGINT|MEDIUMINT|SMALLINT|TINYINT|INT|INTEGER)\s*\(\s*\d+\s*\)\s*UNSIGNED\b/i', 'INTEGER', $sql) ?? $sql;
        $sql = preg_replace('/\b(?:BIGINT|MEDIUMINT|SMALLINT|TINYINT|INT|INTEGER)\s+UNSIGNED\b/i', 'INTEGER', $sql) ?? $sql;
        $sql = preg_replace('/\b(?:BIGINT|MEDIUMINT|SMALLINT|TINYINT|INT|INTEGER)\s*\(\s*\d+\s*\)/i', 'INTEGER', $sql) ?? $sql;
        $sql = preg_replace('/\b(?:BIGINT|MEDIUMINT|SMALLINT|TINYINT|INT)\b/i', 'INTEGER', $sql) ?? $sql;
        $sql = preg_replace('/\b(?:VARCHAR|VARBINARY|BINARY|CHAR)\s*\(\s*\d+\s*\)/i', 'TEXT', $sql) ?? $sql;
        $sql = preg_replace('/\b(?:LONGTEXT|MEDIUMTEXT|TINYTEXT|TEXT)\b/i', 'TEXT', $sql) ?? $sql;
        $sql = preg_replace('/\bDATETIME\s*\(\s*\d+\s*\)/i', 'TEXT', $sql) ?? $sql;
        $sql = preg_replace('/\b(?:DATETIME|TIMESTAMP|DATE|TIME)\b/i', 'TEXT', $sql) ?? $sql;
        $sql = preg_replace('/\b(?:DECIMAL|NUMERIC)\s*\(\s*\d+\s*,\s*\d+\s*\)/i', 'REAL', $sql) ?? $sql;
        $sql = preg_replace('/\b(?:DOUBLE|FLOAT)\b/i', 'REAL', $sql) ?? $sql;
        $sql = preg_replace('/\bENUM\s*\((?:[^()]|\([^()]*\))*\)/i', 'TEXT', $sql) ?? $sql;
        $sql = preg_replace('/\bJSON\b/i', 'TEXT', $sql) ?? $sql;
        $sql = preg_replace('/\bUNSIGNED\b/i', '', $sql) ?? $sql;
        $sql = preg_replace('/\bAUTO_INCREMENT\b/i', '', $sql) ?? $sql;
        $sql = preg_replace('/\bON\s+UPDATE\s+CURRENT_TIMESTAMP\s*(?:\(\s*\d*\s*\))?/i', '', $sql) ?? $sql;
        $sql = preg_replace('/\bCHARACTER\s+SET\s+[A-Za-z0-9_]+/i', '', $sql) ?? $sql;
        $sql = preg_replace('/\bCOLLATE\s*=?\s*[A-Za-z0-9_]+/i', '', $sql) ?? $sql;
        $sql = preg_replace('/\s+ENGINE\s*=\s*[A-Za-z0-9_]+/i', '', $sql) ?? $sql;
        $sql = preg_replace('/\s+DEFAULT\s+(?:CHARSET|CHARACTER\s+SET)\s*=?\s*[A-Za-z0-9_]+/i', '', $sql) ?? $sql;
        return preg_replace('/\s+AFTER\s+`?[A-Za-z0-9_]+`?/i', '', $sql) ?? $sql;
    }

    private function splitAndTerms(string $sql): array
    {
        $terms = [];
        $depth = 0;
        $start = 0;
        $length = strlen($sql);
        for ($index = 0; $index < $length; ++$index) {
            $character = $sql[$index];
            if ($character === '(') ++$depth;
            elseif ($character === ')') --$depth;
            elseif ($depth === 0 && ($character === 'A' || $character === 'a') && strcasecmp(substr($sql, $index, 5), ' AND ') === 0) {
                $terms[] = trim(substr($sql, $start, $index - $start));
                $index += 4;
                $start = $index + 1;
            }
        }
        $terms[] = trim(substr($sql, $start));
        return array_values(array_filter($terms, static fn(string $term): bool => $term !== ''));
    }

    private function referencesAlias(string $sql, string $alias): bool
    {
        return preg_match('/\b'.preg_quote($alias, '/').'\./i', $sql) === 1;
    }

    private function stripAlias(string $sql, string $alias): string
    {
        return preg_replace('/\b'.preg_quote($alias, '/').'\./i', '', $sql) ?? $sql;
    }

    private function prefixAlias(string $sql, string $alias, string $table): string
    {
        return preg_replace('/\b'.preg_quote($alias, '/').'\./i', $table.'.', $sql) ?? $sql;
    }
}

/**
 * 用文件锁实现 MySQL GET_LOCK/RELEASE_LOCK 语义，连接销毁时自动释放。
 */
final class AdvisoryLockManager
{
    /** @var array<string,resource> */
    private array $handles = [];

    public function __construct(private string $directory)
    {
    }

    public function acquire(string $name, int $timeoutSeconds): int
    {
        if (isset($this->handles[$name])) return 1;
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) return 0;
        $handle = @fopen($this->directory.'/'.hash('sha256', $name).'.lock', 'c');
        if ($handle === false) return 0;
        $deadline = microtime(true) + max(0, $timeoutSeconds);
        do {
            if (@flock($handle, LOCK_EX | LOCK_NB)) {
                $this->handles[$name] = $handle;
                return 1;
            }
            if (microtime(true) >= $deadline) break;
            usleep(20000);
        } while (true);
        fclose($handle);
        return 0;
    }

    public function release(string $name): int
    {
        if (!isset($this->handles[$name])) return 0;
        $handle = $this->handles[$name];
        unset($this->handles[$name]);
        @flock($handle, LOCK_UN);
        fclose($handle);
        return 1;
    }

    public function __destruct()
    {
        foreach (array_keys($this->handles) as $name) $this->release($name);
    }
}

/**
 * SQLite 连接：统一翻译语法、注册兼容函数，并处理事务与锁语义。
 */
final class DatabaseConnection extends PDO
{
    private SqlDialect $dialect;
    private AdvisoryLockManager $locks;
    private bool $transactionActive = false;
    private ?string $lastInsertIdValue = null;

    public function __construct(string $dsn, ?string $username = null, ?string $password = null, ?array $options = null)
    {
        parent::__construct($dsn, $username, $password, $options ?? []);
        $this->dialect = new SqlDialect($this);
        $this->locks = new AdvisoryLockManager(\config_directory().'/locks');
        // journal_mode=WAL 由安装器持久化到数据库文件；synchronous 每次连接切换会触发 WAL 同步（约毫秒级），
        // 因此保持 SQLite 默认的 FULL 耐久级别，只设置低成本的连接级 PRAGMA。
        foreach (['PRAGMA busy_timeout = 5000','PRAGMA foreign_keys = ON'] as $pragma) {
            parent::exec($pragma);
        }
        $this->registerFunctions();
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->lastInsertIdValue = null;
        return parent::prepare($this->dialect->translate($query), $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->lastInsertIdValue = null;
        $query = $this->dialect->translate($query);
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        $this->lastInsertIdValue = null;
        return parent::exec($this->dialect->translate($statement));
    }

    public function lastInsertId(?string $name = null): string|false
    {
        if ($this->lastInsertIdValue !== null) {
            $value = $this->lastInsertIdValue;
            $this->lastInsertIdValue = null;
            return $value;
        }
        return parent::lastInsertId($name);
    }

    /**
     * SQLite 单写者模型下使用 BEGIN IMMEDIATE，避免读事务升级写锁时的 BUSY_SNAPSHOT。
     */
    public function beginTransaction(): bool
    {
        if ($this->transactionActive) throw new PDOException('There is already an active transaction');
        parent::exec('BEGIN IMMEDIATE');
        $this->transactionActive = true;
        return true;
    }

    public function commit(): bool
    {
        if (!$this->transactionActive) throw new PDOException('There is no active transaction');
        parent::exec('COMMIT');
        $this->transactionActive = false;
        return true;
    }

    public function rollBack(): bool
    {
        if (!$this->transactionActive) throw new PDOException('There is no active transaction');
        parent::exec('ROLLBACK');
        $this->transactionActive = false;
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->transactionActive;
    }

    private function registerFunctions(): void
    {
        $this->sqliteCreateFunction('DATABASE', static fn(): string => 'main');
        $this->sqliteCreateFunction('GET_LOCK', fn(string $name, int $timeout): int => $this->locks->acquire($name, $timeout), 2);
        $this->sqliteCreateFunction('RELEASE_LOCK', fn(string $name): int => $this->locks->release($name), 1);
        $this->sqliteCreateFunction('LAST_INSERT_ID', function (mixed $value = null): int {
            if ($value !== null) {
                $this->lastInsertIdValue = (string)(int)$value;
                return (int)$value;
            }
            return (int)($this->lastInsertIdValue ?? 0);
        }, 1);
        $this->sqliteCreateFunction('IF', static fn(mixed $condition, mixed $then, mixed $otherwise): mixed => $condition ? $then : $otherwise, 3);
        $this->sqliteCreateFunction('LEAST', static function (mixed ...$values): mixed {
            foreach ($values as $value) if ($value === null) return null;
            return $values ? min($values) : null;
        });
        $this->sqliteCreateFunction('GREATEST', static function (mixed ...$values): mixed {
            foreach ($values as $value) if ($value === null) return null;
            return $values ? max($values) : null;
        });
        $this->sqliteCreateFunction('POW', static fn(mixed $base, mixed $exponent): float => (float)$base ** (float)$exponent, 2);
        $this->sqliteCreateFunction('LEFT', static function (mixed $value, mixed $length): string {
            $text = (string)$value;
            $size = max(0, (int)$length);
            return function_exists('mb_substr') ? \mb_substr($text, 0, $size, 'UTF-8') : substr($text, 0, $size);
        }, 2);
    }
}
