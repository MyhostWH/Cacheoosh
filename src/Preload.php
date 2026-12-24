<?php
declare(strict_types=1);

namespace MyHost\Cacheoosh;

use MyHost\Cacheoosh\Cache\FileStore;
use MyHost\Cacheoosh\Cache\Runtime;

/**
 * Warms the pages visitors actually use: the home page, the pages it links to, and pages the
 * Index saw visited (most visited first). Popular pages are re-rendered shortly before they
 * expire. One fetch at a time, up to the "pages per minute" setting per cron tick, so preload
 * uses at most 2 PHP workers: the runner and the page it renders.
 */
final class Preload {

	public const QUEUE = 'cacheoosh_preload_queue';
	public const HOOK = 'cacheoosh_preload';
	private const MAX_QUEUE = 500;
	private const REFRESH_WINDOW = 4500; // Hourly GC + 15 min: popular pages refresh before they expire.
	private const LINKS = 50;
	private const LOCK = 'cacheoosh_preload_lock';
	private const STRIKES = 'cacheoosh_preload_strikes';
	public const BLOCKED = 'cacheoosh_preload_blocked'; // Cloudflare refused the last run: the address to allow there ('' unknown).
	private const DONE = 'cacheoosh_preload_done'; // Pages warmed today, for the dashboard.
	private const MOBILE_TOP = 20; // With the mobile cache on, also warm the phone copy of this many top pages.

	/** @param list<string> $urls */
	/** After a purge of everything: the old queue only names pages that are gone now. */
	public static function restart(array $urls): void {
		delete_option(self::QUEUE);
		self::enqueue($urls);
	}

	public static function enqueue(array $urls, bool $front = false): void {
		if (!Settings::get('enabled') || !Settings::get('preload') || !$urls) {
			return;
		}
		$queue = (array) get_option(self::QUEUE, []);
		$queue = array_values(array_unique($front ? array_merge($urls, $queue) : array_merge($queue, $urls)));
		update_option(self::QUEUE, array_slice($queue, 0, self::MAX_QUEUE), false);
		if (!wp_next_scheduled(self::HOOK)) {
			wp_schedule_single_event(time() + 30, self::HOOK);
		}
	}

	/**
	 * What to warm after a purge or "Preload now": home, its links, then (whole-site mode) newest
	 * content. Visit counts are not used: TURBO hits never reach PHP, so they are not counted.
	 * Never more than 80% of the file cap.
	 * @return list<string>
	 */
	public static function defaultUrls(): array {
		if (!Settings::get('enabled') || !Settings::get('preload')) {
			return []; // enqueue() would drop them anyway: skip the queries.
		}
		$home = home_url('/');
		$urls = array_merge([$home], self::homeLinks($home));
		if ('site' === Settings::get('preload_mode')) {
			$ids = get_posts(['post_type' => array_values(get_post_types(['public' => true])), 'post_status' => 'publish', 'has_password' => false, 'numberposts' => self::MAX_QUEUE, 'orderby' => 'date', 'fields' => 'ids', 'no_found_rows' => true, 'suppress_filters' => true]); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- every language's pages, not only the current one.
			_prime_post_caches($ids, false, false); // One query, not one per get_permalink().
			$urls = array_merge($urls, array_filter(array_map('get_permalink', $ids)));
		}
		$cap = (int) floor(self::maxFiles() * 0.8 / (1 + count((array) Plugin::runtimeConfig()['encodings']))); // Each page is an .html plus its .gz/.br.
		return array_slice(array_values(array_unique(array_map('strval', $urls))), 0, min(self::MAX_QUEUE, $cap));
	}

	/** Links on the saved home page (no extra request); the main menu when it isn't saved yet. @return list<string> */
	private static function homeLinks(string $home): array {
		$cfg = Plugin::runtimeConfig();
		$d = (new Runtime($cfg))->decide(self::server($home), []);
		$html = '' === $d->reason ? (string) @file_get_contents($d->path()) : '';
		if ('' !== $html) {
			return self::linksIn($html, $home, (bool) $cfg['trailing_slash']);
		}
		$locations = get_nav_menu_locations();
		$menuId = $locations ? reset($locations) : 0;
		$links = '';
		foreach ($menuId ? (wp_get_nav_menu_items($menuId) ?: []) : [] as $item) {
			$links .= '<a href="' . esc_attr((string) $item->url) . '">';
		}
		return self::linksIn($links, $home, (bool) $cfg['trailing_slash']);
	}

