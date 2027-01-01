<?php
/**
 * H2 — Autoload resolution harness (Phase 2a).
 *
 * Proves the PSR-4 autoloader wiring resolves WITHOUT booting WordPress:
 * stub ABSPATH + minimal WP funcs, require the composer autoloader (so classes
 * extending vendor types resolve) then the plugin autoload.php, then assert
 * class_exists()/interface_exists() for every expected FQN. Exits non-zero on
 * any miss. Works because plugin classes only DECLARE (not execute) at load.
 *
 * Catches: namespace<->dir mismatch, kebab-converter break on consecutive caps,
 * interface file still named interface-*.php, missed file moves (SPEC §V11).
 * Does NOT catch runtime behavior — that is the manual InstaWP sweep (§I.test).
 *
 * Run:  php tests/verify-autoload.php   (local PHP CLI, no WP needed)
 *
 * Reusable pattern across Phase 2b/3 and other BWS plugins — adapt the FQN list.
 *
 * @package Meta_Conductor
 */

// --- Minimal WP shim so class files that reference WP at load don't fatal. ---
if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}
define('BWS_META_CONDUCTOR_PATH', dirname(__DIR__) . '/');

// A few includes/ files run top-level bootstrap code at load (e.g. an
// add_action() after the class body). Stub the WP functions that such
// declare-time code calls, as global no-ops, so requiring the file to test
// class resolution doesn't fatal on an undefined WP function. These are only
// the funcs reachable at file scope — method bodies are never executed here.
foreach ([
    'add_action', 'add_filter', 'is_admin', 'did_action', 'doing_action',
    'register_activation_hook', 'register_deactivation_hook', 'add_shortcode',
] as $fn) {
    if (!function_exists($fn)) {
        eval("function {$fn}() {}");
    }
}

$root = dirname(__DIR__);

// Composer autoloader first (Wireframe, magewirephp/validation) — namespaced classes that extend
// or implement vendor types need these resolvable at declare time.
$vendor = $root . '/vendor/autoload.php';
if (is_file($vendor)) {
    require $vendor;
} else {
    fwrite(STDERR, "WARN: vendor/autoload.php missing — run composer install. Continuing.\n");
}

// The plugin PSR-4 autoloader under test.
require $root . '/autoload.php';

