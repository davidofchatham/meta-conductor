<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * The main file only defines functions and adds hooks that never fire here,
 * so loading it to reach meta_conductor_uninstall() is safe.
 *
 * @package Meta_Conductor
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Guarded: wp-cli can run this in a request that already loaded the plugin.
if (!function_exists('meta_conductor_uninstall')) {
    require_once __DIR__ . '/meta-conductor.php';
}

meta_conductor_uninstall();
