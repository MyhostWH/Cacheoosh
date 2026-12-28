=== Cacheoosh Page Cache ===
Contributors: lolfust11
Tags: cache, page cache, performance, speed, optimization
Requires at least: 5.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.2.25
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Fast page cache that serves pages without loading WordPress. One-click setup, and it removes every trace when you turn it off.

== Description ==

⚡ **Make your WordPress site fast in one click.**

Cacheoosh saves each page as a ready-made copy and hands it to your next visitor in a blink. Your pages load faster, your server relaxes, and traffic spikes stop hurting. No setup headaches, no account, and nothing left behind if you ever remove it. 🙌

= ✨ Why you'll love it =

* 🚀 **One-click setup.** A short wizard checks your server, turns the cache on and tests it for you. If anything looks wrong, it rolls back by itself.
* 🔄 **Always fresh.** Edit a post and Cacheoosh refreshes that post plus every page that shows it: home, categories, tags and archives.
* 🔒 **Safe for every visitor.** Logged-in users, carts, checkouts and private pages are never cached, so nobody sees someone else's data.
* 🧹 **Leaves no trace.** Turn it off or delete it and every file, rule and setting goes with it.
* 🪶 **Light.** No external service, no tracking, no sign-up.

= 🏎️ Page cache =

* **TURBO mode** on Apache and LiteSpeed: pages are sent straight by the web server, without starting PHP.
* **FAST mode** everywhere else, nginx included: pages are sent before WordPress even loads.
* Pre-compressed gzip and Brotli copies.
* Optional separate cache for phones.
* Links with tracking tags (utm_*, fbclid, gclid and more) share the normal cached page.
* Automatic cleanup of old pages, plus limits on cache lifetime and size.
* Exclude any page by address or cookie.

= 🔥 Preload =

* Warms your home page, its links and popular pages, so even the first visitor gets a fast page.
* Refreshes popular pages before they expire.
* Runs at a pace you choose, so your server never gets overloaded.

= 🎯 Speed tweaks (all optional) =

Pick the **Recommended** level in setup and the tweaks that are safe for most sites are turned on for you. Everything else stays off until you want it.

* Minify CSS and JavaScript.
* Defer or delay scripts until the first interaction.
* Lazy-load images and iframes, preload the main image, add missing image sizes.
* Light YouTube previews that load the player only on click.
* Host Google Fonts on your own site.
* Prefetch the next page when a visitor hovers a link.
* Browser caching for static files.
* Remove bloat: emoji, embeds, XML-RPC, jQuery Migrate, WooCommerce scripts on non-shop pages and more.
* Control the Heartbeat API and the number of post revisions.

= 🗄️ Database cleanup =

Clear out old revisions, drafts, spam, trash, expired transients and old WooCommerce sessions in small, safe batches. Cacheoosh reminds you to back up first.

= 🤝 Works with =

* 🛒 **WooCommerce:** cart, checkout and account pages are never cached; stock changes and sales refresh product pages.
* 🌍 **Multilingual and currency plugins:** WPML, Polylang, TranslatePress, Weglot, WOOCS, CURCY, Aelia, YITH and WCML. Each language and currency gets its own copy.
* 🎨 **Page builders:** Elementor, Bricks, Beaver Builder, Kadence Blocks, Spectra and GenerateBlocks. Changing global styles or templates refreshes the cache.
* ☁️ **CDNs** such as Cloudflare.

= 🛠️ For developers =

* WP-CLI: `wp cacheoosh status`, `purge`, `preload`, `enable`, `disable`, `gc`, `db`.
* `cacheoosh_purge_all()` or `do_action( 'cacheoosh_purge_all' )` empties the whole cache.
* The `cacheoosh_purge_at` filter empties the cache at set times; the `cacheoosh_preload_paused` filter pauses preload.
* A response header shows whether each page was a cache hit, a miss or bypassed, and why.
* More filters and details are in the FAQ.

== Installation ==

1. In your admin go to Plugins → Add New, search for "Cacheoosh" and click Install, or upload the zip from Plugins → Add New → Upload.
2. Activate Cacheoosh.
3. The setup opens in the Cacheoosh screen. Pick a level and click "Turn on page cache". You can change every setting later.

== Frequently Asked Questions ==

= Does it change my site when I activate it? =

