<?php

namespace d3yii2\d3backupmodules\components;

use d3system\helpers\D3FileHelper;
use d3yii2\d3files\components\FileHandler;
use d3yii2\d3files\models\D3files;
use ReflectionException;
use vendor\d3yii2\d3backupmodules\model\D3BackupModule;
use Yii;
use yii\base\Component;
use yii\base\Exception;
use yii\db\Query;
use yii\helpers\VarDumper;

/**
 * Base class for module backup components.
 *
 * Each module that supports backups (e.g. invoices) extends this class and
 * implements compile(). The backup is processed by CommandRunner
 * (yii d3system/d3-component-command d3backupmodules):
 *  1. CommandRunner creates the component with tempDirectory and backupDirectory;
 *  2. calls compile($module) - the component writes index.html into
 *     {runtime}/{tempDirectory}/{folder} and fills $attachments, $folder,
 *     $emailSubject and optionally $emailBody;
 *  3. CommandRunner::createZip() packs the temp folder and attachments into
 *     {runtime}/{backupDirectory}/{folder}.zip and sends the e-mail.
 *
 * SQL data backup (only for archives created by Module::$dataBackupUsername):
 * CommandRunner opens the dump and writes the company data (CompanySqlDump)
 * before compile(); compile() calls createSqlDump() (returns that dump), adds
 * module tables with SqlDump::table() and finishes with finishSqlDump(). data.sql is added
 * to the zip together with index.html.
 *
 * Restorable data backup: the component sets
 * $attachmentsDir = self::ATTACHMENTS_DIR_STORAGE, fills $attachments with
 * addRecordAttachments() (zip: d3files/<Model>/<d3files_id>.<ext>);
 * finishSqlDump() adds the d3files_* rows of these files automatically.
 */
class BackupBase extends Component
{
    public const ATTACHMENTS_DIR_DEFAULT = 'attachments';
    public const ATTACHMENTS_DIR_STORAGE = 'd3files';

    /**
     * @var string directory (relative to runtime) for temporary files of the backup
     */
    public string $tempDirectory = '';

    /**
     * @var string directory (relative to runtime) where finished zip archives are saved
     */
    public string $backupDirectory = '';

    /**
     * @var array record attachments to add to the zip, grouped by record id:
     *      [recordId => [fullFilePath => fileNameInZip, ...], ...]
     *      (see getRecordFiles())
     */
    public array $attachments = [];

    /**
     * @var string directory in the zip for $attachments (see CommandRunner::createZip()):
     *      self::ATTACHMENTS_DIR_DEFAULT - readable names from getRecordFiles();
     *      self::ATTACHMENTS_DIR_STORAGE - storage paths from getRecordStorageFiles(),
     *      for the data backup (files can be copied back to the d3files upload directory).
     */
    public string $attachmentsDir = self::ATTACHMENTS_DIR_DEFAULT;

    /**
     * @var array original file names of $attachments [name in $attachments => d3files.file_name]
     *      (filled by addRecordAttachments(), used by getAttachmentLabel())
     */
    public array $attachmentNames = [];

    /**
     * @var array d3files of $attachments added by addRecordAttachments():
     *      [className => [recordId => [d3files_id => true, ...], ...], ...]
     *      finishSqlDump() writes their d3files_* rows (sqlDumpAttachmentFiles())
     */
    protected array $attachmentFileIds = [];

    /**
     * @var bool full company backup: addRecordAttachments() only registers the
     *      records ($attachmentRecords), CompanyBackup reads the files of all
     *      records together - also deleted links and files missing on disk
     */
    public bool $collectRecordsOnly = false;

    /**
     * @var array records registered by addRecordAttachments() with
     *      $collectRecordsOnly [className => [recordId => true, ...], ...]
     */
    protected array $attachmentRecords = [];

    /**
     * @var string name of the backup folder in tempDirectory, also used as
     *      the zip file name (without .zip). Must be set in compile().
     */
    public string $folder = '';

