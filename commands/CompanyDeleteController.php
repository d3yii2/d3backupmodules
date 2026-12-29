<?php

namespace d3yii2\d3backupmodules\commands;

use d3yii2\d3backupmodules\components\CommandRunner;
use d3yii2\d3backupmodules\components\CompanyContext;
use d3yii2\d3backupmodules\components\CompanyDelete;
use d3yii2\d3backupmodules\components\CompanyDeleteFiles;
use Throwable;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Deletes a system company: records and d3files listed in its full backup.
 *
 * Console config controllerMap:
 *  'company-delete' => 'd3yii2\d3backupmodules\commands\CompanyDeleteController'
 * Usage:
 *  yii company-delete <sysCompanyId> <YYYYMMDD> --dry-run
 *  yii company-delete <sysCompanyId> <YYYYMMDD>
 */
class CompanyDeleteController extends Controller
{
    /** @var bool all checks and the DELETE statements, rolled back at the end; files are not touched */
    public $dryRun = false;

    /** @var string console component with the backup configuration */
    public $component = 'd3backupmodules';

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['dryRun']);
    }

    /**
     * Deletes the company with the backup of the date
     *
     * @param int $sysCompanyId d3c_company.id
     * @param string $ymd date of the backup directory delSysCompany<sysCompanyId><YYYYMMDD>
     */
    public function actionIndex(int $sysCompanyId, string $ymd): int
    {
        /** @var CommandRunner $runner */
        $runner = Yii::$app->get($this->component);
        try {
            /** the d3files directory depends on the active company */
            CompanyContext::activate($sysCompanyId);
            $delete = new CompanyDelete($runner, $sysCompanyId, $ymd);
            $delete->load();
            if ($delete->isRecordsDeleted()) {
                return $this->continueFiles($delete, $sysCompanyId);
            }
            if ($errors = $delete->check()) {
                $this->stderr('The company can not be deleted with this backup:' . PHP_EOL
                    . ' - ' . implode(PHP_EOL . ' - ', $errors) . PHP_EOL
                    . 'Fix the reasons or create a new backup: yii company-backup ' . $sysCompanyId . PHP_EOL);
                return ExitCode::DATAERR;
            }
            $this->printSummary($delete->manifest);
            if ($this->dryRun) {
                $rows = $delete->deleteRecords(true);
                $this->stdout('DRY RUN: ' . array_sum($rows) . ' rows deleted and rolled back. Nothing is changed.' . PHP_EOL);
                return ExitCode::OK;
            }
            if (!$this->confirmId($sysCompanyId)) {
                $this->stdout('Cancelled' . PHP_EOL);
                return ExitCode::NOPERM;
            }
            $rows = $delete->deleteRecords(false);
            $this->stdout('Records deleted: ' . array_sum($rows) . PHP_EOL);
            return $this->deleteFiles($delete);
        } catch (Throwable $e) {
            Yii::error(['msg' => 'Company delete failed', 'exception' => $e, 'sysCompanyId' => $sysCompanyId, 'date' => $ymd], __METHOD__);
            $this->stderr($e->getMessage() . PHP_EOL);
            return ExitCode::SOFTWARE;
        } finally {
            CompanyContext::restore();
        }
    }

    private function continueFiles(CompanyDelete $delete, int $sysCompanyId): int
    {
        $this->stdout('The records are already deleted, only the files are left.' . PHP_EOL);
        if ($this->dryRun || !$this->confirmId($sysCompanyId)) {
            return ExitCode::OK;
        }
        return $this->deleteFiles($delete);
    }

    private function deleteFiles(CompanyDelete $delete): int
    {
        $files = $delete->deleteFiles();
        $this->stdout('Files deleted: ' . $files['deleted'] . ', not found: ' . $files['missing'] . PHP_EOL);
        foreach ($files['skipped'] as $file) {
            $this->stderr('Skipped: ' . $file . PHP_EOL);
        }
        return $files['skipped'] ? ExitCode::IOERR : ExitCode::OK;
    }

    /**
     * The company id must be typed - also --interactive=0 does not delete anything
     */
    private function confirmId(int $sysCompanyId): bool
    {
        return $this->interactive
            && trim((string)$this->prompt('This can not be undone. Type the company id to delete:')) === (string)$sysCompanyId;
    }

    private function printSummary(array $manifest): void
    {
        $this->stdout('Company: ' . $manifest['companyName'] . ' (' . $manifest['sysCompanyId'] . '), backup: '
            . $manifest['created'] . ', ' . $manifest['zip']['name'] . PHP_EOL . PHP_EOL . 'Rows to delete:' . PHP_EOL);
        $summary = CompanyDeleteFiles::deleteSummary($manifest['statements']);
        ksort($summary);
        foreach ($summary as $table => $count) {
            $this->stdout('  ' . $table . ': ' . $count . PHP_EOL);
        }
        $this->stdout('Files to delete: ' . $manifest['filesCount'] . PHP_EOL);
        if ($manifest['missingFiles'] ?? 0) {
            $this->stdout('Files NOT in the backup (not found on the disk), their records will be deleted: '
                . $manifest['missingFiles'] . ', with a not deleted link: ' . $manifest['missingLiveFiles'] . PHP_EOL);
        }
        $this->stdout(PHP_EOL . 'Rows that stay:' . PHP_EOL);
        foreach (CompanyDeleteFiles::keptSummary($manifest['keptRows']) as $table => $reasons) {
            foreach ($reasons as $reason => $count) {
                $this->stdout('  ' . $table . ': ' . $count . ' - ' . $reason . PHP_EOL);
            }
        }
        foreach ($manifest['notDeleted'] ?? [] as $table => $reason) {
            $this->stdout('  ' . $table . ' - ' . $reason . PHP_EOL);
        }
        $this->stdout(PHP_EOL);
    }
}
