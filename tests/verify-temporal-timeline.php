<?php
/**
 * H18 — the temporal rule's timeline (FW-3): a stored row, read through the
 * adapter, evaluated at an instant.
 *
 * Drives `TermsFromDateWindowHandler::canonical()` then `::evaluate()`, so the
 * read adapter stays inside the seam. `now` and the timezone are passed in; no
 * WordPress.
 *
 * Expected values are literals from the FW-3 spec decisions, never recomputed.
 * A malformed typed window leaves the rule inert (FW-37): a date that is
 * missing, is not a real Y-m-d, a time that is not a real HH:MM, or a start
 * that does not come before the end.
 *
 * Also runs the shared date-and-time rules' vectors (version 2), vendored in
 * tests/fixtures, with MC's deliberate divergences listed by row id.
 *
 * Run: php tests/verify-temporal-timeline.php
 *
 * @package Meta_Conductor
 */

if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}
define('BWS_META_CONDUCTOR_PATH', dirname(__DIR__) . '/');

// The preset map runs through a filter; nothing is hooked here.
if (!function_exists('apply_filters')) { function apply_filters($hook, $value) { return $value; } }

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/autoload.php';

use BWS\MetaConductor\Handlers\TermsFromDateWindowHandler as H;

const UPCOMING = 11;
const ON_NOW   = 12;
const PAST     = 13;

$tz = new DateTimeZone('America/New_York');

/** A stored row: a typed window and one whole-phase action per phase. */
function h18_row(string $start, string $start_time, string $end, string $end_time, ?array $actions = null): array {
    return [
        'start_date' => $start,
        'start_time' => $start_time,
        'end_date'   => $end,
        'end_time'   => $end_time,
        // The term select stores [N].
        'actions'    => $actions ?? [
            ['slot' => 'before', 'term' => [UPCOMING]],
            ['slot' => 'during', 'term' => [ON_NOW]],
            ['slot' => 'after', 'term' => [PAST]],
        ],
    ];
}

$fail  = 0;
$total = 0;

/** Compare one row at one site-time instant against literal [phase, wanted, remove], or null for inert. */
$case = function (string $label, array $row, string $now, ?array $want, array $values = []) use (&$fail, &$total, $tz): void {
    $total++;
    $got = H::evaluate(H::canonical($row), new DateTimeImmutable($now, $tz), $tz, $values);
    if ($got !== null) {
        $got = [$got['phase'], $got['wanted'], $got['remove']];
    }
    if ($got !== $want) {
        $fail++;
        echo "FAIL  $label: expected " . json_encode($want) . ', got ' . json_encode($got) . "\n";
    }
};

$before = ['before', [UPCOMING], [ON_NOW, PAST]];
$during = ['during', [ON_NOW], [UPCOMING, PAST]];
$after  = ['after', [PAST], [UPCOMING, ON_NOW]];

// --- Date-only boundaries cover whole days. ---------------------------------
$days = h18_row('2026-12-10', '', '2026-12-15', '');
$case('whole day: last second before the start day', $days, '2026-12-09 23:59:59', $before);
$case('whole day: first instant of the start day', $days, '2026-12-10 00:00:00', $during);
$case('whole day: late on the end day', $days, '2026-12-15 23:59:59', $during);
$case('whole day: first instant after the end day', $days, '2026-12-16 00:00:00', $after);
$one = h18_row('2026-12-10', '', '2026-12-10', '');
$case('whole day: a one-day window is during all day', $one, '2026-12-10 12:00:00', $during);

// --- A date-time is an instant; the range is half-open. ---------------------
$timed = h18_row('2026-12-10', '19:00', '2026-12-10', '21:30');
$case('instant: a second before the start', $timed, '2026-12-10 18:59:59', $before);
$case('boundary instant: at the start it is already during', $timed, '2026-12-10 19:00:00', $during);
$case('half-open: a second before the end', $timed, '2026-12-10 21:29:59', $during);
$case('half-open: at the end it is already after', $timed, '2026-12-10 21:30:00', $after);

// --- Each boundary resolves on its own. -------------------------------------
$mixed = h18_row('2026-12-10', '', '2026-12-15', '17:00');
$case('mixed: date-only start opens at midnight', $mixed, '2026-12-10 00:00:00', $during);
$case('mixed: timed end closes at its instant', $mixed, '2026-12-15 17:00:00', $after);
$mixed2 = h18_row('2026-12-10', '09:00', '2026-12-15', '');
$case('mixed: timed start not yet reached', $mixed2, '2026-12-10 08:59:00', $before);
$case('mixed: date-only end runs out the day', $mixed2, '2026-12-15 23:00:00', $during);

// --- Site time: the same instant given in another zone. ---------------------
$case('site time: 04:00 UTC on the 10th is still the 9th in New York', $days, '2026-12-10 04:00:00 UTC', $before);
$case('site time: 05:00 UTC on the 10th is New York midnight', $days, '2026-12-10 05:00:00 UTC', $during);

// --- Reconcile: wanted and remove. ------------------------------------------
$twice = h18_row('2026-12-10', '', '2026-12-15', '', [
    ['slot' => 'before', 'term' => [UPCOMING]],
    ['slot' => 'before', 'term' => [ON_NOW]],
    ['slot' => 'during', 'term' => [ON_NOW]],
    ['slot' => 'during', 'term' => [ON_NOW]],
    ['slot' => 'after', 'term' => [PAST]],
]);
$case('same term in two phases: wanted before, never removed', $twice, '2026-12-01 12:00:00', ['before', [UPCOMING, ON_NOW], [PAST]]);
$case('same term in two phases: wanted once during', $twice, '2026-12-12 12:00:00', ['during', [ON_NOW], [UPCOMING, PAST]]);
$case('same term in two phases: removed after', $twice, '2026-12-20 12:00:00', ['after', [PAST], [UPCOMING, ON_NOW]]);

