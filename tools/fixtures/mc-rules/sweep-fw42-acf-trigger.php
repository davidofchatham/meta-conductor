<?php
/**
 * mc-rules — FW-42 behavior sweep: the ACF write trigger on the dispatcher.
 *
 * FW-42 folded the ACF write queue into `TermDispatcher`: a field write marks
 * the post dirty straight from `acf/update_value`. H13 pins the shape of that
 * callback; this sweep proves on a real ACF what the shape is for.
 *
 *   control  A bare `update_field()` marks the post, and the next drain passes it.
 *   term     A write made while the TERM pass lock is held for the post is that
 *            pass's own echo and marks nothing. The old queue had no lock check,
 *            so such a write cost a second full pass at shutdown.
 *   format   The same for the FORMAT lock. This replaced the scoped
 *            `meta_conductor_acf_reapply_enabled` hold in `write_fields()`.
 *   gate     A caller holding `meta_conductor_acf_reapply_enabled` false only
 *            around its own write gets no pass, even after it lets go.
 *   bidi     Under the format lock on `section-bidi`, emptying its native
 *            bidirectional `mc_bidi_items` makes ACF rewrite `item-bidi`'s
 *            reverse field. That write is to a DIFFERENT post, holds no lock,
 *            and must mark `item-bidi`. The scoped filter used to drop it.
 *
 * Step `echo` is the end-to-end case the `term` case stands in for: a REAL
 * pass of an Owning `acf` row of terms_from_related_post (the sweep-fw61 shape,
 * holder → `item-solo-a`) writes the subject's `mc_topics` ACF mirror through
 * `update_field()` from inside its own pass. Before FW-42 the old queue
 * recorded that write and passed the subject again at shutdown; now the next
 * drain must give the subject no pass at all. Passes run here (the counter
 * returns true), so `echo` changes data: run `sweep-fw61-mirror.php restore`,
 * then `sweep-63-acf-reference.php restore`, after it.
 *
 * HOW PASSES ARE COUNTED WITHOUT RUNNING ANY (step `trigger`). A `meta_conductor_term_pass_enabled`
 * filter counts each call per post and returns false, so every pass is counted
 * and none executes; the format pass is held off outright. Nothing a rule owns
 * is written, and the counting filter stays held through the shutdown drain.
 * The only data this sweep changes is `section-bidi`'s relationship, rewritten
 * to its manifest value (with the trigger stood down) before it ends.
 *
 * Usage (each case drains explicitly):
 *   wp eval-file .../sweep-fw42-acf-trigger.php trigger   # the five cases above
 *   wp eval-file .../sweep-fw42-acf-trigger.php echo      # real pass; restore after
 *
 * @package Meta_Conductor
 */

require_once __DIR__ . '/sweep-lib.php';

use BWS\MetaConductor\Core\FormatDispatcher;
use BWS\MetaConductor\Core\TermDispatcher;
use BWS\MetaConductor\Storage\OptionRuleStorage;

$step = $args[0] ?? 'trigger';

$d = TermDispatcher::instance();
if ( ! $d || ! function_exists( 'update_field' ) ) {
	WP_CLI::error( 'Needs a registered TermDispatcher and ACF.' );
}

$section = mc_pid_strict( 'section-bidi' );
$item    = mc_pid_strict( 'item-bidi' );
$related = 'field_mc_related_items'; // NOT bidirectional: a same-value write changes nothing anywhere.
$bidi    = 'field_mc_bidi_items';

$counts = array();
add_filter(
	'meta_conductor_term_pass_enabled',
	function ( $on, $post_id ) use ( &$counts, $step ) {
		$counts[ $post_id ] = ( $counts[ $post_id ] ?? 0 ) + 1;
		return 'echo' === $step;
	},
	PHP_INT_MAX,
	2
);
add_filter( 'meta_conductor_format_pass_enabled', '__return_false', PHP_INT_MAX );

$fails = 0;
$check = function ( $label, $got, $want ) use ( &$fails ) {
	$ok = $got === $want;
	$fails += $ok ? 0 : 1;
	WP_CLI::log( sprintf( '  [%s] %s: got %s, want %s', $ok ? 'PASS' : 'FAIL', $label, wp_json_encode( $got ), wp_json_encode( $want ) ) );
};
// Drain whatever is queued, then count only what the case itself marks.
$fresh = function () use ( $d, &$counts ) {
	$d->drain();
	$counts = array();
};
$same_write = function () use ( $section, $related ) {
	update_field( $related, get_field( $related, $section, false ), $section );
};
$finish = function () use ( &$fails ) {
	if ( $fails ) {
		WP_CLI::error( "FW-42 sweep: {$fails} check(s) failed." );
	}
	WP_CLI::success( 'FW-42 sweep: every check passed.' );
};

