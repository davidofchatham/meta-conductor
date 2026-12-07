<?php
/**
 * The temporal rule (stored type `terms_from_date_window`): a window typed on
 * the rule or read from each post's fields, and the terms a post holds before,
 * during and after it.
 *
 * @since 0.1.0
 */

namespace BWS\MetaConductor\Handlers;

use BWS\MetaConductor\Storage\OptionRuleStorage;
use BWS\MetaConductor\Tokens\TokenEngine;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

class TermsFromDateWindowHandler extends UnifiedHandlerBase {

    /** The phases, in time order. Each is also the slot of a whole-phase action. */
    public const PHASES = ['before', 'during', 'after'];

    /** The offset slots: `[phase, boundary measured from, direction]`. */
    public const OFFSET_SLOTS = [
        'about_to_start' => ['before', 'start', -1],
        'just_started'   => ['during', 'start', 1],
        'about_to_end'   => ['during', 'end', -1],
        'just_ended'     => ['after', 'end', 1],
    ];

    /** The `supersedes` pseudo-entry "This phase's main terms". */
    public const MAIN_TERMS = 'main';

    /** Offset and fallback duration units. */
    public const UNITS = ['minutes', 'hours', 'days'];

    /** Boundary sources read per post. */
    public const FIELD_SOURCES = ['acf', 'meta'];

    /** The ACF field types a boundary reads, and the value type each declares. */
    public const ACF_TYPES = ['date_picker' => 'date', 'date_time_picker' => 'datetime'];

    /** The filter other calendar plugins register a source preset through. */
    public const PRESETS_FILTER = 'meta_conductor_temporal_source_presets';

    /**
     * The in-box source presets, by id. Pie Calendar stores `Y-m-d\TH:i:s`
     * (block editor) or `Y-m-d\TH:i` (classic metabox), flags `'1'` for true.
     */
    public const PRESETS = [
        'pie_calendar' => [
            'label'      => 'Pie Calendar',
            'start_key'  => '_piecal_start_date',
            'end_key'    => '_piecal_end_date',
            'allday_key' => '_piecal_is_allday',
            'event_key'  => '_piecal_is_event',
            'value_type' => 'datetime',
        ],
    ];

    /**
     * Pure applier: no hooks (#61). `TermDispatcher` owns the trigger union, so
     * registering one here would run this handler's rules twice — once out of
     * authored order, once in it. `Core\TemporalSweep` names posts on cron.
     */
    protected function init_hooks() {}

    /**
     * Whether the rule considers this post at all: post type, status and the
     * taxonomy/term filter (FW-37). A field boundary narrows it further, in
     * `read_boundaries()`.
     */
    public function in_gate(int $post_id, array $rule): bool {
        return $this->should_process_post($post_id, $rule) && $this->post_matches_filter($post_id, $rule);
    }

    /**
     * Reconcile ONE post to ONE rule's current phase.
     *
     * The rule OWNS its phase term-space (every term any of its actions names):
     * the active phase's terms are added and every other one is removed,
     * whoever applied it — no provenance (architecture.md invariant 19). Terms
     * outside the space are left alone.
     *
     * Post type, status and the taxonomy/term filter are a GATE on the whole
     * rule (FW-37, CONTEXT.md → Filter gate): a post outside it is neither
     * applied to nor removed from, so a post that leaves the filter keeps what
     * it holds. A field boundary joins the gate (see `read_boundaries()`). An
     * inert rule or an undated post (see `evaluate()`) is left untouched.
     *
     * Idempotent: a second run computes the end state the post already has. One
     * write per taxonomy, so no half-reconciled term set is ever observable.
     * Returns whether anything was written, so the bulk count is honest (#31).
     */
    public function apply_to_post(int $post_id, array $rule): bool {
        if (!$this->in_gate($post_id, $rule)) {
            return false;
        }
        $canonical = self::canonical($rule);
        $values    = $this->read_boundaries($post_id, $canonical);
        if ($values === null) {
            return false;
        }
        $timeline = self::evaluate($canonical, current_datetime(), wp_timezone(), $values);
        if (!$timeline) {
            return false;
        }

        $sets = [];
        foreach (['wanted', 'remove'] as $list) {
            foreach ($timeline[$list] as $term_id) {
                $term = get_term($term_id);
                if ($term && !is_wp_error($term)) {
                    $sets[$term->taxonomy][$list][] = $term->term_id;
                }
            }
        }

        $changed = false;
        foreach ($sets as $taxonomy => $set) {
            $current = wp_get_object_terms($post_id, $taxonomy, ['fields' => 'ids']);
            if (is_wp_error($current)) {
                continue;
            }
            $current = $this->normalize_term_ids($current);
            $end     = $this->compute_end_state(array_diff($current, $set['remove'] ?? []), $set['wanted'] ?? [], 'merge');
            if ($end === $current || is_wp_error(wp_set_object_terms($post_id, $end, $taxonomy))) {
                continue;
            }
            $changed = true;
            $this->debug_log(
                sprintf('Reconciled post %d to phase "%s" in %s', $post_id, $timeline['phase'], $taxonomy),
                ['rule' => $rule, 'terms' => $end]
            );
        }
        return $changed;
    }

