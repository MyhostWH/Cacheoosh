<?php
/**
 * Pure generator for the .htaccess fast path. No WordPress, no I/O.
 *
 * Every condition block is repeated per encoding and device instead of chaining
 * ENV variables, because LiteSpeed and Apache differ on ENV chaining.
 */
declare(strict_types=1);

namespace MyHost\Cacheoosh\Serve;

use MyHost\Cacheoosh\Cache\Runtime;

final class RulesBuilder {

	/** @param array<string,mixed> $cfg Runtime config plus base_url and encodings. */
	public static function root(array $cfg): string {
		// shortcut: variant-cookie visitors are served by the drop-in, not .htaccess; add per-value blocks if PHP hits matter.
		$cookies = array_merge(
			array_map(static fn($c) => self::cookie((string) $c), $cfg['bypass_cookies']),
			array_map(static fn($c) => self::cookie((string) $c) . '=', array_keys($cfg['variant_cookies']))
		);
		$cookieRe = implode('|', $cookies);
		// User bypass paths are never stored (Runtime checks them), so the fast path can't find them anyway.
		$pathRe = 'wp-admin/|wp-json/|wp-content/|wp-includes/|feed/';
		$slash = $cfg['trailing_slash'] ? '' : '/';
		// A folder name that is not safe here keeps its home page out of these rules: the self-test drops TURBO and the drop-in serves the site.
		$home = '/' !== $cfg['home_path'] && self::isPlain($cfg['home_path']) ? preg_quote(rtrim($cfg['home_path'], '/'), '~') : '';
		// Decoded, as Apache wants it: in "%d7%91" it would read %9 as a back-reference.
		$baseUrl = rawurldecode($cfg['base_url']);
		$baseUrl = self::isPlain($baseUrl) ? $baseUrl : $cfg['base_url'];

		$devices = $cfg['mobile'] ? ['-mobile' => true, '' => false] : ['' => null];
		$encodings = [];
		foreach (['br' => 'br', 'gz' => 'gzip'] as $ext => $token) {
			if (in_array($ext, $cfg['encodings'], true)) {
				$encodings['.' . $ext] = $token;
			}
		}
		$encodings[''] = null;

		$out = !empty($cfg['browser_cache']) ? [self::browserCache()] : [];
		$out[] = '<IfModule mod_rewrite.c>';
		$out[] = 'RewriteEngine On';
		foreach ($cfg['hosts'] as $host) {
			$host = self::clean($host);
			foreach ($devices as $deviceSuffix => $isMobile) {
				foreach ($encodings as $ext => $token) {
					$file = '%{REQUEST_URI}' . $slash . 'index' . $deviceSuffix . '.html' . $ext;
					$out[] = 'RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$';
					$out[] = 'RewriteCond %{QUERY_STRING} ^$';
					$out[] = 'RewriteCond %{HTTP:X-Cacheoosh-Refresh} ^$'; // Preload refresh: PHP checks the key and re-renders.
					$out[] = 'RewriteCond %{HTTP_HOST} ^' . preg_quote($host, '~') . '\.?(:\d+)?$ [NC]'; // Port and trailing dot allowed, like Runtime::decide.
					$out[] = $cfg['https_only'] ? 'RewriteCond %{HTTPS} on' : 'RewriteCond %{HTTPS} !on';
					$out[] = 'RewriteCond %{HTTP_COOKIE} !(' . $cookieRe . ') [NC]';
					if ($cfg['trailing_slash']) {
						$out[] = 'RewriteCond %{REQUEST_URI} /$';
					} elseif ('' === $home) {
						$out[] = 'RewriteCond %{REQUEST_URI} !./$'; // "/" itself is the home page.
					} else {
						$out[] = 'RewriteCond %{REQUEST_URI} !./$ [OR]';
						$out[] = 'RewriteCond %{REQUEST_URI} ^' . $home . '/$'; // The home page keeps its slash.
						$out[] = 'RewriteCond %{REQUEST_URI} !^' . $home . '$'; // Without it WordPress redirects.
					}
					$out[] = 'RewriteCond %{REQUEST_URI} !^/(' . $pathRe . ')';
					$out[] = 'RewriteCond %{REQUEST_URI} !\.php';
					if (true === $isMobile) {
						// Like wp_is_mobile(): (hint ?1 OR UA) AND hint is absent or ?1.
						$out[] = 'RewriteCond %{HTTP:Sec-CH-UA-Mobile} ^\?1$ [OR]';
						$out[] = 'RewriteCond %{HTTP_USER_AGENT} (' . self::uaRegex() . ')';
						$out[] = 'RewriteCond %{HTTP:Sec-CH-UA-Mobile} ^(\?1)?$';
					} elseif (false === $isMobile) {
						$out[] = 'RewriteCond %{HTTP:Sec-CH-UA-Mobile} ^\?0$ [OR]';
						$out[] = 'RewriteCond %{HTTP_USER_AGENT} !(' . self::uaRegex() . ')';
						$out[] = 'RewriteCond %{HTTP:Sec-CH-UA-Mobile} !^\?1$';
					}
					if (null !== $token) {
						$out[] = 'RewriteCond %{HTTP:Accept-Encoding} ' . $token;
						// A whole token, not refused with q=0 (same rule as Runtime::encoded).
						$out[] = 'RewriteCond %{HTTP:Accept-Encoding} (^|,)\s*' . $token . '\s*(;\s*q\s*=\s*(1(\.0*)?|0?\.\d*[1-9]\d*))?\s*(,|$) [NC]';
					}
					if (!empty($cfg['plugin_file'])) {
						$out[] = 'RewriteCond "' . $cfg['plugin_file'] . '" -f'; // Plugin deleted by FTP: rules go dead instead of serving stale pages forever.
					}
					// Pages saved with security headers (CSP, X-Frame-Options, …) go to PHP, which sends them again (Runtime::savedHeaders).
					$out[] = 'RewriteCond "' . $cfg['base'] . '/' . $host . '%{REQUEST_URI}' . $slash . 'index' . $deviceSuffix . '.html.h" !-f';
					$out[] = 'RewriteCond "' . $cfg['base'] . '/' . $host . $file . '" -f';
					$out[] = 'RewriteRule .* "' . $baseUrl . '/' . $host . $file . '" [L]';
				}
			}
		}
		$out[] = '</IfModule>';
		return implode("\n", $out);
	}