$gap = h18_row('2026-12-10', '', '2026-12-15', '', [['slot' => 'during', 'term' => [ON_NOW]]]);
$case('a phase with no action wants nothing and removes the rest', $gap, '2026-12-20 12:00:00', ['after', [], [ON_NOW]]);

// --- Adapter: an unfinished action is ignored. ------------------------------
$ragged = h18_row('2026-12-10', '', '2026-12-15', '', [
    ['slot' => 'before', 'term' => []],
    ['slot' => 'during', 'term' => ''],
    ['slot' => '', 'term' => [PAST]],
    ['slot' => 'no-such-slot', 'term' => [PAST]],
    ['slot' => 'during', 'term' => [ON_NOW]],
    'junk',
]);
$case('actions with no term or no known slot are ignored', $ragged, '2026-12-01 12:00:00', ['before', [], [ON_NOW]]);
$case('no actions: nothing wanted, nothing removed', h18_row('2026-12-10', '', '2026-12-15', '', []), '2026-12-12 12:00:00', ['during', [], []]);

// --- Malformed typed window: inert (FW-37). ---------------------------------
$inert = [
    'missing start'                    => h18_row('', '', '2026-12-31', ''),
    'missing end'                      => h18_row('2026-12-01', '', '', ''),
    'unparseable start'                => h18_row('not-a-date', '', '2026-12-31', ''),
    'unparseable end'                  => h18_row('2026-12-01', '', 'not-a-date', ''),
    'impossible date (rollover)'       => h18_row('2026-02-30', '', '2026-03-31', ''),
    'Ymd shape, not Y-m-d'             => h18_row('20261201', '', '2026-12-31', ''),
    'time inside the date value'       => h18_row('2026-12-01 00:00:00', '', '2026-12-31', ''),
    'impossible time'                  => h18_row('2026-12-01', '25:00', '2026-12-31', ''),
    'time not HH:MM'                   => h18_row('2026-12-01', '', '2026-12-31', '5pm'),
    'time with seconds'                => h18_row('2026-12-01', '09:00:00', '2026-12-31', ''),
    'reversed range'                   => h18_row('2026-12-31', '', '2026-12-01', ''),
    'reversed by one day'              => h18_row('2026-12-02', '', '2026-12-01', ''),
    'empty timed range'                => h18_row('2026-12-01', '09:00', '2026-12-01', '09:00'),
    'non-string start'                 => ['start_date' => ['2026-12-01']] + h18_row('', '', '2026-12-31', ''),
    'non-string time'                  => ['start_time' => ['09:00']] + h18_row('2026-12-01', '', '2026-12-31', ''),
    'no boundary keys at all'          => ['actions' => [['slot' => 'during', 'term' => [ON_NOW]]]],
];
foreach ($inert as $label => $row) {
    $case("inert: $label", $row, '2026-12-12 12:00:00', null);
}

// A row saved before the time controls existed reads as date-only.
$no_times = h18_row('2026-12-10', '', '2026-12-15', '');
unset($no_times['start_time'], $no_times['end_time']);
$case('absent time keys are date-only', $no_times, '2026-12-15 22:00:00', $during);

// --- A lone boundary: the other side's source is "none", policy collapse. ----
// Wireframe drops the hidden date, but a leftover one must not be read either.
$lone_start = ['end_source' => 'none'] + h18_row('2026-12-10', '', 'leftover', '');
$case('lone date-only start: before', $lone_start, '2026-12-09 23:59:59', $before);
$case('lone date-only start: during that day', $lone_start, '2026-12-10 00:00:00', $during);
$case('lone date-only start: still during at its last second', $lone_start, '2026-12-10 23:59:59', $during);
$case('lone date-only start: after', $lone_start, '2026-12-11 00:00:00', $after);

$lone_instant = ['end_source' => 'none'] + h18_row('2026-12-10', '19:00', '', '');
$case('lone instant: before', $lone_instant, '2026-12-10 18:59:59', $before);
$case('lone instant: after from that instant, never during', $lone_instant, '2026-12-10 19:00:00', $after);

$lone_end = ['start_source' => 'none', 'missing_boundary' => 'collapse'] + h18_row('', '', '2026-12-15', '');
$case('collapse missing start: before', $lone_end, '2026-12-14 23:59:59', $before);
$case('collapse missing start: during the end day', $lone_end, '2026-12-15 12:00:00', $during);
$case('collapse missing start: after', $lone_end, '2026-12-16 00:00:00', $after);
$case('collapse ignores a stored fallback: after once the start day ends', ['missing_boundary' => 'collapse', 'fallback_amount' => 3, 'fallback_unit' => 'days'] + $lone_start, '2026-12-11 00:00:00', $after);

$both_none = ['start_source' => 'none', 'end_source' => 'none'] + h18_row('2026-12-10', '', '2026-12-15', '');
$case('both missing: undated, untouched', $both_none, '2026-12-12 12:00:00', null);
$case('both missing under derive: still undated', ['missing_boundary' => 'derive', 'fallback_amount' => 3, 'fallback_unit' => 'days'] + $both_none, '2026-12-12 12:00:00', null);

