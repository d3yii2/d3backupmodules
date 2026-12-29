<?php

namespace d3yii2\d3backupmodules\components;

use yii\base\Exception;
use yii\db\Connection;
use yii\db\Query;

/**
 * Decides which rows of the full company backup may be deleted and in which order.
 *
 * Starts with all rows of the backup and removes, until nothing changes:
 *  - protected rows (SqlDump::protect());
 *  - rows still referenced by a row that is not deleted - every foreign key of
 *    the database (also ON DELETE CASCADE / SET NULL) and $rules['references']
 *    (references without a foreign key);
 *  - rows that belong to a row that is not deleted ($rules['owners']).
 *
 * Rows may stay only in $rules['shared'] tables (users, partners, files ...).
 * A row that has to stay in another table is a problem ($problems) - the
 * company can not be deleted with this backup.
 *
 * Rules (arrays are added to defaultRules()):
 *  'shared' => [table, ...]
 *  'owners' => [['table' => t, 'parents' => [column => parentTable, ...], 'where' => condition], ...]
 *      the row is deleted only if one of its parents is deleted; of several rules
 *      of a table all must allow it. The company itself always counts as deleted:
 *      its own rows go even when its d3c_company row must stay.
 *  'references' => [['table' => t, 'column' => c, 'parent' => parentTable, 'where' => condition], ...]
 *  'companyColumns' => [[table, column], ...] rows of the company besides the
 *      columns sys_company_id / sys_comapny_id (uncoveredRows())
 */
class CompanyDeletePlan
{
    public const COMPANY_TABLE = 'd3c_company';
    public const COMPANY_COLUMNS = ['sys_company_id', 'sys_comapny_id'];

    private const CHUNK = 1000;

    /** @var array rows to delete [table => [key => row hashes]] */
    public array $delete = [];

    /** @var array rows of the backup that stay [table => [key => reason]] */
    public array $kept = [];

    /** @var string[] */
    public array $problems = [];

    private Connection $db;
    private TableKey $tableKey;
    private int $sysCompanyId;
    private array $rules;

    /** @var array references [['table', 'column', 'parent', 'where', 'fk' => bool], ...] */
    private array $references;

    /** @var array rows with owners [table => [key => [[parentTable, value], ...] per rule]] */
    private array $owners = [];

    /** @var array owned rows [parentTable => [parentKey => [[table, key], ...]]] */
    private array $owned = [];

    /** @var array rows removed from $delete, not processed yet [[table, [key, ...]], ...] */
    private array $queue = [];

    public function __construct(Connection $db, TableKey $tableKey, int $sysCompanyId, array $rules = [])
    {
        $this->db = $db;
        $this->tableKey = $tableKey;
        $this->sysCompanyId = $sysCompanyId;
        $this->rules = array_merge_recursive(self::defaultRules(), $rules);
        $this->references = array_merge($this->foreignKeys(), array_map(static function (array $reference): array {
            return $reference + ['where' => null, 'fk' => false];
        }, $this->rules['references']));
    }

    /**
     * Rules of the generic company, user, person and d3files tables
     */
    public static function defaultRules(): array
    {
        return [
            'shared' => [
                'd3c_company', 'd3c_company_branch', 'd3c_address', 'd3c_comapny_person', 'd3c_type',
                'auth_company_assigments', 'auth_assignment', 'user', 'profile', 'd3p_person', 'd3p_person_contact',
                'd3files', 'd3files_model', 'd3files_model_name',
            ],
            'owners' => [
                ['table' => 'd3c_company_branch', 'parents' => ['company_id' => 'd3c_company']],
                ['table' => 'd3c_comapny_person', 'parents' => ['company_id' => 'd3c_company']],
                ['table' => 'auth_assignment', 'parents' => ['user_id' => 'user'], 'where' => ['sys_company_id' => null]],
                ['table' => 'profile', 'parents' => ['user_id' => 'user']],
                ['table' => 'd3p_person', 'parents' => ['user_id' => 'user'], 'where' => ['not', ['user_id' => null]]],
                ['table' => 'd3p_person_contact', 'parents' => ['person_id' => 'd3p_person']],
                /** the base link decides the storage directory of a file that stays */
                ['table' => 'd3files_model', 'parents' => ['d3files_id' => 'd3files'], 'where' => ['is_file' => 1]],
            ],
            'references' => [
                ['table' => 'auth_assignment', 'column' => 'user_id', 'parent' => 'user'],
                ['table' => 'auth_assignment', 'column' => 'sys_company_id', 'parent' => 'd3c_company'],
            ],
            'companyColumns' => [],
        ];
    }

