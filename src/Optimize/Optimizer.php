<?php
declare(strict_types=1);

namespace MyHost\Cacheoosh\Optimize;

use MyHost\Cacheoosh\Cache\PathNormalizer;
use MyHost\Cacheoosh\Cache\Store;
use MyHost\Cacheoosh\Settings;

/**
 * Wires front-end optimisations. Every feature is off by default; nothing is hooked unless enabled,
 * so with everything off the output is byte-identical.
 */
final class Optimizer {

	/** Query parameters of page-builder editors and previews: never optimise those requests. */
	private const BUILDER_PARAMS = ['elementor-preview', 'elementor_library', 'bricks', 'ct_builder', 'fl_builder', 'et_fb', 'breakdance', 'preview', 'customize_changeset_uuid', 'vc_editable', 'tve', 'brizy-edit'];

	/** Open output buffers before ours; null: ours is not open. */
	private static ?int $level = null;

	public static function register(): void {
		$s = Settings::all();

		if (HtmlOptimizer::supported() && ($s['lcp_preload'] || $s['lazy'] || $s['yt_facade'] || $s['delay_js'] || $s['dimensions'] || $s['delay_bg_video'])) {
			add_action('template_redirect', [self::class, 'startBuffer'], 1);
		}
		if ($s['minify_css']) {
			add_filter('style_loader_src', [self::class, 'minifyStyle'], 20, 2);
		}
		if ($s['minify_js']) {
			add_filter('script_loader_src', [self::class, 'minifyScript'], 20, 2);
		}
		if ($s['defer_js'] && self::deferSupported()) {
			add_action('wp_print_scripts', [self::class, 'deferScripts'], 1);
		}
		if ($s['local_gfonts']) {
			add_action(Fonts::HOOK, [Fonts::class, 'cron']);
			if (is_admin() || wp_doing_cron()) {
				Fonts::schedule(); // Also without page caching, whose hourly job would otherwise start it.
			}
		}
		if ($s['font_swap'] || $s['local_gfonts']) {
			add_filter('style_loader_src', [Fonts::class, 'src'], 20, 2);
		}
		if ($s['font_preload']) {
			add_action('wp_head', [Fonts::class, 'printPreload'], 2);
		}
		if ('default' !== $s['speculation'] && self::speculationSupported()) {
			add_filter('wp_speculation_rules_configuration', [self::class, 'speculation']);
			add_filter('wp_speculation_rules_href_exclude_paths', [self::class, 'speculationExclude']);
		}
		if ((int) $s['revisions'] >= 0) {
			add_filter('wp_revisions_to_keep', static fn() => (int) $s['revisions'], 99);
		}
		Bloat::register($s);
	}

	public static function minifyStyle(mixed $src, mixed $handle = ''): mixed {
		return is_admin() || self::skip() ? $src : AssetStore::src($src, $handle);
	}

	public static function minifyScript(mixed $src, mixed $handle = ''): mixed {
		return is_admin() || self::skip() ? $src : AssetStore::script($src, $handle);
	}

	/** Speculative loading arrived in WordPress 6.8. */
	public static function speculationSupported(): bool {
		return function_exists('wp_get_speculation_rules_configuration');
	}

	/**
	 * Core's choice, replaced only where core enabled it (never for logged-in users).
	 * Prerender and eager are not offered: a prerendered page can show a stale cart, and every
	 * eager prefetch of an uncached page is a full PHP render.
	 *
	 * @param array<string,string>|null $config
	 * @return array<string,string>|null
	 */
	public static function speculation(?array $config): ?array {
		if (null === $config || 'off' === Settings::get('speculation')) {
			return null;
		}
		return ['mode' => 'prefetch', 'eagerness' => 'moderate'];
	}