	/**
	 * Same-site page links in HTML, absolute, without fragments; skips admin, feeds, files,
	 * query strings and the home page itself. WordPress-free (unit-tested).
	 * @return list<string>
	 */
	public static function linksIn(string $html, string $home, bool $trailingSlash = true): array {
		$base = wp_parse_url($home);
		$origin = ($base['scheme'] ?? 'https') . '://' . ($base['host'] ?? '');
		preg_match_all('~<a\s[^>]*?href\s*=\s*["\']([^"\'#]*)~i', $html, $m);
		$out = [];
		foreach ($m[1] as $href) {
			$href = html_entity_decode(trim($href), ENT_QUOTES);
			if (str_starts_with($href, '/') && !str_starts_with($href, '//')) {
				$href = $origin . $href;
			}
			$p = wp_parse_url($href);
			if (!$p || strtolower($p['host'] ?? '') !== strtolower($base['host'] ?? '') || isset($p['query'])) {
				continue;
			}
			$path = $p['path'] ?? '/';
			if (in_array(trim($path, '/'), ['', trim($base['path'] ?? '', '/')], true) || preg_match('~^/(wp-admin|wp-json|wp-content|wp-includes|feed|cdn-cgi)(/|$)|\.[a-z0-9]{2,5}$|/feed/?$~i', $path)) {
				continue;
			}
			$path = $trailingSlash ? rtrim($path, '/') . '/' : rtrim($path, '/'); // As the site links canonically, or preload hits a redirect.
			$out[$origin . $path] = true;
		}
		return array_slice(array_keys($out), 0, self::LINKS);
	}

	/** Secret header value that makes the drop-in re-render a still-fresh page for preload. */
	public static function refreshKey(): string {
		$key = (string) get_option('cacheoosh_refresh_key', '');
		if (strlen($key) < 32) {
			$key = wp_generate_password(32, false, false);
			update_option('cacheoosh_refresh_key', $key, true);
		}
		return $key;
	}

