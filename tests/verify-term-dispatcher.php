<?php
/**
 * H13 — Term dispatcher invariant guard (#60, Phase 4 Gate 2).
 *
 * The dispatcher is correct because of properties that are hook registrations,
 * call-site counts and control-flow gates. None of them has a runtime-observable
 * signature until it is ALREADY wrong on a live site: a handler that kept a hook
 * just runs its rules twice, once out of authored order; a second caller of
 * apply_to_post just executes a rule outside any pass, with no lock held and no
 * order around it; a stray `private $processing` just silences the author's own
 * chain after its first write. All three look like working code. So they are
 * guarded by source inspection, the same way and for the same reason as
 * tests/verify-acp-gate.php (H6).
 *
 * Guarded:
 *   1. The dispatcher exists, owns the trigger union (the ACF write trigger
 *      included, which absorbed H8's guards when FW-42 folded the ACF write
 *      queue in) and drains at shutdown. It also drains on the save path,
 *      without which an editor save renders pre-pass terms until reload, and
 *      it gates the pass on the established "do not recompute" switch rather
 *      than on the triggers.
 *   2. Every trigger is MARK-ONLY. A trigger that executed would make the pass
 *      count one-per-trigger, and one editor save fires six-ish of them.
 *   3. The pass lock is keyed (entity, effect kind) and released in `finally`.
 *   4. The dirty queue sits ABOVE the lock: mark_dirty() consults it, so a
 *      rule's own write is the pass's echo rather than a new signal.
 *   5. `apply_to_post` has exactly ONE call site in the whole plugin, in the
 *      dispatcher. This is the invariant the whole ticket rests on.
 *   6. Handlers register NOTHING outside their descriptor's `capture_hooks()`,
 *      and carry no re-entrancy boolean. A capture hook's callback may record
 *      and must not apply (6b). Every type is a pure applier (FW-39), so the
 *      registry — not a dispatcher constant — is where the exceptions live.
 *   7. (Retired with UNCONVERTED_TYPES — no type owns its apply hooks.)
 *   8. Nothing listens on the retired `bws_taxonomy_manager_cleanup` sweep,
 *      which the date window left in FW-3. Its own sweep (`TemporalSweep`)
 *      is registered by `TaxonomyManager` and only provokes (group 18).
 *   9. Each pass runs exactly its own types: `owns()` asks the descriptor's
 *      `pass()` (not `kind()`: the field copy is authored in the Auto-Set list
 *      and run by the format pass), the pass filters through it, no dispatcher
 *      keeps a hand-written type list, the format pass reads its rows from
 *      BOTH lists, and the Apply path keys on the pass, never on the list.
 *  10. Cross-entity rules DECLARE their reach and the pass enqueues it: the
 *      `fan_out()` seam exists on the base, the pass marks what it returns
 *      dirty, and a handler that overrides it writes only the post it
 *      was handed. A handler that reached the far entity directly would
 *      reconcile it by one rule, out of authored order — which is #35, the
 *      defect #62 exists to remove, and it looks like working code.
 *  11. The CAPTURE QUEUE reaches the dirty queue. A capture names an entity
 *      nothing else points at — the relationship that would have named it is
 *      what the write destroyed — so `drain_captures()` on the base,
 *      `enqueue_captures()` on the dispatcher and the call to it from `drain()`
 *      are the whole path a sever has. Break any link and the sever is recorded
 *      and then silently never applied (#63).
 *  12. The FORMAT kind has its own dispatcher, driven from the SAME drain, and
 *      the term pass runs first (#64). Cross-kind order is derived, not
 *      authored: `title_slug` reads terms and writes none. Every failure here
 *      produces a plausible title rather than a visible fault — the format pass
 *      running before the term pass reads the PREVIOUS save's terms; a format
 *      handler back on its own hook orders itself against the term pass by
 *      priority again; an applier called outside a pass writes nothing at all,
 *      which reads as an unconfigured rule.
 *  13. The EXISTING-POSTS APPLIER (FW-16 04) is a provocation, not a pass: it
 *      calls `drain_post()` then `drain()` per post (#99), never an `apply()`,
 *      an applier seam or a write primitive, and clears its one-time row
 *      override in a `finally`. Its preview (FW-16 06) reads the format pass
 *      through `compute()`, never drains, and clears the override the same way.
 *  14. Each dispatcher's `apply()` has ONE caller, its own pass: `run_pass()`
 *      for terms, `compute()` for formats. Nothing outside a dispatcher names
 *      either (FW-16 07, which retired the per-handler bulk path).
 *  16. READ-TIME hooks are a descriptor fact (FW-51): `runtime_hooks()` names
 *      the callbacks, `TaxonomyManager` registers them (the handler registers
 *      nothing), and a callback only reads or redirects — a write primitive in
 *      one is a rule executing on a page view, outside any pass.
 *  17. The FORMAT pass DECLARES its dependents (FW-62 03): `FormatDispatcher::
 *      fan_out()` selects a post's children only when an enabled rule reads
 *      `{parent:…}` (memoized token scan, covered post types, one
 *      `dependents_of()` lookup, `[]` before it otherwise), `run_entity()` marks
 *      them after the format pass, and neither writes, runs nor queues them.
 *
 * Run:  php tests/verify-term-dispatcher.php
 *
 * @package Meta_Conductor
 */

$root   = dirname(__DIR__);
$errors = [];

// Which types each PASS runs is the registry's answer (FW-39) — load it rather
// than regex-read a list. Declaring the descriptors executes nothing. By pass(),
// not kind(): the field copy sits in the Auto-Set list and runs in the format
// pass, so every format-applier guard below must cover it.
define('ABSPATH', $root . '/');
define('BWS_META_CONDUCTOR_PATH', $root . '/');
require $root . '/autoload.php';
$kind_types = static fn(string $pass): array => array_keys(array_filter(
    \BWS\MetaConductor\RuleTypes\Registry::all(),
    static fn($d): bool => $d->pass() === $pass
));

$dispatcher_file = $root . '/includes/core/class-term-dispatcher.php';
if (!is_file($dispatcher_file)) {
    fwrite(STDERR, "DISPATCHER FAIL — includes/core/class-term-dispatcher.php missing.\n");
    exit(1);
}
/**
 * Blank out comments while preserving line numbering.
 *
 * Every check below reads CODE, and this harness's own subject matter is
 * discussed at length in the comments of the files it inspects — the phrase
 * "apply_to_post()" appears in half a dozen docblocks explaining that there is
 * only one call site, and a `$processing` deletion is recorded in a comment
 * exactly where the property used to be. Grepping raw source would fail on the
 * prose describing the invariant holding.
 *
 * @param string $code PHP source.
 * @return string Same source, comments replaced by their own newlines.
 */
$strip_comments = static function (string $code): string {
    $out = '';
    foreach (token_get_all($code) as $tok) {
        if (is_array($tok)) {
            if ($tok[0] === T_COMMENT || $tok[0] === T_DOC_COMMENT) {
                $out .= str_repeat("\n", substr_count($tok[1], "\n"));
                continue;
            }
            $out .= $tok[1];
            continue;
        }
        $out .= $tok;
    }

    return $out;
};

$src = $strip_comments((string) file_get_contents($dispatcher_file));

// --- 1. Trigger union + drain ordering -------------------------------------
// Mark-only registrations, so priority is meaningless on them; the drain's
// priority is not, and it is the one pinned.
// `deleted_term_relationships` is the one term write `set_object_terms` does
// NOT cover: wp_remove_object_terms() fires it and nothing else, so without it
// a term taken off a post that way provokes no pass at all (#62).
$triggers = ['set_object_terms', 'deleted_term_relationships', 'save_post', 'acf/save_post'];
foreach ($triggers as $hook) {
    $pattern = '/add_action\(\s*[\'"]' . preg_quote($hook, '/') . '[\'"]\s*,\s*\[\s*\$this\s*,\s*[\'"](\w+)[\'"]\s*\]/';
    if (!preg_match($pattern, $src)) {
        $errors[] = sprintf("The dispatcher does not register the '%s' trigger — that entry point starts no pass.", $hook);
    }
}

if (!preg_match('/add_action\(\s*[\'"]shutdown[\'"]\s*,\s*\[\s*\$this\s*,\s*[\'"]drain[\'"]\s*\]\s*,\s*self::DRAIN_PRIORITY/', $src)) {
    $errors[] = 'drain() is not registered on shutdown at self::DRAIN_PRIORITY.';
}

