# Gatekeeper by ROOGUL

Maintenance mode for Craft CMS 5, plus expiring access links so people outside the studio can still see the site, or a single entry, while it's closed.

- **Maintenance is per site.** Switch it on in the CP, from the command line or through an env var. Visitors are redirected to `/maintenance` (configurable). The page returns 200 by default so uptime monitors aren’t tripped; optionally 503 with `Retry-After` for search engines.
- **The state lives in the database, not project config.** You can toggle it on production with `allowAdminChanges` off.
- **Access links open the whole site or one entry.** Each link has a label, an expiry and an optional max-uses limit, and you can revoke it at any time.
- **Tokens are hashed.** The link is shown once when it's created and can't be recovered after that.
- **Bypasses:** a user permission, an IP/CIDR allowlist and Craft's own preview tokens.

## Requirements

Craft CMS 5.0+ and PHP 8.2+.

## Installation

```bash
composer require roogul/gatekeeper-by-roogul
php craft plugin/install gatekeeper-by-roogul
```

## Maintenance mode

Go to **Gatekeeper → Maintenance**. Each site has its own switch and an optional message.

While it's on, these get through:

| Who | How |
|---|---|
| Signed-in users with *Access the front end while maintenance mode is on* | Admins always do |
| Allowed IPs | Settings → *Allowed IP addresses*. Single IPs or CIDR, v4 or v6 |
| Access link holders | See below |
| Craft preview tokens | Live Preview and CP previews keep working |
| Craft MCP (authenticated server) | Requests to the MCP route with an `Authorization` header, and its auth route. The public MCP server stays behind the maintenance page. Toggle with *Allow Craft MCP* |
| Public actions | Login, password reset, `assets/generate-transform`, `app/health-check` (editable) |

Everyone else is redirected (302) to the maintenance path (default `/maintenance`), which serves your maintenance template — or the built-in page. The page returns **200** by default so uptime monitors that follow the redirect (Oh Dear, Pingdom, etc.) don’t mark the site as down. Switch **Maintenance page status** to 503 if you want search engines to treat the outage as temporary (`Retry-After` is sent only with 503). JSON requests still get `{ success: false, message }` with a 503 and no redirect.

### Command line

```bash
php craft gatekeeper-by-roogul/maintenance/on --site=default --message="Back at 3pm"
php craft gatekeeper-by-roogul/maintenance/off          # every site
php craft gatekeeper-by-roogul/maintenance/status
```

### Forcing it per environment

```php
// config/gatekeeper-by-roogul.php
return [
    'forceMaintenance' => craft\helpers\App::env('GATEKEEPER_MAINTENANCE'),
];
```

`true` forces every site on and `false` forces every site off. If the env var isn't set, the CP switch decides. See `config.example.php` for the other settings.

## Access links

Go to **Gatekeeper → Access links → New link**, or use **New access link** in an entry's sidebar.

- **The whole site:** a link for one site or all sites. Holders browse freely.
- **One entry:** only that entry's URL loads. Links to other pages redirect to the maintenance page.
- **Expires after:** 1–90 days, or never.
- **Max uses:** how many times the link can be opened. Each browser that opens it uses one, and then keeps access until the link expires or is revoked.

Opening `/access/<token>` sets a signed, HttpOnly cookie and redirects to the site or the entry. The cookie is re-checked on every request, so revoking a link takes effect immediately. Expired, revoked or used-up links show the expired template with a 410. Unknown tokens get a 404 and count towards the per-IP rate limit.

Links only matter while maintenance is on. When the site is live, everyone gets in anyway.

### Multi-site notes

- An entry link belongs to the site the entry was chosen on. To share the entry on another site, create the link from the entry's sidebar while you're editing that site.
- An "all sites" link is redeemed on the primary site's domain. If your sites use different domains, the cookie only covers that one, so make one link per site.

## Templates

Point **Maintenance template** and **Expired link template** at your own site templates. Set **Maintenance path** if you want a URL other than `/maintenance`. They receive:

- maintenance: `message`, `retryAfter`, `siteName`
- expired: `message`, `status` (404 / 410 / 429), `siteName`

In any template:

```twig
{% if craft.gatekeeper.link %}
  <div class="banner">Private preview – {{ craft.gatekeeper.link.label }}</div>
{% endif %}

{{ craft.gatekeeper.maintenance ? 'Site closed' }}
```

## Caching

While maintenance is on, every response the gate handles is sent with `Cache-Control: private, no-store` and `X-Robots-Tag: noindex`. That covers the maintenance page itself and pages served to people who are let through.

When maintenance is switched on or off, the plugin clears Craft's element caches and runs Blitz's *refresh all* if Blitz is installed. An edge cache (Cloudflare, Craft Cloud, Varnish) needs purging too, or it will keep serving the pages it cached while the site was live. Hook the event:

```php
use roogul\gatekeeper\events\MaintenanceEvent;
use roogul\gatekeeper\services\Maintenance;
use yii\base\Event;

Event::on(Maintenance::class, Maintenance::EVENT_AFTER_TOGGLE, function(MaintenanceEvent $e) {
    // purge the CDN for $e->siteId
});
```

If a template sets its own cache headers (`{% header %}`, `{% expires %}`), those override the plugin's.

## Permissions

- *Access the front end while maintenance mode is on*
- *Turn maintenance mode on and off*
- *Create, revoke and delete access links*

Settings are admin-only.

## Privacy

Logging is off by default. Every time a link is opened, the plugin records the time. Turn on **Log IP address and browser** to also store the IP and user agent.
