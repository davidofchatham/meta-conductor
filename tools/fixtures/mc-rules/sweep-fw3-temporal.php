<?php
/**
 * mc-rules — FW-3 behavior sweep: the temporal rule.
 *
 *   phases   A save before, during and after the window leaves exactly that
 *            phase's term. A hand-added other phase term is removed, a term
 *            the rule does not name stays, and a post outside the filter is
 *            left alone.
 *   times    Boundaries with a time switch at that time on today's date.
 *   lone     A rule with only a start date, alone and with a derived end.
 *   offsets  *Starting soon* inside its window displaces *Upcoming* and not a
 *            term applied before and during (East); outside it, the reverse.
 *   mutual   Two actions superseding each other remove both terms and raise
 *            the rule notice.
 *   fields   A start read from an ACF date picker: each post tags by its own
 *            date; a post without the field, or with it empty, is untouched.
 *   piecal   The Pie Calendar preset on the seeded meta: a timed event and an
 *            all-day event tag by their dates; a post whose event flag is off,
 *            or that has no Pie Calendar meta, is untouched. An all-day event
 *            ending today is On now all day; the same dates without the flag
 *            end at today's midnight.
 *   apply    The Apply page's batch reconciles existing posts the same way.
 *   cron-*   The type's own sweep, with no save: an hourly rule's window opening
 *            and closing is picked up, a daily rule's too, a run whose window
 *            crosses no edge does nothing, and a post outside the filter is left
 *            alone. Both hooks are scheduled; the old shared one has no
 *            listener.
 *   cron-acf     Two ACF date-time fields: a window that
 *            opened is picked up with no save, a post with no edge since the
 *            last run is left alone.
 *   cron-piecal  The Pie Calendar preset, the same; SQL narrows its T-separated
 *                values.
 *   cron-cap     With the cap at 1, each run passes one post and the next run
 *            continues from the cursor, with a follow-up run scheduled. A spent
 *                time box stops a run after one post.
 *
 * Terms stand in for the phases: Featured = Upcoming, Inland = On now,
 * Archived = Past, West = Starting soon, East = Current. The filter is
 * holding Coastal. Windows are placed relative to the real now, in site time. Subjects: item-solo-a, item-solo-b.
 *
 * Usage (one step per eval — rules are read through a request-lifetime memo):
 *   wp eval-file .../sweep-fw3-temporal.php phases
 *   wp eval-file .../sweep-fw3-temporal.php times
 *   wp eval-file .../sweep-fw3-temporal.php lone
 *   wp eval-file .../sweep-fw3-temporal.php offsets
 *   wp eval-file .../sweep-fw3-temporal.php mutual
 *   wp eval-file .../sweep-fw3-temporal.php fields
 *   wp eval-file .../sweep-fw3-temporal.php piecal
 *   wp eval-file .../sweep-fw3-temporal.php apply
 *   wp eval-file .../sweep-fw3-temporal.php cron-open
 *   wp eval-file .../sweep-fw3-temporal.php cron-close
 *   wp eval-file .../sweep-fw3-temporal.php cron-daily
 *   wp eval-file .../sweep-fw3-temporal.php cron-pending
 *   wp eval-file .../sweep-fw3-temporal.php cron-acf
 *   wp eval-file .../sweep-fw3-temporal.php cron-piecal
 *   wp eval-file .../sweep-fw3-temporal.php cron-cap
 *   wp eval-file .../sweep-fw3-temporal.php restore
 *
 * @package Meta_Conductor
 */

require_once __DIR__ . '/sweep-lib.php';

use BWS\MetaConductor\Core\ExistingPostsApplier;
use BWS\MetaConductor\Core\RuleChoice;
use BWS\MetaConductor\Core\TemporalSweep;
use BWS\MetaConductor\Core\TermDispatcher;
use BWS\MetaConductor\Handlers\TermsFromDateWindowHandler as Handler;
use BWS\MetaConductor\RuleTypes\TermsFromDateWindowRules;
use BWS\MetaConductor\Storage\OptionRuleStorage;
use BWS\MetaConductor\Storage\StorageFactory;

$step = $args[0] ?? 'phases';

/** The live dispatcher, or bail loudly. */
function mc3_dispatcher() {
	$d = TermDispatcher::instance();
	if ( ! $d ) {
		WP_CLI::error( 'No registered TermDispatcher — the plugin did not boot one.' );
	}
	return $d;
}

function mc3_author( array $rows ) {
	return mc_write_ordered_rules( $rows, OptionRuleStorage::KIND_TERM );
}

