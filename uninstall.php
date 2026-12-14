<?php
declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

require_once __DIR__ . '/mycache.php';

// Deactivation already removed files; this also forgets settings and queues.
MyHost\MyCache\Plugin::forget();