// --- 1a. The ACF write trigger (#42; H8's guards, folded in by FW-42) ------
// AC v7 inline edits, a bare update_field() and REST field writes fire
// acf/update_value and nothing else. Every property below is a hook constant
// or a control-flow gate with no runtime signature until it is already wrong.
if (!preg_match('/add_filter\(\s*[\'"]acf\/update_value[\'"]\s*,\s*\[\s*\$this\s*,\s*[\'"]on_acf_update_value[\'"]\s*\]\s*,\s*PHP_INT_MAX\s*,\s*3\s*\)/', $src)) {
    $errors[] = "The dispatcher does not register on_acf_update_value on acf/update_value at PHP_INT_MAX with 3 args — a bare update_field() starts no pass, or another filter's later change is missed.";
}
if (!preg_match('/function\s+on_acf_update_value\s*\(\s*\$(\w+)\s*,\s*\$(\w+)[^)]*\)\s*\{(.*?)\n    \}/s', $src, $am)) {
    $errors[] = 'on_acf_update_value($value, $post_id, ...) not found.';
} else {
    [, $value_param, $target_param, $abody] = $am;
    if (!preg_match('/return\s+\$' . preg_quote($value_param, '/') . '\s*;\s*$/', trim($abody))) {
        $errors[] = 'on_acf_update_value() does not end by returning the value it was handed — a filter that drops it blanks every ACF write.';
    }
    if (!preg_match('/is_numeric\(\s*\$' . preg_quote($target_param, '/') . '\s*\)/', $abody) || !preg_match('/<=\s*0/', $abody)) {
        $errors[] = "on_acf_update_value() does not gate on a POSITIVE INTEGER target — ACF's 'options' / 'user_N' / 'term_N' would reach the off-switch filter, which promises a real post ID.";
    }
    if (strpos($abody, 'pass_active(') === false || strpos($abody, 'FormatDispatcher::KIND') === false) {
        $errors[] = "on_acf_update_value() does not drop a write made under the FORMAT pass's lock for the same post — every field the format pass writes would queue a second pass.";
    }
    if (strpos($abody, 'self::reapply_enabled(') === false) {
        $errors[] = 'on_acf_update_value() does not consult self::reapply_enabled() — a caller holding the switch false only around its own update_field() would get a pass at shutdown.';
    }
    if (!preg_match('/\$this->mark_dirty\(/', $abody)) {
        $errors[] = 'on_acf_update_value() does not mark the post dirty.';
    }
    foreach (['run_pass', 'drain', 'drain_post', 'apply'] as $executor) {
        if (preg_match('/\b' . $executor . '\s*\(/', $abody)) {
            $errors[] = sprintf('on_acf_update_value() calls %s() — the filter fires BEFORE the value lands, so a pass there reads the old value.', $executor);
        }
    }
}

// --- 1b. The editor-visible drain -----------------------------------------
// shutdown fires after the response is built, so without a drain on the save
// path a block-editor save renders the author's raw term selection and only
// shows the pass's result on reload. That is a REGRESSION against the old
// per-handler hooks, which applied inside set_object_terms — invisible to any
// static check and easy to lose in a refactor of register().
if (!preg_match('/add_action\(\s*[\'"]wp_after_insert_post[\'"]\s*,\s*\[\s*\$this\s*,\s*[\'"]drain[\'"]\s*\]/', $src)) {
    $errors[] = 'drain() is not registered on wp_after_insert_post — an editor save would render pre-pass terms until reload.';
}

// --- 1c. The off switch is on the pass, not the triggers -------------------
// Gating only the triggers leaves the direct entry points — the Admin Columns
// bridge's drain_post() and bulk apply's run_pass() — executing regardless. It
// must also honor the ESTABLISHED switch, or the fixture seeder's
// empty-rules-then-restore window reopens: the seeder holds the switch for its
// whole run, and the pass happens on a drain after it restores the rules.
if (!preg_match('/function\s+run_pass\s*\(\s*int\s+\$(\w+)\s*\)\s*:\s*int\s*\{(.*?)\n    \}/s', $src, $gm)) {
    // Already reported by group 3.
} elseif (!preg_match('/\$this->pass_enabled\(/', $gm[2])) {
    $errors[] = 'run_pass() does not consult pass_enabled() — the disable gate must sit on the pass, or drain_post() and bulk apply bypass it.';
}
if (!preg_match('/function\s+pass_enabled\s*\(\s*int\s+\$\w+\s*\)\s*:\s*bool\s*\{(.*?)\n    \}/s', $src, $pem)) {
    $errors[] = 'pass_enabled(int $post_id): bool not found — the pass needs a single decision site for "turn this off".';
} else {
    foreach (['self::reapply_enabled(' => 'the established off switch', 'meta_conductor_term_pass_enabled' => 'the pass-specific override'] as $needle => $what) {
        if (strpos($pem[1], $needle) === false) {
            $errors[] = sprintf('pass_enabled() does not consult %s — %s is missing.', $needle, $what);
        }
    }
}
// The established switch is read in ONE place, reapply_enabled(), which both
// passes and the ACF write trigger call, so the three cannot drift apart.
if (!preg_match('/function\s+reapply_enabled\s*\(\s*int\s+\$\w+\s*\)\s*:\s*bool\s*\{(.*?)\n    \}/s', $src, $rem)) {
    $errors[] = 'TermDispatcher::reapply_enabled(int $post_id): bool not found — the established off switch needs one decision site.';
} else {
    foreach (['WP_IMPORTING' => 'the import stand-down', 'meta_conductor_acf_reapply_enabled' => 'the established off switch (the seeder uses it, and the pass now runs after the seeder restores its rules)'] as $needle => $what) {
        if (strpos($rem[1], $needle) === false) {
            $errors[] = sprintf('reapply_enabled() does not consult %s — %s is missing.', $needle, $what);
        }
    }
}

// --- 1b. The zero-source gate is one encoding (FW-5 02). ----------------------
// Both relationships of terms_from_related_post route through
// `Relationships\SourceGate::resolve()`; a handler that filters sources by
// status or tests for an empty source list itself has forked the rule, which is
// how the parent and ACF relationships disagreed about a gated-out source.
$related_file = dirname(__DIR__) . '/includes/handlers/class-terms-from-related-post-handler.php';
$related_src  = $strip_comments((string) file_get_contents($related_file));
if (preg_match_all('/SourceGate::resolve\(/', $related_src) < 2) {
    $errors[] = 'TermsFromRelatedPostHandler does not route BOTH relationships (parent and acf) through SourceGate::resolve() — the zero-source gate must be written once.';
}
foreach (['get_post_status(' => 'filters sources by status', 'empty($sources)' => 'tests for zero sources'] as $needle => $what) {
    if (strpos($related_src, $needle) !== false) {
        $errors[] = sprintf('TermsFromRelatedPostHandler %s itself (`%s`) — that is SourceGate::resolve()\'s job.', $what, $needle);
    }
}

// The copy rule (FW-5 04) is the third caller: it resolves its eligible source
// through the same gate, and neither reimplements the status filter nor tests
// an empty source list itself.
$copy_src = $strip_comments((string) file_get_contents(dirname(__DIR__) . '/includes/handlers/class-field-from-related-post-handler.php'));
if (preg_match_all('/SourceGate::resolve\(/', $copy_src) < 1) {
    $errors[] = 'FieldFromRelatedPostHandler does not route its source through SourceGate::resolve() — the zero-source gate must be written once.';
}
foreach (['get_post_status(' => 'filters sources by status', 'empty($sources)' => 'tests for zero sources', 'should_process_post(' => 'gates through the base post gate'] as $needle => $what) {
    if (strpos($copy_src, $needle) !== false) {
        $errors[] = sprintf('FieldFromRelatedPostHandler %s itself (`%s`) — that is SourceGate::resolve()\'s job.', $what, $needle);
    }
}
// FW-5 08: the ACF relationship rides the same applier. The graph comes from the
// descriptor (the one place `parent` / `acf` map to a class, which the fan-out
// reads too), so the handler names neither, and the descriptor offers the ACF one.
if (strpos($copy_src, '$descriptor->relationship(') === false || strpos($copy_src, 'new ParentRelationship') !== false) {
    $errors[] = 'FieldFromRelatedPostHandler must take its relationship from the descriptor\'s relationship() and not construct one — fan_out() and the applier would walk different graphs (FW-5 08).';
}
$copy_rules_src = $strip_comments((string) file_get_contents(dirname(__DIR__) . '/includes/rule-types/class-field-from-related-post-rules.php'));
if (strpos($copy_rules_src, "'acf'    => new AcfRelationship()") === false) {
    $errors[] = 'FieldFromRelatedPostRules::relationship() must return AcfRelationship for an acf row — without it the copy rule has no ACF fan-out (FW-5 08).';
}

// --- 2. Triggers are MARK-ONLY ---------------------------------------------
// Each trigger callback's body may call mark_dirty and nothing else. A trigger
// that ran a pass would restore one-pass-per-trigger, which is the defect the
// queue exists to remove.
foreach (['on_terms_set', 'on_terms_deleted', 'on_save_post', 'on_acf_save_post'] as $cb) {
    if (!preg_match('/function\s+' . $cb . '\s*\([^)]*\)\s*:\s*void\s*\{(.*?)\n    \}/s', $src, $bm)) {
        $errors[] = sprintf('Trigger callback %s() not found (or not `: void`).', $cb);
        continue;
    }
    $body = $bm[1];
    if (!preg_match('/\$this->mark_dirty\(/', $body)) {
        $errors[] = sprintf('%s() does not mark the entity dirty.', $cb);
    }
    foreach (['run_pass', 'drain', 'apply'] as $executor) {
        if (preg_match('/\b' . $executor . '\s*\(/', $body)) {
            $errors[] = sprintf(
                '%s() calls %s() — triggers must MARK only, or one save runs a pass per trigger.',
                $cb,
                $executor
            );
        }
    }
}

// --- 3. Pass lock: keyed (entity, kind), released in finally ---------------
if (!preg_match('/function\s+pass_key\s*\(\s*string\s+\$(\w+)\s*,\s*int\s+\$(\w+)\s*\)\s*:\s*string\s*\{(.*?)\n    \}/s', $src, $km)) {
    $errors[] = 'pass_key(string $kind, int $entity_id): string not found — the lock must be keyed on BOTH the kind and the entity.';
} else {
    [$whole, $kind_param, $entity_param, $key_body] = $km;
    if (!preg_match('/\$' . preg_quote($kind_param, '/') . '\b/', $key_body)
        || !preg_match('/\$' . preg_quote($entity_param, '/') . '\b/', $key_body)) {
        $errors[] = 'pass_key() does not use both parameters — dropping the entity makes the lock request-scoped, dropping the kind makes it global (architecture.md invariant 17).';
    }
}