/** Term slugs of a post's mc_topic terms, sorted. */
function mc3_slugs( $post_id ) {
	$terms = wp_get_object_terms( (int) $post_id, 'mc_topic' );
	if ( is_wp_error( $terms ) ) {
		return array();
	}
	$slugs = wp_list_pluck( $terms, 'slug' );
	sort( $slugs );
	return $slugs;
}

/** Put a subject in a known state with NO rule live. */
function mc3_stage( $post_id, array $topic_slugs ) {
	mc3_author( array() );
	mc3_dispatcher()->drain();
	mc_reset_subject( $post_id );
	wp_set_object_terms( $post_id, array_map( 'mc_tid', $topic_slugs ), 'mc_topic' );
	mc3_dispatcher()->drain();
}

/** An editor's save. The save path's own drain runs the pass. */
function mc3_save( $post_id ) {
	wp_update_post( array( 'ID' => $post_id ) );
}

/** A typed window from two site-time offsets, dates only unless $timed. */
function mc3_rule( $from, $to, $timed = false ) {
	$now   = current_datetime();
	$start = $now->modify( $from );
	$end   = $now->modify( $to );
	$act   = static function ( $slot, $slug ) {
		return array( 'slot' => $slot, 'term' => array( mc_tid( $slug ) ) );
	};
	return array(
		'type'         => 'terms_from_date_window',
		'enabled'      => true,
		'post_types'   => array( 'mc_item' ),
		'filter_terms' => array( mc_tid( 'topic-coastal' ) ),
		'start_date'   => $start->format( 'Y-m-d' ),
		'start_time'   => $timed ? $start->format( 'H:i' ) : '',
		'end_date'     => $end->format( 'Y-m-d' ),
		'end_time'     => $timed ? $end->format( 'H:i' ) : '',
		'actions'      => array(
			$act( 'before', 'topic-featured' ),
			$act( 'during', 'topic-inland' ),
			$act( 'after', 'topic-archived' ),
		),
	);
}

/** The posts SQL keeps as candidates for a rule's last hour. */
function mc3_near( array $rule ) {
	$canonical = Handler::resolve_fields( Handler::canonical( $rule ) );
	$near      = new ReflectionMethod( TemporalSweep::class, 'near' );
	$near->setAccessible( true );
	return $near->invoke( null, $canonical, Handler::field_keys( $canonical ), time() - 3600, time() );
}

/** Fire a tier's cron hook as if it last ran $ago seconds back. */
function mc3_cron( $tier, $ago ) {
	update_option( TemporalSweep::LAST_RUN . $tier, time() - $ago, false );
	do_action( TemporalSweep::HOOKS[ $tier ] );
}

/**
 * a (inside the filter) and b (outside it) holding $slug, a rule live, and no
 * save since. No format rules: the sweep's pass would rename posts it reaches.
 */
function mc3_cron_stage( array $rule, $slug ) {
	mc_write_ordered_rules( array(), OptionRuleStorage::KIND_FORMAT );
	$a = mc_pid( 'item-solo-a' );
	$b = mc_pid( 'item-solo-b' );
	mc3_stage( $b, array( $slug ) );
	mc3_stage( $a, array( 'topic-coastal', $slug ) );
	mc3_author( array( $rule ) );
	return array( $a, $b );
}

/** The item-piecal-* subjects' Pie Calendar meta back to the manifest's values. */
function mc3_piecal_reset() {
	foreach ( mc_sweep_manifest()['post_fields'] as $slug => $fields ) {
		if ( 0 !== strpos( $slug, 'item-piecal-' ) ) {
			continue;
		}
		foreach ( $fields as $key => $value ) {
			update_post_meta( mc_pid( $slug ), $key, $value );
		}
	}
}

/**
 * Subjects holding $slug with NO rule live, then `$meta` written per subject and
 * $rule authored: no save sees the rule, so only a sweep can retag.
 */
function mc3_field_stage( array $rule, array $meta, $slug ) {
	mc_write_ordered_rules( array(), OptionRuleStorage::KIND_FORMAT );
	foreach ( array_keys( $meta ) as $id ) {
		mc3_stage( $id, array( 'topic-coastal', $slug ) );
	}
	mc3_author( array() );
	foreach ( $meta as $id => $fields ) {
		foreach ( $fields as $key => $value ) {
			update_post_meta( $id, $key, $value );
		}
	}
	mc3_dispatcher()->drain();
	delete_option( TemporalSweep::CURSOR . 'hourly' );
	mc3_author( array( $rule ) );
}

// ---------------------------------------------------------------------------

