# Reference

## Classifying a copy

1. **`WP_ENVIRONMENT_TYPE`**, from wp-config.php or the server environment, when it is set. `staging`, `development` and `local` turn the guards on. `production` turns them off, unless the production hosts or the lock below say this domain is not the live one: a host's "clone site" and a backup restored on another server copy wp-config.php too, so its `production` proves nothing on a copy. The `axle_staging_guard_production_constant_wins` filter lets the constant win, for setups where every copy sets its own.
2. Otherwise **`AXLE_STAGING_GUARD_PRODUCTION_HOSTS`**, a list of the live site's domains. A domain on the list is production, anything else is staging. This is the most reliable option when the live site answers on several domains, and on multisite networks with mapped domains.
3. Otherwise the **production lock**, set on the live site from **Tools > Staging Guard** or with `wp axle-staging-guard lock-production`. It stores `sha256( 'axle-staging-guard|' . <live domain> )`. Any copy whose Site Address domain hashes differently is staging. Search-replace rewrites domain names in the database but not their hashes, so the lock survives a database copy. `www.example.com` and `example.com` count as the same domain.
4. Otherwise the **address** of the site, from `home_url()` only, never from the host of a request (source `address`). See [Knowing a copy by its address](#knowing-a-copy-by-its-address).
5. With none of these, WordPress assumes production and the plugin stays off.

On a live site where `WP_ENVIRONMENT_TYPE` says production and neither the lock nor the hosts constant is set, Site Health recommends setting the lock as well, and the lock card is shown on Tools > Staging Guard.

When the lock is what makes a copy staging, the admin bar on every screen is coloured and labelled, Tools > Staging Guard shows a warning until each admin dismisses it for that domain, and Site Health lists it as recommended. That is right on a real staging copy, and it is the only sign you would get if the live site's own address changed. Setting `WP_ENVIRONMENT_TYPE` on staging copies makes it explicit and removes the warning.

## Knowing a copy by its address

A **sure** match is an address only a copy or a development site has:

| Address | Type | Source |
| --- | --- | --- |
| `localhost`, `*.localhost`, `*.test`, `*.example`, `*.invalid` | local | [RFC 6761](https://www.rfc-editor.org/rfc/rfc6761) |
| `*.local` | local | [RFC 6762](https://www.rfc-editor.org/rfc/rfc6762) |
| `*.ddev.site` | local | [DDEV](https://docs.ddev.com/en/stable/users/usage/networking/) |
| `*.lndo.site` | local | [Lando](https://docs.lando.dev/landofile/proxy.html) |
| Loopback and private IP addresses | local | |
| `*.kinsta.cloud` | staging | [Kinsta](https://kinsta.com/docs/wordpress-hosting/wordpress-domains/wordpress-temporary-url/) |
| `*.wpengine.com` | staging | [WP Engine](https://wpengine.com/support/going-live/) |
| `*.wpenginepowered.com` | staging | [WP Engine](https://wpengine.com/support/environments/) |
| `*.cloudwaysapps.com` | staging | [Cloudways](https://support.cloudways.com/en/articles/5380509-how-to-recover-or-restore-a-deleted-application-or-server-on-cloudways) |
| `*.sg-host.com` | staging | [SiteGround](https://www.siteground.com/tutorials/wordpress/wordpress-automatic-migrator) |
| `dev-*.pantheonsite.io`, `test-*.pantheonsite.io` | staging | [Pantheon](https://docs.pantheon.io/guides/domains/platform-domains) |

A **maybe** match is a whole label of the host equal to `staging`, `stage`, `stg`, `dev`, `test`, `uat` or `preprod`, or ending in `-staging` or `-dev` (the ending of the domain, such as `.dev`, does not count), or a first folder of `/staging` or `/dev`. So is `*.instawp.xyz`, because [InstaWP](https://docs.instawp.com/faqs/blocked-by-firewall-or-antivirus) also hosts live sites. It only ever asks.

Whether a sure match guards by itself is saved once, in `axle_staging_guard_address_rules`:

| Site | Saved | What happens |
| --- | --- | --- |
| New install | `on` | A sure match is guarded from the first page |
| Update, and the address matches no sure rule | `on` | Nothing changes now. A later copy on a sure address is guarded |
| Update, and the address matches a sure rule | `ask` | Nothing changes. This may be a live site, so you are asked |

The question is one card on Tools > Staging Guard, never a notice elsewhere. **It is a copy, guard it** saves a hash of the address, folder included, so a copy of this database on another address is not guarded by the answer. **It is the live site** sets the production lock. The same card explains when guards are on because of the address. Each person can dismiss it until the address changes. Site Health names the address, and Network Admin > Settings > Staging Guard lists the sites of a network that are guarded this way. On a network each site decides for itself, when it is first visited.

`WP_ENVIRONMENT_TYPE`, the production hosts and the production lock always win over the address. A refresh of a copy from the live site takes a confirmed answer with it, so the copy asks again.

## Constants

| Constant | Values | Effect |
| --- | --- | --- |
| `AXLE_STAGING_GUARD_MAIL_MODE` | `block`, `redirect`, `allow` | Overrides the email setting. A `redirect` without a valid address falls back to `block` |
| `AXLE_STAGING_GUARD_REDIRECT_TO` | an email address | Where redirected email goes |
| `AXLE_STAGING_GUARD_ALLOWLIST` | addresses and `@domains`, comma separated | Recipients who always get email |
| `AXLE_STAGING_GUARD_HTTP_MODE` | `allow`, `log`, `block` | Overrides the outgoing request setting. An unknown value falls back to `block` |
| `AXLE_STAGING_GUARD_HTTP_ALLOWED_HOSTS` | hosts, comma or space separated, `*.example.com` for subdomains | Hosts that always go through, on top of the built-in ones |
| `AXLE_STAGING_GUARD_HTTP_BLOCKED_HOSTS` | hosts, same format | Hosts that are always blocked, in every mode |
| `AXLE_STAGING_GUARD_PRODUCTION_HOSTS` | domains, comma separated, with a port if they need one | The live site's domains. Decides production or staging before the lock |
| `AXLE_STAGING_GUARD_TRUSTED_PROXIES` | addresses and CIDR ranges, comma separated | A CDN or load balancer in front of the site. The password gate then reads the visitor's address from `X-Forwarded-For` |
| `AXLE_STAGING_GUARD_KEEP_BODIES` | `true`, `false` | Whether the log keeps message bodies |
| `AXLE_STAGING_GUARD_NOINDEX` | `true`, `false` | Whether staging copies are hidden from search engines |
| `AXLE_STAGING_GUARD_LOG_DAYS` | a number | Days a stopped email or request stays in its list. Default 7 |

When a constant is set, its setting on the screen is read-only.

## Hooks

| Hook | Type | Use |
| --- | --- | --- |
| `axle_staging_guard_environment` | filter | `( array $environment )`. Change the detected environment, see below |
| `axle_staging_guard_production_hosts` | filter | `( string[] $hosts )`. The live site's domains. Default from `AXLE_STAGING_GUARD_PRODUCTION_HOSTS` |
| `axle_staging_guard_mail_policy` | filter | `( array $policy, string $environment )`. The final email handling: `mode`, `redirect_to`, `allowlist`. For example redirect on staging but block on development. A redirect without a valid address still blocks |
| `axle_staging_guard_allow_email` | filter | `( bool $allow, array $atts )`. Let one email out untouched and unlogged, such as monitoring alerts to your own team |
| `axle_staging_guard_allowlist` | filter | `( string[] $allowlist )`. Addresses and `@domains` that still get email |
| `axle_staging_guard_redirect_subject` | filter | `( string $subject, string[] $stopped, array $atts )`. Subject of a redirected email. Default `[STAGING → original recipients] Subject` |
| `axle_staging_guard_noindex` | filter | `( bool $noindex )`. Whether staging copies are hidden from search engines |
| `axle_staging_guard_robots_txt` | filter | `( string $output )`. The robots.txt a staging copy serves |
| `axle_staging_guard_colours` | filter | `( array $colours )`. Admin bar colour per environment type. Anything but a hex colour falls back to the default |
| `axle_environment_type` | filter | `( string $type )`. Shared by the whole Axle family through `AxleUi::environment_type()`. Staging Guard answers with what it detected when core says production. Never changes another answer |
| `axle_staging_guard_environment_label` | filter | `( string $label, string $type )`. The environment name in the admin bar and on the screens, such as "UAT" |
| `axle_staging_guard_log_size` | filter | `( int $size )`. Stopped emails the log keeps at most. Default 1000 |
| `axle_staging_guard_http_mode` | filter | `( string $mode, string $environment )`. `allow`, `log` or `block`. An unknown value blocks |
| `axle_staging_guard_http_allowed_hosts` | filter | `( string[] $hosts )`. Hosts that always go through. `*.example.com` covers subdomains |
| `axle_staging_guard_http_blocked_hosts` | filter | `( string[] $hosts )`. Hosts that are always blocked, even in allow all and log only |
| `axle_staging_guard_http_block_live_writes` | filter | `( bool $block )`. Whether a copy is stopped from sending POST, PUT, PATCH or DELETE to the live site's address. Default true. Reads are never stopped by it |
| `axle_staging_guard_http_default_hosts` | filter | `( string[] $hosts )`. The built-in always-allowed hosts: WordPress.org and this site. Removing WordPress.org stops core updates on this copy |
| `axle_staging_guard_http_decision` | filter | `( array $decision, string $url, array $args )`. The decision for one request: `action` (`allow`, `log`, `block`), `reason`, `host`, `path`, `method`. Never runs on the live site. Do not store `$url`, it may hold a key |
| `axle_staging_guard_http_error_message` | filter | `( string $message, array $entry )`. The message of the `axle_staging_guard_http_blocked` error |
| `axle_staging_guard_http_log_size` | filter | `( int $size )`. Requests the list keeps at most. Default 1000 |
| `axle_staging_guard_log_days` | filter | `( int $days )`. Days a stopped email stays in the log |
| `axle_staging_guard_capability` | filter | `( string $capability )`. Who may see and change Axle Staging Guard. Default `manage_options`, or `manage_network_options` on multisite |
| `axle_staging_guard_mail_stopped` | action | `( array $entry, array $atts )`. Fires when an email is blocked or redirected. `$entry` has `id`, `to`, `subject`, `action`, `delivered` and `body` |
| `axle_staging_guard_http_blocked` | action | `( array $entry )`. A request was blocked. `$entry` has `id`, `method`, `host`, `path`, `action`, `reason` and `caller` |
| `axle_staging_guard_http_logged` | action | `( array $entry )`. A request went through in log only mode and was recorded |
| `axle_staging_guard_address_patterns` | filter | `( array $patterns )`. The address rules, each with `type` (local, staging or development), `strength` (sure or maybe) and `match` (a host with `*`, `label:name`, `path:/folder`, `ip:loopback` or `ip:private`). Runs while plugins load, so add it from a plugin or mu-plugin |
| `axle_staging_guard_address_match` | filter | `( array\|null $match, string $home_url )`. What the address looks like: `type`, `rule` and `strength`, or null. An unknown type counts as staging |
| `axle_staging_guard_address_question` | filter | `( string $question, string $address )`. The question on the card |
| `axle_staging_guard_address_confirmed` | action | `( string $answer, string $domain )`. A person said the address is a `copy` or the `live` site |
| `axle_staging_guard_guarded_by_address` | action | `( string $domain, string $type )`. The guards are on because of the address. Once for each address |
| `axle_staging_guard_production_locked` | action | `( string $domain )`. The production lock was set on this domain |
| `axle_staging_guard_production_unlocked` | action | The production lock was removed |
| `axle_staging_guard_settings_saved` | action | `( array $new, array $old )`. Settings were saved, from the screen or WP-CLI. The gate's password hash and secret are left out |
| `axle_staging_guard_log_cleared` | action | `( string $list, int $removed )`. A list was cleared by hand: `mail`, `http` or `held` |
| `axle_staging_guard_gate_enabled` | filter | `( bool $on )`. Whether the password gate is on. It cannot turn the gate on for the live site |
| `axle_staging_guard_gate_allow_request` | filter | `( bool $allowed, string $reason, string $path )`. Let a request past the gate. `$reason` is `user`, `ip`, `path`, `loopback`, `session`, `link` or empty. `loopback` is a signed request from this same site, made with `AxleUi::loopback_headers()`: it passes the gate and nothing else |
| `axle_staging_guard_gate_user_allowed` | filter | `( bool $allowed, WP_User $user )`. Whether a logged-in user skips the gate. Default true for every logged-in user, or with the "Only people who can edit posts" setting, true for users with `edit_posts` |
| `axle_staging_guard_gate_user_capability` | filter | `( string $capability )`. The capability a logged-in user needs to skip the gate when the gate is set to "Only people who can edit posts". Default `edit_posts` |
| `axle_staging_guard_gate_bypass_paths` | filter | `( string[] $paths )`. Paths that skip the gate. `*` matches anything. REST routes are matched as `/wp-json/<route>` |
| `axle_staging_guard_gate_allowed_ips` | filter | `( string[] $ips )`. Addresses and CIDR ranges that skip the gate |
| `axle_staging_guard_gate_client_ip` | filter | `( string $ip, string $remote )`. The visitor's address, worked out from `REMOTE_ADDR` and the trusted proxies. `$remote` is `REMOTE_ADDR` |
| `axle_staging_guard_trusted_proxies` | filter | `( string[] $proxies )`. Addresses and CIDR ranges of a CDN or load balancer whose `X-Forwarded-For` is believed. Default from `AXLE_STAGING_GUARD_TRUSTED_PROXIES`, or none |
| `axle_staging_guard_gate_forwarded_header` | filter | `( string $header )`. The header a trusted proxy puts the visitor's address in. Default `X-Forwarded-For`, read from the right |
| `axle_staging_guard_gate_ipv6_block` | filter | `( int $bits )`. Leading bits of an IPv6 address that count as one visitor for the lockout. Default 64, between 32 and 128 |
| `axle_staging_guard_gate_content_query_vars` | filter | `( string[] $vars )`. Query fields that stop an open path from opening the page. Default WordPress's public query vars, including the ones plugins add, without `paged`, `page` and `cpage` |
| `axle_staging_guard_production_constant_wins` | filter | `( bool $wins )`. Whether `WP_ENVIRONMENT_TYPE` set to production wins over the production hosts and the lock. Default false |
| `axle_staging_guard_held_actions_listed` | filter | `( int $count )`. How many due actions of each held Action Scheduler hook are listed at a time. Default 20 |
| `axle_staging_guard_gate_cookie_name` | filter | `( string $name )`. Name of the cookie that remembers a visitor |
| `axle_staging_guard_gate_session_hours` | filter | `( int $hours )`. How long a correct password keeps a visitor in. Default 12, between 1 and 720 |
| `axle_staging_guard_gate_max_attempts` | filter | `( int $attempts )`. Wrong passwords per IP address before a lockout. Default 5 |
| `axle_staging_guard_gate_lockout_minutes` | filter | `( int $minutes )`. How long a lockout lasts. Default 15 |
| `axle_staging_guard_gate_status` | filter | `( int $status )`. HTTP status of the gate screen. Default 401, between 400 and 599 |
| `axle_staging_guard_gate_message` | filter | `( string $text )`. The sentence above the password field |
| `axle_staging_guard_gate_label` | filter | `( string $label )`. The label of the password field |
| `axle_staging_guard_gate_button` | filter | `( string $text )`. The text of the button |
| `axle_staging_guard_gate_min_password_length` | filter | `( int $length )`. Shortest password accepted. Default 8, never below 4 |
| `axle_staging_guard_gate_link_durations` | filter | `( int[] $days )`. The lengths a share link can have. Default 1, 3, 7, 14 and 30. Anything outside 1 to 30 is dropped |
| `axle_staging_guard_gate_max_links` | filter | `( int $max )`. Share links that can exist at once. Default 50 |
| `axle_staging_guard_gate_link_retention_days` | filter | `( int $days )`. Days an expired link stays in the list. Default 30 |
| `axle_staging_guard_gate_link_url` | filter | `( string $url, array $link )`. The address of a share link |
| `axle_staging_guard_gate_turned_on` | action | The gate was turned on |
| `axle_staging_guard_gate_turned_off` | action | The gate was turned off |
| `axle_staging_guard_gate_password_changed` | action | The gate password changed. Everyone who entered the old one is signed out of the gate |
| `axle_staging_guard_gate_denied` | action | `( array $context )`. The gate stopped a request: `path` (no query string), `method` and `error` (empty, `password`, `expired`, `link`, `locked`, `rest` or `ajax`) |
| `axle_staging_guard_gate_unlocked` | action | `( string $ip )`. A visitor got in with the password |
| `axle_staging_guard_gate_locked_out` | action | `( string $ip, int $minutes )`. An address was locked out |
| `axle_staging_guard_gate_link_created` | action | `( array $link )`. A share link was made: `id`, `name`, `created`, `expires`, `last_used`, `uses`, `by` |
| `axle_staging_guard_gate_link_used` | action | `( array $link )`. Someone got in with a share link |
| `axle_staging_guard_gate_link_revoked` | action | `( array $link )`. A share link was revoked |
| `axle_staging_guard_test_mode_enabled` | filter | `( bool $enabled )`. Whether copies switch ticked items to test mode by themselves. Default true. Cannot make anything run on the live site |
| `axle_staging_guard_test_mode_adapters` | filter | `( array $adapters )`. The plugins that can be put in test mode: id => `label`, `note`, `capability` and `changes`, each change being `option`, `path` (keys to one value inside the option) and `test` (the value that means test mode). Optional: `mode`, a callable that returns what the plugin itself uses (`test`, `live` or `missing`), and `hold` (`gateways` id prefixes, live API `hosts`, `note`), used on a copy while the plugin cannot be put in test mode. Add your own, or remove a built-in one |
| `axle_staging_guard_test_mode_capability` | filter | `( string $capability, string $id )`. What a person needs, on top of the Staging Guard capability, to tick, untick or undo one item. Default `manage_woocommerce` for the WooCommerce gateways, `gravityforms_edit_settings` for Gravity Forms, `manage_options` for WP Mail SMTP |
| `axle_staging_guard_test_mode_recipe_saved` | action | `( string[] $items, string[] $old )`. The ticked items changed |
| `axle_staging_guard_test_mode_applied` | action | `( string $id, array $changes )`. A copy switched one item to test mode and the plugin reads test mode back. Each change has `option`, `path`, `had`, `old` and `new` |
| `axle_staging_guard_test_mode_failed` | action | `( string $id, array $changes )`. A copy switched one item but the plugin itself still reads live. `$changes` is what was written; Undo puts it back |
| `axle_staging_guard_live_values_undo_seconds` | filter | `( int $seconds )`. How long Undo can put test values back on the live site after "Put the live values back". Default 600 |
| `axle_staging_guard_live_values_restored` | action | `( string[] $items, string[] $still )`. On the live site, a person put back the live values of settings a copy left there. `$items` holds test-mode item ids, `search-engines`, `password-gate` and `held-tasks`. `$still` lists items the plugin still reads as test mode |
| `axle_staging_guard_staging_values_found` | action | `( array $found )`. On the first request on the live site after a copy's database came back to it. Finding id => `label`, `kind` (`test`, `mail`, `search`, `gate`, `held`), `now`, `back`, `restorable` and `how`. Fires once per push, for an alert or a log |
| `axle_staging_guard_profile_enabled` | filter | `( bool $on )`. Whether a copy keeps its own settings in a file and gets them back after a refresh from live. Default true on a copy. It never runs on the live site |
| `axle_staging_guard_profile_keys` | filter | `( string[] $keys )`. The settings a copy keeps. Names that are not on the built-in list are dropped: the production lock, the copy stamp and the live values can never be added |
| `axle_staging_guard_profile_restored` | action | `( string[] $keys )`. A copy got its own settings back after a refresh from live. Names only, no values |
| `axle_staging_guard_profile_undone` | action | `( string[] $keys )`. A person undid that restore |
| `axle_staging_guard_baseline_taken` | action | `( array $record )`. A copy took its starting point on its first request: when, option and role hashes, plugin versions, active plugins and the theme. No option value is in it |
| `axle_staging_guard_changes_ignored_options` | filter | `( string[] $patterns )`. Option names the comparison leaves out, `*` matches any run of characters. Default: transients, cron, active plugins, caches, locks and this plugin's own options |
| `axle_staging_guard_changes_option_limit` | filter | `( int $limit )`. Most option rows the record and the comparison read. Default 20000, between 100 and 100000 |
| `axle_staging_guard_changes_secret_pattern` | filter | `( string $pattern )`. A regular expression. An option whose name matches is listed without its value and left out of the script. An invalid pattern hides every value |
| `axle_staging_guard_changes_post_types` | filter | `( string[] $types )`. Post types checked for edits. Default every type with an admin screen and the Site Editor types |
| `axle_staging_guard_changes_content_limit` | filter | `( int $limit )`. Most edited posts listed. Default 100, between 1 and 500 |
| `axle_staging_guard_changes_report` | filter | `( array $report )`. The finished report: `since`, `options`, `plugins`, `theme`, `roles` and `content` |
| `axle_staging_guard_changes_script_lines` | filter | `( string[] $lines, array $report )`. The lines of the script for the live site |
| `axle_staging_guard_changes_script_skip` | filter | `( string[] $names )`. Options the script never carries to the live site, written as comments. Default `siteurl` and `home`, the address of the copy. Options a copy's test mode switched are always skipped |
| `axle_staging_guard_test_mode_finished` | action | `( string[] $items )`. A copy finished switching its ticked items |
| `axle_staging_guard_test_mode_undone` | action | `( string $id )`. A person put an item back to what it was |
| `axle_staging_guard_cron_protected_hooks` | filter | `( string[] $hooks )`. Scheduled hooks that are never held. Remove one to allow holding it. Names starting `wp_privacy_` or `recovery_mode_` are protected as well |
| `axle_staging_guard_cron_protected_prefixes` | filter | `( string[] $prefixes )`. Starts of hook names that are never held. Default `wp_privacy_` and `recovery_mode_` |
| `axle_staging_guard_cron_suggestions` | filter | `( string[] $patterns )`. Regular expressions, without delimiters, that pre-tick a task on the Scheduled tasks tab. Default newsletter, export, sync, feed, renewal and subscription payment |
| `axle_staging_guard_cron_held_hooks` | filter | `( string[] $hooks )`. The hooks held on this copy. Protected hooks are removed afterwards |
| `axle_staging_guard_cron_args_summary` | filter | `( string $summary, string $hook, array $args )`. How a held task's arguments are described. Do not store `$args` |
| `axle_staging_guard_cron_list_limit` | filter | `( int $limit )`. Tasks listed at most. Default 500 |
| `axle_staging_guard_held_log_size` | filter | `( int $size )`. Held runs the list keeps at most. Default 1000 |
| `axle_staging_guard_cron_held` | action | `( array $entry )`. A task was held and listed: `id`, `hook`, `due`, `args` (a summary) and `owner` |
| `axle_staging_guard_cron_hold_changed` | action | `( string[] $held, string[] $previous )`. The held list was saved |
| `axle_staging_guard_cron_run_once` | action | `( string $hook, array $args )`. A task is about to run once by hand |
| `axle_staging_guard.copiedMessage` | JS filter | `( string $message, string $link )`. What is announced after Copy link |
| `axle_staging_guard.confirmMessage` | JS filter | `( string $message, Element $step )`. What is announced when an in-place confirm step opens |
| `axle_staging_guard.announced` | JS action | `( string $message )`. Something was announced to screen readers |
| `axle_staging_guard_works_with` | filter | `( array $pair )`. The "Works well with Axle Smoke Test" line above the footer: `name`, `url` and `text`, where `%s` becomes the linked name. It is hidden once that plugin is active. Return an empty array to hide it always |
| `axle_staging_guard_before_footer` | action | Fires above the footer of the plugin's own screens |

## Answering other Axle plugins

Core calls every site production unless `WP_ENVIRONMENT_TYPE` is set, so a copy found by the production lock, the production hosts or its address still reports production to other plugins. Staging Guard hooks `axle_environment_type`, which the Axle family reads through `AxleUi::environment_type()`, and returns what it detected whenever core says production. An answer other than production is never changed.

## Changing the detected environment

```php
add_filter( 'axle_staging_guard_environment', function ( array $environment ) {
	// [ 'type' => 'production|staging|development|local', 'source' => 'constant|hosts|lock|address|default' ]
	if ( str_ends_with( $_SERVER['HTTP_HOST'] ?? '', '.test' ) ) {
		return array( 'type' => 'local', 'source' => 'filter' );
	}
	return $environment;
} );
```

## Abilities

On WordPress 6.9 and later, Axle Staging Guard registers a few read-only [abilities](https://developer.wordpress.org/apis/abilities/), which AI agents find and run through the [MCP adapter](https://github.com/WordPress/mcp-adapter) and anything else through the REST API under `/wp-abilities/v1/`. Each one is marked public, which the MCP adapter needs before it lists an ability.

They only read. Nothing that changes a setting, sends email, clears a list, holds a task, makes or revokes a share link or switches test mode can be called remotely: do that in wp-admin or with WP-CLI.

| Ability | Does | Needs |
| --- | --- | --- |
| `axle-staging-guard/get-environment` | Production, staging, development or local, how that was decided, and what happens to email, outgoing requests and search engines. An agent should ask this before sending email, calling an outside service, importing data or changing settings | `edit_posts`. Where redirected email goes is only shown with the Axle Staging Guard capability |
| `axle-staging-guard/test-url` | Says what would happen to a request to `url`: allowed, logged or blocked, and why. Sends and records nothing | the Axle Staging Guard capability |
| `axle-staging-guard/get-gate` | Whether the password gate is on, whether a password is set, the open IPs and paths, and how many share links work. No link names or addresses | the Axle Staging Guard capability |
| `axle-staging-guard/get-changes` | What changed on this copy since its first request: option names (no values, secrets marked), plugins, the theme, roles and edited posts the caller can edit. Empty on the live site | the Axle Staging Guard capability, and `edit_post` for each post |
| `axle-staging-guard/list-held-tasks` | The hooks held on this copy and the runs held recently, with a summary of their arguments, never the values. Input: `limit` | the Axle Staging Guard capability |
| `axle-staging-guard/list-test-mode` | The items that can be put in test mode, whether each is ticked, in test or live mode, and what happened on this copy. Only items the caller manages | the Axle Staging Guard capability, and the plugin's own capability per item |

## WP-CLI

```sh
wp axle-staging-guard status [--format=json]       # environment, how it was detected, what is guarded
wp axle-staging-guard lock-production              # mark the current domain as the live site
wp axle-staging-guard unlock-production
wp axle-staging-guard confirm-copy                 # this address is a copy: turn the guards on
wp axle-staging-guard log [--format=table|csv|json|count]
wp axle-staging-guard test-email <to>              # prints blocked, redirected, partly_blocked or sent
wp axle-staging-guard http-log [--format=table|csv|json|count]
wp axle-staging-guard test-url <url> [--method=GET] [--format=json]   # prints allowed, logged or blocked, and why
wp axle-staging-guard set <setting> <value>        # mail_mode, redirect_to, allowlist, keep_bodies, noindex, http_mode, http_allowlist, http_blocklist
wp axle-staging-guard clear-log [--list=mail|http|all]

wp axle-staging-guard gate on [--password=<password>]   # needs a password, set now or earlier
wp axle-staging-guard gate off
wp axle-staging-guard gate users <all|editors>   # which logged-in accounts skip the gate
wp axle-staging-guard gate status [--format=json]
wp axle-staging-guard gate link create <name> [--days=7] [--porcelain]   # prints the link
wp axle-staging-guard gate link list [--format=table|csv|json|ids|count]
wp axle-staging-guard gate link revoke <id>

wp axle-staging-guard test-mode list [--format=table|csv|json|ids|count]  # items, ticked or not, test or live, what happened here
wp axle-staging-guard test-mode tick <id>...        # run on the live site: every copy switches these on its first request
wp axle-staging-guard test-mode untick <id>...
wp axle-staging-guard test-mode run                 # switch the ticked items now, on this copy (refused on live)
wp axle-staging-guard test-mode undo <id>           # put one item back to what it was
wp axle-staging-guard test-mode restore-live        # on the live site: put back the live values of everything a copy left here (refused on copies)
wp axle-staging-guard changes list [--type=option|plugin|theme|role|content] [--format=table|csv|json|ids|count]  # what changed on this copy
wp axle-staging-guard changes script                # WP-CLI commands for the live site, to read and run by hand
wp axle-staging-guard changes start-over [--yes]    # count changes from now
wp axle-staging-guard profile status [--format=json]   # whether this copy's own settings are kept, and what the last restore changed
wp axle-staging-guard profile save                  # write the profile now
wp axle-staging-guard profile restore               # merge the saved profile into the settings now
wp axle-staging-guard profile undo                  # put back what the last restore replaced
wp axle-staging-guard profile forget                # delete the profile and start a new one

wp axle-staging-guard hold list [--format=table|csv|json|ids|count]      # every scheduled task and whether it is held
wp axle-staging-guard hold add <hook>...
wp axle-staging-guard hold remove <hook>...
wp axle-staging-guard hold run <hook>                                   # run a task once, now
wp axle-staging-guard hold log [--format=table|csv|json|count]
wp axle-staging-guard hold clear-log
```

## Password gate

On **Tools > Staging Guard > Password gate** you can put one shared password in front of a copy that is not the live site. Visitors who are not logged in see WordPress's own login screen (site icon, white box, core buttons) with a password field and a Log in link, which sends a team member to `wp-login.php` and back to the page they asked for. It is off until you turn it on, it needs a password before it can be turned on, and it never runs on the live site, whatever a filter says.

**What the gate screen does.** It answers `401` (`429` during a lockout), sends `X-Robots-Tag: noindex, nofollow`, a robots meta tag and no-cache headers, and defines `DONOTCACHEPAGE`. It loads core's login styles and nothing from the theme or from outside, so it shows the site's icon and name and nothing else. It has no dark mode, like the login screen. It works without JavaScript, is labelled for screen readers and is translatable. The form carries a nonce: a post without it checks nothing, and an expired one says so without counting a try. A password is compared as typed, as core compares login passwords: nothing is stripped or collapsed. A password set before 2.3 went through the cleanup of a text field (tags and `%xx` dropped, spaces collapsed), and is compared that way until it is changed. After a wrong password the page says so. After 5 wrong passwords from one visitor, that visitor is locked out for 15 minutes, even for the right password. Both numbers have filters. An IPv6 visitor counts by their /64 block, since one connection has a whole block to try from. The counter is kept in a transient under a hash of the address, never the address.

**Behind a CDN or load balancer.** Every visitor arrives from the proxy's address, so one person's wrong passwords would lock everyone out, and the allowed IP addresses would never match. List the proxy in `AXLE_STAGING_GUARD_TRUSTED_PROXIES` (addresses and CIDR ranges, comma separated) or the `axle_staging_guard_trusted_proxies` filter. When a request comes from a trusted proxy, the visitor is the first address from the right of `X-Forwarded-For` that is not a trusted proxy, so a visitor who sends the header straight to the site cannot choose an address.

**What it covers.** The front end, feeds, posting a comment, the REST API, `admin-ajax.php` (including the `wp_ajax_nopriv_*` actions that answer anonymous visitors), `admin-post.php` (including the `admin_post_nopriv_*` actions) and WooCommerce `?wc-ajax=` requests, which the gate stops before WooCommerce answers them. Add `/wp-admin/admin-ajax.php` or `/wp-admin/admin-post.php` to the open paths if a webhook, form or monitor needs it. `xmlrpc.php` is left alone.

**What it cannot cover.** Files in `wp-content/uploads` are served by the web server and never reach WordPress, so anyone with the exact address of an image or file can open it. Protect the folder at the server, for example with HTTP basic authentication for the whole staging site, if that matters.

**Who skips the gate**

| Who | How |
| --- | --- |
| Logged-in users | Every account by default. The gate setting "Logged-in people who skip the gate" can limit it to people who can edit posts (`edit_posts`, filterable with `axle_staging_guard_gate_user_capability`), so the customer or member accounts in a copied database see the password screen. `axle_staging_guard_gate_user_allowed` has the last word. REST requests need a logged-in user too, for example with an application password. A cookie login without a REST nonce counts as not logged in |
| IP addresses | A list of addresses and CIDR ranges (IPv4 and IPv6). `REMOTE_ADDR`, or behind a trusted proxy the visitor's address from `X-Forwarded-For` (see above) |
| Paths | A list such as `/health` or `/webhooks/*`. A `*` matches anything, and `/` alone is the home page. Paths are cleaned first, so `/health/../about` does not count as `/health`. A REST route is matched as `/wp-json/<route>`. A page request under an open path whose query string asks WordPress for other content (a post ID, a page name, a search, a feed, a post type, any public query var) is gated like any other, so `/` cannot show every post. `/*` and other patterns that match every path are refused when saved: they would turn the gate off |
| Always open | `/robots.txt`, `/favicon.ico`, `/wp-login.php` and `/wp-cron.php` |
| This site's own checks | A request that carries a valid `AxleUi::loopback_headers()` header: signed with a key only this site has, valid for two minutes, only sent to this site's own host. Smoke Test, Runtime Doctor and Wayback use it. It passes the gate and nothing else: nobody is signed in and no other guard is skipped |

**Share links.** Make a link for one person: a name ("For Priya at the client") and a length from 1 to 30 days. The link carries a signed token. Opening it sets a signed, HTTP-only cookie for the length of the link, and sends the visitor to the page they asked for with the token removed. No account is needed. The list shows when each link was last used and how many visits it had. Revoking a link deletes its record, which also ends every cookie it set, on the next page view. The password works the same way: it sets a signed cookie for 12 hours, bound to the password, so changing the password signs everyone out.

**Where it is stored.** In the plugin's settings option: the password as a WordPress password hash, a signing secret, the lists and the links. The link itself is never stored. It is built from the record, so a person who manages the plugin can copy it again.

## Test mode on every copy

A copy of the live database still holds the live site's payment and mail settings. Tick them once, on the live site, and every copy puts them in test mode by itself.

**Tick on live.** On **Tools > Staging Guard > Guards**, under "Test mode on every copy", tick the plugins that are set up on this site: WooPayments, Stripe for WooCommerce, PayPal Payments, Gravity Forms Stripe Add-On, WP Mail SMTP. Save. The list is stored in the database, does nothing on the live site and goes with every copy of it.

**First request on a copy.** When a request arrives on a copy (the environment is not production), each ticked item that has not been switched on this copy is switched to test mode, once. A copy is told apart by its address, so a second copy at another address switches again. Two requests at once cannot both record an old value. Nothing runs on the live site: the switch refuses unless the guards are on.

**What changes.** One value per plugin, the plugin's own test-mode switch: `test_mode` in `woocommerce_woocommerce_payments_settings`, `testmode` in `woocommerce_stripe_settings`, `sandbox_on` in `woocommerce-ppcp-settings` (PayPal Payments before 4, under its old settings screen), `api_mode` in `gravityformsaddon_gravityformsstripe_settings`, and `general > do_not_send` in `wp_mail_smtp`. Keys and every other setting are never read into the recipe and never touched. A setting that does not exist is never created, and no plugin is ever activated, deactivated, installed or removed. The old value is kept so each item has an Undo. An item that is already in test mode is left alone and cannot be undone, because nothing was changed.

**Read back.** After the switch the copy reads the mode the way the plugin reads it. WP Mail SMTP is asked through its own options class, so "Do Not Send" fixed in wp-config.php (`WPMS_ON` with `WPMS_DO_NOT_SEND`) counts. A value the plugin does not use, or a write that did not take, is "Not in test mode: still live" in red, never test mode, with an Undo for what was written, and Site Health on the copy reports it as critical.

**PayPal Payments 4.** PayPal Payments keeps its connection in `woocommerce-ppcp-data-common` since its new settings screen (the only one from 4.0). It calls the sandbox only when `sandbox_merchant` is true, that is, when a sandbox account is the connected one. There is no single value to switch, so nothing is written. While the live account is connected, a copy holds PayPal off at runtime: every gateway whose id starts with `ppcp-` leaves `woocommerce_available_payment_gateways`, and requests to `api-m.paypal.com` and `api.paypal.com` are blocked in every request mode (reason `test_mode_hold`), which also stops renewals and refunds from the copy. The item shows "Off on this copy". Connecting a sandbox account on the copy ends the hold; Undo releases it.

**Test mode that came back to live.** A copy's database pushed to live brings the values the copy switched, and the record of each switch. On the live site, an item counts when its option still holds the test value the copy wrote and the plugin itself reads test mode. Tools > Staging Guard > Guards then shows a red card naming each one, the item's badge reads "Test mode on the live site" (never green), and Site Health lists it as critical. "Put the live values back" writes each value back to what the copy recorded before its switch, or removes it when it did not exist, and nothing else. Undo is offered for ten minutes. The copy's record of each item is set aside, so the next copy switches it again. A value someone changed since is left alone. Only items the person manages are shown and put back. Nothing is shown outside the plugin's screen and Site Health.

## A staging database on the live site

A push from staging to live (a host's "push to live", WP Staging Pro, WP Migrate) or a copy's backup restored on live brings everything the copy changed. Staging Guard catches it on the first request.

**How it knows.** On its first request, a copy (any site where the guards are on) writes a stamp into the plugin's settings: when, and a hash of its domain, so a search-replace on the way back cannot rewrite it. The live site never writes a stamp. Instead it keeps a note of its own values for the switches a copy tends to change: each supported plugin's test-mode switch (only that value, never a key), `blog_public`, and this plugin's gate switch and held list. The note is taken on the first request after this version, again whenever one of those options is saved, and once a day on an admin request. A copy never changes it, so the note in a copy's database is the live site's values from when the copy was made. Setting the production lock on a domain drops any stamp: the database is that site's own from then on.

**What the first request does.** When the live site finds a stamp, it compares the values with its note and names what came from the copy. It stores what it found and fires `axle_staging_guard_staging_values_found` once. Nothing is changed. When nothing differs, the stamp is dropped without a word.

| Finding | Named when | Put back to |
| --- | --- | --- |
| A payment plugin in test mode | the plugin reads test mode and the note says live | the noted value, or the value the copy's recipe recorded before its switch |
| WP Mail SMTP sends nothing | "Do Not Send" is on and the note says off, whether the recipe or a person turned it on | the noted value |
| Search engines | "Discourage search engines" is on and the note says off | on |
| Password gate | on, and the note says off. It never runs on the live site, but every new copy would start with the copy's gate | off |
| Held tasks | the held list differs from the note. Runs the copy held are overdue on live and start on the next cron run, which the card says | the noted list |

A switch the live site had on itself (a shop in test mode before launch, search engines kept out) is never named. Without a note (a copy made before this version), test mode and "Discourage search engines" are still named, but not changed, since the live value is not known.

**On the screen.** Tools > Staging Guard > Guards shows a red card with each finding and what it goes back to. "Put the live values back" writes the live values and nothing else; a value someone changed since is left alone. Undo is offered for ten minutes (`axle_staging_guard_live_values_undo_seconds`). "Keep these values" takes them as the live site's own: the stamp goes and the note is taken again. Only items the person manages are shown and put back. Site Health on the live site lists the findings, and `wp axle-staging-guard test-mode restore-live` puts them back from the command line.

**Tell people.** A dismissible notice on Tools > Staging Guard lists what the first request changed, with an Undo link for each item and a "Got it" button. The Guards tab keeps a "What changed on this copy" table with the same Undo row actions. Undo puts the old value back, and the item is not switched again on that copy. Ticking it again lets it switch.

**Who can do what.** Tick, untick, undo and "Switch the waiting items now" need the Staging Guard capability and the plugin's own capability for that item (`manage_woocommerce` for the WooCommerce gateways). People without it do not see the item, and saving or switching never changes an item they cannot manage.

**Site Health.** On a copy, "Test mode could not be confirmed on this copy" (critical) lists ticked plugins whose switch the plugin does not use, and "Live payment or mail settings are still on this copy" lists plugins that are set up and not in test mode, ticked or not, leaving out plugins held off the copy. On the live site, "Settings from a staging copy are on the live site" lists what a copy left there: critical for test mode, no email and "Discourage search engines", recommended when only the gate or the held list came along.

**Adding a plugin.** Use `axle_staging_guard_test_mode_adapters`. An adapter is data: `label`, `note`, `capability` and one or more `changes`, each with the `option`, the `path` to one value inside it and the `test` value.

```php
add_filter( 'axle_staging_guard_test_mode_adapters', function ( array $adapters ) {
	$adapters['my-gateway'] = array(
		'label'      => 'My Gateway',
		'note'       => 'Switches to the sandbox.',
		'capability' => 'manage_woocommerce',
		'changes'    => array( array( 'option' => 'my_gateway_settings', 'path' => array( 'sandbox' ), 'test' => 'yes' ) ),
	);
	return $adapters;
} );
```

## What changed on this copy

On its first request a copy takes a starting point: a short hash of every option row, the plugins with their versions and which are active, the theme and a hash of each role's capabilities. No option value is stored. A fresh copy of the live site, or a database moved to another address, takes a new one. The live site never takes one.

**Tools > Staging Guard > Changes** compares the copy as it is now with that point:

- **Settings** added, changed or removed. Caches, counters, locks and this plugin's own options are left out (`axle_staging_guard_changes_ignored_options`). A setting the test-mode recipe switched is marked. Plain values are shown. A name that looks like a key, token, password or salt is listed by name only.
- **Plugins** added, removed, updated, activated or deactivated, and a changed theme.
- **Roles** added, removed or with other capabilities.
- **Content and Site Editor**: posts, pages, templates, template parts, navigation and styles edited since the starting point. Only posts the current user can edit are listed.

**Taking it to the live site.** The tab writes the settings and plugin switches as WP-CLI commands (`wp option update`, `wp plugin activate`). Secrets, content, Site Editor items, role capabilities and plugin installs are comments for a person to carry by hand. Nothing is applied from the screen: read the script, then run it on the live site. `wp axle-staging-guard changes script` prints the same text. Both commands run as the first administrator and say so when `--user` is not passed, because edited content is listed only for a user who may edit it.

"Start over" clears the list after a confirm step. It changes nothing on the site.

## Keeping a copy's own settings

A refresh from live replaces the database, and with it the gate, its share links, the allowed hosts and the held tasks. On a copy, every save also writes those settings to `wp-content/uploads/axle-staging-guard/profile-<hash>.php`, which a database refresh does not touch. When the first request after a refresh finds that the settings carry no marker for this domain, the file is merged back before the gate or any guard reads them.

| What | How |
| --- | --- |
| Kept | Email mode, test address and allowed addresses, body logging, search engine hiding, outgoing request mode and host lists, the gate (switch, password hash, signing key, IPs, paths, share links, which accounts skip it) and the held task list and choices |
| Never kept or restored | The production lock, the copy's stamp, the live site's note of its values, the test-mode recipe and the changes record. They belong to the database that came from live |
| Where | A file named from a keyed hash of the copy's domain, in a folder closed with `.htaccess`, `web.config` and an empty `index.php`. The file starts with a line that ends the script. The password hash and the signing key are sealed with a key from this site's salts, so a server that shows the file as text gives nothing away |
| Undo | What the restore replaced is kept in the settings. A notice on Tools > Staging Guard lists what came back, with **Undo** and **Keep and hide this**. `wp axle-staging-guard profile undo` does the same |
| First request on a new copy | Nothing to restore: the profile starts from the settings the copy has |

A link's use counter and last used time do not rewrite the file. Changing the site's salts makes the sealed values unreadable: the rest still comes back, and the gate has no password until one is set again. If a refresh also replaces the uploads folder there is no file, so the copy starts a new profile and nothing is restored; the plugin cannot tell that apart from a new copy. The live site writes and reads no profile. Deleting the plugin removes the folder, on every site of a network.

## Scheduled tasks

On **Tools > Staging Guard > Scheduled tasks**, every WP-Cron task and every hook with pending Action Scheduler actions is listed with its owner (the plugin or theme that registered it, when that can be traced), its next run, how often it repeats or how many actions wait, and a summary of its arguments. Tick the tasks to hold on this copy and save.

**Suggestions.** Tasks whose names contain newsletter, export, sync, feed, renewal, subscription and payment, webhook or automatewoo are ticked for you. A suggestion holds nothing until you save, and Site Health asks about suggestions nobody has decided on yet. The patterns have a filter.

**Held means not run.** WP-Cron asks WordPress for the tasks that are due. Held tasks are left out of that answer, so they are never started and never reschedule themselves. They stay on the schedule, which makes Site Health report them as late. That is expected on a copy. The first time a held run is due, it is listed under **Held tasks** with when it was due, its owner and a summary of its arguments: numbers and true or false as they are, text as its length, lists as their size. The values are never kept. Tasks started by `wp cron event run` are held too, because the callbacks of held hooks are taken off for that command, and a held single event that command takes off the schedule is put back at its time with its arguments. This plugin's own `wp axle-staging-guard hold run` is not held.

**Action Scheduler.** WooCommerce subscription renewals, webhook deliveries, AutomateWoo workflows and many mailers are Action Scheduler actions, not WP-Cron events. A queue runner (WP-Cron's, the async one or `wp action-scheduler run`, even with `--hooks`) claims a batch of due actions with one query; held hooks are left out of that query, through the `action_scheduler_claim_actions_order_by` filter (Action Scheduler 3.4 and later). Their actions stay pending, are never started, never reschedule themselves and never count as failed, and the rest of the queue runs as usual. Nothing in Action Scheduler's tables is changed. When a runner starts, up to 20 due actions of each held hook are listed under **Held tasks**, once a minute at most. Action Scheduler's own "Run" link on Tools > Scheduled Actions still runs one by hand.

**Run once.** The screen and `wp axle-staging-guard hold run <hook>` run a task now, with its own arguments, the way WP-Cron would: a repeating task is rescheduled and a single event is removed. For an Action Scheduler hook the soonest pending action runs through Action Scheduler's own runner and is marked complete. The task may contact the outside service it belongs to, which the screen says before it asks.

**Never held.** `wp_scheduled_delete`, `wp_scheduled_auto_draft_delete`, `delete_expired_transients`, `wp_privacy_delete_old_export_files`, `recovery_mode_clean_expired_keys`, `wp_delete_temp_updater_backups`, this plugin's own clean-up, and any hook starting `wp_privacy_`, `recovery_mode_` or `action_scheduler` (holding Action Scheduler's own runner would hold every action, not only the chosen ones). Update checks may be held. `axle_staging_guard_cron_protected_hooks` and `axle_staging_guard_cron_protected_prefixes` change the lists.

## Email

Email is handled on the `wp_mail` filter (recipients, subject, Cc and Bcc) and `pre_wp_mail` (stopping a blocked email and reporting it as sent, so password resets and forms behave normally). SMTP plugins that send through `wp_mail()` are covered. A plugin that replaces `wp_mail()` entirely cannot be intercepted; the settings screen and Site Health both say so.

## Outgoing requests

On a copy that is not live, requests made through the WordPress HTTP API (`wp_remote_get()`, `wp_remote_post()` and `wp_remote_request()`, which WordPress, WooCommerce gateways, CRM and marketing plugins, webhook plugins and license checks use) are checked on `pre_http_request`, before anything is sent. It runs first, so no other plugin's short circuit sees a request that is stopped.

**Modes**

| Mode | What happens to a host that is not allowed |
| --- | --- |
| Allow all | Goes through, nothing recorded. The default for sites that already had the plugin, so an update never changes what a staging site can reach |
| Log only | Goes through and is recorded. The default for a fresh install |
| Block all except allowed hosts | Fails with a `WP_Error` (code `axle_staging_guard_http_blocked`) and is recorded |

A fresh install starts on log only rather than block. Blocking everything on first activation also stops premium plugin updates and license checks, OAuth logins that exchange a token on the server, and oEmbed, which would leave a site that looks broken before anyone chose that. Log only changes nothing, and after a day of normal use the list shows which services the site calls, so the allowlist is written from facts. Site Health keeps recommending a decision while the mode is allow all.

**Never write to the live site.** Before any of that, a request that would change something on the live site is stopped in every mode, even when the host is on the allowlist: any method except GET, HEAD and OPTIONS, to the live site's address. The production lock keeps only a hash, so the host of each request is hashed (with and without `www.`, and with its port) and compared with the lock, and with `AXLE_STAGING_GUARD_PRODUCTION_HOSTS` when that is set. Reads still follow the rules below, so oEmbed and image downloads from the live site work. The request fails with a `WP_Error`, is recorded with the reason `live_site`, and the `axle_staging_guard_http_decision` filter cannot undo it. It needs the lock or the production hosts to be set, and only covers requests through the WordPress HTTP API: code that opens its own cURL handle is not seen. Turn it off with the `axle_staging_guard_http_block_live_writes` filter.

**Order of rules.** For each request: the blocklist first, which wins in every mode and over the allowlist. Then the hosts that are always allowed. Then your allowlist. Then the mode.

**Hosts that are always allowed**

| Host | Why |
| --- | --- |
| `wordpress.org`, `*.wordpress.org` | `api.wordpress.org` is core, plugin and theme update checks, translations and the plugin directory. `downloads.wordpress.org` serves the update packages. Without them Dashboard > Updates, Site Health and plugin installs fail. They are read-only and act on nobody's behalf |
| `w.org`, `*.w.org` | WordPress.org's short domain: plugin and emoji assets (`ps.w.org`, `s.w.org`) |
| this site's own host, and the `www.` variant | Loopback requests: WP-Cron spawning, the REST API health check in Site Health, and loopback editing checks. Both Site Address and WordPress Address are used |
| `localhost`, `127.0.0.0/8`, `::1`, `*.localhost` | Same machine: local object caches over HTTP, local search services, dev containers |

Everything else is left to the allowlist on purpose: other private network addresses can be production services (a shared database API or queue), and the same goes for any third-party host. Payment, CRM and webhook hosts such as `api.stripe.com`, `api.paypal.com`, `*.mailchimp.com`, `api.hubapi.com`, `*.salesforce.com`, `hooks.zapier.com`, `hook.make.com`, `hooks.slack.com` and analytics endpoints are therefore blocked in block mode unless you list them.

**Host patterns.** `api.example.com` matches that host. `*.example.com` matches every subdomain at any depth, not `example.com` itself, so list both when you need both. Ports, schemes and paths do not count. A bare `*` and `*.com` are refused because they would switch the guard off. Pasting a whole URL works: only its host is kept.

**The blocklist** is optional and empty by default. Hosts on it are blocked in every mode, so "allow all except these" is possible. It also beats the allowlist.

**What the list stores.** One entry per distinct method, host, path and caller, with a count and first and last seen times, so a cron job in a loop is one row. It never stores query strings, bodies or headers. Path parts that look like secrets or identifiers (Slack and Discord webhook tokens, Telegram bot tokens, Mailchimp's hash of an email address, anything with an `@`) are replaced with `{token}`, `{hash}` or `{email}`. The caller (`plugin:woocommerce`, `mu-plugin:sync`, `theme:my-theme`) is the nearest frame in the backtrace inside a plugin or theme folder, and is only worked out for requests that are stopped or recorded.

**What it cannot see.** Code that does not use the WordPress HTTP API: a PHP SDK that opens its own cURL handle or socket, `file_get_contents()` on a URL, and requests the browser makes. Test mode of a payment gateway is not special: `sandbox.paypal.com` or `api.stripe.com` with a test key are hosts like any other, so allow the ones you want to test against. If `WP_HTTP_BLOCK_EXTERNAL` is set, WordPress applies it after this check.

## Data

| Where | Contents |
| --- | --- |
| `axle_staging_guard_settings` option (autoloaded) | Email mode, test address, allowlist, keep-bodies and noindex switches, outgoing request mode and host lists, production lock hash |
| `axle_sg_mail` posts (private) | One per stopped email: recipients, subject, what happened and, only if keep-bodies is on, the message. Deleted after 7 days, and never more than 1,000 |
| `axle_sg_http` posts (private) | One per distinct outgoing request: method, host, masked path, caller, count and first seen. Deleted 7 days after they were last seen, and never more than 1,000 |
| `axle_staging_guard_lock_notice_dismissed` user meta | Which domain each admin hid the lock warning for |
| `axle_staging_guard_address_rules` option (autoloaded) | `on` or `ask` |
| `axle_staging_guard_copy_hash` option (autoloaded) | Hash of the address confirmed as a copy |
| `axle_staging_guard_address_seen` option (autoloaded) | Hash of the address the guards were last announced for |
| `axle_staging_guard_address_dismissed` user meta | Which address each admin hid the card for |
| `axle_staging_guard_steps_dismissed` user meta | Whether each admin hid the Get started card |
| `axle_sg_held` posts (private) | One per held run: task name, when it was due, owner and a summary of its arguments. Deleted after 7 days, and never more than 1,000 |
| Settings option, gate keys | The password hash, the signing secret, the allowed IPs and paths, and the share links: name, dates, visits and who made it. Links expired for 30 days are removed |
| `uploads/axle-staging-guard/profile-*.php` file (copies only) | The kept settings listed under Keeping a copy's own settings, with the password hash and the signing key sealed. Removed on uninstall |
| Settings option, profile keys | A marker (the domain hash and the time) and what the last restore replaced, for Undo |
| `axle_sg_gate_fail_*` transients | Wrong password counters, under a hash of the address, for 15 minutes |
| `axle_staging_guard_baseline` option (not autoloaded) | A copy's starting point: when it was taken, a 12 character hash for each option, plugin versions, active plugins, the theme and a hash for each role. No option value. Removed on uninstall |
| Settings option, push keys | A copy's stamp (time and a domain hash), the live site's note of its switches (each plugin's test-mode value, `blog_public`, the gate switch and the held list, never a key), what the last push brought and the Undo record |
| `axle_sg_live_values_noted` transient | That the live site noted its values today |

The `axle_staging_guard_purge_log` cron event runs hourly. Uninstalling removes all of it on every site of a multisite network.

## Privacy

The log can hold personal data: email addresses, subjects and, if you turn it on, message bodies, which may include password reset links. So:

- message bodies are off by default
- entries are deleted after 7 days (`AXLE_STAGING_GUARD_LOG_DAYS`)
- the log takes part in **Tools > Export Personal Data** and **Tools > Erase Personal Data**
- **Settings > Privacy** gets suggested text for your privacy policy

The request list holds no personal data by design: no query strings, bodies or headers, and path parts that look like email addresses, hashes or keys are masked. It is deleted on the same schedule, and the suggested privacy policy text mentions it, but it needs no export or erase entry. The held task list keeps no values either, only the task name, its owner and a summary of the arguments. The live site keeps no log at all.

The share links hold a name an administrator typed, which can be a person's name, and the ID of the user who made the link. They take part in **Tools > Export Personal Data**, which lists the links a person made, and **Tools > Erase Personal Data**, which clears the name and the maker but keeps the link working. Visitors who get in receive one cookie with a signed token and are not otherwise tracked. The same link names and maker IDs are in a copy's profile file in the uploads folder: erasing a person rewrites it, and the suggested privacy policy text mentions it.

## Multisite

On a network, only network admins (`manage_network_options`) can see and change Axle Staging Guard, so one site admin on a staging network cannot switch email back on for everyone. Put `WP_ENVIRONMENT_TYPE` or `AXLE_STAGING_GUARD_PRODUCTION_HOSTS` with every mapped domain in wp-config.php, and it covers the whole network. The password gate, its share links and the held tasks are saved per site, so each site of a network has its own password and its own schedule.

## WordPress VIP

VIP caches `robots.txt`. After the first deploy of Axle Staging Guard to a VIP staging environment, flush it from **Settings > Reading** by toggling "Discourage search engines" on and off.
