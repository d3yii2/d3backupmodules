<?php

namespace d3yii2\d3backupmodules\components;

use d3yii2\d3files\components\FileHandler;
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

    /** @var string d3c_company.name of the company */
    public string $companyName = '';

    /**
     * @var callable[] shared SQL parts, each called once: function (SqlDump $dump, int $sysCompanyId)
     */
    public array $sqlDumps = [];

    /**
     * @var array[] tables without a component (CommandRunner::$companyTables), see CompanyTablesDump
     */
    public array $tables = [];

    /**
     * @var array records with files besides the components [model class => table | ['table', 'where']]
     *      (CommandRunner::$companyFileModels): files of the written rows of the table
     */
    public array $fileModels = [];

    /**
     * @var array files of the backup [d3files.id => ['path' => full path, 'name' => '<Model>/<id>.<ext>']]
     */
    public array $companyFiles = [];

    /**
     * @var array d3files.id of files that are not on the disk [id => has a not deleted link]
     */
    public array $missingFiles = [];

    /**
     * @var int file links of records excluded by the 'where' of $fileModels (shared with other
     *      companies): neither backed up nor deleted
     */
    public int $excludedFileLinks = 0;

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
        $companyName = $this->companyName = (string)(new Query())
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
                    'collectRecordsOnly' => true,
                ]);
                if (!$component instanceof BackupBase || !$component instanceof CompanyBackupInterface) {
                    throw new Exception($componentClass . ' must extend BackupBase and implement CompanyBackupInterface');
                }
                Yii::info('Company backup ' . $sysCompanyId . ': ' . $componentClass, 'd3backupmodules');
                $this->componentRecords[$componentClass] = $component->compileCompany($dump, $sysCompanyId);
                foreach ($component->attachmentRecords as $className => $records) {
                    $this->attachmentRecords[$className] = ($this->attachmentRecords[$className] ?? []) + $records;
                }
                unset($component);
            }
            CompanyTablesDump::dump($dump, $sysCompanyId, $this->tables, false);
            foreach ($this->fileModels as $className => $config) {
                $this->attachmentRecords[$className] = ($this->attachmentRecords[$className] ?? [])
                    + array_fill_keys($this->fileModelIds($dump, $sysCompanyId, $className, $config), true);
            }
            $this->dumpFiles($dump);
            CompanyTablesDump::dump($dump, $sysCompanyId, $this->tables, true);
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
                'filesCount' => count($this->companyFiles),
                'missingFiles' => $this->missingFiles,
            ]
        ));
    }

    /**
     * @param string $className model class
     * @param string|array $config see $fileModels
     * @return array record ids
     */
    private function fileModelIds(SqlDump $dump, int $sysCompanyId, string $className, $config): array
    {
        $table = is_array($config) ? $config['table'] : $config;
        $ids = array_keys($dump->getRows()[$table] ?? []);
        if (!is_array($config)) {
            return $ids;
        }
        $result = [];
        foreach (array_chunk($ids, CompanyTablesDump::$chunkSize) as $chunk) {
            $result[] = $taken = (new Query())
                ->select('id')
                ->from($table)
                ->where(['id' => $chunk])
                ->andWhere($config['where']($sysCompanyId))
                ->column();
            $this->excludedFileLinks += (int)(new Query())
                ->from(['m' => 'd3files_model'])
                ->innerJoin(['n' => 'd3files_model_name'], 'n.id = m.model_name_id')
                ->where(['n.name' => $className, 'm.model_id' => array_values(array_diff($chunk, $taken))])
                ->count();
        }
        return array_merge([], ...$result);
    }

    /**
     * Files of the registered records ($attachmentRecords): d3files_* rows and the
     * physical files. Unlike the module archives also deleted links and files
     * missing on the disk ($missingFiles) - after the company is deleted nothing
     * may be left of them.
     * Links are of the registered records plus the base links (is_file = 1) that
     * decide the storage directory. A base link of another record is only backed
     * up, never deleted - so the file stays too (CompanyDeletePlan).
     */
    private function dumpFiles(SqlDump $dump): void
    {
        $ownLinks = [];
        $baseLinks = [];
        $fileIds = [];
        foreach ($this->attachmentRecords as $className => $records) {
            foreach (array_chunk(array_keys($records), CompanyTablesDump::$chunkSize) as $recordIds) {
                foreach ((new Query())
                    ->select(['m.id', 'm.d3files_id', 'm.deleted'])
                    ->from(['m' => 'd3files_model'])
                    ->innerJoin(['n' => 'd3files_model_name'], 'n.id = m.model_name_id')
                    ->where(['n.name' => $className, 'm.model_id' => $recordIds])
                    ->all() as $link
                ) {
                    $ownLinks[$link['id']] = true;
                    $fileIds[$link['d3files_id']] = !empty($fileIds[$link['d3files_id']]) || !$link['deleted'];
                }
            }
        }
        /** dictionary of the model names - needed for the restore, never deleted */
        $dump->table('d3files_model_name');
        $dump->protect('d3files_model_name');
        foreach (array_chunk(array_keys($fileIds), CompanyTablesDump::$chunkSize) as $ids) {
            $dump->table('d3files', ['id' => $ids]);
            foreach ((new Query())
                ->select(['m.id', 'fileId' => 'f.id', 'f.file_name', 'className' => 'n.name'])
                ->from(['m' => 'd3files_model'])
                ->innerJoin(['f' => 'd3files'], 'f.id = m.d3files_id')
                ->innerJoin(['n' => 'd3files_model_name'], 'n.id = m.model_name_id')
                ->where(['m.is_file' => 1, 'm.d3files_id' => $ids])
                ->all() as $base
            ) {
                $baseLinks[$base['id']] = true;
                $this->addCompanyFile($base, $fileIds[$base['fileId']]);
            }
        }
        foreach (array_chunk(array_keys($ownLinks + $baseLinks), CompanyTablesDump::$chunkSize) as $ids) {
            $dump->table('d3files_model', ['id' => $ids]);
        }
        $dump->protect('d3files_model', array_keys(array_diff_key($baseLinks, $ownLinks)));
        $this->missingFiles += array_diff_key($fileIds, $this->companyFiles);
        if ($live = count(array_filter($this->missingFiles))) {
            Yii::error('Company backup: ' . $live . ' files with a not deleted link are not on the disk', 'd3backupmodules');
        }
    }

    /**
     * @param array $base base link: fileId, file_name, className
     */
    private function addCompanyFile(array $base, bool $live): void
    {
        $id = (int)$base['fileId'];
        if (pathinfo($base['file_name'], PATHINFO_EXTENSION) === '' || !class_exists($base['className'])) {
            $this->missingFiles[$id] = $live;
            return;
        }
        $path = (new FileHandler([
            'model_name' => $base['className'],
            'model_id' => $id,
            'file_name' => $base['file_name'],
        ]))->getFilePath();
        if (!is_file($path)) {
            $this->missingFiles[$id] = $live;
            return;
        }
        $name = self::modelShortName($base['className']) . '/' . basename($path);
        $this->companyFiles[$id] = ['path' => $path, 'name' => $name];
        $this->attachments['files'][$path] = $name;
    }
}
