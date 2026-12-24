<?php
declare(strict_types=1);

namespace MyHost\Cacheoosh\Integrations;

use MyHost\Cacheoosh\Cache\Purger;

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
		'_fl_builder_settings', '_fl_builder_styles', // Beaver Builder: saving deletes every layout CSS file, so cached pages would link missing files.
		'kadence_blocks_font_settings', 'kadence_blocks_settings', 'generateblocks', // GenerateBlocks prints --gb-container-width inline on every page.
		// Spectra settings read on the front end. Not __uagb_asset_version: Spectra bumps it on every post save.
		'spectra_global_block_styles', 'spectra_global_fse_fonts', 'uag_btn_inherit_from_theme', 'uag_load_gfonts_locally', 'uag_preload_local_fonts',
		'uag_load_select_font_globally', 'uag_select_font_globally', 'uag_load_fse_font_globally', 'uag_visibility_mode', 'uag_visibility_page',
		'uag_enable_gbs_extension', 'uag_enable_block_condition', 'uag_enable_block_responsive', 'uag_enable_animations_extension', '_uagb_allow_file_generation',
	];

	/** Builder signals that change every page: cache clears and Kadence design tokens (kept in their own table, printed inline on every page). */
	private const GLOBAL_ACTIONS = [
		'fl_builder_cache_cleared', 'kadence_blocks_design_tokens_changed', 'kadence_blocks_design_tokens_active_library_changed', 'kadence_blocks_design_tokens_deleted',
	];

	public static function register(): void {
		foreach (self::GLOBAL_OPTIONS as $option) {
			foreach (['update_option_', 'add_option_', 'delete_option_'] as $hook) {
				add_action($hook . $option, [Purger::class, 'all']);
			}
		}
		foreach (self::GLOBAL_ACTIONS as $action) {
			add_action($action, [Purger::class, 'all']);
		}
		// Beaver Builder deletes all layout CSS on every global settings save, even when nothing changed (no update_option hook then).
		add_filter('fl_builder_before_save_global_settings', static function ($settings) {
			Purger::all();
			return $settings;
		});
		// Spectra's popup list toggles a popup with post meta only (no save_post); popups print on every page.
		foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
			add_action($hook, static fn($metaId, $postId, $key) => 'spectra-popup-enabled' === $key && Purger::all(), 10, 3);
		}
		add_filter('cacheoosh_store_bypass', [self::class, 'bypass']);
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
