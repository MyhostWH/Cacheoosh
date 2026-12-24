<?php
/**
 * Conservative JavaScript minifier: removes comments, indentation, blank lines and spaces next to
 * punctuation. Line breaks are kept, so automatic semicolon insertion behaves exactly as before.
 * No renaming, no rewriting. Anything it cannot read with certainty returns the input unchanged.
 */
declare(strict_types=1);

namespace MyHost\Cacheoosh\Optimize;

final class JsMinifier {

	/** Part of every copy's name: bump when output changes, so old copies are not reused. */
	public const VERSION = '2';

	/** A space next to one of these can go (never between "<" and "!", which would start an HTML comment). */
	private const PUNCT = '{}()[];,:=<>&|!*%^~';
	/** After these words a "/" starts a regular expression, not a division. */
	private const REGEX_AFTER = ['return', 'typeof', 'instanceof', 'in', 'of', 'new', 'delete', 'void', 'throw', 'case', 'do', 'else', 'yield', 'await'];

	/** Files that find other files relative to their own URL break when served from another folder. */
	public static function risky(string $js): bool {
		return (bool) preg_match('~currentScript|document\.scripts|webpack|importScripts|\bWorker\s*\(|\bimport\s*\(|import\.meta|(?:^|[;}])\s*import[\s{*\'"]|(?:^|[;}])\s*export[\s{*]~m', $js);
	}

	public static function minify(string $js): string {
		if (str_contains($js, "\u{2028}") || str_contains($js, "\u{2029}")) {
			return $js; // JS line terminators this tokenizer does not track: keep the file as written.
		}
		$in =str_replace(["\r\n", "\r"], "\n", $js);
		$n = strlen($in);
		$out = '';
		$ws = ''; // Pending whitespace: '', ' ' or "\n".
		$value = false; // True when the last token ends a value, so "/" is a division.
		$word = ''; // The previous token, when it was a word.
		$parens = []; // Per open "(": true when it follows if/for/while/with, so its ")" ends a statement head.
		$i = 0;
		while ($i < $n) {
			$c = $in[$i];
			if (' ' === $c || "\t" === $c || "\f" === $c || "\v" === $c) {
				$ws = '' === $ws ? ' ' : $ws;
				$i++;
				continue;
			}
			if ("\n" === $c) {
				$ws = "\n";
				$i++;
				continue;
			}
			$next = $in[$i + 1] ?? '';
			if ('/' === $c && '/' === $next) {
				$end = strpos($in, "\n", $i);
				$i = false === $end ? $n : $end;
				continue;
			}
			if ('/' === $c && '*' === $next) {
				$end = strpos($in, '*/', $i + 2);
				if (false === $end) {
					return $js;
				}
				$body = substr($in, $i, $end + 2 - $i);
				$i = $end + 2;
				if ('!' === ($body[2] ?? '')) {
					self::emit($out, $ws, $body);
					continue;
				}
				$ws = str_contains($body, "\n") ? "\n" : ('' === $ws ? ' ' : $ws);
				continue;
			}
			if ("'" === $c || '"' === $c) {
				$end = self::stringEnd($in, $i, $c);
				if (null === $end) {
					return $js;
				}
				self::emit($out, $ws, substr($in, $i, $end - $i));
				$i = $end;
				$value = true;
				$word = '';
				continue;
			}
			if ('`' === $c) {
				$end = self::templateEnd($in, $i);
				if (null === $end) {
					return $js;
				}
				self::emit($out, $ws, substr($in, $i, $end - $i));
				$i = $end;
				$value = true;
				$word = '';
				continue;
			}
			if ('/' === $c && !$value) {
				$end = self::regexEnd($in, $i);
				if (null !== $end) {
					self::emit($out, $ws, substr($in, $i, $end - $i));
					$i = $end;
					$value = true;
					$word = '';
				$word = '';
					continue;
				}
				// No closing "/" on this line: it was a division after all.
			}
			if (self::isWord($c)) {
				$j = $i;
				while ($j < $n && self::isWord($in[$j])) {
					$j++;
				}
				$word = substr($in, $i, $j - $i);
				self::emit($out, $ws, $word);
				$i = $j;
				$value = !in_array($word, self::REGEX_AFTER, true);
				continue;
			}
			if (('+' === $c || '-' === $c) && $next === $c) {
				self::emit($out, $ws, $c . $c);
				$i += 2;
				$word = '';
				continue; // $value unchanged: after "i++" a "/" divides, after a prefix "++" it does not.
			}
			self::emit($out, $ws, $c);
			$i++;
			if ('(' === $c) {
				$parens[] = in_array($word, ['if', 'for', 'while', 'with'], true);
			}
			// After "]" or a plain ")" a "/" divides; after "if (...)" and the like, or "}", it starts a regex.
			$value = ']' === $c || (')' === $c && !array_pop($parens));
			$word = '';
		}
		return $out;
	}

