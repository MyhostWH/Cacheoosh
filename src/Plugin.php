<?php
declare(strict_types=1);

namespace MyHost\MyCache;

use MyHost\MyCache\Cache\FileStore;
use MyHost\MyCache\Cache\Purger;
use MyHost\MyCache\Cache\Runtime;
use MyHost\MyCache\Serve\Installer;

final class Plugin {

	public static function boot(): void {
		add_action('init', static fn() => load_plugin_textdomain('cacheoosh', false, dirname(plugin_basename(MYCACHE_FILE)) . '/languages')); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- translations ship inside the plugin.
		if (class_exists(Updater::class)) { // The WordPress.org build has no updater (tools/build-org.php).
			Updater::register(); // Before the multisite stop: an unsupported site can still get the fix.
		}
		if (is_multisite()) {
			// Not supported: the drop-in, wp-config.php, .htaccess and cache folder are shared by every site.
			add_action('admin_notices', static fn() => current_user_can('activate_plugins') && printf('<div class="notice notice-error"><p>%s</p></div>', esc_html__('Cacheoosh supports single sites only, not multisite networks. Deactivate it.', 'cacheoosh')));
			return;
		}
		add_action(Preload::HOOK, [Preload::class, 'run']);
		add_action('wp_loaded', [self::class, 'purgeIfDue']);
		add_action('mycache_gc', [Preload::class, 'gc']);
		add_action(Serve\Installer::RECHECK_HOOK, [Serve\Installer::class, 'recheck'], 10, 2);

		Optimize\Optimizer::register();
		Admin\Health::register(); // Also used by the weekly Site Health cron, not only wp-admin.

		if (Settings::get('enabled')) {
			Purger::register();
			Cache\Index::register();
			add_action('plugins_loaded', [Integrations\WooCommerce::class, 'register']); // After WooCommerce itself has loaded.
			add_action('plugins_loaded', [Integrations\Multilingual::class, 'register']);
			Integrations\Builders::register();
			Integrations\CookieBannerPro::register();
			add_action('init', [Cache\Index::class, 'maybeInstall']); // Tables for sites updated without re-activation.
			// Any change that affects the generated config or rules rewrites them.
			add_action('update_option_permalink_structure', [self::class, 'refresh']);
			// Other plugins add variant and bypass cookies: the next admin page load or web cron run after a
			// plugin is (de)activated or reconfigured rewrites the config and rules (one hash compare otherwise).
			add_action('wp_loaded', [self::class, 'syncConfig'], 99);
			add_filter('site_status_page_cache_supported_cache_headers', static fn(array $h) => $h + ['x-mycache-cache' => static fn($v) => 0 === stripos((string) $v, 'hit')]);
		}

		if (defined('WP_CLI') && WP_CLI) {
			Cli::register();
		}

		if (is_admin() || wp_doing_ajax()) {
			Admin\Admin::register();
		}
		add_action('rest_api_init', [Admin\Rest::class, 'routes']);
		add_action('admin_bar_menu', [Admin\Admin::class, 'adminBar'], 100);
		add_action('admin_post_mycache_purge', [Admin\Admin::class, 'purgeFromBar']);
	}

	public static function activate(): void {
		if (is_multisite()) {
			wp_die(esc_html__('Cacheoosh supports single sites only, not multisite networks.', 'cacheoosh'));
		}
		// Nothing changes on disk until the user enables the cache.
	}

	public static function deactivate(): void {
		if (false === get_option(Settings::OPTION)) {
			return; // Never saved, or just forgotten: nothing on disk, and writing "off" would recreate the settings.
		}
		Installer::disable();
	}

	/** Removes every file, queue and option MyCache made. Used by uninstall and the deactivate dialog. */
	public static function forget(): void {
		Installer::disable(true); // Also clears the queue, serve path, scheduled events and settings.
		Cache\Index::drop();
		self::forgetOptions();
	}

	/** The options Installer::disable(true) leaves behind. */
	public static function forgetOptions(): void {
		foreach (['mycache_no_gz', 'mycache_disk_report', 'mycache_config_hash', 'mycache_refresh_key', 'mycache_gc_cursor', 'mycache_gc_ran', 'mycache_wizard_done', 'mycache_last_purge', 'mycache_turbo_run', 'mycache_turbo_gave_up'] as $option) {
			delete_option($option);
		}
	}

	/** Re-generate config and rules after a relevant change. */
	public static function refresh(): void {
		if (Settings::get('enabled')) {
			Installer::writeConfig();
			Purger::all();
		}
	}

