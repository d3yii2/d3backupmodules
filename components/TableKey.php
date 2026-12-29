<?php

namespace d3yii2\d3backupmodules\components;

use yii\db\Connection;
use yii\db\Exception;

/**
 * Row identity for the company delete files: primary key, or the configured
 * key columns - for a table without a primary key (e.g. user_qr_code) or with a
 * secret in it (token.code): the keys are written to the delete files.
 *
 * Key as string: the value (one column) or JSON list of values (many columns).
 * Rows of a table with configured columns can have equal keys - they are deleted together.
 */
class TableKey
{
    private Connection $db;

    /** @var array key columns used instead of the primary key [table => [column, ...]] */
    private array $configured;

    /** @var array [table => [column, ...]] */
    private array $columns = [];

    public function __construct(Connection $db, array $configured = [])
    {
        $this->db = $db;
        $this->configured = $configured;
    }

    /**
     * @return string[] empty - the rows can not be identified
     */
    public function columns(string $table): array
    {
        if (!isset($this->columns[$table])) {
            $schema = $this->db->getTableSchema($table);
            $this->columns[$table] = $this->configured[$table] ?? ($schema ? $schema->primaryKey : []);
        }
        return $this->columns[$table];
    }

    /**
     * One key - one row
     */
    public function isUnique(string $table): bool
    {
        return !isset($this->configured[$table]) && $this->columns($table);
    }

    public function key(string $table, array $row): string
    {
        $values = [];
        foreach ($this->columns($table) as $column) {
            $values[] = (string)$row[$column];
        }
        return count($values) === 1 ? $values[0] : json_encode($values, JSON_UNESCAPED_UNICODE);
    }

    /**
     * SQL condition of the keys, values quoted: `id` IN (1, 2)
     *
     * @param array $keys list of keys (see key())
     * @throws Exception
     */
    public function sqlCondition(string $table, array $keys): string
    {
        $columns = $this->columns($table);
        if (!$columns) {
            throw new Exception('Table without a primary key: ' . $table);
        }
        $names = array_map([$this->db, 'quoteColumnName'], $columns);
        if (count($columns) === 1) {
            return $names[0] . ' IN (' . implode(', ', array_map([$this, 'quote'], $keys)) . ')';
        }
        $list = [];
        foreach ($keys as $key) {
            $list[] = '(' . implode(', ', array_map([$this, 'quote'], json_decode($key, true))) . ')';
        }
        return '(' . implode(', ', $names) . ') IN (' . implode(', ', $list) . ')';
    }

    /**
     * @param int|string $value
     */
    private function quote($value): string
    {
        $value = (string)$value;
        return preg_match('/^(0|[1-9]\d{0,18})$/', $value) ? $value : $this->db->quoteValue($value);
    }

    /**
     * Hash of all column values of a row
     */
    public static function rowHash(array $row): string
    {
        $text = '';
        foreach ($row as $column => $value) {
            $text .= $column . ($value === null ? '=N;' : '=' . strlen((string)$value) . ':' . $value . ';');
        }
        return substr(md5($text), 0, 16);
    }

    /**
     * Hash of many rows, does not depend on their order
     *
     * @param string[] $rowHashes
     */
    public static function rowsHash(array $rowHashes): string
    {
        sort($rowHashes, SORT_STRING);
        return md5(implode('', $rowHashes));
    }
}
