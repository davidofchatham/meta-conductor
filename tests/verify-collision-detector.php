<?php
/**
 * H14 — Collision detector harness (0.8.0, #65).
 *
 * The detector's failure mode is a warning that is WRONG rather than absent:
 * an advisory that fires on independent rules gets ignored, and an advisory
 * that misses the pair it exists for (#51's contradictory pair, #69's mutual
 * annihilation) is worse than none because the author now believes the plugin
 * checked. Neither shows up in a lint or a diff, so both directions are
 * asserted here — every pair that must warn, and every near-miss that must not.
 *
 * What this pins:
 *   1. The three target-resolution lists PARTITION every rule type storage
 *      knows. A type added without being filed is silently skipped by the
 *      detector, which is exactly the class of miss this harness exists for.
 *   2. Target keying: taxonomy for the four types that declare one, the TERM
 *      for the two term-pairing types that do not (the #65 comment's gap).
 *   3. The written post types, including the two types that answer with
 *      something other than `post_types`.
 *   4. The named contradictions — #51's ancestors pair, #69's cancelling pair,
 *      the format kind's first-match-wins — and the generic fallback.
 *   5. The advisory's boundaries: disabled rows, half-authored rows, disjoint
 *      post types, and the date window's dates NOT being a disjointness signal
 *      (disjoint boundary KEYS are).
 *
 * Run:  php tests/verify-collision-detector.php   (local PHP CLI, no WP needed)
 *
 * @package Meta_Conductor
 */

if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}
define('BWS_META_CONDUCTOR_PATH', dirname(__DIR__) . '/');

// --- WP shim (only what the detector touches). ------------------------------

if (!function_exists('__'))         { function __($t, $d = 'default') { return $t; } }
if (!function_exists('_n'))         { function _n($s, $p, $n, $d = 'default') { return $n === 1 ? $s : $p; } }
if (!function_exists('esc_html'))   { function esc_html($t) { return $t; } }
if (!function_exists('esc_html__')) { function esc_html__($t, $d = 'default') { return $t; } }
// Recording, not no-op: the last group asserts WHICH hooks the detector
// registers, and a silent stub would make that assertion vacuous.
$GLOBALS['mc_hooks'] = [];
if (!function_exists('add_action')) { function add_action($h, $cb = null, $p = 10, $n = 1) { $GLOBALS['mc_hooks'][] = $h; } }
if (!function_exists('add_filter')) { function add_filter($h, $cb = null, $p = 10, $n = 1) { $GLOBALS['mc_hooks'][] = $h; } }
if (!function_exists('is_wp_error')) { function is_wp_error($t) { return false; } }
if (!function_exists('apply_filters')) { function apply_filters($h, $v) { return $v; } }
if (!function_exists('get_option'))    { function get_option($n, $d = false) { return $GLOBALS['mc_options'][$n] ?? $d; } }
if (!function_exists('update_option')) { function update_option($n, $v, $a = null) { return true; } }
// The REAL inverse of esc_html. `row_title` is stored already escaped (the
// repeater's title_template renders raw), so the detector has to decode it —
// this must not be stubbed to identity or the assertion below proves nothing.
if (!function_exists('wp_specialchars_decode')) {
    function wp_specialchars_decode($t, $q = ENT_NOQUOTES) { return html_entity_decode((string) $t, $q, 'UTF-8'); }
}

// A three-level tree in one taxonomy plus a term in a second, so a term-keyed
// pair and a taxonomy-keyed pair can be told apart by their labels.
if (!function_exists('get_term')) {
    function get_term($id) {
        $terms = [
            21 => ['term_id' => 21, 'name' => 'Archived', 'taxonomy' => 'mc_topic'],
            22 => ['term_id' => 22, 'name' => 'Featured', 'taxonomy' => 'mc_topic'],
            31 => ['term_id' => 31, 'name' => 'Priority', 'taxonomy' => 'mc_flag'],
        ];
        return isset($terms[$id]) ? (object) $terms[$id] : null;
    }
}
if (!function_exists('get_taxonomy')) {
    function get_taxonomy($slug) {
        $map = [
            'mc_topic' => (object) ['name' => 'mc_topic', 'label' => 'Topics'],
            'mc_flag'  => (object) ['name' => 'mc_flag',  'label' => 'Flags'],
        ];
        return $map[$slug] ?? false;
    }
}
if (!function_exists('get_post_type_object')) {
    function get_post_type_object($slug) {
        $map = [
            'mc_item'    => (object) ['name' => 'mc_item',    'label' => 'MC Items'],
            'mc_section' => (object) ['name' => 'mc_section', 'label' => 'MC Sections'],
        ];
        return $map[$slug] ?? null;
    }
}

// A stand-in for ACF's field lookup: the field's label and name by KEY. Absent
// from the shim above on purpose — only the Computed field cases read it.
if (!function_exists('acf_get_field')) {
    function acf_get_field($key) {
        $fields = [
            'field_mc_a' => ['key' => 'field_mc_a', 'label' => 'Display name', 'name' => 'display_name'],
            'field_mc_b' => ['key' => 'field_mc_b', 'label' => 'Sort name',    'name' => 'sort_name'],
            'field_mc_r' => ['key' => 'field_mc_r', 'label' => 'Roster',       'name' => 'roster', 'type' => 'repeater'],
            'field_mc_rl' => ['key' => 'field_mc_rl', 'label' => 'Line',       'name' => 'line', 'parent' => 'field_mc_r'],
            'field_mc_rp' => ['key' => 'field_mc_rp', 'label' => 'Position',   'name' => 'pos',  'parent' => 'field_mc_r'],
            'field_mc_d' => ['key' => 'field_mc_d', 'label' => 'Event date',   'name' => 'event_date', 'type' => 'date_picker'],
        ];
        return $fields[$key] ?? false;
    }
}

// ACF's name-or-key lookup, which is how `MetaWriter` finds the field a plain
// meta name routes to: `display_name` is the field `field_mc_a`.
if (!function_exists('acf_maybe_get_field')) {
    function acf_maybe_get_field($selector, $post_id = false, $strict = true) {
        foreach (['field_mc_a' => 'display_name', 'field_mc_b' => 'sort_name'] as $key => $name) {
            if ($selector === $key || ($selector === $name && !$strict)) {
                return acf_get_field($key);
            }
        }
        return false;
    }
}

// Group membership by group key: two value fields and a tab (no value, so never a
// member), plus a group holding one field a copy row also targets.
if (!function_exists('acf_get_fields')) {
    function acf_get_fields($group) {
        $groups = [
            'group_mc_ab' => [
                ['key' => 'field_mc_a', 'type' => 'text'],
                ['key' => 'field_mc_tab', 'type' => 'tab'],
                ['key' => 'field_mc_b', 'type' => 'text'],
            ],
        ];
        return $groups[$group] ?? false;
    }
}

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/autoload.php';

