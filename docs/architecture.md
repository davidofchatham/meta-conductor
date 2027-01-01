# Architecture

How Meta Conductor's pieces fit together. For planned work see [future-work.md](future-work.md). For release log see [CHANGELOG.md](../CHANGELOG.md).

> **Scope note.** This file is intentionally conceptual. Per-class detail (exact class names, method lists, file paths) drifts every phase and is NOT mirrored here — the code is the source of truth for that. PHPDoc on the enforcing class carries the load-bearing invariants.

## Layers

```
WordPress hooks (save_post, set_object_terms, etc.)
    ↓
Term dispatcher (marks entities dirty, drains the queue)
    ↓
Per entity: term pass, then format pass (each rule in authored order)
    ↓
Handlers (one per rule type, appliers only)
    ↓
Shared primitives (TermOperations / AcfBridge)
    ↓
WordPress core (posts, terms, users, comments)
```

Key boundaries (the rules that matter, regardless of class names):

- **Handlers call WordPress core directly** for posts and terms. The shared primitives are `TermOperations` (apply / remove / membership, and `compute_end_state()` as the only encoding of merge / replace / skip) and `AcfBridge` (ACF taxonomy-field read / write). The old `Core\Entity` wrapper was never adopted by the dispatcher-era handlers and is deleted.
- **A rule whose basis is a relationship asks the relationship module who feeds whom** (`Relationships\Relationship`), and never walks the graph itself. See *The relationship module* below.
- **Handlers never call `get_option()` directly** — they read/write through the storage layer (`Storage\StorageFactory`), which is also the canonical-shape adapter (see below).
- **One `wp_options` key** (`bws_meta_conductor_settings`) holds every rule type, each an array of rule rows, plus a few global keys (per-taxonomy conflict overrides, manual-processing toggle).
- **One handler base**: `UnifiedHandlerBase` (typed PHP 8.1 helpers, storage-backed), composing the `TermOperations` and `AcfBridge` traits. All 7 handlers extend it; the two related-post handlers additionally compose `AcfSeverCapture` (the ACF sever capture: the enabled-rows memo, the capture hook callbacks and `drain_captures()`), whose hook registration stays in each handler; the legacy `HandlerBase` was deleted in 0.6.0 when the last handler migrated.

## Writing a rule handler — hard-won invariants

Distilled from the 0.5.0 ACF-reference rework and its eight review rounds. These
are cross-handler traps, not ACF-specific. Read before building or migrating a
handler (temporal-rule, status-mirroring, and the Phase-4 rule-list rework —
seven type-keyed arrays → two ordered per-effect-kind lists — all hit several).

1. **Wireframe reads the option RAW** (`get_option`, no filter seam), bypassing `normalize_rule_shape`. A read-time migration that RENAMES or REMOVES a key is invisible to the admin form → the form binds the new key, finds it absent, falls back to the config default, and a resave PERSISTS that default (corruption). Any key-renaming migration needs a one-time, flag-gated option REWRITE, not just read-time normalization. (B6) Directional adapters that reshape the SAME key (array↔scalar) are safe — the admin round-trips them. **The Phase-4 rule-list rework is exactly this trap, at the top-level-key level:** folding the seven per-type arrays into `term_rules` / `format_rules` must REWRITE storage before Wireframe reads the option raw, or the repeaters render empty and a resave wipes every rule. It also needs a **read-time adapter**, not only the rewrite — `WireframeBootstrap::boot` runs on wp-admin page loads and the plugin's own REST routes only, while handlers read storage on front-end, AJAX, other REST and cron saves.

2. **Never gate a destructive write on post-type match alone.** A rule whose
   target type is `''`=any matches every post; combined with a replace/remove
   mode it wipes unrelated posts. Require positive evidence the rule MANAGES this
   object (e.g. a resolved source present) before any remove/replace. A "force"
   flag must be scoped to the exact case that needs it (the true orphan,
   `source_count===0`), never used as a blanket replace trigger — that strips
   sibling add-only rules' contributions. (B3/V13, R6#1)

3. **Cache DATA, never DECISIONS.** Memoizing a pure lookup (relationship graph
   read, ACF field config) is safe and request-lived. Memoizing a write/skip
   DECISION that depends on mutable state (status gate, time window) is a bug:
   the state can change between the two fires of one save, and the cached
   decision masks it. (B5/V15 — a recompute-result cache hid a publish→draft
   transition.) Invalidate a data cache on the mutation that changes its inputs.