if (!preg_match('/function\s+run_pass\s*\(\s*int\s+\$(\w+)\s*\)\s*:\s*int\s*\{(.*?)\n    \}/s', $src, $rm)) {
    $errors[] = 'run_pass(int $post_id): int not found.';
} else {
    $body = $rm[2];
    if (!preg_match('/pass_active\(/', $body)) {
        $errors[] = 'run_pass() does not check pass_active() — a re-entrant pass would re-run the whole list.';
    }
    if (!preg_match('/\}\s*finally\s*\{\s*unset\(\s*self::\$passes\[/s', $body)) {
        $errors[] = 'run_pass() does not release the pass lock in a `finally` — a throwing handler would strand it and silence the entity for the rest of the request.';
    }
}

// --- 4. The queue sits ABOVE the lock --------------------------------------
if (!preg_match('/function\s+mark_dirty\s*\([^)]*\)\s*:\s*void\s*\{(.*?)\n    \}/s', $src, $mm)) {
    $errors[] = 'mark_dirty() not found.';
} else {
    $body = $mm[1];
    if (!preg_match('/pass_active\(/', $body)) {
        $errors[] = 'mark_dirty() does not consult the pass lock — a rule\'s own write would enqueue the entity it is being applied to, which is cascade wearing the queue\'s clothes.';
    }
    $enqueue_at = strpos($body, '$this->dirty[');
    $gate_at    = strpos($body, 'pass_active(');
    if ($enqueue_at !== false && $gate_at !== false && $enqueue_at < $gate_at) {
        $errors[] = 'mark_dirty() enqueues before it checks the pass lock — the gate must come first.';
    }
}

if (!preg_match('/function\s+drain\s*\(\s*\)\s*:\s*void\s*\{(.*?)\n    \}/s', $src, $dm)) {
    $errors[] = 'drain(): void not found.';
} elseif (!preg_match('/\}\s*finally\s*\{\s*\$this->draining\s*=\s*false;/s', $dm[1])) {
    $errors[] = 'drain() does not clear its re-entrancy guard in a `finally` — a throwing pass would leave the queue permanently un-drainable.';
}

// --- 5. apply_to_post has exactly ONE call site, in the dispatcher ----------
// THE invariant of the ticket: if anything else calls it, a rule executes
// outside a pass — no lock, no order.
$php_files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/includes'));
foreach ($it as $file) {
    if ($file->isFile() && $file->getExtension() === 'php') {
        $php_files[] = str_replace('\\', '/', $file->getPathname());
    }
}
sort($php_files);

$normalized_root = str_replace('\\', '/', $root) . '/';
$call_sites      = [];
foreach ($php_files as $file) {
    // Calls only: `function apply_to_post(` declarations are not call sites,
    // and comments are already blanked.
    $body = $strip_comments((string) file_get_contents($file));
    foreach (preg_split('/\R/', $body) as $n => $line) {
        if (preg_match('/\bapply_to_post\s*\(/', $line)
            && !preg_match('/function\s+apply_to_post/', $line)) {
            $call_sites[] = str_replace($normalized_root, '', $file) . ':' . ($n + 1);
        }
    }
}

$expected_site_file = 'includes/core/class-term-dispatcher.php';
$foreign = array_values(array_filter(
    $call_sites,
    static fn(string $site): bool => strpos($site, $expected_site_file) !== 0
));

if (empty($call_sites)) {
    $errors[] = 'No apply_to_post() call site found at all — the dispatcher must call the applier seam.';
}
if ($foreign) {
    $errors[] = sprintf(
        'apply_to_post() is called outside TermDispatcher (%s) — every execution must go through a pass (#60).',
        implode(', ', $foreign)
    );
}
if (count($call_sites) > 1 && !$foreign) {
    $errors[] = sprintf(
        'apply_to_post() has %d call sites inside the dispatcher — it must have exactly one choke point (TermDispatcher::apply()).',
        count($call_sites)
    );
}

// --- 6. Handlers register nothing but their descriptor's capture hooks -----
// Every rule type is a pure applier (FW-39 ticket 11 deleted the converted /
// unconverted lists with the last hook-driven type), so the one exception list
// is each descriptor's `capture_hooks()`. A future hook-driven type restores a
// descriptor field and a branch here, not a dispatcher constant.
$descriptors = \BWS\MetaConductor\RuleTypes\Registry::all();

// Rule type => handler file, from the class each descriptor names. Reflection
// only declares the class; nothing is constructed.
$handler_files = [];
$capture       = [];
foreach ($descriptors as $type => $descriptor) {
    $handler_files[$type] = basename((string) (new \ReflectionClass($descriptor->handler_class()))->getFileName());
    if ($descriptor->capture_hooks()) {
        $capture[$type] = $descriptor->capture_hooks();
    }
}

// A handler's declarations are its file's plus those of any handler trait it
// composes with a class-level `use Trait;` or `use A, B;` (the capture path
// lives in `AcfSeverCapture`), comments stripped. Reading the file alone would
// call a trait-declared hook callback or `drain_captures()` undeclared. A
// trait named there with no file in includes/handlers/ is an error, not a
// silent skip: a check that reads less than the class declares tests nothing.
// A trait's lines follow the handler's, so a `hook@line` is only a line in the
// combined source.
$handler_source = static function (string $file) use ($root, $strip_comments, &$errors): string {
    $src = $strip_comments((string) file_get_contents($root . '/includes/handlers/' . $file));
    if (preg_match_all('/^\s*use\s+(\w+(?:\s*,\s*\w+)*)\s*;/m', $src, $uses)) {
        foreach ($uses[1] as $list) {
            foreach (preg_split('/\s*,\s*/', $list) as $trait) {
                $kebab = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', $trait));
                $path  = $root . '/includes/handlers/class-' . $kebab . '.php';
                if (!is_file($path)) {
                    $errors[] = sprintf('%s composes trait %s, but includes/handlers/class-%s.php does not exist — H13 would read the handler without it.', $file, $trait, $kebab);
                    continue;
                }
                $src .= PHP_EOL . $strip_comments((string) file_get_contents($path));
            }
        }
    }
    return $src;
};

/**
 * Every hook a handler file registers, as `hook@line`.
 *
 * @param string $body Handler source.
 * @return string[]
 */
$registered_hooks = static function (string $body): array {
    $hooks = [];
    foreach (preg_split('/\R/', $body) as $n => $line) {
        if (preg_match('/^\s*\*/', $line) || preg_match('/^\s*\/\//', $line)) {
            continue;
        }
        if (preg_match('/add_(?:action|filter)\(\s*[\'"]([^\'"]+)[\'"]/', $line, $hm)) {
            $hooks[] = $hm[1] . '@' . ($n + 1);
        }
    }

    return $hooks;
};

foreach ($handler_files as $type => $handler_file) {
    $body = $handler_source($handler_file);

    $allowed = $capture[$type] ?? [];
    foreach ($registered_hooks($body) as $hook) {
        $name = substr($hook, 0, strrpos($hook, '@'));
        if (!in_array($name, $allowed, true)) {
            $errors[] = sprintf(
                '%s registers %s, which its descriptor does not list in capture_hooks() — the dispatchers own every trigger, so this rule type would run twice, once out of authored order.',
                $handler_file,
                $hook
            );
        }
    }

    // `$is_updating_post` is the format handler's old name for the same guard.
    if (preg_match('/private\s+(?:bool\s+)?\$(?:processing|is_updating_post)\b/', $body)) {
        $errors[] = sprintf(
            '%s still declares a re-entrancy boolean — the pass lock is the only guard, and a second one silences the author\'s own chain (architecture.md invariant 17, rejected option).',
            $handler_file
        );
    }
}

// --- 8. The retired sweep stays unregistered -------------------------------
// FW-3 took the type off the shared daily `bws_taxonomy_manager_cleanup` event:
// its expired-rule selection cannot express a phase change. Group 18 holds the
// type's own sweep.
$manager_file = $root . '/includes/class-taxonomy-manager.php';
if (!is_file($manager_file)) {
    $errors[] = 'includes/class-taxonomy-manager.php missing — cannot verify the retired sweep stays unregistered.';
} elseif (str_contains($strip_comments((string) file_get_contents($manager_file)), 'bws_taxonomy_manager_cleanup')) {
    $errors[] = 'TaxonomyManager registers a listener on the retired bws_taxonomy_manager_cleanup sweep.';
}

// --- 6b. An allow-listed hook must actually be a CAPTURE -------------------
// The allow-list names hooks, not behaviour. A handler that put its apply back
// on a hook it is already allowed to register would pass group 6 unnoticed —
// the registration is legal, the callback is not. A capture may READ and
// RECORD; the moment it writes, that rule type is executing outside a pass and
// out of authored order again, for exactly the entry point the allow-list
// exists to permit.
$write_primitives = [
    'apply_to_post',
    'apply_terms_to_post',
    'remove_terms_from_post',
    'wp_set_object_terms',
    'wp_remove_object_terms',
    'set_acf_taxonomy_value',
];

/**
 * One method body out of a handler source, or null.
 *
 * @param string $body Handler source (comments already blanked).
 * @param string $name Method name.
 * @return string|null
 */
$method_body = static function (string $body, string $name): ?string {
    $pattern = '/function\s+' . preg_quote($name, '/') . '\s*\([^)]*\)[^{]*\{(.*?)\n    \}/s';

    return preg_match($pattern, $body, $m) ? $m[1] : null;
};

