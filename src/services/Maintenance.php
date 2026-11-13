<?php

namespace roogul\gatekeeper\services;

use Craft;
use craft\db\Query;
use craft\helpers\Db;
use roogul\gatekeeper\db\Table;
use roogul\gatekeeper\events\MaintenanceEvent;
use roogul\gatekeeper\Plugin;
use roogul\gatekeeper\records\StateRecord;
use yii\base\Component;

/**
 * Per-site maintenance state. Lives in the database rather than project
 * config so it can be switched on production.
 */
class Maintenance extends Component
{
    /**
     * Fired after maintenance is switched on or off for a site. Hook this to
     * purge an edge cache (Cloudflare, Craft Cloud, Varnish…):
     *
     * Event::on(Maintenance::class, Maintenance::EVENT_AFTER_TOGGLE, function(MaintenanceEvent $e) { … });
     */
    public const EVENT_AFTER_TOGGLE = 'afterToggle';

    /** @var array<int, array>|null siteId => state row */
    private ?array $_states = null;

    public function isOn(?int $siteId = null): bool
    {
        $forced = Plugin::getInstance()->getSettings()->forceMaintenance;
        if ($forced !== null) {
            return $forced;
        }

        $siteId ??= Craft::$app->getSites()->getCurrentSite()->id;

        return (bool)($this->getStates()[$siteId]['enabled'] ?? false);
    }

    public function isForced(): bool
    {
        return Plugin::getInstance()->getSettings()->forceMaintenance !== null;
    }

    /** Whether any site is currently in maintenance. */
    public function isOnAnywhere(): bool
    {
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            if ($this->isOn($site->id)) {
                return true;
            }
        }

        return false;
    }

    public function getMessage(?int $siteId = null): ?string
    {
        $siteId ??= Craft::$app->getSites()->getCurrentSite()->id;

        return $this->getStates()[$siteId]['message'] ?? null;
    }

    /** @return array<int, array> */
    public function getStates(): array
    {
        if ($this->_states === null) {
            $this->_states = (new Query())
                ->from(Table::STATE)
                ->indexBy('siteId')
                ->all();
        }

        return $this->_states;
    }

    public function setEnabled(int $siteId, bool $enabled, ?string $message = null): void
    {
        $record = StateRecord::findOne(['siteId' => $siteId]) ?? new StateRecord(['siteId' => $siteId]);
        $wasEnabled = (bool)$record->enabled;

        $record->enabled = $enabled;
        if ($message !== null) {
            $record->message = trim($message) ?: null;
        }
        if ($enabled && !$wasEnabled) {
            $record->enabledAt = Db::prepareDateForDb(new \DateTime());
            $record->enabledById = Craft::$app->getUser()->getId();
        }
        $record->save(false);

        $this->_states = null;

        if ($wasEnabled !== $enabled) {
            Craft::info(sprintf('Maintenance %s for site %d', $enabled ? 'enabled' : 'disabled', $siteId), Plugin::HANDLE);
            $this->purgeCaches();

            if ($this->hasEventHandlers(self::EVENT_AFTER_TOGGLE)) {
                $this->trigger(self::EVENT_AFTER_TOGGLE, new MaintenanceEvent([
                    'siteId' => $siteId,
                    'enabled' => $enabled,
                ]));
            }
        }
    }

    /**
     * Clears Craft's own caches, and Blitz if it's installed. An edge cache
     * you run yourself needs an EVENT_AFTER_TOGGLE handler.
     */
    public function purgeCaches(): void
    {
        Craft::$app->getElements()->invalidateAllCaches();

        $blitz = 'putyourlightson\\blitz\\Blitz';
        if (class_exists($blitz) && isset($blitz::$plugin)) {
            $refresh = $blitz::$plugin->refreshCache ?? null;
            if ($refresh && method_exists($refresh, 'refreshAll')) {
                $refresh->refreshAll();
            }
        }
    }
}
