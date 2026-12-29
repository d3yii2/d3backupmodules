<?php

namespace d3yii2\d3backupmodules\components;

use Closure;
use RuntimeException;
use Throwable;
use Yii;
use yii\db\ColumnSchema;
use yii\db\Connection;
use yii\db\Query;
use yii\db\Schema;

/**
 * Writes table rows to an SQL file as INSERT statements.
 *
 * Used for the data backup (see BackupBase::createSqlDump()).
 * Works through the Yii DB connection - mysqldump is not required.
 *
 * Errors of one table (missing table, wrong condition) do not stop the
 * dump - the error is written to the SQL file as a comment, logged and
 * saved in $errors.
 *
 * Example:
 *  $dump = new SqlDump($filePath);
 *  $dump->table('inv_invoice', ['id' => $ids]);
 *  $dump->table('user', ['id' => $userIds], [], ['password_hash' => '', 'auth_key' => '']);
 *  $dump->close();
 */
class SqlDump
{
    /** @var int rows in one INSERT statement */
    public int $batchSize = 100;

    /** @var array rows count by table [table => count] */
    public array $stats = [];

    /** @var array errors by table [table => message] */
    public array $errors = [];

    /**
     * @var array tables whose conditions of the written rows are kept [table => true]
     *      (single column primary key only) - for SQL dump extensions, e.g.
     *      d3labels D3LabelsBackup selects the labels of the written rows with
     *      getWrittenQuery() as sub query (no id lists).
     *      Set before the rows are written (SqlDumpExtensionInterface::begin()).
     */
    public array $trackTables = [];

    /**
     * @var array tracked tables with written rows:
     *      [table => ['key' => primary key column, 'conditions' => [condition, ...]]]
     *      condition null - all rows of the table
     */
    private array $written = [];

    /**
     * @var TableKey|null full company backup: keeps the keys of the written rows
     *      (getRows()) for the delete files. A row already written by another
     *      table() call is skipped, so the calls may overlap.
     */
    public ?TableKey $rowKeys = null;

    /**
     * @var array $rowKeys rows [table => [key => row hashes, 16 characters per row]]
     */
    private array $rows = [];

    /** @var array rows that must never be deleted [table => true (all rows) | [key => true]] */
    private array $protected = [];

    /** @var array tables with rows that are deleted, but not written to the file [table => true] */
    private array $notWritten = [];

    private Connection $db;

    /** @var resource|null */
    private $handle;

    public string $filePath;

    public function __construct(string $filePath, ?Connection $db = null)
    {
        $this->filePath = $filePath;
        $this->db = $db ?? Yii::$app->db;
        if (!$this->handle = fopen($filePath, 'wb')) {
            throw new RuntimeException('Cannot create SQL file: ' . $filePath);
        }
        $this->write(
            '-- Data backup' . PHP_EOL
            . '-- Created: ' . date('Y-m-d H:i:s') . PHP_EOL
            . 'SET NAMES utf8mb4;' . PHP_EOL
            . 'SET FOREIGN_KEY_CHECKS = 0;' . PHP_EOL . PHP_EOL
        );
    }

    /**
     * Writes rows of the table matching the condition
     *
     * @param string $table table name
     * @param array|string|null $condition Yii where condition (may contain sub queries); null - all rows
     * @param string[] $excludeColumns columns not to export (column must be nullable or have a default value)
     * @param array $maskColumns columns exported with a fixed value instead of the real one
     *        [column => value], e.g. ['password_hash' => ''] for NOT NULL secret columns.
     *        Value can be a Closure function($value, array $row) returning the value to export,
     *        e.g. to blank a password inside a JSON column
     * @return int exported rows count
     */
    public function table(string $table, $condition = null, array $excludeColumns = [], array $maskColumns = []): int
    {
        $count = 0;
        try {
            if (!$schema = $this->db->getTableSchema($table, true)) {
                throw new RuntimeException('Table not found');
            }
            $columns = array_values(array_diff($schema->getColumnNames(), $excludeColumns));
            $query = (new Query())
                ->select($columns)
                ->from($table);
            if ($condition !== null) {
                $query->where($condition);
            }
            if ($schema->primaryKey) {
                $query->orderBy(array_fill_keys($schema->primaryKey, SORT_ASC));
            }

            $this->write('-- Table ' . $table . PHP_EOL);
            $insert = 'INSERT INTO ' . $this->db->quoteTableName($table)
                . ' (' . implode(', ', array_map([$this->db, 'quoteColumnName'], $columns)) . ') VALUES' . PHP_EOL;

            foreach ($query->batch($this->batchSize, $this->db) as $rows) {
                $values = [];
                foreach ($rows as $row) {
                    if ($this->rowKeys && !$this->addRow($table, $row)) {
                        continue;
                    }
                    $rowValues = [];
                    foreach ($columns as $column) {
                        $value = $row[$column];
                        if (array_key_exists($column, $maskColumns)) {
                            $mask = $maskColumns[$column];
                            $value = $mask instanceof Closure ? $mask($value, $row) : $mask;
                        }
                        $rowValues[] = $this->value($value, $schema->getColumn($column));
                    }
                    $values[] = '(' . implode(', ', $rowValues) . ')';
                }
                if (!$values) {
                    continue;
                }
                /** full statement is built before writing - the file never has a half statement */
                $this->write($insert . implode(',' . PHP_EOL, $values) . ';' . PHP_EOL);
                $count += count($values);
            }
            $this->write('-- ' . $table . ': ' . $count . ' rows' . PHP_EOL . PHP_EOL);
            if ($count && isset($this->trackTables[$table]) && count($schema->primaryKey) === 1) {
                $this->written[$table]['key'] = $schema->primaryKey[0];
                $this->written[$table]['conditions'][] = $condition;
            }
        } catch (Throwable $e) {
            $this->errors[$table] = $e->getMessage();
            $this->write('-- ERROR ' . $table . ': ' . str_replace(["\r", "\n"], ' ', $e->getMessage()) . PHP_EOL . PHP_EOL);
            Yii::error('SqlDump table ' . $table . ': ' . $e->getMessage(), 'd3backupmodules');
        }
        $this->stats[$table] = ($this->stats[$table] ?? 0) + $count;
        return $count;
    }

