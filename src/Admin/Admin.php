<?php
declare(strict_types=1);

namespace MyHost\Cacheoosh\Admin;

use MyHost\Cacheoosh\Cache\Purger;
use MyHost\Cacheoosh\Preload;
use MyHost\Cacheoosh\Settings;

final class Admin {

	public const SLUG = 'cacheoosh';

	/** @return array<string,array{0:string,1:string}> page slug => [label, icon name in icons.svg] */
	private static function tabs(): array {
		$tabs = [
			self::SLUG => [__('Dashboard', 'cacheoosh'), 'dash'],
			self::SLUG . '-cache' => [__('Cache', 'cacheoosh'), 'cache'],
			self::SLUG . '-optimize' => [__('Optimize', 'cacheoosh'), 'opt'],
			self::SLUG . '-preload' => [__('Preload', 'cacheoosh'), 'pre'],
			self::SLUG . '-exclusions' => [__('Exclusions', 'cacheoosh'), 'exc'],
			self::SLUG . '-database' => [__('Database', 'cacheoosh'), 'db'],
			self::SLUG . '-tools' => [__('Tools', 'cacheoosh'), 'tool'],
		];
		if (\MyHost\Cacheoosh\Integrations\WooCommerce::active()) {
			$tabs = array_slice($tabs, 0, 3, true) + [self::SLUG . '-woocommerce' => [__('WooCommerce', 'cacheoosh'), 'cart']] + array_slice($tabs, 3, null, true);
		}
		return $tabs;
	}

	public static function register(): void {
		add_action('admin_menu', [self::class, 'menu']);
		add_action('admin_enqueue_scripts', [self::class, 'deactivateAssets']);
		add_action('admin_notices', [Health::class, 'preloadNotice']);
		add_filter('plugin_action_links_' . plugin_basename(CACHEOOSH_FILE), static fn(array $l) => array_merge(['<a href="' . esc_url(admin_url('admin.php?page=' . self::SLUG)) . '">' . esc_html__('Settings', 'cacheoosh') . '</a>'], $l));
	}

	/** Plugin version plus file time: browsers (and our year-long browser cache) fetch a changed file at once. */
	public static function assetVersion(string $file): string {
		return CACHEOOSH_VERSION . '-' . (int) @filemtime(CACHEOOSH_DIR . 'assets/admin/' . $file);
	}

	/** The deactivate dialog: plugins screen only, one small script with its own styles. */
	public static function deactivateAssets(string $hook): void {
		if ('plugins.php' !== $hook || !current_user_can('activate_plugins')) {
			return;
		}
		wp_enqueue_script('cacheoosh-deactivate', plugins_url('assets/admin/deactivate.js', CACHEOOSH_FILE), [], self::assetVersion('deactivate.js'), ['in_footer' => true, 'strategy' => 'defer']);
		wp_add_inline_script('cacheoosh-deactivate', 'window.cacheooshBye=' . wp_json_encode([
			'plugin' => plugin_basename(CACHEOOSH_FILE),
			'root' => esc_url_raw(rest_url('cacheoosh/v1/')),
			'nonce' => wp_create_nonce('wp_rest'),
			'title' => __('Leaving already?', 'cacheoosh'),
			'text' => __('Turning Cacheoosh off removes every file it added to the server straight away. What should happen to your settings?', 'cacheoosh'),
			'keep' => [__('Keep settings', 'cacheoosh'), __('Turn it on again and everything is as it was.', 'cacheoosh')],
			'wipe' => [__('Remove everything', 'cacheoosh'), __('Settings, cache and queues. This cannot be undone.', 'cacheoosh')],
			'go' => __('Deactivate', 'cacheoosh'),
			'goWipe' => __('Remove and deactivate', 'cacheoosh'),
			'cancel' => __('Cancel', 'cacheoosh'),
			'failed' => __('Could not remove. Try again', 'cacheoosh'),
		]) . ';', 'before');
	}

	public static function menu(): void {
		$hooks = [add_menu_page('Cacheoosh', 'Cacheoosh', 'manage_options', self::SLUG, [self::class, 'render'], 'dashicons-performance', 80)];
		foreach (self::tabs() as $slug => [$label]) {
			$hooks[] = add_submenu_page(self::SLUG, $label . ' ‹ Cacheoosh', $label, 'manage_options', $slug, [self::class, 'render']);
		}
		foreach (array_unique(array_filter($hooks)) as $hook) {
			add_action('load-' . $hook, [self::class, 'assets']);
		}
	}

	public static function assets(): void {
		add_filter('admin_body_class', static fn(string $c): string => $c . ' mc-screen');
		add_action('admin_enqueue_scripts', static function (): void {
			wp_enqueue_style('cacheoosh-admin', plugins_url('assets/admin/admin.css', CACHEOOSH_FILE), [], self::assetVersion('admin.css'));
			wp_enqueue_script('cacheoosh-admin', plugins_url('assets/admin/admin.js', CACHEOOSH_FILE), [], self::assetVersion('admin.js'), ['in_footer' => true, 'strategy' => 'defer']);
			wp_add_inline_script('cacheoosh-admin', 'window.cacheoosh=' . wp_json_encode([
				'root' => esc_url_raw(rest_url('cacheoosh/v1/')),
				'nonce' => wp_create_nonce('wp_rest'),
				'confirm' => [
					'disable' => __('Disable the page cache and remove all Cacheoosh files?', 'cacheoosh'),
					'reset' => __('Reset all Cacheoosh settings to their defaults?', 'cacheoosh'),
					/* translators: %s: what will be deleted, e.g. "Post revisions" */
					'clean' => __("Did you back up your database?\n\nThis permanently deletes: %s.\nIt cannot be undone.", 'cacheoosh'),
				],
				'error' => __('Something went wrong. Nothing was changed.', 'cacheoosh'),
				'unsaved' => __('Unsaved changes', 'cacheoosh'),
				'save' => __('Save', 'cacheoosh'),
				'undo' => __('Undo', 'cacheoosh'),
				'remove' => __('Remove', 'cacheoosh'),
				'page' => admin_url('admin.php?page='),
				'noHeader' => __('no X-Cacheoosh-Cache header', 'cacheoosh'),
				'close' => __('Close', 'cacheoosh'),
				/* translators: %s: seconds */
				'age' => __('cached %s s ago', 'cacheoosh'),
				'badJson' => __('That file is not a Cacheoosh settings export.', 'cacheoosh'),
			]) . ';', 'before');
		});
	}

	public static function render(): void {
		$page = sanitize_key((string) ($_GET['page'] ?? self::SLUG)); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks the admin screen, changes nothing.
		$tabs = self::tabs();
		$page = isset($tabs[$page]) ? $page : self::SLUG;
		$st = Rest::status();
		$s = Settings::all();
		$due = self::wizardDue();
		if (!$due && !get_option('cacheoosh_wizard_done')) {
			update_option('cacheoosh_wizard_done', '1', false); // Existing installs never see the wizard unasked.
		}
		?>
		<div class="wrap mc">
		<?php
		// Coming from another tab: no entrance animation, so a switch feels like one page.
		wp_print_inline_script_tag('/page=cacheoosh/.test(document.referrer)&&document.currentScript.parentNode.classList.add("mc-quiet")');
		// Hovered tabs are rendered ahead, so a click shows them at once.
		wp_print_inline_script_tag((string) wp_json_encode(['prerender' => [['where' => ['selector_matches' => '.mc-nav a'], 'eagerness' => 'moderate']]]), ['type' => 'speculationrules']);
		?>
			<?php echo self::sprite(); // phpcs:ignore WordPress.Security.EscapeOutput -- our own static SVG file. ?>
			<header class="mc-top mc-in">
				<h1 class="mc-logo" dir="ltr"><?php self::printIcon('bolt'); ?><span>Cache<em>oosh</em></span><small>v<?php echo esc_html(CACHEOOSH_VERSION); ?></small></h1>
				<div class="mc-acts">
					<label class="mc-find"><?php self::printIcon('search'); ?><input id="mc-find" type="search" autocomplete="off" placeholder="<?php esc_attr_e('Find a setting…', 'cacheoosh'); ?>" aria-label="<?php esc_attr_e('Find a setting', 'cacheoosh'); ?>"><kbd>/</kbd></label>
					<?php if ($st['enabled']) : ?>
						<?php if ($s['preload']) : ?>
							<button class="mc-btn mc-btn-ghost" data-mc="preload"><?php self::printIcon('pre'); ?><?php esc_html_e('Preload', 'cacheoosh'); ?></button>
						<?php endif; ?>
						<button class="mc-btn" data-mc="purge"><?php self::printIcon('sun'); ?><span><?php esc_html_e('Purge all', 'cacheoosh'); ?></span></button>
					<?php endif; ?>
				</div>
			</header>
			<hr class="wp-header-end">

			<nav class="mc-nav mc-in" style="--d:1" aria-label="<?php esc_attr_e('Cacheoosh sections', 'cacheoosh'); ?>">
				<?php foreach ($tabs as $slug => [$label, $icon]) : ?>
					<a href="<?php echo esc_url(admin_url('admin.php?page=' . $slug)); ?>" data-tab="<?php echo esc_attr($slug); ?>" class="<?php echo $slug === $page ? 'is-active' : ''; ?>" <?php echo $slug === $page ? 'aria-current="page"' : ''; ?>>
						<?php self::printIcon($icon); ?><?php echo esc_html($label); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<p class="mc-note is-warn" data-mc-beta><?php esc_html_e('Cacheoosh is still experimental. Test your site after each change and keep a backup. If something breaks, switch the cache to OFF or deactivate the plugin.', 'cacheoosh'); ?></p>
			<div class="mc-toast" role="status" aria-live="polite"></div>
			<?php if ($due || self::SLUG . '-tools' === $page) { self::wizard($st, $due); } ?>

			<main class="mc-body">
				<?php
				match ($page) {
					self::SLUG . '-cache' => self::tabCache($s, $st),
					self::SLUG . '-optimize' => self::tabOptimize($s, $st),
					self::SLUG . '-preload' => self::tabPreload($s, $st),
					self::SLUG . '-database' => self::tabDatabase($s, $st),
					self::SLUG . '-woocommerce' => self::tabWoo($s, $st),
					self::SLUG . '-exclusions' => self::tabExclusions($s),
					self::SLUG . '-tools' => self::tabTools($st),
					default => self::tabDashboard($st),
				};
				?>
			</main>
		</div>
		<?php
	}

