<?php

namespace roogul\gatekeeper\console\controllers;

use Craft;
use craft\console\Controller;
use craft\helpers\Console;
use roogul\gatekeeper\Plugin;
use yii\console\ExitCode;

/**
 * Maintenance mode from the command line — handy in deploy scripts.
 *
 *   php craft gatekeeper-by-roogul/maintenance/on --site=default --message="Back at 3pm"
 *   php craft gatekeeper-by-roogul/maintenance/off
 *   php craft gatekeeper-by-roogul/maintenance/status
 */
class MaintenanceController extends Controller
{
    /** @var string|null Site handle. Omit for every site. */
    public ?string $site = null;

    /** @var string|null Message shown on the maintenance page. */
    public ?string $message = null;

    public function options($actionID): array
    {
        $options = parent::options($actionID);
        $options[] = 'site';
        if ($actionID === 'on') {
            $options[] = 'message';
        }

        return $options;
    }

    public function actionOn(): int
    {
        return $this->set(true);
    }

    public function actionOff(): int
    {
        return $this->set(false);
    }

    public function actionStatus(): int
    {
        $maintenance = Plugin::getInstance()->maintenance;

        if ($maintenance->isForced()) {
            $this->stdout("Forced by config (forceMaintenance).\n", Console::FG_YELLOW);
        }

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $on = $maintenance->isOn($site->id);
            $this->stdout(str_pad($site->handle, 24));
            $this->stdout($on ? "ON\n" : "off\n", $on ? Console::FG_RED : Console::FG_GREEN);
        }

        return ExitCode::OK;
    }

    private function set(bool $enabled): int
    {
        $sites = Craft::$app->getSites();

        if ($this->site) {
            $site = $sites->getSiteByHandle($this->site);
            if (!$site) {
                $this->stderr("No site with the handle “{$this->site}”.\n", Console::FG_RED);
                return ExitCode::USAGE;
            }
            $targets = [$site];
        } else {
            $targets = $sites->getAllSites();
        }

        foreach ($targets as $site) {
            Plugin::getInstance()->maintenance->setEnabled($site->id, $enabled, $this->message);
            $this->stdout(sprintf("%s: maintenance %s\n", $site->handle, $enabled ? 'on' : 'off'));
        }

        if (Plugin::getInstance()->maintenance->isForced()) {
            $this->stdout("Note: forceMaintenance is set in config, so it overrides this.\n", Console::FG_YELLOW);
        }

        return ExitCode::OK;
    }
}
