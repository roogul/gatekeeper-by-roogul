<?php

namespace roogul\gatekeeper\records;

use craft\db\ActiveRecord;
use roogul\gatekeeper\db\Table;

/**
 * @property int $id
 * @property int $siteId
 * @property bool $enabled
 * @property string|null $message
 * @property string|null $enabledAt
 * @property int|null $enabledById
 */
class StateRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return Table::STATE;
    }
}
