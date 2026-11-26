<?php

namespace d3yii2\d3backupmodules\components;

/**
 * Module backup component (BackupBase) that can add all records of a system
 * company to the full company backup (CompanyBackup).
 *
 * compileCompany() must:
 *  - find all records of the company;
 *  - add their attachments with addRecordAttachments() ($attachmentsDir is
 *    already set to BackupBase::ATTACHMENTS_DIR_STORAGE);
 *  - add the module tables of the records to $dump.
 * It must NOT add the company data (CompanySqlDump - CommandRunner) or shared
 * parts configured in CommandRunner::$companySqlDumps (e.g. d3invoices
 * InvCompanySqlDump) and must not dump rows that another configured component
 * dumps (e.g. contracts - RkContractBackup). No HTML, no finishSqlDump().
 */
interface CompanyBackupInterface
{
    /**
     * @param SqlDump $dump SQL data backup of the full company backup
     * @param int $sysCompanyId
     * @return int count of the module's main records
     */
    public function compileCompany(SqlDump $dump, int $sysCompanyId): int;
}
