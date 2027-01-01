<?php
/**
 * mc-rules — Seamless Clone fields in the field rules.
 *
 * ACF lists such a field under a compound key it cannot look up. The copy and
 * computed field rules must write one with no name prefix under its own name,
 * and leave a prefixed one alone and out of the settings.
 *
 * The field groups are registered here, not in schema.php, so no other sweep
 * sees them. Uses two temporary posts, deleted at the end.
 *
 * Usage: wp eval-file .../sweep-acf-seamless-fields.php
 *
 * @package Meta_Conductor
 */

require_once __DIR__ . '/sweep-lib.php';

use BWS\MetaConductor\Admin\Config\ConfigHelpers;
use BWS\MetaConductor\Core\TermDispatcher;
use BWS\MetaConductor\Storage\OptionRuleStorage;

$on = function ( $post_type ) {
	return array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => $post_type ) ) );
};
$field = function ( $name, $type, $extra = array() ) {
	return array( 'key' => "field_$name", 'name' => $name, 'label' => $name, 'type' => $type ) + $extra;
};
$clone = function ( $name, $sources, $prefix ) {
	return array( 'key' => "field_$name", 'name' => $name, 'label' => $name, 'type' => 'clone', 'clone' => $sources, 'display' => 'seamless', 'prefix_name' => $prefix );
};

acf_add_local_field_group( array(
	'key'      => 'group_mcs_source',
	'title'    => 'MC Seamless Source',
	'location' => $on( 'mc_none' ),
	'fields'   => array(
		$field( 'mcs_text', 'text' ),
		$field( 'mcs_list', 'relationship', array( 'post_type' => array( 'mc_item' ), 'return_format' => 'id' ) ),
		$field( 'mcs_computed', 'text' ),
		$field( 'mcs_rows', 'repeater', array( 'sub_fields' => array( $field( 'mcs_cell', 'text' ), $field( 'mcs_line', 'text' ) ) ) ),
		$field( 'mcs_pref', 'text' ),
	),
) );
acf_add_local_field_group( array(
	'key'      => 'group_mcs',
	'title'    => 'MC Seamless',
	'location' => $on( 'mc_section' ),
	'fields'   => array(
		$clone( 'mcs_plain', array( 'field_mcs_text', 'field_mcs_list', 'field_mcs_computed', 'field_mcs_rows' ), 0 ),
		$clone( 'mcs_prefixed', array( 'field_mcs_pref' ), 1 ),
	),
) );

$d = TermDispatcher::instance();
if ( ! $d ) {
	WP_CLI::error( 'No registered TermDispatcher — the plugin did not boot one.' );
}
$item = mc_pid( 'item-solo-a' );
if ( ! $item ) {
	WP_CLI::error( 'Fixture not found — seed the mc-rules fixture first.' );
}

$pass = 0;
$fail = 0;
$chk  = function ( $label, $got, $want ) use ( &$pass, &$fail ) {
	mc_assert( $label, $got, $want ) ? $pass++ : $fail++;
};

// Keys as a saved rule holds them.
$text     = 'field_mcs_plain_field_mcs_text';
$computed = 'field_mcs_plain_field_mcs_computed';
$rows     = 'field_mcs_plain_field_mcs_rows';
$prefixed = 'field_mcs_prefixed_field_mcs_pref';

$options = ConfigHelpers::acf_source_field_options();
$chk( 'the settings offer an unprefixed field', isset( $options[ $text ] ), true );
$chk( '... and not a prefixed one', isset( $options[ $prefixed ] ), false );
$targets = ConfigHelpers::acf_computed_target_options();
$chk( 'the computed field settings offer it too', isset( $targets[ $computed ] ), true );
$chk( '... and its repeater subfields', isset( $targets[ \BWS\MetaConductor\RuleTypes\FieldFromPatternRules::ROW_PREFIX . "$rows|field_mcs_line" ] ), true );

mc_write_ordered_rules( array(), OptionRuleStorage::KIND_TERM );
mc_write_ordered_rules( array(), OptionRuleStorage::KIND_FORMAT );
$parent = wp_insert_post( array( 'post_type' => 'mc_section', 'post_status' => 'publish', 'post_title' => 'MCS Parent' ) );
$child  = wp_insert_post( array( 'post_type' => 'mc_section', 'post_status' => 'publish', 'post_title' => 'MCS Child', 'post_parent' => $parent ) );
update_field( 'field_mcs_text', 'A', $parent );
update_field( 'field_mcs_list', array( $item ), $parent );
update_field( 'field_mcs_pref', 'P', $parent );
update_post_meta( $parent, 'mcs_prefixed_mcs_pref', 'P' );
update_field( 'field_mcs_rows', array( array( 'field_mcs_cell' => 'one' ) ), $child );
$d->drain();

