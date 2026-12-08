<?php
/**
 * #58 dynamic sweep — the two LIVE types through the unified repeater.
 *
 * The dynamic half of H11 for the #58 batch, run against the real testbed:
 *
 *   1. Simulates the admin-load storage sequence (stored-rule repair) the
 *      way WireframeBootstrap::boot runs it, then asserts the persisted `term_rules` list carries the
 *      related + ACF-relationship rows in admin-renderable shape —
 *      combined "post_type:field" acf_field_name, array term ids, row_title.
 *
 *   2. Runs every persisted row through Wireframe's REAL
 *      RepeaterField::sanitize against the live TermRulesConfig subfields —
 *      the exact code path a settings save takes — and asserts no value a
 *      rule type reads is dropped or altered. This is the "no subfield
 *      silently dropped" acceptance criterion, per stored row.
 *
 * Run: wp eval-file <mount>/tools/fixtures/mc-rules/sweep-58-roundtrip.php --allow-root
 * Prereq: mc-rules seeded (seed.php). Read-only apart from the boot writes.
 */

use BWS\MetaConductor\Admin\Config\TermRulesConfig;
use BWS\MetaConductor\Admin\WireframeBootstrap;
use BWS\MetaConductor\Storage\OptionRuleStorage;
use BWS\MetaConductor\Storage\StorageFactory;
use Wireframe\Framework\Fields\RepeaterField;

$fail = [];
$note = static function (string $label, bool $ok) use (&$fail): void {
    echo ($ok ? 'PASS' : 'FAIL') . " $label\n";
    if (!$ok) {
        $fail[] = $label;
    }
};

// ── 1. The admin-load storage sequence. ─────────────────────────────────────

$storage = StorageFactory::get_instance();

$repair = new ReflectionMethod(WireframeBootstrap::class, 'repair_stored_rules');
$repair->invoke(null, $storage);

$settings = get_option(OptionRuleStorage::OPTION_NAME, []);
$rows     = $settings[OptionRuleStorage::KIND_TERM] ?? [];

$by_type = [];
foreach ($rows as $row) {
    $by_type[$row['type'] ?? ''][] = $row;
}

// 11 term rules, plus the seeded DISABLED field copy, which is authored in this list.
$note('term_rules carries all 11 fixture term rules and the disabled field copy', count($rows) === 12);
$note('2 related rows present',  count($by_type['terms_from_trigger_term'] ?? []) === 2);
// One merged type carries both relationships (FW-61): the parent row and the two
// ACF rows share `terms_from_related_post`.
$acf_rows = array_values(array_filter(
    $by_type['terms_from_related_post'] ?? [],
    static fn($r) => ($r['relationship'] ?? '') === 'acf'
));
$note('1 parent row and 2 acf-relationship rows present',
    count($by_type['terms_from_related_post'] ?? []) === 3 && count($acf_rows) === 2);

foreach ($acf_rows as $i => $r) {
    $note("acf row $i keeps the COMBINED post_type:field value",
        str_contains((string) ($r['acf_field_name'] ?? ''), ':'));
    $note("acf row $i is in migrated shape (taxonomy present, no source_taxonomy)",
        !empty($r['taxonomy']) && !isset($r['source_taxonomy']));
}
foreach ($by_type['terms_from_trigger_term'] ?? [] as $i => $r) {
    $note("related row $i trigger_term_id is the select's array shape",
        !isset($r['trigger_term_id']) || is_array($r['trigger_term_id']));
    $note("related row $i target_term_id is the select's array shape",
        !isset($r['target_term_id']) || is_array($r['target_term_id']));
}

$titled = array_filter($rows, static fn($r) => ($r['row_title'] ?? '') !== '');
$note('every row carries a repaired row_title', count($titled) === count($rows));

// ── 2. RepeaterField::sanitize round-trip — the real save path. ─────────────

$field     = TermRulesConfig::section()['fields'][0];
$sanitized = RepeaterField::sanitize($rows, $field['args']);

$note('sanitize keeps every row', count($sanitized) === count($rows));

