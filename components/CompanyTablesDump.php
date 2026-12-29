<?php

namespace d3yii2\d3backupmodules\components;

use Closure;

/**
 * Full company backup: tables without a module backup component, described in
 * the host configuration (CommandRunner::$companyTables). Rows already written
 * by a component are skipped (SqlDump::$rowKeys), so conditions may overlap.
 *
 * One table:
 * [
 *   'table' => 'deal_partner',
 *   'companyColumns' => ['sys_company_id'],      // column = the company; or
 *   'parents' => ['deal_id' => 'deal_deal'],     // column in the already written rows of a table; or
 *   'where' => array | function (int $sysCompanyId): array,   // alone, or AND to the above
 *   'mask' => ['code' => ''],                    // SqlDump::table() $maskColumns
 *   'backup' => false,                           // rows are deleted, but not written to data.sql
 *   'afterFiles' => true,                        // after the d3files_* tables (parents d3files, d3files_model)
 * ]
 * companyColumns and parents are joined with OR. Parents must be written earlier.
 */
class CompanyTablesDump
{
    /** @var int values in one IN list */
    public static int $chunkSize = 1000;

    public static function dump(SqlDump $dump, int $sysCompanyId, array $tables, bool $afterFiles): void
    {
        foreach ($tables as $config) {
            if (!empty($config['afterFiles']) !== $afterFiles) {
                continue;
            }
            foreach (self::conditions($dump, $sysCompanyId, $config) as $condition) {
                if ($config['backup'] ?? true) {
                    $dump->table($config['table'], $condition, [], $config['mask'] ?? []);
                } else {
                    $dump->registerRows($config['table'], $condition);
                }
            }
        }
    }

    /**
     * @return array[] conditions, one query each
     */
    private static function conditions(SqlDump $dump, int $sysCompanyId, array $config): array
    {
        $where = $config['where'] ?? null;
        if ($where instanceof Closure) {
            $where = $where($sysCompanyId);
        }
        $conditions = [];
        foreach ($config['companyColumns'] ?? [] as $column) {
            $conditions[] = [$column => $sysCompanyId];
        }
        $rows = $dump->getRows();
        foreach ($config['parents'] ?? [] as $column => $parentTable) {
            /** @see TableKey::key() - parents have a one column key */
            foreach (array_chunk(array_keys($rows[$parentTable] ?? []), self::$chunkSize) as $keys) {
                $conditions[] = [$column => $keys];
            }
        }
        if (empty($config['companyColumns']) && empty($config['parents'])) {
            return $where ? [$where] : [];
        }
        if ($where) {
            foreach ($conditions as $i => $condition) {
                $conditions[$i] = ['and', $condition, $where];
            }
        }
        return $conditions;
    }
}
