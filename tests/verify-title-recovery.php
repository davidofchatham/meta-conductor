<?php
/**
 * H19 — Title recovery harness.
 *
 * `Tokens\TitleRecovery` is string logic, so it is run here on host PHP against
 * the real `TokenEngine`, over every pattern with every pair of base titles:
 * after a retitle the rule's text comes off exactly once and the author's words
 * stay. `wp_kses` and `force_balance_tags` are stand-ins, so what WordPress
 * itself filters is swept on the testbed (`sweep-title-slug-repeats.php`).
 *
 * KNOWN LIMITS, each pinned below so a change to one is seen:
 *   - Text the rule adds, typed by the author at that end, is read as the rule's.
 *   - Added text the author edited is the author's own, and the rule adds again.
 *   - A base the added text repeats, with text on both sides, can leave the old
 *     suffix in the base when the field changes in the same save.
 *   - A recorded base that already holds the suffix keeps it.
 *   - With no record, only doubled spaces in the base are allowed for. Doubled
 *     spaces in the prefix's own words, or a tab or non-breaking space after
 *     it, make the rule add the prefix again; doubled spaces in the suffix
 *     leave it in the base.
 *
 * Run:  php tests/verify-title-recovery.php   (local PHP CLI, no WP needed)
 *
 * @package Meta_Conductor
 */

if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}

require dirname(__DIR__) . '/autoload.php';

use BWS\MetaConductor\Tokens\OutputPolicy;
use BWS\MetaConductor\Tokens\TitleRecovery;
use BWS\MetaConductor\Tokens\TokenEngine;
use BWS\MetaConductor\Tokens\TokenSourceInterface;

$fail  = [];
$total = 0;
$check = function (string $name, $got, $want) use (&$fail, &$total) {
    $total++;
    if ($got !== $want) { $fail[] = "$name: got " . var_export($got, true) . ', want ' . var_export($want, true); }
};

// --- Stand-ins: kses on a title for a user without unfiltered_html, and tag balancing. ---

$filter = static function (string $title): string {
    $title = preg_replace('#</?(?!(?:a|b|i|em|strong)\b)[a-z][^>]*>#i', '', $title);
    $title = preg_replace('/&(?!#?\w+;)/', '&amp;', $title);
    return preg_replace('#<(?![/a-z])#i', '&lt;', $title);
};
// Only "is it unchanged?" is read, so an unbalanced string just comes back different.
$balance = static function (string $html): string {
    preg_match_all('#<(/?)([a-z]+)[^>]*>#i', $html, $tags, PREG_SET_ORDER);
    $open = [];
    foreach ($tags as [, $slash, $name]) {
        if ($slash === '') { $open[] = $name; }
        elseif (array_pop($open) !== $name) { return "$html\0"; }
    }
    return $open ? "$html\0" : $html;
};

$recovery = new TitleRecovery($filter, $balance);

/** The pattern rendered as the handler renders it, with `{meta:code}` holding $code. */
$render = static function (string $pattern, string $base, bool $guard, string $code): string {
    $source = new class($code) implements TokenSourceInterface {
        public function __construct(private string $code) {}
        public function field(string $key): mixed { return $this->code; }
        public function terms(string $taxonomy): array { return []; }
        public function published(): ?\DateTimeInterface { return null; }
        public function modified(): ?\DateTimeInterface { return null; }
        public function slug(): string { return ''; }
        public function related(string $relation, string $field = ''): ?TokenSourceInterface { return null; }
    };
    return TokenEngine::render($pattern, $source, OutputPolicy::title(), ['default_title' => $base], $guard ? $base : null);
};

/** The base recovered when the field now holds $code. */
$recover = static function (string $pattern, string $submitted, string $applied, string $raw, string $code)
    use ($recovery, $render): string {
    return $recovery->base($pattern, $submitted, $applied, $raw,
        static fn(string $base, bool $guard): string => $render($pattern, $base, $guard, $code));
};

/** The pattern as an author types it: spaces are not collapsed. */
$typed = static fn(string $pattern, string $base, string $code): string =>
    strtr($pattern, ['{default_title}' => $base, '{meta:code}' => $code]);

$spaces = static fn(string $s): string => preg_replace('/\s{2,}/', ' ', $s);

// --- Every pattern with every pair of base titles. --------------------------

$patterns = [
    // prefix
    'Event: {default_title}', 'The {default_title}', 'R&D: {default_title}', 'Class of {meta:code}: {default_title}',
    // suffix
    '{default_title} (draft)', '{default_title} R&D', '{default_title} < 5',
    '{default_title} - {meta:code}', '{default_title} ({meta:code})',
    // both
    'Event: {default_title} - {meta:code}', '[{default_title}]', '{meta:code} / {default_title} / end',
    // tags
    '{default_title}<sup>1</sup>', '<sub>x</sub>{default_title}', '<b>{default_title}</b>', '{default_title} H<sub>2</sub>O',
];
$bases = ['Alpha', 'My  Talk', 'AT&T', 'The Band', 'Class', 'Event', '5 < 6', 'Éclair Über', 'Rock & Roll: Live - Tonight'];
$old_code = 'Q7';
$new_code = 'Z9';

