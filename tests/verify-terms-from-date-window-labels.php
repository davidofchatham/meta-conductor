<?php
/**
 * H6 — Time-based row-title snapshot harness (Phase 3, T4).
 *
 * Exercises the date-window branch of
 * WireframeBootstrap::snapshot_term_rule_labels() no-WP. Locks the
 * date-first sentence schema: "{start}–{end}: Apply {target} to {scope}{ with
 * {filter}}" — en dash no spaces, "posts" vs post-type scope, filter clause
 * (specific terms > any-taxonomy > none), disabled prefix.
 * (architecture.md → The ordered rule repeaters)
 *
 * Rescoped in 0.8.0 (#57): the rules now ride in the ordered `term_rules`
 * repeater and each row carries `type`, so the fixtures below set it — a row
 * that lost its type would fall through to the "(no rule type chosen)" title
 * rather than this schema, and that is worth failing on.
 *
 * Run:  php tests/verify-terms-from-date-window-labels.php
 *
 * @package Meta_Conductor
 */

if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}
define('BWS_META_CONDUCTOR_PATH', dirname(__DIR__) . '/');

if (!function_exists('__'))         { function __($t, $d = 'default') { return $t; } }
if (!function_exists('esc_html'))   { function esc_html($t) { return $t; } }
if (!function_exists('esc_html__')) { function esc_html__($t, $d = 'default') { return $t; } }
if (!function_exists('add_action')) { function add_action() {} }
if (!function_exists('add_filter')) { function add_filter() {} }
if (!function_exists('apply_filters')) { function apply_filters($hook, $value) { return $value; } }
if (!function_exists('is_wp_error')){ function is_wp_error($t) { return false; } }

$GLOBALS['__pt'] = [
    'post' => (object) ['name' => 'post', 'label' => 'Posts', 'hierarchical' => false, 'public' => true],
    'page' => (object) ['name' => 'page', 'label' => 'Pages', 'hierarchical' => true,  'public' => true],
];
if (!function_exists('get_post_type_object')) {
    function get_post_type_object($slug) { return $GLOBALS['__pt'][$slug] ?? null; }
}
// Terms: 9 = Shakers: Grandchild ii, 5 = Breakers: Term A.
$GLOBALS['__terms'] = [
    9 => (object) ['term_id' => 9, 'name' => 'Grandchild ii', 'taxonomy' => 'shaker'],
    5 => (object) ['term_id' => 5, 'name' => 'Term A',        'taxonomy' => 'breaker'],
    6 => (object) ['term_id' => 6, 'name' => 'Term B',        'taxonomy' => 'breaker'],
];
if (!function_exists('get_term')) {
    function get_term($id, $tax = '') { return $GLOBALS['__terms'][(int) $id] ?? false; }
}
if (!function_exists('get_taxonomy')) {
    function get_taxonomy($slug) {
        $map = ['shaker' => (object) ['label' => 'Shakers'], 'breaker' => (object) ['label' => 'Breakers']];
        return $map[$slug] ?? false;
    }
}

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/autoload.php';

use BWS\MetaConductor\Admin\WireframeBootstrap;
use BWS\MetaConductor\Storage\OptionRuleStorage;

$KIND = OptionRuleStorage::KIND_TERM;

$fail = [];
$check = function (string $name, bool $cond) use (&$fail) { if (!$cond) { $fail[] = $name; } };
$title = function (array $rule) use ($KIND) {
    $rule['type'] = 'terms_from_date_window';
    $out = WireframeBootstrap::snapshot_term_rule_labels([$KIND => [$rule]]);
    // Row titles LEAD with the list position since the #65 UX follow-up;
    // asserted there, stripped here — these cases are about the schema.
    return preg_replace('/^#\d+ /', '', $out[$KIND][0]['row_title']);
};

// One action naming term 9; the term select stores [N].
$during = [['slot' => 'during', 'term' => ['9']]];

// Case 1: all types, no filter.
$t = $title([
    'enabled' => true, 'post_types' => [], 'actions' => $during,
    'start_date' => '2026-05-26', 'end_date' => '2026-05-27',
    'filter_taxonomies' => [], 'filter_terms' => [],
]);
$check('window en-dash no spaces', str_starts_with($t, '2026-05-26' . "\xE2\x80\x93" . '2026-05-27: '));
$check('target term resolved',     str_contains($t, 'Apply Shakers: Grandchild ii'));
$check('all-types scope = posts',  str_contains($t, 'to posts'));
$check('no filter clause',         !str_contains($t, 'with'));