	// ---- Tabs ---------------------------------------------------------------

	private static function tabDashboard(array $st): void {
		$s = Settings::all();
		$mode = !$st['enabled'] ? 'OFF' : ('htaccess' === $st['serve_path'] ? 'TURBO' : 'FAST');
		$desc = [
			'OFF' => __('The page cache is off. Turning it on changes nothing until you click the button, and turning it off removes every file Cacheoosh added.', 'cacheoosh'),
			'TURBO' => __('Pages are sent straight from the server, without loading WordPress or PHP.', 'cacheoosh'),
			'FAST' => __('Pages are sent from the cache, without loading WordPress.', 'cacheoosh'),
		][$mode];
		$last = (int) get_option('cacheoosh_last_purge', 0);
		// Every on/off optimisation counts, not the cache's own switches.
		$toggles = array_keys(array_filter(Settings::defaults(), 'is_bool'));
		$toggles = array_values(array_diff($toggles, ['enabled', 'turbo', 'mobile', 'debug', 'preload', 'preload_refresh']));
		$on = count(array_filter($toggles, static fn($k) => !empty($s[$k])));
		$maxBytes = max(1, (int) $s['max_mb'] * MB_IN_BYTES);
		?>
		<section class="mc-hero mc-in <?php echo 'OFF' === $mode ? 'is-off' : ''; ?>" style="--d:2">
			<div>
				<p><?php echo esc_html($desc); ?></p>
				<small>
					<span class="mc-pulse" aria-hidden="true"></span>
					<?php 'OFF' === $mode ? esc_html_e('Off', 'cacheoosh') : esc_html_e('Active', 'cacheoosh'); ?>
					<?php if ($last && 'OFF' !== $mode) : ?>
						<?php /* translators: %s: time since the last full purge, e.g. "2 hours" */ ?>
						<span class="mc-last">· <?php printf(esc_html__('cleared %s ago', 'cacheoosh'), esc_html(human_time_diff($last))); ?></span>
					<?php endif; ?>
				</small>
				<div class="mc-btns">
					<?php if ($st['enabled']) : ?>
						<button class="mc-btn mc-btn-ghost mc-btn-sm" data-mc="disable"><?php esc_html_e('Turn off', 'cacheoosh'); ?></button>
					<?php else : ?>
						<button class="mc-btn mc-btn-x mc-btn-lg" data-mc="enable"><?php self::printIcon('bolt'); ?><?php esc_html_e('Turn on page cache', 'cacheoosh'); ?></button>
					<?php endif; ?>
				</div>
			</div>
			<div class="mc-word" data-mc-word role="img" aria-label="<?php echo esc_attr($mode); ?>">
				<svg class="mc-lines" viewBox="0 0 130 80" preserveAspectRatio="none" aria-hidden="true"><path d="M0 16H125"/><path d="M30 40H125"/><path d="M60 64H125"/></svg>
				<?php foreach (str_split($mode) as $i => $letter) : ?><span style="--l:<?php echo (int) $i; ?>"><?php echo esc_html($letter); ?></span><?php endforeach; ?><span class="mc-stop" style="--l:<?php echo (int) strlen($mode); ?>">.</span>
			</div>
		</section>

		<?php if ($st['enabled']) : ?>
			<?php foreach (array_filter([Health::writeFailed(), Health::turboWarning(), Health::preloadWarning(), ...Health::blockers()]) as $warning) : ?>
				<p class="mc-note is-warn"><?php echo esc_html($warning); ?></p>
			<?php endforeach; ?>
		<?php endif; ?>

		<div class="mc-stats mc-in" style="--d:4">
			<?php
			/* translators: %s: number of files */
			self::stat('page', __('Cached pages', 'cacheoosh'), '<span data-count="' . (int) $st['pages'] . '">' . esc_html(number_format_i18n($st['pages'])) . '</span>', sprintf(__('%s files, with compressed copies', 'cacheoosh'), number_format_i18n($st['files'])));
			/* translators: %s: cache size limit, e.g. "2 GB" */
			self::stat('disk', __('Disk used', 'cacheoosh'), esc_html(size_format($st['bytes']) ?: '0 B'), sprintf(__('of %s', 'cacheoosh'), size_format($maxBytes)), min(100, $st['bytes'] / $maxBytes * 100));
			/* translators: %s: number of pages waiting */
			self::stat('pre', __('Preloaded today', 'cacheoosh'), '<span data-count="' . (int) $st['warmed'] . '">' . esc_html(number_format_i18n($st['warmed'])) . '</span>', $st['paused'] ? __('paused', 'cacheoosh') . ': ' . $st['paused'] : sprintf(__('Waiting: %s', 'cacheoosh'), number_format_i18n($st['queue'])));
			self::stat('dial', __('Optimisations on', 'cacheoosh'), '<span data-count="' . $on . '" data-mc-on>' . $on . '</span><i>/' . count($toggles) . '</i>', '', $toggles ? $on / count($toggles) * 100 : 0, 'data-mc-total="' . count($toggles) . '"');
			?>
		</div>
		<p class="mc-help-line"><?php esc_html_e('Counts are measured by the hourly cleanup.', 'cacheoosh'); ?> <button type="button" class="mc-btn mc-btn-light mc-btn-sm" data-mc="refresh"><?php esc_html_e('Refresh counts', 'cacheoosh'); ?></button></p>

		<?php self::boost($s); ?>

		<div class="mc-check mc-in" style="--d:8">
			<div class="mc-sec-head">
				<h2><?php self::printIcon('search'); ?><?php esc_html_e('Check a page', 'cacheoosh'); ?></h2>
				<p><?php esc_html_e('Fetch any URL of this site and see whether it was served from the cache.', 'cacheoosh'); ?></p>
			</div>
			<div>
				<form class="mc-inline" data-mc-action="check">
					<input type="url" name="url" dir="ltr" required value="<?php echo esc_attr(home_url('/')); ?>" aria-label="<?php esc_attr_e('Page address', 'cacheoosh'); ?>">
					<button class="mc-btn" type="submit"><?php esc_html_e('Check', 'cacheoosh'); ?></button>
				</form>
				<div class="mc-badges" data-mc-badges aria-live="polite"></div>
			</div>
		</div>
		<?php
	}

