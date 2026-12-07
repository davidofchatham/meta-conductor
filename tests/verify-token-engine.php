<?php
/**
 * H17 — Token engine harness (FW-40).
 *
 * Renders patterns through `Tokens\TokenEngine::render()` on host PHP, fed by a
 * fake array-backed source, and asserts the rendered strings — never segments
 * or private helpers.
 *
 * Two halves:
 *   - the golden table (`tests/fixtures/token-engine-golden.json`), captured
 *     from `TitleSlugFromPatternHandler` BEFORE the engine moved out of it. Every resolver
 *     row replays here with the same inputs, so the extraction is proven, not
 *     asserted. The stub sanitizer is a LOOKUP into the `sanitize_title` pairs
 *     the capture logged: an input it never saw fails rather than guessing.
 *   - targeted cases for the engine's contract: empty-token drop, trailing
 *     literals, dangling punctuation, the guard only when a base is passed,
 *     bound variables never guarded, unknown and non-scalar values.
 *
 * The golden's `rules` table exercises `resolve_rule_output()`, which stays in
 * the handler — that half is checked on the testbed by
 * `tools/fixtures/mc-rules/golden-token-engine.php check`.
 *
 * Run: php tests/verify-token-engine.php   (local PHP CLI, no WP needed)
 *
 * @package Meta_Conductor
 */

if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}
define('BWS_META_CONDUCTOR_PATH', dirname(__DIR__) . '/');

require dirname(__DIR__) . '/autoload.php';

use BWS\MetaConductor\Tokens\OutputPolicy;
use BWS\MetaConductor\Tokens\TokenEngine;
use BWS\MetaConductor\Tokens\TokenSourceInterface;

$fail  = [];
$total = 0;
$check = function (string $name, bool $cond) use (&$fail, &$total) {
    $total++;
    if (!$cond) {
        $fail[] = $name;
    }
};

final class FakeTokenSource implements TokenSourceInterface {
    /** @param array $terms taxonomy => [[name, slug], ...] */
    public function __construct(
        private array $meta,
        private array $terms = [],
        private ?\DateTimeInterface $published = null,
        private ?\DateTimeInterface $modified = null,
        private string $slug = '',
        /** @var array<string,TokenSourceInterface> relation (or `relation:field`) => the related post's source */
        private array $related = [],
    ) {}

    public function field(string $key): mixed {
        return $this->meta[$key] ?? '';
    }

    public function terms(string $taxonomy): array {
        return array_map(static fn($t) => (object) ['name' => $t[0], 'slug' => $t[1]], $this->terms[$taxonomy] ?? []);
    }

    public function published(): ?\DateTimeInterface {
        return $this->published;
    }

    public function modified(): ?\DateTimeInterface {
        return $this->modified;
    }

    public function slug(): string {
        return $this->slug;
    }

    public function related(string $relation, string $field = ''): ?TokenSourceInterface {
        return $this->related[$field === '' ? $relation : "$relation:$field"] ?? null;
    }
}

// --- Golden replay. ---------------------------------------------------------

$golden = json_decode((string) file_get_contents(__DIR__ . '/fixtures/token-engine-golden.json'), true);
if (!is_array($golden)) {
    fwrite(STDERR, "TOKEN-ENGINE FAIL — cannot read tests/fixtures/token-engine-golden.json\n");
    exit(1);
}

// Replay under the capture's clocks. Every date reads the site zone (04), and
// the server zone is kept as captured so a server-zone leak would show.
date_default_timezone_set($golden['server_timezone']);
$site_tz = $golden['site_timezone'];
function wp_timezone(): \DateTimeZone {
    return new \DateTimeZone($GLOBALS['site_tz']);
}

$unseen   = [];
$sanitize = static function (string $raw) use ($golden, &$unseen): string {
    if (!array_key_exists($raw, $golden['sanitize_title'])) {
        $unseen[$raw] = true;
        return $raw;
    }
    return $golden['sanitize_title'][$raw];
};

$source = new FakeTokenSource(
    $golden['source']['meta'],
    $golden['source']['terms'],
    new \DateTimeImmutable($golden['post_date'], new \DateTimeZone($golden['site_timezone']))
);
$title = OutputPolicy::title();
$slug  = OutputPolicy::slug($sanitize);

foreach ($golden['resolver'] as $i => $row) {
    $is_slug = $row['context'] === 'slug';
    $base    = $row['computed_title'];
    $vars    = ['default_title' => $base, 'default_slug' => $sanitize($base)];
    $guard   = $row['guard'] ? ($is_slug ? $sanitize($base) : $base) : null;

    $out = TokenEngine::render($row['pattern'], $source, $is_slug ? $slug : $title, $vars, $guard);
    $check(sprintf('golden #%d %s %s base=%s guard=%s: expected %s got %s',
        $i, json_encode($row['pattern']), $row['context'], json_encode($base),
        $row['guard'] ? 'on' : 'off', json_encode($row['out']), json_encode($out)), $out === $row['out']);
}
$check('stub sanitizer saw only inputs the capture logged: ' . implode(', ', array_keys($unseen)), !$unseen);

// --- Targeted contract cases. ----------------------------------------------

$src = new FakeTokenSource(['a' => 'Alpha', 'b' => 'Beta', 'blank' => '', 'arr' => [1, 2], 'obj' => new \stdClass()]);
$r   = static fn(string $p, ?string $base = null, array $vars = []) => TokenEngine::render($p, $src, $title, $vars, $base);

$check('empty leading token drops its separator', $r('{meta:blank} - {meta:a}') === 'Alpha');
$check('empty trailing tokens drop their separators',
    $r('{meta:a} - {meta:blank} - {meta:missing}') === 'Alpha');
// FW-44's three named cases.
$check('empty middle token sheds one separator, not none',
    $r('{meta:a} - {meta:blank} - {meta:b}') === 'Alpha - Beta');
