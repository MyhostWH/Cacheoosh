<?php
declare(strict_types=1);

namespace MyHost\Cacheoosh\Cache;

use MyHost\Cacheoosh\Preload;

/**
 * Collects purge targets during a request and applies them once at shutdown,
 * so a bulk edit of 500 posts is one batched purge.
 */
final class Purger {

	/** @var array<string,true> */
	private static array $urls = [];
	/** @var array<int,true> Posts and terms whose tagged pages are purged via the Index. */
	private static array $posts = [];
	/** @var array<int,true> */
	private static array $terms = [];
	/** @var array<string,array<int,true>> Other Index tags to purge, by kind: 'c' recent-comment lists, 'l' post lists by type. */
	private static array $tags = [];
	private static bool $all = false;
	private static bool $hooked = false;
	private static bool $delayRewarm = false;
	public const REWARM_HOOK = 'cacheoosh_rewarm';
	public const COMMENT_LISTS_HOOK = 'cacheoosh_comment_lists';

	/** Options printed on many pages. The WooCommerce ones also change through REST and WP-CLI, without its settings screen. */
	private const PRINTED_OPTIONS = [
		'site_icon', 'site_logo', 'sticky_posts', 'date_format', 'time_format', 'timezone_string', 'gmt_offset', 'WPLANG',
		'woocommerce_currency_pos', 'woocommerce_price_thousand_sep', 'woocommerce_price_decimal_sep', 'woocommerce_price_num_decimals', 'woocommerce_price_display_suffix',
		'woocommerce_hide_out_of_stock_items', 'woocommerce_stock_format', 'woocommerce_default_catalog_orderby', 'woocommerce_coming_soon', 'woocommerce_store_pages_only',
	];

	public static function register(): void {
		add_action('transition_post_status', [self::class, 'onStatus'], 10, 3);
		add_action('save_post', [self::class, 'onSave'], 10, 2);
		add_action('deleted_post', [self::class, 'onPostId']);
		add_action('wp_trash_post', [self::class, 'onPostId']);
		add_action('comment_post', [self::class, 'onComment'], 10, 2);
		add_action('transition_comment_status', [self::class, 'onCommentStatus'], 10, 3);
		add_action('edit_comment', [self::class, 'onComment']);
		add_action('edited_term', [self::class, 'onTerm'], 10, 3);
		add_action('delete_term', [self::class, 'onTerm'], 10, 3);
		// WooCommerce: stock status flips change what visitors see.
		add_action('woocommerce_product_set_stock_status', [self::class, 'onPostId']);
		add_action('woocommerce_variation_set_stock_status', [self::class, 'onPostId']);

		$all = [self::class, 'all'];
		foreach (['switch_theme', 'customize_save_after', 'wp_update_nav_menu', 'update_option_sidebars_widgets', 'permalink_structure_changed', 'update_option_blogname', 'update_option_blogdescription', 'update_option_blog_public', 'update_option_show_on_front', 'update_option_page_on_front', 'update_option_page_for_posts', 'update_option_posts_per_page', 'update_option_woocommerce_currency', 'update_option_woocommerce_tax_display_shop', 'update_option_woocommerce_prices_include_tax', 'activated_plugin', 'deactivated_plugin', 'attachment_updated', 'elementor/core/files/clear_cache', 'update_option_cbp_settings', 'woocommerce_settings_saved', 'gform_after_save_form'] as $hook) {
			add_action($hook, $all);
		}
		foreach (self::PRINTED_OPTIONS as $option) {
			add_action('update_option_' . $option, $all);
			add_action('add_option_' . $option, $all); // Some do not exist until first saved.
		}
		add_action('acf/save_post', [self::class, 'onAcfSave'], 20);
		// Widget text lives in widget_* options; sidebars_widgets only changes when widgets move.
		add_action('updated_option', static fn($option) => str_starts_with((string) $option, 'widget_') && self::all());
		add_action('profile_update', [self::class, 'onProfile'], 10, 2);
		add_action('upgrader_process_complete', [self::class, 'onUpgrade'], 10, 2);
		// Updates outside the WordPress updater (FTP, git, host tools) still bump these versions.
		foreach (['elementor_version', 'elementor_pro_version', 'woocommerce_version'] as $option) {
			add_action('update_option_' . $option, [self::class, 'afterUpdate']);
		}
		add_action(self::REWARM_HOOK, static fn() => Preload::restart(Preload::defaultUrls()));
		add_action(self::COMMENT_LISTS_HOOK, [self::class, 'purgeCommentLists']);
		add_action('cacheoosh_purge_all', [self::class, 'purgeAllNow'], 10, 0);
	}

	/** Public API, do_action( 'cacheoosh_purge_all' ) or cacheoosh_purge_all(): empty the whole cache now, not at shutdown. */
	public static function purgeAllNow(): void {
		self::all();
		self::flush();
	}

