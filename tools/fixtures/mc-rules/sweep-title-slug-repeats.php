<?php
/**
 * mc-rules — a title/slug rule keeps the author's own title and slug.
 *
 * Each case is asserted after ONE pass; run-sweep.php repeats the pass and fails
 * the step if anything moves or the row is saved again.
 *
 *   empty-slug   An empty slug pattern leaves the slug alone, whoever wrote it. (#108)
 *   pending      WordPress blanks a pending post's slug for a user who cannot
 *                publish, so the rule leaves it; it lands when the post is published. (#108)
 *   backslash    A backslash in the title survives a field change. (#103)
 *   users        Administrator and author saves in turn: `&`, `<` and a tag are stored
 *                differently for each, and neither save adds the text again. (#102)
 *   retitle      Only the author's words become the base, even when the field or the
 *                pattern changed too, or half the added text was deleted. (#109)
 *   unrecorded   A title that carried the text before the rule first ran. (#109)
 *
 * Posts and users are created and deleted here; the fixture's rules are restored
 * afterward, pass or fail.
 *
 * Usage:  wp eval-file .../sweep-title-slug-repeats.php <step>
 * Prereq: mc-rules seeded.
 *
 * @package Meta_Conductor
 */

require_once __DIR__ . '/sweep-lib.php';

use BWS\MetaConductor\Core\FormatDispatcher;
use BWS\MetaConductor\Core\TermDispatcher;

$step = $args[0] ?? '';

mc_isolate( array( 'title_slug_from_pattern' ) );

$ids   = array();
$users = array();
$pass  = true;

/** Act as a role from here on, creating its user on first use. */
$as = static function ( $role ) use ( &$users ) {
	if ( ! isset( $users[ $role ] ) ) {
		$id = wp_insert_user( array( 'user_login' => "mctsr_$role", 'user_pass' => wp_generate_password(), 'role' => $role ) );
		if ( is_wp_error( $id ) ) {
			WP_CLI::error( $id->get_error_message() );
		}
		$users[ $role ] = $id;
	}
	wp_set_current_user( $users[ $role ] );
};

$rule = static function ( $title_pattern, $slug_pattern = '', $slug_mode = 'replace' ) {
	mc_write_rule_types( array( 'title_slug_from_pattern' => array( array(
		'enabled'       => true,
		'name'          => 'Title slug repeats',
		'post_type'     => 'mc_section',
		'title_pattern' => $title_pattern,
		'slug_pattern'  => $slug_pattern,
		'slug_mode'     => $slug_mode,
	) ) ) );
};

$read = static function ( $id ) {
	TermDispatcher::instance()->drain();
	clean_post_cache( $id );
	return get_post( $id );
};
$create = static function ( $title, $args = array() ) use ( &$ids, $read ) {
	$id    = wp_insert_post( wp_slash( $args + array( 'post_type' => 'mc_section', 'post_status' => 'publish', 'post_title' => $title ) ) );
	$ids[] = $id;
	$read( $id );
	return $id;
};
$save = static function ( $id, $args = array() ) use ( $read ) {
	wp_update_post( wp_slash( $args ) + array( 'ID' => $id ) );
	return $read( $id );
};
$code = static function ( $value ) {
	return array( 'meta_input' => array( 'mctsr_code' => $value ) );
};

