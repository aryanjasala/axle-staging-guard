=== Axle Staging Guard ===
Contributors: aryanjasala
Tags: staging, disable emails, email, noindex, password protect
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.8.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Copied your live site to staging? Stop it emailing customers and showing in Google, and block live API calls when you choose.

== Description ==

A copy of the live database goes to staging, and then:

* a scheduled task emails every customer from the staging site,
* Google indexes staging.example.com and it outranks the real site,
* someone spends an hour editing staging, thinking it was live.

The copy also keeps talking to your payment gateway, CRM, Mailchimp list or Zapier webhooks with the live keys it inherited. And someone can find staging.example.com in a certificate log, with the unfinished site open to anyone who has the address.

Axle Staging Guard guards against all of these, on every copy that is not the live site.

**On staging, development and local copies it:**

* Blocks all outgoing email, or sends it all to one test address with the real recipients shown in the subject. Cc and Bcc recipients are removed too.
* Lets your own team keep receiving email: list addresses or whole domains (@youragency.com) under "Always deliver to".
* Keeps a list of the last 50 stopped emails (recipient, subject and time), so you can see what would have gone out. Turn on "keep message bodies" to check email content as well.
* Sends a test email from the settings screen, so you can see exactly what happens to email from this copy.
* Blocks outgoing API calls except to hosts you allow, or just logs them. It covers requests made through the WordPress HTTP API, which is what payment gateways, CRM and marketing plugins, webhook plugins, Slack notifications and license checks use. A blocked call fails with a clear error, never a fake success. A new install starts by logging calls only, until you choose blocking.
* Never lets a copy write to the live site. A POST, PUT, PATCH or DELETE to the live site's address is stopped in every mode, even on the allowed list, and logged as a call to the live site. Reads still follow your rules. It needs the production lock or the production hosts to be set.
* Always lets through what WordPress needs: wordpress.org and its subdomains (updates, translations, the plugin directory), the site's own address and localhost. Add your own hosts, with wildcards like `*.example.com`.
* Keeps a list of the stopped or logged calls: method, host, path, the plugin that made them and how often. No query strings, bodies or headers, and keys in webhook URLs are masked.
* "Test a URL" shows what would happen to a request, without sending it.
* Hides the site from search engines with an `X-Robots-Tag` header, a `noindex, nofollow` robots meta tag and a robots.txt that blocks everything, and turns off the XML sitemap.
* Colours the whole admin bar (orange for staging, blue for development, green for local) and labels it, on the dashboard and on the front end.
* Adds the environment to every browser tab title, for example "[Staging] Posts", so the right tab is easy to find.
* Puts a password in front of the copy. Visitors who are not logged in see a small password screen instead of the site. It is off until you turn it on, and the screen is never cached or indexed. Logged-in users (everyone with an account, or only people who can edit posts, your choice), IP addresses and paths you list (a health check, a webhook) skip it, and wrong passwords lock an address out for a while.
* Makes share links for the gate: one named link per person ("For Priya at the client"), valid for 1 to 30 days, with the time it was last used in the list. Revoke a link and that person is out on their next page view. No account needed.
* Keeps the copy's own settings across a refresh from live. The gate, its share links, the allowed hosts and the held tasks are saved in a closed file in the uploads folder, and come back on the first request after the database is replaced. A notice on the plugin screen lists what came back, with Undo. When there is nothing to bring back, it says that too.
* Lists every scheduled task (WP-Cron and Action Scheduler) with its owner and next run, and holds the ones you tick on staging, such as a weekly newsletter export, a subscription renewal or a webhook delivery. Tasks that look risky are ticked for you, but nothing is held until you save. A held task is listed with when it was due, never dropped silently, and you can run it once by hand. WordPress's own clean-up and privacy tasks cannot be held.
* Switches payment and mail plugins to test mode by itself on every copy. On the live site you tick what to switch (WooPayments, Stripe for WooCommerce, PayPal Payments, Gravity Forms Stripe Add-On, WP Mail SMTP). The choice is saved in the database, does nothing on the live site and travels with every copy. On the first request on a copy each ticked item switches to test mode once, the old value is kept, a notice on Tools > Staging Guard lists what changed, and each item has an Undo. Only that one setting changes: no plugin is activated or deactivated. After the switch the copy reads the mode back the way the plugin reads it, and says so plainly when a plugin is still live.
* Catches a staging database on the live site. When a copy's database is pushed to live (a host's "push to live", WP Staging Pro, WP Migrate) or a copy's backup is restored there, the first request on live names what came with it: payment plugins in test mode, WP Mail SMTP sending nothing, "Discourage search engines", the copy's password gate and held tasks. Tools > Staging Guard and Site Health show them, and one click puts the live values back, with Undo.
* Lists what changed on a copy since it was made: settings, plugins, the theme, roles and the pages and Site Editor items edited since. Values are shown only for plain settings, and anything that looks like a key, token or password is named and never shown. The changes come out as a list of WP-CLI commands for the live site, which you read and run yourself.
* Knows a copy by its address when nothing else says what the site is. An address that only a copy has, such as localhost, a private IP or a host's temporary domain, guards a new install from its first page. A word such as staging in the address asks you first. An update never turns guards on by itself.
* Adds Site Health checks that warn when email from a staging copy could still reach real people, when staging copies of the live site would not be detected, when a staging copy is open to anyone, and when tasks that look risky still run.
* Has a Help tab on every screen and works with the keyboard and screen readers.