	/**
	 * Browser lifetimes for static files. FilesMatch only sees real files, so PHP output (dynamic CSS,
	 * pages) is never affected. CSS and JS change URL with ?ver=; images and fonts rarely change in place.
	 */
	public static function browserCache(): string {
		$out = ['<IfModule mod_headers.c>'];
		foreach ([
			'css|js' => 31536000, // 1 year.
			'woff2?|ttf|otf|eot' => 31536000,
			'jpe?g|png|gif|webp|avif|svg|ico' => 15552000, // 6 months.
		] as $ext => $age) {
			$out[] = '<FilesMatch "\.(' . $ext . '|' . strtoupper($ext) . ')$">';
			$out[] = 'Header set Cache-Control "public, max-age=' . $age . '"';
			$out[] = '</FilesMatch>';
		}
		$out[] = '</IfModule>';
		return implode("\n", $out);
	}

	/** Rules for wp-content/cache/cacheoosh/.htaccess. Rewrite-based deny also works on OpenLiteSpeed. */
	public static function cacheDir(array $encodings, bool $mobile = false): string {
		$out = [
			'Options -Indexes',
			'<IfModule mod_rewrite.c>',
			'RewriteEngine On',
			'RewriteRule ^(config|logs)/ - [F,L]',
			'RewriteRule \.h$ - [F,L]', // Saved-headers sidecars (index.html.h) are for PHP only.
			'</IfModule>',
			'<IfModule mod_authz_core.c>',
			'<FilesMatch "\.(php|log|json|h)$">',
			'Require all denied',
			'</FilesMatch>',
			'</IfModule>',
			'<IfModule mod_mime.c>',
			'AddType text/html .html',
		];
		if (in_array('gz', $encodings, true)) {
			$out[] = 'AddEncoding gzip .gz';
		}
		if (in_array('br', $encodings, true)) {
			$out[] = 'AddEncoding br .br';
		}
		$out[] = '</IfModule>';
		$out[] = '<FilesMatch "\.html(\.gz|\.br)?$">';
		$out[] = 'ForceType "text/html; charset=UTF-8"'; // Same Content-Type as Runtime (HIT-FAST); AddCharset loses to ForceType.
		$out[] = '<IfModule mod_headers.c>';
		$out[] = 'Header set Cache-Control "no-cache"';
		$out[] = 'Header set X-Cacheoosh-Cache "HIT-TURBO"';
		$out[] = 'Header set X-LiteSpeed-Cache-Control "no-cache"';
		$out[] = 'Header append Vary "Accept-Encoding"';
		if ($mobile) {
			$out[] = 'Header append Vary "User-Agent"'; // Proxies must not hand a phone copy to desktops.
			$out[] = 'Header append Vary "Sec-CH-UA-Mobile"'; // The client hint decides too (Runtime::isMobile).
		}
		$out[] = '</IfModule>';
		$out[] = '</FilesMatch>';
		return implode("\n", $out);
	}

	public static function uaRegex(): string {
		return str_replace(' ', '\ ', Runtime::MOBILE_UA);
	}

	/** A path that is safe in a rule line, letters of any language included: nothing Apache reads as syntax. */
	private static function isPlain(string $path): bool {
		return 1 === preg_match('~^[^\x00-\x20\x7f"\'\\\\%$?#<>]+$~uD', $path);
	}

	/** A cookie name as a rule pattern: any character not safe in a rule line matches any character, so a renamed login cookie still skips the fast path. */
	private static function cookie(string $name): string {
		return implode('.', array_map(static fn($p) => preg_quote($p, '~'), preg_split('~[^A-Za-z0-9_.\-]~', $name)));
	}

	/** Drop anything that could break out of a rule line. */
	private static function clean(string $v): string {
		return (string) preg_replace('~[^A-Za-z0-9_.\-/]~', '', $v);
	}
}