use BWS\MetaConductor\Admin\CollisionDetector;
use BWS\MetaConductor\RuleTypes\Registry;
use BWS\MetaConductor\Storage\OptionRuleStorage;

$fail  = [];
$total = 0;
$check = function (string $name, bool $cond) use (&$fail, &$total) {
    $total++;
    if (!$cond) { $fail[] = $name; }
};

$KIND_TERM   = OptionRuleStorage::KIND_TERM;
$KIND_FORMAT = OptionRuleStorage::KIND_FORMAT;

/** Run the detector the way both surfaces do: project, then scan. */
$scan = function (string $kind, array $rows) {
    return CollisionDetector::detect($kind, OptionRuleStorage::project_kind_rules($rows));
};
/** The `code` of each finding, in order. */
$codes = fn(array $found) => array_map(fn($f) => $f['code'], $found);
/** Each finding as the ordered pair of list positions it names. */
$pairs = fn(array $found) => array_map(fn($f) => [$f['a']['index'], $f['b']['index']], $found);

// --- 1. Every rule type is filed under exactly one target scheme. -----------
//
// A type whose descriptor resolves no target is skipped in silence — the
// advisory would simply never mention it. Every registered descriptor, given a
// row with every target-naming field filled, must name exactly one scheme.

$desc = fn(string $type) => Registry::get($type);
$full = ['taxonomy' => 'mc_topic', 'target_term_id' => 21, 'post_type' => 'mc_item', 'post_types' => ['mc_item'], 'target_field' => 'field_mc_x', 'source_field' => 'field_mc_x',
    'actions' => [['slot' => 'during', 'term' => [21]]]];

foreach (Registry::all() as $type => $descriptor) {
    $key = $descriptor->target_keys(['type' => $type] + $full)[0] ?? null;
    $check("$type resolves to a target scheme",
        is_string($key) && in_array(explode('|', $key)[0], ['taxonomy', 'term', 'fields', 'field'], true));
}

// --- 2. Target keys. --------------------------------------------------------

$check('a taxonomy-declaring type keys on its taxonomy',
    $desc('terms_from_term_hierarchy')->target_key(['taxonomy' => 'mc_topic']) === 'taxonomy|mc_topic');
$check('the related-post type keys on its taxonomy, whichever the relationship',
    $desc('terms_from_related_post')->target_key(['relationship' => 'acf', 'taxonomy' => 'mc_topic']) === 'taxonomy|mc_topic'
    && $desc('terms_from_related_post')->target_key(['relationship' => 'parent', 'taxonomy' => 'mc_topic']) === 'taxonomy|mc_topic');

// The gap the #65 comment names: neither term-pairing type HAS a taxonomy
// subfield, so keying on `taxonomy` would resolve nothing for either.
$check('a date-window rule keys on each action TERM once, not a taxonomy',
    $desc('terms_from_date_window')->target_keys(['actions' => [
        ['slot' => 'before', 'term' => [21]], ['slot' => 'during', 'term' => [22]], ['slot' => 'after', 'term' => [21]],
    ]]) === ['term|21', 'term|22']);
$check('a related-term rule keys on its target term',
    $desc('terms_from_trigger_term')->target_key(['target_term_id' => 22]) === 'term|22');
$check('the FormTokenField [N] shape, projected, resolves to the same key',
    $desc('terms_from_trigger_term')->target_key(
        OptionRuleStorage::project_kind_rules([['type' => 'terms_from_trigger_term', 'target_term_id' => [22]]])[0]) === 'term|22');

$check('a format rule keys on the fields it writes',
    $desc('title_slug_from_pattern')->target_key(['post_type' => 'mc_item']) === 'fields|title_slug');

$check('a row with no taxonomy picked resolves nothing',
    $desc('terms_from_term_hierarchy')->target_key([]) === null);
$check('a row with no action term picked resolves nothing',
    $desc('terms_from_date_window')->target_keys(['actions' => [['slot' => 'during', 'term' => []]]]) === []);
$check('untyped rows take no part in the scan',
    $scan($KIND_TERM, [
        ['type' => '', 'taxonomy' => 'mc_topic'],
        ['type' => '', 'taxonomy' => 'mc_topic'],
    ]) === []);

// A stored type with no descriptor is REPORTED, not skipped (ticket 10) — a
// silent skip reads as "checked, no collision". Never paired with anything.
$ghost = $scan($KIND_TERM, [
    ['type' => 'terms_from_term_hierarchy', 'taxonomy' => 'mc_topic', 'row_title' => '#1 H'],
    ['type' => 'nope_rules', 'taxonomy' => 'mc_topic', 'row_title' => '#2 Ghost'],
]);
$check('an unknown-type row is reported as unknown_type',
    $codes($ghost) === ['unknown_type'] && $ghost[0]['a']['index'] === 1);
$check('the unknown-type message names the row and its stored type',
    str_contains(CollisionDetector::message($ghost[0]), '#2 Ghost')
    && str_contains(CollisionDetector::message($ghost[0]), 'nope_rules'));
$check('a disabled unknown-type row is not reported',
    $scan($KIND_TERM, [['type' => 'nope_rules', 'enabled' => false]]) === []);

// --- 3. Written post types. -------------------------------------------------

$check('a projected checkbox map reads as its selected slugs',
    $desc('terms_from_term_hierarchy')->written_post_types(
        OptionRuleStorage::project_kind_rules([['type' => 'terms_from_term_hierarchy', 'post_types' => ['mc_item' => true, 'mc_section' => false]]])[0])
    === ['mc_item']);
$check('empty post_types means every post type',
    $desc('terms_from_term_hierarchy')->written_post_types([]) === []);
$check('the `any` sentinel means every post type, not a type called any',
    $desc('terms_from_term_hierarchy')->written_post_types(['post_types' => ['any']]) === []);
$check('a format rule reads its scalar post_type',
    $desc('title_slug_from_pattern')->written_post_types(['post_type' => 'mc_item']) === ['mc_item']);

// The ACF relationship writes its DEPENDENT end, and a push rule does not
// constrain that end's type beyond its optional `post_types` — so "all" without
// one, exactly as dependent_post_type() reads.
$acf_row = ['relationship' => 'acf', 'post_type' => 'mc_section'];
$check('a push ACF-relationship rule writes every post type',
    $desc('terms_from_related_post')->written_post_types($acf_row + ['holder_role' => 'source']) === []);
$check('a push ACF-relationship rule scoped by post_types writes those',
    $desc('terms_from_related_post')->written_post_types(
        $acf_row + ['holder_role' => 'source', 'post_types' => ['mc_item']]) === ['mc_item']);
$check('a pull ACF-relationship rule writes the holder type',
    $desc('terms_from_related_post')->written_post_types($acf_row + ['holder_role' => 'target']) === ['mc_section']);

$check('empty on either side overlaps',
    CollisionDetector::post_types_overlap([], ['mc_item'])
    && CollisionDetector::post_types_overlap(['mc_item'], []));
$check('disjoint post types do not overlap',
    !CollisionDetector::post_types_overlap(['mc_item'], ['mc_section']));