// Case 2: post-type scope.
$t = $title([
    'enabled' => true, 'post_types' => ['page' => true], 'actions' => $during,
    'start_date' => '2026-05-26', 'end_date' => '2026-05-27',
]);
$check('scoped to Pages', str_contains($t, 'to Pages'));

// Case 3: filter by specific terms (wins over taxonomy).
$t = $title([
    'enabled' => true, 'post_types' => [], 'actions' => $during,
    'start_date' => '2026-05-26', 'end_date' => '2026-05-27',
    'filter_taxonomies' => ['breaker' => true], 'filter_terms' => ['5'],
]);
$check('filter terms clause', str_contains($t, 'with Breakers: Term A'));
$check('terms win over taxonomy', !str_contains($t, 'any'));

// Case 3b: several terms share a taxonomy label once; groups join with "; ".
$t = $title([
    'enabled' => true, 'post_types' => [], 'actions' => $during,
    'start_date' => '2026-05-26', 'end_date' => '2026-05-27',
    'filter_terms' => ['5', '9', '6'],
]);
$check('same-taxonomy terms grouped', str_contains($t, 'with Breakers: Term A, Term B; Shakers: Grandchild ii'));
$check('taxonomy label not repeated', substr_count($t, 'Breakers') === 1);

// Case 4: filter by taxonomy only.
$t = $title([
    'enabled' => true, 'post_types' => [], 'actions' => $during,
    'start_date' => '2026-05-26', 'end_date' => '2026-05-27',
    'filter_taxonomies' => ['breaker' => true], 'filter_terms' => [],
]);
$check('taxonomy filter clause', str_contains($t, 'with any Breakers term'));

// Case 5: disabled prefix.
$t = $title([
    'enabled' => false, 'post_types' => [], 'actions' => $during,
    'start_date' => '2026-05-26', 'end_date' => '2026-05-27',
]);
$check('disabled prefix first', str_starts_with($t, '[Disabled] '));

// Case 7: times follow their dates; action terms are named once, in order.
$t = $title([
    'enabled' => true, 'post_types' => [],
    'start_date' => '2026-05-26', 'start_time' => '09:00', 'end_date' => '2026-05-27', 'end_time' => '17:00',
    'actions' => [
        ['slot' => 'before', 'term' => ['5']],
        ['slot' => 'during', 'term' => ['9']],
        ['slot' => 'after', 'term' => ['5']],
        ['slot' => 'after', 'term' => []],
    ],
]);
$check('times follow their dates', str_starts_with($t, "2026-05-26 09:00\xE2\x80\x932026-05-27 17:00: "));
$check('action terms named once, in order', str_contains($t, 'Apply Breakers: Term A, Shakers: Grandchild ii to posts'));

// Case 9: a boundary whose source is none leaves its side of the dash empty.
$t = $title(['actions' => $during, 'start_date' => '2026-05-26', 'end_source' => 'none', 'end_date' => '2026-05-27']);
$check('source none drops that boundary', str_starts_with($t, "2026-05-26\xE2\x80\x93: "));

// Case 10: a field boundary reads as its field or meta key name.
$t = $title(['actions' => $during, 'start_source' => 'acf', 'start_acf_field' => 'event:event_start:field_aaa', 'end_source' => 'meta', 'end_meta' => '_event_end']);
$check('field boundaries are named', str_starts_with($t, "event_start\xE2\x80\x93_event_end: "));

// Case 11: a source preset is named instead of its keys; an unknown one by its id.
$t = $title(['actions' => $during, 'source_preset' => 'pie_calendar', 'start_date' => '2026-05-26']);
$check('a preset is named by its label', str_starts_with($t, 'Pie Calendar: Apply '));
$check('an unknown preset is named by its id', str_starts_with($title(['actions' => $during, 'source_preset' => 'gone_cal']), 'gone_cal: Apply '));

// Case 8: no usable action.
$check('no action term reads (no term)', str_contains($title(['actions' => []]), 'Apply (no term) to posts'));

// Case 6: payload with no rule list untouched.
$u = WireframeBootstrap::snapshot_term_rule_labels(['other' => 1]);
$check('non-rule payload untouched', $u === ['other' => 1]);

$total = 20;
if ($fail) {
    fwrite(STDERR, "\nTIME-BASED-LABELS FAIL — " . count($fail) . "/$total failed:\n");
    foreach ($fail as $f) { fwrite(STDERR, "  \xE2\x9C\x97 $f\n"); }
    exit(1);
}
fwrite(STDOUT, "TIME-BASED-LABELS OK — all $total assertions passed (V11 date-first title).\n");
exit(0);
