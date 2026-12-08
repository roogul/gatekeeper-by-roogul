<?php

namespace roogul\gatekeeper\models;

use craft\base\Model;

/**
 * Plugin settings. Stored in project config, and can be overridden per
 * environment in config/gatekeeper-by-roogul.php.
 *
 * The on/off state of maintenance mode is NOT a setting — it lives in the
 * database so it can be toggled on production with allowAdminChanges off.
 */
class Settings extends Model
{
    /**
     * Force maintenance on (true) or off (false) for every site, ignoring the
     * CP toggle. Leave null to use the CP toggle. Intended for config files:
     * 'forceMaintenance' => App::env('GATEKEEPER_MAINTENANCE')
     */
    public ?bool $forceMaintenance = null;

    /** Site template for the maintenance page. Empty = built-in page. */
    public string $maintenanceTemplate = '';

    /** Site template shown for expired, revoked or unknown links. Empty = built-in page. */
    public string $expiredTemplate = '';

    /**
     * Front-end path that serves the maintenance page while the site is closed.
     * Other URLs redirect here (302).
     */
    public string $maintenancePath = 'maintenance';

    /**
     * HTTP status for the HTML maintenance page. Defaults to 200 so uptime
     * monitors that follow the redirect don't treat the site as down. Use 503
     * when you want search engines to treat the outage as temporary.
     */
    public int $maintenanceStatusCode = 200;

    /** Seconds sent in the Retry-After header when the status is 503. */
    public int $retryAfter = 3600;

    /** IPs or CIDR ranges (v4 or v6) that bypass maintenance mode. */
    public array $allowedIps = [];

    /** URL path that access links live under, e.g. /access/<token>. */
    public string $accessPath = 'access';

    /** Name of the cookie that holds redeemed links. */
    public string $cookieName = 'gatekeeper_access';

    /** Default expiry for new links, in days. 0 = no expiry by default. */
    public int $defaultExpiryDays = 7;

    /**
     * Controller actions anyone can reach while maintenance is on.
     * Front-end login is here so people with the bypass permission can sign in.
     */
    public array $publicActions = [
        'users/login',
        'users/logout',
        'users/session-info',
        'users/forgot-password',
        'users/send-password-reset-email',
        'users/set-password',
        'assets/generate-transform',
    ];

    /**
     * Let link holders hit any action request (form posts, AJAX endpoints).
     * Each action still enforces its own permissions.
     */
    public bool $linkHoldersCanUseActions = true;

    /**
     * Let Craft's authenticated MCP server through while maintenance is on.
     * Requests to its route need credentials (an Authorization header), and its
     * auth route is always reachable so OAuth clients can connect. MCP still checks
     * each request itself. The public MCP server stays behind the maintenance page.
     */
    public bool $allowMcp = true;

    /** Store the IP address and user agent when a link is opened. */
    public bool $logIpAddresses = false;

    /** Failed link attempts allowed per IP, per 10 minutes. */
    public int $maxFailedAttempts = 20;

    public function setAttributes($values, $safeOnly = true): void
    {
        // Textarea input from the settings page: one per line.
        foreach (['allowedIps', 'publicActions'] as $key) {
            if (isset($values[$key]) && is_string($values[$key])) {
                $values[$key] = array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $values[$key]))));
            }
        }

        parent::setAttributes($values, $safeOnly);
    }

    protected function defineRules(): array
    {
        return [
            [['retryAfter', 'defaultExpiryDays', 'maxFailedAttempts'], 'integer', 'min' => 0],
            [['maintenanceStatusCode'], 'in', 'range' => [200, 503]],
            [['accessPath', 'maintenancePath', 'cookieName'], 'required'],
            [['accessPath', 'maintenancePath'], 'match', 'pattern' => '/^[a-z0-9\-_\/]+$/i'],
            [['cookieName'], 'match', 'pattern' => '/^[a-z0-9_\-]+$/i'],
            [['maintenanceTemplate', 'expiredTemplate'], 'string'],
            [['allowedIps', 'publicActions'], 'each', 'rule' => ['string']],
            [['linkHoldersCanUseActions', 'logIpAddresses', 'allowMcp'], 'boolean'],
            [['forceMaintenance'], 'boolean', 'skipOnEmpty' => true],
            [['maintenancePath'], 'validateMaintenancePath'],
        ];
    }

    public function validateMaintenancePath(string $attribute): void
    {
        $maintenance = trim((string)$this->$attribute, '/');
        $access = trim($this->accessPath, '/');

        if ($maintenance !== '' && $access !== '' && strcasecmp($maintenance, $access) === 0) {
            $this->addError($attribute, 'Must be different from the access link path.');
        }
    }
}