    /**
     * The raw stored value and declared type of each field boundary on a post.
     *
     * A rule with field boundaries considers only posts holding at least one of
     * their keys; one key is enough, so the missing-boundary policy can cover
     * the other. Null when the post is outside that gate, or when
     * `resolve_fields()` fails. A preset's event flag also joins the gate: a
     * post without a truthy value under it is outside.
     *
     * @param array $rule `canonical()` output.
     * @return array<string,mixed>|null Each side as `{value, type}`, keyed by
     *         side; a side whose key the post lacks has no entry. `allday`
     *         holds the raw all-day flag when the rule names one.
     */
    public function read_boundaries(int $post_id, array $rule): ?array {
        $rule = self::resolve_fields($rule);
        if ($rule === null) {
            return null;
        }
        $values = [];
        $field_sides = 0;
        foreach (['start', 'end'] as $side) {
            ['source' => $source, 'field' => $name, 'type' => $type] = $rule[$side];
            if (!in_array($source, self::FIELD_SOURCES, true)) {
                continue;
            }
            $field_sides++;
            if (metadata_exists('post', $post_id, $name)) {
                $values[$side] = ['value' => get_post_meta($post_id, $name, true), 'type' => $type];
            }
        }
        if (($field_sides && !$values)
            || ($rule['event_key'] !== '' && empty(get_post_meta($post_id, $rule['event_key'], true)))) {
            return null;
        }
        if ($rule['allday_key'] !== '') {
            $values['allday'] = get_post_meta($post_id, $rule['allday_key'], true);
        }
        return $values;
    }

    /**
     * A canonical rule with each ACF boundary's meta key and declared type read
     * from ACF. Null when a field boundary names no key or an ACF field that
     * does not resolve (ACF off, field deleted, or no longer a date type): half
     * a rule must not retag posts from the other half.
     *
     * @param array $rule `canonical()` output.
     */
    public static function resolve_fields(array $rule): ?array {
        foreach (['start', 'end'] as $side) {
            ['source' => $source, 'field' => $name, 'field_key' => $key] = $rule[$side];
            if (!in_array($source, self::FIELD_SOURCES, true)) {
                continue;
            }
            if ($source === 'acf') {
                $field = $key !== '' && function_exists('acf_get_field') ? acf_get_field($key) : false;
                $type = is_array($field) ? (self::ACF_TYPES[$field['type'] ?? ''] ?? null) : null;
                if ($type === null) {
                    return null;
                }
                $name = (string) ($field['name'] ?? '');
                $rule[$side]['type'] = $type;
            }
            if ($name === '') {
                return null;
            }
            $rule[$side]['field'] = $name;
        }
        return $rule;
    }

    /** The meta keys a resolved rule reads its boundaries from. */
    public static function field_keys(array $canonical): array {
        $keys = [];
        foreach (['start', 'end'] as $side) {
            if (in_array($canonical[$side]['source'], self::FIELD_SOURCES, true)) {
                $keys[$canonical[$side]['field']] = $canonical[$side]['field'];
            }
        }
        return array_values($keys);
    }