// --- Derive: the missing boundary is the other one ± the fallback duration. ---
$derive = static fn(array $row, $amount, string $unit): array
    => ['missing_boundary' => 'derive', 'fallback_amount' => $amount, 'fallback_unit' => $unit] + $row;

$no_end = $derive($lone_start, 3, 'days');
$case('derive missing end: during the third day', $no_end, '2026-12-12 23:59:59', $during);
$case('derive missing end: after three whole days', $no_end, '2026-12-13 00:00:00', $after);
$case('derive missing end: before is unchanged', $no_end, '2026-12-09 23:59:59', $before);

$no_start = $derive($lone_end, 3, 'days');
$case('derive missing start: before', $no_start, '2026-12-12 23:59:59', $before);
$case('derive missing start: three whole days up to the end day', $no_start, '2026-12-13 00:00:00', $during);
$case('derive missing start: after is unchanged', $no_start, '2026-12-16 00:00:00', $after);

$mins = $derive($lone_instant, '90', 'minutes');
$case('derive: an instant gets a during phase', $mins, '2026-12-10 20:29:59', $during);
$case('derive: minutes end it', $mins, '2026-12-10 20:30:00', $after);
$case('derive: hours before a lone instant end', $derive(['start_source' => 'none'] + h18_row('', '', '2026-12-10', '19:00'), 2, 'hours'), '2026-12-10 17:00:00', $during);

// New York springs forward on 2027-03-14 at 02:00.
$dst = ['end_source' => 'none'] + h18_row('2027-03-13', '12:00', '', '');
$case('derive: a day is a calendar day across DST (still during)', $derive($dst, 1, 'days'), '2027-03-14 11:59:59', $during);
$case('derive: a day is a calendar day across DST (ends at the same clock time)', $derive($dst, 1, 'days'), '2027-03-14 12:00:00', $after);
$case('derive: 24 hours is a fixed length across DST (still during)', $derive($dst, 24, 'hours'), '2027-03-14 12:59:59', $during);
$case('derive: 24 hours is a fixed length across DST (end)', $derive($dst, 24, 'hours'), '2027-03-14 13:00:00', $after);

$case('derive with both boundaries present changes nothing', $derive($days, 30, 'days'), '2026-12-16 00:00:00', $after);

foreach ([
    'no fallback amount'         => $derive($lone_start, '', 'days'),
    'zero fallback'              => $derive($lone_start, 0, 'days'),
    'negative fallback'          => $derive($lone_start, -1, 'days'),
    'fractional fallback'        => $derive($lone_start, '1.5', 'days'),
    'unknown fallback unit'      => $derive($lone_start, 1, 'weeks'),
    'unknown boundary source'    => ['end_source' => 'no-such-source'] + $days,
    'empty date on the one side' => ['end_source' => 'none'] + h18_row('', '', '2026-12-15', ''),
] as $label => $row) {
    $case("inert: $label", $row, '2026-12-10 12:00:00', null);
}

// --- Field boundaries: read per post; the field's type decides. -------------
// The ACF reference is stored whole, as `post_type:field_name:field_key`.
$acf_row = [
    'start_source'    => 'acf',
    'start_acf_field' => 'event:event_start:field_aaa',
    'end_source'      => 'acf',
    'end_acf_field'   => 'event:event_end:field_bbb',
] + h18_row('', '', '', '');
$read = static fn($value, ?string $type): array => ['value' => $value, 'type' => $type];

$refs = H::canonical($acf_row);
$total++;
$got = [$refs['start']['field'], $refs['start']['field_key'], $refs['end']['field'], $refs['end']['field_key']];
if ($got !== ['event_start', 'field_aaa', 'event_end', 'field_bbb']) {
    $fail++;
    echo 'FAIL  adapter splits the ACF reference: got ' . json_encode($got) . "\n";
}
$total++;
if (H::canonical(['start_source' => 'meta', 'start_meta' => ' _when '] + $acf_row)['start']['field'] !== '_when') {
    $fail++;
    echo "FAIL  adapter reads the trimmed meta key\n";
}
foreach (['date_picker' => 'date', 'date_time_picker' => 'datetime', 'text' => null] as $acf_type => $declared) {
    $total++;
    if ((H::ACF_TYPES[$acf_type] ?? null) !== $declared) {
        $fail++;
        echo "FAIL  ACF type $acf_type declares " . json_encode($declared) . "\n";
    }
}

$pickers = ['start' => $read('20261210', 'date'), 'end' => $read('20261215', 'date')];
$case('date picker: during from the first instant of the start day', $acf_row, '2026-12-10 00:00:00', $during, $pickers);
$case('date picker: during the whole end day', $acf_row, '2026-12-15 23:59:59', $during, $pickers);
$case('date picker: after once the end day is over', $acf_row, '2026-12-16 00:00:00', $after, $pickers);

$midnight = ['start' => $read('2026-12-10 00:00:00', 'datetime'), 'end' => $read('2026-12-15 00:00:00', 'datetime')];
$case('date-time picker at 00:00:00 is an instant: during just before it', $acf_row, '2026-12-14 23:59:59', $during, $midnight);
$case('date-time picker at 00:00:00 is an instant: after at midnight, not a day later', $acf_row, '2026-12-15 00:00:00', $after, $midnight);

