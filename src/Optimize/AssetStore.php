<?php
/**
 * Minified copies of local CSS and JS files, one per source file version (never per page, never combined),
 * so random strings in pages or plugins cannot multiply files.
 */
declare(strict_types=1);

namespace MyHost\Cacheoosh\Optimize;

use MyHost\Cacheoosh\Cache\FileStore;

final class AssetStore {

	/** Above either limit no new copies are made until gc() frees room. */
	private const MAX_FILES = 3000;
	private const MAX_BYTES = 100 * 1024 * 1024;
	private const FULL = '/.full'; // Written by gc() over a cap: serve originals, make no new copies.
	private const MAX_SOURCE = 1024 * 1024;

	public static function dir(): string {
		return FileStore::root() . '/assets';
	}

	/** style_loader_src filter: the URL of a minified copy, or $src unchanged. */
	public static function src(mixed $src, mixed $handle = ''): mixed {
		if (!is_string($src) || '' === $src || str_ends_with((string) $handle, '-rtl')) {
			return $src; // WordPress derives the RTL URL by editing the LTR one: leave that pair alone.
		}
		return self::copy($src, 'css');
	}

	/** script_loader_src filter: the URL of a minified copy, or $src unchanged. */
	public static function script(mixed $src, mixed $handle = ''): mixed {
		return is_string($src) && '' !== $src ? self::copy($src, 'js') : $src;
	}

	private static function copy(string $src, string $ext): string {
		$file = self::localFile($src, $ext);
		if (null === $file) {
			return $src;
		}
		$stat = @stat($file);
		if (!$stat || $stat['size'] > self::MAX_SOURCE) {
			return $src;
		}
		$css = 'css' === $ext;
		$swap = $css && \MyHost\Cacheoosh\Settings::get('font_swap');
		$base = basename($file, ".$ext");
		if (!$css && preg_match('~/(?:plugins|themes|mu-plugins)/([^/]+)/~', $file, $m)) {
			$base = $m[1] . '-' . $base; // Keyword exclusions (delay, defer) often name the plugin folder.
		}
		$slug = substr((string) preg_replace('~[^a-z0-9_-]+~i', '-', $base), 0, $css ? 40 : 60);
		$name = $slug . '.' . substr(md5($file), 0, 8) . '.' . substr(md5($stat['mtime'] . '|' . $stat['size'] . '|' . ($css ? CssMinifier::VERSION : 'js' . JsMinifier::VERSION) . ($swap ? '|swap' : '')), 0, 8);
		$dir = self::dir();
		$mtime = @filemtime("$dir/$name.$ext");
		if (false !== $mtime) {
			if ($mtime < time() - DAY_IN_SECONDS) {
				@FileStore::fs()->touch("$dir/$name.$ext"); // Marks it in use, so gc() keeps it.
			}
			return self::url("$name.$ext");
		}
		if (is_file("$dir/$name.skip")) {
			return $src;
		}
		if (is_file($dir . self::FULL)) {
			return $src;
		}
		// One render makes the copy; concurrent first renders serve the original meanwhile.
		$lock = "$dir/$name.lock";
		$h = (is_dir($dir) || wp_mkdir_p($dir)) ? @fopen($lock, 'x') : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- atomic exclusive create; WP_Filesystem has none.
		if (!$h) {
			if ((int) @filemtime($lock) < time() - 60) {
				FileStore::fs()->delete($lock, false, 'f'); // Left by a render that died mid-copy.
			}
			return $src;
		}
		fclose($h); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- pairs with the fopen above.
		try {
			$code = (string) file_get_contents($file);
			if ($css) {
				$min = CssMinifier::rewriteUrls(CssMinifier::minify($code), trailingslashit(dirname((string) wp_parse_url($src, PHP_URL_PATH))));
				$min = $swap ? Fonts::swap($min) : $min;
			} else {
				$min = JsMinifier::risky($code) ? $code : JsMinifier::minify($code); // Risky: finds files next to its own URL.
			}
			$saved = strlen($code) - strlen($min);
			if ($saved < 1024 || $saved < strlen($code) / 10) {
				FileStore::atomicWrite("$dir/$name.skip", ''); // Not worth it: remember, don't re-read every render.
				return $src;
			}
			return FileStore::atomicWrite("$dir/$name.$ext", $min) ? self::url("$name.$ext") : $src;
		} finally {
			FileStore::fs()->delete($lock, false, 'f');
		}
	}