// Plain values, reference rows and compound keys included in the search.
$stored = function () use ( $child ) {
	wp_cache_delete( $child, 'post_meta' );
	$out = array();
	foreach ( get_post_meta( $child ) as $key => $values ) {
		if ( false !== strpos( $key, 'mcs_' ) && '_' !== $key[0] ) {
			$out[ $key ] = maybe_unserialize( $values[0] );
		}
	}
	ksort( $out );
	return $out;
};
$clear = function () use ( $child, $stored ) {
	foreach ( array_keys( $stored() ) as $key ) {
		if ( 0 !== strpos( $key, 'mcs_rows' ) ) {
			delete_post_meta( $child, $key );
			delete_post_meta( $child, "_$key" );
		}
	}
};
$run = function ( $rule, $kind ) use ( $d, $child ) {
	mc_write_ordered_rules( array( $rule ), $kind );
	$d->drain_post( $child );
	$d->drain();
	mc_write_ordered_rules( array(), $kind );
};
$copy = function ( $source ) {
	return array( 'type' => 'field_from_related_post', 'relationship' => 'parent', 'enabled' => true, 'post_types' => array( 'mc_section' ), 'source_field' => $source, 'copy_target' => '', 'conflict_handling' => 'merge' );
};

foreach ( array( 'single field' => $text, 'whole group' => 'group_mcs' ) as $mode => $source ) {
	$clear();
	$run( $copy( $source ), OptionRuleStorage::KIND_TERM );
	$got = $stored();
	$chk( "copy, $mode: the text field", $got['mcs_text'] ?? null, 'A' );
	$chk( "copy, $mode: nothing under a compound or prefixed name", array_values( preg_grep( '/^field_|prefixed/', array_keys( $got ) ) ), array() );
}
$chk( 'copy, whole group: the relationship list', array_map( 'intval', (array) ( $stored()['mcs_list'] ?? array() ) ), array( $item ) );
$chk( '... with its reference row', get_post_meta( $child, '_mcs_list', true ), 'field_mcs_list' );

$pattern = function ( $target ) {
	return array( 'type' => 'field_from_pattern', 'enabled' => true, 'post_types' => array( 'mc_section' ), 'target_field' => $target, 'pattern' => '{default_title}!', 'output' => 'text' );
};
$run( $pattern( $computed ), OptionRuleStorage::KIND_FORMAT );
$chk( 'computed field writes its own name', $stored()['mcs_computed'] ?? null, 'MCS Child!' );

$row = array( 'pattern' => '{meta:mcs_cell}!' ) + $pattern( \BWS\MetaConductor\RuleTypes\FieldFromPatternRules::ROW_PREFIX . "$rows|field_mcs_line" );
$run( $row, OptionRuleStorage::KIND_FORMAT );
$chk( 'computed field writes each repeater row', $stored()['mcs_rows_0_mcs_line'] ?? null, 'one!' );

// Two names for one stored field: the Clone's compound key and the plain name.
$meta = \BWS\MetaConductor\RuleTypes\FieldFromRelatedPostRules::META;
$to_meta = function ( $source, $name ) use ( $copy, $meta ) {
	return array( 'copy_target' => $meta, 'target_meta' => $name ) + $copy( $source );
};
$found = \BWS\MetaConductor\Admin\CollisionDetector::detect( OptionRuleStorage::KIND_TERM, array( $copy( $text ), $to_meta( 'field_mcs_text', 'mcs_text' ) ) );
$chk( 'two rules writing one field are reported', count( $found ), 1 );

// A source that no longer exists is not an empty one.
update_post_meta( $child, 'mcs_keep', 'keep' );
$run( array( 'conflict_handling' => 'replace' ) + $to_meta( 'field_mcs_gone', 'mcs_keep' ), OptionRuleStorage::KIND_TERM );
$chk( 'an Owning copy from a missing source keeps the target', get_post_meta( $child, 'mcs_keep', true ), 'keep' );

wp_delete_post( $child, true );
wp_delete_post( $parent, true );
mc_restore();
$d->drain();

WP_CLI::log( sprintf( '[sweep acf-seamless-fields] %d passed, %d failed', $pass, $fail ) );
if ( $fail ) {
	WP_CLI::error( sprintf( 'acf-seamless-fields sweep FAILED (%d assertions).', $fail ) );
}
