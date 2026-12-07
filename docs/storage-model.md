# Storage Model — Options vs CPT

**Source of truth + working doc for how Meta Conductor stores rules.** Tracked (human-facing).

Run every new rule type through this before implementing it. Record the decision + reasoning in the [Assignments](#assignments) table.

---

## The two stores

| | Options | CPT (`bws_mc_rule`-style) |
|---|---|---|
| Shape | rules nested in one serialized array under one `wp_options` row (per Wireframe page — see [storage boundary](#the-storage-boundary-is-the-wireframe-page)) | one post per rule, `rule_type` meta differentiates |
| Read | single autoloaded option hit — fast at low N, *faster* than CPT at low N | `WP_Query` / `get_posts`, paginates; must cache to beat options at low N |
| Write | **read-modify-write the whole blob** every save | one `wp_update_post`; siblings untouched |
| List UI | custom (Wireframe panel) | native list table free (filter by `rule_type`) |
| Edit UI | Wireframe panel | classic editor metaboxes free — **but** drags in Publish box / author / date / trash chrome |
| Concurrency | last-write-wins; **silent clobber** on overlapping saves | per-row isolation + free post-edit lock (`wp_set_post_lock`) |
| Per-rule metadata | hand-rolled | author / date / revisions / status free |

---

## Decision criteria

Choose **CPT** if any of these hold:
- Rules of this type are **authored concurrently by multiple people** (options risks silent lost-update clobber — see [concurrency](#concurrency--lost-update-clobber)).
- Rules **accumulate unboundedly** as the site grows — not bounded by taxonomy/post-type count — **AND** the varying data can't be pushed onto an entity (see [the indirection escape hatch](#the-indirection-escape-hatch)).
- Rules genuinely need a **draft/test/active lifecycle**, per-rule author/date, or individual URLs.

Choose **Options** if all of these hold:
- Single admin (or few, serial) authors the rules — no concurrent writes.
- Count is **bounded** — roughly one rule per taxonomy/post type, OR unbounded data lives in entity meta via an indirection rule.
- The rule's per-rule chrome (author, date, trash, standalone edit URL) is **unwanted**.
- A Wireframe panel listing the rules never becomes unwieldy.

**The deciding axis is concurrency + write pattern, NOT raw rule count.** A single serial author is safe on options well into the low thousands. Multiple concurrent authors are at risk even at low count.

---

## The storage boundary is the Wireframe page

Wireframe binds **one `option_key` per page** (`Wireframe\App::boot(... 'pages' => [{ 'option_key' => … }])`). Consequences:

- **Tabs are cosmetic.** All tabs on one page share one option and one save. Today all 5 tabs = one `bws_meta_conductor_settings` blob.
- **One save rewrites that page's entire blob** — all rule types on the page. Two admins editing *different* types on the same page still clobber each other.
- **The page is the unit of storage choice.** A rule type can't quietly defect to CPT mid-page — Wireframe submits the whole-page array in one REST write. Mixing stores within a page means splitting that one submit into "options write + CPT reconcile."
- **To split storage, split pages** (`option_key` per page) — there is no other Wireframe-native way.

> **⚠️ Splitting pages was considered and rejected as the answer (2026-08-13, [architecture.md → Effect-kind rule lists](architecture.md#effect-kind-rule-lists)).** The mechanics above are accurate; the conclusion drawn from them was not. A 4-page split doesn't shrink the hot blob — Auto-Set & Restrict would host 6 of 7 rule types today and 10 of 12 eventually — and cutting further would have to cut *inside* the term group, which is exactly where rules interact and therefore the one place a storage boundary is harmful. Cross-type clobber was already dead (every handler then wrote via `OptionRuleStorage::save_rule()`, a per-type merge, never a raw whole-option write; that API was deleted unused in FW-39); lost-update clobber is handled by the **version token** in the next section, which works at any page count. Outcome: **one page, three tabs**, and storage is one ordered list per **effect kind** (`term_rules`, `format_rules`). The real boundary is the effect kind, not the page.

### CPT-under-Wireframe reconcile cost

Wireframe saves the whole page array (one REST submit). To persist a page into CPT you must **diff that array against existing posts → insert new / update changed / delete removed**, every save. Options just `update_option(blob)`. CPT save path = N post writes + a reconcile pass — contained in the storage impl, but real.

---

## Concurrency — lost-update clobber

The options failure mode that matters is **not** slowness — it's **silent data loss** when two saves overlap (read blob A, read blob A, write A+x, write A+y → x lost). Fires only with **concurrent rule-authoring.**

### Standard preventions (weakest → strongest)

1. **Optimistic / version token** — store `_rev` in the blob; `save` checks the rev it loaded still matches, bumps on write, rejects stale → "reload, someone changed this." ~20 lines; degrades to a no-op when writers never collide. **The cheap insurance that keeps options.**
2. **Compare-and-swap** — write only if current stored value equals what was read. (WP `update_option` does NOT do this; wrap it.)
3. **ETag / If-Match at REST** — repeater submits the version it GET'd; server `412`s on mismatch. Needs Wireframe REST cooperation (limited client API — may not be extensible).
4. **Pessimistic lock** — lock-on-edit-open. **Free with CPT** (`wp_set_post_lock` + heartbeat "X is editing this"). Options have no equivalent; you'd build it.
5. **DB row lock / `SELECT … FOR UPDATE`** — serializes writers at the DB; only helps if data is per-row (CPT / custom table), not a single blob.
6. **Atomic per-row writes** — don't read-modify-write a blob at all; write only the changed row. This IS CPT / custom table. The blob shape is what *forces* the read-modify-write window.
7. **Single-writer / serialize** — funnel writes through one app-level lock.

**Today: single admin → no concurrent writers → none needed.** Version token (1) is the graceful upgrade if multi-author editing ever appears, no CPT required — and since the page split was abandoned, it is now the *only* planned answer here rather than a supplement to it ([architecture.md → Effect-kind rule lists](architecture.md#effect-kind-rule-lists)).

---

## The indirection escape hatch

When rules look like they'll **accumulate per-entity** (one rule per user, per author, per …), that's usually **data masquerading as config**. Don't mint N near-identical rules (`user:X → term:Y` × 24) — neither N options-array entries nor N CPT posts.

Instead:
- Put the varying value on the **entity** (user meta / ACF profile field, post meta).
- Keep **one indirection rule**: *"apply the value in each entity's field `X`."*

Result: rule count stays **O(1) in entities**; the per-entity data scales natively in `wp_usermeta` / `wp_postmeta` (indexed, one row per entity, no blob, no clobber). This dissolves the "unbounded accumulation → CPT" trigger for the whole class of per-entity rules. See [FW-8](future-work.md#fw-8--set-terms-from-the-acting-user-user-based-term-setting--restriction) for the worked example (per-user default terms).

---

## Crossover reference (single-author assumption)

| Rules per type | Options | CPT |
|---|---|---|
| < ~50 | fine | overkill |
| 50–300 | blob rewrite noticeable; concurrency risk **if** multiple editors | comfortable |
| 300+ | blob + autoload pain | clear win |

Splitting rules across more options would push the ceiling further out, but the page split that would have done so was abandoned ([architecture.md → Effect-kind rule lists](architecture.md#effect-kind-rule-lists)). The two effect-kind lists (`term_rules`, `format_rules`) share one page option, so the ceiling applies to the combined blob — with `term_rules` carrying nearly all of it.

---

## Temporal rule model

The storage shape and handler of `terms_from_date_window` are the **general** model, not a fixed before/during/after machine. A row holds up to two **boundaries** and a list of **actions** (`actions[]`), each applying one term in one **phase**, optionally narrowed by an **offset** from a boundary and optionally **superseding** other terms; one **fallback duration** per rule derives a missing boundary. The settings UI writes only a constrained subset (the seven fixed slots); `TermsFromDateWindowHandler::canonical()` expands each slot to a phase and an interval. A later free action builder adds a custom slot over the same stored `actions[]`, so it needs no migration. The cost is handler logic (within-phase supersedes, phase reconciliation) that only part of the shipped UI exercises. Storage is Options, normalized by that read adapter, with no dot-notation. Two such rules naming one term over overlapping post types may fight, which is a collision ([architecture.md](architecture.md) invariant 19).

**Rejected:** a fixed 3-state model with a migration later (migrating live user data is the expensive, error-prone path); deferring about-to-start / about-to-end to the builder (drops a feature wanted now); provenance (architecture.md invariant 19, *Rejected: provenance*).

---

## Assignments

> Document the storage decision + reasoning here before implementing any new rule type.

| Rule Type | Storage | Reasoning |
|-----------|---------|-----------|
| `terms_from_term_hierarchy` | Options | Behavior toggle per taxonomy; bounded; single author |
| `terms_from_related_post` | Options | One row type for both relationships (parent post, ACF field): claim, post types and, for ACF, a field reference; bounded |
| `terms_from_trigger_term` | Options | Cross-taxonomy config; bounded |
| `restrict_terms_by_level` | Options | One per taxonomy max |
| FW-1 ACF post relationship rule *(planned)* | Options | Parent/child relationship config; bounded |
| `title_slug_from_pattern` | Options *(reassess)* | Named patterns per post type; *can* accumulate, but single-author + bounded-in-practice. Prior ROADMAP marked CPT/Phase-4 — **re-open**: no concurrent authoring; blast radius covered by the version token, not by a page split. CPT only if a real draft/test lifecycle is wanted. |
| `terms_from_date_window` | Options | A row type in `term_rules` with a nested `actions` repeater; per-post dates live on the posts, so rule count stays bounded. See [Temporal rule model](#temporal-rule-model). |
| `field_from_pattern` | **Options** (a row type in `format_rules`) | Computed-field recipes; bounded per site, single author, no draft/test lifecycle. A CPT's entity chrome buys nothing here, and the ordered list is what lets a title rule read a field rule's output. |
| FW-8 Set terms from the acting user *(planned; UBT)* | **Options** | **Changed from CPT.** Role/user = *target*, not owner → single author, no concurrent writes. Per-user explosion solved by [indirection](#the-indirection-escape-hatch) (profile field + one rule), not N rules. CPT's entity chrome (author/date/trash) explicitly unwanted. Wireframe panel preferred over CPT editor. See [FW-8](future-work.md#fw-8--set-terms-from-the-acting-user-user-based-term-setting--restriction). |

**As of Phase 4, the row above is not the unit of storage.** Rules are stored as one ordered list per **effect kind** — `term_rules` and `format_rules` — with each row carrying its own `type`. The per-type reasoning still governs *whether a type belongs in Options at all*; it no longer implies a per-type array. See [architecture.md → Effect-kind rule lists](architecture.md#effect-kind-rule-lists).

Since **#66** the kind lists are the *only* stored shape, which changes the mechanics two sections up in one way worth naming: `save_rule()` stopped being a **per-type merge** — it resolved the rule's position inside a **cross-type** list and rewrote the whole option — and FW-39 then deleted it unused, so the settings page is the only writer. Write isolation between rule types is therefore no longer a property of the storage call — it is a property of the settings page submitting one blob, which is what the version token already covers. Nothing above changes as a conclusion; only the mechanism it rested on.

---

## Change log

- **2026-06-23** — Initial doc. Reassessed UBT (CPT→Options) and flagged title_slug/time_based for re-open, based on: target-not-owner access pattern, indirection escape hatch, Wireframe page = storage boundary, page-split as cheap write-isolation. Supersedes the inline ROADMAP framework (now a pointer).
- **2026-09-02** — #66 made the two kind lists the only stored shape, retiring the seven per-type arrays. `save_rule()` stopped being a per-type merge (it now rewrites the whole option around a position in a cross-type list), so per-type write isolation is no longer a storage-call property. The page-as-storage-boundary mechanics and the version-token conclusion are unaffected.
- **2026-08-13** — Page-split retracted as the write-isolation mechanism ([architecture.md → Effect-kind rule lists](architecture.md#effect-kind-rule-lists)): it doesn't shrink the hot blob, and cutting deeper would cut through the group where rules interact. The storage boundary is the **effect kind**, not the page — one ordered list per kind, one page, three tabs. Lost-update clobber → version token. The Wireframe one-option-per-page mechanics recorded above remain accurate.