// Keys the handler READS per live type — these must survive a save unchanged.
$must_survive = [
    // Each trigger picker shows for its own Trigger choice (FW-22), so the two
    // choices are checked apart: a `term` row keeps its term, a `taxonomy` row its taxonomy.
    'terms_from_trigger_term/term'       => ['type', 'enabled', 'trigger_type', 'trigger_term_id',
                                   'target_term_id', 'bidirectional', 'post_types', 'post_status'],
    'terms_from_trigger_term/taxonomy'   => ['type', 'enabled', 'trigger_type',
                                   'trigger_taxonomy', 'target_term_id', 'bidirectional',
                                   'post_types', 'post_status'],
    // FW-61: the merged type, per relationship. `relationship` is its own
    // subfield; the rest are the shared frame it reads, and the ACF-only
    // controls survive on an `acf` row alone.
    'terms_from_related_post/parent' => ['type', 'enabled', 'relationship', 'taxonomy', 'post_types',
                                         'post_status', 'conflict_handling'],
    'terms_from_related_post/acf'    => ['type', 'enabled', 'relationship', 'acf_field_name', 'holder_role',
                                         'reverse_acf_field_name', 'taxonomy', 'conflict_handling', 'post_status'],
    // Baseline is max 2 / per level OFF — both non-default, so a gate that
    // dropped a field would show here instead of reading back as its default.
    'restrict_term_count'      => ['type', 'enabled', 'taxonomy', 'post_types', 'post_status',
                                   'max_terms', 'per_level'],
];

foreach ($rows as $i => $row) {
    $type = $row['type'] ?? '';
    if ($type === 'terms_from_related_post') {
        $type .= '/' . ($row['relationship'] ?? '');
    }
    if ($type === 'terms_from_trigger_term') {
        $type .= '/' . ($row['trigger_type'] ?? '');
    }
    if (!isset($must_survive[$type])) {
        continue;
    }
    foreach ($must_survive[$type] as $key) {
        if (!array_key_exists($key, $row)) {
            continue; // absent pre-save stays absent-or-default; nothing to lose
        }
        $before = $row[$key];
        $after  = $sanitized[$i][$key] ?? '(DROPPED)';
        // Checkbox gates round-trip {slug:bool}→list; compare selected sets.
        if (in_array($key, ['post_types', 'post_status'], true)) {
            $norm   = static fn($v) => array_values(array_filter(is_array($v)
                ? (array_is_list($v) ? $v : array_keys(array_filter($v)))
                : []));
            $same = $norm($before) === $norm($after);
        } else {
            $same = $before == $after; // loose: sanitize may cast '1'→true etc.
        }
        $note("row $i ($type) '$key' survives sanitize" . ($same ? '' : " [$after]"),
            $same && $after !== '(DROPPED)');
    }
}

// What the sanitize produced IS what gets stored (#66 — there is no projection
// onto type-keyed arrays any more), so the live types have to survive it in the
// list itself, in place.
$sanitized_types = [];
foreach ($sanitized as $row) {
    $sanitized_types[$row['type'] ?? ''][] = $row;
}
$note('the sanitized list still carries both live types row-for-row',
    count($sanitized_types['terms_from_trigger_term'] ?? []) === 2
    && count($sanitized_types['terms_from_related_post'] ?? []) === 3);
$note('the sanitized list keeps every row, in order',
    array_column($sanitized, 'type') === array_column($rows, 'type'));

// The one DELIBERATE drop (FW-61 04): flip an ACF row to `parent` and the ACF-only
// settings go, exactly as changing `type` clears the old type's. Nothing the parent
// branch reads may go with them.
if ($acf_rows) {
    $flipped = RepeaterField::sanitize([array_merge($acf_rows[0], ['relationship' => 'parent'])], $field['args'])[0] ?? [];
    foreach (['acf_field_name', 'holder_role', 'reverse_acf_field_name'] as $gone) {
        $note("flip acf→parent drops '$gone'", !array_key_exists($gone, $flipped));
    }
    foreach (['type', 'enabled', 'relationship', 'taxonomy', 'conflict_handling', 'post_status'] as $kept) {
        $note("flip acf→parent keeps '$kept'",
            array_key_exists($kept, $flipped) || !array_key_exists($kept, $acf_rows[0]));
    }
}