foreach ($capture as $type => $hooks) {
    $body = $handler_source($handler_files[$type]);

    foreach ($hooks as $hook) {
        // add_action OR add_filter: `related_post_terms`' sever captures are
        // acf/update_value FILTERS (they must return the value they were handed),
        // so an action-only pattern would report every one of them as
        // unregistered and, worse, never reach the write check on its callback.
        $pattern = '/add_(?:action|filter)\(\s*[\'"]' . preg_quote($hook, '/') . '[\'"]\s*,\s*(?:array\(|\[)\s*\$this\s*,\s*[\'"](\w+)[\'"]/';
        if (!preg_match($pattern, $body, $hm)) {
            $errors[] = sprintf(
                '%s is allowed the capture hook %s but does not register it — an allow-list entry for a hook nobody registers hides the fact that the state it captured is no longer captured.',
                $handler_files[$type],
                $hook
            );
            continue;
        }
        $callback = $hm[1];
        $cb_body  = $method_body($body, $callback);
        if ($cb_body === null) {
            $errors[] = sprintf('%s registers %s => %s(), which is not declared in that file.', $handler_files[$type], $hook, $callback);
            continue;
        }
        foreach ($write_primitives as $effect) {
            if (preg_match('/\b' . preg_quote($effect, '/') . '\s*\(/', $cb_body)) {
                $errors[] = sprintf(
                    '%s::%s() is a CAPTURE hook but calls %s() — capture records, it does not apply; a write here executes that rule type outside any pass (#62).',
                    $handler_files[$type],
                    $callback,
                    $effect
                );
            }
        }
    }
}

// --- 9. Each pass runs exactly its own kind, as the registry says ----------
// A kind list could still hold a row of the other kind's type; running it
// would hand a term rule to the format seam or vice versa. Ownership is the
// descriptor's `kind()`, asked through `owns()` — a hand-kept type list on a
// dispatcher is what FW-39 ticket 11 deleted, and one coming back would drift
// from the registry the first time a type is added.
foreach (
    [
        'TermDispatcher'   => $dispatcher_file,
        'FormatDispatcher' => $root . '/includes/core/class-format-dispatcher.php',
    ] as $class => $file
) {
    if (!is_file($file)) {
        continue; // reported by group 12 for the format file
    }
    $dsrc  = $strip_comments((string) file_get_contents($file));
    $owns  = $method_body($dsrc, 'owns');
    $pass  = $method_body($dsrc, $class === 'TermDispatcher' ? 'run_pass' : 'compute');
    if ($owns === null || !preg_match('/Registry::get\(.*->pass\(\)\s*===\s*self::KIND/s', $owns)) {
        $errors[] = "$class::owns() does not ask the registry for the type's pass() — which types a pass runs must be derived from the descriptors (FW-39), and by the PASS, not the list a type is authored in.";
    }
    if ($pass === null || !preg_match('/self::owns\(/', $pass)) {
        $errors[] = "$class's pass does not filter its rows through self::owns() — a row of the other kind's type would reach this kind's applier seam.";
    }
    if (preg_match('/const\s+(?:CONVERTED_TYPES|UNCONVERTED_TYPES|CAPTURE_HOOKS|CAPTURE_QUEUE_TYPES)\b/', $dsrc, $lm)) {
        $errors[] = "$class declares a hand-kept type list ($lm[0]) — capture and ownership facts live on the descriptors (FW-39 ticket 11).";
    }
}

// The format pass runs the rows of BOTH persisted lists that it owns, the
// Auto-Set list's first. Reading only its own list would silently drop the field
// copy, which is authored in the other one.
$fmt_src = $strip_comments((string) file_get_contents($root . '/includes/core/class-format-dispatcher.php'));
$rows_fn = $method_body($fmt_src, 'pass_rows');
if ($rows_fn === null
    || !preg_match('/KIND_TERM\s*,\s*OptionRuleStorage::KIND_FORMAT/', $rows_fn)
    || !preg_match('/self::owns\(/', $rows_fn)
) {
    $errors[] = 'FormatDispatcher::pass_rows() does not read BOTH persisted lists (Auto-Set first) and filter to the types it owns — a field copy is authored in the Auto-Set list and would never run.';
}
$ordered_fn = $method_body($fmt_src, 'ordered_rules');
if ($ordered_fn === null || !preg_match('/self::pass_rows\(/', $ordered_fn)) {
    $errors[] = 'FormatDispatcher::ordered_rules() does not go through pass_rows() — the format pass would read one list only.';
}

// The Apply path decides which dispatcher a chosen row belongs to by the row's
// TYPE (owns()), never by the list the choice names: a field copy is chosen from
// the Auto-Set list and must be previewed, included and reported by the format pass.
$apply_src = $strip_comments((string) file_get_contents($root . '/includes/core/class-existing-posts-applier.php'));
if (preg_match('/\$choice\[\s*\'kind\'\s*\]\s*[=!]==?\s*(?:FormatDispatcher::KIND|OptionRuleStorage::KIND_)/', $apply_src)) {
    $errors[] = "ExistingPostsApplier compares the choice's list to a pass constant — a row's pass is FormatDispatcher::owns()/TermDispatcher::owns() of its type, because the list it is authored in is not the pass that runs it.";
}

// --- 10. The declared fan-out ----------------------------------------------
// A cross-entity rule must DECLARE the entities its effect reaches and let the
// dispatcher enqueue them, so each gets its own full ordered pass. Writing them
// from inside the applier instead reconciles the far entity by ONE rule, out of
// authored order, and the rest of the list then runs against it from whatever
// hooks fire — that is #35, and it looks exactly like working code because the
// far entity does end up with the terms.
$base_file = $root . '/includes/handlers/class-unified-handler-base.php';
if (!is_file($base_file)) {
    $errors[] = 'includes/handlers/class-unified-handler-base.php missing — cannot verify the fan-out seam.';
} else {
    $base_src = $strip_comments((string) file_get_contents($base_file));
    if (!preg_match('/public\s+function\s+fan_out\s*\(\s*int\s+\$\w+\s*,\s*array\s+\$\w+\s*\)\s*:\s*array\s*\{/', $base_src)) {
        $errors[] = 'fan_out(int $post_id, array $rule): array is not declared on UnifiedHandlerBase — every handler must answer the question, so the dispatcher can ask it unconditionally.';
    }
}

if (!preg_match('/function\s+run_pass\s*\(\s*int\s+\$\w+\s*\)\s*:\s*int\s*\{(.*?)\n    \}/s', $src, $fm)) {
    // Already reported by group 3.
} elseif (!preg_match('/fan_out\(/', $fm[1])) {
    $errors[] = 'run_pass() never collects the declared fan-out — a cross-entity rule would reach the far entity itself or not at all (#62).';
}

if (!preg_match('/function\s+enqueue_fan_out\s*\([^)]*\)\s*:\s*void\s*\{(.*?)\n    \}/s', $src, $em)) {
    $errors[] = 'enqueue_fan_out(): void not found — the fan-out must land in the queue through one named site.';
} else {
    $body = $em[1];
    if (!preg_match('/->fan_out\(/', $body)) {
        $errors[] = 'enqueue_fan_out() does not ask the handler for its fan-out.';
    }
    if (!preg_match('/mark_dirty\(/', $body)) {
        $errors[] = 'enqueue_fan_out() does not mark the declared entities dirty — the fan-out must ENQUEUE.';
    }
    foreach (['run_pass', 'drain', 'apply'] as $executor) {
        if (preg_match('/\b' . $executor . '\s*\(/', $body)) {
            $errors[] = sprintf(
                'enqueue_fan_out() calls %s() — the fan-out names entities; running them inline nests a pass inside a pass and puts the far entity back outside the queue.',
                $executor
            );
        }
    }
}

// A handler's fan_out() may SELECT; it must not write. The write is what the
// declaration exists to avoid.
foreach ($handler_files as $type => $handler_file) {
    $body = $handler_source($handler_file);
    $fan  = $method_body($body, 'fan_out');
    if ($fan === null) {
        continue; // inherits the empty default — nothing to check
    }
    foreach ($write_primitives as $effect) {
        if (preg_match('/\b' . preg_quote($effect, '/') . '\s*\(/', $fan)) {
            $errors[] = sprintf(
                '%s::fan_out() calls %s() — a fan-out DECLARES entities for their own passes; writing them there is the push model #62 removed.',
                $handler_files[$type],
                $effect
            );
        }
    }
}

// --- 11. The capture queue reaches the dirty queue --------------------------
// A capture names an entity that NOTHING else points at — that is the whole
// reason it had to be captured rather than derived. If the dispatcher stops
// asking for it, or a handler stops handing it over, the sever is recorded and
// then silently never applied: the dependent keeps terms whose source is gone,
// and every other path still works, so nothing looks broken.
$base_file = $root . '/includes/handlers/class-unified-handler-base.php';
if (is_file($base_file)) {
    $base_src = $strip_comments((string) file_get_contents($base_file));
    if (!preg_match('/public\s+function\s+drain_captures\s*\(\s*\)\s*:\s*array\s*\{/', $base_src)) {
        $errors[] = 'drain_captures(): array is not declared on UnifiedHandlerBase — the dispatcher asks it of every handler whose descriptor drains captures (#63).';
    }
}

if (!preg_match('/function\s+enqueue_captures\s*\([^)]*\)\s*:\s*void\s*\{(.*?)\n    \}/s', $src, $cm2)) {
    $errors[] = 'enqueue_captures(): void not found on the dispatcher — captured entities must land in the queue through one named site (#63).';
} else {
    $body = $cm2[1];
    if (!preg_match('/->drain_captures\(/', $body)) {
        $errors[] = 'enqueue_captures() does not ask handlers for their captured entities.';
    }
    if (!preg_match('/->drains_captures\(\)/', $body)) {
        $errors[] = 'enqueue_captures() does not consult the descriptor\'s drains_captures() — which handlers hand captured entities over is a descriptor fact (FW-39).';
    }
    if (!preg_match('/mark_dirty\(/', $body)) {
        $errors[] = 'enqueue_captures() does not mark the captured entities dirty — a capture must ENQUEUE, exactly like a fan-out.';
    }
    foreach (['run_pass', 'apply'] as $executor) {
        if (preg_match('/\b' . $executor . '\s*\(/', $body)) {
            $errors[] = sprintf(
                'enqueue_captures() calls %s() — it names entities; running them inline puts the captured entity back outside the queue and outside authored order.',
                $executor
            );
        }
    }
}