    /**
     * @param array $rows rows of the backup [table => [key => row hashes]] (SqlDump::getRows())
     * @param array $protected SqlDump::getProtected()
     */
    public function build(array $rows, array $protected = []): void
    {
        $this->delete = $rows;
        $this->kept = $this->problems = $this->owners = $this->owned = $this->queue = [];

        foreach ($protected as $table => $keys) {
            $this->keep($table, $keys === true ? array_keys($rows[$table] ?? []) : array_keys($keys), 'protected');
        }
        $this->loadOwners();
        foreach ($this->references as $reference) {
            $this->keepReferenced($reference);
        }
        while ($this->queue) {
            [$table, $keys] = array_shift($this->queue);
            $this->keepParents($table, $keys);
            $this->keepOwned($table, $keys);
        }

        $this->delete = array_filter($this->delete);
        foreach ($this->kept as $table => $keys) {
            if (in_array($table, $this->rules['shared'], true)) {
                continue;
            }
            foreach (array_count_values($keys) as $reason => $count) {
                $this->problems[] = $table . ': ' . $count . ' rows can not be deleted - ' . $reason;
            }
        }
    }

    /**
     * Rows of the company that are neither deleted nor deliberately kept: a table
     * not covered by the backup, or rows created after it.
     *
     * @return int[] [table.column => rows count]
     */
    public function uncoveredRows(): array
    {
        $columns = (new Query())
            ->select(['c.TABLE_NAME', 'c.COLUMN_NAME'])
            ->from(['c' => 'information_schema.COLUMNS'])
            ->innerJoin(['t' => 'information_schema.TABLES'], 't.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME')
            ->where(['t.TABLE_TYPE' => 'BASE TABLE', 'c.COLUMN_NAME' => self::COMPANY_COLUMNS])
            ->andWhere('c.TABLE_SCHEMA = DATABASE()')
            ->orderBy(['c.TABLE_NAME' => SORT_ASC])
            ->all($this->db);
        $list = $this->rules['companyColumns'];
        foreach ($columns as $column) {
            $list[] = [$column['TABLE_NAME'], $column['COLUMN_NAME']];
        }
        $uncovered = [];
        foreach ($list as [$table, $column]) {
            $count = 0;
            $keyColumns = $this->tableKey->columns($table);
            $query = (new Query())->select($keyColumns ?: [$column])->from($table)->where([$column => $this->sysCompanyId]);
            foreach ($query->all($this->db) as $row) {
                $key = $keyColumns ? $this->tableKey->key($table, $row) : null;
                if ($key === null || (!isset($this->delete[$table][$key]) && !isset($this->kept[$table][$key]))) {
                    $count++;
                }
            }
            if ($count) {
                $uncovered[$table . '.' . $column] = $count;
            }
        }
        return $uncovered;
    }

