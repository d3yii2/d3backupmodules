# d3backupmodules — module data archives (zip) with attachments and SQL data backup

Read `AGENTS.md` in the app root first. This file adds module-specific rules and
overrides it only where explicitly stated.

## Purpose
Creates zip archives of a list of records of one module (outgoing invoices,
incoming invoices, contracts, e-mails ...) for one system company:
an HTML list, the records' d3files attachments and, for the data backup user,
`data.sql`. The module itself knows nothing about the archived data — every
data module provides its own backup component (extends `BackupBase`).
The same module and components are used in other systems with the same modules,
so keep everything here generic.

## Boundaries
- Owns DB table: `d3backup_module` (backup requests, one row per archive).
- Depends on: `d3yii2/d3system` (D3Module, D3CommandComponent, D3FileHelper,
  SysModelsDictionary), `d3yii2/d3files` (FileHandler, D3files),
  `d3yii2/d3pop3` (D3Mail for the "archive ready" e-mail, D3cCompany relation),
  `yii2d3/company-rights` (AuthCompanyAssigmentsDictionary — partner list).
- Must NOT reference host-app namespaces (`ea\app`, ...) or data-module
  namespaces (`d3modules\*`, `yii2d3\d3emails`). Data modules depend on this
  module, not the other way round. Module-specific tables belong in the
  module's backup component, generic company tables in `BackupBase`.

## Flow
1. A data module controller/logic collects record ids from the grid filter and
   calls `D3BackupModule::createEntry($componentClass, $sysCompanyId, $ids, $dateFrom, $dateTo)`.
   `sys_model_id` = `sys_models.id` of the **component class name**.
   `data` JSON: `id[]`, `date_from`, `date_to`, `error`, `user_id`, `username`,
   `dataBackup` (true when `username === Module::$dataBackupUsername`).
2. Cron: `yii d3system/d3-component-command d3backupmodules` → `CommandRunner::run()`:
   - deletes zips older than `backupExpireDays` from `{runtime}/{backupDirectory}`;
   - takes up to `archivesPerRun` requests with status `new` (newest first);
   - `SysCmp->setActiveId($sys_company_id)` — required, d3files upload path
     depends on the active company;
   - component class = `SysModelsDictionary::getClassList()[sys_model_id]`;
   - data backup: opens `SqlDump` `{runtime}/{tempDirectory}/data_{backupId}.sql`,
     writes the company data (`CompanySqlDump::dump()`, once) and sets
     `$component->sqlDump`; `createSqlDump()` in the component returns it;
   - `$component->compile($model)` writes into `{runtime}/{tempDirectory}/{folder}/`
     and fills `$attachments`, `$folder`, `$emailSubject`;
   - `createZip()`: temp folder files → zip root, attachments →
     `{$component->attachmentsDir}/` (default `attachments/`, same zip path added once),
     `$component->sqlDump` → `data.sql`, temp folder and temp SQL file removed
     (also on failure), data backup log line written;
   - normal user: e-mail with download link (`/d3backupmodules/default/download-backup?token=md5(zipName)`),
     data backup user: no e-mail, only log.
3. Download: `DefaultController::download-backup`, roles `Module::$backupDownloadRoles`.
4. Full company backup: `yii company-backup <sysCompanyId>` (`commands/CompanyBackupController`,
   console controllerMap) → `D3BackupModule::createCompanyEntry()` (component `CompanyBackup`,
   `data.dataBackup = companyBackup = true`, clears the SysModelsDictionary cache) → CommandRunner:
   passes `companyBackupComponents` / `companySqlDumps` to `CompanyBackup`; company data
   as for every data backup; `CompanyBackup::compile()` calls each shared SQL part once, then
   `compileCompany($dump, $sysCompanyId)` of every component (`CompanyBackupInterface`), merges
   their attachments (keys `{componentClass}:{recordId}`) and d3files, renders
   `views/company-backup/index.php`. Zip: index.html, data.sql, d3files/.
   Components only register file records (`BackupBase::$collectRecordsOnly`); `CompanyBackup::dumpFiles()` reads
   all files together. Tables without a component: `CommandRunner::$companyTables` (`CompanyTablesDump`).
   `SqlDump::$rowKeys` (only here) keeps the key and hash of every row: no row twice, exact delete list.
