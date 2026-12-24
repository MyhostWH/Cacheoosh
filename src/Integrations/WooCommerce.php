<?php
declare(strict_types=1);

namespace MyHost\Cacheoosh\Integrations;

use MyHost\Cacheoosh\Cache\Purger;

/**
 * WooCommerce purge rules. Cart, checkout, account, add-to-cart, wc-ajax and the cart cookies
 * already bypass in Runtime/Store; this class decides which product changes purge.
 *
 * Orders write stock with SQL and then save the product with no changed props, so a save is
 * classified by what changed: content (price, title, sale dates…) always purges, stock
 * quantity only when the shop shows the amount, and stock status flips always (Purger hook).
 */
final class WooCommerce {

	/** Query parameters of WooCommerce's own filter widgets and blocks. */
	/** Set once a guest adds to cart. With woo_cart_cache they skip saving only: the cart comes from WooCommerce's cart fragments. */
	public const CART_COOKIES = ['woocommerce_items_in_cart', 'woocommerce_cart_hash', 'wp_woocommerce_session_'];

	public const FILTER_PARAMS = ['filter_*', 'query_type_*', 'min_price', 'max_price', 'rating_filter'];

	public const SALE_HOOK = 'cacheoosh_sale_boundary';
	private const STOCK_PROPS = ['stock_quantity', 'stock_status', 'total_sales', 'date_modified', 'low_stock_amount', 'backorders'];
	private const PRICE_META = ['_price', '_regular_price', '_sale_price', '_sale_price_dates_from', '_sale_price_dates_to'];

	/** @var array<int,true> */
	private static array $content = [];
	/** @var array<int,true> */
	private static array $stock = [];
	/** @var array<int,true> */
	private static array $seen = [];

	public static function active(): bool {
		return class_exists('WooCommerce');
	}

	public static function register(): void {
		if (!self::active()) {
			return;
		}
		add_action('woocommerce_before_product_object_save', [self::class, 'beforeSave']);
		add_action('woocommerce_update_product', [self::class, 'onUpdate']);
		add_action('woocommerce_update_product_variation', [self::class, 'onUpdate']);
		add_action('woocommerce_product_set_stock', [self::class, 'onStock']);
		add_action('woocommerce_variation_set_stock', [self::class, 'onStock']);
		add_action('updated_post_meta', [self::class, 'onMeta'], 10, 3);
		add_action('added_post_meta', [self::class, 'onMeta'], 10, 3);
		add_action('deleted_post_meta', [self::class, 'onMeta'], 10, 3);
		add_action(self::SALE_HOOK, [self::class, 'onSaleBoundary']);
		add_action('shutdown', [self::class, 'resolve'], -1); // Before Purger::flush (priority 0).
		add_filter('cacheoosh_store_bypass', [self::class, 'storeBypass']);
		add_action('wp_footer', [self::class, 'printCartScript'], 99); // After footer scripts: WooCommerce's own fragments script is known by then.
		// Switching to plain geolocation: pages cached before must not be served to other countries.
		add_action('update_option_woocommerce_default_customer_address', [Purger::class, 'all']);
		add_action('add_option_woocommerce_default_customer_address', [Purger::class, 'all']);
	}

	public static function printCartScript(): void {
		if (\MyHost\Cacheoosh\Settings::get('woo_cart_cache') && !is_admin()) {
			echo self::cartScript(); // phpcs:ignore WordPress.Security.EscapeOutput -- Static script; the URL is JSON-encoded.
		}
	}

	/**
	 * Cached pages are rendered without a cart. For shoppers only (cart cookie set), on pages where
	 * WooCommerce's own fragments script is not loaded, fetch the cart fragments once per cart change
	 * (kept in sessionStorage by cart hash) and swap them in. No cookie: nothing runs, no request.
	 */
	public static function cartScript(): string {
		$url = wp_json_encode(esc_url_raw(\WC_AJAX::get_endpoint('get_refreshed_fragments')));
		return wp_get_inline_script_tag('(function(){'
			. 'var c=document.cookie,m=c.match(/(?:^|; )woocommerce_items_in_cart=([^;]*)/);'
			. 'if(!m||!(+m[1]>0)||window.wc_cart_fragments_params)return;'
			. 'var h=(c.match(/(?:^|; )woocommerce_cart_hash=([^;]*)/)||[])[1]||"",k="cacheoosh_wc_fragments",s;'
			. 'function put(f){for(var q in f){try{document.querySelectorAll(q).forEach(function(e){e.outerHTML=f[q];});}catch(x){}}'
			. 'if(window.jQuery)jQuery(document.body).trigger("wc_fragments_loaded");}'
			. 'try{s=JSON.parse(sessionStorage.getItem(k)||"null");}catch(x){}'
			. 'if(h&&s&&s.h===h){put(s.f);return;}'
			. 'fetch(' . $url . ',{method:"POST",credentials:"same-origin"}).then(function(r){return r.json();}).then(function(d){'
			. 'if(!d||!d.fragments)return;put(d.fragments);'
			. 'try{sessionStorage.setItem(k,JSON.stringify({h:d.cart_hash||h,f:d.fragments}));}catch(x){}'
			. '}).catch(function(){});})();', ['id' => 'cacheoosh-cart', 'data-no-delay' => true]);
	}

