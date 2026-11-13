<?php

namespace roogul\gatekeeper\web\twig;

use roogul\gatekeeper\models\Link;
use roogul\gatekeeper\Plugin;

/**
 * craft.gatekeeper
 *
 *   {% if craft.gatekeeper.maintenance %}…{% endif %}
 *   {% if craft.gatekeeper.link %}You're viewing a private preview.{% endif %}
 */
class GatekeeperVariable
{
    /** Whether the current site is in maintenance mode. */
    public function getMaintenance(?int $siteId = null): bool
    {
        return Plugin::getInstance()->maintenance->isOn($siteId);
    }

    /** The maintenance message for the current site. */
    public function getMessage(?int $siteId = null): ?string
    {
        return Plugin::getInstance()->maintenance->getMessage($siteId);
    }

    /** The access link that let this visitor in, if they came in on one. */
    public function getLink(): ?Link
    {
        return Plugin::getInstance()->gate->getCurrentLink();
    }
}
