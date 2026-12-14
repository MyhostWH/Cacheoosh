<?php
declare(strict_types=1);

namespace MyHost\MyCache\Cache;

/**
 * Which cached pages show which posts and terms, so an edit purges every page that shows it
 * (loops, related products, builder widgets), not just the guessed URL set.
 *
 * Collected from the_posts (all queries) and the_post (loops built from get_posts or IDs),
 * written only when Store actually stored the page.
 */
final class Index {

	private const VERSION = '3';
	private const GLOBAL_ABOVE = 200;

	/** @var array<int,true> */
	private static array $posts = [];

	public static function table(): string {
		return $GLOBALS['wpdb']->prefix . 'mycache_cache_index';
	}

	public static function tagTable(): string {
		return $GLOBALS['wpdb']->prefix . 'mycache_cache_tags';
	}

	/** Creates or upgrades the tables; cheap no-op when current. */
	public static function maybeInstall(): void {
		if (self::VERSION === get_option('mycache_db_version')) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		// Keyed by a hash of host+path: decoded Hebrew paths are too long for a utf8mb4 index.
		dbDelta('CREATE TABLE ' . self::table() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			path_hash char(40) NOT NULL,
			url text NOT NULL,
			stored_at datetime NOT NULL,
			hits int(10) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY path_hash (path_hash),
			KEY stored_at (stored_at),
			KEY hits (hits)
		) $charset;");
		dbDelta('CREATE TABLE ' . self::tagTable() . " (
			entry_id bigint(20) unsigned NOT NULL,
			kind char(1) NOT NULL,
			object_id bigint(20) unsigned NOT NULL,
			PRIMARY KEY  (entry_id,kind,object_id),
			KEY object (kind,object_id)
		) $charset;");
		update_option('mycache_db_version', self::VERSION, true); // Autoloaded: checked on every admin load.
	}

	public static function drop(): void {
		global $wpdb;
		$wpdb->query('DROP TABLE IF EXISTS ' . self::tagTable() . ', ' . self::table());
		delete_option('mycache_db_version');
	}

	// ---- Collection -----------------------------------------------------------

	public static function register(): void {
		add_filter('the_posts', [self::class, 'onPosts'], 99);
		add_action('the_post', [self::class, 'onPost']);
	}

	private static function collecting(): bool {
		$d = $GLOBALS['mycache_decision'] ?? null;
		return $d instanceof Decision && '' === $d->reason;
	}

	/** @param mixed $posts */
	public static function onPosts($posts) {
		if (is_array($posts) && self::collecting()) {
			$ids = array_filter($posts, 'is_numeric');
			if ($ids && function_exists('_prime_post_caches')) {
				_prime_post_caches(array_map('intval', $ids), false, false); // One query for ID-only result sets.
			}
			foreach ($posts as $p) {
				self::add(is_object($p) ? $p : get_post((int) $p));
			}
		}
		return $posts;
	}

	/** @param mixed $post */
	public static function onPost($post): void {
		if (self::collecting()) {
			self::add($post);
		}
	}

	/** Only viewable content: plugin internals (ACF field groups, templates) never purge pages by tag. */
	private static function add(mixed $post): void {
		static $viewable = [];
		if (!$post instanceof \WP_Post || !$post->ID) {
			return;
		}
		if ($viewable[$post->post_type] ??= is_post_type_viewable($post->post_type)) {
			self::$posts[$post->ID] = true;
		}
	}

	/** @return array{list<int>,list<int>} Post IDs and term IDs seen in this request. */
	public static function collected(): array {
		$terms = [];
		if (did_action('wp') && (is_category() || is_tag() || is_tax())) {
			$terms[(int) get_queried_object_id()] = true;
		}
		return [array_keys(self::$posts), array_keys($terms)];
	}

	public static function reset(): void {
		self::$posts = [];
	}

	// ---- Storage --------------------------------------------------------------