if (!preg_match('/function\s+drain\s*\(\s*\)\s*:\s*void\s*\{(.*?)\n    \}/s', $src, $dm2)) {
    $errors[] = 'drain(): void not found — cannot verify the capture queue is drained.';
} elseif (!preg_match('/enqueue_captures\(/', $dm2[1])) {
    $errors[] = 'drain() never calls enqueue_captures() — captured severs would be recorded and never applied (#63).';
}

// `drains_captures()` and a `drain_captures()` override must agree, both ways.
// A flag without the override inherits the base's empty default: the sever is
// recorded and then never acted on, while every other path keeps working. An
// override without the flag is never asked — the same dead end from the other
// side. Propagation has neither on purpose: its capture is consumed by its own
// applier, which the queue was going to run anyway.
foreach ($descriptors as $type => $descriptor) {
    $overrides = $method_body(
        $handler_source($handler_files[$type]),
        'drain_captures'
    ) !== null;

    if ($descriptor->drains_captures() && !isset($capture[$type])) {
        $errors[] = sprintf(
            "%s drains captures but lists no capture_hooks() — a queueing capture with nothing capturing into it.",
            $type
        );
    }
    if ($descriptor->drains_captures() && !$overrides) {
        $errors[] = sprintf(
            '%s drains captures but %s declares no drain_captures() — it would inherit the empty default, so every entity its captures name is recorded and then silently never passed over (#63).',
            $type,
            $handler_files[$type]
        );
    }
    if (!$descriptor->drains_captures() && $overrides) {
        $errors[] = sprintf(
            '%s declares drain_captures() but its descriptor does not drain captures — the dispatcher never asks, so what it hands over is never passed over (#63).',
            $handler_files[$type]
        );
    }
}

// And drain_captures() must not write, on ANY handler that has one: it runs
// before any pass, so a write there is a rule executing with no lock held and
// no order around it.
foreach ($handler_files as $type => $handler_file) {
    $drainer = $method_body(
        $handler_source($handler_file),
        'drain_captures'
    );
    if ($drainer === null) {
        continue; // absence is checked above, for the types it matters on
    }
    foreach ($write_primitives as $effect) {
        if (preg_match('/\b' . preg_quote($effect, '/') . '\s*\(/', $drainer)) {
            $errors[] = sprintf(
                '%s::drain_captures() calls %s() — it hands over entity IDs; the pass writes them (#63).',
                $handler_files[$type],
                $effect
            );
        }
    }
}

// --- 12. The FORMAT dispatcher and the derived cross-kind order (#64) ------
// The order terms → title/slug is DERIVED, not authored (architecture.md invariant 18):
// `title_slug` reads terms and writes none. Until #64 that order rested on two
// accidents — a priority-99 registration and a handler constructed last — and
// BOTH would have inverted silently once the term pass moved onto a late drain.
// A title computed from the previous save's terms is still a plausible title,
// so there is nothing to observe. What replaces them is a sequence of two calls
// inside one drain step, which is exactly the kind of thing a refactor reorders
// without noticing. Hence every link in it is pinned here.
$format_file = $root . '/includes/core/class-format-dispatcher.php';
if (!is_file($format_file)) {
    $errors[] = 'includes/core/class-format-dispatcher.php missing — the format kind has no dispatcher, so its rules run nowhere (#64).';
} else {
    $fsrc = $strip_comments((string) file_get_contents($format_file));

    // 12a. It owns the FORMAT kind, and only that.
    if (!preg_match('/const\s+KIND\s*=\s*OptionRuleStorage::KIND_FORMAT\s*;/', $fsrc)) {
        $errors[] = 'FormatDispatcher::KIND is not OptionRuleStorage::KIND_FORMAT — the pass lock and the rule read would both address the wrong kind.';
    }

    // 12b. It owns NO triggers and NO drain. Two dispatchers with two queues
    // would have to be kept in step for the derived order to mean anything;
    // one queue is what makes the order a property of the code rather than of
    // two hook priorities agreeing.
    foreach (['set_object_terms', 'deleted_term_relationships', 'save_post', 'acf/save_post', 'acf/update_value', 'shutdown', 'wp_after_insert_post'] as $owned) {
        if (preg_match('/add_(?:action|filter)\(\s*[\'"]' . preg_quote($owned, '/') . '[\'"]/', $fsrc)) {
            $errors[] = sprintf(
                "FormatDispatcher registers '%s' — TermDispatcher owns the trigger union and the drain for BOTH kinds, and a second queue would order the two passes by hook priority again (#64).",
                $owned
            );
        }
    }

    // 12c. The redirect fix survived the move off the handler. It compensates
    // for a write that now always happens post-write, so losing it means the
    // author's "View Post" link points at the pre-rule slug — a 404 seen once,
    // on the one screen where nobody is looking for a bug.
    if (!preg_match('/add_filter\(\s*[\'"]redirect_post_location[\'"]\s*,\s*\[\s*\$this\s*,\s*[\'"](\w+)[\'"]\s*\]/', $fsrc, $rfm)) {
        $errors[] = 'FormatDispatcher does not register redirect_post_location — the post-save "View Post" link would keep reading the pre-rule slug (#64).';
    } elseif (($rb = $method_body($fsrc, $rfm[1])) === null || strpos($rb, 'clean_post_cache') === false) {
        $errors[] = sprintf('FormatDispatcher::%s() does not flush the post cache — the redirect fix is the flush, not the hook.', $rfm[1]);
    }

    // 12d. The pass: locked on its own kind, gated, released in `finally`.
    if (!preg_match('/function\s+run_pass\s*\(\s*int\s+\$\w+\s*\)\s*:\s*int\s*\{(.*?)\n    \}/s', $fsrc, $frm)) {
        $errors[] = 'FormatDispatcher::run_pass(int $post_id): int not found.';
    } else {
        $body = $frm[1];
        if (!preg_match('/pass_active\(\s*\$\w+\s*,\s*self::KIND\s*\)/', $body)) {
            $errors[] = 'FormatDispatcher::run_pass() does not check the pass lock for its OWN kind — passing self::KIND is what stops a format write re-entering a format pass while leaving the term marks it legitimately raises audible.';
        }
        if (!preg_match('/\$this->pass_enabled\(/', $body)) {
            $errors[] = 'FormatDispatcher::run_pass() does not consult pass_enabled() — the disable gate must sit on the pass, for the same reason the term one does.';
        }
        if (!preg_match('/\}\s*finally\s*\{\s*TermDispatcher::release_pass\(/s', $body)) {
            $errors[] = 'FormatDispatcher::run_pass() does not release the pass lock in a `finally` — a throwing applier would strand it and silence the entity for the rest of the request.';
        }
    }
    if (!preg_match('/function\s+pass_enabled\s*\(\s*int\s+\$\w+\s*\)\s*:\s*bool\s*\{(.*?)\n    \}/s', $fsrc, $fpm)) {
        $errors[] = 'FormatDispatcher::pass_enabled(int $post_id): bool not found — the format pass needs its own single decision site for "turn this off".';
    } else {
        foreach (
            [
                'TermDispatcher::reapply_enabled(' => 'the established off switch (the seeder rides on it)',
                'meta_conductor_format_pass_enabled' => 'the format-specific override',
            ] as $needle => $what
        ) {
            if (strpos($fpm[1], $needle) === false) {
                $errors[] = sprintf('FormatDispatcher::pass_enabled() does not consult %s — %s is missing.', $needle, $what);
            }
        }
    }

    // 12e. The dispatcher performs the write, and suppresses the revision it
    // would otherwise create. The revision is OUR write, not the author's, and
    // a history full of them is how a rule stops being invisible in the wrong
    // way.
    $write_body = $method_body($fsrc, 'write');
    if ($write_body === null) {
        $errors[] = 'FormatDispatcher::write() not found — the appliers return data, so exactly one place must persist it (#64).';
    } else {
        if (!preg_match('/wp_update_post\(/', $write_body)) {
            $errors[] = 'FormatDispatcher::write() does not call wp_update_post() — the pass would compute a title and never store it.';
        }
        // The ADD, specifically: `remove_filter` on the same name lives two
        // lines below, so a plain substring search still matches a write whose
        // suppression has been deleted.
        // `wp_revisions_to_keep`, not `wp_save_post_revision_post_has_changed`:
        // WP asks the latter only once a revision exists, so a post with none
        // still got one per write (FW-16 04).
        if (!preg_match('/add_filter\(\s*[\'"]wp_revisions_to_keep[\'"]/', $write_body)) {
            $errors[] = 'FormatDispatcher::write() does not suppress the revision its update creates — every save would leave an extra revision whose only difference is a rule\'s own output.';
        }
        if (!preg_match('/remove_filter\(\s*[\'"]wp_revisions_to_keep[\'"]/', $write_body)) {
            $errors[] = 'FormatDispatcher::write() suppresses the revision and never lifts the suppression — every later save in the request would silently stop creating revisions.';
        }
        // Field effects ride the seam: the dispatcher persists `fields`, by ACF
        // field KEY, BEFORE the row update, and only there (the handler is held
        // to no write primitive in 12h).
        $fields_at = strpos($write_body, 'write_fields(');
        $update_at = strpos($write_body, 'wp_update_post(');
        if ($fields_at === false || ($update_at !== false && $fields_at > $update_at)) {
            $errors[] = 'FormatDispatcher::write() does not call write_fields() before the row update — computed fields would not be persisted by the pass.';
        }
        $write_fields = $method_body($fsrc, 'write_fields');
        // The field write is MetaWriter's (FW-5 03): the dispatcher hands it the
        // field's KEY, and MetaWriter writes through update_field() by key.
        if ($write_fields === null || !preg_match('/MetaWriter::write\(\s*\$post_id\s*,\s*\(string\)\s*\$name\s*,\s*\$value\s*,[^;]*field_keys/', $write_fields)) {
            $errors[] = 'FormatDispatcher::write_fields() must write through MetaWriter::write() with the field\'s ACF KEY from field_keys — a name write skips the field\'s reference row on a first write.';
        }
        $meta_writer = $strip_comments((string) file_get_contents($root . '/includes/core/class-meta-writer.php'));
        if (!preg_match('/update_field\(\s*\$acf_key/', $meta_writer)) {
            $errors[] = 'MetaWriter::write() must write an ACF field through update_field() by the field KEY.';
        }
        if ($write_fields === null || !preg_match('/update_sub_field\(\s*\[\s*\$repeater_key\s*,\s*\$row\s*,\s*\$sub_key\s*\]/', $write_fields)) {
            $errors[] = 'FormatDispatcher::write_fields() must write a repeater cell through update_sub_field() addressed by repeater KEY, 1-based row and subfield KEY.';
        }
    }
}