	/** Recommended optimisations that are off and work on this site, as one-click chips. */
	private static function boost(array $s): void {
		$names = [
			'defer_js' => [__('Defer scripts', 'cacheoosh'), 'script'],
			'lazy' => [__('Lazy-load images', 'cacheoosh'), 'img'],
			'local_gfonts' => [__('Local Google Fonts', 'cacheoosh'), 'font'],
			'font_swap' => [__('Text while fonts load', 'cacheoosh'), 'swap'],
			'browser_cache' => [__('Browser cache', 'cacheoosh'), 'sun'],
			'lcp_preload' => [__('Preload the main image', 'cacheoosh'), 'up'],
			'dimensions' => [__('Image width and height', 'cacheoosh'), 'img'],
		];
		$works = [
			'browser_cache' => \MyHost\Cacheoosh\Serve\Installer::serverSupportsRules(),
			'defer_js' => \MyHost\Cacheoosh\Optimize\Optimizer::deferSupported(),
			'lazy' => \MyHost\Cacheoosh\Optimize\HtmlOptimizer::supported(),
			'lcp_preload' => \MyHost\Cacheoosh\Optimize\HtmlOptimizer::supported(),
			'dimensions' => \MyHost\Cacheoosh\Optimize\HtmlOptimizer::supported(),
		];
		$off = array_filter(self::RECOMMENDED, static fn($k) => empty($s[$k]) && ($works[$k] ?? true));
		if (!$off) {
			return;
		}
		?>
		<div class="mc-deep mc-in" style="--d:6">
			<div class="mc-card-x" data-mc-tilt>
				<div>
					<h3><?php esc_html_e('Your site can go faster.', 'cacheoosh'); ?></h3>
					<p><?php esc_html_e('Click one to turn it on. The cache is cleared so every page uses it. You can turn it off again on the Optimize tab.', 'cacheoosh'); ?></p>
					<div class="mc-chips">
						<?php foreach ($off as $k) : ?>
							<button type="button" class="mc-boost" data-mc-boost="<?php echo esc_attr($k); ?>"><?php self::printIcon($names[$k][1]); ?><?php echo esc_html($names[$k][0]); ?></button>
						<?php endforeach; ?>
					</div>
				</div>
				<button type="button" class="mc-btn mc-btn-x" data-mc-boost-all><?php self::printIcon('bolt'); ?><?php esc_html_e('Turn on all', 'cacheoosh'); ?></button>
			</div>
		</div>
		<?php
	}

	/** @param string $value Already-escaped HTML for the big number. */
	private static function stat(string $icon, string $label, string $value, string $note = '', ?float $bar = null, string $attr = ''): void {
		printf(
			'<div class="mc-stat" %1$s><div class="mc-stat-label">%2$s%3$s</div><strong>%4$s</strong>%5$s%6$s</div>',
			$attr, // phpcs:ignore WordPress.Security.EscapeOutput -- static attribute string built above.
			self::icon($icon), // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in icon().
			esc_html($label),
			$value, // phpcs:ignore WordPress.Security.EscapeOutput -- escaped by the caller.
			'' !== $note ? '<small>' . esc_html($note) . '</small>' : '',
			null !== $bar ? '<div class="mc-bar"><i style="--w:' . esc_attr((string) round($bar, 1)) . '%"></i></div>' : ''
		);
	}

	private static function tabCache(array $s, array $st): void {
		$cur = !$st['enabled'] ? 'off' : ('htaccess' === $st['serve_path'] ? 'turbo' : 'fast');
		$modes = [
			'turbo' => ['TURBO', __('Pages are sent straight from the server, without loading WordPress or PHP.', 'cacheoosh')],
			'fast' => ['FAST', __('Pages are sent from the cache, without loading WordPress.', 'cacheoosh')],
			'off' => ['OFF', __('Every page is built by WordPress on each visit.', 'cacheoosh')],
		];
		self::sectionStart(__('How pages are served', 'cacheoosh'), 'bolt', __('Click a mode to switch. Cacheoosh checks TURBO works before using it.', 'cacheoosh'), 2);
		$turbo = \MyHost\Cacheoosh\Serve\Installer::serverSupportsRules();
		if (!$turbo) {
			$modes['turbo'][1] = __('Needs Apache or LiteSpeed. This server does not read .htaccess.', 'cacheoosh');
		}
		echo '<div class="mc-modes" role="radiogroup" aria-label="' . esc_attr__('How pages are served', 'cacheoosh') . '">';
		foreach ($modes as $k => [$name, $text]) {
			printf(
				'<button type="button" class="mc-mode %s" data-mc-mode="%s" role="radio" aria-checked="%s"%s><em>%s</em><b>%s</b><small>%s</small></button>',
				$k === $cur ? 'is-cur' : '',
				esc_attr($k),
				$k === $cur ? 'true' : 'false',
				('turbo' === $k && !$turbo) ? ' disabled data-off' : '',
				$k === $cur ? esc_html__('Now', 'cacheoosh') : '&nbsp;',
				esc_html($name),
				esc_html($text)
			);
		}
		echo '</div>';
		self::sectionEnd();
		self::diskReport($s);
		?>
		<form class="mc-form" data-mc-form>
			<?php
			self::sectionStart(__('Cache behaviour', 'cacheoosh'), 'cache', '', 4);
			self::toggle('mobile', $s['mobile'], __('Separate cache for mobile', 'cacheoosh'), __('Turn on only if your theme prints different HTML on phones. Doubles the number of cached files.', 'cacheoosh'));
			if (\MyHost\Cacheoosh\Serve\Installer::serverSupportsRules()) {
				self::toggle('browser_cache', $s['browser_cache'], __('Browser cache for static files', 'cacheoosh'), __('Visitors\' browsers keep CSS, JavaScript and fonts for a year and images for six months, so repeat visits download almost nothing. Pages themselves are always checked for changes. If you replace an image under the same file name, returning visitors may see the old one for a while.', 'cacheoosh'));
			}
			self::toggle('debug', $s['debug'], __('Debug header', 'cacheoosh'), __('Adds X-Cacheoosh-Cache to responses: HIT-TURBO (served by the web server, no PHP), HIT-FAST (served by the light Cacheoosh PHP file), MISS-SAVED (built by WordPress, now cached) or LIVE- with the reason it was not cached. Safe to keep on.', 'cacheoosh'));
			self::rowStart('ttl_hours', '', __('Lifetime of pages with forms', 'cacheoosh'), __('Pages carrying a WordPress security token (most forms) are rebuilt after this long, so the token never expires inside a cached page. Maximum 11 hours.', 'cacheoosh'), '');
			?>
			<div class="mc-range"><input id="mc-ttl_hours" type="range" name="ttl_hours" min="1" max="11" value="<?php echo (int) $s['ttl_hours']; ?>"><output><?php echo (int) $s['ttl_hours']; ?> h</output></div></div>
			<?php
			self::number('ttl_days', (int) $s['ttl_days'], __('Lifetime of other pages (days)', 'cacheoosh'), __('Edits always refresh the affected pages straight away; this is only a safety net for changes WordPress cannot see (outside data, widgets, direct database edits). 0 keeps pages until they are purged.', 'cacheoosh'), 0, 30);
			self::number('max_files', (int) $s['max_files'], __('Maximum cached files', 'cacheoosh'), __('Protects your inode quota. Above the limit the oldest pages are removed first.', 'cacheoosh'), 1000, 200000, 1000);
			self::number('max_mb', (int) $s['max_mb'], __('Maximum cache size (MB)', 'cacheoosh'), __('Includes compressed copies. Above the limit the oldest pages are removed first.', 'cacheoosh'), 50, 20000, 50);
			self::save($st);
			self::sectionEnd();
			?>
		</form>
		<?php
	}

