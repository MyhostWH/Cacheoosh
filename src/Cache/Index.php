<?php
declare(strict_types=1);

namespace MyHost\Cacheoosh\Cache;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, PluginCheck.Security.DirectDB -- Own tables and core tables in bulk; table names come from $wpdb->prefix, every value goes through prepare() or (int).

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
	private const TERMS_MAX = 200; // Terms have their own cap: a heavily tagged shop page stays tagged by its posts, not global.

	/** @var array<int,true> */
	private static array $posts = [];
	/** @var array<string,array<int,true>> 'c': lists comments of any post. 'l': lists posts of a type (typeTag()). */
	private static array $tags = [];

	public static function table(): string {
		return $GLOBALS['wpdb']->prefix . 'cacheoosh_cache_index';
	}

	public static function tagTable(): string {
		return $GLOBALS['wpdb']->prefix . 'cacheoosh_cache_tags';
	}

	/** Creates or upgrades the tables; cheap no-op when current. */
	public static function maybeInstall(): void {
		if (self::VERSION === get_option('cacheoosh_db_version') || get_transient('cacheoosh_db_retry')) {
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
		foreach ([self::table(), self::tagTable()] as $table) {
			if ($table !== $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)))) {
				set_transient('cacheoosh_db_retry', 1, HOUR_IN_SECONDS); // CREATE failed (permissions, disk): try again in an hour, not on every load.
				return;
			}
		}
		update_option('cacheoosh_db_version', self::VERSION, true); // Autoloaded: checked on every admin load.
	}

	public static function drop(): void {
		global $wpdb;
		$wpdb->query('DROP TABLE IF EXISTS ' . self::tagTable() . ', ' . self::table());
		delete_option('cacheoosh_db_version');
	}

	// ---- Collection -----------------------------------------------------------

	public static function register(): void {
		add_filter('the_posts', [self::class, 'onPosts'], 99);
		add_action('the_post', [self::class, 'onPost']);
		add_action('pre_get_posts', [self::class, 'onQuery']); // Fires even for get_posts(), which suppresses the_posts.
		add_action('parse_comment_query', [self::class, 'onCommentQuery']);
	}

	/** Object ID of the 'l' tag for a post type. */
	public static function typeTag(string $type): int {
		return crc32($type);
	}

	/**
	 * A secondary list (Latest Posts, query loops, builder post widgets) gains a post when one is published.
	 * ID-only and child-page queries are existence checks (Yoast schema, body_class()) run on every page, not lists.
	 * shortcut: lists built from an ID-only or child-page query are not tagged; tag them too if such lists go stale.
	 */
	public static function onQuery(mixed $q): void {
		if (!$q instanceof \WP_Query || !self::collecting() || $q->is_main_query() || $q->is_singular() || $q->get('post__in') || $q->get('fields') || $q->get('post_parent')) {
			return;
		}
		$global = Purger::globalTypes(); // Builders look up their templates on every page; those purge everything anyway.
		foreach ((array) ($q->get('post_type') ?: 'post') as $type) {
			if (('any' === $type || is_post_type_viewable((string) $type)) && !in_array($type, $global, true)) {
				self::$tags['l'][self::typeTag((string) $type)] = true;
			}
		}
	}

	/** Comments from any post (Latest Comments block, Recent Comments widget): a new approved comment changes this page. */
	public static function onCommentQuery(mixed $q): void {
		$v = $q instanceof \WP_Comment_Query ? $q->query_vars : [];
		if ($v && self::collecting() && empty($v['post_id']) && empty($v['post__in']) && empty($v['post_parent']) && empty($v['post_name'])) {
			self::$tags['c'][0] = true;
		}
	}

	private static function collecting(): bool {
		$d = $GLOBALS['cacheoosh_decision'] ?? null;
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

	/** @return array{list<int>,list<int>,array<string,list<int>>} Post IDs, term IDs and other tags seen in this request. */
	public static function collected(): array {
		$terms = [];
		if (did_action('wp') && (is_category() || is_tag() || is_tax())) {
			$terms[(int) get_queried_object_id()] = true;
		}
		// Terms of the posts shown, so renaming or editing one purges the pages that print it.
		$posts = array_keys(self::$posts);
		if (count($posts) <= self::GLOBAL_ABOVE) {
			$byType = [];
			foreach ($posts as $id) {
				$byType[(string) get_post_type($id)][] = $id;
			}
			foreach ($byType as $type => $ids) {
				$taxes = array_filter(get_object_taxonomies($type), 'is_taxonomy_viewable');
				if (!$taxes) {
					continue;
				}
				update_object_term_cache($ids, $type); // One query for the posts not cached yet.
				foreach ($ids as $id) {
					foreach ($taxes as $tax) {
						$cached = get_object_term_cache($id, $tax);
						foreach (is_array($cached) ? $cached : [] as $t) {
							$terms[(int) $t->term_id] = true;
						}
					}
					if (count($terms) >= self::TERMS_MAX) {
						break 2; // shortcut: terms past the cap are not tagged, so editing one does not purge this page; raise TERMS_MAX if that matters.
					}
				}
			}
		}
		return [$posts, array_keys($terms), array_map('array_keys', self::$tags)];
	}

	public static function reset(): void {
		self::$posts = self::$tags = [];
	}

	// ---- Storage --------------------------------------------------------------

	/**
	 * @param list<int> $posts
	 * @param list<int> $terms
	 * @param bool      $visit    A visitor caused this save (preload saves don't count toward popularity).
	 * @param int       $storedAt The page file's mtime (short-life pages are backdated), so refresh and prune follow the real expiry.
	 * @param array<string,list<int>> $tags Other tags by kind, from collected().
	 */
	public static function record(Decision $d, string $url, array $posts, array $terms, bool $visit = true, int $storedAt = 0, array $tags = []): void {
		global $wpdb;
		$hash = sha1((string) $d->dir);
		$wpdb->query($wpdb->prepare(
			'INSERT INTO ' . self::table() . ' (path_hash, url, stored_at, hits) VALUES (%s, %s, %s, %d) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id), url = VALUES(url), stored_at = VALUES(stored_at), hits = hits + VALUES(hits)',
			$hash, $url, gmdate('Y-m-d H:i:s', $storedAt ?: time()), (int) $visit
		));
		$id = (int) $wpdb->insert_id; // The existing row's id too, via LAST_INSERT_ID(id).
		if (!$id) {
			return;
		}
		// Tags add up: variants (mobile, query, cookie) share this row and may show other posts. Purge and prune drop them.
		$rows = [];
		if (count($posts) > self::GLOBAL_ABOVE) {
			$rows[] = $wpdb->prepare('(%d,%s,%d)', $id, 'g', 0);
		} else {
			foreach (array_unique($posts) as $p) {
				$rows[] = $wpdb->prepare('(%d,%s,%d)', $id, 'p', $p);
			}
			foreach (array_slice(array_unique($terms), 0, self::TERMS_MAX) as $t) {
				$rows[] = $wpdb->prepare('(%d,%s,%d)', $id, 't', $t);
			}
		}
		foreach ($tags as $kind => $objects) {
			foreach ($objects as $o) {
				$rows[] = $wpdb->prepare('(%d,%s,%d)', $id, (string) $kind, $o);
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
	public static function peekUrls(array $posts, array $terms, array $tags = []): array {
		return array_column(self::find($posts, $terms, $tags), 'url');
	}

	/**
	 * Pages showing a list of this kind ('l' posts of a type, 'c' recent comments), most visited first.
	 * $limit 0 = all. With $take their tags are dropped (the pages are being purged).
	 * @return list<string>
	 */
	public static function listUrls(string $kind, array $objects, int $limit, bool $take): array {
		global $wpdb;
		$objects = array_map('intval', $objects);
		if (!$objects) {
			return [];
		}
		// IDs cast to int; $limit is an int.
		$rows = (array) $wpdb->get_results($wpdb->prepare('SELECT DISTINCT i.id, i.url, i.hits FROM ' . self::table() . ' i JOIN ' . self::tagTable() . ' t ON t.entry_id = i.id WHERE t.kind = %s AND t.object_id IN (' . implode(',', $objects) . ') ORDER BY i.hits DESC', $kind) . ($limit > 0 ? ' LIMIT ' . $limit : ''), ARRAY_A);
		if ($take) {
			self::untag(array_column($rows, 'id'));
		}
		return array_column($rows, 'url');
	}

	/** A page that is gone: drop its row and tags. */
	public static function forgetUrl(string $url): void {
		global $wpdb;
		$ids = (array) $wpdb->get_col($wpdb->prepare('SELECT id FROM ' . self::table() . ' WHERE url = %s', $url));
		if ($ids) {
			self::untag($ids);
			$wpdb->query('DELETE FROM ' . self::table() . ' WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')'); // IDs cast to int.
		}
	}

	/** URLs showing these objects; their tags are dropped (the page is being purged), the row and its visit count stay. */
	public static function takeUrls(array $posts, array $terms, array $tags = []): array {
		$rows = self::find($posts, $terms, $tags);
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
	private static function find(array $posts, array $terms, array $tags = []): array {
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
		foreach ($tags as $kind => $objects) {
			if ($objects) {
				$or[] = $wpdb->prepare('(t.kind = %s AND t.object_id IN (' . implode(',', array_map('intval', $objects)) . '))', (string) $kind);
			}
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
		if (self::VERSION === get_option('cacheoosh_db_version')) {
			$wpdb->query('TRUNCATE TABLE ' . self::tagTable()); // Visit counts stay: they pick the pages whose phone copy preload warms.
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