	private static function server(string $url): array {
		$parts = wp_parse_url($url);
		return [
			'REQUEST_METHOD' => 'GET',
			'HTTP_HOST' => $parts['host'] ?? '',
			'REQUEST_URI' => ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : ''),
			'HTTPS' => 'https' === ($parts['scheme'] ?? '') ? 'on' : '',
		];
	}

	/**
	 * One tick of the queue. The result says what happened, for "Preload now" and WP-CLI; cron ignores it.
	 * @return array{state:string, warmed:int, unsaved:int, fresh:int, left:int, paused:string}
	 *   state: 'off', 'paused' (after an error), 'held' (by another plugin), 'full', 'busy' (another runner) or 'ran'.
	 */
	public static function run(): array {
		$result = static fn(string $state, array $more = []): array => $more + ['state' => $state, 'warmed' => 0, 'unsaved' => 0, 'fresh' => 0, 'left' => self::count(), 'paused' => (string) get_transient('cacheoosh_preload_pause')];
		if (!Settings::get('enabled') || !Settings::get('preload')) {
			delete_option(self::QUEUE); // Switched off: what was queued before must not keep fetching.
			return $result('off');
		}
		$held = (bool) apply_filters('cacheoosh_preload_paused', false); // Public API: another plugin pauses preload (e.g. while the site is closed).
		if ($held || get_transient('cacheoosh_preload_pause')) {
			wp_schedule_single_event(time() + 600, self::HOOK);
			return $result($held ? 'held' : 'paused');
		}
		if (self::nearCap()) {
			// Warming more pages would only push older ones out: retry after the next cleanup.
			wp_schedule_single_event(time() + HOUR_IN_SECONDS, self::HOOK);
			return $result('full');
		}
		// One runner at a time (cron, "Preload now", WP-CLI): keeps the 2-worker promise. Stale after 2 min.
		if (!add_option(self::LOCK, time(), '', false)) {
			if ((int) get_option(self::LOCK) > time() - 120) {
				wp_schedule_single_event(time() + 60, self::HOOK);
				return $result('busy');
			}
			update_option(self::LOCK, time(), false);
		}
		try {
			return $result('ran', self::work());
		} finally {
			delete_option(self::LOCK);
		}
	}

	/** "Preload now": try again even if an earlier failure paused it, and count failures afresh. */
	public static function unpause(): void {
		delete_transient('cacheoosh_preload_pause');
		delete_option(self::STRIKES);
	}

	/** What run() did, in words. @param array{state:string, warmed:int, unsaved:int, fresh:int, left:int, paused:string} $r */
	public static function summary(array $r): string {
		switch ($r['state']) {
			case 'off':
				return __('Preload is off. Turn it on in the Preload settings.', 'cacheoosh');
			case 'held':
				return __('Another plugin has paused preload.', 'cacheoosh');
			case 'paused':
				/* translators: %s: error message or HTTP status code */
				return sprintf(__('Preload is paused and retries by itself: %s.', 'cacheoosh'), $r['paused']);
			case 'full':
				return __('The cache is nearly full, so preload waits for the next cleanup instead of pushing out older pages.', 'cacheoosh');
			case 'busy':
				return __('Preload is already running. Its progress shows in the queue.', 'cacheoosh');
		}
		if ('' !== $r['paused']) {
			/* translators: %s: error message or HTTP status code */
			return sprintf(__('Preload stopped and retries by itself: %s.', 'cacheoosh'), $r['paused']);
		}
		if (0 === $r['warmed'] + $r['unsaved'] + $r['left']) {
			return __('Nothing to preload: every page in the list is already cached and fresh.', 'cacheoosh');
		}
		/* translators: 1: pages fetched now, 2: pages still waiting */
		$msg = sprintf(__('%1$d pages preloaded now, %2$d waiting.', 'cacheoosh'), $r['warmed'], $r['left']);
		if ($r['unsaved']) {
			/* translators: %d: pages that were fetched but not saved */
			$msg .= ' ' . sprintf(__('%d could not be cached: missing pages, errors, redirects or pages that are never cached.', 'cacheoosh'), $r['unsaved']);
		}
		if ($r['fresh']) {
			/* translators: %d: pages skipped because they are already cached */
			$msg .= ' ' . sprintf(__('%d already cached and fresh.', 'cacheoosh'), $r['fresh']);
		}
		if ($r['left']) {
			$msg .= ' ' . __('The rest continues in the background.', 'cacheoosh');
		}
		return $msg;
	}

	/** @return array{warmed:int, unsaved:int, fresh:int, left:int, paused:string} */
	private static function work(): array {
		$orig = (array) get_option(self::QUEUE, []);
		$queue = $orig;
		$cfg = Plugin::runtimeConfig();
		$rt = new Runtime($cfg);
		$done = 0;
		$warmed = 0;
		$unsaved = 0;
		$answered = 0; // Fetches the site answered without a server error, saved or not.
		$code = 0;
		$check = false !== get_option(self::BLOCKED); // Fetch one page even when all are fresh: the block may be gone.
		$fresh = 0;
		$started = microtime(true);
		$top = $cfg['mobile'] ? array_flip(array_merge([home_url('/')], \MyHost\Cacheoosh\Cache\Index::popular(self::MOBILE_TOP))) : [];

		$rate = max(1, (int) Settings::get('preload_rate'));
		$key = self::refreshKey();
		$fetch = static function (string $url, bool $mobile) use ($key, &$code): string {
			$res = wp_remote_get($url, [
				'timeout' => 30,
				'redirection' => 0,
				'limit_response_size' => 4096,
				'headers' => ['Accept-Encoding' => 'identity', 'X-Cacheoosh-Refresh' => $key],
				'user-agent' => 'Cacheoosh-Preload/' . CACHEOOSH_VERSION . ($mobile ? ' Mobile' : ''),
			]);
			$code = (int) wp_remote_retrieve_response_code($res);
			if (in_array($code, [404, 410], true)) {
				\MyHost\Cacheoosh\Cache\Index::forgetUrl($url); // Deleted or moved: never queue it again.
			}
			if (self::cloudflareBlocked($res)) {
				update_option(self::BLOCKED, self::addressSeenByCloudflare($url) ?: (string) get_option(self::BLOCKED, ''), false);
			}
			return self::pauseReason($res);
		};
		$paused = '';
		while ($queue && $done < $rate && microtime(true) - $started < 20) {
			$url = (string) array_shift($queue);
			$jobs = [];
			if ($check || !self::isFresh($rt, $url, (int) $cfg['ttl'])) {
				$jobs[] = false;
				$check = false;
			}
			if (isset($top[$url]) && !self::isFresh($rt, $url, (int) $cfg['ttl'], true)) {
				$jobs[] = true;
			}
			if (!$jobs) {
				$fresh++; // Or not cacheable: nothing to fetch.
			}
			foreach ($jobs as $mobile) {
				$done++;
				$before = self::savedAt($rt, $url, $mobile);
				$reason = $fetch($url, $mobile);
				if ('' !== $reason) {
					// Hosting resource limit, overload or a firewall: back off instead of adding load.
					$strikes = $answered ? 0 : (int) get_option(self::STRIKES, 0); // A success earlier in this run resets the count.
					set_transient('cacheoosh_preload_pause', $reason, self::pauseFor($strikes));
					update_option(self::STRIKES, $strikes + 1, false);
					array_unshift($queue, $url);
					$paused = $reason;
					break 2;
				}
				$answered += $code < 500 ? 1 : 0;
				$after = self::savedAt($rt, $url, $mobile);
				false !== $after && $after !== $before ? $warmed++ : $unsaved++;
			}
			if ($jobs && $url === home_url('/')) {
				$queue = array_values(array_unique(array_merge($queue, self::homeLinks($url)))); // Home just saved: its links are known now.
			}
		}
		if ($answered && '' === $paused) {
			delete_option(self::STRIKES); // Once per run, not per fetch.
			delete_option(self::BLOCKED);
		}
		if ($warmed) {
			update_option(self::DONE, self::tallied((array) get_option(self::DONE, []), $warmed, wp_date('Y-m-d')), false);
		}
		wp_cache_delete(self::QUEUE, 'options'); // Other requests may have queued URLs meanwhile.
		$queue = self::mergeQueue($orig, $queue, (array) get_option(self::QUEUE, []));
		update_option(self::QUEUE, $queue, false);
		if ($queue) {
			wp_schedule_single_event(time() + 60, self::HOOK); // One tick a minute: "pages per minute" holds.
		}
		return ['warmed' => $warmed, 'unsaved' => $unsaved, 'fresh' => $fresh, 'left' => count($queue), 'paused' => $paused];
	}

	/** What is left of this run's queue plus what others added to the stored queue meanwhile. @return list<string> */
	public static function mergeQueue(array $orig, array $remaining, array $current): array {
		return array_slice(array_values(array_unique(array_merge($remaining, array_diff($current, $orig)))), 0, self::MAX_QUEUE);
	}

	/** Pause length: 10 min, doubling per failure in a row, at most 2 h. */
	public static function pauseFor(int $strikes): int {
		return (int) min(7200, 600 * 2 ** min($strikes, 4));
	}

	/** Cloudflare itself refused or challenged the fetch; false when it only passed on a refusal by the site. */
	public static function cloudflareBlocked(mixed $res): bool {
		return !is_wp_error($res)
			&& in_array((int) wp_remote_retrieve_response_code($res), [403, 429, 503], true)
			&& '' !== wp_remote_retrieve_header($res, 'cf-ray')
			&& ('' !== wp_remote_retrieve_header($res, 'cf-mitigated') || preg_match('~\| Cloudflare</title>|^error code: 1\d{3}~i', wp_remote_retrieve_body($res)));
	}

	/** The address this server's requests come from, as Cloudflare sees it (it may differ from SERVER_ADDR). '' when unknown. */
	private static function addressSeenByCloudflare(string $url): string {
		$parts = wp_parse_url($url);
		$res = wp_remote_get(($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . '/cdn-cgi/trace', ['timeout' => 5, 'redirection' => 0, 'limit_response_size' => 4096, 'headers' => []]);
		return preg_match('~^ip=(\S+)$~m', wp_remote_retrieve_body($res), $m) ? (string) filter_var($m[1], FILTER_VALIDATE_IP) : '';
	}

	/** '' when the fetch is fine; otherwise why preload must pause (shown in the admin). */
	public static function pauseReason(mixed $res): string {
		if (is_wp_error($res)) {
			return $res->get_error_message();
		}
		$code = (int) wp_remote_retrieve_response_code($res);
		if (self::cloudflareBlocked($res)) {
			/* translators: %d: HTTP status code */
			return sprintf(__('blocked by Cloudflare (%d)', 'cacheoosh'), $code);
		}
		if (401 === $code || 403 === $code) {
			/* translators: %d: HTTP status code */
			return sprintf(__('blocked (%d): allow the Cacheoosh-Preload user agent in your firewall', 'cacheoosh'), $code);
		}
		return in_array($code, [429, 503, 508], true) ? (string) $code : '';
	}

	/** When this page's saved copy was written, false when there is none. */
	private static function savedAt(Runtime $rt, string $url, bool $mobile): int|false {
		$file = $rt->decide(self::server($url) + ($mobile ? ['HTTP_USER_AGENT' => 'Mobile'] : []), [])->path();
		clearstatcache(true, $file);
		return @filemtime($file);
	}

	/** Saved and not expiring within the refresh window: nothing to do. */
	private static function isFresh(Runtime $rt, string $url, int $ttl, bool $mobile = false): bool {
		$d = $rt->decide(self::server($url) + ($mobile ? ['HTTP_USER_AGENT' => 'Mobile'] : []), []);
		if ('' !== $d->reason) {
			return true; // Not cacheable: nothing to warm.
		}
		$mtime = @filemtime($d->path());
		return false !== $mtime && $mtime + $ttl > time() + self::REFRESH_WINDOW;
	}

	/** @param array{day?:string,n?:int} $old @return array{day:string,n:int} */
	public static function tallied(array $old, int $n, string $day): array {
		return ['day' => $day, 'n' => ($day === ($old['day'] ?? '') ? (int) ($old['n'] ?? 0) : 0) + $n];
	}

	public static function warmedToday(): int {
		$t = (array) get_option(self::DONE, []);
		return wp_date('Y-m-d') === ($t['day'] ?? '') ? (int) ($t['n'] ?? 0) : 0;
	}

	public static function count(): int {
		return count((array) get_option(self::QUEUE, []));
	}

	public static function clear(): void {
		delete_option(self::QUEUE);
		delete_transient('cacheoosh_preload_pause');
		delete_option(self::STRIKES);
		delete_option(self::BLOCKED);
		delete_option(self::LOCK);
		delete_option(self::DONE);
		wp_clear_scheduled_hook(self::HOOK);
	}

	/** Hourly GC: expired files, abandoned trash dirs and temp files; evicts oldest pages over the caps (never everything). @return bool Whether a full count was saved. */
	public static function gc(): bool {
		update_option('cacheoosh_gc_ran', time(), false); // For the Site Health cron check, even if this pass can't finish.
		$cfg = Plugin::runtimeConfig();
		\MyHost\Cacheoosh\Cache\Index::prune((int) $cfg['ttl']);
		$root = FileStore::root();
		$start = microtime(true);
		foreach (glob($root . '/trash-*', GLOB_ONLYDIR) ?: [] as $trash) {
			FileStore::rmTree($trash, $start + 5); // Trash may wait; the page walk keeps most of the budget.
		}
		\MyHost\Cacheoosh\Optimize\AssetStore::gc((int) $cfg['ttl']);
		\MyHost\Cacheoosh\Optimize\Fonts::gc((int) $cfg['ttl']);
		if (Settings::get('local_gfonts')) {
			\MyHost\Cacheoosh\Optimize\Fonts::schedule();
		}
		$report = \MyHost\Cacheoosh\Cache\Gc::run(FileStore::pages(), self::maxFiles(), self::maxBytes(), (int) $cfg['ttl'], max(microtime(true) + 10, $start + 20), (string) get_option('cacheoosh_gc_cursor', ''), (int) $cfg['ttl_short']);
		if ('' === $report['cursor']) {
			delete_option('cacheoosh_gc_cursor');
		} else {
			update_option('cacheoosh_gc_cursor', $report['cursor'], false); // Next pass continues the walk there.
		}
		if (!$report['complete'] && is_array(get_option('cacheoosh_disk_report'))) {
			return false; // Time ran out mid-scan: partial counts would mislead; keep the last full report.
		}
		$report['full'] = $report['complete'] && \MyHost\Cacheoosh\Cache\Gc::isFull($report, self::maxFiles(), self::maxBytes());
		$report['churn'] = \MyHost\Cacheoosh\Cache\Gc::churn((array) get_option('cacheoosh_disk_report', []), $report);
		update_option('cacheoosh_disk_report', $report, true); // Small; read by Store on every miss.
		if (Settings::get('preload_refresh')) {
			self::enqueue(\MyHost\Cacheoosh\Cache\Index::dueForRefresh((int) Plugin::runtimeConfig()['ttl'], self::REFRESH_WINDOW, 100));
		}
		return (bool) $report['complete'];
	}

	/** Last report at 80% of a cap or more (or full). */
	public static function nearCap(): bool {
		$r = get_option('cacheoosh_disk_report');
		return is_array($r) && (!empty($r['full']) || $r['files'] >= self::maxFiles() * 0.8 || $r['bytes'] >= self::maxBytes() * 0.8);
	}

	public static function maxFiles(): int {
		return (int) Settings::get('max_files');
	}

	public static function maxBytes(): int {
		return (int) Settings::get('max_mb') * MB_IN_BYTES;
	}
}
