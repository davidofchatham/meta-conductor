<?php
/**
 * FW-61 02 — The relationship module's contract, and what left the handlers.
 *
 * Static seam, no WordPress. Pins:
 *   - the `Relationship` interface: the six questions and nothing else (no kind
 *     method, no kind parameter), with the entity-neutral/post-only decision
 *     stated in its docblock;
 *   - both implementations implement it, and the pure facts they answer
 *     (written post types, status gating, the ACF sever key, the shared
 *     zero-source gate);
 *   - that the graph no longer lives in the two handlers.
 *
 * The behavior seam is the testbed sweeps through the dispatcher (the ticket-01
 * baseline); this file only keeps the module boundary from eroding.
 *
 * Run:  php tests/verify-relationships.php   (local PHP CLI, no WP needed)
 *
 * @package Meta_Conductor
 */

if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}
define('BWS_META_CONDUCTOR_PATH', dirname(__DIR__) . '/');

foreach (['add_action', 'add_filter'] as $fn) {
    if (!function_exists($fn)) { eval("function {$fn}() {}"); }
}
if (!class_exists('WP_Post')) {
    class WP_Post {
        public function __construct(public string $post_type, public string $post_status) {}
    }
}

// Stub: post 1 published, 2 draft, 3 private; anything else does not exist.
if (!function_exists('get_post_status')) {
    function get_post_status($id) { return [1 => 'publish', 2 => 'draft', 3 => 'private'][$id] ?? false; }
}

function get_posts($args) { $GLOBALS['children_query'] = $args; return []; }

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/autoload.php';

use BWS\MetaConductor\Relationships\AcfRelationship;
use BWS\MetaConductor\Relationships\ParentRelationship;
use BWS\MetaConductor\Relationships\Relationship;
use BWS\MetaConductor\Relationships\SourceGate;
use BWS\MetaConductor\RuleTypes\TermsFromRelatedPostRules;

$fail  = [];
$check = function (string $name, bool $cond) use (&$fail) { if (!$cond) { $fail[] = $name; } };

// --- The contract. ------------------------------------------------------------
$check('Relationship interface exists', interface_exists(Relationship::class));

$iface = new ReflectionClass(Relationship::class);
$methods = array_map(static fn($m) => $m->getName(), $iface->getMethods());
sort($methods);
$check('interface has exactly the six questions, no kind method', $methods === [
    'dependents_of', 'is_eligible_dependent', 'is_eligible_source',
    'sources_of', 'status_gates_source', 'written_post_types',
]);

$doc = preg_replace("/\s*\n\s*\*\s*/", " ", (string) $iface->getDocComment());
$check('docblock: each implementation fixes the entity kind of each end', stripos($doc, 'fixes the entity kind') !== false);
$check('docblock: both ends are posts for both implementations', stripos($doc, 'both ends are posts') !== false);

foreach ($iface->getMethods() as $m) {
    foreach ($m->getParameters() as $p) {
        $check("no kind parameter on {$m->getName()}", stripos($p->getName(), 'kind') === false);
    }
}

$check('ParentRelationship implements Relationship', is_subclass_of(ParentRelationship::class, Relationship::class));
$check('AcfRelationship implements Relationship', is_subclass_of(AcfRelationship::class, Relationship::class));

// --- Pure facts. ---------------------------------------------------------------
$parent = new ParentRelationship();
$acf    = new AcfRelationship();

$check('parent writes post_types', $parent->written_post_types(['post_types' => ['page']]) === ['page']);
$check('parent empty post_types = every type', $parent->written_post_types([]) === []);
$check('parent "any" = every type', $parent->written_post_types(['post_types' => ['any']]) === []);
$check('parent: status gates the written post, not a source', $parent->status_gates_source([]) === false);

$check('acf push writes any type', $acf->written_post_types(['holder_role' => 'source', 'post_type' => 'a']) === []);
$check('acf pull writes the holder type', $acf->written_post_types(['holder_role' => 'target', 'post_type' => 'a']) === ['a']);
$check('acf absent holder_role is pull', $acf->written_post_types(['post_type' => 'a']) === ['a']);
$check('acf pull with no holder type = every type', $acf->written_post_types(['holder_role' => 'target']) === []);
$check('acf: status gates the source', $acf->status_gates_source([]) === true);