    /**
     * The source presets by id: the in-box map run through `PRESETS_FILTER`.
     *
     * A filter entry is keyed by its id and holds `label`, `start_key`,
     * `end_key`, `value_type` (`date` or `datetime`), and optionally
     * `allday_key` and `event_key`. An entry without both keys or with another
     * value type is dropped: a half-read preset must not retag posts.
     *
     * @return array<string,array{label:string,start_key:string,end_key:string,allday_key:string,event_key:string,value_type:string}>
     */
    public static function presets(): array {
        $presets = [];
        foreach ((array) apply_filters(self::PRESETS_FILTER, self::PRESETS) as $id => $entry) {
            if (!is_string($id) || $id === '' || !is_array($entry)) {
                continue;
            }
            $text   = static fn(string $key): string => is_string($entry[$key] ?? null) ? trim($entry[$key]) : '';
            $preset = [
                'label'      => $text('label') ?: $id,
                'start_key'  => $text('start_key'),
                'end_key'    => $text('end_key'),
                'allday_key' => $text('allday_key'),
                'event_key'  => $text('event_key'),
                'value_type' => $text('value_type'),
            ];
            if ($preset['start_key'] !== '' && $preset['end_key'] !== '' && in_array($preset['value_type'], self::ACF_TYPES, true)) {
                $presets[$id] = $preset;
            }
        }
        return $presets;
    }

    /**
     * Read adapter: a stored row as the canonical rule `evaluate()` takes.
     *
     * An absent boundary source is `typed`, an absent missing-boundary policy
     * is collapse. A field boundary names its meta key in `field`; an ACF one
     * also carries `field_key`, split from the whole stored reference.
     * Each action's `slot` becomes `{phase, interval}`; a null
     * interval is the whole phase, else it is a duration beside one boundary.
     * An action with no term, a slot not known here, or an offset slot with no
     * usable duration is dropped: Wireframe applies no `required` check to
     * nested rows, so unfinished ones are stored.
     *
     * `supersedes` becomes a term ID list: `MAIN_TERMS` stands for the terms of
     * every whole-phase action in the same phase, and an action's own term is
     * never in its list.
     *
     * A chosen source preset replaces both boundaries with meta keys of its
     * declared value type, and supplies the all-day and event-flag keys; the
     * row's own boundary settings are not read. An unknown preset (its plugin
     * gone) names no key, so no post is read. Without a preset, a meta
     * boundary declares no type, the all-day key is the row's, and there is
     * no event flag.
     *
     * @param array|null $presets `presets()` output; null reads it.
     * @return array{start:array{source:mixed,date:mixed,time:mixed,field:string,field_key:string,type:?string},end:array{source:mixed,date:mixed,time:mixed,field:string,field_key:string,type:?string},allday_key:string,event_key:string,derive:bool,fallback:array{amount:mixed,unit:mixed},actions:array<int,array{phase:string,interval:?array{boundary:string,sign:int,amount:mixed,unit:mixed},term:int,supersedes:int[]}>}
     */
    public static function canonical(array $row, ?array $presets = null): array {
        $actions = $mains = [];
        foreach ((array) ($row['actions'] ?? []) as $action) {
            $slot = $action['slot'] ?? '';
            // The term select stores [N].
            $term = $action['term'] ?? 0;
            $term = (int) (is_array($term) ? (reset($term) ?: 0) : $term);
            if ($term <= 0) {
                continue;
            }
            $supersedes = (array) ($action['supersedes'] ?? []);
            if (in_array($slot, self::PHASES, true)) {
                $actions[] = ['phase' => $slot, 'interval' => null, 'term' => $term, 'supersedes' => $supersedes];
                $mains[$slot][] = $term;
            } elseif (is_string($slot) && isset(self::OFFSET_SLOTS[$slot])) {
                [$phase, $boundary_side, $sign] = self::OFFSET_SLOTS[$slot];
                $interval = [
                    'boundary' => $boundary_side,
                    'sign'     => $sign,
                    'amount'   => $action['offset_amount'] ?? '',
                    'unit'     => $action['offset_unit'] ?? '',
                ];
                if (self::amount($interval) !== null) {
                    $actions[] = ['phase' => $phase, 'interval' => $interval, 'term' => $term, 'supersedes' => $supersedes];
                }
            }
        }
        // After the loop: `MAIN_TERMS` may name a phase action listed further down.
        foreach ($actions as &$action) {
            $displaced = [];
            foreach ($action['supersedes'] as $entry) {
                $named = $entry === self::MAIN_TERMS ? ($mains[$action['phase']] ?? []) : [(int) $entry];
                $displaced = array_merge($displaced, $named);
            }
            $action['supersedes'] = array_values(array_diff(array_unique(array_filter($displaced)), [$action['term']]));
        }
        unset($action);

        $preset_id = is_string($row['source_preset'] ?? null) ? $row['source_preset'] : '';
        $preset    = null;
        if ($preset_id !== '') {
            $preset = ($presets ?? self::presets())[$preset_id]
                ?? ['start_key' => '', 'end_key' => '', 'allday_key' => '', 'event_key' => '', 'value_type' => null];
        }

        $boundary = static function (string $side) use ($row, $preset): array {
            if ($preset) {
                return ['source' => 'meta', 'date' => '', 'time' => '', 'field' => $preset[$side . '_key'], 'field_key' => '', 'type' => $preset['value_type']];
            }
            $source = ($row[$side . '_source'] ?? '') ?: 'typed';
            $field  = $key = '';
            if ($source === 'acf') {
                [, $field, $key] = OptionRuleStorage::split_acf_field_value((string) ($row[$side . '_acf_field'] ?? ''));
            } elseif ($source === 'meta') {
                $field = trim((string) ($row[$side . '_meta'] ?? ''));
            }
            return [
                'source'    => $source,
                'date'      => $row[$side . '_date'] ?? '',
                'time'      => $row[$side . '_time'] ?? '',
                'field'     => $field,
                'field_key' => $key,
                'type'      => null,
            ];
        };

        return [
            'start'      => $boundary('start'),
            'end'        => $boundary('end'),
            'allday_key' => $preset ? $preset['allday_key'] : trim(is_string($row['allday_field'] ?? null) ? $row['allday_field'] : ''),
            'event_key'  => $preset ? $preset['event_key'] : '',
            'derive'     => ($row['missing_boundary'] ?? '') === 'derive',
            'fallback'   => ['amount' => $row['fallback_amount'] ?? '', 'unit' => $row['fallback_unit'] ?? ''],
            'actions'    => $actions,
        ];
    }

