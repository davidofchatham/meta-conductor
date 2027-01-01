<?php
/**
 * mc-rules — nested ACF taxonomy fields (#104).
 *
 * Only a top-level field, or one cloned without a name prefix, is stored under
 * its own name. A rule must write the unprefixed clone and leave a Group field
 * and a prefixed clone alone, on both the read and the write side.
 *
 * The field groups are registered here, not in schema.php, so no other sweep
 * sees them. Uses two temporary posts, deleted at the end.
 *
 * Usage: wp eval-file .../sweep-acf-nested-fields.php
 *
 * @package Meta_Conductor
 */

require_once __DIR__ . '/sweep-lib.php';

use BWS\MetaConductor\Core\TermDispatcher;
use BWS\MetaConductor\Storage\OptionRuleStorage;

$tax_field = function ( $key, $name ) {
	return array( 'key' => $key, 'name' => $name, 'label' => $name, 'type' => 'taxonomy', 'taxonomy' => 'mc_topic', 'field_type' => 'checkbox', 'save_terms' => 0, 'load_terms' => 0, 'return_format' => 'id' );
};
$clone = function ( $key, $name, $source, $prefix, $display = 'group' ) {
	return array( 'key' => $key, 'name' => $name, 'label' => $name, 'type' => 'clone', 'clone' => array( $source ), 'display' => $display, 'prefix_name' => $prefix );
};
$on = function ( $post_type ) {
	return array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => $post_type ) ) );
};

// Clone sources: shown on no post type.
acf_add_local_field_group( array(
	'key'      => 'group_mc_nested_source',
	'title'    => 'MC Nested Source',
	'location' => $on( 'mc_none' ),
	'fields'   => array( $tax_field( 'field_mc104_plain', 'mc104_plain' ), $tax_field( 'field_mc104_pref', 'mc104_pref' ), $tax_field( 'field_mc104_seam_pref', 'mc104_seam_pref' ), $tax_field( 'field_mc104_seam_plain', 'mc104_seam_plain' ), $tax_field( 'field_mc104_deep', 'mc104_deep' ) ),
) );
// A prefixed Clone that unprefixed Clones then pull in.
acf_add_local_field_group( array(
	'key'      => 'group_mc_nested_inner',
	'title'    => 'MC Nested Inner',
	'location' => $on( 'mc_none' ),
	'fields'   => array( $clone( 'field_mc104_inner', 'mc104_inner', 'field_mc104_deep', 1, 'seamless' ) ),
) );
acf_add_local_field_group( array(
	'key'      => 'group_mc_nested',
	'title'    => 'MC Nested',
	'location' => $on( 'mc_section' ),
	'fields'   => array(
		array( 'key' => 'field_mc104_group', 'name' => 'mc104_details', 'label' => 'Details', 'type' => 'group', 'sub_fields' => array( $tax_field( 'field_mc104_grouped', 'mc104_grouped' ) ) ),
		$clone( 'field_mc104_clone_plain', 'mc104_unprefixed', 'field_mc104_plain', 0 ),
		$clone( 'field_mc104_clone_pref', 'mc104_prefixed', 'field_mc104_pref', 1 ),
		array( 'key' => 'field_mc104_rep', 'name' => 'mc104_rows', 'label' => 'Rows', 'type' => 'repeater', 'sub_fields' => array( $tax_field( 'field_mc104_cell', 'mc104_cell' ) ) ),
		array( 'key' => 'field_mc104_flex', 'name' => 'mc104_blocks', 'label' => 'Blocks', 'type' => 'flexible_content', 'layouts' => array( array( 'key' => 'layout_mc104', 'name' => 'row', 'label' => 'Row', 'sub_fields' => array( $tax_field( 'field_mc104_block', 'mc104_block' ) ) ) ) ),
		$clone( 'field_mc104_outer_seam', 'mc104_outer_seam', 'field_mc104_inner', 0, 'seamless' ),
		$clone( 'field_mc104_outer_group', 'mc104_outer_group', 'group_mc_nested_inner', 0 ),
		// ACF lists a seamless clone's fields as top-level ones.
		$clone( 'field_mc104_clone_flat', 'mc104_seamless_plain', 'field_mc104_seam_plain', 0, 'seamless' ),
		$clone( 'field_mc104_clone_seam', 'mc104_seamless', 'field_mc104_seam_pref', 1, 'seamless' ),
	),
) );