// FW-61 04: `post_types` is an OPTIONAL narrowing of the receiving post.
$check('acf push scoped by post_types writes those', $acf->written_post_types(['holder_role' => 'source', 'post_types' => ['page']]) === ['page']);
$check('acf push, "any" = every type', $acf->written_post_types(['holder_role' => 'source', 'post_types' => ['any']]) === []);
$page = new WP_Post('page', 'draft');
$post = new WP_Post('post', 'draft');
$check('acf push: a dependent must pass post_types',
    !$acf->is_eligible_dependent($post, ['holder_role' => 'source', 'post_types' => ['page']])
    && $acf->is_eligible_dependent($page, ['holder_role' => 'source', 'post_types' => ['page']]));
$check('acf: empty post_types = no extra narrowing',
    $acf->is_eligible_dependent($post, ['holder_role' => 'source', 'post_types' => []])
    && $acf->is_eligible_dependent($post, ['holder_role' => 'source']));
$check('acf: post_types never gates the SOURCE',
    $acf->is_eligible_source($post, ['holder_role' => 'target', 'post_types' => ['page']]));
$check('acf: post_status never gates eligibility (the handler gates the source)',
    $acf->is_eligible_dependent($page, ['holder_role' => 'source', 'post_status' => ['publish']]));

// The sever record is keyed by the fields that decide which end feeds which, and
// by the relationship, so a parent row and an ACF row never share a record.
$row = ['relationship' => 'acf', 'taxonomy' => 't', 'post_type' => 'h', 'acf_field_name' => 'f', 'reverse_acf_field_name' => 'r', 'holder_role' => 'source'];
$check('sever key shape', $acf->sever_key($row) === 'acf|t|h|f|r|source');
$check('sever key: absent holder_role reads as target', $acf->sever_key(['taxonomy' => 't']) === 'acf|t||||target');
foreach (['relationship', 'taxonomy', 'post_type', 'acf_field_name', 'reverse_acf_field_name', 'holder_role'] as $f) {
    $other = $row;
    $other[$f] = 'x';
    $check("sever key distinguishes {$f}", $acf->sever_key($other) !== $acf->sever_key($row));
}

// A field row names no taxonomy, so what it copies and where tells two apart;
// a term row's key keeps its shape (FW-5 09).
$field_row = ['relationship' => 'acf', 'post_type' => 'h', 'acf_field_name' => 'f', 'holder_role' => 'source', 'source_field' => 'field_a', 'copy_target' => 'field_b'];
foreach (['source_field', 'source_meta', 'copy_target', 'target_meta'] as $f) {
    $other = $field_row;
    $other[$f] = 'x';
    $check("sever key distinguishes {$f} on a field row", $acf->sever_key($other) !== $acf->sever_key($field_row));
}

// The descriptor answers through the module.
$merged = new TermsFromRelatedPostRules();
$check('descriptor written_post_types delegates (acf)', $merged->written_post_types($row) === $acf->written_post_types($row));
$check('descriptor status_gates_source delegates (acf)', $merged->status_gates_source($row) === true);
$check('descriptor written_post_types delegates (parent)', $merged->written_post_types(['relationship' => 'parent', 'post_types' => ['page']]) === ['page']);
$check('descriptor status_gates_source (parent)', $merged->status_gates_source(['relationship' => 'parent']) === false);
$check('descriptor: a row with no known relationship writes every type and gates the written post',
    $merged->written_post_types(['post_types' => ['page']]) === [] && $merged->status_gates_source([]) === false);

// FW-61 03: post_types scopes the RECEIVING post; a parent is gated on status only.
$page_parent = new WP_Post('page', 'draft');
$post_parent = new WP_Post('post', 'publish');
$gated       = ['post_types' => ['page'], 'post_status' => ['publish']];
$check('parent: a dependent must pass post_types', !$parent->is_eligible_dependent($post_parent, ['post_types' => ['page']]));
$check('parent: a dependent must pass post_status', !$parent->is_eligible_dependent($page_parent, $gated));
$check('parent: a source is NOT gated on post_types', $parent->is_eligible_source($post_parent, $gated));
$check('parent: a source is gated on post_status', !$parent->is_eligible_source($page_parent, $gated));