// The other deliberate drop (FW-22): flip a trigger row between its two choices and
// the picker that no longer applies goes, nothing the rule still reads with it.
$trigger_rows = array_values(array_filter($rows, static fn($r) => ($r['type'] ?? '') === 'terms_from_trigger_term'));
foreach (['term' => ['taxonomy', 'trigger_term_id'], 'taxonomy' => ['term', 'trigger_taxonomy']] as $from => [$to, $gone]) {
    $src = current(array_filter($trigger_rows, static fn($r) => ($r['trigger_type'] ?? '') === $from));
    if (!$src) {
        continue;
    }
    $flipped = RepeaterField::sanitize([array_merge($src, ['trigger_type' => $to])], $field['args'])[0] ?? [];
    $note("flip trigger {$from}→{$to} drops '$gone'", !array_key_exists($gone, $flipped));
    foreach (['type', 'enabled', 'target_term_id', 'bidirectional'] as $kept) {
        $note("flip trigger {$from}→{$to} keeps '$kept'", array_key_exists($kept, $flipped) || !array_key_exists($kept, $src));
    }
}

// Level restriction: both modes and "keep ancestors" round-trip the real save
// path. The persisted fixture row carries only one mode, so synthesize one row
// per mode x flag and sanitize them.
$lr_in = [];
foreach (['deepest_only', 'shallowest_only'] as $mode) {
    foreach ([true, false] as $anc) {
        $lr_in[] = ['type' => 'restrict_terms_by_level', 'enabled' => true,
                    'taxonomy' => 'mc_topic', 'post_types' => ['mc_item'],
                    'restriction_mode' => $mode, 'include_ancestors' => $anc];
    }
}
$lr_out = RepeaterField::sanitize($lr_in, $field['args']);
foreach ($lr_in as $i => $in) {
    $note("level restriction {$in['restriction_mode']}/ancestors=" . ($in['include_ancestors'] ? 'on' : 'off') . ' round-trips',
        ($lr_out[$i]['restriction_mode'] ?? '(DROPPED)') === $in['restriction_mode']
        && (bool) ($lr_out[$i]['include_ancestors'] ?? null) === $in['include_ancestors']);
}

// The nested `actions` repeater (FW-3 03): Wireframe sanitizes each nested row
// against its own subfields, so a seeded date-window row must come back with
// every action it stored, in order.
$window_rows = 0;
foreach ($rows as $i => $row) {
    if (($row['type'] ?? '') !== 'terms_from_date_window') {
        continue;
    }
    $window_rows++;
    $before = $row['actions'] ?? [];
    $after  = $sanitized[$i]['actions'] ?? [];
    $note("date window row $i keeps its actions through sanitize", $before !== []
        // Sanitize fills the unpicked multi-select.
        && array_map(static fn($a) => $a + ['supersedes' => []], $before) == $after);
}
$note('the 3 seeded date window rows were checked', $window_rows === 3);

// Every slot, with and without a term, plus both times, through the same path.
$probe = ['type' => 'terms_from_date_window', 'enabled' => true,
          'start_date' => '2026-12-10', 'start_time' => '09:00', 'end_date' => '2026-12-15', 'end_time' => '',
          'actions' => [
              ['slot' => 'before', 'term' => []],
              ['slot' => 'during', 'term' => []],
              ['slot' => 'after', 'term' => []],
          ]];
$any_term = (int) current(get_terms(['taxonomy' => 'mc_topic', 'hide_empty' => false, 'fields' => 'ids', 'number' => 1]));
$probe['actions'][0]['term'] = [(string) $any_term];
$out = RepeaterField::sanitize([$probe], $field['args'])[0] ?? [];
foreach (['start_date', 'start_time', 'end_date', 'end_time'] as $key) {
    $note("probe window '$key' survives sanitize", ($out[$key] ?? '(DROPPED)') === $probe[$key]);
}
$note('probe window keeps all three slots in order',
    array_column($out['actions'] ?? [], 'slot') === ['before', 'during', 'after']);
