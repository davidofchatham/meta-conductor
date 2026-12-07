<?php
/**
 * Wireframe boot gate harness (#100).
 *
 * `WireframeBootstrap::should_boot()` is pure, so which requests pay for the
 * settings UI build is pinned here as a literal table on host PHP, no WordPress.
 *
 * Run:  php tests/verify-wireframe-boot-gate.php   (local PHP CLI, no WP needed)
 *
 * @package Meta_Conductor
 */

if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}

require dirname(__DIR__) . '/autoload.php';

use BWS\MetaConductor\Admin\WireframeBootstrap;

// name, request URI, REST prefix, is_admin, doing_ajax, expected.
$table = [
    ['settings page',          '/wp-admin/admin.php?page=meta-conductor', 'wp-json', true,  false, true],
    ['other admin page',       '/wp-admin/edit.php',                      'wp-json', true,  false, true],
    ['heartbeat',              '/wp-admin/admin-ajax.php',                'wp-json', true,  true,  false],
    ['front end',              '/about/',                                 'wp-json', false, false, false],
    ['front-end AJAX',         '/wp-admin/admin-ajax.php?action=x',       'wp-json', true,  true,  false],
    ['core REST',              '/wp-json/wp/v2/posts/5',                  'wp-json', false, false, false],
    ['plugin REST',            '/wp-json/bws-meta-conductor/v1/settings', 'wp-json', false, false, true],
    ['plugin REST, subdir',    '/blog/wp-json/bws-meta-conductor/v1/x',   'wp-json', false, false, true],
    ['custom REST prefix',     '/api/bws-meta-conductor/v1/settings',     'api',     false, false, true],
    ['plain permalinks, core', '/?rest_route=/wp/v2/posts',               'wp-json', false, false, false],
    ['plain permalinks, ours', '/index.php?rest_route=/bws-meta-conductor/v1/settings', 'wp-json', false, false, true],
    ['encoded rest_route',     '/?_locale=user&rest_route=%2Fbws-meta-conductor%2Fv1%2Fsettings', 'wp-json', false, false, true],
];

$fail = [];
foreach ($table as [$name, $uri, $prefix, $is_admin, $ajax, $want]) {
    if (WireframeBootstrap::should_boot($uri, $prefix, $is_admin, $ajax) !== $want) {
        $fail[] = "$name: want " . var_export($want, true);
    }
}

$total = count($table);
if ($fail) {
    fwrite(STDERR, "\nWIREFRAME BOOT GATE FAIL — " . count($fail) . "/$total:\n");
    foreach ($fail as $f) { fwrite(STDERR, "  ✗ $f\n"); }
    exit(1);
}

fwrite(STDOUT, "WIREFRAME BOOT GATE OK — $total checks.\n");
exit(0);
