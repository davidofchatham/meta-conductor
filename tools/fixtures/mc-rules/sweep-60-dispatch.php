<?php
/**
 * mc-rules — #60 dispatcher behaviour sweep (Phase 4 Gate 2, testbed half).
 *
 * Proves the two things the static harness cannot: that authored ORDER changes
 * the outcome, and that the outcome does not depend on WHICH trigger provoked
 * the pass.
 *
 * SUBJECT AND WHY THIS TERM PAIR. `item-solo-a` seeded with {Harbor, Inland}.
 * Harbor is L3 under Coastal under East under Region; Inland is a second L2
 * under East. Level restriction runs in its default `deepest_only` mode with
 * ancestors off. That is the smallest set on which the two converted rule types
 * genuinely disagree:
 *
 *   hierarchical → level_restriction   ancestors are added first, then the
 *                                      deepest-level cut strips them again
 *                                      → ONE term (Harbor).
 *   level_restriction → hierarchical   the cut leaves Harbor alone, then
 *                                      ancestors are added on top
 *                                      → FOUR terms (Harbor + its lineage).
 *
 * The pair is also the standing contradiction #51 describes — a restricting
 * rule and an expanding rule on one taxonomy. That it now resolves by authored
 * order rather than by hook priority is the point of the ticket, not a defect
 * this sweep is asserting away.
 *
 * STEPS. `s1`/`s2` are a two-eval pair on purpose: `s1` writes and returns, so
 * the pass runs on `shutdown` in ITS OWN request, and `s2` reads the result in
 * the next one. Nothing else can show that the shutdown drain — the only hook
 * guaranteed to fire for a write involving no post save — actually runs. Every
 * other step drains explicitly through the dispatcher, because WP-CLI's own
 * shutdown lands after the assertions in the same eval.
 *
 * Usage (one step per eval):
 *   wp eval-file .../sweep-60-dispatch.php order      # A vs B, order swap
 *   wp eval-file .../sweep-60-dispatch.php provoke    # term write / post save / bulk
 *   wp eval-file .../sweep-60-dispatch.php s1         # write, let shutdown drain
 *   wp eval-file .../sweep-60-dispatch.php s2         # assert what s1's shutdown did
 *   wp eval-file .../sweep-60-dispatch.php retired-mode  # level restriction: stored one_per_level / absent mode / shallowest
 *   wp eval-file .../sweep-60-dispatch.php restore
 *
 * @package Meta_Conductor
 */

require_once __DIR__ . '/sweep-lib.php';

use BWS\MetaConductor\Core\ExistingPostsApplier;
use BWS\MetaConductor\Core\RuleChoice;
use BWS\MetaConductor\Core\TermDispatcher;
use BWS\MetaConductor\Storage\OptionRuleStorage;
use BWS\MetaConductor\Storage\StorageFactory;

$step = $args[0] ?? 'order';

$HIER = 'terms_from_term_hierarchy';
$LR   = 'restrict_terms_by_level';

/**
 * Author the persisted `term_rules` list in an explicit TYPE order.
 *
 * The dispatcher reads `get_kind_rules()`, which serves the stored list
 * verbatim (#66) — so re-sequencing that list is exactly the edit the repeater
 * makes when an author drags a row. The rows come out of the list
 * `mc_isolate()` just wrote, regrouped into the requested type order and
 * written back; nothing else about them changes.
 *
 * @param string[] $type_order Rule types, in the order their rules should run.
 * @return int Rows written.
 */
function mc60_author_order( array $type_order ) {
	$opt      = mc_sweep_option();
	$settings = get_option( $opt, array() );
	$current  = (array) ( $settings[ OptionRuleStorage::KIND_TERM ] ?? array() );
	$rows     = array();

	foreach ( $type_order as $type ) {
		foreach ( $current as $rule ) {
			if ( is_array( $rule ) && ( $rule['type'] ?? '' ) === $type ) {
				$rows[] = $rule;
			}
		}
	}

	return mc_write_ordered_rules( $rows, OptionRuleStorage::KIND_TERM );
}

/** The live dispatcher, or bail loudly — an unregistered one means no passes. */
function mc60_dispatcher() {
	$d = TermDispatcher::instance();
	if ( ! $d ) {
		WP_CLI::error( 'No registered TermDispatcher — the plugin did not boot one.' );
	}
	return $d;
}

