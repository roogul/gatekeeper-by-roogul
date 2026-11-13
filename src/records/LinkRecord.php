<?php

namespace roogul\gatekeeper\records;

use craft\db\ActiveRecord;
use roogul\gatekeeper\db\Table;

/**
 * @property int $id
 * @property string $label
 * @property string $tokenHash
 * @property string $scope
 * @property int|null $siteId
 * @property int|null $elementId
 * @property string|null $expiryDate
 * @property int|null $maxUses
 * @property int $uses
 * @property string|null $lastUsedAt
 * @property string|null $revokedAt
 * @property int|null $createdById
 * @property string $uid
 */
class LinkRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return Table::LINKS;
    }
}