    /**
     * Where `$now` sits in a canonical rule's window, and what that means for
     * its phase term-space. Pure: no WordPress state, never memoized.
     *
     * The range is half-open `[start, end)`, so at a boundary instant the post
     * is already in the later phase. An action is active in its phase, and with
     * an interval only inside it (see `in_window()`). A term any active action
     * applies is wanted once, unless an active action supersedes it; the rest of
     * the space is removed. So `supersedes` never widens what the rule removes.
     *
     * A boundary is missing when its source is `none`, or it is read from a
     * field and the post's value is absent or unparseable: see `range()` for
     * what the missing-boundary policy makes of the other one.
     *
     * Null when there is no timeline, which leaves the post untouched: both
     * boundaries missing (undated), field values whose start does not come
     * before the end, or a malformed typed window, which makes the rule INERT
     * (FW-37). Typed boundaries are rule configuration, so an authoring slip
     * must not strip terms.
     *
     * @param array $rule   `canonical()` output.
     * @param array $values The post's field values by side, each
     *                      `{value: raw, type: 'date'|'datetime'|null}`; a null
     *                      type falls back to the boundary's declared type,
     *                      then the value's shape (see `field_span()`).
     *                      `allday` is the raw all-day flag: truthy makes every
     *                      boundary date-only (see `range()`); absent is false.
     * @return array{phase:string,wanted:int[],remove:int[]}|null
     */
    public static function evaluate(array $rule, \DateTimeInterface $now, \DateTimeZone $tz, array $values = []): ?array {
        $range = self::range($rule, $values, $tz);
        if (!$range) {
            return null;
        }
        [$start, $end] = $range;
        $phase = self::PHASES[$now < $start ? 0 : ($now < $end ? 1 : 2)];

        $space = $wanted = $displaced = [];
        foreach ($rule['actions'] as $action) {
            $space[$action['term']] = $action['term'];
            if ($action['phase'] === $phase && self::in_window($action['interval'], $start, $end, $now)) {
                $wanted[$action['term']] = $action['term'];
                $displaced = array_merge($displaced, $action['supersedes']);
            }
        }
        $wanted = array_diff($wanted, $displaced);

        return [
            'phase'  => $phase,
            'wanted' => array_values($wanted),
            'remove' => array_values(array_diff($space, $wanted)),
        ];
    }