$check('bracket pair around an empty token goes whole', $r('{meta:a} ({meta:blank})') === 'Alpha');
$check('leading bracket pair around an empty token goes whole', $r('({meta:blank}) {meta:a}') === 'Alpha');
$check('trailing literal kept after a resolved token', $r('{meta:a} end') === 'Alpha end');
$check('trailing literal dropped when nothing resolved', $r('{meta:blank} end') === '');
$check('dangling opening punctuation stripped', $r('{meta:a} (') === 'Alpha' && $r('{meta:a} - [') === 'Alpha');
$check('guard drops a token already in the base', $r('{meta:a} {meta:b}', 'the alpha one') === 'Beta');
$check('no base, no guard', $r('{meta:a} {meta:b}') === 'Alpha Beta');
$check('empty base, no guard', $r('{meta:a} {meta:b}', '') === 'Alpha Beta');
$check('bound variable returned as-is and never guarded',
    $r('{default_title} {meta:b}', 'Alpha Beta', ['default_title' => 'Alpha']) === 'Alpha');
$check('unbound variable resolves empty', $r('{default_title} {meta:a}') === 'Alpha');
$check('unknown token resolves empty', $r('{meta:a} {mta:x} {meta:b}') === 'Alpha Beta');
$check('non-scalar field resolves empty', $r('{meta:arr}') === '' && $r('{meta:obj}') === '');
$check('non-scalar date field resolves empty', $r('{date_year:arr}') === '');

$check('slug policy sanitizes each token and collapses dashes',
    TokenEngine::render('--{meta:a}--{meta:b}--', $src, OutputPolicy::slug(static fn(string $v) => strtolower($v)))
        === 'alpha-beta');

// --- Separator cleanup (FW-44): the join test matrix's rows. -----------------
// From bws-gb-dynamic-tags-extensions tools/test/join-template-test.php, minus
// its `~…~` groups (no groups in this grammar) and its verbatim no-token
// format (here a pattern with nothing to resolve renders ''). `{N}` is slot N's
// value; '' is an empty token.

$cleanup = static function (array $values, string $format, ?OutputPolicy $policy = null) use ($title): string {
    $meta = [];
    foreach ($values as $n => $v) {
        $meta["v$n"] = $v;
    }
    $pattern = preg_replace('/\{(\d+)\}/', '{meta:v$1}', $format);
    return TokenEngine::render($pattern, new FakeTokenSource($meta), $policy ?? $title);
};
$dense = ['Dr.', 'Tom', 'M', 'Smith', 'Jr.', 'PhD', 'USN (Ret.)'];
$name  = '{1} {2} {3}. {4} {5}, {6}, {7}';
$rows  = [
    // Unit punctuation sheds with the token.
    ['mid-string period', 'Smith', ['', 'Smith'], '{1}. {2}'],
    ['dangling " sheds', "5'", ['5', ''], '{1}\'{2}"'],
    ['dangling \' sheds', '11"', ['', '11'], '{1}\'{2}"'],
    ['both empty', '', ['', ''], '{1}\'{2}"'],
    ["'0' is a real value", '5\'0"', ['5', '0'], '{1}\'{2}"'],
    ['middle initial period', 'Jane Smith', ['Jane', '', 'Smith'], '{1} {2}. {3}'],
    // Connectives.
    ['comma, first empty', 'Smith', ['', 'Smith'], '{1}, {2}'],
    ['comma, last empty', 'Smith', ['Smith', ''], '{1}, {2}'],
    ['middle empty keeps one comma', 'Jane, Smith', ['Jane', '', 'Smith'], '{1}, {2}, {3}'],
    ['colon, first empty', 'Smith', ['', 'Smith'], '{1}: {2}'],
    ['colon, last empty', 'Smith', ['Smith', ''], '{1}: {2}'],
    ['single-sided comma survives', 'Smith, PhD', ['Smith', '', 'PhD'], '{1} {2}, {3}'],
    ['adjacent empties cascade', 'Smith', ['', '', 'Smith'], '{1}, {2}, {3}'],
    // Brackets.
    ['round pair removed', 'Tom', ['Tom', ''], '{1} ({2})'],
    ['punctuation and pair removed', 'Tom', ['Tom', ''], '{1} ({2}.)'],
    ['pair kept around the survivor', '(Tom.)', ['', 'Tom'], '{1} ({2}.)'],
    ['square pair removed', 'Tom', ['Tom', ''], '{1} [{2}]'],
    ['both empty in brackets', '', ['', ''], '{1} ({2})'],
    // Floating separators.
    ['last empty looks left', 'Jane', ['Jane', ''], '{1} · {2}'],
    ['first empty looks right', 'Associate', ['', 'Associate'], '{1} · {2}'],
    ['middle empty looks right', 'a · c', ['a', '', 'c'], '{1} · {2} – {3}'],
    ['last of three looks left', 'a · b', ['a', 'b', ''], '{1} · {2} – {3}'],
    ['outer empties leave the middle', 'b', ['', 'b', ''], '{1} · {2} · {3}'],
    ['pipe', 'b', ['', 'b'], '{1} | {2}'],
    ['slash', 'a', ['a', ''], '{1} / {2}'],
    ['em dash', 'a', ['a', ''], '{1} — {2}'],
    ['hyphen, middle empty', 'a - c', ['a', '', 'c'], '{1} - {2} - {3}'],
    // Edges and survivors.
    ['trailing colon stripped', 'Author', ['Author', ''], '{1}: {2}'],
    ['pattern-final period kept', 'Smith.', ['', '', 'Smith'], '{1} {2}, {3}.'],
    ['period and comma both go', 'Smith', ['', 'Smith', ''], '{1}. {2}, {3}'],
    ['trailing quote never stripped', "5'", ['5', ''], '{1}\'{2}"'],
    ['literal beside survivor kept', 'Mr. Smith', ['Smith', ''], 'Mr. {1} · {2}'],
    ['survivor keeps its brackets', '(Tom.)', ['', 'Tom'], '{1} · ({2}.)'],
    ['hyphen inside a value untouched', 'e-mail', ['e-mail', ''], '{1} · {2}'],
    ['all empty with literals', '', [''], 'Mr. {1}'],
    ['"0" alone survives', '0', ['0'], '{1}'],
    // Edge gaps keep the old engine's reading: the literal in front of a trailing
    // empty token goes with it, and a leading empty token's literal goes too.
    ['trailing gap, separator then literal text', 'Alpha - Draft', ['Alpha', ''], '{1} - {2} - Draft'],
    ['trailing gap, slash then literal text', 'Alpha / Notes', ['Alpha', ''], '{1} / {2} / Notes'],
    ['trailing gap drops its label', 'Alpha', ['Alpha', ''], '{1} Vol. {2}'],
    ['trailing gap drops its label and separator', 'Alpha', ['Alpha', ''], '{1} - Vol. {2}'],
    ['trailing gap drops a joining word', 'Alpha', ['Alpha', ''], '{1} & {2}'],
    ['trailing gap drops its quote marks', 'Alpha', ['Alpha', ''], '{1} "{2}"'],
    ['leading gap drops its label', 'Alpha', ['', 'Alpha'], 'The {1} {2}'],
    ['leading gaps drop their labels and separators', 'Alpha', ['', '', 'Alpha'], 'A: {1} | B {2} - {3}'],
    // The full-name stress case.
    ['name: dense', 'Dr. Tom M. Smith Jr., PhD, USN (Ret.)', $dense, $name],
    ['name: sparse', 'Jane Johnson', ['', 'Jane', '', 'Johnson', '', '', ''], $name],
    ['name: no generation', 'Dr. Tom M. Smith, PhD, USN (Ret.)', array_replace($dense, [4 => '']), $name],
    ['name: no credential sheds one comma', 'Dr. Tom M. Smith Jr., USN (Ret.)', array_replace($dense, [5 => '']), $name],
    ['name: no honorific', 'Tom M. Smith Jr., PhD, USN (Ret.)', array_replace($dense, [0 => '']), $name],
    ['name: no middle initial', 'Dr. Tom Smith Jr., PhD, USN (Ret.)', array_replace($dense, [2 => '']), $name],
    ['name: no service', 'Dr. Tom M. Smith Jr., PhD', array_replace($dense, [6 => '']), $name],
    ['name: last name only', 'Smith', ['', '', '', 'Smith', '', '', ''], $name],
];
foreach ($rows as [$label, $expected, $values, $format]) {
    $got = $cleanup(array_combine(range(1, count($values)), $values), $format);
    $check("cleanup: $label — " . json_encode($format) . ' expected ' . json_encode($expected) . ' got ' . json_encode($got),
        $got === $expected);
    // Text and HTML outputs (FW-4) share the cleanup: no value above carries a
    // character either policy would change, so every row renders identically.
    foreach (['text' => OutputPolicy::text(), 'html' => OutputPolicy::html()] as $policy_label => $policy) {
        $got = $cleanup(array_combine(range(1, count($values)), $values), $format, $policy);
        $check("cleanup ($policy_label policy): $label — expected " . json_encode($expected) . ' got ' . json_encode($got),
            $got === $expected);
    }
}

