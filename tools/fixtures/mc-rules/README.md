# mc-rules blueprint

Fixture blueprint for meta-conductor behavioral testing on the local
wp-litespeed testbed. **Composes on** the GBDTE `core-structures` blueprint
(`composes_on` floor: manifest `version: 4`) — seed core-structures first, then this. The env checks the floor and `defines` collisions under `bin/seed.sh` and `bin/seed-all.sh`; a direct `wp eval-file seed.php` checks neither.

Requirements source: [`../handler-fixture-matrix.md`](../handler-fixture-matrix.md).

## Composition contract

- Never redefines core-structures `defines` keys (post_types `staff`,
  taxonomy `department`, `group_bwsfx_*` ACF groups, registered meta, users).
- MC-owned namespace: CPTs `mc_item` / `mc_section`, taxonomies `mc_topic` /
  `mc_flag`, ACF group `group_mc_fields`, option keys inside
  `bws_meta_conductor_settings` only.
- core-structures content serves as **negative controls** — see verify.php.
- **The seeded `field_from_related_post` row is DISABLED** (blueprint v17). An enabled copy would fire in every other sweep and write `mc_section` posts. It sits in the Auto-Set list (its `kind()`), where it shows as `[Disabled]` and gives the round-trip sweeps a persisted row; a sweep that wants a live copy authors its own through `mc_write_split_rules()`.
- **Isolation invariant: every seeded rule pins `post_types` to mc_* types.**
  Empty `post_types` on a parent-relationship rule resolves to ALL hierarchical public
  types (incl. `page`) and would rewrite GBDTE matrix pages. Never seed that.

## Files