    /**
     * Which sweep a rule sits in: `daily` when it can only flip at midnight (no
     * boundary can carry a time and no action has an offset), else `hourly`. A
     * field boundary can carry a time unless it is declared a date, so a plain
     * meta key is hourly: any one post may hold a time under it.
     *
     * @param array $rule `resolve_fields()` output.
     */
    public static function sweep_tier(array $rule): string {
        $timed = (bool) array_filter(array_column($rule['actions'], 'interval'));
        $lone = false;
        foreach (['start', 'end'] as $side) {
            $source = $rule[$side]['source'];
            if (in_array($source, self::FIELD_SOURCES, true)) {
                $timed = $timed || $rule[$side]['type'] !== 'date';
                $lone = true; // A post may lack this value.
            } elseif ($source === 'typed') {
                $timed = $timed || $rule[$side]['time'] !== '';
            } else {
                $lone = true;
            }
        }
        if ($timed) {
            return 'hourly';
        }
        // A lone date with a derived other end flips mid-day under a shorter unit.
        return $rule['derive'] && $lone && $rule['fallback']['unit'] !== 'days' ? 'hourly' : 'daily';
    }

    /**
     * The instants at which a rule's answer can change: each end of its window,
     * and each end shifted by each action's offset. With no post, a rule naming
     * an all-day key has the whole-day instants too, since the flag is per post.
     * Empty for an inert rule or an undated post.
     *
     * @param array      $rule   `canonical()` output.
     * @param array|null $values One post's `read_boundaries()`; null for the
     *                           typed boundaries alone.
     * @return int[] Unix timestamps.
     */
    public static function edges(array $rule, \DateTimeZone $tz, ?array $values = null): array {
        $edges = [];
        $variants = $values !== null ? [$values]
            : ($rule['allday_key'] !== '' ? [['allday' => false], ['allday' => true]] : [[]]);
        foreach ($variants as $variant) {
            $range = self::range($rule, $variant, $tz);
            if (!$range) {
                continue;
            }
            [$start, $end] = $range;
            $instants = $range;
            foreach (array_filter(array_column($rule['actions'], 'interval')) as $interval) {
                $instants[] = self::shift($interval['boundary'] === 'start' ? $start : $end, $interval['sign'], $interval);
            }
            foreach ($instants as $instant) {
                $edges[$instant->getTimestamp()] = $instant->getTimestamp();
            }
        }
        return array_values($edges);
    }

