<?php
/**
 * Run several steps of ONE sweep file from a single WordPress bootstrap.
 *
 *   wp eval-file .../run-sweep.php sweep-term-count.php flat tree-on bulk restore --allow-root
 *
 * WP-CLI spends about three seconds loading the site before a sweep step runs a
 * line, and most steps take less than one. Booting once and FORKING per step keeps
 * what a separate `wp eval-file` gives each step: its own request. Memos, the
 * dispatcher queue, the object cache and the `shutdown` flush start from the
 * bootstrapped state and die with the child. Nothing is shared between steps but
 * the database, exactly as before. Do not run the steps in-process: several
 * sweeps say "one scenario per eval" for that reason.
 *
 * Each child opens its own database connection and leaves through
 * pcntl_exec(), never a normal exit. A normal exit would close the connection
 * the parent still holds (same socket) and break the next step.
 *
 * Every step also gets the repeat check (repeat-check.php): a second pass over a
 * settled post must change and write nothing.
 *
 * A sweep file with no steps takes `-` in place of a step name.
 *
 * Exit status is nonzero if any step failed an mc_assert(), errored or died, so it drops into the same
 * checks as a single eval-file.
 *
 * @package Meta_Conductor
 */

if ( ! function_exists( 'pcntl_fork' ) ) {
	WP_CLI::error( 'run-sweep.php needs the pcntl extension; run the steps one eval-file at a time.' );
}

/** Records whether the step called WP_CLI::error(), which exits without a return value. */
class Mc_Run_Sweep_Logger extends \WP_CLI\Loggers\Regular {
	public static $errored = false;

	public function error( $message, $label = 'Error' ) {
		self::$errored = true;
		parent::error( $message, $label );
	}
}

$file  = $args[0] ?? '';
$steps = array_slice( $args, 1 );
$path  = __DIR__ . '/' . basename( $file );
if ( '' === $file || ! is_file( $path ) || ! $steps ) {
	WP_CLI::error( 'Usage: run-sweep.php <sweep-file.php> <step> [<step>...]' );
}

require_once __DIR__ . '/repeat-check.php';

$failed  = array();
$repeats = 0;
foreach ( $steps as $step ) {
	WP_CLI::log( "== {$file} [{$step}]" );
	$mark = sys_get_temp_dir() . '/mc-run-sweep-' . getmypid() . '-' . $step;
	@unlink( $mark );

	$pid = pcntl_fork();
	if ( -1 === $pid ) {
		WP_CLI::error( 'fork failed' );
	}

	if ( 0 === $pid ) {
		mc_fork_own_db();
		mc_repeat_watch();

		WP_CLI::set_logger( new Mc_Run_Sweep_Logger( false ) );
		register_shutdown_function(
			function () use ( $mark ) {
				// A failed mc_assert() only logs, so it counts as a failed step too.
				$stale = mc_repeat_stale_known();
				foreach ( $stale as $known ) {
					WP_CLI::log( "FAIL repeat: {$known['ref']} no longer fails here, remove its mc_repeat_known()" );
				}
				$failed = $stale || Mc_Run_Sweep_Logger::$errored || ! empty( $GLOBALS['mc_assert_failures'] );
				file_put_contents( $mark, ( $failed ? 'fail' : 'ok' ) . ' ' . $GLOBALS['mc_repeat_done'] );
				pcntl_exec( '/bin/true' );
			}
		);

		$run = function ( $sweep_path, $sweep_args ) {
			$args = $sweep_args;
			include $sweep_path;
		};
		$run( $path, '-' === $step ? array() : array( $step ) );
		exit( 0 );
	}

	pcntl_waitpid( $pid, $status );
	list( $result, $repeated ) = explode( ' ', is_file( $mark ) ? (string) file_get_contents( $mark ) : 'died 0' );
	$repeats                  += (int) $repeated;
	@unlink( $mark );
	if ( 'ok' !== $result ) {
		$failed[] = "{$step} ({$result})";
	}
}

if ( $failed ) {
	WP_CLI::error( 'Failed: ' . implode( ', ', $failed ) );
}
WP_CLI::success( sprintf( '%s: %d step(s) passed, %d pass(es) repeated', $file, count( $steps ), $repeats ) );