	/** Path of a real .css or .js file on this site that is safe to copy, or null. */
	private static function localFile(string $src, string $ext): ?string {
		$p = wp_parse_url($src);
		if (!$p || !isset($p['path']) || !str_ends_with(strtolower($p['path']), ".$ext") || str_ends_with(strtolower($p['path']), ".min.$ext")) {
			return null;
		}
		if (isset($p['query'])) {
			parse_str($p['query'], $q);
			if (array_diff(array_keys($q), ['ver'])) {
				return null; // Other parameters can mean a file generated per request.
			}
		}
		if (isset($p['host']) && strcasecmp($p['host'], (string) wp_parse_url(home_url(), PHP_URL_HOST)) !== 0) {
			return null;
		}
		$path = rawurldecode($p['path']);
		if (str_contains($path, "\0")) {
			return null; // realpath() throws on NUL.
		}
		$file = null;
		foreach ([[content_url(), WP_CONTENT_DIR], [site_url(), ABSPATH]] as [$base, $root]) {
			$basePath = rtrim((string) wp_parse_url($base, PHP_URL_PATH), '/') . '/';
			if (str_starts_with($path, $basePath)) {
				$file = realpath(rtrim($root, '/\\') . '/' . substr($path, strlen($basePath)));
				break;
			}
		}
		if (!$file || !is_file($file)) {
			return null;
		}
		$file = wp_normalize_path($file);
		$uploads = wp_normalize_path((string) wp_upload_dir(null, false)['basedir']);
		$inside = static function (string $root) use ($file): bool {
			$real = '' === $root ? false : realpath($root);
			return false !== $real && str_starts_with($file, trailingslashit(wp_normalize_path($real)));
		};
		// Builder CSS/JS lives in uploads and other optimizers write per-page files under cache/: both change often.
		if ($inside($uploads) || $inside(WP_CONTENT_DIR . '/cache') || !($inside(WP_CONTENT_DIR) || $inside(ABSPATH))) {
			return null;
		}
		return $file;
	}

	private static function url(string $name): string {
		return content_url('cache/cacheoosh/assets/' . $name);
	}

	/** Hourly: drop copies no page can link any more; over a cap, stop making copies. */
	public static function gc(int $ttl, int $maxFiles = self::MAX_FILES, int $maxBytes = self::MAX_BYTES): void {
		$dir = self::dir();
		if (!is_dir($dir)) {
			return;
		}
		$files = [];
		$bytes = 0;
		foreach (scandir($dir) ?: [] as $name) {
			$stat = '.' === $name[0] ? false : @stat("$dir/$name");
			if ($stat) {
				$files[$name] = (int) $stat['mtime'];
				$bytes += (int) $stat['size'];
			}
		}
		$purged = (int) @filemtime(FileStore::root() . '/.purged');
		foreach (CssMinifier::unusedCopies($files, $ttl, $purged, time()) as $name) {
			$bytes -= (int) @filesize("$dir/$name");
			FileStore::fs()->delete("$dir/$name", false, 'f');
			unset($files[$name]);
		}
		// No purge here: pages still link existing copies, and wiping would only refill (a delete loop).
		if (count($files) > $maxFiles || $bytes > $maxBytes) {
			FileStore::fs()->touch($dir . self::FULL);
		} elseif (is_file($dir . self::FULL)) {
			FileStore::fs()->delete($dir . self::FULL, false, 'f');
		}
	}
}
