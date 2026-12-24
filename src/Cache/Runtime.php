<?php
/**
 * Request-time cache logic shared by the drop-in (hit path) and the plugin (store path).
 * WordPress-free: no DB, no WP functions. Fed by the generated config file.
 */
declare(strict_types=1);

namespace MyHost\Cacheoosh\Cache;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Cache files need plain PHP file calls: atomic rename, mtime via touch, return values; WP_Filesystem may be FTP and is not loaded for visitors.

final class Decision {
	public function __construct(
		public readonly string $reason, // '' means cacheable.
		public readonly string $dir = '',
		public readonly string $file = '',
		public readonly string $uri = '', // The checked, decoded path of the request, with a slash at the end.
	) {}

	public function path(): string {
		return $this->dir . $this->file;
	}
}

final class Runtime {

	public const MOBILE_UA = 'Mobile|Android|Silk/|Kindle|BlackBerry|Opera Mini|Opera Mobi';

	/** Response headers Store saves next to a page (index….html.h) and serve() sends again, lowercase. */
	public const SECURITY_HEADERS = ['content-security-policy', 'x-frame-options', 'referrer-policy', 'permissions-policy', 'strict-transport-security', 'x-content-type-options'];

	/** An expired page is still sent for this many seconds while another visitor rebuilds it… */
	public const STALE_WAIT = 30;
	/** …but not one that expired longer ago than this: its content and form tokens may be too old. */
	public const STALE_MAX = 1800;
	/** A page with no saved copy (after a purge): visitors wait up to this many seconds for the one who renders it. */
	private const RENDER_WAIT = 3.0;
	/** A page whose render could not be saved is not waited for during this many seconds. */
	private const UNSAVED_FOR = 60;

	/** @var resource|null The slot this request holds while it renders. */
	private static $rendering = null;
	private static string $renderingKey = '';
	private static float $waitedUntil = 0.0;

	/** @param array<string,mixed> $cfg */
	public function __construct(private readonly array $cfg) {}

	/** @return array<string,mixed> */
	/** If-None-Match: a list, weak (W/) tags or *. */
	public static function etagMatches(string $inm, string $etag): bool {
		foreach (explode(',', $inm) as $tag) {
			$tag = trim($tag);
			if ('*' === $tag || $etag === $tag || 'W/' . $etag === $tag) {
				return true;
			}
		}
		return false;
	}

	public static function defaults(): array {
		return [
			'hosts' => [],
			'base' => '',
			'trailing_slash' => true,
			'home_path' => '/', // Decoded, with its slash: "/blog/" for a site in a subfolder.
			'https_only' => true,
			'trust_proxy' => false,
			'ttl' => 36000, // Lifetime of a page, in seconds.
			'ttl_short' => 36000, // Pages holding a WordPress token that may be checked (Store backdates them).
			'mobile' => false,
			'debug' => true,
			'refresh_key' => '', // Preload sends it to re-render a page that is still fresh.
			'bypass_cookies' => ['wordpress_logged_in_', 'wp-postpass_', 'comment_author_', 'woocommerce_items_in_cart', 'woocommerce_cart_hash', 'wp_woocommerce_session_', 'woocommerce_recently_viewed', 'cacheoosh_nocache'],
			'bypass_paths' => [],
			'strip_query' => ['utm_*', 'gclid', 'gbraid', 'wbraid', 'fbclid', 'msclkid', 'dclid', 'yclid', 'ttclid', 'twclid', 'li_fat_id', 'mc_cid', 'mc_eid', '_ga', '_gl', 'ref', 'srsltid'],
			'include_query' => [],
			'variant_cookies' => [], // name => list of allowed values.
			'store_skip_cookies' => [], // Served from the cache, but a page rendered for them is never saved (Store).
			'purge_at' => [], // Times (Unix) from the cacheoosh_purge_at filter: after each, nothing is served until the cache is purged.
		];
	}

