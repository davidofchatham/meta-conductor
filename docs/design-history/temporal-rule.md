# FW-3: Temporal rule

> **Design history lifted 2026-12-07 from the private spec file. Never corrected.** This is the build contract and settled-decision record for the temporal rule (stored type `terms_from_date_window`). It is **not** documentation of shipped code: see [CONTEXT.md](../../CONTEXT.md) (*Temporal Rule*), [architecture.md](../architecture.md) (invariants 17 and 19), [storage-model.md](../storage-model.md#temporal-rule-model), [readme.txt](../../readme.txt), and [CHANGELOG.md](../../CHANGELOG.md) for the behavior delta.

Build notes, recorded at lift: the admin label is *Set terms from dates* and the sweep is `Core\TemporalSweep`. The sweep probes no boundary format: SQL ranges each stored value it can compare and keeps every other non-empty one for parsing. A rule with no post types listed is swept over public post types only, though a save applies it to any type. Any offset puts a rule in the hourly tier, as does a lone date whose other end is derived in minutes or hours. One key-disjointness case is accepted unreported: a post holding dates under both rules' keys (FW-79).

Tracker row: FW-3. Design record: the FW-3 scoping plan (grill closed 2026-12-04) and the Temporal Rule section of CONTEXT.md, whose vocabulary this spec uses throughout. Shared date-and-time rules, vectors version 2.

## Problem Statement

A site author who runs events, courses, offers or seasons wants posts tagged by where "now" sits relative to their dates: *Upcoming* before an event, *On now* while it runs, *Past* after it, and finer tags such as *Starting soon* or *Last chance* near the edges. Today the only tool is the Date Window rule, which is binary (in-window applies one term, out-of-window removes it), takes one fixed date-only window typed on the rule, and so cannot follow each post's own dates. Authors whose dates live on the post — an ACF date field, or Pie Calendar's event meta — have no rule at all and hand-maintain the tags, which drift the moment an event passes. Even the existing rule has a hole: nothing re-evaluates a post when a window *opens*, so a post gains the term only when someone happens to save it.

## Solution

The Date Window rule type grows, in place, into the **Temporal rule**. A rule row has up to two **boundaries** (start, end), each typed on the rule or read per-post from an ACF field or a plain meta key, with optional time-of-day, all in **site time**. A list of **actions**, each tied to one **phase** (before / during / after) and optionally narrowed by an **offset** to a window near a boundary, says which term applies when. A **supersedes** list on an action lets a finer action displace a coarser one (*Starting soon* displaces *Upcoming*). The rule **owns** its **phase term-space**: on every evaluation it reconciles the post to its active phase, adding wanted terms and removing any other term it names, with no provenance. A **Pie Calendar preset** fills in the field keys and the all-day flag; other calendar plugins can register their own. The rule re-evaluates on save and on its own cron sweep, which catches windows opening as well as closing, hourly or daily depending on what the rule needs.

## User Stories

1. As a site author, I want to tag events *Upcoming*, *On now* and *Past* from one rule, so that I stop maintaining three rules or hand tags.
2. As a site author, I want each post's phase computed from that post's own date fields, so that one rule serves every event on the site.
3. As a site author, I want to type a fixed start and end on the rule, so that a site-wide season or sale still works without per-post fields.
4. As a site author, I want to give a typed boundary a time of day, so that a sale ending at 17:00 stops at 17:00.
5. As a site author, I want a date with no time to mean the whole day, so that an event ending on the 15th is still *On now* all of the 15th.
6. As a site author, I want a boundary with a time to switch phase exactly at that time, so that an event starting at 19:00 is *On now* from 19:00:00.
7. As a site author, I want to read boundaries from an ACF date or date-time field, so that the field type decides whether the value is a whole day or a moment.
8. As a site author, I want to read a boundary from a plain meta key, so that data from plugins without ACF still works.
9. As a site author using Pie Calendar, I want to pick a Pie Calendar preset, so that its start, end, all-day and is-event keys are used without my typing them.
10. As a site author using Pie Calendar, I want all-day events to cover their whole days, so that an all-day event's stored 00:00 time does not end it at the start of its last day.
11. As a site author, I want only posts flagged as events by Pie Calendar to be considered when I use its preset, so that ordinary posts with stray meta are left alone.
12. As a site author, I want to say what happens when a post has a start but no end (or an end but no start), so that half-filled events behave predictably.
13. As a site author choosing *derive*, I want the missing boundary computed from a fallback duration, so that an event with only a start still gets a *during* phase of a sensible length.
14. As a site author choosing *collapse*, I want a post with one date treated as a single-date rule, so that a date-only event day is still *during* on that day.
15. As a site author, I want a post with no usable date at all to be left untouched, so that the rule never strips or adds tags based on a guess.
16. As a site author, I want an *about-to-start* action that applies N minutes, hours or days before start, so that I can show *Starting soon*.
17. As a site author, I want *just-started*, *about-to-end* and *just-ended* actions too, so that I can tag *Just opened*, *Last chance* and *Just ended*.
18. As a site author, I want an offset in days to mean calendar days, so that "1 day before" lands at the same clock time across a daylight-saving change.
19. As a site author, I want a *Starting soon* action to displace *Upcoming* while it is active, so that a post does not carry both.
20. As a site author, I want to choose "This phase's main terms" as what an action displaces, so that I do not have to re-pick the phase term on every action.
21. As a site author, I want a displacing action to leave my other terms alone, so that a *Current* tag I apply in both before and during survives *Starting soon*.
22. As a site author, I want to apply the same term in two phases by adding it to both, so that "not over yet" (before + during) is expressible.
23. As a site author, I want terms the rule names but does not currently want removed, even if an editor added them by hand, so that tags are always correct for the phase.
24. As a site author, I want terms the rule does not name left alone, so that unrelated tags are never touched.
25. As a site author, I want to filter which posts a rule considers by post type, post status and taxonomy/term filter, so that the rule stays scoped.
26. As a site author, I want a post that leaves the filter to be left as is, so that narrowing a rule never mass-removes tags.
27. As a site author, I want a rule with a malformed typed date to do nothing, so that an authoring slip never strips tags site-wide.
28. As a site author, I want the rule to re-evaluate a post as soon as I save it, so that changing an event's date retags it immediately.
29. As a site author, I want posts to change phase without anyone saving them, so that *Upcoming* becomes *On now* on its own.
30. As a site author, I want a window *opening* to be caught by the sweep, so that a sale term appears on time without a save.
31. As a site author, I want date-only rules swept daily and time-bearing or offset rules hourly, so that the site does no more work than the rule needs.
32. As a site author, I want help text to warn when an offset is shorter than the sweep cadence, so that I know a 15-minute window may be missed.
33. As a site author, I want help text to tell me a *during* action never fires on a lone date-time boundary, so that I do not wait for a tag that cannot come.
34. As a site author, I want to be warned when two actions displace each other's terms, so that I notice both terms vanishing.
35. As a site author, I want the collision notice to stay quiet for two rules reading different date fields, so that I am not warned about rules that never meet.
36. As a site author, I want the collision notice to warn when two typed-date rules share a term, so that I order them deliberately.
37. As a site author, I want the rule's fields grouped as Source, When and Effect, so that the form reads in the order I think.
38. As a site author, I want only the fields that apply to my choices shown (time only for typed, offset only for offset slots, fallback only under derive), so that the form stays short.
39. As a site author, I want to run the rule over existing posts from the Apply page, so that a new rule retags past content once.
40. As a site editor, I want an event's tags to follow its dates with no action from me, so that I only maintain dates.
41. As a site editor, I want a manual phase tag I add to be corrected at the next evaluation, so that the site never shows a wrong phase.
42. As a site visitor, I want listings filtered by *Upcoming* or *On now* to be accurate, so that I do not see past events as current.
43. As a site owner whose server and site timezones differ, I want phases computed in the site's timezone, so that tags do not flip hours early or late.
44. As a developer of a calendar plugin, I want to register a source preset through a filter, so that my users get the same one-click setup as Pie Calendar.
45. As a developer, I want a preset to declare whether its values are dates or date-times, so that whole-day and instant rules apply correctly.
46. As a site owner on a low-traffic site, I want the sweep to cap how many posts it processes per run and continue next run, so that cron never times out.
47. As a maintainer, I want the phase logic in one pure, host-testable evaluator, so that every edge case is pinned without a WordPress install.
48. As a maintainer, I want the shared date-and-time vectors run against that evaluator, so that drift from the shared rules shows up as a failing gate.
49. As a maintainer, I want MC's deliberate divergences from the shared rules listed by row id, so that a divergence that silently disappears or appears fails the gate.
50. As a maintainer, I want the sweep to only name posts to the dispatcher, so that there is still one write path.

## Implementation Decisions

**Rule type and storage**
- The type keeps the id `terms_from_date_window` and stays a `type` within `term_rules`, kind and pass unchanged. It changes in place with **no migration and no read-time upgrade**: the rule is not in real use on any site. Admin label is decided in the build (something like "Terms from dates").
- The type stops reading the shared `target_term_id`; each action carries its own term. The type's gate entries in the shared-subfield readers change accordingly (gates derive from the descriptor, H11's expected-visible table updated deliberately).
- Per-boundary subfields, for start and end alike: a **source** select (none / typed / ACF field / meta key), typed `*_date` (date control) and `*_time` (time control, `HH:MM`), an ACF field reference (round-tripped whole, same identity rules as other ACF-reference rows), and a meta key. The existing `start_date` / `end_date` ids are kept.
- Rule-level subfields: **source preset** select (none / Pie Calendar / anything registered), **all-day field** key, **missing-boundary policy** (derive / collapse), **fallback duration** (amount + unit, shown only under derive). A preset, when chosen, supplies the start/end/all-day/event-flag keys and the declared value type at read time; the per-boundary field inputs are hidden under it (Wireframe cannot prefill a sibling).
- **Actions** are a nested repeater on the rule row. Each action row: `slot` (before / during / after / about-to-start / just-started / about-to-end / just-ended), offset amount + unit (shown only for the four offset slots), `term`, `supersedes` (multi-select of terms plus the pseudo-entry "This phase's main terms"). Empty `supersedes` = applies alongside. **Shape settled: nested** (ticket 01 probe, 2026-12-04, Wireframe 1.1.0 on the testbed). A nested repeater inside a `term_rules` row rendered, added, removed, reordered, saved, reloaded and re-saved; a nested subfield condition evaluated against the nested row's siblings in the browser and in `RepeaterField::sanitize`, and an offset hidden by switching `slot` was dropped on save; stored rows passed `sweep-58-roundtrip.php` unchanged and `get_rules()` returned `actions` intact. Wireframe applies no `required` check to nested rows and saves a row with an empty term, so **the read adapter must ignore an action with no term**. The flat-slot fallback is not needed.
- A **read adapter** turns a stored row into the canonical rule: each `slot` expands to `{phase, interval}` (whole phase, or boundary ± offset in a direction), the pseudo-entry resolves to the terms of every whole-phase action in the same phase, a preset expands to its keys and declared type. A later free builder adds a `custom` slot over the same stored rows.
- `supersedes` acts only on terms in the rule's phase term-space; a term named there that no action applies is ignored, so supersedes never widens what the rule removes. An action never displaces its own term, and an offset action with no usable duration is ignored like one with no term (decided in ticket 06).