$note('probe window keeps the picked term', ($out['actions'][0]['term'] ?? null) == [(string) $any_term]);

// A lone start under derive (FW-3 04): the hidden end date drops, the sources,
// policy and fallback duration survive.
$lone = ['start_source' => 'typed', 'end_source' => 'none', 'missing_boundary' => 'derive',
         'fallback_amount' => 3, 'fallback_unit' => 'hours'] + $probe;
$out = RepeaterField::sanitize([$lone], $field['args'])[0] ?? [];
foreach (['start_source', 'start_date', 'start_time', 'end_source', 'missing_boundary', 'fallback_amount', 'fallback_unit'] as $key) {
    $note("lone probe '$key' survives sanitize", ($out[$key] ?? '(DROPPED)') == $lone[$key]);
}
$note('lone probe drops the hidden end date', !isset($out['end_date']) && !isset($out['end_time']));

// Field boundaries (FW-3 05): the ACF reference round-trips whole, and the
// hidden typed inputs drop.
$fields = ['start_source' => 'acf', 'start_acf_field' => 'mc_item:mc_event_date:field_mc_event_date',
           'end_source' => 'meta', 'end_meta' => '_mc_end'] + $probe;
$out = RepeaterField::sanitize([$fields], $field['args'])[0] ?? [];
foreach (['start_source', 'start_acf_field', 'end_source', 'end_meta'] as $key) {
    $note("field probe '$key' survives sanitize", ($out[$key] ?? '(DROPPED)') === $fields[$key]);
}
$note('field probe drops the hidden typed inputs',
    !isset($out['start_date']) && !isset($out['start_time']) && !isset($out['end_date']) && !isset($out['end_time']));

// Presets (FW-3 07): without one the all-day key survives; with one the preset
// survives and every boundary setting and the all-day key drop.
$own = ['allday_field' => '_mc_all_day', 'source_preset' => ''] + $fields;
$out = RepeaterField::sanitize([$own], $field['args'])[0] ?? [];
$note("no-preset probe 'allday_field' survives sanitize", ($out['allday_field'] ?? '(DROPPED)') === '_mc_all_day');
$preset = ['source_preset' => 'pie_calendar'] + $own;
$out = RepeaterField::sanitize([$preset], $field['args'])[0] ?? [];
$note("preset probe 'source_preset' survives sanitize", ($out['source_preset'] ?? '(DROPPED)') === 'pie_calendar');
$note('preset probe drops the row\'s own boundaries and all-day key',
    array_intersect_key($out, array_flip(['start_source', 'start_acf_field', 'end_source', 'end_meta', 'allday_field'])) === []);

// Offsets and supersedes (FW-3 06): the offset pair survives on an offset slot,
// drops on a whole phase, and supersedes keeps its main-terms entry and terms.
$offset = ['offset_amount' => 2, 'offset_unit' => 'hours', 'supersedes' => ['main', (string) $any_term], 'term' => [(string) $any_term]];
$probe['actions'] = [['slot' => 'about_to_start'] + $offset, ['slot' => 'before'] + $offset];
$out = RepeaterField::sanitize([$probe], $field['args'])[0]['actions'] ?? [];
foreach (['slot', 'offset_amount', 'offset_unit', 'supersedes', 'term'] as $key) {
    $note("offset probe '$key' survives sanitize", ($out[0][$key] ?? '(DROPPED)') == $probe['actions'][0][$key]);
}
$note('a whole-phase action drops the offset and keeps supersedes',
    !isset($out[1]['offset_amount']) && !isset($out[1]['offset_unit']) && ($out[1]['supersedes'] ?? null) == $offset['supersedes']);

echo $fail ? "\nSWEEP-58 FAIL: " . count($fail) . " failed\n" : "\nSWEEP-58 OK\n";
exit($fail ? 1 : 0);
