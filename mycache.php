<?php
/**
 * Plugin Name:       Cacheoosh Page Cache
 * Description:       Fast page cache that serves pages without loading WordPress. Off by default, fully reversible.
 * Version:           0.2.24
 * Requires at least: 5.9
 * Requires PHP:      8.1
 * Author:            MyHost
 * License:           GPL-2.0-or-later
 * Text Domain:       cacheoosh
 * Domain Path:       /languages
 * Update URI:        https://github.com/MyhostWH/MyCache
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

const MYCACHE_VERSION = '0.2.24';
const MYCACHE_FILE = __FILE__;
define('MYCACHE_DIR', plugin_dir_path(__FILE__));

spl_autoload_register(static function (string $class): void {
	if (str_starts_with($class, 'MyHost\\MyCache\\')) {
		$file = MYCACHE_DIR . 'src/' . str_replace('\\', '/', substr($class, strlen('MyHost\\MyCache\\'))) . '.php';
		if (is_file($file)) {
			require $file;
		}
	}
});

// Runtime.php also declares Decision, which the autoloader can't map by name.
require_once MYCACHE_DIR . 'src/Cache/Runtime.php';

register_activation_hook(__FILE__, [MyHost\MyCache\Plugin::class, 'activate']);
register_deactivation_hook(__FILE__, [MyHost\MyCache\Plugin::class, 'deactivate']);

MyHost\MyCache\Plugin::boot();

/** Public API: purge the whole page cache now. Same as do_action( 'mycache_purge_all' ). */
function mycache_purge_all(): void {
	do_action('mycache_purge_all');
}