// Value characters are never mistaken for the pattern's: a value that opens
// with a separator or a unit mark survives beside an empty token.
$check('a value starting with a separator keeps it', $cleanup([1 => '', 2 => '·5'], '{1} {2}') === '·5');
$check('a value starting with a unit mark keeps it', $cleanup([1 => '', 2 => '.5'], '{1}{2}') === '.5');

// Policies: the same cleanup serves every output.
$check('slug policy: empty middle token', TokenEngine::render('{meta:a}-{meta:blank}-{meta:b}', $src,
    OutputPolicy::slug(static fn(string $v) => strtolower($v))) === 'alpha-beta');
$check('slug policy: empty bracketed token', TokenEngine::render('{meta:a} ({meta:blank})', $src,
    OutputPolicy::slug(static fn(string $v) => strtolower($v))) === 'alpha');

// --- Text and HTML outputs (FW-4). ------------------------------------------
// Both: month NAMES, term NAMES, ', ' joiner (the title choices — a stored
// field is read by people, not routed through a URL), and no duplicate guard.

$text = OutputPolicy::text();
$html = OutputPolicy::html();
$psrc = new FakeTokenSource(
    ['amp' => 'Smith & Jones', 'tag' => '<b>x</b>', 'q' => '"a" \'b\'', 'dash' => 'a--b', 'a' => 'Alpha', 'b' => 'Beta', 'blank' => ''],
    ['genre' => [['Rock & Roll', 'rock-roll'], ['<i>Jazz</i>', 'jazz']]],
    new \DateTimeImmutable('2026-03-05 10:00:00', new \DateTimeZone('America/New_York'))
);
$p = static fn(string $pattern, OutputPolicy $policy, ?string $base = null, array $vars = [])
    => TokenEngine::render($pattern, $psrc, $policy, $vars, $base);

$check('text: values stored exactly as resolved',
    $p('{meta:amp}', $text) === 'Smith & Jones' && $p('{meta:tag}', $text) === '<b>x</b>'
    && $p('{meta:q}', $text) === '"a" \'b\'');
$check('text: dashes inside a value are not collapsed', $p('{meta:dash}', $text) === 'a--b');
$check('text: dashes between tokens are not collapsed', $p('{meta:a}--{meta:b}', $text) === 'Alpha--Beta');
$check('text: pattern literals verbatim', $p('<b>{meta:a}</b>', $text) === '<b>Alpha</b>');
$check('text: month name, term names sorted and comma-joined, first term',
    $p('{pub_month} {terms:genre} {term:genre}', $text) === 'March <i>Jazz</i>, Rock & Roll <i>Jazz</i>');

$check('html: literal markup kept, token value escaped',
    $p('<span class="cap">{meta:tag}</span>', $html) === '<span class="cap">&lt;b&gt;x&lt;/b&gt;</span>');
$check('html: ampersand and both quote kinds in a value escaped',
    $p('{meta:amp}', $html) === 'Smith &amp; Jones' && $p('{meta:q}', $html) === '&quot;a&quot; &#039;b&#039;');
$check('html: an already-escaped value is escaped again, never trusted',
    TokenEngine::render('{meta:e}', new FakeTokenSource(['e' => '&lt;']), $html) === '&amp;lt;');
