<?php

namespace d3yii2\d3backupmodules\components;

use d3yii2\d3files\components\FileHandler;
use Throwable;
use Yii;
use yii\base\Exception;
use yii\db\Connection;
use yii\db\Query;
use yii\helpers\FileHelper;
use yii\helpers\Json;
use ZipArchive;

/**
 * Deletes a system company with the files of its full backup (CompanyDeleteFiles).
 *
 *  1. check() - nothing is changed: the directory, checksums, the zip; no problems in
 *     the backup; the rows are exactly as in the backup, no new rows or references;
 *  2. deleteRecords() - delete_recods.sql in one transaction, every statement must
 *     change exactly the expected number of rows. Before the commit check() runs again on
 *     another connection: what others have committed since the first check (while the
 *     operator was confirming) - a changed row, a new role of a user in another company.
 *     Otherwise everything is rolled back;
 *  3. deleteFiles() - after the commit, only files whose d3files row is gone.
 */
class CompanyDelete
{
    /** @var array CompanyDeleteFiles manifest */
    public array $manifest = [];

    private string $directory;
    private int $sysCompanyId;
    private string $ymd;
    private Connection $db;
    private TableKey $tableKey;
    private array $rules;
    private string $logFile;

    /** @var resource|null one run per directory */
    private $lock;

    /**
     * @param CommandRunner $runner configuration of the full company backup
     * @throws Exception
     */
    public function __construct(CommandRunner $runner, int $sysCompanyId, string $ymd)
    {
        if (!preg_match('/^\d{8}$/', $ymd)) {
            throw new Exception('Date must be YYYYMMDD');
        }
        $this->sysCompanyId = $sysCompanyId;
        $this->ymd = $ymd;
        $this->db = Yii::$app->db;
        $this->directory = CompanyDeleteFiles::directoryPath($runner->backupDirectory, $sysCompanyId, $ymd);
        $this->tableKey = new TableKey($this->db, $runner->companyTableKeys);
        $this->rules = $runner->companyDeleteRules;
        $this->logFile = Yii::getAlias($runner->companyDeleteLogFile);
    }

    /**
     * Records are deleted, but the run may have stopped before the files were.
     *
     * The state file is written before the commit, so the database decides: when the run
     * was killed between them, the records are still there - the file is removed and the
     * delete starts from the beginning. Only id keys are compared: a row with another key
     * (e.g. company_id of a partner that stays) can be created again after the delete.
     *
     * @throws Exception
     */
    public function isRecordsDeleted(): bool
    {
        if (!is_file($this->path(CompanyDeleteFiles::FILE_STATE))) {
            return false;
        }
        foreach ($this->manifest['statements'] as $statement) {
            if ($statement['type'] === 'delete'
                && $this->tableKey->columns($statement['table']) === ['id']
                && (new Query())
                ->from($statement['table'])
                ->where($this->tableKey->sqlCondition($statement['table'], $statement['keys']))
                ->exists($this->db)
            ) {
                $this->log('deleted.json removed: the records are in the database (' . $statement['table'] . ')');
                unlink($this->path(CompanyDeleteFiles::FILE_STATE));
                return false;
            }
        }
        return true;
    }

    /**
     * Reads the manifest and checks the files of the directory
     *
     * @throws Exception
     */
    public function load(): void
    {
        foreach ([CompanyDeleteFiles::FILE_MANIFEST, CompanyDeleteFiles::FILE_SQL, CompanyDeleteFiles::FILE_LIST] as $file) {
            if (!is_file($this->path($file))) {
                throw new Exception('File not found: ' . $this->path($file));
            }
        }
        $this->lock = fopen($this->path(CompanyDeleteFiles::FILE_MANIFEST), 'rb');
        if (!$this->lock || !flock($this->lock, LOCK_EX | LOCK_NB)) {
            throw new Exception('Another company-delete is running with ' . $this->directory);
        }
        $manifest = Json::decode(file_get_contents($this->path(CompanyDeleteFiles::FILE_MANIFEST)));
        $sqlFile = $this->path(CompanyDeleteFiles::FILE_SQL);
        $firstLine = trim((string)strtok(file_get_contents($sqlFile, false, null, 0, 200), "\n"));
        if ((int)$manifest['sysCompanyId'] !== $this->sysCompanyId
            || $manifest['date'] !== $this->ymd
            || $firstLine !== '-- sys_company_id: ' . $this->sysCompanyId
        ) {
            throw new Exception('The files belong to another company or date');
        }
        if ($manifest['database'] !== (string)$this->db->createCommand('SELECT DATABASE()')->queryScalar()) {
            throw new Exception('The backup is from another database: ' . $manifest['database']);
        }
        $zip = $this->path(basename($manifest['zip']['name']));
        if (!is_file($zip)) {
            throw new Exception('Backup zip not found: ' . $zip);
        }
        foreach ([
            $sqlFile => $manifest['sqlSha256'],
            $this->path(CompanyDeleteFiles::FILE_LIST) => $manifest['filesSha256'],
            $zip => $manifest['zip']['sha256'],
        ] as $path => $hash) {
            if (!hash_equals($hash, hash_file('sha256', $path))) {
                throw new Exception('File is changed after the backup: ' . $path);
            }
        }
        $this->manifest = $manifest;
        $this->checkZip($zip);
    }

