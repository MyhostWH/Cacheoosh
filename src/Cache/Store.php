<?php
declare(strict_types=1);

namespace MyHost\Cacheoosh\Cache;

/**
 * Response-side decision, run in the drop-in's output-buffer callback with WordPress loaded.
 */
final class Store {

	/**
	 * Tokens known not to be verified for logged-out visitors, so they cannot go stale in a
	 * long-lived copy: WooCommerce cart fragments, Elementor Pro's frontend config (its form
	 * submit handler checks no nonce). Extend with the cacheoosh_safe_nonce_patterns filter.
	 */
	public const SAFE_NONCES = [
		'~"fragments_nonce"\s*:\s*"[a-f0-9]{10}"~',
		'~(ElementorProFrontendConfig\s*=\s*\{"ajaxurl":"[^"]*",)"nonce":"[a-f0-9]{10}"~',
	];

	/** Starts the comment at the end of every saved copy; the visitor who made it gets the page without it. */
	public const STAMP = '<!-- Cacheoosh: stored';

	/**
	 * True when an output-buffer callback got the whole page, on its way to the visitor. Early flushes mean partial output.
	 * CLEAN: another plugin took the page out (ob_get_clean) and prints its own version, so this one must not be saved.
	 */
	public static function whole(int $phase): bool {
		return ($phase & PHP_OUTPUT_HANDLER_START) && ($phase & PHP_OUTPUT_HANDLER_FINAL) && !($phase & PHP_OUTPUT_HANDLER_CLEAN);
	}

