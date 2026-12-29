<?php

namespace utest;

use d3yii2\d3backupmodules\components\CommandRunner;
use d3yii2\d3backupmodules\components\CompanyContext;
use d3yii2\d3backupmodules\components\CompanyDelete;
use d3yii2\d3backupmodules\components\CompanyDeleteFiles;
use d3yii2\d3files\components\FileHandler;
use PHPUnit\Framework\TestCase;
use Yii;
use yii\db\Query;
use yii\helpers\FileHelper;
use yii\helpers\Json;
use ZipArchive;

/**
 * Works in its own runtime directory with a d3files.id that does not exist; the
 * database is only read: no statement of the tests matches a row.
 */
class CompanyDeleteTest extends TestCase
{
    private const DIRECTORY = 'archives_unit_test';
    private const FILE_ID = 4000000000;
    private const YMD = '20200101';

    private int $companyId;
    private string $directory;
    private string $uploadDir;
    private string $filePath;
    private bool $uploadDirCreated;

    protected function setUp(): void
    {
        $this->companyId = (int)(new Query())->select('sys_company_id')->from('auth_assignment')
            ->where(['not', ['sys_company_id' => null]])->max('sys_company_id');
        CompanyContext::activate($this->companyId);
        $this->directory = Yii::$app->runtimePath . '/' . self::DIRECTORY . '/'
            . CompanyDeleteFiles::directoryName($this->companyId, self::YMD);
        FileHelper::createDirectory($this->directory);
        $this->uploadDir = FileHandler::getUploadDirPath('UnitTestModel');
        $this->uploadDirCreated = !is_dir($this->uploadDir);
        FileHelper::createDirectory($this->uploadDir);
        $this->filePath = $this->uploadDir . '/' . self::FILE_ID . '.pdf';
        file_put_contents($this->filePath, 'test');
    }

    protected function tearDown(): void
    {
        if (is_file($this->filePath)) {
            unlink($this->filePath);
        }
        if ($this->uploadDirCreated) {
            /** only the empty directories created by the test */
            for ($dir = $this->uploadDir, $i = 0; $i < 3 && @rmdir($dir); $i++) {
                $dir = dirname($dir);
            }
        }
        FileHelper::removeDirectory(Yii::$app->runtimePath . '/' . self::DIRECTORY);
        CompanyContext::restore();
    }

    public function testFilesOfCompanyThatIsNotListedAreInItsOwnDirectory(): void
    {
        $original = Yii::$app->SysCmp;
        CompanyContext::activate(999999);
        $directory = FileHandler::getUploadDirPath('UnitTestModel');
        $this->assertFalse(Yii::$app->SysCmp->setActiveId($this->companyId), 'the company can not be changed');
        $this->assertNotSame($this->uploadDir, $directory);
        $this->assertStringContainsString('999999', $directory);
        CompanyContext::restore();
        $this->assertNotSame($original, Yii::$app->SysCmp);
    }

    private function runner(): CommandRunner
    {
        return new CommandRunner([
            'backupDirectory' => self::DIRECTORY,
            'tempDirectory' => self::DIRECTORY,
            'emailFrom' => '',
            'emailBody' => '',
            'archivesPerRun' => 1,
            'companyDeleteLogFile' => '@runtime/' . self::DIRECTORY . '/log.log',
        ]);
    }

    private function writeBackup(string $list, array $manifest = [], string $sql = ''): void
    {
        file_put_contents($this->directory . '/delete_recods.sql', '-- sys_company_id: ' . $this->companyId . PHP_EOL
            . ($sql === '' ? '' : $sql . PHP_EOL));
        file_put_contents($this->directory . '/del_d3files.txt', $list);
        $zip = new ZipArchive();
        $zip->open($this->directory . '/backup.zip', ZipArchive::CREATE);
        $zip->addFromString('data.sql', '--');
        $zip->addFromString('d3files/UnitTestModel/' . self::FILE_ID . '.pdf', 'test');
        $zip->close();
        file_put_contents($this->directory . '/manifest.json', Json::encode($manifest + [
            'sysCompanyId' => $this->companyId,
            'date' => self::YMD,
            'database' => Yii::$app->db->createCommand('SELECT DATABASE()')->queryScalar(),
            'zip' => ['name' => 'backup.zip', 'sha256' => hash_file('sha256', $this->directory . '/backup.zip')],
            'sqlSha256' => hash_file('sha256', $this->directory . '/delete_recods.sql'),
            'filesSha256' => hash_file('sha256', $this->directory . '/del_d3files.txt'),
            'problems' => [],
            'keptRows' => [],
            'statements' => [],
        ]));
    }

    private function load(): CompanyDelete
    {
        $delete = new CompanyDelete($this->runner(), $this->companyId, self::YMD);
        $delete->load();
        return $delete;
    }

    public function testRefusesWithoutFiles(): void
    {
        $this->expectExceptionMessage('File not found');
        $this->load();
    }

    public function testRefusesAnotherCompany(): void
    {
        $this->writeBackup('', ['sysCompanyId' => $this->companyId + 1]);
        $this->expectExceptionMessage('another company');
        $this->load();
    }