    /**
     * @var string|null e-mail body. Used only when CommandRunner::$emailBody
     *      is not configured. Nullable so CommandRunner can read it even
     *      when compile() does not set it (an uninitialized typed property
     *      would throw an Error).
     */
    public ?string $emailBody = null;

    /**
     * @var string e-mail subject. Should be set in compile().
     */
    public string $emailSubject = '';

    /**
     * @var array SQL data backup - rows count by table [table => count]
     *      (filled by finishSqlDump(), used for the data backup log)
     */
    public array $sqlStats = [];

    /**
     * @var array SQL data backup - errors by table [table => message]
     */
    public array $sqlErrors = [];

    /**
     * @var SqlDump|null SQL data backup opened by CommandRunner before compile()
     *      (data backup only) - already has the company data (CompanySqlDump).
     *      createSqlDump() returns it, CommandRunner::createZip() adds it as data.sql.
     */
    public ?SqlDump $sqlDump = null;

    /**
     * Prepares the backup data. Overwrite in the module component.
     *
     * Must set $folder, create the backup file(s) with createFile()
     * and fill $attachments and $emailSubject.
     *
     * @param D3BackupModule $module backup request (data: ids, date_from, date_to)
     */
    public function compile(D3BackupModule  $module): void
    {

    }

    /**
     * Creates a unique backup folder / zip file name:
     * {company}-{list}-{dateFrom}-{dateTo}-{random 8 chars}
     *
     * Characters not allowed in file names (e.g. quotes in 'SIA "Firma"')
     * and whitespace are replaced with '_', so the name works on Windows
     * and Linux.
     *
     * @param string $sys_company_name
     * @param string $list_name
     * @param string $date_from
     * @param string $date_to
     * @return string
     */
    public function createFileName(string $sys_company_name, string $list_name, string $date_from, string $date_to):string
    {
        $name = $sys_company_name
            . '-' . $list_name
            . '-' . $date_from
            . '-' . $date_to
            . '-' . substr(md5(uniqid(mt_rand(), true)), 0, 8);
        return preg_replace('/[\\\\\/:*?"<>|\s]+/u', '_', $name);
    }

    /**
     * Saves the backup HTML as {runtime}/{tempDirectory}/{folder}/index.html
     *
     * @param string $folder backup folder name (see createFileName())
     * @param string $html
     * @return string full path of the created file
     * @throws Exception
     */
    public function createFile(string $folder, string $html):string
    {
        return D3FileHelper::filePutContentInRuntime($this->tempDirectory . '/' . $folder, 'index.html', $html);
    }

    /**
     * Returns the SQL data backup.
     * Data backup run by CommandRunner: the dump opened by CommandRunner
     * ($sqlDump, company data already written). Otherwise opens
     * {runtime}/{tempDirectory}/{folder}/data.sql - $folder must be set before.
     *
     * @return SqlDump
     * @throws Exception
     */
    protected function createSqlDump(): SqlDump
    {
        if ($this->sqlDump) {
            return $this->sqlDump;
        }
        if (!$this->folder) {
            throw new Exception('Backup folder is not set');
        }
        $directory = D3FileHelper::getRuntimeDirectoryPath($this->tempDirectory . '/' . $this->folder);
        return new SqlDump($directory . '/data.sql');
    }

    /**
     * Finishes the SQL data backup and saves statistics for the log.
     * Adds the d3files_* rows of the files added with addRecordAttachments()
     * (sqlDumpAttachmentFiles()). Closes the file, except the dump opened by
     * CommandRunner ($sqlDump) - CommandRunner runs the SQL dump extensions
     * (SqlDumpExtensionInterface::end()) and closes it.
     */
    protected function finishSqlDump(SqlDump $dump): void
    {
        if ($this->attachmentFileIds) {
            $this->sqlDumpAttachmentFiles($dump);
        }
        if ($this->sqlDump !== $dump) {
            $dump->close();
        }
        $this->sqlStats = $dump->stats;
        $this->sqlErrors = $dump->errors;
    }



