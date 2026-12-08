<?php

namespace roogul\gatekeeper\services;

use Craft;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\web\Response;
use craft\web\View;
use roogul\gatekeeper\models\Link;
use roogul\gatekeeper\Plugin;
use yii\base\Component;
use yii\web\Cookie;

/**
 * Decides, per front-end request, whether to let it through while
 * maintenance mode is on.
 */
class Gate extends Component
{
    /** Most links one browser can hold at once. */
    private const MAX_COOKIE_LINKS = 10;

    /** The link that let the current request through, if any. */
    private ?Link $_currentLink = null;

    public function handle(): void
    {
        $request = Craft::$app->getRequest();

        if ($request->getIsConsoleRequest() || $request->getIsCpRequest()) {
            return;
        }

        $plugin = Plugin::getInstance();
        $site = Craft::$app->getSites()->getCurrentSite();

        if (!$plugin->maintenance->isOn($site->id)) {
            return;
        }

        // From here on, nothing should be stored in a shared cache: the same URL
        // gets a different answer depending on who's asking.
        $this->preventCaching();

        if (
            $this->isAccessPath() ||
            $this->userCanBypass() ||
            $this->ipIsAllowed() ||
            $this->isPublicAction() ||
            $this->isMcpRequest() ||
            $this->hasValidCraftToken()
        ) {
            return;
        }

        foreach ($this->getCookieLinks() as $link) {
            if ($this->linkAllowsRequest($link, $site->id)) {
                $this->_currentLink = $link;
                $plugin->links->touch($link);
                return;
            }
        }

        $this->block();
    }

    /** The access link the visitor came in on, for templates that want a banner. */
    public function getCurrentLink(): ?Link
    {
        return $this->_currentLink;
    }

    // Link cookie
    // -------------------------------------------------------------------------

    /** @return Link[] Active links held by this browser. */
    public function getCookieLinks(): array
    {
        $links = [];

        foreach ($this->getCookieUids() as $uid) {
            $link = Plugin::getInstance()->links->getLinkByUid($uid);
            if ($link && $link->getIsActive()) {
                $links[] = $link;
            }
        }

        return $links;
    }

    /**
     * Adds a redeemed link to the browser's cookie. The cookie is signed with
     * Craft's security key, so its contents can't be forged.
     */
    public function addLinkToCookie(Link $link): void
    {
        $settings = Plugin::getInstance()->getSettings();

        $uids = array_values(array_unique(array_merge([$link->uid], $this->getCookieUids())));
        $uids = array_slice($uids, 0, self::MAX_COOKIE_LINKS);

        // Cookie lives as long as the longest-lived link in it, capped at a year.
        $expire = time() + 365 * 86400;
        $latest = 0;
        foreach ($uids as $uid) {
            $held = Plugin::getInstance()->links->getLinkByUid($uid);
            if (!$held) {
                continue;
            }
            if ($held->expiryDate === null) {
                $latest = $expire;
                break;
            }
            $latest = max($latest, $held->expiryDate->getTimestamp());
        }

        Craft::$app->getResponse()->getCookies()->add(new Cookie(Craft::cookieConfig([
            'name' => $settings->cookieName,
            'value' => Json::encode($uids),
            'expire' => min($latest ?: $expire, $expire),
        ])));
    }

    /** @return string[] */
    private function getCookieUids(): array
    {
        $value = Craft::$app->getRequest()->getCookies()->getValue(Plugin::getInstance()->getSettings()->cookieName);
        if (!$value || !is_string($value)) {
            return [];
        }

        $uids = Json::decodeIfJson($value);

        return is_array($uids) ? array_values(array_filter($uids, 'is_string')) : [];
    }

    // Checks
    // -------------------------------------------------------------------------

    private function isAccessPath(): bool
    {
        $path = trim(Plugin::getInstance()->getSettings()->accessPath, '/') . '/';

        return str_starts_with(Craft::$app->getRequest()->getPathInfo(), $path);
    }

    /** Whether this request is already on the dedicated maintenance URL. */
    private function isMaintenancePath(): bool
    {
        $expected = trim(Plugin::getInstance()->getSettings()->maintenancePath, '/');
        $actual = trim(Craft::$app->getRequest()->getPathInfo(), '/');

        return strcasecmp($expected, $actual) === 0;
    }

    private function userCanBypass(): bool
    {
        $user = Craft::$app->getUser();

        return !$user->getIsGuest() && $user->checkPermission(Plugin::PERMISSION_BYPASS);
    }

    private function ipIsAllowed(): bool
    {
        $ip = Craft::$app->getRequest()->getUserIP();
        if (!$ip) {
            return false;
        }

        foreach (Plugin::getInstance()->getSettings()->allowedIps as $rule) {
            if (self::ipMatches($ip, $rule)) {
                return true;
            }
        }

        return false;
    }

    private function isPublicAction(): bool
    {
        $request = Craft::$app->getRequest();
        if (!$request->getIsActionRequest()) {
            return false;
        }

        $action = implode('/', $request->getActionSegments() ?? []);
        $public = array_merge(['app/health-check'], Plugin::getInstance()->getSettings()->publicActions);

        return in_array($action, $public, true);
    }

