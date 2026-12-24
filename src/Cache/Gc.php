<?php
declare(strict_types=1);

namespace MyHost\Cacheoosh\Cache;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Cache files need plain PHP file calls: atomic rename, mtime via touch, return values; WP_Filesystem may be FTP and is not loaded for visitors.

/**
 * Cache garbage collection and disk accounting. WordPress-free (unit-tested on a temp dir).
 *
 * One time-boxed pass removes expired pages and stale temp files, then, if the cache is over
 * its file or byte cap, evicts whole pages (all variants and .gz/.br siblings) oldest-first
 * down to 90% of the cap. Never clears the whole cache to make room.
 *
 * Pages stored in the last hour are never evicted. A site with more pages than the cap
 * then ends "full" (Store pauses until TTL expiry frees room) instead of deleting and
 * re-creating the same pages every pass.
 */
final class Gc {

	private const TARGET = 0.9;
	private const MIN_AGE = 3600;

	/**
	 * $resume: cursor from an unfinished pass, so a slow disk still gets walked end to end over
	 * several passes. $ttlShort: lifetime of pages Store backdated (they hold a WordPress token).
	 * @return array{files:int,bytes:int,pages:int,expired:int,evicted:int,hosts:array<string,array{files:int,bytes:int}>,oldest:int,complete:bool,cursor:string,time:int}
	 */
	public static function run(string $pages, int $maxFiles, int $maxBytes, int $ttl, float $deadline, string $resume = '', int $ttlShort = 0): array {
		$report = ['files' => 0, 'bytes' => 0, 'pages' => 0, 'expired' => 0, 'evicted' => 0, 'hosts' => [], 'oldest' => 0, 'complete' => true, 'cursor' => '', 'time' => time()];
		if (!is_dir($pages)) {
			return $report;
		}
		$now = time();
		$expire = $now - $ttl;
		/** @var array<string,array{mtime:int,files:int,bytes:int,fresh:bool}> $dirs Page directory => newest mtime, file count, bytes, stored in the last hour. */
		$dirs = [];
		$nonEmpty = []; // Directories that still hold a file: rmdir() on them would only fail (slow on NTFS/NFS).
		$visitFile = static function (\SplFileInfo $f) use (&$dirs, &$nonEmpty, &$report, $now, $expire, $ttl, $ttlShort): void {
			$path = $f->getPathname();
			$name = $f->getFilename();
			try {
				$mtime = $f->getMTime();
				$size = str_starts_with($name, 'index') ? $f->getSize() : 0;
			} catch (\RuntimeException $e) {
				return; // Deleted mid-walk (a purge or another GC pass): nothing to count.
			}
			if (str_starts_with($name, '.tmp-') || '.purged' === $name || '.purged-content' === $name || str_ends_with($name, '.lock')) {
				// Temp files of failed writes; locks of rebuilds that never finished; purge markers once no render from before the purge can still be running.
				if ($mtime < $now - 3600 && @unlink($path)) {
					return;
				}
			} elseif (str_starts_with($name, 'index')) {
				if ($mtime < $expire && @unlink($path)) {
					$report['expired']++;
					return;
				}
				// A backdated page stored minutes ago has mtime = store time - ($ttl - $ttlShort).
				$back = $ttlShort > 0 && $ttlShort < $ttl ? $ttl - $ttlShort : 0;
				$fresh = $mtime > $now - self::MIN_AGE || ($back && $mtime <= $now - $back && $mtime > $now - $back - self::MIN_AGE);
				$dir = $f->getPath();
				$d = $dirs[$dir] ?? ['mtime' => 0, 'files' => 0, 'bytes' => 0, 'fresh' => false];
				$dirs[$dir] = ['mtime' => max($d['mtime'], $mtime), 'files' => $d['files'] + 1, 'bytes' => $d['bytes'] + $size, 'fresh' => $d['fresh'] || $fresh];
			}
			$nonEmpty[$f->getPath()] = true;
		};
		$visitDir = static function (string $path) use (&$nonEmpty): void {
			if (isset($nonEmpty[$path]) || !@rmdir($path)) {
				$nonEmpty[dirname($path)] = true;
			}
		};

		$roots = self::roots($pages);
		$start = '' === $resume ? false : array_search($resume, $roots, true);
		if (false !== $start) {
			$roots = array_merge(array_slice($roots, (int) $start), array_slice($roots, 0, (int) $start));
		}
		foreach ($roots as $root) {
			if (microtime(true) > $deadline) {
				$report['complete'] = false;
				$report['cursor'] = $root;
				break;
			}
			if (str_ends_with($root, '/')) { // Host folder: only its own files (the home page); subfolders are roots of their own.
				foreach (new \FilesystemIterator($root, \FilesystemIterator::SKIP_DOTS) as $f) {
					if ($f->isFile()) {
						$visitFile($f);
					}
				}
				continue;
			}
			$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
			foreach ($it as $f) {
				if (microtime(true) > $deadline) {
					$report['complete'] = false;
					$report['cursor'] = $root; // Redo this one next pass.
					break 2;
				}
				$f->isDir() ? $visitDir($f->getPathname()) : $visitFile($f);
			}
			$visitDir($root);
		}

		$files = array_sum(array_column($dirs, 'files'));
		$bytes = array_sum(array_column($dirs, 'bytes'));
		if ($files > $maxFiles || $bytes > $maxBytes) {
			uasort($dirs, static fn($a, $b) => $a['mtime'] <=> $b['mtime']); // Oldest first (soonest to expire).
			foreach ($dirs as $dir => $d) {
				if ($files <= $maxFiles * self::TARGET && $bytes <= $maxBytes * self::TARGET) {
					break;
				}
				if ($d['fresh']) {
					continue; // Stored in the last hour: evicting it would only re-create it.
				}
				$left = 0;
				foreach (scandir($dir) ?: [] as $name) { // Not glob: paths may hold [ ] * ? {.
					if (str_starts_with($name, 'index') && !@unlink($dir . '/' . $name) && is_file($dir . '/' . $name)) {
						$left++;
					}
				}
				if ($left) {
					continue; // Could not delete: still counted, so the report can say "full".
				}
				@rmdir($dir);
				$files -= $d['files'];
				$bytes -= $d['bytes'];
				$report['evicted']++;
				unset($dirs[$dir]);
			}
		}

		$prefix = strlen(rtrim($pages, '/\\')) + 1;
		foreach ($dirs as $dir => $d) {
			$host = strtok(str_replace('\\', '/', substr($dir, $prefix)), '/') ?: '?';
			$report['hosts'][$host]['files'] = ($report['hosts'][$host]['files'] ?? 0) + $d['files'];
			$report['hosts'][$host]['bytes'] = ($report['hosts'][$host]['bytes'] ?? 0) + $d['bytes'];
			$report['oldest'] = $report['oldest'] ? min($report['oldest'], $d['mtime']) : $d['mtime'];
		}
		$report['files'] = $files;
		$report['bytes'] = $bytes;
		$report['pages'] = count($dirs);
		return $report;
	}

