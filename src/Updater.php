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
		// Not the API: it allows 60 calls an hour per IP, which shared hosts use up. The site's own
		// "latest release" link redirects to the newest tag, and the zip link answers 302 only when attached.
		$base = 'https://github.com/' . self::REPO . '/releases/';
		$req = ['timeout' => 10, 'redirection' => 0, 'user-agent' => 'MyCache/' . MYCACHE_VERSION];
		$loc = (string) wp_remote_retrieve_header(wp_remote_head($base . 'latest', $req), 'location');
		$out = [];
		if (preg_match('~^' . preg_quote($base, '~') . 'tag/(v?(\d+\.\d+\.\d+))$~', $loc, $m)) {
			$zip = $base . 'download/' . $m[1] . '/mycache.zip';
			if (302 === (int) wp_remote_retrieve_response_code(wp_remote_head($zip, $req))) {
				$out = ['version' => $m[2], 'url' => $loc, 'package' => $zip];
			}
		}
		// A failure waits an hour before asking again.
		set_site_transient(self::CACHE, $out, $out ? 12 * HOUR_IN_SECONDS : HOUR_IN_SECONDS);
		return $out;
	}
}
