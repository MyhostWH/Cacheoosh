<?php
declare(strict_types=1);

namespace MyHost\MyCache\Integrations;

use MyHost\MyCache\Cache\Purger;

/**
 * Page builders and big themes.
 *
 * Already handled elsewhere: editor and preview URLs carry query parameters, which bypass
 * (Runtime); editors are logged in (bypass); template, kit and global-style post types purge
 * everything (Purger::globalTypes); Elementor's "clear cache" purges everything (Purger).
 * Here: builder options that change every page, and JetSmartFilters' path-style filter URLs.
 */
final class Builders {

	/**
	 * Options whose change restyles the whole site.
	 * shortcut: Bricks option names from Bricks docs, not verified against source (Bricks is premium).
	 */
	private const GLOBAL_OPTIONS = [
		'bricks_global_settings', 'bricks_theme_styles', 'bricks_global_classes', 'bricks_color_palette', 'bricks_global_variables',
		'elementor_active_kit', 'elementor_disable_color_schemes', 'elementor_disable_typography_schemes', 'elementor_css_print_method', 'elementor_experiment-container',
	];

	public static function register(): void {
		foreach (self::GLOBAL_OPTIONS as $option) {
			foreach (['update_option_', 'add_option_', 'delete_option_'] as $hook) {
				add_action($hook . $option, [Purger::class, 'all']);
			}
		}
		add_filter('mycache_store_bypass', [self::class, 'bypass']);
	}

	/**
	 * JetSmartFilters "SEO-friendly URLs" put filters in the path (/shop/jsf/…/): one cached
	 * copy per filter combination would pile up on disk, so those pages are never stored.
	 */
	public static function bypass(string $reason): string {
		if ('' !== $reason) {
			return $reason;
		}
		return str_contains(rawurldecode(esc_url_raw(wp_unslash((string) ($_SERVER['REQUEST_URI'] ?? '')))), '/jsf/') ? 'filter-url' : '';
	}
}
