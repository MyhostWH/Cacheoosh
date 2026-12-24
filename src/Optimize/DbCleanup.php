<?php
declare(strict_types=1);

namespace MyHost\Cacheoosh\Optimize;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, PluginCheck.Security.DirectDB -- Own tables and core tables in bulk; table names come from $wpdb->prefix, every value goes through prepare() or (int).

/**
 * Database cleanup through core APIs only (no raw DELETE), in small time-boxed batches.
 */
final class DbCleanup {

	private const BATCH = 100;

	/** @return array<string,string> task => label */
	public static function tasks(): array {
		$tasks = [
			'revisions' => __('Post revisions', 'cacheoosh'),
			'auto_drafts' => __('Auto-drafts', 'cacheoosh'),
			'trashed_posts' => __('Trashed posts', 'cacheoosh'),
			'spam_comments' => __('Spam comments', 'cacheoosh'),
			'trashed_comments' => __('Trashed comments', 'cacheoosh'),
			'expired_transients' => __('Expired transients', 'cacheoosh'),
		];
		if (self::wooSessionsTable()) {
			$tasks['woo_sessions'] = __('Expired WooCommerce sessions', 'cacheoosh');
		}
		return $tasks;
	}

	/** @return array<string,int> */
	public static function counts(): array {
		$out = [];
		foreach (array_keys(self::tasks()) as $task) {
			$out[$task] = self::count($task);
		}
		return $out;
	}