    /**
     * Adds the attached files of one record to $attachments[$recordId]:
     * readable names (getRecordFiles()) or, with
     * $attachmentsDir = self::ATTACHMENTS_DIR_STORAGE, storage paths
     * (getRecordStorageFiles()). Original file names go to $attachmentNames.
     * Set $attachmentsDir before the first call.
     * Can be called for several model classes of the same record (e.g.
     * InvInvoice and InvInvoiceForm): files are added, the sequence number
     * continues, a file already added is skipped (its link is still registered
     * for the SQL data backup).
     *
     * @throws ReflectionException|\yii\db\Exception
     */
    public function addRecordAttachments(string $className, int $recordId): void
    {
        if ($this->collectRecordsOnly) {
            $this->attachmentRecords[$className][$recordId] = true;
            return;
        }
        $storage = $this->attachmentsDir === self::ATTACHMENTS_DIR_STORAGE;
        $files = $this->attachments[$recordId] ?? [];
        $nextNr = count($files) + 1;
        foreach (self::buildRecordFiles($className, $recordId, $storage, $nextNr) as $filePath => [$name, $fileName, $d3filesId]) {
            $this->attachmentFileIds[$className][$recordId][$d3filesId] = true;
            if (isset($files[$filePath])) {
                continue;
            }
            $files[$filePath] = $name;
            $this->attachmentNames[$name] = $fileName;
        }
        $this->attachments[$recordId] = $files;
    }

    /**
     * Link to an attachment from index.html (zip root): {$attachmentsDir}/{name}, url-encoded
     *
     * @param string $name value from $attachments
     */
    public function getAttachmentHref(string $name): string
    {
        $dir = trim($this->attachmentsDir, '/');
        $path = implode('/', array_map('rawurlencode', explode('/', $name)));
        return $dir !== '' ? $dir . '/' . $path : $path;
    }

    /**
     * Original file name of an attachment for index.html
     *
     * @param string $name value from $attachments
     */
    public function getAttachmentLabel(string $name): string
    {
        return $this->attachmentNames[$name] ?? basename($name);
    }

    /**
     * Adds the d3files_* rows of the files added with addRecordAttachments()
     * to the SQL data backup - the rows the storage path of the files is built from:
     *  - d3files: the files;
     *  - d3files_model: the links of the archived records (not deleted) and
     *    all base links (is_file = 1) of the files - like
     *    D3files::fileListForWidget(), also a deleted base link: it decides the
     *    storage directory. One file can be linked to many models (e.g. an
     *    e-mail attachment also linked to an invoice); links to records outside
     *    the archive are not added;
     *  - d3files_model_name: the model names of these links.
     *
     * Called by finishSqlDump(). Every table is written once per dump.
     *
     * @param SqlDump $dump
     */
    protected function sqlDumpAttachmentFiles(SqlDump $dump): void
    {
        $allFileIds = [];
        $recordLinks = ['or'];
        foreach ($this->attachmentFileIds as $className => $records) {
            $fileIds = [];
            foreach ($records as $fileIdList) {
                $fileIds += $fileIdList;
            }
            if (!$fileIds) {
                continue;
            }
            $allFileIds += $fileIds;
            $recordLinks[] = [
                'and',
                [
                    'model_name_id' => (new Query())
                        ->select('id')
                        ->from('d3files_model_name')
                        ->where(['name' => $className]),
                ],
                ['model_id' => array_keys($records)],
                ['d3files_id' => array_keys($fileIds)],
            ];
        }
        if (!$allFileIds) {
            return;
        }
        $allFileIds = array_keys($allFileIds);
        $linkCondition = [
            'or',
            ['and', ['deleted' => 0], $recordLinks],
            ['and', ['is_file' => 1], ['d3files_id' => $allFileIds]],
        ];

        $dump->table('d3files_model_name', [
            'id' => (new Query())
                ->select('model_name_id')
                ->from('d3files_model')
                ->where($linkCondition),
        ]);
        $dump->table('d3files', ['id' => $allFileIds]);
        $dump->table('d3files_model', $linkCondition);
    }