/**
 * Put the subject in the starting state: no terms, no auto-term provenance,
 * then {Harbor, Inland} written WITHOUT letting a pass run.
 *
 * The write has to be invisible to the dispatcher, or the pass would already
 * have happened before the step under test provokes it. Emptying the dirty
 * queue after the write is the honest way to do that — it leaves the term
 * state real and only discards the signal.
 *
 * @param int $post_id Subject.
 * @return int[] The two term IDs written.
 */
function mc60_arm( $post_id ) {
	mc_reset_subject( $post_id );

	$harbor = mc_tid( 'topic-harbor' );
	$inland = mc_tid( 'topic-inland' );
	wp_set_object_terms( $post_id, array( $harbor, $inland ), 'mc_topic' );

	// Swallow the signal that write just raised, without running it.
	$d = mc60_dispatcher();
	$r = new ReflectionProperty( $d, 'dirty' );
	$r->setAccessible( true );
	$r->setValue( $d, array() );

	return array( $harbor, $inland );
}

/** Term slugs on the subject, sorted — reads better in a diff than IDs. */
function mc60_slugs( $post_id ) {
	$slugs = wp_get_object_terms( $post_id, 'mc_topic', array( 'fields' => 'slugs' ) );
	if ( is_wp_error( $slugs ) ) {
		return array();
	}
	sort( $slugs );

	return $slugs;
}

$subject = mc_pid( 'item-solo-a' );
if ( ! $subject ) {
	WP_CLI::error( 'Fixture post item-solo-a not found — seed mc-rules first.' );
}