    /**
     * Tables in delete order (children before parents) and the references that
     * must be set to NULL first: a table referencing itself or a cycle of tables.
     *
     * @return array [string[] tables, array[] references to clear]
     * @throws Exception
     */
    public function order(): array
    {
        $clear = [];
        $edges = [];
        foreach ($this->references as $reference) {
            $child = $reference['table'];
            $parent = $reference['parent'];
            if (!$reference['fk'] || empty($this->delete[$child]) || empty($this->delete[$parent])) {
                continue;
            }
            if ($child === $parent) {
                $clear[] = $this->clearable($reference);
                continue;
            }
            $edges[$parent][$child][] = $reference;
        }
        $left = array_fill_keys(array_keys($this->delete), true);
        $order = [];
        while ($left) {
            $ready = null;
            foreach ($left as $table => $true) {
                if (empty($edges[$table])) {
                    $ready = $table;
                    break;
                }
            }
            if ($ready === null) {
                [$parent, $child] = $this->cycleEdge($edges, $left);
                foreach ($edges[$parent][$child] as $reference) {
                    $clear[] = $reference;
                }
                unset($edges[$parent][$child]);
                continue;
            }
            $order[] = $ready;
            unset($left[$ready]);
            foreach ($edges as $parent => $children) {
                unset($edges[$parent][$ready]);
            }
        }
        return [$order, $clear];
    }

    /**
     * A reference inside a cycle of tables that can be set to NULL
     *
     * @return string[] [parent, child]
     * @throws Exception
     */
    private function cycleEdge(array $edges, array $left): array
    {
        foreach ($edges as $parent => $children) {
            foreach ($children as $child => $references) {
                if (!isset($left[$parent], $left[$child]) || !$this->isReachable($edges, $child, $parent)) {
                    continue;
                }
                $nullable = true;
                foreach ($references as $reference) {
                    $nullable = $nullable && $this->isNullable($reference);
                }
                if ($nullable) {
                    return [$parent, $child];
                }
            }
        }
        throw new Exception('Cycle of foreign keys: ' . implode(', ', array_keys($left)));
    }

    /**
     * Must $to be deleted before $from (is $to a descendant of $from)
     */
    private function isReachable(array $edges, string $from, string $to): bool
    {
        $visited = [];
        $stack = [$from];
        while ($stack) {
            $table = array_pop($stack);
            if ($table === $to) {
                return true;
            }
            if (isset($visited[$table])) {
                continue;
            }
            $visited[$table] = true;
            foreach (array_keys($edges[$table] ?? []) as $child) {
                $stack[] = $child;
            }
        }
        return false;
    }

    /**
     * @throws Exception
     */
    private function clearable(array $reference): array
    {
        if (!$this->isNullable($reference)) {
            throw new Exception($reference['table'] . '.' . $reference['column'] . ' references its own table and is not nullable');
        }
        return $reference;
    }

    private function isNullable(array $reference): bool
    {
        return $this->db->getTableSchema($reference['table'])->getColumn($reference['column'])->allowNull;
    }

    /**
     * @throws Exception
     */
    private function foreignKeys(): array
    {
        $rows = (new Query())
            ->select(['name' => 'CONSTRAINT_NAME', 'table' => 'TABLE_NAME', 'column' => 'COLUMN_NAME', 'parent' => 'REFERENCED_TABLE_NAME', 'key' => 'REFERENCED_COLUMN_NAME'])
            ->from('information_schema.KEY_COLUMN_USAGE')
            ->where('TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL')
            ->orderBy(['TABLE_NAME' => SORT_ASC, 'CONSTRAINT_NAME' => SORT_ASC])
            ->all($this->db);
        $list = [];
        foreach ($rows as $row) {
            $id = $row['table'] . '.' . $row['name'];
            /** the plan compares the column with the parent key */
            if (isset($list[$id]) || $this->tableKey->columns($row['parent']) !== [$row['key']]) {
                throw new Exception('Unsupported foreign key: ' . $id);
            }
            $list[$id] = ['table' => $row['table'], 'column' => $row['column'], 'parent' => $row['parent'], 'where' => null, 'fk' => true];
        }
        return array_values($list);
    }

    /**
     * Rows stay in the database
     */
    private function keep(string $table, array $keys, string $reason): void
    {
        $removed = [];
        foreach ($keys as $key) {
            if (isset($this->delete[$table][$key])) {
                unset($this->delete[$table][$key]);
                $this->kept[$table][$key] = $reason;
                $removed[] = $key;
            }
        }
        if ($removed) {
            $this->queue[] = [$table, $removed];
        }
    }

