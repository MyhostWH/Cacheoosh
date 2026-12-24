<?php
/**
 * The single URL-path normalizer used for store, lookup and purge.
 *
 * Paths are decoded once to UTF-8 because Apache (and the .htaccess fast path)
 * sees %{REQUEST_URI} already percent-decoded. Case is never folded.
 * WordPress-free: loaded by the advanced-cache.php drop-in.
 */
declare(strict_types=1);

namespace MyHost\Cacheoosh\Cache;

final class PathNormalizer {

	/**
	 * @param string $uri           Raw request URI or permalink path (may include query/fragment).
	 * @param bool   $trailingSlash Whether the permalink structure ends in a slash.
	 * @param string $home          Decoded path of the home page, with its slash ("/blog/" for a site in a subfolder).
	 * @return string|null Canonical directory path ending in "/", or null to bypass.
	 */
	public static function normalize(string $uri, bool $trailingSlash, string $home = '/'): ?string {
		$path = strtok($uri, '?'); // A raw "#" stays in and is refused below: browsers never send fragments.
		if (false === $path || '' === $path || '/' !== $path[0]) {
			return null;
		}
		// Encoded "/", "\" and NUL would change path structure after decoding.
		if (preg_match('~%(2f|5c|00)~i', $path)) {
			return null;
		}
		$path = rawurldecode($path);
		// "%", "?", "#" and space would be re-interpreted when Apache re-parses the rewritten URI.
		if (!preg_match('//u', $path) || preg_match('~[\x00-\x20\x7f\\\\%?#]~', $path)) {
			return null;
		}
		if (str_contains($path, '//')) {
			return null; // parse_url() reads "///a/?x" as having no query: never let it reach the plain copy.
		}

		foreach (explode('/', $path) as $segment) {
			if ('.' === $segment || '..' === $segment || str_ends_with($segment, '.') || strlen($segment) > 255) { // Windows drops a trailing dot: "a." and "a" are one folder.
				return null;
			}
		}

		if ('/' === $path || $home === $path) {
			return $path; // The home page has its slash whatever the permalinks are (redirect_canonical).
		}
		if ($home === $path . '/') {
			return null; // Redirected to the form with the slash.
		}
		$endsWithSlash = str_ends_with($path, '/');
		if ($endsWithSlash !== $trailingSlash) {
			return null; // Non-canonical form: WordPress redirects it, never cache.
		}
		return $endsWithSlash ? $path : $path . '/';
	}
}
