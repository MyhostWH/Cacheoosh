<?php
declare(strict_types=1);

namespace MyHost\Cacheoosh\Cache;

/** Atomic file writes and path-safe deletes under the cache root. */
final class FileStore {

	/** WordPress's direct file class: the same PHP calls underneath, never FTP (cache files belong to the web server). */
	public static function fs(): \WP_Filesystem_Direct {
		static $fs = null;
		if (null === $fs) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			$fs = new \WP_Filesystem_Direct(null);
		}
		return $fs;
	}

	public static function root(): string {
		return WP_CONTENT_DIR . '/cache/cacheoosh';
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
			self::fs()->delete($tmp, false, 'f');
			return false;
		}
		// Keep existing permissions (wp-config.php may be 0600/0400); never loosen them.
		$perms = is_file($file) ? (fileperms($file) & 0777) : (defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : 0644);
		self::fs()->chmod($tmp, $perms);
		if (!@rename($tmp, $file)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic replace: WP_Filesystem::move() deletes the target first.
			self::fs()->delete($tmp, false, 'f');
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

	/**
	 * Store a page plus compressed siblings. $mtime > 0 backdates them (short-lived pages).
	 * $headers: security header lines for the drop-in to send again (sidecar .h, written before the page).
	 */
	public static function storePage(Decision $d, string $html, array $encodings, int $mtime = 0, string $headers = ''): bool {
		if (!is_dir($d->dir) && !wp_mkdir_p($d->dir)) {
			return false;
		}
		if (!self::insidePages($d->dir)) {
			return false;
		}
		if ('' !== $headers && !self::atomicWrite($d->path() . '.h', $headers)) {
			return false; // Never a page without its CSP / frame rules.
		}
		$ok = self::atomicWrite($d->path(), $html);
		if (!$ok && '' !== $headers) {
			self::drop($d); // The new headers without their page, or an old page under them: neither may stay.
			return false;
		}
		if ($ok && '' === $headers && is_file($d->path() . '.h') && !self::fs()->delete($d->path() . '.h', false, 'f')) { // The old copy's headers no longer apply.
			self::drop($d); // They could not go: the page must not be served under them.
			return false;
		}
		// A sibling not written now (turned off, or compression or the write failed) must not survive with the old content.
		foreach (['gz' => 'gzencode', 'br' => 'brotli_compress'] as $ext => $fn) {
			$data = $ok && in_array($ext, $encodings, true) && function_exists($fn) ? $fn($html, 'gz' === $ext ? 6 : 5) : false;
			if ($ok && !(is_string($data) && '' !== $data && self::atomicWrite($d->path() . '.' . $ext, $data)) && is_file($d->path() . '.' . $ext)) {
				self::fs()->delete($d->path() . '.' . $ext, false, 'f');
			}
		}
		if ($ok && is_file($d->path() . '.lock')) {
			self::fs()->delete($d->path() . '.lock', false, 'f'); // Rebuilt (Runtime::rebuilding).
		}
		if ($ok && $mtime > 0) {
			foreach (['', '.gz', '.br', '.h'] as $ext) {
				is_file($d->path() . $ext) && @self::fs()->touch($d->path() . $ext, $mtime);
			}
		}
		return $ok;
	}

	/** Delete one cached page with its compressed copies and header sidecar. */
	private static function drop(Decision $d): void {
		foreach (['', '.gz', '.br', '.h'] as $ext) {
			self::fs()->delete($d->path() . $ext, false, 'f');
		}
	}

	/** Delete the cached index files of one directory (not its subdirectories). */
	public static function purgeDir(string $dir): int {
		if (!is_dir($dir) && str_starts_with(wp_normalize_path($dir), wp_normalize_path(self::pages()) . '/') && !str_contains(wp_normalize_path($dir) . '/', '/../')) { // A ".." segment, not names like "a..b".
			wp_mkdir_p($dir); // A first render in flight must still see this purge.
		}
		if (!is_dir($dir) || !self::insidePages($dir)) {
			return 0;
		}
		$n = 0;
		$dir = rtrim($dir, '/') . '/';
		self::mark($dir . '.purged'); // A render that started before now must not store over this purge (Store::purgedSince).
		foreach (scandir($dir) ?: [] as $name) { // Not glob(): paths may hold [ or *.
			if (str_starts_with($name, 'index') && str_contains($name, '.html')) {
				$n += (int) self::fs()->delete($dir . $name, false, 'f');
			}
		}
		return $n;
	}

	/** Write a purge marker with its exact time: a file's own time has whole seconds, which would void every render that starts in the second of the purge. */
	public static function mark(string $file): void {
		@file_put_contents($file, sprintf('%.6F', microtime(true)));
	}

	/** Atomic purge-all: rename away, then delete within a time budget. GC finishes leftovers. */
	public static function purgeAll(): void {
		if (isset($GLOBALS['wpdb'])) {
			Index::truncate();
			delete_option('cacheoosh_disk_report'); // Empty now: never "full".
		}
		$pages = self::pages();
		self::mark(self::root() . '/.purged'); // Before the rename: a render from before this moment, storing into the new pages/, must see this purge. Not again after the delete below, which takes seconds: renders that began meanwhile read the new content.
		if (is_dir($pages)) {
			$trash = self::root() . '/trash-' . bin2hex(random_bytes(4));
			if (@rename($pages, $trash)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic replace: WP_Filesystem::move() deletes the target first.
				self::rmTree($trash, microtime(true) + 5);
			} else {
				self::rmTree($pages, microtime(true) + 5); // Rename can fail (Windows: a file is open); never report a purge that did nothing.
			}
		}
		// Minified CSS copies stay (a page rendering right now still links them); gc drops the unused ones.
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
			$f->isDir() && !$f->isLink() ? self::fs()->rmdir($f->getPathname()) : self::fs()->delete($f->getPathname(), false, 'f');
		}
		return self::fs()->rmdir($dir);
	}
}
