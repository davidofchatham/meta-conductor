<?php
/**
 * mc-rules — FW-37 behavior sweep: the date-window filter is a gate, and a
 * malformed window makes the rule inert.
 *
 *   §6j  An in-window post that LEAVES the filter keeps the term. The filter is
 *        a gate, not a condition: the rule stops looking at the post.
 *   §6k  An expired rule leaves a post outside its filter alone on save; the
 *        control post inside the filter loses the term.
 *   §6l  The same on the cron path: the sweep neither selects nor strips the
 *        post outside the filter.
 *   §6m  A malformed window (reversed range, unparseable start, unparseable
 *        end) touches nothing, on save and on cron.
 *
 * Before FW-37, §6k/§6l stripped the term from the post outside the filter,
 * and §6m removed (reversed, unparseable start) or applied (unparseable end).
 *
 * Rules are authored by hand, one step per eval (rules are read through a
 * request-lifetime memo). Subjects: item-solo-a, item-solo-b.
 *
 * Usage:
 *   wp eval-file .../sweep-fw37-date-window.php leave-filter  # §6j
 *   wp eval-file .../sweep-fw37-date-window.php expired-save  # §6k
 *   wp eval-file .../sweep-fw37-date-window.php expired-cron  # §6l
 *   wp eval-file .../sweep-fw37-date-window.php malformed     # §6m
 *   wp eval-file .../sweep-fw37-date-window.php restore
 *
 * @package Meta_Conductor
 */

require_once __DIR__ . '/sweep-lib.php';

use BWS\MetaConductor\Core\TermDispatcher;
use BWS\MetaConductor\Storage\OptionRuleStorage;

$step = $args[0] ?? 'leave-filter';

/** The live dispatcher, or bail loudly. */
function mc37_dispatcher() {
	$d = TermDispatcher::instance();
	if ( ! $d ) {
		WP_CLI::error( 'No registered TermDispatcher — the plugin did not boot one.' );
	}
	return $d;
}

function mc37_author( array $rows ) {
	return mc_write_ordered_rules( $rows, OptionRuleStorage::KIND_TERM );
}

/** Term slugs of a post's mc_topic terms, sorted. */
function mc37_slugs( $post_id ) {
	$terms = wp_get_object_terms( (int) $post_id, 'mc_topic' );
	if ( is_wp_error( $terms ) ) {
		return array();
	}
	$slugs = wp_list_pluck( $terms, 'slug' );
	sort( $slugs );
	return $slugs;
}

/** Put a subject in a known state with NO rule live. */
function mc37_stage( $post_id, array $topic_slugs ) {
	mc37_author( array() );
	mc37_dispatcher()->drain();
	mc_reset_subject( $post_id );
	wp_set_object_terms( $post_id, array_map( 'mc_tid', $topic_slugs ), 'mc_topic' );
	mc37_dispatcher()->drain();
}

/** Y-m-d offset from today, site time. */
function mc37_day( $offset ) {
	return gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' ' . $offset . ' days' ) );
}

/**
 * A date-window row on mc_item, gated on holding Coastal.
 *
 * filter_terms, not filter_taxonomies: the targets are mc_topic terms, so a
 * taxonomy filter on mc_topic would be satisfied by the target itself.
 */
function mc37_rule( $start, $end, $target_slug, $gated = true ) {
	$row = array(
		'type'           => 'terms_from_date_window',
		'enabled'        => true,
		'post_types'     => array( 'mc_item' ),
		'start_date'     => $start,
		'end_date'       => $end,
		'target_term_id' => mc_tid( $target_slug ),
	);
	if ( $gated ) {
		$row['filter_terms'] = array( mc_tid( 'topic-coastal' ) );
	}
	return $row;
}

// ---------------------------------------------------------------------------

