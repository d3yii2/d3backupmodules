<?php

namespace d3yii2\d3backupmodules\components;

/**
 * Extension of the SQL data backup, configured in CommandRunner::$sqlDumpExtensions.
 * Adds rows that depend on the rows written by the backup components, for
 * any table (e.g. d3labels D3LabelsBackup - labels of every written record).
 *
 * CommandRunner calls (data backups only):
 *  - begin() - after the dump is opened, before any rows are written
 *    (e.g. set SqlDump::$trackTables);
 *  - end() - after the component has finished, before the dump is closed
 *    (use SqlDump::getWrittenQuery() as sub query).
 */
interface SqlDumpExtensionInterface
{
    public static function begin(SqlDump $dump, int $sysCompanyId): void;

    public static function end(SqlDump $dump, int $sysCompanyId): void;
}
