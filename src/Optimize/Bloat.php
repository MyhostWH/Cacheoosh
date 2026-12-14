<?php
declare(strict_types=1);

namespace MyHost\MyCache\Optimize;

/** Removes optional WordPress features. Each toggle only adds or removes core hooks, so turning it off restores core behaviour. */
final class Bloat {

	/** @param array<string,mixed> $s Settings. */
	public static function register(array $s): void {
		if ($s['no_emoji']) {
			remove_action('wp_head', 'print_emoji_detection_script', 7);
			remove_action('admin_print_scripts', 'print_emoji_detection_script');
			remove_action('wp_enqueue_scripts', 'wp_enqueue_emoji_styles');
			remove_action('admin_enqueue_scripts', 'wp_enqueue_emoji_styles');
			remove_action('wp_print_styles', 'print_emoji_styles');
			remove_action('admin_print_styles', 'print_emoji_styles');
			remove_filter('the_content_feed', 'wp_staticize_emoji');
			remove_filter('comment_text_rss', 'wp_staticize_emoji');
			remove_filter('wp_mail', 'wp_staticize_emoji_for_email');
			add_filter('emoji_svg_url', '__return_false');
		}
		if ($s['no_embeds']) {
			remove_action('wp_head', 'wp_oembed_add_discovery_links');
			remove_action('wp_head', 'wp_oembed_add_host_js');
			add_action('wp_footer', static fn() => wp_deregister_script('wp-embed'), 1);
		}
		if ($s['no_dashicons']) {
			add_action('wp_enqueue_scripts', static function (): void {
				if (!is_user_logged_in()) {
					wp_dequeue_style('dashicons');
				}
			}, 100);
		}
		if ($s['no_xmlrpc']) {
			add_filter('xmlrpc_enabled', '__return_false');
			add_filter('xmlrpc_methods', '__return_empty_array');
			add_filter('wp_headers', static function (array $h): array {
				unset($h['X-Pingback']);
				return $h;
			});
			remove_action('wp_head', 'rsd_link');
		}
		if ($s['no_jquery_migrate']) {
			add_action('wp_default_scripts', static function (\WP_Scripts $scripts): void {
				if (!is_admin() && isset($scripts->registered['jquery'])) {
					$scripts->registered['jquery']->deps = array_diff($scripts->registered['jquery']->deps, ['jquery-migrate']);
				}
			});
		}
		if ($s['no_head_clutter']) {
			remove_action('wp_head', 'wp_generator');
			remove_action('wp_head', 'wlwmanifest_link');
			remove_action('wp_head', 'rsd_link');
			remove_action('wp_head', 'wp_shortlink_wp_head');
			remove_action('template_redirect', 'wp_shortlink_header', 11);
		}
		if ($s['no_woo_assets']) {
			add_action('wp_enqueue_scripts', static function (): void {
				if (!function_exists('is_woocommerce') || is_woocommerce() || is_cart() || is_checkout() || is_account_page()) {
					return;
				}
				if (is_singular() && self::needsWoo(get_post())) {
					return; // Product grids on a normal page need the shop styles.
				}
				foreach (['woocommerce-general', 'woocommerce-layout', 'woocommerce-smallscreen', 'wc-blocks-style'] as $h) {
					wp_dequeue_style($h);
				}
				foreach (['woocommerce', 'wc-cart-fragments'] as $h) {
					wp_dequeue_script($h);
				}
			}, 100);
		}
		self::heartbeat($s);
	}

	/** True when the page shows WooCommerce products: shortcode, block or Elementor Woo widget. */
	public static function needsWoo(?\WP_Post $post): bool {
		if (!$post) {
			return false;
		}
		$c = (string) $post->post_content;
		if (str_contains($c, '<!-- wp:woocommerce/') || preg_match('~\[(products|product|product_page|product_category|product_categories|add_to_cart|recent_products|sale_products|best_selling_products|top_rated_products|featured_products)\b~', $c)) {
			return true;
		}
		return str_contains((string) get_post_meta($post->ID, '_elementor_data', true), '"widgetType":"woocommerce-')
			|| str_contains((string) get_post_meta($post->ID, '_elementor_data', true), '"widgetType":"wc-');
	}

	/** Per-area Heartbeat control: default, slow (60 s) or off. */
	private static function heartbeat(array $s): void {
		$area = static function (): string {
			global $pagenow;
			if (!is_admin()) {
				return 'heartbeat_front';
			}
			return in_array($pagenow, ['post.php', 'post-new.php'], true) ? 'heartbeat_editor' : 'heartbeat_admin';
		};
		if ('default' === $s['heartbeat_front'] && 'default' === $s['heartbeat_admin'] && 'default' === $s['heartbeat_editor']) {
			return;
		}
		$off = static function () use ($s, $area): void {
			if ('off' === $s[$area()]) {
				wp_deregister_script('heartbeat');
			}
		};
		add_action('wp_enqueue_scripts', $off, 99);
		add_action('admin_enqueue_scripts', $off, 99);
		add_filter('heartbeat_settings', static function (array $settings) use ($s, $area): array {
			if ('slow' === $s[$area()]) {
				$settings['interval'] = 60;
				$settings['minimalInterval'] = 60;
			}
			return $settings;
		});
	}
}
