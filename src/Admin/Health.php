<?php
declare(strict_types=1);

namespace MyHost\Cacheoosh\Admin;

use MyHost\Cacheoosh\Cache\Store;
use MyHost\Cacheoosh\Preload;
use MyHost\Cacheoosh\Serve\Installer;
use MyHost\Cacheoosh\Settings;

/** Site Health (Tools → Site Health) tests: is the cache actually working, and is the disk cap hit. */
final class Health {

	public static function register(): void {
		add_filter('site_status_tests', static function (array $tests): array {
			// In the background: it fetches the home page.
			$tests['async']['cacheoosh_cache'] = ['label' => __('Cacheoosh page cache', 'cacheoosh'), 'test' => rest_url('cacheoosh/v1/health'), 'has_rest' => true, 'async_direct_test' => [self::class, 'cache']];
			$tests['direct']['cacheoosh_disk'] = ['label' => __('Cacheoosh disk usage', 'cacheoosh'), 'test' => [self::class, 'disk']];
			$tests['direct']['cacheoosh_cron'] = ['label' => __('Cacheoosh hourly cleanup', 'cacheoosh'), 'test' => [self::class, 'cron']];
			return $tests;
		});
	}

	/** @param int $wait Seconds between tries, see probe(). @return array<string,mixed> */
	public static function cache(int $wait = 1): array {
		$problem = '';
		$fix = __('Turn the cache off and on again in Cacheoosh to repair it.', 'cacheoosh');
		if (!Settings::get('enabled')) {
			return self::result('cacheoosh_cache', 'recommended', __('Cacheoosh page cache is off', 'cacheoosh'), __('Turn it on in Cacheoosh to serve pages faster.', 'cacheoosh'));
		}
		if (defined('LSCWP_V')) {
			$problem = __('LiteSpeed Cache is active. Only one page cache may run; Cacheoosh is not serving pages.', 'cacheoosh');
		} elseif ('' !== self::writeFailed()) {
			[$problem, $fix] = [self::writeFailed(), '']; // Turning it off would delete the pages kept for the retry.
		} elseif (!Installer::isOurDropin()) {
			$problem = __('wp-content/advanced-cache.php is missing or belongs to another plugin.', 'cacheoosh');
		} elseif (!defined('WP_CACHE') || !WP_CACHE) {
			$problem = __('WP_CACHE is not enabled in wp-config.php.', 'cacheoosh');
		}
		$blockers = self::blockers();
		if ('' === $problem && $blockers) {
			return self::result('cacheoosh_cache', 'recommended', __('Cacheoosh is on but a shop setting stops pages from being cached', 'cacheoosh'), $blockers[0]);
		}
		if ('' === $problem) {
			$got = self::probe($wait);
			if (null === $got) {
				return self::result('cacheoosh_cache', 'good', __('Cacheoosh page cache is working', 'cacheoosh'), __('Pages are stored and served from the cache.', 'cacheoosh'));
			}
			if ('LIVE-scheme' !== $got) {
				/* translators: %s: value of the X-Cacheoosh-Cache header, or an error message */
				return self::result('cacheoosh_cache', 'recommended', __('Cacheoosh could not confirm that pages come from the cache', 'cacheoosh'), __('The home page was not served from the cache.', 'cacheoosh') . ('' === $got ? '' : ' ' . sprintf(__('Test result: %s', 'cacheoosh'), $got)));
			}
			$problem = __('WordPress sees visits as HTTP although the site address is HTTPS (or the other way round), so no page is cached.', 'cacheoosh');
			$fix = __('If a proxy or CDN handles HTTPS for this site, add this line to wp-config.php:', 'cacheoosh') . " define( 'CACHEOOSH_TRUST_PROXY', true );";
		}
		return self::result('cacheoosh_cache', 'critical', __('Cacheoosh page cache is on but not working', 'cacheoosh'), trim($problem . ' ' . $fix));
	}