// --- 4. #51 — the contradictory pair, named. --------------------------------
//
// child_to_parent hierarchy (now `ancestors`) ADDS ancestor terms;
// deepest_only level restriction with include_ancestors off does not keep
// them. One taxonomy, overlapping post types.

$s51 = [
    ['type' => 'terms_from_term_hierarchy', 'enabled' => true, 'taxonomy' => 'mc_topic',
     'post_types' => ['mc_item'], 'inheritance_behavior' => 'ancestors',
     'row_title' => 'Inherit Topics'],
    ['type' => 'restrict_terms_by_level', 'enabled' => true, 'taxonomy' => 'mc_topic',
     'post_types' => ['mc_item'], 'restriction_mode' => 'deepest_only',
     'include_ancestors' => false, 'row_title' => 'Deepest level'],
];
$found = $scan($KIND_TERM, $s51);
$check('#51: the contradictory pair is flagged', count($found) === 1);
$check('#51: and the contradiction is NAMED, not generic',
    $codes($found) === ['ancestors_stripped']);
$check('#51: the warning names both rules',
    ($found[0]['a']['title'] ?? '') === 'Inherit Topics'
    && ($found[0]['b']['title'] ?? '') === 'Deepest level');
$check('#51: and names the shared taxonomy by label', ($found[0]['target'] ?? '') === 'Topics');
$check('#51: and the overlapping post types', ($found[0]['scope'] ?? '') === 'MC Items');

$message = CollisionDetector::message($found[0]);
$check('#51: the message states the contradiction',
    str_contains($message, 'adds ancestor terms') && str_contains($message, 'does not keep them'));
$check('#51: and says the result depends on list order',
    str_contains($message, 'lower in the list acts last'));

// The diagnosis is a property of the CONFIGURATION, not of the pair of types:
// turn the ancestors back on and the pair still contends, but not over that.
$s51_kept = $s51;
$s51_kept[1]['include_ancestors'] = true;
$check('#51: keeping ancestors leaves a collision but not that contradiction',
    $codes($scan($KIND_TERM, $s51_kept)) === ['shared_target']);

// Deepest-only strips ancestors outright, which is the same contradiction.
$s51_deepest = $s51;
$s51_deepest[1]['restriction_mode'] = 'deepest_only';
$check('#51: deepest-only strips ancestors too',
    $codes($scan($KIND_TERM, $s51_deepest)) === ['ancestors_stripped']);

// Shallowest-only prunes the deep end, so ancestors survive — but descendants
// do not, and the mirror-image hierarchy rule contradicts it.
$s51_desc = $s51;
$s51_desc[0]['inheritance_behavior'] = 'descendants_always';
$s51_desc[1]['restriction_mode']     = 'shallowest_only';
$check('#51: the mirror image is named too',
    $codes($scan($KIND_TERM, $s51_desc)) === ['descendants_stripped']);
// …and it is role-ordered too. The two templates are separate `case`s, so the
// ancestors one being right says nothing about this one.
$found_desc_swapped = $scan($KIND_TERM, [$s51_desc[1], $s51_desc[0]]);
$check('#51: the descendants message names the adder first as well',
    str_starts_with(
        CollisionDetector::message($found_desc_swapped[0]),
        '“Inherit Topics” adds descendant terms'
    ));

// The templates are ASYMMETRIC — "%1$s adds … %3$s does not keep them" — so the
// pair must be ordered by ROLE, not by list position. Author the restriction
// rule ABOVE the hierarchy rule and the sentence must not invert.
$s51_swapped = [$s51[1], $s51[0]];
$found_swapped = $scan($KIND_TERM, $s51_swapped);
$check('#51: the contradiction survives the rules being authored the other way',
    $codes($found_swapped) === ['ancestors_stripped']);
$check('#51: and the rule that ADDS leads the sentence, whatever its position',
    ($found_swapped[0]['a']['type'] ?? '') === 'terms_from_term_hierarchy'
    && ($found_swapped[0]['b']['type'] ?? '') === 'restrict_terms_by_level');
$check('#51: while the positions still report the authored order',
    [$found_swapped[0]['a']['index'], $found_swapped[0]['b']['index']] === [1, 0]);
$check('#51: so the message names the adder first',
    str_starts_with(
        CollisionDetector::message($found_swapped[0]),
        '“Inherit Topics” adds ancestor terms'
    ));

// The snapshot row title now LEADS with the row's list position, so the
// sentence must not append a second one — "“#6 Rule” (#6)" was the bug, and
// "Rule 6" (#6) for a row with no title yet. A title-less row is named by the
// bare position, which is what the repeater renders for it too.
$s_untitled = $s51;
unset($s_untitled[0]['row_title'], $s_untitled[1]['row_title']);
$m_untitled = CollisionDetector::message($scan($KIND_TERM, $s_untitled)[0]);
$check('an untitled row is named by its list position', str_contains($m_untitled, '“#1”'));
$check('and no position is ever appended a second time',
    !str_contains($m_untitled, '(#')
    && !str_contains(CollisionDetector::message($found_swapped[0]), '(#'));

// A legacy row carrying only the pre-#16 pair must not be read as the
// `ancestors` default — that would name the wrong contradiction. Resolved
// through TermsFromTermHierarchyHandler::behavior_key(), the one reading of that pair.
$s51_legacy = $s51;
unset($s51_legacy[0]['inheritance_behavior']);
$s51_legacy[0]['hierarchy_direction'] = 'parent_to_child';
$s51_legacy[0]['expansion_behavior']  = 'always';
$s51_legacy[1]['restriction_mode']    = 'shallowest_only';
$check('#51: a legacy hierarchy row is read as what it was',
    $codes($scan($KIND_TERM, $s51_legacy)) === ['descendants_stripped']);

// A legacy `both` row adds descendants TOO — the re-derived switch this
// delegates away from read it as ancestors-only and missed the diagnosis.
$s51_both = $s51_legacy;
$s51_both[0]['hierarchy_direction'] = 'both';
$check('#51: a legacy `both` row is diagnosed on its descendants as well',
    $codes($scan($KIND_TERM, $s51_both)) === ['descendants_stripped']);

// The degenerate legacy pair applies NOTHING, so it can contradict nothing —
// it still collides, but there is no contradiction to name.
$s51_degenerate = $s51_legacy;
$s51_degenerate[0]['expansion_behavior'] = 'never';
$check('#51: a hierarchy rule that applies nothing names no contradiction',
    $codes($scan($KIND_TERM, $s51_degenerate)) === ['shared_target']);

// Disjoint post types make the same two rules independent — the AC's clear.
$s51_disjoint = $s51;
$s51_disjoint[1]['post_types'] = ['mc_section'];
$check('#51: disjoint post types clear the warning', $scan($KIND_TERM, $s51_disjoint) === []);