	public static function onStatus(string $new, string $old, \WP_Post $post): void {
		if ('publish' === $new || 'publish' === $old) {
			self::post($post);
		}
		// A post entering or leaving the site changes every list of its type ("Latest Posts", query loops), not only pages that showed it.
		if (('publish' === $new) !== ('publish' === $old) && is_post_type_viewable($post->post_type)) {
			self::$tags['l'][Index::typeTag($post->post_type)] = self::$tags['l'][Index::typeTag('any')] = true;
			self::hook();
		}
	}

	public static function onSave(int $id, \WP_Post $post): void {
		if ('publish' === $post->post_status) {
			self::post($post);
		}
	}

	public static function onPostId(mixed $id): void {
		$post = get_post(is_object($id) && method_exists($id, 'get_id') ? $id->get_id() : (int) $id);
		if ($post && 'product_variation' === $post->post_type && $post->post_parent) {
			$post = get_post($post->post_parent); // Variations have no page of their own.
		}
		if ($post) {
			self::post($post);
		}
	}

	/** A comment appearing or disappearing (moderation, trash, unapprove) changes the page. */
	public static function onCommentStatus(mixed $new, mixed $old, mixed $comment): void {
		if ($comment instanceof \WP_Comment && ('approved' === $new || 'approved' === $old)) {
			self::onPostId((int) $comment->comment_post_ID);
			self::recentComments();
		}
	}

	/** New comments purge only when published: pending and spam are invisible, and anyone can post them. */
	public static function onComment(mixed $commentId, mixed $approved = 1): void {
		$comment = 1 === $approved || '1' === $approved ? get_comment((int) $commentId) : null;
		if ($comment) {
			self::onPostId((int) $comment->comment_post_ID);
			self::recentComments();
		}
	}

	/** Pages listing comments from any post (Latest Comments block, Recent Comments widget), as tagged by the Index. */
	private static function recentComments(): void {
		// Anyone can post an auto-approved comment, and a sidebar list tags every page: purge the lists at most
		// once per 5 minutes. A comment within that wait gets one purge at its end; the post's own page purges at once.
		$last = (int) get_transient(self::COMMENT_LISTS_HOOK);
		if (!$last) {
			self::purgeCommentLists();
		} elseif (!wp_next_scheduled(self::COMMENT_LISTS_HOOK)) {
			wp_schedule_single_event($last + 5 * MINUTE_IN_SECONDS, self::COMMENT_LISTS_HOOK);
		}
	}

	public static function purgeCommentLists(): void {
		set_transient(self::COMMENT_LISTS_HOOK, time(), 5 * MINUTE_IN_SECONDS);
		wp_clear_scheduled_hook(self::COMMENT_LISTS_HOOK);
		self::$tags['c'][0] = true;
		self::hook();
	}

	/** Most posts an author change purges one by one; more purge everything. */
	public const AUTHOR_POSTS_CAP = 200;
	public const LIST_PURGE_CAP = 500;

	/** The author archive, plus the author's posts when the name or URL they print changed (not the bio: wp_update_user() always passes it). */
	public static function onProfile(mixed $id, mixed $old = null): void {
		$id = (int) $id;
		self::url(get_author_posts_url($id));
		$user = get_userdata($id);
		// Plugins call wp_update_user() on login or checkout: only a change shown on posts purges them.
		if ($user && $old instanceof \WP_User && $old->display_name === $user->display_name && $old->user_nicename === $user->user_nicename && $old->user_url === $user->user_url) {
			return;
		}
		$ids = get_posts(['author' => $id, 'post_type' => 'any', 'post_status' => 'publish', 'fields' => 'ids', 'numberposts' => self::AUTHOR_POSTS_CAP + 1, 'no_found_rows' => true, 'suppress_filters' => true]); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- every language's posts.
		if (count($ids) > self::AUTHOR_POSTS_CAP) {
			self::all();
			return;
		}
		foreach ($ids as $postId) {
			self::$posts[(int) $postId] = true; // Index-tagged pages only; their permalinks are re-warmed.
		}
	}

	public static function onTerm(int $termId, int $ttId, string $taxonomy): void {
		if (is_taxonomy_viewable($taxonomy)) {
			self::$terms[$termId] = true;
			$link = get_term_link($termId, $taxonomy);
			if (is_string($link)) {
				self::url($link, 3);
			}
			self::url(home_url('/'));
		}
	}

	/** ACF options pages (headers, footers, contact details) print anywhere. Posts, terms and users purge through their own hooks. */
	public static function onAcfSave(mixed $id): void {
		if (function_exists('acf_decode_post_id') && 'option' === (acf_decode_post_id($id)['type'] ?? '')) {
			self::all();
		}
	}