    /**
     * Craft's authenticated MCP server. Its route only counts when the request
     * sends credentials, so the public MCP server (which shares the same path
     * when enabled) stays behind the maintenance page.
     */
    private function isMcpRequest(): bool
    {
        if (!Plugin::getInstance()->getSettings()->allowMcp) {
            return false;
        }

        $request = Craft::$app->getRequest();
        if ($request->getIsConsoleRequest() || $request->getIsCpRequest() || !Craft::$app->has('mcp')) {
            return false;
        }

        $mcp = Craft::$app->get('mcp')->getSettings();
        if (!$mcp->enabled) {
            return false;
        }

        $path = trim($request->getPathInfo(), '/');

        if ($path === trim($mcp->authorizationRoute, '/')) {
            return true;
        }

        return $path === trim($mcp->route, '/') && $request->getHeaders()->has('Authorization');
    }

    /**
     * Craft's own tokens (CP preview, Live Preview). The request resolves and
     * validates these once, so don't look them up again — that would spend
     * another use of a usage-limited token.
     */
    private function hasValidCraftToken(): bool
    {
        return Craft::$app->getRequest()->getHadToken();
    }

    private function linkAllowsRequest(Link $link, int $siteId): bool
    {
        if ($link->siteId !== null && $link->siteId !== $siteId) {
            return false;
        }

        if ($link->scope === Link::SCOPE_SITE) {
            return true;
        }

        $request = Craft::$app->getRequest();
        if ($request->getIsActionRequest()) {
            return Plugin::getInstance()->getSettings()->linkHoldersCanUseActions;
        }

        $element = Craft::$app->getUrlManager()->getMatchedElement();

        return $element && (int)$element->getCanonicalId() === $link->elementId;
    }

    // Responses
    // -------------------------------------------------------------------------

    private function preventCaching(): void
    {
        $headers = Craft::$app->getResponse()->getHeaders();
        $headers->set('Cache-Control', 'private, no-store, max-age=0');
        $headers->set('X-Robots-Tag', 'noindex, nofollow');
    }

    private function block(): void
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $request = Craft::$app->getRequest();
        $response = Craft::$app->getResponse();
        $message = $plugin->maintenance->getMessage();

        // HTML visitors land on one URL. Everything else redirects there.
        // The maintenance page itself defaults to 200 so monitors that follow
        // the redirect don't treat the site as down.
        if (!$request->getAcceptsJson() && !$this->isMaintenancePath()) {
            $response->redirect(UrlHelper::siteUrl(trim($settings->maintenancePath, '/')), 302);
            Craft::$app->end(0, $response);
        }

        if ($request->getAcceptsJson()) {
            $response->setStatusCode(503);
            if ($settings->retryAfter > 0) {
                $response->getHeaders()->set('Retry-After', (string)$settings->retryAfter);
            }
            $response->format = Response::FORMAT_JSON;
            $response->data = [
                'success' => false,
                'message' => $message ?: 'This site is down for maintenance.',
            ];
        } else {
            $status = $settings->maintenanceStatusCode === 503 ? 503 : 200;
            $response->setStatusCode($status);
            if ($status === 503 && $settings->retryAfter > 0) {
                $response->getHeaders()->set('Retry-After', (string)$settings->retryAfter);
            }
            $response->format = Response::FORMAT_HTML;
            $response->data = $this->render($settings->maintenanceTemplate, '_gatekeeper/maintenance', [
                'message' => $message,
                'retryAfter' => $settings->retryAfter,
            ]);
        }

        Craft::$app->end(0, $response);
    }

    /** Renders the site's own template if it exists, otherwise the built-in one. */
    public function render(string $template, string $fallback, array $variables = []): string
    {
        $view = Craft::$app->getView();
        $variables['siteName'] = Craft::$app->getSites()->getCurrentSite()->getName();

        if ($template && $view->doesTemplateExist($template, View::TEMPLATE_MODE_SITE)) {
            return $view->renderTemplate($template, $variables, View::TEMPLATE_MODE_SITE);
        }

        return $view->renderTemplate($fallback, $variables, View::TEMPLATE_MODE_SITE);
    }

    // Helpers
    // -------------------------------------------------------------------------

    /** Matches an IP against a single address or a CIDR range, v4 or v6. */
    public static function ipMatches(string $ip, string $rule): bool
    {
        $rule = trim($rule);
        if ($rule === '') {
            return false;
        }

        if (!str_contains($rule, '/')) {
            $ipBin = @inet_pton($ip);
            return $ipBin !== false && $ipBin === @inet_pton($rule);
        }

        [$subnet, $bits] = explode('/', $rule, 2);
        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);

        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $bits = (int)$bits;
        $maxBits = strlen($ipBin) * 8;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }

        $bytes = intdiv($bits, 8);
        $remainder = $bits % 8;

        if (strncmp($ipBin, $subnetBin, $bytes) !== 0) {
            return false;
        }

        if ($remainder === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (ord($ipBin[$bytes]) & $mask) === (ord($subnetBin[$bytes]) & $mask);
    }
}