**Time and parsing**
- Every date read goes through `TokenEngine::parse_date()`, extended to accept the combined `YYYY-MM-DDTHH:MM(:SS)?` shape. No other parser; nothing tz-naive in the temporal path. The extension must keep H17's golden table green.
- Each boundary resolves to an instant on its own: a date-only start → first instant of its day; a date-only end → first instant of the next day; a date-time → itself. The range is half-open `[start, end)`; at a boundary instant the post is already in the later phase.
- Date-only versus instant is decided by **field type**: the ACF field type (date picker vs date-time picker), else the preset's declared type, else — only for a plain meta key — the value's shape. Typed boundaries: empty time = date-only.
- The all-day override, when its field is truthy, makes both boundaries date-only. A missing flag reads false.
- A boundary whose source is *none* counts as missing, so the missing-boundary policy covers it (decided 2026-12-04, ticket 04). A typed source with an empty date is malformed, not missing.
- Lone boundary (one boundary missing under *collapse*): date-only → before / during (that day) / after; instant → before / after only.
- *Derive* computes the missing boundary as the other ± the fallback duration, for a missing start as well as a missing end.
- Durations: minutes and hours are fixed lengths; days are calendar days in site time.
- Undated (no boundary resolves): the rule does not apply; nothing is added or removed, even when the post carries a stale phase term. A malformed **typed** boundary makes the whole rule inert (FW-37 behavior kept).