5. Company delete: `createZip()` → `writeCompanyDeleteFiles()`: `CompanyDeletePlan` (what may be deleted, order),
   `CompanyDeleteFiles` (directory `delSysCompany<id><Ymd>`). `yii company-delete` → `CompanyDeleteController` →
   `CompanyDelete` (`load()` - also takes the lock, `check()`, `deleteRecords()` - repeats `check()` on a second
   connection before the commit, `deleteFiles()`). Row keys get into the delete files: a table with a secret in its
   primary key needs `companyTableKeys`. Without `companyDeleteRules` no delete files are made. See README "Company delete".

## What is backed up

Zip name: `{company}-{list}-{dateFrom}-{dateTo}-{8 random}.zip`
(`BackupBase::createFileName()`), in `{runtime}/{backupDirectory}`.

Zip content for every component:
- `index.html` — record list (module view `views/d3yii2-backup/*`) with links to attachments;
- `attachments/{recordId}_{nr}_{fileName}` — physical d3files of each record
  (`BackupBase::getRecordFiles()`), or with `$attachmentsDir = ATTACHMENTS_DIR_STORAGE`
  `d3files/<ModelShortName>/<d3files_id>.<ext>` (`getRecordStorageFiles()`, restorable).
  Both use `D3files::fileListForWidget($class, $id, true)`,
  only links with `d3files_model.deleted = 0`; the physical path is taken from the
  `is_file = 1` link (base model); files missing on disk are skipped and logged);
- `data.sql` — only when `D3BackupModule::isDataBackup()`.

### Components (irekini: `sys_models.class_name`)

| sys_models.id | Component | Records (`data.id`) | Extra zip files | Module tables in data.sql |
|---|---|---|---|---|
| 14 | `d3modules\d3invoices\components\InvInvoiceBackup` | `inv_invoice.id` (files of `InvInvoice` and `InvInvoiceForm` - `FILE_MODEL_CLASSES`) | – | `inv_invoice`; by `invoice_id`: `inv_invoice_items`, `_amounts`, `_payments`, `_contract`, `_delivery`, `_status_hist`, `_warranty`; `inv_invoice_advance` (both directions) |
| 15 | `d3modules\lietvediba\components\RkInvoiceBackup` | `rk_invoice.id` | – | settings by `sys_company_id`: `rk_invoice_company_settings`, `rk_doc_type`, `rk_partner_posting_def`; `rk_invoice`; by `invoice_id`: `rk_invoice_items`, `_amounts`, `_client_bank_account`, `_contract`, `rk_payment_invoice`; `rk_advance` (both directions); linked `rk_payment`, `rk_payment_batch`, `rk_contract`, `rk_contracting_party` |
| 20 | `d3modules\lietvediba\components\RkContractBackup` | `rk_contract.id` (main) | – | `rk_contract` (main + annexes by `main_contract_id`), `rk_contracting_party`. Not `rk_invoice_contract` |
| – | `d3yii2\d3backupmodules\components\CompanyBackup` | none (whole company) | – | see Flow 4 |
| 21 | `yii2d3\d3emails\components\EmailBackup` | `d3pop3_emails.id` (`findEmailIds()`: company in/out, period, not deleted/draft) | `email_{id}.html` per e-mail | `d3pop3_connecting_settings` (settings JSON: keys `pass|secret|token` blanked), `d3pop3_email_signature`, `d3pop3_regex_masks`, `d3pop3_emails`, `d3pop3_email_address`, `_error`, `_models`, `d3pop3_send_receiv` (this company only), `d3files_model_name`, `d3files_model`, `d3files` |

### Common company data in every data.sql — `CompanySqlDump::dump()` (called by `CommandRunner`)
(`BackupBase::sqlDumpCompanyData()` is a deprecated wrapper)

Company ids = own `sys_company_id` + `AuthCompanyAssigmentsDictionary::getAllPartnersId()`
(partners, group partners **and the global authorised companies list**).

