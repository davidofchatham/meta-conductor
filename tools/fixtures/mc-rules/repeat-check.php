<?php
/**
 * Repeat check: a second pass over a settled post must change nothing.
 *
 * A post can take several passes per request and another on every save, so a rule
 * that answers differently when it runs again eats terms or grows titles. A sweep
 * that asserts after one pass cannot see that.
 *
 * run-sweep.php turns this on for every step. mc_assert() then repeats the passes
 * made since the last assertion and fails the step when a post's row, terms or
 * meta change, or when the repeat saves the post row again. Term and meta writes
 * that cancel out are fine: two rules in one list may add and remove the same term
 * in every pass. Under a plain `wp eval-file` nothing is watched and
 * mc_repeat_check() does nothing.
 *
 * The repeat runs in a forked child, inside a transaction that is never
 * committed, so the step keeps its own memos, queue, counters and database.
 *
 * Skipped, because a second pass may rightly differ: a post still queued, and a
 * post whose rules were rewritten after its pass. A step that changes a settled
 * post behind the plugin's back, or asserts an unsettled state on purpose, calls
 * mc_repeat_skip() first. A failure with an open issue is named with
 * mc_repeat_known(), which fails the step once the failure is gone.
 *
 * @package Meta_Conductor
 */

use BWS\MetaConductor\Core\TermDispatcher;

/**
 * Give a forked child its own database connection. The inherited handles stay
 * referenced: destroying one closes the socket the parent still uses. For the same
 * reason the child must leave through pcntl_exec(), never a normal exit.
 */
function mc_fork_own_db() {
	global $wpdb;
	$GLOBALS['mc_fork_inherited_db'][] = $wpdb->dbh;
	$wpdb->dbh                         = null;
	$wpdb->ready                       = false;
	$wpdb->db_connect( false );
	// Whatever was cached before the fork may be stale by now.
	wp_cache_flush();
}

/** Start recording which posts take a term pass, a format pass, or both. */
function mc_repeat_watch() {
	$GLOBALS['mc_repeat_seen'] = array();
	$GLOBALS['mc_repeat_done'] = 0;
	foreach ( array( 'term', 'format' ) as $pass ) {
		add_filter(
			"meta_conductor_{$pass}_pass_enabled",
			function ( $enabled, $post_id ) use ( $pass ) {
				// The bulk applier asks this too, ahead of a batch. Only a pass counts.
				$caller = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS );
				if ( $enabled && in_array( 'run_pass', array_column( $caller, 'function' ), true ) ) {
					$GLOBALS['mc_repeat_seen'][ (int) $post_id ][ $pass ] = mc_repeat_rules();
				}
				return $enabled;
			},
			PHP_INT_MAX,
			2
		);
	}
}

/** Forget the passes made so far: the next assertion is about a state a second pass may change. */
function mc_repeat_skip() {
	$GLOBALS['mc_repeat_seen'] = array();
}

/**
 * Expect a failure an open issue already covers. It is logged, not counted, and a
 * step that no longer produces it fails until the call is removed.
 *
 * @param string $pattern Regex over the failure text.
 * @param string $ref     The issue, e.g. '#102'.
 */
function mc_repeat_known( $pattern, $ref ) {
	$GLOBALS['mc_repeat_known'][ $pattern ] = array( 'ref' => $ref, 'hits' => 0 );
}

/** The mc_repeat_known() entries nothing matched. Empty outside run-sweep.php. */
function mc_repeat_stale_known() {
	return array_filter( $GLOBALS['mc_repeat_known'] ?? array(), fn( $known ) => 0 === $known['hits'] );
}

/** Fingerprint of the stored rules. */
function mc_repeat_rules() {
	return md5( serialize( get_option( 'bws_meta_conductor_settings' ) ) );
}

/** What a pass may change on a post. */
function mc_repeat_state( $post_id ) {
	clean_post_cache( $post_id );
	$post  = get_post( $post_id );
	$state = array();
	foreach ( array( 'post_title', 'post_name', 'post_status', 'post_parent', 'post_content', 'post_excerpt' ) as $column ) {
		$state[ $column ] = $post->$column;
	}
	foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
		$ids = wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'ids' ) );
		sort( $ids );
		$state[ "terms {$taxonomy}" ] = $ids;
	}
	foreach ( get_post_meta( $post_id ) as $key => $values ) {
		$state[ "meta {$key}" ] = $values;
	}
	return $state;
}

/**
 * Repeat every pass made since the last call and fail the step on any difference.
 *
 * @param string $label The assertion this precedes, for the failure line.
 */