**On the live site it blocks, hides and holds nothing.** It keeps a note of the live values of the settings a copy tends to change, so that when a copy is pushed over live it can name what came along, and put it back if you click.

Free and open source under the GPL. No pro version, no upsells, no ads in wp-admin, no tracking. And it stays that way.

Part of [Axle](https://axlewp.com/) by AryanX, a family of free plugins for running WordPress sites safely.

= How it knows which copy is live =

1. If `WP_ENVIRONMENT_TYPE` is set in wp-config.php or in the server environment, it uses that. This is the WordPress standard, and many hosts set it for you. One exception: when it says production but the production lock (below) names another domain, the copy is staging. A host's "clone site" copies wp-config.php too, so "production" can arrive on a copy.
2. Otherwise, use the **production lock**: on the live site, go to Tools > Staging Guard and click "This is the live site". From then on, any copy of the database running on a different domain is treated as staging, with no wp-config.php change.

The lock stores a hash of the live domain instead of the domain itself. Migration tools that search and replace the domain name in the database leave the hash alone, so the lock survives the copy to staging.

3. Otherwise, look at the site's own address. On a new install, addresses such as localhost, *.test, *.local, private IP addresses and hosts' temporary domains (kinsta.cloud, wpengine.com, wpenginepowered.com, cloudwaysapps.com, sg-host.com, and dev- and test- sites on pantheonsite.io) are treated as copies. A word such as staging or dev in the address only asks. After an update, a site already on such an address is asked too, so its email does not stop. The answer is one card on Tools > Staging Guard.

If none of these applies, WordPress assumes production and Axle Staging Guard stays off.

= Settings in wp-config.php =

Fix the email behaviour per environment, so a database copy cannot change it:

`define( 'AXLE_STAGING_GUARD_MAIL_MODE', 'redirect' ); // block, redirect or allow`
`define( 'AXLE_STAGING_GUARD_REDIRECT_TO', 'qa@example.com' );`
`define( 'AXLE_STAGING_GUARD_ALLOWLIST', '@youragency.com, client@example.com' );`
`define( 'AXLE_STAGING_GUARD_HTTP_MODE', 'block' ); // allow, log or block`
`define( 'AXLE_STAGING_GUARD_HTTP_ALLOWED_HOSTS', 'sandbox.paypal.com, *.youragency.com' );`
`define( 'AXLE_STAGING_GUARD_HTTP_BLOCKED_HOSTS', 'hooks.slack.com' ); // always blocked, in every mode`
`define( 'AXLE_STAGING_GUARD_PRODUCTION_HOSTS', 'example.com, shop.example.com' ); // the live domains`
`define( 'AXLE_STAGING_GUARD_KEEP_BODIES', false );`
`define( 'AXLE_STAGING_GUARD_NOINDEX', true );`
`define( 'AXLE_STAGING_GUARD_LOG_DAYS', 7 );`

= WP-CLI =

* `wp axle-staging-guard status` shows the environment, how it was detected, and what is guarded.
* `wp axle-staging-guard lock-production` marks the current domain as the live site.
* `wp axle-staging-guard unlock-production` removes the lock.
* `wp axle-staging-guard confirm-copy` says this address is a copy and turns the guards on.
* `wp axle-staging-guard log` lists stopped email.
* `wp axle-staging-guard test-email you@example.com` sends a test email and reports what happened to it.
* `wp axle-staging-guard http-log` lists blocked and logged outgoing requests.
* `wp axle-staging-guard test-url https://api.example.com/v1` says what would happen to a request to that URL.
* `wp axle-staging-guard set mail_mode redirect` changes a setting, and `wp axle-staging-guard clear-log` empties the lists.
* `wp axle-staging-guard gate on --password=...`, `gate off` and `gate status` control the password gate.
* `wp axle-staging-guard gate link create "For Priya" --days=7`, `gate link list` and `gate link revoke <id>` manage share links.
* `wp axle-staging-guard test-mode list`, `test-mode tick <id>`, `test-mode untick <id>`, `test-mode run` and `test-mode undo <id>` manage the test-mode recipe. On the live site, `test-mode restore-live` puts back the live values of test-mode settings a copy left there.
* `wp axle-staging-guard hold list`, `hold add <hook>`, `hold remove <hook>`, `hold run <hook>` and `hold log` manage held scheduled tasks.
* `wp axle-staging-guard changes list`, `changes script` and `changes start-over` list what changed on a copy and print the commands for the live site.
* `wp axle-staging-guard profile status`, `profile save`, `profile restore`, `profile undo` and `profile forget` manage the copy's own kept settings.

**Try it before you install.** [try.axlewp.com/axle-staging-guard](https://try.axlewp.com/axle-staging-guard) opens a private WordPress in your browser with this plugin and some demo content.

**Every hook, WP-CLI command and constant** is in the [guide on axlewp.com](https://axlewp.com/docs/axle-staging-guard/).

== Frequently Asked Questions ==

= My live site runs on a local network address. Is it guarded now? =

A new install is, and it says so on Tools > Staging Guard. Click "It is the live site" and the guards turn off. A site that was already installed is only asked, and nothing changes until you answer.

= I refreshed my staging copy from the live site and it asks again =

The answer "It is a copy" lives in the database, so a refresh from live replaces it. Set the production lock on the live site, or set WP_ENVIRONMENT_TYPE on the copy, and no question is needed.

= My staging site is still sending email. Why? =

Check two things. First, the plugin must see the site as a copy: set `WP_ENVIRONMENT_TYPE` to staging on the copy, or click "This is the live site" on the live site before you copy it. Second, it catches email sent through `wp_mail()`, which covers most SMTP plugins. A plugin that replaces `wp_mail()` or sends through its own connection is not caught, and the settings screen warns when `wp_mail()` has been replaced.

= Do password resets and sign-up emails still work on staging? =

The forms behave normally, because a blocked email is reported to WordPress as sent, but by default the message is not delivered. To receive it, redirect all email to a test address, or add your address or domain under "Always deliver to".

= Can I see which emails would have gone out? =

Yes. The last 50 stopped emails are listed with recipient, subject and time, and message text too if you turn that on. Entries are deleted after 7 days by default. Stopped email is not queued, so turning the plugin off does not send it later.

= Does a password on staging keep search engines out? =

With the gate turned on, a visitor without the password, a crawler included, gets the password screen instead of the page, unless you let their address or the path skip it. Copies also send `noindex` and, unless a real robots.txt file sits on the server, a blocking robots.txt. Files in wp-content/uploads are served by the web server, so the password does not cover them.

= Can I hide staging from Google without touching the live site? =

Yes. The noindex headers and robots.txt apply only on a copy. The live site is not blocked or hidden, and the plugin changes the setting under Settings > Reading only if you click to put a live value back after a copy was pushed over live. Pages Google has already indexed are not removed at once; Search Console has a removal tool for that.

= Which tools can password protect a staging site? =

Your host's HTTP authentication is one. This plugin adds a password gate inside WordPress, with named share links for clients that last 1 to 30 days. It is off until you turn it on.

= Can the REST API still be used on a protected staging site? =

Yes, for logged-in requests, for example with an application password. If you let only people who can edit posts skip the gate, the account needs that right. Anonymous REST requests are stopped by the gate unless you add the path to the skip list or allow the IP address.

= What if I copy the staging database to production? =

The production lock is still stored, and the live domain still matches it, so the live site stays unguarded. Settings from the copy can come along, "Discourage search engines" included. The plugin names them, and changes them back only if you click "Put the live values back".

= Can I change how the environment is detected? =

Use the `axle_staging_guard_environment` filter. It receives an array with `type` (production, staging, development or local) and `source`.

= What if the live site moves to a new domain? =

Then the production lock no longer matches, and the live site would count as staging. The admin bar turns orange and says Staging on every screen, and Tools > Staging Guard and Site Health explain why, so it does not go unnoticed. Lock the new domain from Tools > Staging Guard, or list every live domain in `AXLE_STAGING_GUARD_PRODUCTION_HOSTS` so a move never trips it. `www.` and the bare domain already count as the same.

= Does the email log keep personal data? =

The list of outgoing requests holds none: no query strings, bodies or headers, and parts of a path that look like email addresses, hashes or keys are hidden. The email log keeps who an email was for and its subject, and the message only if you turn that on. Entries are deleted after 7 days, and the email log is part of the WordPress export and erase personal data tools. The live site keeps no log.

= Does it block my payment gateway's test mode? =

It blocks hosts, not modes. `api.stripe.com` and `api.paypal.com` are the same host whether the key is a test key or a live one, so in "Block all except allowed hosts" both are blocked until you allow them. Allow the sandbox host you want to test against (for example `sandbox.paypal.com`), or allow `api.stripe.com` only when the copy has test keys. To find which hosts a plugin calls, use "Log only" for a day and read the list.

= How do I allow a host? =

Add it under Tools > Staging Guard > "Calls to other services" > Allowed hosts, one per line. `api.example.com` allows that host, and `*.example.com` allows every subdomain (but not example.com itself). You can also set `AXLE_STAGING_GUARD_HTTP_ALLOWED_HOSTS` in wp-config.php, or use the `axle_staging_guard_http_allowed_hosts` filter. "Test a URL" on the same screen shows whether an address would get through.

= Who sees the password screen, and who skips it? =

Visitors who are not logged in. Logged-in users skip it: every account by default, or with one setting only people who can edit posts, so the customer accounts in a copied shop see the password screen. The IP addresses and ranges you list, and the paths you list, skip it too. The login screen, WP-Cron and robots.txt always stay open. REST API requests need a logged-in user, for example with an application password. The gate covers the front end, feeds, posting a comment, the REST API, admin-ajax.php and admin-post.php. It does not cover xmlrpc.php. It never runs on the live site. An open path never opens a search, a feed or another post asked for in its query string, and `/` alone opens only the home page.

= How does a share link work? =

Make one under Tools > Staging Guard > Password gate: type who it is for and pick 1 to 30 days. Send the link to that person. Opening it lets them in without the password and without an account, and sends them to the page they asked for. Revoke the link and their access ends on their next page view. Changing the gate password signs out everyone who used the password, but not people with a link.

= Does the password gate cover images and files in wp-content/uploads? =

No. Files in the uploads folder are served by the web server and never reach WordPress, so the gate cannot ask for a password there. Anyone with the exact address of a file can open it. If that matters, protect the folder at the server, for example with HTTP basic authentication for the whole staging site. Pages, feeds, comment posting, the REST API, admin-ajax.php and admin-post.php are covered.

= Does the gate cover WooCommerce, admin-ajax.php and admin-post.php? =

Yes. Since this version, anonymous admin-ajax.php requests are behind the gate on gated copies. A visitor who is not logged in and has no password cookie gets the password screen for `?wc-ajax=` requests and an error from admin-ajax.php, so cart fragments, live search and checkout do not answer anonymous visitors. If a webhook, a monitor or a front-end feature that works for visitors needs it, open the path: Tools > Staging Guard > Password gate > "Skip the gate for paths", one per line, for example `/wp-admin/admin-ajax.php` or `/wp-admin/admin-post.php`. Since this version, anonymous admin-post.php forms (contact forms, signups) are gated too. Visitors who entered the password or used a share link are let through already.

= Which plugins can it put in test mode, and what exactly does it change? =

WooPayments, Stripe for WooCommerce, PayPal Payments, the Gravity Forms Stripe Add-On and WP Mail SMTP. For each it changes one value: the plugin's own test-mode switch (for WP Mail SMTP, "Do Not Send"). Keys and every other setting are left alone, and the old value is kept so Undo puts it back. It never activates, deactivates or installs a plugin, and it only changes a setting the plugin already saved. Other developers can add plugins with the `axle_staging_guard_test_mode_adapters` filter. It never changes anything on the live site: the switch only runs on a copy.

After each switch the copy checks what the plugin itself will use. If WP Mail SMTP's "Do Not Send" is fixed in wp-config.php, or a write did not take, the item is shown as "Not in test mode: still live" in red, with Undo, and Site Health reports it as critical. It is never shown as test mode.

= How does it handle PayPal Payments 4? =

PayPal Payments 4 keeps one PayPal connection, and uses the sandbox only when a sandbox account is the one connected. There is no single switch to flip. So on a copy where the live PayPal account is connected, Staging Guard keeps PayPal off instead, and writes nothing: PayPal's payment methods leave the checkout, and calls to PayPal's live API (`api-m.paypal.com`, `api.paypal.com`) are blocked, so subscription renewals and refunds cannot reach the live account either. The copy shows "Off on this copy". To test PayPal on a copy, connect a sandbox account in PayPal Payments on that copy; Staging Guard then sees the sandbox and stops holding it. Undo on the copy lets PayPal back on. PayPal Payments 3 under its old settings screen still has a sandbox switch, and Staging Guard turns that on as before.

= A copy was pushed to the live site. Is live now in test mode? =

It can be, and other copy settings can come along. Each copy stamps its database on its first request, and the live site keeps a note of its own values for the switches a copy tends to change. When the live site finds a copy's stamp, its first request compares and names what came from the copy: payment plugins in test mode, WP Mail SMTP on "Do Not Send" (switched by Staging Guard or by hand), "Discourage search engines", the password gate and the held tasks. Tools > Staging Guard shows a red card, and Site Health lists it as critical. "Put the live values back" sets each one to what the live site had before the copy was made, and nothing else; a value whose live setting is not known is named and left for you. You can undo it for ten minutes, or keep the values if they are meant to stay. A value someone changed by hand since is left alone, and a switch the live site had on itself is never named. `wp axle-staging-guard test-mode restore-live` does the same from the command line. Developers can act on the `axle_staging_guard_staging_values_found` action, for example to send an alert.

= Does the test-mode choice run again when I make a new copy? =

Yes. The tick list lives in the database, so a new copy of the live database brings it along, and the first request on that copy switches the ticked items. A copy is told apart by its address, so each copy switches once.

= Does a health check or monitor get past the password gate? =

Requests that one Axle plugin makes to its own site (Smoke Test, Runtime Doctor, Wayback) carry a signed header that lets them through the gate and nothing else. Outside monitors still need an IP address or path you list.

= How do I see what I changed on staging so I can repeat it on live? =

Open Tools > Staging Guard > Changes. On its first request a copy notes its settings, plugins, theme and roles, and the tab lists what is different now, plus the pages and Site Editor items edited since. Only a short hash of each setting is kept, never its value, and a name that looks like a key, token or password is listed without its value. "Take them to the live site" is a list of WP-CLI commands for plain settings and plugin switches. Nothing runs from the screen. Content, Site Editor items, secrets and plugin installs are comments for you to carry by hand. A fresh copy of the live site starts the list over by itself.

= I refresh staging from live every week. Do I lose the gate and the share links? =

No. On a copy, every save also writes the copy's own settings (the gate and its password, the share links, the allowed hosts, the held tasks and the email and outgoing call choices) to a file in wp-content/uploads/axle-staging-guard. A refresh replaces the database and leaves the files, so the first request after it merges them back, before the gate runs. The production lock is never part of it: it comes from live. A notice on Tools > Staging Guard lists what was restored, and Undo puts back what it replaced. If the refresh also replaces the uploads folder there is nothing to restore, and the copy starts a new profile. Tools > Staging Guard then says there was nothing to restore, so you know to set the gate and the allowed hosts again. It says the same on a brand new copy, where you can hide it. The password and the key that signs share links are encrypted in the file with a key from your site's salts, and the folder is closed to the web.

= Does it hold WooCommerce subscription renewals and webhooks? =

Yes. Renewals, webhook deliveries, AutomateWoo workflows and many mailers run through Action Scheduler, not WP-Cron. Their hooks are listed on Tools > Staging Guard > Scheduled tasks with how many actions are waiting. A held one is left out when Action Scheduler picks its next batch, so its actions stay pending and never start, and the rest of the queue runs as usual. Nothing in Action Scheduler's tables is changed. It needs Action Scheduler 3.4 or later.

= Is the gate behind Cloudflare or a load balancer locked for everyone after a few wrong passwords? =

Not once you list the proxy. Without it every visitor arrives from the proxy's address. Add its addresses or ranges to `AXLE_STAGING_GUARD_TRUSTED_PROXIES` in wp-config.php (or the `axle_staging_guard_trusted_proxies` filter), and the gate reads each visitor's own address from `X-Forwarded-For`, for the lockout and the allowed addresses alike.

= Does a held scheduled task run later? =

No. A held task stays on the schedule but is never started on that copy, and it is listed with when it was due. `wp cron event run` leaves it on the schedule too. Site Health may report it as late, which is expected. Run it once by hand from Tools > Staging Guard > Scheduled tasks or with `wp axle-staging-guard hold run`. Tasks that WordPress needs to stay healthy cannot be held.

= Does the gate keep personal data? =

The names you give share links, and who made each link, which a person can have exported or erased from the WordPress privacy tools. A copy also keeps them in its own settings file in the uploads folder, which an erase rewrites. A visitor who gets in receives one cookie with a signed token. Wrong passwords are counted against a hash of the address for a few minutes.

= Does it affect production? =

No. On the live site requests are never blocked, changed or recorded, whatever the settings say, and there is no list.

= Will updating break my staging site? =

No. Sites that already use the plugin keep "Allow all" for outgoing requests, so nothing changes until you choose. A fresh install starts on "Log only", which lets everything through and records it, so you can see what the site calls before you start blocking. Site Health reminds you while a staging copy allows all calls.

= What does a blocked request look like to the plugin that made it? =

A failed request, like a network error: the WordPress HTTP API returns a WP_Error with the code `axle_staging_guard_http_blocked`. It is never reported as a success.

= What does it not catch? =

Code that does not go through the WordPress HTTP API: a PHP SDK that opens its own cURL connection, `file_get_contents()` on a URL, and anything the visitor's browser sends (analytics scripts, embeds). Server-side requests from WordPress and from plugins that use `wp_remote_get()` and friends are covered.

== Screenshots ==

1. The coloured admin bar on a staging copy.
2. Tools > Staging Guard: email, outgoing calls and test mode on every copy, with what the copy switched.
3. The password screen visitors see, in WordPress's own login look.
4. Share links, each named and timed, with when it was last used.
5. Scheduled tasks, with the ones to hold on staging.
6. The Logs tab: stopped email, the tools and stopped outgoing calls.

== Changelog ==

= 2.8.0 =
* New: name the plugin it works well with above the footer

= 2.7.0 =
* New: guard a copy by its address, even without the production lock

= 2.6.0 =
* New: say when a refresh left no settings to restore
* Fix: keep the subject of a stopped email as it was sent
* Fix: fail test-mode run when an item is still live

= 2.5.0 =
* New: keep a copy's own settings when you pull live again
* New: never let a copy write to the live site
* New: let the gate skip only people who can edit posts
* Fix: stop parallel guesses getting past the password lockout
* Fix: put live back without overwriting values set since the push
* Fix: stop silencing errors on the secret pattern check
* Fix: drop a pushed copy's record on the live site
* Fix: list edited content from WP-CLI when no user is set
* Fix: put admin-post.php behind the password gate
* Fix: stop reading the whole baseline on every copy request
* Fix: do not lose settings changes behind transients
* Fix: keep test-mode switches out of the live hand-off script
* Fix: hide array options that hold a secret key

= 2.4.0 =
* New: list what changed on a copy since it came from live

= 2.3.0 =
* New: catch a staging database on the live site and put live back in one click
* Fix: hold Action Scheduler tasks, trust the lock over a copied production constant, close gate gaps

= 2.2.1 =
* Fix: open the phone toolbar's Axle menus from the bar's edge
* Fix: match WordPress core layout on every screen size
* Fix: make PayPal test mode work and catch test mode on live

= 2.2.0 =
* Fix: meet WordPress.org guidelines
* New: switch payment and mail plugins to test mode on every copy
* New: password gate with share links and held scheduled tasks

= 2.1.0 =
* New: guard outgoing API calls on staging, not only email

= 2.0.1 =
* Fix: label the Tools menu item "Staging Guard"

= 2.0.0 =
* Changed (breaking change): rename to Axle Staging Guard for WordPress.org

= 1.3.0 =
* Fix: make the abilities visible to MCP agents
* New: add abilities so AI agents can tell staging from the live site before doing anything risky

= 1.2.0 =
* New: add filters for email handling, robots.txt, colours and labels, and actions for the production lock
* Fix: warn when the live site counts as staging, and move the email log out of one option

= 1.1.0 =
* New: "Always deliver to" allowlist for addresses and @domains.
* New: send a test email from the settings screen or WP-CLI.
* New: optionally keep message bodies in the email log.
* New: Site Health check.
* New: environment shown in browser tab titles.
* New: redesigned settings screen with status cards.
* Rewritten as PSR-4 classes.

= 1.0.0 =
* First release.