// A plain meta key has no type, so the value's shape decides.
$meta_row = ['start_source' => 'meta', 'start_meta' => 'when', 'end_source' => 'none'] + h18_row('', '', '', '');
foreach (['20261210', '2026-12-10', '10/12/2026'] as $value) {
    $case("meta shape: $value is the whole day", $meta_row, '2026-12-10 23:59:59', $during, ['start' => $read($value, null)]);
}
foreach (['2026-12-10 00:00:00', '2026-12-10T00:00'] as $value) {
    $case("meta shape: $value is an instant", $meta_row, '2026-12-10 00:00:00', $after, ['start' => $read($value, null)]);
}
// 1796904000 is 2026-12-10 07:00 in New York.
$case('meta shape: a timestamp is an instant, before it', $meta_row, '2026-12-10 06:59:59', $before, ['start' => $read('1796904000', null)]);
$case('meta shape: a timestamp is an instant, after from it', $meta_row, '2026-12-10 07:00:00', $after, ['start' => $read(1796904000, null)]);
$case('a declared date type wins over a time in the value', $meta_row, '2026-12-10 23:00:00', $during, ['start' => $read('2026-12-10 07:00:00', 'date')]);

// Undated: no boundary resolves, so even a stale phase term stays (null = untouched).
foreach ([
    'nothing read'   => [],
    'both missing'   => ['start' => $read(null, 'date'), 'end' => $read(null, 'date')],
    'both empty'     => ['start' => $read('', 'date'), 'end' => $read('', 'datetime')],
    'unparseable'    => ['start' => $read('not-a-date', 'date'), 'end' => $read('not-a-date', null)],
    'not a scalar'   => ['start' => $read(['20261210'], 'date'), 'end' => $read(false, null)],
    'impossible T'   => ['start' => $read('2026-02-30T10:00', 'datetime')],
    'reversed pair'  => ['start' => $read('20261215', 'date'), 'end' => $read('20261210', 'date')],
] as $label => $values) {
    $case("undated, untouched: $label", $acf_row, '2026-12-12 12:00:00', null, $values);
}

// Empty sentinels and loose strings the date parser would accept are no date,
// whatever type is declared.
foreach (['0', '00000000', '0000-00-00', '0000-00-00 00:00:00', '2026', '20260230', '12/25/2026', 'today', 'December', 'a'] as $junk) {
    foreach ([null, 'date', 'datetime'] as $declared) {
        $case("undated, untouched: \"$junk\" as " . json_encode($declared), $meta_row, '2026-12-12 12:00:00', null, ['start' => $read($junk, $declared)]);
    }
}
// 04:00 UTC on the 10th is the 9th at 23:00 in New York.
$case('meta shape: a value carrying its own zone is that instant', $meta_row, '2026-12-09 23:00:00', $after, ['start' => $read('2026-12-10T04:00:00Z', null)]);

// One field value present: the missing-boundary policy takes over.
$start_only = ['start' => $read('20261210', 'date'), 'end' => $read('not-a-date', 'date')];
$case('collapse: unparseable end leaves the start day', $acf_row, '2026-12-11 00:00:00', $after, $start_only);
$case('derive: unparseable end comes from the duration', $derive($acf_row, 3, 'days'), '2026-12-12 12:00:00', $during, $start_only);
$case('collapse: missing start runs the end alone', $acf_row, '2026-12-14 12:00:00', $before, ['end' => $read('20261215', 'date')]);

// A typed boundary beside a field one stays configuration: malformed is inert.
$mixed_source = ['end_source' => 'typed', 'end_date' => '2026-12-15'] + $acf_row;
$case('field start, typed end', $mixed_source, '2026-12-12 12:00:00', $during, ['start' => $read('20261210', 'date')]);
$case('field start missing, typed end runs alone', $mixed_source, '2026-12-15 12:00:00', $during, ['start' => $read('', 'date')]);
$case('malformed typed end is inert whatever the field holds', ['end_date' => 'nope'] + $mixed_source, '2026-12-12 12:00:00', null, ['start' => $read('20261210', 'date')]);

// --- Offset slots: a window beside a boundary, half-open like the range. ----
const SOON       = 14;
const JUST_OPEN  = 15;
const LAST_CALL  = 16;
const JUST_ENDED = 17;
const CURRENT    = 18;

$act = static fn(string $slot, int $term, $amount = null, string $unit = '', array $extra = []): array
    => ['slot' => $slot, 'term' => [$term]]
    + ($amount === null ? [] : ['offset_amount' => $amount, 'offset_unit' => $unit])
    + $extra;