	private static function emit(string &$out, string &$ws, string $text): void {
		if ('' !== $ws && '' !== $out) {
			$last = substr($out, -1);
			if ("\n" === $ws) {
				$out .= "\n";
			} elseif ("\n" !== $last && ('<' === $last && '!' === $text[0] || (!str_contains(self::PUNCT, $last) && !str_contains(self::PUNCT, $text[0])))) {
				$out .= ' ';
			}
		}
		$ws = '';
		$out .= $text;
	}

	private static function isWord(string $c): bool {
		return ctype_alnum($c) || '_' === $c || '$' === $c || '\\' === $c || ord($c) > 127;
	}

	/** Index just after the closing quote, or null if the string is not closed on its line. */
	private static function stringEnd(string $s, int $i, string $q): ?int {
		$n = strlen($s);
		for ($j = $i + 1; $j < $n; $j++) {
			if ('\\' === $s[$j]) {
				$j++;
			} elseif ($q === $s[$j]) {
				return $j + 1;
			} elseif ("\n" === $s[$j]) {
				return null;
			}
		}
		return null;
	}

	/** Index just after the closing backtick; ${...} parts are skipped verbatim, nesting included. */
	private static function templateEnd(string $s, int $i): ?int {
		$n = strlen($s);
		for ($j = $i + 1; $j < $n; $j++) {
			if ('\\' === $s[$j]) {
				$j++;
			} elseif ('`' === $s[$j]) {
				return $j + 1;
			} elseif ('$' === $s[$j] && '{' === ($s[$j + 1] ?? '')) {
				$j = self::exprEnd($s, $j + 2);
				if (null === $j) {
					return null;
				}
			}
		}
		return null;
	}

	/** Index of the "}" closing a template expression that starts at $i. */
	private static function exprEnd(string $s, int $i): ?int {
		$n = strlen($s);
		$depth = 0;
		for ($j = $i; $j < $n; $j++) {
			$c = $s[$j];
			if ("'" === $c || '"' === $c) {
				$e = self::stringEnd($s, $j, $c);
			} elseif ('`' === $c) {
				$e = self::templateEnd($s, $j);
			} elseif ('{' === $c) {
				$depth++;
				continue;
			} elseif ('}' === $c) {
				if (0 === $depth--) {
					return $j;
				}
				continue;
			} else {
				continue;
			}
			if (null === $e) {
				return null;
			}
			$j = $e - 1;
		}
		return null;
	}

	/** Index just after a regex literal's flags, or null if no closing "/" on this line. */
	private static function regexEnd(string $s, int $i): ?int {
		$n = strlen($s);
		$class = false;
		for ($j = $i + 1; $j < $n; $j++) {
			$c = $s[$j];
			if ("\n" === $c) {
				return null;
			}
			if ('\\' === $c) {
				$j++;
			} elseif ('[' === $c) {
				$class = true;
			} elseif (']' === $c) {
				$class = false;
			} elseif ('/' === $c && !$class) {
				for ($j++; $j < $n && ctype_alpha($s[$j]); $j++);
				return $j;
			}
		}
		return null;
	}
}
