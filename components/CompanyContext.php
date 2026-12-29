<?php

namespace d3yii2\d3backupmodules\components;

use Yii;
use yii\base\Component;

/**
 * Active company (Yii::$app->SysCmp) of the full company backup and company delete.
 *
 * The d3files upload directory depends on the active company, but
 * SysCmp::setActiveId() accepts only open companies with users and returns
 * false otherwise - the previous company stays active. The companies to be
 * deleted are often closed, soft deleted or without users, and after the delete
 * the company does not exist at all.
 */
class CompanyContext extends Component
{
    private const COMPONENT = 'SysCmp';

    public int $id = 0;

    public string $name = '';

    /** @var object|null the replaced component */
    private static $original;

    public static function activate(int $sysCompanyId, string $name = ''): void
    {
        if (!self::$original) {
            self::$original = Yii::$app->get(self::COMPONENT);
        }
        Yii::$app->set(self::COMPONENT, new self(['id' => $sysCompanyId, 'name' => $name]));
    }

    public static function restore(): void
    {
        if (self::$original) {
            Yii::$app->set(self::COMPONENT, self::$original);
            self::$original = null;
        }
    }

    public function getActiveCompanyId(): int
    {
        return $this->id;
    }

    public function getActiveCompanyName(): string
    {
        return $this->name;
    }

    public function setActiveId(int $id): bool
    {
        return $id === $this->id;
    }

    public function getCompanies(): array
    {
        return [['id' => $this->id, 'name' => $this->name]];
    }
}