	public static function count(string $task): int {
		global $wpdb;
		$now = time();
		return (int) match ($task) {
			'revisions' => self::revisionCount(),
			'auto_drafts' => $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'auto-draft' AND post_date < DATE_SUB(NOW(), INTERVAL 7 DAY)"),
			'trashed_posts' => $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'trash'"),
			'spam_comments' => $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved = 'spam'"),
			'trashed_comments' => $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved = 'trash'"),
			'expired_transients' => $wpdb->get_var($wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->options} WHERE (option_name LIKE %s OR option_name LIKE %s) AND option_value < %d",
				$wpdb->esc_like('_transient_timeout_') . '%',
				$wpdb->esc_like('_site_transient_timeout_') . '%',
				$now
			)),
			'woo_sessions' => self::wooSessionsTable() ? $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_sessions WHERE session_expiry < %d", $now)) : 0,
			default => 0,
		};
	}

	/** Clean one batch (at most ~10 s). Returns the remaining count. */
	public static function clean(string $task): int {
		global $wpdb;
		$deadline = microtime(true) + 10;
		$ids = static fn(string $sql): array => array_map('intval', (array) $wpdb->get_col($sql . ' LIMIT ' . self::BATCH));

		switch ($task) {
			case 'revisions':
				// shortcut: revisions another plugin refuses to delete are retried each batch; the admin loop stops when a batch makes no progress.
				foreach (self::revisionCandidates(self::BATCH) as $id) {
					if (microtime(true) > $deadline) {
						break;
					}
					wp_delete_post_revision($id);
				}
				break;
			case 'auto_drafts':
			case 'trashed_posts':
				$status = 'auto_drafts' === $task ? 'auto-draft' : 'trash';
				foreach ($ids($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_status = %s" . ('auto-draft' === $status ? ' AND post_date < DATE_SUB(NOW(), INTERVAL 7 DAY)' : ''), $status)) as $id) {
					if (microtime(true) > $deadline) {
						break;
					}
					wp_delete_post($id, true);
				}
				break;
			case 'spam_comments':
			case 'trashed_comments':
				$status = 'spam_comments' === $task ? 'spam' : 'trash';
				foreach ($ids($wpdb->prepare("SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved = %s", $status)) as $id) {
					if (microtime(true) > $deadline) {
						break;
					}
					wp_delete_comment($id, true);
				}
				break;
			case 'expired_transients':
				delete_expired_transients(true);
				break;
			case 'woo_sessions':
				if (class_exists('WC_Session_Handler')) {
					(new \WC_Session_Handler())->cleanup_sessions();
				}
				break;
		}
		return self::count($task);
	}

	/**
	 * Post types whose revision history is design data, never cleaned: the Site Editor
	 * (global styles, templates, navigation, patterns, Additional CSS). Same list as Log Broom.
	 * The filter can only add types.
	 * @return list<string>
	 */
	public static function protectedTypes(): array {
		$defaults = ['wp_global_styles', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_block', 'custom_css'];
		$extra = apply_filters('cacheoosh_db_protected_types', $defaults);
		$types = array_merge($defaults, is_array($extra) ? array_filter($extra, 'is_string') : []);
		return array_values(array_unique(array_filter(array_map('sanitize_key', $types))));
	}

	/**
	 * FROM/WHERE for deletable revisions: not autosaves, parent not a protected type and not an
	 * Elementor Kit (Site Settings: global colours, fonts, theme style). Orphan revisions match.
	 */
	private static function revisionFrom(): string {
		global $wpdb;
		$types = self::protectedTypes();
		return $wpdb->prepare(
			"FROM {$wpdb->posts} r LEFT JOIN {$wpdb->posts} p ON p.ID = r.post_parent
			WHERE r.post_type = 'revision' AND r.post_name NOT LIKE %s
			AND (p.ID IS NULL OR (p.post_type NOT IN (" . implode(',', array_fill(0, count($types), '%s')) . ")
				AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '_elementor_template_type' AND m.meta_value = 'kit')))",
			array_merge(['%' . $wpdb->esc_like('-autosave-v1')], $types)
		);
	}

	/** Revision counts per parent, above the "keep N" setting. @return array<int,int> parent => count */
	private static function revisionParents(int $keep): array {
		global $wpdb;
		$rows = $wpdb->get_results($wpdb->prepare('SELECT r.post_parent AS pid, COUNT(*) AS c ' . self::revisionFrom() . ' GROUP BY r.post_parent HAVING c > %d', $keep));
		return array_column(array_map(static fn($r) => [(int) $r->pid, (int) $r->c], (array) $rows), 1, 0);
	}

	private static function keep(): int {
		return max(0, (int) \MyHost\Cacheoosh\Settings::get('revisions'));
	}

	private static function revisionCount(): int {
		global $wpdb;
		$keep = self::keep();
		if (0 === $keep) {
			return (int) $wpdb->get_var('SELECT COUNT(*) ' . self::revisionFrom());
		}
		return array_sum(array_map(static fn(int $c) => $c - $keep, self::revisionParents($keep)));
	}

	/**
	 * Revision IDs safe to delete, oldest first; with a "keep N" setting the newest N per post stay.
	 * @return list<int>
	 */
	public static function revisionCandidates(int $limit): array {
		global $wpdb;
		$keep = self::keep();
		$from = self::revisionFrom();
		$sqlLimit = min($limit, 1000000);
		if (0 === $keep) {
			return array_map('intval', (array) $wpdb->get_col($wpdb->prepare("SELECT r.ID $from ORDER BY r.ID ASC LIMIT %d", $sqlLimit)));
		}
		$out = [];
		foreach (self::revisionParents($keep) as $pid => $count) {
			// Skip the newest $keep in SQL and fetch only as many as are still needed.
			$want = min($count - $keep, $sqlLimit - count($out));
			$ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare("SELECT r.ID $from AND r.post_parent = %d ORDER BY r.post_date DESC, r.ID DESC LIMIT %d OFFSET %d", $pid, $want, $keep)));
			$out = array_merge($out, $ids);
			if (count($out) >= $sqlLimit) {
				break;
			}
		}
		sort($out);
		return array_slice($out, 0, $limit);
	}

	private static function wooSessionsTable(): bool {
		global $wpdb;
		static $exists = null;
		return $exists ??= class_exists('WooCommerce') && (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->prefix . 'woocommerce_sessions'));
	}
}