	/**
	 * Admin and cron only: a front-end request must never be able to rewrite config and purge
	 * (visitors could otherwise flip request-dependent values and wipe the cache over and over).
	 * WP-CLI may run with --skip-plugins (no currency filters): it must never write the config.
	 */
	public static function syncAllowed(): bool {
		// Not from the command line (WP-CLI, php wp-cron.php): SERVER_SOFTWARE is empty there, so the
		// .htaccess rules could not be rewritten. The next admin page load syncs instead.
		// is_admin() is also true for anonymous admin-ajax.php calls: an admin must be signed in.
		return 'cli' !== PHP_SAPI && ((is_admin() && current_user_can('manage_options')) || wp_doing_cron());
	}

	/**
	 * Variant and bypass cookies come from other plugins (currency, language): when that changes
	 * (activated, deactivated, currency list edited), the drop-in config and the .htaccess rules
	 * must be rewritten, or a visitor could get another currency's page. Checked on admin page
	 * loads (after plugin (de)activation too) and web-triggered cron runs.
	 */
	public static function syncConfig(): void {
		if (!Settings::get('enabled') || !self::syncAllowed() || !self::configStale()) {
			return;
		}
		// The drop-in decided this request with the old config: never store its output.
		add_filter('mycache_store_bypass', static fn($r) => '' !== $r ? $r : 'config-sync');
		$res = Installer::enable(); // Rewrites config.php and the root rules.
		if ($res['ok'] || Installer::isOurDropin()) { // A failed write stopped serving and keeps the pages; the retry that succeeds purges them.
			Purger::all();
		}
	}

	public static function configStale(): bool {
		return get_option('mycache_config_hash') !== self::configHash();
	}

	public static function rememberConfig(): void {
		update_option('mycache_config_hash', self::configHash(), true);
	}

	private static function configHash(): string {
		$cfg = self::runtimeConfig();
		unset($cfg['purge_at']); // Changes as times pass; purgeIfDue() keeps it current without a full re-enable and purge.
		return md5(serialize($cfg) . md5_file(MYCACHE_DIR . 'dropins/advanced-cache.php')); // An update that changes the drop-in syncs it too.
	}

	/**
	 * Public API: the mycache_purge_at filter returns Unix times when the whole cache must be purged
	 * (e.g. a site that closes on a schedule). @return list<int>
	 */
	public static function purgeTimes(): array {
		return Runtime::purgeTimes((array) apply_filters('mycache_purge_at', []), time());
	}

	/**
	 * Any request that loads WordPress: copy the purge times into the drop-in config and purge if one has passed.
	 * The drop-in stops serving after a purge time (Runtime::purgeDue), so the next visitor lands here: no WP-Cron needed.
	 */
	public static function purgeIfDue(): void {
		if (!Settings::get('enabled')) {
			return;
		}
		$times = self::purgeTimes();
		$cfg = @include FileStore::root() . '/config/config.php';
		$stored = is_array($cfg) ? (array) ($cfg['purge_at'] ?? []) : [];
		// A passed time the drop-in still holds counts even when the filter has moved on to the next one.
		$due = (new Runtime(['purge_at' => array_merge($stored, $times), 'base' => FileStore::pages()]))->purgeDue(time());
		// Once per time per minute: if the .purged marker cannot be written, every request would purge again.
		if ($due && (int) get_transient('mycache_purge_due') !== $due) {
			set_transient('mycache_purge_due', $due, MINUTE_IN_SECONDS);
			Purger::purgeAllNow(); // Before the config loses that time: a crash in between must not serve stale pages again.
		}
		// Admins and cron only (cron also runs after visitor misses): a visitor request where the filter is missing
		// must not wipe the times, and must not race an admin's full config write. Only this key changes.
		// The filter must return fixed times: a value that changes per request rewrites this file every time.
		if (is_array($cfg) && $stored !== $times && ((is_admin() && current_user_can('manage_options')) || wp_doing_cron())) {
			$cfg['purge_at'] = $times;
			Installer::writeConfigFile($cfg);
		}
	}

	/** Decoded path of the home page, with its slash: "/", or "/blog/" for a site in a subfolder. */
	public static function homePath(): string {
		return rtrim(rawurldecode((string) wp_parse_url((string) get_option('home'), PHP_URL_PATH)), '/') . '/';
	}