switch ( $step ) {

	// ---------------------------------------------------------------- order
	case 'order':
		mc_isolate( array( $HIER, $LR ) );

		mc60_author_order( array( $HIER, $LR ) );
		mc60_arm( $subject );
		// run_pass, not drain: arm() deliberately leaves the queue empty, and
		// this step is about what one pass does, not about how it was queued.
		mc60_dispatcher()->run_pass( $subject );
		$a = mc60_slugs( $subject );
		WP_CLI::log( '[A] hierarchical → level_restriction : ' . implode( ', ', $a ) );

		mc60_author_order( array( $LR, $HIER ) );
		mc60_arm( $subject );
		mc60_dispatcher()->run_pass( $subject );
		$b = mc60_slugs( $subject );
		WP_CLI::log( '[B] level_restriction → hierarchical : ' . implode( ', ', $b ) );

		// A strips the lineage it just added, because the cut runs after the
		// ancestors exist; B adds the lineage after the cut has run.
		mc_assert( '§60a  order A = ancestors then cut', $a, array( 'harbor' ) );
		mc_assert( '§60b  order B = cut then ancestors', $b, array( 'coastal', 'east', 'harbor', 'region' ) );
		mc_assert( '§60c  swapping list position changes the result', $a === $b ? 'same' : 'different', 'different' );
		break;

	// -------------------------------------------------------------- provoke
	case 'provoke':
		mc_isolate( array( $HIER, $LR ) );
		mc60_author_order( array( $HIER, $LR ) );

		// (1) programmatic term write → set_object_terms → mark → drain. The
		//     re-write of the same two terms is what raises the signal arm()
		//     deliberately swallowed; the term state is unchanged by it.
		$armed = mc60_arm( $subject );
		wp_set_object_terms( $subject, $armed, 'mc_topic' );
		mc60_dispatcher()->drain();
		$by_terms = mc60_slugs( $subject );

		// (2) editor-shaped save → save_post → mark → drain.
		mc60_arm( $subject );
		wp_update_post( array( 'ID' => $subject ) );
		mc60_dispatcher()->drain();
		$by_save = mc60_slugs( $subject );

		// (3) bulk apply → the existing-posts applier on the hierarchy row
		//     (authored first), which drains each post in reach.
		mc60_arm( $subject );
		$rows   = StorageFactory::get_instance()->get_kind_rules( OptionRuleStorage::KIND_TERM );
		$choice = RuleChoice::encode( OptionRuleStorage::KIND_TERM, 0, $rows[0] );
		ExistingPostsApplier::start_over( $choice );
		ExistingPostsApplier::run_batch( $choice );
		$by_bulk = mc60_slugs( $subject );

		WP_CLI::log( '[term write] ' . implode( ', ', $by_terms ) );
		WP_CLI::log( '[post save ] ' . implode( ', ', $by_save ) );
		WP_CLI::log( '[bulk apply] ' . implode( ', ', $by_bulk ) );

		mc_assert( '§60d  term write', $by_terms, array( 'harbor' ) );
		mc_assert( '§60e  post save == term write', $by_save, $by_terms );
		mc_assert( '§60f  bulk apply == term write', $by_bulk, $by_terms );
		break;

	// ------------------------------------------------- s1/s2: shutdown drain
	case 's1':
		mc_isolate( array( $HIER, $LR ) );
		mc60_author_order( array( $HIER, $LR ) );
		mc_reset_subject( $subject );
		wp_set_object_terms(
			$subject,
			array( mc_tid( 'topic-harbor' ), mc_tid( 'topic-inland' ) ),
			'mc_topic'
		);
		WP_CLI::log( '[s1] wrote {harbor, inland}; NOT draining — shutdown must. Now run s2.' );
		WP_CLI::log( '[s1] pre-shutdown state: ' . implode( ', ', mc60_slugs( $subject ) ) );
		break;

	case 's2':
		mc_assert(
			'§60g  the shutdown drain ran s1\'s pass',
			mc60_slugs( $subject ),
			array( 'harbor' )
		);
		break;

	// ------------------------------------------- level restriction: modes
	case 'retired-mode':
		mc_isolate( array( $LR ) );
		$base = mc_resolved_rules( mc_sweep_manifest() )[ $LR ][0];

		$run = function ( array $row ) use ( $subject, $LR ) {
			mc_write_rule_types( array( $LR => array( $row ) ) );
			mc60_arm( $subject );
			mc60_dispatcher()->run_pass( $subject );
			return mc60_slugs( $subject );
		};

		// {Harbor L3, Inland L2}: deepest keeps Harbor, shallowest keeps Inland.
		mc_assert( '§60h  deepest_only keeps the deepest', $run( array_merge( $base, array( 'restriction_mode' => 'deepest_only' ) ) ), array( 'harbor' ) );
		mc_assert( '§60i  shallowest_only keeps the shallowest', $run( array_merge( $base, array( 'restriction_mode' => 'shallowest_only' ) ) ), array( 'inland' ) );

		// "Keep ancestors" holds on a second pass: kept in deepest mode, ignored in shallowest.
		$keep = array( 'include_ancestors' => true );
		$run( array_merge( $base, $keep, array( 'restriction_mode' => 'deepest_only' ) ) );
		mc60_dispatcher()->run_pass( $subject );
		mc_assert( '§60l  deepest_only + ancestors is stable', mc60_slugs( $subject ), array( 'region', 'east', 'coastal', 'harbor' ) );
		$run( array_merge( $base, $keep, array( 'restriction_mode' => 'shallowest_only' ) ) );
		mc60_dispatcher()->run_pass( $subject );
		mc_assert( '§60m  shallowest_only + ancestors keeps the shallowest', mc60_slugs( $subject ), array( 'inland' ) );

		$absent = $base;
		unset( $absent['restriction_mode'] );
		$from_absent = $run( $absent );
		$from_retired = $run( array_merge( $base, array( 'restriction_mode' => 'one_per_level' ) ) );
		mc_assert( '§60j  absent mode = deepest (defined, no data loss)', $from_absent, array( 'harbor' ) );
		mc_assert( '§60k  stored one_per_level degrades like an absent mode', $from_retired, $from_absent );
		break;

	// -------------------------------------------------------------- restore
	case 'restore':
		// mc_restore() rewrites the kind lists themselves in the documented
		// KIND_TYPES order (#66 — they ARE the stored shape), so the
		// hand-authored order this sweep installed goes with them. No separate
		// drop is needed, and dropping the list would leave no rules at all.
		mc_restore( array( $subject ) );
		WP_CLI::log( '[restore] rules rebuilt from manifest, subject reset.' );
		break;

	default:
		WP_CLI::error( "Unknown step '{$step}'. Use: order | provoke | s1 | s2 | retired-mode | restore" );
}
