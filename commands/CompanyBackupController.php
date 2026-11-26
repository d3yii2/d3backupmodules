<?php

namespace d3yii2\d3backupmodules\commands;

use vendor\d3yii2\d3backupmodules\model\D3BackupModule;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\db\Query;

/**
 * Full company backup request.
 *
 * Console config controllerMap:
 *  'company-backup' => 'd3yii2\d3backupmodules\commands\CompanyBackupController'
 * Usage:
 *  yii company-backup <sysCompanyId>
 * The request is processed by: yii d3system/d3-component-command d3backupmodules
 */
class CompanyBackupController extends Controller
{
    /**
     * Creates the full backup request of the system company
     *
     * @param int $sysCompanyId d3c_company.id
     */
    public function actionIndex(int $sysCompanyId): int
    {
        if (!(new Query())->from('d3c_company')->where(['id' => $sysCompanyId])->exists()) {
            $this->stderr('Company not found: ' . $sysCompanyId . PHP_EOL);
            return ExitCode::DATAERR;
        }
        $model = D3BackupModule::createCompanyEntry($sysCompanyId);
        $this->stdout('Company backup request created: id=' . $model->id
            . ', sys_company_id=' . $sysCompanyId . PHP_EOL
            . 'Run: yii d3system/d3-component-command d3backupmodules' . PHP_EOL);
        return ExitCode::OK;
    }
}
