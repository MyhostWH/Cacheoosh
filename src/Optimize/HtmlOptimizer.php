<?php
/**
 * Front-end HTML rewrites built on WP_HTML_Tag_Processor (attribute edits only, no regex on the document).
 * Any failure returns the original HTML.
 */
declare(strict_types=1);

namespace MyHost\Cacheoosh\Optimize;

final class HtmlOptimizer {

	/** Scripts that must run immediately: frameworks, builders, payments, captchas, consent managers. */
	public const DELAY_KEEP = [
		'jquery', 'wp-i18n', 'wp-hooks', 'wp-polyfill', 'regenerator-runtime',
		'elementor', 'pro-elements-handlers', 'swiper', 'bricks', 'jet-', 'brxe',
		'wc-cart-fragments', 'cart-fragments', 'js-cookie', 'wc-add-to-cart', 'woocommerce-payments', 'wcpay', 'wc-stripe', 'stripe', 'paypal', 'braintree',
		'tranzila', 'cardcom', 'meshulam', 'icredit', 'payplus', 'pelecard',
		'recaptcha', 'turnstile', 'hcaptcha',
		'cookiebot', 'complianz', 'cookieyes', 'cookie-law-info', 'borlabs', 'usercentrics', 'termly', 'onetrust',
	];

	private const JS_TYPES = ['', 'text/javascript', 'application/javascript', 'module'];

	/** @return array<string,mixed> Every optimisation off. */
	public static function off(): array {
		return [
			'lcp_preload' => false, 'lazy' => false, 'lazy_skip' => 2, 'dimensions' => false,
			'yt_facade' => false, 'delay_bg_video' => false,
			'delay_js' => false, 'delay_exclude' => [], 'delay_timeout' => 10,
		];
	}

	/** The HTML API arrived in WordPress 6.2; below that the optimizer leaves pages untouched. */
	public static function supported(): bool {
		return class_exists('WP_HTML_Tag_Processor');
	}

	/**
	 * @param array<string,mixed>         $o    Options, see off().
	 * @param array<string,list<string>>|null $deps Script handle => dependency handles (defaults to $wp_scripts).
	 */
	public static function process(string $html, array $o, ?array $deps = null): string {
		if (!self::supported()) {
			return $html;
		}
		if (!$o['lcp_preload'] && !$o['lazy'] && !$o['yt_facade'] && !$o['delay_js'] && !$o['dimensions'] && !$o['delay_bg_video']) {
			return $html;
		}
		if (false === stripos($html, '</html>') || false === stripos($html, '<body') || false === stripos($html, '</body>')) {
			return $html;
		}
		try {
			$deps ??= self::registeredDeps();
			$dims = $o['dimensions'] ? self::attachmentIds($html) : [];
			// Before WordPress 6.5 inline code is unreadable: kept-handle data and document.write cannot be told apart, so delay nothing.
			$o['delay_js'] = $o['delay_js'] && method_exists('WP_HTML_Tag_Processor', 'get_modifiable_text') && false !== stripos($html, '<script');
			$keep = $o['delay_js'] ? self::keptHandles($html, array_merge(self::DELAY_KEEP, $o['delay_exclude']), $deps) : [];
			[$lcp, $preload] = $o['lcp_preload'] ? self::lcp($html) : [-1, ''];
			$p = new \WP_HTML_Tag_Processor($html);
			$img = 0;
			$delayed = 0;
			$touched = 0;
			$videos = 0;
			while ($p->next_tag()) {
				$tag = $p->get_tag();
				if ($o['delay_bg_video'] && self::holdBackgroundVideo($p)) {
					$videos++;
				}
				// Pending edits are re-checked on every later tag: apply them in batches (800 images: ~220 ms -> ~40 ms).
				if (('IMG' === $tag || 'IFRAME' === $tag || 'SCRIPT' === $tag) && 0 === ++$touched % 50) {
					$p->get_updated_html();
				}
				switch ($tag) {
					case 'IMG':
						if ($o['dimensions'] && $dims) {
							self::dimensions($p);
						}
						$n = $img++;
						if ($n === $lcp) {
							$p->set_attribute('fetchpriority', 'high');
							if ('lazy' === $p->get_attribute('loading')) {
								$p->remove_attribute('loading');
							}
						} elseif ($o['lazy'] && $n >= (int) $o['lazy_skip'] && self::lazyable($p)) {
							$p->set_attribute('loading', 'lazy');
						}
						break;
					case 'IFRAME':
						if ($o['yt_facade']) {
							self::youtube($p);
						}
						if ($o['lazy'] && self::lazyable($p)) {
							$p->set_attribute('loading', 'lazy');
						}
						break;
					case 'SCRIPT':
						if ($o['delay_js'] && self::delay($p, $keep, array_merge(self::DELAY_KEEP, $o['delay_exclude']))) {
							$delayed++;
						}
						break;
				}
			}
			$out = $p->get_updated_html();
			// The last </head> before <body>: an earlier one can sit inside a head script's string.
			if ('' !== $preload && false !== ($head = strripos(substr($out, 0, (int) stripos($out, '<body')), '</head>'))) {
				$out = substr($out, 0, $head) . $preload . substr($out, $head);
			}
			if ($delayed) {
				$out = self::injectLoader($out, (int) $o['delay_timeout']);
			}
			if ($videos) {
				$out = self::injectScript($out, 'cacheoosh-bgv', 'bgvideo.js');
			}
			return $out;
		} catch (\Throwable $e) {
			return $html;
		}
	}