	/**
	 * @param list<int> $posts
	 * @param list<int> $terms
	 * @param bool      $visit    A visitor caused this save (preload saves don't count toward popularity).
	 * @param int       $storedAt The page file's mtime (short-life pages are backdated), so refresh and prune follow the real expiry.
	 */
	public static function record(Decision $d, string $url, array $posts, array $terms, bool $visit = true, int $storedAt = 0): void {
		global $wpdb;
		$hash = sha1((string) $d->dir);
		$wpdb->query($wpdb->prepare(
			'INSERT INTO ' . self::table() . ' (path_hash, url, stored_at, hits) VALUES (%s, %s, %s, %d) ON DUPLICATE KEY UPDATE url = VALUES(url), stored_at = VALUES(stored_at), hits = hits + VALUES(hits)',
			$hash, $url, gmdate('Y-m-d H:i:s', $storedAt ?: time()), (int) $visit
		));
		$id = (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . self::table() . ' WHERE path_hash = %s', $hash));
		if (!$id) {
			return;
		}
		$wpdb->delete(self::tagTable(), ['entry_id' => $id], ['%d']);
		$rows = [];
		if (count($posts) + count($terms) > self::GLOBAL_ABOVE) {
			$rows[] = $wpdb->prepare('(%d,%s,%d)', $id, 'g', 0);
		} else {
			foreach (array_unique($posts) as $p) {
				$rows[] = $wpdb->prepare('(%d,%s,%d)', $id, 'p', $p);
			}
			foreach (array_unique($terms) as $t) {
				$rows[] = $wpdb->prepare('(%d,%s,%d)', $id, 't', $t);
			}
		}
		if ($rows) {
			$wpdb->query('INSERT IGNORE INTO ' . self::tagTable() . ' (entry_id, kind, object_id) VALUES ' . implode(',', $rows));
		}
	}

	/**
	 * URLs of pages showing any of these posts or terms, plus "global" pages. Read-only.
	 * @return list<string>
	 */
	public static function peekUrls(array $posts, array $terms): array {
		return array_column(self::find($posts, $terms), 'url');
	}

	/** URLs showing these objects; their tags are dropped (the page is being purged), the row and its visit count stay. */
	public static function takeUrls(array $posts, array $terms): array {
		$rows = self::find($posts, $terms);
		self::untag(array_column($rows, 'id'));
		return array_column($rows, 'url');
	}

	/** Drop the tags of these entries: one query per 1000 IDs, not one per entry. */
	private static function untag(array $ids): void {
		global $wpdb;
		foreach (array_chunk(array_map('intval', $ids), 1000) as $chunk) {
			$wpdb->query('DELETE FROM ' . self::tagTable() . ' WHERE entry_id IN (' . implode(',', $chunk) . ')'); // IDs cast to int.
		}
	}

	/** @return list<string> Visited pages, most visited first: what preload re-warms. */
	public static function popular(int $limit): array {
		global $wpdb;
		return array_map('strval', (array) $wpdb->get_col($wpdb->prepare('SELECT url FROM ' . self::table() . ' WHERE hits > 0 ORDER BY hits DESC, stored_at DESC LIMIT %d', $limit)));
	}

	/** @return list<string> Pages visited more than once whose copy expires within $window seconds. */
	public static function dueForRefresh(int $ttl, int $window, int $limit): array {
		global $wpdb;
		$now = time();
		return array_map('strval', (array) $wpdb->get_col($wpdb->prepare(
			'SELECT url FROM ' . self::table() . ' WHERE hits >= 2 AND stored_at BETWEEN %s AND %s ORDER BY hits DESC LIMIT %d',
			gmdate('Y-m-d H:i:s', $now - $ttl), gmdate('Y-m-d H:i:s', $now - $ttl + $window), $limit
		)));
	}

	/** @return list<array{id:string,url:string}> */
	private static function find(array $posts, array $terms): array {
		global $wpdb;
		$or = ["t.kind = 'g'"];
		$posts = array_filter(array_map('intval', $posts));
		$terms = array_filter(array_map('intval', $terms));
		if ($posts) {
			$or[] = "(t.kind = 'p' AND t.object_id IN (" . implode(',', $posts) . '))';
		}
		if ($terms) {
			$or[] = "(t.kind = 't' AND t.object_id IN (" . implode(',', $terms) . '))';
		}
		// IDs are cast to int above.
		return (array) $wpdb->get_results('SELECT DISTINCT i.id, i.url FROM ' . self::table() . ' i JOIN ' . self::tagTable() . ' t ON t.entry_id = i.id WHERE ' . implode(' OR ', $or), ARRAY_A);
	}

	public static function forget(int $id): void {
		global $wpdb;
		$wpdb->delete(self::tagTable(), ['entry_id' => $id], ['%d']);
		$wpdb->delete(self::table(), ['id' => $id], ['%d']);
	}

	public static function truncate(): void {
		global $wpdb;
		if (self::VERSION === get_option('mycache_db_version')) {
			$wpdb->query('TRUNCATE TABLE ' . self::tagTable()); // Visit counts stay: preload re-warms by them.
		}
	}

	/** Expired pages lose their tags; rows (visit counts) are kept 7 days after the page expires. */
	public static function prune(int $ttl): void {
		global $wpdb;
		$old = (array) $wpdb->get_col($wpdb->prepare('SELECT DISTINCT t.entry_id FROM ' . self::tagTable() . ' t JOIN ' . self::table() . ' i ON i.id = t.entry_id WHERE i.stored_at < %s LIMIT 1000', gmdate('Y-m-d H:i:s', time() - $ttl - HOUR_IN_SECONDS)));
		self::untag($old);
		// Rows of live pages must stay (targeted purge needs them): never before the page itself expires.
		$keep = max(WEEK_IN_SECONDS, $ttl + HOUR_IN_SECONDS);
		$wpdb->query($wpdb->prepare('DELETE FROM ' . self::table() . ' WHERE stored_at < %s LIMIT 5000', gmdate('Y-m-d H:i:s', time() - $keep)));
	}
}
