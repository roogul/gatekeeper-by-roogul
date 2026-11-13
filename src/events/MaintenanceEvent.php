<?php

namespace roogul\gatekeeper\events;

use yii\base\Event;

class MaintenanceEvent extends Event
{
    public int $siteId;
    public bool $enabled;
}
