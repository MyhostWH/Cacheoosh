<?php
declare(strict_types=1);

namespace MyHost\Cacheoosh\Admin;

use MyHost\Cacheoosh\Cache\Purger;
use MyHost\Cacheoosh\Preload;
use MyHost\Cacheoosh\Serve\Installer;
use MyHost\Cacheoosh\Settings;

/** Admin REST routes. Cookie auth requires the wp_rest nonce, so every route is CSRF-protected. */
final class Rest {

	public static function routes(): void {
		$can = static fn() => current_user_can((string) apply_filters('cacheoosh_capability', 'manage_options'));
		// cacheoosh_capability may hand purge and status to another role; settings, files and the database stay with admins.
		$light = ['/status', '/search-index', '/purge', '/preload', '/preload-clear', '/refresh'];
		$route = static fn(string $path, string $method, callable $cb) => register_rest_route('cacheoosh/v1', $path, [
			'methods' => $method,
			'callback' => $cb,
			'permission_callback' => in_array($path, $light, true) ? $can : static fn() => $can() && current_user_can('manage_options'),
		]);

		$route('/status', 'GET', static fn() => rest_ensure_response(self::status()));
		$route('/health', 'GET', static fn() => rest_ensure_response(Health::cache())); // Site Health's background test.
		$route('/search-index', 'GET', static function () {
			// REST runs in the site language; the index must match the labels this user sees.
			$switched = switch_to_locale(get_user_locale()); // switch_to_user_locale() needs WP 6.2.
			try {
				return rest_ensure_response(['items' => Admin::searchIndex()]);
			} finally {
				if ($switched) {
					restore_previous_locale();
				}
			}
		});
		$route('/db', 'GET', static fn() => rest_ensure_response(\MyHost\Cacheoosh\Optimize\DbCleanup::counts()));
		$route('/db', 'POST', static function (\WP_REST_Request $r) {
			$task = (string) $r->get_param('task');
			if (!isset(\MyHost\Cacheoosh\Optimize\DbCleanup::tasks()[$task])) {
				return rest_ensure_response(['ok' => false, 'messages' => [__('Unknown cleanup task.', 'cacheoosh')]]);
			}
			return rest_ensure_response(['ok' => true, 'remaining' => \MyHost\Cacheoosh\Optimize\DbCleanup::clean($task)]);
		});
		$route('/export', 'GET', static function () {
			$s = Settings::all();
			unset($s['enabled']);
			return rest_ensure_response($s);
		});
		$route('/reset', 'POST', static function () {
			$enabled = (bool) Settings::get('enabled');
			update_option(Settings::OPTION, array_replace(Settings::defaults(), ['enabled' => $enabled]), true);
			delete_option('cacheoosh_refresh_key'); // A new one is made on the next config write.
			if (!$enabled) {
				return rest_ensure_response(['ok' => true, 'messages' => [__('Settings reset to defaults.', 'cacheoosh')]]);
			}
			$res = Installer::enable();
			if ($res['ok'] || Installer::isOurDropin()) { // A failed write stopped serving and keeps the pages; the retry that succeeds purges them.
				Purger::all(); // Pages built with the old settings must go: enable() already stored the new config hash.
			}
			return rest_ensure_response($res);
		});
		$route('/preload', 'POST', static function () {
			Preload::unpause();
			Preload::enqueue(Preload::defaultUrls(), true);
			$r = Preload::run();
			return rest_ensure_response(['ok' => 'ran' === $r['state'] && '' === $r['paused'], 'messages' => [Preload::summary($r)]]);
		});
		$route('/gc', 'POST', static function () {
			Preload::gc();
			return rest_ensure_response(['ok' => true, 'messages' => [__('Cleanup finished.', 'cacheoosh')]]);
		});
		$route('/preload-clear', 'POST', static function () {
			Preload::clear();
			return rest_ensure_response(['ok' => true, 'messages' => [__('Preload queue cleared.', 'cacheoosh')]]);
		});
		$route('/check', 'POST', static function (\WP_REST_Request $r) {
			$url = esc_url_raw((string) $r->get_param('url'));
			if (!Purger::isOwnUrl($url)) {
				return rest_ensure_response(['ok' => false, 'messages' => [__('Enter a URL on this site.', 'cacheoosh')]]);
			}
			$start = microtime(true);
			// Raw bytes as a browser receives them: compressed, not decoded.
			$res = wp_remote_get($url, ['timeout' => 20, 'redirection' => 0, 'limit_response_size' => MB_IN_BYTES, 'decompress' => false, 'headers' => ['Accept-Encoding' => 'br, gzip']]);
			$ms = (int) round((microtime(true) - $start) * 1000);
			$header = is_wp_error($res) ? '' : (string) wp_remote_retrieve_header($res, 'x-cacheoosh-cache');
			$state = is_wp_error($res) ? $res->get_error_message() : ($header ?: __('no X-Cacheoosh-Cache header (debug header off, or not served by WordPress)', 'cacheoosh'));
			$age = is_wp_error($res) ? '' : (string) wp_remote_retrieve_header($res, 'age');
			return rest_ensure_response([
				'ok' => true,
				/* translators: 1: URL, 2: cache state such as HIT-FAST */
				'messages' => [sprintf(__('%1$s → %2$s', 'cacheoosh'), $url, $state)],
				'state' => $header,
				'encoding' => is_wp_error($res) ? '' : (string) wp_remote_retrieve_header($res, 'content-encoding'),
				// The body is cut at 1 MB; the header knows the real size when the server sends it.
				'bytes' => is_wp_error($res) ? 0 : max(strlen((string) wp_remote_retrieve_body($res)), (int) wp_remote_retrieve_header($res, 'content-length')),
				'error' => is_wp_error($res) ? $res->get_error_message() : '',
				'ms' => $ms,
				'age' => '' === $age ? null : (int) $age,
			]);
		});
		$route('/refresh', 'POST', static function () {
			$full = Preload::gc(); // The hourly cleanup, now: it also measures the cache.
			return rest_ensure_response(['ok' => true, 'messages' => [$full ? __('Counts updated.', 'cacheoosh') : __('The cache is too large to count in one go. The counts shown are from the last full count; the next cleanup continues counting.', 'cacheoosh')]]);
		});
		$route('/settings', 'POST', [self::class, 'saveSettings']);
		// Deletes everything: never widened by the cacheoosh_capability filter.
		register_rest_route('cacheoosh/v1', '/forget', [
			'methods' => 'POST',
			'callback' => static function () {
				\MyHost\Cacheoosh\Plugin::forget();
				return rest_ensure_response(['ok' => true]);
			},
			'permission_callback' => static fn() => current_user_can('manage_options') && current_user_can('activate_plugins'),
		]);
		$route('/wizard', 'POST', static function (\WP_REST_Request $r) {
			$level = (string) $r->get_param('level');
			if (!in_array($level, ['safe', 'rec', 'manual', 'close'], true)) {
				return rest_ensure_response(['ok' => false, 'messages' => [__('Unknown setup choice. Nothing was changed.', 'cacheoosh')]]);
			}
			update_option('cacheoosh_wizard_done', '1', false);
			if (isset(Admin::LEVELS[$level])) {
				$s = Settings::update(array_fill_keys(Admin::LEVELS[$level], true)); // Only ever switches on.
				if ($s['enabled']) {
					Purger::all(); // Rerun on a live cache: pages must pick up the new settings.
				}
			}
			return rest_ensure_response(['ok' => true]);
		});
		$route('/mode', 'POST', static function (\WP_REST_Request $r) {
			$mode = (string) $r->get_param('mode');
			if (!in_array($mode, ['turbo', 'fast', 'off'], true)) {
				return new \WP_Error('cacheoosh_mode', __('Unknown mode.', 'cacheoosh'), ['status' => 400]);
			}
			if ('off' === $mode) {
				Installer::disable();
				return rest_ensure_response(['ok' => true, 'messages' => [__('Page cache disabled and all Cacheoosh files removed.', 'cacheoosh')]]);
			}
			Settings::update(['turbo' => 'turbo' === $mode]);
			return rest_ensure_response(Installer::enable());
		});
		$route('/enable', 'POST', static fn() => rest_ensure_response(Installer::enable()));
		$route('/disable', 'POST', static function () {
			Installer::disable();
			return rest_ensure_response(['ok' => true, 'messages' => [__('Page cache disabled and all Cacheoosh files removed.', 'cacheoosh')]]);
		});
		$route('/purge', 'POST', static function (\WP_REST_Request $r) {
			$url = esc_url_raw((string) $r->get_param('url'));
			if ('' !== $url && !Purger::isOwnUrl($url)) {
				return rest_ensure_response(['ok' => false, 'messages' => [__('Only addresses on this site can be purged.', 'cacheoosh')]]);
			}
			if ('' !== $url) {
				$n = Purger::purgeUrl($url);
				Preload::enqueue([$url], true);
				/* translators: %d: number of files */
				return rest_ensure_response(['ok' => true, 'messages' => [sprintf(_n('%d file purged.', '%d files purged.', $n, 'cacheoosh'), $n)]]);
			}
			Purger::all(); // At shutdown, then re-warms the key pages.
			return rest_ensure_response(['ok' => true, 'messages' => [__('Entire cache purged. Key pages will be re-warmed.', 'cacheoosh')]]);
		});
	}

