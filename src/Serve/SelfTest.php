<?php
declare(strict_types=1);

namespace MyHost\MyCache\Serve;

/** Loopback probe that proves which serve path actually works on this server. */
final class SelfTest {

	/** Cache header of the last plain probe, for the failure message. */
	public static string $got = '';

	/** The home page sends security headers from PHP (CSP, X-Frame-Options…), which only the drop-in can replay. */
	public static bool $phpHeaders = false;

	/**
	 * @param int $wait Seconds between tries: the first page may still be saving, or the web server may not have reloaded .htaccess yet.
	 * @return 'htaccess'|'dropin'|'error'
	 */
	public static function run(int $wait = 1): string {
		$url = home_url('/');
		$args = ['timeout' => 15, 'redirection' => 0, 'headers' => ['Cache-Control' => 'no-cache'], 'user-agent' => 'MyCache-SelfTest'];

		$first = wp_remote_get($url, $args);
		$code = (int) wp_remote_retrieve_response_code($first);
		if (is_wp_error($first) || $code >= 500) {
			return 'error'; // Can't prove the site still works: roll back.
		}
		// Second request should be a hit if the first one stored the page. Uncompressed: LiteSpeed drops custom headers on .gz copies.
		for ($try = 1; ; $try++) {
			$plain = wp_remote_get($url, array_replace($args, ['decompress' => false, 'headers' => ['Cache-Control' => 'no-cache', 'Accept-Encoding' => 'identity']]));
			self::$got = is_wp_error($plain) ? $plain->get_error_message() : (string) wp_remote_retrieve_header($plain, 'x-mycache-cache');
			self::$phpHeaders = !is_wp_error($plain) && array_filter(\MyHost\MyCache\Cache\Runtime::SECURITY_HEADERS, static fn($h) => '' !== wp_remote_retrieve_header($plain, $h)); // Every header Store saves for the drop-in; a repeated one is an array.
			if ('HIT-TURBO' === self::$got) {
				break;
			}
			if ($try >= 3) {
				return 'dropin';
			}
			sleep($wait);
		}
		$second = wp_remote_get($url, array_replace($args, ['decompress' => false, 'headers' => ['Cache-Control' => 'no-cache', 'Accept-Encoding' => 'gzip']]));
		// OpenLiteSpeed ignores AddEncoding: gzip bytes without a Content-Encoding header would be garbage.
		$body = (string) wp_remote_retrieve_body($second);
		if (str_starts_with($body, "\x1f\x8b") && '' === (string) wp_remote_retrieve_header($second, 'content-encoding')) {
			if (!get_option('mycache_no_gz')) {
				update_option('mycache_no_gz', 1, false);
				Installer::writeConfig();
				return 'error';
			}
		}
		return 'htaccess';
	}
}