	/** Last GC pass: usage against both caps, per site, and whether storing is paused. */
	private static function diskReport(array $s): void {
		$r = get_option('cacheoosh_disk_report');
		$maxBytes = (int) $s['max_mb'] * MB_IN_BYTES;
		self::sectionStart(__('Disk usage', 'cacheoosh'), 'disk', '', 3);
		?>
		<div class="mc-panel">
			<?php if (!is_array($r)) : ?>
				<p class="mc-help"><?php esc_html_e('No cleanup has run yet. It runs every hour.', 'cacheoosh'); ?></p>
			<?php else : ?>
				<?php if (($r['churn'] ?? 0) >= 3) : ?>
					<p class="mc-note is-warn"><?php esc_html_e('Your site has more pages than the cache limits allow, so older pages keep being removed. Raise the limits below if your hosting quota allows it.', 'cacheoosh'); ?></p>
				<?php endif; ?>
				<?php if (!empty($r['full'])) : ?>
					<p class="mc-note is-warn"><?php esc_html_e('The cache is over its limit, so new pages are not stored until the next cleanup. Raise the limits below or purge the cache.', 'cacheoosh'); ?></p>
				<?php endif; ?>
				<ul class="mc-list">
					<?php /* translators: 1: file count, 2: file limit */ ?>
					<li><?php printf(esc_html__('Files: %1$s of %2$s', 'cacheoosh'), esc_html(number_format_i18n($r['files'])), esc_html(number_format_i18n((int) $s['max_files']))); ?></li>
					<?php /* translators: 1: size used, 2: size limit */ ?>
					<li><?php printf(esc_html__('Size: %1$s of %2$s', 'cacheoosh'), esc_html(size_format($r['bytes']) ?: '0 B'), esc_html(size_format($maxBytes))); ?></li>
					<?php /* translators: %s: number of cached pages */ ?>
					<li><?php printf(esc_html__('Pages: %s', 'cacheoosh'), esc_html(number_format_i18n($r['pages']))); ?></li>
					<?php if (count($r['hosts']) > 1) : foreach ($r['hosts'] as $host => $h) : ?>
						<li dir="ltr"><?php echo esc_html($host . ': ' . number_format_i18n($h['files']) . ' / ' . (size_format($h['bytes']) ?: '0 B')); ?></li>
					<?php endforeach; endif; ?>
					<?php if ($r['evicted'] || $r['expired']) : ?>
						<?php /* translators: 1: expired files removed, 2: pages evicted for space */ ?>
						<li><?php printf(esc_html__('Last cleanup removed %1$s expired files and %2$s old pages to stay under the limits.', 'cacheoosh'), esc_html(number_format_i18n($r['expired'])), esc_html(number_format_i18n($r['evicted']))); ?></li>
					<?php endif; ?>
					<?php /* translators: %s: time since the last cleanup, e.g. "5 mins" */ ?>
					<li><?php printf(esc_html__('Last cleanup: %s ago', 'cacheoosh'), esc_html(human_time_diff((int) $r['time']))); ?></li>
				</ul>
			<?php endif; ?>
			<button class="mc-btn mc-btn-light mc-btn-sm" data-mc="gc"><?php esc_html_e('Run cleanup now', 'cacheoosh'); ?></button>
		</div>
		<?php
		self::sectionEnd();
	}

	private static function tabOptimize(array $s, array $st): void {
		?>
		<?php if (!\MyHost\Cacheoosh\Optimize\HtmlOptimizer::supported()) : ?>
			<p class="mc-note"><?php esc_html_e('Image, video and script delay options need WordPress 6.2 or newer. Update WordPress to use them; the rest of this page works.', 'cacheoosh'); ?></p>
		<?php endif; ?>
		<p class="mc-note"><?php esc_html_e('Every option is off by default. Turn them on one at a time and check your site after each. Cart, checkout and account pages are never optimised. Add ?cacheoosh_disable=1 to any URL (as an admin) to see the page without optimisations.', 'cacheoosh'); ?></p>
		<form class="mc-form" data-mc-form>
			<?php
			self::sectionStart('CSS', 'css', '', 2);
			self::toggle('minify_css', $s['minify_css'], __('Minify CSS files', 'cacheoosh'), __('Keeps one smaller copy of each theme and plugin stylesheet, shared by every page. Files are never combined, so random code on a page cannot pile up copies. Already minified files and page builder CSS are left alone.', 'cacheoosh'));
			self::sectionEnd();

			self::sectionStart('JavaScript', 'script', '', 3);
			self::toggle('minify_js', $s['minify_js'], __('Minify JavaScript files', 'cacheoosh'), __('Keeps one smaller copy of each theme and plugin script: removes comments and spaces only, never renames or rewrites code. Already minified files, page builder files and scripts that load other files from their own folder are left alone. If something breaks, turn it off: pages go back to the original files.', 'cacheoosh'));
			if (\MyHost\Cacheoosh\Optimize\Optimizer::deferSupported()) {
				self::toggle('defer_js', $s['defer_js'], __('Defer scripts', 'cacheoosh'), __('Scripts download in parallel and run after the page is parsed. Uses WordPress\'s own loading strategy, which keeps scripts that others depend on safe. jQuery is never deferred.', 'cacheoosh'));
				self::area('defer_exclude', $s['defer_exclude'], __('Never defer scripts whose handle or URL contains', 'cacheoosh'), 'slider');
			}
			self::toggle('delay_js', $s['delay_js'], __('Delay scripts until interaction (experimental)', 'cacheoosh'), __('Scripts run only when the visitor moves, scrolls, taps or types, or after the timeout. Biggest speed gain, biggest risk. Builders, jQuery, payment gateways, captchas and consent banners are excluded automatically.', 'cacheoosh'));
			self::number('delay_timeout', (int) $s['delay_timeout'], __('Run delayed scripts anyway after', 'cacheoosh'), __('Seconds after page load. 0 waits for interaction only.', 'cacheoosh'), 0, 30);
			self::area('delay_exclude', $s['delay_exclude'], __('Never delay scripts containing', 'cacheoosh'), 'gtag' . "\n" . 'my-chat-widget');
			self::sectionEnd();

			self::sectionStart(__('Images and video', 'cacheoosh'), 'img', '', 4);
			self::toggle('lcp_preload', $s['lcp_preload'], __('Preload the main image (LCP)', 'cacheoosh'), __('Finds the largest above-the-fold image and tells the browser to download it first, with high priority. Usually the biggest single LCP improvement. Background images set in CSS are not detected.', 'cacheoosh'));
			self::toggle('lazy', $s['lazy'], __('Lazy-load images and iframes', 'cacheoosh'), __('Adds native loading="lazy" to images and iframes that builders and themes print outside the post content. Images marked as the main (LCP) image are left alone.', 'cacheoosh'));
			self::number('lazy_skip', (int) $s['lazy_skip'], __('Load the first images immediately', 'cacheoosh'), __('The first images are usually above the fold, often the largest one (LCP). Lazy-loading them makes the page slower.', 'cacheoosh'), 0, 10);
			self::toggle('dimensions', $s['dimensions'], __('Add missing image width and height', 'cacheoosh'), __('Prevents layout shift (CLS) for Media Library images that are printed without dimensions.', 'cacheoosh'));
			self::toggle('yt_facade', $s['yt_facade'], __('YouTube preview images', 'cacheoosh'), __('Shows the video thumbnail with a play button and loads the YouTube player only on click. Saves about 1 MB per video.', 'cacheoosh'));
			self::toggle('delay_bg_video', $s['delay_bg_video'], __('Elementor background videos after first interaction', 'cacheoosh'), __('Background videos of Elementor sections and containers start after the visitor first scrolls, taps or moves the mouse. Until then the section shows its background color or image. Often saves several MB on phones.', 'cacheoosh'));
			self::sectionEnd();

			self::sectionStart(__('Fonts', 'cacheoosh'), 'font', __('List only the one or two fonts used above the fold, such as the heading font. Every preloaded file competes with the main image.', 'cacheoosh'), 5);
			self::toggle('font_swap', $s['font_swap'], __('Show text while fonts load', 'cacheoosh'), __('Adds font-display: swap, so text appears at once in a fallback font instead of staying invisible. Applies to Google Fonts and, with Minify CSS on, to fonts in theme and plugin stylesheets.', 'cacheoosh'));
			self::toggle('local_gfonts', $s['local_gfonts'], __('Host Google Fonts on this site', 'cacheoosh'), __('Downloads Google Fonts stylesheets and font files to your server in the background, then serves them from here, so visitors\' browsers no longer download fonts from Google. When the download finishes, usually within an hour, the cache is cleared once so every page uses the local copy. Fonts written directly into a theme\'s HTML are not covered.', 'cacheoosh'));
			self::area('font_preload', $s['font_preload'], __('Preload these font files (up to 10)', 'cacheoosh'), '/wp-content/themes/my-theme/fonts/heading.woff2');
			self::sectionEnd();

			if (\MyHost\Cacheoosh\Optimize\Optimizer::speculationSupported()) {
				self::sectionStart(__('Faster next page', 'cacheoosh'), 'link', '', 6);
				self::select('speculation', $s['speculation'], __('Load links before the click', 'cacheoosh'), __('WordPress default: the browser starts loading a link when the visitor presses it. On hover: starts when the pointer rests on a link, so the next page opens almost instantly. Uncached pages cost a server render each time, so a full cache works best. Cart, checkout and account pages are never loaded early. Logged-in users are not affected.', 'cacheoosh'), [
					'default' => __('WordPress default', 'cacheoosh'),
					'hover' => __('On hover', 'cacheoosh'),
					'off' => __('Off', 'cacheoosh'),
				]);
				self::sectionEnd();
			}

			self::sectionStart(__('Remove unused WordPress features', 'cacheoosh'), 'cut', '', 7);
			self::toggle('no_emoji', $s['no_emoji'], __('Disable emoji script', 'cacheoosh'), __('Browsers show emoji natively; WordPress\'s converter script is not needed.', 'cacheoosh'));
			self::toggle('no_embeds', $s['no_embeds'], __('Disable embeds script', 'cacheoosh'), __('Stops other sites embedding your posts as cards and removes wp-embed.js. YouTube and other embeds in your own posts keep working.', 'cacheoosh'));
			self::toggle('no_dashicons', $s['no_dashicons'], __('Remove Dashicons for visitors', 'cacheoosh'), __('Logged-out visitors don\'t load the admin icon font. Leave off if your theme shows Dashicons on the site.', 'cacheoosh'));
			self::toggle('no_jquery_migrate', $s['no_jquery_migrate'], __('Remove jQuery Migrate', 'cacheoosh'), __('Only old plugins need it. Turn off again if something stops working.', 'cacheoosh'));
			self::toggle('no_xmlrpc', $s['no_xmlrpc'], __('Disable XML-RPC', 'cacheoosh'), __('Blocks a common brute-force target. Leave off if you use Jetpack or the WordPress mobile app.', 'cacheoosh'));
			self::toggle('no_head_clutter', $s['no_head_clutter'], __('Clean up the page head', 'cacheoosh'), __('Removes the WordPress version, RSD, Windows Live Writer and shortlink tags.', 'cacheoosh'));
			if (\MyHost\Cacheoosh\Integrations\WooCommerce::active()) {
				self::toggle('no_woo_assets', $s['no_woo_assets'], __('WooCommerce files only on shop pages', 'cacheoosh'), __('Skips WooCommerce styles and scripts on pages that are not shop, product, cart, checkout or account pages. Pages that show products (shortcodes, Woo blocks, Elementor Woo widgets) keep them. Leave off if your header shows a live mini-cart or another builder shows products outside the shop.', 'cacheoosh'));
			}
			self::sectionEnd();

			self::sectionStart(__('Heartbeat', 'cacheoosh'), 'pulse', __('The Heartbeat API pings your server every 15–60 seconds from open browser tabs. On shared hosting this costs CPU.', 'cacheoosh'), 8);
			self::select('heartbeat_front', $s['heartbeat_front'], __('On the site', 'cacheoosh'), __('Usually safe to disable.', 'cacheoosh'));
			self::select('heartbeat_admin', $s['heartbeat_admin'], __('In the admin', 'cacheoosh'), __('Used for login expiry warnings and some dashboards.', 'cacheoosh'));
			self::select('heartbeat_editor', $s['heartbeat_editor'], __('In the post editor', 'cacheoosh'), __('Powers autosave and post locking. Slow is safer than off.', 'cacheoosh'));
			self::sectionEnd();

			self::sectionStart(__('Don\'t optimise these pages', 'cacheoosh'), 'exc', '', 9);
			self::area('opt_exclude_paths', $s['opt_exclude_paths'], __('Pages whose address starts with', 'cacheoosh'), '/landing/');
			self::save($st);
			self::sectionEnd();
			?>
		</form>
		<?php
	}