try {
	$as( 'administrator' );

	switch ( $step ) {
		case 'empty-slug':
			$rule( '', '' );
			$parent = $create( 'MCTSR Parent', array( 'post_name' => 'mctsr-parent' ) );

			foreach ( array( '{parent:slug}', 'event-{parent:slug}' ) as $n => $pattern ) {
				$rule( '', $pattern );
				$written = array( 'mctsr-parent', 'event-mctsr-parent' )[ $n ];

				$id   = $create( 'Long Page Title', array( 'post_name' => "mctsr-short-$n" ) );
				$pass = mc_assert( "$pattern: no parent keeps the hand-set slug", get_post( $id )->post_name, "mctsr-short-$n" ) && $pass;
				$pass = mc_assert( "$pattern: a parent writes the slug", $save( $id, array( 'post_parent' => $parent ) )->post_name, $written ) && $pass;
				// Moved beside its old parent, whose slug it took: WordPress numbers the duplicate.
				$kept = $written . ( 'mctsr-parent' === $written ? '-2' : '' );
				$pass = mc_assert( "$pattern: removing the parent keeps it", $save( $id, array( 'post_parent' => 0 ) )->post_name, $kept ) && $pass;
			}

			$rule( '', '{parent:slug}', 'prefix' );
			$id   = $create( 'MCTSR Prefixed', array( 'post_name' => 'mctsr-hand' ) );
			$pass = mc_assert( 'prefix mode: still built from the title', get_post( $id )->post_name, 'mctsr-prefixed' ) && $pass;
			break;

		case 'pending':
			$rule( '{default_title} - {meta:mctsr_code}', '{meta:mctsr_code}' );
			$as( 'contributor' );
			$id   = $create( 'Pending', array( 'post_status' => 'pending' ) + $code( 'mctsr-x' ) );
			$pass = mc_assert( 'contributor: the title is written', get_post( $id )->post_title, 'Pending - mctsr-x' ) && $pass;
			$pass = mc_assert( 'contributor: the slug stays blank', $save( $id )->post_name, '' ) && $pass;
			$as( 'administrator' );
			$pass = mc_assert( 'administrator publishes: the slug lands', $save( $id, array( 'post_status' => 'publish' ) )->post_name, 'mctsr-x' ) && $pass;
			break;

		case 'backslash':
			$rule( '{default_title} - {meta:mctsr_code}' );
			$id   = $create( 'AC\\DC', $code( 'x' ) );
			$pass = mc_assert( 'the title is written once', get_post( $id )->post_title, 'AC\\DC - x' ) && $pass;
			$pass = mc_assert( 'a field change replaces the suffix', $save( $id, $code( 'y' ) )->post_title, 'AC\\DC - y' ) && $pass;
			break;

		case 'users':
			// Pattern => what an author's save stores.
			$patterns = array(
				'{default_title} R&D'            => 'Alpha R&amp;D',
				'{default_title} < 5'            => 'Alpha &lt; 5',
				'{default_title} H<sub>2</sub>O' => 'Alpha H2O',
			);
			foreach ( $patterns as $pattern => $filtered ) {
				$rule( $pattern );
				$as( 'administrator' );
				$id   = $create( 'Alpha' );
				$pass = mc_assert( "$pattern: administrator creates", get_post( $id )->post_title, str_replace( '{default_title}', 'Alpha', $pattern ) ) && $pass;
				$as( 'author' );
				$pass = mc_assert( "$pattern: author saves", $save( $id )->post_title, $filtered ) && $pass;
				$as( 'administrator' );
				$pass = mc_assert( "$pattern: administrator saves", $save( $id )->post_title, $filtered ) && $pass;
				$preview = FormatDispatcher::instance()->compute( $id );
				$pass    = mc_assert( "$pattern: the preview shows no change", $preview['after']['post_title'], $preview['before']['post_title'] ) && $pass;
				$as( 'author' );
				$pass = mc_assert( "$pattern: author retitles", $save( $id, array( 'post_title' => str_replace( 'Alpha', 'Beta', $filtered ) ) )->post_title, str_replace( 'Alpha', 'Beta', $filtered ) ) && $pass;
				$as( 'administrator' );
				$pass = mc_assert( "$pattern: administrator types it unfiltered", $save( $id, array( 'post_title' => str_replace( '{default_title}', 'Gamma', $pattern ) ) )->post_title, str_replace( '{default_title}', 'Gamma', $pattern ) ) && $pass;
			}

			$rule( '{default_title} - {meta:mctsr_code}' );
			$id = $create( 'AT&T', $code( 'x' ) );
			$as( 'author' );
			$pass = mc_assert( 'an ampersand in the base, author changes the field', $save( $id, $code( 'y' ) )->post_title, 'AT&amp;T - y' ) && $pass;
			break;

		case 'retitle':
			$rule( 'Event: {default_title}' );
			$id   = $create( 'Alpha' );
			$pass = mc_assert( 'literal prefix', $save( $id, array( 'post_title' => 'Event: Beta' ) )->post_title, 'Event: Beta' ) && $pass;
			$pass = mc_assert( 'literal prefix deleted comes back', $save( $id, array( 'post_title' => 'Gamma' ) )->post_title, 'Event: Gamma' ) && $pass;

			$rule( '{default_title} - {meta:mctsr_code}' );
			$id   = $create( 'Alpha', $code( 'x' ) );
			$pass = mc_assert( 'field suffix', $save( $id, array( 'post_title' => 'Beta - x' ) )->post_title, 'Beta - x' ) && $pass;
			$pass = mc_assert( 'then the field changes', $save( $id, $code( 'y' ) )->post_title, 'Beta - y' ) && $pass;
			$pass = mc_assert( 'title and field change together', $save( $id, array( 'post_title' => 'Gamma - y' ) + $code( 'z' ) )->post_title, 'Gamma - z' ) && $pass;
			$save( $id, array( 'post_title' => 'Delta - w' ) + $code( 'w' ) );
			$pass = mc_assert( 'the author typed the new value too', $save( $id, $code( 'v' ) )->post_title, 'Delta - v' ) && $pass;
			$pass = mc_assert( 'an edited suffix is the author\'s own text', $save( $id, array( 'post_title' => 'Delta - q' ) )->post_title, 'Delta - q - v' ) && $pass;

			$id = $create( 'Alpha', $code( 'x' ) );
			$rule( '{default_title} ({meta:mctsr_code})' );
			$pass = mc_assert( 'the pattern changed before the retitle', $save( $id, array( 'post_title' => 'Beta - x' ) )->post_title, 'Beta (x)' ) && $pass;

			$rule( 'Event: {default_title} - {meta:mctsr_code}' );
			$id   = $create( 'Alpha', $code( 'x' ) );
			$pass = mc_assert( 'only the prefix kept', $save( $id, array( 'post_title' => 'Event: Beta' ) )->post_title, 'Event: Beta - x' ) && $pass;
			$pass = mc_assert( 'only the suffix kept', $save( $id, array( 'post_title' => 'Gamma - x' ) )->post_title, 'Event: Gamma - x' ) && $pass;
			$pass = mc_assert( 'then the field changes', $save( $id, $code( 'y' ) )->post_title, 'Event: Gamma - y' ) && $pass;

			$rule( '{default_title} - {meta:mctsr_code}' );
			$id   = $create( 'Alpha', $code( 'x' ) );
			$pass = mc_assert( 'letter case is ignored in the suffix', $save( $id, array( 'post_title' => 'Beta - X' ) )->post_title, 'Beta - x' ) && $pass;
			$id   = $create( 'My  Talk', $code( 'x' ) );
			$pass = mc_assert( 'a base with doubled spaces', $save( $id, array( 'post_title' => 'New - x' ) + $code( 'y' ) )->post_title, 'New - y' ) && $pass;

			$rule( 'Class of {meta:mctsr_code}: {default_title}' );
			$id   = $create( 'Class', $code( '2026' ) );
			$pass = mc_assert( 'a base the prefix also holds', $save( $id, array( 'post_title' => 'Class of 2026: Dinner' ) + $code( '2027' ) )->post_title, 'Class of 2027: Dinner' ) && $pass;

			$rule( 'The {default_title}' );
			$id   = $create( 'Group' );
			$pass = mc_assert( 'the text comes off once, the author\'s own copy stays', $save( $id, array( 'post_title' => 'The The Band' ) )->post_title, 'The The Band' ) && $pass;

			foreach ( array( '{default_title}<sup>1</sup>', '<sub>x</sub>{default_title}' ) as $pattern ) {
				$rule( $pattern );
				$id    = $create( 'Alpha' );
				$typed = str_replace( '{default_title}', 'Beta', $pattern );
				$pass  = mc_assert( "$pattern: a tag against the base", $save( $id, array( 'post_title' => $typed ) )->post_title, $typed ) && $pass;
				$rule( '{default_title} ok' );
				$pass = mc_assert( "$pattern: no half tag left in the base", $save( $id )->post_title, 'Beta ok' ) && $pass;
			}

			// What releases before #109 recorded for a retitled post: the suffix is in the base.
			$rule( '{default_title} - {meta:mctsr_code}' );
			$id = $create( 'Beta', $code( 'x' ) );
			update_post_meta( $id, '_bws_raw_title', 'Beta - x' );
			$pass = mc_assert( 'an old record adds the text once more', $save( $id, $code( 'y' ) )->post_title, 'Beta - x - y' ) && $pass;
			break;

		case 'unrecorded':
			$rule( '{default_title} {meta:mctsr_code}' );
			$id   = $create( 'Easter 2026', $code( '2026' ) );
			$pass = mc_assert( 'a title already carrying the value is unchanged', get_post( $id )->post_title, 'Easter 2026' ) && $pass;
			$pass = mc_assert( 'and follows the field', $save( $id, $code( '2027' ) )->post_title, 'Easter 2027' ) && $pass;
			// The value is in the base too, so the rule would not add it back.
			$id   = $create( '2026 Report 2026', $code( '2026' ) );
			$pass = mc_assert( 'a suffix the rule would not add back is kept', get_post( $id )->post_title, '2026 Report 2026' ) && $pass;

			$rule( 'Event: {default_title} - {meta:mctsr_code}' );
			$id   = $create( 'Event: Alpha', $code( 'x' ) );
			$pass = mc_assert( 'half the text already there', get_post( $id )->post_title, 'Event: Alpha - x' ) && $pass;
			$id   = $create( 'Event: My  Talk', $code( 'x' ) );
			$pass = mc_assert( 'and a base with doubled spaces', get_post( $id )->post_title, 'Event: My Talk - x' ) && $pass;
			break;

		default:
			WP_CLI::error( 'Steps: empty-slug, pending, backslash, users, retitle, unrecorded.' );
	}
} finally {
	wp_set_current_user( 0 );
	foreach ( array_reverse( $ids ) as $id ) {
		wp_delete_post( $id, true );
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $users as $user ) {
		wp_delete_user( $user );
	}
	mc_restore();
}

WP_CLI::log( $pass ? "TITLE-SLUG-REPEATS $step OK" : "TITLE-SLUG-REPEATS $step FAIL" );
exit( $pass ? 0 : 1 );
