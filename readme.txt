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

Cacheoosh saves each page of your site as a static file and sends that file to the next visitor, without running WordPress. Pages load faster, your server does far less work, and traffic spikes stop slowing the site down.

It is built to be safe on real sites: a short setup checks your server and turns the cache on with one click, a self-test confirms caching works before visitors get cached pages, and the right pages refresh by themselves when you edit content.

= Why Cacheoosh =

* **One-click setup.** Activating the plugin changes nothing on its own. The setup opens, checks your server, and turns on the cache with the level you pick: Safe (page cache only), Recommended (plus safe speed settings) or Manual. A self-test loads your own site and rolls back if caching does not work.
* **Fully reversible.** Turning it off or deleting the plugin removes its cache, its server rules, the `WP_CACHE` line and its settings. Nothing is left behind.
* **Fresh content without thinking about it.** Editing a post refreshes that post and every page that shows it: home, archives, categories, tags, authors, and pages with latest-posts or recent-comments lists.
* **Never shows one visitor's data to another.** Pages made for logged-in users, carts, checkouts, account pages and password-protected posts are never saved. Pages with form tokens are saved for a shorter time, so the tokens stay valid.
* **Light.** One small settings option, no external service, no tracking, no account.

= Page cache =

* **TURBO mode** on Apache and LiteSpeed: cached pages are sent straight by the web server, without starting PHP.
* **FAST mode** everywhere else (including nginx): a tiny PHP file sends the cached page before WordPress loads.
* Pre-compressed gzip and Brotli copies, sent to browsers that accept them.
* Separate cache for mobile visitors (optional), for themes that print different HTML on phones.
* Tracking parameters (utm_*, fbclid, gclid and more) share the normal cached page.
* Cache lifetime, size and file limits, with automatic cleanup of old pages every hour.
* Exclude pages by path or by cookie.

= Preload =

* Warms the home page, its links and the pages visitors open, so the next visitor gets a cached page.
* Re-renders popular pages before they expire.
* Paced to a rate you choose, so it never overloads the server.

= Optimizations (all optional) =

The Recommended setup level turns on the ones that are safe for most sites: defer scripts, lazy-load images, image sizes, main image preload, local Google Fonts, font-display swap and browser caching. Everything else stays off until you turn it on.

* Minify CSS and JavaScript.
* Defer or delay scripts until the first interaction, with exclusions.
* Preload the main image (LCP), lazy-load images and iframes, add missing image sizes.
* YouTube preview images instead of the full player until a visitor clicks play.
* Delay background videos until the first interaction.
* Host Google Fonts on your own site, font-display swap, font preload.
* Speculative loading: prefetch the next page on hover.
* Browser caching headers for static files.
* Remove bloat: emoji, embeds, Dashicons for visitors, XML-RPC, jQuery Migrate, head clutter, WooCommerce assets on non-shop pages.
* Control the Heartbeat API and the number of post revisions.

= Database cleanup =

Remove revisions, auto-drafts, trashed posts, spam and trashed comments, expired transients and old WooCommerce sessions, in small batches, with a reminder to back up first.

= Works with =

* **WooCommerce:** cart, checkout and account pages are never cached; shoppers with a cart get cached pages without saving theirs; stock changes and scheduled sales refresh product pages; shop filters and sorting can be cached safely.
* **Multilingual and currency plugins:** WPML, Polylang, TranslatePress, Weglot, WOOCS, CURCY, Aelia, YITH and WCML. Each language and currency gets its own cached copy.
* **Page builders:** Elementor, Bricks, Beaver Builder, Kadence Blocks, Spectra and GenerateBlocks. Changing global colors, fonts, headers or templates refreshes the cache.
* **CDNs and proxies** such as Cloudflare.

= For developers =

* WP-CLI: `wp cacheoosh status`, `purge`, `preload`, `enable`, `disable`, `gc`, `db`.
* Filters to add safe nonce patterns, change purge limits and skip storing a page.
* Public API for other plugins (stable across versions):
  * `cacheoosh_purge_all()` or `do_action( 'cacheoosh_purge_all' )` empties the whole cache at once.
  * The `cacheoosh_purge_at` filter returns Unix times when the whole cache must be emptied, for example a site that closes on a schedule. Return fixed times; new ones take effect after the next admin page load or WP-Cron run. After each time, the first visit that reaches WordPress empties the cache, with no wait for WP-Cron. In TURBO mode pages are served without PHP, so use a server cron job there.
  * Return true from the `cacheoosh_preload_paused` filter to pause preload, for example while the site is closed.
* A response header shows whether each page was a cache hit, a miss or bypassed, and why.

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