	private static function tabDatabase(array $s, array $st): void {
		self::dbSettings($s);
		self::sectionStart(__('Cleanup', 'cacheoosh'), 'db', __('Counts are live. Cleaning permanently deletes the items, in small batches. Take a backup first.', 'cacheoosh'), 3);
		?>
		<p class="mc-note is-warn" data-mc-db-warn><?php esc_html_e('Back up your database before cleaning. Deleted items cannot be restored, not even by turning Cacheoosh off.', 'cacheoosh'); ?></p>
		<p class="mc-help"><?php esc_html_e('Always kept: autosaves, Site Editor history (styles, templates, navigation, patterns, Additional CSS) and Elementor Site Settings (global colours and fonts). With a revisions limit set, the newest revisions of each post are kept too.', 'cacheoosh'); ?></p>
		<ul class="mc-db">
			<?php foreach (\MyHost\Cacheoosh\Optimize\DbCleanup::counts() as $task => $count) : ?>
				<li class="<?php echo 0 === $count ? 'is-zero' : ''; ?>">
					<span><?php echo esc_html(\MyHost\Cacheoosh\Optimize\DbCleanup::tasks()[$task]); ?></span>
					<strong data-mc-count="<?php echo esc_attr($task); ?>"><?php echo esc_html(number_format_i18n($count)); ?></strong>
					<button class="mc-btn mc-btn-ghost mc-btn-sm" data-mc-clean="<?php echo esc_attr($task); ?>" <?php disabled(0 === $count); ?>><?php esc_html_e('Clean', 'cacheoosh'); ?></button>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php
		self::sectionEnd();
	}

	private static function dbSettings(array $s): void {
		?>
		<form class="mc-form" data-mc-form>
			<?php
			self::sectionStart(__('Post revisions', 'cacheoosh'), 'hist', '', 2);
			self::number('revisions', (int) $s['revisions'], __('Revisions to keep per post', 'cacheoosh'), __('-1 keeps WordPress\'s default (unlimited unless wp-config.php says otherwise). 0 stops saving revisions. Applies to new edits; use the cleanup to remove old ones.', 'cacheoosh'), -1, 100);
			self::save([]);
			self::sectionEnd();
			?>
		</form>
		<?php
	}

	private static function tabWoo(array $s, array $st): void {
		$page = static fn(string $p) => (string) wp_parse_url((string) wc_get_page_permalink($p), PHP_URL_PATH);
		$geo = Health::geoWarning();
		$rows = [
			[true, __('Never cached', 'cacheoosh'), implode('  ', array_filter([$page('cart'), $page('checkout'), $page('myaccount')])) . '  ?add-to-cart  wc-ajax'],
			[true, __('Visitors with items in the cart', 'cacheoosh'), $s['woo_cart_cache'] ? __('get cached pages; the mini-cart updates in the browser; pages are never saved from their visits', 'cacheoosh') : __('always see live pages', 'cacheoosh')],
			[!$geo, __('Customer location', 'cacheoosh'), $geo ?: __('compatible', 'cacheoosh')],
			[true, __('Orders and stock edits', 'cacheoosh'), __('a stock change refreshes that product\'s page only; selling out or restocking also refreshes the shop, its categories and the home page', 'cacheoosh')],
			[true, __('Product edits', 'cacheoosh'), __('refresh the product, its categories and tags, the shop page, the home page and every page that shows it', 'cacheoosh')],
			[true, __('Scheduled sales', 'cacheoosh'), __('pages refresh when a sale starts and when it ends', 'cacheoosh')],
		];
		?>
		<?php foreach (\MyHost\Cacheoosh\Integrations\Multilingual::warnings() as $warning) : ?>
			<p class="mc-note is-warn"><?php echo esc_html($warning); ?></p>
		<?php endforeach; ?>
		<?php self::sectionStart(__('How Cacheoosh handles your shop', 'cacheoosh'), 'cart', '', 2); ?>
		<div class="mc-panel"><?php self::checkList($rows); ?></div>
		<?php self::sectionEnd(); ?>
		<form class="mc-form" data-mc-form>
			<?php
			self::sectionStart(__('Shop pages', 'cacheoosh'), 'cart', '', 3);
			self::toggle('woo_cart_cache', $s['woo_cart_cache'], __('Keep serving cached pages after add-to-cart', 'cacheoosh'), __('Shoppers with items in their cart still get fast cached pages; WooCommerce updates the mini-cart in the browser. A page is never saved from a shopper\'s visit, so no one sees another visitor\'s cart. Turn off if your theme shows the cart without updating it (the cart count stays wrong).', 'cacheoosh'));
			self::toggle('woo_sorting', $s['woo_sorting'], __('Cache sorted shop pages', 'cacheoosh'), __('Visitors who sort products (?orderby=price…) get cached pages too, one copy per sort order.', 'cacheoosh'));
			self::toggle('woo_filters', $s['woo_filters'], __('Cache filtered shop pages', 'cacheoosh'), __('Filter results (attributes, price, rating, stock) from WooCommerce\'s own widgets and blocks are cached too. Only real values are saved, at most two filters combined and 50 copies per page, so bots trying random combinations cannot fill the disk.', 'cacheoosh'));
			self::save($st);
			self::sectionEnd();
			?>
		</form>
		<?php
	}