// --- 12h. apply_to_data has exactly ONE call site, in the format dispatcher -
// The format kind's half of group 5, and the same invariant: anything else
// calling the applier executes a format rule with no lock held and no order
// around it. It also has a failure mode group 5's does not — an applier called
// outside a pass writes nothing, so the rule simply has no effect, which reads
// as "the rule is not configured" rather than as a bug.
$base_file = $root . '/includes/handlers/class-unified-handler-base.php';
if (is_file($base_file)) {
    $base_src = $strip_comments((string) file_get_contents($base_file));
    if (!preg_match('/public\s+function\s+apply_to_data\s*\(\s*array\s+\$\w+\s*,\s*int\s+\$\w+\s*,\s*array\s+\$\w+\s*\)\s*:\s*\?array\s*\{/', $base_src)) {
        $errors[] = 'apply_to_data(array $data, int $post_id, array $rule): ?array is not declared on UnifiedHandlerBase — the format seam must be answerable by every handler, and its NULLABLE return is what distinguishes "not my rule" from "already in the target state" (#64).';
    }
}

$data_sites = [];
foreach ($php_files as $file) {
    $body = $strip_comments((string) file_get_contents($file));
    foreach (preg_split('/\R/', $body) as $n => $line) {
        if (preg_match('/\bapply_to_data\s*\(/', $line)
            && !preg_match('/function\s+apply_to_data/', $line)) {
            $data_sites[] = str_replace($normalized_root, '', $file) . ':' . ($n + 1);
        }
    }
}
$expected_data_file = 'includes/core/class-format-dispatcher.php';
$foreign_data = array_values(array_filter(
    $data_sites,
    static fn(string $site): bool => strpos($site, $expected_data_file) !== 0
));
if (empty($data_sites)) {
    $errors[] = 'No apply_to_data() call site found at all — the format dispatcher must call the applier seam.';
}
if ($foreign_data) {
    $errors[] = sprintf(
        'apply_to_data() is called outside FormatDispatcher (%s) — every format execution must go through a pass (#64).',
        implode(', ', $foreign_data)
    );
}
if (count($data_sites) > 1 && !$foreign_data) {
    $errors[] = sprintf(
        'apply_to_data() has %d call sites inside the format dispatcher — it must have exactly one choke point (FormatDispatcher::apply()).',
        count($data_sites)
    );
}

// A format applier RETURNS data; it must not write the row itself. That is what
// keeps one save to one row update however many rules matched, and what lets
// the deferred pre-write phase reuse the seam on data that has no row yet.
foreach ($kind_types('format_rules') as $type) {
    $applier = $method_body($handler_source($handler_files[$type]), 'apply_to_data');
    if ($applier === null) {
        $errors[] = sprintf(
            '%s is a format-kind handler but declares no apply_to_data() — it would inherit the base null, so every rule of its type reports "not mine" and silently never runs.',
            $handler_files[$type]
        );
        continue;
    }
    // The meta and option writes too, since FW-16 03: the compute step runs the
    // appliers for a preview, so anything an applier writes is written by a
    // preview. Per-rule state belongs in commit_data(), which only write() calls.
    // `update_field` joined the list with the Computed field rule: its value
    // rides `$data['fields']` and FormatDispatcher::write_fields() persists it.
    foreach (['wp_update_post', 'wp_insert_post', 'update_post_meta', 'update_option', 'update_field', 'update_sub_field', 'add_post_meta', 'MetaWriter::write'] as $effect) {
        if (preg_match('/\b' . preg_quote($effect, '/') . '\s*\(/', $applier)) {
            $errors[] = sprintf(
                '%s::apply_to_data() calls %s() — a format applier returns data; the dispatcher writes the row and commit_data() the per-rule state (#64, FW-16 03).',
                $handler_files[$type],
                $effect
            );
        }
    }
}

// --- 12j. The pass is compute, then write (FW-16 03) ------------------------
// Compute is the format preview's entry point, so it must be the ONLY caller of
// apply() — a second one would let a preview and a pass disagree — and it must
// write nothing: no row, no meta, no option, and no pass lock, since a preview
// is not a pass. write() is where the per-rule state lands, via commit_data().
if (isset($fsrc)) {
    $compute = null;
    if (!preg_match('/public\s+function\s+compute\s*\(\s*int\s+\$\w+\s*\)\s*:\s*\?array\s*\{(.*?)\n    \}/s', $fsrc, $cm)) {
        $errors[] = 'FormatDispatcher::compute(int $post_id): ?array not found — the format preview needs the pass without its write (FW-16 03).';
    } else {
        $compute = $cm[1];
        if (substr_count($fsrc, 'self::apply(') !== 1 || strpos($compute, 'self::apply(') === false) {
            $errors[] = 'FormatDispatcher::apply() must be called exactly once, from compute() — a preview and a pass must run the same rules the same way.';
        }
        foreach (['wp_update_post', 'update_post_meta', 'update_option', 'commit_data', '$this->write(', 'take_pass'] as $effect) {
            if (strpos($compute, $effect) !== false) {
                $errors[] = sprintf('FormatDispatcher::compute() reaches %s — compute must write nothing, or a preview writes (FW-16 03).', $effect);
            }
        }
    }
    if (isset($frm[1])) {
        $compute_at = strpos($frm[1], '$this->compute(');
        $write_at   = strpos($frm[1], '$this->write(');
        if ($compute_at === false || $write_at === false || $write_at < $compute_at) {
            $errors[] = 'FormatDispatcher::run_pass() is not compute() then write() — the pass and its preview would diverge (FW-16 03).';
        }
    }
    if (isset($write_body) && strpos($write_body, 'commit_data(') === false) {
        $errors[] = 'FormatDispatcher::write() does not call commit_data() — the idempotency meta would never be written (FW-16 03).';
    }
}

// --- 12i. The drain step runs the term pass, THEN the format pass -----------
// THE derived cross-kind order, as executable code. Both halves matter: the
// format pass must be reached from the drain at all (or format rules only run
// when something else happens to call them), and it must be reached AFTER the
// term pass (or `{term:TAX}` resolves against the previous save's terms, which
// is the defect the ticket exists to remove and which produces a perfectly
// plausible title).
if (!preg_match('/function\s+run_entity\s*\(\s*int\s+\$\w+\s*\)\s*:\s*int\s*\{(.*?)\n    \}/s', $src, $rem)) {
    $errors[] = 'TermDispatcher::run_entity(int $post_id): int not found — the two kinds must be sequenced at ONE named site, not wherever a drain happens to call them (#64).';
} else {
    $body     = $rem[1];
    $term_at  = strpos($body, '$this->run_pass(');
    $fmt_at   = strpos($body, 'format->run_pass(');
    if ($term_at === false) {
        $errors[] = 'run_entity() does not run the TERM pass.';
    }
    if ($fmt_at === false) {
        $errors[] = 'run_entity() does not run the FORMAT pass — format rules would execute only when something else happened to call them (#64).';
    }
    if ($term_at !== false && $fmt_at !== false && $fmt_at < $term_at) {
        $errors[] = 'run_entity() runs the format pass BEFORE the term pass — a {term:TAX} pattern would resolve against the previous save\'s terms, and the resulting title looks entirely plausible (#64).';
    }
}
foreach (['drain', 'drain_post'] as $entry) {
    $pattern = '/function\s+' . $entry . '\s*\([^)]*\)\s*:\s*(?:void|int)\s*\{(.*?)\n    \}/s';
    if (!preg_match($pattern, $src, $dem)) {
        continue; // absence already reported by groups 4/11
    }
    if (strpos($dem[1], 'run_entity(') === false) {
        $errors[] = sprintf(
            '%s() does not go through run_entity() — it would run the term pass alone, so a post drained by that path keeps the previous save\'s title (#64).',
            $entry
        );
    }
}

