<?php
declare(strict_types=1);

namespace MyHost\Cacheoosh\Serve;

/**
 * Loopback probe that proves which serve path actually works on this server.
 * Talks to this server directly when it can (Loopback): a CDN in front would answer for itself.
 */
final class SelfTest {

	/** Cache header of the last plain probe, for the failure message. */
	public static string $got = '';

	/** The home page sends security headers from PHP (CSP, X-Frame-Options…), which only the drop-in can replay. */
	public static bool $phpHeaders = false;

	/** The home page on the one scheme the cache keeps: home_url() alone follows the admin's own request. */
	public static function url(): string {
		return set_url_scheme(home_url('/'), str_starts_with((string) get_option('home'), 'https://') ? 'https' : 'http');
	}

	/** The rules served the page but its headers were missing: Apache runs without mod_headers. */
	public static bool $noHeaders = false;

	/**
	 * @param int $wait Seconds between tries: the first page may still be saving, or the web server may not have reloaded .htaccess yet.
	 * @return 'htaccess'|'dropin'|'error'
	 */
	public static function run(int $wait = 1): string {
		$url = self::url();
		$args = ['timeout' => 15, 'redirection' => 0, 'headers' => ['Cache-Control' => 'no-cache'], 'user-agent' => 'Cacheoosh-SelfTest'];

		$direct = Loopback::directAddress($url);
		$first = null === $direct ? null : Loopback::get($url, $args, $direct);
		if (null === $first || !Loopback::ours($first)) {
			$direct = null; // The public address, as visitors use.
			$first = wp_remote_get($url, $args);
		}
		$code = (int) wp_remote_retrieve_response_code($first);
		if (is_wp_error($first) || $code >= 500) {
			return 'error'; // Can't prove the site still works: roll back.
		}
		// Second request should be a hit if the first one stored the page. Uncompressed: LiteSpeed drops custom headers on .gz copies.
		for ($try = 1; ; $try++) {
			$plain = Loopback::get($url, array_replace($args, ['decompress' => false, 'headers' => ['Cache-Control' => 'no-cache', 'Accept-Encoding' => 'identity']]), $direct);
			self::$got = is_wp_error($plain) ? $plain->get_error_message() : (string) wp_remote_retrieve_header($plain, 'x-cacheoosh-cache');
			self::$phpHeaders = !is_wp_error($plain) && array_filter(\MyHost\Cacheoosh\Cache\Runtime::SECURITY_HEADERS, static fn($h) => '' !== wp_remote_retrieve_header($plain, $h)); // Every header Store saves for the drop-in; a repeated one is an array.
			// A saved copy with neither our TURBO header nor the one the drop-in always sends.
			self::$noHeaders = '' === self::$got && str_contains((string) wp_remote_retrieve_body($plain), \MyHost\Cacheoosh\Cache\Store::STAMP) && '' === wp_remote_retrieve_header($plain, 'x-litespeed-cache-control');
			if ('HIT-TURBO' === self::$got) {
				break;
			}
			if ($try >= 3) {
				return 'dropin';
			}
			sleep($wait);
		}
		if (null !== $direct) {
			// Visitors come through the CDN, which may use another scheme: its answer counts, unless it hides the header or blocks the test.
			$public = (string) wp_remote_retrieve_header(wp_remote_get($url, array_replace($args, ['decompress' => false, 'headers' => ['Cache-Control' => 'no-cache', 'Accept-Encoding' => 'identity']])), 'x-cacheoosh-cache');
			if (!in_array($public, ['', 'HIT-TURBO'], true)) {
				self::$got = $public;
				return 'dropin';
			}
		}
		$second = Loopback::get($url, array_replace($args, ['decompress' => false, 'headers' => ['Cache-Control' => 'no-cache', 'Accept-Encoding' => 'gzip']]), $direct);
		// OpenLiteSpeed ignores AddEncoding: gzip bytes without a Content-Encoding header would be garbage.
		$body = (string) wp_remote_retrieve_body($second);
		if (str_starts_with($body, "\x1f\x8b") && '' === (string) wp_remote_retrieve_header($second, 'content-encoding')) {
			if (!get_option('cacheoosh_no_gz')) {
				update_option('cacheoosh_no_gz', 1, false);
				Installer::writeConfig();
				return 'error';
			}
		}
		return 'htaccess';
	}
}