	/** Output-buffer callback registered by advanced-cache.php. */
	public static function capture(string $html, int $phase): string {
		$d = $GLOBALS['cacheoosh_decision'] ?? null;
		$cfg = $GLOBALS['cacheoosh_cfg'] ?? null;
		if (!$d instanceof Decision || !is_array($cfg)) {
			return $html;
		}
		if (!self::whole($phase)) {
			Runtime::rendered(false);
			return $html;
		}
		$reason = self::reason($html, $cfg);
		if ('' === $reason) {
			$reason = self::variantCap($d);
		}
		$start = Runtime::renderStart((float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- a number set by PHP.
		if ('' === $reason && self::purgedSince($d, $start)) {
			$reason = 'purged-during-render'; // This render read the content before an edit purged it.
		}
		if ('' === $reason && Runtime::passedSince(array_merge((array) ($cfg['purge_at'] ?? []), \MyHost\Cacheoosh\Plugin::purgeTimes()), (int) floor($start), time())) {
			$reason = 'purge-due'; // Started before a purge time: TURBO would serve this copy with no purge check.
		}
		if ('' === $reason) {
			$stamp = "\n" . self::STAMP . ' ' . gmdate('Y-m-d H:i:s') . ' UTC -->';
			// A page carrying a WordPress token that may be checked lives only as long as the token stays
			// valid: backdate it so the drop-in, .htaccess (via GC) and preload all see the short life.
			$short = isset($cfg['ttl_short']) && $cfg['ttl_short'] < $cfg['ttl'] && self::hasUnknownNonce($html, (array) apply_filters('cacheoosh_safe_nonce_patterns', self::SAFE_NONCES));
			$mtime = $short ? time() - ((int) $cfg['ttl'] - (int) $cfg['ttl_short']) : 0;
			if (!FileStore::storePage($d, $html . $stamp, $cfg['encodings'], $mtime, self::securityHeaders(headers_list()))) {
				$reason = 'write-failed';
			} elseif (self::purgedSince($d, $start)) {
				// A purge landed while the files were written: the copy must not outlive it.
				foreach (['', '.gz', '.br', '.h'] as $ext) {
					FileStore::fs()->delete($d->path() . $ext, false, 'f');
				}
				$reason = 'purged-during-render';
			} else {
				self::index($d, $mtime);
			}
		}
		Runtime::rendered(in_array($reason, ['', 'purged-during-render', 'purge-due'], true));
		if ($cfg['mobile'] && !headers_sent()) {
			header('Vary: User-Agent, Sec-CH-UA-Mobile', false); // Same variance as the cached copy, for shared caches.
		}
		if (!headers_sent() && $cfg['debug']) {
			header('X-Cacheoosh-Cache: ' . ('' === $reason ? 'MISS-SAVED' : 'LIVE-' . $reason));
		}
		return $html;
	}

	/** The security header lines (Runtime::SECURITY_HEADERS) of a response, for the page's sidecar. WordPress-free. */
	public static function securityHeaders(array $headers): string {
		return implode("\n", array_filter($headers, static fn($h) => !preg_match('~[\r\n]~', (string) $h) && in_array(strtolower(trim((string) strstr((string) $h, ':', true))), Runtime::SECURITY_HEADERS, true)));
	}

	/** True when a cookie name starts with one of $prefixes (compared the way PHP mangles "." and " "). WordPress-free. */
	public static function hasCookie(array $cookies, array $prefixes): bool {
		foreach (array_keys($cookies) as $name) {
			foreach ($prefixes as $p) {
				if ('' !== $p && str_starts_with((string) $name, strtr((string) $p, '. ', '__'))) {
					return true;
				}
			}
		}
		return false;
	}

	/** True when the page's folder, or the whole cache, was purged after $start. */
	public static function purgedSince(Decision $d, float $start): bool {
		clearstatcache();
		// .purged-content: any post, term or list purge, which may cover pages not tagged yet (still rendering).
		foreach ([$d->dir . '.purged', FileStore::root() . '/.purged', FileStore::root() . '/.purged-content'] as $marker) {
			$t = @filemtime($marker);
			if (false === $t || $t + 2 < (int) floor($start)) {
				continue;
			}
			$exact = (string) @file_get_contents($marker, false, null, 0, 32); // FileStore::mark.
			// Being written right now, or set by touch(): only the whole second is known.
			$known = preg_match('~^\d{10}\.\d{6}$~D', $exact) && abs((float) $exact - $t) < 2;
			if ($known ? (float) $exact >= $start : $t >= (int) floor($start)) {
				return true;
			}
		}
		return false;
	}

	/** Saved query variants (filters, sorts, allowlisted parameters) allowed per page: bots crawling combinations cannot fill the disk. */
	public const MAX_QUERY_VARIANTS = 50;

	/** 'query-cap' when this new query variant would exceed the per-page limit. Existing copies may always refresh. */
	public static function variantCap(Decision $d): string {
		if (!str_contains($d->file, '-q') || is_file($d->path()) || !is_dir($d->dir)) {
			return '';
		}
		$n = count(preg_grep('~^index.*-q[a-f0-9]+(-[^.]+)?\.html$~', scandir($d->dir) ?: []) ?: []); // Not glob: paths may hold [ or *.
		return $n >= self::MAX_QUERY_VARIANTS ? 'query-cap' : '';
	}

	/** True when $get holds a parameter the drop-in ignores for the cache key (utm_*, fbclid, …). WordPress-free. */
	public static function hasStrippedParams(array $get, array $strip): bool {
		foreach (array_keys($get) as $key) {
			if (Runtime::matches((string) $key, $strip)) {
				return true;
			}
		}
		return false;
	}

	/** The page URL to index: validated host without a port (the drop-in strips it too), so preload never follows a visitor's port. */
	public static function indexUrl(string $path): string {
		$host = rtrim(strtolower((string) preg_replace('~:\d+$~', '', sanitize_text_field(wp_unslash((string) ($_SERVER['HTTP_HOST'] ?? ''))))), '.'); // Same order as Runtime::decide.
		// The site's scheme, not is_ssl(): behind a TLS proxy is_ssl() is false and preload would skip every URL.
		return (str_starts_with((string) get_option('home'), 'https://') ? 'https' : 'http') . '://' . $host . $path;
	}

	/**
	 * The request header ('cookie' for a cookie) whose value the page holds raw, markup characters included.
	 * Escaped copies cannot run and do not count; short values match by chance. WordPress-free.
	 */
	public static function reflected(string $html, array $server, array $cookies): string {
		$values = array_map(static fn($v) => ['cookie', $v], array_values($cookies));
		foreach ($server as $k => $v) {
			if (str_starts_with((string) $k, 'HTTP_')) {
				$values[] = [strtolower(strtr(substr((string) $k, 5), '_', '-')), $v];
			}
		}
		foreach ($values as [$name, $v]) {
			if (is_string($v) && strlen($v) >= 8 && false !== strpbrk($v, '<>"\'`') && str_contains($html, $v)) {
				return $name;
			}
		}
		return '';
	}

	/** True when the HTML holds a WordPress nonce (10 hex chars) not on the safe list. WordPress-free. */
	public static function hasUnknownNonce(string $html, array $safe = self::SAFE_NONCES): bool {
		foreach ($safe as $re) {
			$html = preg_replace($re, '$1', $html);
			if (null === $html) {
				return true; // Regex failed (limits): assume a token, so the page gets the short life.
			}
		}
		// Bounded name parts: an unbounded [\w-]* around "nonce" backtracks quadratically on a long word (a comment).
		$found = preg_match(
			'~nonce[\w-]{0,64}["\']?\s*[:=]\s*["\']?[a-f0-9]{10}(?![\w-])'
			. '|name\s*=\s*["\']?[\w-]{0,64}nonce[\w-]{0,64}["\']?[^>]*value\s*=\s*["\']?[a-f0-9]{10}(?![\w-])'
			. '|value\s*=\s*["\']?[a-f0-9]{10}["\']?[^>]*name\s*=\s*["\']?[\w-]{0,64}nonce'
			. '|nonce=[a-f0-9]{10}\b~i',
			$html
		);
		return 0 !== $found; // false (regex failed) counts as a token, never as none.
	}

	/** Tag the stored page with the posts and terms it shows. Never breaks the response. */
	private static function index(Decision $d, int $mtime = 0): void {
		try {
			[$posts, $terms, $tags] = Index::collected();
			$path = (string) strtok(esc_url_raw(wp_unslash((string) ($_SERVER['REQUEST_URI'] ?? '/'))), '?');
			$visit = !isset($_SERVER['HTTP_X_CACHEOOSH_REFRESH']); // Preload saves are not visits.
			Index::record($d, self::indexUrl($path), $posts, $terms, $visit, $mtime, $tags);
		} catch (\Throwable $e) {
			// The page is stored; it just purges by the heuristic set only.
		}
	}

	/**
	 * True when $path is not the page's own address $canonical: other letter case, other folders, a page number
	 * past $pages, page or part 1 again, a comment page past $comments. WordPress answers all of these with the same page.
	 */
	public static function isAlias(string $path, string $canonical, int $pages, int $comments): bool {
		$want = rtrim(rawurldecode((string) wp_parse_url($canonical, PHP_URL_PATH)), '/');
		$got = rtrim(rawurldecode($path), '/');
		if ($got === $want) {
			return false;
		}
		if (!str_starts_with($got, $want . '/') || !preg_match('~^/(?:page/([1-9]\d{0,5})|([1-9]\d{0,5})|comment-page-([1-9]\d{0,5})|embed)$~D', substr($got, strlen($want)), $m)) {
			return true;
		}
		$n = (int) ($m[1] ?? 0) ?: (int) ($m[2] ?? 0);
		return ('' !== ($m[1] ?? '') && ($n < 2 || $n > $pages)) // page/N
			|| ('' === ($m[1] ?? '') && '' !== ($m[2] ?? '') && ($n < 2 || $n > $pages)) // Part N of a split post: plugins may keep WordPress from refusing parts past the end.
			|| ((int) ($m[3] ?? 0) > $comments);
	}

	/**
	 * True when $path is page or part N (N >= 2) of a single page and the saved copy of the page before it does not link to it.
	 * Real pagination is linked from page to page; a number made up by a visitor is not, so it is never saved.
	 */
	private static function unlinked(string $path, string $canonical, array $hosts): bool {
		$want = rtrim(rawurldecode((string) wp_parse_url($canonical, PHP_URL_PATH)), '/');
		$got = rtrim(rawurldecode($path), '/');
		$suffix = substr($got, strlen($want));
		if (!preg_match('~^/(page/)?([1-9]\d{0,5})$~D', $suffix, $m)) {
			return false;
		}
		$d = $GLOBALS['cacheoosh_decision'] ?? null;
		if (!$d instanceof Decision) {
			return true;
		}
		$base = substr($d->dir, 0, strlen($d->dir) - strlen($suffix) - 1); // The folder of the page itself, without its slash.
		$prev = $base . ('2' === $m[2] ? '' : '/' . $m[1] . ((int) $m[2] - 1)) . '/';
		foreach (array_unique([$d->file, 'index.html']) as $file) { // The same variant (phone, query), else the plain copy.
			$html = @file_get_contents($prev . $file);
			if (is_string($html)) {
				return !self::linksTo($html, $got, $hosts);
			}
		}
		return true;
	}

	/** True when $html has a link (href) to the path $target (decoded) on one of $hosts, or with no host. */
	public static function linksTo(string $html, string $target, array $hosts): bool {
		$target = rtrim($target, '/');
		if (!preg_match_all('~\shref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\']+))~i', $html, $all, PREG_SET_ORDER)) {
			return false;
		}
		foreach ($all as $x) {
			$u = wp_parse_url(html_entity_decode(($x[1] ?? '') . ($x[2] ?? '') . ($x[3] ?? ''), ENT_QUOTES | ENT_HTML5));
			if (!is_array($u) || (isset($u['scheme']) && !isset($u['host']))) {
				continue;
			}
			if (isset($u['host']) && !in_array(rtrim(strtolower($u['host']), '.'), $hosts, true)) {
				continue;
			}
			if (rtrim(rawurldecode((string) ($u['path'] ?? '')), '/') === $target) {
				return true;
			}
		}
		return false;
	}

	/** The address of the page WordPress is showing, or '' for kinds with no single one (dates, search). Filter: cacheoosh_canonical_url. */
	private static function canonical(): string {
		$url = '';
		if (is_singular() || (is_home() && !is_front_page())) {
			$url = get_permalink(get_queried_object_id()); // A static front page gives the home address.
		} elseif (is_front_page()) {
			$url = home_url('/');
		} elseif (is_category() || is_tag() || is_tax()) {
			$url = get_term_link(get_queried_object());
		} elseif (is_author()) {
			$url = get_author_posts_url(get_queried_object_id());
		} elseif (is_post_type_archive() && is_string(get_query_var('post_type'))) {
			$url = get_post_type_archive_link(get_query_var('post_type'));
		}
		return (string) apply_filters('cacheoosh_canonical_url', is_string($url) ? $url : '');
	}

	/** @return string '' to store, else the bypass reason. */
	public static function reason(string $html, array $cfg): string {
		if (200 !== http_response_code()) {
			return 'status';
		}
		if (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE && !\MyHost\Cacheoosh\Integrations\CookieBannerPro::owns()) {
			return 'donotcachepage';
		}
		if (function_exists('is_user_logged_in') && is_user_logged_in()) {
			return 'logged-in';
		}
		if (did_action('wp')) {
			if (is_admin() || is_search() || is_preview() || is_feed() || is_404() || is_customize_preview() || is_trackback() || is_robots()) {
				return 'page-type';
			}
			if (is_singular() && post_password_required()) {
				return 'password';
			}
			if (function_exists('is_cart') && (is_cart() || is_checkout() || is_account_page())) {
				return 'woocommerce';
			}
			$canonical = self::canonical();
			$q = $GLOBALS['wp_query'] ?? null;
			$d = $GLOBALS['cacheoosh_decision'] ?? null;
			$path = $d instanceof Decision ? $d->uri : ''; // The path the page is saved under, checked by PathNormalizer.
			// Single pages: WordPress cannot count the pages of a builder's list there, so the page before must link to it (unlinked()).
			if ('' !== $canonical && self::isAlias($path, $canonical, is_singular() ? PHP_INT_MAX : max(1, (int) ($q->max_num_pages ?? 1)), max(1, (int) ($q->max_num_comment_pages ?? 1)))) {
				return 'alias'; // Each such address would be one more copy: visitors could fill the disk with them.
			}
			if ('' !== $canonical && is_singular() && self::unlinked($path, $canonical, (array) ($cfg['hosts'] ?? []))) {
				return 'unlinked';
			}
		} else {
			return 'no-query';
		}
		if (self::hasCookie($_COOKIE, (array) ($cfg['store_skip_cookies'] ?? []))) {
			return 'shopper'; // May show this visitor's cart, notices or cart prices: serve cached pages to them, never save theirs.
		}
		foreach (headers_list() as $h) {
			[$name, $value] = array_map('trim', explode(':', $h, 2) + [1 => '']);
			$name = strtolower($name);
			if ('content-type' === $name && !str_starts_with(strtolower($value), 'text/html')) {
				return 'content-type';
			}
			if ('cache-control' === $name && preg_match('~no-store|no-cache|private~i', $value)) {
				return 'cache-control';
			}
			if ('set-cookie' === $name) {
				$cookie = strtok($value, '=');
				if (!in_array($cookie, $cfg['harmless_cookies'], true)) {
					return 'set-cookie:' . preg_replace('~[^A-Za-z0-9_\-]~', '', (string) $cookie);
				}
			}
		}
		if (strlen($html) < 255 || false === stripos($html, '</html>')) {
			return 'not-html';
		}
		$echoed = self::reflected($html, wp_unslash($_SERVER), wp_unslash($_COOKIE)); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared with the page; never stored or printed.
		if ('' !== $echoed) {
			return 'reflected:' . $echoed; // The theme printed this visitor's header raw: the shared copy would hand it to everyone.
		}
		if (self::hasStrippedParams($_GET, (array) ($cfg['strip_query'] ?? []))) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reads the query only to decide caching; changes nothing.
			return 'tracking'; // Rendered with ?utm_… in $_GET, which themes may echo: never the shared copy.
		}
		// The drop-in keys a page on the host minus port and trailing dot: only the exact form may make the shared copy (themes may print HTTP_HOST).
		$host = strtolower(sanitize_text_field(wp_unslash((string) ($_SERVER['HTTP_HOST'] ?? ''))));
		if (!in_array($host, (array) ($cfg['host_forms'] ?? $cfg['hosts'] ?? []), true)) {
			return 'host-form';
		}
		if (\MyHost\Cacheoosh\Plugin::configStale()) {
			return 'config-stale'; // The drop-in decided with an old cookie policy; the next admin load or cron syncs it.
		}
		$disk = get_option('cacheoosh_disk_report');
		if (is_array($disk) && !empty($disk['full'])) {
			return 'disk-full'; // Over the file or size cap even after GC: store nothing until the next pass frees room.
		}
		return (string) apply_filters('cacheoosh_store_bypass', '');
	}
}
