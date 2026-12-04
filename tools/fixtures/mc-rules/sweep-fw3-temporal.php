<?php
/**
 * mc-rules — FW-3 behavior sweep: the temporal rule with a typed window.
 *
 *   phases   A save before, during and after the window leaves exactly that
 *            phase's term. A hand-added other phase term is removed, a term
 *            the rule does not name stays, and a post outside the filter is
 *            left alone.
 *   times    Boundaries with a time switch at that time on today's date.
 *   lone     A rule with only a start date, alone and with a derived end.
 *   apply    The Apply page's batch reconciles existing posts the same way.
 *   unswept  The type is off the shared daily cron.
 *
 * Terms stand in for the phases: Featured = Upcoming, Inland = On now,
 * Archived = Past. The filter is holding Coastal. Windows are placed relative
 * to the real now, in site time. Subjects: item-solo-a, item-solo-b.
 *
 * Usage (one step per eval — rules are read through a request-lifetime memo):
 *   wp eval-file .../sweep-fw3-temporal.php phases
 *   wp eval-file .../sweep-fw3-temporal.php times
 *   wp eval-file .../sweep-fw3-temporal.php lone
 *   wp eval-file .../sweep-fw3-temporal.php apply
 *   wp eval-file .../sweep-fw3-temporal.php unswept
 *   wp eval-file .../sweep-fw3-temporal.php restore
 *
 * @package Meta_Conductor
 */

require_once __DIR__ . '/sweep-lib.php';

use BWS\MetaConductor\Core\ExistingPostsApplier;
use BWS\MetaConductor\Core\RuleChoice;
use BWS\MetaConductor\Core\TermDispatcher;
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

	case 'unswept':
		mc_assert( 'nothing is hooked to the shared daily cleanup', has_action( 'bws_taxonomy_manager_cleanup' ), false );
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
		mc3_dispatcher()->drain();
		mc_restore( array( $a, $b ) );

		WP_CLI::log( '[restore] rules rebuilt from manifest, subjects reset.' );
		break;

	default:
		WP_CLI::error( "Unknown step '{$step}' — use phases | times | lone | apply | unswept | restore." );
}