$offsets = h18_row('2026-12-10', '19:00', '2026-12-15', '17:00', [
    $act('before', UPCOMING),
    $act('during', ON_NOW),
    $act('after', PAST),
    $act('about_to_start', SOON, 2, 'days'),
    $act('just_started', JUST_OPEN, '3', 'hours'),
    $act('about_to_end', LAST_CALL, 30, 'minutes'),
    $act('just_ended', JUST_ENDED, 1, 'days'),
]);
foreach ([
    'about to start: not yet'        => ['2026-12-08 18:59:59', 'before', [UPCOMING], [ON_NOW, PAST, SOON, JUST_OPEN, LAST_CALL, JUST_ENDED]],
    'about to start: opens'          => ['2026-12-08 19:00:00', 'before', [UPCOMING, SOON], [ON_NOW, PAST, JUST_OPEN, LAST_CALL, JUST_ENDED]],
    'about to start: last second'    => ['2026-12-10 18:59:59', 'before', [UPCOMING, SOON], [ON_NOW, PAST, JUST_OPEN, LAST_CALL, JUST_ENDED]],
    'just started: from the start'   => ['2026-12-10 19:00:00', 'during', [ON_NOW, JUST_OPEN], [UPCOMING, PAST, SOON, LAST_CALL, JUST_ENDED]],
    'just started: last second'      => ['2026-12-10 21:59:59', 'during', [ON_NOW, JUST_OPEN], [UPCOMING, PAST, SOON, LAST_CALL, JUST_ENDED]],
    'just started: closed'           => ['2026-12-10 22:00:00', 'during', [ON_NOW], [UPCOMING, PAST, SOON, JUST_OPEN, LAST_CALL, JUST_ENDED]],
    'about to end: not yet'          => ['2026-12-15 16:29:59', 'during', [ON_NOW], [UPCOMING, PAST, SOON, JUST_OPEN, LAST_CALL, JUST_ENDED]],
    'about to end: opens'            => ['2026-12-15 16:30:00', 'during', [ON_NOW, LAST_CALL], [UPCOMING, PAST, SOON, JUST_OPEN, JUST_ENDED]],
    'just ended: from the end'       => ['2026-12-15 17:00:00', 'after', [PAST, JUST_ENDED], [UPCOMING, ON_NOW, SOON, JUST_OPEN, LAST_CALL]],
    'just ended: last second'        => ['2026-12-16 16:59:59', 'after', [PAST, JUST_ENDED], [UPCOMING, ON_NOW, SOON, JUST_OPEN, LAST_CALL]],
    'just ended: closed'             => ['2026-12-16 17:00:00', 'after', [PAST], [UPCOMING, ON_NOW, SOON, JUST_OPEN, LAST_CALL, JUST_ENDED]],
] as $label => [$now, $phase, $wanted, $remove]) {
    $case($label, $offsets, $now, [$phase, $wanted, $remove]);
}

// An offset longer than the range stays in its own phase.
$short = h18_row('2026-12-10', '19:00', '2026-12-10', '20:00', [
    $act('about_to_end', LAST_CALL, 3, 'hours'),
    $act('just_started', JUST_OPEN, 3, 'hours'),
]);
$case('about to end never reaches back before the start', $short, '2026-12-10 18:00:00', ['before', [], [LAST_CALL, JUST_OPEN]]);
$case('both offsets cover the short range', $short, '2026-12-10 19:30:00', ['during', [LAST_CALL, JUST_OPEN], []]);
$case('just started never runs on past the end', $short, '2026-12-10 20:00:00', ['after', [], [LAST_CALL, JUST_OPEN]]);

// New York springs forward on 2027-03-14 at 02:00.
$spring = static fn(string $unit, int $amount): array
    => h18_row('2027-03-14', '12:00', '2027-03-20', '', [$act('about_to_start', SOON, $amount, $unit)]);
$case('a day offset is a calendar day across DST: not yet', $spring('days', 1), '2027-03-13 11:59:59', ['before', [], [SOON]]);
$case('a day offset is a calendar day across DST: same clock time', $spring('days', 1), '2027-03-13 12:00:00', ['before', [SOON], []]);
$case('24 hours is a fixed length across DST: not yet', $spring('hours', 24), '2027-03-13 10:59:59', ['before', [], [SOON]]);
$case('24 hours is a fixed length across DST: opens', $spring('hours', 24), '2027-03-13 11:00:00', ['before', [SOON], []]);

// An offset action with no usable offset is unfinished, like one with no term.
foreach (['no amount' => ['', 'days'], 'zero' => [0, 'days'], 'unknown unit' => [1, 'weeks']] as $label => [$amount, $unit]) {
    $case("offset action ignored: $label", h18_row('2026-12-10', '', '2026-12-15', '', [
        $act('before', UPCOMING),
        $act('about_to_start', SOON, $amount, $unit),
    ]), '2026-12-09 12:00:00', ['before', [UPCOMING], []]);
}

// --- Supersedes: what an active action displaces. ---------------------------
// Example D: Upcoming and Current before the start, Current during it, and
// Starting soon displacing Upcoming for the last two days.
$soon = static fn(array $supersedes): array => h18_row('2026-12-10', '', '2026-12-15', '', [
    $act('before', UPCOMING),
    $act('before', CURRENT),
    $act('during', CURRENT),
    // The multi-select stores strings.
    $act('about_to_start', SOON, 2, 'days', ['supersedes' => $supersedes]),
]);
$d = $soon([(string) UPCOMING]);
$case('example D: Current survives beside Starting soon', $d, '2026-12-09 12:00:00', ['before', [CURRENT, SOON], [UPCOMING]]);
$case('an inactive action displaces nothing', $d, '2026-12-01 12:00:00', ['before', [UPCOMING, CURRENT], [SOON]]);
$case('main terms: every whole-phase term of this phase', $soon(['main']), '2026-12-09 12:00:00', ['before', [SOON], [UPCOMING, CURRENT]]);
$case('a superseded term outside the term-space is ignored', $soon(['99']), '2026-12-09 12:00:00', ['before', [UPCOMING, CURRENT, SOON], []]);
$case('an action never displaces its own term', $soon([(string) SOON]), '2026-12-09 12:00:00', ['before', [UPCOMING, CURRENT, SOON], []]);
$case('an unfinished supersedes value is ignored', $soon(['', 'junk']), '2026-12-09 12:00:00', ['before', [UPCOMING, CURRENT, SOON], []]);