	/**
	 * Cart, checkout and account: personal and never cached, so a prefetch is a wasted render.
	 * Paths are relative to home; core adds the subdirectory. Query-string links (add-to-cart, logout) core excludes itself.
	 *
	 * @param array<int,string> $paths
	 * @return array<int,string>
	 */
	public static function speculationExclude(array $paths): array {
		if (!function_exists('wc_get_page_permalink')) {
			return $paths;
		}
		$home = rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
		foreach (['cart', 'checkout', 'myaccount'] as $page) {
			$path = (string) wp_parse_url(wc_get_page_permalink($page), PHP_URL_PATH);
			if ('' !== $path && str_starts_with($path, $home . '/') && '/' !== substr($path, strlen($home))) {
				$rel = rtrim(substr($path, strlen($home)), '/');
				array_push($paths, $rel, $rel . '/*'); // "/cart/*" alone misses the "/cart" link itself.
			}
		}
		return $paths;
	}

	/** Script loading strategies (defer/async) arrived in WordPress 6.3. */
	public static function deferSupported(): bool {
		return version_compare(get_bloginfo('version'), '6.3', '>=');
	}

	public static function startBuffer(): void {
		if (self::skip()) {
			return;
		}
		// Not the template buffer of WordPress 6.9+: Elementor turns that one off on every site it runs on.
		self::$level = ob_get_level();
		ob_start(static fn(string $html, int $phase): string => Store::whole($phase) ? self::optimize($html) : $html);
		add_action('shutdown', [self::class, 'closeBuffer'], 1); // Like WordPress itself: other plugins finish their own buffers at 0.
	}

	/** Closes the buffer startBuffer() opened, with any opened later on top of it. */
	public static function closeBuffer(): void {
		// A buffer opened as non-removable stops the loop: ending it would print a notice into the page.
		while (null !== self::$level && ob_get_level() > self::$level && ((ob_get_status()['flags'] ?? 0) & PHP_OUTPUT_HANDLER_REMOVABLE) && ob_end_flush());
		self::$level = null;
	}

	/** The optimised form of a whole page. */
	public static function optimize(string $html): string {
		if (200 !== http_response_code()) {
			return $html;
		}
		$s = Settings::all();
		$o = array_intersect_key($s, HtmlOptimizer::off());
		if (is_admin_bar_showing()) {
			$o['delay_js'] = false; // The admin bar needs its scripts at once.
		}
		return HtmlOptimizer::process($html, $o);
	}

	/** True when this request must not be optimised. */
	public static function skip(): bool {
		if (is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST) || is_feed() || is_embed() || is_preview() || is_customize_preview() || is_robots()) {
			return true;
		}
		if (defined('CACHEOOSH_DISABLE') && CACHEOOSH_DISABLE) {
			return true;
		}
		if (isset($_GET['cacheoosh_disable']) && current_user_can('manage_options')) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reads the query only to decide caching; changes nothing.
			return true; // Safe mode: compare the page without optimisations.
		}
		foreach (self::BUILDER_PARAMS as $param) {
			if (isset($_GET[$param])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reads the query only to decide caching; changes nothing.
				return true;
			}
		}
		if (function_exists('is_cart') && (is_cart() || is_checkout() || is_account_page())) {
			return true;
		}
		$uri = esc_url_raw(wp_unslash((string) ($_SERVER['REQUEST_URI'] ?? '/')));
		$path = PathNormalizer::normalize($uri, true) ?? PathNormalizer::normalize($uri, false) ?? '';
		foreach (Settings::get('opt_exclude_paths') as $prefix) {
			if (str_starts_with($path, $prefix)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Mark queued scripts as defer through core's loading strategy, which already refuses
	 * to defer a script when a dependent or inline "after" script needs it to block.
	 */
	public static function deferScripts(): void {
		if (is_admin() || self::skip()) {
			return;
		}
		// Builders, payments and captchas often load out of order across plugins: same keep-list as delay.
		$keep = array_merge(HtmlOptimizer::DELAY_KEEP, Settings::get('defer_exclude'));
		$wp = wp_scripts();
		foreach ($wp->registered as $handle => $script) {
			if (!$script->src || !empty($script->extra['strategy'])) {
				continue;
			}
			$haystack = strtolower($handle . ' ' . $script->src);
			foreach ($keep as $k) {
				if (str_contains($haystack, strtolower($k))) {
					continue 2;
				}
			}
			$wp->add_data($handle, 'strategy', 'defer');
		}
	}
}