function mc_repeat_check( $label ) {
	$seen = $GLOBALS['mc_repeat_seen'] ?? array();
	if ( ! $seen ) {
		return;
	}

	$dispatcher = TermDispatcher::instance();
	$dirty      = new ReflectionProperty( $dispatcher, 'dirty' );
	$draining   = new ReflectionProperty( $dispatcher, 'draining' );
	if ( $draining->getValue( $dispatcher ) ) {
		return;
	}
	$GLOBALS['mc_repeat_seen'] = array();

	$rules  = mc_repeat_rules();
	$queued = $dirty->getValue( $dispatcher );
	foreach ( $seen as $id => $passes ) {
		if ( isset( $queued[ $id ] ) || array_unique( array_values( $passes ) ) !== array( $rules ) || ! get_post( $id ) ) {
			unset( $seen[ $id ] );
		}
	}
	if ( ! $seen ) {
		return;
	}

	$report = tempnam( sys_get_temp_dir(), 'mc-repeat-' );
	$pid    = pcntl_fork();
	if ( -1 === $pid ) {
		WP_CLI::error( 'mc_repeat_check: fork failed' );
	}

	if ( 0 === $pid ) {
		try {
			mc_fork_own_db();
			$problems = mc_repeat_run( $seen, $dispatcher, $dirty );
		} catch ( \Throwable $e ) {
			$problems = array( 'the repeat died: ' . $e->getMessage() );
		}
		file_put_contents( $report, wp_json_encode( $problems ) );
		pcntl_exec( '/bin/true' );
	}

	pcntl_waitpid( $pid, $status );
	$problems = json_decode( (string) file_get_contents( $report ), true );
	unlink( $report );
	$GLOBALS['mc_repeat_done'] += count( $seen );

	// An empty report means the child died before it could answer.
	foreach ( is_array( $problems ) ? $problems : array( 'the repeat died' ) as $problem ) {
		foreach ( $GLOBALS['mc_repeat_known'] ?? array() as $pattern => $known ) {
			if ( preg_match( $pattern, $problem ) ) {
				$GLOBALS['mc_repeat_known'][ $pattern ]['hits']++;
				WP_CLI::log( "KNOWN {$known['ref']} repeat, before \"{$label}\": {$problem}" );
				continue 2;
			}
		}
		$GLOBALS['mc_assert_failures'] = ( $GLOBALS['mc_assert_failures'] ?? 0 ) + 1;
		WP_CLI::log( "FAIL repeat, before \"{$label}\": {$problem}" );
	}
}

/** The child's half: repeat each post's passes, and describe what moved. */
function mc_repeat_run( array $seen, TermDispatcher $dispatcher, ReflectionProperty $dirty ) {
	global $wpdb;
	$wpdb->query( 'START TRANSACTION' );
	$dirty->setValue( $dispatcher, array() );

	$writes = array();
	add_filter(
		'query',
		function ( $sql ) use ( &$writes, $wpdb ) {
			if ( preg_match( "/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b.{0,20}`?{$wpdb->posts}\b/i", $sql ) ) {
				$writes[] = preg_replace( '/\s+/', ' ', $sql );
			}
			return $sql;
		}
	);

	$format   = ( new ReflectionProperty( $dispatcher, 'format' ) )->getValue( $dispatcher );
	$problems = array();
	foreach ( $seen as $id => $passes ) {
		$before = mc_repeat_state( $id );
		$writes = array();
		if ( isset( $passes['term'], $passes['format'] ) ) {
			$dispatcher->drain_post( $id );
		} elseif ( isset( $passes['term'] ) ) {
			$dispatcher->run_pass( $id );
		} else {
			$format->run_pass( $id );
		}
		$written = $writes;
		$after   = mc_repeat_state( $id );

		$moved = array();
		foreach ( array_keys( $before + $after ) as $key ) {
			if ( ( $before[ $key ] ?? null ) !== ( $after[ $key ] ?? null ) ) {
				$moved[] = "{$key} " . wp_json_encode( $before[ $key ] ?? null ) . ' -> ' . wp_json_encode( $after[ $key ] ?? null );
			}
		}
		if ( $moved ) {
			$problems[] = "post {$id} changed: " . implode( '; ', $moved );
		} elseif ( $written ) {
			$problems[] = "post {$id} did not change but was written " . count( $written ) . ' time(s), first: ' . $written[0];
		}
	}

	$wpdb->query( 'ROLLBACK' );
	return $problems;
}
