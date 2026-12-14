<?php
declare(strict_types=1);

namespace MyHost\MyCache;

/** The plugin's single autoloaded option, typed and validated. */
final class Settings {

	public const OPTION = 'mycache_settings';
	private const PATH = '~^/[^\s<>"\'\\\\]{1,200}$~u'; // Unicode (Hebrew) allowed.
	private const KEYWORD = '~^[^\s<>"\']{2,100}$~';

	/** @return array<string,mixed> */
	public static function defaults(): array {
		return [
			'enabled' => false,
			'turbo' => true, // false: never write .htaccess rules, always the PHP drop-in (FAST).
			'ttl_hours' => 10,
			'ttl_days' => 7, // Pages without risky tokens; 0 = until purged.
			'mobile' => false,
			'debug' => true,
			'preload' => true,
			'preload_mode' => 'smart', // smart: home, its links, visited pages. site: plus newest content.
			'preload_rate' => 20, // Pages per minute.
			'preload_refresh' => true, // Re-render popular pages before they expire.
			'bypass_cookies' => [],
			'bypass_paths' => [],
			'include_query' => [],
			'strip_query' => \MyHost\MyCache\Cache\Runtime::defaults()['strip_query'],
			'max_files' => 20000,
			'max_mb' => 500,
			// Optimize (all off by default).
			'minify_css' => false,
			'minify_js' => false,
			'defer_js' => false,
			'defer_exclude' => [],
			'delay_js' => false,
			'delay_exclude' => [],
			'delay_timeout' => 10,
			'lcp_preload' => false,
			'lazy' => false,
			'lazy_skip' => 2,
			'dimensions' => false,
			'yt_facade' => false,
			'opt_exclude_paths' => [],
			'browser_cache' => false,
			'font_swap' => false,
			'font_preload' => [],
			'local_gfonts' => false,
			'speculation' => 'default', // default: WordPress decides. hover: prefetch on hover. off.
			// Bloat.
			'no_emoji' => false,
			'no_embeds' => false,
			'no_dashicons' => false,
			'no_xmlrpc' => false,
			'no_jquery_migrate' => false,
			'no_head_clutter' => false,
			'no_woo_assets' => false,
			'heartbeat_front' => 'default',
			'heartbeat_admin' => 'default',
			'heartbeat_editor' => 'default',
			'revisions' => -1,
			'woo_sorting' => false,
			'woo_cart_cache' => true,
			'woo_filters' => false,
		];
	}

	/** @return array<string,mixed> */
	public static function all(): array {
		$saved = get_option(self::OPTION, []);
		return array_replace(self::defaults(), is_array($saved) ? $saved : []);
	}

	public static function get(string $key): mixed {
		return self::all()[$key] ?? null;
	}

	/** @param array<string,mixed> $input */
	public static function update(array $input): array {
		$clean = self::sanitize(array_replace(self::all(), $input));
		update_option(self::OPTION, $clean, true);
		return $clean;
	}

	/** Decoded, canonical path; keeps whether the user typed a trailing slash (prefix match). */
	public static function path(string $p): string {
		$n = \MyHost\MyCache\Cache\PathNormalizer::normalize(rtrim($p, '/') . '/', true);
		if (null === $n) {
			return $p;
		}
		return str_ends_with($p, '/') ? $n : rtrim($n, '/');
	}

