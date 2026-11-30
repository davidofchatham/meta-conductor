<?php
/**
 * Date-window rule: which configured windows a rule acts on (FW-37).
 *
 * A malformed window makes the rule inert. A date that is missing, is not a
 * real Y-m-d, or a start after the end all leave the rule touching nothing:
 * no apply, no removal, no cron selection. Before this, an unparseable start
 * compared as a string above every date and REMOVED the target term, and an
 * unparseable end applied it forever.
 *
 * Expected values are literals from the FW-37 decision, not recomputed.
 *
 * Run:  php tests/verify-date-window.php
 *
 * @package Meta_Conductor
 */

if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}
define('BWS_META_CONDUCTOR_PATH', dirname(__DIR__) . '/');

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/autoload.php';

use BWS\MetaConductor\Handlers\TermsFromDateWindowHandler;

$cases = [
    'well-formed window'           => [['start_date' => '2026-12-01', 'end_date' => '2026-12-31'], ['2026-12-01', '2026-12-31']],
    'one-day window'               => [['start_date' => '2026-12-01', 'end_date' => '2026-12-01'], ['2026-12-01', '2026-12-01']],
    'missing start'                => [['end_date' => '2026-12-31'], null],
    'empty start'                  => [['start_date' => '', 'end_date' => '2026-12-31'], null],
    'missing end'                  => [['start_date' => '2026-12-01'], null],
    'empty end'                    => [['start_date' => '2026-12-01', 'end_date' => ''], null],
    'unparseable start'            => [['start_date' => 'not-a-date', 'end_date' => '2026-12-31'], null],
    'unparseable end'              => [['start_date' => '2026-12-01', 'end_date' => 'not-a-date'], null],
    'impossible date (rollover)'   => [['start_date' => '2026-02-30', 'end_date' => '2026-03-31'], null],
    'Ymd shape, not Y-m-d'         => [['start_date' => '20261201', 'end_date' => '2026-12-31'], null],
    'trailing time'                => [['start_date' => '2026-12-01 00:00:00', 'end_date' => '2026-12-31'], null],
    'reversed range'               => [['start_date' => '2026-12-31', 'end_date' => '2026-12-01'], null],
    'non-string start'             => [['start_date' => ['2026-12-01'], 'end_date' => '2026-12-31'], null],
];

$failures = 0;
foreach ($cases as $label => [$rule, $want]) {
    $got = TermsFromDateWindowHandler::window($rule);
    if ($got !== $want) {
        $failures++;
        fwrite(STDERR, sprintf("FAIL %s: want %s, got %s\n", $label, json_encode($want), json_encode($got)));
    }
}

if ($failures) {
    fwrite(STDERR, "verify-date-window: {$failures} failure(s).\n");
    exit(1);
}
echo 'verify-date-window: ' . count($cases) . " cases OK.\n";
