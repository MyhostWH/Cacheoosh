<?php
declare(strict_types=1);

namespace MyHost\Cacheoosh\Integrations;

/**
 * Language and currency plugins.
 *
 * Languages: URL-based modes need no variants; their language cookie is harmless (its value is
 * implied by the URL) and translations purge together.
 * Currencies: a currency kept in a cookie becomes a cache variant with the plugin's own active
 * currency list as the allowlist; any other value bypasses. A currency kept server-side (IP
 * transient, PHP session) cannot be told from the request, so caching fails closed.
 *
 * Verified from source: Polylang (installed), CURCY free (wmc_current_currency), WOOCS free
 * (storage modes, woocs_current_currency), WCML (WooCommerce session by default: its cookie is
 * made a bypass cookie, even with woo_cart_cache), TranslatePress and Weglot (no cookies). From docs only: WPML cookie names.
 */
final class Multilingual {

	public const RATE_HOOK = 'cacheoosh_rate_purge';

	public static function register(): void {
		add_filter('cacheoosh_related_posts', [self::class, 'translations'], 10, 2);
		add_filter('cacheoosh_related_urls', [self::class, 'homes']);
		add_filter('cacheoosh_harmless_cookies', [self::class, 'harmless']);
		add_filter('cacheoosh_variant_cookies', [self::class, 'variants']);
		add_filter('cacheoosh_include_query', [self::class, 'includeQuery']);
		add_filter('cacheoosh_store_bypass', [self::class, 'bypass']);
		add_filter('cacheoosh_bypass_cookies', [self::class, 'bypassCookies']);
		add_filter('cacheoosh_canonical_url', [self::class, 'canonical']);
		// Exchange rates are not in the drop-in config: a rate-only edit must purge on its own.
		foreach (['woocs', 'woo_multi_currency_params'] as $option) {
			add_action('update_option_' . $option, [self::class, 'onRates'], 10, 2);
			add_action('add_option_' . $option, [\MyHost\Cacheoosh\Cache\Purger::class, 'all']);
		}
		add_action(self::RATE_HOOK, [self::class, 'purgeRates']);
		// Currency lists and modes are part of the drop-in config: Plugin::syncConfig() rewrites it on the next admin load.
	}

	/**
	 * WOOCS and CURCY can update exchange rates by cron, every few minutes: purging on each update would
	 * keep the cache empty. So rate changes purge at most once an hour. A change within an hour of the
	 * last such purge waits for one purge at the end of that hour: until then, cached pages may show
	 * prices from the old rates (up to an hour stale). Settings edits in these plugins are throttled the same way.
	 */
	public static function onRates(mixed $old, mixed $new): void {
		if ($old == $new) { // phpcs:ignore Universal.Operators.StrictComparisons -- on purpose: WOOCS's cron saves the admin's rate "0.9" as 0.9, same prices.
			return;
		}
		$last = (int) get_transient(self::RATE_HOOK);
		if (!$last) {
			self::purgeRates();
		} elseif (!wp_next_scheduled(self::RATE_HOOK)) {
			wp_schedule_single_event($last + HOUR_IN_SECONDS, self::RATE_HOOK);
		}
	}

	public static function purgeRates(): void {
		set_transient(self::RATE_HOOK, time(), HOUR_IN_SECONDS);
		wp_clear_scheduled_hook(self::RATE_HOOK); // Cron may run late, after a rate update already purged.
		\MyHost\Cacheoosh\Cache\Purger::all();
	}