| File | Role |
|---|---|
| `manifest.php` | Data contract — terms tree, posts, ACF values, rule baselines. Consumers pin `version`. |
| `lookup.php` | Shared fixture-post lookup. Read its header before touching any post query here — see the trap below. Two status sets: `mc_fixture_post_statuses()` (upsert, no trash) vs `mc_fixture_readable_statuses()` (reads of posts another blueprint owns, trash included). |
| `resolve.php` | Shared rule token resolver (`{TERM:}` / `{TODAY±N}`). Used by both seed.php and sweep-lib.php so seed-time and restore-time rules never diverge. |
| `sweep-lib.php` | Behavior-sweep helper library (isolate / read / assert / restore without a full re-seed). See Sweep discipline. |
| `repeat-check.php` | The repeat check `run-sweep.php` applies to every step: a second pass must change nothing. See Sweep discipline. |
| `schema.php` | CPT/taxonomy registration + ACF groups. Loaded by mu-plugin stub seed.php installs. |
| `seed.php` | Idempotent applier. Order matters: schema → terms → posts → post fields → **rules last** (rules fire on save hooks; posts must land before rules exist). |
| `verify.php` | Post-seed smoke + negative-control assertions. Not a behavior-sweep replacement, with one exception: **A7 is behavioral and MUTATES** — it drives a date-window rule through apply and expiry on save, and restores. Safe to re-run against a seeded site; requires `item-solo-a` at seed state. See matrix §6e-bis. |
| `sweep-related-post-terms-sever.php` | §4 sever + ACF-write sweep (#42/#43), still the regression suite for this handler after the #63 conversion. Stepped, one step per eval — the drain runs on `shutdown`, so a bare `update_field()` can only be asserted in a later request. Read its header before running: step `s7` fails by design, and `s9` drains explicitly because the pass is no longer synchronous with the delete. |
| `sweep-58-roundtrip.php` | #58 dynamic sweep: admin-load storage sequence, then every stored term-rule row through Wireframe's real `RepeaterField::sanitize` — asserts no value a live rule type reads is dropped by the unified repeater's gates. |
| `sweep-59-roundtrip.php` | #59 dynamic sweep, format kind: admin-load sequence, then every stored `format_rules` row through the real `RepeaterField::sanitize` — asserts the title/slug rule survives the move to the ordered repeater with its patterns and slug mode intact. |
| `sweep-60-dispatch.php` | #60 dispatcher behaviour sweep (Phase 4 Gate 2). Stepped: `order` proves swapping two rules' list positions changes the result, `provoke` proves a term write, a post save and bulk apply all land on the same state, `s1`+`s2` are a two-eval pair proving the `shutdown` drain runs the pass. **Run `restore` when done** — it drops the hand-authored `term_rules` list as well as rebuilding the rule arrays. Saves no post, so the §7 rename trap does not apply. |
| `sweep-fw3-temporal.php` | FW-3 temporal rule. Stepped: `phases` (a save before, during and after yields exactly that phase's term, a hand-added other phase term goes, a post outside the filter is untouched), `times` (timed boundaries on today's date), `lone` (one start date, alone and with a derived end), `offsets` (a near-boundary action displaces a phase term only inside its window), `mutual` (two actions superseding each other, and the notice), `fields` (an ACF date-picker boundary: each post tags by its own date, one without the field is untouched), `piecal` (the Pie Calendar preset on the three `item-piecal-*` subjects, whose meta the manifest seeds raw in both of the plugin's stored shapes, so the plugin need not be active: a timed and an all-day event tag by their dates, a post whose event flag is off or that has no Pie Calendar meta is untouched, and an all-day event ending today stays On now all day), `apply` (the Apply page's batch gives the same result), `cron-open` / `cron-close` / `cron-daily` / `cron-pending` (the type's own sweep picks up a window opening or closing with no save, and leaves a post outside the filter alone), `cron-acf` / `cron-piecal` (field boundaries, query path and scan path), `cron-cap` (a capped run resumes from its cursor). **Run `restore` when done.** |
| `sweep-61-appliers.php` | #61 behavior sweep: `time_based` + `related` as pure appliers. Stepped — `related` covers the native and ACF trigger paths plus both bidirectional removal cases (including the live-state one that is a deliberate behavior change), `ordered` proves a provoked pass is a FULL ORDERED PASS in which a later rule consumes a date-window rule's write, `ordered-swap` is its order control, `publish` proves a publish transition still provokes the date-window path with no explicit drain, and `ghost-setup` + `ghost` (#52 — two evals, since `register_taxonomy()` is request-scoped and the term row is not) prove a rule pointing at a term whose taxonomy is no longer registered is rejected by validation instead of validating clean off a truthy `WP_Error`. **Run `restore` when done** — it drops the hand-authored `term_rules` list, republishes `item-solo-a`, clears the ACF field it wrote and deletes the ghost term. |
| `sweep-62-propagation.php` | #62 behavior sweep: the `parent` relationship (once `propagation`) as a PULL applier + declared fan-out. Stepped — `claim` covers the three claims incl. the empty-parent case that must NOT strip a child's own terms, `pull` proves a parent's terms reach a multi-level chain (publish + draft) and that each level gets **exactly one** pass, counted off the `meta_conductor_term_pass_enabled` filter; `remove` (run it after `pull`) proves a `wp_remove_object_terms` on the grandparent still reaches both levels, which is the case the capture hook exists for; `order` + `order-swap` are the #35 pair — propagation above hierarchical yields one extra expansion level on the child, hierarchical above propagation yields none. **Run `restore` when done** — it drops the hand-authored `term_rules` list and clears the four `mc_section` chain posts. Saves no post, so the §7 rename trap does not apply. |
| `sweep-63-acf-reference.php` | #63 behavior sweep: the `acf` relationship (once `related_post_terms`) as a per-rule applier. Stepped — `order` / `order-swap` are the headline pair (two ACF-reference rows straddling a `related` rule produce different results by position, which was inexpressible while the type held one slot in the list), `sever-a`/`sever-b` prove a sever still withdraws AND that the rule after it runs against the withdrawn state, `bare-a`/`bare-b`/`bare-c` prove a BARE `update_field()` sever now reconciles (the pre-#63 KNOWN LIMIT), `pull` covers `holder_role=target` + the tier-3 reverse lookup reached only through `fan_out()`, and `cross-a`/`cross-b` prove a sever licenses ONLY the row whose link was cut to bypass its zero-source gate (with a taxonomy-keyed record an unrelated row empties the taxonomy over an earlier row's write). **Every sever step runs in its own eval** — the capture path's request-lifetime rule memo is filled with the empty set by the staging step's silenced writes. **Run `restore` when done** — it puts both holders' relationship fields back, resets holder terms and drops the authored list. |
| `sweep-fw61-mirror.php` | FW-61 06: ACF taxonomy mirror fields on an `acf` row. Stepped — `matrix` (Owning / Contributing / Deferring x source terms in the mirror only, natively only, in both; both dependent stores asserted), `first` (an attached-but-empty mirror gets its first write), `status` (the source status gate covers the mirror store), `sever-a`/`sever-b` (an Owning sever empties the mirror too; own evals). Mirror-only and native-only sources are built by hand because the fixture's `mc_topics` fields have Save Terms on. **Run `restore`, then `sweep-63-acf-reference restore`.** |
| `sweep-fw5-zero-source.php` | FW-5 02 behavior sweep: the shared zero-source gate on *Set terms from a related post*. One eval (`run`): an Owning `acf` row with two holders, in the three source states (both published, mixed, all drafts) — all drafts now keeps the subject's terms. |
| `sweep-fw5-field-from-parent.php` | FW-5 04-07 and 10 end-to-end: *Set a field from a related post* over the `parent` relationship, driven by real saves and the format drain. One eval (`run`, sections A-O): the three claims, the status gate, root and detached posts, array values and the Apply preview, composition with a later pattern rule, plain-meta source and target, the `_` refusal, ACF-named meta, group mode, collisions on the field target. Throwaway `mc_section` posts. |
| `sweep-fw5-parent-fan-out.php` | FW-5 05: a parent edit reaches children and grandchildren through an enabled copy row, with no `{parent:...}` pattern anywhere; the post-type filter; zero cost with no, a disabled or a no-type row. One eval (`run`). |
| `sweep-fw5-field-from-acf.php` | FW-5 08: the copy over the ACF relationship, pull and push. One eval (`run`): first-with-value wins in the field's order and reordering changes the winner, push order by the reverse field else lowest post ID, draft sources absent, a source edit reaching its receivers. |
| `sweep-fw5-field-from-acf-sever.php` | FW-5 09: removals and the ACF edges. Stepped (one step per eval, the handler memoizes its `acf` rows for the request) — `sever-replace` / `sever-merge` / `sever-skip` (a receiver dropped from a push relationship clears only under Owning), `delete` (the only source deleted), `other-row` (one row's sever does not license another), `cycle` (two same-type posts sourcing each other terminate). |
| `sweep-fw42-acf-trigger.php` | FW-42: the dispatcher's `acf/update_value` trigger. Step `trigger`: a bare `update_field()` gets one pass; a write under the term or the format pass lock for the same post gets none; `meta_conductor_acf_reapply_enabled` held only around a write still stops the pass; and ACF's native bidirectional reverse write (`section-bidi` emptied under the format lock) marks `item-bidi`. Passes are counted off `meta_conductor_term_pass_enabled` and none runs; `section-bidi`'s relationship is written back before it ends. Step `echo`: a real pass of an Owning `acf` row writes `item-solo-a`'s `mc_topics` mirror from inside the pass, and the next drain gives it no second pass; it changes data, so run `sweep-fw61-mirror.php restore` then `sweep-63-acf-reference.php restore` after it. |
| `sweep-fw5-acf-off.php` | FW-5 ACF off: a real pass with ACF skipped (`wp eval-file ... run --skip-plugins=advanced-custom-fields-pro,acf-extended,acf-quickedit-fields`). A stored `acf` row and a parent row naming an ACF field are idle with their settings kept, a parent row on plain meta still copies, and a save keeps every stored ACF value. One eval (`run`). |
| `sweep-64-format.php` | #64 behaviour sweep: `title_slug` as a FORMAT applier, run from the term dispatcher's drain. Stepped — `terms` is the headline (a `{term:mc_topic}` title token picks up an ancestor the hierarchy rule wrote in the SAME pass: `…Coastal`, where the pre-#64 ordering would have produced the equally plausible `…Harbor`), `provoke` proves an editor save, an ACF save and a bare term write all land on the same title, `bulk` proves bulk apply runs the format pass (armed with term state already settled — bulk is deliberately per-kind), `idempotent` proves a second pass changes nothing and that `_bws_raw_title` holds the BASE title rather than the applied one, `s1`+`s2` prove the `shutdown` drain runs the format pass. **⚠️ This sweep RENAMES posts** (§7 gotcha): the subject's ID is cached in the `mc64_subject_id` option, and `bulk` snapshots and repairs every other `mc_item`. **Run `restore` when done** — it renames the subject back from the manifest, clears the idempotency meta and drops both kind lists. |
| `sweep-computed-field.php` | FW-4 behavior sweep: the Computed field rule (post-level, then repeater-row targets). Stepped — `text` / `verbatim` / `html` are the write cases (field-key reference row intact; text mode stores `&`, quotes and backslashes as typed; html keeps pattern markup and escapes token values), `unchanged` proves a second pass writes nothing, `empty` proves every source empty clears the field to `''`, `disabled` and `other` prove a disabled rule and a post outside the rule's post type stay untouched, `save` proves an editor-shaped save computes the field, `s1`+`s2` prove a bare `update_field()` is picked up by the dispatcher's ACF write trigger and drained at shutdown. The `rows*` steps cover the row target on the roster repeater `mc_cf_roster`: `rows` (each row composed from its own siblings), `rows-unchanged`, `rows-shape` (add / reorder / remove rows; only changed cells written), `rows-tokens` (post-level term/date/title tokens in row context; nested group and post meta resolve empty), `rows-self-ref`, `rows-verbatim`, `rows-preview` (compute, Apply preview and run) and `rows-s1`+`rows-s2` (bare repeater write drained at shutdown). Authors its own single-rule list per step. **Run `restore` when done** — it re-installs the baselines, resets the subject and checks every fixture post's `post_name` (the §7 gotcha: the format pass reaches every entity a drain does). |
| `sweep-title-slug-repeats.php` | A title/slug rule keeps the author's own title and slug, each case asserted after one pass. Stepped, each step creates and deletes its own posts and users: `empty-slug` and `pending` (#108), `backslash` (#103), `users` (administrator and author saves in turn, #102), `retitle` and `unrecorded` (#109). |
| `sweep-65-collisions.php` | #65 behaviour sweep: the collision advisory, both surfaces. Stepped — `seeded` scans the REAL fixture rule set through `get_kind_rules()` and pins all eight findings by list position (including the fixture's two ready-made cases: the #51 hierarchy/level-restriction contradiction, NAMED, and the #69 date-window pair on `topic-archived`), `config` is the #39 configuration plus its two clears (disjoint post type, disjoint taxonomy) and the currency control (sliding a date window does NOT clear a warning; re-targeting does), `surfaces` fires the REAL `bws-meta-conductor/settings_saved` action and the REAL `…/action/settings/{kind}_collision_check/run` filter and proves the on-demand check persists nothing. **Writes no term and saves no post** — that is §65h, and it means the §7 rename trap does not apply. `restore` rebuilds the rule lists and deletes the findings option. |
| `sweep-59-behaviour.php` | #59 behaviour sweep: authors two title/slug rules on one post type through the FULL save path (sanitize → row-title snapshot → projection), proves reordering them swaps which one the handler applies, and resolves `{meta:}` / `{term:}` / `{terms:}` / `{pub_*}` against a real post. **Saves no post**, so it renames nothing and the §7 restore gotcha does not apply; restores the settings option in a `finally`. |
| `golden-token-engine.php` | FW-40 golden capture: title/slug token resolution recorded from the handler before the engine moved out of it. `capture` prints `tests/fixtures/token-engine-golden.json` to stdout (the plugin mount is read-only — redirect on the host); `check` recomputes on the testbed and diffs. Token inputs are injected through `get_post_metadata` / `get_the_terms` short-circuits, so every row replays through a fake source on host PHP (H17). **Saves no post, writes no option.** Regenerate only on purpose — a changed row is a behavior change. |
| `sweep-67-cross-order.php` | #67 behaviour sweep (Phase 4 Gate 3): `hierarchical` vs `level_restriction`, both list orders — the second instance of the #35/§62c-d shape, and the runtime proof for H14's static `ancestors_stripped` (#51) finding. Stepped — `order` (level_restriction then hierarchical: full ancestor lineage survives) / `order-swap` (hierarchical then level_restriction: ancestors stripped) / `restore`. Clears BOTH the native terms AND the `mc_topics` ACF mirror on `item-solo-a` before each step — a stale mirror value silently changed which term a prune kept, with no error. |
| `sweep-67-post-status.php` | #67 behaviour sweep (Phase 4 Gate 3, closing #23): the `post_status` gate actually skipping and then firing, not just existing in config. Stepped — `standard` (the `should_process_post()` shape, live-tested on `TermsFromTermHierarchyHandler`, code-confirmed identical on level_restriction/time_based/related) / `source-gate` (the `acf` relationship's exception on `TermsFromRelatedPostHandler` — gates the SOURCE post, not the dependent) / `restore`. `restore` ends in `mc_restore()`, which re-applies the manifest's relationship fields (repairing the `section-holder` field the source-gate step empties). |
| `sweep-term-count.php` | Term count limit behavior sweep (term-count-limit 02). Stepped — `flat` (mc_flag, three temp terms: cap 1, cap 2 and a cap above the set, per-level on and off identical), `tree-on` / `tree-off` (mc_topic: N per depth vs N in total, deepest then lowest ID), `stable` (a second pass changes nothing), `acf` (the `mc_topics` field pruned, kept in its own order, stored meta byte-identical on rerun), `scope` (another post type and `post_status` leave the post alone). Every case is a no-delta pass provoked by `drain_post()`. Clears BOTH term stores on `item-solo-a` (the ACF-mirror trap). **Run `restore` when done** — it deletes the temp terms, restores the baselines and checks every `mc_item` `post_name`. |
| `sweep-fw56-multi-taxonomy.php` | FW-56 behavior sweep: one row naming several taxonomies. Stepped — `equivalence` (over-cap terms staged in `mc_topic` and `mc_flag`, then the same pass authored as two scalar rows and as ONE row naming both: end states identical; the read gives one row per taxonomy; a legacy string still runs), `apply` (the real `ExistingPostsApplier`: the choice names the ONE stored row, the run reaches both taxonomies, a second run changes nothing, editing the list makes the choice stale), `restore` (temp terms, baselines, every `mc_item` `post_name`). Uses Term count limit, which needs no parent chain. Clears BOTH term stores on `item-solo-a`. |
| `sweep-slug-ladder.php` | FW-51 02 behavior sweep: the slug disambiguation ladder. One run, no steps — each case creates two throw-away `mc_item` posts with one title and asserts the second's `post_name` for a published date (anchorless, prefix), a meta date (anchored, skip-to-day, anchorless), a modified date, a parent (suffix, prefix), a term, a skipped empty rung and an exhausted ladder; deletes them, restores the rules and asserts every fixture post kept its manifest name. |
| `sweep-flat-slugs.php` | FW-51 05 behavior sweep: per-type slug uniqueness on `mc_flat`. One eval, no steps (creates and deletes its own `mcf-tmp-N` posts, restores rules, asserts every fixture `post_name`). Same name under two parents (numbering, parent rung, prefix, exhausted ladder, empty rung), reserved names (`page`/`feed`/`embed`/`attachment`/numbers, ladder skipped), near-misses, and the `flat_urls`-off control that keeps core's per-parent behavior. |
| `sweep-flat-notice.php` | FW-51 06 behavior sweep: the duplicate-name notice on the Format & Transform tab. One eval, no steps (creates and deletes its own `mc-flat-notice-dup` pair, restores rules). Not built off the settings screen, rendered for a flat type with a same-name pair (both listed with edit links and parents), cleared by a rename, absent with no flat row or no duplicates. |
| `sweep-flat-urls.php` | FW-51 04 behavior sweep: flat URLs on the hierarchical `mc_flat` type. Stepped — `run` (permalinks incl. off and non-hierarchical controls, REST / sitemap / attachment, the `request` resolver, the nested-to-flat 301 and what must NOT redirect, the draft/published twin pair it creates itself) / `restore` (deletes the twins, restores the rule baselines, checks every fixture `post_name`). Drives the filters directly and catches the 301 through `wp_redirect`; real HTTP is the curl recipe in matrix §8. |
| `sweep-apply-existing.php` | FW-16 04 behaviour sweep: `ExistingPostsApplier::run_batch()` over a rule's reach. Stepped — `enabled` (end state = re-save) / `disabled` (one-time run: storage untouched, a later save neither undoes nor re-applies) / `stale` (refused, nothing written) / `off` (pass switched off → error, nothing written) / `fanout` (propagation children outside the reach reconciled in the same batch, not reported) / `rpt` (draft dependent of a published source reached) / `revisions` (a format run leaves no revision; turns revision support on for `mc_item` for its request) / `restore` (lists `mc_item` slugs). Each step snapshots every mc_item / mc_section post and puts it back, and holds passes down for the rest of its request so the shutdown ACF flush cannot re-pass the put-back. |

## Seeding

Prereqs: core-structures already seeded (needs ACF Pro active; GB Pro not
required for MC), meta-conductor plugin active on the site.

Check the manifest statically first — no WP needed, catches dangling slugs and
isolation violations before anything touches a site:

```bash
php tests/verify-fixture-manifest.php     # H7
```

Then seed and smoke-test:

```bash
bin/wp.sh <site> eval-file <mc-repo-path>/tools/fixtures/mc-rules/seed.php
bin/wp.sh <site> eval-file <mc-repo-path>/tools/fixtures/mc-rules/verify.php
```

### Never look up a fixture post with `get_posts( name=..., 'any' )`

That shape returns **nothing** for a non-published post when run
unauthenticated, which is how WP-CLI runs. It made the seeder blind to the
existing `mc-draft-child` draft, so every run inserted another copy — four
accumulated before the failure surfaced.

It is not the status SQL. The query does match the drafts and the DB returns
them; `WP_Query` then discards them *after* the query in the single-post
permission re-check (`class-wp-query.php` ~3509–3525): `name` sets
`is_single`, which arms that block, and `post_status => 'any'` leaves
`$q_status` as the literal `['any']` so the "specifically requested" escape
hatch never matches a draft. Non-public status + logged-out ⇒ results wiped.
Verified by flipping only the auth state: `[]` at uid=0, four rows at uid=1.

Use `mc_fixture_find_post()` from `lookup.php`. It queries by `post_name__in`
(which never sets `is_single`) with explicit statuses, and returns the *oldest*
match so the seeder converges on the surviving post where duplicates exist.

`verify.php` asserts exactly one post per fixture slug, so any regression here
fails loudly instead of growing silently.

Pass the manifest key as the fourth argument for an MC-owned post. `seed.php` stamps every manifest post with the meta `_mc_fixture_slug` (the manifest key), and the lookup tries the stamp first, falling back to `post_name` only for a post seeded before the stamp. That is what lets the fixture's own `title_slug` rule rename `item-alpha` to `mc-item-alpha-2030` without `mc_pid()` missing it or the seed inserting a duplicate (FW-70). Posts another blueprint owns carry no stamp and stay looked up by name.

Those statuses exclude `trash` by design, which makes B3 fail on
core-structures' deliberately trashed `gate-trashed` fixture —
[#70](https://github.com/davidofchatham/meta-conductor/issues/70).

### Seed order is load-bearing

`seed.php` **empties the MC rule arrays before writing any content** and
restores the baselines last. Every upsert fires `save_post` /
`set_object_terms` / `acf/save_post`; with a prior seed's rules live, handlers
would rewrite terms mid-seed and the result wouldn't match the manifest. The
storage request-cache is cleared on both sides of that window (the handlers
hold a `StorageFactory` instance from plugin boot, so a raw `update_option`
alone leaves them serving stale rules).

### …and the ACF write trigger must stand down for it

As of 0.7.0 rules can also fire *after* a content write, not only during one: every `update_field()` marks its post for a pass, and the `shutdown` drain lands after the seeder has restored the rules (the ACF write queue did this until FW-42 folded it into the dispatcher's `acf/update_value` trigger). Seeding `item-alpha`'s `mc_event_date` would then trip the title_slug rule and rename the post out from under the next run's lookup, growing duplicates. `seed.php` therefore filters `meta_conductor_acf_reapply_enabled` to false for the whole seed. Any other script that writes ACF fields with rules deliberately disabled must do the same. (#42)

## Sweep discipline

MC tests mutate term state by design. Reseed is additive and does NOT reset
mutated terms. Cycle: **snapshot → seed → sweep → restore**. Never trust a
reseed to clean up after a behavior sweep.

The temporal rule also runs on cron; `sweep-fw3-temporal.php`'s `cron-*` steps show how to fire its sweep.

**Running the whole suite.** `run-all.sh` runs every sweep in order and prints only failures; naming sweeps limits it to those. Its header has the command. Add a new sweep or step to it.

**Running many steps fast.** Each `wp eval-file` pays about three seconds of WP-CLI bootstrap, which is most of a step. `run-sweep.php` boots once and forks a child per step, so every step is still its own request (own memos, queue and `shutdown` flush) and only the database is shared: `wp eval-file .../run-sweep.php sweep-term-count.php flat tree-on restore --allow-root`, with `-` as the step for a sweep file that takes none. Steps run in the order given, so list them in the order the sweep's header documents (the order of `case` labels in the file is not always that order). A step that fails or dies fails the run, and the run still goes on to the next step. On the full suite (167 steps) it took about 2.5 minutes against about 9.5 for one eval per step, with identical per-step results. The one-eval-per-step form stays the reference when a result looks wrong: the children inherit state that was built at bootstrap (the parent clears the object cache, but not anything a plugin holds in a static or singleton), so a sweep that depends on that state at boot could in principle differ.

### repeat-check.php — a second pass must change nothing

`run-sweep.php` turns this on for every step. Before each `mc_assert()` it repeats the passes made since the last one, in a fork whose database work is rolled back, and fails the step if a post changes or its row is saved again. So assert after ONE pass: a step that runs the pass twice itself hides a rule that settles on the wrong state. Two calls adjust it, each with a comment saying why: `mc_repeat_skip()` for a state a second pass may rightly change, and `mc_repeat_known( $regex, '#n' )` for a failure an open issue covers. A step whose known failure is gone fails until the call is removed. A sweep with its own assert function calls `mc_repeat_check( $label )` in it. Steps run by a plain `wp eval-file` are not checked.

### sweep-lib.php — helper library

`sweep-lib.php` collapses the per-eval boilerplate. Load it at the top of a
sweep eval:

```php
require_once '<mount>/tools/fixtures/mc-rules/sweep-lib.php';
mc_isolate( 'terms_from_term_hierarchy' );   // empty every OTHER rule type + clear cache
$solo = mc_pid( 'item-solo-a' );                    // fixture slug → live post ID (draft-safe)
mc_reset_subject( $solo );                           // clear terms + _bws_auto_terms
wp_set_object_terms( $solo, array( mc_tid( 'topic-harbor' ) ), 'mc_topic' );
mc_assert( '§1a', mc_terms( $solo ),                 // sorted, order-insensitive PASS/FAIL
    array( mc_tid('topic-region'), mc_tid('topic-east'), mc_tid('topic-coastal'), mc_tid('topic-harbor') ) );
mc_restore( array( $solo ) );                        // rebuild ALL rules from manifest + reset the subject
```

Helpers: `mc_isolate($keep)`, `mc_restore($reset_ids=[])`, `mc_reset_subject($id)`,
`mc_set_terms($id,$term_ids)` (native terms AND the `mc_topics` mirror; use it for any term a step gives a post),
`mc_pid($slug)`, `mc_tid($slug)`, `mc_terms($id,$tax)`, `mc_acf($id,$key)`,
`mc_assert($label,$got,$want)`.

**`mc_restore()` avoids a full re-seed** — it rewrites the rule arrays (token-resolved, shared with seed.php via `resolve.php`), re-applies the manifest's relationship fields (the same loop seed.php uses; a reference that does not resolve aborts before the rules are touched) and resets named subjects, skipping the post upserts + rewrite flush. Fall back to the full `seed.php` ONLY when a sweep deleted a post (§4c delete-holder). A renamed post (§7 title_slug) is found by its stamp, so `mc_restore()` and a re-seed both cope; re-seeding also writes the manifest `post_name` back. Only a post renamed BEFORE it was ever stamped needs its `post_name` restored by hand first. What sweep-lib does NOT change: isolation is still required (handlers hook at boot), and handler dedup is still per-request (one user-edit per eval).

## Term tree (mc_topic)

```
Region › East › Coastal › Harbor   (4 levels — hierarchical/level-restriction)
Region › East › Inland
Region › West
Status › Featured                  (related/time-based targets — separate root)
Status › Archived
```

`mc_flag` (flat): `Priority` — taxonomy-trigger fixture for terms_from_trigger_term.
