<?php
declare(strict_types=1);

namespace MyHost\Cacheoosh\Serve;

use MyHost\Cacheoosh\Cache\FileStore;
use MyHost\Cacheoosh\Plugin;
use MyHost\Cacheoosh\Preload;
use MyHost\Cacheoosh\Settings;

/**
 * Enable / disable the page cache. Every file we touch is marker- or signature-checked;
 * foreign files are never modified.
 */
final class Installer {

	public const DROPIN_SIGNATURE = 'Cacheoosh advanced-cache';
	public const WPCONFIG_LINE = "define( 'WP_CACHE', true ); // Added by Cacheoosh";
	private const MARK_BEGIN = '# BEGIN Cacheoosh';
	/**
	 * .htaccess blocks other cache plugins leave behind when removed without being deactivated first: they can
	 * serve that plugin's stale cache files before our rules, or keep PHP running after visitors leave (noabort).
	 * Block marker (regex) => the plugin that owns it; removed only while that plugin is not active.
	 */
	private const LEFTOVER_BLOCKS = [
		'(NON_)?LSCACHE' => 'litespeed-cache/litespeed-cache.php',
		'WP Rocket' => 'wp-rocket/wp-rocket.php',
		'W3TC[^\r\n]*' => 'w3-total-cache/w3-total-cache.php',
		'WPSuperCache' => 'wp-super-cache/wp-cache.php',
		'(Gzip|LBC)?WpFastestCache' => 'wp-fastest-cache/wpFastestCache.php',
	];
	/** LiteSpeed loads a changed .htaccess on its own schedule (seconds to minutes): checked again in the background. */
	public const RECHECK_HOOK = 'cacheoosh_turbo_recheck';
	public const RECHECKS = 4;
	private const RECHECK_DELAYS = [1 => MINUTE_IN_SECONDS, 2 => 5 * MINUTE_IN_SECONDS, 3 => 15 * MINUTE_IN_SECONDS, 4 => 30 * MINUTE_IN_SECONDS];
	private const MARK_END = '# END Cacheoosh';

	/** @return array{ok:bool, messages:list<string>} */
	public static function enable(): array {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$msg = [];
		if (is_multisite()) {
			// One drop-in, wp-config.php, .htaccess and cache folder serve every site: a subsite admin must not control them.
			return self::fail(__('Cacheoosh does not support multisite networks yet.', 'cacheoosh'));
		}

		if ('direct' !== get_filesystem_method([], WP_CONTENT_DIR)) {
			return self::fail(__('Disk caching needs direct filesystem access, which this server does not allow.', 'cacheoosh'));
		}
		if (!wp_is_writable(WP_CONTENT_DIR)) {
			return self::fail(__('wp-content is not writable.', 'cacheoosh'));
		}
		if (defined('LSCWP_V')) {
			return self::fail(__('The LiteSpeed Cache plugin is active. Deactivate it first; two page caches break sites.', 'cacheoosh'));
		}
		$dropin = WP_CONTENT_DIR . '/advanced-cache.php';
		if (is_file($dropin) && !self::isOurDropin()) {
			return self::fail(sprintf(
				/* translators: %s: file path */
				__('Another page cache owns %s. Deactivate that plugin first; Cacheoosh will not run two page caches.', 'cacheoosh'),
				'wp-content/advanced-cache.php'
			));
		}

		$wasOn = (bool) Settings::get('enabled');
		$stopped = $wasOn && !self::isOurDropin(); // A failed write stopped serving and kept the pages (failWrite).
		Settings::update(['enabled' => true]);
		if (!self::writeConfig()) {
			return self::failWrite($wasOn, __('Could not write the cache configuration file.', 'cacheoosh'));
		}
		if (!FileStore::atomicWrite($dropin, (string) file_get_contents(CACHEOOSH_DIR . 'dropins/advanced-cache.php'))) {
			return self::failWrite($wasOn, __('Could not write wp-content/advanced-cache.php.', 'cacheoosh'));
		}

		// The constant stays defined after disable() took the line out earlier in this request.
		if ((!(defined('WP_CACHE') && WP_CACHE) || self::$removedWpCache) && !self::addWpCache()) {
			$msg[] = __('Add this line to wp-config.php, above "That\'s all, stop editing!":', 'cacheoosh') . ' ' . self::WPCONFIG_LINE;
		}

		if ($wasOn && Plugin::configStale()) {
			\MyHost\Cacheoosh\Cache\Purger::purgeAllNow(); // Before the hash says all is current: this request may be killed during the self-test, and nothing would purge later.
		}
		Plugin::rememberConfig(); // Before the self-test: pages are not saved while the config counts as stale (Store::reason).
		$msg[] = self::installRules();
		self::schedule();
		Plugin::rememberConfig(); // Again: the self-test may have turned gzip copies off.
		if ($stopped) {
			\MyHost\Cacheoosh\Cache\Purger::all(); // The kept pages may be from older settings: whoever retried, they go now.
		}
		return ['ok' => true, 'messages' => array_values(array_filter($msg))];
	}