	// ---- LCP image preload -----------------------------------------------------

	/**
	 * Pick the likely LCP image: the one core or the theme marked fetchpriority="high",
	 * else the first image that is not a logo, icon, SVG, data URI or under 300 px wide.
	 * @return array{int,string} Image ordinal (-1 if none) and the <link rel=preload> to add.
	 */
	private static function lcp(string $html): array {
		$p = new \WP_HTML_Tag_Processor($html);
		$i = -1;
		$first = null;
		$preloaded = [];
		$picture = false;
		while ($p->next_tag(['tag_closers' => 'visit'])) {
			$tag = $p->get_tag();
			if ('PICTURE' === $tag) {
				$picture = !$p->is_tag_closer();
			}
			if ($p->is_tag_closer()) {
				continue;
			}
			if ('LINK' === $tag && 'preload' === strtolower((string) $p->get_attribute('rel'))) {
				$preloaded[] = (string) $p->get_attribute('href');
				continue;
			}
			if ('IMG' !== $tag) {
				continue;
			}
			$i++;
			$src = (string) $p->get_attribute('src');
			$cand = [$i, $src, (string) $p->get_attribute('srcset'), (string) $p->get_attribute('sizes'), $picture];
			if ('high' === $p->get_attribute('fetchpriority')) {
				$first = $cand;
				break;
			}
			$width = $p->get_attribute('width');
			if (null === $first && '' !== $src && !str_starts_with($src, 'data:') && !preg_match('~\.svg(\?|$)~i', $src)
				&& !preg_match('~logo|icon|avatar|emoji~i', (string) $p->get_attribute('class') . ' ' . $src)
				&& (null === $width || (int) $width >= 300)) {
				$first = $cand;
			}
		}
		if (null === $first) {
			return [-1, ''];
		}
		[$i, $src, $srcset, $sizes, $inPicture] = $first;
		if ($inPicture || in_array($src, $preloaded, true)) {
			return [$i, '']; // The browser may pick a <source> instead; or already preloaded by core, the theme or another plugin.
		}
		$e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES);
		$link = '<link rel="preload" as="image" href="' . $e($src) . '"'
			. ('' !== $srcset ? ' imagesrcset="' . $e($srcset) . '"' : '')
			. ('' !== $sizes ? ' imagesizes="' . $e($sizes) . '"' : '')
			. ' fetchpriority="high">';
		return [$i, $link];
	}

	private static function lazyable(\WP_HTML_Tag_Processor $p): bool {
		$class = (string) $p->get_attribute('class');
		return null === $p->get_attribute('loading')
			&& 'high' !== $p->get_attribute('fetchpriority')
			&& null === $p->get_attribute('data-no-lazy')
			&& !preg_match('~\b(skip-lazy|no-lazy)\b~', $class);
	}

	// ---- YouTube facade -----------------------------------------------------

	/** Swap the player for a thumbnail via srcdoc: no YouTube JS until the visitor clicks. */
	private static function youtube(\WP_HTML_Tag_Processor $p): void {
		$src = (string) $p->get_attribute('src');
		if (null !== $p->get_attribute('srcdoc') || !preg_match('~^(?:https?:)?//(?:www\.)?(youtube(?:-nocookie)?)\.com/embed/([A-Za-z0-9_-]{11})(?:\?([^#]*))?~', $src, $m)) {
			return;
		}
		parse_str($m[3] ?? '', $query);
		$query['autoplay'] = '1';
		// Same host as the site used: a nocookie embed stays nocookie.
		$embed = 'https://www.' . $m[1] . '.com/embed/' . $m[2] . '?' . http_build_query($query);
		// Strip, don't encode: set_attribute() on WP < 6.9 does not double-encode, so &quot; would decode back into the srcdoc.
		$title = str_replace(['"', "'", '<', '>', '&'], '', (string) ($p->get_attribute('title') ?: __('YouTube video', 'cacheoosh')));
		$doc = '<style>*{padding:0;margin:0;overflow:hidden}html,body{height:100%}img,span{position:absolute;width:100%;top:0;bottom:0;margin:auto}img{height:100%;object-fit:cover}span{height:1.5em;text-align:center;font:48px/1.5 sans-serif;color:#fff;text-shadow:0 0 .5em #000}</style>'
			. '<a href="' . htmlspecialchars($embed, ENT_QUOTES) . '"><img src="https://i.ytimg.com/vi/' . $m[2] . '/hqdefault.jpg" alt="' . $title . '" loading="lazy"><span>&#9654;</span></a>';
		$p->set_attribute('srcdoc', $doc);
		$allow = (string) $p->get_attribute('allow');
		if ('' !== $allow && !str_contains($allow, 'autoplay')) {
			$p->set_attribute('allow', $allow . '; autoplay');
		}
	}

	// ---- JS delay -------------------------------------------------------------

	/**
	 * Handles that must not be delayed: keyword matches plus everything they depend on.
	 * @return array<string,true>
	 */
	private static function keptHandles(string $html, array $keywords, array $deps): array {
		$handles = array_keys($deps);
		$p = new \WP_HTML_Tag_Processor($html);
		$srcs = [];
		while ($p->next_tag('SCRIPT')) {
			if (preg_match('~^(.+)-js$~', (string) $p->get_attribute('id'), $m)) {
				$handles[] = $m[1];
				$srcs[$m[1]] = (string) $p->get_attribute('src');
			}
		}
		$keep = [];
		foreach (array_unique($handles) as $h) {
			if (self::matches($h . ' ' . ($srcs[$h] ?? ''), $keywords)) {
				self::keepWithDeps($h, $deps, $keep);
			}
		}
		return $keep;
	}

	private static function keepWithDeps(string $h, array $deps, array &$keep): void {
		if (isset($keep[$h])) {
			return;
		}
		$keep[$h] = true;
		foreach ($deps[$h] ?? [] as $d) {
			self::keepWithDeps($d, $deps, $keep);
		}
	}

	/** @return bool True when the script was delayed. */
	private static function delay(\WP_HTML_Tag_Processor $p, array $keep, array $keywords): bool {
		$type = strtolower(trim((string) $p->get_attribute('type')));
		if (!in_array($type, self::JS_TYPES, true) || null !== $p->get_attribute('data-no-delay') || null !== $p->get_attribute('nomodule')) {
			return false; // nomodule never loads in modern browsers, so the loader would wait for it forever.
		}
		if (null === $p->get_attribute('src') && ('module' === $type || str_contains((string) $p->get_modifiable_text(), 'document.write'))) {
			return false; // Replayed after the page closed, document.write would blank it. An inline module gives no load event to wait for.
		}
		$id = (string) $p->get_attribute('id');
		$src = (string) $p->get_attribute('src');
		if (preg_match('~^(.+)-js(?:-(extra|before|after|translations))?$~', $id, $m)) {
			if (isset($keep[$m[1]])) {
				return false; // The script, or the inline data it needs, belongs to a kept handle.
			}
		} elseif (self::matches($id . ' ' . $src . ' ' . ('' === $src ? substr((string) $p->get_modifiable_text(), 0, 500) : ''), $keywords)) {
			return false;
		}
		if ('' !== $type) {
			$p->set_attribute('data-cacheoosh-type', $type);
		}
		$p->set_attribute('type', 'text/cacheoosh-delay');
		return true;
	}

	private static function matches(string $haystack, array $keywords): bool {
		$haystack = strtolower($haystack);
		foreach ($keywords as $k) {
			if ('' !== $k && str_contains($haystack, strtolower((string) $k))) {
				return true;
			}
		}
		return false;
	}

	private static function injectLoader(string $html, int $timeout): string {
		$pos = strripos($html, '</body>');
		if (false === $pos) {
			return $html;
		}
		$js = JsMinifier::minify(trim((string) file_get_contents(dirname(__DIR__, 2) . '/assets/front/delay.js'))); // Readable file, small inline copy.
		$tag = wp_get_inline_script_tag($js, ['id' => 'cacheoosh-delay', 'data-timeout' => (string) max(0, $timeout)]);
		return substr($html, 0, $pos) . $tag . substr($html, $pos);
	}

	// ---- Elementor background videos ---------------------------------------------

	/**
	 * Elementor starts a background video (Vimeo, YouTube or a file) when its frontend script
	 * reads "video" in data-settings. Show it as a plain background until the first interaction;
	 * bgvideo.js then puts "video" back and asks Elementor to set the element up again.
	 */
	private static function holdBackgroundVideo(\WP_HTML_Tag_Processor $p): bool {
		$settings = $p->get_attribute('data-settings');
		if (!is_string($settings) || !str_contains($settings, '"background_background":"video"') || !str_contains($settings, 'background_video_link')) {
			return false;
		}
		$p->set_attribute('data-settings', str_replace('"background_background":"video"', '"background_background":"classic"', $settings));
		$p->set_attribute('data-cacheoosh-bgv', true);
		return true;
	}

	private static function injectScript(string $html, string $id, string $file): string {
		$pos = strripos($html, '</body>');
		if (false === $pos) {
			return $html;
		}
		$js = JsMinifier::minify(trim((string) file_get_contents(dirname(__DIR__, 2) . '/assets/front/' . $file)));
		return substr($html, 0, $pos) . wp_get_inline_script_tag($js, ['id' => $id, 'data-no-delay' => true]) . substr($html, $pos);
	}

	/** @return array<string,list<string>> */
	private static function registeredDeps(): array {
		$out = [];
		if (function_exists('wp_scripts')) {
			foreach (wp_scripts()->registered as $h => $s) {
				$out[$h] = $s->deps;
			}
		}
		return $out;
	}

	// ---- Missing image dimensions (CLS) ----------------------------------------

	/** @return list<int> Attachment IDs found in wp-image-N classes; primes caches in one query each. */
	private static function attachmentIds(string $html): array {
		preg_match_all('~wp-image-(\d+)~', $html, $m);
		$ids = array_values(array_unique(array_map('intval', $m[1])));
		if ($ids && function_exists('_prime_post_caches')) {
			_prime_post_caches($ids, false, true);
		}
		return $ids;
	}

	private static function dimensions(\WP_HTML_Tag_Processor $p): void {
		if (null !== $p->get_attribute('width') && null !== $p->get_attribute('height')) {
			return;
		}
		if (!preg_match('~wp-image-(\d+)~', (string) $p->get_attribute('class'), $m)) {
			return;
		}
		$id = (int) $m[1];
		$size = wp_image_src_get_dimensions((string) $p->get_attribute('src'), (array) wp_get_attachment_metadata($id), $id);
		if ($size) {
			$p->set_attribute('width', (string) $size[0]);
			$p->set_attribute('height', (string) $size[1]);
		}
	}
}
