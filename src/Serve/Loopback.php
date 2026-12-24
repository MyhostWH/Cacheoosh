<?php
declare(strict_types=1);

namespace MyHost\Cacheoosh\Serve;

/**
 * Self-test requests from the site to itself that skip a CDN or proxy in front (Cloudflare and the like).
 * Those rewrite Accept-Encoding, strip or add headers and may challenge or block the request,
 * so they would answer instead of this server.
 */
final class Loopback {

	/**
	 * GET $url; with $ip, connect to that address but keep the site's host name (Host header, TLS SNI).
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
			curl_setopt($handle, CURLOPT_RESOLVE, [$host . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)]); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- WordPress has no setting for the address.
		};
		// This server's own certificate may be one only the CDN trusts (Cloudflare Origin CA).
		$args = array_replace($args, ['sslverify' => (bool) apply_filters('https_local_ssl_verify', false), 'cacheoosh_ip' => $ip]); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook for requests to itself.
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
		$ip = (string) filter_var(wp_unslash($_SERVER['SERVER_ADDR'] ?? $_SERVER['LOCAL_ADDR'] ?? ''), FILTER_VALIDATE_IP);
		$ip = '' === $ip ? '127.0.0.1' : $ip; // WP-CLI, cron run by the system, or a server that does not say.
		$resolved = gethostbynamel((string) wp_parse_url($url, PHP_URL_HOST));
		return is_array($resolved) && in_array($ip, $resolved, true) ? null : $ip; // Null: the plain request already is direct.
	}

	/**
	 * The answer comes from this site. This server's address may also answer with its default site
	 * (shared hosting): no Cacheoosh header, or LIVE-host when that site runs Cacheoosh too.
	 */
	public static function ours(mixed $res): bool {
		$code = is_wp_error($res) ? 500 : (int) wp_remote_retrieve_response_code($res);
		return $code < 500 && !in_array($code, [401, 403, 429], true) // Refused here: a plugin or rule may let only the CDN in.
			&& !in_array((string) wp_remote_retrieve_header($res, 'x-cacheoosh-cache'), ['', 'LIVE-host'], true);
	}
}