    /**
     * Returns the attached files (d3files) of one record for adding to the zip.
     * Files missing on disk are skipped and logged.
     *
     * @param string $className model class of the record
     * @param int $recordId
     * @return string[] [fullFilePath => '{recordId}_{nr}_{fileName}', ...]
     * @throws ReflectionException|\yii\db\Exception
     */
    public static function getRecordFiles(string $className, int $recordId): array
    {
        return array_map(static function (array $item): string {
            return $item[0];
        }, self::buildRecordFiles($className, $recordId, false));
    }

    /**
     * Returns the attached files (d3files) of one record with the storage path
     * for the zip: '<ModelShortName>/<d3files_id>.<ext>'.
     * With $attachmentsDir = self::ATTACHMENTS_DIR_STORAGE the zip has
     * d3files/<ModelShortName>/<d3files_id>.<ext>.
     * <ModelShortName> is the model of the base link (is_file = 1) - the same
     * directory name as in the d3files upload directory, so the files can be
     * copied back. A file linked to many records has the same path - the zip
     * gets it once.
     * Files missing on disk are skipped and logged.
     *
     * @param string $className model class of the record
     * @param int $recordId
     * @return string[] [fullFilePath => '<ModelShortName>/<d3files_id>.<ext>', ...]
     * @throws ReflectionException|\yii\db\Exception
     */
    public static function getRecordStorageFiles(string $className, int $recordId): array
    {
        return array_map(static function (array $item): string {
            return $item[0];
        }, self::buildRecordFiles($className, $recordId, true));
    }

    /**
     * Existing files of one record with the zip name:
     * [fullFilePath => [zipName, d3files.file_name, d3files.id], ...]
     *  - $storage false: '{recordId}_{nr}_{fileName}' - record id and sequence
     *    number (from $firstNr) keep the names unique in the zip;
     *  - $storage true: '<ModelShortName>/<d3files_id>.<ext>' of the base link.
     *
     * @throws ReflectionException|\yii\db\Exception
     */
    private static function buildRecordFiles(string $className, int $recordId, bool $storage, int $firstNr = 1): array
    {
        $files = [];
        $i = $firstNr;
        foreach (self::getRecordFilePaths($className, $recordId) as $filePath => $file) {
            if ($storage) {
                $name = self::modelShortName($file['className']) . '/' . basename($filePath);
            } else {
                $name = $recordId . '_' . $i . '_' . $file['file_name'];
                $i++;
            }
            $files[$filePath] = [$name, $file['file_name'], (int)$file['id']];
        }
        return $files;
    }

    /**
     * Existing files of one record: [fullFilePath => row of D3files::fileListForWidget()]
     * Files missing on disk are skipped and logged.
     *
     * @throws ReflectionException|\yii\db\Exception
     */
    private static function getRecordFilePaths(string $className, int $recordId): array
    {
        $files = [];
        foreach (D3files::fileListForWidget($className, $recordId, true) as $file) {
            $fileHandler = new FileHandler([
                'model_name' => $file['className'],
                'model_id' => $file['id'],
                'file_name' => $file['file_name']
            ]);
            $filePath = $fileHandler->getFilePath();
            if (file_exists($filePath)) {
                $files[$filePath] = $file;
            } else {
                Yii::error(
                    'Neatrada failu: ' . VarDumper::dumpAsString($file) . PHP_EOL .
                    ';  Path: ' . $filePath
                );
            }
        }
        return $files;
    }

    /**
     * Class name without namespace (d3files upload sub directory name)
     */
    protected static function modelShortName(string $className): string
    {
        $pos = strrpos($className, '\\');
        return $pos === false ? $className : substr($className, $pos + 1);
    }

}