    /**
     * Compares the database with the backup
     *
     * @param Connection|null $db another connection, see deleteRecords()
     * @return string[] reasons why the company can not be deleted; empty - can be
     * @throws \Exception
     */
    public function check(?Connection $db = null): array
    {
        $db = $db ?? $this->db;
        $errors = $this->manifest['problems'];
        $rows = [];
        foreach ($this->manifest['statements'] as $statement) {
            if ($statement['type'] !== 'delete') {
                continue;
            }
            $table = $statement['table'];
            $hashes = [];
            foreach ((new Query())->from($table)
                ->where($this->tableKey->sqlCondition($table, $statement['keys']))
                ->all($db) as $row
            ) {
                $hash = TableKey::rowHash($row);
                $hashes[] = $hash;
                $key = $this->tableKey->key($table, $row);
                $rows[$table][$key] = ($rows[$table][$key] ?? '') . $hash;
            }
            if (count($hashes) !== $statement['rows']
                || ($statement['hash'] !== null && TableKey::rowsHash($hashes) !== $statement['hash'])
            ) {
                $errors[] = $table . ': rows are changed or deleted after the backup';
            }
        }

        /** the same rules on the current data: new references to the rows */
        $plan = new CompanyDeletePlan($db, $this->tableKey, $this->sysCompanyId, $this->rules);
        $plan->build($rows);
        foreach (CompanyDeleteFiles::keptSummary($plan->kept) as $table => $reasons) {
            foreach ($reasons as $reason => $count) {
                $errors[] = $table . ': ' . $count . ' rows can not be deleted any more - ' . $reason;
            }
        }
        $plan->delete = $rows;
        $plan->kept = $this->manifest['keptRows'];
        foreach ($plan->uncoveredRows() as $column => $count) {
            $errors[] = $column . ': ' . $count . ' rows are not in the backup';
        }
        return array_values(array_unique($errors));
    }

    /**
     * Runs delete_recods.sql in one transaction
     *
     * @param bool $dryRun true - roll back at the end
     * @return int[] deleted rows by table
     * @throws Throwable
     */
    public function deleteRecords(bool $dryRun): array
    {
        $statements = $this->manifest['statements'];
        $deleted = [];
        $nr = 0;
        $transaction = $this->db->beginTransaction();
        try {
            $file = fopen($this->path(CompanyDeleteFiles::FILE_SQL), 'rb');
            while (($line = fgets($file)) !== false) {
                $line = rtrim($line, "\r\n");
                /** the transaction is started here, checked before the commit */
                if ($line === '' || strpos($line, '-- ') === 0 || $line === 'START TRANSACTION;' || $line === 'COMMIT;') {
                    continue;
                }
                $statement = $statements[$nr] ?? null;
                $start = $statement
                    ? ($statement['type'] === 'delete' ? 'DELETE FROM ' : 'UPDATE ') . $this->db->quoteTableName($statement['table']) . ' '
                    : '';
                if (!$statement || strpos($line, $start) !== 0) {
                    throw new Exception('Unexpected statement: ' . substr($line, 0, 100));
                }
                /** pdo->exec: the text is executed as it is, without parameters and name quoting */
                $rows = $this->db->pdo->exec($line);
                if ($rows !== $statement['rows']) {
                    throw new Exception($statement['table'] . ': expected ' . $statement['rows'] . ' rows, got ' . var_export($rows, true));
                }
                if ($statement['type'] === 'delete') {
                    $deleted[$statement['table']] = ($deleted[$statement['table']] ?? 0) + $rows;
                }
                $nr++;
            }
            fclose($file);
            if ($nr !== count($statements)) {
                throw new Exception('Not all statements are executed');
            }
            /**
             * The deleted rows are locked now. The other connection does not see this
             * transaction, only the data committed by others.
             */
            $connection = clone $this->db;
            $errors = $this->check($connection);
            $connection->close();
            if ($errors) {
                throw new Exception('The data has changed, nothing is deleted: ' . implode('; ', $errors));
            }
            if ($dryRun) {
                $transaction->rollBack();
                return $deleted;
            }
            /** written before the commit: a deleted company's directory must never be overwritten */
            $this->writeState(['recordsDeleted' => date('Y-m-d H:i:s'), 'rows' => $deleted]);
            /** a failed commit may have reached the server: the state file stays, isRecordsDeleted() decides in the next run */
            $transaction->commit();
        } catch (Throwable $e) {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
            $this->log('FAILED: ' . $e->getMessage());
            throw $e;
        }
        $this->log('records deleted: ' . array_sum($deleted) . ' (' . Json::encode($deleted) . ')');
        if (Yii::$app->has('authManager') && method_exists(Yii::$app->authManager, 'invalidateCache')) {
            Yii::$app->authManager->invalidateCache();
        }
        return $deleted;
    }