    /**
     * First pass: rows referenced by rows that are not in the backup
     */
    private function keepReferenced(array $reference): void
    {
        $table = $reference['table'];
        $column = $reference['column'];
        $keyColumns = $this->tableKey->columns($table);
        foreach (array_chunk(array_keys($this->delete[$reference['parent']] ?? []), self::CHUNK) as $parentKeys) {
            $query = (new Query())
                ->select(array_values(array_unique(array_merge($keyColumns, [$column]))))
                ->from($table)
                ->where([$column => $parentKeys]);
            if ($reference['where']) {
                $query->andWhere($reference['where']);
            }
            $used = [];
            foreach ($query->all($this->db) as $row) {
                if (!$keyColumns || !isset($this->delete[$table][$this->tableKey->key($table, $row)])) {
                    $used[(string)$row[$column]] = true;
                }
            }
            $this->keep($reference['parent'], array_keys($used), 'used by ' . $table . '.' . $column);
        }
    }

    /**
     * Rows $keys of $table stay - so do the rows they reference
     */
    private function keepParents(string $table, array $keys): void
    {
        foreach ($this->references as $reference) {
            if ($reference['table'] !== $table || empty($this->delete[$reference['parent']])) {
                continue;
            }
            foreach (array_chunk($keys, self::CHUNK) as $chunk) {
                $query = (new Query())
                    ->select($reference['column'])
                    ->distinct()
                    ->from($table)
                    ->where($this->tableKey->sqlCondition($table, $chunk))
                    ->andWhere(['not', [$reference['column'] => null]]);
                if ($reference['where']) {
                    $query->andWhere($reference['where']);
                }
                $this->keep($reference['parent'], $query->column($this->db), 'used by ' . $table . '.' . $reference['column']);
            }
        }
    }

    /**
     * Reads the owners of the rows and keeps the rows whose owner is not deleted
     */
    private function loadOwners(): void
    {
        foreach ($this->rules['owners'] as $nr => $rule) {
            $table = $rule['table'];
            foreach (array_chunk(array_keys($this->delete[$table] ?? []), self::CHUNK) as $chunk) {
                $query = (new Query())
                    ->select(array_values(array_unique(array_merge($this->tableKey->columns($table), array_keys($rule['parents'])))))
                    ->from($table)
                    ->where($this->tableKey->sqlCondition($table, $chunk));
                if (!empty($rule['where'])) {
                    $query->andWhere($rule['where']);
                }
                foreach ($query->all($this->db) as $row) {
                    $key = $this->tableKey->key($table, $row);
                    $this->owners[$table][$key][$nr] = [];
                    foreach ($rule['parents'] as $column => $parent) {
                        if ($row[$column] === null) {
                            continue;
                        }
                        $this->owners[$table][$key][$nr][] = [$parent, (string)$row[$column]];
                        $this->owned[$parent][(string)$row[$column]][] = [$table, $key];
                    }
                }
            }
        }
        foreach ($this->owners as $table => $rows) {
            foreach (array_keys($rows) as $key) {
                $this->checkOwners($table, (string)$key);
            }
        }
    }

    private function keepOwned(string $table, array $keys): void
    {
        foreach ($keys as $key) {
            foreach ($this->owned[$table][$key] ?? [] as [$ownedTable, $ownedKey]) {
                $this->checkOwners($ownedTable, $ownedKey);
            }
        }
    }

    private function checkOwners(string $table, string $key): void
    {
        foreach ($this->owners[$table][$key] as $parents) {
            $deleted = false;
            $tables = [];
            foreach ($parents as [$parent, $value]) {
                $deleted = $deleted
                    || isset($this->delete[$parent][$value])
                    || ($parent === self::COMPANY_TABLE && (int)$value === $this->sysCompanyId);
                $tables[$parent] = true;
            }
            if (!$deleted) {
                $this->keep($table, [$key], 'belongs to ' . (implode(', ', array_keys($tables)) ?: 'no record') . ' that stays');
                return;
            }
        }
    }
}
