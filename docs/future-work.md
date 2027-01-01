# Future work tracker

**Not a roadmap.** Nothing here carries a committed timeline. This is the single *visible* index of non-bug work — a tracked, reviewable surface over detail homes that are mostly private. It duplicates no detail: open the linked home for the full design and rationale. One heading block per **`FW-N` id**.

- **Bugs do NOT go here** → [GitHub Issues](https://github.com/davidofchatham/meta-conductor/issues). Issues hold bugs and anything an outsider is waiting on; everything else — enhancements, refactors, open design questions, testing debt, repo hygiene — lives here. See [docs/agents/issue-tracker.md](agents/issue-tracker.md) for the split.
- **Detail lives in its home** — a private plan file, a [design-history](design-history/) document, or an [architecture.md](architecture.md) anchor. An item states only *that the work exists, what gates it, what it touches, where it stands, and where to read more*.
- **This file is the only one allowed to cite a `.scratch/` or `.claude/` path.** Elsewhere such a link resolves for one person and dangles silently for every other reader, so `scripts/check-private-citations.sh` hard-fails on it in CI and exempts this file alone. Cite a live plan by its `FW-N` row here; cite a plan by path only once it is finished and lifted into [design-history](design-history/).
- **Cross-refs use ids, never prose**, so a reworded item never orphans a reference. `FW-7` is an item here · `#7` is a GitHub issue · `<slug>/03` is a local ticket. A bare integer is ambiguous between all three. An id from another repo's tracker names that repo.
- **Ids are permanent.** A shipped or cut item's id retires to [Closed / retired](#closed--retired); it is never reused or reassigned.

New **rule type** entries should also state their **axes** — basis (relationship / intrinsic / ambient), effect target, jurisdiction, and claim. The axes are defined in [CONTEXT.md](../CONTEXT.md); [architecture.md](architecture.md) invariant 19 explains what they constrain. They are worth stating early because two of them predict real build cost before any code is written: an **ambient** basis whose value moves on its own needs a cron sweep, and a **scalar** effect target (a field, a title) can never compose — two rules sharing one always collide.

## Index

- [Item shape](#item-shape)
- [Progress, not status](#progress-not-status)
- [Trackers](#trackers)
  - [Rule types](#rule-types)
  - [Correctness, Consistency, Architecture](#correctness-consistency-architecture)
  - [Admin tools and diagnostics](#admin-tools-and-diagnostics)
  - [UX polish](#ux-polish)
  - [Infrastructure and testing](#infrastructure-and-testing)
- [Closed / retired](#closed--retired)
- [Maintenance](#maintenance)

## Item shape

Each item is a `#### FW-N — <title>` heading followed by a fixed set of labeled lines:

- A **description** paragraph (1-3 sentences): what the item IS. Stable, rarely re-edited — not current state, not history.
- **Detail home:** where the design and rationale live. Never duplicated here; open it for the full story. **This file is the one committed file allowed to name a private path** — concentrating those paths here is exactly what makes the rule enforceable everywhere else.
- **Progress:** where the work actually stands. Always present, even if just "Not started."
- **Open:** what is still undecided or unbuilt, when there is a real done/open split. Omitted when there is nothing beyond Progress worth stating.
- **Blocked by:** hard prerequisite, typed (below). **Interacts with:** soft coupling — reshapes, or is reshaped by — as `FW-N` ids, never a gate. Both on one line; `—` means none.

### Typed blockers

A blocker is written `<type>:<referent>`, because this field is agent-maintained and the type is what tells an agent whether it may act on the cell:

| Type | Means | Clears when |
|---|---|---|---|
| `row:FW-N` | Another item must land first | That item reaches Closed / retired — **an agent may clear it unasked** |
| `ship:X.Y.Z` | A version must ship first | That version is released — **an agent may clear it unasked** |
| `code:<condition>` | A stated fact about the code | The condition no longer holds — **an agent may clear it, but must say what it checked** |
| `decision:<what>` | A human choice | **Never auto-clears.** Never auto-start an item gated on one — an agent that resolves the decision in order to unblock itself has made the call the gate existed to reserve |

A blocker states a **code fact**, never a scheduling preference: "this cannot land until X", not "do this after X". A preference filed as a blocker gets silently rewritten by the next rescan, so a preference belongs in the description instead.

> **Agent pickup:** an item is startable when `Blocked by:` is `—` or every `row:` / `ship:` / `code:` gate it names is satisfied. **A `decision:` gate is human-resolved. Do not auto-start it**, and do not resolve the decision yourself to unblock it. `Interacts with:` never blocks. An item whose Progress says a build is live is already being worked; read its Detail home for real state before touching it.

## Progress, not status

A `Progress:` line is restricted to statements that **stay true forever once true**: "half shipped in 0.8.0", "8 tickets framed, all open", "Not started." A phase name or a percent-done figure is stale the moment work continues, whether or not anyone edits it, and a tracker nobody re-touches is worse than none. `Phase 2 of 3, ~60% done` is banned; `the gate itself was retired in 0.8.0` is fine.

There is deliberately **no "in flight" section**. Moving an item between sections is a step nobody remembers to take, and a stale-empty section reads as a claim ("nothing is in flight") that nobody checked. `Progress:` carries the same bit better, because it can name the branch or the unreleased CHANGELOG entry that owns the real build state. Lifecycle is two-valued: in a tracker section, or in Closed / retired.

---

## Trackers

### Rule types

New rule types, and new capabilities or behavior on an existing one.

#### FW-1 — ACF Post Relationship Manager

Set a post's `post_parent` from a populated ACF relationship or post-object field — or set the referenced posts' parent to this one, depending on direction. Distinct from the `acf` relationship of `terms_from_related_post`: same data source, different output (a real WP hierarchy edge instead of taxonomy terms).

Detail home: none yet. Source reference: `plugins-to-integrate/acf-post-relationship-manager/` (deleted; reference the prior commit).

Progress: Not started. Storage decided: Options.

Open: circular-reference prevention, and how multi-post-type configs behave.

Blocked by: —  •  Interacts with: FW-61 (closed)

#### FW-6 — Document classes from terms/fields

Let an editor declare the `body_class` branching that themes routinely hand-roll (`is-event`, `season-2026`, `status-cancelled`). The rule declares a source — taxonomy, term, or field value — and a class template; the handler hooks `body_class` and probably `post_class`, rendering through `Tokens\TokenEngine` under `OutputPolicy::slug()`.

Axes: basis **intrinsic** (reads the post's own terms/fields), effect target **body class** — **rendered, not stored**.

Detail home: none. Raised 2026-08-12 in the cross-rule composition session.

Progress: Not started. Partly settled by [architecture.md](architecture.md) invariant 18: *rendered* is a value on the **effect kind** axis ([CONTEXT.md](../CONTEXT.md) → *Effect kind*) and sits last in the derived cross-kind order — it reads terms and fields and is written by nothing, so it is a pure sink.

Open: **a rendered effect behaves differently from every rule type built so far.** It is computed per request and never persisted, so: (a) **no claim question** — nothing is stored, so nothing can strand or need reconciling; (b) **no sweep** — it recomputes on every render, so even an ambient basis needs no cron; (c) **no collision in the stored sense** — two rules emitting classes simply both emit, since the target is a list the theme concatenates. Given (c), it is genuinely open whether it needs an ordered list at all: with no collisions possible there is nothing for an author to sequence. Storage is Options; the list is TBD — its own list, or a `type` within `format_rules` even though it neither formats nor transforms stored data.

Blocked by: —  •  Interacts with: FW-13

#### FW-7 — Create a term per post, then apply it

A CPT whose posts each need a matching term so *other* content can be tagged against them — every `team` post gets a `team` term, and player posts are tagged with it via the team relationship. Today that is hand-maintained and drifts the moment a post is renamed or added. For each post passing the filter gate, ensure a term exists in the target taxonomy (name/slug derived from the post, likely rendered through `Tokens\TokenEngine`), then apply it to related posts over a configured relation.

Axes: basis **relation**, effect target **the taxonomy itself** (term existence) *plus* terms on entities.

Detail home: none. Raised 2026-08-12 in the cross-rule composition session.

Progress: Not started. Storage is Options. Worth scoping as **two rules composed** rather than one monolith — the "apply it via a relationship" half is already built: `terms_from_related_post` (FW-61) applies terms across a `parent` or `acf` relationship, and composition is exactly what the ordered rule list ([architecture.md](architecture.md) invariants 17 and 19) is meant to support.

Open: ⚠️ **a genuinely new effect shape.** Every rule type so far writes a *value on an entity*; this one mutates the **term vocabulary**, creating rows other rules then reference. Three questions with no precedent in the current model. **Lifecycle**: post deleted → delete the term, orphan it, or leave it? Post renamed → rename the term, or leave the slug stable because permalinks and queries depend on it? **Claim over a term's existence**: is "this term should exist" *owning* (so removing the rule deletes terms) or *contributing* (create-only, never destroy)? Contributing is almost certainly right — destroying terms destroys other posts' assignments — but it is a real decision, not a default. **Collision**: two provisioning rules targeting one taxonomy contend over term *existence*, which the current reach/effect-target predicate does not model.

Blocked by: `decision:claim semantics over term existence`  •  Interacts with: FW-5 (closed)

#### FW-8 — Set terms from the acting user: User-Based Term Setting / Restriction

Preset terms in a taxonomy when a targeted user (role or ID) starts a new post. Absorbs the preset half of the standalone plugin `bws-user-based-terms`; its lock half is [FW-54](#fw-54--set-terms-from-the-acting-user-lock-and-editor-surface) and its edit-access half is [FW-55](#fw-55--set-terms-from-the-acting-user-term-granted-edit-access). Label **Set terms from the acting user**; the id is left unassigned until it is built (2026-11-17), so none is committed to in docs. One type carries all three rows: the lock is a claim option on it (FW-54) and the edit-access grant is a subfield (FW-55), never a second type, because the name follows the axes and claim is not one of them.

Axes: basis **ambient** (the acting user, not the post), effect target **terms**, claim *deferring*. The rule's status gate is fixed to `auto-draft`, so it fires once, on the new-post screen, and never re-seeds.

Detail home: `.scratch/plans/ubt-merger.md` (reassessment, port scope, migration). Storage rationale: [storage-model.md](storage-model.md).

Progress: Not started. Storage settled: Options, a type within `term_rules`. Reassessed 2026-11-02 against UBT 1.0.3: the preset needs no editor JS, REST route or ACF load filter, because the dispatcher writes it at the auto-draft insert and every editor reads stored state. UBT's merge layer and `priority` are not ported; user-specific rows sit above role rows, so "override" is deferring plus list order. A pass with no matching user stands down and never removes. UBT retires when this ships, for sites with only unlocked rules; migration is manual re-entry, with a field-mapping table in the readme upgrade note.

Open: a testbed sweep must confirm, before build, that the dispatcher fires on an auto-draft and that categories are vacant at that stage. A direct REST or programmatic create has no auto-draft stage and gets no preset; a `wp_insert_post` capture is the upgrade path if that matters. The Apply page does nothing for this type.

Blocked by: —  •  Interacts with: FW-25, FW-54, FW-55, FW-63 (closed)

#### FW-9 — Status mirroring for ACF-reference rules

Set referenced posts' publication status from the owner — an unpublished owner making its events private, so editors can preview while the frontend hides them. Replaces the standalone script's term-withholding hack, and shares a `set_managed_status()` status-effect primitive with FW-76's "set post status" temporal action.

Detail home: `.scratch/plans/status-mirroring.md` (full scope + open questions).

Progress: Not started; has its own plan. Deferred from the 0.5.0 ACF-reference rework.

Blocked by: —  •  Interacts with: FW-3 (closed), FW-10, FW-76

#### FW-10 — ACF-reference enhancements (deferred from 0.5.0)

The refinements deliberately left out of the ACF-reference rework (now the `acf` relationship of `terms_from_related_post`). Each is independent; none is a bug.

Detail home: [design-history/acf-reference-rework.md](design-history/acf-reference-rework.md) — the design record for the rework these were cut from.

Progress: Not started. The rule type was converted to the term dispatcher in #63 (0.8.0), which changed its removal semantics; re-read the design history against that before scoping any of these.

Open:

- **Tier filter** — sync only a particular hierarchy level of a taxonomy (e.g. only 2nd-level terms). Same predicate as FW-12's shared term-subset filter; build it there once, as that row's second consumer, rather than as an `acf`-only field.
- **Manual-survives mode** — let hand-added, non-source-derivable terms persist under Keep-in-sync; today the synced taxonomy is wholly rule-owned. **Blocked on a rejected primitive**: this needs provenance (rule-domain-vs-manual tracking), which is rejected plugin-wide ([architecture.md](architecture.md) invariant 19, *Rejected: provenance*). Wanting it reopens that decision plugin-wide rather than being a local feature. Cheaper alternative inside the current model: expose the rule's **claim** as *contributing* instead of *owning*, which never removes anything — manual terms survive because nothing reconciles, at the cost of losing source-authoritative cleanup.
- **True cross-taxonomy copy** — map terms by slug/name so source and target taxonomies can differ; the current copy is by ID, single taxonomy only.
- **Multi-level chain propagation** — a post that is BOTH a dependent (of A) and a source (for C) used not to propagate to C in the same save, and the planned fix was a depth-bounded re-dispatch inside the handler. **Probably dissolved by #63**: the handler's `fan_out()` marks each dependent dirty, each dependent gets its own full ordered pass, and a dependent that is a source under another row fans out in turn; the drain's one-pass-per-entity bound terminates it. Confirm with a 3-level sweep, then drop this bullet.
- **Single-owner optimization** — skip the multi-source rule-union when a dependent provably has one owner (ACF `max=1` / native bidi). Negligible gain when a reverse field is configured; only matters for the meta_query fallback with large fan-out.
- **Multiple taxonomies per rule** — moved to FW-56. The case for scoping it with FW-11 did not hold: `find_holders_referencing` memoizes per request without the taxonomy in its key, so rules duplicated per taxonomy already share one tier-3 scan.

Blocked by: `decision:reopen provenance` — manual-survives only; the rest are unblocked  •  Interacts with: FW-9, FW-11, FW-12, FW-19, FW-56 (closed)

#### FW-12 — Shared term-subset filter (first consumer: restricting rules)

A term-subset predicate over one taxonomy — "levels N–M only", or "only under branch X" — shared as one descriptor-defined subfield group (`level_min`, `level_max`, `under_term`, read via `readers('<id>')`, don't #3) that rule types opt into. Two ways a type reads it: as a narrower **jurisdiction** (restricting rules), or as an **effect filter** on what a rule copies (FW-10's tier filter). Name it *term filter* or *subtree*, not *scope*: CONTEXT.md bans *scope* as ambiguous.

First consumer: a rule whose **claim** is *restricting* (level-restriction and Term count limit) declares no narrower jurisdiction, so it governs its entire taxonomy and necessarily collides with any rule touching that taxonomy on overlapping post types. The archetype: term-hierarchy `child_to_parent` *adds* ancestors while level-restriction `include_ancestors=false` *strips* them — an unresolvable contradiction that can only be warned about. With the filter, such pairs become genuinely **disjoint** instead of merely warned: the collision dissolves rather than being reported. Term count limit shares the gap: "cap level 3 only" is inexpressible today, and a count rule still collides with every other rule on its taxonomy.

Second consumer: FW-10's tier filter (sync only a hierarchy level of a taxonomy). Same predicate, applied to the source or target term set instead of a jurisdiction.

Open:

- **CONTEXT.md amendment** — the *Jurisdiction* entry says narrowing is "a rule-type feature, not a general claim modifier". A shared group changes that to "a shared, opt-in subfield group a rule type may adopt"; amend the entry (and keep its reasoning) when this ships.
- **Collision detector** — `CollisionDetector` pairs on equal target only. Disjoint filters need a third comparison (levels disjoint, or branches disjoint) before the collision actually dissolves; without it the filter narrows behavior but the warning still fires.
- **Opt-in per type** — each adopting type is its own schema change, so the live-rule-type rule applies per type, not once.

Detail home: none; this row carries it. Vocabulary: [CONTEXT.md](../CONTEXT.md) → *Claim*, *Jurisdiction*.

Progress: Not started.

Blocked by: `decision:is level_restriction live on a real site` — the first consumer needs config + storage + UI on a **shipped** rule type, so the live-rule-type schema rule applies before any schema change  •  Interacts with: FW-10, FW-25, FW-34

#### FW-13 — Scoping which provocations a format rule answers

#64 put `format_rules` on the term dispatcher's queue, so the format pass now runs for **every entity the drain reaches** — a propagation fan-out's children, a captured sever's dependent, anything a bare ACF write marked — not only for posts that were saved. That is the correct reading of a rule that consumes terms, and it fixed real staleness: before #64 a post whose terms were rewritten by *another* post's rule kept its old `{term:...}` title until somebody re-saved it. It also carries a cost the ticket accepted deliberately rather than solved.

Detail home: none yet. Context: [architecture.md](architecture.md) invariant 18, fixture matrix §7 restore gotcha.

Progress: Not started. Documented as accepted behavior in [CHANGELOG.md](../CHANGELOG.md) under the live-rule-type policy.

Open: a format rule has no way to say *which* provocations it answers — everything or nothing. The honest shape is **not** a per-rule "only on save" toggle: that recreates exactly the provocation-dependent behavior the dispatcher exists to remove ([CONTEXT.md](../CONTEXT.md) → **Pass**). More promising is making the **effect** conditional rather than the pass. A rule already recomputes from live state on every pass; what it could gain is a declared *stability* — "compute the slug once, then leave it" (`slug_locked_after_publish`) — which is a property of the rule's meaning rather than of how it was provoked, and composes with any provocation set. Title and slug want different answers: a title is cheap to change, a published slug is not. What a slug change costs once it happens is FW-36.

Blocked by: —  •  Interacts with: FW-4 (closed), FW-6, FW-36

**Why this is not a bug.** The behavior is documented, and the alternative — gating the format pass to save-shaped provocations — reintroduces the staleness #64 removed. This is a feature the model now has room for, not a regression to undo.

#### FW-19 — Grouped / nested relationship fields for the ACF relationship

The `acf` relationship of `terms_from_related_post` is verified only for **top-level** ACF relationship/post-object fields. The field picker (`ConfigHelpers::acf_relationship_field_options()`) enumerates top-level fields only — `acf_get_fields($group_key)` does not recurse into Group / Repeater / Flexible-Content subfields — so a nested relationship field never appears as a choice.

**Taxonomy fields inside a Group** are the same gap in the term rules, which skip them ([#104](https://github.com/davidofchatham/meta-conductor/issues/104)). Support means building the qualified name (`details_topics`) for reads and writing through the parent Group, including a Group inside a Group.

Detail home: [architecture.md](architecture.md) handler-invariant #6 documents the trap. Upstream context: #37.

Progress: Not started; a known capability gap, not a live bug. No current rule uses a nested field, so nothing is broken today, and the UI warns that only top-level fields are supported. Taken on demand, when a real site needs a grouped relationship field.

Open: **failure modes if a nested field is forced in via config.** ACF's `acf/update_value` `$field['name']` and Admin Columns v7's `get_meta_key()` both return the **bare** subfield name with the group prefix stripped, so the capture filter's `acf_field_name === $field_name` match and the planned AC-v7 reapply fallback silently miss. Additionally a **Repeater/Flex**-nested field breaks `read_relationship` entirely — `get_field('sub', $post_id)` has no row context. Group-nested `get_field('group_sub')` (qualified) does resolve, so the read is fine for Groups; only the name-matching is wrong. Sketch: (1) recurse Group subfields in the options builder, using the qualified name; (2) match by ACF **field key** (`field_xxxx`) instead of raw name everywhere `acf_field_name` is compared, or reconcile bare↔qualified — rows have stored `acf_field_key` since #25, but the capture filter still compares names; (3) Repeater/Flex support needs row-context resolution — larger, likely out of scope. Drop the top-level-only UI warning once (1)+(2) land for Groups.

Blocked by: —  •  Interacts with: FW-10

#### FW-25 — Authorable claim on every rule type

Only `terms_from_related_post` lets the author choose a claim, on both its relationships. `terms_from_date_window` is hardcoded **owning** (it removes its target term when the trigger stops holding), `terms_from_term_hierarchy` is contributing, `restrict_terms_by_level` restricting and `title_slug_from_pattern` owning. `terms_from_trigger_term` already has an author-set owning/contributing choice, its `bidirectional` toggle, which is FW-75. This item is about letting the author *change* it.

Axes: no change to basis or effect target — this is the **claim** axis becoming author-set where it is currently hardcoded.

Detail home: [CONTEXT.md](../CONTEXT.md) → *Jurisdiction* for the law it must obey. The concrete, no-behavior-change half — *stating* each type's claim in its config — is FW-28.

Progress: Not started. `ConfigHelpers::claim_field()` already exists and is id-agnostic, so adding the control is cheap. The ordered rule list shipped in 0.8.0, so the configs are already one repeater with `conditions`-gated subfields — the claim field would be gated on rule `type`, and the "building it twice" concern that deferred this is now resolved.

Open: ⚠️ **constrained by the jurisdiction law** (CONTEXT.md → *Jurisdiction*) — *owning requires a statically enumerable jurisdiction*. `terms_from_date_window` and `terms_from_trigger_term` qualify (configured target terms), so owning↔contributing is a genuine choice for them; the trigger-term half is FW-75. `hierarchical` does **not**: its derivable set is data-dependent, which is why it already buys the forbidden cell with `_bws_auto_terms` provenance meta — offering it *owning* would need that meta generalized or a silent widening to the whole taxonomy. `level_restriction` is restricting by construction with no meaningful alternative. So this is **not one uniform dropdown**; it is a per-rule-type legality question, and that is the real work.

Blocked by: —  •  Interacts with: FW-3 (closed), FW-8, FW-12, FW-24, FW-28, FW-54, FW-66, FW-75, FW-76

#### FW-75 — Trigger-term `bidirectional` as a claim control

`terms_from_trigger_term` has an author-set claim in everything but name: its `bidirectional` toggle, off for contributing (add only), on for owning (remove the target whenever no trigger term is present). Fold it into the claim control the other rule types use, so one rule type does not carry a private spelling of the same axis.

Axes: no change to basis or effect target — this is the **claim** axis, a rename of an existing control, not a new behavior.

Detail home: [CONTEXT.md](../CONTEXT.md) → *Claim*; the toggle is declared in `includes/rule-types/class-terms-from-trigger-term-rules.php`.

Progress: Not started. `terms_from_trigger_term` is **live on a real site**, so the live-rule-type schema rule applies: the stored `bidirectional` key either migrates to the claim value (`true` → owning, `false` → contributing) or stays as the stored key with the control relabeled over it. A migration must keep the live-state removal semantics shipped in the Unreleased CHANGELOG exactly (absent trigger ⇒ remove).

Open: **migrate the key or relabel it.** Relabeling is cheaper and loses nothing while the type offers only those two claims; it stops being enough if FW-25 gives the type a third. Settle it with FW-25's per-type legality question. The collision detector's `removes()` and the handler read `bidirectional` directly and follow whichever is chosen.

Blocked by: —  •  Interacts with: FW-25, FW-28

#### FW-36 — Slug-change safety for format rules

A format rule that changes a published post's `post_name` moves its URL. Since #64 that can follow from an edit to a *different* post — a parent's terms, a holder's relationship field — and since FW-16 from one bulk run across every post in a rule's reach. Every moved URL has to keep resolving, and the author has to be able to see what will move before it does.

Detail home: none yet.

Progress: Not started. Redirects are mostly covered by WordPress core already: the format dispatcher writes through `wp_update_post()`, so `wp_check_for_changed_slugs()` records the old slug as `_wp_old_slug` and `wp_old_slug_redirect()` answers the old URL's 404 with a `301`. Verified on the testbed (2026-09-24) for renames no save provoked. No redirect store and no redirect-plugin dependency are needed. The Apply page's format preview already shows the resulting slug for sample posts in one rule's reach.

Open:

- **Hierarchical post types.** Core skips them in `wp_check_for_changed_slugs()`, so a rule renaming a page or a hierarchical CPT leaves no redirect. Worth code only if a slug rule actually targets one — record and resolve the old slug the way core does. Until then a redirect plugin's slug monitor, enabled per post type, covers it per site.
- **Old-slug ambiguity.** `_wp_old_slug` is not unique: a pattern whose output churns can leave the same old slug on several posts, and core redirects to whichever it finds first. A diagnostics check at most, unless it shows up on a real site.
- **Full dry-run.** The Apply preview is a sample for one chosen rule. What an author wants before enabling a slug pattern on a live site is the whole list the current rule set *would* rename, including posts that only an indirect provocation would reach.
- **Audit trail.** A rule-driven rename leaves only the old-slug meta; nothing records which rule did it, or what provoked the pass.

Blocked by: —  •  Interacts with: FW-13, FW-16 (closed), FW-38, FW-52

#### FW-46 — Plain meta target for field-from-pattern rules

Let a field-from-pattern rule write a plain post meta key, not only an ACF field picked by key. FW-4's v1 is ACF-only, so its type appears only while ACF is active.

Axes: as FW-4 — basis **intrinsic**, effect target **field** (scalar), claim *owning*.

Detail home: [design-history/field-transformation.md](design-history/field-transformation.md) → *Out of Scope*.

Progress: The shared meta write helper exists: `Core\MetaWriter` carries the acceptance bar (a name that matches an ACF field routes through ACF's write, so its field-key reference stays intact, and a `_`-prefixed key is refused, because those are core's and other plugins' private meta), and `FormatDispatcher::write_fields()` has its plain-meta branch. FW-5 built both and uses them for its meta source and target. The pattern rule itself is untouched: it still offers only an ACF target.

Open: the pattern rule's own config and descriptor (a meta-name target, validated with the same bar), and whether the type stays hidden without ACF once it can work without it. Reuse `MetaWriter`; do not write a second helper.

Blocked by: —  •  Interacts with: FW-4 (closed), FW-5 (closed)

#### FW-49 — Value-filter and conditional tokens

New token kinds for the pattern engine: a value filter (`{term:TAX|exclude:…}`) and a conditional (`{if_term:…}`). They are the part of FW-4's two real use cases that plain substitution cannot reach.

Detail home: [design-history/field-transformation.md](design-history/field-transformation.md) → *Out of Scope* and *Further Notes*; the earlier gap analysis is `.scratch/plans/field-transformation-token-gap.md`.

Progress: Not started. Deferred from FW-4's v1, which was judged on the plain-substitution part landing cleanly.

Open: whether the real use cases still need them once v1 runs on them, or whether the remainder stays in site PHP alongside format transforms. Any new token kind lands in `Tokens\` so title/slug and field-from-pattern rules both get it, and adds rows to the H17 golden table deliberately.

Blocked by: `decision:the real use cases still need them after v1`  •  Interacts with: FW-4 (closed), FW-44 (closed)

#### FW-52 — Split the title/slug rule into a title rule and a slug rule

Separate `title_slug_from_pattern` into a title type and a slug type in `format_rules`, the slug rule reading the title rule's output through the `$data` seam in list order. Today one row couples them: `{default_slug}` is `sanitize_title()` of the computed title, a title-only row renames the slug implicitly, and a row is a lookup keyed by `post_type` where the first match wins, so a second row on one type never runs. Splitting lets a slug-only rule (flat URL, disambiguation) and a title rule scope independently.

Axes: as the title/slug rule — basis **intrinsic**, effect target **field**, claim `fields|title_slug` split into a title claim and a slug claim.

Detail home: `.scratch/plans/flat-hierarchical-urls.md` → *Split*.

Progress: Deferred (2026-11-02), not started. Raised during FW-51's design as a cleaner shape, not a requirement of it. FW-51 builds on the combined row and its new fields all partition to the slug row, so the split later costs only carrying fields across. A live site already runs a slug-only row and a title-plus-slug row, so the split is a migration on a **live rule type**: it needs a migration step or an explicit manual re-save, never a silent break.

Open:

- **The implicit slug.** Whether a title row alone still renames the slug. The cleaner answer is no, with the migration emitting a `{default_slug}` slug row for any title-only row to preserve behavior.
- **Migration shape.** The fields partition cleanly: `title_pattern` to the title row; `slug_pattern`, `slug_mode`, `slug_escalation`, `escalation_placement`, `flat_urls` to the slug row; `post_type`, `enabled` and the row title shared.
- **Order.** The slug row must follow its title row, which is a consumer-before-producer case for FW-47.

Blocked by: —  •  Interacts with: FW-36, FW-47, FW-51 (closed)

---

#### FW-54 — Set terms from the acting user: lock and editor surface

Lock a targeted user's taxonomy to the rule's exact terms, with the editor UI that makes the lock honest: locked controls in the Classic, Block, ACF and ACFE editors, validation, and a display-time preset. Absorbs UBT's lock variant and its open tickets 10 (a locked field is not locked on screen) and 11 (a rule edit does not reach existing posts).

Axes: basis **ambient**, effect target **terms**, claim *owning* — the rule's terms are the value, forced on every write ([CONTEXT.md](../CONTEXT.md) → *restricting-the-editor is not a separate claim*). Not a second type (settled 2026-11-12): a *Lock* claim option on FW-8's row, which also lifts that row's fixed `auto-draft` gate. The verb is *Set* whatever the claim, so a preset and a lock cannot carry different names.

Detail home: `.scratch/plans/ubt-merger.md` → *Lock and editor surface*.

Progress: Not started. Lock is not live, so its schema is free. Server enforcement is an owning applier, replacing UBT's `force_locked_value` and `reassert_locked_terms`. The UI is lock-only work in UBT (about 225 JS lines, 55 CSS lines, the Gutenberg route class, ACF `prepare_field` and `validate_value`). Design it against ticket 10's renderer matrix rather than porting verbatim. The display-time preset is editor-only, and the Apply page works for it because it has no status gate.

Open: lock mechanism per renderer; the native tag box's delete buttons reappearing; a single-choice field showing one term of a two-term rule.

Blocked by: `row:FW-8`  •  Interacts with: FW-8, FW-25, FW-55

#### FW-55 — Set terms from the acting user: term-granted edit access

Let a user matched by a rule edit and delete other people's posts that hold one of the rule's terms, without an Editor role. The post is treated as the user's own, so their role is the ceiling. Additive, so nothing is locked out. Replaces the retired deny-only FW-53.

Axes: basis **ambient**. An **access** grant through `map_meta_cap` on `edit_post` / `delete_post` — evaluated per request, nothing stored, so no claim and no place in the pass order.

Detail home: `.scratch/plans/ubt-merger.md` → *Edit access*.

Progress: Not started. Settled 2026-11-03: a default-off subfield on a FW-8 row, reusing the row's user match and terms, independent of the preset. The name mismatch is accepted (2026-11-12): a row with the preset off and only the grant on is still labeled "Set terms from the acting user". A separate type would need a persisted kind list that access grants do not have (don't #6) and would duplicate the user match; revisit only if grant-only rows turn out to be common, since splitting a type that is not yet built costs nothing. The grant maps to the post type's own-post caps, so the role is the ceiling (publish included when the role has it). Any term on the post counts, whoever set it; the readme warns that a rule which tags posts also grants access to them. The row must name at least one post type. Matching is any-of, descendants covered. Read-only from `runtime_hooks()`, so no retention guard: removing your term from a post ends your access to it.

Open: granted drafts and pending posts are probably absent from the list table for a user without `edit_others_posts` (inferred from `WP_Query`, not run); confirm on the testbed, then add a `pre_get_posts` widening in the first cut. Granted published posts already list. REST follows the `edit_post` meta cap (core checks the primitive only on author and sticky changes). Quick edit and bulk edit are unchecked.

Blocked by: `row:FW-8`  •  Interacts with: FW-8, FW-54

#### FW-66 — Unify removal across relationships

On a `parent` row of `terms_from_related_post`, a term the parent lost this request is withdrawn from the dependent whatever the claim (the lost-terms capture on `deleted_term_relationships`). On an `acf` row, *Contributing* only adds and never removes; *Owning* is how an author gets removal. Make the two agree: ACF *Contributing* withdraws a term a source lost, through a per-source lost-terms capture and the several-source rule that a term lost by one source and still held by another must stay.

Axes: basis **relationship** (both edges), effect target **terms**, claim **contributing**.

Detail home: [architecture.md](architecture.md) → *The relationship module* (removal differs by relationship, on purpose). The claim help text states the difference to authors today.

Progress: Not started. Cut from FW-61 so the merge changed the claim control and nothing about what an existing row removes.

Open: which way the two agree. Bringing ACF up to parent changes live ACF rows (a *Contributing* row starts removing); bringing parent down to ACF stops a parent row withdrawing a lost term. The several-source rule is new on any path: a parent has one source, an ACF dependent can have several, so a term one source lost and another still holds has to stay. The capture shape is also open, since an ACF source is any post a field names rather than one hook on a known parent.

Blocked by: —  •  Interacts with: FW-25, FW-65

#### FW-68 — Fan-out and reverse direction for `refs` tokens

Make a source edit reach receivers that name it through an ACF field, and offer the reverse direction (the source holds the field and the receivers are the posts it points at). Both need the "who points at this post" lookup, which is FW-11's unindexed `meta_query` on every eligible save unless the field has a reverse or bidirectional partner.

Axes: as FW-62; basis **relationship** (authored).

Detail home: [design-history/cross-post-tokens.md](design-history/cross-post-tokens.md), grilling session 2026-11-13.

Progress: Not started. FW-62 v1 makes `refs` forward only and pull-only, and states the staleness in its help text.

Open: whether to ship before FW-11 using the field's reverse partner where one exists, or wait for the index. A token carries no relationship row, so fan-out would scan the format rules for `refs` tokens and build the holder and direction from the token.

Blocked by: —  •  Interacts with: FW-5 (closed), FW-11, FW-62 (closed)

#### FW-69 — Cross-post tokens in repeater-row patterns

Resolve `{parent:…}` and `{refs:…}` inside a subfield pattern (field-from-pattern writing one subfield across a repeater's rows) against the owning post's related post. Today `RowTokenSource` answers empty for both.

Axes: as FW-4; basis widens to **relationship**.

Detail home: [design-history/cross-post-tokens.md](design-history/cross-post-tokens.md), grilling session 2026-11-13.

Progress: Not started. FW-62 v1 resolves both prefixes empty in a row pattern, the precedent `parent:slug` set.

Blocked by: —  •  Interacts with: FW-4 (closed), FW-62 (closed)

#### FW-74 — What a pattern field does when every source is empty

A field-from-pattern rule whose tokens all render empty writes the empty value, so the field clears; a title keeps its current value (never blanked) and a slug follows `slug_mode`. Decide whether an all-empty render should clear, skip, or depend on whether the source is unset or merely empty.

Axes: as FW-4.

Detail home: none. Raised 2026-11-18 in the FW-67 grilling session, which cut it so the status gate changed nothing about what a rule writes from its own sources.

Progress: Not started. Today a mistyped or never-set meta key clears the field on every post, while an author who empties a source expects the field to follow; skipping on all-empty fixes the first and leaves a stale value for the second. [architecture.md](architecture.md) → *Relation prefixes* records the gate that does skip (held-back cross-post tokens only).

Open: whether to skip, and if so whether the engine should tell a source that is absent (no key, no related post) from one that is present and empty, so only the first skips. That is new plumbing in the token sources, which answer the same empty string for both today.

Blocked by: —  •  Interacts with: FW-4 (closed), FW-67 (closed), FW-71

#### FW-71 — Clear on detach: an Owning option for relationship rules

An option on Owning rows of `terms_from_related_post` and `field_from_related_post` that clears the target when the relationship goes to nothing: `post_parent` changing to 0, and possibly an ACF relationship field being emptied. Today both types skip a post with zero sources, so a detached post keeps what its old source gave it.

Axes: no new type; a claim-adjacent option on two existing types (basis **relationship**, effect target terms / field).

Detail home: none. Raised 2026-11-16 in the FW-5 grilling session.

Progress: Not started.

Open: the option's shape (a toggle under Owning, or a fourth claim value); whether ACF emptying counts as a detach or stays sever-only; the new `post_parent` → 0 capture belongs in the shared `ParentRelationship`, reaching the queue like an ACF sever does.

Blocked by: —  •  Interacts with: FW-5 (closed)

#### FW-76 — Set post status from a temporal phase

A temporal rule action whose effect sets the post's status for a phase (for example private after an event ends) instead of applying a term. It adds an effect to FW-3's action rows with no storage migration, and consumes FW-9's `set_managed_status()` primitive rather than writing status itself.

Axes: basis **ambient** ("now"), effect target **post status** (scalar), claim undecided.

Detail home: `.scratch/plans/temporal-rule.md` (the parked effect-dispatch notes and their rejected dead-ends).

Progress: Not started. Split out of FW-3 on 2026-12-04 so the temporal rule ships with terms only.

Open: a status is a scalar, so a rule that owns it without provenance has no way to tell a status it set from one an editor chose, and so no safe way to revert it when a phase says hands-off. The driving scenario may want a weaker claim than terms get, because an editor can fix a status by hand.

Blocked by: `row:FW-9`, `decision:claim over a scalar status without provenance`  •  Interacts with: FW-3 (closed), FW-25

#### FW-79 — Apply a term while any of several date windows is open

One term driven by more than one date window on the same post, held while any of them calls for it (for example "Active" during an event or during its registration). Today each temporal rule removes the terms it names when it is not applying them, so for a post dated under two such rules the lower rule decides.

Axes: basis **ambient** ("now"), effect target **terms** (set-valued), jurisdiction the terms the actions name, claim owning.

Detail home: [CONTEXT.md](../CONTEXT.md) (**Boundary-key disjointness**) and [architecture.md](architecture.md) invariant 19.

Progress: Not started. Raised building FW-3 on 2026-12-07; expected to be rare.

Open: whether one rule takes several windows or rules sharing a term combine their answers. The second changes who owns a term.

Blocked by: —  •  Interacts with: FW-3 (closed)

#### FW-83 — Computed fields and names on terms

Run the computed-field and title rules on a taxonomy term, reading the term's own fields as tokens, so a term can carry values built from parts. The motivating case is a people taxonomy whose terms store `prefix`, `given_names`, `surname` and `suffix`, with the term name built as `{prefix} {given_names} {surname}, {suffix}` and a sort field as `{surname}, {prefix} {given_names}, {suffix}`.

Axes: basis **intrinsic** (the term's own fields), effect target **field** (term meta, and the term name), jurisdiction the named field, claim owning.

Detail home: none yet. [architecture.md](architecture.md) → *The relationship module* for the entity-kind gap.

Progress: Not started. Raised 2026-12-09. Today the dispatcher's `mark_dirty()` drops anything that is not a post ID, and the format pass runs on posts only.

Open: which hook starts a term's pass (`created_term` / `edited_term`, and ACF's term field save); whether the term name is written as a title rule or a field rule; what a slug rule means for a term, whose slug is its archive URL; how token resolution reads term meta where it reads post meta today.

Blocked by: —  •  Interacts with: FW-65

### Correctness, Consistency, Architecture

Nothing new for an author. Code or behavior that works but is wrong-shaped: an inconsistency between two surfaces, a dead surface, a seam in the wrong place, or a cost paid on every save. Most of the refactor rows are candidates the 2026-09-24 architecture review (`.scratch/plans/architecture-review-2026-09-24.html`) left out of FW-39.

#### FW-11 — Tier-3 reverse-lookup is an unindexed query on every eligible save

A pull rule with NEITHER an explicit reverse field NOR a detectable ACF bidirectional field falls back to `find_holders_referencing` — an unindexed `meta_query` LIKE over all holder posts — on every eligible save. B7 (0.5.0) removed the spurious calls on ineligible saves; the legitimate case is still O(N).

Detail home: [design-history/acf-reference-rework.md](design-history/acf-reference-rework.md) → the reverse-lookup tiers. The issue that framed it was #22.

Progress: Not started. Mitigated in the UI: the config warns the admin to set a reverse or bidirectional field. A code fix — a reverse index maintained on relationship-field save, or a registry built at rule-save time mapping related-post → holders — would remove the warning. Deliberately kept out of #63 even though that ticket rewrote the handler: the fix is its own design decision with its own invalidation questions, and riding it along would have widened the largest ticket in the phase with work that had no dependency on the ordering model.

Open: the reverse-lookup-resolution cluster is best decided in one sitting — this and FW-19's key-based field matching both touch how the "other end" is resolved. #25 already made the field key each row's stored identity. FW-10's *multiple taxonomies per rule* (now FW-56) was part of this cluster until its shared-resolution payoff turned out to be already memoized.

Blocked by: —  •  Interacts with: FW-10, FW-65, FW-68

#### FW-24 — Claim option propagation

Per-rule claim overrides (stored `conflict_handling`) default to `merge` regardless of the General-tab per-taxonomy default, but authors reasonably expect rule-level to inherit from taxonomy-level unless explicitly set. Sharper now that the two surfaces share wording — both read "Claim on terms" / "Default claim on terms", so one appears to feed the other.

Detail home: none. Claim semantics: [CONTEXT.md](../CONTEXT.md) → *Claim*.

Progress: Not started. Small enough to take ad-hoc. The per-taxonomy default is already stored and flattened, but nothing reads it: a rule that omits its claim falls back to a hard-coded `merge` in each handler. `RuleStorage::get_raw_settings()` is the seam for the lookup and has no other reader.

Open: the handler reads the General-tab default for `$taxonomy` when the rule's own value is empty. Wants an explicit "inherit" placeholder option rather than a silent fallback, so the config shows which default is in force. Until this is built, hide the General-tab section, because it saves a choice that no rule reads.

Blocked by: —  •  Interacts with: FW-25

#### FW-41 — Term appliers return an end state; the dispatcher writes

Make term appliers return the terms they want and let `TermDispatcher` apply the claim, diff and write — the shape the format pass already has (`apply_to_data()` returns data, `FormatDispatcher` writes). Claim would be decided in one place, and FW-32's dry run would fall out of it.

Detail home: [design-history/rule-type-descriptor.md](design-history/rule-type-descriptor.md) → *Out of Scope* (candidate 4 of the 2026-09-24 architecture review, rated *worth exploring*).

Progress: Not started.

Open: three appliers resist it. Level restriction's native read depends on ACF's sync reacting to its own field write; `terms_from_related_post` writes the ACF mirror before it reads native terms; hierarchical writes `_bws_auto_terms` provenance meta mid-apply. `compute_end_state()` alone is too narrow a seam — it cannot express provenance or restriction. A whole-pass dry run also needs a state overlay, so later rules see earlier rules' results.

Blocked by: —  •  Interacts with: FW-32

#### FW-65 — Move the hierarchy and trigger-term rules onto the relationship module

`terms_from_term_hierarchy` walks term ancestry and `terms_from_trigger_term` walks term assignments, each with its own traversal. FW-61 built `Relationships\Relationship` for posts (parent, ACF field) and left these two rule types alone, since they were not changing. Adopting the module would make term ancestry the `parent` relationship on terms and the assignment walk the draft *Assignment* kind (CONTEXT.md → *Relationship*). FW-11's reverse index would live behind the module, so both would pick it up.

Detail home: [architecture.md](architecture.md) → *The relationship module*; [CONTEXT.md](../CONTEXT.md) → *Relationship*.

Progress: Not started. The module is entity-neutral in shape and post-only in fact: no kind method, no kind parameter, no term or user code.

Open: the contract gains a kind (or a second interface) here, since the dispatcher can only run a pass on a post and a term dependent has no pass of its own; and whether *Assignment* is a relationship at all or stays a rule's own lookup.

Blocked by: —  •  Interacts with: FW-11, FW-66

#### FW-72 — Rename the list, pass and effect-kind vocabulary

"Kind" now names three things. `RuleType::kind()`, `KIND_TERM`, `KIND_FORMAT` and the stored keys `term_rules` / `format_rules` name the persisted LIST; `RuleType::pass()` and `FormatDispatcher::KIND` name the executor; CONTEXT.md's *effect kind* names the class of write target. The Auto-Set list holds a field type, so "term" is too narrow, and the first two uses of "kind" no longer mean one thing. Pick names that say which is meant (for the list, the pass and the class), and rename the code to match: the constants, the descriptor methods, `TermRulesConfig` / `FormatRulesConfig` and `TermDispatcher` / `FormatDispatcher`, the H-harness names, and the vocabulary in CONTEXT.md and architecture.md.

Detail home: [architecture.md](architecture.md) → *A list is not a pass*; [CONTEXT.md](../CONTEXT.md) → *Rule list*, *Pass*.

Progress: Not started. Raised in the 2026-11-18 grilling session that moved `field_from_related_post` into the Auto-Set & Restrict list, which kept every identifier and recorded the debt.

Open: the stored keys are live data for other rule types, so renaming `term_rules` needs a migration step on an upgrade (don't #6 allows none at read time) or a deliberate manual re-save. Whether to rename the keys at all, or only the code names, which leaves a constant that disagrees with its value unless the value moves too.

Blocked by: —  •  Interacts with: FW-34, FW-64

#### FW-80 — Trim idle and dead runtime surface

Two pieces of runtime surface do nothing on most sites. The temporal sweep's two cron events are scheduled on every site from `bws_taxonomy_manager_check_version()`, so a site with no `terms_from_date_window` rule still runs the sweep each hour, finds no rule, and writes `bws_mc_temporal_last_run_*`. Four helpers have no runtime caller: `UnifiedHandlerBase::get_all_rules()`, `get_rule()` and `should_process_term()`, and `RuleStorage::get_rule()` (its only caller is `tests/verify-kind-lists.php`). The `limit` and `offset` filters in `OptionRuleStorage` also have no caller.

Detail home: none; this row carries it. Raised in the 2026-12-07 repo audit.

Progress: Not started.

Open: whether `TemporalSweep::schedule()` should `unschedule()` and return when no enabled date-window rule exists (a rule added later reschedules on the next request), or whether the hourly write is cheap enough to keep. The validators (FW-30), the legacy Diagnostics dump (FW-35) and `bws_taxonomy_manager_init()` (FW-64) are left to their own rows.

Blocked by: —  •  Interacts with: FW-30, FW-35, FW-64, FW-84

---

#### FW-81 — Build the settings config only for the pages that show it

Every wp-admin page load still builds both Wireframe pages' config, including the `get_terms()` scan of every public taxonomy, though only the plugin's own pages and REST routes read it.

Detail home: none; this row carries it. Left over from #100, which removed the AJAX and other-REST cost.

Progress: Not started.

Open: what Wireframe needs at `admin_menu` to register the menu without a built config (it takes `config` eagerly and has no lazy form).

Blocked by: —  •  Interacts with: —

---

#### FW-82 — Bound the queue drain by the run's time box

Bulk apply and the temporal sweep check their time box between the posts they name, and each post's fan-out now drains before the next check (#99). One post whose fan-out alone outlasts PHP's `max_execution_time` still dies mid-drain with nothing saved, so the run restarts at that post forever. The fix is a `drain()` that stops at a deadline and hands its leftover dirty set to the run state, which the `shutdown` drain must then leave alone.

Detail home: none; this row carries it. Left over from #99.

Progress: Not started.

Open: where the leftover set is stored (the bulk run's transient, the sweep's cursor option) and how the next batch re-marks it before naming new posts. Since #99 a dependent shared by many named posts is passed once per post that reaches it, not at most `MAX_PASSES_PER_DRAIN` times per batch; a bounded drain that spans posts could win that back.

Blocked by: —  •  Interacts with: FW-3 (closed)

---

#### FW-84 — Delete the three finished rule migrations

The slug-escalation, rule-type-id, and related-post-merge migrations are past the removal point their own comments set (one minor release after they ship). Delete the classes, their `tests/verify-*-migration.php` harnesses, and their calls in `meta-conductor.php`, and keep the cleanup of their saved flags.

Detail home: none; this row carries it. Raised in the 2027-01-01 repo audit.

Progress: Not started.

Blocked by: `decision:every site runs 0.11.0 or later`  •  Interacts with: FW-80

---

### Admin tools and diagnostics

Author-facing surfaces outside the rule editor: the Apply page and its follow-ups, validation, diagnostics, and standalone tools.

#### FW-15 — Post type converter

Take a defined group of posts — all descendants of a page, or all posts in a taxonomy — and convert them to a different post type without losing meta, terms, parent/child relationships or attachments. The common scenario: a content tree created under `page` that should have been a custom post type, where manually re-creating loses ACF data and breaks internal links.

Detail home: none.

Progress: Not started. Feasibility mapped against what moves with the row: the `wp_posts.post_type` flip is the easy part; meta and ACF data stay (keyed by post_id, post-type-agnostic in the DB); term assignments stay only if the target type has the same taxonomies registered, else they need a mapping or drop strategy; `post_parent` survives the flip but only renders correctly if the target type is hierarchical; permalink structure changes, so old URLs need redirect entries. It was a candidate launch recipe inside FW-16 until that restarted as a rule-apply page (2026-09-23); a post type flip has no rule behind it, so it needs its own tool.

Open: UX shape is sketched — source picker (descendants-of-page / posts-in-taxonomy / `WP_Query` args / hand-picked IDs) → target post type → preview rows with per-taxonomy mapping decisions and warnings → dry-run report → commit with optional redirect generation. ⚠️ The flip is destructive to query results elsewhere, so preview plus dry-run are mandatory, not optional.

Blocked by: —  •  Interacts with: FW-16 (closed)

#### FW-30 — Rule validation has no author-visible surface

Every handler carries a `validate_rule_internal()`, and `UnifiedHandlerBase` wraps it in a public `validate_rule()` that returns `['valid' => bool, 'errors' => string[]]`. Nothing in the plugin calls either on the save path: the settings page sanitizes through Wireframe's config-driven Sanitizer, and a dispatcher pass never validates — it just resolves what the row names and does nothing when that fails. So a rule that cannot work is stored, listed and run exactly like one that can, and the author is told nothing.

Detail home: none. Surfaced fixing [#52](https://github.com/davidofchatham/meta-conductor/issues/52), where the validator's own term resolution was too lax; tightening it changed no live behavior precisely because nothing calls it.

Progress: Not started. The validators themselves are live code and are kept correct — #52 tightened `related`'s — but their only caller today is the #52 sweep step (the RuleEngine path that also called them was deleted as dead code). The base default checks `enabled` only, so the types without an override (`restrict_terms_by_level`, `terms_from_related_post`, `terms_from_date_window`) validate nothing type-specific.

Open:

- **Decide what the surface is before wiring anything.** A REST-time rejection is the wrong instinct: a half-configured row is the normal state of a repeater being filled in, and failing the save would make the page unusable. The candidates are an advisory panel — the *Rule collisions* panel is the shipped precedent and already renders per-row warnings against a row number — or a per-row badge, or an admin notice on load.
- **Decide whether a failed rule stays silent at runtime.** A rule whose target term was deleted currently no-ops forever with nothing in the log at default settings. A debug-level line is cheap; a persistent per-row "last pass could not resolve X" is more useful and needs somewhere to store it.
- **The validators are not uniform.** They were written per handler against the pre-0.8.0 shapes; several predate `post_types` becoming an array and the ordered list. Any surface that shows their output will expose that unevenness, so an audit pass belongs in the same piece of work, not after it.

Blocked by: —  •  Interacts with: FW-29 (closed), FW-35, FW-80

#### FW-31 — Rule-adjacent Preview / Apply

A Preview / Apply-to-existing button inside each rule row, so an author can check or apply a rule without leaving it for the FW-16 page. Deferred, not out of scope: FW-16 ships the page first, and this is a second entry point onto the same applier, which takes a rule array rather than a page request so either caller can supply one.

Detail home: [design-history/apply-existing.md](design-history/apply-existing.md) (FW-16's spec, *Out of Scope*); the Wireframe gap is FW-23 → Gap B.

Progress: Not started.

Open: when it starts — use Gap B if upstream has shipped row context (wp-wireframe#39), or fall back to one `action` button beside the repeater with a rule dropdown (saved rules only; stale after a reorder until reload). The in-row form has to handle unsaved edits: the button posts in-flight values, so it either previews those or refuses until saved.

Blocked by: `code:Wireframe's action field carries no repeater-row context`  •  Interacts with: FW-16 (closed), FW-23, FW-57

#### FW-32 — Term-rule dry run

A compute-only path through the term pass, so FW-16 can preview what a term rule would write before it writes. The format pass already has one — `apply_to_data()` returns data and the dispatcher writes — but every term applier writes as it goes.

Detail home: [design-history/apply-existing.md](design-history/apply-existing.md) → *Preview* (FW-16's spec).

Progress: Not started. FW-16 launches without it: term rules get an in-scope count, a sample list, a post limit and a post-run change report instead.

Open: `TermOperations::compute_end_state()` already encodes merge / replace / skip for every write, but alone it is too narrow a seam — FW-41 is the refactor that would give this row its compute-only path. A rolled-back DB transaction was considered and set aside — other plugins' hooks and the object cache fire during the pass and do not roll back.

Blocked by: —  •  Interacts with: FW-16 (closed), FW-41

#### FW-33 — Background bulk apply

Run an FW-16 apply as a chunked WP-Cron job — state in an option, a lock, cancel and status controls — so a large run survives closing the tab and needs no repeated Continue clicks.

Detail home: none.

Progress: Not started; deliberately not in FW-16's launch, which uses time-boxed Continue batches with no cron dependency.

Open: wanted only if Continue proves tedious on a real site. An upstream action-continuation feature ([wp-wireframe#39](https://github.com/tdrayson/wp-wireframe/issues/39), FW-23) would remove the clicking without a background job, and would make this row moot.

Blocked by: `decision:Continue batches prove tedious in real use`  •  Interacts with: FW-16 (closed), FW-23

#### FW-34 — Full reach-based collision detector

Replace the minimal pairwise collision warning (#65) with an analysis over **reach**: build the rule-interaction graph from the conjunctive predicate — reaches intersect on an effect target *and* jurisdictions overlap (architecture.md invariant 19) — and warn per connected component instead of per pair. This would catch the pairings the shipped detector skips on purpose. Example: a taxonomy-wide rule and a term-pairing rule whose term is in that taxonomy, like a restricting rule pruning a term another rule applied.

Detail home: none; the work is deferred until the non-term effect kinds are real enough to define reach once; components are advisory only (the repeater is the ordering UI, so a component of size 1 needs no ordering control and no warning). See [architecture.md](architecture.md) invariant 19. The *What it deliberately does NOT do* PHPDoc on `Admin\CollisionDetector` says where the current detector stops. Vocabulary: [CONTEXT.md](../CONTEXT.md) → *Reach*, *Collision*.

Progress: Not started. The pairwise advisory shipped in 0.8.0: equal effect targets plus overlapping written post types, claim not consulted for term rules. FW-5 added the one exception: a Deferring (`skip`) field copy contends at `severity => low`, in its own `info` notice. `RuleType::written_post_types()` (each descriptor states its own) already gives post-type-level reach, and FW-16 reuses it.

Open: defining reach once for **every** effect kind, not just terms. FW-4 supplies the first non-term effect with a field target (one slot per field or repeater subfield), so reach can now be defined over terms, title/slug and fields. Also whether to consult the claim, since two purely contributing rules cannot actually fight. The term side has no severity at all; whether a Deferring or Contributing term rule should contend at lower severity, as a Deferring field copy now does, belongs with this redesign. With the repeater as the ordering UI, the result is advisory only: components no longer decide which rules get ordering control. The scan is per persisted list, so a field copy (authored in the Auto-Set list) and a *Set a field from a pattern* rule (Format & Transform) on one field are not compared; a reach-based scan across lists would restore that warning.

Blocked by: — (`code:the only effect kinds are term and title/slug` cleared 2026-10-16: the `field_from_pattern` descriptor adds a field effect, built for FW-4)  •  Interacts with: FW-4 (closed), FW-12, FW-39 (closed), FW-47, FW-59, FW-72

#### FW-35 — Diagnostics page rework, and whether to log

The Diagnostics page (`Admin\Diagnostics`) is a 0.3.0 stub: hidden unless `WP_DEBUG` or a filter is on, it dumps the raw settings option plus a legacy option key no build writes any more, and otherwise says "User-level diagnostics coming soon". Rework it into something an author can use, and decide alongside it whether the plugin should keep any record of what its rules did — because that record is what such a page would mostly show.

Detail home: none.

Progress: Not started. The plugin has no logging today: the run log and its `enable_logging` read went with the dead rule engine (#26), and the upgrade drops every table the plugin ever created, none of which had a writer left. What remains is `debug_log()` to the PHP error log under `WP_DEBUG`. Title/slug's last-result record (`bws_title_slug_rule_status`) was deleted after 0.9.0: nothing read it, and it was keyed on a positional rule id.

Open:

- **What the page is for.** Candidates: per-rule health (a rule whose target term or taxonomy no longer resolves — FW-30's runtime question), the ordered kind lists as the dispatcher reads them, recent pass activity, and the dev dumps kept behind `WP_DEBUG`. Drop the legacy-option dump either way.
- **Whether to log, and what.** A per-rule "last pass result" for every type is cheap and answers most "did my rule run" questions; a per-write audit trail is what a rule-driven slug change with no redirect (FW-36) would want, and needs a table, retention and a cleanup job. Decide the level before building storage for it — the deleted log table is the precedent for storage built ahead of a reader.
- **Visibility.** Whether the page stays gated behind `WP_DEBUG` / a filter or becomes a normal submenu once it has author-facing content.
- **Optional-plugin status.** The activation notice no longer warns that Admin Columns Pro is missing (quick-edit integration is simply absent without it); this page is the natural home for that status instead, as an environment section listing each optional integration (Admin Columns Pro, ACF Pro) as active or not and what it enables. The activation notice still carries the ACF Pro warning; decide whether it moves here too.

Blocked by: —  •  Interacts with: FW-30, FW-38, FW-80

#### FW-38 — Whether to finish the title/slug rule's admin feedback

The title/slug design planned three per-rule admin surfaces that never got built: a *last applied* line (when, on which post, the resulting title and slug), a warnings log (the last 10, e.g. a token that resolved empty or a field value that is not a string), and a Preview button showing current vs. resulting title/slug with per-token warnings. Decide whether any of them are still wanted, and in what form.

Detail home: [design-history/title-slug-rules.md](design-history/title-slug-rules.md) → the render-method and `admin.js` sections.

Progress: Not started. The Preview is mostly covered already: the Apply page's format preview shows the resulting title and slug for sample posts in one rule's reach, without per-token warnings. Nothing produces warnings today. The only status record ever written (`bws_title_slug_rule_status`) was write-only, keyed on the positional rule id so a reorder moved it to the wrong rule, and was deleted after 0.9.0.

Open:

- **Scope.** A title/slug-only surface, or the per-rule "last pass result" FW-35 weighs for every type. Deciding FW-35's logging level first avoids building a title/slug store that the general answer would replace.
- **Identity.** Any stored per-rule record needs a key that survives reordering and deletion. The rule `id` does not.

Blocked by: `decision:whether the feedback is still wanted`  •  Interacts with: FW-35, FW-36

#### FW-47 — Consumer-before-producer order lint

Warn when a format rule reading `{meta:x}` is ordered before the field-from-pattern rule that writes `x` for an overlapping post type. The order is legal — the reader then sees the stored value, not this pass's — but it is usually a mistake, and nothing tells the author.

Detail home: [design-history/field-transformation.md](design-history/field-transformation.md) → *Out of Scope*.

Progress: Not started. The composition it lints shipped with FW-4: a later rule reads an earlier rule's computed value in the same pass.

Open: whether it is its own advisory or a case of FW-34's reach analysis, since both walk the same reach and order. Row targets read their own row's siblings, so a row-rule pair is the same check one level down.

Blocked by: —  •  Interacts with: FW-4 (closed), FW-34, FW-52

#### FW-57 — Apply page: choose a scope, report what changed

The Apply page asks for a rule, but a run applies every enabled rule to each post in the chosen rule's reach; the choice only decides which posts are passed. Rework it so the control says what it does and the report says what happened.

Detail home: [design-history/apply-existing.md](design-history/apply-existing.md) (FW-16's spec).

Progress: Not started. Raised by running a bulk apply on a live site, where one run of a single rule applied every applicable enabled rule, as designed; the dropdown's wording is what misled. A dismiss control on each result card shipped as an interim for the stale-card bullet.

Open:

- **Scope selector.** Post type(s) to bring up to date, running every enabled rule that applies, replacing the rule dropdown and "All enabled rules". An optional "also run this disabled rule once" keeps the one-time run.
- **Honest change count.** Count observed writes (the old and new term sets `set_object_terms` reports) instead of only the posts the run passed; today fan-out writes are noted, not counted, and a run that writes other posts can read "0 changed". For a run containing format rules, report posts processed only until their writes are observed too.
- **Attribution.** Each report row names the rule that caused the change and shows the post's status, since a pass writes drafts when a gate allows it. Check first that the dispatcher can name the row an applier is running.
- **Reach count.** "N posts these rules can affect", from FW-58, not every post of the type.
- **Stale result cards.** Wireframe 1.1.0 keeps one result slot per button and only that button's next run replaces it, so a Preview card outlives an Apply and the first batch's card outlives every Continue. The real fix is a shared result region upstream; that is an ask for the maintainer to file, not one to file from here. A CSS-only auto-hide was rejected because without recency it can hide a fresh result and keep a stale one.
- **Button state.** Preview and Apply stay enabled during a run while Continue and Start over are the ones that apply, and the reverse once the scope changes. Wireframe 1.1.0 offers only a global disable while any button is busy; there is no per-button `disabled` and no way for the response to set one. An upstream ask for state-driven buttons, next to the shared result region, for the maintainer to file. A script disabling by button position was rejected as fragile. Interim: Apply during a run returns a "press Continue or Start over" card instead of silently resuming.

Blocked by: —  •  Interacts with: FW-31, FW-56 (closed), FW-58, FW-60

#### FW-58 — Rule-declared reach narrowing for Apply

Apply's reach is every post of the written post types in the default statuses, deliberately conservative, so a rule that can only change some of them still passes all of them. Let a rule type declare a narrower reach, defaulting to none.

Detail home: [design-history/apply-existing.md](design-history/apply-existing.md); [CONTEXT.md](../CONTEXT.md) → *Reach*.

Progress: Not started. A live site's parent-relationship run passes about 6,000 posts when only the ones with a parent can change, which is most of its batch count.

Open:

- **Interface.** An optional narrowing on the rule-type descriptor beside `written_post_types()`. Across several rules the reach is the union of their narrowings, and a rule without one reaches its whole post type.
- **First type.** The `parent` relationship of `terms_from_related_post`: `post_parent > 0`, with the parent gate staying in the applier. Every other type stays conservative until it has a safe narrowing; the `acf` relationship is a candidate (dependents holding the reverse field).
- **Safety.** A narrowing that leaves out a post the pass would have changed under-applies silently, so it must be provably a superset. Pin it with a sweep that compares narrowed and conservative runs on the fixture.

Blocked by: —  •  Interacts with: FW-57

#### FW-59 — Flag identical rules

Two rows identical in type, taxonomy, scope, claim and config raise no distinct warning, so an author cannot tell a true duplicate from an overlap. The collision advisory sits above the rule list, where it was missed.

Detail home: none; this row carries it. Raised alongside FW-34 (the minimal detector is #65).

Progress: Not started. A live site had two identical rows after one was meant to be pointed at another taxonomy. The advisory was there but not noticed, and nothing said these were the same rule.

Open: whether exact-duplicate detection is a case of the pairwise warning with its own message or of FW-34's reach analysis, and where the advisory should sit so it is not missed (beside the offending rows). FW-56 removes the commonest cause, not the possibility.

Blocked by: —  •  Interacts with: FW-34, FW-56 (closed)

#### FW-60 — Apply page: show unfinished runs on load

A stored run waits up to a day for its next batch, but nothing on the Apply page says it exists until a button is pressed. Apply on a choice with a stored run returns the "in progress" card with its tally; the same information should be there on arrival, with a way to discard the run.

Detail home: none; this row carries it. Interacts with FW-57's button-state bullet.

Progress: Not started. Raised when a stale run from an earlier test made Apply report "in progress" before any batch of the current session had run.

Open:

- **Finding runs.** The transient key is an md5 of user and choice, so runs cannot be listed from storage. Build the page's choice options as now and call `ExistingPostsApplier::progress()` (returns the stored tally or null) for each, including "All enabled rules". A run whose rule row changed gets a new fingerprint and so a new key; it is not listed and expires with its 24-hour transient.
- **Surface.** Wireframe has no static text or notice field and a custom field type renders nothing, so a standard `admin_notices` notice on the Apply page only: one line per run with its label and tally.
- **Dismiss.** A nonce-protected `admin-post` link calls `start_over()` and redirects back. "Permanently" means the stored run is deleted; no separate dismissed flag. Per user, like the runs.
- **No Continue link.** Continue needs the dropdown set to that rule and Wireframe has no client-side API to set it (FW-23), so the author picks the rule and presses Continue.

Blocked by: —  •  Interacts with: FW-23, FW-57

---

### UX polish

The rule editor itself: labels, row titles, field visibility, pickers.

#### FW-20 — Standardized repeater row-title schema

Each rule type builds its collapsed-row title independently — a per-handler `snapshot_*_labels` callback in `WireframeBootstrap` assembling an ad-hoc string. They share primitives (`term_label`, `taxonomy_label`, `disabled_prefix`, post-type scope, en-dash windows) but no common grammar, so each is revised individually and drifts.

Detail home: none. Raised during the Phase 3 handler migration, 2026-07-01.

Progress: Not started. Titles stay per-handler and are revised one at a time.

Open:

- **The schema itself** — extract a shared title-builder with a small declarative schema (tokens, separators, conditional clauses) that each config declares, so the row title is data rather than a bespoke callback per handler, folding the existing `snapshot_*_labels` into it.
- **A live enabled/disabled indicator in the collapsed header.** A disabled rule looks identical to an enabled one until expanded. 0.5.0 shipped a stopgap — a baked `[Disabled] ` prefix prepended to the leading title token at save (`WireframeBootstrap::disabled_prefix`) — which is accurate for *persisted* state but is a snapshot, not live, and covers only the two rule types whose labels were reworked. Stock Wireframe blocks the clean version from every side: `title_template` is raw token substitution with no client-side conditional (a live `{enabled}` token renders `true`/`false`), the repeater row header is hardcoded in the React bundle with a fixed `row-actions` set and no slot to inject a status pill or toggle, and a CSS-only dim is a dead end because a collapsed row does not render its body, so the `enabled` input is not in the DOM to drive a `:has()` rule. The real fix is a header-action slot, which a Gap A registry would not give by itself — it is an upstream ask in the same family as **FW-23**; until then the cheap consistency win is extending the baked prefix to the remaining rule types' title snapshots. Drop the prefix when the slot lands.

Blocked by: `code:per-handler titles have not stabilized through use` — doing it before they settle means designing the grammar against a moving target. The live indicator additionally needs `code:Wireframe's repeater row header has no slot` (an upstream ask; a Gap A registry alone does not provide it); the baked-prefix extension needs neither  •  Interacts with: FW-21, FW-23, FW-27

#### FW-21 — Hierarchical rule label rework

The three Child Expansion Behavior options ("Smart", "Always", "Manual only") describe the **mechanism**, but users think in **outcome**. The same problem applies to a few other label sets across the rule UI.

Detail home: none. Deferred from the Phase 2c discussion; candidate reframes are in that session's commit.

Progress: Not started. Intended as one holistic pass across all seven rule-type configs rather than per-rule edits.

Blocked by: —  •  Interacts with: FW-20

#### FW-26 — Dependent pickers: options filtered by a sibling value

A picker whose options depend on another field in the same row, which a static select cannot do. Two wanted uses so far:

- **Taxonomy-first term picker.** The trigger-term and target-term dropdowns list all terms across all taxonomies. Selecting a taxonomy first, then showing only its terms, would sharply reduce noise on sites with many taxonomies and many terms.
- **Type-matched copy target (FW-5).** *Set a field from a related post* lists every ACF field in its *Copy into* select, labeled with its field type, and a target of a different type than the source is left alone at run time with no notice. The select should list only fields of the source's type. *Same* has the same gap: it is offered for every field, though it does nothing on a post type where the field's group isn't shown, and the options should follow the row's post types.

Detail home: none; the Wireframe gap is FW-23 → Gap A. These are the named, wanted use cases that justify the Gap A PR.

Progress: Not started; deferred from Phase 3b. Static boot-time enumeration holds until then; FW-5 shipped with static lists and run-time enforcement (accepted in its ticket 06). **The design question is settled**: a custom Edit component receives full row context — `RepeaterEdit` passes `data={row}` to each subfield — so a field type reads its sibling value straight from `data` and fetches its option list via REST. **No sibling-update API is needed**; the earlier "must update a sibling select → blocked" framing was wrong, because one component owns both the driving choice and the dependent list. Build one dependent-picker component that takes the driving subfield and an options source, not one hard-wired to taxonomy terms, so both uses share it. The `action`-field round-trip idea is a dead end — an action cannot update a sibling. Roughly a one-day build once unblocked.

Blocked by: `row:FW-23` — specifically Gap A landing in an upstream Wireframe release  •  Interacts with: FW-5 (closed), FW-23

#### FW-28 — State each rule type's fixed claim in its config

[CONTEXT.md](../CONTEXT.md) → *Claim* names the **claim** axis (*owning* / *contributing* / *deferring* / *restricting*) and made it author-visible — but only on the parent-post rule, the one rule type that already had a control for it (since FW-61 the merged `terms_from_related_post` carries it on both relationships). Every other type's claim is fixed in code and stated nowhere in its config. This item is purely *saying what the code already does*, in the vocabulary already on screen elsewhere: no new control, no storage change, no behavior change. FW-25 is the separate, much larger question of letting the author *change* it.

Detail home: [CONTEXT.md](../CONTEXT.md) → *Claim* for the vocabulary. The issue that framed it was #54, which carries the per-type evidence table (file and line for each type's apply and remove sites).

Progress: Not started. Deliberately sequenced *after* the ordered rule list, which reshaped every config — a wording pass written before it would have been redone. That list shipped in 0.8.0, so this is now unblocked.

Open:

- **The wording, per type.** The two hardcoded **owning** types are the ones that most need it, because owning is the claim that *removes* — e.g. on a time-based rule: "This rule **owns** the target term: it adds the term inside the window and removes it outside, whether this rule placed it or someone added it by hand. Terms other than the target are never touched." `hierarchical` deserves a second sentence, because its jurisdiction is **provenance-derived** (`_bws_auto_terms`) and it is the only type where that is true — it means hand-added terms are safe there in a way they are not under `time_based`.
- **The naming overlap is settled.** The ACF rule used to expose this axis as `keep_in_sync`; FW-61 replaced it with the one `conflict_handling` control, so the vocabulary is already shared there.

Blocked by: —  •  Interacts with: FW-25

#### FW-50 — Generate tokens for the fields a rule can actually use

The *Available tokens* reference lists token shapes with placeholders (`{meta:field}`, `{term:taxonomy}`, `{date_year:field}`), so an author has to know their own field names and taxonomy slugs and type them in. Offer the concrete tokens for the post types the rule is scoped to, ready to click and copy.

Detail home: none yet.

Progress: Not started. Raised while moving the reference's intro text out of the accordion title (unreleased, FW-4 branch).

Open:

- **Where it lives.** The reference is one shared block above both rule types' list, but the useful set depends on a rule's own *Post types*, so a per-rule generated list (or a picker that inserts into the pattern field) is a different surface from the shared table. Click-to-copy is already in place; whether to add click-to-insert depends on what Wireframe offers (see FW-23).
- **What counts as available.** Registered taxonomies for the rule's post types, ACF fields on their field groups (including repeater subfields, which a field-from-pattern rule can already target), and plain meta keys seen in use. Which of those are worth enumerating on a site with many fields is the real question.
- **Date fields.** One date field yields several tokens (`{date_year:}`, `{date_month:}`, …), so the list needs grouping, not one row per token.

Blocked by: —  •  Interacts with: FW-4 (closed), FW-23

#### FW-73 — Pick the rule type at Add time, then fix it

On both ordered rule lists the **Rule type** select stays editable after a row is configured, and changing it clears the settings that belonged to the old type. Replace it with a type chosen when the row is added (a menu or per-type add choices) that is fixed afterward, so a rule is added or removed, never overwritten.

Detail home: none; this row carries it. The mechanics: Wireframe's repeater has one Add button (`add_label`, `add_row`, `max_rows`) and no add-time picker, and its only `readonly` is capability-based and static per field (`AccessResolver`), so there is no "readonly once the row is saved" condition either. Hiding the select with a condition is not an option: `type` is deliberately ungated, because a condition-hidden subfield drops on save (CLAUDE.md don't #3, *The ordered rule repeaters*). One repeater per type would break the single ordered cross-type list.

Progress: Not started. Raised 2026-11-18 while reading the type-change warning on the Rule type description.

Open:

- **Upstream request.** An `add_choices` arg on the repeater whose pick seeds the new row's `type`, preferred over a `readonly_when` condition because it has one clear trigger and no "is this row configured yet?" ambiguity. Drafted by us and filed by the maintainer of this repo; build the PR only if upstream agrees (same route as FW-23 Gap A).
- **Wrong pick.** With the select fixed, the recovery is delete and re-add. Decide whether that is acceptable or the type stays editable until first save.
- **Existing rows.** Rows saved before the change keep their stored `type`; nothing to migrate, since the stored shape does not change.

Blocked by: `code:Wireframe's repeater has no add-time picker or conditional readonly`  •  Interacts with: FW-23, FW-45

---

### Infrastructure and testing

Storage backends, the vendored Wireframe, and the test harness.

#### FW-17 — CPT storage backend

Implement `Storage\CptRuleStorage` against the existing `Storage\RuleStorage` interface — a single shared CPT `bws_mc_rule` differentiated by `rule_type` meta, with per-type routing in `Storage\StorageFactory` — for a rule type that genuinely needs a list table, a draft/active lifecycle, or standard WP query power.

Detail home: [storage-model.md](storage-model.md).

Progress: **Deferred, unscheduled.** Was Phase 4; reassessed 2026-06-23, and Phase 4 became the ordered rule list instead. The blast-radius and clobber concerns CPT was originally reached for are covered by the version-token guard. Accumulation alone no longer triggers CPT — per-entity explosion is solved by indirection, not N rows. CPT remains a deferred *option* for a draft/test lifecycle, not a planned migration.

Blocked by: `decision:a rule type actually needs a draft/test lifecycle`  •  Interacts with: FW-4 (closed)

#### FW-23 — Client-side custom field types

Wireframe has no JS-side field-type *extension* API: a custom type declared via the `wp-wireframe/field_types` filter registers server-side sanitize/validate but renders as nothing in React.

Detail home: `libraries/wp-wireframe.md` in the maintainers' shared reference (private) — Gap A and Gap B mechanics, re-read against 1.1.0. The Meta Conductor use cases are FW-26 (Gap A; its two pickers are the taxonomy-first term picker and FW-5's type-matched copy target), FW-31 (Gap B) and AJAX typeahead selects for large datasets (Gap A, theoretical: static boot-time enumeration holds, and no rule type is at that scale).

Progress: **Partially unblocked in 1.0.6.** Its `action` field is a built-in escape hatch for the button case — a real React button that posts in-flight form values to a server hook and returns `{status, message, html}` — so the button case no longer needs the extension API. Page-level Preview and bulk Apply are implementable now via `action` on the FW-16 page. **Still open in 1.1.0** (2026-10-12): the release added no JS field registry. **The fork-release path is retired** (2026-10-12): from 1.1.0 the newest bundled Wireframe on a site serves every plugin's classes, so a fork shipped in our `vendor/` either loses to a newer upstream copy in another plugin — and our custom types silently render nothing — or overrides every other plugin's Wireframe.

Open: two gaps, both upstream.

- **Gap A — no JS field-type extension API (the root).** An additive registry plus `registerFieldType()` over the three `customEditComponents[type]` read sites. Next step: an upstream issue proposing it, drafted by us and filed by the maintainer of this repo; build the PR only if upstream agrees.
- **Gap B — the `action` field has no repeater-row context.** Filed as [wp-wireframe#39](https://github.com/tdrayson/wp-wireframe/issues/39) (2026-09-23): an optional request `context` carrying both row identity and action continuation — the latter is what would retire FW-33. FW-16 ships without it; the in-row entry point it would enable is FW-31.

Blocked by: —  •  Interacts with: FW-5 (closed), FW-16 (closed), FW-20, FW-26, FW-31, FW-33, FW-45, FW-50, FW-60

#### FW-27 — PHPUnit harness, starting with the snapshot label helpers

The repo's gates are plain-PHP `tests/verify-*.php` scripts run on bare host PHP, deliberately carrying no dev dependency. `WireframeBootstrap`'s `snapshot_*_labels` methods are the best first PHPUnit candidates in the codebase: static, pure `array → array`, hooked on `wp-wireframe/save/payload`, and load-bearing — they are what makes a collapsed repeater row readable instead of "Row 1".

Detail home: none. Carved out of #53 §7, from the PR #19 review; the issue that framed it was #68.

Progress: Not started. Partial coverage exists today from `verify-config-helpers.php` and `verify-propagation-labels.php`, but both assert on source strings and mappings rather than exercising the transform over real payload shapes.

Open:

- **The gap that matters** is the malformed or partially-populated payload. A condition-hidden subfield is *dropped* from the save payload server-side, so an absent subfield is the normal case, not an edge case — happy-path assertions do not catch a helper that fatals or silently blanks a title when one is missing.
- **Three decisions before any code:** whether PHPUnit runs in CI alongside the plain-PHP gates (`static-gates.yml`) or stays local-only; whether WP calls are stubbed or a WP test bootstrap is pulled in (the former keeps the suite runnable on bare host PHP like the existing harnesses, the latter is a far heavier dependency); and whether the plain-PHP harnesses stay — they should, since several are *source-inspection* checks that PHPUnit fits poorly.
- **Scope when it lands:** `require-dev` on PHPUnit plus a `/tests export-ignore` check so nothing new reaches the ZIP. Note the helpers are no longer uniform — four of the five now read the unified repeater's rows, while `snapshot_claim_override_labels` still reads the General tab's per-taxonomy default; fixtures must reflect that split rather than assume one shape.

Blocked by: —  •  Interacts with: FW-20, FW-77 (closed)

#### FW-45 — Assess Wireframe 1.1 features

Wireframe 1.1.0 added features nothing here uses yet. Weigh each against a real need; one that is chosen splits into its own row.

Detail home: none. Raised by the upgrade to Wireframe 1.1.0.

Progress: Not started. The upgrade itself adopted nothing, by decision.

Open:

- **The JSON Schema (or the config linter) as an H-gate.** Upstream ships two checks. The runtime `ConfigValidator` (under `WP_DEBUG`) ran clean over both of our pages on the testbed at the upgrade, but it does not check condition operators. An unknown one such as `'=='` evaluates false and silently drops its subfield on every save, and the linter reports nothing (measured on 1.1.0). The shipped `schema/config.schema.json` does list the valid operators, so a host-PHP gate that checks our configs against the schema would catch that trap, along with other config mistakes the hand-written H11/H12 maps miss. Prefer the schema over the linter.
- **`can_save` on the Apply page.** Its rule choice and limit persist as settings, though a run keeps the limit it started with. Is the Save button there meaningful?
- **`header_actions`** — would the collision check or diagnostics read better as a header button?
- **`download` payloads and table CSV export** — e.g. a collision report or diagnostics export.

Blocked by: —  •  Interacts with: FW-16 (closed), FW-23

#### FW-64 — Retire the `bws_taxonomy_manager*` prefix

The plugin descends from the long-retired BWS Taxonomy Manager and still carries that name in its runtime surface: the cron hook `bws_taxonomy_manager_cleanup`, the transients `bws_taxonomy_manager_activated` and `_warnings`, the cache group `bws_taxonomy_manager`, the `bws_taxonomy_manager_*` functions in `meta-conductor.php`, and the `TaxonomyManager` class. Rename them to the plugin's own prefix. The legacy options `bws_taxonomy_manager_settings` and `_version` are already deleted on uninstall and read only by Diagnostics, so they need a look, not a rename.

Detail home: none; this row carries it.

Progress: Not started. Raised in the 2026-11-12 FW-63 grilling session, which left the cron hook alone so the id rename stays mechanical.

Open: nothing schedules or listens on the cron hook since FW-3 ticket 03; the version-change, deactivate and uninstall routines in `meta-conductor.php` clear it, and nothing needs rescheduling; FW-3's own sweep (ticket 08) is a separate hook. The transients expire on their own. Whether `TaxonomyManager` is renamed with the rest or kept, since it is the handler wiring and not a legacy-named surface a user can see.

Blocked by: —  •  Interacts with: FW-3 (closed), FW-63 (closed), FW-80

#### FW-78 — Lint the future-work tracker's mechanical rules

The *Maintenance* rules for this file that a script can check — id order within a section, `Interacts with:` recorded on both sides, ids never reused, typed `Blocked by:` — are enforced by hand. A script beside the citation guard, run in the same CI job with a planted-violation self-test, would catch them.

Detail home: `.scratch/retro-2026-12-04/handoff.md` §B.

Progress: Not started. Raised in the 2026-12-04 FW-3 retro.

Open: the file already has one ordering exception (FW-75 sits among lower ids under Rule types); fix it or exempt it, and settle whether the rule is strict id order or "append at the end of the section".

Blocked by: —  •  Interacts with: FW-77 (closed)

---

## Closed / retired

Shipped or cut items retire here, densely — a closed item is read in bulk and never worked, so the table beats a heading block. **Ids are never reused.**

| Id | Item | Outcome | Landed / detail home |
|---|---|---|---|
| FW-2 | Cross-type parent/child propagation | It fought WP's type-scoped parent UI, and nothing is left to build: FW-61's merged term rule gates a parent relationship only on the receiving post's type, so it already tolerates a cross-type parent if FW-1 ever creates one, and the "terms across types" case is the ACF relationship. | Retired 2026-11-11 |
| FW-3 | Temporal rule: terms from where "now" sits against a post's dates | The Date Window rule grew in place into *Set terms from dates* (stored type `terms_from_date_window`, no migration): before / during / after tagging from dates typed on the rule or read from each post, with its own cron sweep. The model decision and its rejected alternatives are in [storage-model.md → Temporal rule model](storage-model.md#temporal-rule-model). Left out: a post-status effect ([FW-76](#fw-76--set-post-status-from-a-temporal-phase)), one term from several windows ([FW-79](#fw-79--apply-a-term-while-any-of-several-date-windows-is-open)), the free action builder and sub-hourly sweeps (no row until wanted). | Unreleased, branch `feature/temporal-rule`, 2026-12-07; [design-history/temporal-rule.md](design-history/temporal-rule.md) |
| FW-4 | `field_transformation_rules`: Computed Field Output | A *Computed field* row in `format_rules` writes a pattern into an ACF field by key — post-level, or one subfield across every row of a repeater from that row's siblings — through `FormatDispatcher::write_fields()` on the `$data` seam, with `text()` / `html()` output policies. It composes by list order with title/slug rules and joins the collision check, the preview and *Apply to Existing Posts*. No pre-write phase was reintroduced ([architecture.md → Field effects ride the `$data` seam](architecture.md#field-effects-ride-the-data-seam)). Left out of v1: FW-46, FW-47, FW-49; format transforms stay in site PHP. | [#80](https://github.com/davidofchatham/meta-conductor/pull/80), 2026-10-22; [design-history/field-transformation.md](design-history/field-transformation.md) |
| FW-5 | Set a field from a related post: copy a field value across a relationship | The new `field_from_related_post` type, authored in the Auto-Set & Restrict list (`term_rules`) and run by the format pass ([architecture.md → A list is not a pass](architecture.md#a-list-is-not-a-pass)), copies a field, or one whole ACF field group, raw (arrays, post IDs, images and repeaters survive) from a post's parent or from a post an ACF relationship / post-object field names, under an Owning, Contributing (default) or Deferring claim per field slot. A plain meta key works as source or target; a name that matches an ACF field routes through ACF, and a `_`-prefixed key is refused (`Core\MetaWriter`, the helper FW-46 reuses). `FormatDispatcher::write_fields()` stayed the one write site, widened to raw values, a strict unchanged check and a plain-meta branch. The prefactor changed live behavior: `Relationships\SourceGate` encodes "a source failing the status gate is absent, and zero eligible sources skips unless this row captured a sever", so an Owning ACF *Set terms from a related post* row whose sources are all drafts now keeps its terms (CHANGELOG *Changed* and a readme upgrade note). Both related-post handlers share `Handlers\AcfSeverCapture` and `ConfigHelpers::acf_relationship_subfields()`. `fan_out()` widened to the rule's dependents (invariant 18); collisions treat the target as a scalar, a Deferring copy at low severity. Known limit: the *Copy into* picker is a static list, so a type-mismatched target is refused at run time until [FW-26](#fw-26--dependent-pickers-options-filtered-by-a-sibling-value)'s dependent picker lands. Follow-ups: [FW-71](#fw-71--clear-on-detach-an-owning-option-for-relationship-rules); repeater-subfield targets get a row when a use case appears. | [#91](https://github.com/davidofchatham/meta-conductor/pull/91), 2026-11-17, unreleased; [design-history/field-from-related-post.md](design-history/field-from-related-post.md) |
| FW-14 | Rule-type renaming on the domain axes | Released in 0.11.0 with FW-61 and FW-63. A rule-type name is **Verb effect from basis** with nothing after it, so one string no longer conflates basis, effect target and claim: *Set* is the verb for any rule that writes a value, *Restrict* for the restricting claim, which writes nothing and has no "from". Each descriptor's `label()` is the single rename site, and the text after the old dash is gone. UI vocabulary only; the stored ids followed in FW-63, and FW-61 and FW-5 mint their own types on final ids. The grammar and the rejected alternatives live in [CONTEXT.md](../CONTEXT.md) → *Rule type*. Label table: CHANGELOG 0.11.0. | [#87](https://github.com/davidofchatham/meta-conductor/pull/87), 2026-11-11 |
| FW-16 | Apply rules to existing posts | Added the *Apply to Existing Posts* page: a bulk run is a full ordered pass over the chosen rule's reach, and a disabled rule can run once. Data Conversion and `includes/support/` were deleted. Deferred parts are still open as FW-31 (in-row buttons), FW-32 (term dry run) and FW-33 (background runs); Copy / Map return as rule types through FW-4. | [#75](https://github.com/davidofchatham/meta-conductor/pull/75), 2026-09-24; [design-history/apply-existing.md](design-history/apply-existing.md) |
| FW-18 | Text-domain string sweep | The row survived the 2026-09-11 migration describing work already done. Every `__()` / `_e()` / `_x()` / `_n()` call site now passes `'meta-conductor'`; `'bws-meta-manager'` survives only as the Composer package name in `vendor/`. The *conversion* subsystem's identifiers (JS object, cron / AJAX / transient names) were never part of this row — they were the 2b remainder, closed by deletion with the Data Conversion page in FW-16. | 0.7.0, [#48](https://github.com/davidofchatham/meta-conductor/pull/48) |
| FW-22 | Subfield conditional visibility | Every description-text workaround for a conditional subfield became a real show/hide `conditions` gate: the ordered rule lists gate each type's own subfields on `type` (0.8.0), a trigger-term rule's two pickers on its *Trigger* radio, and a title & slug rule's slug mode and collision placement on their sibling text field holding a value (`ConfigHelpers::NOT_EMPTY`). A gate drops a hidden value on save, which each conversion states in the CHANGELOG. | [#93](https://github.com/davidofchatham/meta-conductor/pull/93); [architecture.md → The ordered rule repeaters](architecture.md#the-ordered-rule-repeaters) |
| FW-29 | `trigger_term_id`'s `int[]` invariant is declared but not enforced | **Settled by FW-39's storage PR** (`rule-type-descriptor/01`, branch `claude/storage-projection-39`): yes, `normalize_rule_shape()` is the guaranteed boundary. Checkbox gates arrive as slug lists, `target_term_id` as `int`, `trigger_term_id` / `filter_terms` as `int[]`; every consumer re-decode and re-cast is deleted, checkbox decoding moved out of `ConfigHelpers` into storage, and H10 asserts the shape for every rule type. | FW-39's storage PR ([#76](https://github.com/davidofchatham/meta-conductor/pull/76)) |
| FW-37 | What a date-window rule's filter scopes | Settled as a **gate**, not a condition: a post outside `filter_taxonomies` / `filter_terms` is never touched, neither applied to nor removed from, and the cron selection skips it ([CONTEXT.md](../CONTEXT.md) → *Filter gate*). A post that leaves the filter mid-window keeps the term, as with `post_status`. The same change made a malformed window (missing or unparseable date, reversed range) inert. | Unreleased, branch `fix/date-window-filter-gate`; sweep `sweep-fw37-date-window.php` (matrix §6j–§6m) |
| FW-39 | Rule-type descriptor + canonical storage projection | #76 made storage's read projection the guaranteed canonical rule shape and deleted the pre-0.8.0 migrations behind an admin notice; #77 gave each rule type one descriptor in `RuleTypes\Registry`, the only place rule types are listed. The review candidates it left out are FW-40, FW-41, FW-42, FW-43 and FW-5's graph split. | [#76](https://github.com/davidofchatham/meta-conductor/pull/76) and [#77](https://github.com/davidofchatham/meta-conductor/pull/77), 2026-09-26, 2026-09-28; [design-history/rule-type-descriptor.md](design-history/rule-type-descriptor.md) |
| FW-40 | Extract the token engine from TitleSlugHandler | The pattern engine moved into `Tokens\` ([architecture.md → Token engine](architecture.md#token-engine)); title and slug output is pinned byte-for-byte by a golden table under H17. Date tokens now parse in site time (CHANGELOG *Fixed*). Left for FW-4: the ACF-row source (the `text()` / `html()` output policies are built). | [#78](https://github.com/davidofchatham/meta-conductor/pull/78), 2026-09-28; [design-history/token-engine.md](design-history/token-engine.md) |
| FW-42 | Fold the ACF write queue into the dispatcher's queue | `Core\AcfWriteQueue` is deleted. `TermDispatcher` marks a post dirty straight from `acf/update_value` (`on_acf_update_value()`), keeping the positive-integer target gate and a write-time read of `meta_conductor_acf_reapply_enabled`; the pending set, the save-hook claim, `FLUSH_CAP` (inert since #60, as it only moved marks) and the p10 `shutdown` flush went with it. A mark under the term or the format pass lock for the same post is dropped, so a pass's own ACF write no longer costs a second pass, and `FormatDispatcher::write_fields()` lost its scoped hold on the off switch, which had also hidden ACF's bidirectional write to the other post. The Admin Columns v7 bridge calls `drain_post()`. H8's guards moved into H13; `sweep-fw42-acf-trigger.php` covers the trigger on the testbed. Invariant: [architecture.md](architecture.md) invariant 14. | [#101](https://github.com/davidofchatham/meta-conductor/pull/101) |
| FW-43 | Delete the dead `TaxonomyManager` and handler surface | Deleted the four `wp_ajax_bws_*` endpoints and their level-restriction preview helpers, the dashboard-era `get_handlers_summary` / `get_plugin_status` / `check_system_requirements` / `get_handlers()` / `add_admin_menu`, the handler-side `get_rules_summary` / `get_active_rules` / `get_upcoming_rules` / `preview_changes`, the tracked `admin.js~` / `admin.css~` backups, and `reapply_for_post` with the `AcfWriteQueue` handler loop and constructor argument it fed. `TaxonomyManager` is now the composition root: handler construction, dispatcher wiring, the cleanup cron and the Admin Columns flush. | [#84](https://github.com/davidofchatham/meta-conductor/pull/84), 2026-11-05 |
| FW-44 | Orphaned separators around empty tokens | With FW-4. `Tokens\TokenEngine` drops the punctuation around a middle or bracketed empty token, porting the rules (not the code) of the `{{join}}` tag's template mode; edge gaps keep the old reading. No gate: existing titles correct on their next format pass (CHANGELOG *Changed*). The golden table was regenerated deliberately. | [#80](https://github.com/davidofchatham/meta-conductor/pull/80), 2026-10-22; [design-history/field-transformation.md](design-history/field-transformation.md) → *Separator cleanup* |
| FW-48 | Retire this repo's ADRs into the architecture anchors | Each ADR's decision and rejected alternatives moved to the anchor that owns the code fact: [architecture.md](architecture.md) invariants 17–19, *The ordered rule repeaters* and *Effect-kind rule lists*, the [CONTEXT.md](../CONTEXT.md) *Claim* and *Jurisdiction* entries, and the FW-3 row (since moved to [storage-model.md](storage-model.md#temporal-rule-model)). `docs/adr/` is now a redirect map with the bar for any future ADR; live citations were repointed to the anchors. | [#82](https://github.com/davidofchatham/meta-conductor/pull/82), 2026-11-02 |
| FW-51 | Flat URLs for hierarchical post types, and a general slug disambiguation ladder | Collision avoidance on the title/slug rule is an ordered ladder of rung tokens (`slug_escalation` + `escalation_placement`, replacing `date_escalation` and `date_field`) walked by the pure `SlugLadder`, with `{mod_*}` and `{parent:slug}` tokens added to the engine; a one-shot upgrade rewrites stored rows. A `flat_urls` option serves a hierarchical type's posts at `/base/child/` through a `request` filter and `post_type_link`, makes `post_name` unique per type with reserved names numbered, 301s the nested form only when its ancestor chain matches, and raises an advisory notice for existing duplicate names. Read-time hooks are a descriptor fact (`runtime_hooks()`, [architecture.md invariant 20](architecture.md)). Spec and decision record: [design-history/flat-urls-slug-ladder.md](design-history/flat-urls-slug-ladder.md). Left out, additive if wanted: a slot token and a "don't splice dates" toggle for mid-slug placement; a whole-chain `{ancestors:slug}` token for types deeper than one level; slug-rename redirects on hierarchical types stay FW-36. The title/slug split is FW-52. | [#81](https://github.com/davidofchatham/meta-conductor/pull/81), 2026-11-02 |
| FW-53 | `user_based_rules` edit-scope: edit only posts holding your terms | Deny-only scoping needed an Editor role to reach other people's posts, which left untagged posts, other post types and the rest of the role open; the strict variant locked users out of their legacy untagged posts. FW-55 grants access instead of restricting it. | Retired 2026-11-03, superseded by [FW-55](#fw-55--set-terms-from-the-acting-user-term-granted-edit-access) |
| FW-56 | Multiple taxonomies per rule | A row of a type that reads the shared `taxonomy` field may name a list; `project_kind_rules()` expands it to one scalar row per taxonomy on read, so no handler sees an array ([architecture.md → A row names several taxonomies](architecture.md#a-row-names-several-taxonomies-fw-56)). The Apply page offers one entry per stored row, and a stored scalar is rewritten as a one-element list on admin load because the multi-select would otherwise blank it on the next save. FW-57 inherits the stored-row choice; FW-59 still owns exact-duplicate detection. | [#86](https://github.com/davidofchatham/meta-conductor/pull/86), 2026-11-11 |
| FW-61 | Set terms from a related post: merge propagation and Related Post Terms | Ships in one release with FW-14 and FW-63, with no tag between them. `propagation` and `related_post_terms` are one rule type, `terms_from_related_post`, whose **relationship** option is `parent` or `acf`. The relationship graph (holder, direction, dependents, sources, the reverse-lookup tiers, the sever capture) left the old ACF handler for a `Relationships\` module with a parent and an ACF implementation ([architecture.md → The relationship module](architecture.md#the-relationship-module)). `post_types` scopes the receiving post for both relationships; the parent is gated on `post_status` only. One `conflict_handling` claim replaces `keep_in_sync` (`true` → `replace`, `false` or absent → `merge`), and Deferring is new on ACF rows. ACF rows now read and write the taxonomy mirror fields as well as the native store. `Storage\RelatedPostMergeMigration` rewrites both old types in place from `check_version()` on `admin_init`, behind its own schema flag, order and whole field references kept, the claim key rewritten and `relationship` added; there is no read-time fallback. **The migration, its harness and its flag option are deleted one minor release after it ships.** Checked by the full testbed sweep list before and after (identical results except the config round-trip sweep, which asserts the new type's visibility, and a new mirror-field sweep) and by a dev swap on the Site H clone (seven rows converted in place, field references whole, rules apply, rolled back with `--live`). Follow-ups: [FW-65](#fw-65--move-the-hierarchy-and-trigger-term-rules-onto-the-relationship-module), [FW-66](#fw-66--unify-removal-across-relationships). | [#89](https://github.com/davidofchatham/meta-conductor/pull/89), 2026-11-13; [design-history/related-post-terms-merge.md](design-history/related-post-terms-merge.md) |
| FW-62 | Cross-post tokens for pattern rules | Title/slug and field-from-pattern rules read another post through two relation prefixes in `Tokens\TokenEngine`: `{parent:<inner>}` through the parent relationship and `{refs:<field>:<inner>}` through an ACF Relationship or Post Object field (first related post, in field order, holding a scalar value; trashed posts skipped). `<inner>` is any unprefixed token plus a prefix-only `{slug}`; one hop; `{parent:slug}` output unchanged. `TokenSourceInterface` gained one read, `related()`. The format pass gained `fan_out()` ([architecture.md](architecture.md) invariant 18): with an enabled `{parent:…}` rule, a saved post queues its children of the covered post types, so grandchildren follow; it declares and never writes. `refs` is pull-only. Pinned by H13 and H17 contract cases and three testbed sweeps. Follow-ups: FW-67 (closed), [FW-68](#fw-68--fan-out-and-reverse-direction-for-refs-tokens), [FW-69](#fw-69--cross-post-tokens-in-repeater-row-patterns); FW-5 widens the fan-out hook. | [#90](https://github.com/davidofchatham/meta-conductor/pull/90), 2026-11-13, unreleased; [design-history/cross-post-tokens.md](design-history/cross-post-tokens.md) |
| FW-67 | Source status gate for cross-post tokens | `{parent:…}` (the bare `{parent:slug}` included) and `{refs:…}` read only a PUBLISHED related post. A draft, pending, scheduled, private or trashed one is a held-back source: `PostTokenSource::related()` answers a `GatedTokenSource` (a null object, so the six-method interface H17 pins is unchanged), its tokens render empty, and `refs` reads the first published member. `TokenEngine::all_gated()` skips a pattern whose every token is held back, per pattern in a title & slug rule: the title, slug or field keeps its value. Fixed publish-only behavior, no per-rule list; empty or unset own tokens keep their old behavior (the question that left is FW-74). A `refs` receiver is not updated when its source publishes (FW-68). | [#94](https://github.com/davidofchatham/meta-conductor/pull/94), 2026-11-18, unreleased; [architecture.md](architecture.md) (Relation prefixes); [design-history/cross-post-tokens.md](design-history/cross-post-tokens.md) |
| FW-63 | Rule-type ids that read like their labels | The seven types FW-14 labels now store ids that are their label minus the leading verb, with no `_rules` suffix: `terms_from_term_hierarchy`, `terms_from_trigger_term`, `terms_from_date_window`, `restrict_term_count`, `restrict_terms_by_level`, `title_slug_from_pattern`, `field_from_pattern`. Descriptor and handler classes, their files, constants and the test and fixture names that embed an old string were renamed with them. `Storage\RuleTypeIdMigration` rewrites the stored `type` strings once, from `check_version()` on `admin_init` (so a WP-CLI call alone does not run it), behind its own schema flag, order and row bodies untouched; there is no read-time fallback, so an unmigrated row is skipped as an unknown type. **The migration, its harness and its flag option are deleted one minor release after it ships.** Checked by the full testbed sweep list before and after (same results) and by a dev swap on the Site H clone (nine `related_rules` rows converted in place, rolled back with `--live`). Left alone: helper classes, numbered sweep and test files, the cleanup cron hook (FW-64). Not covered, migrated by their own rows: `propagation` and `related_post_terms` (FW-61), FW-5's type and FW-8's, which are born on final ids. Releases together with FW-14 and FW-61. | [#88](https://github.com/davidofchatham/meta-conductor/pull/88), 2026-11-12; [design-history/rule-type-ids.md](design-history/rule-type-ids.md) |
| FW-70 | Make the mc-rules fixture posts survive a `title_slug` rename | `seed.php` stamps every manifest post with `_mc_fixture_slug` (the manifest key) and `mc_fixture_find_post()` tries the stamp first, falling back to `post_name` for a post seeded before it, so `mc_pid()` and the seed upsert survive the fixture's own rename; `verify.php` asserts the stamp and counts duplicates across stamp and name. Proven on the testbed: `sweep-fw61-mirror first` renamed `item-alpha`, `mc_pid()` still resolved it, a re-seed left one post and wrote the `post_name` back, and `mc_restore()` ran clean. Left as is: a post renamed before it was ever stamped still needs its `post_name` restored by hand once (matrix §7); core-structures posts stay looked up by name. | 2026-11-16, direct to `main` |
| FW-77 | CI runs the static gates | `scripts/run-static-gates.sh` runs every `tests/*.php` gate; CI runs it on pushes to `main` and on PRs (PHP 8.1 and 8.5) with a planted-error self-test, and the release workflow runs it before building the ZIP. No gate needed a skip. Not a required check: `main` stays unprotected so direct commits keep working. | [#96](https://github.com/davidofchatham/meta-conductor/pull/96), 2026-12-04; [static-gates.yml](../.github/workflows/static-gates.yml) |

---

## Maintenance

**Where this list comes from.** The Phase 6+ assignments of `ROADMAP.md`, retired 2026-09-24 once Phase 7 was built. Its completed-phase record is in [CHANGELOG.md](../CHANGELOG.md) and git history, its naming convention in [architecture.md](architecture.md#naming-surface), and its open items were folded into rows here. Other sources: deleted standalone plugins under `plugins-to-integrate/`, captured at deletion time so the intent was not lost; session discussion that did not fit a phase; and — since 2026-09-11 — the non-bug GitHub issues, which moved here wholesale when the split in [docs/agents/issue-tracker.md](agents/issue-tracker.md) took effect. An issue that names an item is cited as the thing that *framed* it, not as a live home: it is closed, and this file is the home now.

- **Order by id.** Items within a tracker section, and rows in Closed / retired, sit in ascending `FW-N` order. A new item goes at the end of its section; a closing row slots in by number.
- **New non-bug idea** → add a `#### FW-N` heading block under the right tracker section, using **(highest live id ∪ highest retired id) + 1**; never reuse a retired id. Put the detail in a home, not here. Don't let work exist *only* in a hidden file with no item here.
- **`Interacts with:` is recorded on both sides.** A one-sided link is invisible from the item that needed to see it. When an item ships, append ` (closed)` to its id wherever a live item's `Interacts with:` names it.
- **An item may carry a COUNT only when the count IS the deliverable.** An argument count, cited as evidence for a claim, decays into a false statement that still reads as current.
- **Cut work retires too.** A withdrawn item moves to the ledger with its outcome; a deleted item reads as an id that never existed.

**When an item becomes work in flight**, point its `Detail home:` at the spec and put the real build state in `Progress:` — do not move it to a separate section, and do not write a percentage.

**When an item ships**, move the row to [Closed / retired](#closed--retired), leave the id retired, and let [CHANGELOG.md](../CHANGELOG.md) carry the behavior delta. If it had a spec, the spec lifts into [design-history/](design-history/) at merge — see that directory's README for the contracts, in particular that an **unbuilt** plan is never lifted.

**Private paths are allowed here and nowhere else.** A `Detail home:` naming `.scratch/plans/*.md` is written as inline code rather than a link, because the path resolves for one person and a link would render as broken. Every other committed file cites an `FW-N` id instead.

<!--
Detail-home paths under `.scratch/` are gitignored and unreadable to anyone but
the author -- that is the point of this file, not a defect in it. A committed
file elsewhere in the repo must cite the FW id, never the path.
-->