switch ( $step ) {

	case 'leave-filter':
		$a = mc_pid( 'item-solo-a' );

		mc37_stage( $a, array( 'topic-coastal' ) );
		mc37_author( array( mc37_rule( mc37_day( -1 ), mc37_day( 7 ), 'topic-featured' ) ) );

		mc37_dispatcher()->run_pass( $a );
		mc_assert( '§6j  inside the filter, in window: term applied', mc37_slugs( $a ), array( 'coastal', 'featured' ) );

		wp_remove_object_terms( $a, mc_tid( 'topic-coastal' ), 'mc_topic' );
		mc37_dispatcher()->drain();
		mc_assert( '§6j  left the filter mid-window: term kept (gate, not condition)', mc37_slugs( $a ), array( 'featured' ) );
		break;

	case 'expired-save':
		$a = mc_pid( 'item-solo-a' );
		$b = mc_pid( 'item-solo-b' );

		mc37_stage( $a, array( 'topic-archived' ) );
		mc37_stage( $b, array( 'topic-archived', 'topic-coastal' ) );
		mc37_author( array( mc37_rule( mc37_day( -30 ), mc37_day( -2 ), 'topic-archived' ) ) );

		mc37_dispatcher()->run_pass( $a );
		mc37_dispatcher()->run_pass( $b );
		mc_assert( '§6k  expired, outside the filter: term kept', mc37_slugs( $a ), array( 'archived' ) );
		mc_assert( '§6k  control: expired, inside the filter: term removed', mc37_slugs( $b ), array( 'coastal' ) );
		break;

	case 'expired-cron':
		$a = mc_pid( 'item-solo-a' );
		$b = mc_pid( 'item-solo-b' );

		mc37_stage( $a, array( 'topic-archived' ) );
		mc37_stage( $b, array( 'topic-archived', 'topic-coastal' ) );
		mc37_author( array( mc37_rule( mc37_day( -30 ), mc37_day( -2 ), 'topic-archived' ) ) );

		do_action( 'bws_taxonomy_manager_cleanup' );
		mc_assert( '§6l  cron, outside the filter: term kept', mc37_slugs( $a ), array( 'archived' ) );
		mc_assert( '§6l  control: cron, inside the filter: term removed', mc37_slugs( $b ), array( 'coastal' ) );
		break;

	case 'malformed':
		$a = mc_pid( 'item-solo-a' );
		$b = mc_pid( 'item-solo-b' );

		// a holds the target the removing rules would strip; b holds nothing,
		// which the unparseable-end rule used to fill. Ungated, so the filter
		// cannot be what keeps them still.
		mc37_stage( $a, array( 'topic-archived' ) );
		mc37_stage( $b, array() );
		mc37_author( array(
			mc37_rule( mc37_day( -2 ), mc37_day( -30 ), 'topic-archived', false ), // reversed, both past
			mc37_rule( 'not-a-date', mc37_day( -2 ), 'topic-archived', false ),     // unparseable start
			mc37_rule( mc37_day( -1 ), 'not-a-date', 'topic-featured', false ),     // unparseable end
		) );

		mc37_dispatcher()->run_pass( $a );
		mc37_dispatcher()->run_pass( $b );
		mc_assert( '§6m  save: malformed windows remove nothing', mc37_slugs( $a ), array( 'archived' ) );
		mc_assert( '§6m  save: malformed windows apply nothing', mc37_slugs( $b ), array() );

		do_action( 'bws_taxonomy_manager_cleanup' );
		mc_assert( '§6m  cron: malformed windows remove nothing', mc37_slugs( $a ), array( 'archived' ) );
		break;

	case 'restore':
		$a = mc_pid( 'item-solo-a' );
		$b = mc_pid( 'item-solo-b' );

		// Rules first, then subjects: clearing terms while rules are live lets
		// the handlers repopulate them.
		mc37_author( array() );
		mc37_dispatcher()->drain();
		mc_reset_subject( $a );
		mc_reset_subject( $b );
		mc37_dispatcher()->drain();
		mc_restore( array( $a, $b ) );

		WP_CLI::log( '[restore] rules rebuilt from manifest, subjects reset.' );
		break;

	default:
		WP_CLI::error( "Unknown step '{$step}' — use leave-filter | expired-save | expired-cron | malformed | restore." );
}
