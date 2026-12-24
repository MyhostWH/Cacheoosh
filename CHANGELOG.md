# Changelog

All notable changes to Cacheoosh (called MyCache before 0.2.24). Versions follow [semantic versioning](https://semver.org/).

## 0.2.24 - 2026-12-24

- New name: Cacheoosh. Settings, cached pages, filters, WP-CLI commands and response headers stay the same.
- Updates now refresh the small file WordPress loads before the cache, not only the settings.
- Purge page works when the address is typed without its last slash.
- Sites on their own port (such as :8443) now save pages.
- The setup wizard says that Recommended copies the site's Google Fonts.
- Pages that show details of the visitor's request are no longer saved for everyone.
- Pages that another plugin changes at the very last moment are no longer saved without that change.
- The readme says exactly what the two optional Google features send.

## 0.2.23 - 2026-12-23

- Smaller CSS files: a comment inside a selector no longer changes which elements the style applies to.
- Code cleanup for the WordPress.org plugin checks.

## 0.2.22 - 2026-12-22

- Pages are saved only at their own address, so other spellings of a page's address no longer add copies to the cache.
- Numbered pages of a single page or post are saved once the page before them links to them.
- After the cache is emptied, visitors wait only for the page they asked for.
- Addresses with unusual query parameter names are no longer cached.

## 0.2.21 - 2026-12-22

- Preload fetches pages through their normal public address again. If Cloudflare blocks it, a notice shows which IP address to allow there.
- "Preload now" and "Preloaded today" count only pages that were saved, and say how many could not be cached.
- After the cache is emptied, one visitor builds each page and the others wait a moment for it, instead of all building it at once.
- TURBO works on sites in a folder with a non-English name.
- A clear message when TURBO cannot work because Apache's mod_headers is off.

## 0.2.20 - 2026-12-22

- Cached pages refresh after changes to the date and time format, site language, site icon and logo, sticky posts, WooCommerce display settings, ACF options pages, and Contact Form 7, WPForms and Gravity Forms forms.
- Every plugin update clears the cache, so pages never link to CSS or JavaScript files the update removed.
- Turning the cache on for the first time, or after some settings changed, no longer drops TURBO.
- TURBO works on sites whose addresses have no slash at the end. Sites in a subfolder (`/blog`) without the slash now cache their home page too.
- TURBO finds the right .htaccess when WordPress is installed in its own folder.
- Sturdier handling of very large or unreadable .htaccess files.
- "Preload the main image" no longer downloads a second image when the page uses `<picture>`.
- When a cached page expires, one visitor rebuilds it and the others get the previous copy meanwhile.
- The TURBO test and preload talk to this server directly, so a CDN in front cannot block them or change the answer.
- "Preload now" shows how many pages were fetched, or why it did not run, and messages stay on screen after the page reloads.
- Site Health checks that the home page really comes from the cache.

## 0.2.19 - 2026-12-20

- Purge times: sturdier handling of pages rendering at the purge time, clock changes and file permission problems.

## 0.2.18 - 2026-12-20

- Public API for other plugins: `mycache_purge_all()` and the `mycache_purge_all` action now empty the cache at once, not at the end of the request.
- New `mycache_purge_at` filter: other plugins can set times when the whole cache is emptied, without waiting for WP-Cron on a fully cached site.
- New `mycache_preload_paused` filter to pause preload.
- Site Health recommends a server cron job when purge times are set in TURBO mode.

## 0.2.17 - 2026-12-19

- TURBO setup removes leftover server rules of cache plugins that are no longer active.
- TURBO background check on LiteSpeed says when it stopped trying.
- Pages that list recent comments refresh at most once every 5 minutes; the commented post still refreshes at once.
- A page that was rendering while content changed is no longer saved with the old content.
- Pages are saved only for the site's exact address, and not while the cache settings are being updated.
- Faster scan of pages for security tokens.

## 0.2.16 - 2026-12-16

- TURBO on LiteSpeed: when the server takes a while to load the new rules, MyCache now checks again in the background and switches to TURBO by itself.
- TURBO on Apache and LiteSpeed: works on sites using a non-standard port, and cached pages send the same character set as other pages.
- Turning the cache off and on again no longer drops the WP_CACHE line from wp-config.php.
- On large sites with a latest-posts or comments widget on every page, publishing refreshes the most visited pages instead of all of them.

## 0.2.15 - 2026-12-15

- Database cleanup reminds you to back up the database, on the Database tab and before each clean.

## 0.2.14 - 2026-12-15

- Beaver Builder, Kadence Blocks, Spectra and GenerateBlocks: global colors, fonts, styles, headers, popups and design tokens refresh cached pages.
- Pages showing latest posts or recent comments refresh when a post is published or a comment approved.
- After clearing the whole cache, preload warms the home page and its links only, instead of every page ever visited.
- Preload drops pages that no longer exist and skips Cloudflare email-protection links.

## 0.2.13 - 2026-12-15

- Pages showing a category or tag refresh when it is renamed; author pages refresh when the author's name changes.
- Response headers set by other plugins are kept on cached pages.
- Saving settings clears the cache only when the change affects pages.
- Delayed scripts download in parallel; a first click on an icon is no longer lost; page load handlers run once.
- WooCommerce: plain "Geolocate" no longer serves one country's prices to all; sale end times, stock text and filters handled better.
- Currency switcher (WCML, WOOCS, CURCY), page builder and Cookie Banner Pro integrations improved.
- CSS and JS minifier fixes; minified files are rebuilt once.
- Compressed pages work on hosts with PHP output compression set to a size.
- Many smaller fixes in cleanup, preload, Site Health and the admin screens.

## 0.2.12 - 2026-12-15

- Admin notices from WordPress and other plugins show on MyCache screens again.
- Added scripts are built by WordPress, so a site security policy (nonce) reaches them.
- Cache files are handled through WordPress's file API.

## 0.2.11 - 2026-12-15

- Code cleanup to WordPress coding standards; readme.txt added.
- Pages whose address contains an apostrophe are now served from the fast path.

## 0.2.10 - 2026-12-15

- Update check test release. No code changes.

## 0.2.9 - 2026-12-15

- New versions show up in Dashboard - Updates on the next check, not up to 12 hours later.

## 0.2.8 - 2026-12-15

- Updater improvements.
- Plugin icon in Dashboard - Updates.

## 0.2.7 - 2026-12-15

- Updater improvements.

## 0.2.6 - 2026-12-15

- Background videos wait for a real touch, wheel, click, key or mouse move. A scroll made by the page, the browser or a speed-test tool no longer starts them.

## 0.2.5 - 2026-12-15

- New option "Elementor background videos after first interaction" (Optimize → Images and media). Background videos start after the visitor first scrolls, taps or moves the mouse, instead of loading during page load.
- Updates show on shared hosting: MyCache no longer uses the GitHub API, whose hourly limit is shared by every site on the server.

## 0.2.4 - 2026-12-15

- Switching to TURBO saves on the first click: the setup check retries for a few seconds while the page is saved and the web server reloads its rules. If it still fails, the message shows the test result.

## 0.2.3 - 2026-12-15

- "Check again" in Dashboard → Updates now finds a new MyCache release at once, instead of up to 12 hours later.

## 0.2.2 - 2026-12-15

- Works with Cookie Banner Pro's Deep Blocking: pages are cached again. Its "do not cache" flag is ignored when only that plugin set it, because MyCache saves the page after the trackers are blocked. Pages built for a visitor who already made a consent choice are never saved, and saving the plugin's settings clears the cache.

## 0.2.1 - 2026-12-14

- The Plugins page now shows "Enable auto-updates" for MyCache, so updates can install by themselves.

## 0.2.0 - 2026-12-14

First public release (experimental).

- Updates come from GitHub releases and show in Dashboard → Updates.
- "Experimental" notice on every MyCache screen and in the setup wizard.
- TURBO works on LiteSpeed behind Cloudflare: the setup check no longer fails at random on compressed pages.
- TURBO rules stop serving when the plugin folder is deleted (for example by FTP).
- More changes clear the cache: widget text, reading settings, plugin activation, user profiles, image edits, WooCommerce currency and tax, date and post-type archives.
- Security: the `mycache_capability` filter can no longer open settings, database or mode changes to other roles; settings import is bounded; Reset changes the preload key; a renamed login cookie still skips the cache.
- Fixes: auto-draft cleanup keeps drafts younger than a week; "Purge all" never reports success without deleting; `wp-config.php` files starting with `declare(strict_types=1)` stay valid; weak ETags get a 304; CSS minifier keeps `/*` inside `url()`; delayed scripts keep `onload` and skip `nomodule` and `document.write`.
- Preload can be switched off completely, so only visitors fill the cache.
- WooCommerce settings appear only when WooCommerce is active.

## 0.1.0 - 2026-12-13

- Page cache with three modes: TURBO (web server rules), FAST (PHP drop-in) and OFF.
- Logged-in users, cart, checkout, account pages, searches and previews are never cached.
- Automatic purge on content changes, preload, cache size limits and cleanup.
- Optional optimisations, all off by default: lazy images, image sizes, LCP preload, YouTube facade, delayed JavaScript, CSS and JS minify, local Google Fonts, speculative loading.
- WooCommerce, Elementor, Polylang and WPML support.
- Database cleanup, setup wizard, deactivation dialog, Hebrew translation.