	/**
	 * Fetches the home page like a visitor, up to three times: the first visit may only save it.
	 * @return string|null Null when it came from the cache, else the cache header or the error ('' unknown).
	 */
	private static function probe(int $wait): ?string {
		$got = '';
		for ($try = 1; $try <= 3; $try++) {
			$try > 1 && sleep($wait);
			$r = wp_remote_get(\MyHost\Cacheoosh\Serve\SelfTest::url(), ['timeout' => 10, 'redirection' => 0, 'sslverify' => (bool) apply_filters('https_local_ssl_verify', false)]); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook for requests to itself.
			if (is_wp_error($r)) {
				return $r->get_error_message();
			}
			if (str_contains((string) wp_remote_retrieve_body($r), Store::STAMP)) { // Only the saved copy has it, also with the debug header off.
				return null;
			}
			$got = (string) wp_remote_retrieve_header($r, 'x-cacheoosh-cache');
			if ('' === $got && 200 !== (int) wp_remote_retrieve_response_code($r)) {
				$got = 'HTTP ' . (int) wp_remote_retrieve_response_code($r);
			}
		}
		return $got;
	}

	/** On, but the drop-in is gone and a retry is due: Installer::enable() could not write the config and stopped serving. '' otherwise. */
	public static function writeFailed(): string {
		return Settings::get('enabled') && !is_file(WP_CONTENT_DIR . '/advanced-cache.php') && \MyHost\Cacheoosh\Plugin::configStale()
			? __('Cacheoosh could not write its configuration files, so it is not serving cached pages. Check that wp-content is writable. Cacheoosh tries again on the next admin page load.', 'cacheoosh')
			: '';
	}

	/** LiteSpeed never loaded the TURBO rules within the background checks (Installer::recheck): '' otherwise. */
	public static function turboWarning(): string {
		return Settings::get('enabled') && get_option('cacheoosh_turbo_gave_up') && 'htaccess' !== get_option('cacheoosh_serve_path')
			? __('LiteSpeed did not load the TURBO rules within 30 minutes, so they were removed and pages are served by the PHP drop-in. Click TURBO to try again, or ask your host whether .htaccess changes are applied.', 'cacheoosh')
			: '';
	}

	/** Cloudflare blocks preload (Preload::BLOCKED): '' otherwise. Goes away after the next run that gets through. */
	public static function preloadWarning(): string {
		$ip = get_option(Preload::BLOCKED);
		if (false === $ip || !Settings::get('enabled') || !Settings::get('preload')) {
			return '';
		}
		return __('Cloudflare blocks Cacheoosh preload, so pages are not cached ahead of visits. Visitors still fill the cache.', 'cacheoosh') . ' ' . ('' === $ip
			? __('In Cloudflare, open Security → WAF → Tools and add an IP Access Rule that allows the IP address of your server. Your host can tell you the address.', 'cacheoosh')
			/* translators: %s: IP address */
			: sprintf(__('In Cloudflare, open Security → WAF → Tools and add an IP Access Rule that allows the IP address of your server: %s', 'cacheoosh'), $ip));
	}

	/** The same warning on the main WordPress dashboard, for owners who do not open Cacheoosh. */
	public static function preloadNotice(): void {
		$text = 'dashboard' === (get_current_screen()->id ?? '') && current_user_can('manage_options') ? self::preloadWarning() : '';
		if ('' !== $text) {
			printf('<div class="notice notice-warning is-dismissible"><p>%s</p></div>', esc_html($text));
		}
	}

	/**
	 * Settings of other plugins that stop every page from being stored (shown on the dashboard too).
	 * @return list<string>
	 */
	public static function blockers(): array {
		$out = \MyHost\Cacheoosh\Integrations\Multilingual::warnings();
		if (!$out && '' !== \MyHost\Cacheoosh\Integrations\Multilingual::bypass('')) {
			$out[] = __('Your currency switcher keeps the currency in a way Cacheoosh cannot cache safely, so pages are not stored. See Cacheoosh → WooCommerce.', 'cacheoosh');
		}
		$geo = self::geoWarning();
		if ('' !== $geo) {
			$out[] = $geo;
		}
		return $out;
	}

	/** Both WooCommerce geolocation modes stop caching: '' when neither is set. */
	public static function geoWarning(): string {
		if (\MyHost\Cacheoosh\Integrations\WooCommerce::geoBreaksCache()) {
			return __('WooCommerce "Geolocate (with page caching support)" adds ?v= to every link, so pages are never cached. Set Customer location to "Shop base address" instead.', 'cacheoosh');
		}
		if (\MyHost\Cacheoosh\Integrations\WooCommerce::geoBlocksStore()) {
			return __('WooCommerce "Geolocate" shows each visitor prices for their own country, so Cacheoosh does not store pages. Set Customer location to "Shop base address" to use the cache.', 'cacheoosh');
		}
		return '';
	}

