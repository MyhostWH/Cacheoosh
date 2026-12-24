<?php
declare(strict_types=1);

namespace MyHost\Cacheoosh\Integrations;

/**
 * Cookie Banner Pro's Deep Blocking sets DONOTCACHEPAGE so no cache keeps a copy made before
 * its blocking ran. Cacheoosh saves from an outer output buffer, after the plugin's own buffer has
 * blocked the trackers, so that copy is safe and the flag is ignored when only this plugin set it.
 * The banner applies a returning visitor's choice in the browser; pages rendered for a visitor
 * with a consent cookie are never saved (Plugin: store_skip_cookies).
 */
final class CookieBannerPro {

	public const COOKIE = 'cbp_consent';

	private static ?bool $before = null;
	private static bool $claimed = false;
	private static bool $other = false;

	public static function register(): void {
		add_action('template_redirect', [self::class, 'mark'], 9); // The plugin sets the flag at priority 10: anything earlier counts as someone else's.
		add_action('donotcachepage', [self::class, 'claim']);
	}

	/** Remembers whether something else set the flag before the plugin could. */
	public static function mark(): void {
		self::$before = defined('DONOTCACHEPAGE');
	}

	/** The signal counts only when the plugin's own blocker raised it; any other sender keeps the flag in force. */
	public static function claim(): void {
		foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 8) as $frame) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- tells which plugin raised DONOTCACHEPAGE.
			if ('CBP_Content_Blocker' === ($frame['class'] ?? '')) {
				self::$claimed = true;
				return;
			}
		}
		self::$other = true;
	}

	/** True when Cookie Banner Pro alone set DONOTCACHEPAGE for this request. */
	public static function owns(): bool {
		return self::$claimed && !self::$other && false === self::$before;
	}

	public static function reset(): void {
		self::$before = null;
		self::$claimed = false;
		self::$other = false;
	}
}
