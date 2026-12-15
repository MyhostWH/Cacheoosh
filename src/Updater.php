<?php
/**
 * Updates from the latest release of the public GitHub repo (the zip attached as mycache.zip).
 * WordPress asks through update_plugins_{host} because the plugin header has an Update URI.
 */
declare(strict_types=1);

namespace MyHost\MyCache;

final class Updater {

	public const REPO = 'MyhostWH/MyCache';
	public const CACHE = 'mycache_release';

	/** Ed25519 public key of the release signing key. The private key never goes to GitHub. */
	public const PUBLIC_KEY = '9b1/NTCTIEGiyOMv8R/MVftAkAAKqjWnhvY18cZ/E4Q=';

	/** The key checked against; only tests swap it. */
	public static string $key = self::PUBLIC_KEY;

	public static function register(): void {
		add_filter('update_plugins_github.com', [self::class, 'check'], 10, 3);
		// "Check again" (and plugin installs) clear WordPress's list: ask GitHub again too.
		add_action('delete_site_transient_update_plugins', static fn() => delete_site_transient(self::CACHE));
		add_filter('upgrader_pre_download', [self::class, 'download'], 10, 4);
	}

	/**
	 * Downloads a MyCache release zip and hands it to WordPress only when mycache.zip.sig (next to it
	 * in the release) is a valid signature from the release key. A hacked GitHub account or a swapped
	 * release file then cannot push code to sites.
	 * @return mixed The verified temp file, a WP_Error, or $reply unchanged for other packages.
	 */
	public static function download(mixed $reply, string $package, mixed $upgrader = null, array $extra = []): mixed {
		if (false !== $reply || !str_starts_with($package, 'https://github.com/' . self::REPO . '/releases/download/')) {
			return $reply;
		}
		$res = wp_remote_get($package . '.sig', ['timeout' => 15]);
		$sig = 200 === (int) wp_remote_retrieve_response_code($res) ? base64_decode(trim((string) wp_remote_retrieve_body($res)), true) : false;
		if (!is_string($sig) || SODIUM_CRYPTO_SIGN_BYTES !== strlen($sig)) {
			return new \WP_Error('mycache_unsigned', __('The MyCache update has no valid signature, so it was not installed.', 'mycache'));
		}
		if (!function_exists('download_url')) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$file = download_url($package);
		if (is_wp_error($file)) {
			return $file;
		}
		if (!self::verify((string) file_get_contents($file), $sig)) {
			@unlink($file);
			return new \WP_Error('mycache_bad_signature', __('The MyCache update file does not match its signature, so it was not installed.', 'mycache'));
		}
		// The signature covers the zip, not the release number: an old signed zip republished under a
		// higher number would downgrade sites. The version inside the zip must be the release's.
		preg_match('~/download/v?(\d+\.\d+\.\d+)/mycache\.zip$~', $package, $m);
		if (!$m || self::zipVersion($file) !== $m[1]) {
			@unlink($file);
			return new \WP_Error('mycache_wrong_version', __('The MyCache update file is not the version it claims to be, so it was not installed.', 'mycache'));
		}
		return $file;
	}

	/** Version header of mycache/mycache.php inside the zip, '' when unreadable. */
	private static function zipVersion(string $file): string {
		$php = '';
		if (class_exists('ZipArchive')) {
			$z = new \ZipArchive();
			if (true === $z->open($file)) {
				$php = (string) $z->getFromName('mycache/mycache.php');
				$z->close();
			}
		} else {
			require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
			$list = (new \PclZip($file))->extract(PCLZIP_OPT_BY_NAME, 'mycache/mycache.php', PCLZIP_OPT_EXTRACT_AS_STRING);
			$php = is_array($list) ? (string) ($list[0]['content'] ?? '') : '';
		}
		return preg_match('~^[ \t/*#@]*Version:\s*(\S+)~mi', $php, $v) ? $v[1] : '';
	}

	public static function verify(string $data, string $sig): bool {
		try {
			return sodium_crypto_sign_verify_detached($sig, $data, (string) base64_decode(self::$key, true));
		} catch (\Throwable $e) {
			return false;
		}
	}

	/** @return mixed The update WordPress should offer, or $update unchanged. */
	public static function check(mixed $update, array $data, string $file): mixed {
		if (plugin_basename(MYCACHE_FILE) !== $file) {
			return $update; // Another plugin that also updates from github.com.
		}
		$r = self::latest();
		if (!$r) {
			return false;
		}
		// Also at the same version: WordPress compares, lists it as up to date and shows the auto-update toggle.
		$icon = plugins_url('assets/icon.svg', MYCACHE_FILE);
		return ['slug' => 'mycache', 'version' => $r['version'], 'url' => $r['url'], 'package' => $r['package'], 'icons' => ['svg' => $icon, 'default' => $icon]];
	}

	/** @return array{version:string,url:string,package:string}|array{} Empty when there is no usable release. */
	private static function latest(): array {
		$cached = get_site_transient(self::CACHE);
		if (is_array($cached)) {
			return $cached;
		}
		// Not the API: it allows 60 calls an hour per IP, which shared hosts use up. The site's own
		// "latest release" link redirects to the newest tag, and the zip link answers 302 only when attached.
		$base = 'https://github.com/' . self::REPO . '/releases/';
		$req = ['timeout' => 10, 'redirection' => 0, 'user-agent' => 'MyCache/' . MYCACHE_VERSION];
		$loc = (string) wp_remote_retrieve_header(wp_remote_head($base . 'latest', $req), 'location');
		$out = [];
		if (preg_match('~^' . preg_quote($base, '~') . 'tag/(v?(\d+\.\d+\.\d+))$~', $loc, $m)) {
			$zip = $base . 'download/' . $m[1] . '/mycache.zip';
			// Unsigned releases are not offered: the install would be refused anyway.
			if (302 === (int) wp_remote_retrieve_response_code(wp_remote_head($zip, $req)) && 302 === (int) wp_remote_retrieve_response_code(wp_remote_head($zip . '.sig', $req))) {
				$out = ['version' => $m[2], 'url' => $loc, 'package' => $zip];
			}
		}
		// A failure waits an hour before asking again.
		set_site_transient(self::CACHE, $out, $out ? 12 * HOUR_IN_SECONDS : HOUR_IN_SECONDS);
		return $out;
	}
}