	/** @param \WC_Product $product */
	public static function beforeSave($product): void {
		$id = (int) $product->get_id();
		if (!$id) {
			return; // New products purge through the publish transition.
		}
		self::$seen[$id] = true;
		$changed = array_keys($product->get_changes());
		if (array_diff($changed, self::STOCK_PROPS)) {
			self::$content[$id] = true;
		} elseif (array_intersect($changed, ['stock_quantity', 'low_stock_amount', 'backorders'])) { // All change the stock text on the product page.
			self::$stock[$id] = true;
		}
	}

	public static function onUpdate(mixed $id): void {
		$id = (int) $id;
		if ($id && !isset(self::$seen[$id])) {
			self::$content[$id] = true; // Saved without the product object: assume content changed.
		}
	}

	/** @param \WC_Product $product */
	public static function onStock($product): void {
		self::$stock[(int) $product->get_id()] = true;
	}

	public static function onMeta(mixed $metaId, mixed $postId, mixed $key): void {
		if (in_array($key, self::PRICE_META, true) && in_array(get_post_type((int) $postId), ['product', 'product_variation'], true)) {
			self::$content[(int) $postId] = true; // Imports and direct meta writes.
		}
	}

	public static function onSaleBoundary(mixed $id): void {
		self::purgeProduct((int) $id);
	}