foreach ($patterns as $pattern) {
    foreach ($bases as $old) {
        $applied = $render($pattern, $old, true, $old_code);
        foreach ($bases as $new) {
            if ($new === $old) { continue; }
            $at = "$pattern [$old -> $new]";

            // name => [submitted, applied, raw, field value now]
            $cases = [
                'untouched'                    => [$applied, $applied, $old, $new_code],
                'retitled, text kept'          => [$typed($pattern, $new, $old_code), $applied, $old, $old_code],
                'retitled, text removed'       => [$new, $applied, $old, $old_code],
                'retitled and field changed'   => [$typed($pattern, $new, $old_code), $applied, $old, $new_code],
                'saved by a filtered user'     => [$filter($typed($pattern, $new, $old_code)), $filter($applied), $old, $old_code],
                'carried before the first run' => [$typed($pattern, $new, $old_code), '', '', $old_code],
            ];
            // Known limit: "The Band" under "The {default_title}" reads as "Band".
            if ($pattern === 'The {default_title}' && $new === 'The Band') {
                unset($cases['retitled, text removed']);
            }

            foreach ($cases as $name => [$submitted, $was, $raw, $code]) {
                $base = $recover($pattern, $submitted, $was, $raw, $code);
                $want = $name === 'untouched' ? $old : $new;
                $check("$at, $name", $spaces($filter($base)), $spaces($filter($want)));
                // The next pass writes the rule's text once around those words.
                $check("$at, $name, next title", $filter($render($pattern, $base, true, $code)),
                    $filter($render($pattern, $want, true, $code)));
            }
        }
    }
}

// --- Text on both sides: one end kept. --------------------------------------

$p = 'Event: {default_title} - {meta:code}';
$check('only the prefix kept', $recover($p, 'Event: Beta', 'Event: Alpha - x', 'Alpha', 'x'), 'Beta');
$check('only the suffix kept', $recover($p, 'Beta - x', 'Event: Alpha - x', 'Alpha', 'x'), 'Beta');

// --- Where the rule's text and the author's words can be confused. ----------

$check('a base with doubled spaces',
    $recover('{default_title} - {meta:code}', 'New - x', 'My Talk - x', 'My  Talk', 'y'), 'New');
$check('a base the pattern\'s own text repeats',
    $recover('Class of {meta:code}: {default_title}', 'Class of 2026: Dinner', 'Class of 2026: Class', 'Class', '2027'), 'Dinner');
foreach (['{default_title}<sup>1</sup>', '<sub>x</sub>{default_title}'] as $p) {
    $check("$p: a stripped tag against the base leaves no half tag",
        $recover($p, str_replace('{default_title}', 'Beta', $p), str_replace('{default_title}', 'Alpha', $p), 'Alpha', ''), 'Beta');
}
$check('"The The Band" loses the rule\'s word only',
    $recover('The {default_title}', 'The The Band', 'The Group', 'Group', ''), 'The Band');
$check('"The Band Band" loses the rule\'s word only',
    $recover('{default_title} Band', 'The Band Band', 'Group Band', 'Group', ''), 'The Band');

// --- Other rules. -----------------------------------------------------------

$check('no record, a base with doubled spaces',
    $recover('Event: {default_title}', 'Event: My  Talk', '', '', ''), 'My  Talk');
$p = '{default_title} - {meta:code}';
$check('letter case is ignored', $recover($p, 'Beta - X', 'Alpha - x', 'Alpha', 'x'), 'Beta');
$check('the new field value typed by the author comes off', $recover($p, 'Beta - y', 'Alpha - x', 'Alpha', 'y'), 'Beta');
$check('a value the rule would not add back is kept',
    $recover('{default_title} {meta:code}', '2026 Report 2026', '', '', '2026'), '2026 Report 2026');
$check('a title that is only the rule\'s text is kept whole', $recover('Event: {default_title}', 'Event: ', 'Event: Alpha', 'Alpha', ''), 'Event: ');

// --- same_title(). ----------------------------------------------------------

$check('a filtered and an unfiltered title are one', $recovery->same_title('R&D H<sub>2</sub>O', 'R&amp;D H2O'), true);
$check('different words are not', $recovery->same_title('Alpha', 'Beta'), false);

// --- Known limits. ----------------------------------------------------------

$check('LIMIT: the rule\'s text typed by the author is taken as the rule\'s',
    $recover('The {default_title}', 'The Band', 'The Group', 'Group', ''), 'Band');
$check('LIMIT: edited added text is the author\'s own', $recover($p, 'Beta - q', 'Alpha - x', 'Alpha', 'x'), 'Beta - q');
$check('LIMIT: a base the suffix repeats, field changed too',
    $recover('Go {default_title} - {meta:code}', 'Go New - x', 'Go x - x', 'x', 'y'), 'New - x');
$check('LIMIT: a recorded base holding the suffix keeps it', $recover($p, 'Beta - x', 'Beta - x', 'Beta - x', 'y'), 'Beta - x');
foreach (['Big  Day: Talk', "Big Day:\tTalk", "Big Day:\u{A0}Talk"] as $title) {
    $check('LIMIT: no record, other whitespace in or after the prefix: ' . json_encode($title),
        $recover('Big Day: {default_title}', $title, '', '', ''), $title);
}
$check('LIMIT: no record, a doubled space in the suffix',
    $recover($p, 'Talk -  x', '', '', 'x'), 'Talk -  x');

// --- Report. ----------------------------------------------------------------

if ($fail) {
    fwrite(STDERR, "\nTITLE-RECOVERY FAIL — " . count($fail) . "/$total assertions failed:\n");
    foreach (array_slice($fail, 0, 40) as $f) { fwrite(STDERR, "  \xE2\x9C\x97 $f\n"); }
    exit(1);
}
fwrite(STDOUT, "TITLE-RECOVERY OK — all $total assertions passed (pattern x base matrix, confusable text, known limits).\n");
exit(0);