$over = static fn(int $term): array => ['supersedes' => [(string) $term]];
$mutual = h18_row('2026-12-10', '', '2026-12-15', '', [
    $act('during', ON_NOW, null, '', $over(CURRENT)),
    $act('during', CURRENT, null, '', $over(ON_NOW)),
]);
$case('mutual supersedes: both go', $mutual, '2026-12-12 12:00:00', ['during', [], [ON_NOW, CURRENT]]);

foreach ([
    'a mutual pair'               => [true, $mutual],
    'one way only'                => [false, $d],
    'each other, different phase' => [false, h18_row('2026-12-10', '', '2026-12-15', '', [
        $act('before', ON_NOW, null, '', $over(CURRENT)),
        $act('during', CURRENT, null, '', $over(ON_NOW)),
    ])],
    'main terms pointing back'    => [true, h18_row('2026-12-10', '', '2026-12-15', '', [
        $act('before', UPCOMING, null, '', $over(SOON)),
        $act('about_to_start', SOON, 2, 'days', ['supersedes' => ['main']]),
    ])],
] as $label => [$want, $row]) {
    $total++;
    if (H::mutual_supersedes(H::canonical($row)) !== $want) {
        $fail++;
        echo "FAIL  mutual supersedes: $label\n";
    }
}

// --- All-day override: a truthy flag makes both boundaries whole days. ------
$timed_pair = ['start' => $read('2026-12-10T19:00:00', 'datetime'), 'end' => $read('2026-12-12T00:00:00', 'datetime')];
$case('all-day off: a date-time end is an instant', $acf_row, '2026-12-12 12:00:00', $after, $timed_pair);
$case('all-day on: the start opens at the first instant of its day', $acf_row, '2026-12-10 00:00:00', $during, ['allday' => '1'] + $timed_pair);
$case('all-day on: the end covers its whole day', $acf_row, '2026-12-12 23:59:59', $during, ['allday' => '1'] + $timed_pair);
$case('all-day on: after once the end day is over', $acf_row, '2026-12-13 00:00:00', $after, ['allday' => '1'] + $timed_pair);
foreach (['empty' => '', 'zero' => '0', 'false' => false, 'null' => null] as $label => $flag) {
    $case("all-day flag $label reads false", $acf_row, '2026-12-12 12:00:00', $after, ['allday' => $flag] + $timed_pair);
}
$case('all-day on: a typed time is dropped too', ['end_source' => 'none'] + h18_row('2026-12-10', '19:00', '', ''), '2026-12-10 12:00:00', $during, ['allday' => '1']);
$case('all-day on: a lone instant gets its whole day', $acf_row, '2026-12-10 23:59:59', $during, ['allday' => '1', 'start' => $read('2026-12-10T19:00', 'datetime')]);

// --- Source presets: keys and declared type supplied at read time. ----------
$presets = [
    'pie_calendar' => H::PRESETS['pie_calendar'],
    'day_cal'      => ['label' => 'Day Cal', 'start_key' => '_dc_from', 'end_key' => '_dc_to', 'allday_key' => '', 'event_key' => '', 'value_type' => 'date'],
];
$total++;
$pie = H::canonical(['source_preset' => 'pie_calendar', 'start_source' => 'typed', 'start_date' => '2026-12-10'] + $acf_row, $presets);
$got = [$pie['start']['source'], $pie['start']['field'], $pie['end']['field'], $pie['start']['type'], $pie['allday_key'], $pie['event_key']];
if ($got !== ['meta', '_piecal_start_date', '_piecal_end_date', 'datetime', '_piecal_is_allday', '_piecal_is_event']) {
    $fail++;
    echo 'FAIL  the Pie Calendar preset resolves its keys over the row\'s own sources: got ' . json_encode($got) . "\n";
}
$total++;
$none = H::canonical(['allday_field' => ' _all_day '] + $acf_row, $presets);
if ([$none['start']['type'], $none['allday_key'], $none['event_key']] !== [null, '_all_day', '']) {
    $fail++;
    echo "FAIL  without a preset: no declared type, the row's trimmed all-day key, no event flag\n";
}
$total++;
$gone = H::canonical(['source_preset' => 'no_such_preset'] + $acf_row, $presets);
if ([$gone['start']['field'], $gone['end']['field']] !== ['', '']) {
    $fail++;
    echo "FAIL  an unknown preset names no key, so no post is read\n";
}

$pie_row = ['source_preset' => 'pie_calendar'] + h18_row('', '', '', '');
// As Pie Calendar's two save paths store them (shared reference, measured on free 1.3.1.2).
$block   = ['start' => $read('2026-12-10T19:00:00', null), 'end' => $read('2026-12-10T21:30:00', null)];
$classic = ['start' => $read('2026-12-10T19:00', null), 'end' => $read('2026-12-10T21:30', null)];
foreach (['block editor' => $block, 'classic' => $classic] as $label => $values) {
    $case("preset, $label shape: before the start instant", $pie_row, '2026-12-10 18:59:59', $before, $values);
    $case("preset, $label shape: during", $pie_row, '2026-12-10 19:00:00', $during, $values);
    $case("preset, $label shape: after the end instant", $pie_row, '2026-12-10 21:30:00', $after, $values);
}
$case('preset declares date-time: a bare date is midnight, not a day', $pie_row, '2026-12-10 00:00:00', $after, ['start' => $read('2026-12-10', null)]);
$case('preset all-day event: its stored 00:00 end covers that day', $pie_row, '2026-12-12 23:59:59', $during,
    ['start' => $read('2026-12-11T00:00:00', null), 'end' => $read('2026-12-12T00:00:00', null), 'allday' => '1']);
