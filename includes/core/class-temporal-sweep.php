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
 * closings alike. A rule with a crossed edge names every post in its gate.
 * `TaxonomyManager` attaches `run()` to the two hooks.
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
     * One tier's run. The last run is stored afterwards, so a run that dies is
     * repeated over a longer window.
     *
     * shortcut: no per-run cap, a large gate set can outlast cron's time limit;
     * FW-3 ticket 09 adds the cap and cursor.
     */
    public static function run(string $tier, TermsFromDateWindowHandler $handler): void {
        $terms = TermDispatcher::instance();
        if ($terms === null) {
            return;
        }
        $now   = time();
        $since = (int) get_option(self::LAST_RUN . $tier) ?: $now - self::PERIODS[$tier];

        $post_ids = [];
        foreach (StorageFactory::get_instance()->get_rules('terms_from_date_window', ['enabled' => true]) as $rule) {
            $canonical = TermsFromDateWindowHandler::canonical($rule);
            if (TermsFromDateWindowHandler::sweep_tier($canonical) !== $tier
                || !array_filter(TermsFromDateWindowHandler::edges($canonical, wp_timezone()), static fn(int $edge): bool => $edge > $since && $edge <= $now)) {
                continue;
            }
            // An ungated rule runs on a save in any status, so the sweep does
            // not narrow to the bulk default. Post types follow bulk apply:
            // with none listed, public ones only.
            $statuses = empty($rule['post_status'])
                ? array_values(array_diff(get_post_stati(), ['trash', 'auto-draft']))
                : RuleChoice::reach_statuses($rule);
            foreach (ExistingPostsApplier::reach([$rule], $statuses, 0, 0) as $post_id) {
                if ($handler->in_gate($post_id, $rule)) {
                    $post_ids[$post_id] = $post_id;
                }
            }
        }

        foreach ($post_ids as $post_id) {
            $terms->drain_post($post_id);
        }
        $terms->drain();

        update_option(self::LAST_RUN . $tier, $now, false);
    }
}