	private static function tabPreload(array $s, array $st): void {
		self::sectionStart(__('Queue', 'cacheoosh'), 'pre', '', 2);
		?>
		<div class="mc-panel mc-queue">
			<strong data-mc-queue><?php echo esc_html(number_format_i18n($st['queue'])); ?></strong><small><?php esc_html_e('pages waiting', 'cacheoosh'); ?></small>
			<?php if ($st['paused']) : ?>
				<p class="mc-note is-warn"><?php /* translators: %s: error message or HTTP status code */ echo esc_html(sprintf(__('Preload is paused and retries by itself: %s. A 429, 503 or 508 means a hosting resource limit or overload.', 'cacheoosh'), $st['paused'])); ?></p>
			<?php endif; ?>
			<?php if (!$s['preload']) : ?>
				<p class="mc-note"><?php esc_html_e('Preload is off: Cacheoosh never fetches pages by itself, so pages are cached only when a visitor opens them.', 'cacheoosh'); ?></p>
			<?php endif; ?>
			<?php if ($st['cron_disabled']) : ?>
				<p class="mc-note is-warn"><?php esc_html_e('WP-Cron is disabled on this site. Preload and cleanup run only if a server cron calls wp-cron.php.', 'cacheoosh'); ?></p>
			<?php endif; ?>
			<div class="mc-btns">
				<button class="mc-btn mc-btn-sm" data-mc="preload" <?php disabled(!$st['enabled'] || !$s['preload']); ?>><?php esc_html_e('Preload now', 'cacheoosh'); ?></button>
				<button class="mc-btn mc-btn-ghost mc-btn-sm" data-mc="preload-clear"><?php esc_html_e('Clear queue', 'cacheoosh'); ?></button>
			</div>
		</div>
		<?php self::sectionEnd(); ?>
		<form class="mc-form" data-mc-form>
			<?php
			self::sectionStart(__('Preload', 'cacheoosh'), 'pre', '', 3);
			self::toggle('preload', $s['preload'], __('Preload pages in the background', 'cacheoosh'), __('After an edit or purge, the home page, the pages it links to and the pages visitors actually use are fetched again in the background, most visited first. Off: nothing is fetched in the background; the first visitor to a page builds its cached copy.', 'cacheoosh'));
			self::select('preload_mode', $s['preload_mode'], __('What to preload', 'cacheoosh'), __('Whole site also fetches your newest posts, pages and products, up to the cache limits. Uses more server time.', 'cacheoosh'), ['smart' => __('Pages visitors use (recommended)', 'cacheoosh'), 'site' => __('Whole site (VPS only)', 'cacheoosh')]);
			?>
			<p class="mc-note is-warn"><?php esc_html_e('Whole site preload is not suitable for shared hosting. It renders hundreds of pages nobody asked for, can hit your plan\'s CPU and process limits, and may be treated as abuse by your host. Use it only on a VPS or dedicated server.', 'cacheoosh'); ?></p>
			<?php
			self::toggle('preload_refresh', $s['preload_refresh'], __('Refresh popular pages before they expire', 'cacheoosh'), __('Pages visitors come back to are rebuilt shortly before they expire, so nobody gets a slow page. Works only while preload is on.', 'cacheoosh'));
			self::number('preload_rate', (int) $s['preload_rate'], __('Pages per minute', 'cacheoosh'), __('One page at a time. Lower it if your hosting plan is small. Preload pauses by itself when the server is overloaded.', 'cacheoosh'), 5, 60, 5);
			self::save($st);
			self::sectionEnd();
			?>
		</form>
		<?php
	}

	private static function tabExclusions(array $s): void {
		?>
		<form class="mc-form" data-mc-form>
			<?php
			self::sectionStart(__('Never cache', 'cacheoosh'), 'door', __('Logged-in users, cart, checkout and account pages, searches, previews and the admin are always excluded. Add your own rules here, one per line.', 'cacheoosh'), 2);
			self::area('bypass_paths', $s['bypass_paths'], __('Pages whose address starts with', 'cacheoosh'), '/members/' . "\n" . '/חנות/מבצע/');
			self::area('bypass_cookies', $s['bypass_cookies'], __('Visitors who have a cookie starting with', 'cacheoosh'), 'my_plugin_session');
			self::sectionEnd();
			self::sectionStart(__('Query strings', 'cacheoosh'), 'query', __('Any other ?parameter means the page is not cached, so filters and searches always show live results.', 'cacheoosh'), 3);
			self::area('strip_query', $s['strip_query'], __('Ignored tracking parameters (a trailing * matches a prefix)', 'cacheoosh'), 'utm_*');
			self::area('include_query', $s['include_query'], __('Parameters that get their own cached copy', 'cacheoosh'), 'color');
			self::save([]);
			self::sectionEnd();
			?>
		</form>
		<?php
	}

	private static function tabTools(array $st): void {
		self::sectionStart(__('Purge', 'cacheoosh'), 'cut', __('Remove one page from the cache, or everything.', 'cacheoosh'), 2);
		?>
		<div class="mc-panel">
			<form class="mc-inline" data-mc-action="purge">
				<input type="url" name="url" dir="ltr" required placeholder="<?php echo esc_attr(home_url('/sample-page/')); ?>" aria-label="<?php esc_attr_e('Page address', 'cacheoosh'); ?>">
				<button class="mc-btn" type="submit"><?php esc_html_e('Purge page', 'cacheoosh'); ?></button>
			</form>
			<div class="mc-btns"><button class="mc-btn mc-btn-ghost mc-btn-sm" data-mc="purge" <?php disabled(!$st['enabled']); ?>><?php esc_html_e('Purge entire cache', 'cacheoosh'); ?></button></div>
		</div>
		<?php self::sectionEnd(); ?>
		<?php self::sectionStart(__('Settings backup', 'cacheoosh'), 'box', __('Copy your settings to another site, or start over.', 'cacheoosh'), 3); ?>
		<div class="mc-panel mc-btns">
			<button class="mc-btn mc-btn-sm" data-mc-export><?php esc_html_e('Export', 'cacheoosh'); ?></button>
			<label class="mc-btn mc-btn-ghost mc-btn-sm"><?php esc_html_e('Import', 'cacheoosh'); ?><input type="file" accept="application/json" data-mc-import hidden></label>
			<button class="mc-btn mc-btn-ghost mc-btn-sm" data-mc-wizard><?php esc_html_e('Run setup again', 'cacheoosh'); ?></button>
			<button class="mc-btn mc-btn-danger mc-btn-sm" data-mc="reset"><?php esc_html_e('Reset to defaults', 'cacheoosh'); ?></button>
		</div>
		<?php self::sectionEnd(); ?>
		<?php self::sectionStart(__('System status', 'cacheoosh'), 'shield', '', 4); ?>
		<div class="mc-panel"><?php self::checks($st); ?></div>
		<?php
		self::sectionEnd();
	}

	// ---- Pieces -------------------------------------------------------------

	/**
	 * Every setting row on the settings tabs, for the search box. Built on request only
	 * (renders the tabs into a buffer), never on a normal page load.
	 *
	 * @return list<array{key:string,label:string,help:string,tab:string,tabLabel:string}>
	 */
	public static function searchIndex(): array {
		$s = Settings::all();
		$st = Rest::status();
		$tabs = self::tabs();
		$render = [
			self::SLUG . '-cache' => static fn() => self::tabCache($s, $st),
			self::SLUG . '-optimize' => static fn() => self::tabOptimize($s, $st),
			self::SLUG . '-woocommerce' => static fn() => self::tabWoo($s, $st),
			self::SLUG . '-preload' => static fn() => self::tabPreload($s, $st),
			self::SLUG . '-exclusions' => static fn() => self::tabExclusions($s),
			self::SLUG . '-database' => static fn() => self::dbSettings($s), // Not the cleanup list: its counts are slow queries.
		];
		$items = [];
		foreach ($render as $slug => $fn) {
			if (!isset($tabs[$slug])) {
				continue;
			}
			ob_start();
			try {
				$fn();
			} finally {
				$html = (string) ob_get_clean(); // A failing tab must not leave its HTML in the JSON.
			}
			preg_match_all('~data-mc-row="([a-z_]+)".*?<label[^>]*>(.*?)</label>(?:<i[^>]*>.*?</i>)?(?:<p class="mc-help">(.*?)</p>)?~s', $html, $m, PREG_SET_ORDER);
			foreach ($m as $row) {
				$items[] = ['key' => $row[1], 'label' => html_entity_decode($row[2], ENT_QUOTES), 'help' => html_entity_decode($row[3] ?? '', ENT_QUOTES), 'tab' => $slug, 'tabLabel' => $tabs[$slug][0]];
			}
		}
		return $items;
	}