No. Activating it changes nothing. The setup then asks you to pick a level, and the cache turns on only when you click "Turn on page cache". You can switch it OFF at any time.

= Which servers does it work on? =

Any server that runs WordPress 5.9+ and PHP 8.1+. On Apache and LiteSpeed it uses TURBO mode (served by the web server). On nginx and other servers it uses FAST mode (served by a small PHP file before WordPress loads). The Cacheoosh screen shows which mode is active.

= Can I use it with another cache plugin? =

No. Two page caches on one site cause stale or broken pages, so Cacheoosh will not turn on while another plugin owns the page cache, or while LiteSpeed Cache is active. Deactivate the other cache plugin first. A server-level or CDN cache such as Cloudflare is fine.

= Are logged-in users cached? =

No. Logged-in users always get a fresh page, so admins and members never see someone else's view. If your site renamed its login cookie, add the new name in Cacheoosh under Never cache → "Visitors who have a cookie starting with".

= Is it safe for WooCommerce? =

Yes. Cart, checkout and account pages are never cached, and a page is never saved for a shopper who has items in the cart. Product pages refresh when stock or a scheduled sale changes.

= My page shows old content. What do I do? =

Pages refresh by themselves when you edit content. If something else changed (for example a setting in another plugin), click "Purge all" in the admin bar or the Cacheoosh screen.

= How do I check that a page is cached? =

Open the page in a private window and look at the X-Cacheoosh-Cache response header in your browser's developer tools. HIT means the page came from the cache.

= Does it work on multisite? =

Not yet. Cacheoosh supports single sites only.

= Does it send any data outside my site? =

Not unless you turn on one of two optional features. "Host Google Fonts on this site" makes your server ask Google for the fonts your site already uses, so Google sees your server's IP address and the font names. "YouTube preview images" makes visitors' browsers load video thumbnails from Google, so Google sees their IP address. The Recommended setup level turns on the first one. See External services below.

= Can another plugin empty the cache or pause preload? =

Yes. Call `cacheoosh_purge_all()` or `do_action( 'cacheoosh_purge_all' )` to empty the whole cache. To empty it on a schedule, for example a site that closes at set times, return fixed Unix times from the `cacheoosh_purge_at` filter; new times take effect after the next admin page load or WP-Cron run. After each time, the first visit that reaches WordPress empties the cache, with no wait for WP-Cron. In TURBO mode pages are served without PHP, so use a server cron job there. Return true from the `cacheoosh_preload_paused` filter to pause preload. Other filters add safe nonce patterns, change purge limits and skip storing a page.

= How do I remove it completely? =

Deactivate and delete the plugin. Cacheoosh removes its cache, its server rules, the `WP_CACHE` line in wp-config.php and its settings.

== External services ==

Cacheoosh has no servers of its own and sends nothing to its authors or to any analytics service. Two optional features connect to Google services. Both are off until you turn them on; the Recommended setup level turns on the first one:

* **Host Google Fonts on this site** (Optimize settings). When your theme or plugins already load Google Fonts, your server downloads those stylesheets from fonts.googleapis.com and the font files from fonts.gstatic.com once, in the background, and then serves them itself. Google receives the font URLs your site already uses and your server's IP address; no visitor data is sent. Google's [terms](https://policies.google.com/terms) and [privacy policy](https://policies.google.com/privacy) apply.
* **YouTube preview images** (Optimize settings). Instead of the full YouTube player, visitors' browsers load the video's thumbnail from i.ytimg.com, and the player from YouTube only when they click play. The visitor's browser sends the request (with its IP address) to Google, as the YouTube embed already on the page would. Google's [terms](https://policies.google.com/terms) and [privacy policy](https://policies.google.com/privacy) apply.

The setup and status checks request pages of your own site (a loopback request) to verify that caching works. Nothing is sent elsewhere.

== Credits ==

The admin pages use the Rubik font by The Rubik Project Authors, licensed under the SIL Open Font License 1.1 (assets/admin/fonts/OFL.txt).

== Screenshots ==

1. Dashboard: cache status, disk use, preload and one-click speed options.
2. Cache: pick TURBO, FAST or OFF, see disk usage and cache behaviour.
3. Optimize: every option is off by default and explained in plain words.
4. Preload: the queue and how pages are fetched again after an edit or purge.
5. Database: cleanup counts with the items that are always kept.

== Changelog ==

See CHANGELOG.md in the plugin folder.