- `d3c_company`, `d3c_company_branch` (by company ids), `d3c_address` (branch addresses)
- by `sys_company_id`: `auth_company_assigments`, `d3c_company_setting_val`
- no module tables: `inv_company`, `inv_company_settings`, `inv_bank_account`,
  `inv_numbers`, `inv_numbers_documents` are added by d3invoices
  `InvCompanySqlDump::dump()` (called by `InvInvoiceBackup`, `RkInvoiceBackup`)
- users = `auth_assignment.user_id` of the company: `auth_assignment`,
  `user` (`password_hash`, `auth_key` = '', `registration_ip` = NULL), `profile`
- `d3c_comapny_person`; `d3p_person` (contact persons + users' persons), `d3p_person_contact`

### data.sql format — `SqlDump`
- Yii DB connection, no mysqldump; `SET NAMES utf8mb4; SET FOREIGN_KEY_CHECKS = 0`.
- Multi-row INSERT per `$batchSize` (100), ordered by PK; binary columns as hex.
- Every table written once per file, so the file loads into an **empty** database.
  Loading into the live database conflicts on primary keys — it is an archive,
  not an undo.
- A table error (missing table, bad condition) does not stop the dump: it is
  written as `-- ERROR table: ...`, logged and kept in `SqlDump::$errors`.
- Statistics → `BackupBase::$sqlStats/$sqlErrors` → log line in
  `@runtime/logs/d3backup_data.log` and Yii category `d3backupmodules.dataBackup`.

### NOT backed up (known gaps)
- Module archives cover only the selected record ids; the whole company: `yii company-backup`. The gaps below are of
  the module archives - the full backup covers them with the host config (`companyTables`, `companyFileModels`).
- Normal (non data backup) archives have only the physical files, renamed
  `{recordId}_{nr}_{fileName}` — not restorable. Data backups of all four
  components have `d3files/<Model>/<d3files_id>.<ext>` + d3files rows.
- `RkContractBackup` files: main contracts only (annexes are in data.sql without files).
- Soft-deleted file links (`d3files_model.deleted = 1`) are skipped.
- No backup component for d3files models `ReceiptRegister`, `DealDeal`,
  `D4tTask`, `IrplanOrder`, `D3cCompany`, `D3pPerson`.
- Tables with `sys_company_id`/`company_id` that no component dumps, e.g.
  `d3a_activity`, `d3a_last_notification`, `d3bi_*`, `d4t_*`, `deal_deal`,
  `docreg_list`, `d3receipt_register`, `inv_item_dictionary`, `inv_document_plan`,
  `inv_vat_references`, `inv_banks`, `d3l_definition`, `d3c_company_category`,
  `d3c_type`, `d3p_contact_type`, `d3c_company_setting_type`, `aud_company`,
  `cmp_*`, `irplan_order`, `auth_user_model`, `sqlreport`, `user_qr_code`,
  `rk_contract` not linked to archived invoices.
- Reference/dictionary tables (currencies, units, countries, sys_models ...) are
  not dumped.
- Labels: all written rows of every table that has label definitions (d3labels
  `D3LabelsBackup` as SQL dump extension) - also persons, companies, payments ...

## d3files storage (irekini, `vendor/ea/app/config/module_d3files.php`)
`uploadDir` is a closure using `SysCmp->getActiveCompanyId()`:
- company id < 3916: `{base}/upload/d3files/{ModelShortName}/{d3files_id}.{ext}` (shared folder);
- otherwise: `{base}/mnt/{sysCompanyId}/d3files/{ModelShortName}/{d3files_id}.{ext}`.
One `d3files` row can be linked to many models (`is_file = 0` links point to the
`is_file = 1` base link). Console code must set the active company before
resolving paths. Other systems may configure `uploadDir` differently — always
resolve paths through `FileHandler`, never build them here.

## Public API — do not break
Used by data modules in several systems:
- `BackupBase`: `compile()`, `createFileName()`, `createFile()`, `createSqlDump()`,
  `finishSqlDump()`, `sqlDumpCompanyData()` (deprecated), `sqlDumpAttachmentFiles()`, `getRecordFiles()`,
  `getRecordStorageFiles()`, `addRecordAttachments()`, `getAttachmentHref()`,
  `getAttachmentLabel()`, constants `ATTACHMENTS_DIR_DEFAULT`, `ATTACHMENTS_DIR_STORAGE`,
  public properties `$tempDirectory`, `$backupDirectory`, `$attachments`,
  `$attachmentsDir`, `$attachmentNames`, `$folder`, `$emailBody`, `$emailSubject`, `$sqlStats`, `$sqlErrors`.
- `SqlDump::table($table, $condition, $excludeColumns, $maskColumns)`, `close()`, `$stats`, `$errors`.
- `CompanySqlDump::dump(SqlDump $dump, int $sysCompanyId)`; `BackupBase::$sqlDump`.
- `CompanyBackupInterface::compileCompany(SqlDump $dump, int $sysCompanyId): int`,
  `CompanyBackup` (`$components`, `$sqlDumps`, `$componentRecords`),
  `D3BackupModule::createCompanyEntry()`, console `CompanyBackupController`.
- `CommandRunner` config `companyBackupComponents`, `companySqlDumps`, `sqlDumpExtensions`.
- `SqlDumpExtensionInterface` (static `begin()`, `end()`); `SqlDump::$trackTables`,
  `getWrittenTables()`, `getWrittenQuery()`, `isClosed()`.
- `D3BackupModule::createEntry()`, `getDataValue()`, `isDataBackup()`, status constants.
- `Module` properties: `backupDirectory`, `backupDownloadRoles`, `dataBackupUsername`.
- `CommandRunner` config keys: `backupDirectory`, `tempDirectory`, `emailFrom`,
  `emailBody`, `archivesPerRun`, `backupExpireDays`, `dataBackupLogFile`,
  `emailTemplateView` (`backupDirectory`, `tempDirectory`, `emailFrom`,
  `emailBody`, `archivesPerRun` are read directly from `$config` in the
  constructor — they must be present).
- `CommandRunner` config `companyTables`, `companyFileModels`, `companyTableKeys`, `companyDeleteRules`,
  `companyNotDeleted`, `companyDeleteLogFile`; console `CompanyDeleteController`.
New properties need a safe default. Namespace of the model is
`vendor\d3yii2\d3backupmodules\model` (legacy) — do not rename.

## Writing a backup component
- Extend `BackupBase`, implement `compile()`; set `$folder` via `createFileName()`
  first, fill `$attachments[$id] = self::getRecordFiles(Model::class, $id)`,
  render `index.html` with `createFile()`, set `$emailSubject`.
- SQL only inside `if ($module->isDataBackup())`; `createSqlDump()` (returns the dump
  opened by CommandRunner with the company data) → module tables → `finishSqlDump()`
  in `finally`. Never call `CompanySqlDump::dump()` in a component.
- Filter every table by the archived ids or by `sys_company_id`; rows shared with
  other companies (e.g. `d3pop3_send_receiv`) only for this company.
- Attachments: set `$this->attachmentsDir = self::ATTACHMENTS_DIR_STORAGE` for the
  data backup, then `addRecordAttachments(Class, $id)` per record (call once per
  model class if files of one record are linked under several classes).
  `finishSqlDump()` adds the `d3files_*` rows of exactly these files
  (`sqlDumpAttachmentFiles()`: record links + all base links incl. deleted - the
  storage path source). Never dump `d3files_*` in a component (tables once per dump).
  Views get `'backup' => $this` and use `getAttachmentHref()` / `getAttachmentLabel()`
  (never a hard coded `attachments/` prefix or parsing of the name).
- Every table only once per data.sql (PK conflicts on load otherwise).
- Full company backup: implement `CompanyBackupInterface::compileCompany()` - all
  records of the company (pass a sub query, not a huge id list, to the table
  conditions), `addRecordAttachments()`, module tables only. Shared tables used by
  several modules → a static `dump()` class in `CommandRunner::$companySqlDumps`;
  rows of another configured component (e.g. contracts) are not dumped.
- Full backup components (irekini): InvInvoiceBackup (`inv_invoice.sys_comapny_id`),
  RkInvoiceBackup (`rk_invoice.to_company_id`, all company payments/batches, no
  contracts), RkContractBackup (`rk_contract.sys_company_id`), EmailBackup
  (`findEmailIds()` without period).
- SQL dump extensions (`CommandRunner::$sqlDumpExtensions`, `SqlDumpExtensionInterface`):
  `begin($dump, $sysCompanyId)` after the dump is opened (before company data),
  `end()` in `createZip()` before the dump is closed. `finishSqlDump()` does not close
  the CommandRunner dump. `SqlDump::$trackTables` → `table()` keeps the conditions of
  written rows; `getWrittenQuery($table)` = `SELECT pk FROM table WHERE cond1 OR cond2`
  for use as sub query. irekini: `D3LabelsBackup` (labels of all written rows of any
  table with label definitions). Components never call `D3LabelsBackup` themselves.
- Module tables (e.g. `inv_*`) belong to the module's component, not to
  `CompanySqlDump` (`inv_*` → d3invoices `InvCompanySqlDump`, `d3l_*` → d3labels
  `D3LabelsBackup` as SQL dump extension).
- SQL parts of other modules are separate classes with a static `dump()`/`sqlDump()`
  taking `SqlDump` — so a full company backup can combine them, each once per dump.
- Mask secrets (`$maskColumns`, Closure for JSON).
- Register the component class in `sys_models` (its id is `sys_model_id`).

## Config in irekini
- web `main.php`: `backupDirectory => 'archives'`, `backupDownloadRoles => ['CompanyOwner']`, `dataBackupUsername => 'nelsons'`.
- console `console.php` component `d3backupmodules`: `CommandRunner`,
  `backupDirectory => 'archives'`, `tempDirectory => 'archives_tmp'`, `archivesPerRun => 5`.
  `modelComponents` is configured but **not used** by `CommandRunner`.
- company backup and delete: `vendor/ea/app/config/component_companyBackup.php`. Decisions on what is deleted and what
  stays (`aud_*`, `irplan_order`, `tbl_audit_trail` ...): `doc/company-delete-decisions.md` - read it before changing the
  rules and update it with them.

## Known issues
- `D3BackupModule::canRun()` checks status `processing`, but `CommandRunner` never
  sets it — the lock has no effect.
- One exception stops the whole run (try around the loop); the failed request
  gets status `failed` and is not retried.
- `DownloadBackupAction` uses `str_contains()` (PHP 8) — breaks PHP 7.4.
- Download has no `sys_company_id` check: any user with a download role and the
  token (md5 of the zip name) gets the file.
- `d3backup_module.id` and `sys_company_id` are `smallint unsigned` (max 65535).
- `composer.json` psr-4 key `"d3yii2/d3backupmodules\\"` is not a valid namespace.
- Zips are deleted after `backupExpireDays` (default 5) — copy data backups in time.

- The delete is by row keys, never by conditions: rows created after the backup must not be deleted.
- Reverse dump order is not a delete order (e.g. `rk_payment_batch`) - use `CompanyDeletePlan::order()`.
- A new table with company data: add it to `companyTables` (or a component) - until then `company-backup` reports
  `rows are not in the backup` and `company-delete` refuses. A table without a `sys_company_id` column is found only
  through its foreign keys; add others to `companyTables` / `companyDeleteRules` by hand.
- `SysCmp::setActiveId()` returns false for closed, deleted and userless companies and keeps the previous one -
  use `CompanyContext` where the d3files path matters.
- `removeOldFiles()` deletes only `*.zip`: a directory in the backup directory stopped all backups.

## Tests
`vendor/bin/phpunit --bootstrap _phpunitbootstrap.php vendor/d3yii2/d3backupmodules/unit_tests` (reads the local database).

## Translations
`Yii::t('d3backupmodules', …)`, `messages/lv`.

## Migrations
Add to this module's `migrations/`. Never edit an applied migration.

## Compatibility
Must work on PHP 7.4 (app runs on 8.4) — see app `AGENTS.md`.

## Git
Separate repository. Commit inside `vendor/d3yii2/d3backupmodules` (branch `master`),
not in the app repo.