	/**
	 * Clean the cacheoosh_purge_at filter's list: the newest passed time plus up to 20 future ones, sorted.
	 * @return list<int>
	 */
	public static function purgeTimes(array $raw, int $now): array {
		$times = array_unique(array_filter(array_map('intval', array_filter($raw, 'is_numeric')), static fn($t) => $t > 0));
		sort($times);
		$past = array_filter($times, static fn($t) => $t <= $now);
		$future = array_slice(array_values(array_filter($times, static fn($t) => $t > $now)), 0, $past ? 19 : 20);
		return $past ? [max($past), ...$future] : $future;
	}

	/** The newest purge time that has passed with no full purge since (root .purged marker), or 0. */
	public function purgeDue(int $now): int {
		$cut = 0;
		foreach ((array) ($this->cfg['purge_at'] ?? []) as $t) {
			if ($t <= $now && $t > $cut) {
				$cut = (int) $t;
			}
		}
		if (0 === $cut) {
			return 0;
		}
		$purged = (int) @filemtime(dirname((string) $this->cfg['base']) . '/.purged');
		return $purged < $cut || $purged > $now ? $cut : 0; // A marker from the future (clock fault) proves nothing.
	}

	/** True when a purge time falls after a render started ($from, whole seconds) and has passed by $now. */
	public static function passedSince(array $times, int $from, int $now): bool {
		foreach ($times as $t) {
			if ((int) $t > $from && (int) $t <= $now) {
				return true;
			}
		}
		return false;
	}

	/** Preload's secret header: re-render and store even though the copy is still fresh. */
	public function wantsRefresh(array $server): bool {
		$key = (string) ($this->cfg['refresh_key'] ?? '');
		return '' !== $key && hash_equals($key, (string) ($server['HTTP_X_CACHEOOSH_REFRESH'] ?? ''));
	}

	/**
	 * @param array<string,mixed>  $server  $_SERVER
	 * @param array<string,string> $cookies $_COOKIE
	 */
	public function decide(array $server, array $cookies): Decision {
		$c = $this->cfg;

		$method = $server['REQUEST_METHOD'] ?? '';
		if ('GET' !== $method && 'HEAD' !== $method) {
			return new Decision('method');
		}

		$host = rtrim(strtolower(preg_replace('~:\d+$~', '', (string) ($server['HTTP_HOST'] ?? ''))), '.');
		if (!in_array($host, $c['hosts'], true)) {
			return new Decision('host');
		}

		// One scheme per cache file: only the scheme the site's address uses (https_only = home is https).
		if ($c['https_only'] !== $this->isHttps($server)) {
			return new Decision('scheme');
		}

		$uri = (string) ($server['REQUEST_URI'] ?? '');
		$path = PathNormalizer::normalize($uri, (bool) $c['trailing_slash'], (string) ($c['home_path'] ?? '/'));
		if (null === $path || str_contains($path, '.php') || $this->hasPrefix($path, array_merge(['/wp-admin/', '/wp-json/', '/wp-content/', '/wp-includes/', '/feed/'], $c['bypass_paths']))) {
			return new Decision('path');
		}

		// PHP turns "." and " " in cookie names into "_": compare the same way.
		$bypass = array_map(static fn($p) => strtr((string) $p, '. ', '__'), $c['bypass_cookies']);
		foreach (array_keys($cookies) as $name) {
			if ($this->hasPrefix((string) $name, $bypass)) {
				return new Decision('cookie');
			}
		}

		$suffix = '';
		$q = strpos($uri, '?');
		$query = false === $q ? '' : substr($uri, $q + 1); // Split exactly like PathNormalizer, never via parse_url().
		if ('' !== $query) {
			parse_str($query, $params);
			// Empty names and repeated keys vanish from $params and $_GET but stay in REQUEST_URI: fail closed.
			if (count(array_filter(explode('&', $query), 'strlen')) !== count($params)) {
				return new Decision('query');
			}
			// PHP cuts a name at NUL and turns "." and " " into "_": the raw name, still in REQUEST_URI, must be the one keyed.
			foreach (array_filter(explode('&', $query), 'strlen') as $pair) {
				if (!array_key_exists(urldecode(explode('=', $pair, 2)[0]), $params)) {
					return new Decision('query');
				}
			}
			$kept = [];
			foreach ($params as $key => $value) {
				$key = (string) $key;
				if (self::matches((string) $key, $c['strip_query'])) {
					continue;
				}
				if (!self::matches((string) $key, $c['include_query']) || !is_string($value)) {
					return new Decision('query');
				}
				$kept[$key] = $value;
			}
			if ($kept) {
				ksort($kept);
				$suffix .= '-q' . sha1(http_build_query($kept));
			}
		}

		if ($c['mobile'] && $this->isMobile($server)) {
			$suffix .= '-mobile';
		}

		foreach ($c['variant_cookies'] as $name => $allowed) {
			$value = $cookies[strtr((string) $name, '. ', '__')] ?? null; // PHP's mangled name, like the bypass check.
			if (null === $value) {
				continue;
			}
			if (!in_array($value, $allowed, true)) {
				return new Decision('variant'); // Never counted, never stored.
			}
			$suffix .= '-' . $name . '-' . $value;
		}

		return new Decision('', $c['base'] . '/' . $host . $path, 'index' . $suffix . '.html', $path);
	}