	/** @param array<string,mixed> $in */
	public static function sanitize(array $in): array {
		$list = static function (mixed $v, string $pattern): array {
			if (is_string($v)) {
				$v = preg_split('~[\r\n,]+~', $v) ?: [];
			}
			$v = is_array($v) ? $v : [];
			$v = array_map(static fn($x) => is_scalar($x) ? trim((string) $x) : '', $v);
			return array_slice(array_values(array_unique(array_filter($v, static fn($x) => '' !== $x && preg_match($pattern, $x)))), 0, 200);
		};
		return [
			'enabled' => (bool) $in['enabled'],
			'turbo' => (bool) $in['turbo'],
			// Hard max 11 h: cached guest nonces are valid 12–24 h.
			'ttl_hours' => max(1, min(11, (int) $in['ttl_hours'])),
			'ttl_days' => max(0, min(30, (int) $in['ttl_days'])),
			'mobile' => (bool) $in['mobile'],
			'debug' => (bool) $in['debug'],
			'preload' => (bool) $in['preload'],
			'preload_mode' => self::choice($in['preload_mode'], ['smart', 'site']),
			'preload_rate' => max(5, min(60, (int) $in['preload_rate'])),
			'preload_refresh' => (bool) $in['preload_refresh'],
			'bypass_cookies' => $list($in['bypass_cookies'], '~^[A-Za-z0-9_.\-]{1,64}$~'),
			// Hebrew paths allowed: compared after the same decoding as request paths.
			'bypass_paths' => array_map([self::class, 'path'], $list($in['bypass_paths'], self::PATH)),
			'include_query' => $list($in['include_query'], '~^[A-Za-z0-9_\-]{1,64}$~'),
			'strip_query' => $list($in['strip_query'], '~^[A-Za-z0-9_\-]{1,64}\*?$~'),
			'max_files' => max(1000, min(200000, (int) $in['max_files'])),
			'max_mb' => max(50, min(20000, (int) $in['max_mb'])),
			'minify_css' => (bool) $in['minify_css'],
			'minify_js' => (bool) $in['minify_js'],
			'defer_js' => (bool) $in['defer_js'],
			'defer_exclude' => $list($in['defer_exclude'], self::KEYWORD),
			'delay_js' => (bool) $in['delay_js'],
			'delay_exclude' => $list($in['delay_exclude'], self::KEYWORD),
			'delay_timeout' => max(0, min(30, (int) $in['delay_timeout'])),
			'lcp_preload' => (bool) $in['lcp_preload'],
			'lazy' => (bool) $in['lazy'],
			'lazy_skip' => max(0, min(10, (int) $in['lazy_skip'])),
			'dimensions' => (bool) $in['dimensions'],
			'yt_facade' => (bool) $in['yt_facade'],
			'opt_exclude_paths' => array_map([self::class, 'path'], $list($in['opt_exclude_paths'], self::PATH)),
			'browser_cache' => (bool) $in['browser_cache'],
			'font_swap' => (bool) $in['font_swap'],
			'font_preload' => array_slice($list($in['font_preload'], '~^(?:https?://|/)[^\s<>"\'()]{1,500}$~'), 0, 10),
			'local_gfonts' => (bool) $in['local_gfonts'],
			'speculation' => self::choice($in['speculation'], ['default', 'hover', 'off']),
			'no_emoji' => (bool) $in['no_emoji'],
			'no_embeds' => (bool) $in['no_embeds'],
			'no_dashicons' => (bool) $in['no_dashicons'],
			'no_xmlrpc' => (bool) $in['no_xmlrpc'],
			'no_jquery_migrate' => (bool) $in['no_jquery_migrate'],
			'no_head_clutter' => (bool) $in['no_head_clutter'],
			'no_woo_assets' => (bool) $in['no_woo_assets'],
			'heartbeat_front' => self::choice($in['heartbeat_front'], ['default', 'slow', 'off']),
			'heartbeat_admin' => self::choice($in['heartbeat_admin'], ['default', 'slow', 'off']),
			'heartbeat_editor' => self::choice($in['heartbeat_editor'], ['default', 'slow', 'off']),
			'revisions' => max(-1, min(100, (int) $in['revisions'])),
			'woo_sorting' => (bool) $in['woo_sorting'],
			'woo_cart_cache' => (bool) $in['woo_cart_cache'],
			'woo_filters' => (bool) $in['woo_filters'],
		];
	}

	/** @param list<string> $allowed First entry is the fallback. */
	private static function choice(mixed $v, array $allowed): string {
		return in_array($v, $allowed, true) ? $v : $allowed[0];
	}
}