// A scheduled or pending child must hear about a term its parent lost: the
// removal is remembered only for the request that made it.
$parent->dependents_of(1, ['post_types' => ['page']]);
foreach (['publish', 'draft', 'private', 'pending', 'future'] as $status) {
    $check("parent: children query covers {$status}", in_array($status, $GLOBALS['children_query']['post_status'], true));
}

// --- The zero-source gate (FW-5 02): eligible = resolved AND status-passing. ---
$pub = ['post_status' => ['publish']];
$check('gate: no limit keeps every existing source', SourceGate::resolve([1, 2], []) === [1, 2]);
$check('gate: "any" is no limit', SourceGate::resolve([1, 2], ['post_status' => ['any']]) === [1, 2]);
$check('gate: a limit drops failing sources, order kept', SourceGate::resolve([2, 1, 3], ['post_status' => ['publish', 'private']]) === [1, 3]);
$check('gate: mixed set keeps the passing source', SourceGate::resolve([2, 1], $pub) === [1]);
$check('gate: all sources failing = skip', SourceGate::resolve([2, 3], $pub) === null);
$check('gate: no resolved source = skip', SourceGate::resolve([], []) === null);
$check('gate: a missing source never counts', SourceGate::resolve([99], []) === null);
$check('gate: a sever on THIS row overrides the skip, with an empty set', SourceGate::resolve([2], $pub, true) === []);
$check('gate: a sever with no sources at all still proceeds', SourceGate::resolve([], [], true) === []);
$check('gate: a sever does not add back a failing source', SourceGate::resolve([2, 1], $pub, true) === [1]);
$gdoc = preg_replace("/\s*
\s*\*\s*/", " ", (string) (new ReflectionClass(SourceGate::class))->getDocComment());
$check('gate docblock states eligible = resolved and status-passing, zero = skip, sever overrides',
    stripos($gdoc, 'resolved sources that pass') !== false && stripos($gdoc, 'SKIPPED') !== false && stripos($gdoc, 'sever') !== false);

// --- The graph left the handlers. ------------------------------------------------
$strip = static function (string $src): string {
    $out = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) { continue; }
        $out .= is_array($t) ? $t[1] : $t;
    }
    return $out;
};
$prop = $strip((string) file_get_contents(dirname(__DIR__) . '/includes/handlers/class-terms-from-related-post-handler.php'));

foreach (['find_holders_referencing', 'resolve_reverse', 'acf_bidirectional_partners', 'acf_field_target_post_types',
          'reverse_lookup_cache', 'field_target_types_cache', 'record_sever', 'function sever_key', 'private array $severed',
          'pending_marks', 'extract_ids', 'read_relationship'] as $needle) {
    $check("ACF graph out of the handler: {$needle}", strpos($prop, $needle) === false);
}
foreach (['child_cache', 'CHILD_STATUSES', 'resolve_child_post_types', 'get_posts('] as $needle) {
    $check("parent query out of the handler: {$needle}", strpos($prop, $needle) === false);
}

// Kept in the handler by design.
$check('parent lost-terms capture stays in the related-post handler', strpos($prop, 'captured_removals') !== false);
// The zero-source gate moved into the module (FW-5 02); H13 pins the routing.
$check('zero-source gate is not reimplemented in the related-post handler',
    strpos($prop, 'empty($sources)') === false && strpos($prop, 'get_post_status(') === false);

// The two old handlers and descriptors are gone, not aliased.
foreach (['class-related-post-terms-handler.php' => 'handlers', 'class-related-post-terms-rules.php' => 'rule-types'] as $file => $dir) {
    $check("deleted: includes/{$dir}/{$file}", !file_exists(dirname(__DIR__) . "/includes/{$dir}/{$file}"));
}

if ($fail) {
    fwrite(STDERR, "FAIL verify-relationships:\n  - " . implode("\n  - ", $fail) . "\n");
    exit(1);
}
echo "RELATIONSHIPS OK
";