// So does a disjoint taxonomy.
$s51_other_tax = $s51;
$s51_other_tax[1]['taxonomy'] = 'mc_flag';
$check('#51: a disjoint taxonomy clears the warning', $scan($KIND_TERM, $s51_other_tax) === []);

// --- 5. #39 — propagation vs level restriction, one taxonomy. ---------------

$s39 = [
    ['type' => 'terms_from_related_post', 'relationship' => 'parent', 'enabled' => true, 'taxonomy' => 'mc_topic',
     'post_types' => ['mc_section'], 'conflict_handling' => 'merge', 'row_title' => 'Cascade Topics'],
    ['type' => 'restrict_terms_by_level', 'enabled' => true, 'taxonomy' => 'mc_topic',
     'post_types' => ['mc_section'], 'restriction_mode' => 'deepest_only', 'row_title' => 'Deepest level'],
];
$found39 = $scan($KIND_TERM, $s39);
$check('#39: the propagation/restriction pair warns', count($found39) === 1);
$check('#39: as a generic shared-target collision', $codes($found39) === ['shared_target']);
$check('#39: naming both rules and the taxonomy',
    str_contains(CollisionDetector::message($found39[0]), 'Cascade Topics')
    && str_contains(CollisionDetector::message($found39[0]), 'Deepest level')
    && str_contains(CollisionDetector::message($found39[0]), 'Topics'));

$s39_disjoint = $s39;
$s39_disjoint[1]['post_types'] = ['mc_item'];
$check('#39: moving one to a disjoint post type clears it',
    $scan($KIND_TERM, $s39_disjoint) === []);

// --- 5b. Term count limit — a restricting claim over the whole taxonomy. ----

$count_row = fn(array $over = []) => $over + [
    'type' => 'restrict_term_count', 'enabled' => true, 'taxonomy' => 'mc_topic',
    'post_types' => ['mc_item'], 'max_terms' => 1, 'per_level' => true, 'row_title' => 'Cap Topics',
];
$hier_row = fn(string $behavior) => [
    'type' => 'terms_from_term_hierarchy', 'enabled' => true, 'taxonomy' => 'mc_topic',
    'post_types' => ['mc_item'], 'inheritance_behavior' => $behavior, 'row_title' => 'Inherit Topics',
];

$check('count limit keys on its whole taxonomy',
    $desc('restrict_term_count')->target_key(['taxonomy' => 'mc_topic']) === 'taxonomy|mc_topic');
$check('count limit with no taxonomy picked resolves nothing',
    $desc('restrict_term_count')->target_key([]) === null);

$check('two count rules on one taxonomy warn, generically',
    $codes($scan($KIND_TERM, [$count_row(), $count_row(['max_terms' => 2])])) === ['shared_target']);
$check('a count rule and a level rule warn, generically',
    $codes($scan($KIND_TERM, [$count_row(), $s51[1]])) === ['shared_target']);
$check('a count rule and a child-to-parent hierarchy rule warn, generically, in either order',
    $codes($scan($KIND_TERM, [$count_row(), $hier_row('ancestors')])) === ['shared_target']
    && $codes($scan($KIND_TERM, [$hier_row('ancestors'), $count_row()])) === ['shared_target']);

foreach (['descendants_always', 'descendants_smart', 'both_always', 'both_smart'] as $behavior) {
    $check("a count rule and a '$behavior' hierarchy rule are the NAMED contradiction",
        $codes($scan($KIND_TERM, [$count_row(), $hier_row($behavior)])) === ['count_vs_descendants']);
}

$found_count = $scan($KIND_TERM, [$count_row(), $hier_row('descendants_always')]);
$check('the contradiction leads with the rule that ADDS, whatever the list order',
    ($found_count[0]['a']['type'] ?? '') === 'terms_from_term_hierarchy'
    && ($found_count[0]['b']['type'] ?? '') === 'restrict_term_count'
    && [$found_count[0]['a']['index'], $found_count[0]['b']['index']] === [1, 0]);
$check('and its message says the cap removes what the other rule adds back',
    str_starts_with(CollisionDetector::message($found_count[0]), '“Inherit Topics” adds descendant terms')
    && str_contains(CollisionDetector::message($found_count[0]), 'caps how many terms')
    && str_contains(CollisionDetector::message($found_count[0]), 'lower in the list acts last'));

$check('a count rule on a different taxonomy does not warn',
    $scan($KIND_TERM, [$count_row(['taxonomy' => 'mc_flag']), $hier_row('descendants_always')]) === []);
$check('a count rule on a disjoint post type does not warn',
    $scan($KIND_TERM, [$count_row(['post_types' => ['mc_section']]), $count_row()]) === []);
$check('a disabled count rule does not warn',
    $scan($KIND_TERM, [$count_row(['enabled' => false]), $count_row()]) === []);

// --- 6. #69 — two date windows on one term cancel. --------------------------
//
// The mc-rules fixture's ready-made case: time_based[1] (past) and [2]
// (future) both target topic-archived, both scoped to mc_item.

$s69 = [
    ['type' => 'terms_from_date_window', 'enabled' => true, 'post_types' => ['mc_item'],
     'start_date' => '2020-01-01', 'end_date' => '2020-12-31', 'actions' => [['slot' => 'during', 'term' => [21]]],
     'row_title' => 'Archive window (expired)'],
    ['type' => 'terms_from_date_window', 'enabled' => true, 'post_types' => ['mc_item'],
     'start_date' => '2099-01-01', 'end_date' => '2099-12-31', 'actions' => [['slot' => 'during', 'term' => [21]]],
     'row_title' => 'Archive window (future)'],
];
$found69 = $scan($KIND_TERM, $s69);
$check('#69: two date windows over one term warn', count($found69) === 1);
$check('#69: and the mutual-annihilation case is named',
    $codes($found69) === ['shared_term_cancels']);
$check('#69: the warning names the shared TERM, not just its taxonomy',
    ($found69[0]['target'] ?? '') === 'Topics: Archived');
$check('#69: the message says either rule removes what the other applied',
    str_contains(CollisionDetector::message($found69[0]), 'whoever applied it'));

// A collision is about contention, not about whether both are active now.
$s69_slid = $s69;
$s69_slid[0]['start_date'] = '2098-01-01';
$s69_slid[0]['end_date']   = '2098-12-31';
$check('#69: changing only the date window does NOT clear it',
    $codes($scan($KIND_TERM, $s69_slid)) === ['shared_term_cancels']);

// Changing the target term does.
$s69_retarget = $s69;
$s69_retarget[1]['actions'][0]['term'] = [22];
$check('#69: changing one rule\'s target term clears it',
    $scan($KIND_TERM, $s69_retarget) === []);

// Two date windows in one taxonomy but on different terms must NOT warn — the
// whole reason the term-pairing types key on the term (an advisory that fires
// on every pair of date rules in a taxonomy gets ignored).
$check('#69: two date rules on different terms in one taxonomy are independent',
    $scan($KIND_TERM, $s69_retarget) === []);

// --- 6b. Field boundaries: disjoint keys keep two date windows apart. -------