	/**
	 * @param list<int> $ids
	 * @return list<int> Translations of the post, purged with it.
	 */
	public static function translations(array $ids, \WP_Post $post): array {
		if (function_exists('pll_get_post_translations')) {
			$ids = array_merge($ids, array_values((array) pll_get_post_translations($post->ID)));
		}
		if (defined('ICL_SITEPRESS_VERSION')) {
			$type = 'post_' . $post->post_type;
			$trid = apply_filters('wpml_element_trid', null, $post->ID, $type); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- another plugin's hook.
			if ($trid) {
				foreach ((array) apply_filters('wpml_get_element_translations', null, $trid, $type) as $t) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- another plugin's hook.
					$ids[] = (int) ($t->element_id ?? 0);
				}
			}
		}
		return array_values(array_diff(array_unique(array_map('intval', $ids)), [0, $post->ID]));
	}

	/** @return list<string> Home page of every language: they list recent posts and products. */
	/** On a front page with the latest posts, the address is the language's own home (home_url() is the default language's). */
	public static function canonical(string $url): string {
		if (!is_front_page() || !is_home()) {
			return $url;
		}
		if (function_exists('pll_home_url')) {
			return (string) pll_home_url(); // The current language.
		}
		return (string) apply_filters('wpml_home_url', $url); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- another plugin's hook.
	}

	public static function homes(array $urls): array {
		if (function_exists('pll_languages_list') && function_exists('pll_home_url')) {
			foreach (pll_languages_list() as $lang) {
				$urls[] = pll_home_url($lang);
			}
		}
		if (defined('ICL_SITEPRESS_VERSION')) {
			foreach ((array) apply_filters('wpml_active_languages', null, []) as $lang) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- another plugin's hook.
				$urls[] = (string) apply_filters('wpml_permalink', home_url('/'), $lang['code'] ?? '', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- another plugin's hook.
			}
		}
		return $urls;
	}

	/** @param list<string> $list */
	public static function harmless(array $list): array {
		if (defined('ICL_SITEPRESS_VERSION')) {
			$s = (array) get_option('icl_sitepress_settings', []);
			// 1 = directories, 2 = domains, 3 = ?lang= (kept in the key below): the URL decides the language.
			if (in_array((int) ($s['language_negotiation_type'] ?? 0), [1, 2, 3], true)) {
				$list[] = 'wp-wpml_current_language'; // shortcut: name from WPML docs, not verified against source.
				$list[] = '_icl_current_language';
			}
		}
		return $list;
	}

	/** @param list<string> $keys */
	public static function includeQuery(array $keys): array {
		if (defined('ICL_SITEPRESS_VERSION') && 3 === (int) (((array) get_option('icl_sitepress_settings', []))['language_negotiation_type'] ?? 0)) {
			$keys[] = 'lang';
		}
		return $keys;
	}

	/**
	 * @param array<string,list<string>> $variants cookie => allowed values
	 * @return array<string,list<string>>
	 */
	public static function variants(array $variants): array {
		$curcy = self::curcyCurrencies();
		if ($curcy) {
			$variants['wmc_current_currency'] = $curcy;
		}
		if (self::woocsMode() === 'cookie') {
			$variants['woocs_current_currency'] = self::woocsCurrencies();
		}
		return $variants;
	}

	/**
	 * Aelia and YITH keep the currency in a cookie, but their currency lists could not be read
	 * from source (premium), so a visitor with that cookie gets live pages instead of a variant.
	 * @param list<string> $cookies
	 */
	public static function bypassCookies(array $cookies): array {
		if (class_exists('WC_Aelia_CurrencySwitcher')) {
			$cookies[] = 'aelia_cs_selected_currency';
		}
		if (defined('YITH_WCMCS_VERSION')) {
			$cookies[] = 'yith_wcmcs_currency';
		}
		// WCML keeps a switched currency in the WooCommerce session: with woo_cart_cache that cookie
		// would no longer bypass, and the visitor would get the default currency's page.
		if (function_exists('wcml_is_multi_currency_on') && wcml_is_multi_currency_on()) {
			$cookies[] = 'wp_woocommerce_session_';
		}
		return $cookies;
	}

	/** @return string '' or a reason the page must not be stored. */
	public static function bypass(string $reason): string {
		if ('' !== $reason) {
			return $reason;
		}
		if ('unsafe' === self::woocsMode()) {
			return 'woocs-server-currency';
		}
		if (function_exists('wcml_is_multi_currency_on')) {
			$settings = 'WCML\MultiCurrency\Settings';
			$mode = class_exists($settings) && method_exists($settings, 'getMode') ? (string) $settings::getMode() : null;
			$wcml = self::wcmlReason((bool) wcml_is_multi_currency_on(), $mode);
			if ('' !== $wcml) {
				return $wcml;
			}
		}
		if (self::curcyActive() && !self::curcyCurrencies()) {
			return 'curcy-unknown-currencies';
		}
		return '';
	}

	/**
	 * WCML keeps a switched currency in the WooCommerce session (its cookie bypasses: bypassCookies). "By language"
	 * takes the first currency from the URL's language: safe. "By location" uses geo-IP: a no-cookie
	 * page could carry a visitor's local prices, so nothing is stored. Unknown mode counts as unsafe.
	 */
	public static function wcmlReason(bool $multiCurrency, ?string $mode): string {
		return $multiCurrency && 'by_language' !== $mode ? 'wcml-currency-by-location' : '';
	}

	/** Human-readable warnings for the WooCommerce tab. @return list<string> */
	public static function warnings(): array {
		$out = [];
		if ('unsafe' === self::woocsMode()) {
			$out[] = __('WOOCS keeps each visitor\'s currency on the server, so Cacheoosh does not store pages. In WOOCS → Options, set the currency storage to "cookie".', 'cacheoosh');
		}
		if ('wcml-currency-by-location' === self::bypass('')) {
			$out[] = __('WooCommerce Multilingual picks the currency by visitor location, so Cacheoosh does not store pages. Switch WCML to currency by language to use the cache.', 'cacheoosh');
		}
		if (self::curcyActive() && self::curcyAutoDetect()) {
			$out[] = __('CURCY picks the currency by visitor location. Pages are cached only for visitors who already have a currency cookie.', 'cacheoosh');
		}
		return $out;
	}

	// ---- CURCY (Multi Currency for WooCommerce, VillaTheme) --------------------

	private static function curcyData(): ?object {
		foreach (['WOOMULTI_CURRENCY_Data', 'WOOMULTI_CURRENCY_F_Data'] as $class) {
			if (class_exists($class) && method_exists($class, 'get_ins')) {
				return $class::get_ins();
			}
		}
		return null;
	}

	private static function curcyActive(): bool {
		return null !== self::curcyData() || false !== get_option('woo_multi_currency_params', false) && class_exists('WooCommerce') && defined('WOOMULTI_CURRENCY_F_VERSION');
	}

	/** @return list<string> */
	private static function curcyCurrencies(): array {
		$data = self::curcyData();
		if (!$data || !method_exists($data, 'get_currencies')) {
			return [];
		}
		return array_values(array_filter((array) $data->get_currencies(), static fn($c) => is_string($c) && preg_match('~^[A-Z]{3}$~', $c)));
	}

	private static function curcyAutoDetect(): bool {
		$data = self::curcyData();
		return $data && method_exists($data, 'get_auto_detect') && (bool) $data->get_auto_detect();
	}

	// ---- WOOCS (Currency Switcher for WooCommerce, realmag777) -----------------

	/** @return string '' (not active), 'cookie' or 'unsafe' (currency kept on the server). */
	private static function woocsMode(): string {
		if (!class_exists('WOOCS')) {
			return '';
		}
		if ('cookie' === get_option('woocs_storage', 'transient')) {
			return self::woocsCurrencies() ? 'cookie' : 'unsafe';
		}
		// shortcut: WOOCS "I am using cache plugin" (AJAX price redraw) mode was not tested against the plugin, so it fails closed too.
		return 'unsafe';
	}

	/** @return list<string> */
	private static function woocsCurrencies(): array {
		global $WOOCS;
		$list = is_object($WOOCS) && method_exists($WOOCS, 'get_currencies') ? $WOOCS->get_currencies() : get_option('woocs', []);
		return array_values(array_filter(array_keys((array) $list), static fn($c) => is_string($c) && preg_match('~^[A-Z]{3}$~', $c)));
	}
}
