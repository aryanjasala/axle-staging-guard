<p align="center"><img src=".wordpress-org/icon-256x256.png" alt="" width="88"></p>

<h1 align="center">Axle Staging Guard</h1>

<p align="center">
  <a href="https://try.axlewp.com/axle-staging-guard"><img src="https://img.shields.io/badge/Try%20in-WordPress%20Playground-3858e9?logo=wordpress&logoColor=white" alt="Try in WordPress Playground"></a>
  <a href="https://github.com/aryanjasala/axle-staging-guard/releases/latest"><img src="https://img.shields.io/github/v/release/aryanjasala/axle-staging-guard?label=release&color=2271b1" alt="Latest release"></a>
  <img src="https://img.shields.io/badge/WordPress-6.6%2B-3858e9?logo=wordpress&logoColor=white" alt="WordPress 6.6+">
  <img src="https://img.shields.io/badge/PHP-7.4%2B-777bb4?logo=php&logoColor=white" alt="PHP 7.4+">
  <a href="LICENSE.md"><img src="https://img.shields.io/badge/license-GPL--2.0--or--later-blue" alt="License: GPL-2.0-or-later"></a>
  <br>
  <a href="https://github.com/aryanjasala/axle-staging-guard/actions/workflows/phpcs.yml"><img src="https://github.com/aryanjasala/axle-staging-guard/actions/workflows/phpcs.yml/badge.svg" alt="PHPCS"></a>
  <a href="https://github.com/aryanjasala/axle-staging-guard/actions/workflows/phpstan.yml"><img src="https://github.com/aryanjasala/axle-staging-guard/actions/workflows/phpstan.yml/badge.svg" alt="PHPStan"></a>
  <a href="https://github.com/aryanjasala/axle-staging-guard/actions/workflows/unit-tests.yml"><img src="https://github.com/aryanjasala/axle-staging-guard/actions/workflows/unit-tests.yml/badge.svg" alt="Unit tests"></a>
  <a href="https://github.com/aryanjasala/axle-staging-guard/actions/workflows/e2e-tests.yml"><img src="https://github.com/aryanjasala/axle-staging-guard/actions/workflows/e2e-tests.yml/badge.svg" alt="E2E tests"></a>
  <a href="https://github.com/aryanjasala/axle-staging-guard/actions/workflows/plugin-check.yml"><img src="https://github.com/aryanjasala/axle-staging-guard/actions/workflows/plugin-check.yml/badge.svg" alt="Plugin Check"></a>
</p>

<p align="center">Copied your live site to staging? Stop it emailing customers and showing in Google, and block live API calls when you choose.</p>

<p align="center">
  <img src=".github/media/demo.gif" alt="A staging copy with the orange admin bar blocking a test email, then sending email to one test inbox instead" width="880">
</p>

---

Every agency has a staging story: a copy of the live database goes to staging and emails every customer, Google indexes it, or someone spends an hour editing it thinking it was live. Axle Staging Guard guards against all three on every copy that is not production, and blocks, hides and holds nothing on the live site. It can also stop the copy from calling payment gateways, CRMs and webhooks with live keys, put a password in front of the copy so only the people you choose can see it, and hold the scheduled tasks that would reach the real world, such as a weekly newsletter export.

