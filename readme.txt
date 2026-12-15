=== MyCache ===
Tags: cache, page cache, performance, speed, optimization
Requires at least: 5.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.2.11
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Lightweight page cache for WordPress. Off by default, fully reversible.

== Description ==

MyCache stores each page as a static file and serves it to visitors without loading WordPress. It is off until you turn it on, and turning it off or uninstalling it removes every file and rule it added.

* Page cache with automatic purge when content changes.
* Fast serving straight from the web server where the server allows it, with a light PHP fallback everywhere else.
* Preload, so visitors find pages already cached.
* Optional front-end optimizations: minify, delay scripts, lazy media, local Google Fonts, background videos after the first interaction.
* Works with WooCommerce, page builders and multilingual plugins.

== Installation ==

1. Upload the `mycache` folder to `/wp-content/plugins/`, or install the zip from Plugins → Add New → Upload.
2. Activate MyCache.
3. Open MyCache in the admin menu and follow the setup.

== Frequently Asked Questions ==

= Does it change my site when I activate it? =

No. Caching stays off until you turn it on.

= How do I remove it completely? =

Deactivate and delete the plugin. MyCache removes its cache, its server rules and its settings.

== Changelog ==

See CHANGELOG.md in the plugin folder.
