<?php
/**
 * The temporal rule's cron sweep: posts change phase without being saved.
 *
 * @since 0.13.0
 */

namespace BWS\MetaConductor\Core;

use BWS\MetaConductor\Handlers\TermsFromDateWindowHandler;
use BWS\MetaConductor\Storage\StorageFactory;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * A PROVOCATION, NOT A PASS (architecture.md invariant 17): it picks posts and
 * names them to the term dispatcher, `drain_post()` and then `drain()` for
 * each, so the post's fan-out counts against the time box (#99). It never
 * calls an applier or a write primitive; H13 holds it to that.
 *
 * Each run looks for rule edges crossed in `(last run, now]`, openings and
 * closings alike. A rule with typed boundaries and a crossed edge names every
 * post in its gate; a rule with a field boundary names the posts whose own
 * edges crossed. `TaxonomyManager` attaches `run()` to each tier's two hooks.
 *
 * A run passes at most `CAP_FILTER` posts (200), reads at most ten times that
 * many looking for them, and stops after the bulk apply's time box. The rest
 * are left to a follow-up run a minute later, which repeats the same window
 * past the last post ID read.
 */
final class TemporalSweep {

    /** The cron hook of each tier. The tier name is also its WP recurrence. */
    public const HOOKS = [
        'hourly' => 'meta_conductor_temporal_sweep_hourly',
        'daily'  => 'meta_conductor_temporal_sweep_daily',
    ];

    /** Suffix of a tier's follow-up hook; `schedule()` re-times the tier's own. */
    public const MORE = '_more';

    /** Seconds each tier looks back on a run with no stored last run. */
    private const PERIODS = ['hourly' => 3600, 'daily' => 86400];

    /** Option holding a tier's last run (Unix timestamp), by tier suffix. */
    public const LAST_RUN = 'bws_mc_temporal_last_run_';

    /** Option holding an unfinished window `{since, until, after}`, by tier suffix. */
    public const CURSOR = 'bws_mc_temporal_cursor_';

    /** The filter on the number of posts one run passes. */
    public const CAP_FILTER = 'meta_conductor_temporal_sweep_cap';

    private const CAP = 200;

    /** Posts a run may read for each post it may pass, so a scan ends too. */
    private const READS_PER_PASS = 10;

    /**
     * Schedule whichever hook is missing. The daily one runs at 00:05 site
     * time, just after date-only rules flip. WP repeats it every 86400 seconds,
     * so a daylight-saving or timezone change moves it off that time; a pending
     * event that is not at the next 00:05 is rescheduled. An overdue one is
     * left to run.
     */
    public static function schedule(): void {
        $at   = self::next_daily(current_datetime());
        $next = wp_next_scheduled(self::HOOKS['daily']);
        if (!$next || ($next > time() && $next !== $at)) {
            wp_clear_scheduled_hook(self::HOOKS['daily']);
            wp_schedule_event($at, 'daily', self::HOOKS['daily']);
        }
        if (!wp_next_scheduled(self::HOOKS['hourly'])) {
            wp_schedule_event(time(), 'hourly', self::HOOKS['hourly']);
        }
    }

    /** The first 00:05 after `$now`, in `$now`'s timezone. */
    public static function next_daily(\DateTimeImmutable $now): int {
        $at = $now->setTime(0, 5);
        return ($at > $now ? $at : $now->modify('tomorrow')->setTime(0, 5))->getTimestamp();
    }

    public static function unschedule(): void {
        foreach (self::HOOKS as $hook) {
            wp_clear_scheduled_hook($hook);
            wp_clear_scheduled_hook($hook . self::MORE);
        }
    }