> [!NOTE]
> Free and open source under the GPL. No pro version, no upsells, no ads in wp-admin, no tracking. And it stays that way.
>
> Part of [Axle](https://axlewp.com/) by AryanX, a family of free plugins for running WordPress sites safely.

## Features

- Email: blocked, or sent to one test address with the real recipients in the subject. Cc and Bcc stripped
- **Always deliver to**: addresses and whole domains that still get email, so the team can test real flows
- Email log of the last 50 stopped emails, with bodies only if you turn that on
- Outgoing API calls: block everything except allowed hosts, or log only, for requests made through the WordPress HTTP API. A blocked call fails with a clear error, never a fake success. A new install starts by logging only
- A copy never writes to the live site: POST, PUT, PATCH and DELETE to the live site's address are stopped in every mode, and each one is logged as a call to the live site
- Request list with method, host, path, the plugin that made the call and how often, with secrets and query strings left out, and a **Test a URL** button
- Search engines: `X-Robots-Tag` header, `noindex, nofollow` meta tag, a blocking robots.txt, no sitemap
- Test mode on every copy: tick WooPayments, Stripe for WooCommerce, PayPal Payments, Gravity Forms Stripe or WP Mail SMTP on the live site. The tick list travels in the database and does nothing there. On the first request on a copy each ticked item switches to test mode once, the old value is kept, a notice on Tools > Staging Guard lists what changed and every item has an Undo. Only that one setting changes: no plugin is activated or deactivated. The copy reads the mode back the way the plugin reads it, PayPal Payments 4 on its live account is held off the copy, and test mode that a push brings back to the live site is named there with a one-click fix
- What changed on this copy: Tools > Staging Guard > Changes lists the settings, plugins, theme, roles and edited pages and Site Editor items that changed since the copy was made. Secrets are named, never shown. The changes come out as a WP-CLI script for the live site, to read and run by hand
- **Password gate**: visitors who are not logged in see WordPress's own login screen with a password field (401, never cached, never indexed), and a Log in link for the team. Off by default, never on the live site. Covers pages, feeds, comments, the REST API, admin-ajax.php and WooCommerce `?wc-ajax=`. Skip it by IP range or path, with a lockout after wrong passwords
- Share links: a named, timed link (1 to 30 days) that lets one person in without the password. The list shows when each was last used, and a revoked link ends access on the next page view
- Keeps this copy's own settings across a refresh from live: the gate, its share links, the allowed hosts and the held tasks are saved in a closed file in the uploads folder and come back on the first request after the database is replaced, with an Undo. When there is nothing to bring back, because the refresh replaced the uploads folder too or the file does not open on this site, Tools > Staging Guard says so
- Scheduled tasks: see every WP-Cron task and Action Scheduler hook (subscription renewals, webhook deliveries) with its owner and next run, tick the ones to hold on staging, and run one by hand. Held tasks are listed, never silently dropped
- Admin bar colored by environment, and `[Staging]` at the start of every browser tab title
- Staging database on the live site: each copy stamps its database, and the live site notes its own values. When staging is pushed to live, the first request names what came with it (test mode, WP Mail SMTP sending nothing, "Discourage search engines", the copy's gate and held tasks) on Tools > Staging Guard and in Site Health, with one click to put live back and Undo
- Production lock: mark the live site once, and every database copy on another domain counts as staging, even when a copied wp-config.php says production
- A copy known by its address: when nothing else says what a site is, an address that only a copy has (localhost, a private IP, a host's temporary domain) guards a new install from its first page, and a word such as staging in the address asks you. An update never turns guards on by itself
- Site Health checks that warn when email could still reach real people, when a staging copy is open to anyone, when risky tasks still run and when live payment or mail settings remain on a copy
- Other Axle plugins ask `AxleUi::environment_type()` ('is this live?'), and this plugin answers staging for a copy it found by lock, hosts or address, where core says production

## Install

1. Download `axle-staging-guard.zip` from the [latest release](https://github.com/aryanjasala/axle-staging-guard/releases/latest).
2. In WordPress, go to **Plugins > Add New Plugin > Upload Plugin**, choose the zip and activate it.

Or with WP-CLI:

```sh
wp plugin install https://github.com/aryanjasala/axle-staging-guard/releases/latest/download/axle-staging-guard.zip --activate
```

Needs WordPress 6.6+ and PHP 7.4+. To try it first, [try.axlewp.com/axle-staging-guard](https://try.axlewp.com/axle-staging-guard) opens a private WordPress in your browser with the latest release and some demo content. Nothing to install.

## Quick look

Pin the email behavior per environment in wp-config.php, so a database copy cannot change it:

```php
define( 'AXLE_STAGING_GUARD_MAIL_MODE', 'redirect' );   // block, redirect or allow
define( 'AXLE_STAGING_GUARD_REDIRECT_TO', 'qa@example.com' );
define( 'AXLE_STAGING_GUARD_ALLOWLIST', '@youragency.com' );
define( 'AXLE_STAGING_GUARD_HTTP_MODE', 'block' );      // allow, log or block
define( 'AXLE_STAGING_GUARD_HTTP_ALLOWED_HOSTS', 'sandbox.paypal.com, *.youragency.com' );
```

It decides a copy is not live from `WP_ENVIRONMENT_TYPE` when that is set, otherwise from the **production lock**: a hash of the live domain, which survives the search-replace step of a migration. With neither, it looks at the site's own address.

## Screenshots

<table>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-1.png" alt="The coloured admin bar on a staging copy"><br><sub>The coloured admin bar on a staging copy</sub></td>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-2.png" alt="Tools > Staging Guard: email, outgoing calls and test mode on every copy, with what the copy switched"><br><sub>Tools > Staging Guard: email, outgoing calls and test mode on every copy, with what the copy switched</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-3.png" alt="The password screen visitors see, in WordPress's own login look"><br><sub>The password screen visitors see, in WordPress's own login look</sub></td>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-4.png" alt="Share links, each named and timed, with when it was last used"><br><sub>Share links, each named and timed, with when it was last used</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-5.png" alt="Scheduled tasks, with the ones to hold on staging"><br><sub>Scheduled tasks, with the ones to hold on staging</sub></td>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-6.png" alt="The Logs tab: stopped email, the tools and stopped outgoing calls"><br><sub>The Logs tab: stopped email, the tools and stopped outgoing calls</sub></td>
  </tr>
</table>

## Documentation

| Doc | What it covers |
| --- | --- |
| [Reference](docs/REFERENCE.md) | Environment detection, constants, hooks, the password gate, scheduled tasks, abilities and WP-CLI |
| [Development](docs/DEVELOPMENT.md) | Local setup, commands and tests |
| [Contributing](docs/CONTRIBUTING.md) | Pull requests, required checks and PR titles |
| [Releasing](docs/RELEASING.md) | How merged pull requests become releases |
| [Security](docs/SECURITY.md) | Reporting a vulnerability |
| [readme.txt](readme.txt) | What WordPress.org shows, with the FAQ and changelog |

## Project structure

```
axle-staging-guard.php          plugin header and PSR-4 autoloader
src/
├── Plugin.php             creates the services, guards load only when not production
├── Settings.php           the settings option and allowlist parsing
├── Environment.php        environment detection and the production lock
├── AddressRules.php       addresses that look like a copy's
├── Mail/
│   ├── Guard.php          who an email may reach
│   └── Log.php            the stopped email list
├── Http/
│   ├── Rules.php          host patterns and the decision, no WordPress state
│   ├── Guard.php          pre_http_request, policy and caller detection
│   └── Log.php            the request list
├── Gate/
│   ├── Access.php         tokens, IP ranges and path patterns, no WordPress state
│   ├── Gate.php           the password gate: who passes, lockout, cookies
│   ├── Links.php          share links, and their privacy tools
│   └── Screen.php         the password screen
├── Cron/
│   ├── Tasks.php          the schedule, owners, suggestions, protected hooks
│   ├── Hold.php           holds tasks, runs one once
│   └── Log.php            the held list
├── TestMode/
│   ├── Adapters.php       where each plugin keeps its test-mode switch
│   └── Recipe.php         the ticked list, the first-request switch, Undo
├── Search/Robots.php      noindex header and tag, robots.txt, sitemaps
├── Admin/                 settings screen and its tabs, admin bar and tab titles
├── Health/SiteHealth.php  the Site Health checks
└── Cli/                   wp axle-staging-guard, gate, gate link, hold and test-mode
tests/
├── Unit/                  PHPUnit
└── e2e/                   Playwright specs and the Docker site
.wordpress-org/            screenshots
docs/                      reference, development, contributing, releasing
```

## More free plugins

Small plugins that each fill one gap in WordPress, all free with no pro version. Try them all together at [demo.axlewp.com](https://demo.axlewp.com/).

| | Plugin | What it does |
| --- | --- | --- |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-page-template-usage/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Page Template Usage](https://github.com/aryanjasala/axle-page-template-usage) | See which template every page uses, and fix the pages on a missing template |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-category-tag-trash/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Category & Tag Trash](https://github.com/aryanjasala/axle-category-tag-trash) | A trash for categories, tags and custom terms, with undo and full restore |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-read-only-mode/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Read-Only Mode](https://github.com/aryanjasala/axle-read-only-mode) | Read-only mode for WordPress during migrations and deploys |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-block-restore/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Block Restore](https://github.com/aryanjasala/axle-block-restore) | Restore a single block from an old revision, not the whole post |
| <img src="https://raw.githubusercontent.com/aryanjasala/activity-log-with-undo/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Activity Log with Undo](https://github.com/aryanjasala/activity-log-with-undo) | An activity log where every change you can reverse has an Undo button |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-agent-approvals/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Agent Approvals](https://github.com/aryanjasala/axle-agent-approvals) | Hold risky AI agent calls for approval, preview what they change, and roll back a session |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-ai-guard/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle AI Guard](https://github.com/aryanjasala/axle-ai-guard) | See and control every AI call your plugins make: cost, data sent, budgets and a kill switch |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-config-sync/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Config Sync](https://github.com/aryanjasala/axle-config-sync) | Keep settings in git, diff them against the live site, apply with a preview and undo |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-leftovers/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Leftovers](https://github.com/aryanjasala/axle-leftovers) | Find what deleted plugins and themes left behind, see who owns it and why, and clean it up with undo |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-license-tracker/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle License Tracker](https://github.com/aryanjasala/axle-license-tracker) | See which premium plugins are licensed, which lapsed and stopped getting updates, and what renews when |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-review/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Review](https://github.com/aryanjasala/axle-review) | Share drafts through private links, collect outside feedback as block Notes, and know when an approval is out of date |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-runtime-doctor/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Runtime Doctor](https://github.com/aryanjasala/axle-runtime-doctor) | Check OPcache coverage, the object cache, PHP support and limits, cron and more, with the fix for your host |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-sessions/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Sessions](https://github.com/aryanjasala/axle-sessions) | See every device signed in, sign out one, and limit sessions per role |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-smoke-test/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Smoke Test](https://github.com/aryanjasala/axle-smoke-test) | Check key pages after every update or deploy, see what broke and roll it back |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-trash/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Trash](https://github.com/aryanjasala/axle-trash) | Templates, patterns, navigation menus, fonts and deleted users go to a trash first, with their original ID |
| <img src="https://raw.githubusercontent.com/aryanjasala/block-doctor/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Block Doctor](https://github.com/aryanjasala/block-doctor) | Scan the site for broken blocks and fix them in bulk, with undo. See which posts use each block before you switch a plugin off |
| <img src="https://raw.githubusercontent.com/aryanjasala/block-theme-ops/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Block Theme Ops](https://github.com/aryanjasala/block-theme-ops) | Find Site Editor changes that override your theme files, merge a theme update into them, reset them, send them to Git, move them to another site or lock them |
| <img src="https://raw.githubusercontent.com/aryanjasala/role-right-sizer/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Role Right-Sizer](https://github.com/aryanjasala/role-right-sizer) | Recommends the smallest role each user needs, from what they actually do |
| <img src="https://raw.githubusercontent.com/aryanjasala/update-rehearsal/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Update Rehearsal](https://github.com/aryanjasala/update-rehearsal) | Try plugin, theme, core and PHP updates, a new plugin, or life without one, on a disposable copy of your site in WordPress Playground first |

## License

Copyright Aryan Jasala. Licensed under [GPL-2.0-or-later](LICENSE.md).