$check('html: term names escaped, joiner and month name unchanged',
    $p('{pub_month}: {terms:genre}', $html) === 'March: &lt;i&gt;Jazz&lt;/i&gt;, Rock &amp; Roll'
    && $p('{term:genre}', $html) === '&lt;i&gt;Jazz&lt;/i&gt;');
$check('html: a bound variable is a token value too, escaped',
    $p('<p>{default_title}</p>', $html, null, ['default_title' => 'A <u>B</u>']) === '<p>A &lt;u&gt;B&lt;/u&gt;</p>');
$check('text: a bound variable is returned as-is',
    $p('{default_title}', $text, null, ['default_title' => 'A <u>B</u>']) === 'A <u>B</u>');
$check('title and slug still return a bound variable untouched',
    $p('{default_title}', $title, null, ['default_title' => 'A & B']) === 'A & B'
    && $p('{default_title}', OutputPolicy::slug(static fn(string $v) => strtoupper($v)), null, ['default_title' => 'a b']) === 'a b');
$check('html: an empty token still takes its brackets, markup around it stays',
    $p('<b>{meta:a}</b> ({meta:blank})', $html) === '<b>Alpha</b>');

foreach (['text' => $text, 'html' => $html] as $label => $policy) {
    $check("$label: no duplicate guard even when a base is passed",
        $p('{meta:a} {meta:b}', $policy, 'the alpha one') === 'Alpha Beta');
}

// --- tokens() / date_part_of(): the grammar slug escalation reads. -----------

$check('tokens() lists every token in order',
    TokenEngine::tokens('{meta:a} - {term:genre} ({pub_year})') === ['meta:a', 'term:genre', 'pub_year']);
$check('tokens() keeps a repeated token each time it appears',
    TokenEngine::tokens('{meta:a}-{meta:a}') === ['meta:a', 'meta:a']);
$check('tokens() on a pattern with no tokens is empty', TokenEngine::tokens('plain text') === []);
$check('tokens() on an empty pattern is empty', TokenEngine::tokens('') === []);
foreach (['year', 'month', 'day', 'hour', 'minute'] as $part) {
    $check("date_part_of date_$part:field", TokenEngine::date_part_of("date_$part:start") === $part);
    $check("date_part_of pub_$part", TokenEngine::date_part_of("pub_$part") === $part);
}
// The same forms render() resolves empty are not date tokens here either.
$check('date_part_of: date_ needs a field', TokenEngine::date_part_of('date_year') === null);
$check('date_part_of: pub_ takes no field', TokenEngine::date_part_of('pub_year:x') === null);
$check('date_part_of: non-date tokens', TokenEngine::date_part_of('meta:date_year') === null
    && TokenEngine::date_part_of('term:genre') === null && TokenEngine::date_part_of('default_slug') === null);

$check('with_date_part swaps the part of a pub_ token', TokenEngine::with_date_part('pub_year', 'day') === 'pub_day');
$check('with_date_part swaps the part of a mod_ token', TokenEngine::with_date_part('mod_month', 'minute') === 'mod_minute');
$check('with_date_part keeps a date_ token\'s field', TokenEngine::with_date_part('date_year:start_date', 'hour') === 'date_hour:start_date');
$check('with_date_part is null for a token that is not a date',
    TokenEngine::with_date_part('meta:date_year', 'day') === null && TokenEngine::with_date_part('parent:slug', 'day') === null);

// --- field_names(): the fields a pattern reads (self-reference advisory). ----

$check('field_names() lists meta and date field arguments, in order',
    TokenEngine::field_names('{meta:a} {date_year:b} {meta:a}') === ['a', 'b', 'a']);
$check('field_names() skips terms, bare dates and plain tokens',
    TokenEngine::field_names('{term:genre} {terms:genre} {pub_year} {default_slug}') === []);
$check('field_names() on a pattern with no tokens is empty', TokenEngine::field_names('plain') === []);

// --- Repeater-row context (FW-4 06). -----------------------------------------
// `{meta:x}` and `{date_*:x}` read the ROW's sibling x; terms, publish date and
// the bound default title read the post. No fallback from row to post meta.

$post_src = new FakeTokenSource(
    ['first' => 'POST-FIRST', 'only_on_post' => 'Post'],
    ['season' => [['Fall', 'fall']]],
    new \DateTimeImmutable('2026-03-04 10:00:00', new \DateTimeZone('America/New_York'))
);
$row_src = new \BWS\MetaConductor\Tokens\RowTokenSource($post_src, [
    'first'  => 'Ada',
    'last'   => 'Lovelace',
    'born'   => '18151210',
    'blank'  => '',
    'nested' => ['x' => 'y'],
]);
$row = static fn(string $pattern, array $vars = []) => TokenEngine::render($pattern, $row_src, $title, $vars);

$check('row: {meta:x} reads the sibling subfield, not the post meta', $row('{meta:first} {meta:last}') === 'Ada Lovelace');
$check('row: {date_*:x} reads the sibling subfield', $row('{date_year:born} {date_month:born} {date_day:born}') === '1815 December 10');
$check('row: {term:} and {terms:} read the post', $row('{meta:first} ({term:season})') === 'Ada (Fall)');
$check('row: {pub_year} reads the post', $row('{meta:first} {pub_year}') === 'Ada 2026');
$check('row: bound {default_title} is passed through', $row('{meta:first} / {default_title}', ['default_title' => 'Roster']) === 'Ada / Roster');
$check('row: a name only the post has resolves empty (no fallback)', $row('{meta:only_on_post}') === '');
$check('row: a nested (array) subfield resolves empty', $row('{meta:first} {meta:nested}') === 'Ada');
$check('row: an unknown subfield resolves empty and its separator is cleaned', $row('{meta:first} - {meta:nope} - {meta:last}') === 'Ada - Lovelace');

$own = new \BWS\MetaConductor\Tokens\RowTokenSource($post_src, ['first' => 'Ada', 'line' => 'old line'], 'line');
$check('row: the rule\'s own target subfield resolves empty (self-reference)',
    TokenEngine::render('{meta:first} {meta:line}', $own, $title) === 'Ada');

