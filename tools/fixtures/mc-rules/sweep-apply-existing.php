<?php
/**
 * mc-rules — FW-16 04–06 existing-posts applier sweep.
 *
 * Proves on real posts what H13 group 13 can only read off the source: that
 * `ExistingPostsApplier::run_batch()` is a save's pass, provoked in bulk.
 *
 * ISOLATION. Every step authors BOTH kind lists itself through
 * `mc_write_ordered_rules()` (the format list empty unless the step needs it —
 * the manifest's title/slug rule would otherwise rename every mc_item the run
 * reaches, don't 6f(e)). A run reaches every post of its rule's post types, not
 * just the subject, so each step snapshots every mc_item / mc_section post
 * (terms, the raw `mc_topics` mirror meta, status, title, slug) before arming
 * and puts it all back after its assertions.
 *
 * STANDING DOWN AT THE END OF EACH EVAL. The run's handlers write ACF mirrors,
 * and each write marks its post for the shutdown drain — after the put-back,
 * with this step's rules still installed — which would re-pass the restored
 * posts. So every step ends with the pass off switch held down for the rest
 * of its request. The same reason arming and put-back write raw meta, not
 * `update_field()`.
 *
 * Usage (one step per eval, don't 6e):
 *   wp eval-file .../sweep-apply-existing.php enabled   # = re-save end state
 *   wp eval-file .../sweep-apply-existing.php disabled  # one-time run
 *   wp eval-file .../sweep-apply-existing.php stale     # refused, nothing written
 *   wp eval-file .../sweep-apply-existing.php off       # pass off → error
 *   wp eval-file .../sweep-apply-existing.php fanout    # propagation children
 *   wp eval-file .../sweep-apply-existing.php rpt       # draft dependent reached
 *   wp eval-file .../sweep-apply-existing.php revisions # a format run leaves none
 *   wp eval-file .../sweep-apply-existing.php limit     # limit N = exactly N, across batches
 *   wp eval-file .../sweep-apply-existing.php continue  # resumes by ID; below/above-cursor insert
 *   wp eval-file .../sweep-apply-existing.php restart   # start over; per-user run state
 *   wp eval-file .../sweep-apply-existing.php preview   # format preview: sample, writes nothing
 *   wp eval-file .../sweep-apply-existing.php first     # disabled row wins first match, preview + run
 *   wp eval-file .../sweep-apply-existing.php pterm     # term preview: count + posts; stale refused
 *   wp eval-file .../sweep-apply-existing.php pall      # All enabled: count, format sample
 *   wp eval-file .../sweep-apply-existing.php page      # Apply page buttons + Save, via REST
 *   wp eval-file .../sweep-apply-existing.php fields    # Computed field rule: preview diff, run fills its post type only
 *   wp eval-file .../sweep-apply-existing.php fcollide  # two Computed field rules on one field collide
 *   wp eval-file .../sweep-apply-existing.php fselfref  # self-reference advisory on the row; gone when fixed
 *   wp eval-file .../sweep-apply-existing.php restore
 *
 * @package Meta_Conductor
 */

require_once __DIR__ . '/sweep-lib.php';

use BWS\MetaConductor\Admin\ApplyPage;
use BWS\MetaConductor\Admin\WireframeBootstrap;
use BWS\MetaConductor\Core\ExistingPostsApplier;
use BWS\MetaConductor\Core\FormatDispatcher;
use BWS\MetaConductor\Core\RuleChoice;
use BWS\MetaConductor\Core\TermDispatcher;
use BWS\MetaConductor\Storage\OptionRuleStorage;
use BWS\MetaConductor\Storage\StorageFactory;

$step = $args[0] ?? 'enabled';

/** The live dispatcher, or bail — an unregistered one means no passes. */
function mcae_dispatcher() {
	$d = TermDispatcher::instance();
	if ( ! $d ) {
		WP_CLI::error( 'No registered TermDispatcher — the plugin did not boot one.' );
	}
	return $d;
}

/** Author the term list verbatim and empty the format list. */
function mcae_author( array $term_rows, array $format_rows = array() ) {
	mc_write_ordered_rules( $term_rows, OptionRuleStorage::KIND_TERM );
	mc_write_ordered_rules( $format_rows, OptionRuleStorage::KIND_FORMAT );
}

/** A `RuleChoice` value for the row at $pos, built as the page would build it. */
function mcae_choice( $kind, $pos ) {
	$rows = StorageFactory::get_instance()->get_kind_rules( $kind );
	return RuleChoice::encode( $kind, $pos, $rows[ $pos ] );
}

function mcae_hier_row( $enabled = true ) {
	return array(
		'type'                 => 'terms_from_term_hierarchy',
		'enabled'              => $enabled,
		'taxonomy'             => 'mc_topic',
		'post_types'           => array( 'mc_item' ),
		'inheritance_behavior' => 'ancestors',
		'inheritance_depth'    => 'all',
	);
}

/** Every fixture-type post, by ID. */
function mcae_fixture_posts() {
	return get_posts( array(
		'post_type'   => array( 'mc_item', 'mc_section' ),
		'post_status' => array( 'publish', 'draft', 'private', 'future', 'pending' ),
		'numberposts' => -1,
		'fields'      => 'ids',
	) );
}

/** Run $fn with passes stood down, then drop whatever it queued unrun. */
function mcae_quiet( callable $fn ) {
	add_filter( 'meta_conductor_acf_reapply_enabled', '__return_false', 99 );
	$fn();
	remove_filter( 'meta_conductor_acf_reapply_enabled', '__return_false', 99 );

	$d = mcae_dispatcher();
	$r = new ReflectionProperty( $d, 'dirty' );
	$r->setAccessible( true );
	$r->setValue( $d, array() );
}

/** Snapshot what a run can touch on every fixture-type post. */
function mcae_snapshot() {
	$snap = array();
	foreach ( mcae_fixture_posts() as $id ) {
		$p           = get_post( $id );
		$snap[ $id ] = array(
			'status'   => $p->post_status,
			'title'    => $p->post_title,
			'slug'     => $p->post_name,
			'mc_topic' => mc_terms( $id, 'mc_topic' ),
			'mc_flag'  => mc_terms( $id, 'mc_flag' ),
			'mirror'   => get_post_meta( $id, 'mc_topics', true ),
			'raw'      => get_post_meta( $id, '_bws_raw_title', true ),
			'applied'  => get_post_meta( $id, '_bws_applied_title', true ),
		);
	}
	return $snap;
}

