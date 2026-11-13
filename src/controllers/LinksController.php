<?php

namespace roogul\gatekeeper\controllers;

use Craft;
use craft\web\Controller;
use DateTime;
use roogul\gatekeeper\models\Link;
use roogul\gatekeeper\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class LinksController extends Controller
{
    /** Expiry choices, in days. 0 = never. */
    public const EXPIRY_OPTIONS = [1, 3, 7, 14, 30, 90, 0];

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requirePermission(Plugin::PERMISSION_LINKS);

        return true;
    }

    public function actionIndex(): Response
    {
        return $this->renderTemplate('gatekeeper-by-roogul/links/index', [
            'links' => Plugin::getInstance()->links->getAllLinks(),
            'maintenanceOn' => Plugin::getInstance()->maintenance->isOnAnywhere(),
        ]);
    }

    public function actionEdit(?Link $link = null): Response
    {
        if (!$link) {
            $link = new Link([
                'scope' => $this->request->getQueryParam('scope', Link::SCOPE_SITE),
                'elementId' => $this->request->getQueryParam('elementId') ? (int)$this->request->getQueryParam('elementId') : null,
                'siteId' => $this->request->getQueryParam('siteId') ? (int)$this->request->getQueryParam('siteId') : null,
            ]);

            if ($link->elementId && !$link->label && ($entry = $link->getElement())) {
                $link->label = $entry->title;
            }
        }

        return $this->renderTemplate('gatekeeper-by-roogul/links/edit', [
            'link' => $link,
            'expiryOptions' => $this->expiryOptions(),
            'expiresIn' => $this->request->getBodyParam('expiresIn', Plugin::getInstance()->getSettings()->defaultExpiryDays),
            'siteOptions' => $this->siteOptions(),
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();

        $plugin = Plugin::getInstance();
        $scope = $this->request->getBodyParam('scope', Link::SCOPE_SITE);
        $elementId = $this->request->getBodyParam('elementId');
        $elementId = is_array($elementId) ? reset($elementId) : $elementId;
        $siteId = $this->request->getBodyParam('siteId') ?: null;
        $expiresIn = (int)$this->request->getBodyParam('expiresIn', 0);
        $maxUses = $this->request->getBodyParam('maxUses');

        $link = new Link([
            'label' => trim((string)$this->request->getBodyParam('label')),
            'scope' => $scope,
            'elementId' => $elementId ? (int)$elementId : null,
            'siteId' => $siteId ? (int)$siteId : null,
            'expiryDate' => $expiresIn > 0 ? new DateTime("+{$expiresIn} days") : null,
            'maxUses' => $maxUses !== null && $maxUses !== '' ? (int)$maxUses : null,
        ]);

        // An entry link always belongs to the site the entry was chosen on.
        if ($link->scope === Link::SCOPE_ENTRY) {
            $link->siteId = (int)($this->request->getBodyParam('entrySiteId') ?: Craft::$app->getSites()->getPrimarySite()->id);
        }

        $token = $plugin->links->createLink($link);

        if ($token === null) {
            $this->setFailFlash('Couldn’t create the link.');
            Craft::$app->getUrlManager()->setRouteParams(['link' => $link]);
            return null;
        }

        // The raw URL is shown once, on the next page, then forgotten.
        Craft::$app->getSession()->set($this->sessionKey($link->id), $plugin->links->getUrlForToken($token, $link));
        $this->setSuccessFlash('Link created.');

        return $this->redirect('gatekeeper/links/' . $link->id);
    }

    public function actionView(int $linkId): Response
    {
        $plugin = Plugin::getInstance();
        $link = $plugin->links->getLinkById($linkId) ?? throw new NotFoundHttpException('Link not found');

        $session = Craft::$app->getSession();
        $url = $session->get($this->sessionKey($link->id));
        $session->remove($this->sessionKey($link->id));

        return $this->renderTemplate('gatekeeper-by-roogul/links/view', [
            'link' => $link,
            'url' => $url,
            'uses' => $plugin->links->getUses($link),
            'logIps' => $plugin->getSettings()->logIpAddresses,
        ]);
    }

    public function actionRevoke(): ?Response
    {
        $this->requirePostRequest();
        $link = $this->findPostedLink();
        Plugin::getInstance()->links->revoke($link);

        return $this->asSuccess('Link revoked.');
    }

    public function actionDelete(): ?Response
    {
        $this->requirePostRequest();
        $link = $this->findPostedLink();
        Plugin::getInstance()->links->delete($link);

        return $this->asSuccess('Link deleted.', redirect: 'gatekeeper/links');
    }

    private function findPostedLink(): Link
    {
        $id = (int)$this->request->getRequiredBodyParam('id');

        return Plugin::getInstance()->links->getLinkById($id) ?? throw new NotFoundHttpException('Link not found');
    }

    private function sessionKey(int $id): string
    {
        return 'gatekeeper.newLink.' . $id;
    }

    private function expiryOptions(): array
    {
        return array_map(fn(int $days) => [
            'value' => $days,
            'label' => match ($days) {
                0 => 'Never',
                1 => '1 day',
                default => "{$days} days",
            },
        ], self::EXPIRY_OPTIONS);
    }

    private function siteOptions(): array
    {
        $options = [['value' => '', 'label' => 'All sites']];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $options[] = ['value' => $site->id, 'label' => $site->getName()];
        }

        return $options;
    }
}