	public static function printIcon(string $name, string $class = 'i'): void {
		echo self::icon($name, $class); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in icon().
	}

	/** Inline reference to a symbol in assets/admin/icons.svg (printed once per page by render()). */
	public static function icon(string $name, string $class = 'i'): string {
		return '<svg class="' . esc_attr($class) . '" aria-hidden="true"><use href="#i-' . sanitize_key($name) . '"/></svg>';
	}

	private static function sprite(): string {
		return (string) file_get_contents(CACHEOOSH_DIR . 'assets/admin/icons.svg');
	}

	/** Row icon per setting; anything missing falls back to the section default. */
	private const ICONS = [
		'mobile' => 'phone', 'debug' => 'bug', 'browser_cache' => 'sun', 'ttl_hours' => 'hist', 'ttl_days' => 'hist', 'max_files' => 'page', 'max_mb' => 'disk',
		'minify_css' => 'squeeze', 'minify_js' => 'squeeze', 'defer_js' => 'script', 'defer_exclude' => 'exc', 'delay_js' => 'hand', 'delay_timeout' => 'hist', 'delay_exclude' => 'exc',
		'lcp_preload' => 'up', 'lazy' => 'img', 'lazy_skip' => 'img', 'dimensions' => 'img', 'yt_facade' => 'play', 'delay_bg_video' => 'play',
		'font_swap' => 'swap', 'local_gfonts' => 'font', 'font_preload' => 'up', 'speculation' => 'link',
		'no_emoji' => 'cut', 'no_embeds' => 'cut', 'no_dashicons' => 'cut', 'no_jquery_migrate' => 'cut', 'no_xmlrpc' => 'shield', 'no_head_clutter' => 'cut', 'no_woo_assets' => 'cart',
		'heartbeat_front' => 'pulse', 'heartbeat_admin' => 'pulse', 'heartbeat_editor' => 'pulse', 'opt_exclude_paths' => 'exc',
		'woo_cart_cache' => 'cart', 'woo_sorting' => 'cart', 'woo_filters' => 'cart',
		'preload' => 'pre', 'preload_mode' => 'pre', 'preload_refresh' => 'hist', 'preload_rate' => 'dial',
		'bypass_paths' => 'door', 'bypass_cookies' => 'cookie', 'strip_query' => 'query', 'include_query' => 'query', 'revisions' => 'hist',
	];

	/** Safe, widely useful optimisations: tagged "Recommended", offered on the dashboard and by the wizard. */
	public const RECOMMENDED = ['defer_js', 'lazy', 'local_gfonts', 'font_swap', 'browser_cache', 'lcp_preload', 'dimensions'];

	/** Opens a row; the text column stays open when $open (lists put their field under the label). */
	private static function rowStart(string $name, string $icon, string $label, string $help, string $tag, string $class = '', bool $open = false): void {
		$tag = $tag ?: (in_array($name, self::RECOMMENDED, true) ? 'rec' : ('delay_js' === $name ? 'warn' : ''));
		printf(
			'<div class="mc-row %1$s" data-mc-row="%2$s"><span class="mc-ic">%3$s</span><div class="mc-row-text"><label for="mc-%2$s">%4$s</label>%5$s%6$s%7$s',
			esc_attr($class),
			esc_attr($name),
			self::icon($icon ?: (self::ICONS[$name] ?? 'opt')), // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in icon().
			esc_html($label),
			'rec' === $tag ? '<i class="mc-tag">⚡ ' . esc_html__('Recommended', 'cacheoosh') . '</i>' : ('warn' === $tag ? '<i class="mc-tag is-warn">' . esc_html__('Experimental', 'cacheoosh') . '</i>' : ''),
			'' !== $help ? '<p class="mc-help">' . esc_html($help) . '</p>' : '',
			$open ? '' : '</div>'
		);
	}

	public static function toggle(string $name, bool $on, string $label, string $help, string $icon = '', string $tag = ''): void {
		self::rowStart($name, $icon, $label, $help, $tag, $on ? 'is-on' : '');
		printf('<span class="mc-switch"><input type="checkbox" id="mc-%1$s" name="%1$s" %2$s><span aria-hidden="true"></span></span></div>', esc_attr($name), checked($on, true, false));
	}

	/** Up to four choices: a segmented control of real radios. More: a native select. */
	public static function select(string $name, string $value, string $label, string $help, ?array $choices = null, string $icon = ''): void {
		$choices ??= ['default' => __('Default', 'cacheoosh'), 'slow' => __('Slow (every 60 s)', 'cacheoosh'), 'off' => __('Off', 'cacheoosh')];
		self::rowStart($name, $icon, $label, $help, '');
		if (count($choices) <= 4) {
			printf('<div class="mc-seg" id="mc-%s" role="radiogroup" aria-label="%s">', esc_attr($name), esc_attr($label)); // The row label points here: clicking it picks nothing.
			foreach ($choices as $k => $l) {
				printf('<label><input type="radio" name="%s" value="%s" %s><span>%s</span></label>', esc_attr($name), esc_attr((string) $k), checked($value, (string) $k, false), esc_html($l));
			}
			echo '</div></div>';
			return;
		}
		printf('<select id="mc-%1$s" name="%1$s">', esc_attr($name));
		foreach ($choices as $k => $l) {
			printf('<option value="%s" %s>%s</option>', esc_attr((string) $k), selected($value, (string) $k, false), esc_html($l));
		}
		echo '</select></div>';
	}

	public static function number(string $name, int $value, string $label, string $help, int $min, int $max, int $step = 1, string $icon = ''): void {
		self::rowStart($name, $icon, $label, $help, '');
		printf('<input id="mc-%1$s" class="mc-num" type="number" name="%1$s" min="%2$d" max="%3$d" step="%4$d" value="%5$d"></div>', esc_attr($name), (int) $min, (int) $max, (int) $step, (int) $value);
	}

	/** A list setting: one value per line. JS turns the textarea into removable chips. */
	public static function area(string $name, array $value, string $label, string $placeholder, string $icon = ''): void {
		self::rowStart($name, $icon, $label, '', '', 'is-top', true);
		printf(
			'<div class="mc-field" data-mc-tags><textarea name="%1$s" id="mc-%1$s" rows="3" dir="ltr" placeholder="%2$s">%3$s</textarea></div></div></div>',
			esc_attr($name),
			esc_attr($placeholder),
			esc_textarea(implode("\n", $value))
		);
	}

	public static function sectionStart(string $title, string $icon, string $sub = '', int $delay = 0): void {
		printf(
			'<section class="mc-sec mc-in" style="--d:%1$d"><div class="mc-sec-head"><h2>%2$s%3$s</h2>%4$s</div><div class="mc-sec-body">',
			(int) $delay,
			self::icon($icon), // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in icon().
			esc_html($title),
			'' !== $sub ? '<p>' . esc_html($sub) . '</p>' : ''
		);
	}

	public static function sectionEnd(): void {
		echo '</div></section>';
	}

	private static function save(array $st): void {
		echo '<div class="mc-save"><button class="mc-btn mc-btn-primary" type="submit">' . esc_html__('Save changes', 'cacheoosh') . '</button>';
		if (!empty($st['enabled'])) {
			echo '<span class="mc-help">' . esc_html__('Saving clears the cache so every page follows the new settings.', 'cacheoosh') . '</span>';
		}
		echo '</div>';
	}

	/** Setting keys each wizard level switches on. Levels never switch anything off. */
	public const LEVELS = ['safe' => ['preload'], 'rec' => ['preload', ...self::RECOMMENDED]];

	/** Only a fresh install opens the wizard by itself: never saved settings, cache off, never closed. */
	public static function wizardDue(): bool {
		return !get_option('cacheoosh_wizard_done') && false === get_option(Settings::OPTION) && !Settings::get('enabled');
	}