	/** Filtered and sorted shop pages are saved only with real values, so junk URLs never create files. */
	public static function storeBypass(mixed $reason): string {
		if ('' !== $reason) {
			return (string) $reason;
		}
		if (self::geoBlocksStore()) {
			return 'woo-geolocation-mode';
		}
		if (function_exists('WC') && WC()->customer && WC()->countries) {
			$geo = self::geoReason((string) get_option('woocommerce_default_customer_address'), (string) (WC()->customer->get_taxable_address()[0] ?? ''), (string) WC()->countries->get_base_country());
			if ('' !== $geo) {
				return $geo;
			}
		}
		if (!$_GET) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reads the query only to decide caching; changes nothing.
			return '';
		}
		// Only the parameters the Woo switches added: a site's own include_query keys stay its business.
		$s = \MyHost\Cacheoosh\Settings::all();
		$q = array_filter(wp_unslash($_GET), static fn($k) => (('orderby' === $k) && ($s['woo_sorting'] || $s['woo_filters'])) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reads the query only to decide caching; changes nothing.
			|| ($s['woo_filters'] && \MyHost\Cacheoosh\Cache\Runtime::matches((string) $k, self::FILTER_PARAMS)), ARRAY_FILTER_USE_KEY);
		global $wp_query;
		$listing = function_exists('is_shop') && (is_shop() || is_product_taxonomy());
		return self::filterReason($q, $listing, $wp_query instanceof \WP_Query ? (int) $wp_query->found_posts : 0);
	}

	/**
	 * Geolocated prices (and taxes) depend on the visitor's IP or spoofable headers: the shared copy
	 * may only hold what a visitor from the store's own country sees.
	 */
	public static function geoReason(string $mode, string $visitorCountry, string $baseCountry): string {
		return str_starts_with($mode, 'geolocation') && '' !== $visitorCountry && $visitorCountry !== $baseCountry ? 'woo-geolocation' : '';
	}

	/** '' when the shop parameters in $q are all real values, else why the page must not be saved. */
	public static function filterReason(array $q, bool $listing, int $found): string {
		$filters = [];
		$types = [];
		$sort = null;
		foreach ($q as $key => $value) {
			$key = (string) $key;
			if ('orderby' === $key) {
				$sort = $value;
			} elseif (str_starts_with($key, 'query_type_')) {
				$types[substr($key, 11)] = $value;
			} elseif (str_starts_with($key, 'filter_') || in_array($key, ['min_price', 'max_price', 'rating_filter'], true)) {
				$filters[$key] = $value;
			}
		}
		if (null === $sort && !$filters && !$types) {
			return '';
		}
		if (!$listing) {
			return 'filter-page';
		}
		foreach (array_merge($filters, $types, null === $sort ? [] : [$sort]) as $value) {
			if (!is_string($value) || '' === $value) {
				return 'filter-invalid';
			}
		}
		$sorts = array_keys((array) apply_filters('woocommerce_catalog_orderby', ['menu_order' => '', 'popularity' => '', 'rating' => '', 'date' => '', 'price' => '', 'price-desc' => ''])); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- another plugin's hook.
		if (null !== $sort && !in_array($sort, $sorts, true)) {
			return 'filter-invalid';
		}
		foreach ($types as $attr => $type) {
			if (!isset($filters['filter_' . $attr]) || !in_array($type, ['and', 'or'], true)) {
				return 'filter-invalid';
			}
		}
		foreach ($filters as $key => $value) {
			$ok = match (true) {
				'min_price' === $key, 'max_price' === $key => ctype_digit($value) && strlen($value) <= 7,
				'rating_filter' === $key => (bool) preg_match('~^[1-5](,[1-5])*$~', $value),
				'filter_stock_status' === $key => !array_diff(explode(',', $value), array_keys(wc_get_product_stock_status_options())),
				default => self::realTerms(substr($key, 7), $value),
			};
			if (!$ok) {
				return 'filter-invalid';
			}
		}
		if (isset($filters['min_price'], $filters['max_price']) && (int) $filters['min_price'] > (int) $filters['max_price']) {
			return 'filter-invalid';
		}
		// A price range is one filter. Deeper combinations are what crawlers explode; serve them live.
		$depth = count(array_diff_key($filters, ['max_price' => 1])) + (isset($filters['max_price']) && !isset($filters['min_price']) ? 1 : 0);
		if ($depth > 2) {
			return 'filter-depth';
		}
		return $found > 0 ? '' : 'filter-empty';
	}

	/** Every comma-separated slug in $value is a term of the attribute $attr. */
	private static function realTerms(string $attr, string $value): bool {
		$tax = wc_attribute_taxonomy_name($attr);
		if (!taxonomy_exists($tax)) {
			return false;
		}
		$slugs = explode(',', $value);
		if (count($slugs) > 20) {
			return false; // No real filter picks that many terms; each one is a query.
		}
		foreach ($slugs as $slug) {
			if (!term_exists(sanitize_title($slug), $tax)) {
				return false;
			}
		}
		return true;
	}

	public static function resolve(): void {
		foreach (array_keys(self::$content) as $id) {
			self::purgeProduct($id);
		}
		// Stock amount only (order or admin edit): the product page shows it ("3 in stock", "Only 2 left",
		// stock-based buttons); lists don't. Status flips purge the full set through the Purger's own hooks.
		foreach (array_keys(array_diff_key(self::$stock, self::$content)) as $id) {
			$post = get_post($id);
			$post = $post && 'product_variation' === $post->post_type && $post->post_parent ? get_post($post->post_parent) : $post;
			if ($post && 'publish' === $post->post_status) {
				Purger::url((string) get_permalink($post));
			}
		}
		foreach (array_keys(self::$content) as $id) {
			self::scheduleSale($id);
		}
		self::reset();
	}

	public static function reset(): void {
		self::$content = self::$stock = self::$seen = [];
	}


	/** "Geolocate (with page caching support)" appends ?v= to every URL, which bypasses the cache. */
	public static function geoBreaksCache(): bool {
		return 'geolocation_ajax' === get_option('woocommerce_default_customer_address');
	}

	/**
	 * Plain "Geolocate" renders prices for the visitor's country on the server: the drop-in would
	 * serve one country's copy to all (WooCommerce calls it incompatible with page caching). Nothing is stored.
	 */
	public static function geoBlocksStore(): bool {
		return self::active() && 'geolocation' === get_option('woocommerce_default_customer_address');
	}

	private static function purgeProduct(int $id): void {
		$post = get_post($id);
		if ($post && 'product_variation' === $post->post_type && $post->post_parent) {
			$post = get_post($post->post_parent);
		}
		if ($post) {
			Purger::post($post);
		}
	}

	/** Sale prices show by date at render time: purge when a scheduled sale starts or ends. */
	private static function scheduleSale(int $id): void {
		$product = function_exists('wc_get_product') ? wc_get_product($id) : null;
		if (!$product) {
			return;
		}
		// Separate args per boundary: WordPress drops a second same-args event less than 10 minutes away.
		foreach ([[[$id], $product->get_date_on_sale_from('edit')], [[$id, 'end'], $product->get_date_on_sale_to('edit')]] as [$args, $date]) {
			$at = $date && $date->getTimestamp() > time() ? $date->getTimestamp() + 60 : false;
			if (wp_next_scheduled(self::SALE_HOOK, $args) === $at) {
				continue; // Unchanged: no cron write (big imports).
			}
			wp_clear_scheduled_hook(self::SALE_HOOK, $args);
			if (false !== $at) {
				wp_schedule_single_event($at, self::SALE_HOOK, $args);
			}
		}
	}
}