// --- Expected FQNs (SPEC §I.ns / §I.move / §I.support). ---
$classes = [
    // root
    'BWS\\MetaConductor\\TaxonomyManager',
    // Core\
    'BWS\\MetaConductor\\Core\\TermDispatcher',
    'BWS\\MetaConductor\\Core\\FormatDispatcher',
    'BWS\\MetaConductor\\Core\\MetaWriter',
    'BWS\\MetaConductor\\Core\\AcfField',
    'BWS\\MetaConductor\\Core\\RuleChoice',
    'BWS\\MetaConductor\\Core\\ExistingPostsApplier',
    'BWS\\MetaConductor\\Core\\TemporalSweep',
    'BWS\\MetaConductor\\Core\\TermCountSurvivors',
    // Storage\
    'BWS\\MetaConductor\\Storage\\OptionRuleStorage',
    'BWS\\MetaConductor\\Storage\\StorageFactory',
    // Handlers\
    'BWS\\MetaConductor\\Handlers\\UnifiedHandlerBase',
    'BWS\\MetaConductor\\Handlers\\TermsFromTermHierarchyHandler',
    'BWS\\MetaConductor\\Handlers\\TermsFromRelatedPostHandler',
    'BWS\\MetaConductor\\Handlers\\TermsFromTriggerTermHandler',
    'BWS\\MetaConductor\\Handlers\\TermsFromDateWindowHandler',
    'BWS\\MetaConductor\\Handlers\\RestrictTermsByLevelHandler',
    'BWS\\MetaConductor\\Handlers\\RestrictTermCountHandler',
    'BWS\\MetaConductor\\Handlers\\TitleSlugFromPatternHandler',
    'BWS\\MetaConductor\\Handlers\\FieldFromPatternHandler',
    'BWS\\MetaConductor\\Handlers\\FieldFromRelatedPostHandler',
    // RuleTypes\ (FW-39) — the descriptors and the registry that lists them.
    // Also proves the kebab DIRECTORY mapping (RuleTypes -> rule-types/).
    'BWS\\MetaConductor\\RuleTypes\\RuleType',
    'BWS\\MetaConductor\\RuleTypes\\Registry',
    'BWS\\MetaConductor\\RuleTypes\\Labels',
    'BWS\\MetaConductor\\RuleTypes\\TermsFromRelatedPostRules',
    'BWS\\MetaConductor\\RuleTypes\\TermsFromDateWindowRules',
    'BWS\\MetaConductor\\RuleTypes\\TermsFromTriggerTermRules',
    'BWS\\MetaConductor\\RuleTypes\\TermsFromTermHierarchyRules',
    'BWS\\MetaConductor\\RuleTypes\\RestrictTermsByLevelRules',
    'BWS\\MetaConductor\\RuleTypes\\RestrictTermCountRules',
    'BWS\\MetaConductor\\RuleTypes\\TitleSlugFromPatternRules',
    'BWS\\MetaConductor\\RuleTypes\\FieldFromPatternRules',
    'BWS\\MetaConductor\\RuleTypes\\FieldFromRelatedPostRules',
    // Tokens\ (FW-40) — the pattern engine title/slug renders through.
    'BWS\\MetaConductor\\Tokens\\TokenEngine',
    'BWS\\MetaConductor\\Tokens\\PostTokenSource',
    'BWS\\MetaConductor\\Tokens\\RowTokenSource',
    'BWS\\MetaConductor\\Tokens\\FirstOfTokenSource',
    'BWS\\MetaConductor\\Tokens\\GatedTokenSource',
    'BWS\\MetaConductor\\Tokens\\OutputPolicy',
    'BWS\\MetaConductor\\Tokens\\SlugLadder',
    'BWS\\MetaConductor\\Tokens\\FlatSlug',
    'BWS\\MetaConductor\\Tokens\\TitleRecovery',
    // Relationships\ (FW-61 02) — the graph both flavors of terms-from-related-post read.
    'BWS\\MetaConductor\\Relationships\\ParentRelationship',
    'BWS\\MetaConductor\\Relationships\\AcfRelationship',
    'BWS\\MetaConductor\\Relationships\\SourceGate',
    // Storage\ upgrade routine (FW-51 03) — delete with the class.
    'BWS\\MetaConductor\\Storage\\SlugEscalationMigration',
    // Storage\ rule-type id rewrite (FW-63 01) — delete with the class.
    'BWS\\MetaConductor\\Storage\\RuleTypeIdMigration',
    // Storage\ related-post merge rewrite (FW-61 05) — delete with the class.
    'BWS\\MetaConductor\\Storage\\RelatedPostMergeMigration',
    // Admin\
    'BWS\\MetaConductor\\Admin\\Diagnostics',
    'BWS\\MetaConductor\\Admin\\WireframeBootstrap',
    // The collision advisory (#65). Admin\, not Core\ — it is computed at
    // authoring time and read by nothing at runtime.
    'BWS\\MetaConductor\\Admin\\CollisionDetector',
    'BWS\\MetaConductor\\Admin\\DuplicateNameNotice',
    'BWS\\MetaConductor\\Admin\\ApplyPage',
    // Admin\Config\
    'BWS\\MetaConductor\\Admin\\Config\\ConfigHelpers',
    'BWS\\MetaConductor\\Admin\\Config\\GeneralConfig',
    // The ordered term-rule list. Propagation/TermsFromDateWindow/Hierarchical/
    // LevelRestriction/Personalize config classes were deleted in 0.8.0 (#57)
    // when their sections collapsed into this one; Related and the
    // ACF-reference rule followed in #58 (now the `acf` relationship, FW-61).
    'BWS\\MetaConductor\\Admin\\Config\\TermRulesConfig',
    'BWS\\MetaConductor\\Admin\\Config\\FormatRulesConfig',
    'BWS\\MetaConductor\\Admin\\Config\\WireframeConfig',
];

$interfaces = [
    'BWS\\MetaConductor\\Storage\\RuleStorage',
    'BWS\\MetaConductor\\Tokens\\TokenSourceInterface',
    'BWS\\MetaConductor\\Relationships\\Relationship',
];

// Handler traits composed into UnifiedHandlerBase (0.6.3). class_exists() does
// NOT see traits, so a moved-file typo (bad namespace/kebab, `trait` keyword
// slipped to `class`) would pass the class loop silently — check them here.
$traits = [
    'BWS\\MetaConductor\\Handlers\\TermOperations',
    'BWS\\MetaConductor\\Handlers\\AcfBridge',
    'BWS\\MetaConductor\\Handlers\\AcfSeverCapture',
];

$missing = [];
foreach ($classes as $fqn) {
    if (!class_exists($fqn)) {
        $missing[] = "class     $fqn";
    }
}
foreach ($interfaces as $fqn) {
    if (!interface_exists($fqn)) {
        $missing[] = "interface $fqn";
    }
}
foreach ($traits as $fqn) {
    if (!trait_exists($fqn)) {
        $missing[] = "trait     $fqn";
    }
}

$total = count($classes) + count($interfaces) + count($traits);
if ($missing) {
    fwrite(STDERR, "\nAUTOLOAD FAIL — " . count($missing) . "/$total did not resolve:\n");
    foreach ($missing as $m) {
        fwrite(STDERR, "  ✗ $m\n");
    }
    fwrite(STDERR, "\nCheck: namespace matches dir, class-{kebab}.php filename, no consecutive caps.\n");
    exit(1);
}

fwrite(STDOUT, "AUTOLOAD OK — all $total FQNs resolved (" . count($classes) . " classes, " . count($interfaces) . " interfaces, " . count($traits) . " traits).\n");
exit(0);