	/** Three-step setup dialog. Nothing is written until the last step's button. */
	private static function wizard(array $st, bool $open): void {
		$levels = [
			'safe' => [__('Safe', 'cacheoosh'), __('Page cache only. Lowest risk.', 'cacheoosh'), [__('Page cache', 'cacheoosh'), __('Preload', 'cacheoosh')]],
			'rec' => [__('Recommended', 'cacheoosh'), __('What most sites need.', 'cacheoosh'), [__('Everything in Safe', 'cacheoosh'), __('Defer scripts, lazy-load images', 'cacheoosh'), __('Google Fonts copied to your site, browser cache', 'cacheoosh')]],
			'manual' => [__('Manual', 'cacheoosh'), __('Skip straight to every setting.', 'cacheoosh'), []],
		];
		?>
		<div class="mc-ov" id="mc-wizard" role="dialog" aria-modal="true" aria-labelledby="mc-wz-title" <?php echo $open ? 'data-open' : ''; ?> hidden>
			<div class="mc-modal">
				<button type="button" class="mc-x" data-wz-close aria-label="<?php esc_attr_e('Close', 'cacheoosh'); ?>">✕</button>
				<div class="mc-steps" aria-hidden="true"><i></i><i></i><i></i></div>
				<div class="mc-wz" data-wz="0">
					<h2 id="mc-wz-title"><?php esc_html_e('Checking your server', 'cacheoosh'); ?><em>.</em></h2>
					<p><?php esc_html_e('One moment, making sure everything is ready.', 'cacheoosh'); ?></p>
					<p class="mc-note is-warn" data-mc-beta-wz><?php esc_html_e('Cacheoosh is still experimental. Test your site after each change and keep a backup. If something breaks, switch the cache to OFF or deactivate the plugin.', 'cacheoosh'); ?></p>
					<?php self::checkList(self::checkRows($st)); ?>
					<div class="mc-wact"><button type="button" class="mc-btn mc-btn-x" data-wz-next><?php esc_html_e('Continue', 'cacheoosh'); ?></button></div>
				</div>
				<div class="mc-wz" data-wz="1" hidden>
					<h2><?php esc_html_e('How fast should we go', 'cacheoosh'); ?><em>?</em></h2>
					<p><?php esc_html_e('You can change anything later.', 'cacheoosh'); ?></p>
					<div class="mc-levels" role="radiogroup">
						<?php foreach ($levels as $k => [$name, $text, $items]) : ?>
							<label class="mc-level"><input type="radio" name="mc-level" value="<?php echo esc_attr($k); ?>" <?php checked('rec', $k); ?>><b><?php echo esc_html($name); ?></b><p><?php echo esc_html($text); ?></p>
								<?php if ($items) : ?><ul><?php foreach ($items as $item) : ?><li><?php echo esc_html($item); ?></li><?php endforeach; ?></ul><?php endif; ?>
							</label>
						<?php endforeach; ?>
					</div>
					<div class="mc-wact">
						<button type="button" class="mc-btn mc-btn-ghost" data-wz-back><?php esc_html_e('Back', 'cacheoosh'); ?></button>
						<button type="button" class="mc-btn mc-btn-x" data-wz-go><?php self::printIcon('bolt'); ?><?php esc_html_e('Turn on page cache', 'cacheoosh'); ?></button>
					</div>
				</div>
				<div class="mc-wz" data-wz="2" hidden>
					<div class="mc-go" aria-hidden="true">GO<em>.</em></div>
					<p data-wz-msg aria-live="polite" tabindex="-1"><?php esc_html_e('Turning on the cache…', 'cacheoosh'); ?></p>
					<div class="mc-prog"><i data-wz-bar></i></div>
					<div class="mc-wact"><button type="button" class="mc-btn mc-btn-x" data-wz-done disabled><?php esc_html_e('Go to the dashboard', 'cacheoosh'); ?></button></div>
				</div>
			</div>
		</div>
		<?php
	}

	/** System status for Tools: collapsed while everything passes, open as soon as one check fails. */
	public static function checks(array $st): void {
		$rows = self::checkRows($st);
		$bad = count(array_filter($rows, static fn($r) => !$r[0]));
		printf(
			'<details class="mc-status" id="mc-status"%s><summary>%s%s</summary>',
			$bad ? ' open' : '',
			$bad ? '<span class="mc-bad">' . self::icon('bug') . '</span>' : '<span class="mc-ok">' . self::icon('check') . '</span>', // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in icon().
			/* translators: %d: number of failed checks */
			esc_html($bad ? sprintf(_n('%d check needs attention', '%d checks need attention', $bad, 'cacheoosh'), $bad) : __('All checks passed', 'cacheoosh'))
		);
		self::checkList($rows);
		echo '</details>';
	}

	/** @return list<array{bool,string,string}> */
	private static function checkRows(array $st): array {
		return [
			[true, __('Server', 'cacheoosh'), $st['server'] ?: '?'],
			[true, 'PHP', $st['php']],
			[$st['fs_direct'], __('Direct file access', 'cacheoosh'), ''],
			[$st['content_writable'], __('wp-content writable', 'cacheoosh'), ''],
			[true, __('.htaccess fast path', 'cacheoosh'), $st['htaccess_capable'] ? __('supported', 'cacheoosh') : __('nginx or unknown server: PHP drop-in only', 'cacheoosh')],
			[!$st['enabled'] || $st['wp_cache'], 'WP_CACHE', $st['wp_cache'] ? __('on', 'cacheoosh') : __('off', 'cacheoosh')],
			['foreign' !== $st['dropin'], 'advanced-cache.php', ['missing' => __('not installed', 'cacheoosh'), 'ours' => 'Cacheoosh', 'foreign' => __('owned by another plugin', 'cacheoosh')][$st['dropin']]],
			[$st['gzip'], 'Gzip', ''],
			[!$st['lscwp'], 'LiteSpeed Cache', $st['lscwp'] ? __('active: page cache refused', 'cacheoosh') : __('not active', 'cacheoosh')],
			[!$st['cron_disabled'], 'WP-Cron', $st['cron_disabled'] ? __('disabled: a server cron must run it', 'cacheoosh') : __('on', 'cacheoosh')],
		];
	}

	/** @param list<array{bool,string,string}> $rows */
	private static function checkList(array $rows): void {
		echo '<ul class="mc-checks">';
		foreach ($rows as [$ok, $label, $detail]) {
			printf(
				'<li><span class="%s">%s<span class="screen-reader-text">%s</span></span><span>%s</span><small>%s</small></li>',
				$ok ? 'mc-ok' : 'mc-bad',
				self::icon($ok ? 'check' : 'bug'), // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in icon().
				$ok ? esc_html__('Passed:', 'cacheoosh') : esc_html__('Needs attention:', 'cacheoosh'),
				esc_html($label),
				esc_html($detail)
			);
		}
		echo '</ul>';
	}

	// ---- Admin bar ----------------------------------------------------------

	public static function adminBar(\WP_Admin_Bar $bar): void {
		if (!current_user_can('manage_options') || !Settings::get('enabled')) {
			return;
		}
		$link = static fn(string $url = '') => wp_nonce_url(admin_url('admin-post.php?action=cacheoosh_purge' . ($url ? '&url=' . rawurlencode($url) : '')), 'cacheoosh_purge');
		$bar->add_node(['id' => 'cacheoosh', 'title' => '<span class="ab-icon dashicons dashicons-performance" style="margin-top:2px"></span>Cacheoosh', 'href' => admin_url('admin.php?page=' . self::SLUG)]);
		$bar->add_node(['parent' => 'cacheoosh', 'id' => 'cacheoosh-purge-all', 'title' => esc_html__('Purge all', 'cacheoosh'), 'href' => $link()]);
		if (!is_admin()) {
			$bar->add_node(['parent' => 'cacheoosh', 'id' => 'cacheoosh-purge-page', 'title' => esc_html__('Purge this page', 'cacheoosh'), 'href' => $link(set_url_scheme('//' . wp_parse_url(home_url(), PHP_URL_HOST) . strtok(esc_url_raw(wp_unslash((string) ($_SERVER['REQUEST_URI'] ?? '/'))), '?')))]);
		}
		$bar->add_node(['parent' => 'cacheoosh', 'id' => 'cacheoosh-settings', 'title' => esc_html__('Settings', 'cacheoosh'), 'href' => admin_url('admin.php?page=' . self::SLUG . '-cache')]);
	}

	public static function purgeFromBar(): void {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Not allowed.', 'cacheoosh'), 403);
		}
		check_admin_referer('cacheoosh_purge');
		$url = isset($_GET['url']) ? esc_url_raw(wp_unslash((string) $_GET['url'])) : '';
		if ('' === $url) {
			Purger::all();
		} elseif (Purger::isOwnUrl($url)) { // A foreign URL purges nothing, never everything.
			Purger::purgeUrl($url);
			Preload::enqueue([$url], true);
		}
		wp_safe_redirect(wp_get_referer() ?: admin_url('admin.php?page=' . self::SLUG));
		exit;
	}
}