// --- Date parsing reads site time (04). --------------------------------------
// Site New York, server Auckland: a leak of the server zone lands on a
// different day from both UTC and the site.

$site_tz = 'America/New_York';
date_default_timezone_set('Pacific/Auckland');
$dsrc  = new FakeTokenSource([
    'unix'  => (string) gmmktime(2, 0, 0, 1, 1, 2027), // 2026-12-31 21:00 New York
    'zoned' => '2027-01-01T02:00:00+00:00',            // same instant, strtotime path
    'wall'  => 'April 3 2026 23:45',                   // no zone: site wall clock as written
    'ymd'   => '20260403',
    'iso'   => '2026-04-03',
    'dmy'   => '03/04/2026',
    'bad'   => 'garbage',
]);
$parts = static fn(string $key) => TokenEngine::render(
    "{date_year:$key}-{date_month:$key}-{date_day:$key} {date_hour:$key}:{date_minute:$key}",
    $dsrc, OutputPolicy::slug(static fn(string $v) => $v));

$check('unix timestamp near midnight converts into site time', $parts('unix') === '2026-12-31 21:00');
$check('zoned strtotime string near midnight converts into site time', $parts('zoned') === '2026-12-31 21:00');
$check('wall-clock strtotime string reads as site time', $parts('wall') === '2026-04-03 23:45');
$check('Ymd parts unchanged, time zeroed', $parts('ymd') === '2026-04-03 00:00');
$check('Y-m-d parts unchanged, time zeroed', $parts('iso') === '2026-04-03 00:00');
$check('d/m/Y parts unchanged, time zeroed', $parts('dmy') === '2026-04-03 00:00');
$check('unparseable date resolves empty', $parts('bad') === '');
$check('parse_date: blank is null, not now', TokenEngine::parse_date('') === null && TokenEngine::parse_date(' ') === null);
$check('parse_date returns site time',
    TokenEngine::parse_date('20260403')?->getTimezone()->getName() === 'America/New_York');

// Combined date-time shape (FW-3 02), as Pie Calendar stores it.
$wall = static fn(string $v) => TokenEngine::parse_date($v)?->format('Y-m-d H:i:s e');
$check('Y-m-d\TH:i reads as site wall clock', $wall('2026-04-03T23:45') === '2026-04-03 23:45:00 America/New_York');
$check('Y-m-d\TH:i:s reads as site wall clock', $wall('2026-04-03T23:45:30') === '2026-04-03 23:45:30 America/New_York');
foreach (['2026-02-30T10:00', '2026-02-29T10:00:00', '2026-13-01T10:00', '2026-04-03T24:00', '2026-04-03T10:60', '2026-04-03T10:00:60', ' 2026-02-30T10:00 '] as $impossible) {
    $check("impossible $impossible fails, no rollover", TokenEngine::parse_date($impossible) === null);
}

// --- {mod_*} and {parent:slug} (FW-51 01). ----------------------------------
// Deliberate additions beside the captured golden: the golden source has no
// modified date or parent, and a regenerated capture would drop hand-added rows.

$ny    = new \DateTimeZone('America/New_York');
$grand = new FakeTokenSource(['x' => 'Elder'], [], null, null, 'grand-slug');
$harbor = new FakeTokenSource(
    ['name' => 'Harbor Light', 'blank' => '', 'arr' => [1, 2], 'when' => '20180704'],
    ['season' => [['Summer', 'summer'], ['Autumn', 'autumn']], 'solo' => [['Winter', 'winter']]],
    new \DateTimeImmutable('2019-03-04 05:06:00', $ny), new \DateTimeImmutable('2024-12-25 17:08:00', $ny),
    'harbor-light', ['parent' => $grand]);
$msrc  = new FakeTokenSource(['a' => 'Alpha'], [], new \DateTimeImmutable('2020-01-02 03:04:00', $ny),
    new \DateTimeImmutable('2027-11-09 13:05:00', $ny), '', ['parent' => $harbor]);
$bare  = new FakeTokenSource(['a' => 'Alpha']); // no modified date, no parent
$slugp = OutputPolicy::slug(static fn(string $v) => strtolower($v));
$m     = static fn(string $p, ?TokenSourceInterface $s = null, ?OutputPolicy $pol = null)
    => TokenEngine::render($p, $s ?? $msrc, $pol ?? $title);

foreach (['year' => '2027', 'month' => 'November', 'day' => '09', 'hour' => '13', 'minute' => '05'] as $part => $want) {
    $check("mod_$part renders the modified date, not the published one", $m("{mod_$part}") === $want);
    $check("date_part_of mod_$part", TokenEngine::date_part_of("mod_$part") === $part);
}
$check('mod_month follows the slug policy exactly as pub_month does',
    $m('{mod_month}', null, $slugp) === TokenEngine::render('{pub_month}', new FakeTokenSource([], [], new \DateTimeImmutable('2027-11-09', $ny)), $slugp));
$check('pub_ parts still read the published date', $m('{pub_year}') === '2020');
$check('date_part_of: mod_ takes no field', TokenEngine::date_part_of('mod_year:x') === null);
$check('mod_year:x resolves empty', $m('{mod_year:x}') === '' && $m('{meta:a} {mod_year:x}') === 'Alpha');
$check('empty modified resolves empty and its separator is cleaned',
    $m('{mod_year}', $bare) === '' && $m('{meta:a} - {mod_year}', $bare) === 'Alpha' && $m('{mod_year} - {meta:a}', $bare) === 'Alpha');
$check('modified present beside other tokens', $m('{meta:a} - {mod_year}') === 'Alpha - 2027');

$check('parent:slug renders the parent slug', $m('{parent:slug}') === 'harbor-light');
$check('parent:slug is empty without a parent', $m('{parent:slug}', $bare) === '');
$check('empty parent:slug cleans its separator',
    $m('{meta:a} / {parent:slug}', $bare) === 'Alpha' && $m('{parent:slug} / {meta:a}', $bare) === 'Alpha'
    && $m('{meta:a} / {parent:slug}') === 'Alpha / harbor-light');
$check('parent with any other argument, or none, resolves empty',
    $m('{parent:x}') === '' && $m('{parent}') === '' && $m('{meta:a} {parent:title}') === 'Alpha');
