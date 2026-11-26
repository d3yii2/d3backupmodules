<?php

namespace d3yii2\d3backupmodules\components;

use vendor\d3yii2\d3backupmodules\model\D3BackupModule;
use Yii;
use yii\base\Exception;
use yii\db\Query;

/**
 * Full backup of all data of one system company.
 *
 * Request: yii company-backup <sysCompanyId> (D3BackupModule::createCompanyEntry()),
 * processed by CommandRunner like the module archives (always a data backup).
 * CommandRunner passes its configuration:
 *  - $components = CommandRunner::$companyBackupComponents - module backup
 *    components (BackupBase + CompanyBackupInterface), run in this order;
 *  - $sqlDumps = CommandRunner::$companySqlDumps - shared SQL parts called once,
 *    e.g. [InvCompanySqlDump::class, 'dump'].
 *
 * Zip: index.html (record and row counts), data.sql (company data, shared parts,
 * module data, d3files_* rows), d3files/<Model>/<d3files_id>.<ext>.
 */
class CompanyBackup extends BackupBase
{
    /**
     * @var string[] module backup component classes (BackupBase + CompanyBackupInterface)
     */
    public array $components = [];

    /**
     * @var callable[] shared SQL parts, each called once: function (SqlDump $dump, int $sysCompanyId)
     */
    public array $sqlDumps = [];

    /**
     * @var array records count by component [componentClass => count]
     */
    public array $componentRecords = [];

    /**
     * @param D3BackupModule $module
     * @throws Exception
     */
    public function compile(D3BackupModule $module): void
    {
        $sysCompanyId = (int)$module->sys_company_id;
        if (!$this->components) {
            throw new Exception('CommandRunner::$companyBackupComponents is not configured');
        }
        $companyName = (string)(new Query())
            ->select('name')
            ->from('d3c_company')
            ->where(['id' => $sysCompanyId])
            ->scalar();
        $date = date('Y-m-d');
        $this->folder = $this->createFileName($companyName, 'Company', $date, $date);
        $this->attachmentsDir = self::ATTACHMENTS_DIR_STORAGE;

        $dump = $this->createSqlDump();
        try {
            /** not run by CommandRunner - company data here */
            if ($this->sqlDump !== $dump) {
                CompanySqlDump::dump($dump, $sysCompanyId);
            }
            foreach ($this->sqlDumps as $sqlDump) {
                if (!is_callable($sqlDump)) {
                    throw new Exception('Uncallable company SQL dump: ' . json_encode($sqlDump));
                }
                $sqlDump($dump, $sysCompanyId);
            }
            foreach ($this->components as $componentClass) {
                $component = new $componentClass([
                    'tempDirectory' => $this->tempDirectory,
                    'backupDirectory' => $this->backupDirectory,
                    'attachmentsDir' => self::ATTACHMENTS_DIR_STORAGE,
                ]);
                if (!$component instanceof BackupBase || !$component instanceof CompanyBackupInterface) {
                    throw new Exception($componentClass . ' must extend BackupBase and implement CompanyBackupInterface');
                }
                Yii::info('Company backup ' . $sysCompanyId . ': ' . $componentClass, 'd3backupmodules');
                $this->componentRecords[$componentClass] = $component->compileCompany($dump, $sysCompanyId);
                $this->mergeAttachments($componentClass, $component);
                unset($component);
            }
        } finally {
            $this->finishSqlDump($dump);
        }

        $this->emailSubject = 'Uzņēmuma "' . $companyName . '" datu backups ' . date('d.m.Y') . ' izveidots';
        $this->createFile($this->folder, Yii::$app->view->render(
            '@vendor/d3yii2/d3backupmodules/views/company-backup/index',
            [
                'companyName' => $companyName,
                'sysCompanyId' => $sysCompanyId,
                'componentRecords' => $this->componentRecords,
                'sqlStats' => $this->sqlStats,
                'sqlErrors' => $this->sqlErrors,
                'filesCount' => count($this->attachmentNames),
            ]
        ));
    }

    /**
     * Takes the attachments of a module component: zip files and the d3files
     * for sqlDumpAttachmentFiles() (finishSqlDump()).
     * Keys of $attachments get the component class - record ids of different
     * modules can be equal.
     */
    private function mergeAttachments(string $componentClass, BackupBase $component): void
    {
        foreach ($component->attachments as $recordId => $files) {
            $this->attachments[$componentClass . ':' . $recordId] = $files;
        }
        $this->attachmentNames += $component->attachmentNames;
        foreach ($component->attachmentFileIds as $className => $records) {
            foreach ($records as $recordId => $fileIds) {
                $this->attachmentFileIds[$className][$recordId] =
                    ($this->attachmentFileIds[$className][$recordId] ?? []) + $fileIds;
            }
        }
    }
}