	/**
	 * Walk units in a stable order: each host folder (its own files) and each folder below it.
	 * Host folders end in "/". @return list<string>
	 */
	private static function roots(string $pages): array {
		$pages = rtrim($pages, '/\\');
		$out = [];
		$hosts = scandir($pages) ?: [];
		sort($hosts);
		foreach ($hosts as $host) {
			if ('.' === $host || '..' === $host || !is_dir("$pages/$host")) {
				continue;
			}
			$out[] = "$pages/$host/";
			$subs = scandir("$pages/$host") ?: [];
			sort($subs);
			foreach ($subs as $sub) {
				if ('.' !== $sub && '..' !== $sub && is_dir("$pages/$host/$sub")) {
					$out[] = "$pages/$host/$sub";
				}
			}
		}
		return $out;
	}

	/** Consecutive GC passes that had to evict: a high streak means the cap is too small for the site. */
	public static function churn(array $previous, array $report): int {
		return ($report['evicted'] ?? 0) > 0 ? (int) ($previous['churn'] ?? 0) + 1 : 0;
	}

	/** Still over a cap after GC: new pages are not stored until the next pass frees room. */
	public static function isFull(array $report, int $maxFiles, int $maxBytes): bool {
		return ($report['files'] ?? 0) > $maxFiles || ($report['bytes'] ?? 0) > $maxBytes;
	}
}