	/** Serve a fresh cached file and exit, or return false on miss. */
	public function serve(Decision $d, array $server): bool {
		if ($this->wantsRefresh($server)) {
			return false; // Render and store again, even though the copy is fresh.
		}
		if ($this->purgeDue(time())) {
			return false; // WordPress loads and purges (Plugin::purgeIfDue), with no wait for WP-Cron.
		}
		$file = $d->path();
		$mtime = @filemtime($file);
		if (false === $mtime && $this->awaitRender($file, $server, self::RENDER_WAIT)) {
			$mtime = @filemtime($file);
		}
		if (false === $mtime) {
			return false;
		}
		$expires = $mtime + (int) $this->cfg['ttl'];
		$stale = $expires < time();
		if ($stale && !$this->rebuilding($file, $expires, $server)) {
			return false;
		}
		[$send, $encoding] = self::encoded($file, $server);
		// Open before any header: a purge landing now must not leave a 200 with an empty body.
		$fh = @fopen($send, 'rb');
		if (false === $fh) {
			return false;
		}
		$size = (int) (fstat($fh)['size'] ?? 0);
		// Head and tail bytes too: a re-store of the same length in the same second must change the tag.
		$head = (string) fread($fh, 4096);
		fseek($fh, max(0, $size - 4096));
		$etag = '"' . dechex(crc32($mtime . '-' . $size . $encoding . $head . fread($fh, 4096))) . '"';
		rewind($fh);

		header('Content-Type: text/html; charset=UTF-8');
		header('Cache-Control: no-cache');
		header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
		header('ETag: ' . $etag);
		header('Vary: Accept-Encoding' . ($this->cfg['mobile'] ? ', User-Agent, Sec-CH-UA-Mobile' : ''));
		header('X-LiteSpeed-Cache-Control: no-cache');
		if ($this->cfg['debug']) {
			header('X-Cacheoosh-Cache: ' . ($stale ? 'HIT-STALE' : 'HIT-FAST'));
		}
		foreach (self::savedHeaders($file) as $h) {
			header($h, false); // Two saved lines with one name (two CSPs) both go out.
		}

		$inm = $server['HTTP_IF_NONE_MATCH'] ?? null;
		$ims = $server['HTTP_IF_MODIFIED_SINCE'] ?? null;
		if ((null !== $inm && self::etagMatches($inm, $etag)) || (null === $inm && null !== $ims && strtotime($ims) >= $mtime)) {
			http_response_code(304);
			fclose($fh);
			return true;
		}
		if ('' !== $encoding) {
			header('Content-Encoding: ' . $encoding);
		}
		header('Content-Length: ' . $size);
		if ('HEAD' !== ($server['REQUEST_METHOD'] ?? '')) {
			fpassthru($fh);
		}
		fclose($fh);
		return true;
	}