	public static function saveSettings(\WP_REST_Request $r): \WP_REST_Response {
		$input = (array) $r->get_json_params();
		unset($input['enabled']); // Only /enable and /disable change this.
		$old = Settings::sanitize(Settings::all());
		$s = Settings::update($input);
		if ($s['enabled']) {
			$res = Installer::enable(); // Rewrites config and rules for the new settings.
			if (($res['ok'] || Installer::isOurDropin()) && self::changesPages($old, $s)) { // A failed write stopped serving and keeps the pages; the retry that succeeds purges them.
				Purger::all();
			}
			return rest_ensure_response($res);
		}
		return rest_ensure_response(['ok' => true, 'messages' => [__('Settings saved.', 'cacheoosh')]]);
	}

	/**
	 * Whether a settings save must purge: true unless every changed key is one that never reaches
	 * a cached page or the drop-in config (preload, disk limits, admin-only). Unknown keys purge.
	 */
	public static function changesPages(array $old, array $new): bool {
		$quiet = ['preload', 'preload_mode', 'preload_rate', 'preload_refresh', 'max_files', 'max_mb', 'revisions', 'heartbeat_admin', 'heartbeat_editor'];
		foreach ($new as $key => $value) {
			if (!in_array($key, $quiet, true) && (!array_key_exists($key, $old) || $old[$key] !== $value)) {
				return true;
			}
		}
		return false;
	}

