<?php
declare(strict_types=1);

namespace MyHost\MyCache\Cache;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Cache files need plain PHP file calls: atomic rename, mtime via touch, return values; WP_Filesystem may be FTP and is not loaded for visitors.

/** Atomic file writes and path-safe deletes under the cache root. */
final class FileStore {

	public static function root(): string {
		return WP_CONTENT_DIR . '/cache/mycache';
	}

	public static function pages(): string {
		return self::root() . '/pages';
	}

	/** Write via temp file + rename in the same directory. */
	public static function atomicWrite(string $file, string $data): bool {
		$dir = dirname($file);
		if (!is_dir($dir) && !wp_mkdir_p($dir)) {
			return false;
		}
		if (is_link($file)) {
			$real = realpath($file); // Write through a symlinked wp-config.php / .htaccess, never replace the link.
			if (false === $real) {
				return false;
			}
			$file = $real;
			$dir = dirname($file);
		}
		$tmp = $dir . '/.tmp-' . bin2hex(random_bytes(6));
		$mask = umask(0077); // Private until chmod below: wp-config.php must never sit world-readable, even briefly.
		$written = file_put_contents($tmp, $data);
		umask($mask);
		if (strlen($data) !== $written) {
			@unlink($tmp);
			return false;
		}
		// Keep existing permissions (wp-config.php may be 0600/0400); never loosen them.
		$perms = is_file($file) ? (fileperms($file) & 0777) : (defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : 0644);
		@chmod($tmp, $perms);
		if (!@rename($tmp, $file)) {
			@unlink($tmp);
			return false;
		}
		return true;
	}

	/** True when $path resolves inside the pages directory. */
	public static function insidePages(string $path): bool {
		$base = realpath(self::pages());
		$real = realpath($path);
		return false !== $base && false !== $real && str_starts_with($real . DIRECTORY_SEPARATOR, $base . DIRECTORY_SEPARATOR);
	}

	/** Store a page plus compressed siblings. $mtime > 0 backdates them (short-lived pages). */
	public static function storePage(Decision $d, string $html, array $encodings, int $mtime = 0): bool {
		if (!is_dir($d->dir) && !wp_mkdir_p($d->dir)) {
			return false;
		}
		if (!self::insidePages($d->dir)) {
			return false;
		}
		$ok = self::atomicWrite($d->path(), $html);
		// A sibling that fails to write must not survive with the old content next to the new page.
		if ($ok && in_array('gz', $encodings, true) && function_exists('gzencode') && !self::atomicWrite($d->path() . '.gz', (string) gzencode($html, 6))) {
			@unlink($d->path() . '.gz');
		}
		if ($ok && in_array('br', $encodings, true) && function_exists('brotli_compress') && !self::atomicWrite($d->path() . '.br', (string) brotli_compress($html, 5))) {
			@unlink($d->path() . '.br');
		}
		if ($ok && $mtime > 0) {
			foreach (['', '.gz', '.br'] as $ext) {
				is_file($d->path() . $ext) && @touch($d->path() . $ext, $mtime);
			}
		}
		return $ok;
	}

	/** Delete the cached index files of one directory (not its subdirectories). */
	public static function purgeDir(string $dir): int {
		if (!is_dir($dir) && str_starts_with(wp_normalize_path($dir), wp_normalize_path(self::pages()) . '/') && !str_contains($dir, '..')) {
			wp_mkdir_p($dir); // A first render in flight must still see this purge.
		}
		if (!is_dir($dir) || !self::insidePages($dir)) {
			return 0;
		}
		$n = 0;
		$dir = rtrim($dir, '/') . '/';
		@touch($dir . '.purged'); // A render that started before now must not store over this purge (Store::purgedSince).
		foreach (scandir($dir) ?: [] as $name) { // Not glob(): paths may hold [ or *.
			if (str_starts_with($name, 'index') && str_contains($name, '.html')) {
				$n += (int) @unlink($dir . $name);
			}
		}
		return $n;
	}

	/** Atomic purge-all: rename away, then delete within a time budget. GC finishes leftovers. */
	public static function purgeAll(): void {
		if (isset($GLOBALS['wpdb'])) {
			Index::truncate();
			delete_option('mycache_disk_report'); // Empty now: never "full".
		}
		$pages = self::pages();
		if (is_dir($pages)) {
			$trash = self::root() . '/trash-' . bin2hex(random_bytes(4));
			if (@rename($pages, $trash)) {
				self::rmTree($trash, microtime(true) + 5);
			} else {
				self::rmTree($pages, microtime(true) + 5); // Rename can fail (Windows: a file is open); never report a purge that did nothing.
			}
		}
		// Minified CSS copies stay (a page rendering right now still links them); gc drops the unused ones.
		@touch(self::root() . '/.purged');
	}

	/** Recursive delete with a deadline. Returns false if time ran out. */
	public static function rmTree(string $dir, float $deadline): bool {
		if (!is_dir($dir)) {
			return true;
		}
		$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
		foreach ($it as $f) {
			if (microtime(true) > $deadline) {
				return false;
			}
			$f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
		}
		return @rmdir($dir);
	}
}
