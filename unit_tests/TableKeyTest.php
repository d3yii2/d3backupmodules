<?php

namespace utest;

use d3yii2\d3backupmodules\components\TableKey;
use PHPUnit\Framework\TestCase;
use Yii;

/**
 * Needs the app's db component (table schema), no data.
 */
class TableKeyTest extends TestCase
{
    private function key(): TableKey
    {
        return new TableKey(Yii::$app->db, [
            'user_qr_code' => ['user_id', 'sys_company_id'],
            'user' => ['username'],
        ]);
    }

    public function testPrimaryKey(): void
    {
        $key = $this->key();
        $this->assertSame('15', $key->key('inv_invoice', ['id' => 15, 'number' => 'x']));
        $this->assertSame('`id` IN (15, 16)', $key->sqlCondition('inv_invoice', [15, '16']));
    }

    public function testValuesThatAreNotPlainNumbersAreQuoted(): void
    {
        $sql = $this->key()->sqlCondition('inv_invoice', ["1) OR (1=1", '007']);
        $this->assertSame("`id` IN ('1) OR (1=1', '007')", $sql);
    }

    public function testConfiguredKeyOfTableWithoutPrimaryKey(): void
    {
        $key = $this->key();
        $this->assertFalse($key->isUnique('user_qr_code'));
        $this->assertTrue($key->isUnique('inv_invoice'));
        $row = $key->key('user_qr_code', ['user_id' => 5, 'code' => 'secret', 'sys_company_id' => 7]);
        $this->assertStringNotContainsString('secret', $row);
        $this->assertSame('(`user_id`, `sys_company_id`) IN ((5, 7))', $key->sqlCondition('user_qr_code', [$row]));
    }

    /** a primary key with a secret in it (token.code) must not get into the delete files */
    public function testConfiguredKeyIsUsedInsteadOfPrimaryKey(): void
    {
        $key = $this->key();
        $this->assertSame(['username'], $key->columns('user'));
        $this->assertFalse($key->isUnique('user'));
        $this->assertSame('x', $key->key('user', ['id' => 5, 'username' => 'x']));
    }

    public function testRowHashSeesNullEmptyAndColumnBorders(): void
    {
        $hash = TableKey::rowHash(['a' => null, 'b' => '1']);
        $this->assertNotSame($hash, TableKey::rowHash(['a' => '', 'b' => '1']));
        $this->assertNotSame(TableKey::rowHash(['a' => '12', 'b' => '3']), TableKey::rowHash(['a' => '1', 'b' => '23']));
        $this->assertSame($hash, TableKey::rowHash(['a' => null, 'b' => 1]), 'type of the value does not matter');
    }

    public function testRowsHashDoesNotDependOnOrder(): void
    {
        $this->assertSame(TableKey::rowsHash(['a', 'b']), TableKey::rowsHash(['b', 'a']));
    }
}