    /**
     * Whether two actions of one phase supersede each other's terms, so both
     * terms go while both are active.
     *
     * @param array $rule `canonical()` output.
     */
    public static function mutual_supersedes(array $rule): bool {
        foreach ($rule['actions'] as $a) {
            foreach ($rule['actions'] as $b) {
                if ($a['phase'] === $b['phase']
                    && in_array($b['term'], $a['supersedes'], true)
                    && in_array($a['term'], $b['supersedes'], true)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Whether `$now` is inside an action's interval, given it is already in the
     * action's phase. Half-open like the range: `[boundary - offset, boundary)`
     * or `[boundary, boundary + offset)`. The phase check holds the boundary
     * side, so an offset longer than the range never straddles a boundary.
     */
    private static function in_window(?array $interval, \DateTimeImmutable $start, \DateTimeImmutable $end, \DateTimeInterface $now): bool {
        if ($interval === null) {
            return true;
        }
        $edge = self::shift($interval['boundary'] === 'start' ? $start : $end, $interval['sign'], $interval);
        return $interval['sign'] < 0 ? $now >= $edge : $now < $edge;
    }

    /**
     * A canonical rule's window as `[start, end)` instants, or null.
     *
     * With one boundary missing, *derive* puts the other end a fallback
     * duration away from the present one. *Collapse* runs the present one
     * alone, over its own span: a date covers that day, and an instant gives an
     * empty range, so only before and after exist.
     *
     * A truthy all-day flag runs first: every boundary present becomes its
     * whole day, typed or read, whatever time it carried. So an all-day event
     * stored with a `00:00` end covers that last day.
     *
     * Null: both missing; an unknown source; a typed boundary that is not a real
     * date / `HH:MM`; two boundaries whose start does not come before the end;
     * or *derive* needing a fallback duration that is not a positive whole
     * number of a known unit.
     *
     * @return \DateTimeImmutable[]|null
     */
    private static function range(array $rule, array $values, \DateTimeZone $tz): ?array {
        $spans = [];
        foreach (['start', 'end'] as $side) {
            $source = $rule[$side]['source'];
            if (in_array($source, self::FIELD_SOURCES, true)) {
                $read = $values[$side] ?? [];
                $read['type'] ??= $rule[$side]['type'] ?? null;
                $span = self::field_span($read, $tz);
                if ($span) {
                    $spans[$side] = $span;
                }
            } elseif ($source !== 'none') {
                $spans[$side] = self::span($rule[$side], $tz);
                if (!$spans[$side]) {
                    return null;
                }
            }
        }
        if (!empty($values['allday'])) {
            foreach ($spans as &$span) {
                $day  = $span[0]->setTime(0, 0);
                $span = [$day, $day->modify('tomorrow')];
            }
            unset($span);
        }
        if (count($spans) === 2) {
            $range = [$spans['start'][0], $spans['end'][1]];
            return $range[0] < $range[1] ? $range : null;
        }
        if (!$spans) {
            return null;
        }
        $lone = reset($spans);
        if (!$rule['derive']) {
            return $lone;
        }
        $sign   = isset($spans['start']) ? 1 : -1;
        $anchor = $sign > 0 ? $lone[0] : $lone[1];
        $other  = self::shift($anchor, $sign, $rule['fallback']);
        if (!$other) {
            return null;
        }
        return $sign > 0 ? [$anchor, $other] : [$other, $anchor];
    }

    /**
     * What a typed boundary covers in `$tz`: with no time the whole day (its
     * first instant, then the next day's), with a time that one instant twice.
     * A range starts at a span's first value and ends at its last.
     *
     * @return \DateTimeImmutable[]|null
     */
    private static function span(array $boundary, \DateTimeZone $tz): ?array {
        ['source' => $source, 'date' => $date, 'time' => $time] = $boundary;
        // Exact shapes first: `parse_date()` falls back to looser formats.
        if ($source !== 'typed' || !is_string($date) || !is_string($time)
            || !preg_match('/^\d{4}-\d\d-\d\d$/D', $date) || !preg_match('/^(\d\d:\d\d)?$/D', $time)) {
            return null;
        }
        $instant = TokenEngine::parse_date($date . 'T' . ($time ?: '00:00'), $tz);
        if (!$instant) {
            return null;
        }
        return [$instant, $time === '' ? $instant->modify('tomorrow') : $instant];
    }

    /**
     * What a post's field value covers, as `span()` does for a typed one; null
     * when there is no usable value.
     *
     * Only a value `value_shape()` knows is read. The declared type then decides
     * date-only or instant, so a date-time at `00:00:00` is midnight; only an
     * undeclared value (a plain meta key) goes by its shape.
     *
     * @param array $read `{value, type}`, or empty when the post lacks the key.
     * @return \DateTimeImmutable[]|null
     */
    private static function field_span(array $read, \DateTimeZone $tz): ?array {
        $raw = $read['value'] ?? null;
        if (!is_string($raw) && !is_int($raw)) {
            return null;
        }
        $raw     = trim((string) $raw);
        $shape   = self::value_shape($raw);
        $instant = $shape ? TokenEngine::parse_date($raw, $tz) : null;
        if (!$instant) {
            return null;
        }
        if (($read['type'] ?? $shape) !== 'date') {
            return [$instant, $instant];
        }
        $day = $instant->setTime(0, 0);
        return [$day, $day->modify('tomorrow')];
    }

    /**
     * Whether a stored field value is a date, a date-time, or neither (null).
     *
     * An allowlist in front of `parse_date()`, whose looser fallbacks read "0",
     * "0000-00-00", "2026" or "today" as real dates and would retag a post that
     * has none. Dates: `Ymd`, `Y-m-d`, `d/m/Y`. Date-times: `Y-m-d` then a clock
     * time (optionally zoned), or a 9 to 10 digit Unix timestamp.
     */
    private static function value_shape(string $raw): ?string {
        if (preg_match('/^[1-9]\d{8,9}$/D', $raw)) {
            return 'datetime';
        }
        if (preg_match('/^(\d{4})(\d\d)(\d\d)$/D', $raw, $m)
            || preg_match('/^(\d{4})-(\d\d)-(\d\d)([ T]\d\d:\d\d(?::\d\d)?(?:Z|[+-]\d\d:?\d\d)?)?$/D', $raw, $m)) {
            [$year, $month, $day] = [$m[1], $m[2], $m[3]];
        } elseif (preg_match('#^(\d\d?)/(\d\d?)/(\d{4})$#D', $raw, $m)) {
            [$day, $month, $year] = [$m[1], $m[2], $m[3]];
        } else {
            return null;
        }
        if (!checkdate((int) $month, (int) $day, (int) $year)) {
            return null;
        }
        return isset($m[4]) ? 'datetime' : 'date';
    }

    /**
     * `$from` moved by a duration. Days are calendar days in site time (the
     * clock time holds across a daylight-saving change); minutes and hours are
     * fixed lengths.
     */
    private static function shift(\DateTimeImmutable $from, int $sign, array $duration): ?\DateTimeImmutable {
        $amount = self::amount($duration);
        if ($amount === null) {
            return null;
        }
        if ($duration['unit'] === 'days') {
            return $from->modify(sprintf('%+d days', $sign * $amount));
        }
        return $from->setTimestamp($from->getTimestamp() + $sign * $amount * ($duration['unit'] === 'hours' ? 3600 : 60));
    }

    /** A duration's amount: a positive whole number of a known unit, else null. */
    private static function amount(array $duration): ?int {
        // The cap keeps a typo from overflowing the seconds arithmetic in `shift()`.
        $amount = filter_var($duration['amount'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000000]]);
        return $amount === false || !in_array($duration['unit'], self::UNITS, true) ? null : $amount;
    }

    /**
     * Check if post matches the filter criteria for a rule
     */
    private function post_matches_filter($post_id, $rule) {
        // Storage projects filter_terms to int[] and filter_taxonomies to a
        // slug list, so an all-unchecked map already reads as "no filter".
        $filter_terms      = $rule['filter_terms'] ?? [];
        $filter_taxonomies = $rule['filter_taxonomies'] ?? [];

        // No filter → match all posts.
        if (empty($filter_terms) && empty($filter_taxonomies)) {
            return true;
        }

        // Check filter terms (if specified).
        if (!empty($filter_terms)) {
            foreach ($filter_terms as $filter_term_id) {
                $filter_term = get_term($filter_term_id);
                if ($filter_term && !is_wp_error($filter_term)) {
                    if ($this->post_has_terms($post_id, $filter_term->taxonomy, array($filter_term->term_id))) {
                        return true;
                    }
                }
            }
            return false;
        }

        // Check filter taxonomies (if specified).
        if (!empty($filter_taxonomies)) {
            foreach ($filter_taxonomies as $taxonomy) {
                if ($this->post_has_terms($post_id, $taxonomy)) {
                    return true;
                }
            }
            return false;
        }

        return true;
    }
}
