=== MyCache ===
Tags: cache, page cache, performance, speed, optimization
Requires at least: 5.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.2.16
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

== External services ==

MyCache does not send data about your site or its visitors to MyCache or any analytics service. Two optional features, both off by default, connect to Google services:

* **Host Google Fonts on this site** (Optimize settings). When your theme or plugins already load Google Fonts, your server downloads those stylesheets from fonts.googleapis.com and the font files from fonts.gstatic.com once, in the background, and then serves them itself. Only the font URLs your site already uses are requested; no visitor data is sent. Google's [terms](https://policies.google.com/terms) and [privacy policy](https://policies.google.com/privacy) apply.
* **YouTube preview images** (Optimize settings). Instead of the full YouTube player, visitors' browsers load the video's thumbnail from i.ytimg.com, and the player from YouTube only when they click play. The visitor's browser sends the request (with its IP address) to Google, as the YouTube embed already on the page would. Google's [terms](https://policies.google.com/terms) and [privacy policy](https://policies.google.com/privacy) apply.

The setup and status checks request pages of your own site (a loopback request) to verify that caching works. Nothing is sent elsewhere.

== Credits ==

The admin pages use the Rubik font by The Rubik Project Authors, licensed under the SIL Open Font License 1.1 (assets/admin/fonts/OFL.txt).

== Changelog ==

See CHANGELOG.md in the plugin folder.