	/** Expiry on the .htaccess path and the disk cap both depend on the hourly cleanup running. @return array<string,mixed> */
	public static function cron(): array {
		if (!Settings::get('enabled')) {
			return self::result('cacheoosh_cron', 'good', __('Cacheoosh hourly cleanup is not needed', 'cacheoosh'), __('The page cache is off.', 'cacheoosh'));
		}
		$next = wp_next_scheduled('cacheoosh_gc');
		if (false === $next) {
			Installer::schedule();
			$next = wp_next_scheduled('cacheoosh_gc'); // Judge the repaired schedule, not the missing one.
		}
		$ran = get_option('cacheoosh_gc_ran'); // Every pass, finished or not (Preload::gc).
		$ok = 'good' === self::cronStatus(false === $ran ? false : (int) $ran, $next, time());
		// TURBO serves pages without PHP, so purge times from another plugin (cacheoosh_purge_at) wait for WP-Cron there.
		if ($ok && 'htaccess' === get_option('cacheoosh_serve_path') && !(defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) && \MyHost\Cacheoosh\Plugin::purgeTimes()) {
			return self::result('cacheoosh_cron', 'recommended', __('Scheduled purges may run late in TURBO mode', 'cacheoosh'), __('A plugin asks Cacheoosh to purge the cache at set times. In TURBO mode cached pages are served without PHP, so those purges wait for WordPress scheduled tasks (WP-Cron), which run only on uncached visits. Ask your host for a server cron job that runs wp-cron.php every minute, and set DISABLE_WP_CRON in wp-config.php.', 'cacheoosh'));
		}
		return $ok
			? self::result('cacheoosh_cron', 'good', __('Cacheoosh hourly cleanup is running', 'cacheoosh'), __('Expired pages are removed every hour.', 'cacheoosh'))
			: self::result('cacheoosh_cron', 'critical', __('Cacheoosh hourly cleanup is not running', 'cacheoosh'), __('WordPress scheduled tasks (WP-Cron) are not running, so expired pages may still be served and the disk limit is not enforced. Ask your host to add a server cron job for wp-cron.php.', 'cacheoosh'));
	}

	/** WordPress-free: 'critical' when the last cleanup ran over 3 h ago, or its event is missing or 2 h overdue. */
	public static function cronStatus(int|false $lastRun, int|false $next, int $now): string {
		if (false !== $lastRun && $lastRun < $now - 3 * 3600) {
			return 'critical';
		}
		return false === $next || $next < $now - 2 * 3600 ? 'critical' : 'good';
	}

	/** @return array<string,mixed> */
	public static function disk(): array {
		$r = get_option('cacheoosh_disk_report');
		if (is_array($r) && !empty($r['full'])) {
			return self::result('cacheoosh_disk', 'critical', __('Cacheoosh is over its disk limit', 'cacheoosh'), __('New pages are not cached until the next cleanup. Raise the limits in Cacheoosh → Cache, or purge the cache.', 'cacheoosh'));
		}
		if (is_array($r) && ($r['churn'] ?? 0) >= 3) {
			return self::result('cacheoosh_disk', 'recommended', __('Cacheoosh limits are too small for this site', 'cacheoosh'), __('Older cached pages are removed every hour to stay under the limits. Raise the limits in Cacheoosh → Cache if your hosting quota allows it.', 'cacheoosh'));
		}
		return self::result('cacheoosh_disk', 'good', __('Cacheoosh disk usage is within its limits', 'cacheoosh'), __('Old pages are removed automatically before the limits are reached.', 'cacheoosh'));
	}

	/** @return array<string,mixed> */
	private static function result(string $test, string $status, string $label, string $text): array {
		return [
			'label' => $label,
			'status' => $status,
			'badge' => ['label' => __('Performance'), 'color' => 'good' === $status ? 'blue' : 'red'], // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- WordPress's own label and translation.
			'description' => '<p>' . esc_html($text) . '</p>',
			'actions' => sprintf('<p><a href="%s">%s</a></p>', esc_url(admin_url('admin.php?page=' . Admin::SLUG)), esc_html__('Open Cacheoosh', 'cacheoosh')),
			'test' => $test,
		];
	}
}