$check('parent:slug under the slug policy', $m('{meta:a}-{parent:slug}', null, $slugp) === 'alpha-harbor-light');
$check('parent:slug takes the duplicate guard like any token',
    TokenEngine::render('{meta:a} {parent:slug}', $msrc, $title, [], 'in the harbor-light') === 'Alpha');
$check('tokens() sees mod_ and parent:slug', TokenEngine::tokens('{mod_year} {parent:slug}') === ['mod_year', 'parent:slug']);
$check('field_names() ignores them', TokenEngine::field_names('{mod_year} {parent:slug}') === []);

$rowm = new \BWS\MetaConductor\Tokens\RowTokenSource($msrc, ['first' => 'Ada']);
$check('row: modified and parent answer empty even over a post that has both',
    TokenEngine::render('{meta:first} {mod_year} {parent:slug}', $rowm, $title) === 'Ada'
    && $rowm->modified() === null && $rowm->slug() === '' && $rowm->related('parent') === null);

// --- Relation prefixes (FW-62 01). -------------------------------------------
// `{parent:<inner>}` reads the related post through the source's one `related()`
// read; the engine owns the parse. Literals are worked by hand, not recomputed.

$check('interface: the five reads plus the one related()',
    array_map(static fn($m) => $m->getName(), (new \ReflectionClass(TokenSourceInterface::class))->getMethods())
    === ['field', 'terms', 'published', 'modified', 'slug', 'related']);
$check('parent:meta reads the parent field', $m('{parent:meta:name}') === 'Harbor Light');
$check('parent:term is the parent\'s first term by name', $m('{parent:term:season}') === 'Autumn');
$check('parent:terms joins them all', $m('{parent:terms:season}') === 'Autumn, Summer');
$check('parent:terms with one term', $m('{parent:terms:solo}') === 'Winter');
$check('parent date parts read the parent dates, not the post\'s',
    $m('{parent:pub_year}') === '2019' && $m('{parent:mod_year}') === '2024' && $m('{parent:pub_month}') === 'March'
    && $m('{parent:pub_day}') === '04' && $m('{parent:mod_hour}') === '17' && $m('{parent:mod_minute}') === '08');
$check('parent:date_<part>:field reads the parent field as a date', $m('{parent:date_year:when}') === '2018');
$check('bare {slug} is empty on the post\'s own pass', $m('{slug}') === '' && $m('{meta:a} - {slug}') === 'Alpha');
$check('{slug} behind a prefix is the related post_name', $m('{parent:slug}') === 'harbor-light');
$check('a pattern mixing own and parent tokens', $m('{meta:a} / {parent:meta:name} / {parent:pub_year}') === 'Alpha / Harbor Light / 2019');
$check('a nested prefix resolves empty, whatever it wraps',
    $m('{parent:parent:meta:x}') === '' && $m('{parent:parent:slug}') === '' && $m('{meta:a} {parent:parent:meta:x}') === 'Alpha');
$check('no parent resolves empty and its separator is cleaned',
    $m('{parent:meta:name}', $bare) === '' && $m('{meta:a} - {parent:meta:name}', $bare) === 'Alpha'
    && $m('{parent:meta:name} - {meta:a}', $bare) === 'Alpha');
$check('a parent without the value resolves empty',
    $m('{parent:meta:missing}') === '' && $m('{parent:meta:blank}') === '' && $m('{parent:term:none}') === ''
    && $m('{meta:a} / {parent:meta:blank} / {parent:meta:name}') === 'Alpha / Harbor Light');
$check('a non-scalar parent value resolves empty', $m('{parent:meta:arr}') === '' && $m('{meta:a} {parent:meta:arr}') === 'Alpha');
$check('a parent token takes the duplicate guard like any token',
    TokenEngine::render('{meta:a} {parent:meta:name}', $msrc, $title, [], 'at the dock') === 'Alpha Harbor Light'
    && TokenEngine::render('{meta:a} {parent:meta:name}', $msrc, $title, [], 'at Harbor Light') === 'Alpha');
$check('parent: under the slug policy', $m('{parent:meta:name}', null, $slugp) === 'harbor light');
$check('field_names() skips relation tokens (they read another post)',
    TokenEngine::field_names('{meta:a} {parent:meta:name} {parent:date_year:when}') === ['a']);
$check('a repeater row resolves both relation prefixes empty',
    TokenEngine::render('{meta:first} {parent:meta:name} {parent:pub_year} {parent:slug}', $rowm, $title) === 'Ada');

// --- {refs:<field>:<inner>} (FW-62 02). ---------------------------------------
// The field is the positional second segment; the engine reads one `related('refs', $field)`
// and the source answers with the first related post that holds a value.

use BWS\MetaConductor\Tokens\FirstOfTokenSource;

$stone  = new FakeTokenSource(['city' => 'Kingston', 'addr' => '', 'rows' => [1], 'tags' => ['a', 'b']], ['region' => [['North', 'north']]], null, null, 'stone-hall');
$venue  = new FakeTokenSource(['addr' => '9 Quay St', 'city' => '', 'when' => '20180704', 'tags' => 'solo'], ['region' => []], new \DateTimeImmutable('2021-06-07 08:09:00', $ny), null, 'quay-room');
$refs   = new FirstOfTokenSource([$stone, $venue]);
$rsrc   = new FakeTokenSource(['a' => 'Alpha'], [], null, null, '', ['refs:venue' => $refs, 'refs:one' => $venue, 'refs:parent' => $venue]);
$r      = static fn(string $p, ?TokenSourceInterface $s = null) => TokenEngine::render($p, $s ?? $rsrc, $title);