	/** @return array<string,mixed> Config consumed by the drop-in and RulesBuilder. */
	public static function runtimeConfig(): array {
		$s = Settings::all();
		$hosts = array_values(array_unique(array_filter([
			strtolower((string) wp_parse_url((string) get_option('home'), PHP_URL_HOST)),
			strtolower((string) wp_parse_url((string) get_option('siteurl'), PHP_URL_HOST)),
		])));
		$port = wp_parse_url((string) get_option('home'), PHP_URL_PORT);
		$defaults = Runtime::defaults();
		// Shoppers keep cached pages (the mini-cart updates through cart fragments); their renders are never saved.
		$cart = $s['woo_cart_cache'] ? \MyHost\MyCache\Integrations\WooCommerce::CART_COOKIES : [];
		$defaults['bypass_cookies'] = array_values(array_diff($defaults['bypass_cookies'], $cart));
		$encodings = get_option('mycache_no_gz') ? [] : ['gz'];
		if (function_exists('brotli_compress') && !get_option('mycache_no_gz')) {
			$encodings[] = 'br';
		}
		return array_replace($defaults, [
			'plugin_dir' => MYCACHE_DIR,
			'plugin_file' => wp_normalize_path(WP_PLUGIN_DIR . '/' . plugin_basename(MYCACHE_FILE)), // Same root as 'base' (WP_CONTENT_DIR); __FILE__ may be a resolved symlink the web server never sees.
			'hosts' => $hosts,
			'host_forms' => $port ? [...$hosts, ...array_map(static fn($h) => $h . ':' . $port, $hosts)] : $hosts, // Exact Host headers a page may be saved for.
			'base' => wp_normalize_path(FileStore::pages()), // Web and CLI may differ in slashes on Windows; the hash must not.
			'base_url' => (string) wp_parse_url(content_url('/cache/mycache/pages'), PHP_URL_PATH),
			'trailing_slash' => str_ends_with((string) get_option('permalink_structure'), '/'),
			'home_path' => self::homePath(),
			'https_only' => str_starts_with((string) get_option('home'), 'https://'), // The scheme cached (only one). Options, not home_url(): its scheme follows the request.
			'trust_proxy' => defined('MYCACHE_TRUST_PROXY') && MYCACHE_TRUST_PROXY,
			'ttl' => (int) $s['ttl_days'] > 0 ? (int) $s['ttl_days'] * DAY_IN_SECONDS : 10 * YEAR_IN_SECONDS, // 0 = until purged.
			'ttl_short' => (int) $s['ttl_hours'] * HOUR_IN_SECONDS,
			'mobile' => (bool) $s['mobile'],
			'browser_cache' => (bool) $s['browser_cache'],
			'debug' => (bool) $s['debug'],
			'refresh_key' => Preload::refreshKey(),
			'bypass_cookies' => array_values(array_unique((array) apply_filters('mycache_bypass_cookies', array_merge($defaults['bypass_cookies'], $s['bypass_cookies'], self::renamedLogin(defined('LOGGED_IN_COOKIE') ? (string) LOGGED_IN_COOKIE : ''))))),
			'bypass_paths' => $s['bypass_paths'],
			'include_query' => array_values(array_unique((array) apply_filters('mycache_include_query', array_merge(
				$s['include_query'],
				$s['woo_sorting'] || $s['woo_filters'] ? ['orderby'] : [],
				$s['woo_filters'] ? \MyHost\MyCache\Integrations\WooCommerce::FILTER_PARAMS : []
			)))),
			'variant_cookies' => (array) apply_filters('mycache_variant_cookies', []),
			'store_skip_cookies' => [...$cart, Integrations\CookieBannerPro::COOKIE],
			'strip_query' => $s['strip_query'],
			'encodings' => $encodings,
			'harmless_cookies' => self::harmlessCookies(),
			'purge_at' => self::purgeTimes(),
			'rules_version' => 5, // Bump when RulesBuilder output changes: the config hash then rewrites rules on existing sites.
		]);
	}

	/**
	 * The name (never the value) of the login cookie, only on sites that renamed it: the usual name is covered by its
	 * prefix in Runtime::defaults(). Without it, signed-in users there would get the visitors' pages.
	 * @return list<string>
	 */
	public static function renamedLogin(string $name): array {
		return '' === $name || str_starts_with($name, 'wordpress_logged_in_') ? [] : [$name];
	}

	/**
	 * Cookies that may be set on a stored response because their value is already implied by the URL.
	 * @return list<string>
	 */
	private static function harmlessCookies(): array {
		$list = [];
		// Polylang with the language in the URL sets pll_language on every visit.
		$pll = get_option('polylang');
		if (is_array($pll) && (int) ($pll['force_lang'] ?? 0) > 0) {
			$list[] = 'pll_language';
		}
		return (array) apply_filters('mycache_harmless_cookies', $list);
	}
}