4. **The save_post + acf/save_post double-fire is universal.** Every ACF-aware
   handler runs twice per admin save. Make writes idempotent (short-circuit on
   no-change) and cascade-guarded, scoped to (post, taxonomy); never assume
   "runs once". Conversely, a bare programmatic `update_field()` fires
   `acf/update_value` but NEITHER save hook — document that callers must fire
   `acf/save_post`/`wp_update_post` to flush deferred work. (V11, R8#2)

5. **Delete has no field-update hook.** Sever/cleanup on permanent delete needs
   `before_delete_post` (capture while the post still resolves) + `deleted_post`
   (act after it's gone, so it no longer counts as its own remaining source).
   Guard against revision/autosave IDs. (R2#4, R5#4, R7#4)

6. **ACF field identity is by KEY, not name.** `acf_get_field($name)` returns an
   arbitrary field when two groups share a bare name; `bidirectional_target` is a
   LIST of partner keys (resolve all); the old value at `acf/update_value` time
   is an impl-detail ordering (have a `get_post_meta` fallback); relationship
   values serialize as an INT array (`i:42;`, not `s:2:"42"`). Resolve by key;
   never assume serialization format. (#25, R2#2, R4#1, B4) **Group prefix is a
   name-matching landmine of the same class:** a field inside an ACF Group stores
   and reads by the GROUP-QUALIFIED name (`get_field('group_sub')` resolves), but
   its runtime "name" — `acf/update_value`'s `$field['name']` AND Admin Columns
   v7's `AC\Column\Context::get_meta_key()` — is the BARE subfield (`sub`, prefix
   stripped). Matching a stored qualified name against either by `===` silently
   misses. The `acf` relationship of `terms_from_related_post` matches by name and
   is verified for TOP-LEVEL relationship fields only; `ConfigHelpers::acf_relationship_field_options()`
   lists top-level fields only (`acf_get_fields($group_key)` doesn't recurse
   Group/Repeater/Flex), so the picker can't offer a nested field and the config
   UI warns as much. Any nested-field support must match by field KEY or reconcile
   bare↔qualified. The AC v7 `ac/editing/saved` reapply fallback (#37) matches
   `get_meta_key()` — correct for top-level, revisit if nested is ever supported.
   (#37; future-work.md → FW-19)

7. **Storage write results must propagate; cache must mirror storage.**
   `update_option` returns false for BOTH a no-op-equal write AND a real failure
   — never ignore the bool, and don't let the request cache adopt data that
   didn't persist (it ghost-persists on the next save). Distinguish equal-vs-fail
   by re-reading. (R5#5/R6#4/R8#1/R8#3.) `OptionRuleStorage::save_all_settings()`
   is where that re-read lives, and it returns true when the option ROUND-TRIPS
   — write succeeded, or the bytes already matched — so every mutator can trust
   the bool. (#27, closed in #66; the per-mutator statement is under
   *Effect-kind rule lists*.)

8. **Pre-filter site-wide hooks in BOTH directions.** Global `save_post` /
   `set_object_terms` / `acf/update_value` hooks fire for every post on the site;
   gate eligibility (is this post a plausible source AND/OR dependent of any
   rule?) before any expensive reverse lookup or query. (B7/V17)

9. **Sibling-conditional subfields use real `conditions`, not description text.**
   Wireframe (since 1.0.6, #13; still true of 1.1.0) evaluates subfield-level `conditions` against the other
   subfields in the same repeater row, client- AND server-side
   ([Conditions.php](../vendor/tdrayson/wp-wireframe/src/Framework/Conditions.php),
   `RepeaterField` honors it). A subfield only meaningful when a sibling holds a
   given value gets a `conditions` node (`{field, operator, value}`, or `all`/`any`
   combinators; `in`/`not_in` for multi-value) — NOT a "Only used when X…"
   description. **When migrating or revisiting any rule type, convert its
   description-text conditionals to real `conditions`.** Caveat: a condition-hidden
   subfield is dropped from the save payload (not persisted), so the handler reads
   it absent (falsy/default) — make sure that's the intended hidden-state value.
   The canonical example is now the ordered term-rule repeater (0.8.0, #57),
   where a single `type` select gates every type-specific subfield — and where
   the drop-on-hide behaviour is load-bearing rather than incidental: changing a
   row's type is HOW its old type's values are discarded. `tests/verify-term-rules-config.php`
   (H11) and `tests/verify-format-rules-config.php` (H12) run the real
   `Conditions::evaluate()` over each config and assert the visible set per
   type, because a wrong gate is silent data loss. Both rule tabs are ordered
   repeaters as of #59, so no config carries the old description-text
   workaround any more. (don't #3, SPEC §V11)

10. **Parent↔child term sync is reconciled on the CHILD, honoring
    `conflict_handling`.** A child holds its parent's terms under the rule's
    claim: merge = additive, replace = overwrite, skip = only-if-empty. The
    invariant is about WHERE the reconcile happens, and it has survived two
    rewrites of HOW. Originally it had to fire on the child's own `save_post`
    (post has `post_parent > 0`) rather than the `wp_insert_post`
    `$update===false` path, which fires at auto-draft creation before
    parent/terms exist and is skipped at the real update save — so a new child
    never inherited until the parent was re-saved. Since **#62** the child is
    reconciled by its own full ordered pass (invariant #17): the `parent`
    relationship's applier PULLS from the parent and writes only the post it was
    handed, and
    the parent's fan-out is what marks the child dirty. `conflict_handling`
    still defines the ongoing semantics — replace = always-sync, skip =
    inherit-once, merge = additive — and the direction is no longer symmetric
    because there is only one: every post reads its own parent. The
    `$processing` reentrancy guard is GONE with the hooks; the pass lock is the
    only guard, and a second one silences the author's own chain.
    (the `parent` relationship of `terms_from_related_post`; was SPEC §V12/B3)

11. **A base-class flip must port EVERY base method the handler still calls, not
    just the obvious primitives.** Re-parenting a handler (e.g. `HandlerBase →
    UnifiedHandlerBase`) silently drops any method that lived only on the old
    base; the call site then resolves to nothing → undefined-method fatal at
    runtime, INVISIBLE to `php -l` (H1) and the autoload harness (H2), which check
    declarations, not method resolution. Before deleting an old base, grep the
    handler for every `$this->`/`parent::` call and confirm each target exists on
    the new base, a trait the base composes, or the handler itself. This bit the
    0.6.0 migration: the ACF helpers (`get_acf_taxonomy_value`/`set_acf_taxonomy_value`)
    lived only on `HandlerBase` and had to be ported before deletion; the fatal
    only fires the first time a post has a matching ACF taxonomy field, so
    native-only testing misses it. The same trap re-opens if these primitives are
    composed per-handler rather than on the base: a later handler that calls one
    without `use`-ing the trait resolves to nothing. As of 0.6.3 they live in the
    `TermOperations`/`AcfBridge` traits, `use`d on `UnifiedHandlerBase` itself so
    every handler inherits them — grep the trait files, not just the base body.
    (was SPEC §V14/B4)

12. **Discover a post's ACF fields by LOCATION rules, not by stored values.**
    `get_field_objects($post_id)` enumerates from stored ACF meta and returns
    FALSE for a post with no saved values — so a field that is *attached* (via
    field-group location rules) but *empty* is invisible. A handler that needs to
    POPULATE such a field for the first time (a `terms_from_related_post` row
    writing a dependent that has no ACF value yet) hits a chicken-and-egg: no value → not discovered → never
    written. Use `acf_get_field_groups(['post_id' => $id])` + `acf_get_fields()`
    (the same engine the ACF admin uses; value-independent, respects location
    rules). Return only fields stored under their own name: recurse a Clone with no name prefix and no other container, and take every field or saved key through `Core\AcfField`, which drops a seamless Clone's field whose name gained a prefix (`name` differs from `__name`) and writes the rest by `__key` (their compound key is one `acf_get_field()` cannot look up, #111) — see
    `UnifiedHandlerBase::get_acf_taxonomy_fields()` (defined in trait `AcfBridge`,
    `class-acf-bridge.php`, as of 0.6.3). And on a FIRST write pass the
    field KEY (not name) to `update_field()`, so ACF registers the hidden
    `_{name}` reference row (name-only first writes save a bare meta value
    `get_field()` can't later resolve). Extends #6 (identity by key). Still open
    in level-restriction + related handlers (#41). (0.6.0 ACF sweep)

13. **An external-plugin integration writes term-sync through the plugin's real
    write hook, and detects that plugin by a verified surface — not an assumed
    class name.** Two halves, both learned from the Admin Columns v7 fix (#37):

    - *Which hook.* An editor add-on (Admin Columns, bulk editors, REST) may not fire the `save_post`/`acf/save_post` hooks a handler's apply path listens on. AC v7 writes ACF fields via `update_field()` → fires `acf/update_value` ONLY; native taxonomy columns via `wp_set_object_terms` → fires `set_object_terms` (handlers already catch that). So the ACF-column path needs a bridge: AC v7's post-persist `ac/editing/saved` action → the dispatcher passes the post at once (`drain_post()`, #60, FW-42). The bridge does NOT dispatch by column type — it names the post and every rule self-gates inside the pass, mirroring how `save_post` fires for every post. Hook post-persist, never the pre-write `acf/update_value` (the capture path reads OLD there — see the sever model).
    - *How to detect the plugin.* Gate on a surface you have VERIFIED exists in
      the target version — a constant or bootstrap class you've grepped for — not
      a class name you assume. AC Pro v7 has NO `ACP\Plugin` class (it uses
      `ACP\Loader` + defines `ACP_VERSION`), so `class_exists('ACP\Plugin')` is
      silently false on v7 and the whole integration dead-registers. This is
      INVISIBLE to `php -l`/autoload and reads as correct on inspection — only a
      live target-version site reveals it. Gate on `defined('ACP_VERSION')`.
      Guarded by `tests/verify-acp-gate.php` (H7). (#37; was SPEC §V1/§V5/§V6/§V7,
      B3. AC-agnostic follow-up #42; dependent-end sever gap #43.)

    **Superseded in part by #14.** The per-integration bridge above still exists (AC's `ac/editing/saved` → `TermDispatcher::drain_post`) so an inline-edit response is accurate before shutdown, but it is no longer how coverage is achieved — the ACF write trigger covers every ACF writer, including ones no bridge was written for. Build a new bridge only to make a specific integration's response *timely*, never to make it *work*.

14. **The ACF write signal is `acf/update_value`, not the save hooks — but you MARK there and PASS later.** A large class of ACF writes never fires the `save_post` family: `update_field()` fires `acf/update_value` and nothing else. That covers Admin Columns inline/bulk edits, bare programmatic writes (custom code, WP-CLI, cron) and REST writes to an ACF field. Gating on the save hooks silently misses all of them — the field changes, the rule never runs, the post keeps stale terms with no warning (#42). The dispatcher's `acf/update_value` trigger (`TermDispatcher::on_acf_update_value()`) closes this; it was a separate `AcfWriteQueue` with its own pending set and `shutdown` flush until FW-42 folded it into the trigger union. Four constraints make it correct, and each is load-bearing:

    - *Mark pre-write, pass post-write.* `acf/update_value` fires BEFORE the value is persisted, so the trigger never reads the post — it marks the ID only, and the pass happens at a drain, after the write has landed. No drain fires inside the filter. This is what keeps the trigger clear of the pre-write hazard the sever capture has to reason about (#12).
    - *Gate on the ACF TARGET, never the field type.* A post is marked only when ACF's `$post_id` resolves to a positive integer, which naturally excludes the `options` / `user_N` / `term_N` pseudo-targets. Narrowing by field type reintroduces a smaller version of the same bug: the rules key off relationship, post-object, taxonomy and plain-text fields respectively, so any type filter is a new hole.
    - *The off switch is read at write time as well as at the pass.* `pass_enabled()` gates every pass (invariant 17), but a caller that holds `meta_conductor_acf_reapply_enabled` false only around its own `update_field()` means "this write provokes nothing". Read only at the drain, the mark would outlive the filter and pass at `shutdown`. The target gate runs first, so the filter is always handed a real post ID.
    - *A pass's own echo is dropped by the lock, for both kinds.* `mark_dirty()` checks the term lock; the trigger also checks the format lock for the same post, since a format pass's field write is its echo. A write ACF makes to a DIFFERENT post (a bidirectional reverse field) holds no lock and marks that post. Before FW-42 a term pass's own ACF write cost a second full pass at `shutdown`, and the format pass hid its echo behind a scoped hold on the off switch that also hid the reverse write.

    One rule outlives the queue and now governs `drain_post()`: *a guarded entry point mutates the queue INSIDE its guard.* The guard returns without running its body when a drain is in progress, so a mutation outside it happens on a call that then does nothing — the entity is dropped from the queue and never passed, stale terms surviving with no signal.

    All of it is control flow with no runtime-observable signature until it is ALREADY wrong on a live site, so H13 (`tests/verify-term-dispatcher.php`) guards it by source inspection; it absorbed H8 (`verify-acf-write-queue.php`) when the queue went.

15. **Every END of a relationship that can drop a relationship needs its own capture
    shape.** Direction of the RULE and direction of the EDIT are independent, so
    a push rule edited at the dependent end is a different code path from a push
    rule edited at the holder end — and from either end of a pull rule. Enumerate
    the matrix; do not assume the rule's direction tells you where the edit lands.
    This is recorded because it was the second omission of the same class: B8
    added the pull-rule source-end case, #43 the push-rule dependent-end case.
    Related: a sever queue must be keyed by something that will actually reach
    the code that acts on it. Before #63 that meant the post whose save DRAINS
    the entry, because nothing else would ever look; keying by the post that
    caused the sever put it under a post that is never saved in that request, so
    it silently never drained. With a dirty-entity queue the natural key is the
    post to RECOMPUTE — the applier asks with exactly that — and the entities
    reach a pass through `drain_captures()` rather than through somebody else's
    save (see `TermsFromRelatedPostHandler`).

16. **Anything that writes ACF fields in bulk must stand the ACF write trigger down.** The trigger cannot tell a user edit from a bulk rewrite; both are `update_field()`. So a bulk writer that does not want one full rule recompute per post has to say so, via `meta_conductor_acf_reapply_enabled`, scoped to the call rather than the request. Two known cases: WordPress imports (automatic, via `WP_IMPORTING`) and the fixture seeder — which learned it the hard way, its "empty the rules → write content → restore the rules" model silently broken by a drain that runs AFTER the restore. The plugin's own bulk apply is exempt: it does not write through ACF.

17. **A converted handler owns no hooks, and the dispatcher is the only caller of `apply_to_post`.** This INVERTS the rule every hook-driven handler was written to (#60). `Core\TermDispatcher` owns the trigger union for the `term_rules` kind; handlers of the types it has taken over are pure appliers on the `apply_to_post(int, array): bool` seam. The conversion finished with #64, so every rule type is a pure applier: a pass runs each row its descriptor's `kind()` says it owns, and the only hooks a handler may register are its descriptor's `capture_hooks()` — `tests/verify-term-dispatcher.php` (H13) fails on any other registration (FW-39). A future hook-driven type would restore a descriptor field, not a dispatcher list. Four things make it correct:

    - *Triggers mark, they never execute.* One editor save fires `save_post`, `acf/save_post` and one `set_object_terms` per taxonomy touched. Executing per trigger is six passes, five of them over half-written state. Each trigger instead marks the entity dirty, and the queue drains once per request at `shutdown`; a bare `update_field()` reaches the same queue through the `acf/update_value` trigger (invariant 14). The observable cost is that the apply is no longer synchronous with the term write: a caller reading terms back in the same request sees pre-pass state unless it drains explicitly (`drain_post()`; what the AC inline-edit bridge uses so its response is not stale). There is a second drain on `wp_after_insert_post` for the same reason at editor scale — `shutdown` lands after the response, so without it a block-editor save would render the author's raw selection until reload. One pass per *save*, therefore, rather than always one per request: a block-editor save that writes ACF fields on `rest_after_insert_*` marks the post again and gets a second pass, which recomputes to the same state.
    - *The off switch sits on the pass, not on the triggers.* Same argument as
      #14's: `drain_post()` and bulk apply reach a pass directly, so gating the
      triggers would leave them running. `pass_enabled()` honours
      `meta_conductor_acf_reapply_enabled` first — every existing user of that
      filter means "do not recompute rules for this post", the fixture seeder's
      empty-rules-then-restore window included, which the drain would otherwise
      reopen — then `meta_conductor_term_pass_enabled` as the finer control.
    - *A pass runs the WHOLE list, not the rules whose trigger fired.* A rule
      consuming an earlier rule's write has no trigger for it — that write is
      exactly what the lock suppresses — so trigger-filtering would skip the
      consumer in precisely the case authored order exists to settle. Every
      enabled rule of the kind runs, in authored order, recomputing from live
      state. Idempotence is therefore the applier's contract: an override must
      be the handler's WHOLE apply, and must do nothing when nothing changed.
    - *The lock is pass-scoped and keyed (entity, effect kind).* Not
      request-scoped, which silences the author's own chain after its first
      write; not per-taxonomy, which lets a cross-taxonomy write start a nested
      pass and reintroduces cascade as a second composition mechanism competing
      with order. A converted handler carries **no** `private $processing`
      boolean — a second guard is not defence in depth, it is the defect class
      #35 was.
    - *The queue sits ABOVE the lock.* `mark_dirty()` consults the lock, so a
      rule's write to the entity under pass is the pass's own echo and is
      dropped, while a write to a DIFFERENT entity enqueues and gets its own
      pass in the same drain. That is how cross-entity effects still happen
      without nesting, and why a genuine cycle terminates on the first entity's
      held lock.

    A converted handler may keep an allow-listed **capture** hook — one that only snapshots pre-write state into a request-scoped queue, because the state it reads does not survive the write (#12). Capture is not execution; the captured value is consumed by the applier during a pass. The allow-list is each descriptor's `capture_hooks()`; `terms_from_related_post` declares the union of its two relationships' hooks: the term-removal capture of the `parent` relationship (#62, see the cross-entity bullet below) and the two ACF update filters plus post deletion of the `acf` relationship (#63). H13 checks both halves — that the hook is registered, and that its callback writes nothing.

    **A provocation names entities; the pass decides their fate (#61).** Not every entry point is one of the dispatcher's own hooks — bulk apply and a cron sweep are ordinary callers. Both mark entities dirty and drain; neither applies a rule. The date window's old expiry sweep is the instructive one, because it first did the opposite: it removed its own rule's target term from each post it found, which is one rule executed alone, outside any pass, in handler-map order. A term written that way was invisible to every rule that should have consumed it until somebody re-saved the post. Selecting the posts is a sweep's job; what happens to them is the pass's, which is what makes "the same pass however provoked" (CONTEXT.md → **Pass**) true of cron as well as of a save. A converted handler's non-apply hook therefore lives at its registration site — `TaxonomyManager` — not in the handler, so "a converted handler registers nothing" stays a line H13 can hold. The temporal rule's sweep is `Core\TemporalSweep` (FW-3), one hook per tier, hourly and daily. It looks for edges (a boundary, or a boundary shifted by an action's offset) since the tier's last run. A rule with typed boundaries and a crossed edge names its whole gate set; a rule with a field boundary names the posts whose own edges crossed. For the latter, SQL narrows the candidates unless the other boundary is typed: it ranges `Ymd` and `Y-m-d` values (with or without a clock time) and keeps every other value, and the per-post edge check decides either way. A run passes at most a capped number of posts (filter `meta_conductor_temporal_sweep_cap`) within the bulk apply's time box, and leaves a cursor, so a follow-up run a minute later finishes the same window.

    **A delta is not available to an applier, so a rule that wanted one must be
    restated in terms of live state (#61).** `related`'s removal used to read
    `set_object_terms`' old/new term-taxonomy IDs and fire only when a trigger
    left in *that* write. A pass hands over rules, not deltas — deliberately,
    per the third bullet above — so the condition became "no trigger is present"
    rather than "a trigger just went". That is a real behaviour change on a live
    rule type, recorded as such in the changelog, and it is the shape every
    remaining conversion should expect to hit: the alternative, capturing the
    delta, buys exact parity at the cost of the rule no longer being a function
    of live state, which makes bulk and cron disagree with a save.

    **A cross-entity rule PULLS, and DECLARES its reach; it does not write the
    far entity (#62).** `apply_to_post` writes the entity it was handed and
    nothing else, so an entity written from inside another entity's pass is
    reconciled by ONE rule, out of authored order, with the rest of the list
    then running against it from whatever hooks fire. That is exactly #35:
    the rule that is now the `parent` relationship walked its descendants and
    wrote them, the child's
    `set_object_terms` woke hierarchical on its own hook, and the child gained
    an expansion level nobody had authored. The split that dissolves it:

    - The applier INVERTS to a pull. `apply_to_post(P, rule)` reconciles P by
      READING the entities the rule points at — for a `parent` row, P's parent.
      Every post that needs reconciling therefore arrives as the subject of its
      own full ordered pass.
    - The handler separately DECLARES its reach through `fan_out(int, array):
      array` on `UnifiedHandlerBase` (empty by default). The dispatcher marks
      what it returns dirty, once per rule per pass, whether or not the apply
      changed anything — the common case is a parent whose own terms a user
      edited, where the applier correctly reports no change to the parent and
      the children are precisely what must now be reconciled.
    - Declare NEIGHBOURS, not closures. Returning the immediate children puts
      the recursion in the queue, where the drain's one-pass-per-entity bound is
      the termination argument; returning the whole subtree would re-enqueue the
      same posts from every ancestor for the same result.

    This also kills the parent-rule-before-hierarchical instantiation-order
    dependency, which existed only because `TaxonomyManager` happened to
    construct the two handlers in that sequence. Both orders are now authorable
    and produce different, documented results (fixture matrix §62c/§62d).

    **The unit of execution is a rule ROW, and for a multi-row type that is a
    behavior change, not a refactor (#63).** The ACF rule type (now the `acf`
    relationship of `terms_from_related_post`) was the last conversion and the one
    where this bites: it ran *every* rule it owned from
    each of its own hooks, so however many rows it held it occupied ONE slot in
    the order and two of its rows straddling another type's rule was
    inexpressible — the failure mode of type-level ordering (see *Rejected* under this invariant).
    Splitting it per row is what makes the position of each row mean something,
    and it necessarily changes what two rows in one taxonomy do: they used to
    union into a single write and they now compose by order, so an *owning*
    row ordered last replaces what an earlier one wrote. One rule's
    own multiple sources still union — that is the rule resolving its
    jurisdiction, not two rules contending. A conversion that preserved the
    union would have had to keep the type as one slot, which is the thing being
    removed.

    The corollary is that a **captured sever must be recorded against the rule
    whose relationship was cut**, not against the taxonomy. That record is the one thing
    permitted to bypass the zero-source gate (invariant #2) — the one thing that
    lets a rule empty a post it resolves no source for — and while a single
    cross-rule write could afford a taxonomy key (it summed `source_count` over
    every rule before writing anything), a per-row applier cannot: a relationship cut
    under one row would license an unrelated row to empty-replace the taxonomy
    over what an earlier row had just legitimately written.

    **The gate is written once, and a FORMAT rule goes through it too (FW-5).** *Set a field from a related post* (`field_from_related_post`, authored in the `term_rules` list and run by the format pass) is a relationship-basis rule on the other pass, and it inherits all of the above rather than restating it. The zero-source gate is `Relationships\SourceGate::resolve()` in the relationship module (see *The relationship module*): both relationships of both rule types call it, so the rule "a source failing the row's `post_status` is absent, and a dependent with no eligible source is left alone unless this row captured a sever" has one encoding and one pin (H13). Aligning `terms_from_related_post`'s `acf` arm to it was the one behavior change (an Owning row whose sources are all unpublished now keeps its dependent's terms); see the CHANGELOG. Three consequences for the format rule:

    - *Its reach is declared by the row, not by a token.* `FormatDispatcher::fan_out()` also returns the dependents of every enabled `field_from_related_post` row, through the relationship the descriptor names (`RuleType::relationship()`), filtered to the row's written post types. It selects and never writes, as above; the receivers' own passes reach the next generation, and `drain()`'s per-entity bound ends a same-type bidirectional loop. The mechanics and the zero-cost condition are in invariant 18.
    - *Its sever rides the same capture channel.* The row's ACF relationship hands a removed receiver, or the dependents of a deleted source, to the queue through `drain_captures()`, keyed per ROW by `sever_key()`, and Owning clears only on a sever captured against its own row (`SourceGate::resolve(…, $orphaned)`). The key tells field rows apart from term rows by what they copy, so a sever on one row never licenses another to clear. The `parent` relationship gains no capture: a detach leaves the value (FW-71 is the option to clear).
    - *The applier does not call `should_process_post()` for the `acf` relationship* (`post_status` gates the SOURCE there), exactly as the term side's `acf` arm does; H13 pins it.

    **A capture can name an entity no fan-out can reach, and needs its own way into the queue (#63).** A fan-out is asked while passing over a post and names entities reachable *from* it. A sever capture exists precisely because the relationship that made the far entity reachable is what the write destroyed — or because the post holding it was deleted — so there is nothing left to declare from. The handler therefore hands those entities over through `UnifiedHandlerBase::drain_captures()`, which `TermDispatcher::drain()` asks once per drain, before the loop, of every handler whose descriptor `drains_captures()`. That flag is declared, not inferred from `capture_hooks()`: the `parent` relationship's capture is consumed by an applier the queue was going to run anyway, so having no override is correct there and a silent dead end for a sever. H13 holds the flag and the override in step. Asked rather than pushed: a capture callback that marked dirty itself would be reaching into the dispatcher, and "a capture records and applies nothing" would stop being a property H13 can read off the callback body. Consuming rather than repeating: a handler that returned the same IDs on every call would refill the queue faster than the drain empties it. The visible payoff is that a bare `update_field()` sever — no `save_post`, no `acf/save_post` — now reconciles, which was a documented dead end before (invariant #15's note, fixture matrix §4).

    **The one thing live state cannot answer is a removal, and that is what a
    capture hook is for.** A term the parent HELD and then lost is, on the
    child, indistinguishable from a term the child holds independently — no
    provenance is recorded anywhere — yet under `merge` the two must be treated
    differently. So a `parent` row captures the removal as it happens
    (`deleted_term_relationships`, the only hook that sees a
    `wp_remove_object_terms`) into a request-scoped map, and each child's
    applier subtracts what its parent lost. The capture is filtered to terms the
    parent does not currently hold NATIVELY, which subsumes the #45
    ACF-mirror-lag bounce *and* distinguishes a remove-then-re-add in the same
    request, which the pre-#62 blanket exclude list could not.

    **A second question live state cannot answer: which terms did the author just add?** *Term count limit* needs it to keep the editor's choice over an older term when a post exceeds the cap. `RestrictTermCountHandler` captures it on `set_object_terms` as `new − old` term IDs per object and taxonomy. It records only writes made OUTSIDE a pass (`TermDispatcher::any_pass_active()`), so a term another rule adds above the count rule is rule output, not the author's edit, and the authored rule order still decides. The memo is request-lifetime instance state, read by the applier and never consumed, so a second pass in the same request picks the same survivors. It is NOT provenance and does not reopen invariant 19: nothing is persisted. With no delta (bulk apply, a cron sweep, a save that touched no terms, a field-only ACF write) selection falls back to the deepest terms, then the lowest term ID. `Core\TermCountSurvivors::select()` is the pure function that owns that ordering.

    **Rejected** (the lock, trigger and queue bullets above carry their own reasons: a request-scoped lock, a per-taxonomy lock, trigger-filtered passes, and per-handler guards kept as defence in depth):

    - *Cascade between peers.* A rule-initiated write is invisible to peer rules on the SAME effect target and visible to rules on OTHER targets (a term write can still drive a format or field rule, but cannot re-trigger term rules). Letting peers react to each other makes the result depend on hook priority and class-instantiation order, neither of which an author can see.
    - *Per-handler hooks with priority derived from list position.* A handler has one priority but may own several rules at different positions, so any list where two rules of one type straddle a rule of another is inexpressible — the same failure as ordering by type.
    - *A fixed order of rule types.* Child-to-parent hierarchy *adds* ancestors and level restriction with `include_ancestors=false` *strips* them; expand→restrict and restrict→expand are both legitimate author intents and one order serves only one. Within a type, term-pairing rules A→B and B→C give different results by order.
    - *The lock keyed per taxonomy.* `related` rules are cross-taxonomy by construction, so a write to taxonomy B from a pass locked on A would start a nested pass. Termination would then depend on the taxonomy graph being acyclic, and a consumer-before-producer ordering mistake would be silently repaired instead of surfaced. The cross-taxonomy effect still happens, by sequence within the pass rather than by re-entry.

18. **Cross-KIND order is derived, and it holds because one drain runs both
    passes in sequence — not because of hook priorities (#64).**
    Within a kind the author orders the rules; between kinds the engine does,
    because the edges are producer→consumer rather than collisions. `title_slug`
    reads terms (`{term:TAX}`, `{terms:TAX}`) and writes none, so it is a sink:
    terms must settle first.

    Until #64 that order rested on two accidents — `TitleSlugFromPatternHandler` registered
    at `acf/save_post`/`save_post` priority **99**, above every term handler,
    and `TaxonomyManager` constructed it **last**. Coalescing the term pass onto
    a late drain (#60) would have inverted both, and the result is a title
    computed from the *previous* save's terms: entirely plausible output, no
    error, nothing to observe. Both accidents die here.

    - **`Core\FormatDispatcher` owns the `format_rules` kind, and owns no
      queue.** `TermDispatcher` keeps the triggers and the dirty set for both;
      each drain step is `run_entity()` — the term pass, then the format pass,
      for the same entity. Two queues would have to be kept in step with each
      other for the derived order to mean anything, which is the coupling one
      queue removes. H13 pins the sequence, both halves: that the format pass is
      reached from the drain at all, and that it is reached *after* the term
      pass.
    - **The format pass owns no trigger and no queue, but it DECLARES dependents (FW-62 03).** A `{parent:…}` token makes a child's title or field a function of another post, so `FormatDispatcher::fan_out()` returns a post's children and `run_entity()` marks them on the one queue after the format pass; each then gets its own full ordered pass, and a grandchild follows from the child's. It acts only when an enabled format rule has a `parent:` token (found through `TokenEngine::tokens()` over the row keys each descriptor names in `pattern_keys()`, memoized), so a site without one pays no child lookup, and the lookup is the parent relationship's `dependents_of()` filtered to the post types those rules cover. An enabled row that copies from a related post (`field_from_related_post`, FW-5 05) declares its dependents too, through its own relationship (`RuleType::relationship()`) and its written post types, with no token in play; a row that writes no post type, whose type is unavailable or whose relationship is null (a row that needs ACF while ACF is off) names nothing. It selects; it never writes or runs the child, which keeps the dispatcher the single writer. Called whether or not the parent's own row changed: the field a child reads may be exactly what was just edited. A child drained before its parent converges because the parent's pass fans back out to it (`drain()`'s per-entity bound is what ends the loop), so Apply to Existing Posts needs no ordering of its own. H13 pins the hook, its condition and that it calls no write primitive.
    - **The format applier seam is data-in/data-out**, not `apply_to_post`. A term rule's effect is a set of term relationships, so its applier writes and reports a boolean; a format rule's effect is the post ROW, and several rules can land on one row. So `apply_to_data(array, int, array): ?array` hands post data along the list and the *dispatcher* performs the single `wp_update_post()` at the end — one save, one row update, however many rules matched. It also carries field effects: see [Field effects ride the `$data` seam](#field-effects-ride-the-data-seam), which owns the mechanics of the one field write (FW-5): values are RAW (an array, an ID list or a whole repeater moves as one value, never string-cast), and a field the applier gave no ACF key takes the plain-meta branch through the same `Core\MetaWriter` primitive. Per-field claims are the applier's business, so a row that copies several fields (a group copy) returns one `fields[<name>]` slot per member and `null` only when it applies to none of them. `null` means "this rule does not apply here", which is distinct from returning the data unchanged, and the difference is what decides first-match-wins. The applier writes nothing at all, not even per-rule state: `FormatDispatcher::run_pass()` is `compute()` (runs the appliers, returns before/after, writes nothing — the format preview's entry point) then `write()`, which calls each answering rule's `commit_data()` (title/slug's idempotency meta) before the row update.
    - **The pre-write phase could not survive the conversion.** `title_slug` ran
      half of itself on `wp_insert_post_data` so the editor saw final values
      without a second update. That half runs *before* terms land, so a
      `{term:TAX}` pattern there reads the previous save's terms — the exact
      defect this invariant exists to remove. Every apply is post-write now, at
      the cost of one extra `wp_update_post()` per save that changes something,
      with the revision suppressed and the redirect's slug cache flushed (both
      moved onto the dispatcher with the write they compensate for).
    - **First match of a type wins, and the dispatcher enforces it.** A
      title/slug rule set is a lookup table keyed by post type, not a set of
      independently-scoped rules (#59), so once a rule of a type has claimed the
      entity the rest of that type's rules are skipped. Keeping that decision in
      the dispatcher is what lets the handler stay stateless; keying it per TYPE
      rather than per pass is what leaves a second format rule type free to
      compose with this one in list order.
    - **The handler's whole request-scoped apparatus goes with the hooks.** Five
      maps and four hooks became one method. `$is_updating_post` guarded
      re-entry from a write the handler no longer makes; `$handled_pre_write` /
      `$processed_in_request` separated two paths that are now one;
      `$pending_submitted_titles` captured a value that, post-write, is simply
      `post_title`. The idempotency meta is now written from the *resolved base*
      rather than the submitted title, which is what makes a re-pass over an
      unchanged post record the same pair back instead of compounding.
    - **Rejected: partitioning by page or kind so that order never matters.** The claim that effect kind partitions cleanly ("nothing in the term group reads a title, so title/slug is a terminal sink") is false in both directions. `title_slug` reads terms and meta; the Set a field from a pattern rule reads terms through the same token engine; `user_based` WRITES terms (a *deferring* claim for the preset, *owning* for the lock); a planned ACF post relationship rule (FW-1) would write `post_parent`, which the `parent` relationship reads, and planned status mirroring `post_status`, which several rules use as a filter gate. These are **producer→consumer** edges — asymmetric, derivable — as against invariant 19's **collision** edges, which are symmetric and need an author. Collisions need the same effect target, hence the same kind; producer→consumer edges cross kinds. That is why order is authored within a kind and derived between kinds, and why a page boundary carries no semantics.
    - **A type is RUN by its `pass()`, which is not always the list it is AUTHORED in (FW-5).** `TermDispatcher::owns()` and `FormatDispatcher::owns()` ask the descriptor's `pass()`; `kind()` is the list and nothing that executes a row reads it. `FormatDispatcher` runs its types from BOTH lists, the Auto-Set list's rows first, which is why the copy's value is visible to a pattern rule and why a copy cannot be authored after one. The Apply path chooses the dispatcher by the chosen row's TYPE (`owns()`), never by the list the choice names, so a copy chosen from the Auto-Set list is previewed, included and reported by the format pass. H13 pins all three. See [A list is not a pass](#a-list-is-not-a-pass).
    - **The kind graph must stay acyclic.** It is today. A rule that set terms *from* a title would close a cycle no ordering resolves; that must be a hard warning, not a silent pick.

19. **A collision is DETECTED and named, never resolved (#65).** Two rules contend
    when they write the same **effect target** on posts that can be the same
    posts. [`Admin\CollisionDetector`](../includes/admin/class-collision-detector.php)
    says so and does nothing else: advisory at authoring time, never consulted
    at runtime, never blocking a save. That is not a limitation — a collision
    means the combined result depends on **order**, which the author now
    controls, and picking a winner silently is the behaviour the ordered list
    exists to replace.

    - **The detector resolves each rule's effect target, not one field name.**
      The obvious predicate — shared `taxonomy` plus overlapping post types —
      reads four of the six term types and is *blind* to the other two:
      `terms_from_date_window` and `terms_from_trigger_term` have no `taxonomy` subfield at all
      (H11's expected-visible map is the proof) and name their targets as terms
      (`target_term_id`, or one per date-window action). So the target key is a taxonomy for the four that
      declare one, a **term** for the two term-pairing types, and the
      title/slug fields for the format kind. Keying the term-pairing types on
      the term rather than on the term's taxonomy is deliberate: two date rules
      in one taxonomy with different targets need not contend, and taxonomy
      keying would warn on every pair of them. An advisory that fires that
      often gets ignored, which is worse than none.
    - **The post types are the ones a rule WRITES.** Two rule types do not
      answer that with `post_types`: title & slug names one in a scalar
      `post_type` (and the Set a field from a pattern rule a `post_types` list of its own),
      and the ACF-reference rule has no `post_types` subfield (#58) and writes
      its *dependent* end — unconstrained under `holder_role=source`, exactly as
      `dependent_post_type()` reports it. Empty means every post type, so the
      test over-reports and never under-reports. That holds for a field copy and
      a Computed field row with no post type checked too: each covers every
      public post type but attachment, and writes only where its field is shown.
    - **Targets must be EQUAL, not nested.** A taxonomy-wide rule is not paired
      with a term rule whose term lives in that taxonomy, and the claim axis is
      not consulted at all. Both pairings are real, and both belong to the
      deferred reach/component detector, which adds the jurisdiction conjunct
      (CONTEXT.md → **Jurisdiction**): reaches intersect **and** jurisdictions
      overlap. Nothing here should be
      read as "shared reach alone implies contention". H14 asserts the
      non-pairing so the boundary is a decision on the record.
    - **Where a pair is precisely diagnosable, the warning names the
      contradiction.** A hierarchy rule that adds a lineage beside a level
      restriction that does not undertake to keep it (#51) reads *"adds ancestor
      terms … does not keep them"*, not "these two collide". Two rules over one
      term that each remove it (#69, the mutual annihilation that is the cost of
      retroactive ownership — see *Rejected: provenance* below) say so. Two format rules on one post
      type say the lower one never runs.
    - **Two temporal rules reading different date fields do not pair.** Each is gated to the posts holding its own keys, so a shared term is not contended; the conditions and the case accepted unreported are in CONTEXT.md → **Boundary-key disjointness**. This is the one gate the detector reads.
    - **Two surfaces, one detector.** `settings_saved` — and `settings_reset`,
      which wipes the very rules a stored finding names — recompute from storage
      and persist into the detector's own option, rendered as the notice leading
      the relevant tab on the next load. That is the passive half, for an author
      who never thinks to check. An `ActionField` button re-runs the same
      `detect()` over the **in-flight** form values and answers the open UI,
      persisting nothing: the rows it read were never saved, and writing them
      into the notice would make the passive surface describe a rule set that
      does not exist.
    - **A named contradiction is asymmetric, so its pair is ROLE-ordered.** The
      message puts the rule that *adds* a lineage first and the one that does
      not keep it second; ordering the pair by list position instead would make
      the notice say the restriction rule adds ancestors whenever it happens to
      be authored above. Each side still carries its own list index, which is
      what the position numbers and the "lower in the list acts last" sentence
      refer to. Two smaller asymmetries in the same area: `row_title` is stored
      *already* `esc_html()`-ed (the repeater's `title_template` renders raw),
      so the detector decodes it and escapes once at the end; and the hierarchy
      outcome comes from `TermsFromTermHierarchyHandler::behavior_key()` rather than a
      second reading of the legacy `hierarchy_direction`/`expansion_behavior`
      pair, which is the re-derived-switch drift invariant 17's cousins warn
      about.

    **The claim vocabulary and its law live in the glossary** (CONTEXT.md →
    **Claim**, **Jurisdiction**, **Reach**): four claims, and *owning requires a
    statically enumerable jurisdiction*. That law is why `merge` and `skip` never
    reconcile, why `replace` is blunt, and why a scalar target is always a
    collision. The detector does not consult the claim axis yet (see *Targets must
    be EQUAL* above).

    **Rejected:**

    - *Resolving at runtime* (a winner by priority, recency or specificity). Every
      rule in a collision is individually correct, so any winner is arbitrary, and
      a silent resolution hides a configuration error the author can fix.
    - *Provenance.* Record which rule wrote which term, and let peers read only
      author-set values. It is the one genuinely order-independent answer, and it
      was turned down: it makes per-rule-per-post tracking meta a plugin-wide
      primitive, with a write cost on every application, cleanup on rule deletion,
      and no retroactive correction of posts tagged before the rule existed. A
      rule instead owns exactly the terms its configuration names and recomputes
      from boundaries plus config on every pass. The accepted cost is that
      ownership is retroactive, so a manual tag matching a configured term is
      swept. The single exception, `TermsFromTermHierarchyHandler`'s `_bws_auto_terms`, is
      described under CONTEXT.md → **Jurisdiction**.
    - *Partitioning rules so ordering never matters*, inside the term group.
      Taxonomy fails as a key because term-pairing is cross-taxonomy by
      construction (`trigger_taxonomy` and `target_term_id` are independent). Post
      type fails because relationship-basis rules write OTHER entities.

    H14 (`tests/verify-collision-detector.php`) pins the predicate in both
    directions, opening with a partition check that every rule type storage
    knows resolves to a target scheme — a type added to storage and nowhere else
    fails there rather than being silently skipped. `sweep-65-collisions.php`
    runs it over the real fixture and through both real hooks.

20. **Read-time hooks are a descriptor fact, and they only read (FW-51).** A rule type can serve visitors, not just write posts: `title_slug` with `flat_urls` rewrites a hierarchical type's permalink (`post_type_link`), resolves its flat path (`request`) and refuses a redirect back to the nested form (`wp_redirect`). Those filters are declared by the descriptor's `runtime_hooks()` (`hook => [method, priority, args]`), registered by `TaxonomyManager::init_handlers()` next to the dispatchers, and implemented on the handler — which still registers nothing itself. They are deliberately not `capture_hooks()`, which is for pre-write snapshots a pass consumes. H13 group 16 fails on a write primitive in any callback, on a listed method the handler does not declare, and on a registry that is never attached. The `request` callback picks the post for a path's last segment (published first, then lowest ID, then any status) and 301s a nested path only when its ancestor chain equals the post's real one; a stale chain, a feed, or a draft's nested URL falls through to core untouched. The third read-time hook is a `wp_redirect` veto (`veto_nested_redirect`, priority 99): a same-host redirect from a flat URL to the same published post's own nested URL (`FlatSlug::is_own_nested_form()`) returns false, which core's `wp_redirect()` and redirect plugins read as not redirected. It exists because a rule recorded before the toggle (`/base/child/` → `/base/parent/child/`) fires at `init`, before `request` can resolve the now-live flat URL, and loops with the nested → flat 301. It names no plugin, so it needs none; browsers that cached the old 301 can still bounce until cleared. Turning `flat_urls` off needs no cleanup: the permalink is derived, so URLs revert to nested. `sweep-flat-urls.php` covers it. The write half is per-type uniqueness: a flat type's slug is a segment straight under the base, so `TitleSlugFromPatternHandler::make_unique_slug()` runs the ladder and then `Tokens\FlatSlug::number()` (lookup per TYPE, no `post_parent`) instead of `wp_unique_post_slug()`; a non-flat type still takes core's. `FlatSlug` refuses core's own bad hierarchical slugs (the rewrite's feed names, `embed`, `^(page)?\d+$`) plus `page` and `attachment`, and a reserved BASE skips the ladder (it is not a collision a parent or a date explains). Pinned by `tests/verify-flat-slug.php`, swept by `sweep-flat-slugs.php`.

## The relationship module

A relationship-basis rule needs two answers about the graph it follows: the **sources** of a dependent (who feeds it) and the **dependents** of a source (who it feeds, which is its declared reach). `Relationships\Relationship` answers both over post IDs, under one rule row, and `TermsFromRelatedPostHandler` and `FieldFromRelatedPostHandler` (FW-5) call it. The module never writes: the claim, the mirror read and write, the term write, the no-change short-circuit and the dispatcher entry points stay in the handler (invariants 2 and 17). The zero-source gate is the module's own, `Relationships\SourceGate::resolve()`: the eligible sources are the resolved ones that pass the row's `post_status`, zero eligible skips the row under every claim, and only a sever captured against this row overrides. Both relationships route through it and no handler reimplements it (H13).

The contract is `sources_of()`, `dependents_of()`, `is_eligible_source()`, `is_eligible_dependent()`, `written_post_types()` and `status_gates_source()`, each taking the row. The handler picks the implementation from the row's `relationship` value (`relationship_for()`); an unknown or absent value applies nothing and declares no fan-out, before WordPress is touched.

| Relationship | Graph | Status gate | Owns |
|---|---|---|---|
| `parent` | a post and its `post_parent` | the written post AND the parent are gated by the row's `post_status` | the memoized immediate-children query; no sever capture |
| `acf` | a post and the posts an ACF relationship or post-object field names | the source only; a gated-out source is absent (`SourceGate`), so a dependent whose sources are all gated out is skipped, never emptied | holder and direction (push or pull), the reverse-lookup tiers and their request-lifetime memos, the field-to-target-types memo, the sever capture with its drain channel and rule-keyed record |

Source order is part of the contract for a rule that takes ONE source (the field copy takes the first eligible source holding a value). `sources_of()` returns pull sources in the field's own order and push sources in the reverse field's order when the lookup resolves through a bidirectional or reverse field (tiers 1 and 2); tier 3 has no order of its own, so its query sorts by ascending post ID rather than leaving the winner to the database.

- **Entity-neutral in shape, post-only in fact.** Each implementation fixes the entity kind of each end, and both ends are posts for both. The contract has no kind method, no kind parameter and no term or user code, because the dispatcher can only run a pass on a post and an abstraction written before a second kind exists would be a guess. CONTEXT.md → *Relationship* names the kinds a later implementation would add.
- **Rule-row-aware descriptor methods.** `RuleType::written_post_types()` and `status_gates_source()` take the row and the merged descriptor delegates to the module, so `CollisionDetector` and the Apply dropdown read direction and written types from the descriptor and never re-derive holder and direction. `post_types` scopes the RECEIVING post for both relationships; a parent is gated only on being a valid source.
- **Removal differs by relationship, on purpose.** On `parent`, a term the parent lost this request is withdrawn from the dependent whatever the claim (the lost-terms capture on `deleted_term_relationships`). On `acf`, Contributing is add-only and Owning is how an author gets removal; a source cut from an `acf` row is the sever capture's job, and only Owning acts on it. Making the two agree is FW-66.
- **ACF taxonomy mirror fields on both.** A source's terms are its native terms plus any ACF taxonomy field attached to it for that taxonomy. The dependent's native terms and each attached field are written to the same claim end state, each against its own current value, because the two stores can legitimately differ. Fields are found by location rule, not by saved value (invariant 12), so an attached-but-empty field still receives its first write.
- **A second config gate dimension.** A subfield, or a shared note via `RuleType::shared_field_when()`, may declare a `when`; `ConfigHelpers::gate()` turns it into a clause beside the type gate, so the ACF-only controls show on `relationship = acf` without a hand-written type list. A `when` value of `ConfigHelpers::NOT_EMPTY` becomes an `is_not_empty` clause on that sibling instead (a control that only means something once a text field holds a value: the slug mode and the collision placement). A deliberate flip from `acf` to `parent`, a trigger radio flip, or clearing such a text field drops the dependent settings on save, the same trade changing `type` already makes (see *The ordered rule repeaters*). A descriptor's `group` (`result`, `limit`) moves a field within the row and never changes whether it shows: the term and format configs place the `limit` group under the shared limits heading, below the claim.
- **Rejected: a kind parameter on the contract now.** It would be written against one kind. **Rejected: folding the merge into `RuleTypeIdMigration`.** Sites had already run that migration with its flag set, so a new step under the flag would never run there, and a merge changes row shape where that migration only renames an id. `RelatedPostMergeMigration` has its own flag and runs directly after it; it is deleted one minor release after it ships.
- **Not on the module yet.** The hierarchy rule's term ancestry and the trigger-term rule's assignment traversal keep their own traversal (FW-65).

## Settings UI — WP Wireframe

The settings UI is a React app provided by `tdrayson/wp-wireframe`. Config classes live under [includes/admin/config/](../includes/admin/config/), each exposing a `section()` method; the top-level composer assembles **three tabs** from them:

| Tab | Sections |
|---|---|
| Auto-Set & Restrict | The collision advisory (#65), then **the ordered term-rule list** ([TermRulesConfig](../includes/admin/config/class-term-rules-config.php)) — all six term rule types (#57, #58) and the field copy, which is authored here and run by the format pass (FW-5) |
| Format & Transform | The collision advisory (#65), then **the ordered format-rule list** ([FormatRulesConfig](../includes/admin/config/class-format-rules-config.php)) — `title_slug` and the Computed field rule (#59, FW-4). Future: date / name / phone field transforms |
| General | Per-taxonomy claim overrides |

Boot path: [class-wireframe-bootstrap.php](../includes/admin/class-wireframe-bootstrap.php) calls `\Wireframe\App::boot()` on `init` priority 10 with the assembled config.

### The ordered rule repeaters

**One repeater per persisted rule list**, each bound to that list's key — `term_rules` (#57, #58) and `format_rules` (#59). No tab holds a per-type section any more. Each row carries a `type` select — storing the **registry id verbatim** (`terms_from_term_hierarchy`), so `get_enabled_rules()` filters on `get_rule_type()` with no mapping table — and every type-specific subfield is `conditions`-gated on it. Restrict stopped being a tab because a level-restriction rule writes terms like every other rule in the list; Personalize went because it described rule types that do not exist yet.

Two Wireframe constraints drive the shape, both still true of the vendored 1.1.0: there is **no cross-repeater ordering primitive** (so an ordered list spanning rule types must be one repeater), and there is **no flexible content** (so that repeater has one fixed subfield superset, gated per type). Sanitization and value resolution are per top-level field, conditions resolve against a flat scope that inside a repeater is the row alone, and each page has its own `option_key`.

**Rejected:**

- *Typed repeaters plus a separate ordering list* of stable rule IDs. Wireframe offers no reference field and no referential-integrity primitive, so the order list goes stale silently as rules are added: a new silent-corruption surface, not a safer one. It needs `_id` as a declared subfield anyway, because `RepeaterField::sanitize` discards any key it did not declare.
- *One repeater for every rule type.* A subfield superset of roughly fifty fields across unrelated types, every one gated by a condition, and a wrong condition is silent data loss (the hazard below). One repeater per kind keeps the superset small and the gates few.
- *The type-keyed arrays plus a parallel order index.* Needs a stable identity storage lacks — `id` is the per-type array index, re-derived on read, never persisted — for strictly more machinery and a weaker model.
- *A stable `_id` per row.* Declined: with one ordered list, order IS array position, and provenance is rejected (invariant 19), so nothing needs stable identity.
- *Splitting the settings page to shrink the save blast radius* — see [storage-model.md](storage-model.md). The boundary is the effect kind, not the page.

**The hazard, and why it earns a harness.** `RepeaterField::sanitize` rebuilds each row from *declared subfields only*, skipping any whose `conditions` evaluate false, and runs **before** the `wp-wireframe/save/payload` filter. So an undeclared key cannot be injected post-hoc, and a condition-hidden subfield is **dropped from storage entirely**. Three consequences:

- A wrong gate is silent **data loss**, not a rendering bug. Nothing errors; the value just stops persisting.
- Two subfields sharing an `id` let one overwrite the other, last-write-wins, invisibly. The one place two types legitimately declare the same control is the relationship block the two related-post types share: `ConfigHelpers::type_subfields()` merges IDENTICAL declarations into one subfield gated to both types, and leaves a non-identical pair as two entries so H11's unique-id check fails on it rather than the config guessing a winner.
- Changing a row's `type` **discards its type-specific values** — which is the correct behaviour and how the design works, but it is silent, so the `type` select's description says so.

Both rule tabs are LED by the collision advisory's section (#65, invariant 19) — one section builder serving both, with the persisted notice when there is one and the on-demand re-check button always. It is its own section rather than a field prepended to the rule section, so each `section()` stays "the ordered list and nothing else".

H11 (`tests/verify-term-rules-config.php`) and H12 (`tests/verify-format-rules-config.php`) run Wireframe's own `Conditions::evaluate()` over each config and assert the exact visible subfield set per rule type, plus id uniqueness, that shared subfields carry no gate, and that claim comes through `ConfigHelpers::claim_field()` rather than being re-authored inline. Every show/hide combination is additionally swept on the testbed (`sweep-58-roundtrip.php`, `sweep-59-roundtrip.php`) — the harness proves the config's shape, only a real save proves the round-trip.

**A one-type list still needs the harness, and the dangerous direction inverts.** On `term_rules` the classic bug is a gate that is too narrow. On `format_rules`, where there is one rule type, the bug is a gate that exists at all where it should not: it evaluates false for the only type there is and deletes the field outright. So H12 pins the shared frame's ungatedness first.

Row titles are a **save-time snapshot** (`row_title`, rendered by `title_template`), assembled by `snapshot_term_rule_labels()` / `snapshot_format_rule_labels()` dispatching on the row's `type`. The format list gained one in #59 despite `{name}` having been interpolable live: a substitution-only template cannot carry the disabled marker, the post-type scope, or a second rule type's schema, and adding the snapshot later would be the restructure #59 exists to avoid.

`WireframeBootstrap::repair_stored_rules()` runs on admin load, before `App::boot()`, and exists because **Wireframe reads the settings option raw** — it does not pass through the storage layer's read-time adapters, so anything a handler tolerates on read but the config does not declare gets rewritten by the first save (`RepeaterField::sanitize` rebuilds each row from declared subfields, filling defaults). That is invariant #1's hazard. What it does now is backfill a `row_title`, on **both** kind lists, for any rule that reached storage some other way. The term list's shape repairs that used to run beside it (`#16` `inheritance_behavior`, legacy related term ids, the ACF-reference key rename) were deleted with FW-39 once no stored row was in a legacy shape. Both kinds are repaired in ONE `update_option`, so two writes cannot leave the two lists belonging to different admin loads.

### A list is not a pass

`RuleType::kind()` names the persisted list a type is authored and stored in, and everything that handles a list AS a list keys on it: storage, the two repeater configs, the collision scan, the Apply picker and the row-title snapshot. `RuleType::pass()` names the executor, and everything that RUNS rows keys on it: `TermDispatcher::owns()`, `FormatDispatcher::owns()` and the Apply path. They are the same for every type but one. `field_from_related_post` is authored in the Auto-Set & Restrict list, beside *Set terms from a related post* (the author's grouping is mirroring a value in versus reformatting what the post already holds), but writes through the format pass's `$data` seam, so it is a `KIND_TERM` list row with a `KIND_FORMAT` pass.

What that costs, accepted deliberately (FW-5 placement):

- *Order across the two lists is fixed, not authored.* The format pass reads its rows from both lists, the Auto-Set list's first (`FormatDispatcher::pass_rows()`), so a copied value is there for a pattern rule to read. An author can no longer put a copy after a pattern rule, and a copy's position among the term rules means nothing: only its position among the other copies does. The type's notes under its controls (`field_copy_*_note`) say what each shared control means for a copy.
- *A copy and a Computed field rule on one field are not compared.* The collision scan is per list (invariant 19), so it reports copy-versus-copy and pattern-versus-pattern and never the pair. The copy always runs first, so the pattern rule has the last word. A cross-list scan is FW-34's reach work.
- *The shared controls carry the shared wording.* Post types, claim and post status are the Auto-Set list's own shared subfields, so the copy reads them rather than declaring a second `post_types` (an id declared twice drops its value on save). What differs for a field is a note gated to the type under the claim and the status control. The scope needs none: no post type checked is every public post type but attachment, as on the term rules, and an ACF target is written only where its group is shown.

The names are the debt: `KIND_TERM` / `term_rules` name a list that now holds a field type, and "kind" has meant list, pass and effect class by turns. They were left alone because the stored key is live data for other types; FW-72 tracks the rename.

### Why Wireframe

Replaces a ~2,000-line hand-rolled god-class settings file plus 1,700-line jQuery template-cloning admin.js. Wireframe gives us:

- React-based repeater fields with sortable/collapsible/duplicate
- Server-side validation via `magewirephp/validation` (Rakit syntax)
- REST endpoints for save/load
- `@wordpress/components` UI consistency

### Wireframe quirks worth knowing

The Wireframe facts themselves are kept, stamped by version, in the maintainers' shared WP Wireframe reference. What follows is only what they mean here.

- **No client-side field type extension API.** A type declared through the `wp-wireframe/field_types` filter sanitizes server-side but renders nothing in React. Use stock field types. We do not ship a Wireframe fork: since 1.1.0 the newest bundled copy on a site serves every plugin's classes, so a fork would either lose to a newer upstream copy or override everyone else's. The JS registry (Gap A) goes upstream; see [FW-23](future-work.md#fw-23--client-side-custom-field-types).
- **Dot-notation field IDs are skipped by the Sanitizer.** Use repeaters with subfields for save fields.
- **Another plugin can supply our Wireframe (1.1.0+).** Classes load from the newest copy registered at `plugins_loaded`, so a site with a newer bundled copy runs that copy's code under our pages. Nothing here touches a `Wireframe\` class before `plugins_loaded`. **The Composer autoloader must be required when `meta-conductor.php` loads, not inside `bws_meta_manager_init()`**: the registry picks the newest copy at `plugins_loaded` priority `PHP_INT_MIN` and never considers a copy registered after that, so loading it on `plugins_loaded` priority 10 let an older copy that registered in time serve our pages (measured on the testbed with an older-labeled copy in a mu-plugin).

Fixed upstream in 1.0.6 (no longer quirks): single-page `App::boot()` honors `menu_slug` (#5); subfield-level `conditions` evaluate client-side (#13); admin-screen body class anchors on the `_page_{menu_slug}` suffix instead of a substring (#6).

## Canonical shape adapter

Wireframe writes some fields differently than handlers expect (e.g. a `multiple+max=1` FormTokenField writes `[id]` where a handler wants `int`; an ACF field select writes `"post_type:field_name:field_key"` where a handler wants the three parts separately). The storage layer's `normalize_rule_shape()` coerces these on read.

The projection is a **guarantee**, not a convenience (FW-29): checkbox gates (`post_types`, `post_status`, `filter_taxonomies`) arrive as slug lists (empty = all; a legacy `{slug:bool}` map is decoded here), `target_term_id` as `int`, `trigger_term_id` and `filter_terms` as `int[]`. No consumer re-decodes or re-casts them, and runtime code never imports `Admin\Config` to do so. Admin code holding raw form values — the row-title snapshot, the on-demand collision check — runs them through `OptionRuleStorage::project_kind_rules()` first. The projection is read-only, so widening it needs no migration.

Storage is the adapter boundary between writers (current: Wireframe REST) and handlers — future writers (CLI, import) plug in at the same boundary. **Caveat:** a key-RENAMING migration here is read-time-only and the Wireframe admin reads the option RAW, so a renamed/removed key must ALSO be persisted (one-time rewrite) or the admin renders defaults and corrupts on resave. (`WireframeBootstrap::repair_stored_rules()` was that rewrite until FW-39 deleted the migrations; it now backfills row titles and, since FW-56, writes a scalar `taxonomy` back as a one-element list — see [A row names several taxonomies](#a-row-names-several-taxonomies-fw-56).)

### ACF field identity (#25)

An ACF field is identified by its **key**, never by its bare name. `acf_get_field($name)` resolves a name through a `get_posts()` lookup capped at one row, so two separately-created fields sharing a bare name — including two on the *same* post type, which is what real sites accumulate — resolve to whichever ACF returns first. Worse, the result is not even stable within a site: `acf_get_field()` caches what it resolves and aliases the name to that key for the rest of the request, so any post-scoped read or write of the field "repairs" the alias and a later bare-name lookup happens to be right. A bug that corrects itself depending on what else ran in the request is one that will be found in production, not in a test.

The identity therefore travels in the stored value, which is also the select's option key and so must stay one round-tripping string: `post_type:field_name:field_key`.

- **post_type** cannot be derived from the key — a field group may be located on several post types, which is why the options list emits one row per post-type/field pair.
- **field_name** stays because reading a VALUE (`get_field($name, $post_id)`) is post-scoped and was never ambiguous, and because it is what a lookup falls back to when a key no longer resolves (deleted field, a row imported from another site). That fallback is a safeguard, not a correctness requirement: both consumers already degrade permissively when a lookup finds nothing — empty target types mean "cannot narrow", an empty partner list means "fall to the tier-3 scan" — so a dead key costs the slow path and a bare-name row title, never a wrong write. It is verified in `acf_selector()` rather than assumed.
- **field_key** is what separates the twins.

Three lookups consume it — the bidirectional partner resolution, the target-post-type eligibility pre-filter, and the row-title label — all through `$key ?: $name`. A legacy two-part value parses to an empty key and resolves by name: pre-#25 behavior, never worse. The 0.9.x one-shot backfilled keys where the name resolved to exactly one field and **left an ambiguous name alone** rather than guessing at a field the author never chose; those rows keep working by name until re-picked, which the group-titled option labels make possible. The backfill itself was deleted after 0.9.x, the two-part parser was not.

The temporal rule's boundary fields are the exception to `$key ?: $name`: they have no two-part rows, and the field's type decides how its value reads, so a key that no longer resolves to a date field makes the rule do nothing rather than falling back to the name.

## Effect-kind rule lists

Rules are stored as **two ordered lists** — `term_rules` (the Auto-Set & Restrict list: six term types and the field copy) and `format_rules` (the Format & Transform list: title/slug and the Computed field rule) — each row carrying its own `type`, with order being array position. It is the shape the dispatcher iterates and, since **#66**, the only shape storage holds.

It arrived expand-first (#56): from #56 to #64 the two lists lived alongside the seven type-keyed arrays that predate them, so each rule type could move to the dispatcher one at a time. The contract ticket (#66) deleted the old shape once the last conversion landed. What that leaves:

| | Kind lists (2) |
|---|---|
| Written by | the ordered repeater (raw `update_option` via Wireframe) |
| Read by | `get_kind_rules()` — the dispatcher's pass, `get_enabled_rules()`, `get_rules()`, and the settings page |
| Authority | **rules and order both** |

`get_kind_rules()` serves the persisted list **verbatim**. Nothing regroups or re-sorts it, because order is the composition semantics a pass executes in (invariant 17) — a hierarchical rule sequenced after a level-restriction rule has to run after it. `get_rules($type)` is that read with a `['type' => $type]` filter; it is a VIEW, not a second path.

### The per-type `$rule_id`

`get_rule($type, $rule_id)` identifies a rule by its index **within its own type**, across a cross-type list. `id` deliberately did **not** re-base onto the kind-list position: it is the number `get_rule()` speaks, so a rule's `id` and the index it is addressed by stay the same number. It is still positional and re-derived on read, so nothing may persist state keyed on it — the title/slug status record that once did was deleted for exactly that reason.

The storage interface (`RuleStorage`) declares only what has callers — `get_kind_rules`, `get_stored_kind_rules`, `get_rules`, `get_rule`, `get_raw_settings`, `clear_cache` — and `StorageFactory` only `get_instance()`. The type-addressed CRUD (save / delete / toggle / duplicate / search / import / export) had no caller and is gone; rules are written by the ordered repeater. FW-17 grows the interface back if a second backend lands.

### A row names several taxonomies (FW-56)

A row of a type that reads the shared `taxonomy` field (`reads_shared_fields()` lists it: term count, terms from a related post, hierarchical, hierarchical level restriction) may hold a **list** of taxonomies. `project_kind_rules()` expands it on read into one scalar row per taxonomy, adjacent and in the list's order, so no handler, descriptor or the collision detector ever sees an array — the rule behaves exactly as if the row were repeated once per taxonomy (sweep `sweep-fw56-multi-taxonomy.php` pins that equivalence). The alternative, an array through every handler (`recompute_dependent`, `capture_removed_dependents`, `process_severed`, the label snapshots), cost far more for no gain.

What the expansion keeps and what it adds:

- Siblings share the stored row's `id`, so `get_rule()` finds a row by `id`, not by its place in the type's slice, and the rows after a list keep their ids. Nothing in the runtime keys on `id`, and `TermsFromRelatedPostHandler::sever_key()` is content-derived and includes `taxonomy`, so it stays distinct per taxonomy.
- Each sibling carries `stored_taxonomies`, the stored list. `RuleChoice::fingerprint()` puts `taxonomy` back from it, so every expansion fingerprints as the stored row it came from; `OptionRuleStorage::is_expansion_sibling()` lets `CollisionDetector` name a finding by the row's place in the repeater rather than its place in the expansion.
- Two reads exist. `get_kind_rules()` is expanded and what every runtime reader wants. `get_stored_kind_rules()` is one row per stored row with `taxonomy` the list, and is what *names* a stored row: the Apply page's choice (stored position, stored fingerprint, one dropdown entry per stored row, a run passing all of its expansions), and the row-title snapshot (`project_kind_rules($rows, false)`), which titles the row once, naming every taxonomy.
- Siblings of one row never collide with each other: they differ in `taxonomy`, so their `taxonomy|<slug>` target keys differ.

**The control is a multi-select, and it cannot read a scalar.** The client renders a stored string in a `multiple` select as an empty selection and posts it back untouched; `SelectField::sanitize()` turns a non-array into the default. Read alone, a live scalar row would lose its taxonomy on the first save of the tab. So `repair_term_rows()` writes the one-element list back on admin load (self-limiting, like the title backfill), and the read still accepts a string, so a CLI-written or fixture row works either way. `required` stays: Rakit rejects an empty list as it does an empty string.

### A pre-0.8.0 site

The migration off the seven type-keyed arrays shipped in 0.8.0–0.9.x and was deleted after (FW-39). Storage reads the kind lists only; an absent kind list reads as empty. A site that jumps straight from a pre-0.8.0 version therefore runs no rules, so `OptionRuleStorage::holds_pre_08_rows()` drives an admin error notice telling the author to pass through 0.9.x. It fires only on legacy **rows** with no kind list — empty legacy arrays (an old install with no rules) have nothing to lose and raise nothing. Fresh installs seed the two kind keys directly.

**`RuleTypes\Registry` is the enumeration** (FW-39). One descriptor per rule type (`includes/rule-types/`, class named after the storage key) states its `type()`, `kind()`, `label()` and `handler_class()`; the registry's explicit order is the type-select order and the fixture authoring order. Storage's `all_types()` / `migrated_types_for_kind()` / `get_kind_for_type()`, the configs' `type` options and `TaxonomyManager`'s handler map (keyed by the stored type string — there is no second, short handler key) are all views of it. H16 (`tests/verify-rule-type-registry.php`) pins the order and each descriptor's completeness.

**`has_subfields()`** says whether the repeater declares a type's subfields yet. A type flips it in the same change that gives it those subfields, never before: the repeater renders every row in the key it is bound to, and `RepeaterField::sanitize` drops any subfield the config does not declare — so a row the repeater has no subfields for would be gutted on the next save. Every rule type has subfields as of #59; the flag stays separate so the next type can be declared in the registry — and therefore read — a change before its subfields exist.

Invariants asserted by H10 (`tests/verify-kind-lists.php`):

- **The pre-0.8.0 guard** fires on legacy rows with no kind list, and on nothing else.
- **`id` is the per-type index**, not the kind-list position.
- **The registry is the enumeration.** `all_types()` and `get_kind_for_type()` read it, so there is no second list for them to drift out of step with — which is what lets `get_enabled_rules()` carry no fallback.

### Field effects ride the `$data` seam

**The format pass stays post-write only; a Set a field from a pattern rule (`field_from_pattern`) returns its value in the seam's data array and the dispatcher writes it.** The array gains two maps: `fields[<name>]`, the computed value keyed by the field's **name** (tokens name fields by name), and `field_keys[<name>]`, the ACF **field key** the rule stores and the value is written by. `FormatDispatcher::write()` persists the difference through `Core\MetaWriter::write()` (by the ACF key, `update_field($key, …)`) *before* the single row update, so the field's hidden reference row is maintained and neither `acf/save_post` nor `save_post` fires. Values are raw, never cast to string. A value strictly equal to the unformatted stored meta (`get_post_meta()`) is not written, and an all-empty result writes `''`. A field with no `field_keys` entry is plain meta: `MetaWriter` routes it through ACF when the name matches an ACF field and refuses a `_`-prefixed name (FW-46's bar). A **row rule** (a repeater subfield across every row) adds a third map, `rows[<repeater key>][<1-based row>][<subfield key>] = {name, meta, label, value}`, written through `update_sub_field([repeater key, row, subfield key], …)` under the same rules (slashed, unchanged cells skipped, the post's own echo dropped); each row's tokens come from `RowTokenSource` — `field()` is that row's direct scalar siblings only, `terms()`/`published()` are the post's. The handler registers nothing and writes nothing — H13 holds its `apply_to_data()` to no write primitive (`update_field` included) and `write_fields()` to a by-key write.

- **Slash the value.** `update_field()` unslashes on the way to `update_metadata()`, so an unslashed `a` stores as `ab`; `MetaWriter` slashes the value once, as the dispatcher does for the row update.
- **The write is not its own provocation.** The format pass holds its lock for the post while it writes, and the ACF write trigger drops a mark under that lock (invariant 14), so the pass's own `update_field()` queues no second pass. A write ACF makes to another post (a bidirectional reverse field) still marks that post.
- **`run_pass()` counts honestly:** a rule counts when it changed the title or slug, plus one per field written — not per rule that merely answered.

*Rejected alternative — a pre-write phase.* The format dispatcher was expected to split in two when field rules landed, with a `wp_insert_post_data` half beside the post-write one. It did not need to. A field write is post meta, which `wp_insert_post_data` never carries, and the post-write pass already sees the current pass's terms; a pre-write phase would reintroduce the stale-term read that #64 removed and gain nothing a meta write needs. If a future effect genuinely has to land before the row is written, it feeds this same seam rather than a second one.

## Token engine

[includes/tokens/](../includes/tokens/)

Patterns like `{meta:x} {term:tax} {pub_year}` are rendered in one place: `Tokens\TokenEngine::render()`. It splits the pattern into literal + token segments, resolves each token, removes an empty token together with the punctuation that only existed to join it, and trims what is left. The removal is the ordered rule set of the `{{join}}` tag's template mode in bws-gb-dynamic-tags-extensions, minus its `~…~` groups (this grammar has none): unit punctuation attached after the token, a bracket pair around it, and then by position — a middle token loses a floating separator to its right and a `,`/`:` flanking it on both sides collapses to one; a trailing token (nothing resolves after it) takes the whole literal run in front of it, so `Vol. {x}` leaves no orphan label; a leading token takes the run before it — followed by whitespace repair. Resolved values ride as placeholders until it is done, so a value's own punctuation is never mistaken for the pattern's. A pattern with no empty token is left exactly as written, and one whose tokens all resolve empty renders nothing. It knows nothing about titles or slugs. Three inputs decide everything else:

- **The source** (`TokenSourceInterface`) says where values come from, and only fetches: a field by key, a taxonomy's terms, the publish and modified dates, its own slug, and a related post's source. `PostTokenSource` reads the post; it takes the format seam's data array for the publish and modified dates and the parent ID, so a rule's tokens see what an earlier rule in the same pass computed. The engine owns every token name and all date parsing, so a new source answers those reads and nothing more. `RowTokenSource` is the second: it wraps a post source, answers `field()` from one repeater row's sibling subfields (no fallback to post meta, the rule's own target empty), delegates `terms()`/`published()`, and answers `modified()`, `slug()` and `related()` empty (a row has none of them; so both relation prefixes resolve empty in a subfield pattern, FW-69).
- **The policy** (`OutputPolicy`) says how values are shaped, as data rather than a context string: month name or number, term name or slug, the term joiner, a value sanitizer, the duplicate-guard comparison, and whether the final trim collapses dashes. Four exist: `title()` and `slug()` for post fields, and `text()` and `html()` for a stored field value (FW-4). `text()` keeps every value exactly as resolved; `html()` keeps the pattern's literals verbatim and HTML-escapes every token value — field values, term names and bound variables alike — so authored markup survives and the value is the only trust boundary. Both use title's month names, term names and comma joiner, apply no duplicate guard (a field composes from scratch), and share the separator cleanup, which is text-based rather than markup-aware. A new output is one more named constructor and no new branch in the engine.
- **The caller** binds variables (`{default_title}`, `{default_slug}`), which are never guarded and are returned as-is (escaped under `html()`), and decides whether a duplicate guard applies by passing a guard base or not.

**Relation prefixes (FW-62).** `{parent:<inner>}` and `{refs:<field>:<inner>}` read another post's value. The engine owns the grammar: it splits the prefix (for `refs`, the positional field name as the second segment), asks the source for the related post's source (`related($relation, $field)`), and renders `<inner>` against it with the same `value()` match every token uses, so any inner token the engine knows (`meta:`, `term:`, `terms:`, `date_*:`, `pub_*`, `mod_*`) works behind a prefix with no second implementation. The hop is one: inside a related source a relation prefix resolves empty. A bare `{slug}` is the related post's own `post_name` and resolves empty outside a prefix, which is what `{parent:slug}` was before it became the generic path. The source decides what "related" means and delegates to the relationship module (`Relationships\`): `parent` follows the seam's `post_parent` to the parent's stored row, and `refs` asks `AcfRelationship::sources_of()` for the field's posts (a deleted post is dropped), so a token and a term rule agree on what a relationship is. `refs` wraps them in `FirstOfTokenSource`, which answers each read from the first member that has a value; a non-scalar value (a list) counts as no value, so the read falls through to the next member. Reads are the related post's stored meta and terms, not the `$data` overlay of a pass in flight, and a related post that is not published is a held-back source: `related()` answers a `GatedTokenSource` (a null object that says nothing, so the six-method interface stays pinned by H17) and its tokens render empty. `refs` reads the first PUBLISHED member, and is held back only when members exist and none is published. `TokenEngine::all_gated()` is the one encoding of "nothing usable": a pattern with tokens, every one a held-back cross-post token, which a format applier skips (a title & slug rule per pattern, a field rule whole) and leaves the post's value alone. An empty or unset own token, a bound variable and a published source with no value stay usable, so what a pattern does when its own sources are empty is unchanged (FW-67). The parent side also has a dependents direction, `FormatDispatcher::fan_out()` (invariant 18); `refs` is pull-only (FW-68).

`tokens()` lists the tokens a pattern contains from the same parser, and `parse_date()` is the one date parser — both date tokens and slug date escalation go through it, so **site time** ([CONTEXT.md](../CONTEXT.md)) is enforced once. What `TitleSlugFromPatternHandler` keeps is what is genuinely title/slug: the default-title idempotency meta, slug mode, and uniqueness with date escalation. Recovering the author's words from a retitled post is string logic in `Tokens\TitleRecovery`, which takes the recorded titles and a renderer from the handler.

H17 (`tests/verify-token-engine.php`) tests the engine on host PHP over a fake source, replaying a golden table of title/slug outputs captured from the handler before the extraction (`tests/fixtures/token-engine-golden.json`).

## Apply to Existing Posts

[includes/core/class-existing-posts-applier.php](../includes/core/class-existing-posts-applier.php) · [includes/admin/class-apply-page.php](../includes/admin/class-apply-page.php)

The plugin's one bulk mechanism. A Wireframe subpage under the Meta Conductor menu picks a rule (or *All enabled rules*) and hands the choice to `ExistingPostsApplier`, which names every post in that rule's reach to the term dispatcher and drains it — the same full ordered pass a save runs, never a separate apply. A disabled choice is a one-time run for that batch only; large runs proceed in time-boxed batches behind Continue. It replaced the Data Conversion page, whose Copy / Map jobs return as rule types applied through it.

## Diagnostics page

[includes/admin/class-diagnostics.php](../includes/admin/class-diagnostics.php)

Subpage under Meta Conductor menu. Visible when `WP_DEBUG` is on, or via filter `bws_meta_conductor_show_diagnostics`. Dev-only Storage section dumps the raw option contents; future user-level sections (rule counts, handler status) will hang here without dev mode.

## Naming surface

The rename splits by layer: anything users, translators or the WP admin UI see drops `BWS`; anything stored in a global PHP / JS / DB namespace where another plugin could collide keeps it.

| Layer | Value |
|---|---|
| Plugin display name | `Meta Conductor` |
| Plugin folder / main file / text domain | `meta-conductor` / `meta-conductor.php` / `meta-conductor` |
| Plugin constants | `META_CONDUCTOR_*` (no `BWS_META_MANAGER_*` / `BWS_TAX_MANAGER_*` aliases — no external consumer) |
| PHP namespace | `BWS\MetaConductor\` |
| Option keys, nonce actions, hook/filter prefix | `bws_meta_conductor_*` |
| JS localized object | `bwsMetaConductor` |

The internal function names `bws_meta_manager_init` and `bws_taxonomy_manager_activate` / `_deactivate` still carry the old prefix (the uninstall routine is now `meta_conductor_uninstall()`, called from `uninstall.php`). They are not user-facing and nothing depends on them, so rename them when you are already touching that code.
