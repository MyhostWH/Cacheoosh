<?php
/**
 * Fonts: font-display for Google Fonts, preload hints, and local copies of Google Fonts stylesheets.
 * Local copies are downloaded by cron only, never while a visitor waits: a render that finds no copy
 * keeps the Google URL and leaves a marker file (no database write).
 */
declare(strict_types=1);

namespace MyHost\Cacheoosh\Optimize;

use MyHost\Cacheoosh\Cache\FileStore;
use MyHost\Cacheoosh\Settings;

final class Fonts {

	public const HOOK = 'cacheoosh_fonts';
	private const MAX_COPIES = 40; // Stylesheets kept, all fonts together.
	private const MAX_WANTS = 10; // Waiting for download at once.
	private const MAX_FILES = 200; // Per stylesheet: every weight times every subset (Latin, Hebrew, ...).
	private const MAX_BYTES = 20 * 1024 * 1024;
	private const MAX_CSS = 512 * 1024;
	private const MAX_FONT = 2 * 1024 * 1024;
	private const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36'; // Google sends woff2 to modern browsers only.

	public static function dir(): string {
		return FileStore::root() . '/fonts';
	}

	public static function key(string $url): string {
		return substr(md5($url), 0, 16);
	}

	public static function isGoogle(string $url): bool {
		return 1 === preg_match('~^(?:https?:)?//fonts\.googleapis\.com/css2?\?~i', $url);
	}

	/** style_loader_src filter for Google Fonts stylesheets. */
	public static function src(mixed $src, mixed $handle = ''): mixed {
		if (!is_string($src) || !self::isGoogle($src) || is_admin() || Optimizer::skip()) {
			return $src;
		}
		$s = Settings::all();
		if ($s['font_swap'] && !preg_match('~[?&]display=~', $src)) {
			$src .= '&display=swap';
		}
		if (!$s['local_gfonts']) {
			return $src;
		}
		$key = self::key($src);
		$dir = self::dir();
		$mtime = @filemtime("$dir/$key/style.css");
		if (false !== $mtime) {
			if ($mtime < time() - DAY_IN_SECONDS) {
				@FileStore::fs()->touch("$dir/$key/style.css"); // Marks it in use, so gc() keeps it.
			}
			return content_url("cache/cacheoosh/fonts/$key/style.css");
		}
		$fail = @filemtime("$dir/$key.fail");
		if (!is_file("$dir/$key.want") && (false === $fail || $fail < time() - DAY_IN_SECONDS) && !is_file("$dir/.full") && count(glob("$dir/*.want") ?: []) < self::MAX_WANTS) {
			FileStore::atomicWrite("$dir/$key.want", $src);
		}
		return $src;
	}

	/** Adds font-display:swap to every @font-face block that sets none. */
	public static function swap(string $css): string {
		return (string) preg_replace_callback('~@font-face\s*\{([^}]*)\}~i', static fn(array $m): string => false === stripos($m[1], 'font-display') ? '@font-face{font-display:swap;' . $m[1] . '}' : $m[0], $css);
	}

	/**
	 * Google CSS in, our CSS plus the files to fetch out. Every font must be a woff2 on fonts.gstatic.com,
	 * or the whole stylesheet is refused.
	 *
	 * @return array{css:string,files:array<string,string>}|null Remote URL => local file name.
	 */
	public static function localize(string $css, bool $swap, int $max = self::MAX_FILES): ?array {
		$files = [];
		$bad = false;
		$out = (string) preg_replace_callback('~url\(\s*([\'"]?)([^\'")\s]+)\1\s*\)~i', static function (array $m) use (&$files, &$bad): string {
			if (!preg_match('~^https://fonts\.gstatic\.com/[A-Za-z0-9_./-]+\.woff2$~', $m[2]) || str_contains($m[2], '..')) {
				$bad = true;
				return $m[0];
			}
			$files[$m[2]] = substr(md5($m[2]), 0, 16) . '.woff2';
			return 'url(' . $files[$m[2]] . ')';
		}, $css);
		if ($bad || !$files || count($files) > $max) {
			return null;
		}
		return ['css' => $swap ? self::swap($out) : $out, 'files' => $files];
	}

	/**
	 * Keep the download chain going: now when pages asked for stylesheets, otherwise once a day
	 * so gc() also runs on sites without page caching.
	 */
	public static function schedule(): void {
		$at = glob(self::dir() . '/*.want') ? time() : time() + DAY_IN_SECONDS;
		$next = wp_next_scheduled(self::HOOK);
		if (false === $next || $next > $at + 60) {
			wp_clear_scheduled_hook(self::HOOK);
			wp_schedule_single_event($at, self::HOOK);
		}
	}

	/** One stylesheet per cron request (one can take 15 s on shared hosting), then the next request takes the next. */
	public static function cron(): void {
		self::gc((int) \MyHost\Cacheoosh\Plugin::runtimeConfig()['ttl']);
		self::work(microtime(true) + 25, 1);
		$dir = self::dir();
		if (!glob("$dir/*.want") && is_file("$dir/.stored")) {
			FileStore::fs()->delete("$dir/.stored", false, 'f');
			\MyHost\Cacheoosh\Cache\Purger::all(); // Cached pages still link Google: re-render them with the local copies, once per chain.
		}
		self::schedule();
	}