$window = fn(array $boundaries) => $boundaries + ['type' => 'terms_from_date_window', 'enabled' => true,
    'post_types' => ['mc_item'], 'actions' => [['slot' => 'during', 'term' => [21]]]];
$meta = fn(string $start, string $end = '') => $window(['start_source' => 'meta', 'start_meta' => $start,
    'end_source' => $end === '' ? 'none' : 'meta', 'end_meta' => $end]);
$typed = $window(['start_date' => '2020-01-01', 'end_date' => '2020-12-31']);
$both  = fn(array $a, array $b) => $codes($scan($KIND_TERM, [$a, $b]));

$check('disjoint boundary keys do not collide',
    $both($meta('event_start', 'event_end'), $meta('sale_start', 'sale_end')) === []);
$check('intersecting boundary keys collide, whichever side names the shared key',
    $both($meta('event_start', 'event_end'), $meta('sale_start', 'event_start')) === ['shared_term_cancels']);
$check('two typed rows sharing a term collide',
    $both($typed, $typed) === ['shared_term_cancels']);
$check('a typed row and a field row collide',
    $both($typed, $meta('sale_start')) === ['shared_term_cancels']);
$check('a row mixing a typed and a field boundary still collides',
    $both($window(['start_source' => 'meta', 'start_meta' => 'event_start', 'end_date' => '2020-12-31']), $meta('sale_start')) === ['shared_term_cancels']);
$check('an ACF boundary is compared by the meta key ACF stores it under',
    $both($window(['start_source' => 'acf', 'start_acf_field' => 'mc_item:old_name:field_mc_d', 'end_source' => 'none']), $meta('event_date')) === ['shared_term_cancels']
    && $both($window(['start_source' => 'acf', 'start_acf_field' => 'mc_item:event_date:field_mc_d', 'end_source' => 'none']), $meta('sale_start')) === []);
$check('a source preset is compared by the keys it supplies',
    $both($window(['source_preset' => 'pie_calendar']), $meta('sale_start')) === []
    && $both($window(['source_preset' => 'pie_calendar']), $meta('_piecal_end_date')) === ['shared_term_cancels']);
$check('a field boundary naming no key yet proves nothing, so the pair still collides',
    $both($meta(''), $meta('sale_start')) === ['shared_term_cancels']);
$check('a field row and a trigger rule over one term still collide',
    $both($meta('sale_start'), ['type' => 'terms_from_trigger_term', 'post_types' => ['mc_item'], 'target_term_id' => 21]) === ['shared_target']);

// --- 7. terms_from_trigger_term: only a bidirectional rule can cancel. ----------------

$s_related = [
    ['type' => 'terms_from_trigger_term', 'enabled' => true, 'post_types' => ['mc_item'],
     'target_term_id' => 22, 'bidirectional' => false, 'row_title' => 'Coastal ⇒ Featured'],
    ['type' => 'terms_from_trigger_term', 'enabled' => true, 'post_types' => ['mc_item'],
     'target_term_id' => 22, 'bidirectional' => false, 'row_title' => 'Any flag ⇒ Featured'],
];
$check('two add-only related rules collide but cannot cancel',
    $codes($scan($KIND_TERM, $s_related)) === ['shared_target']);

$s_related_bidi = $s_related;
$s_related_bidi[0]['bidirectional'] = true;
$s_related_bidi[1]['bidirectional'] = true;
$check('two bidirectional related rules can cancel',
    $codes($scan($KIND_TERM, $s_related_bidi)) === ['shared_term_cancels']);

// A date rule and a related rule over one term is a cross-type pair, and the
// date rule always removes.
$s_cross = [
    $s69[0],
    ['type' => 'terms_from_trigger_term', 'enabled' => true, 'post_types' => ['mc_item'],
     'target_term_id' => 21, 'bidirectional' => true, 'row_title' => 'Trigger ⇒ Archived'],
];
$check('a date rule and a bidirectional related rule over one term cancel',
    $codes($scan($KIND_TERM, $s_cross)) === ['shared_term_cancels']);

// --- 8. The deferred conjunct, stated as a non-assertion. -------------------
//
// A taxonomy-wide rule is NOT paired with a term rule whose term lives in that
// taxonomy. That pairing is real, and it is the reach/component detector's —
// it needs the jurisdiction conjunct (architecture.md invariant 19) to avoid warning on every pair.
// Asserted so the boundary is a decision on the record rather than an
// oversight someone "fixes" without reading architecture.md invariant 19.

$s_nested = [
    ['type' => 'restrict_terms_by_level', 'enabled' => true, 'taxonomy' => 'mc_topic',
     'post_types' => ['mc_item'], 'restriction_mode' => 'deepest_only', 'row_title' => 'Deepest level'],
    ['type' => 'terms_from_date_window', 'enabled' => true, 'post_types' => ['mc_item'],
     'actions' => [['slot' => 'during', 'term' => [21]]], 'row_title' => 'Archive window'],
];
$check('a taxonomy-wide rule is not paired with a term rule inside it (deferred)',
    $scan($KIND_TERM, $s_nested) === []);

// --- 9. Boundaries: disabled, half-authored, and pair enumeration. ----------

$s_disabled = $s51;
$s_disabled[1]['enabled'] = false;
$check('a disabled rule contends with nothing', $scan($KIND_TERM, $s_disabled) === []);

$s_missing_enabled = $s51;
unset($s_missing_enabled[0]['enabled'], $s_missing_enabled[1]['enabled']);
$check('a row with no `enabled` key counts as enabled',
    count($scan($KIND_TERM, $s_missing_enabled)) === 1);

$s_unfinished = $s51;
$s_unfinished[1]['taxonomy'] = '';
$check('a half-authored row is unfinished, not colliding',
    $scan($KIND_TERM, $s_unfinished) === []);

// Three rules over one target are three pairs, each named by list POSITION —
// the positions are what the author reorders, so they must survive a row that
// took no part in the scan.
$s_three = [
    ['type' => 'terms_from_date_window', 'enabled' => false, 'post_types' => ['mc_item'],
     'actions' => [['slot' => 'during', 'term' => [21]]], 'row_title' => 'off'],
    $s69[0],
    $s69[1],
    ['type' => 'terms_from_date_window', 'enabled' => true, 'post_types' => ['mc_item'],
     'actions' => [['slot' => 'during', 'term' => [21]]], 'row_title' => 'third'],
];
$check('every contending pair is reported once',
    $pairs($scan($KIND_TERM, $s_three)) === [[1, 2], [1, 3], [2, 3]]);
$check('positions are list positions, not scan positions',
    ($scan($KIND_TERM, $s_three)[0]['a']['index'] ?? null) === 1);

// A rule with no post-type scope reaches every post type, so it contends with
// a scoped one — over-report, never under-report.
$s_unscoped = $s51;
$s_unscoped[0]['post_types'] = [];
$check('an unscoped rule contends with a scoped one',
    count($scan($KIND_TERM, $s_unscoped)) === 1);