    public function testRefusesChangedSql(): void
    {
        $this->writeBackup('');
        file_put_contents($this->directory . '/delete_recods.sql', 'DELETE FROM `user`;' . PHP_EOL, FILE_APPEND);
        $this->expectExceptionMessage('is changed after the backup');
        $this->load();
    }

    public function testRefusesFileThatIsNotInTheZip(): void
    {
        $this->writeBackup("1\t" . $this->uploadDir . '/1.pdf' . PHP_EOL);
        $this->expectExceptionMessage('File is not in the backup');
        $this->load();
    }

    public function testRefusesRowsThatAreNotInTheBackup(): void
    {
        $this->writeBackup('');
        $this->assertStringContainsString('rows are not in the backup', implode(PHP_EOL, $this->load()->check()));
    }

    public function testFilesAreNotDeletedBeforeTheRecords(): void
    {
        $this->writeBackup(self::FILE_ID . "\t" . $this->filePath . PHP_EOL);
        $delete = $this->load();
        try {
            $delete->deleteFiles();
            $this->fail('Exception expected');
        } catch (\yii\base\Exception $e) {
            $this->assertFileExists($this->filePath);
        }
    }

    public function testDeletesOnlyOwnUnusedFiles(): void
    {
        $outside = $this->directory . '/UnitTestModel/' . self::FILE_ID . '.pdf';
        FileHelper::createDirectory(dirname($outside));
        file_put_contents($outside, 'test');
        $this->writeBackup(self::FILE_ID . "\t" . $outside . PHP_EOL);
        file_put_contents($this->directory . '/deleted.json', '{}');
        $result = $this->load()->deleteFiles();
        $this->assertSame(0, $result['deleted']);
        $this->assertFileExists($outside, 'outside of the d3files directory');

        $this->writeBackup(self::FILE_ID . "\t" . $this->filePath . PHP_EOL);
        $result = $this->load()->deleteFiles();
        $this->assertSame(1, $result['deleted']);
        $this->assertFileDoesNotExist($this->filePath);
    }

    public function testRefusesParallelRun(): void
    {
        $this->writeBackup('');
        $first = $this->load();
        try {
            $this->load();
            $this->fail('Exception expected');
        } catch (\yii\base\Exception $e) {
            $this->assertStringContainsString('Another company-delete', $e->getMessage());
        }
        unset($first);
        $this->load();
    }

    /** the run was killed after deleted.json was written, but before the commit */
    public function testStateFileIsRemovedWhenTheRecordsAreStillThere(): void
    {
        $this->writeBackup('', ['statements' => [
            ['type' => 'delete', 'table' => 'd3c_company', 'keys' => [(string)$this->companyId], 'rows' => 1, 'hash' => null],
        ]]);
        file_put_contents($this->directory . '/deleted.json', '{}');
        $this->assertFalse($this->load()->isRecordsDeleted());
        $this->assertFileDoesNotExist($this->directory . '/deleted.json');
    }

    /** a row with another key than id may be created again after the delete */
    public function testStateFileIgnoresTablesWithoutIdKey(): void
    {
        $userId = (string)(new Query())->select('user_id')->from('profile')->max('user_id');
        $this->writeBackup('', ['statements' => [
            ['type' => 'delete', 'table' => 'profile', 'keys' => [$userId], 'rows' => 1, 'hash' => null],
        ]]);
        file_put_contents($this->directory . '/deleted.json', '{}');
        $this->assertTrue($this->load()->isRecordsDeleted());
    }

    public function testStateFileStaysWhenTheRecordsAreDeleted(): void
    {
        $this->writeBackup('', ['statements' => [
            ['type' => 'delete', 'table' => 'd3files', 'keys' => [(string)self::FILE_ID], 'rows' => 1, 'hash' => null],
        ]]);
        file_put_contents($this->directory . '/deleted.json', '{}');
        $this->assertTrue($this->load()->isRecordsDeleted());
    }

    /** the statement matches no rows - nothing is changed */
    public function testWrongRowCountRollsBackWithoutState(): void
    {
        $sql = 'DELETE FROM `d3files` WHERE `id` IN (' . self::FILE_ID . ');';
        $this->writeBackup('', ['statements' => [
            ['type' => 'delete', 'table' => 'd3files', 'keys' => [(string)self::FILE_ID], 'rows' => 1, 'hash' => null],
        ]], $sql);
        try {
            $this->load()->deleteRecords(false);
            $this->fail('Exception expected');
        } catch (\yii\base\Exception $e) {
            $this->assertStringContainsString('expected 1 rows, got 0', $e->getMessage());
        }
        $this->assertFileDoesNotExist($this->directory . '/deleted.json');
        $this->assertNull(Yii::$app->db->getTransaction());
    }

    /** rows not in the backup are found again right before the commit */
    public function testSecondCheckRollsBack(): void
    {
        $this->writeBackup('');
        try {
            $this->load()->deleteRecords(false);
            $this->fail('Exception expected');
        } catch (\yii\base\Exception $e) {
            $this->assertStringContainsString('The data has changed, nothing is deleted', $e->getMessage());
        }
        $this->assertFileDoesNotExist($this->directory . '/deleted.json');
        $this->assertNull(Yii::$app->db->getTransaction());
    }
}