$d = TermDispatcher::instance();
if ( ! $d ) {
	WP_CLI::error( 'No registered TermDispatcher — the plugin did not boot one.' );
}
$east = mc_tid( 'topic-east' );
$west = mc_tid( 'topic-west' );
if ( ! $east || ! $west ) {
	WP_CLI::error( 'Fixture not found — seed the mc-rules fixture first.' );
}

$pass = 0;
$fail = 0;
$chk  = function ( $label, $got, $want ) use ( &$pass, &$fail ) {
	mc_assert( $label, $got, $want ) ? $pass++ : $fail++;
};

// Keys ACF itself stores these fields under, reference rows excluded.
$stored = function ( $post_id ) {
	wp_cache_delete( $post_id, 'post_meta' );
	$keys = preg_grep( '/^mc104_/', array_keys( get_post_meta( $post_id ) ) );
	sort( $keys );
	return array_values( $keys );
};

mc_write_ordered_rules( array(), OptionRuleStorage::KIND_TERM );
$parent = wp_insert_post( array( 'post_type' => 'mc_section', 'post_status' => 'publish', 'post_title' => 'MC104 Parent' ) );
$child  = wp_insert_post( array( 'post_type' => 'mc_section', 'post_status' => 'publish', 'post_title' => 'MC104 Child', 'post_parent' => $parent ) );

// A value left under a Group subfield's bare name must not read as a term.
mc_set_terms( $parent, array( $east ), 'mc_topic' );
update_post_meta( $parent, 'mc104_grouped', array( $west ) );
$d->drain();

mc_write_ordered_rules( array( array(
	'type'              => 'terms_from_related_post',
	'relationship'      => 'parent',
	'enabled'           => true,
	'taxonomy'          => 'mc_topic',
	'post_types'        => array( 'mc_section' ),
	'conflict_handling' => 'merge',
) ), OptionRuleStorage::KIND_TERM );
$d->drain_post( $child );
$d->drain();

$chk( 'child takes the parent\'s terms, not the stray value', mc_terms( $child, 'mc_topic' ), array( $east ) );
$chk( 'only the unprefixed clones are written', $stored( $child ), array( 'mc104_plain', 'mc104_seam_plain' ) );
$chk( '... with those terms', array_map( 'intval', (array) get_post_meta( $child, 'mc104_plain', true ) ), array( $east ) );

// The premise: ACF stores the other two under longer names.
mc_write_ordered_rules( array(), OptionRuleStorage::KIND_TERM );
update_field( 'field_mc104_group', array( 'field_mc104_grouped' => array( $east ) ), $parent );
update_field( 'field_mc104_clone_pref', array( 'field_mc104_pref' => array( $east ) ), $parent );
$chk( 'ACF prefixes a Group subfield and a prefixed clone', array_values( array_diff( $stored( $parent ), array( 'mc104_plain', 'mc104_grouped', 'mc104_details', 'mc104_prefixed', 'mc104_seam_plain' ) ) ), array( 'mc104_details_mc104_grouped', 'mc104_prefixed_mc104_pref' ) );

$compound = preg_grep( '/^field_mc104_/', array_keys( get_post_meta( $child ) ) );
$chk( 'nothing is stored under a clone\'s compound key', array_values( $compound ), array() );

wp_delete_post( $child, true );
wp_delete_post( $parent, true );
mc_restore();
$d->drain();

WP_CLI::log( sprintf( '[sweep acf-nested-fields] %d passed, %d failed', $pass, $fail ) );
if ( $fail ) {
	WP_CLI::error( sprintf( 'acf-nested-fields sweep FAILED (%d assertions).', $fail ) );
}