**Timeline evaluator (the main seam)**
- A pure static evaluator on the handler, in the style of the existing `window()` helper. Input: the **canonical** rule (the read adapter's output; H18 drives the adapter then the evaluator, so the adapter stays inside the seam), the post's raw boundary values each with its declared type (or "unknown, use shape"), the all-day flag value, `now` as an instant, and the site timezone as a parameter (never read inside). Output: the phase or `undated`, the wanted term set, and the term set to remove.
- Reconciliation: wanted = the applied term of every active action, counted once, minus every term named in an active action's `supersedes`; remove = phase term-space minus wanted. Two actions superseding each other's terms both lose them.
- The evaluator decides; it is never memoized. The applier calls it per evaluation and turns its answer into an end state through `TermOperations` (the one encoding of merge/replace/skip).

**Handler and gates**
- The handler keeps the dispatcher contract: no hooks of its own, idempotent `apply_to_post()`, post type and status through `should_process_post()`, the taxonomy/term filter gating apply and removal alike.
- A field-source boundary adds an `EXISTS`-on-key clause to the rule's gate; a preset with an event-flag key adds a truthy clause on it.

**Sweep**
- The type leaves the shared daily `bws_taxonomy_manager_cleanup` path and gets its own cron hooks, one hourly and one daily. Each rule sits in the tier its config derives: date-only boundaries and no sub-hour offset → daily; any time-bearing boundary or any offset → hourly. No author-set frequency; sub-hourly is out of scope.
- An **edge** is a boundary or a boundary ± an action's offset. A run looks for edges crossed in `(last run, now]`, opening and closing alike. Typed boundaries: one check of the rule's edges; any crossed → the whole gate set is a candidate. Field boundaries: posts whose boundary value, shifted by each offset, falls in the window — via a windowed meta query when the probed **boundary format** casts to `DATETIME`, otherwise a scan that parses each value.
- The boundary format is probed from a few gate posts (regex ladder), cached on the rule, re-probed on rule save; more than one format → `mixed` → scan. The probe picks query versus scan only (and the shape fallback for plain meta keys).
- Each run has a per-run post cap; leftover candidates continue next run through a cursor kept in an option, alongside each tier's last-run timestamp. Candidates are named through `drain_post()` and `drain()` only; the sweep never calls an applier or a write primitive.

**Collision**
- `CollisionDetector` gains one rule for this type: two rows whose boundaries are all field-sourced and whose boundary-key sets do not intersect do not collide. Every other pair keeps the existing shared-term + post-type test. Each action term contributes a `term|<id>` key.

**Admin**
- Fields read Source (post types, post status, taxonomy/term filter) → When (boundary sources, preset, all-day, missing-date handling, fallback) → Effect (actions), with group headings as stateless `html` subfields.
- Every show/hide is a real subfield condition derived from the descriptor; time only for typed sources, field inputs only for field sources without a preset, fallback only under derive, offset only for offset slots.
- Help text covers: offset finer than the derived sweep tier may be missed; a *during* action never fires on a lone date-time boundary; "This phase's main terms". The mutual-supersedes warning appears on the same surface as other rule notices.

**Presets**
- An in-box map plus the filter `meta_conductor_temporal_source_presets`. Entry: id, label, start key, end key, all-day key, optional event-flag key, declared value type. Ships Pie Calendar (`_piecal_start_date`, `_piecal_end_date`, `_piecal_is_allday`, `_piecal_is_event`; date-time).

## Testing Decisions

- A good test pins observable behavior — which phase, which terms end up on a post, which posts a sweep names — with expected values written as literals from the decisions, never recomputed by the code under test.
- **H18, `verify-temporal-timeline` (new, host PHP, no WP)** drives the timeline evaluator. Two halves:
  - A literal case table covering every decision: whole-day date-only boundaries, the boundary instant, mixed date/date-time ranges, lone date-only vs lone instant, derive and collapse for a missing start and a missing end, undated (missing and unparseable), all-day override, calendar-day offsets across a daylight-saving transition, each of the seven slots, supersedes example D (Upcoming + Current whole-phase, Starting soon supersedes `[Upcoming]` → {Current, Starting soon}), mutual supersedes, the same term in two phases, a supersedes term outside the term-space, a malformed typed boundary.
  - The **shared date-and-time vectors** (version 2), vendored byte-for-byte as a test fixture. H18 runs every row it supports through the evaluator with the row's timezone and `now`, under the *collapse* policy, mapping the phase to wanted terms. MC's deliberate divergences (a missing or unparseable start, per the missing-boundary policy) are listed **by row id**; the gate fails if a listed row stops diverging or an unlisted row diverges. A **sync check** diffs the vendored copy against the shared repo's file at the sibling path from the repo root when that file exists, and skips (saying so) when it does not, as in CI.
- **Extended existing gates:** H11 (expected-visible table for the new subfields and the dropped `target_term_id` gate), H14 (key-disjoint field rows do not collide; typed rows sharing a term do), H13 (the new sweep hooks only name posts), H16 if the registry's descriptor surface changes, H17 (golden table unchanged after the parser extension), H2 for any new class. `verify-date-window` is rewritten or folded into H18, since `window()` changes meaning.
- **Testbed:** ticket 01 proved the nested `actions` repeater with a throwaway extension of `sweep-58-roundtrip.php`; ticket 03 adds the permanent assertions with the real subfields. A new sweep, authored through `sweep-lib.php`, seeds rules and posts with boundaries relative to the real now (as `sweep-fw37-date-window.php` does) and asserts: save applies the phase term; cron catches a window opening and a window closing; an undated post is untouched; a post outside the filter is untouched; the Pie Calendar preset end to end with an all-day event. Recycle PHP workers before asserting on a render. New fixture rows are added to the handler fixture matrix and the fixture manifest (H7).
- **Prior art:** `verify-date-window` (pure static helper, literal table), `verify-term-count-survivors` (pure survivor function), H17 golden table, `sweep-fw37-date-window.php`, `sweep-61-appliers.php` (cron provoke path).

## Out of Scope

- Any effect other than applying terms; "set post status" is FW-76.
- The free action builder and the `custom` slot (storage leaves room for them).
- Phase sets on an action; "before or during" is two actions.
- Sub-hourly sweep cadence and real-cron detection.
- General filter-gate intersection in the collision detector (FW-34).
- Migration of existing Date Window rows, and any read-time upgrade.
- Provenance of any kind.
- Presets beyond Pie Calendar in the box.
- Time-only values, and dates that do not exist or fall in a skipped/repeated daylight-saving hour beyond what the parser already does.

## Further Notes

- Ticket order: 01 is the nested-repeater probe and gates the storage shape; the evaluator and H18 can be built in parallel with it since the evaluator takes the canonical rule after the adapter.
- Public text cites the shared rules as "shared date-and-time rules, vectors version 2", never by path. The sync check's sibling path lives only in the harness.
- MC's proposal for ranges of instants and mixed ranges is recorded in the shared doc; if the shared repo later pins vectors for them, bump the vendored copy and re-run H18.
- On close (from the FW-3 row): move the model decision and its rejected list into `docs/storage-model.md`, leave a one-line pointer on the row, update the `docs/adr/README.md` 0001 row, lift this spec into design history, CHANGELOG entry, readme upgrade note (Date Window rows change shape and need re-entry if anyone has them).
- Handler invariants to honor: cache data not decisions; ACF field identity by key; idempotent double-fire; the sweep provokes, never writes; FW-37's gate-governs-removal.