$check('refs: the field is positional, a field named like a kind still reads', $r('{refs:parent:meta:addr}') === '9 Quay St');
$check('refs:meta reads the related post', $r('{refs:one:meta:addr}') === '9 Quay St');
$check('refs: first related post holding a value wins', $r('{refs:venue:meta:city}') === 'Kingston');
$check('refs: a first post without the value falls through to the next', $r('{refs:venue:meta:addr}') === '9 Quay St');
$check('refs:term and refs:terms fall through the same way', $r('{refs:venue:term:region}') === 'North' && $r('{refs:venue:terms:region}') === 'North');
$check('refs:slug is the first related post_name', $r('{refs:venue:slug}') === 'stone-hall' && $r('{refs:one:slug}') === 'quay-room');
$check('refs: a date part reads the first related post with a date', $r('{refs:venue:pub_year}') === '2021');
$check('refs: date_<part>:field reads a related field, falling through', $r('{refs:venue:date_year:when}') === '2018');
$check('refs: an empty or missing field resolves empty, separator cleaned',
    $r('{refs:none:meta:addr}') === '' && $r('{meta:a} / {refs:none:meta:addr}') === 'Alpha' && $r('{refs:none:slug} - {meta:a}') === 'Alpha');
$check('refs: a field with no inner token, or no field, resolves empty',
    $r('{refs:venue}') === '' && $r('{refs}') === '' && $r('{refs::meta:addr}') === '' && $r('{refs:venue:}') === '');
$check('refs: nothing holds the value resolves empty', $r('{refs:venue:meta:missing}') === '' && $r('{refs:one:meta:city}') === '');
$check('refs: a non-scalar value resolves empty', $r('{refs:venue:meta:rows}') === '' && $r('{meta:a} {refs:venue:meta:rows}') === 'Alpha');
$check('refs: a non-scalar value is no value, so a later post that holds one wins', $r('{refs:venue:meta:tags}') === 'solo' && $r('{refs:one:meta:tags}') === 'solo');
$check('refs: a nested prefix resolves empty, either way round',
    $r('{refs:venue:refs:venue:meta:addr}') === '' && $r('{refs:venue:parent:meta:addr}') === '' && $r('{parent:refs:venue:meta:addr}') === ''
    && $r('{meta:a} {refs:venue:refs:venue:slug}') === 'Alpha');
$check('refs: a repeater row resolves empty', TokenEngine::render('{meta:first} {refs:venue:meta:addr}', $rowm, $title) === 'Ada');
$check('refs: takes the guard and the slug policy like any token',
    TokenEngine::render('{meta:a} {refs:venue:meta:addr}', $rsrc, $title, [], 'at 9 Quay St') === 'Alpha'
    && $r('{refs:one:meta:addr}') === '9 Quay St' && TokenEngine::render('{refs:one:meta:addr}', $rsrc, $slugp) === '9 quay st');
$check('tokens() sees refs, field_names() skips it',
    TokenEngine::tokens('{refs:venue:meta:addr}') === ['refs:venue:meta:addr'] && TokenEngine::field_names('{refs:venue:meta:addr}') === []);
$check('first-of: no members is empty everywhere',
    (new FirstOfTokenSource([]))->field('x') === '' && (new FirstOfTokenSource([]))->terms('t') === []
    && (new FirstOfTokenSource([]))->slug() === '' && (new FirstOfTokenSource([]))->related('parent') === null);

// PostTokenSource reads them from the seam's data array, in site time.
$GLOBALS['site_tz']   = 'America/New_York';
$GLOBALS['mc_slugs']  = [7 => 'harbor-light'];
$GLOBALS['mc_status'] = [];
function get_post(int $id) {
    if ($id === 1) {
        return (object) ['ID' => 1, 'post_parent' => $GLOBALS['mc_parent'] ?? 0];
    }
    return isset($GLOBALS['mc_slugs'][$id])
        ? (object) ['ID' => $id, 'post_name' => $GLOBALS['mc_slugs'][$id], 'post_date' => '2019-03-04 05:06:00', 'post_modified' => '0000-00-00 00:00:00', 'post_status' => $GLOBALS['mc_status'][$id] ?? 'publish']
        : null;
}
// `parent` reads the stored post_parent of post 1 through ParentRelationship; the data's post_parent seeds the stub row.
$pt = static function (array $d) {
    $GLOBALS['mc_parent'] = (int) ($d['post_parent'] ?? 0);
    return new \BWS\MetaConductor\Tokens\PostTokenSource(1, $d);
};
$check('post source: modified reads post_modified in site time',
    $pt(['post_modified' => '2027-11-09 13:05:00'])->modified()?->format('Y-m-d H:i e') === '2027-11-09 13:05 America/New_York');
$check('post source: absent, empty and zero modified are null',
    $pt([])->modified() === null && $pt(['post_modified' => ''])->modified() === null
    && $pt(['post_modified' => '0000-00-00 00:00:00'])->modified() === null);
$check('post source: related parent is a source over the parent row, in site time',
    $pt(['post_parent' => 7])->related('parent')?->slug() === 'harbor-light'
    && $pt(['post_parent' => 7])->related('parent')?->published()?->format('Y-m-d H:i e') === '2019-03-04 05:06 America/New_York');
$check('post source: no parent, a parent that is gone, or a relation it lacks, is no source',
    $pt([])->related('parent') === null && $pt(['post_parent' => 0])->related('parent') === null
    && $pt(['post_parent' => 99])->related('parent') === null && $pt(['post_parent' => 7])->related('nope') === null);
