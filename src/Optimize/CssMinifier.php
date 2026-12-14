<?php
/**
 * Conservative CSS minifier and URL rewriter. WordPress-free (unit-tested directly).
 * Only comments and whitespace go; strings, calc() operators and selector spaces stay.
 */
declare(strict_types=1);

namespace MyHost\MyCache\Optimize;

final class CssMinifier {

	/** Bump when the output changes, so old copies are replaced. */
	public const VERSION = '1';

	/** Minified CSS, or the input unchanged when it cannot be parsed safely (unclosed comment or string). */
	public static function minify(string $css): string {
		$out = '';
		$len = strlen($css);
		$space = false;
		for ($i = 0; $i < $len; $i++) {
			$c = $css[$i];
			if ('/' === $c && '*' === ($css[$i + 1] ?? '')) {
				$end = strpos($css, '*/', $i + 2);
				if (false === $end) {
					return $css;
				}
				if ('!' === ($css[$i + 2] ?? '')) {
					$out .= substr($css, $i, $end + 2 - $i); // License comment.
				} else {
					$space = true; // "0/**/auto" is two tokens.
				}
				$i = $end + 1;
				continue;
			}
			if ('"' === $c || "'" === $c) {
				$j = $i + 1;
				while ($j < $len && $css[$j] !== $c) {
					if ("\n" === $css[$j]) {
						return $css;
					}
					$j += '\\' === $css[$j] ? 2 : 1;
				}
				if ($j >= $len) {
					return $css;
				}
				$out .= ($space ? self::gap($out, $c) : '') . substr($css, $i, $j + 1 - $i);
				$space = false;
				$i = $j;
				continue;
			}
			if (('u' === $c || 'U' === $c) && 0 === substr_compare($css, 'url(', $i, 4, true) && !preg_match('~[\w-]$~', $out)) {
				$j = $i + 4;
				while ($j < $len && ctype_space($css[$j])) {
					$j++;
				}
				if ($j < $len && '"' !== $css[$j] && "'" !== $css[$j]) {
					$end = strpos($css, ')', $j); // Unquoted url(): "/*" inside is part of the address.
					if (false === $end) {
						return $css;
					}
					$out .= ($space ? self::gap($out, $c) : '') . substr($css, $i, $end + 1 - $i);
					$space = false;
					$i = $end;
					continue;
				}
			}
			if ('\\' === $c) {
				$out .= ($space ? self::gap($out, $c) : '') . substr($css, $i, 2); // Escape: ".a\ " keeps its space.
				$space = false;
				$i++;
				continue;
			}
			if (ctype_space($c)) {
				$space = true;
				continue;
			}
			if ($space) {
				$out .= self::gap($out, $c);
				$space = false;
			}
			if ('}' === $c && str_ends_with($out, ';') && !str_ends_with($out, ': ;')) {
				$out = substr($out, 0, -1); // Last semicolon in a block.
			}
			$out .= $c;
		}
		return $out;
	}

	/** The space to keep between $out and the next character: none around punctuation where it never matters. */
	private static function gap(string $out, string $next): string {
		$prev = substr($out, -1);
		if (':' === $prev) {
			return ';' === $next || '}' === $next ? ' ' : ''; // "--empty: ;" must keep its space.
		}
		if ('' === $prev || str_contains('{};,(', $prev) || str_contains('{};,)', $next) || str_ends_with($out, '*/')) {
			return '';
		}
		return ' '; // Includes before ":", which can be a descendant pseudo-class (".a :hover").
	}

	/**
	 * Make relative url() and @import paths root-relative, so the copy works from another folder.
	 * $base is the original file's folder as a URL path ending in "/".
	 */
	public static function rewriteUrls(string $css, string $base): string {
		$fix = static function (string $u) use ($base): string {
			if ('' === $u || preg_match('~^([a-z][a-z0-9+.-]*:|/|#|%23)~i', $u)) {
				return $u; // Absolute, root-relative, data:, fragment.
			}
			$parts = [];
			foreach (explode('/', $base . $u) as $seg) {
				if ('..' === $seg) {
					count($parts) > 1 && array_pop($parts); // Never above the root.
				} elseif ('.' !== $seg) {
					$parts[] = $seg;
				}
			}
			return implode('/', $parts);
		};
		$css = (string) preg_replace_callback('~url\(\s*(["\']?)([^"\')]*)\1\s*\)~i', static fn($m) => 'url(' . $m[1] . $fix(trim($m[2])) . $m[1] . ')', $css);
		return (string) preg_replace_callback('~@import\s+(["\'])([^"\']+)\1~i', static fn($m) => '@import ' . $m[1] . $fix($m[2]) . $m[1], $css);
	}

	/**
	 * Copies no page can still link: unused (mtime is refreshed on use, at most daily) for longer than the
	 * page lifetime plus a day, or unused since the last full purge. $files maps name => mtime.
	 *
	 * @param array<string,int> $files
	 * @return list<string>
	 */
	public static function unusedCopies(array $files, int $ttl, int $purgedAt, int $now): array {
		$cutoff = max($now - $ttl - 90000, $purgedAt - 86400);
		$out = [];
		foreach ($files as $name => $mtime) {
			if ('.' !== $name[0] && $mtime < $cutoff) {
				$out[] = $name;
			}
		}
		return $out;
	}
}