/** Put a snapshot back, passes stood down. */
function mcae_put_back( array $snap ) {
	mc_repeat_skip(); // The posts go back to what they held before the pass.
	mcae_quiet( function () use ( $snap ) {
		foreach ( $snap as $id => $s ) {
			wp_update_post( array(
				'ID'          => $id,
				'post_status' => $s['status'],
				'post_title'  => $s['title'],
				'post_name'   => $s['slug'],
			) );
			wp_set_object_terms( $id, $s['mc_topic'], 'mc_topic' );
			wp_set_object_terms( $id, $s['mc_flag'], 'mc_flag' );
			update_post_meta( $id, 'mc_topics', $s['mirror'] );
			foreach ( array( '_bws_raw_title' => 'raw', '_bws_applied_title' => 'applied' ) as $key => $field ) {
				'' === $s[ $field ] ? delete_post_meta( $id, $key ) : update_post_meta( $id, $key, $s[ $field ] );
			}
		}
	} );
}

/** Set a post's own mc_topic terms in BOTH stores (native + raw mirror). */
function mcae_set_topics( $id, array $term_ids ) {
	wp_set_object_terms( $id, $term_ids, 'mc_topic' );
	update_post_meta( $id, 'mc_topics', array_map( 'strval', $term_ids ) );
}

/** Term slugs, sorted. */
function mcae_slugs( $id, $taxonomy = 'mc_topic' ) {
	$s = wp_get_object_terms( $id, $taxonomy, array( 'fields' => 'slugs' ) );
	if ( is_wp_error( $s ) ) {
		return array();
	}
	sort( $s );
	return $s;
}

/** Post IDs a result's report lists. */
function mcae_reported( array $result ) {
	$ids = array_map( 'intval', array_column( $result['rows'] ?? array(), 'post_id' ) );
	sort( $ids );
	return $ids;
}

/**
 * Arm a batching step: the hierarchical rule over mc_item, one post per batch
 * (a zero time box still passes one post), and every in-reach mc_item holding
 * Harbor alone, so "was this post passed" reads straight off its terms.
 *
 * @return int[] The rule's reach, ascending.
 */
function mcae_arm_batching( $harbor ) {
	mcae_author( array( mcae_hier_row() ) );
	add_filter( 'meta_conductor_apply_time_box', '__return_zero' );
	$reach = array_map( 'intval', get_posts( array(
		'post_type'   => 'mc_item',
		'post_status' => RuleChoice::DEFAULT_STATUSES,
		'numberposts' => -1,
		'fields'      => 'ids',
		'orderby'     => 'ID',
		'order'       => 'ASC',
	) ) );
	mcae_quiet( function () use ( $reach, $harbor ) {
		foreach ( $reach as $id ) {
			mcae_set_topics( $id, array( $harbor ) );
		}
	} );
	return $reach;
}

/** Reach posts the run has passed (Harbor expanded), ascending. */
function mcae_passed( array $ids ) {
	return array_values( array_filter( $ids, fn( $id ) => mcae_slugs( $id ) !== array( 'harbor' ) ) );
}

/** A title/slug row over mc_item that appends $suffix to the title. */
function mcae_title_row( $suffix, $enabled = true ) {
	return array(
		'type'          => 'title_slug_from_pattern',
		'enabled'       => $enabled,
		'name'          => 'Sweep apply-existing ' . $suffix,
		'post_type'     => 'mc_item',
		'title_pattern' => '{default_title} ' . $suffix,
	);
}

/** A Computed field row over mc_item writing the fixture's text target. */
function mcae_field_row( array $over = array() ) {
	return array_merge( array(
		'type'         => 'field_from_pattern',
		'enabled'      => true,
		'name'         => 'Sweep apply-existing display',
		'post_types'   => array( 'mc_item' ),
		'target_field' => 'field_mc_cf_display',
		'pattern'      => '{meta:mc_cf_first} {meta:mc_cf_last}',
		'output'       => 'text',
	), $over );
}

/** A stored meta value read past the object cache; null when the key is absent. */
function mcae_meta( $post_id, $name ) {
	wp_cache_delete( $post_id, 'post_meta' );
	return metadata_exists( 'post', $post_id, $name ) ? (string) get_post_meta( $post_id, $name, true ) : null;
}

/** Every fixture-type post row and all their meta, hashed — "byte-identical". */
function mcae_digest() {
	global $wpdb;
	$ids = implode( ',', array_map( 'intval', mcae_fixture_posts() ) );
	return md5( serialize( array(
		$wpdb->get_results( "SELECT * FROM {$wpdb->posts} WHERE ID IN ($ids) ORDER BY ID", ARRAY_A ),
		$wpdb->get_results( "SELECT * FROM {$wpdb->postmeta} WHERE post_id IN ($ids) ORDER BY meta_id", ARRAY_A ),
	) ) );
}

/** Whether every report / sample row's resulting title ends in $suffix (and there is one). */
function mcae_titled( array $rows, $suffix ) {
	return array() !== $rows
		&& array() === array_filter( $rows, fn( $r ) => ! str_ends_with( (string) ( $r['title'][1] ?? '' ), ' ' . $suffix ) );
}

/** Post IDs a preview sample / list shows, in its order. */
function mcae_shown( array $rows ) {
	return array_map( 'intval', array_column( $rows, 'post_id' ) );
}

/**
 * Whether a preview shows exactly the $n newest mc_item posts in reach, in
 * that order. A bool, because mc_assert() sorts arrays before comparing.
 */
function mcae_shows_newest( array $shown, $n ) {
	$reach = array_map( 'intval', get_posts( array(
		'post_type'   => 'mc_item',
		'post_status' => RuleChoice::DEFAULT_STATUSES,
		'numberposts' => -1,
		'fields'      => 'ids',
	) ) );
	rsort( $reach );
	return array_slice( $reach, 0, $n ) === $shown;
}

$pass = 0;
$fail = 0;
$t    = function ( $label, $got, $want ) use ( &$pass, &$fail ) {
	if ( mc_assert( $label, $got, $want ) ) {
		$pass++;
	} else {
		$fail++;
	}
};

$solo     = mc_pid( 'item-solo-a' );
$harbor   = mc_tid( 'topic-harbor' );
$expected = array( 'coastal', 'east', 'harbor', 'region' );
if ( ! $solo || ! $harbor ) {
	WP_CLI::error( 'Fixture item-solo-a / topic-harbor not found — seed mc-rules first.' );
}

