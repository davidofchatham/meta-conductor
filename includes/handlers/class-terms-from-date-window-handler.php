<?php
/**
 * The temporal rule (stored type `terms_from_date_window`): a window typed on
 * the rule, and the terms a post holds before, during and after it.
 *
 * @since 0.1.0
 */

namespace BWS\MetaConductor\Handlers;

use BWS\MetaConductor\Tokens\TokenEngine;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

class TermsFromDateWindowHandler extends UnifiedHandlerBase {

    /** The phases, in time order. Each is also the slot of a whole-phase action. */
    public const PHASES = ['before', 'during', 'after'];

    /** Fallback duration units. */
    public const UNITS = ['minutes', 'hours', 'days'];

    /**
     * Pure applier: no hooks (#61). `TermDispatcher` owns the trigger union, so
     * registering one here would run this handler's rules twice — once out of
     * authored order, once in it. No cron sweep names posts for this type: a
     * post changes phase when a save, an ACF write or a bulk run reaches it.
     */
    protected function init_hooks() {}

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
     * it holds. An inert rule (see `evaluate()`) touches no post.
     *
     * Idempotent: a second run computes the end state the post already has. One
     * write per taxonomy, so no half-reconciled term set is ever observable.
     * Returns whether anything was written, so the bulk count is honest (#31).
     */
    public function apply_to_post(int $post_id, array $rule): bool {
        if (!$this->should_process_post($post_id, $rule) || !$this->post_matches_filter($post_id, $rule)) {
            return false;
        }
        $timeline = self::evaluate(self::canonical($rule), current_datetime(), wp_timezone());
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
     * Read adapter: a stored row as the canonical rule `evaluate()` takes.
     *
     * An absent boundary source is `typed`, an absent missing-boundary policy
     * is collapse. Each action's `slot` becomes `{phase, interval}`; a null
     * interval is the whole phase. An action with no term, or a slot not known
     * here, is dropped: Wireframe applies no `required` check to nested rows,
     * so unfinished ones are stored.
     *
     * @return array{start:array{source:mixed,date:mixed,time:mixed},end:array{source:mixed,date:mixed,time:mixed},derive:bool,fallback:array{amount:mixed,unit:mixed},actions:array<int,array{phase:string,interval:null,term:int}>}
     */
    public static function canonical(array $row): array {
        $actions = [];
        foreach ((array) ($row['actions'] ?? []) as $action) {
            $slot = $action['slot'] ?? '';
            // The term select stores [N].
            $term = $action['term'] ?? 0;
            $term = (int) (is_array($term) ? (reset($term) ?: 0) : $term);
            if ($term > 0 && in_array($slot, self::PHASES, true)) {
                $actions[] = ['phase' => $slot, 'interval' => null, 'term' => $term];
            }
        }

        $boundary = static fn(string $side): array => [
            'source' => ($row[$side . '_source'] ?? '') ?: 'typed',
            'date'   => $row[$side . '_date'] ?? '',
            'time'   => $row[$side . '_time'] ?? '',
        ];

        return [
            'start'    => $boundary('start'),
            'end'      => $boundary('end'),
            'derive'   => ($row['missing_boundary'] ?? '') === 'derive',
            'fallback' => ['amount' => $row['fallback_amount'] ?? '', 'unit' => $row['fallback_unit'] ?? ''],
            'actions'  => $actions,
        ];
    }

    /**
     * Where `$now` sits in a canonical rule's window, and what that means for
     * its phase term-space. Pure: no WordPress state, never memoized.
     *
     * The range is half-open `[start, end)`, so at a boundary instant the post
     * is already in the later phase. A term any active action applies is wanted
     * once; the rest of the space is removed.
     *
     * A boundary whose source is `none` is missing: see `range()` for what the
     * missing-boundary policy makes of the other one.
     *
     * Null when there is no timeline, which leaves every post untouched: both
     * boundaries missing, or a malformed window, which makes the rule INERT
     * (FW-37). The boundaries are rule configuration, so an authoring slip must
     * not strip terms.
     *
     * @param array $rule `canonical()` output.
     * @return array{phase:string,wanted:int[],remove:int[]}|null
     */
    public static function evaluate(array $rule, \DateTimeInterface $now, \DateTimeZone $tz): ?array {
        $range = self::range($rule, $tz);
        if (!$range) {
            return null;
        }
        [$start, $end] = $range;
        $phase = self::PHASES[$now < $start ? 0 : ($now < $end ? 1 : 2)];

        $space = $wanted = [];
        foreach ($rule['actions'] as $action) {
            $space[$action['term']] = $action['term'];
            if ($action['phase'] === $phase) {
                $wanted[$action['term']] = $action['term'];
            }
        }

        return [
            'phase'  => $phase,
            'wanted' => array_values($wanted),
            'remove' => array_values(array_diff($space, $wanted)),
        ];
    }

    /**
     * A canonical rule's window as `[start, end)` instants, or null.
     *
     * With one boundary missing, *derive* puts the other end a fallback
     * duration away from the present one. *Collapse* runs the present one
     * alone, over its own span: a date covers that day, and an instant gives an
     * empty range, so only before and after exist.
     *
     * Null: both missing; a present boundary that is not typed, or not a real
     * date / `HH:MM`; two boundaries whose start does not come before the end;
     * or *derive* needing a fallback duration that is not a positive whole
     * number of a known unit.
     *
     * @return \DateTimeImmutable[]|null
     */
    private static function range(array $rule, \DateTimeZone $tz): ?array {
        $spans = [];
        foreach (['start', 'end'] as $side) {
            if ($rule[$side]['source'] !== 'none') {
                $spans[$side] = self::span($rule[$side], $tz);
                if (!$spans[$side]) {
                    return null;
                }
            }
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
     * `$from` moved by a duration. Days are calendar days in site time (the
     * clock time holds across a daylight-saving change); minutes and hours are
     * fixed lengths.
     */
    private static function shift(\DateTimeImmutable $from, int $sign, array $duration): ?\DateTimeImmutable {
        // The cap keeps a typo from overflowing the seconds arithmetic below.
        $amount = filter_var($duration['amount'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000000]]);
        if ($amount === false || !in_array($duration['unit'], self::UNITS, true)) {
            return null;
        }
        if ($duration['unit'] === 'days') {
            return $from->modify(sprintf('%+d days', $sign * $amount));
        }
        return $from->setTimestamp($from->getTimestamp() + $sign * $amount * ($duration['unit'] === 'hours' ? 3600 : 60));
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