	/** Remove everything we added. Settings are kept unless $forget. */
	public static function disable(bool $forget = false): void {
		self::removeRules();
		self::removeWpCache();
		if (self::isOurDropin()) {
			wp_delete_file(WP_CONTENT_DIR . '/advanced-cache.php');
		}
		Preload::clear();
		wp_clear_scheduled_hook('cacheoosh_gc');
		wp_unschedule_hook(\MyHost\Cacheoosh\Cache\Purger::REWARM_HOOK);
		wp_unschedule_hook(\MyHost\Cacheoosh\Cache\Purger::COMMENT_LISTS_HOOK);
		wp_unschedule_hook(self::RECHECK_HOOK);
		wp_unschedule_hook(\MyHost\Cacheoosh\Optimize\Fonts::HOOK);
		wp_unschedule_hook(\MyHost\Cacheoosh\Integrations\WooCommerce::SALE_HOOK); // Per-product events (with args).
		wp_unschedule_hook(\MyHost\Cacheoosh\Integrations\Multilingual::RATE_HOOK);
		delete_option('cacheoosh_gc_cursor');
		delete_option('cacheoosh_gc_ran');
		// Rename first: pages a time-boxed delete leaves behind must never be served after a re-enable.
		if (is_dir(FileStore::pages())) {
			@rename(FileStore::pages(), FileStore::root() . '/trash-' . bin2hex(random_bytes(4))); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic move, like FileStore::purgeAll().
		}
		FileStore::rmTree(FileStore::root(), microtime(true) + 20);
		@rmdir(dirname(FileStore::root())); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- wp-content/cache, only if empty.
		$forget ? delete_option(Settings::OPTION) : Settings::update(['enabled' => false]);
	}

	public static function schedule(): void {
		if (!wp_next_scheduled('cacheoosh_gc')) {
			wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', 'cacheoosh_gc');
		}
	}

	public static function writeConfig(): bool {
		$dir = FileStore::root() . '/config';
		$ok = self::writeConfigFile(Plugin::runtimeConfig());
		FileStore::atomicWrite($dir . '/index.php', "<?php\n// Silence is golden.\n");
		FileStore::atomicWrite(FileStore::root() . '/.htaccess', RulesBuilder::cacheDir(Plugin::runtimeConfig()['encodings'], (bool) Plugin::runtimeConfig()['mobile']) . "\n");
		return $ok;
	}

	/** @param array<string,mixed> $cfg */
	public static function writeConfigFile(array $cfg): bool {
		$file = FileStore::root() . '/config/config.php';
		$ok = FileStore::atomicWrite($file, "<?php\n// Generated by Cacheoosh. Do not edit.\nreturn " . var_export($cfg, true) . ";\n"); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- writes the config as PHP code, not debug output.
		if (function_exists('opcache_invalidate')) {
			@opcache_invalidate($file, true);
		}
		return $ok;
	}

	public static function isOurDropin(): bool {
		$file = WP_CONTENT_DIR . '/advanced-cache.php';
		return is_file($file) && str_contains((string) file_get_contents($file, false, null, 0, 200), self::DROPIN_SIGNATURE);
	}

	// ---- wp-config.php ----------------------------------------------------

	private static function wpConfigPath(): ?string {
		if (is_file(ABSPATH . 'wp-config.php')) {
			return ABSPATH . 'wp-config.php';
		}
		$up = dirname(ABSPATH) . '/wp-config.php';
		return is_file($up) && !is_file(dirname(ABSPATH) . '/wp-settings.php') ? $up : null;
	}

