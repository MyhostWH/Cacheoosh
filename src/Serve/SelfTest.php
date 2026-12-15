<?php
declare(strict_types=1);

namespace MyHost\MyCache\Serve;

/**
 * Loopback probe that proves which serve path actually works on this server.
 *
 * The probe talks to this server directly, not through a CDN or proxy in front of it
 * (Cloudflare and the like): those rewrite Accept-Encoding, strip or add headers and may
 * challenge the probe, so the answer would describe the CDN instead of the rules.
 */
final class SelfTest {

	/** @return 'htaccess'|'dropin'|'error' */
	public static function run(): string {
		$url = home_url('/');
		$args = ['timeout' => 15, 'redirection' => 0, 'headers' => ['Cache-Control' => 'no-cache'], 'user-agent' => 'MyCache-SelfTest'];

		// Direct to this server when it answers; otherwise the public address, as before.
		$direct = self::directAddress($url);
		$first = null;
		if (null !== $direct) {
			$first = self::get($url, $args, $direct);
			if (is_wp_error($first) || (int) wp_remote_retrieve_response_code($first) >= 500) {
				$direct = null; // This server does not answer for the site on its own address.
				$first = null;
			}
		}
		$first ??= self::get($url, $args, null);
		$code = (int) wp_remote_retrieve_response_code($first);
		if (is_wp_error($first) || $code >= 500) {
			return 'error'; // Can't prove the site still works: roll back.
		}
		// Second request should be a hit if the first one stored the page. Uncompressed: LiteSpeed drops custom headers on .gz copies.
		$plain = self::get($url, array_replace($args, ['decompress' => false, 'headers' => ['Cache-Control' => 'no-cache', 'Accept-Encoding' => 'identity']]), $direct);
		if ('HIT-TURBO' !== (string) wp_remote_retrieve_header($plain, 'x-mycache-cache')) {
			return 'dropin';
		}
		$second = self::get($url, array_replace($args, ['decompress' => false, 'headers' => ['Cache-Control' => 'no-cache', 'Accept-Encoding' => 'gzip']]), $direct);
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

	/**
	 * GET $url; with $ip, connect to that address but keep the site's host name (Host header, TLS SNI).
	 * Needs the cURL transport; without it the request takes the public route.
	 *
	 * @param array<string,mixed> $args
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function get(string $url, array $args, ?string $ip): array|\WP_Error {
		if (null === $ip) {
			return wp_remote_get($url, $args);
		}
		$parts = wp_parse_url($url);
		$host = (string) ($parts['host'] ?? '');
		$port = (int) ($parts['port'] ?? ('https' === ($parts['scheme'] ?? '') ? 443 : 80));
		$pin = static function ($handle) use ($host, $port, $ip): void {
			if (defined('CURLOPT_RESOLVE')) {
				curl_setopt($handle, CURLOPT_RESOLVE, [$host . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)]);
			}
		};
		// This server's own certificate may be one only the CDN trusts (Cloudflare Origin CA).
		$args['sslverify'] = false;
		add_action('http_api_curl', $pin);
		try {
			return wp_remote_get($url, $args);
		} finally {
			remove_action('http_api_curl', $pin);
		}
	}

	/** This server's address, when the site's host name points elsewhere (a CDN or proxy) or nowhere. */
	private static function directAddress(string $url): ?string {
		if (!function_exists('curl_init') || !defined('CURLOPT_RESOLVE')) {
			return null;
		}
		$ip = (string) ($_SERVER['SERVER_ADDR'] ?? $_SERVER['LOCAL_ADDR'] ?? '');
		if ('' === $ip || false === filter_var($ip, FILTER_VALIDATE_IP)) {
			$ip = '127.0.0.1'; // WP-CLI, or a server that does not say.
		}
		$host = (string) wp_parse_url($url, PHP_URL_HOST);
		$resolved = '' === $host ? false : gethostbynamel($host);
		if (is_array($resolved) && in_array($ip, $resolved, true)) {
			return null; // Already reaches this server: the plain request is direct.
		}
		return $ip;
	}
}