    /**
     * Deletes the files of del_d3files.txt whose d3files row does not exist any more
     *
     * @return array ['deleted' => int, 'missing' => int, 'skipped' => string[]]
     * @throws Exception
     */
    public function deleteFiles(): array
    {
        if (!$this->isRecordsDeleted()) {
            throw new Exception('Records are not deleted');
        }
        $result = ['deleted' => 0, 'missing' => 0, 'skipped' => []];
        foreach (array_chunk($this->readFileList(), 1000, true) as $files) {
            $ids = array_keys($files);
            $used = array_flip(array_merge(
                (new Query())->select('id')->from('d3files')->where(['id' => $ids])->column($this->db),
                (new Query())->select('d3files_id')->from('d3files_model')->where(['d3files_id' => $ids])->column($this->db)
            ));
            foreach ($files as $id => $path) {
                if (isset($used[$id])) {
                    $result['skipped'][] = $path . ' - still used';
                } elseif (!$this->isStoragePath($id, $path)) {
                    $result['skipped'][] = $path . ' - not in the d3files directory of the company';
                } elseif (!is_file($path)) {
                    $result['missing']++;
                } elseif (@unlink($path)) {
                    $result['deleted']++;
                } else {
                    $result['skipped'][] = $path . ' - can not delete';
                }
            }
        }
        $state = Json::decode(file_get_contents($this->path(CompanyDeleteFiles::FILE_STATE)));
        $state['filesDeleted'] = date('Y-m-d H:i:s');
        $state['files'] = $result;
        $this->writeState($state);
        $this->log('files deleted: ' . $result['deleted'] . ', missing: ' . $result['missing'] . ', skipped: ' . count($result['skipped']));
        return $result;
    }

    /**
     * Every file to delete must be in the backup
     *
     * @throws Exception
     */
    private function checkZip(string $zipPath): void
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true || $zip->locateName('data.sql') === false) {
            throw new Exception('Backup zip is not valid: ' . $zipPath);
        }
        foreach ($this->readFileList() as $path) {
            $name = BackupBase::ATTACHMENTS_DIR_STORAGE . '/' . basename(dirname($path)) . '/' . basename($path);
            if ($zip->locateName($name) === false) {
                throw new Exception('File is not in the backup: ' . $name);
            }
        }
        $zip->close();
    }

    /**
     * @return string[] [d3files.id => full path]
     * @throws Exception
     */
    private function readFileList(): array
    {
        $files = [];
        foreach (file($this->path(CompanyDeleteFiles::FILE_LIST), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $parts = explode("\t", $line, 2);
            if (count($parts) !== 2 || !ctype_digit($parts[0])) {
                throw new Exception('Wrong line in ' . CompanyDeleteFiles::FILE_LIST . ': ' . $line);
            }
            $files[(int)$parts[0]] = $parts[1];
        }
        return $files;
    }

    /**
     * Is it <d3files upload directory of the model>/<d3files.id>.<ext>
     * (the upload directory depends on the active company - set by the caller)
     */
    private function isStoragePath(int $id, string $path): bool
    {
        return strpos(basename($path), $id . '.') === 0
            && dirname($path) === rtrim(FileHandler::getUploadDirPath(basename(dirname($path))), '/');
    }

    private function path(string $file): string
    {
        return $this->directory . '/' . $file;
    }

    /**
     * @throws Exception
     */
    private function writeState(array $state): void
    {
        CompanyDeleteFiles::put($this->path(CompanyDeleteFiles::FILE_STATE), Json::encode($state));
    }

    public function log(string $message): void
    {
        $line = implode(' | ', [
            date('Y-m-d H:i:s'),
            'sys_company_id=' . $this->sysCompanyId,
            'backup=' . basename($this->directory),
            'os_user=' . (function_exists('posix_geteuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '') : get_current_user()),
            str_replace(["\r", "\n"], ' ', $message),
        ]);
        Yii::info($line, 'd3backupmodules.companyDelete');
        FileHelper::createDirectory(dirname($this->logFile));
        file_put_contents($this->logFile, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
    }
}