if ( 'echo' === $step ) {
	WP_CLI::log( "echo — a real pass's own ACF mirror write gets no second pass" );
	$subject = mc_pid_strict( 'item-solo-a' );
	$holder  = mc_pid_strict( 'section-holder' );
	$coastal = mc_tid( 'topic-coastal' );

	// Stage with no rule live: subject empty in both stores, holder → subject wired, holder holds Coastal.
	mc_write_ordered_rules( array(), OptionRuleStorage::KIND_TERM );
	foreach ( array( $subject, $holder ) as $id ) {
		update_field( 'mc_topics', array(), $id );
		wp_set_object_terms( $id, array(), 'mc_topic' );
	}
	update_field( 'mc_related_items', array( mc_pid_strict( 'item-alpha' ), mc_pid_strict( 'item-beta' ), $subject ), $holder );
	update_field( 'mc_parent_section', array( $holder ), $subject );
	update_field( 'mc_topics', array( $coastal ), $holder );
	wp_set_object_terms( $holder, array( $coastal ), 'mc_topic' );
	$d->drain(); // Settle the staging marks while no rule is live.
	mc_write_ordered_rules(
		array(
			array(
				'type'                   => 'terms_from_related_post',
				'relationship'           => 'acf',
				'enabled'                => true,
				'acf_field_name'         => 'mc_section:mc_related_items:field_mc_related_items',
				'reverse_acf_field_name' => 'mc_item:mc_parent_section:field_mc_parent_section',
				'holder_role'            => 'source',
				'taxonomy'               => 'mc_topic',
				'conflict_handling'      => 'replace',
			),
		),
		OptionRuleStorage::KIND_TERM
	);
	$counts = array();

	$d->drain_post( $subject );
	$mirror = array_map( 'intval', (array) get_field( 'mc_topics', $subject, false ) );
	$check( 'the pass wrote the subject mirror through ACF', $mirror, array( $coastal ) );
	$check( 'the pass ran once', $counts[ $subject ] ?? 0, 1 );

	$counts = array();
	$d->drain();
	$check( 'the next drain gives the subject no second pass', $counts[ $subject ] ?? 0, 0 );

	$finish();
	return;
}

WP_CLI::log( 'control — a bare update_field() gets one pass' );
$fresh();
$same_write();
$d->drain();
$check( 'section passes', $counts[ $section ] ?? 0, 1 );

WP_CLI::log( 'term — a write under the term lock for the same post marks nothing' );
$fresh();
TermDispatcher::take_pass( OptionRuleStorage::KIND_TERM, $section );
try {
	$same_write();
} finally {
	TermDispatcher::release_pass( OptionRuleStorage::KIND_TERM, $section );
}
$d->drain();
$check( 'section passes', $counts[ $section ] ?? 0, 0 );

WP_CLI::log( 'format — a write under the format lock for the same post marks nothing' );
$fresh();
TermDispatcher::take_pass( FormatDispatcher::KIND, $section );
try {
	$same_write();
} finally {
	TermDispatcher::release_pass( FormatDispatcher::KIND, $section );
}
$d->drain();
$check( 'section passes', $counts[ $section ] ?? 0, 0 );

WP_CLI::log( 'gate — the off switch held only around the write still stops the pass' );
$fresh();
add_filter( 'meta_conductor_acf_reapply_enabled', '__return_false', 99 );
$same_write();
remove_filter( 'meta_conductor_acf_reapply_enabled', '__return_false', 99 );
$d->drain();
$check( 'section passes', $counts[ $section ] ?? 0, 0 );

WP_CLI::log( "bidi — ACF's reverse-field write to another post marks that post" );
$check( 'precondition: item reverse field holds section', array_map( 'intval', (array) get_field( 'field_mc_bidi_sections', $item, false ) ), array( $section ) );
$fresh();
TermDispatcher::take_pass( FormatDispatcher::KIND, $section );
try {
	update_field( $bidi, array(), $section );
} finally {
	TermDispatcher::release_pass( FormatDispatcher::KIND, $section );
}
$check( 'ACF emptied the reverse field', array_map( 'intval', (array) get_field( 'field_mc_bidi_sections', $item, false ) ), array() );
$d->drain();
$check( 'item passes', $counts[ $item ] ?? 0, 1 );
$check( 'section passes', $counts[ $section ] ?? 0, 0 );

// Put the manifest value back without provoking anything.
add_filter( 'meta_conductor_acf_reapply_enabled', '__return_false', 99 );
update_field( $bidi, array( $item ), $section );
remove_filter( 'meta_conductor_acf_reapply_enabled', '__return_false', 99 );
$check( 'restored: item reverse field holds section', array_map( 'intval', (array) get_field( 'field_mc_bidi_sections', $item, false ) ), array( $section ) );

$finish();