	private static function addWpCache(): bool {
		$file = self::wpConfigPath();
		if (!$file || !wp_is_writable($file)) {
			return false;
		}
		$src = (string) file_get_contents($file);
		if (str_contains($src, self::WPCONFIG_LINE)) {
			return true;
		}
		if (preg_match('~define\s*\(\s*[\'"]WP_CACHE[\'"]~', $src)) {
			return false; // Someone else defines WP_CACHE (probably false): don't fight it.
		}
		$new = self::withWpCache($src);
		if (null === $new) {
			return false;
		}
		// No backup copy: a leftover wp-config.php.cacheoosh-bak would be served as plain text. atomicWrite is all-or-nothing.
		return FileStore::atomicWrite($file, $new);
	}

	/** wp-config source with the WP_CACHE line, after a leading declare() (it must stay the first statement). */
	public static function withWpCache(string $src): ?string {
		$new = preg_replace('~^<\?php\s*((?:declare\s*\([^)]*\)\s*;[ \t]*\n?\s*)*)~i', "<?php\n$1" . self::WPCONFIG_LINE . "\n", $src, 1, $count);
		return 1 === $count && is_string($new) ? $new : null;
	}

	private static bool $removedWpCache = false;

	private static function removeWpCache(): void {
		$file = self::wpConfigPath();
		if (!$file || !wp_is_writable($file)) {
			return;
		}
		$src = (string) file_get_contents($file);
		if (str_contains($src, self::WPCONFIG_LINE)) {
			self::$removedWpCache = FileStore::atomicWrite($file, str_replace(self::WPCONFIG_LINE . "\n", '', $src));
		}
	}

	// ---- .htaccess ----------------------------------------------------------

	public static function serverSupportsRules(): bool {
		$sw = sanitize_text_field(wp_unslash((string) ($_SERVER['SERVER_SOFTWARE'] ?? '')));
		if ('' === $sw && 'cli' === PHP_SAPI) {
			// WP-CLI has no server name: an existing .htaccess means Apache/LiteSpeed. SelfTest rolls back if wrong.
			return is_file(self::htaccessPath());
		}
		return str_contains($sw, 'Apache') || str_contains($sw, 'LiteSpeed');
	}

	private static function htaccessPath(): string {
		require_once ABSPATH . 'wp-admin/includes/file.php'; // get_home_path() lives there; REST /disable does not load it.
		return (self::homeDir(ABSPATH, (string) get_option('home'), (string) get_option('siteurl')) ?? get_home_path()) . '.htaccess';
	}

	/**
	 * The site's root folder when WordPress may live in its own folder (/wp). get_home_path() works it out from the
	 * running script, which is right only inside wp-admin: REST, cron and WP-CLI got a wrong path. Null: cannot tell.
	 */
	public static function homeDir(string $abspath, string $home, string $siteurl): ?string {
		$abspath = rtrim(str_replace('\\', '/', $abspath), '/');
		$home = rtrim((string) wp_parse_url($home, PHP_URL_PATH), '/');
		$site = rtrim((string) wp_parse_url($siteurl, PHP_URL_PATH), '/');
		if (!str_starts_with($site . '/', $home . '/')) {
			return null;
		}
		$own = substr($site, strlen($home)); // '' or '/wp'.
		return str_ends_with($abspath, $own) ? substr($abspath, 0, strlen($abspath) - strlen($own)) . '/' : null;
	}