// --- 12k. The format pass DECLARES its dependents (FW-62 03) -----------------
// A `{parent:…}` token makes a child's title/field a function of ANOTHER post,
// so a parent's pass must reach its children or they go stale against a value
// their own pattern reads. The reach follows the term pass's shape (group 10):
// `FormatDispatcher::fan_out()` SELECTS the children, `run_entity()` — the one
// site that already sequences the two kinds — marks them on the one queue. The
// format dispatcher owns no queue and no trigger (12b), so it must neither mark
// nor drain nor write what it names; and it must cost a site with no
// `{parent:…}` rule nothing, which means returning before any child lookup.
if (isset($fsrc)) {
    if (!preg_match('/public\s+function\s+fan_out\s*\(\s*int\s+\$(\w+)\s*\)\s*:\s*array\s*\{(.*?)\n    \}/s', $fsrc, $ffm)) {
        $errors[] = 'FormatDispatcher::fan_out(int $post_id): array not found — a child\'s {parent:…} output would go stale when its parent changes (FW-62 03).';
    } else {
        $body = $ffm[2];
        // The condition: derived from the enabled rules' patterns, by token
        // name, through the engine's parser — never a regex over the pattern.
        $scan = $method_body($fsrc, 'parent_token_post_types');
        if ($scan === null) {
            $errors[] = 'FormatDispatcher::parent_token_post_types() not found — fan_out() needs ONE site that decides whether any enabled rule reads {parent:…} and which post types they cover.';
        } else {
            $reads = $method_body($fsrc, 'reads_parent');
            if (!preg_match('/\$this->reads_parent\(/', $scan) || $reads === null
                || !preg_match('/TokenEngine::tokens\(/', $reads) || !preg_match('/[\'"]parent:[\'"]/', $reads)) {
                $errors[] = 'parent_token_post_types() does not find {parent:…} rules through reads_parent(), which must scan TokenEngine::tokens() for the `parent:` prefix — a hand-parsed pattern drifts from the grammar render() uses.';
            }
            // The pattern-bearing keys belong to the rule-type descriptors, not here.
            if ($reads !== null && (!preg_match('/->pattern_keys\(\)/', $reads) || preg_match('/[\'"](?:title_pattern|slug_pattern|slug_escalation|pattern)[\'"]/', $reads))) {
                $errors[] = 'reads_parent() must ask the descriptor pattern_keys() which row keys hold patterns, not hard-code them — a new pattern field would silently skip the fan-out (FW-62 03).';
            }
            foreach (['title-slug-from-pattern' => ['title_pattern', 'slug_pattern', 'slug_escalation'], 'field-from-pattern' => ['pattern']] as $slug => $keys) {
                $dsrc = (string) @file_get_contents(dirname(__DIR__) . "/includes/rule-types/class-{$slug}-rules.php");
                if (!preg_match('/function\s+pattern_keys\s*\(\s*\)\s*:\s*array\s*\{\s*return\s*\[([^\]]*)\]/', $dsrc, $pk)
                    || preg_split('/\s*,\s*/', str_replace(["'", '"'], '', trim($pk[1]))) !== $keys) {
                    $errors[] = "class-{$slug}-rules.php must declare pattern_keys() returning [" . implode(', ', $keys) . '] — the format dispatcher reads {parent:…} from exactly these row keys.';
                }
            }
            if (!preg_match('/\$this->ordered_rules\(/', $scan)) {
                $errors[] = 'parent_token_post_types() does not read the ENABLED rules through ordered_rules() — a disabled {parent:…} row would make every parent pay the child lookup.';
            }
            if (!preg_match('/written_post_types\(/', $scan)) {
                $errors[] = 'parent_token_post_types() does not take the covered post types from the descriptors\' written_post_types() — the child lookup would queue types no {parent:…} rule covers.';
            }
            if (!preg_match('/\$this->parent_scan\b/', $scan)) {
                $errors[] = 'parent_token_post_types() is not memoized — every entity of a drain would re-parse every format pattern.';
            }
        }
        if (!preg_match('/parent_token_post_types\(\)/', $body)) {
            $errors[] = 'FormatDispatcher::fan_out() does not consult parent_token_post_types().';
        } else {
            $cond_at   = strpos($body, 'parent_token_post_types()');
            $lookup_at = strpos($body, 'dependents_of(');
            if ($lookup_at === false) {
                $errors[] = 'FormatDispatcher::fan_out() does not find the children through the parent relationship\'s dependents_of() — it must share the one lookup the term pass uses.';
            } elseif ($lookup_at < $cond_at || !preg_match('/\$types\s*===\s*null[^{]*\{\s*return\s*\[\s*\]\s*;/', substr($body, $cond_at, $lookup_at - $cond_at))) {
                $errors[] = 'FormatDispatcher::fan_out() does not return [] BEFORE the child lookup when no enabled rule uses {parent:…} — a site without one would pay a query per entity.';
            }
        }
        // FW-5 05: a row that copies from a related post declares its own
        // dependents, through ITS relationship — the dispatcher names no graph
        // for it, so the ACF relationship joins without touching this method.
        $rows_scan = $method_body($fsrc, 'relationship_rows');
        if ($rows_scan === null) {
            $errors[] = 'FormatDispatcher::relationship_rows() not found — fan_out() needs ONE site that finds the enabled rows declaring dependents through a relationship (FW-5 05).';
        } else {
            if (!preg_match('/\$this->ordered_rules\(/', $rows_scan)) {
                $errors[] = 'relationship_rows() does not read the ENABLED rules through ordered_rules() — a disabled copy row would make every post pay the child lookup.';
            }
            if (!preg_match('/->relationship\(\$rule\)/', $rows_scan) || preg_match('/new\s+(?:Parent|Acf)Relationship/', $rows_scan)) {
                $errors[] = 'relationship_rows() must take each row\'s graph from the descriptor\'s relationship(), not name one — a new relationship would silently not fan out (FW-5 05).';
            }
            if (!preg_match('/written_post_types\(/', $rows_scan) || !preg_match('/->available\(\)/', $rows_scan)) {
                $errors[] = 'relationship_rows() must skip a row that writes no post type or whose type is unavailable — a row the handler skips would still cost a lookup per entity.';
            }
            if (!preg_match('/\$this->relationship_scan\b/', $rows_scan)) {
                $errors[] = 'relationship_rows() is not memoized — every entity of a drain would rescan every row.';
            }
        }
        if (!preg_match('/\$this->relationship_rows\(\)/', $body) || !preg_match('/\$rows\s*===\s*\[\]/', $body)
            || !preg_match('/\$relationship->dependents_of\(/', $body)) {
            $errors[] = 'FormatDispatcher::fan_out() must return [] while relationship_rows() is empty and find each row\'s dependents through its relationship\'s dependents_of() (FW-5 05).';
        } elseif (strpos($body, '$rows === []') > strpos($body, '$relationship->dependents_of(')) {
            $errors[] = 'FormatDispatcher::fan_out() checks relationship_rows() AFTER the lookup — a site with no copy row would pay a query per entity (FW-5 05).';
        }
        // Declares, never writes or runs: a pass here would nest inside the
        // format pass, and a write would put the child outside the queue.
        foreach (array_merge($write_primitives, ['wp_update_post', 'update_post_meta', 'update_field', 'update_sub_field', 'mark_dirty', 'run_pass', 'drain', 'drain_post', 'compute', 'write', 'commit_data', 'take_pass']) as $effect) {
            foreach ([$body, $scan ?? '', $rows_scan ?? ''] as $part) {
                if (preg_match('/\b' . preg_quote($effect, '/') . '\s*\(/', $part)) {
                    $errors[] = sprintf('FormatDispatcher fan_out() path calls %s() — fan_out declares the children for their own pass; it never writes or runs them (FW-62 03).', $effect);
                    break;
                }
            }
        }
    }
    // No queue of its own, beyond the absence of triggers (12b).
    if (preg_match('/\$dirty\b|function\s+mark_dirty\b|function\s+drain\b/', $fsrc)) {
        $errors[] = 'FormatDispatcher holds a queue ($dirty / mark_dirty / drain) — the declared children belong on TermDispatcher\'s one queue (FW-62 03).';
    }
    // The enqueue site: after the format pass, on the one queue.
    if (isset($rem[1])) {
        $fan_at = strpos($rem[1], 'format->fan_out(');
        $fmt_at = strpos($rem[1], 'format->run_pass(');
        if ($fan_at === false) {
            $errors[] = 'run_entity() never asks the format dispatcher for its fan-out — a parent\'s children would keep a stale {parent:…} title until saved themselves (FW-62 03).';
        } elseif ($fmt_at !== false && $fan_at < $fmt_at) {
            $errors[] = 'run_entity() collects the format fan-out BEFORE the format pass — declare after the pass, as the term pass does.';
        } elseif (!preg_match('/mark_dirty\(/', $rem[1])) {
            $errors[] = 'run_entity() does not mark the format fan-out dirty — the declared children must ENQUEUE.';
        }
        if (preg_match('/format->fan_out\([^;]*\)\s*as\b.*?\{(.*?)\}/s', $rem[1], $loop) && preg_match('/\b(?:run_pass|drain|drain_post|apply)\s*\(/', $loop[1])) {
            $errors[] = 'run_entity() runs the format fan-out inline instead of marking it — a pass nested in a pass puts the child outside the queue.';
        }
    }
}

// Whether `->drain()` follows the first `->drain_post(` without leaving its
// block: a drain only after the loop runs the whole fan-out past the time box
// check, and a large tree then dies with nothing saved (#99).
$drains_in_block = static function (string $body): bool {
    $at = strpos($body, '->drain_post(');
    if ($at === false) {
        return false;
    }
    $depth = 0;
    for ($i = $at, $n = strlen($body); $i < $n; $i++) {
        if ($body[$i] === '{') {
            $depth++;
        } elseif ($body[$i] === '}' && --$depth < 0) {
            return false;
        } elseif ($depth === 0 && substr_compare($body, '->drain()', $i, 9) === 0) {
            return true;
        }
    }
    return false;
};