	/** Download the stylesheets pages asked for. Returns how many were stored. */
	public static function work(float $deadline, int $max = PHP_INT_MAX): int {
		$dir = self::dir();
		$n = 0;
		foreach (glob("$dir/*.want") ?: [] as $want) {
			if (microtime(true) > $deadline || $max-- < 1) {
				break;
			}
			$key = basename($want, '.want');
			$url = trim((string) @file_get_contents($want));
			FileStore::fs()->delete($want, false, 'f');
			if (!preg_match('~^[a-f0-9]{16}$~', $key) || !self::isGoogle($url) || self::key($url) !== $key || is_dir("$dir/$key")) {
				continue;
			}
			$r = self::download($url, "$dir/$key", $deadline);
			if ('done' === $r) {
				$n++;
				@FileStore::fs()->touch("$dir/.stored");
			} elseif ('more' === $r) {
				FileStore::atomicWrite($want, $url); // Out of time but progressing: the next run resumes.
			} else {
				FileStore::atomicWrite("$dir/$key.fail", ''); // Retried after a day.
			}
		}
		return $n;
	}

	/** @return 'done'|'more'|'fail' 'more': out of time after storing some files; they are kept for the next run. */
	private static function download(string $url, string $target, float $deadline): string {
		$get = static fn(string $u, int $limit): mixed => wp_safe_remote_get($u, ['timeout' => 10, 'redirection' => 0, 'user-agent' => self::UA, 'limit_response_size' => $limit]);
		$r = $get((string) preg_replace('~^(?:https?:)?//~i', 'https://', $url), self::MAX_CSS);
		$body = (string) wp_remote_retrieve_body($r);
		if (200 !== (int) wp_remote_retrieve_response_code($r) || strlen($body) >= self::MAX_CSS) {
			return 'fail';
		}
		$map = self::localize($body, false); // The URL already carries Google's display= choice.
		$part = $target . '.part';
		if (null === $map || (!is_dir($part) && !wp_mkdir_p($part))) {
			return 'fail';
		}
		$bytes = 0;
		$new = 0;
		foreach ($map['files'] as $remote => $name) {
			$have = (int) @filesize("$part/$name");
			if ($have > 0) {
				$bytes += $have; // From an earlier run.
				continue;
			}
			if (microtime(true) > $deadline) {
				return $new ? 'more' : 'fail';
			}
			$f = $get($remote, self::MAX_FONT);
			$font = (string) wp_remote_retrieve_body($f);
			$bytes += strlen($font);
			if (200 !== (int) wp_remote_retrieve_response_code($f) || !str_starts_with($font, 'wOF2') || strlen($font) >= self::MAX_FONT || $bytes > self::MAX_BYTES
				|| !FileStore::atomicWrite("$part/$name", $font)) {
				FileStore::rmTree($part, microtime(true) + 5);
				return 'fail';
			}
			$new++;
		}
		if (!FileStore::atomicWrite("$part/style.css", $map['css']) || !@rename($part, $target)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic replace: WP_Filesystem::move() deletes the target first.
			FileStore::rmTree($part, microtime(true) + 5);
			return 'fail';
		}
		return 'done';
	}

	/** Drop copies no page linked for longer than a page lives (same rule as minified CSS); over the cap, mark no more. */
	public static function gc(int $ttl): void {
		$dir = self::dir();
		if (!is_dir($dir)) {
			return;
		}
		$now = time();
		$used = [];
		$count = 0;
		foreach (scandir($dir) ?: [] as $name) {
			$path = "$dir/$name";
			$age = $now - (int) @filemtime($path);
			if (preg_match('~^[a-f0-9]{16}$~', $name)) {
				$used[$name] = (int) @filemtime("$path/style.css");
			} elseif ((str_ends_with($name, '.part') || str_starts_with($name, '.tmp-')) && $age > DAY_IN_SECONDS) {
				FileStore::rmTree($path, microtime(true) + 5); // A download that never finished.
			} elseif (str_ends_with($name, '.fail') && $age > DAY_IN_SECONDS) {
				FileStore::fs()->delete($path, false, 'f');
			} elseif (str_ends_with($name, '.want')) {
				$count++;
			}
		}
		$drop = CssMinifier::unusedCopies($used, $ttl, (int) @filemtime(FileStore::root() . '/.purged'), $now);
		foreach ($drop as $name) {
			FileStore::rmTree("$dir/$name", microtime(true) + 5);
		}
		// A Google URL that changes per page (cache busters, text=) must not grow copies without end.
		if ($count + count($used) - count($drop) >= self::MAX_COPIES) {
			@FileStore::fs()->touch("$dir/.full");
		} elseif (is_file("$dir/.full")) {
			FileStore::fs()->delete("$dir/.full", false, 'f');
		}
	}
	/** wp_head: the admin's list of fonts to download first. */
	public static function printPreload(): void {
		if (!Optimizer::skip()) {
			echo self::preloadTags(Settings::get('font_preload')); // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped in preloadTags().
		}
	}

	/** @param list<string> $urls */
	public static function preloadTags(array $urls): string {
		$out = '';
		foreach ($urls as $url) {
			$ext = strtolower(pathinfo((string) wp_parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
			$type = in_array($ext, ['woff2', 'woff', 'ttf', 'otf'], true) ? ' type="font/' . $ext . '"' : '';
			// crossorigin even for same-site fonts, or the browser downloads the font twice.
			$out .= '<link rel="preload" as="font" href="' . esc_url($url) . '"' . $type . ' crossorigin>' . "\n";
		}
		return $out;
	}
}
