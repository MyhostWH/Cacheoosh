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
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

const CACHEOOSH_VERSION = '0.2.24';
const CACHEOOSH_FILE = __FILE__;
define('CACHEOOSH_DIR', plugin_dir_path(__FILE__));

spl_autoload_register(static function (string $class): void {
	if (str_starts_with($class, 'MyHost\\Cacheoosh\\')) {
		$file = CACHEOOSH_DIR . 'src/' . str_replace('\\', '/', substr($class, strlen('MyHost\\Cacheoosh\\'))) . '.php';
		if (is_file($file)) {
			require $file;
		}
	}
});

// Runtime.php also declares Decision, which the autoloader can't map by name.
require_once CACHEOOSH_DIR . 'src/Cache/Runtime.php';

register_activation_hook(__FILE__, [MyHost\Cacheoosh\Plugin::class, 'activate']);
register_deactivation_hook(__FILE__, [MyHost\Cacheoosh\Plugin::class, 'deactivate']);

MyHost\Cacheoosh\Plugin::boot();

/** Public API: purge the whole page cache now. Same as do_action( 'cacheoosh_purge_all' ). */
function cacheoosh_purge_all(): void {
	do_action('cacheoosh_purge_all');
}