	public static function onUpgrade(mixed $upgrader, array $extra): void {
		// Any update may rename or remove CSS and JS files that cached pages link to.
		$type = $extra['type'] ?? '';
		if ('plugin' === $type && 'install' === ($extra['action'] ?? '')) { // A new plugin, or a zip uploaded over an active one.
			$file = is_object($upgrader) && method_exists($upgrader, 'plugin_info') ? (string) $upgrader->plugin_info() : '';
			if ('' === $file || !in_array(dirname($file), array_map('dirname', (array) get_option('active_plugins', [])), true)) {
				return;
			}
		}
		if (in_array($type, ['core', 'theme', 'plugin'], true)) {
			self::afterUpdate();
		}
	}

	/**
	 * Purge everything after an update, and re-warm after a random 0–60 min delay instead of at once:
	 * builders finish their own upgrade (Elementor rebuilds its CSS in the background) first, and a
	 * fleet of sites updating together does not re-render at the same moment.
	 */
	public static function afterUpdate(): void {
		self::$delayRewarm = true;
		self::all();
	}

	public static function rewarmDelayed(): bool {
		return self::$delayRewarm;
	}

	public static function post(\WP_Post $post): void {
		if ('revision' === $post->post_type || wp_is_post_autosave($post) || 'auto-draft' === $post->post_status) {
			return;
		}
		// Templates and global styles render on many pages. Checked before viewability: Site Editor types are not viewable.
		if (in_array($post->post_type, self::globalTypes(), true)) {
			self::all();
			return;
		}
		if (!is_post_type_viewable($post->post_type)) {
			return;
		}
		if (isset(self::$posts[$post->ID])) {
			return; // Already queued (also stops translation loops).
		}
		self::$posts[$post->ID] = true;
		foreach ((array) apply_filters('cacheoosh_related_urls', [], $post) as $u) {
			self::url((string) $u, 3); // E.g. each language's home page.
		}
		foreach ((array) apply_filters('cacheoosh_related_posts', [], $post) as $related) {
			$r = get_post((int) $related);
			if ($r) {
				self::post($r);
			}
		}
		$link = get_permalink($post);
		if (is_string($link)) {
			self::url($link);
		}
		self::url(home_url('/'), 3);
		$postsPage = (int) get_option('page_for_posts');
		if ($postsPage) {
			self::url((string) get_permalink($postsPage), 3);
		}
		foreach (get_object_taxonomies($post->post_type) as $tax) {
			if (!is_taxonomy_viewable($tax)) {
				continue;
			}
			foreach (wp_get_post_terms($post->ID, $tax, ['fields' => 'ids']) as $termId) {
				$termLink = get_term_link((int) $termId, $tax);
				if (is_string($termLink)) {
					self::url($termLink, 3);
				}
			}
		}
		self::url(get_author_posts_url((int) $post->post_author));
		$archive = get_post_type_archive_link($post->post_type);
		if (is_string($archive)) {
			self::url($archive, 3);
		}
		$t = strtotime($post->post_date);
		if ('post' === $post->post_type && $t) {
			self::url(get_day_link((int) gmdate('Y', $t), (int) gmdate('m', $t), (int) gmdate('d', $t)));
			self::url(get_month_link((int) gmdate('Y', $t), (int) gmdate('m', $t)), 3);
			self::url(get_year_link((int) gmdate('Y', $t)), 3);
		}
		if ('product' === $post->post_type && function_exists('wc_get_page_permalink')) {
			self::url(wc_get_page_permalink('shop'), 3);
		}
		if ($post->post_parent) {
			self::url((string) get_permalink($post->post_parent));
		}
	}

	/** @return list<string> Post types whose change purges everything. */
	public static function globalTypes(): array {
		$types = [
			'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'wp_block', // Site Editor, synced patterns
			'elementor_library', 'elementor_snippet', 'elementor_font', 'elementor_icons', 'elementor-hf',
			'bricks_template', 'ct_template', 'fl-builder-template', 'breakdance_template', 'breakdance_header', 'breakdance_footer', 'breakdance_block',
			'et_pb_layout', 'et_header_layout', 'et_footer_layout', 'et_body_layout', 'et_template', 'et_theme_options', 'brizy-layout', 'brizy-global-block',
			'jet-theme-core', 'jet-popup', 'jet-engine', 'jet-smart-filters', 'jet-woo-builder',
			'kadence_header', 'kadence_navigation', 'kadence_form', 'spectra-popup', // Kadence headers, menus and forms, Spectra popups
			'wpcf7_contact_form', 'wpforms', // Forms are embedded in pages and widgets.
			'wp_font_family', 'wp_font_face', // Font Library: Beaver Builder deletes all its layout CSS on these saves.
		];
		return (array) apply_filters('cacheoosh_purge_all_post_types', $types);
	}