$day_row = ['source_preset' => 'day_cal'] + h18_row('', '', '', '');
$day_values = ['start' => $read('2026-12-10T19:00:00', null)];
$total++;
$got = H::evaluate(H::canonical($day_row, $presets), new DateTimeImmutable('2026-12-10 12:00:00', $tz), $tz, $day_values);
if ($got === null || $got['phase'] !== 'during') {
    $fail++;
    echo 'FAIL  a registered preset declaring date wins over a time in the value: got ' . json_encode($got) . "\n";
}

// --- Shared date-and-time rules, vectors version 2. -------------------------
// Vendored byte for byte. Every row runs under *collapse*: a single value as a
// lone start, a range as start and end.
$vectors_file = __DIR__ . '/fixtures/phases.json';
$shared_file  = dirname(__DIR__) . '/../../Shared/reference/vectors/phases.json';
if (is_file($shared_file)) {
    $total++;
    if (file_get_contents($shared_file) !== file_get_contents($vectors_file)) {
        $fail++;
        echo "FAIL  vectors sync check: the vendored copy differs from the shared file\n";
    }
} else {
    echo "SKIP  vectors sync check: the shared file is not present here\n";
}

// MC's deliberate divergences, by row id: the missing-boundary policy runs the
// end alone where the shared rules say a range with no usable start is undated.
$divergent = [
    'undated-range-start-missing@20260615T120000Z',
    'undated-range-start-empty@20260615T120000Z',
    'undated-range-start-garbage@20260615T120000Z',
];

$vectors = json_decode((string) file_get_contents($vectors_file), true);
$total++;
if (($vectors['version'] ?? null) !== 2 || count($vectors['rows'] ?? []) < 80
    || array_diff($divergent, array_column($vectors['rows'], 'id'))) {
    $fail++;
    echo "FAIL  vectors: expected version 2, its rows, and every listed divergence id\n";
}
foreach ($vectors['rows'] ?? [] as $v) {
    $total++;
    $range  = array_key_exists('end_value', $v);
    $type   = H::ACF_TYPES[$v['field_type']];
    $row    = [
        'start_source' => 'acf',
        'end_source'   => $range ? 'acf' : 'none',
        'actions'      => h18_row('', '', '', '')['actions'],
    ];
    $zone = new DateTimeZone($v['timezone']);
    $got  = H::evaluate(H::canonical($row), new DateTimeImmutable($v['now']), $zone, [
        'start' => $read($v['value'], $type),
        'end'   => $read($v['end_value'] ?? null, $type),
    ]);
    $wanted = $got === null ? 'undated' : array_search($got['wanted'], ['before' => [UPCOMING], 'during' => [ON_NOW], 'after' => [PAST]], true);
    $listed = in_array($v['id'], $divergent, true);
    if (($wanted === $v['phase']) === $listed) {
        $fail++;
        echo "FAIL  vector {$v['id']}: " . ($listed ? 'listed divergence now matches' : "expected {$v['phase']}, got " . json_encode($wanted)) . "\n";
    }
}

// --- Sweep: which tier a rule sits in, and the instants it flips at. ---------
$tier = function (string $label, array $row, ?string $want) use (&$fail, &$total): void {
    $total++;
    $got = H::sweep_tier(H::canonical($row));
    if ($got !== $want) {
        $fail++;
        echo "FAIL  $label: expected " . json_encode($want) . ', got ' . json_encode($got) . "\n";
    }
};
$offset = static fn(int $amount, string $unit): array => [['slot' => 'about_to_start', 'term' => [UPCOMING], 'offset_amount' => $amount, 'offset_unit' => $unit]];
$tier('tier: dates only', h18_row('2026-12-10', '', '2026-12-15', ''), 'daily');
$tier('tier: a timed start', h18_row('2026-12-10', '19:00', '2026-12-15', ''), 'hourly');
$tier('tier: a timed end', h18_row('2026-12-10', '', '2026-12-15', '17:00'), 'hourly');
$tier('tier: any offset, even in days', h18_row('2026-12-10', '', '2026-12-15', '', $offset(2, 'days')), 'hourly');
$tier('tier: derive by hours from a date', ['end_source' => 'none', 'missing_boundary' => 'derive', 'fallback_amount' => 3, 'fallback_unit' => 'hours'] + h18_row('2026-12-10', '', '', ''), 'hourly');
$tier('tier: derive by days from a date', ['end_source' => 'none', 'missing_boundary' => 'derive', 'fallback_amount' => 3, 'fallback_unit' => 'days'] + h18_row('2026-12-10', '', '', ''), 'daily');
// A plain meta key declares no type, so a post may hold a time under it.
$tier('tier: a meta boundary', ['start_source' => 'meta', 'start_meta' => 'k'] + h18_row('', '', '2026-12-15', ''), 'hourly');
$tier('tier: a date-time preset', ['source_preset' => 'pie_calendar'] + h18_row('', '', '', ''), 'hourly');
// ACF types as `resolve_fields()` reads them.
$typed_tier = function (string $label, array $row, string $type, string $want) use (&$fail, &$total): void {
    $total++;
    $rule = H::canonical($row);
    foreach (['start', 'end'] as $side) {
        if ($rule[$side]['source'] === 'acf') {
            $rule[$side]['type'] = $type;
        }
    }
    $got = H::sweep_tier($rule);
    if ($got !== $want) {
        $fail++;
        echo "FAIL  $label: expected $want, got $got\n";
    }
};
$acf_dates = ['start_source' => 'acf', 'end_source' => 'acf'] + h18_row('', '', '', '');
$typed_tier('tier: two ACF date fields', $acf_dates, 'date', 'daily');
$typed_tier('tier: two ACF date-time fields', $acf_dates, 'datetime', 'hourly');
$typed_tier('tier: derive by hours where a post may lack a date field', ['missing_boundary' => 'derive', 'fallback_amount' => 3, 'fallback_unit' => 'hours'] + $acf_dates, 'date', 'hourly');

