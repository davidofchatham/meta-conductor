<?php
/**
 * The tree-level restriction must give the same result when it runs twice.
 *
 * A post can get several passes per request, and another on every save, so a
 * rule whose own output changes its next answer eats terms.
 *
 * Run:  php tests/verify-restrict-terms-by-level.php   (local PHP CLI, no WP needed)
 *
 * @package Meta_Conductor
 */

define('ABSPATH', __DIR__ . '/');

// Region(1) > East(2) > Coastal(3).
const PARENTS = [1 => 0, 2 => 1, 3 => 2];

function add_action() {}
function add_filter() {}
function taxonomy_exists() { return true; }
function is_wp_error() { return false; }
function get_post($id) { return (object) ['ID' => $id]; }
function get_term($id) { return (object) ['term_id' => $id, 'parent' => PARENTS[$id]]; }
function get_ancestors($id) {
    $out = [];
    while ($id = PARENTS[$id]) { $out[] = $id; }
    return $out;
}
function wp_get_object_terms() { return $GLOBALS['terms']; }
function wp_set_object_terms($post_id, $terms) { $GLOBALS['terms'] = $terms; }

require dirname(__DIR__) . '/autoload.php';

$handler = new BWS\MetaConductor\Handlers\RestrictTermsByLevelHandler();
$fail    = [];

// mode, keep ancestors, expected after every pass over {East, Coastal}.
foreach ([
    ['deepest_only', false, [3]],
    ['deepest_only', true, [1, 2, 3]],
    ['shallowest_only', false, [2]],
    ['shallowest_only', true, [2]],
] as [$mode, $ancestors, $want]) {
    $GLOBALS['terms'] = [2, 3];
    foreach ([1, 2] as $pass) {
        $handler->apply_to_post(10, ['taxonomy' => 't', 'restriction_mode' => $mode, 'include_ancestors' => $ancestors]);
        $got = $GLOBALS['terms'];
        sort($got);
        if ($got !== $want) {
            $fail[] = sprintf('%s, ancestors %s, pass %d: got %s, want %s', $mode, $ancestors ? 'on' : 'off', $pass, json_encode($got), json_encode($want));
        }
    }
}

if ($fail) {
    fwrite(STDERR, "FAIL verify-restrict-terms-by-level:\n  - " . implode("\n  - ", $fail) . "\n");
    exit(1);
}
echo "RESTRICT TERMS BY LEVEL OK\n";
