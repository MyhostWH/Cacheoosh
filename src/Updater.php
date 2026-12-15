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

	public static function register(): void {
		add_filter('update_plugins_github.com', [self::class, 'check'], 10, 3);
		// "Check again" (and plugin installs) clear WordPress's list: ask GitHub again too.
		add_action('delete_site_transient_update_plugins', static fn() => delete_site_transient(self::CACHE));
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
		return ['slug' => 'mycache', 'version' => $r['version'], 'url' => $r['url'], 'package' => $r['package']];
	}

	/** @return array{version:string,url:string,package:string}|array{} Empty when there is no usable release. */
	private static function latest(): array {
		$cached = get_site_transient(self::CACHE);
		if (is_array($cached)) {
			return $cached;
		}
		$res = wp_remote_get('https://api.github.com/repos/' . self::REPO . '/releases/latest', [
			'timeout' => 10,
			'headers' => ['Accept' => 'application/vnd.github+json'],
			'user-agent' => 'MyCache/' . MYCACHE_VERSION,
		]);
		$json = 200 === (int) wp_remote_retrieve_response_code($res) ? json_decode((string) wp_remote_retrieve_body($res), true) : null;
		$out = [];
		if (is_array($json) && preg_match('~^v?(\d+\.\d+\.\d+)$~', (string) ($json['tag_name'] ?? ''), $m)) {
			foreach ((array) ($json['assets'] ?? []) as $asset) {
				$zip = (string) ($asset['browser_download_url'] ?? '');
				// Only this repo's own release files: the package URL is what WordPress installs.
				if ('mycache.zip' === ($asset['name'] ?? '') && str_starts_with($zip, 'https://github.com/' . self::REPO . '/releases/download/')) {
					$out = ['version' => $m[1], 'url' => (string) ($json['html_url'] ?? 'https://github.com/' . self::REPO), 'package' => $zip];
				}
			}
		}
		// GitHub allows 60 unauthenticated calls an hour per IP: a failure waits an hour too.
		set_site_transient(self::CACHE, $out, $out ? 12 * HOUR_IN_SECONDS : HOUR_IN_SECONDS);
		return $out;
	}
}