switch ( $step ) {

	case 'phases':
		$a = mc_pid( 'item-solo-a' );
		$b = mc_pid( 'item-solo-b' );

		// b is outside the filter and holds a phase term the rule would strip.
		mc3_stage( $b, array( 'topic-archived' ) );
		mc3_stage( $a, array( 'topic-coastal' ) );

		mc3_author( array( mc3_rule( '+2 days', '+5 days' ) ) );
		mc3_save( $a );
		mc3_save( $b );
		mc_assert( 'before: Upcoming only', mc3_slugs( $a ), array( 'coastal', 'featured' ) );
		mc_assert( 'outside the filter, before: untouched', mc3_slugs( $b ), array( 'archived' ) );

		wp_add_object_terms( $a, mc_tid( 'topic-archived' ), 'mc_topic' );
		mc3_save( $a );
		mc_assert( 'before: a hand-added Past term is removed', mc3_slugs( $a ), array( 'coastal', 'featured' ) );

		mc3_author( array( mc3_rule( '-2 days', '+2 days' ) ) );
		mc3_save( $a );
		mc3_save( $b );
		mc_assert( 'during: On now only', mc3_slugs( $a ), array( 'coastal', 'inland' ) );
		mc_assert( 'outside the filter, during: untouched', mc3_slugs( $b ), array( 'archived' ) );

		mc3_author( array( mc3_rule( '-5 days', '-2 days' ) ) );
		mc3_save( $a );
		mc_assert( 'after: Past only', mc3_slugs( $a ), array( 'archived', 'coastal' ) );
		mc3_save( $a );
		mc_assert( 'after: a second save changes nothing', mc3_slugs( $a ), array( 'archived', 'coastal' ) );
		break;

	case 'times':
		$a = mc_pid( 'item-solo-a' );

		// Minutes, not hours, so the pairs rarely straddle midnight; a straddle
		// still gives a valid window, because each boundary carries its date.
		mc3_stage( $a, array( 'topic-coastal' ) );
		mc3_author( array( mc3_rule( '+10 minutes', '+20 minutes', true ) ) );
		mc3_save( $a );
		mc_assert( 'timed, not yet started: Upcoming', mc3_slugs( $a ), array( 'coastal', 'featured' ) );

		mc3_author( array( mc3_rule( '-10 minutes', '+10 minutes', true ) ) );
		mc3_save( $a );
		mc_assert( 'timed, running: On now', mc3_slugs( $a ), array( 'coastal', 'inland' ) );

		mc3_author( array( mc3_rule( '-20 minutes', '-10 minutes', true ) ) );
		mc3_save( $a );
		mc_assert( 'timed, ended earlier: Past', mc3_slugs( $a ), array( 'archived', 'coastal' ) );
		break;

	case 'lone':
		$a    = mc_pid( 'item-solo-a' );
		$lone = array( 'end_source' => 'none', 'end_date' => '' );
		$day  = current_datetime()->format( 'Y-m-d' );

		mc3_stage( $a, array( 'topic-coastal' ) );
		mc3_author( array( array_merge( mc3_rule( 'now', 'now' ), $lone ) ) );
		mc3_save( $a );
		mc_assert( "only a start date, {$day}: On now that day", mc3_slugs( $a ), array( 'coastal', 'inland' ) );

		mc3_author( array( array_merge( mc3_rule( '-3 days', 'now' ), $lone ) ) );
		mc3_save( $a );
		mc_assert( 'only a start date, three days ago: Past', mc3_slugs( $a ), array( 'archived', 'coastal' ) );

		mc3_author( array( array_merge( mc3_rule( '-3 days', 'now' ), $lone, array( 'missing_boundary' => 'derive', 'fallback_amount' => 7, 'fallback_unit' => 'days' ) ) ) );
		mc3_save( $a );
		mc_assert( 'derive a week from that start: On now', mc3_slugs( $a ), array( 'coastal', 'inland' ) );
		break;

	case 'offsets':
		$a    = mc_pid( 'item-solo-a' );
		$soon = static function ( $days, array $supersedes ) {
			return array(
				'slot'          => 'about_to_start',
				'term'          => array( mc_tid( 'topic-west' ) ),
				'offset_amount' => $days,
				'offset_unit'   => 'days',
				'supersedes'    => $supersedes,
			);
		};
		$current = static function ( $slot ) {
			return array( 'slot' => $slot, 'term' => array( mc_tid( 'topic-east' ) ) );
		};
		// Starts in three days.
		$rule = mc3_rule( '+3 days', '+6 days' );
		$with = static function ( $days, array $supersedes ) use ( $rule, $soon, $current ) {
			$rule['actions'] = array_merge( $rule['actions'], array( $current( 'before' ), $current( 'during' ), $soon( $days, $supersedes ) ) );
			return $rule;
		};

		mc3_stage( $a, array( 'topic-coastal' ) );
		mc3_author( array( $with( 5, array( (string) mc_tid( 'topic-featured' ) ) ) ) );
		mc3_save( $a );
		mc_assert( 'inside the window: Starting soon and Current, no Upcoming', mc3_slugs( $a ), array( 'coastal', 'east', 'west' ) );

		mc3_author( array( $with( 1, array( (string) mc_tid( 'topic-featured' ) ) ) ) );
		mc3_save( $a );
		mc_assert( 'before the window: Upcoming and Current, no Starting soon', mc3_slugs( $a ), array( 'coastal', 'east', 'featured' ) );

		mc3_author( array( $with( 5, array( 'main' ) ) ) );
		mc3_save( $a );
		mc_assert( 'main terms: Starting soon alone', mc3_slugs( $a ), array( 'coastal', 'west' ) );
		mc_assert( 'no mutual pair: no notice', TermsFromDateWindowRules::supersedes_notice(), null );
		break;

	case 'mutual':
		$a    = mc_pid( 'item-solo-a' );
		$pair = static function ( $slug, $other ) {
			return array( 'slot' => 'during', 'term' => array( mc_tid( $slug ) ), 'supersedes' => array( (string) mc_tid( $other ) ) );
		};
		$rule            = mc3_rule( '-2 days', '+2 days' );
		$rule['actions'] = array( $pair( 'topic-east', 'topic-west' ), $pair( 'topic-west', 'topic-east' ) );

		mc3_stage( $a, array( 'topic-coastal', 'topic-east', 'topic-west' ) );
		mc3_author( array( $rule ) );
		mc3_save( $a );
		mc_assert( 'mutual supersedes: both terms go', mc3_slugs( $a ), array( 'coastal' ) );
		mc_assert( 'mutual supersedes: the rule notice shows', null !== TermsFromDateWindowRules::supersedes_notice(), true );
		break;

	case 'fields':
		$a = mc_pid( 'item-solo-a' );
		$b = mc_pid( 'item-solo-b' );

		// No format rules: the seeded title/slug rule reads this field and would
		// rename the subjects.
		mc_write_ordered_rules( array(), OptionRuleStorage::KIND_FORMAT );
		mc3_stage( $a, array( 'topic-coastal' ) );
		mc3_stage( $b, array( 'topic-coastal' ) );

		$rule = array_merge(
			mc3_rule( 'now', 'now' ),
			array(
				'start_source'    => 'acf',
				'start_acf_field' => 'mc_item:mc_event_date:field_mc_event_date',
				'start_date'      => '',
				'end_source'      => 'none',
				'end_date'        => '',
			)
		);
		$date = static function ( $offset ) {
			return current_datetime()->modify( $offset )->format( 'Ymd' );
		};

		mc3_author( array( $rule ) );
		update_field( 'field_mc_event_date', $date( '-3 days' ), $a );
		update_field( 'field_mc_event_date', $date( '+3 days' ), $b );
		mc3_save( $a );
		mc3_save( $b );
		mc_assert( 'ACF date three days ago: Past', mc3_slugs( $a ), array( 'archived', 'coastal' ) );
		mc_assert( 'ACF date in three days: Upcoming', mc3_slugs( $b ), array( 'coastal', 'featured' ) );

		update_field( 'field_mc_event_date', $date( 'now' ), $a );
		mc3_save( $a );
		mc_assert( 'ACF date today: On now', mc3_slugs( $a ), array( 'coastal', 'inland' ) );

		update_field( 'field_mc_event_date', '', $a );
		mc3_save( $a );
		mc_assert( 'field emptied: the stale term stays', mc3_slugs( $a ), array( 'coastal', 'inland' ) );

		delete_post_meta( $b, 'mc_event_date' );
		delete_post_meta( $b, '_mc_event_date' );
		wp_set_object_terms( $b, array( mc_tid( 'topic-coastal' ), mc_tid( 'topic-archived' ) ), 'mc_topic' );
		// A typed end keeps the rule dated, so only the missing key protects b.
		mc3_author( array( array_merge( $rule, array( 'end_source' => 'typed', 'end_date' => current_datetime()->modify( '+9 days' )->format( 'Y-m-d' ) ) ) ) );
		mc3_save( $b );
		mc_assert( 'no field on the post: untouched', mc3_slugs( $b ), array( 'archived', 'coastal' ) );
		break;

	case 'piecal':
		$timed  = mc_pid( 'item-piecal-timed' );
		$allday = mc_pid( 'item-piecal-allday' );
		$off    = mc_pid( 'item-piecal-unflagged' );
		$plain  = mc_pid( 'item-solo-a' );

		mc3_piecal_reset();
		mc_assert( 'seeded: the classic-shape start date', get_post_meta( $timed, '_piecal_start_date', true ), '2030-06-10T19:00' );
		mc3_stage( $timed, array() );
		mc3_stage( $allday, array() );
		// Each holds a phase term the rule would strip if it read the post.
		mc3_stage( $off, array( 'topic-inland' ) );
		mc3_stage( $plain, array( 'topic-inland' ) );

		$rule = array_merge(
			mc3_rule( 'now', 'now' ),
			array( 'filter_terms' => array(), 'source_preset' => 'pie_calendar', 'start_date' => '', 'end_date' => '' )
		);
		mc3_author( array( $rule ) );
		foreach ( array( $timed, $allday, $off, $plain ) as $id ) {
			mc3_save( $id );
		}
		mc_assert( 'timed event in 2030: Upcoming', mc3_slugs( $timed ), array( 'featured' ) );
		mc_assert( 'all-day event in 2020: Past', mc3_slugs( $allday ), array( 'archived' ) );
		mc_assert( 'event flag off (block editor \'\'): untouched', mc3_slugs( $off ), array( 'inland' ) );
		// The classic metabox stores '0' for an event switched off.
		update_post_meta( $off, '_piecal_is_event', '0' );
		mc3_save( $off );
		mc_assert( 'event flag off (classic \'0\'): untouched', mc3_slugs( $off ), array( 'inland' ) );
		mc_assert( 'no Pie Calendar meta: untouched', mc3_slugs( $plain ), array( 'inland' ) );

		// Block-editor shape: yesterday 00:00 to today 00:00.
		$today = current_datetime()->setTime( 0, 0 );
		update_post_meta( $allday, '_piecal_start_date', $today->modify( '-1 day' )->format( 'Y-m-d\TH:i:s' ) );
		update_post_meta( $allday, '_piecal_end_date', $today->format( 'Y-m-d\TH:i:s' ) );
		mc3_save( $allday );
		mc_assert( 'all-day event ending today: On now all of today', mc3_slugs( $allday ), array( 'inland' ) );
		update_post_meta( $allday, '_piecal_is_allday', '' );
		mc3_save( $allday );
		mc_assert( 'the same dates, not all-day: ended at midnight, Past', mc3_slugs( $allday ), array( 'archived' ) );

		// Classic shape, an hour either side of now.
		$now = current_datetime();
		update_post_meta( $timed, '_piecal_start_date', $now->modify( '-1 hour' )->format( 'Y-m-d\TH:i' ) );
		update_post_meta( $timed, '_piecal_end_date', $now->modify( '+1 hour' )->format( 'Y-m-d\TH:i' ) );
		mc3_save( $timed );
		mc_assert( 'timed event running now: On now', mc3_slugs( $timed ), array( 'inland' ) );

		mc3_piecal_reset();
		break;

	case 'apply':
		$a = mc_pid( 'item-solo-a' );
		$b = mc_pid( 'item-solo-b' );

		mc3_stage( $b, array( 'topic-archived' ) );
		mc3_stage( $a, array( 'topic-coastal', 'topic-featured' ) );
		mc3_author( array( mc3_rule( '-2 days', '+2 days' ) ) );

		$rows   = StorageFactory::get_instance()->get_kind_rules( OptionRuleStorage::KIND_TERM );
		$choice = RuleChoice::encode( OptionRuleStorage::KIND_TERM, 0, $rows[0] );
		ExistingPostsApplier::start_over( $choice );
		do {
			ExistingPostsApplier::run_batch( $choice );
		} while ( ExistingPostsApplier::in_progress( $choice ) );

		mc_assert( 'apply page: the filtered post is reconciled', mc3_slugs( $a ), array( 'coastal', 'inland' ) );
		mc_assert( 'apply page: the post outside the filter is untouched', mc3_slugs( $b ), array( 'archived' ) );
		break;

	case 'cron-open':
		mc_assert( 'nothing is hooked to the shared daily cleanup', has_action( 'bws_taxonomy_manager_cleanup' ), false );
		mc_assert( 'hourly hook scheduled', false !== wp_next_scheduled( TemporalSweep::HOOKS['hourly'] ), true );
		mc_assert( 'daily hook scheduled', false !== wp_next_scheduled( TemporalSweep::HOOKS['daily'] ), true );

		// Opened ten minutes ago; the post still says Upcoming.
		list( $a, $b ) = mc3_cron_stage( mc3_rule( '-10 minutes', '+30 minutes', true ), 'topic-featured' );
		mc3_cron( 'hourly', 60 );
		mc_assert( 'no edge since the last run: untouched', mc3_slugs( $a ), array( 'coastal', 'featured' ) );
		mc3_cron( 'daily', 3600 );
		mc_assert( 'an hourly rule is not in the daily tier', mc3_slugs( $a ), array( 'coastal', 'featured' ) );
		mc3_cron( 'hourly', 3600 );
		mc_assert( 'window opened: On now, no save', mc3_slugs( $a ), array( 'coastal', 'inland' ) );
		mc_assert( 'outside the filter: untouched', mc3_slugs( $b ), array( 'featured' ) );
		mc_assert( 'last run stored', time() - (int) get_option( TemporalSweep::LAST_RUN . 'hourly' ) < 60, true );
		break;

	case 'cron-pending':
		// No post_status gate, so a save would tag a pending post; the sweep must too.
		list( $a ) = mc3_cron_stage( mc3_rule( '-10 minutes', '+30 minutes', true ), 'topic-featured' );
		// Rules off for the status write, so only the sweep can retag it.
		mc3_author( array() );
		wp_update_post( array( 'ID' => $a, 'post_status' => 'pending' ) );
		mc3_dispatcher()->drain();
		mc3_author( array( mc3_rule( '-10 minutes', '+30 minutes', true ) ) );
		mc3_cron( 'hourly', 3600 );
		mc_assert( 'pending post: swept', mc3_slugs( $a ), array( 'coastal', 'inland' ) );
		wp_update_post( array( 'ID' => $a, 'post_status' => 'publish' ) );
		break;

	case 'cron-close':
		list( $a, $b ) = mc3_cron_stage( mc3_rule( '-30 minutes', '-10 minutes', true ), 'topic-inland' );
		mc3_cron( 'hourly', 900 );
		mc_assert( 'window closed: Past, no save', mc3_slugs( $a ), array( 'archived', 'coastal' ) );
		mc_assert( 'outside the filter: untouched', mc3_slugs( $b ), array( 'inland' ) );
		break;

	case 'cron-daily':
		// Opened at today's midnight.
		list( $a, $b ) = mc3_cron_stage( mc3_rule( 'now', '+2 days' ), 'topic-featured' );
		mc3_cron( 'daily', DAY_IN_SECONDS );
		mc_assert( 'daily sweep: date-only window opened, On now', mc3_slugs( $a ), array( 'coastal', 'inland' ) );
		mc_assert( 'outside the filter: untouched', mc3_slugs( $b ), array( 'featured' ) );
		break;

	case 'cron-acf':
		$a    = mc_pid( 'item-solo-a' );
		$b    = mc_pid( 'item-solo-b' );
		$at   = static function ( $offset ) {
			return current_datetime()->modify( $offset )->format( 'Y-m-d H:i:s' );
		};
		// The ACF fixture has no date-time picker; a local field stands in.
		acf_add_local_field( array( 'key' => 'field_mc3_from', 'name' => 'mc3_from', 'type' => 'date_time_picker', 'parent' => 'group_mc3' ) );
		acf_add_local_field( array( 'key' => 'field_mc3_to', 'name' => 'mc3_to', 'type' => 'date_time_picker', 'parent' => 'group_mc3' ) );
		$rule = array_merge(
			mc3_rule( 'now', 'now' ),
			array(
				'start_source'    => 'acf',
				'start_acf_field' => 'mc_item:mc3_from:field_mc3_from',
				'start_date'      => '',
				'end_source'      => 'acf',
				'end_acf_field'   => 'mc_item:mc3_to:field_mc3_to',
				'end_date'        => '',
			)
		);
		// a opened ten minutes ago; b opened a week ago, so no edge of its own is new.
		mc3_field_stage(
			$rule,
			array(
				$a => array( 'mc3_from' => $at( '-10 minutes' ), 'mc3_to' => $at( '+1 day' ) ),
				$b => array( 'mc3_from' => $at( '-7 days' ), 'mc3_to' => $at( '+7 days' ) ),
			),
			'topic-featured'
		);
		mc3_cron( 'hourly', 3600 );
		mc_assert( 'ACF window opened: On now, no save', mc3_slugs( $a ), array( 'coastal', 'inland' ) );
		mc_assert( 'no edge of its own since the last run: untouched', mc3_slugs( $b ), array( 'coastal', 'featured' ) );
		// SQL cannot range a timestamp; it must still be read.
		update_post_meta( $b, 'mc3_from', (string) ( time() - 600 ) );
		mc3_cron( 'hourly', 3600 );
		mc_assert( 'a value SQL cannot range is still read', mc3_slugs( $b ), array( 'coastal', 'inland' ) );
		foreach ( array( $a, $b ) as $id ) {
			delete_post_meta( $id, 'mc3_from' );
			delete_post_meta( $id, 'mc3_to' );
		}
		break;

	case 'cron-piecal':
		$a    = mc_pid( 'item-piecal-timed' );
		$b    = mc_pid( 'item-piecal-allday' );
		$at   = static function ( $offset ) {
			return current_datetime()->modify( $offset )->format( 'Y-m-d\TH:i' );
		};
		$rule = array_merge(
			mc3_rule( 'now', 'now' ),
			array( 'source_preset' => 'pie_calendar', 'start_date' => '', 'end_date' => '' )
		);
		mc3_piecal_reset();
		mc3_field_stage(
			$rule,
			array(
				$a => array( '_piecal_start_date' => $at( '-10 minutes' ), '_piecal_end_date' => $at( '+1 day' ) ),
				// All-day in 2020, as seeded: no new edge.
				$b => array(),
			),
			'topic-featured'
		);
		mc3_stage( $b, array( 'topic-coastal', 'topic-featured' ) );
		mc3_author( array( $rule ) );
		mc3_cron( 'hourly', 3600 );
		$near = mc3_near( $rule );
		mc_assert( 'SQL keeps the T-separated event that just started', in_array( $a, $near, true ), true );
		mc_assert( 'SQL drops the T-separated event from 2020', in_array( $b, $near, true ), false );
		update_post_meta( $b, '_piecal_start_date', '20200101' );
		update_post_meta( $b, '_piecal_end_date', '20200102' );
		mc_assert( 'SQL drops an old Ymd value', in_array( $b, mc3_near( $rule ), true ), false );
		update_post_meta( $b, '_piecal_end_date', '' );
		mc_assert( 'SQL drops an empty value beside an old one', in_array( $b, mc3_near( $rule ), true ), false );
		mc_assert( 'Pie Calendar event started: On now, no save', mc3_slugs( $a ), array( 'coastal', 'inland' ) );
		mc_assert( 'no edge of its own since the last run: untouched', mc3_slugs( $b ), array( 'coastal', 'featured' ) );
		mc3_piecal_reset();
		break;

	case 'cron-cap':
		$first  = mc_pid( 'item-solo-a' );
		$second = mc_pid( 'item-solo-b' );
		$rule   = mc3_rule( '-10 minutes', '+30 minutes', true );
		add_filter( TemporalSweep::CAP_FILTER, static function () {
			return 1;
		} );
		mc3_field_stage( $rule, array( $first => array(), $second => array() ), 'topic-featured' );
		// Seeded items inside the filter are in the gate too, read here on its own.
		$gate = array_map( 'intval', get_posts( array(
			'post_type'   => 'mc_item',
			'post_status' => 'any',
			'numberposts' => -1,
			'fields'      => 'ids',
			'tax_query'   => array( array( 'taxonomy' => 'mc_topic', 'terms' => mc_tid( 'topic-coastal' ), 'include_children' => false ) ),
		) ) );
		sort( $gate );
		$slugs = static function () use ( $first, $second ) {
			return implode( ',', mc3_slugs( $first ) ) . ' | ' . implode( ',', mc3_slugs( $second ) );
		};

		// Start the cursor just short of the two subjects.
		$until = time();
		update_option( TemporalSweep::CURSOR . 'hourly', array( 'since' => $until - 3600, 'until' => $until, 'after' => $first - 1 ), false );
		do_action( TemporalSweep::HOOKS['hourly'] );
		mc_assert( 'run 1: the first post only', $slugs(), 'coastal,inland | coastal,featured' );
		mc_assert( 'a follow-up run is scheduled', false !== wp_next_scheduled( TemporalSweep::HOOKS['hourly'] . TemporalSweep::MORE ), true );

		// Put the first post back, so a repeat would show.
		mc3_author( array() );
		wp_set_object_terms( $first, array( mc_tid( 'topic-coastal' ), mc_tid( 'topic-featured' ) ), 'mc_topic' );
		mc3_dispatcher()->drain();
		mc3_author( array( $rule ) );
		do_action( TemporalSweep::HOOKS['hourly'] );
		mc_assert( 'run 2: continues with the second, the first not repeated', $slugs(), 'coastal,featured | coastal,inland' );

		// A whole window: each run's cursor stops between the post it passed and
		// the next gate post, so none is skipped or repeated.
		delete_option( TemporalSweep::CURSOR . 'hourly' );
		$since = time() - 3600;
		update_option( TemporalSweep::LAST_RUN . 'hourly', $since, false );
		$passed = array();
		$window = null;
		for ( $run = 1; $run <= count( $gate ); $run++ ) {
			do_action( TemporalSweep::HOOKS['hourly'] );
			$cursor = get_option( TemporalSweep::CURSOR . 'hourly' );
			if ( ! $cursor ) {
				break;
			}
			$passed[] = $cursor['after'];
			$window   = $cursor['until'];
			mc_assert( "run {$run}: the last run is not advanced", (int) get_option( TemporalSweep::LAST_RUN . 'hourly' ), $since );
		}
		$between = 0;
		foreach ( $passed as $i => $after ) {
			$between += (int) ( $after >= $gate[ $i ] && $after < $gate[ $i + 1 ] );
		}
		mc_assert( 'one gate post per run, in order', $between, count( $gate ) - 1 );
		mc_assert( 'finished in as many runs as the gate holds', $run, count( $gate ) );
		mc_assert( 'then the last run is the window\'s end', (int) get_option( TemporalSweep::LAST_RUN . 'hourly' ), $window );

		// A gate with no post: a cap of 1 reads ten posts, then leaves a cursor.
		$none                 = $rule;
		$none['filter_terms'] = array( mc_tid( 'topic-east' ) );
		mc3_author( array( $none ) );
		$items = array_map( 'intval', get_posts( array( 'post_type' => 'mc_item', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) );
		sort( $items );
		mc_assert( 'more items than one run reads', count( $items ) > 10 && count( $items ) <= 20, true );
		update_option( TemporalSweep::LAST_RUN . 'hourly', time() - 3600, false );
		do_action( TemporalSweep::HOOKS['hourly'] );
		$cursor = get_option( TemporalSweep::CURSOR . 'hourly' );
		mc_assert( 'the read limit stops the run', $cursor['after'] ?? null, $items[9] );
		do_action( TemporalSweep::HOOKS['hourly'] . TemporalSweep::MORE );
		mc_assert( 'the follow-up run reads the rest', get_option( TemporalSweep::CURSOR . 'hourly' ), false );

		add_filter( 'meta_conductor_apply_time_box', '__return_zero' );
		update_option( TemporalSweep::LAST_RUN . 'hourly', time() - 3600, false );
		do_action( TemporalSweep::HOOKS['hourly'] );
		$cursor = get_option( TemporalSweep::CURSOR . 'hourly' );
		mc_assert( 'a spent time box stops the run after one post', $cursor['after'] ?? null, $items[0] );
		break;

	case 'restore':
		$a = mc_pid( 'item-solo-a' );
		$b = mc_pid( 'item-solo-b' );

		// Rules first, then subjects: clearing terms while rules are live lets
		// the handlers repopulate them.
		mc3_author( array() );
		mc3_dispatcher()->drain();
		mc_reset_subject( $a );
		mc_reset_subject( $b );
		foreach ( array( $a, $b ) as $id ) {
			delete_post_meta( $id, 'mc_event_date' );
			delete_post_meta( $id, '_mc_event_date' );
		}
		foreach ( array( 'item-piecal-timed', 'item-piecal-allday', 'item-piecal-unflagged' ) as $slug ) {
			mc_reset_subject( mc_pid( $slug ) );
		}
		mc3_piecal_reset();
		mc3_dispatcher()->drain();
		// The cron steps sweep every Coastal item; Gamma is seeded with it alone.
		wp_set_object_terms( mc_pid( 'item-gamma' ), array( mc_tid( 'topic-coastal' ) ), 'mc_topic' );
		mc3_dispatcher()->drain();
		foreach ( array_keys( TemporalSweep::HOOKS ) as $tier ) {
			delete_option( TemporalSweep::LAST_RUN . $tier );
			delete_option( TemporalSweep::CURSOR . $tier );
		}
		wp_clear_scheduled_hook( TemporalSweep::HOOKS['hourly'] . TemporalSweep::MORE );
		wp_clear_scheduled_hook( TemporalSweep::HOOKS['daily'] . TemporalSweep::MORE );
		mc_restore( array( $a, $b ) );

		WP_CLI::log( '[restore] rules rebuilt from manifest, subjects reset.' );
		break;

	default:
		WP_CLI::error( "Unknown step '{$step}' — use phases | times | lone | offsets | mutual | fields | piecal | apply | cron-open | cron-close | cron-daily | cron-pending | cron-acf | cron-piecal | cron-cap | restore." );
}