	/** Returns a status message. */
	private static function installRules(): string {
		// A new run: checks left from an earlier one stop (Installer::recheck compares the run).
		wp_unschedule_hook(self::RECHECK_HOOK);
		delete_option('cacheoosh_turbo_gave_up');
		$run = (int) get_option('cacheoosh_turbo_run', 0) + 1;
		update_option('cacheoosh_turbo_run', $run, false);
		if (!\MyHost\Cacheoosh\Settings::get('turbo')) {
			self::removeRules();
			update_option('cacheoosh_serve_path', 'dropin', false);
			return __('TURBO is off: pages are served by the PHP drop-in.', 'cacheoosh');
		}
		if (!self::serverSupportsRules()) {
			update_option('cacheoosh_serve_path', 'dropin', false);
			return __('Server does not read .htaccess (for example nginx): pages are served by the PHP drop-in.', 'cacheoosh');
		}
		$file = self::htaccessPath();
		if ((is_file($file) && !wp_is_writable($file)) || (!is_file($file) && !wp_is_writable(dirname($file)))) {
			update_option('cacheoosh_serve_path', 'dropin', false);
			return __('.htaccess is not writable: pages are served by the PHP drop-in.', 'cacheoosh');
		}
		$before = is_file($file) ? file_get_contents($file) : '';
		if (false === $before) { // Never write a file whose rules could not be read.
			update_option('cacheoosh_serve_path', 'dropin', false);
			return __('.htaccess is not readable: pages are served by the PHP drop-in.', 'cacheoosh');
		}
		$rest = self::stripLeftovers(self::stripBlock($before));
		$cfg = Plugin::runtimeConfig();
		if (self::isLiteSpeed()) {
			// OpenLiteSpeed ignores AddEncoding (gzip bytes without Content-Encoding), and rules LiteSpeed loads after the
			// self-test are never checked for it. LiteSpeed compresses pages itself, so the rules serve plain copies only.
			$cfg['encodings'] = [];
		}
		$block = self::MARK_BEGIN . "\n" . RulesBuilder::root($cfg) . "\n" . self::MARK_END . "\n\n";
		FileStore::atomicWrite($file, $block . $rest);

		$test = SelfTest::run();
		if ('error' === $test) {
			FileStore::atomicWrite($file, $before); // Site broke: restore at once.
			update_option('cacheoosh_serve_path', 'dropin', false);
			return __('The fast-path rules could not be verified, so they were removed. Pages are served by the PHP drop-in.', 'cacheoosh');
		}
		update_option('cacheoosh_serve_path', $test, false);
		if ('htaccess' !== $test && self::loadsRulesLater()) {
			// The drop-in already serves (HIT-FAST): the rules are fine, the server has not loaded them yet.
			wp_schedule_single_event(time() + self::RECHECK_DELAYS[1], self::RECHECK_HOOK, [1, $run]);
			return __('TURBO rules are written, but LiteSpeed has not loaded them yet (this can take a few minutes). Pages are served by the PHP drop-in meanwhile; Cacheoosh checks again and switches to TURBO by itself.', 'cacheoosh');
		}
		if ('htaccess' !== $test) {
			FileStore::atomicWrite($file, $rest); // Unused rules only add risk (and WP-CLI guesses Apache from any .htaccess).
			if (SelfTest::$phpHeaders) {
				return __('The site sends security headers (such as Content-Security-Policy or X-Frame-Options) from PHP. Only the PHP drop-in can repeat them on cached pages, so it serves them. To use TURBO, set these headers in the web server configuration instead.', 'cacheoosh');
			}
			if (SelfTest::$noHeaders && !self::isLiteSpeed()) {
				return __('TURBO needs the Apache module mod_headers, which this server does not have turned on. Ask your host to turn it on, then click TURBO again. Pages are served by the PHP drop-in meanwhile.', 'cacheoosh');
			}
			$msg = __('The web server did not serve from the fast-path rules, so they were removed. Pages are served by the PHP drop-in.', 'cacheoosh');
			/* translators: %s: value of the X-Cacheoosh-Cache header, or an error message */
			return '' === SelfTest::$got ? $msg : $msg . ' ' . sprintf(__('Test result: %s', 'cacheoosh'), SelfTest::$got);
		}
		return __('Fast path active: cached pages are served by the web server without PHP.', 'cacheoosh');
	}

	/** LiteSpeed serving the drop-in (so PHP and the cache work) without our rules yet. */
	private static function loadsRulesLater(): bool {
		return self::isLiteSpeed() && 'HIT-FAST' === SelfTest::$got && !SelfTest::$phpHeaders;
	}

	private static function isLiteSpeed(): bool {
		return str_contains(sanitize_text_field(wp_unslash((string) ($_SERVER['SERVER_SOFTWARE'] ?? ''))), 'LiteSpeed');
	}