	/** Queue a URL, plus its pagination pages 2..$pages. */
	public static function url(string $url, int $pages = 1): void {
		if ('' === $url) {
			return;
		}
		self::$urls[$url] = true;
		for ($i = 2; $i <= $pages; $i++) {
			self::$urls[user_trailingslashit(trailingslashit($url) . 'page/' . $i, 'paged')] = true; // As the permalinks end, or purgeUrl() finds nothing.
		}
		self::hook();
	}

	public static function all(): void {
		self::$all = true;
		self::hook();
	}

	private static function hook(): void {
		if (!self::$hooked) {
			self::$hooked = true;
			add_action('shutdown', [self::class, 'flush'], 0);
		}
	}

	public static function flush(): void {
		if (!\MyHost\Cacheoosh\Settings::get('enabled')) {
			self::reset();
			return;
		}
		if (self::$all) {
			FileStore::purgeAll();
			update_option('cacheoosh_last_purge', time(), false); // Shown on the dashboard.
			if (self::$delayRewarm) {
				wp_clear_scheduled_hook(self::REWARM_HOOK);
				wp_schedule_single_event(time() + wp_rand(0, HOUR_IN_SECONDS), self::REWARM_HOOK);
			} else {
				Preload::restart(Preload::defaultUrls());
			}
		} elseif (self::$urls || self::$posts || self::$terms || self::$tags) {
			if (self::$posts || self::$terms || self::$tags) {
				FileStore::mark(FileStore::root() . '/.purged-content'); // Renders in flight may show this content untagged (Store::purgedSince).
			}
			$urls = array_values(array_unique(array_merge(array_keys(self::$urls), Index::takeUrls(array_keys(self::$posts), array_keys(self::$terms)), self::listUrls(true))));
			// Re-warm what was cached plus the changed posts (new ones too), not guessed pages that may not exist.
			$warm = array_flip(array_filter(array_map(static fn($id) => (string) get_permalink($id), array_keys(self::$posts))));
			foreach ($urls as $u) {
				if (self::purgeUrl($u) > 0) {
					$warm[$u] = true;
				}
			}
			Preload::enqueue(array_keys($warm));
		}
		self::reset();
	}

	/** @return list<string> URLs that flush() would purge now (heuristic set plus Index-tagged pages). */
	public static function pending(): array {
		if (!self::$posts && !self::$terms && !self::$tags) {
			return array_keys(self::$urls);
		}
		return array_values(array_unique(array_merge(array_keys(self::$urls), Index::peekUrls(array_keys(self::$posts), array_keys(self::$terms)), self::listUrls(false))));
	}

	/** @return list<string> Pages showing the post or comment lists that changed. */
	private static function listUrls(bool $take): array {
		// A latest-posts or comments widget in a sidebar tags every page: purging them all on each publish empties the cache.
		// Over the cap only the most visited are purged per kind; the rest refresh when they expire. Pages kept until
		// purged (lifetime 0) never expire, so then all of them go.
		$cap = \MyHost\Cacheoosh\Settings::get('ttl_days') ? (int) apply_filters('cacheoosh_list_purge_cap', self::LIST_PURGE_CAP) : 0;
		$urls = [];
		foreach (self::$tags as $kind => $objects) {
			$urls = array_merge($urls, Index::listUrls((string) $kind, array_keys($objects), max(0, $cap), $take));
		}
		return $urls;
	}

	public static function pendingAll(): bool {
		return self::$all;
	}

	public static function reset(): void {
		self::$urls = self::$posts = self::$terms = self::$tags = [];
		self::$all = self::$delayRewarm = false;
	}

	/** True for a URL on one of the site's hosts (home or siteurl), any case, with no port or the site's own. */
	public static function isOwnUrl(string $url): bool {
		$host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
		$port = wp_parse_url($url, PHP_URL_PORT);
		return '' !== $host && in_array(null === $port ? $host : $host . ':' . $port, \MyHost\Cacheoosh\Plugin::runtimeConfig()['host_forms'], true);
	}

	public static function purgeUrl(string $url): int {
		$host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
		$home = \MyHost\Cacheoosh\Plugin::homePath();
		$path = (string) wp_parse_url($url, PHP_URL_PATH) ?: '/';
		$slash = str_ends_with((string) get_option('permalink_structure'), '/');
		// Either form names the same folder: an address typed without its last slash still purges.
		$path = rawurldecode($path) . '/' === $home ? $home : PathNormalizer::normalize($path, $slash, $home) ?? PathNormalizer::normalize($path, !$slash, $home);
		if ('' === $host || null === $path) {
			return 0;
		}
		return FileStore::purgeDir(FileStore::pages() . '/' . $host . $path);
	}
}