// A post's own edges, from its field values.
$total++;
$got = array_map(
    static fn(int $at): string => (new DateTimeImmutable('@' . $at))->setTimezone($tz)->format('Y-m-d H:i'),
    H::edges(H::canonical($pie_row), $tz, $block + ['allday' => ''])
);
sort($got);
if ($got !== ['2026-12-10 19:00', '2026-12-10 21:30']) {
    $fail++;
    echo 'FAIL  edges of a post: ' . json_encode($got) . "\n";
}

// The boundary format probe.
foreach ([
    'datetime'   => [['2026-06-15 14:30:00', '2026-06-16 09:00'], 'datetime', true],
    'date'       => [['2026-06-15', '2026-06-16'], 'date', true],
    'Ymd'        => [['20260615'], 'ymd', false],
    'timestamp'  => [['1781530200', 1781530200], 'timestamp', false],
    'T-separated' => [['2026-06-15T14:30', '2026-06-15T14:30:00'], 'datetime_t', false],
    'mixed'      => [['2026-06-15', '2026-06-15 14:30:00'], 'mixed', false],
    'opaque'     => [['next Tuesday'], 'opaque', false],
    'zoned'      => [['2026-06-15 14:30:00+02:00'], 'opaque', false],
    'empties are not a format' => [['', null, '2026-06-15', []], 'date', true],
    'nothing to read' => [['', null], null, false],
] as $label => [$values, $want, $queries]) {
    $total++;
    $got = \BWS\MetaConductor\Core\TemporalSweep::boundary_format($values);
    if ($got !== $want || in_array($got, \BWS\MetaConductor\Core\TemporalSweep::CASTABLE, true) !== $queries) {
        $fail++;
        echo "FAIL  probe, $label: expected " . json_encode($want) . ', got ' . json_encode($got) . "\n";
    }
}

/** A row's edges as site-time strings, sorted. */
$edges = function (string $label, array $row, array $want) use (&$fail, &$total, $tz): void {
    $total++;
    $got = array_map(
        static fn(int $at): string => (new DateTimeImmutable('@' . $at))->setTimezone($tz)->format('Y-m-d H:i'),
        H::edges(H::canonical($row), $tz)
    );
    sort($got);
    if ($got !== $want) {
        $fail++;
        echo "FAIL  $label: expected " . json_encode($want) . ', got ' . json_encode($got) . "\n";
    }
};
$edges('edges: opening and closing of whole days', h18_row('2026-12-10', '', '2026-12-15', ''), ['2026-12-10 00:00', '2026-12-16 00:00']);
$edges('edges: timed boundaries and both offset directions', h18_row('2026-12-10', '19:00', '2026-12-10', '21:30', [
    ['slot' => 'about_to_start', 'term' => [UPCOMING], 'offset_amount' => 30, 'offset_unit' => 'minutes'],
    ['slot' => 'just_ended', 'term' => [PAST], 'offset_amount' => 2, 'offset_unit' => 'days'],
]), ['2026-12-10 18:30', '2026-12-10 19:00', '2026-12-10 21:30', '2026-12-12 21:30']);
$edges('edges: a per-post all-day key adds the whole-day instants', ['allday_field' => 'allday'] + h18_row('2026-12-10', '19:00', '2026-12-10', '21:30'), ['2026-12-10 00:00', '2026-12-10 19:00', '2026-12-10 21:30', '2026-12-11 00:00']);
$edges('edges: an inert rule has none', h18_row('2026-12-15', '', '2026-12-10', ''), []);

// The daily sweep's time: the next 00:05, across both daylight-saving changes.
foreach ([
    ['2026-12-07 00:04:00', '2026-12-07 00:05'],
    ['2026-12-07 00:05:00', '2026-12-08 00:05'],
    ['2026-03-07 12:00:00', '2026-03-08 00:05'],
    ['2026-10-31 23:05:00', '2026-11-01 00:05'],
] as [$now, $want]) {
    $total++;
    $at  = \BWS\MetaConductor\Core\TemporalSweep::next_daily(new DateTimeImmutable($now, $tz));
    $got = (new DateTimeImmutable('@' . $at))->setTimezone($tz)->format('Y-m-d H:i');
    if ($got !== $want) {
        $fail++;
        echo "FAIL  next daily run after $now: expected $want, got $got\n";
    }
}

if ($fail) {
    echo "\n$fail of $total cases failed.\n";
    exit(1);
}
echo "PASS  temporal timeline ($total cases)\n";