$check('and the shared scope reads as the scoped side',
    ($scan($KIND_TERM, $s_unscoped)[0]['scope'] ?? '') === 'MC Items');

$s_both_unscoped = $s_unscoped;
$s_both_unscoped[1]['post_types'] = [];
$check('two unscoped rules report every post type',
    ($scan($KIND_TERM, $s_both_unscoped)[0]['scope'] ?? null) === '');
$check('and the message says so rather than leaving a hole',
    str_contains(CollisionDetector::message($scan($KIND_TERM, $s_both_unscoped)[0]), 'every post type'));

// An unresolvable post type falls back to its SLUG. Dropping it would empty the
// scope, and an empty scope renders as "every post type" — turning the
// narrowest rule pair into the broadest possible claim.
$s_unknown_pt = $s51;
$s_unknown_pt[0]['post_types'] = ['mc_unregistered'];
$s_unknown_pt[1]['post_types'] = ['mc_unregistered'];
$check('an unregistered post type is named by slug, not dropped',
    ($scan($KIND_TERM, $s_unknown_pt)[0]['scope'] ?? null) === 'mc_unregistered');

// `row_title` is stored ALREADY escaped, and `message()` is a plain-text API
// its one HTML caller escapes. Carrying the stored form through would put a
// rule called "Q&A" on the page as "Q&amp;A".
$s_entity = $s51;
$s_entity[0]['row_title'] = 'Q&amp;A Topics';
$check('a snapshot title is decoded, so the page escapes it exactly once',
    str_contains(CollisionDetector::message($scan($KIND_TERM, $s_entity)[0]), '“Q&A Topics”'));

// --- 10. The format kind: first-match-wins, stated as a collision. ----------

$s_format = [
    ['type' => 'title_slug_from_pattern', 'enabled' => true, 'post_type' => 'mc_item',
     'row_title' => 'MC item slug'],
    ['type' => 'title_slug_from_pattern', 'enabled' => true, 'post_type' => 'mc_item',
     'row_title' => 'MC item slug (second)'],
];
$found_fmt = $scan($KIND_FORMAT, $s_format);
$check('two format rules on one post type warn', count($found_fmt) === 1);
$check('and the first-match-wins consequence is named',
    $codes($found_fmt) === ['first_match_wins']);
$check('the message says the lower rule never runs',
    str_contains(CollisionDetector::message($found_fmt[0]), 'never does'));

$s_format_split = $s_format;
$s_format_split[1]['post_type'] = 'mc_section';
$check('two format rules on different post types are independent',
    $scan($KIND_FORMAT, $s_format_split) === []);

// A blank new row writes nothing — `TitleSlugFromPatternHandler::rule_matches()` requires
// a non-empty post_type — so it is unfinished, not colliding. The format target
// key is a constant, so nothing else in the scan would have caught this.
$check('a format rule with no post type resolves no target',
    $desc('title_slug_from_pattern')->target_key(['post_type' => '']) === null);
$s_format_blank = $s_format;
$s_format_blank[1]['post_type'] = '';
$check('a blank format row collides with nothing',
    $scan($KIND_FORMAT, $s_format_blank) === []);

// --- 10b. The Computed field rule: one ACF field is the target (FW-4). -------

$cf = fn(array $over = []) => $over + [
    'type' => 'field_from_pattern', 'enabled' => true, 'post_types' => ['mc_item'],
    'target_field' => 'field_mc_a', 'pattern' => '{meta:first}', 'row_title' => 'Display',
];

$cf_pair = $scan($KIND_FORMAT, [$cf(), $cf(['row_title' => 'Display (second)'])]);
$check('two Computed field rules on one field and post type collide', count($cf_pair) === 1);
$check('and take the order message, not first-match-wins (the later write wins)',
    $codes($cf_pair) === ['shared_target']);
$check('the finding names the field by its label',
    str_contains(CollisionDetector::message($cf_pair[0]), 'the “Display name” field'));
$check('and says the lower rule decides',
    str_contains(CollisionDetector::message($cf_pair[0]), 'lower in the list'));
$check('a different target field is independent',
    $scan($KIND_FORMAT, [$cf(), $cf(['target_field' => 'field_mc_b'])]) === []);
$check('disjoint post types are independent',
    $scan($KIND_FORMAT, [$cf(), $cf(['post_types' => ['mc_section']])]) === []);
$check('two rows on one field with NO post type checked cover every type, so they collide',
    count($scan($KIND_FORMAT, [$cf(['post_types' => []]), $cf(['post_types' => []])])) === 1);
$check('overlapping post type lists collide',
    count($scan($KIND_FORMAT, [$cf(['post_types' => ['mc_item', 'page']]), $cf(['post_types' => ['page', 'mc_section']])])) === 1);
$check('a blank target field collides with nothing',
    $scan($KIND_FORMAT, [$cf(['target_field' => '']), $cf(['target_field' => ''])]) === []);
$check('a disabled rule does not collide',
    $scan($KIND_FORMAT, [$cf(), $cf(['enabled' => false])]) === []);
$check('claim is not consulted — the pair collides whatever either row claims',
    count($scan($KIND_FORMAT, [$cf(['claim' => 'merge']), $cf(['claim' => 'replace'])])) === 1);
$check('a Computed field rule and a title/slug rule on one post type are independent',
    $scan($KIND_FORMAT, [$cf(), $s_format[0]]) === []);
$check('an unresolvable field key is named by the key, not dropped',
    str_contains(CollisionDetector::message(
        $scan($KIND_FORMAT, [$cf(['target_field' => 'field_gone']), $cf(['target_field' => 'field_gone'])])[0]
    ), 'field_gone'));

// The self-reference advisory rides the row title (the collapsed row is what the
// author scans): it appears when the pattern reads the rule's own target and goes
// when the pattern is fixed.
$self  = Registry::get('field_from_pattern');
$bad   = $cf(['pattern' => '{meta:display_name} {meta:last}']);
$bad_d = $cf(['pattern' => '{date_year:display_name}']);
$ok    = $cf(['pattern' => '{meta:first} {meta:last}']);
$check('a pattern naming its own target field is a self-reference',
    $self->self_references($bad) && $self->self_references($bad_d));
$check('a pattern naming other fields is not', !$self->self_references($ok));
$check('an unresolvable target is not flagged', !$self->self_references($cf(['target_field' => 'field_gone', 'pattern' => '{meta:display_name}'])));
$check('the row title carries the advisory', str_contains($self->row_title($bad), '⚠'));
$check('and drops it once the pattern is fixed', !str_contains($self->row_title($ok), '⚠'));

// --- 10c. Repeater-row targets: one subfield across every row (FW-4 06). ----

$rr = fn(array $over = []) => $over + [
    'type' => 'field_from_pattern', 'enabled' => true, 'post_types' => ['mc_item'],
    'target_field' => 'row|field_mc_r|field_mc_rl', 'pattern' => '{meta:pos}', 'row_title' => 'Roster line',
];

