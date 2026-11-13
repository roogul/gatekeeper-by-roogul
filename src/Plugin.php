<?php

namespace roogul\gatekeeper;

use Craft;
use craft\base\Element;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\elements\Entry;
use craft\events\DefineHtmlEvent;
use craft\events\RegisterTemplateRootsEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\services\UserPermissions;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use craft\web\View;
use roogul\gatekeeper\models\Settings;
use roogul\gatekeeper\services\Gate;
use roogul\gatekeeper\services\Links;
use roogul\gatekeeper\services\Maintenance;
use roogul\gatekeeper\web\twig\GatekeeperVariable;
use yii\base\Event;

/**
 * Gatekeeper by ROOGUL
 *
 * Maintenance mode per site, plus expiring access links that let external
 * people through the gate — either to the whole site or to a single entry.
 *
 * @property-read Maintenance $maintenance
 * @property-read Links $links
 * @property-read Gate $gate
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public const HANDLE = 'gatekeeper-by-roogul';

    public const PERMISSION_BYPASS = 'gatekeeper:bypass';
    public const PERMISSION_MAINTENANCE = 'gatekeeper:manageMaintenance';
    public const PERMISSION_LINKS = 'gatekeeper:manageLinks';

    public string $schemaVersion = '1.0.0';
    public bool $hasCpSection = true;
    public bool $hasCpSettings = true;

    public static function config(): array
    {
        return [
            'components' => [
                'maintenance' => Maintenance::class,
                'links' => Links::class,
                'gate' => Gate::class,
            ],
        ];
    }

    public function init(): void
    {
        parent::init();

        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            $this->controllerNamespace = 'roogul\\gatekeeper\\console\\controllers';
        }

        $this->registerPermissions();
        $this->registerSiteRoutes();
        $this->registerCpRoutes();
        $this->registerTemplateRoots();
        $this->registerVariable();
        $this->registerEntrySidebar();

        // The gate itself. Runs once Craft is fully initialised, before routing.
        Craft::$app->onInit(function() {
            $this->gate->handle();
        });
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    protected function settingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate('gatekeeper-by-roogul/settings', [
            'settings' => $this->getSettings(),
        ]);
    }

    public function getCpNavItem(): ?array
    {
        $user = Craft::$app->getUser();
        $canMaintenance = $user->checkPermission(self::PERMISSION_MAINTENANCE);
        $canLinks = $user->checkPermission(self::PERMISSION_LINKS);

        if (!$canMaintenance && !$canLinks) {
            return null;
        }

        $item = parent::getCpNavItem();
        $item['label'] = 'Gatekeeper';
        $item['url'] = $canMaintenance ? 'gatekeeper' : 'gatekeeper/links';
        $item['subnav'] = [];

        if ($canMaintenance) {
            $item['subnav']['maintenance'] = ['label' => 'Maintenance', 'url' => 'gatekeeper'];
        }
        if ($canLinks) {
            $item['subnav']['links'] = ['label' => 'Access links', 'url' => 'gatekeeper/links'];
        }
        if ($user->getIsAdmin() && Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            $item['subnav']['settings'] = ['label' => 'Settings', 'url' => 'settings/plugins/' . self::HANDLE];
        }

        return $item;
    }

    private function registerPermissions(): void
    {
        Event::on(UserPermissions::class, UserPermissions::EVENT_REGISTER_PERMISSIONS, function(RegisterUserPermissionsEvent $e) {
            $e->permissions[] = [
                'heading' => 'Gatekeeper',
                'permissions' => [
                    self::PERMISSION_BYPASS => ['label' => 'Access the front end while maintenance mode is on'],
                    self::PERMISSION_MAINTENANCE => ['label' => 'Turn maintenance mode on and off'],
                    self::PERMISSION_LINKS => ['label' => 'Create, revoke and delete access links'],
                ],
            ];
        });
    }

    private function registerSiteRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_SITE_URL_RULES, function(RegisterUrlRulesEvent $e) {
            $path = trim($this->getSettings()->accessPath, '/');
            $e->rules[$path . '/<token:[A-Za-z0-9_\-]+>'] = self::HANDLE . '/access/redeem';
        });
    }

    private function registerCpRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, function(RegisterUrlRulesEvent $e) {
            $e->rules['gatekeeper'] = self::HANDLE . '/maintenance/index';
            $e->rules['gatekeeper/links'] = self::HANDLE . '/links/index';
            $e->rules['gatekeeper/links/new'] = self::HANDLE . '/links/edit';
            $e->rules['gatekeeper/links/<linkId:\d+>'] = self::HANDLE . '/links/view';
        });
    }

    private function registerTemplateRoots(): void
    {
        // Default front-end templates, used when no custom template is set.
        Event::on(View::class, View::EVENT_REGISTER_SITE_TEMPLATE_ROOTS, function(RegisterTemplateRootsEvent $e) {
            $e->roots['_gatekeeper'] = __DIR__ . '/templates/_site';
        });
    }

    private function registerVariable(): void
    {
        Event::on(CraftVariable::class, CraftVariable::EVENT_INIT, function(Event $e) {
            /** @var CraftVariable $variable */
            $variable = $e->sender;
            $variable->set('gatekeeper', GatekeeperVariable::class);
        });
    }

    private function registerEntrySidebar(): void
    {
        Event::on(Entry::class, Element::EVENT_DEFINE_SIDEBAR_HTML, function(DefineHtmlEvent $e) {
            /** @var Entry $entry */
            $entry = $e->sender;

            // Provisional drafts (an entry mid-edit) point back at the live entry.
            if ($entry->getIsUnpublishedDraft() || $entry->getIsRevision()) {
                return;
            }
            $entry = $entry->getCanonical();

            if (
                !$entry->id ||
                !$entry->getUrl() ||
                !Craft::$app->getUser()->checkPermission(self::PERMISSION_LINKS)
            ) {
                return;
            }

            $e->html .= Craft::$app->getView()->renderTemplate('gatekeeper-by-roogul/_sidebar', [
                'entry' => $entry,
                'links' => $this->links->getLinksForElement($entry->id, $entry->siteId),
            ], View::TEMPLATE_MODE_CP);
        });
    }
}