$check('post source: its own slug is the row post_name', $pt(['post_name' => 'mine'])->slug() === 'mine' && $pt([])->slug() === '');
// --- Source status gate (FW-67). ------------------------------------------------
// A related post that is not published is a GATED source: `related()` answers a
// `GatedTokenSource` that says nothing, so the token renders empty, and the engine can
// tell "held back" from "nothing related" (null). Expected values are worked by hand.
$gated = \BWS\MetaConductor\Tokens\GatedTokenSource::class;
$GLOBALS['mc_slugs'] += [21 => 'draft-parent', 22 => 'pending-parent', 23 => 'private-parent', 24 => 'trash-parent', 25 => 'scheduled-parent'];
$GLOBALS['mc_status'] += [21 => 'draft', 22 => 'pending', 23 => 'private', 24 => 'trash', 25 => 'future'];
foreach ([21 => 'draft', 22 => 'pending', 23 => 'private', 24 => 'trash', 25 => 'future'] as $pid => $status) {
    $rel = $pt(['post_parent' => $pid])->related('parent');
    $check("post source: a $status parent is gated, and answers nothing",
        $rel instanceof $gated && $rel->slug() === '' && $rel->field('x') === '' && $rel->terms('t') === []
        && $rel->published() === null && $rel->modified() === null && $rel->related('parent') === null);
}
$check('post source: a published parent is not gated', !($pt(['post_parent' => 7])->related('parent') instanceof $gated));
$check('post source: a parent that is gone is no source, not a gated one', $pt(['post_parent' => 99])->related('parent') === null);
// `all_gated()`: true when the pattern has tokens and EVERY one is a cross-post token whose
// source is held back. Literals never count; an own, bound or merely empty token is usable.
$held      = new \BWS\MetaConductor\Tokens\GatedTokenSource();
$open      = new FakeTokenSource(['name' => 'Harbor Light'], [], null, null, 'harbor-light');
$gsrc      = new FakeTokenSource(['a' => 'Alpha'], [], null, null, '', ['parent' => $held, 'refs:venue' => $held, 'refs:open' => $open]);
$ag        = static fn(string $p, ?TokenSourceInterface $s = null) => TokenEngine::all_gated($p, $s ?? $gsrc);
$check('all_gated: a held-back parent token', $ag('{parent:slug}') && $ag('{parent:meta:name}'));
$check('all_gated: a held-back refs token', $ag('{refs:venue:slug}'));
$check('all_gated: several tokens, all held back', $ag('{parent:slug} / {refs:venue:meta:x} {parent:pub_year}'));
$check('all_gated: literals around the tokens do not count', $ag('Event: {parent:slug}-{refs:venue:slug}!'));
$check('all_gated: one own token makes it usable', !$ag('{meta:a} {parent:slug}') && !$ag('{parent:slug} {pub_year}'));
$check('all_gated: one open cross-post token makes it usable', !$ag('{parent:slug} {refs:open:meta:name}'));
$check('all_gated: a bound variable counts as usable', !$ag('{default_title} {parent:slug}'));
$check('all_gated: no related post is not held back', !$ag('{parent:slug}', new FakeTokenSource(['a' => 'Alpha'])) && !$ag('{refs:none:slug}'));
$check('all_gated: a pure literal, an empty pattern and a malformed token are not',
    !$ag('Event') && !$ag('') && !$ag('{parent}') && !$ag('{refs:venue}') && !$ag('{refs::slug}') && !$ag('{nope:x}'));
$check('all_gated: a repeater row resolves no relation, so is never held back',
    !TokenEngine::all_gated('{parent:slug}', new \BWS\MetaConductor\Tokens\RowTokenSource($msrc ?? $gsrc, ['first' => 'Ada'])));
$check('a held-back token renders empty and drops its separator',
    TokenEngine::render('{meta:a} / {parent:slug}', $gsrc, $title) === 'Alpha' && TokenEngine::render('{parent:slug}', $gsrc, $title) === ''
    && TokenEngine::render('{refs:venue:slug} - {meta:a}', $gsrc, $title) === 'Alpha');

// `refs` reads the ACF field through AcfRelationship (the term rules' own read): related IDs in
// the field's order, a post that is gone or trashed is skipped.
$GLOBALS['mc_slugs'] += [11 => 'stone-hall', 12 => 'quay-room', 13 => 'in-the-bin'];
$GLOBALS['mc_status'] = [13 => 'trash'];
$GLOBALS['mc_acf']    = [1 => ['venue' => [11, 12], 'gone' => [99], 'one' => 12, 'bin' => [13, 12], 'objs' => [], 'blank' => '']];
function get_field(string $name, int $id) { return $GLOBALS['mc_acf'][$id][$name] ?? false; }
function acf_get_field($k) { return false; }
$refs_slugs = static fn(string $f) => $pt([])->related('refs', $f)?->slug();
$check('post source: refs follows the field in its own order, first slug wins', $refs_slugs('venue') === 'stone-hall');
$check('post source: refs over a single Post Object value', $refs_slugs('one') === 'quay-room');
$check('post source: refs skips a trashed post', $refs_slugs('bin') === 'quay-room');
// FW-67: only a PUBLISHED related post is read. When every related post is held back the
// field is a gated source; one published post among them still wins, in field order.
$GLOBALS['mc_status'] += [21 => 'draft'];
$GLOBALS['mc_acf'][1] += ['draftonly' => [21], 'trashonly' => [13], 'mixedgated' => [21, 13], 'draftfirst' => [21, 12], 'draftgone' => [21, 99]];
$refs_rel = static fn(string $f) => $pt([])->related('refs', $f);
$check('post source: refs over only held-back posts is a gated source',
    $refs_rel('draftonly') instanceof $gated && $refs_rel('trashonly') instanceof $gated && $refs_rel('mixedgated') instanceof $gated
    && $refs_rel('draftonly')->slug() === '');
$check('post source: refs skips a held-back post for the next published one', $refs_slugs('draftfirst') === 'quay-room');
$check('post source: refs with a held-back post and a deleted one is gated, a deleted one alone is no source',
    $refs_rel('draftgone') instanceof $gated && $refs_rel('gone') === null);
$check('post source: refs over published posts is not gated', !($refs_rel('venue') instanceof $gated));
$check('post source: refs with an empty field, a deleted post, an unknown field or no field is no source',
    $refs_slugs('blank') === null && $refs_slugs('gone') === null && $refs_slugs('nope') === null && $refs_slugs('') === null);
$check('post source: refs over a post with no id is no source', (new \BWS\MetaConductor\Tokens\PostTokenSource(0, []))->related('refs', 'venue') === null);

// --- Report. ----------------------------------------------------------------
if ($fail) {
    fwrite(STDERR, "\nTOKEN-ENGINE FAIL — " . count($fail) . "/$total assertions failed:\n");
    foreach (array_slice($fail, 0, 40) as $f) {
        fwrite(STDERR, "  \xE2\x9C\x97 $f\n");
    }
    exit(1);
}
fwrite(STDOUT, "TOKEN-ENGINE OK — all $total assertions passed (" . count($golden['resolver']) . " golden rows + contract cases).\n");
exit(0);