$rr_pair = $scan($KIND_FORMAT, [$rr(), $rr(['row_title' => 'Roster line (second)'])]);
$check('two row rules on one repeater and subfield collide', count($rr_pair) === 1 && $codes($rr_pair) === ['shared_target']);
$check('the finding names the subfield and its repeater',
    str_contains(CollisionDetector::message($rr_pair[0]), 'the “Line” field in every “Roster” row'));
$check('a different subfield of the same repeater is independent',
    $scan($KIND_FORMAT, [$rr(), $rr(['target_field' => 'row|field_mc_r|field_mc_rp'])]) === []);
$check('the same subfield on disjoint post types is independent',
    $scan($KIND_FORMAT, [$rr(), $rr(['post_types' => ['mc_section']])]) === []);
$check('a row rule and a post-level rule on the repeater itself are independent',
    $scan($KIND_FORMAT, [$rr(), $cf(['target_field' => 'field_mc_r'])]) === []);
$check('a row value with no subfield resolves no target',
    $scan($KIND_FORMAT, [$rr(['target_field' => 'row|field_mc_r|']), $rr(['target_field' => 'row|field_mc_r|'])]) === []);
foreach (['row|field_mc_r', 'row|field_mc_r|field_mc_rl|extra', 'row||field_mc_rl', 'row|'] as $bad_row) {
    $check("a malformed row value `$bad_row` resolves no target",
        $scan($KIND_FORMAT, [$rr(['target_field' => $bad_row]), $rr(['target_field' => $bad_row])]) === []);
}
$check('a row value is not read as a post-level field',
    $scan($KIND_FORMAT, [$rr(['target_field' => 'row|field_mc_r|']), $cf(['target_field' => 'row|field_mc_r|'])]) === []);
$check('a row rule naming its own subfield is a self-reference',
    $self->self_references($rr(['pattern' => '{meta:pos} {meta:line}'])) && !$self->self_references($rr()));
$check('the row title names the subfield and repeater',
    str_contains($self->row_title($rr(['name' => 'Roster line'])), 'Line') && str_contains($self->row_title($rr(['name' => 'Roster line'])), 'Roster'));

// --- 10d. The field copy rule: one ACF field, or a whole group (FW-5 10). ----

$cp = fn(array $over = []) => $over + [
    'type' => 'field_from_related_post', 'enabled' => true, 'relationship' => 'parent',
    'post_types' => ['mc_item'], 'source_field' => 'field_mc_a', 'row_title' => 'Copy',
];
$grp = fn(array $over = []) => $cp($over + ['source_field' => 'group_mc_ab', 'row_title' => 'Copy group']);

// The copy is authored in the Auto-Set list (it runs in the format pass), so it
// collides with other copies in THAT list's scan. It is not in the Format &
// Transform list, so it is no longer compared with a Computed field rule: they
// can write one field, and the plugin no longer says so (FW-5 placement; the
// order it asked the author to set between them is gone with the shared list).
$cp_pair = $scan($KIND_TERM, [$cp(), $cp(['row_title' => 'Copy (second)'])]);
$check('two copy rows on one field and post type collide, with the order message',
    count($cp_pair) === 1 && $codes($cp_pair) === ['shared_target'] && !isset($cp_pair[0]['severity']));
$check('and name the field by its label',
    str_contains(CollisionDetector::message($cp_pair[0]), 'the “Display name” field'));
$check('copy rows on disjoint post types do not collide',
    $scan($KIND_TERM, [$cp(), $cp(['post_types' => ['mc_section']])]) === []);
$check('two copies of different fields do not collide',
    $scan($KIND_TERM, [$cp(), $cp(['source_field' => 'field_mc_b'])]) === []);
$check('Copy into counts: another source copied INTO the same field collides',
    count($scan($KIND_TERM, [$cp(), $cp(['source_field' => 'field_mc_b', 'copy_target' => 'field_mc_a'])])) === 1);
$check('a copy row and a Computed field row on one field are in different lists: neither list reports it',
    $scan($KIND_TERM, [$cp()]) === [] && $scan($KIND_FORMAT, [$cf()]) === []);
$check('a copy row is not collided with a term rule: they write different targets',
    $scan($KIND_TERM, [$cp(), ['type' => 'terms_from_related_post', 'relationship' => 'parent', 'enabled' => true, 'taxonomy' => 'mc_topic', 'post_types' => ['mc_item']]]) === []);
$check('a plain-meta copy collides with another copy of the same meta key only',
    count($scan($KIND_TERM, [
        $cp(['source_field' => '@meta', 'source_meta' => 'k']),
        $cp(['source_field' => '@meta', 'source_meta' => 'k']),
    ])) === 1
    && $scan($KIND_TERM, [
        $cp(['source_field' => '@meta', 'source_meta' => 'k']),
        $cp(['source_field' => '@meta', 'source_meta' => 'j']),
    ]) === []);
// A meta name that matches an ACF field is written through ACF, so it is that field.
$to_meta = fn(string $name, array $over = []) => $cp(['source_field' => '@meta', 'source_meta' => 'k', 'copy_target' => '@meta', 'target_meta' => $name] + $over);
$check('a plain-meta copy into an ACF field\'s name collides with a copy of that field by key, and names it by the field\'s label',
    count($ma = $scan($KIND_TERM, [$to_meta('display_name'), $cp()])) === 1
    && str_contains(CollisionDetector::message($ma[0]), 'the “Display name” field'));
$check('a plain-meta copy into a name no ACF field answers to collides with no field copy',
    $scan($KIND_TERM, [$to_meta('plain_name'), $cp()]) === []
    && $scan($KIND_TERM, [$to_meta('sort_name'), $cp()]) === []);
$check('a plain-meta copy still collides with a plain-meta copy of the same name',
    count($scan($KIND_TERM, [$to_meta('plain_name'), $to_meta('plain_name')])) === 1);
$check('a Deferring plain-meta copy into an ACF name collides at the lower severity',
    ($scan($KIND_TERM, [$cp(), $to_meta('display_name', ['conflict_handling' => 'skip'])])[0]['severity'] ?? '') === 'low');
$check('a copy row with no post type checked covers every post type, so it collides with a scoped one',
    count($scan($KIND_TERM, [$cp(['post_types' => []]), $cp()])) === 1);

$check('a group copy resolves one target per value member and none for a tab',
    $desc('field_from_related_post')->target_keys($grp()) === ['field|field_mc_a', 'field|field_mc_b']);
$check('a single-field copy resolves exactly its one target',
    $desc('field_from_related_post')->target_keys($cp()) === ['field|field_mc_a']);
$check('a group copy still has no single target key',
    $desc('field_from_related_post')->target_key($grp()) === null);
$check('an unknown group resolves nothing, and no post type checked does not change what a copy writes',
    $desc('field_from_related_post')->target_keys($grp(['source_field' => 'group_gone'])) === []
    && $desc('field_from_related_post')->target_keys($grp(['post_types' => []])) === ['field|field_mc_a', 'field|field_mc_b']);