    /**
     * One tier's run. The last run is stored only once its window is finished,
     * so a run that dies is repeated.
     */
    public static function run(string $tier, TermsFromDateWindowHandler $handler): void {
        $terms = TermDispatcher::instance();
        if ($terms === null) {
            return;
        }
        $cursor = get_option(self::CURSOR . $tier);
        if (is_array($cursor)) {
            ['since' => $since, 'until' => $until, 'after' => $after] = $cursor;
        } else {
            $until = time();
            $since = (int) get_option(self::LAST_RUN . $tier) ?: $until - self::PERIODS[$tier];
            $after = 0;
        }
        $cap = max(1, (int) apply_filters(self::CAP_FILTER, self::CAP));

        $due = $post_ids = [];
        foreach (StorageFactory::get_instance()->get_rules('terms_from_date_window', ['enabled' => true]) as $rule) {
            $canonical = TermsFromDateWindowHandler::resolve_fields(TermsFromDateWindowHandler::canonical($rule));
            if ($canonical === null || TermsFromDateWindowHandler::sweep_tier($canonical) !== $tier) {
                continue;
            }
            $ids = self::candidates($rule, $canonical, $since, $until, $after);
            if ($ids) {
                $due[] = [$rule, $canonical, array_flip($ids)];
                $post_ids += array_combine($ids, $ids);
            }
        }
        sort($post_ids);

        // The same box as a bulk apply: a run PHP kills stores nothing, so it
        // has to stop on its own.
        $deadline = microtime(true) + (float) apply_filters('meta_conductor_apply_time_box', ExistingPostsApplier::TIME_BOX);
        $passed = $read = 0;
        $last   = $after;
        $left   = false;
        foreach ($post_ids as $post_id) {
            // Never before the first: a run always moves the window on.
            if ($read === $cap * self::READS_PER_PASS || ($read && microtime(true) >= $deadline)) {
                $left = true;
                break;
            }
            foreach ($due as [$rule, $canonical, $ids]) {
                if (isset($ids[$post_id]) && self::has_edge($post_id, $rule, $canonical, $since, $until, $handler)) {
                    if ($passed === $cap) {
                        $left = true;
                        break 2;
                    }
                    $terms->drain_post($post_id);
                    // Its fan-out too, inside the time box (#99).
                    // shortcut: one tree whose fan-out alone outlasts PHP's
                    // time limit still stalls the run; bound the drain itself
                    // (FW-82) once a real site has such a tree.
                    $terms->drain();
                    $passed++;
                    break;
                }
            }
            $read++;
            $last = $post_id;
        }
        // Safety net: each post drained its own fan-out above.
        $terms->drain();

        if ($left) {
            update_option(self::CURSOR . $tier, ['since' => $since, 'until' => $until, 'after' => $last], false);
            wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::HOOKS[$tier] . self::MORE);
            return;
        }
        delete_option(self::CURSOR . $tier);
        update_option(self::LAST_RUN . $tier, $until, false);
    }

    /**
     * The posts past `$after` that a rule may have an edge for in
     * `($since, $until]`; `has_edge()` decides each one.
     *
     * @param array $rule      The stored rule.
     * @param array $canonical Its `resolve_fields()` form.
     * @return int[]
     */
    private static function candidates(array $rule, array $canonical, int $since, int $until, int $after): array {
        $keys = TermsFromDateWindowHandler::field_keys($canonical);
        if (!$keys && !self::in_window(TermsFromDateWindowHandler::edges($canonical, wp_timezone()), $since, $until)) {
            return [];
        }
        // An ungated rule runs on a save in any status, so the sweep does not
        // narrow to the bulk default. Post types follow bulk apply: with none
        // listed, public ones only.
        $statuses = empty($rule['post_status'])
            ? array_values(array_diff(get_post_stati(), ['trash', 'auto-draft']))
            : RuleChoice::reach_statuses($rule);
        $post_ids = ExistingPostsApplier::reach([$rule], $statuses, $after, 0);

        // A typed side's edges are no post's value, so such a rule is scanned.
        $typed = in_array('typed', [$canonical['start']['source'], $canonical['end']['source']], true);
        if ($keys && !$typed && $post_ids) {
            $post_ids = array_values(array_intersect($post_ids, self::near($canonical, $keys, $since, $until)));
        }
        return $post_ids;
    }

    /**
     * Whether the rule considers the post and, for a field boundary, whether one
     * of the post's own edges is in the window. A typed rule's edges were
     * checked once, in `candidates()`.
     */
    private static function has_edge(int $post_id, array $rule, array $canonical, int $since, int $until, TermsFromDateWindowHandler $handler): bool {
        if (!$handler->in_gate($post_id, $rule)) {
            return false;
        }
        if (!TermsFromDateWindowHandler::field_keys($canonical)) {
            return true;
        }
        $values = $handler->read_boundaries($post_id, $canonical);
        return $values !== null && self::in_window(TermsFromDateWindowHandler::edges($canonical, wp_timezone(), $values), $since, $until);
    }

    private static function in_window(array $edges, int $since, int $until): bool {
        return (bool) array_filter($edges, static fn(int $edge): bool => $edge > $since && $edge <= $until);
    }

    /**
     * Post IDs holding a boundary value that could put an edge in the window: one
     * range per shift an edge can have from its value (an offset, the derived
     * other end, both), each padded by two days to cover whole days, daylight
     * saving and all-day posts. SQL ranges only `Ymd` and `Y-m-d`, the latter
     * with an optional clock time after a space or `T`; any other value (a
     * timestamp, `d/m/Y`, a zoned time) is kept, and `has_edge()` parses it.
     * An empty value is not: it puts no edge anywhere.
     *
     * @return int[]
     */
    private static function near(array $canonical, array $keys, int $since, int $until): array {
        $seconds = static fn(array $duration): int => (int) $duration['amount']
            * (['minutes' => MINUTE_IN_SECONDS, 'hours' => HOUR_IN_SECONDS, 'days' => DAY_IN_SECONDS][$duration['unit']] ?? 0);

        $bases = [0];
        if ($canonical['derive']) {
            $fallback = $seconds($canonical['fallback']);
            array_push($bases, $fallback, -$fallback);
        }
        $shifts = $bases;
        foreach (array_filter(array_column($canonical['actions'], 'interval')) as $interval) {
            foreach ($bases as $base) {
                $shifts[] = $base + $interval['sign'] * $seconds($interval);
            }
        }

        global $wpdb;
        $ranges = [];
        $args   = $keys;
        foreach (array_unique($shifts) as $shift) {
            $ranges[] = 'CAST(meta_value AS DATETIME) BETWEEN %s AND %s';
            $args[]   = wp_date('Y-m-d H:i:s', $since - $shift - 2 * DAY_IN_SECONDS);
            $args[]   = wp_date('Y-m-d H:i:s', $until - $shift + 2 * DAY_IN_SECONDS);
        }
        $sql = sprintf(
            "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN (%s) AND ((meta_value <> '' AND meta_value NOT REGEXP '^([0-9]{8}|[0-9]{4}-[0-9]{2}-[0-9]{2}([ T][0-9]{2}:[0-9]{2}(:[0-9]{2})?)?)$') OR %s)",
            implode(',', array_fill(0, count($keys), '%s')),
            implode(' OR ', $ranges)
        );

        return array_map('intval', $wpdb->get_col($wpdb->prepare($sql, $args)));
    }
}
