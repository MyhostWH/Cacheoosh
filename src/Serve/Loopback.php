<?php
declare(strict_types=1);

namespace MyHost\MyCache\Serve;

/**
 * Requests from the site to itself, sent to this server directly instead of through a CDN or
 * proxy in front of it (Cloudflare and the like). Those rewrite Accept-Encoding, strip or add
 * headers and may challenge or block the request, so they would answer instead of this server.
 */
final class Loopback {

	/**
	 * GET $url; with $ip, connect to that address but keep the site's host name (Host header, TLS SNI).
	 * Needs the cURL transport; without it the request takes the public route.
	 *
	 * @param array<string,mixed> $args
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function get(string $url, array $args, ?string $ip): array|\WP_Error {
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
	public static function directAddress(string $url): ?string {
		if (!function_exists('curl_init') || !defined('CURLOPT_RESOLVE')) {
			return null;
		}
		$ip = (string) ($_SERVER['SERVER_ADDR'] ?? $_SERVER['LOCAL_ADDR'] ?? '');
		if ('' === $ip || false === filter_var($ip, FILTER_VALIDATE_IP)) {
			$ip = '127.0.0.1'; // WP-CLI, cron run by the system, or a server that does not say.
		}
		$host = (string) wp_parse_url($url, PHP_URL_HOST);
		$resolved = '' === $host ? false : gethostbynamel($host);
		if (is_array($resolved) && in_array($ip, $resolved, true)) {
			return null; // Already reaches this server: the plain request is direct.
		}
		return $ip;
	}

	/** The request reached no server, or one that failed: try the public address instead. */
	public static function unreachable(mixed $res): bool {
		return is_wp_error($res) || (int) wp_remote_retrieve_response_code($res) >= 500;
	}
}