$gm = $scan($KIND_TERM, [$grp(), $cp(['source_field' => 'field_mc_b'])]);
$check('a group copy collides with a single-field copy of one of its members',
    count($gm) === 1 && $pairs($gm) === [[0, 1]]
    && str_contains(CollisionDetector::message($gm[0]), 'the “Sort name” field'));
$check('a group copy does not collide with a copy of a field outside the group',
    $scan($KIND_TERM, [$grp(), $cp(['source_field' => 'field_mc_r'])]) === []);
$check('a group copy on disjoint post types does not collide',
    $scan($KIND_TERM, [$grp(), $cp(['source_field' => 'field_mc_b', 'post_types' => ['mc_section']])]) === []);
$gg = $scan($KIND_TERM, [$grp(), $grp(['row_title' => 'Copy group (second)'])]);
$check('two group copies warn once per shared field',
    count($gg) === 2 && $pairs($gg) === [[0, 1], [0, 1]]);
$check('a group copy never collides with itself', $scan($KIND_TERM, [$grp()]) === []);
$check('a disabled group copy does not collide',
    $scan($KIND_TERM, [$grp(['enabled' => false]), $cp()]) === []);

$df = $scan($KIND_TERM, [$cp(), $cp(['conflict_handling' => 'skip'])]);
$check('a Deferring copy collides at the lower severity, naming itself first',
    $codes($df) === ['deferring_field'] && ($df[0]['severity'] ?? '') === 'low' && $df[0]['a']['index'] === 1 && $df[0]['b']['index'] === 0);
$check('and the sentence says it only fills an empty field',
    str_contains(CollisionDetector::message($df[0]), 'only fills') && str_contains(CollisionDetector::message($df[0]), 'Display name'));
$check('a Deferring group copy collides at the lower severity too',
    ($scan($KIND_TERM, [$grp(['conflict_handling' => 'skip']), $cp()])[0]['severity'] ?? '') === 'low');
$check('an Owning or Contributing copy stays at the normal severity',
    !isset($scan($KIND_TERM, [$cp(), $cp(['conflict_handling' => 'replace'])])[0]['severity'])
    && !isset($scan($KIND_TERM, [$cp(), $cp(['conflict_handling' => 'merge'])])[0]['severity']));
$check('a Deferring TERM rule is not demoted (the term side has no severity)',
    !isset($scan($KIND_TERM, [
        ['type' => 'terms_from_related_post', 'taxonomy' => 'mc_topic', 'conflict_handling' => 'skip', 'post_types' => ['mc_item']],
        ['type' => 'terms_from_related_post', 'taxonomy' => 'mc_topic', 'post_types' => ['mc_item']],
    ])[0]['severity']));

// A low finding renders in its own softer notice; the others keep the warning.
$GLOBALS['mc_options'][CollisionDetector::OPTION_NAME] = [$KIND_TERM => array_merge($cp_pair, $df)];
$sec = array_column(CollisionDetector::section($KIND_TERM)['fields'], 'args', 'id');
$check('the section splits normal and low findings into a warning and an info notice',
    ($sec[$KIND_TERM . '_collision_notice']['variant'] ?? '') === 'warning'
    && ($sec[$KIND_TERM . '_collision_notice_low']['variant'] ?? '') === 'info');
$GLOBALS['mc_options'][CollisionDetector::OPTION_NAME] = [$KIND_TERM => $df];
$sec = array_column(CollisionDetector::section($KIND_TERM)['fields'], 'args', 'id');
$check('a list of only low findings has no warning notice',
    !isset($sec[$KIND_TERM . '_collision_notice']) && isset($sec[$KIND_TERM . '_collision_notice_low']));
unset($GLOBALS['mc_options']);

// --- 11. The section both tabs render. --------------------------------------

$section = CollisionDetector::section($KIND_TERM);
$field_ids = array_map(fn($f) => $f['id'], $section['fields']);
$check('the section id is derived from the kind', $section['id'] === $KIND_TERM . '_collisions');
$check('with nothing stored, only the re-check button renders',
    $field_ids === [$KIND_TERM . '_collision_check']);
$check('the re-check control is an ActionField',
    $section['fields'][0]['type'] === 'action');
$check('in single-button sugar mode (no buttons[] ⇒ action id `run`)',
    !isset($section['fields'][0]['args']['buttons']));
$check('the format kind gets its own section from the same builder',
    CollisionDetector::section($KIND_FORMAT)['fields'][0]['id'] === $KIND_FORMAT . '_collision_check');

// Reset wipes the rules the stored findings name, so it has to recompute like a
// save does — otherwise the notice describes rules that no longer exist.
$GLOBALS['mc_hooks'] = [];
CollisionDetector::init();
$hooked = $GLOBALS['mc_hooks'];
$check('the passive surface listens on save AND on reset',
    in_array('bws-meta-conductor/settings_saved', $hooked, true)
    && in_array('bws-meta-conductor/settings_reset', $hooked, true));
$check('and both kinds get an action route',
    in_array('bws-meta-conductor/action/settings/term_rules_collision_check/run', $hooked, true)
    && in_array('bws-meta-conductor/action/settings/format_rules_collision_check/run', $hooked, true));

// --- 12. The empty and degenerate lists. ------------------------------------

$check('an empty list has no collisions', $scan($KIND_TERM, []) === []);
$check('a single rule collides with nothing', $scan($KIND_TERM, [$s51[0]]) === []);
$check('a non-array row is skipped rather than fatal',
    CollisionDetector::detect($KIND_TERM, ['nonsense']) === []);

// --- FW-56: a taxonomy list is one stored row, however many rows it expands to.

$fw56 = $scan($KIND_TERM, [
    ['type' => 'terms_from_related_post', 'taxonomy' => ['mc_a', 'mc_b']],
    ['type' => 'terms_from_term_hierarchy', 'taxonomy' => 'mc_c'],
    ['type' => 'terms_from_related_post', 'taxonomy' => 'mc_b'],
]);
$check('FW-56: one stored row\'s own expansions never collide with each other',
    $scan($KIND_TERM, [['type' => 'terms_from_related_post', 'taxonomy' => ['mc_a', 'mc_b']]]) === []);
$check('FW-56: a rule collides with one taxonomy of a list, and names the list row by its stored position',
    count($fw56) === 1 && $pairs($fw56) === [[0, 2]] && $fw56[0]['target'] === 'mc_b');

// --- Report. ----------------------------------------------------------------

if ($fail) {
    fwrite(STDERR, "\nCOLLISION-DETECTOR FAIL — " . count($fail) . "/$total assertions failed:\n");
    foreach ($fail as $name) {
        fwrite(STDERR, "  ✗ $name\n");
    }
    exit(1);
}

fwrite(STDOUT, "COLLISION-DETECTOR OK — all $total assertions passed (targets, scopes, named contradictions, boundaries; #65).\n");
