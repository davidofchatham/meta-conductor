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
 * names them to the term dispatcher, `drain_post()` for each and then one
 * `drain()`. It never calls an applier or a write primitive; H13 holds it to
 * that.
 *
 * Each run looks for rule edges crossed in `(last run, now]`, openings and
 * closings alike. A rule with typed boundaries and a crossed edge names every
 * post in its gate; a rule with a field boundary names the posts whose own
 * edges crossed. `TaxonomyManager` attaches `run()` to the two hooks and
 * `forget_formats()` to the settings save.
 *
 * A run passes at most `CAP_FILTER` posts (200) and reads at most ten times
 * that many looking for them. The rest are left to the tier's next run, which
 * repeats the same window past the last post ID read.
 */
final class TemporalSweep {

    /** The cron hook of each tier. The tier name is also its WP recurrence. */
    public const HOOKS = [
        'hourly' => 'meta_conductor_temporal_sweep_hourly',
        'daily'  => 'meta_conductor_temporal_sweep_daily',
    ];

    /** Seconds each tier looks back on a run with no stored last run. */
    private const PERIODS = ['hourly' => 3600, 'daily' => 86400];

    /** Option holding a tier's last run (Unix timestamp), by tier suffix. */
    public const LAST_RUN = 'bws_mc_temporal_last_run_';

    /** Option holding an unfinished window `{since, until, after}`, by tier suffix. */
    public const CURSOR = 'bws_mc_temporal_cursor_';

    /** Option caching each rule's probed boundary format, by a hash of the rule. */
    public const FORMATS = 'bws_mc_temporal_formats';

    /** The probed formats MySQL casts to `DATETIME`, so SQL can range them. */
    public const CASTABLE = ['datetime', 'date'];

    /** The filter on the number of posts one run passes. */
    public const CAP_FILTER = 'meta_conductor_temporal_sweep_cap';

    private const CAP = 200;

    /** Posts a run may read for each post it may pass, so a scan ends too. */
    private const READS_PER_PASS = 10;

    /** Posts the format probe reads. */
    private const SAMPLE = 5;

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
        array_map('wp_clear_scheduled_hook', array_values(self::HOOKS));
    }

    /**
     * The shape of a field boundary's stored values: `datetime`, `datetime_t`,
     * `date`, `ymd`, `timestamp`, `opaque`, or `mixed` for more than one. Empty
     * values are skipped; null when nothing is left.
     */
    public static function boundary_format(array $values): ?string {
        $ladder = [
            'datetime'   => '/^\d{4}-\d\d-\d\d \d\d:\d\d(:\d\d)?$/D',
            'datetime_t' => '/^\d{4}-\d\d-\d\dT\d\d:\d\d(:\d\d)?$/D',
            'date'       => '/^\d{4}-\d\d-\d\d$/D',
            'ymd'        => '/^\d{8}$/D',
            'timestamp'  => '/^\d+$/D',
        ];
        $found = [];
        foreach ($values as $value) {
            $value = is_string($value) || is_int($value) ? trim((string) $value) : '';
            if ($value === '') {
                continue;
            }
            $format = 'opaque';
            foreach ($ladder as $name => $pattern) {
                if (preg_match($pattern, $value)) {
                    $format = $name;
                    break;
                }
            }
            $found[$format] = $format;
        }
        return count($found) > 1 ? 'mixed' : (reset($found) ?: null);
    }

    /** Drop the probed formats; a settings save re-probes. Passes the value through. */
    public static function forget_formats($value) {
        delete_option(self::FORMATS);
        return $value;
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
            $ids = self::candidates($rule, $canonical, $since, $until, $after, $handler);
            if ($ids) {
                $due[] = [$rule, $canonical, array_flip($ids)];
                $post_ids += array_combine($ids, $ids);
            }
        }
        sort($post_ids);

        $batch = [];
        $read  = 0;
        $last  = $after;
        $left  = false;
        foreach ($post_ids as $post_id) {
            if ($read === $cap * self::READS_PER_PASS) {
                $left = true;
                break;
            }
            foreach ($due as [$rule, $canonical, $ids]) {
                if (isset($ids[$post_id]) && self::has_edge($post_id, $rule, $canonical, $since, $until, $handler)) {
                    if (count($batch) === $cap) {
                        $left = true;
                        break 2;
                    }
                    $batch[] = $post_id;
                    break;
                }
            }
            $read++;
            $last = $post_id;
        }

        foreach ($batch as $post_id) {
            $terms->drain_post($post_id);
        }
        $terms->drain();

        if ($left) {
            update_option(self::CURSOR . $tier, ['since' => $since, 'until' => $until, 'after' => $last], false);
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
    private static function candidates(array $rule, array $canonical, int $since, int $until, int $after, TermsFromDateWindowHandler $handler): array {
        $keys = self::field_keys($canonical);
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
        if ($keys && !$typed && $post_ids
            && in_array(self::format($rule, $canonical, $keys, $statuses, $handler), self::CASTABLE, true)) {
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
        if (!self::field_keys($canonical)) {
            return true;
        }
        $values = $handler->read_boundaries($post_id, $canonical);
        return $values !== null && self::in_window(TermsFromDateWindowHandler::edges($canonical, wp_timezone(), $values), $since, $until);
    }

    private static function in_window(array $edges, int $since, int $until): bool {
        return (bool) array_filter($edges, static fn(int $edge): bool => $edge > $since && $edge <= $until);
    }

    /** The meta keys a resolved rule reads its boundaries from. */
    private static function field_keys(array $canonical): array {
        $keys = [];
        foreach (['start', 'end'] as $side) {
            if (in_array($canonical[$side]['source'], TermsFromDateWindowHandler::FIELD_SOURCES, true)) {
                $keys[$canonical[$side]['field']] = $canonical[$side]['field'];
            }
        }
        return array_values($keys);
    }

    /**
     * A rule's boundary format, probed from its first few gate posts and cached
     * until the settings are saved. Null (not cached) while no gate post holds a
     * value.
     */
    private static function format(array $rule, array $canonical, array $keys, array $statuses, TermsFromDateWindowHandler $handler): ?string {
        $cache = (array) get_option(self::FORMATS, []);
        $hash  = md5(serialize($rule));
        if (isset($cache[$hash])) {
            return $cache[$hash];
        }
        $values  = [];
        $sampled = 0;
        foreach (ExistingPostsApplier::reach([$rule], $statuses, 0, 0) as $post_id) {
            $read = $handler->in_gate($post_id, $rule) ? $handler->read_boundaries($post_id, $canonical) : null;
            $own  = array_filter([$read['start']['value'] ?? null, $read['end']['value'] ?? null]);
            if (!$own) {
                continue;
            }
            $values = array_merge($values, $own);
            if (++$sampled === self::SAMPLE) {
                break;
            }
        }
        $format = self::boundary_format($values);
        if ($format !== null) {
            $cache[$hash] = $format;
            update_option(self::FORMATS, $cache, false);
        }
        return $format;
    }

    /**
     * Post IDs holding a boundary value that could put an edge in the window: one
     * range per shift an edge can have from its value (an offset, the derived
     * other end, both), each padded by two days to cover whole days, daylight
     * saving and all-day posts. A value not starting `Y-m-d` is kept whatever
     * it is: the probe samples a few posts, and SQL cannot range such a value.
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
            "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN (%s) AND (meta_value NOT REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}' OR %s)",
            implode(',', array_fill(0, count($keys), '%s')),
            implode(' OR ', $ranges)
        );

        return array_map('intval', $wpdb->get_col($wpdb->prepare($sql, $args)));
    }
}
