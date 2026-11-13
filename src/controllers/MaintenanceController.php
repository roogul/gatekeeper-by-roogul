<?php

namespace roogul\gatekeeper\controllers;

use Craft;
use craft\web\Controller;
use roogul\gatekeeper\Plugin;
use yii\web\Response;

class MaintenanceController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requirePermission(Plugin::PERMISSION_MAINTENANCE);

        return true;
    }

    public function actionIndex(): Response
    {
        $plugin = Plugin::getInstance();
        $states = $plugin->maintenance->getStates();
        $sites = [];

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $state = $states[$site->id] ?? [];
            $sites[] = [
                'site' => $site,
                'enabled' => $plugin->maintenance->isOn($site->id),
                'message' => $state['message'] ?? '',
                'enabledAt' => !empty($state['enabled']) && !empty($state['enabledAt'])
                    ? \craft\helpers\DateTimeHelper::toDateTime($state['enabledAt'])
                    : null,
                'enabledBy' => !empty($state['enabled']) && !empty($state['enabledById'])
                    ? Craft::$app->getUsers()->getUserById((int)$state['enabledById'])
                    : null,
            ];
        }

        return $this->renderTemplate('gatekeeper-by-roogul/maintenance/index', [
            'sites' => $sites,
            'forced' => $plugin->maintenance->isForced(),
            'settings' => $plugin->getSettings(),
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();

        $plugin = Plugin::getInstance();
        $siteIds = (array)$this->request->getRequiredBodyParam('siteIds');
        $enabled = (bool)$this->request->getBodyParam('enabled');
        $message = $this->request->getBodyParam('message');

        foreach ($siteIds as $siteId) {
            if (!Craft::$app->getSites()->getSiteById((int)$siteId)) {
                continue;
            }
            $plugin->maintenance->setEnabled((int)$siteId, $enabled, $message);
        }

        $this->setSuccessFlash($enabled ? 'Maintenance mode is on.' : 'Maintenance mode is off.');

        return $this->redirectToPostedUrl();
    }
}