	/** Background check after LiteSpeed was slow to load the rules: TURBO once it serves them, rules gone after the last try. */
	public static function recheck(int $n, int $run = 0): void {
		$file = self::htaccessPath();
		if (self::recheckStale($run) || !is_file($file) || !str_contains((string) file_get_contents($file), self::MARK_BEGIN)) {
			return; // Turned off, switched already, or the rules were changed since.
		}
		$test = SelfTest::run();
		if (self::recheckStale($run)) {
			return; // Changed by another request while the test ran (a few seconds).
		}
		if ('htaccess' === $test) {
			update_option('cacheoosh_serve_path', 'htaccess', false);
			return;
		}
		if ('error' !== $test && 'HIT-FAST' === SelfTest::$got && $n < self::RECHECKS) {
			wp_schedule_single_event(time() + self::RECHECK_DELAYS[$n + 1], self::RECHECK_HOOK, [$n + 1, $run]);
			return;
		}
		self::removeRules(); // Never loaded, or the site broke: back to the drop-in only.
		update_option('cacheoosh_serve_path', 'dropin', false);
		update_option('cacheoosh_turbo_gave_up', time(), false); // Shown on the dashboard (Health::turboWarning).
	}

	/** Cache or TURBO turned off, TURBO already on, or a newer setup run started: options read fresh, another request may have changed them. */
	private static function recheckStale(int $run): bool {
		foreach (['alloptions', 'notoptions', Settings::OPTION, 'cacheoosh_serve_path', 'cacheoosh_turbo_run'] as $key) {
			wp_cache_delete($key, 'options');
		}
		return !Settings::get('enabled') || !Settings::get('turbo') || 'htaccess' === get_option('cacheoosh_serve_path') || $run !== (int) get_option('cacheoosh_turbo_run', 0);
	}

	private static function removeRules(): void {
		$file = self::htaccessPath();
		if (is_file($file) && wp_is_writable($file)) {
			$src = (string) file_get_contents($file);
			if (str_contains($src, self::MARK_BEGIN)) {
				FileStore::atomicWrite($file, self::stripBlock($src));
			}
		}
		delete_option('cacheoosh_serve_path');
	}

	private static function stripLeftovers(string $src): string {
		$active = array_map('basename', (array) get_option('active_plugins', [])); // By file name: the folder may be renamed.
		foreach (self::LEFTOVER_BLOCKS as $mark => $plugin) {
			if (!in_array(basename($plugin), $active, true)) {
				// WP Rocket adds its version to the BEGIN line only.
				$src = preg_replace('~^# BEGIN (' . $mark . ')[^\r\n]*\R.*?^# END \1[^\r\n]*\R*~ms', '', $src) ?? $src; // Null: no END line in a huge file.
			}
		}
		return $src;
	}

	private static function stripBlock(string $src): string {
		// Not a regex: a block without its END line in a huge file hits the backtrack limit.
		$at = 0;
		while (false !== ($to = strpos($src, self::MARK_END, $at))) {
			$from = strrpos(substr($src, $at, $to - $at), self::MARK_BEGIN); // The nearest one: lines after an earlier BEGIN without END may be the user's.
			if (false === $from) {
				$at = $to + strlen(self::MARK_END);
				continue;
			}
			$at += $from;
			$src = substr($src, 0, $at) . ltrim(substr($src, $to + strlen(self::MARK_END)), "\r\n");
		}
		return $src;
	}

	/**
	 * A first enable is undone. When already on (settings save, syncConfig), only serving stops: no drop-in
	 * or rules left serving with an old config. The cache stays on and keeps its files; the config hash is
	 * dropped so the next admin load or cron run tries again (Plugin::syncConfig). Health reports it.
	 * @return array{ok:false, messages:list<string>}
	 */
	private static function failWrite(bool $wasOn, string $m): array {
		if (!$wasOn) {
			self::disable();
			return self::fail($m);
		}
		self::removeRules();
		if (self::isOurDropin()) {
			wp_delete_file(WP_CONTENT_DIR . '/advanced-cache.php');
		}
		delete_option('cacheoosh_config_hash');
		return self::fail($m);
	}

	/** @return array{ok:false, messages:list<string>} */
	private static function fail(string $m): array {
		return ['ok' => false, 'messages' => [$m]];
	}
}
