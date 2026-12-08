# Changelog

## 1.0.3

- Craft's authenticated MCP server is allowed through during maintenance (*Allow Craft MCP*, on by default). The public MCP server stays behind the maintenance page.
- The HTML maintenance page now returns **200** by default so uptime monitors that follow the redirect (Oh Dear, etc.) don’t mark the site as down. Set *Maintenance page status* to 503 when you want search engines to treat the outage as temporary.

## 1.0.2

- Restyled the built-in maintenance and expired-link pages to match Handoff: centred layout, Satoshi type, the Gatekeeper logo and a small Gatekeeper by ROOGUL credit.

## 1.0.1

- Added the MIT licence.

## 1.0.0

- Initial release: per-site maintenance mode, access links (site or entry), CLI commands.
- While maintenance is on, visitors are redirected to a dedicated path (default `/maintenance`) instead of getting a 503 on every URL.
