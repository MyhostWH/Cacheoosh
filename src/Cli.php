<?php
declare(strict_types=1);

namespace MyHost\MyCache;

use MyHost\MyCache\Admin\Rest;
use MyHost\MyCache\Cache\Purger;
use MyHost\MyCache\Optimize\DbCleanup;
use MyHost\MyCache\Serve\Installer;

/**
 * Manage MyCache from the command line.
 *
 * ## EXAMPLES
 *
 *     wp mycache status
 *     wp mycache purge
 *     wp mycache purge https://example.com/about/
 */
final class Cli {

	public static function register(): void {
		\WP_CLI::add_command('mycache', self::class);
	}

	/**
	 * Show cache status and disk usage.
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 */
	public function status(array $args, array $assoc): void {
		$st = Rest::status();
		$disk = get_option('mycache_disk_report');
		$row = [
			'enabled' => $st['enabled'],
			'serve_path' => $st['serve_path'],
			'dropin' => $st['dropin'],
			'files' => $st['files'],
			'bytes' => $st['bytes'],
			'queue' => $st['queue'],
			'full' => is_array($disk) && !empty($disk['full']),
		];
		if ('json' === ($assoc['format'] ?? 'table')) {
			\WP_CLI::line((string) wp_json_encode($row));
			return;
		}
		$row['bytes'] = size_format($row['bytes']) ?: '0 B';
		foreach ($row as $k => $v) {
			\WP_CLI::line(sprintf('%-11s %s', $k, is_bool($v) ? ($v ? 'yes' : 'no') : $v));
		}
	}

	/**
	 * Purge the whole cache, or one URL.
	 *
	 * [<url>]
	 * : A URL on this site. Omit to purge everything.
	 */
	public function purge(array $args): void {
		$url = (string) ($args[0] ?? '');
		if ('' === $url) {
			Purger::all(); // Runs at shutdown, then queues the key pages.
			\WP_CLI::success('Entire cache purged. Key pages queued for re-warm.');
			return;
		}
		if (!Purger::isOwnUrl($url)) {
			\WP_CLI::error('URL is not on this site.');
		}
		$n = Purger::purgeUrl($url);
		Preload::enqueue([$url], true);
		\WP_CLI::success("$n files purged.");
	}

	/** Queue the key pages and warm them now. */
	public function preload(): void {
		Preload::enqueue(Preload::defaultUrls(), true);
		Preload::run();
		\WP_CLI::success(sprintf('Preload ran. %d URLs left in the queue.', Preload::count()));
	}

	/** Turn the page cache on (writes the drop-in, config and rules). */
	public function enable(): void {
		$r = Installer::enable();
		foreach ($r['messages'] as $m) {
			\WP_CLI::line($m);
		}
		$r['ok'] ? \WP_CLI::success('Page cache on.') : \WP_CLI::error('Page cache could not be turned on.');
	}

	/** Turn the page cache off and remove its files. */
	public function disable(): void {
		Installer::disable();
		\WP_CLI::success('Page cache off.');
	}

	/** Run the hourly cleanup now (expired pages, disk caps). */
	public function gc(): void {
		Preload::gc();
		$r = (array) get_option('mycache_disk_report', []);
		\WP_CLI::success(sprintf('%d files, %s, %d pages evicted.', $r['files'] ?? 0, size_format($r['bytes'] ?? 0) ?: '0 B', $r['evicted'] ?? 0));
	}

	/**
	 * Database cleanup. Without a task, lists the counts.
	 *
	 * [<task>]
	 * : One of the cleanup tasks, or "all".
	 */
	public function db(array $args): void {
		$tasks = DbCleanup::tasks();
		$task = (string) ($args[0] ?? '');
		if ('' === $task) {
			foreach (array_keys($tasks) as $t) {
				\WP_CLI::line(sprintf('%-18s %d', $t, DbCleanup::count($t)));
			}
			return;
		}
		$run = 'all' === $task ? array_keys($tasks) : [$task];
		foreach ($run as $t) {
			if (!isset($tasks[$t])) {
				\WP_CLI::error("Unknown task: $t");
			}
			do {
				$before = DbCleanup::count($t);
				$left = DbCleanup::clean($t);
			} while ($left > 0 && $left < $before);
			\WP_CLI::line("$t: $left left");
		}
		\WP_CLI::success('Database cleanup done.');
	}
}