	/**
	 * True when another visitor is already rebuilding this expired page, so this one may get the old copy.
	 * False: render it; the first such request leaves a lock, which FileStore::storePage() removes.
	 * A lock nobody removed (failed or unsaved render) counts for STALE_WAIT seconds, then every visit renders as before.
	 */
	public function rebuilding(string $file, int $expired, array $server): bool {
		if ($expired < time() - self::STALE_MAX) {
			return false;
		}
		$lock = $file . '.lock';
		$since = @filemtime($lock);
		if (false !== $since) {
			return $since >= time() - self::STALE_WAIT;
		}
		if (!$this->maySave($server)) {
			return false;
		}
		$fh = @fopen($lock, 'x'); // Atomic: one winner.
		if (false === $fh) {
			return is_file($lock);
		}
		fclose($fh);
		return false;
	}

	/** A visit whose render Store::reason() may save: no HEAD, tracking parameters, other forms of the host or shopper cookies. Only these hold a lock. */
	private function maySave(array $server): bool {
		if ('GET' !== ($server['REQUEST_METHOD'] ?? '') || str_contains((string) ($server['REQUEST_URI'] ?? ''), '?')
			|| !in_array(strtolower((string) ($server['HTTP_HOST'] ?? '')), (array) ($this->cfg['host_forms'] ?? $this->cfg['hosts']), true)) {
			return false;
		}
		$skip = array_map(static fn($p) => strtr((string) $p, '. ', '__'), (array) ($this->cfg['store_skip_cookies'] ?? []));
		foreach (array_keys($_COOKIE) as $name) {
			if ($this->hasPrefix((string) $name, $skip)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The page has no saved copy. True: another visitor just saved it, serve that. False: render it.
	 * The first visitor holds a file lock while rendering, which the system also frees when the request dies.
	 */
	public function awaitRender(string $file, array $server, float $wait): bool {
		if ('HEAD' === ($server['REQUEST_METHOD'] ?? '')) {
			return false; // Never saves, so it never holds the slot: waiting would only tie up a worker.
		}
		$slot = self::slot((string) $this->cfg['base'], $file);
		$fh = @fopen($slot, 'c+b');
		if (false === $fh) {
			return false;
		}
		$until = microtime(true) + $wait;
		try {
			return $this->awaitSlot($fh, $slot, $file, $server, $until);
		} finally {
			self::$waitedUntil = microtime(true);
		}
	}

	/** When this render began to read content: after the wait, for a visitor who waited. A purge before that does not concern it. */
	public static function renderStart(float $request): float {
		return max($request, self::$waitedUntil);
	}

	/** @param resource $fh */
	private function awaitSlot($fh, string $slot, string $file, array $server, float $until): bool {
		$key = sha1($file);
		$first = true;
		while (!flock($fh, LOCK_EX | LOCK_NB, $busy)) {
			clearstatcache(true, $file);
			$saved = is_file($file);
			// After one pause (the holder names its page right after it locks): another page holds the slot, render now.
			$holder = $first ? false : @file_get_contents($slot . '.k', false, null, 0, 40);
			if ($saved || 1 !== $busy || microtime(true) >= $until || (is_string($holder) && 40 === strlen($holder) && $holder !== $key)) { // Not busy: this disk has no locks. A short name is being written.
				fclose($fh);
				return $saved;
			}
			$first = false;
			usleep(50000);
		}
		clearstatcache(true, $file);
		$saved = is_file($file);
		$unsaved = stream_get_contents($fh) === $key && (fstat($fh)['mtime'] ?? 0) > time() - self::UNSAVED_FOR;
		if ($saved || $unsaved || !$this->maySave($server)) {
			fclose($fh);
			return $saved;
		}
		self::$rendering = $fh; // Held until rendered().
		self::$renderingKey = $key;
		@file_put_contents($slot . '.k', $key); // A separate file: Windows locks keep others from reading the slot itself.
		return false;
	}

	/** This request's render is done: let the waiting visitors go on. $again: false when it could not be saved, so the next ones need not wait. */
	public static function rendered(bool $again): void {
		if (null === self::$rendering) {
			return;
		}
		ftruncate(self::$rendering, 0);
		rewind(self::$rendering);
		if (!$again) {
			fwrite(self::$rendering, self::$renderingKey);
		}
		flock(self::$rendering, LOCK_UN); // Not only fclose(): a process started during the render may have inherited the handle.
		fclose(self::$rendering);
		self::$rendering = null;
	}

	/**
	 * The lock file of a page, in the config folder (always there, closed to the web).
	 * 256 files shared by all pages; the holder names its page in slot.k, so a visitor of another page does not wait for it.
	 * shortcut: while another page renders in the slot, visitors of a page render at once, all of them (as before 0.2.21); use more slots if busy sites notice.
	 */
	public static function slot(string $base, string $file): string {
		return dirname($base) . '/config/render-' . substr(sha1($file), 0, 2);
	}

	/** Security headers saved with the page (sidecar $file.h), re-checked against the allowlist. @return list<string> */
	public static function savedHeaders(string $file): array {
		$out = [];
		foreach (@file($file . '.h', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $h) {
			if (!preg_match('~[\r\n]~', $h) && in_array(strtolower(trim((string) strstr($h, ':', true))), self::SECURITY_HEADERS, true)) {
				$out[] = $h;
			}
		}
		return $out;
	}

	/** True unless the zlib.output_compression ini value means off: it may be a buffer size such as "4096". */
	public static function zlibOn(string $ini): bool {
		return !in_array(strtolower(trim($ini)), ['', '0', 'off'], true);
	}

	/**
	 * The stored .br/.gz sibling the browser accepts, so PHP hits skip compressing on the fly.
	 * Not when PHP compresses output itself (zlib.output_compression): that would compress twice.
	 * @return array{0:string,1:string} File to send and its Content-Encoding ('' = plain).
	 */
	public static function encoded(string $file, array $server): array {
		$accept = strtolower((string) ($server['HTTP_ACCEPT_ENCODING'] ?? ''));
		if ('' === $accept || self::zlibOn((string) ini_get('zlib.output_compression'))) {
			return [$file, ''];
		}
		foreach (['br' => '.br', 'gzip' => '.gz'] as $enc => $ext) {
			if (preg_match('~(?:^|,)\s*' . $enc . '\s*(?:;\s*q\s*=\s*(?!0(?:\.0*)?\s*(?:,|$))[\d.]+\s*)?(?:,|$)~', $accept) && is_file($file . $ext)) {
				return [$file . $ext, $enc];
			}
		}
		return [$file, ''];
	}

	/** Same rule as wp_is_mobile(): the client hint decides when present, else the user agent. */
	public function isMobile(array $server): bool {
		if (isset($server['HTTP_SEC_CH_UA_MOBILE'])) {
			return '?1' === $server['HTTP_SEC_CH_UA_MOBILE'];
		}
		return (bool) preg_match('~' . self::MOBILE_UA . '~', (string) ($server['HTTP_USER_AGENT'] ?? ''));
	}

	/** Like WordPress's is_ssl(): HTTPS is 'on' or '1' (plus the trusted proxy header). */
	private function isHttps(array $server): bool {
		$https = strtolower((string) ($server['HTTPS'] ?? ''));
		if ('on' === $https || '1' === $https) {
			return true;
		}
		return $this->cfg['trust_proxy'] && 'https' === strtolower((string) ($server['HTTP_X_FORWARDED_PROTO'] ?? ''));
	}

	/** @param list<string> $prefixes */
	private function hasPrefix(string $value, array $prefixes): bool {
		foreach ($prefixes as $p) {
			if ('' !== $p && str_starts_with($value, $p)) {
				return true;
			}
		}
		return false;
	}

	/** @param list<string> $patterns Exact names, or a prefix ending in "*". */
	/** Exact name, or prefix when the pattern ends in "*". */
	public static function matches(string $key, array $patterns): bool {
		foreach ($patterns as $p) {
			if ($p === $key || (str_ends_with($p, '*') && str_starts_with($key, substr($p, 0, -1)))) {
				return true;
			}
		}
		return false;
	}
}
