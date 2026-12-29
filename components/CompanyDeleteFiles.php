<?php

namespace d3yii2\d3backupmodules\components;

use d3system\helpers\D3FileHelper;
use yii\base\Exception;
use yii\db\Connection;
use yii\db\Query;
use yii\helpers\FileHelper;
use yii\helpers\Json;

/**
 * Delete files of a full company backup: {runtime}/{backupDirectory}/delSysCompany<sysCompanyId><YYYYMMDD>/
 *  - delete_recods.sql - DELETE statements by exact row keys, children before parents;
 *  - del_d3files.txt - files of the deleted d3files rows: <d3files.id> TAB <full path>;
 *  - manifest.json - checksums, expected row counts, rows that stay and problems;
 *  - the backup zip (the zip in {backupDirectory} is removed after CommandRunner::$backupExpireDays).
 * Read by CompanyDelete (yii company-delete <sysCompanyId> <YYYYMMDD>).
 */
class CompanyDeleteFiles
{
    public const DIRECTORY_PREFIX = 'delSysCompany';
    public const FILE_SQL = 'delete_recods.sql';
    public const FILE_LIST = 'del_d3files.txt';
    public const FILE_MANIFEST = 'manifest.json';
    /** exists after the records are deleted: such a directory is never overwritten */
    public const FILE_STATE = 'deleted.json';

    /** rows in one DELETE */
    public const CHUNK = 500;

    public static function directoryName(int $sysCompanyId, string $ymd): string
    {
        return self::DIRECTORY_PREFIX . $sysCompanyId . $ymd;
    }

    /**
     * @throws Exception
     */
    public static function directoryPath(string $backupDirectory, int $sysCompanyId, string $ymd): string
    {
        return D3FileHelper::getRuntimeDirectoryPath($backupDirectory) . '/' . self::directoryName($sysCompanyId, $ymd);
    }

    /**
     * @param array $files files of the backup [d3files.id => ['path' => full path, 'name' => path in the zip d3files/]]
     * @param array $info additional manifest data
     * @return array manifest
     * @throws \Exception
     */
    public static function write(
        string $directory,
        CompanyDeletePlan $plan,
        SqlDump $dump,
        Connection $db,
        int $sysCompanyId,
        array $files,
        string $zipPath,
        array $info
    ): array {
        if (is_file($directory . '/' . self::FILE_STATE)) {
            throw new Exception('The company is already deleted with ' . $directory . ' - the directory is not overwritten');
        }
        if (is_dir($directory)) {
            FileHelper::removeDirectory($directory);
        }
        FileHelper::createDirectory($directory, 0770);

        [$order, $clear] = $plan->order();
        $sql = '-- sys_company_id: ' . $sysCompanyId . PHP_EOL
            . '-- Created: ' . date('Y-m-d H:i:s') . PHP_EOL
            . '-- Run only with: yii company-delete ' . $sysCompanyId . ' ' . date('Ymd') . PHP_EOL
            . 'START TRANSACTION;' . PHP_EOL;
        $statements = [];
        foreach ($clear as $reference) {
            foreach (array_chunk(array_keys($plan->delete[$reference['table']]), self::CHUNK) as $keys) {
                $condition = $dump->rowKeys->sqlCondition($reference['table'], $keys);
                $column = $db->quoteColumnName($reference['column']);
                $rows = (int)(new Query())->from($reference['table'])->where($condition)
                    ->andWhere(['not', [$reference['column'] => null]])->count('*', $db);
                if ($rows) {
                    $sql .= 'UPDATE ' . $db->quoteTableName($reference['table']) . ' SET ' . $column . ' = NULL WHERE '
                        . $condition . ' AND ' . $column . ' IS NOT NULL;' . PHP_EOL;
                    $statements[] = ['type' => 'clear', 'table' => $reference['table'], 'rows' => $rows];
                }
            }
        }
        $notWritten = $dump->getNotWrittenTables();
        foreach ($order as $table) {
            foreach (array_chunk($plan->delete[$table], self::CHUNK, true) as $rows) {
                $keys = array_map('strval', array_keys($rows));
                $hashes = str_split(implode('', $rows), 16);
                $sql .= 'DELETE FROM ' . $db->quoteTableName($table) . ' WHERE '
                    . $dump->rowKeys->sqlCondition($table, $keys) . ';' . PHP_EOL;
                $statements[] = [
                    'type' => 'delete',
                    'table' => $table,
                    'keys' => $keys,
                    'rows' => count($hashes),
                    /** rows without a backup may change (e.g. the status of the backup request) */
                    'hash' => in_array($table, $notWritten, true) ? null : TableKey::rowsHash($hashes),
                ];
            }
        }
        $sql .= 'COMMIT;' . PHP_EOL;
        self::put($directory . '/' . self::FILE_SQL, $sql);

        $list = '';
        $filesCount = 0;
        foreach ($files as $id => $file) {
            if (isset($plan->delete['d3files'][$id])) {
                $list .= $id . "\t" . $file['path'] . PHP_EOL;
                $filesCount++;
            }
        }
        self::put($directory . '/' . self::FILE_LIST, $list);

        $zipCopy = $directory . '/' . basename($zipPath);
        /** hard link - no second copy on the disk; the zip stays when the original expires */
        if (!@link($zipPath, $zipCopy) && !copy($zipPath, $zipCopy)) {
            throw new Exception('Can not copy the backup to ' . $directory);
        }

        $manifest = $info + [
            'sysCompanyId' => $sysCompanyId,
            'date' => date('Ymd'),
            'created' => date('Y-m-d H:i:s'),
            'database' => (string)$db->createCommand('SELECT DATABASE()')->queryScalar(),
            'zip' => ['name' => basename($zipPath), 'sha256' => hash_file('sha256', $zipCopy)],
            'sqlSha256' => hash_file('sha256', $directory . '/' . self::FILE_SQL),
            'filesSha256' => hash_file('sha256', $directory . '/' . self::FILE_LIST),
            'filesCount' => $filesCount,
            'problems' => $plan->problems,
            'keptRows' => $plan->kept,
            'statements' => $statements,
        ];
        self::put($directory . '/' . self::FILE_MANIFEST, Json::encode($manifest));
        return $manifest;
    }

    /**
     * @throws Exception
     */
    public static function put(string $path, string $content): void
    {
        if (file_put_contents($path, $content, LOCK_EX) !== strlen($content)) {
            throw new Exception('Can not write ' . $path);
        }
    }

    /**
     * Rows by table and reason, for the output: ['d3c_company' => ['used by rk_invoice.from_company_id' => 3], ...]
     */
    public static function keptSummary(array $keptRows): array
    {
        return array_map('array_count_values', $keptRows);
    }

    /**
     * Rows to delete by table [table => count]
     */
    public static function deleteSummary(array $statements): array
    {
        $summary = [];
        foreach ($statements as $statement) {
            if ($statement['type'] === 'delete') {
                $summary[$statement['table']] = ($summary[$statement['table']] ?? 0) + $statement['rows'];
            }
        }
        return $summary;
    }
}
