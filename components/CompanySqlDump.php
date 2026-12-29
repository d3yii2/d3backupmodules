<?php

namespace d3yii2\d3backupmodules\components;

use CompanyRights\dictionaries\AuthCompanyAssigmentsDictionary;
use yii2d3\d3persons\accessRights\AuthorisedCompanyRole;
use yii\db\Query;

/**
 * System company data for the SQL data backup: own company, partners, users
 * and persons. Module tables are added by the modules (e.g. d3invoices
 * InvCompanySqlDump, d3labels D3LabelsBackup).
 *
 * Usage in a backup component (BackupBase::createSqlBackup()):
 *  CompanySqlDump::dump($dump, $sysCompanyId);
 */
class CompanySqlDump
{
    /**
     * Adds the system company data to the SQL data backup:
     *  - own company: d3c_company, branches, addresses, settings
     *  - all partners: the same partner list as in the system
     *    (AuthCompanyAssigmentsDictionary::getAllPartnersId()) - d3c_company,
     *    branches, addresses, contact persons
     *  - users: auth_assignment, user (password hash, auth key and
     *    registration IP are not exported), profile, d3p_person, d3p_person_contact
     *
     * Every table is written once, so the SQL can be loaded into an empty database.
     * Call once per dump.
     *
     * @param SqlDump $dump
     * @param int $sysCompanyId
     */
    public static function dump(SqlDump $dump, int $sysCompanyId): void
    {
        /** own company + all partners */
        $companyIds = array_values(array_unique(array_merge(
            [$sysCompanyId],
            array_map('intval', AuthCompanyAssigmentsDictionary::getAllPartnersId($sysCompanyId))
        )));

        /** the globally authorised companies are in every data backup, no company delete may remove them */
        $dump->protect('d3c_company', AuthCompanyAssigmentsDictionary::getAuthorisedIdList());
        $dump->protect('auth_company_assigments', (new Query())
            ->select('id')
            ->from('auth_company_assigments')
            ->where(['role_name' => AuthorisedCompanyRole::NAME])
            ->column());

        $dump->table('d3c_company', ['id' => $companyIds]);
        $dump->table('d3c_company_branch', ['company_id' => $companyIds]);
        $dump->table('d3c_address', [
            'id' => (new Query())
                ->select('address_id')
                ->from('d3c_company_branch')
                ->where(['company_id' => $companyIds])
        ]);
        $dump->table('auth_company_assigments', ['sys_company_id' => $sysCompanyId]);
        $dump->table('d3c_company_setting_val', ['sys_company_id' => $sysCompanyId]);

        /**
         * module tables (e.g. inv_* of d3invoices) are added by the module
         * backup components, not here
         */

        /** users of the company */
        $userIds = (new Query())
            ->select('user_id')
            ->from('auth_assignment')
            ->where(['sys_company_id' => $sysCompanyId]);
        $dump->table('auth_assignment', ['sys_company_id' => $sysCompanyId]);
        /** password hash and auth key are NOT NULL - exported as empty strings */
        $dump->table('user', ['id' => $userIds], [], [
            'password_hash' => '',
            'auth_key' => '',
            'registration_ip' => null,
        ]);
        $dump->table('profile', ['user_id' => $userIds]);

        /** persons: company contact persons and users' persons */
        $dump->table('d3c_comapny_person', ['company_id' => $companyIds]);
        $personCondition = [
            'or',
            [
                'id' => (new Query())
                    ->select('person_id')
                    ->from('d3c_comapny_person')
                    ->where(['company_id' => $companyIds])
            ],
            ['user_id' => $userIds],
        ];
        $dump->table('d3p_person', $personCondition);
        $dump->table('d3p_person_contact', [
            'person_id' => (new Query())
                ->select('id')
                ->from('d3p_person')
                ->where($personCondition)
        ]);
    }
}
