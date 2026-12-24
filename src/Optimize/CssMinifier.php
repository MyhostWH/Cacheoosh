<?php
/**
 * Conservative CSS minifier and URL rewriter. WordPress-free (unit-tested directly).
 * Only comments and whitespace go; strings, calc() operators and selector spaces stay.
 */
declare(strict_types=1);

namespace MyHost\Cacheoosh\Optimize;

final class CssMinifier {

	/** Bump when the output changes, so old copies are replaced. */
	public const VERSION = '3';

	/** Minified CSS, or the input unchanged when it cannot be parsed safely (unclosed comment or string). */
	public static function minify(string $css): string {
		$out = '';
		$len = strlen($css);
		$space = false; // True after whitespace, 'comment' after only a comment.
		$drop = [];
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
					$space = $space ?: 'comment'; // "0/**/auto" is two tokens.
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
				$out .= ($space ? self::gap($out, $c, $space) : '') . substr($css, $i, $j + 1 - $i);
				$space = false;
				$i = $j;
				continue;
			}
			if (('u' === $c || 'U' === $c) && 0 === substr_compare($css, 'url(', $i, 4, true) && ($space || !preg_match('~[\w-]$~', $out))) {
				$j = $i + 4;
				while ($j < $len && ctype_space($css[$j])) {
					$j++;
				}
				if ($j < $len && '"' !== $css[$j] && "'" !== $css[$j]) {
					$end = strpos($css, ')', $j); // Unquoted url(): "/*" inside is part of the address.
					if (false === $end) {
						return $css;
					}
					$out .= ($space ? self::gap($out, $c, $space) : '') . substr($css, $i, $end + 1 - $i);
					$space = false;
					$i = $end;
					continue;
				}
			}
			if ('\\' === $c) {
				$out .= ($space ? self::gap($out, $c, $space) : '') . substr($css, $i, 2); // Escape: ".a\ " keeps its space.
				$space = false;
				$i++;
				continue;
			}
			if (ctype_space($c)) {
				$space = true;
				continue;
			}
			if ($space) {
				$out .= self::gap($out, $c, $space);
				$space = false;
			}
			if ('}' === $c && str_ends_with($out, ';') && !str_ends_with($out, ': ;')) {
				$drop[] = strlen($out) - 1; // Last semicolon in a block: cut at the end, cutting here copies $out every time.
			}
			$out .= $c;
		}
		if ($drop) {
			$cut = '';
			$from = 0;
			foreach ($drop as $at) {
				$cut .= substr($out, $from, $at - $from);
				$from = $at + 1;
			}
			$out = $cut . substr($out, $from);
		}
		return $out;
	}

	/** The space to keep between $out and the next character: none around punctuation where it never matters. */
	private static function gap(string $out, string $next, bool|string $space): string {
		$prev = substr($out, -1);
		if (':' === $prev) {
			return ';' === $next || '}' === $next ? ' ' : ''; // "--empty: ;" must keep its space.
		}
		if ('' === $prev || str_contains('{};,(', $prev) || str_contains('{};,)', $next) || str_ends_with($out, '*/')) {
			return '';
		}
		if ('comment' === $space && !(preg_match('~[\w-]~', $prev) && preg_match('~[\w-]~', $next))) {
			return '/**/'; // ".a/**/.b" is one element, ".a .b" is two.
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
		return self::urls($css, $fix, false);
	}

	/** A quoted CSS string (possessive: a 200 KB data URI must not exhaust the regex backtrack limit). */
	private const STR = '"[^"\\\\\n]*+(?:\\\\.[^"\\\\\n]*+)*+"|\'[^\'\\\\\n]*+(?:\\\\.[^\'\\\\\n]*+)*+\'';

	/**
	 * Rewrite the addresses in url(), @import and image-set(). Comments, other strings and other
	 * functions (type(), myurl()) are matched only to be skipped. Inside image-set() ($set) a bare string is an address.
	 */
	private static function urls(string $css, \Closure $fix, bool $set): string {
		$s = self::STR;
		$addr = static function (string $a) use ($fix): string {
			$q = $a[0] ?? '';
			return '"' === $q || "'" === $q ? $q . $fix(trim(substr($a, 1, -1))) . $q : $fix(trim($a));
		};
		$out = preg_replace_callback(
			"~/\\*.*?\\*/|((?:-webkit-)?image-set\\()((?:[^()\"']++|$s|\\([^()]*+\\))*+)\\)|url\\(\\s*+($s|[^\"'()\\s]*+)\\s*+\\)|(@import\\s+)($s)|[\\w-]+\\([^()]*+\\)|$s~is",
			static function (array $m) use ($fix, $set, $addr): string {
				if (null !== $m[1]) {
					return $m[1] . self::urls($m[2], $fix, true) . ')';
				}
				if (null !== $m[3]) {
					return 'url(' . $addr($m[3]) . ')';
				}
				if (null !== $m[4]) {
					return $m[4] . $addr($m[5]);
				}
				return $set && ('"' === $m[0][0] || "'" === $m[0][0]) ? $addr($m[0]) : $m[0];
			},
			$css,
			-1,
			$count,
			PREG_UNMATCHED_AS_NULL
		);
		return $out ?? $css;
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