    /**
     * Rows to delete without a backup (e.g. login tokens, backup requests): only
     * their keys are kept, the file gets a comment. Needs $rowKeys.
     */
    public function registerRows(string $table, array $condition): int
    {
        $count = 0;
        try {
            if (!$this->rowKeys) {
                throw new RuntimeException('SqlDump::$rowKeys is not set');
            }
            foreach ((new Query())->from($table)->where($condition)->batch($this->batchSize, $this->db) as $rows) {
                foreach ($rows as $row) {
                    $count += $this->addRow($table, $row) ? 1 : 0;
                }
            }
            $this->notWritten[$table] = true;
            $this->write('-- Not backed up: ' . $table . ', ' . $count . ' rows' . PHP_EOL . PHP_EOL);
        } catch (Throwable $e) {
            $this->errors[$table] = $e->getMessage();
            Yii::error('SqlDump table ' . $table . ': ' . $e->getMessage(), 'd3backupmodules');
        }
        return $count;
    }

    /**
     * Keeps the key and hash of a row
     *
     * @return bool false - the row is already written
     */
    private function addRow(string $table, array $row): bool
    {
        if (!$this->rowKeys->columns($table)) {
            throw new RuntimeException('Table without a primary key, key columns are not configured');
        }
        $key = $this->rowKeys->key($table, $row);
        $exists = isset($this->rows[$table][$key]);
        if ($exists && $this->rowKeys->isUnique($table)) {
            return false;
        }
        $this->rows[$table][$key] = ($this->rows[$table][$key] ?? '') . TableKey::rowHash($row);
        return true;
    }

    /**
     * Written and registered rows (only with $rowKeys) [table => [key => row hashes]]
     */
    public function getRows(): array
    {
        return $this->rows;
    }

    /**
     * @return string[] tables of registerRows()
     */
    public function getNotWrittenTables(): array
    {
        return array_keys($this->notWritten);
    }

    /**
     * Rows that must never get into the delete files, also when they are in the backup
     *
     * @param array|null $keys row keys (TableKey::key()); null - all rows of the table
     */
    public function protect(string $table, ?array $keys = null): void
    {
        if ($keys === null) {
            $this->protected[$table] = true;
            return;
        }
        if (($this->protected[$table] ?? null) !== true) {
            foreach ($keys as $key) {
                $this->protected[$table][(string)$key] = true;
            }
        }
    }

    public function getProtected(): array
    {
        return $this->protected;
    }

    /**
     * Tracked tables ($trackTables) with written rows
     *
     * @return string[]
     */
    public function getWrittenTables(): array
    {
        return array_keys($this->written);
    }

    /**
     * Query of the primary keys of the written rows of a tracked table - the
     * conditions of all table() calls joined with OR. Use it as sub query
     * (e.g. ['model_record_id' => $dump->getWrittenQuery('inv_invoice')]).
     *
     * @return Query|null null - no rows written or the table is not tracked
     */
    public function getWrittenQuery(string $table): ?Query
    {
        if (!isset($this->written[$table])) {
            return null;
        }
        $query = (new Query())
            ->select($this->written[$table]['key'])
            ->from($table);
        if ($this->rowKeys && !empty($this->rows[$table])) {
            /** exact rows: many conditions with sub queries joined by OR are very slow */
            return $query->where($this->rowKeys->sqlCondition($table, array_keys($this->rows[$table])));
        }
        $conditions = $this->written[$table]['conditions'];
        if (in_array(null, $conditions, true)) {
            return $query;
        }
        return $query->where(count($conditions) === 1 ? $conditions[0] : array_merge(['or'], $conditions));
    }

    /**
     * Is the file closed
     */
    public function isClosed(): bool
    {
        return $this->handle === null;
    }

    /**
     * Total exported rows
     */
    public function getTotalRows(): int
    {
        return array_sum($this->stats);
    }

    /**
     * Writes the footer and closes the file
     */
    public function close(): void
    {
        if ($this->handle) {
            $this->write('SET FOREIGN_KEY_CHECKS = 1;' . PHP_EOL);
            fclose($this->handle);
            $this->handle = null;
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * Value as SQL literal
     *
     * @param mixed $value
     */
    private function value($value, ?ColumnSchema $column): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_int($value) || is_float($value)) {
            return (string)$value;
        }
        if ($column && $column->type === Schema::TYPE_BINARY) {
            return $value === '' ? "''" : '0x' . bin2hex($value);
        }
        return $this->db->quoteValue((string)$value);
    }

    private function write(string $text): void
    {
        if (fwrite($this->handle, $text) === false) {
            throw new RuntimeException('Cannot write SQL file: ' . $this->filePath);
        }
    }
}