switch ( $step ) {

	// ------------------------------------------------------------- enabled
	// The headline: an enabled rule applied to a post that predates it ends in
	// the state a re-save of that post would.
	case 'enabled':
		$snap = mcae_snapshot();
		mcae_author( array( mcae_hier_row() ) );

		mcae_quiet( function () use ( $solo, $harbor ) {
			mc_reset_subject( $solo );
			mcae_set_topics( $solo, array( $harbor ) );
		} );
		$result  = ExistingPostsApplier::run_batch( mcae_choice( OptionRuleStorage::KIND_TERM, 0 ) );
		$by_bulk = mcae_slugs( $solo );
		WP_CLI::log( '[bulk] ' . $result['message'] );

		mcae_put_back( $snap );
		mcae_quiet( function () use ( $solo, $harbor ) {
			mc_reset_subject( $solo );
			mcae_set_topics( $solo, array( $harbor ) );
		} );
		wp_update_post( array( 'ID' => $solo ) );
		mcae_dispatcher()->drain();
		$by_save = mcae_slugs( $solo );

		$t( '§ae1 run reports success', $result['status'], 'success' );
		$t( '§ae1 bulk applies the rule', $by_bulk, $expected );
		$t( '§ae1 bulk == re-save', $by_bulk, $by_save );
		$t( '§ae1 the subject is in the report', in_array( $solo, mcae_reported( $result ), true ), true );

		$row = current( array_filter( $result['rows'], fn( $r ) => (int) $r['post_id'] === (int) $solo ) );
		$t( '§ae1 report lists the terms added', $row['terms']['mc_topic']['added'] ?? array(), array( 'Coastal', 'East', 'Region' ) );

		mcae_put_back( $snap );
		break;

	// ------------------------------------------------------------ disabled
	// A one-time run: a disabled row runs for the batch only. Storage never
	// changes, and a later save neither maintains nor undoes the effect.
	case 'disabled':
		$snap = mcae_snapshot();
		mcae_author( array( mcae_hier_row( false ) ) );
		$stored = get_option( mc_sweep_option() );

		mcae_quiet( function () use ( $solo, $harbor ) {
			mc_reset_subject( $solo );
			mcae_set_topics( $solo, array( $harbor ) );
		} );
		$result = ExistingPostsApplier::run_batch( mcae_choice( OptionRuleStorage::KIND_TERM, 0 ) );

		$included = new ReflectionProperty( TermDispatcher::class, 'included' );
		$included->setAccessible( true );

		$t( '§ae2 the disabled row ran', mcae_slugs( $solo ), $expected );
		$t( '§ae2 storage untouched', get_option( mc_sweep_option() ) === $stored, true );
		$t( '§ae2 override cleared after the batch', $included->getValue(), null );

		// A later save does not undo it…
		wp_update_post( array( 'ID' => $solo ) );
		mcae_dispatcher()->drain();
		$t( '§ae2 a later save does not undo it', mcae_slugs( $solo ), $expected );

		// …and a later term edit is not re-expanded.
		wp_set_object_terms( $solo, array( mc_tid( 'topic-inland' ) ), 'mc_topic' );
		mcae_dispatcher()->drain();
		$t( '§ae2 a later edit is not re-applied', mcae_slugs( $solo ), array( 'inland' ) );

		mcae_put_back( $snap );
		break;

	// --------------------------------------------------------------- stale
	case 'stale':
		$snap = mcae_snapshot();
		mcae_author( array( mcae_hier_row() ) );
		$choice = mcae_choice( OptionRuleStorage::KIND_TERM, 0 );

		// The row is edited after the page built the dropdown.
		$edited                      = mcae_hier_row();
		$edited['inheritance_depth'] = 'immediate';
		mcae_author( array( $edited ) );

		mcae_quiet( function () use ( $solo, $harbor ) {
			mc_reset_subject( $solo );
			mcae_set_topics( $solo, array( $harbor ) );
		} );
		$result = ExistingPostsApplier::run_batch( $choice );

		$t( '§ae3 a stale choice is refused', $result['status'], 'error' );
		$t( '§ae3 …asking for a reload', false !== strpos( $result['message'], 'reload' ), true );
		$t( '§ae3 …and nothing is written', mcae_slugs( $solo ), array( 'harbor' ) );

		mcae_put_back( $snap );
		break;

	// ----------------------------------------------------------------- off
	case 'off':
		$snap = mcae_snapshot();
		mcae_author( array( mcae_hier_row() ) );

		mcae_quiet( function () use ( $solo, $harbor ) {
			mc_reset_subject( $solo );
			mcae_set_topics( $solo, array( $harbor ) );
		} );
		add_filter( 'meta_conductor_term_pass_enabled', '__return_false' );
		$result = ExistingPostsApplier::run_batch( mcae_choice( OptionRuleStorage::KIND_TERM, 0 ) );
		remove_filter( 'meta_conductor_term_pass_enabled', '__return_false' );

		WP_CLI::log( '[off] ' . $result['message'] );
		$t( '§ae4 a switched-off pass is an error, not "done"', $result['status'], 'error' );
		$t( '§ae4 …and nothing is written', mcae_slugs( $solo ), array( 'harbor' ) );

		mcae_put_back( $snap );
		break;

	// -------------------------------------------------------------- fanout
	// The chosen rule (related, publish-only) reaches the published grand; the
	// draft chain below it is outside the reach and is reconciled by
	// propagation's fan-out, drained in the same batch — and not reported.
	case 'fanout':
		$chain = array(
			'grand'  => mc_pid( 'section-grand' ),
			'parent' => mc_pid( 'section-parent' ),
			'child'  => mc_pid( 'section-child' ),
			'draft'  => mc_pid( 'section-draft' ),
		);
		$west  = mc_tid( 'topic-west' );
		$snap  = mcae_snapshot();

		mcae_author( array(
			array(
				'type'              => 'terms_from_related_post',
				'relationship'      => 'parent',
				'enabled'           => true,
				'taxonomy'          => 'mc_topic',
				'post_types'        => array( 'mc_section' ),
				'conflict_handling' => 'merge',
			),
			array(
				'type'            => 'terms_from_trigger_term',
				'enabled'         => true,
				'post_types'      => array( 'mc_section' ),
				'post_status'     => array( 'publish' ),
				'trigger_type'    => 'term',
				'trigger_term_id' => array( $west ),
				'target_term_id'  => mc_tid( 'topic-featured' ),
				'bidirectional'   => false,
			),
		) );

		mcae_quiet( function () use ( $chain, $west ) {
			foreach ( $chain as $id ) {
				mcae_set_topics( $id, array() );
			}
			mcae_set_topics( $chain['grand'], array( $west ) );
			wp_update_post( array( 'ID' => $chain['parent'], 'post_status' => 'draft' ) );
			wp_update_post( array( 'ID' => $chain['child'], 'post_status' => 'draft' ) );
		} );

		$result = ExistingPostsApplier::run_batch( mcae_choice( OptionRuleStorage::KIND_TERM, 1 ) );
		WP_CLI::log( '[fanout] ' . $result['message'] );

		foreach ( $chain as $name => $id ) {
			$t( "§ae5 $name holds West + Featured", mcae_slugs( $id ), array( 'featured', 'west' ) );
		}
		// Other published mc_section posts may legitimately change too (any
		// that already hold West), so assert the chain, not the whole report.
		$t( '§ae5 the grand is reported', in_array( (int) $chain['grand'], mcae_reported( $result ), true ), true );
		$t( '§ae5 the fan-out-only chain is not',
			array_values( array_intersect( array( $chain['parent'], $chain['child'], $chain['draft'] ), mcae_reported( $result ) ) ),
			array()
		);
		$t( '§ae5 the report says fan-out is not listed', false !== strpos( $result['note'] ?? '', 'fan-out' ), true );

		mcae_put_back( $snap );
		break;

	// ----------------------------------------------------------------- rpt
	// related_post_terms' post_status gates the SOURCE, so a draft dependent
	// of a published source is inside the reach (don't 6e(b)).
	case 'rpt':
		$beta   = mc_pid( 'item-beta' );
		$holder = mc_pid( 'section-holder' );
		// The step asserts the dependent takes the SOURCE's terms, so the source must
		// have the seeded ones. An earlier sweep can leave the holder empty, and an
		// empty source makes the assertion pass-through and the report empty. Set
		// before the snapshot so the final restore keeps the seeded state.
		mcae_quiet( function () use ( $holder ) {
			mcae_set_topics( $holder, array( mc_tid( 'topic-coastal' ), mc_tid( 'topic-east' ) ) );
		} );
		$snap   = mcae_snapshot();

		mcae_author( array(
			array(
				'type'                   => 'terms_from_related_post',
				'relationship'                   => 'acf',
				'enabled'                => true,
				'acf_field_name'         => 'mc_section:mc_related_items:field_mc_related_items',
				'reverse_acf_field_name' => 'mc_item:mc_parent_section:field_mc_parent_section',
				'holder_role'            => 'source',
				'taxonomy'               => 'mc_topic',
				'conflict_handling'           => 'replace',
				'post_status'            => array( 'publish' ),
			),
		) );

		mcae_quiet( function () use ( $beta ) {
			mcae_set_topics( $beta, array() );
			wp_update_post( array( 'ID' => $beta, 'post_status' => 'draft' ) );
		} );
		$t( '§ae6 precondition: source published', get_post_status( $holder ), 'publish' );

		$result = ExistingPostsApplier::run_batch( mcae_choice( OptionRuleStorage::KIND_TERM, 0 ) );
		WP_CLI::log( '[rpt] ' . $result['message'] );

		$t( '§ae6 draft dependent takes the source terms', mcae_slugs( $beta ), mcae_slugs( $holder ) );
		$t( '§ae6 …and is reported', in_array( (int) $beta, mcae_reported( $result ), true ), true );

		mcae_put_back( $snap );
		break;

	// ----------------------------------------------------------- revisions
	// A format run rewrites post rows, and wp_update_post() would leave one
	// revision per post. The fixture types do not support revisions, so the
	// step turns support on for this request — otherwise the check is vacuous.
	case 'revisions':
		add_post_type_support( 'mc_item', 'revisions' );
		$snap   = mcae_snapshot();
		$count  = function () {
			$n = 0;
			foreach ( get_posts( array( 'post_type' => 'mc_item', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $id ) {
				$n += count( wp_get_post_revisions( $id, array( 'fields' => 'ids' ) ) );
			}
			return $n;
		};

		mcae_author( array(), array( mcae_title_row( 'AE' ) ) );

		$before = $count();
		$result = ExistingPostsApplier::run_batch( mcae_choice( OptionRuleStorage::KIND_FORMAT, 0 ) );
		WP_CLI::log( '[revisions] ' . $result['message'] );

		$t( '§ae7 the format run changed posts', $result['changed'] > 0, true );
		$t( '§ae7 …and created no revisions', $count(), $before );

		mcae_put_back( $snap );
		foreach ( array_keys( $snap ) as $id ) {
			foreach ( wp_get_post_revisions( $id, array( 'fields' => 'ids' ) ) as $rev ) {
				wp_delete_post_revision( $rev );
			}
		}
		break;

	// --------------------------------------------------------------- limit
	// A limit caps the run at exactly N posts in total, across batches.
	case 'limit':
		$snap   = mcae_snapshot();
		$reach  = mcae_arm_batching( $harbor );
		$choice = mcae_choice( OptionRuleStorage::KIND_TERM, 0 );
		ExistingPostsApplier::start_over( $choice );

		$first  = ExistingPostsApplier::run_batch( $choice, 3 );
		$second = ExistingPostsApplier::run_batch( $choice, 99 ); // a Continue: the run's own limit holds
		$third  = ExistingPostsApplier::run_batch( $choice );
		WP_CLI::log( '[limit] ' . $third['message'] );

		$t( '§ae8 batch 1 passes one post', array( $first['processed'], $first['done'] ), array( 1, false ) );
		$t( '§ae8 total is the limit', $first['total'], 3 );
		$t( '§ae8 batch 2 continues', array( $second['processed'], $second['done'] ), array( 2, false ) );
		$t( '§ae8 batch 3 completes at N', array( $third['processed'], $third['done'] ), array( 3, true ) );
		$t( '§ae8 exactly the first N posts were passed', mcae_passed( $reach ), array_slice( $reach, 0, 3 ) );
		$t( '§ae8 changed accumulates across batches', $third['changed'], 3 );
		$t( '§ae8 the sample fills across batches', mcae_reported( $third ), array_slice( $reach, 0, 3 ) );

		// Completion deleted the run state: the next batch starts a fresh run.
		mcae_quiet( function () use ( $reach, $harbor ) {
			mcae_set_topics( $reach[0], array( $harbor ) );
		} );
		$fresh = ExistingPostsApplier::run_batch( $choice );
		$t( '§ae8 a completed run starts afresh', array( $fresh['processed'], $fresh['total'] ), array( 1, count( $reach ) ) );
		ExistingPostsApplier::start_over( $choice );

		mcae_put_back( $snap );
		break;

	// ------------------------------------------------------------ continue
	// Continue resumes by ID: a post created between batches below the cursor
	// is never passed, one above it is, and total stays what it was at start.
	case 'continue':
		$snap = mcae_snapshot();

		// The step needs a free ID inside the reach, below its second-to-last
		// post. A fresh seed has none (its items are contiguous), so make one:
		// three items with a deleted filler between the first two.
		$hole = array();
		mcae_quiet( function () use ( &$hole ) {
			foreach ( array( 'x', 'filler', 'y', 'z' ) as $name ) {
				$hole[ $name ] = wp_insert_post( array(
					'post_type'   => 'filler' === $name ? 'post' : 'mc_item',
					'post_status' => 'publish',
					'post_title'  => "Sweep AE hole $name",
				) );
			}
			wp_delete_post( $hole['filler'], true );
			unset( $hole['filler'] );
		} );

		$reach  = mcae_arm_batching( $harbor );
		$choice = mcae_choice( OptionRuleStorage::KIND_TERM, 0 );
		ExistingPostsApplier::start_over( $choice );

		$first = ExistingPostsApplier::run_batch( $choice );
		$t( '§ae9 batch 1 passes the lowest ID only', mcae_passed( $reach ), array( $reach[0] ) );
		$second = ExistingPostsApplier::run_batch( $choice );
		$t( '§ae9 batch 2 resumes at the next ID', mcae_passed( $reach ), array_slice( $reach, 0, 2 ) );

		// The highest free ID below the reach's second-to-last post; run on
		// until the cursor is past it. Searching below the LAST post instead
		// lands in the gap right under it whenever one exists, and passing
		// that one post finishes the run.
		$below = 0;
		for ( $id = $reach[ count( $reach ) - 2 ] - 1; $id > $reach[0]; $id-- ) {
			if ( ! get_post( $id ) ) {
				$below = $id;
				break;
			}
		}
		$t( '§ae9 precondition: a free ID inside the reach', $below > 0, true );
		$last = $second;
		while ( ! $last['done'] && max( mcae_passed( $reach ) ) < $below ) {
			$last = ExistingPostsApplier::run_batch( $choice );
		}
		$t( '§ae9 precondition: the run is mid-way', $last['done'], false );

		$added = array();
		mcae_quiet( function () use ( $below, $harbor, &$added ) {
			foreach ( array( 'below' => $below, 'above' => 0 ) as $name => $import ) {
				$added[ $name ] = wp_insert_post( array(
					'post_type'   => 'mc_item',
					'post_status' => 'publish',
					'post_title'  => "Sweep AE $name",
					'import_id'   => $import,
				) );
				mcae_set_topics( $added[ $name ], array( $harbor ) );
			}
		} );
		$t( '§ae9 the below post landed below the cursor', $added['below'], $below );

		for ( $i = 0; $i < 50 && ! $last['done']; $i++ ) {
			$last = ExistingPostsApplier::run_batch( $choice );
		}
		WP_CLI::log( '[continue] ' . $last['message'] );

		$t( '§ae9 batch 2 counted two', $second['processed'], 2 );
		$t( '§ae9 total counted once, at the start', array( $first['total'], $last['total'] ), array( count( $reach ), count( $reach ) ) );
		$t( '§ae9 every original post passed', mcae_passed( $reach ), $reach );
		$t( '§ae9 the post below the cursor was not passed', mcae_slugs( $added['below'] ), array( 'harbor' ) );
		$t( '§ae9 the post above it was', mcae_slugs( $added['above'] ), $expected );
		$t( '§ae9 processed counts the run, not the batch', $last['processed'], count( $reach ) + 1 );
		$t( '§ae9 changed accumulates across batches', $last['changed'], count( $reach ) + 1 );
		$t( '§ae9 the sample fills to the cap across batches', count( $last['rows'] ), min( ExistingPostsApplier::REPORT_ROWS, count( $reach ) + 1 ) );

		foreach ( array_merge( array_values( $added ), array_values( $hole ) ) as $id ) {
			wp_delete_post( $id, true );
		}
		mcae_put_back( $snap );
		break;

	// ------------------------------------------------------------ restart
	// Start over discards progress: the next batch passes the first post again.
	case 'restart':
		$snap   = mcae_snapshot();
		$reach  = mcae_arm_batching( $harbor );
		$choice = mcae_choice( OptionRuleStorage::KIND_TERM, 0 );
		ExistingPostsApplier::start_over( $choice );

		ExistingPostsApplier::run_batch( $choice );
		mcae_quiet( function () use ( $reach, $harbor ) {
			mcae_set_topics( $reach[0], array( $harbor ) );
		} );

		ExistingPostsApplier::start_over( $choice );
		$again = ExistingPostsApplier::run_batch( $choice );

		$t( '§ae10 start over restarts from the first post', mcae_passed( $reach ), array( $reach[0] ) );
		$t( '§ae10 …with fresh counts', array( $again['processed'], $again['changed'] ), array( 1, 1 ) );

		// Another user's run of the same choice is its own.
		$user = wp_get_current_user()->ID;
		wp_set_current_user( $user + 1 );
		$other = ExistingPostsApplier::run_batch( $choice );
		ExistingPostsApplier::start_over( $choice );
		wp_set_current_user( $user );
		$t( '§ae10 another user gets separate run state', $other['processed'], 1 );

		ExistingPostsApplier::start_over( $choice );
		mcae_put_back( $snap );
		break;

	// ------------------------------------------------------------- preview
	// A format preview shows the pass's result on the newest posts in reach
	// and writes nothing: post rows and every meta row, `_bws_raw_title`
	// included, hash the same before and after.
	case 'preview':
		$snap   = mcae_snapshot();
		mcae_author( array(), array( mcae_title_row( 'PV' ) ) );

		$digest = mcae_digest();
		$result = ExistingPostsApplier::preview( mcae_choice( OptionRuleStorage::KIND_FORMAT, 0 ) );
		$shown  = mcae_shown( $result['sample'] );
		WP_CLI::log( '[preview] ' . $result['message'] );

		$t( '§ae11 preview succeeds', $result['status'], 'success' );
		$t( '§ae11 samples min(5, reach) posts', count( $shown ), min( ExistingPostsApplier::PREVIEW_SAMPLE, $result['total'] ) );
		$t( '§ae11 …the newest in reach, newest first', mcae_shows_newest( $shown, ExistingPostsApplier::PREVIEW_SAMPLE ), true );
		$t( '§ae11 shows the resulting title', mcae_titled( $result['sample'], 'PV' ), true );
		$t( '§ae11 carries the uniqueness / terms note', '' !== $result['note'], true );
		$t( '§ae11 post rows + meta byte-identical', mcae_digest(), $digest );

		mcae_put_back( $snap );
		break;

	// --------------------------------------------------------------- first
	// A disabled title/slug row ordered before an enabled one wins first match
	// — in the preview AND in the run — and storage never changes.
	case 'first':
		$snap   = mcae_snapshot();
		mcae_author( array(), array( mcae_title_row( 'FIRST', false ), mcae_title_row( 'SECOND' ) ) );
		$stored = get_option( mc_sweep_option() );

		$pv_off = ExistingPostsApplier::preview( mcae_choice( OptionRuleStorage::KIND_FORMAT, 0 ) );
		$pv_on  = ExistingPostsApplier::preview( mcae_choice( OptionRuleStorage::KIND_FORMAT, 1 ) );
		$run    = ExistingPostsApplier::run_batch( mcae_choice( OptionRuleStorage::KIND_FORMAT, 0 ) );
		WP_CLI::log( '[first] ' . $run['message'] );
		mc_repeat_skip(); // The run was the disabled row's; a pass runs the enabled one.

		$t( '§ae12 preview of the disabled row: it wins first match', mcae_titled( $pv_off['sample'], 'FIRST' ), true );
		$t( '§ae12 preview of the enabled row: the disabled one sits out', mcae_titled( $pv_on['sample'], 'SECOND' ), true );
		$t( '§ae12 run of the disabled row: it wins first match', mcae_titled( $run['rows'], 'FIRST' ), true );

		// The override is gone once the run returns: a pass now computes the
		// enabled row, as a save would.
		$later = FormatDispatcher::instance()->compute( mcae_shown( $run['rows'] )[0] );
		$t( '§ae12 …and a later pass runs the enabled row', str_ends_with( $later['after']['post_title'], ' SECOND' ), true );
		$t( '§ae12 rules storage unchanged', get_option( mc_sweep_option() ), $stored );

		mcae_put_back( $snap );
		break;

	// --------------------------------------------------------------- pterm
	// A term preview is the size of the run plus the newest posts in reach,
	// with edit links; no dry run (FW-32), no writes. A stale choice is
	// refused as a run refuses it.
	case 'pterm':
		$snap = mcae_snapshot();
		mcae_author( array( mcae_hier_row() ) );
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		wp_set_current_user( (int) $admins[0] );
		$reach = get_posts( array(
			'post_type'   => 'mc_item',
			'post_status' => RuleChoice::DEFAULT_STATUSES,
			'numberposts' => -1,
			'fields'      => 'ids',
		) );

		$choice = mcae_choice( OptionRuleStorage::KIND_TERM, 0 );
		$digest = mcae_digest();
		$result = ExistingPostsApplier::preview( $choice );
		$shown  = mcae_shown( $result['posts'] );
		WP_CLI::log( '[pterm] ' . $result['message'] );

		$t( '§ae13 total = the rule\'s reach', $result['total'], count( $reach ) );
		$t( '§ae13 lists min(10, reach) posts', count( $shown ), min( ExistingPostsApplier::PREVIEW_POSTS, count( $reach ) ) );
		$t( '§ae13 …the newest in reach, newest first', mcae_shows_newest( $shown, ExistingPostsApplier::PREVIEW_POSTS ), true );
		$t( '§ae13 …with titles and edit links', array_filter( $result['posts'], fn( $p ) => '' === $p['title'] || false === strpos( $p['edit_link'], 'post=' . $p['post_id'] ) ), array() );
		$t( '§ae13 no format sample', $result['sample'], array() );
		$t( '§ae13 nothing written', mcae_digest(), $digest );

		$edited                      = mcae_hier_row();
		$edited['inheritance_depth'] = 'immediate';
		mcae_author( array( $edited ) );
		$stale = ExistingPostsApplier::preview( $choice );
		$t( '§ae13 stale choice refused, asking reload', array( $stale['status'], false !== strpos( $stale['message'], 'reload' ) ), array( 'error', true ) );

		mcae_put_back( $snap );
		break;

	// ---------------------------------------------------------------- pall
	// "All enabled rules": the count, plus the format sample only while a
	// format rule is enabled.
	case 'pall':
		$snap = mcae_snapshot();
		mcae_author( array( mcae_hier_row() ), array( mcae_title_row( 'ALL' ) ) );
		$digest = mcae_digest();
		$with   = ExistingPostsApplier::preview( RuleChoice::ALL_ENABLED );
		mcae_author( array( mcae_hier_row() ), array( mcae_title_row( 'ALL', false ) ) );
		$without = ExistingPostsApplier::preview( RuleChoice::ALL_ENABLED );
		WP_CLI::log( '[pall] ' . $with['message'] );

		$t( '§ae14 counts the union reach', $with['total'] > 0, true );
		$t( '§ae14 samples the enabled format rule', mcae_titled( $with['sample'], 'ALL' ), true );
		$t( '§ae14 lists no term posts', $with['posts'], array() );
		$t( '§ae14 a disabled format rule gives no sample', $without['sample'], array() );
		$t( '§ae14 …and the same count', $without['total'], $with['total'] );
		$t( '§ae14 nothing written', mcae_digest(), $digest );

		mcae_put_back( $snap );
		break;

	// ---------------------------------------------------------------- page
	// The Apply page, end to end through Wireframe's REST routes: each button's
	// action filter for a term choice, a format choice and "All enabled rules",
	// and a Save that persists only the page's own values (FW-16 08).
	case 'page':
		$snap = mcae_snapshot();
		mcae_author( array( mcae_hier_row( false ) ), array( mcae_title_row( 'PG' ) ) );
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		wp_set_current_user( (int) $admins[0] );
		mcae_quiet( function () use ( $solo, $harbor ) {
			mc_reset_subject( $solo );
			mcae_set_topics( $solo, array( $harbor ) );
		} );

		// Boot Wireframe as a REST request would; CLI skips it.
		$_SERVER['REQUEST_URI'] = '/' . rest_get_url_prefix() . '/bws-meta-conductor/v1/';
		WireframeBootstrap::boot();
		if ( did_action( 'rest_api_init' ) ) {
			\Wireframe\Rest\SettingsController::register();
			\Wireframe\Rest\ActionController::register();
		}
		$page = current( array_filter( \Wireframe\App::pages(), fn( $p ) => ApplyPage::PAGE_ID === $p['page_id'] ) );
		$t( '§ae15 page registered under the menu, own option key',
			array( $page['parent'] ?? '', $page['option_key'] ?? '' ),
			array( 'meta-conductor', ApplyPage::OPTION_KEY ) );

		// The submenu, its render callback and the page's settings read, with
		// any notice raised from this plugin's files counted.
		$notices = array();
		set_error_handler( function ( $no, $str, $file ) use ( &$notices ) {
			if ( false !== strpos( $file, 'meta-conductor' ) ) {
				$notices[] = $str;
			}
			return false;
		} );
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		do_action( 'admin_menu' );
		global $submenu;
		ob_start();
		do_action( get_plugin_page_hookname( 'meta-conductor-apply', 'meta-conductor' ) );
		$rendered = ob_get_clean();
		$got      = rest_do_request( new WP_REST_Request( 'GET', '/bws-meta-conductor/v1/settings/apply' ) )->get_data();
		restore_error_handler();
		$t( '§ae15 the submenu is under Meta Conductor', in_array( 'meta-conductor-apply', array_column( $submenu['meta-conductor'] ?? array(), 2 ), true ), true );
		$t( '§ae15 the page renders', '' !== $rendered, true );
		$t( '§ae15 settings read carries choice + limit', array_keys( $got['values'] ?? array() ), array( 'choice', 'limit', 'run' ) );
		$t( '§ae15 no PHP notices from this plugin', $notices, array() );

		$rest = function ( $route, array $body ) {
			$req = new WP_REST_Request( 'POST', '/bws-meta-conductor/v1/' . $route );
			$req->set_header( 'content-type', 'application/json' );
			$req->set_body( wp_json_encode( $body ) );
			return rest_do_request( $req )->get_data();
		};
		$act = fn( $button, $choice, $limit = 0 ) => $rest( 'action/apply/run/' . $button, array( 'values' => array( 'choice' => $choice, 'limit' => $limit ) ) );

		$term   = mcae_choice( OptionRuleStorage::KIND_TERM, 0 );
		$format = mcae_choice( OptionRuleStorage::KIND_FORMAT, 0 );
		$stored = get_option( mc_sweep_option() );
		ExistingPostsApplier::start_over( $term );

		$t( '§ae15 no choice → choose first', $act( 'preview', '' )['status'], 'error' );

		$digest = mcae_digest();
		$pv     = array( $act( 'preview', $term ), $act( 'preview', $format ), $act( 'preview', RuleChoice::ALL_ENABLED ) );
		$t( '§ae15 previews succeed (term, format, all)', array_column( $pv, 'status' ), array( 'success', 'success', 'success' ) );
		$t( '§ae15 term preview lists posts with edit links', false !== strpos( $pv[0]['html'], 'post.php?post=' ), true );
		$t( '§ae15 format preview shows the resulting title', false !== strpos( $pv[1]['html'], ' PG' ), true );
		$t( '§ae15 previews write nothing', mcae_digest(), $digest );

		$t( '§ae15 Continue with no run in progress is refused', $act( 'continue', $term )['status'], 'error' );

		// One post per batch, so Apply leaves a run for Continue to finish.
		add_filter( 'meta_conductor_apply_time_box', '__return_zero' );
		$first = $act( 'apply', $term );
		$t( '§ae15 a partial batch is info, offering Continue', array( $first['status'], false !== strpos( $first['html'], 'Continue' ) ), array( 'info', true ) );
		$last = $first;
		for ( $i = 0; $i < 50 && 'info' === $last['status']; $i++ ) {
			$last = $act( 'continue', $term );
		}
		WP_CLI::log( '[page] ' . $last['message'] );
		$t( '§ae15 Continue drives the run to done', array( $last['status'], false !== strpos( $last['html'], 'Run complete' ) ), array( 'success', true ) );
		$t( '§ae15 the disabled term row ran once', mcae_slugs( $solo ), $expected );
		$t( '§ae15 the report carries the fan-out caveat', false !== strpos( $last['html'], 'fan-out' ), true );
		$t( '§ae15 rules storage unchanged', get_option( mc_sweep_option() ), $stored );
		remove_filter( 'meta_conductor_apply_time_box', '__return_zero' );

		$fmt = $act( 'apply', $format, 1 );
		$t( '§ae15 format apply with limit 1', array( $fmt['status'], false !== strpos( $fmt['message'], '1 / 1' ) ), array( 'success', true ) );
		$all = $act( 'apply', RuleChoice::ALL_ENABLED, 1 );
		$t( '§ae15 All enabled rules apply', array( $all['status'], false !== strpos( $all['message'], '1 / 1' ) ), array( 'success', true ) );

		$act( 'apply', $term, 1 );
		ExistingPostsApplier::start_over( $term );
		add_filter( 'meta_conductor_apply_time_box', '__return_zero' );
		$act( 'apply', $term );
		remove_filter( 'meta_conductor_apply_time_box', '__return_zero' );
		$t( '§ae15 Start over clears the run', array( $act( 'start_over', $term )['status'], ExistingPostsApplier::in_progress( $term ) ), array( 'success', false ) );

		add_filter( 'meta_conductor_term_pass_enabled', '__return_false' );
		$off = $act( 'apply', $term );
		remove_filter( 'meta_conductor_term_pass_enabled', '__return_false' );
		$t( '§ae15 passes off → a clear error, never done', array( $off['status'], false !== strpos( $off['message'], 'switched off' ) ), array( 'error', true ) );

		$edited                      = mcae_hier_row( false );
		$edited['inheritance_depth'] = 'immediate';
		mcae_author( array( $edited ), array( mcae_title_row( 'PG' ) ) );
		$stale = $act( 'apply', $term );
		$t( '§ae15 stale choice → reload', array( $stale['status'], false !== strpos( $stale['message'], 'reload' ) ), array( 'error', true ) );

		// Save posts a rule key too; only the page's own fields persist.
		$stored = get_option( mc_sweep_option() );
		$saved  = $rest( 'settings/apply', array( 'choice' => $term, 'limit' => 3, 'term_rules' => array() ) );
		$t( '§ae15 Save persists only choice + limit', array( ! empty( $saved['success'] ), get_option( ApplyPage::OPTION_KEY ) ), array( true, array( 'choice' => $term, 'limit' => 3 ) ) );
		$t( '§ae15 Save changes no rule', get_option( mc_sweep_option() ), $stored );

		delete_option( ApplyPage::OPTION_KEY );
		mcae_put_back( $snap );
		break;

	// -------------------------------------------------------------- fields
	// A Computed field rule through Apply to Existing (FW-4): the preview shows
	// the field diff and writes nothing; a run fills the existing posts of the
	// rule's post type, touches no other type, and a second run changes nothing.
	case 'fields':
		$snap    = mcae_snapshot();
		$subject = mc_pid( 'item-computed' );
		$control = mc_pid( 'section-holder' );
		mcae_author( array(), array( mcae_field_row() ) );
		mcae_quiet( function () use ( $subject, $control ) {
			foreach ( array( 'mc_cf_display', '_mc_cf_display' ) as $key ) {
				delete_post_meta( $subject, $key );
				delete_post_meta( $control, $key );
			}
			update_post_meta( $control, 'mc_cf_first', 'Grace' );
		} );

		$choice = mcae_choice( OptionRuleStorage::KIND_FORMAT, 0 );
		$digest = mcae_digest();
		$pv     = ExistingPostsApplier::preview( $choice );
		$shown  = mcae_shown( $pv['sample'] );
		$entry  = current( array_filter( $pv['sample'], fn( $r ) => (int) $r['post_id'] === (int) $subject ) );

		$t( '§ae16 preview succeeds', $pv['status'], 'success' );
		$t( '§ae16 precondition: the subject is in the sample', in_array( $subject, $shown, true ), true );
		$t( '§ae16 the sample shows the field diff', $entry['fields'] ?? null, array( 'mc_cf_display' => array( '', 'Ada Lovelace' ) ) );
		$t( '§ae16 a post whose value would not change shows no field diff', array_filter( $pv['sample'], fn( $r ) => (int) $r['post_id'] !== (int) $subject && array() !== $r['fields'] ), array() );
		$t( '§ae16 the sample stays within the rule\'s post type', array_filter( $shown, fn( $id ) => 'mc_item' !== get_post_type( $id ) ), array() );
		$t( '§ae16 preview writes nothing', mcae_digest(), $digest );

		$page = ApplyPage::act( 'preview', array( 'choice' => $choice ) );
		$t( '§ae16 the Apply page preview renders the field diff', array( false !== strpos( $page['html'], 'mc_cf_display' ), false !== strpos( $page['html'], 'Ada Lovelace' ) ), array( true, true ) );

		$run = ExistingPostsApplier::run_batch( $choice );
		WP_CLI::log( '[fields] ' . $run['message'] );
		$row = current( array_filter( $run['rows'], fn( $r ) => (int) $r['post_id'] === (int) $subject ) );

		$t( '§ae16 the run fills the existing post', mcae_meta( $subject, 'mc_cf_display' ), 'Ada Lovelace' );
		$t( '§ae16 …by field key (reference row intact)', mcae_meta( $subject, '_mc_cf_display' ), 'field_mc_cf_display' );
		$t( '§ae16 the report lists the field change', $row['fields'] ?? null, array( 'mc_cf_display' => array( '', 'Ada Lovelace' ) ) );
		$t( '§ae16 the report counts only posts that changed', $run['changed'], 1 );
		$t( '§ae16 a post of another type is untouched', mcae_meta( $control, 'mc_cf_display' ), null );

		$page = ApplyPage::act( 'apply', array( 'choice' => $choice ) );
		$t( '§ae16 a second run changes nothing', $page['message'], sprintf( '%1$d / %1$d posts processed, 0 changed.', $run['total'] ) );

		mcae_quiet( function () use ( $subject, $control ) {
			foreach ( array( 'mc_cf_display', '_mc_cf_display' ) as $key ) {
				delete_post_meta( $subject, $key );
			}
			delete_post_meta( $control, 'mc_cf_first' );
		} );
		mcae_put_back( $snap );
		break;

	// ------------------------------------------------------------ fcollide
	case 'fcollide':
		$kind = OptionRuleStorage::KIND_FORMAT;
		$scan = fn() => \BWS\MetaConductor\Admin\CollisionDetector::detect( $kind, StorageFactory::get_instance()->get_kind_rules( $kind ) );

		mcae_author( array(), array( mcae_field_row(), mcae_field_row( array( 'name' => 'Sweep apply-existing display (second)' ) ) ) );
		$found = $scan();
		$t( '§ae17 two Computed field rules on one field collide', array_column( $found, 'code' ), array( 'shared_target' ) );
		$t( '§ae17 the finding names the field by its ACF label', false !== strpos( \BWS\MetaConductor\Admin\CollisionDetector::message( $found[0] ), '“' . \BWS\MetaConductor\Admin\Config\ConfigHelpers::acf_field_label( 'field_mc_cf_display' ) . '”' ), true );

		mcae_author( array(), array( mcae_field_row(), mcae_field_row( array( 'target_field' => 'field_mc_cf_display_html' ) ) ) );
		$t( '§ae17 different target fields do not collide', $scan(), array() );

		mcae_author( array(), array( mcae_field_row(), mcae_field_row( array( 'post_types' => array( 'mc_section' ) ) ) ) );
		$t( '§ae17 disjoint post types do not collide', $scan(), array() );
		break;

	// ------------------------------------------------------------ fselfref
	// The advisory rides the row title the save path snapshots: present for a
	// pattern naming the rule's own target, gone once the pattern is fixed.
	case 'fselfref':
		$key = OptionRuleStorage::KIND_FORMAT;
		$bad = WireframeBootstrap::snapshot_format_rule_labels( array( $key => array( mcae_field_row( array( 'pattern' => '{meta:mc_cf_display} {meta:mc_cf_last}' ) ) ) ) );
		$ok  = WireframeBootstrap::snapshot_format_rule_labels( array( $key => array( mcae_field_row() ) ) );
		$t( '§ae18 a pattern naming its own target shows the advisory on the row', false !== strpos( $bad[ $key ][0]['row_title'], '⚠' ), true );
		$t( '§ae18 a fixed pattern shows none', false !== strpos( $ok[ $key ][0]['row_title'], '⚠' ), false );
		break;

	// ------------------------------------------------------------- restore
	case 'restore':
		mcae_quiet( function () {
			foreach ( array( 'section-parent', 'section-child', 'item-beta' ) as $slug ) {
				wp_update_post( array( 'ID' => mc_pid( $slug ), 'post_status' => 'publish' ) );
			}
		} );
		mc_restore();
		foreach ( get_posts( array( 'post_type' => 'mc_item', 'post_status' => 'any', 'numberposts' => -1 ) ) as $p ) {
			WP_CLI::log( sprintf( '[restore] mc_item %d %s', $p->ID, $p->post_name ) );
		}
		break;

	default:
		WP_CLI::error( "Unknown step '$step' — enabled|disabled|stale|off|fanout|rpt|revisions|limit|continue|restart|preview|first|pterm|pall|page|fields|fcollide|fselfref|restore." );
}

// Hold passes down for the rest of this request: the shutdown drain lands after
// the put-back, with this step's rules still installed.
add_filter( 'meta_conductor_acf_reapply_enabled', '__return_false', 99 );

if ( 'restore' !== $step ) {
	WP_CLI::log( sprintf( '[sweep apply-existing/%s] %d passed, %d failed', $step, $pass, $fail ) );
	if ( $fail ) {
		WP_CLI::error( sprintf( 'apply-existing sweep step "%s" FAILED (%d assertions).', $step, $fail ) );
	}
}