// --- 13. The existing-posts applier goes through the queue (FW-16 04) -------
// Bulk and save cannot disagree only if bulk IS a save's pass: it names posts
// and asks the drain for them, and never reaches an applier or a write itself.
// A one-time run's override must be cleared in a `finally`, or a throwing batch
// leaves a disabled rule running in every save for the rest of the request.
$applier_file = $root . '/includes/core/class-existing-posts-applier.php';
if (!is_file($applier_file)) {
    $errors[] = 'includes/core/class-existing-posts-applier.php not found — bulk apply has no single path through the queue (FW-16 04).';
} else {
    $asrc  = $strip_comments((string) file_get_contents($applier_file));
    $batch = $method_body($asrc, 'run_batch');
    if ($batch === null) {
        $errors[] = 'ExistingPostsApplier::run_batch() not found (FW-16 04).';
    } else {
        if (!$drains_in_block($batch)) {
            $errors[] = 'run_batch() must pass each post with drain_post() and then drain() in the same loop body, so the fan-out counts against the time box (FW-16 04, #99).';
        }
        if (!preg_match('/\}\s*finally\s*\{[^}]*clear_included_row\(/s', $batch)) {
            $errors[] = 'run_batch() does not clear the one-time row override in a `finally` — a throwing batch would leave a disabled rule running in every later pass of the request (FW-16 04).';
        }
    }
    // The preview shows what the pass WOULD produce, so it asks the format
    // dispatcher's compute step — never a pass, which writes (FW-16 06).
    $preview = $method_body($asrc, 'preview');
    if ($preview === null) {
        $errors[] = 'ExistingPostsApplier::preview() not found (FW-16 06).';
    } else {
        if (strpos($preview, '->compute(') === false) {
            $errors[] = 'preview() must read the format result through FormatDispatcher::compute() — the one path that shows a pass without writing it (FW-16 06).';
        }
        if (strpos($preview, 'drain') !== false) {
            $errors[] = 'preview() reaches the drain — a drained post is a WRITTEN post; the preview must write nothing (FW-16 06).';
        }
        if (!preg_match('/\}\s*finally\s*\{[^}]*clear_included_row\(/s', $preview)) {
            $errors[] = 'preview() does not clear the one-time row override in a `finally` — a throwing preview would leave a disabled rule running in every later pass of the request (FW-16 06).';
        }
    }
    foreach (array_merge(['::apply(', 'apply_to_data', 'run_pass(', 'wp_update_post', 'update_post_meta'], $write_primitives) as $effect) {
        if (strpos($asrc, $effect) !== false) {
            $errors[] = sprintf('The existing-posts applier reaches %s — it may only name posts to the queue; the pass does the work, or bulk and save can diverge (FW-16 04).', rtrim($effect, '('));
        }
    }
}

// --- 14. Each dispatcher's apply() has ONE caller: its own pass (FW-16 07) --
// Group 5 pins the applier seam to apply(); this pins apply() to the pass. The
// retired per-handler bulk path called TermDispatcher::apply() one rule at a
// time, outside any ordered pass — a bulk run that could disagree with a save.
// The format side's pass path is compute() (group 12j), which run_pass() and
// the applier's preview both go through.
$foreign_apply = [];
foreach ($php_files as $file) {
    $rel = str_replace($normalized_root, '', $file);
    foreach (preg_split('/\R/', $strip_comments((string) file_get_contents($file))) as $n => $line) {
        if (preg_match('/\b(?:Term|Format)Dispatcher::apply\s*\(/', $line)) {
            $foreign_apply[] = $rel . ':' . ($n + 1);
        }
    }
}
if ($foreign_apply) {
    $errors[] = sprintf(
        'A dispatcher apply() is called from outside its own pass (%s) — bulk goes through the existing-posts applier and the drain (FW-16 07).',
        implode(', ', $foreign_apply)
    );
}
$term_pass = $method_body($src, 'run_pass');
if (preg_match_all('/\b(?:self|static)::apply\s*\(/', $src) !== 1 || $term_pass === null || !preg_match('/\bself::apply\s*\(/', $term_pass)) {
    $errors[] = 'TermDispatcher::apply() must be called exactly once, from run_pass() — anything else executes a rule outside the ordered pass (FW-16 07).';
}

// --- 15. A stored row with no descriptor is skipped AND logged (ticket 10) --
// Both loops must ask Registry::known() — the skip-and-log — before they look a
// handler up. A missing handler alone also skips the row, but silently.
foreach (['TermDispatcher::run_pass' => $term_pass, 'FormatDispatcher::compute' => isset($fsrc) ? $method_body($fsrc, 'compute') : null] as $where => $body) {
    $known_at   = $body === null ? false : strpos($body, 'Registry::known(');
    $handler_at = $body === null ? false : strpos($body, '$this->handlers[');
    if ($known_at === false || $handler_at === false || $known_at > $handler_at) {
        $errors[] = "$where() must skip a row via Registry::known() before its handler lookup — an unknown stored type would otherwise be skipped without a log line (ticket 10).";
    }
}

// --- 16. Read-time hooks are a descriptor fact, and they only READ (FW-51) --
// `runtime_hooks()` lists the filters a handler serves to visitors (a permalink,
// a request). The handler registers none of them — group 6 already fails any
// registration not in `capture_hooks()` — so `TaxonomyManager` must, from the
// descriptors, or the feature is silently dead. A callback may read and may
// redirect; a write there is a rule type executing outside any pass, on a hook
// that fires on every page view.
$dispatcher_owned = ['set_object_terms', 'deleted_term_relationships', 'save_post', 'acf/save_post', 'shutdown', 'wp_after_insert_post'];
$read_writes      = array_merge($write_primitives, [
    'wp_update_post', 'wp_insert_post', 'wp_delete_post', 'wp_trash_post', 'update_post_meta', 'add_post_meta',
    'delete_post_meta', 'update_option', 'add_option', 'delete_option', 'update_field', 'wp_set_post_terms',
    '$wpdb->update', '$wpdb->insert', '$wpdb->delete', '$wpdb->query',
]);
$runtime_count = 0;

foreach ($descriptors as $type => $descriptor) {
    $hbody = $handler_source($handler_files[$type]);

    foreach ($descriptor->runtime_hooks() as $hook => $spec) {
        $runtime_count++;
        $method = (string) ($spec[0] ?? '');

        if (in_array($hook, $dispatcher_owned, true) || in_array($hook, $capture[$type] ?? [], true)) {
            $errors[] = sprintf('%s lists runtime hook %s, which is a dispatcher trigger or one of its own capture hooks — a read-time callback on it would run the rule outside a pass.', $type, $hook);
        }
        $cb = $method === '' ? null : $method_body($hbody, $method);
        if ($cb === null) {
            $errors[] = sprintf('%s lists runtime hook %s => %s(), which %s does not declare.', $type, $hook, $method, $handler_files[$type]);
            continue;
        }
        foreach ($read_writes as $effect) {
            if (preg_match('/(?<![\w>])' . preg_quote($effect, '/') . '\s*\(/', $cb) || (str_starts_with($effect, '$') && str_contains($cb, $effect . '('))) {
                $errors[] = sprintf(
                    '%s::%s() is a runtime-hook callback but calls %s() — it fires on page views and may read or redirect, never write (FW-51).',
                    $handler_files[$type],
                    $method,
                    $effect
                );
            }
        }
    }
}

$manager_src = $strip_comments((string) file_get_contents($root . '/includes/class-taxonomy-manager.php'));
if ($runtime_count > 0) {
    $init = $method_body($manager_src, 'init_handlers');
    if ($init === null || !preg_match('/->runtime_hooks\(\)/', $init) || !preg_match('/add_(?:filter|action)\(/', $init)
        || strpos($init, 'runtime_hooks') < strpos($init, 'new TermDispatcher')) {
        $errors[] = 'TaxonomyManager::init_handlers() does not register the descriptors\' runtime_hooks() after the dispatchers — a handler registers nothing itself, so a declared read-time hook would never be attached (FW-51).';
    }
}

// --- 18. The temporal sweep only provokes (FW-3) ----------------------------
// Like bulk apply (group 13): it names posts to the queue, so cron and a save
// cannot disagree. An applier or a write here is a rule run outside the pass.
$sweep_file = $root . '/includes/core/class-temporal-sweep.php';
if (!is_file($sweep_file)) {
    $errors[] = 'includes/core/class-temporal-sweep.php not found — the temporal rule has no sweep (FW-3).';
} else {
    $ssrc = $strip_comments((string) file_get_contents($sweep_file));
    $run  = $method_body($ssrc, 'run');
    if ($run === null || !$drains_in_block($run)) {
        $errors[] = 'TemporalSweep::run() must pass each post with drain_post() and then drain() in the same loop body, so the fan-out counts against the time box (FW-3, #99).';
    }
    foreach (array_merge(['::apply(', '->apply(', 'apply_to_data', 'run_pass(', 'wp_update_post', 'update_post_meta'], $write_primitives) as $effect) {
        if (strpos($ssrc, $effect) !== false) {
            $errors[] = sprintf('The temporal sweep reaches %s — it may only name posts to the queue (FW-3).', rtrim($effect, '('));
        }
    }
}
$init = $method_body($manager_src, 'init_handlers');
if ($init === null || !preg_match('/TemporalSweep::HOOKS\b.*?add_action\(.*?TemporalSweep::run\(/s', $init)) {
    $errors[] = 'TaxonomyManager::init_handlers() does not attach TemporalSweep::run() to its hooks — posts would never change phase without a save (FW-3).';
}

if ($errors) {
    fwrite(STDERR, "DISPATCHER FAIL — term dispatcher invariants broken (#60):\n");
    foreach ($errors as $e) {
        fwrite(STDERR, "  - $e\n");
    }
    exit(1);
}

printf(
    "DISPATCHER OK — trigger union mark-only (ACF write trigger gated), pass lock (entity, kind), single apply_to_post + apply_to_data call sites, fan-out + capture queue declared+enqueued, format pass driven from the shared drain AFTER the term pass; %d term / %d format type(s), %d capture type(s), %d runtime hook(s) (#60, #62, #63, #64, FW-51).\n",
    count($kind_types('term_rules')),
    count($kind_types('format_rules')),
    count($capture),
    $runtime_count
);
exit(0);