	/** @return array<string,mixed> */
	public static function status(): array {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$dropin = WP_CONTENT_DIR . '/advanced-cache.php';
		$report = (array) get_option('cacheoosh_disk_report', []); // Measured by the hourly cleanup: no folder walk on every admin page.
		return [
			'enabled' => (bool) Settings::get('enabled'),
			'serve_path' => (string) get_option('cacheoosh_serve_path', ''),
			'server' => sanitize_text_field(wp_unslash((string) ($_SERVER['SERVER_SOFTWARE'] ?? ''))),
			'php' => PHP_VERSION,
			'fs_direct' => 'direct' === get_filesystem_method([], WP_CONTENT_DIR),
			'content_writable' => wp_is_writable(WP_CONTENT_DIR),
			'htaccess_capable' => Installer::serverSupportsRules(),
			'wp_cache' => defined('WP_CACHE') && WP_CACHE,
			'dropin' => !is_file($dropin) ? 'missing' : (Installer::isOurDropin() ? 'ours' : 'foreign'),
			'gzip' => function_exists('gzencode'),
			'lscwp' => defined('LSCWP_V'),
			'pages' => (int) ($report['pages'] ?? 0),
			'files' => (int) ($report['files'] ?? 0),
			'bytes' => (int) ($report['bytes'] ?? 0),
			'queue' => Preload::count(),
			'warmed' => Preload::warmedToday(),
			'paused' => (string) get_transient('cacheoosh_preload_pause'),
			'cron_disabled' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
		];
	}
}
