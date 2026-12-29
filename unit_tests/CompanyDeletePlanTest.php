<?php

namespace utest;

use d3yii2\d3backupmodules\components\CompanyDeletePlan;
use d3yii2\d3backupmodules\components\TableKey;
use PHPUnit\Framework\TestCase;
use Yii;
use yii\db\Query;

/**
 * Reads the foreign keys and existing rows of the local database, changes nothing.
 */
class CompanyDeletePlanTest extends TestCase
{
    private function plan(int $sysCompanyId = 0): CompanyDeletePlan
    {
        $db = Yii::$app->db;
        return new CompanyDeletePlan($db, new TableKey($db, ['user_qr_code' => ['user_id', 'sys_company_id'], 'token' => ['user_id']]), $sysCompanyId, []);
    }

    public function testChildrenAreDeletedBeforeParents(): void
    {
        $plan = $this->plan();
        /** the order of a dump: rk_payment before rk_payment_batch, persons after their links */
        $plan->delete = array_fill_keys(
            ['d3c_company', 'd3p_person', 'd3c_comapny_person', 'rk_payment_batch', 'rk_payment', 'rk_payment_invoice', 'rk_invoice', 'inv_bank_account'],
            [1 => 'x']
        );
        [$order] = $plan->order();
        $position = array_flip($order);
        $this->assertLessThan($position['d3p_person'], $position['d3c_comapny_person']);
        $this->assertLessThan($position['rk_payment'], $position['rk_payment_invoice']);
        $this->assertLessThan($position['rk_payment_batch'], $position['rk_payment']);
        $this->assertLessThan($position['inv_bank_account'], $position['rk_payment_batch']);
        $this->assertSame('d3c_company', end($order));
    }

    public function testCycleAndSelfReferenceAreCleared(): void
    {
        $plan = $this->plan();
        $plan->delete = array_fill_keys(['inv_document', 'inv_vat_references', 'rk_contract'], [1 => 'x']);
        [$order, $clear] = $plan->order();
        $this->assertCount(3, $order);
        $columns = array_map(static function (array $reference): string {
            return $reference['table'] . '.' . $reference['column'];
        }, $clear);
        $this->assertContains('rk_contract.main_contract_id', $columns);
        $this->assertCount(2, $columns, 'one reference of the cycle and the self reference');
    }

    public function testReferencedRowStaysAndIsAProblemOutsideSharedTables(): void
    {
        $item = (new Query())->select(['invoice_id'])->from('inv_invoice_items')->limit(1)->one();
        if (!$item) {
            $this->markTestSkipped('No invoices in the local database');
        }
        $plan = $this->plan();
        $plan->build(['inv_invoice' => [$item['invoice_id'] => 'x']]);
        $this->assertSame([], $plan->delete);
        $this->assertNotEmpty($plan->problems);
    }

    public function testRowsOfUserThatStaysStay(): void
    {
        $userId = (new Query())->select('user_id')->from('d3p_person')->where(['not', ['user_id' => null]])
            ->andWhere(['user_id' => (new Query())->select('user_id')->from('auth_assignment')])->limit(1)->scalar();
        if (!$userId) {
            $this->markTestSkipped('No users with roles in the local database');
        }
        $personId = (new Query())->select('id')->from('d3p_person')->where(['user_id' => $userId])->limit(1)->scalar();
        $plan = $this->plan();
        /** his roles are not in the backup - the user is used by another company */
        $plan->build(['user' => [$userId => 'x'], 'd3p_person' => [$personId => 'x']]);
        $this->assertSame([], $plan->delete);
        $this->assertSame([], $plan->problems, 'users and persons may stay');
    }

    public function testProtectedRowsStay(): void
    {
        $plan = $this->plan();
        $plan->build(['d3files_model_name' => [1 => 'x', 2 => 'x']], ['d3files_model_name' => true]);
        $this->assertSame([], $plan->delete);
        $this->assertCount(2, $plan->kept['d3files_model_name']);
    }
}
