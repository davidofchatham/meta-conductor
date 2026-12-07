# Meta Conductor

A WordPress plugin that applies taxonomy terms (and, later, other effects) to posts, terms, and users according to configured **rules**. A rule does something, or restricts something, based on a relationship or a condition — each **rule type** is one shape of that, and the axes below (**basis**, **effect target**, **claim**) are what distinguish them.

This glossary defines the domain language. It is not a spec — it says what terms *mean*, not how they are implemented.

## Language

### Core

**Rule**:
A single configured unit of behaviour belonging to a **rule type**. Reads as five things: a **filter gate** (which entities it considers), a **basis** (what supplies its input), an **effect target** (what it writes), a **jurisdiction** (which values within that target it governs), and a **claim** (what it does about values already there).
_Avoid_: setting, config entry.

**Rule type**:
A named family of rules with shared structure and a dedicated handler (e.g. Temporal Rule, Title/Slug, Hierarchical). Each rule type is declared by one **descriptor** — the single place its kind, label, handler, subfields, stored shape, row title and reach are stated; the lists that enumerate rule types are derived from the ordered registry of descriptors.

A rule type is named **Verb effect from basis**, so its name follows from its axes: *Set terms from a trigger term*, *Set title and slug from a pattern*, *Set a field from a related post*. **Set** is the verb for any rule that writes a value, whatever its **claim** — a rule that adds, replaces or fills only blanks all "set", which is why the verb is not "add". **Restrict** is the verb for the *restricting* claim, which writes nothing and so has no "from": *Restrict how many terms a post holds*. The name stands alone; it carries no description after it.

Rejected alternatives for the naming scheme:
- *The effect as a rule option* ("Set from a related post" with terms | field). Rules are grouped, ordered and evaluated per effect kind, and a type lives in exactly one persisted rule list. A cross-kind rule could not be ordered against the other rules writing its field, and terms (set-valued) and a field (scalar) differ in what a claim means. (The field copy is a separate type, authored in the Auto-Set list and run by the format pass, which costs it authored order against the pattern rules: see **Pass**.)
- *One type for title/slug and Computed field.* Already rejected at build: [field-transformation.md](docs/design-history/field-transformation.md) story 22.
- *"Add" as the verb.* Wrong for owning and deferring rules, which remove or fill only blanks.
- *"Link" or "reference" as the relationship noun.* "Link" reads as an `<a href>`; "reference" is ACF's word for the hidden `_name` → field-key row.
- *"Term tree" and "paired term".* Unclear on their own; the domain word is *hierarchy*, and the UI's own word for a trigger-term rule is *trigger term*.

**Handler**:
The code that processes all rules of one rule type against entities.

**Entity**:
A post, term, or user a rule acts on. The dispatchers queue and pass over entities; today every entity a pass reaches is a post.

**Filter gate**:
A rule's optional restriction selecting which posts it considers at all — its **source**. Today: post type + **post status** + taxonomy/term filters, plus — for a Temporal rule with a **field**-source boundary — an automatic **boundary-presence clause** (the post must have the boundary's meta key set; an `EXISTS`-on-key condition). The post-status filter selects which statuses a rule considers (e.g. only `publish`, or `publish`+`future`); empty = all. It is a *gate*, distinct from a future "set post status" *effect* — one decides whether the rule looks at a post, the other would change the post's status. Independent of the rule's main logic — a post must pass the filter gate *and* the rule's own logic to be acted on. The gate governs removal as well as apply: a post outside it is never touched, even by an owning rule, so a post that leaves the gate keeps what the rule last gave it (FW-37 settled this for the date-window rule's taxonomy/term filters). The boundary-presence clause does double duty: it is the same `meta_query` the cron sweep uses to find candidate posts for that field, and it is what makes two Temporal rules reading *different* boundary keys provably disjoint (see **Boundary-key disjointness**).
_Avoid_: filter, scope (say **reach** for what a rule can write).

**Basis**:
What supplies a rule's input, as a *set* of kinds — a rule may draw on more than one:

- **Relationship** — the rule follows an edge to *other* entities or terms: post hierarchy, term hierarchy, an ACF relationship or post-object field, configured term pairs, post→author. A relationship is **natural** (a structure WordPress already maintains — post parent, term parent) or **authored** (an edge someone configured — an ACF field holding post IDs, a term pairing). The natural/authored distinction applies *only* to relationships. A post-to-post relationship has one of two sources: the **parent post** (natural) or an **ACF field** (authored).
- **Intrinsic** — the rule reads the entity's own data: a field value, a title, a post status, a date field.
- **Ambient** — the rule reads request or session context that is attached to no entity and sits on no graph: the acting user and their role, or "now".

Two properties are derived from basis rather than declared per rule type:

- **Ambient basis requires a sweep.** An ambient value moves without the entity changing, so no save fires and nothing is re-evaluated on its own. This is why Temporal needs cron (see **Sweep cadence**) — it compares an intrinsic boundary against an ambient "now". Relationship and intrinsic bases are event-driven. A rule whose ambient value only matters at the instant of a write (user-based rules read the acting user) still fires on save.
- **Only a relationship basis gives cross-entity reach.** Intrinsic and ambient rules always write the entity in hand, so their **reach** is exactly their **filter gate**.

_Avoid_: condition, relation (the retired name of the *relationship* kind), link (reads as an `<a href>`), reference (ACF's word for the hidden `_name` → field-key row, not a relationship).

**Relationship**:
The edge a rule traverses when its **basis** includes a relationship: a **source** (the end whose values are read), a **dependent** (the end that is written) and the entity kind of each end. One edge answers both "who feeds this entity" and "who does this entity feed", which is what lets a rule's **reach** be declared from the source side and reconciled from the dependent side. Each kind fixes the entity kind of each end; the contract carries no kind until a second one is implemented. The kinds:

- **Parent** — an entity and its parent: a post and its `post_parent`, or a term and its parent term. *Natural.* Implemented for posts only, as the `parent` relationship of *Set terms from a related post* and *Set a field from a related post*; the hierarchy rule's term ancestry still walks its own traversal.
- **ACF field** — an entity and the entities an ACF relationship or post-object field names; the field can sit on a post, a term or a user, and either end can hold it. *Authored.* Implemented for posts only, as the `acf` relationship of *Set terms from a related post* and *Set a field from a related post*.
- **Assignment** — a post and the terms it holds. **Draft, not implemented.** It names the traversal *Set terms from a trigger term* does today, so that rule has a place to land if it moves onto the relationship module.

A dependent's **eligible sources** are the resolved sources that pass the rule's status gate; a source that fails it is *absent*, not a source with an empty value. A dependent with no eligible source is left alone under every claim, unless the rule captured a **sever** against it (a source cut from the relationship, or deleted). That is the one case where an *owning* rule may clear a dependent it can no longer resolve a source for, and it is recorded against the rule row that owned the cut, never the taxonomy or field. A rule that copies from one source takes the first eligible one that holds a value, in the order the relationship returns them.

_Avoid_: link, relation, reference (see **Basis**).

**Effect target**:
What a rule writes, as *(entity, target)* — today "terms in taxonomy T on post P"; later a field, a title, a body class, or who may edit a post (an access gate, evaluated per request and never stored). A target is **set-valued** (terms) or **scalar** (a field, a title). Set-valued targets can compose — several rules contributing to one set is meaningful. Scalar targets cannot: two rules writing one scalar can only be last-writer-wins, so they are always a **collision**.

**Rule list**:
The persisted, ordered list a rule type is authored and stored in: `term_rules`, the *Auto-Set & Restrict* tab, or `format_rules`, the *Format & Transform* tab. The code calls it a *kind* (`RuleType::kind()`, `KIND_TERM`, `KIND_FORMAT`), a name that predates the field copy and is now too narrow: the Auto-Set list holds a type that sets a field. The tab names are the ones an author sees. Order is authored within a list, and a list is not a pass: see **Pass**.
_Avoid_: kind list (it runs together the list, the pass and the effect kind). Renaming the code names is FW-72.

**Effect kind**:
The class an **effect target** belongs to, ignoring which particular taxonomy, field or key is written: *terms*, *title/slug*, *field*, *post parent*, *post status*, *term vocabulary*, *rendered*. Coarser than effect target — "terms in taxonomy A" and "terms in taxonomy B" are two targets of one kind. The kind is the unit that matters for composition: a **collision** requires the same target and therefore the same kind, while a **dependency** runs *between* kinds. Rules are grouped, ordered and evaluated per kind.
_Avoid_: effect type (reads as the rule type), target class.

**Dependency**:
A directed edge from a rule that *writes* something to a rule that *reads* it — a term rule feeding a title rule's `{term:…}` token; a rule setting post parent that a hierarchy rule then walks; a rule setting post status that another rule's **filter gate** tests. Asymmetric, and unlike a **collision** it has a right answer: the producer runs first. Dependencies run **between effect kinds**, so they are derived rather than authored — the kinds are evaluated in a fixed order (terms → title/field → rendered) and the author is never asked. This holds only while the kind graph is **acyclic**; a rule that derived terms *from* a title would close a cycle that no ordering resolves, and must be refused rather than silently ordered.
_Avoid_: collision (that is the symmetric case), cascade (that is a write re-triggering rules, which is suppressed).

**Claim**:
What a rule does about values already present in its **jurisdiction**:

- **owning** — the jurisdiction's value *equals* what the rule derives. Any other value in the jurisdiction is removed, whether the rule placed it, another actor did, or it predates the rule. Values outside the jurisdiction are never touched.
- **contributing** — the rule's values are *present*; it never removes. A value that stops being derivable simply stays. This is the contract, not a defect.
- **deferring** — the rule applies its values only where the jurisdiction is *vacant*; if anything is already there it stands down entirely. It never removes.
- **restricting** — the rule applies nothing; it requires the jurisdiction to *satisfy a constraint*, and prunes whatever violates it regardless of which rule wrote what.

Removal is how a claim constrains what an editor can *durably* author, so the four split two-by-two. **owning** and **restricting** are the **enforcing** claims — under either, a manually-added value survives until the next **pass** and is then stripped — differing only in whether the rule names the one permitted set (owning) or a family of permitted sets (restricting). **contributing** and **deferring** enforce nothing: both add and neither removes, and they are separated not by what they write but by a **vacancy precondition** — a contributing rule's values are always present, a deferring rule's may never be applied at all.

A claim is settled by config and live recomputation, never by provenance: no rule records what it applied. One exception exists in code — see **Jurisdiction**. The reasons provenance lost, and the accepted cost (ownership is retroactive, so a manual tag matching a configured term is swept), are under *Rejected: provenance* in `docs/architecture.md` invariant 19.
_Avoid_: ownership (retired — it named the axis after one of its own values, the fault that also retired *mode*), provenance (explicitly not tracked), mode (that is **overlap**), conflict handling (the storage key's name, not the concept's).
_Rejected_:
- *Three values, with **contributing** weakened to "never removes".* `skip` writes only into an empty target, so it satisfied only half of the old definition; weakening it makes one value cover "always present" and "possibly never applied", and blinds the collision detector, since a deferring rule contends far less.
- *`skip` as an applicability guard (a **filter gate** on the effect target).* It answers the same question the other three do — what to do about values already present — and yields to them, which is a claim. Keeping it on the axis also keeps a 1:1 mapping to the three stored `conflict_handling` values, so nothing migrates.
- *Collapsing the two vocabularies into `replace` / `merge` / `seed`.* The axis must outlive terms: a scalar target cannot "merge", and *restricting* has no config word to borrow, so one value would be minted abstractly anyway.
- *Making **reach** the axis and renaming reach.* The four values are stances, so the axis noun must be a stance genus ("the rule's reach is contributing" does not parse), and **scope** is already banned as ambiguous.
- *`yielding` / `ceding` / `abstaining` for the fourth value.* `yielding` collides with yield-as-produce; `abstaining` overstates, since the rule does act on a vacant jurisdiction; `ceding` is unambiguous but rarer. **deferring** won on legibility; its residual clash with defer-as-postpone is handled by qualifying it in code comments (`// deferring-claim rule`), not by a rename.

**Jurisdiction**:
The values within one **effect target** that a rule governs — the set its **claim** ranges over. Two rules sharing an effect target still do not contend if their jurisdictions are disjoint.

Jurisdiction is **derived, never authored alongside the claim**: choosing a claim is what widens or narrows it, so it is not a second control. (A *rule type* may still declare a narrower jurisdiction in its own config wherever that jurisdiction is statically enumerable — e.g. a level-restriction rule governing levels 3–4 only. That is a rule-type feature, not a general claim modifier.)

**Owning requires a statically enumerable jurisdiction.** A rule can only be *owning* over a value set its configuration names outright: Temporal's configured applied terms, level-restriction's whole taxonomy, a scalar target's single slot. A rule whose derivable set is data-dependent — post-hierarchy propagation's "the parent's terms" — cannot be owning over it without recording what it applied, so it must either widen its jurisdiction to the *whole* effect target or settle for *contributing*. This is why propagation's `replace` is blunt where Temporal's owning is not: both are owning, over jurisdictions of very different size. It is also why a **scalar** effect target is always a **collision** — its jurisdiction is the single slot, so any two rules writing it share the whole of it.

One rule type buys the forbidden cell with provenance: `TermsFromTermHierarchyHandler` records the terms it added in post meta, giving it a narrow, per-post, provenance-derived jurisdiction. It is the single exception, not a precedent.
_Avoid_: scope (ambiguous — see **reach** and **filter gate**), value space, term-space (superseded; *phase term-space* survives as Temporal's named instance).
_Rejected_: *a second config control, jurisdiction beside claim.* Of the six cells, owning × only-the-terms-it-places is impossible without provenance, deferring × only-the-terms-it-places is meaningless because the vacancy test is over the whole taxonomy, and contributing × every-term is byte-identical in post state to the merge cell. The three live cells are exactly the three existing values, so the split adds a control the author must understand and no behavior.

**Reach**:
The statically-known post types × taxonomies a rule reads and writes. Distinct from **filter gate**: the gate says which entities a rule *looks at*, reach says what it can *touch* — a relationship-basis rule writes entities its gate never selected (post ancestry writes descendants; post relationship writes related posts). Reach is computed at post-*type* granularity, not post ID: which descendants or related posts exist is data-dependent and not statically decidable, so reach is deliberately conservative — it over-reports interaction and never under-reports it. Distinct again from **jurisdiction**: reach says which *targets* a rule can touch, jurisdiction says which *values* within one of them it governs.
_Avoid_: scope (ambiguous with filter gate).

**Pass**:
One evaluation of a rule list against one entity: every rule the pass owns, in **order**, each recomputing from live state and doing nothing if nothing changed. A pass is what any trigger starts — a save, an ACF write, a bulk re-apply, a cron sweep — and it is the same pass in every case, so a rule list produces the same result however it was provoked. Rules earlier in a pass are visible to later ones because each reads live state, which is what makes **order** the composition mechanism.
_Avoid_: run, cycle (a cycle is a defect in the kind graph — see **Dependency**).
Which types a pass runs is each descriptor's `pass()`, not the **rule list** it is authored in. The two differ for one type: *Set a field from a related post* is authored in the Auto-Set & Restrict list, with the other rules that mirror a value in, and run by the format pass, with the rules that write a field. The format pass runs the Auto-Set list's rows first, so the order between that copy and a pattern rule is fixed rather than authored.

**Cascade**:
Whether a write a rule performs triggers rules on the entity it wrote. A rule-initiated write is suppressed for peers on the **same effect kind**, and visible to rules of *other* kinds — so a term write can still drive a field or body-class rule, but cannot re-trigger term rules. Suppression is **pass-scoped**, keyed by *(entity, effect kind)*: it is held for the duration of the whole **pass**, never for the request. Request-scope would silence the author's own chain after its first rule wrote; pass-scope does not, because the chain runs *inside* the pass. Keying on the entity means a rule writing a *different* entity — a child, a related post — still starts that entity's own pass, and a genuine cycle terminates because the first entity's guard is still held. Consequence: rules compose *only* by running in sequence within one pass, each reading live state — which makes rule **order** the composition semantics rather than an implementation detail.

**Order**:
The sequence in which rules of one **effect kind** are evaluated in a **pass**. Order is **authored** within a kind — the author sequences the list, because two rules on one kind can legitimately want either sequence and nothing in the configuration says which. Order is **derived** between kinds, because those are **dependencies**, which have a right answer. So the author is asked exactly where the answer is genuinely theirs, and nowhere else.

**Collision**:
Two rules whose **reach** intersects on one **effect target**. The test is mechanical, not by fiat: an edge exists only where post types *and* taxonomies both overlap — either one being disjoint makes the rules independent. Collisions are **detected and warned at settings save, never resolved at runtime**: the plugin tells the author their rules contend, rather than silently picking a winner. Two rules that collide are not necessarily wrong — a collision means their combined result depends on **order**, which the author controls.

**Term count limit**:
The **rule type** that caps how many terms a post holds in one taxonomy, on flat and hierarchical taxonomies alike. Its **claim** is *restricting*, so it governs its whole taxonomy and is warned about as a **collision** with any other rule there; it has a maximum and a *per level* switch that applies the cap to each tree depth instead of the whole taxonomy. When a post is over the cap, the terms the author *just added* survive where that can be detected; otherwise the deepest terms survive, then the lowest term IDs. The "just added" set is a request-lifetime capture of outside writes, not **provenance**. Distinct from level restriction, which decides *which depths* may hold terms and never counts them.
_Avoid_: one term per level (the retired level-restriction mode this type replaced).

### Temporal Rule

The rule type that applies terms based on where "now" sits relative to one or two dates. Evolves the older fixed-window "Date Window" rule.

**Boundary**:
A dated edge of a rule's timeline — **start** or **end**. Either may be absent. A boundary's value resolves in precedence: its source value (typed, or read from an ACF/meta field) → a **derived boundary** → unset. A boundary carries a date and an optional time-of-day, interpreted in **site time**. A boundary with no time is **date-only** and covers the whole day: a date-only start resolves to the first instant of its day, a date-only end to the first instant of the *next* day, so a range is the half-open interval `[start, end)`. A boundary with a time is an **instant**; at that exact instant the post is already in the later phase. Each boundary resolves on its own, so a range may mix the two. Whether a field-read boundary is date-only or an instant is decided by its **field type** (the ACF field type, else the **source preset**'s declared type), never by the value's shape — an ACF date-time value at `00:00:00` is midnight, not a whole day. Only a plain meta key, which has no type, falls back to the value's shape. A field value in no recognized date shape (`Ymd`, `Y-m-d` with or without a clock time, `d/m/Y`, a 9 to 10 digit Unix timestamp), or naming a date that does not exist, is unparseable whatever type is declared, so an empty sentinel such as `0000-00-00` never dates a post. An ACF reference to a field that is gone or is no longer a date type makes the rule do nothing. Time-of-day is available for *both* boundary sources — typed (Wireframe `date` + `time` subfields: `start_date`/`start_time`, `end_date`/`end_time`) and field-read. A field-read boundary may hold its date and time in **one combined value** (`YYYY-MM-DDTHH:MM`, as Pie Calendar stores); every value is parsed by `TokenEngine::parse_date()`. A **boundary-time override** (see below) may make both boundaries date-only after the value resolves.

**Site time**:
The single clock all Temporal reasoning happens in: WordPress's configured timezone (`wp_timezone()`), *not* the PHP server timezone. Every **boundary** date+time-of-day, the "now" a **phase** is computed against, and the day-edges of the **boundary-time override** are all interpreted in site time. A boundary value that is a wall-clock string (`YYYY-MM-DD`, `YYYY-MM-DDTHH:MM`) is *read as already being* in site time; a value that is an absolute instant (a Unix timestamp) is *converted into* site time before any date part is taken. This is a correctness floor: when the server and site timezones differ, comparing a site-local boundary against a server-local "now" misplaces a post by the offset — a post that is *during* by the site clock can read *after* at the boundary hour. All date construction routes through one helper bound to `wp_timezone()`, `TokenEngine::parse_date()`; no `DateTime`/`strtotime` call in the temporal path is left timezone-naive.
_Avoid_: server time, UTC (UTC is only an intermediate for timestamp inputs, never the reasoning clock).

**Boundary source**:
Where a boundary's value comes from: **typed** (entered on the rule as date + optional time subfields), **field** (read per-post from an ACF/meta field — a date, or a combined datetime), or **none** (the rule has no such boundary). Independent of whether the value carries a time-of-day — both sources support time. A named **source preset** may supply the field keys for a known plugin (see **Pie Calendar preset**); generic ACF/meta keys remain available.

**Boundary format**:
The stored string shape of a **field**-source boundary's value, which decides whether the cron sweep can range-query it in SQL or must scan. It does *not* decide whether the boundary is date-only or an instant — the field type does (see **Boundary**) — except for a plain meta key with no type. Not declared by the author and not fixed by a preset — it is **probed**: at the first sweep a few sample posts in the **filter gate** are read and the value matched against a regex ladder (`YYYY-MM-DD HH:MM(:SS)?` → datetime, the same with a `T` → `T` datetime, `YYYY-MM-DD` → date, `YYYYMMDD` → `Ymd`, all-digits → unix timestamp, else opaque). The detected format is cached in an option, keyed by the rule, and reused. A format MySQL can cast to `DATETIME` (space separator, e.g. ACF's default `2026-06-15 14:30:00`) takes the windowed-query path, which also keeps any value not starting `YYYY-MM-DD` for parsing; one it cannot (Pie Calendar's `T` separator, `Ymd`, or `mixed`/opaque), or a rule with one typed boundary, falls back to a scan that parses each value in the temporal path. Probe re-runs on a settings save (covers an author swapping the underlying field config); a key holding more than one format across posts resolves to **mixed** → scan. The probe is cheap enough that no TTL or invalidation beyond re-save is kept.
_Avoid_: format descriptor (the author never declares it), schema.

**Boundary-time override**:
A per-rule rule that, when its configured boolean field (e.g. Pie Calendar's `_piecal_is_allday`) is truthy on a post, makes every boundary that has a value **date-only**, regardless of any time the value carried: start → the first instant of its day, end → the first instant of the day after (see **Boundary**). It is *not* a **duration** and *not* a **boundary source**: it sets no length and supplies no boundary value; it only drops time-of-day from the values present, before any **derived boundary** is computed, so one derived in hours or minutes is still an instant. When true it always wins over an explicit time in the field. A post without the flag reads as false.
_Avoid_: all-day duration, all-day source (it is neither — see **Flagged ambiguities**).

**Pie Calendar preset**:
A named **source preset** mapping a rule's boundaries to Pie Calendar's event meta: start = `_piecal_start_date`, end = `_piecal_end_date` (both combined date-times with no zone: `YYYY-MM-DDTHH:MM` from the classic metabox, with `:SS` from the block editor), all-day = `_piecal_is_allday` (drives the **boundary-time override**), and `_piecal_is_event` as a **filter gate** condition. It declares its boundaries as instants (date-time). Picking the preset supplies these keys when the rule is read, and hides the row's own boundary inputs; the generic field source stays available for non-PieCal data. Presets ship as an in-box map extended through the `meta_conductor_temporal_source_presets` filter, so another calendar plugin can register its own start, end, all-day and event-flag keys and declared type.

**Applicability precondition**:
A Temporal rule acts on a post only if **at least one boundary resolves to a real date, typed or from a field**. With no resolved date on either boundary — missing or unparseable — the rule does not apply at all: phase logic never runs and nothing is touched, even on a post that held a phase before and still carries one of the rule's terms. The rule writes data, so touching nothing is the safe default. A **fallback duration** can derive a *second* boundary from a present one, but can never manufacture a timeline from nothing; the "at least one real date" floor always holds first.

**Derived boundary**:
A boundary computed from its present sibling plus a **fallback duration** when the boundary's own field is empty (missing end = start + fallback duration; missing start = end − fallback duration).

**Fallback duration**:
The single, symmetric duration used to derive whichever **boundary** is missing from the one that is present. Applied only when the rule's **missing-boundary policy** is *derive*.
_Avoid_: offset (that is a different concept — see **Offset**).

**Missing-boundary policy**:
A per-rule choice for what happens when *one* boundary field is empty on a post (the other having satisfied the **applicability precondition**): *derive* (compute the missing boundary from the **fallback duration**, giving the post the full before/during/after treatment) or *collapse* (run the post as a single-boundary rule — see **Phase** for which phases that leaves). A boundary whose **boundary source** is none counts as empty; a typed source with an empty date is instead a malformed rule. The policy never applies when both boundaries are empty — the precondition already excludes that post. Either policy accepts a missing *start*; the shared date-and-time rules make a range with no start undated, and this is a deliberate divergence, because the author chose the policy.
UI label: "Missing date handling" (the word *boundary* stays domain-only).
_Avoid_: fallback mode, open-ended toggle (these are earlier rejected names).

**Phase**:
The exclusive temporal band a post occupies relative to a rule's boundaries. Exactly one phase is active per post per rule at any instant. A two-boundary rule has **before** / **during** / **after**. A single-boundary rule has the same three when the boundary is date-only (*during* is that day), and only **before** / **after** when it is an instant, so a *during* action never fires there. A post with no resolvable boundary for a rule has *no* phase under that rule and is left untouched.
_Avoid_: state, status (state is retired; status means WordPress `post_status`).

**Offset**:
A **duration** measured from a **boundary**, in a stated direction (before or after), that defines an **action**'s active window — e.g. "2 hours before end" (about-to-end) or "3 days after start" (just-started). An action window may not straddle a boundary; it lies wholly within one phase.
_Avoid_: lead, fallback duration.

**Duration**:
A number + time unit (minutes, hours, days) used by both **offset** and **fallback duration**. Hours/minutes are meaningful because boundaries carry time-of-day regardless of **boundary source** (typed or field). Minutes and hours are fixed lengths; days are calendar days in **site time**, so "1 day after" lands on the same clock time the next day across a daylight-saving change.

**Sweep cadence**:
How often the cron re-evaluates a rule, **derived not configured**. That a Temporal rule needs a sweep *at all* is itself derived — from its **ambient** basis: "now" moves without the post changing, so no save fires and nothing would re-evaluate on its own. Cadence then follows two signals: whether a boundary can carry a time (date-only — typed with no time, ACF date field — flips only at midnight; time-bearing — typed time, ACF date-time field, preset, or a plain meta key, which declares no type — flips mid-day) and whether any action has an **offset**, whatever its length. Date-only *and* no offset → a **daily** sweep; anything time-bearing or carrying an offset → an **hourly** sweep, as is a lone date whose other end is derived in minutes or hours. Hourly is the floor for the initial cut: sub-hourly cadence is deferred until the plugin can detect a real system cron, because WordPress's WP-Cron is *opportunistic* (fires on traffic, not wall-clock) and a 5-minute schedule silently degrades on a low-traffic site. A consequence the rule UI states in help text: an **offset** window smaller than the sweep tier (e.g. "15 minutes before start" under an hourly sweep) may be **missed** between runs — the window opens and closes inside one interval. That is a documented scope limit of the initial cut, not a silent bug; sub-minute/sub-hour offset precision arrives with the real-cron feature.
_Avoid_: polling interval (cadence is derived, not a user-set poll).

**Action**:
A unit within a rule scoped to exactly one **phase**: an active window (the whole phase, or a boundary ± **offset**) plus a **supersedes** list and an effect. While "now" is in the window, the action's effect is in force. A term wanted in two phases is two actions naming the same term; a term wanted by any active action counts once and is never removed by another action being inactive. The 0.x UI picks the window from a fixed **slot** list (before, during, after, about-to-start, just-started, about-to-end, just-ended); a later free builder adds a custom slot over the same stored `actions[]`. The only effect in the first cut is applying a term; a status effect is separate future work.

**Supersedes**:
The terms an active **action** displaces while it is active. Empty means its term applies alongside every other active action's. Besides real terms it offers one pseudo-entry, "This phase's main terms", which resolves to the terms of every whole-phase action in the same phase. An action never displaces its own term. Reconciling a post: the wanted set is every active action's applied term, minus every term named by an active action's supersedes list; any **phase term-space** term not wanted is removed. Two active actions that supersede each other's terms both lose them; the admin warns.
_Avoid_: overlap, stack/replace (retired — a replace could not say *which* terms it displaced, so it removed terms the author meant to keep), mode (it read as the same axis as **claim**, which it is not: supersedes combines concurrent effects within one rule; a claim is what one rule does about pre-existing state).

**Applied term**:
The taxonomy term an **action** applies to a post while active.
_Avoid_: target term (the UI label on other rule types; the domain term is *applied term*), status term, phase term.

**Phase term-space**:
The set of terms a Temporal rule names as **applied terms** across all its phases — Temporal's named instance of a **jurisdiction**, and statically enumerable from config, which is what lets the rule be owning over it at all. A Temporal rule's **claim** over exactly this space is **owning**: for any post passing the **filter gate**, it reconciles the post to its active phase — the wanted terms (see **Supersedes**) are present, and any *other* term in the phase term-space is removed, whether the rule placed it, another actor did, or it predates the rule. Terms outside the space are never touched. Correctness is recomputed from boundaries + config each evaluation; nothing is recorded.

**Boundary-key disjointness**:
An extra disjointness signal available to Temporal rules, narrowing the general **collision** test. A rule reading a **field**-source boundary carries an automatic **boundary-presence clause** (`EXISTS` on its key), so a post holding only key A is never processed by the key-B rule — two Temporal rules naming the same term do not contend if they read different boundary keys. This matters because a **claim** keeps no provenance: were the gates *not* disjoint, the key-B rule would find the shared term on a post in a phase where it does not apply and strip it, even though the key-A rule set it. Disjointness, not provenance, prevents the contention.

The residual real collision is a post with usable dates under *both* rules' keys, or two typed-boundary rules, which have no presence clause. Both gates pass and both reconcile the shared term. The end state is stable, because every pass runs the rules in list order: the lower rule decides, and the upper rule's term does not stick while the lower one is not applying it. The first case is accepted unreported; the date rule's help text states it, and FW-79 holds the "either window" behavior. Detector signals: shared term + post-type overlap + intersecting boundary-key set (disjoint keys ⇒ no warn; a rule with any typed boundary contributes no key, so the pair falls back to the plain shared-term + post-type test). Only key disjointness is added; the detector does not test general filter-gate intersection.

### Flagged ambiguities

- **relationship the basis kind vs *Relationship* the edge**: **basis** lists *relationship* as one kind of input; **Relationship** is the edge such a rule traverses, with its source, dependent and kinds. A rule has a relationship basis; it follows a Relationship.
- **status**: reserved for WordPress `post_status` and the future "change post status" action effect. Never use it for a phase or a term.
- **offset vs fallback duration**: both are durations but distinct. *Offset* shifts an action's window from a boundary; *fallback duration* derives a missing boundary. Not interchangeable.
- **phase vs action**: a phase is the coarse exclusive band; an action is a finer effect *within* a phase. "about-to-end" is a *during*-phase action, not a fourth phase.
- **all-day is an override, not a duration or source**: it carries no number+unit (so it is not a **duration** — it can't feed offset or fallback) and supplies no boundary value (so it is not a **boundary source**). It only makes both boundaries date-only. Modelling it as a "third duration source" would force `duration`'s type to become `number+unit | true`, breaking every arithmetic consumer.
- **a claim is by config, not provenance**: a rule removes a configured applied term in a non-active phase even if it never applied it (e.g. a manual or pre-existing tag). Terms outside the rule's **jurisdiction** are safe.
- **supersedes vs claim**: both were once called "mode". *Supersedes* combines two effects active at the same instant *within one rule*. A *claim* is what one rule does about the pre-existing state of its **jurisdiction** (owning/contributing/deferring/restricting). Different axes; a rule has both.
- **contributing vs deferring**: neither removes and both add, so they cannot be told apart by their writes. The difference is a **vacancy precondition** — *contributing* always applies its values; *deferring* applies them only where the jurisdiction is empty, so on an occupied jurisdiction it applies nothing at all. `skip` was long filed as contributing on the strength of "never removes"; it fails contributing's other half, that the rule's values end up *present*.
- **reach vs jurisdiction vs claim**: three questions, easily mushed. **Reach** — which **effect targets** can this rule touch? **Jurisdiction** — which values *within* one of those targets does it govern? **Claim** — what does it do about values already sitting there? Two rules collide only where reach *and* jurisdiction both overlap.
- **owning is not restricting, though both enforce**: both constrain what an editor can durably author, and both do it by removal after the fact rather than by refusing the edit. *Owning* permits exactly one set — the one the rule derives. *Restricting* permits any set satisfying its constraint and supplies no values of its own.
- **relationship is a basis kind, not the axis**: **basis** is what supplies a rule's input; *relationship* is only the kind that traverses an edge. Field values are **intrinsic**, the acting user and "now" are **ambient**. Calling all three "relationship" (or all three "condition") loses the two properties the split exists to derive — ambient ⇒ needs a sweep, relationship ⇒ cross-entity reach.
- **natural vs authored applies only to relationships**: a post hierarchy is natural, an ACF relationship field is authored. The distinction is meaningless for intrinsic and ambient bases.
- **filter gate vs reach**: the gate is what a rule *looks at*; reach is what it can *touch*. They differ exactly when the basis includes a relationship — post ancestry's gate selects parents, its reach covers descendants.
- **a collision is not an error**: it means two rules contend on one effect target, so the result depends on **order**. The plugin warns and lets the author order them; it never picks a winner at runtime.
- **collision vs dependency**: both are edges between rules, and they are opposites. A **collision** is symmetric, within one **effect kind**, and has no right answer — so the author orders it and the plugin warns. A **dependency** is asymmetric, *between* kinds, and has a right answer — so it is derived and the author is never asked. Conflating them either burdens the author with sequencing that is already determined, or asks the engine to guess at something only the author knows.
- **effect target vs effect kind**: the *target* is what a rule writes down to the specific taxonomy or key; the *kind* is its class. Two rules collide only on one target, but they are grouped, ordered and evaluated by kind. "Terms in taxonomy A" and "terms in taxonomy B" are two targets, one kind — which is why a cross-taxonomy chain composes by **order** within one **pass** rather than by re-triggering.
- **restricting-the-editor is not a separate claim**: the user-based *lock* variant reads as a UI permission ("this user may not change these terms"), but its **effect target** is terms and its **claim** is *owning* — the rule's terms are the value, forced on every write (not *restricting*, which supplies no values of its own). Filtering what the admin UI offers is the surface, not the effect. It therefore belongs with the other term rules and is ordered among them. The *edit-scope* variant ("edit only posts holding your assigned terms") is the contrast: a real permission, refusing the edit at request time through `map_meta_cap`. It stores nothing, so it has no claim and no place in the pass order. Its retention guard (a scoped user's save may not leave the post without an assigned term) is a term constraint, closest to *restricting*. *Lock* owns a set; *edit-scope* gates access.
- **site time, not server time**: all boundary dates, the compared "now", and all-day day-edges are in **site time** (`wp_timezone()`). The PHP server timezone is never the reasoning clock — a server/site mismatch otherwise misplaces a post by the offset at boundary hours. Wall-clock string inputs are read as site time; Unix-timestamp inputs are converted to site time first. (The `{pub_*}` token fix in 0.3.1 set this precedent for the title/slug path; Temporal must hold it everywhere date parts are taken.)

## Example dialogue

> **Dev:** A post's event ended yesterday. What's it tagged?
> **Author:** Its rule has an *end* boundary from the `event_end` ACF field, so the post is in the **after** phase. The after-phase action applies the **applied term** "Ended."
> **Dev:** And the "Closing Soon" tag it had last week?
> **Author:** That was a **during**-phase **action** with a 3-day **offset** before end — about-to-end. When the post crossed *end* it entered the **after** phase. The rule reconciles the post to *after*: its only active applied term is "Ended," so any other configured term — "Closing Soon," "On Now" — is removed. The rule doesn't remember placing them; they're just non-active-phase terms in its term-space.
> **Dev:** What if an editor had manually added "On Now" to that post?
> **Author:** Same outcome — "On Now" is a configured applied term, so in the *after* phase it's removed regardless of who added it. The rule **owns** its phase term-space. A manual term that *isn't* in the rule's config, like "Sale," would be left alone.
> **Dev:** What if `event_end` was never filled in?
> **Author:** Then end has no field value. If the rule's **missing-boundary policy** is *derive*, end is a **derived boundary** = start + the **fallback duration**. If it is *collapse*, the post has no *end* boundary and runs as a single-boundary rule. If `event_start` is a date-only field, *during* is the start day; if it holds a time, there are only **before** / **after**.
> **Dev:** Could a post be both "On Now" and "Closing Soon" at once?
> **Author:** Yes, unless the about-to-end action's **supersedes** list names "On Now", which then goes while that action is active. Either way both are during-phase terms and both vanish when the post enters **after**.

### Example dialogue — two rules on one taxonomy

> **Dev:** A parent post gets Region, East and Coastal. There's a post-hierarchy rule copying a parent's terms down, and a term-hierarchy rule expanding one level down. What does the child end up with?
> **Author:** Region, East, Coastal — plus whatever the *parent's* expansion added, because the parent's chain ran both rules before anything was copied. The child gets the parent's settled set.
> **Dev:** Why doesn't the term-hierarchy rule expand again on the child? The copy is a term write.
> **Author:** **Cascade** is suppressed within one **effect target**. The copy is a rule-initiated write to terms-in-that-taxonomy, so peer rules on that same target don't see it. If it *did* re-expand, "expand one level" would produce two levels on the child.
> **Dev:** So a rule's write never triggers anything?
> **Author:** Only on the same effect target. A future body-class rule reading those terms *would* fire — different target. Suppression is per-target, not global.
> **Dev:** Then how do two rules ever combine?
> **Author:** By **order**, within one chain. Each runs in sequence and reads live state. That's the only composition mechanism left, which is why order is author-visible rather than falling out of hook priorities.
> **Dev:** Now add a level-restriction rule, deepest-only, same taxonomy. It strips Region from the child.
> **Author:** Correct behavior, not a bug. Its **claim** is *restricting*, and a restricting rule declares no narrower **jurisdiction**, so it prunes anything violating its constraint across the whole taxonomy — it doesn't care who wrote East. What's wrong is the *configuration*: one rule is told to place Region and another forbids anything above the deepest level. That's a **collision**.
> **Dev:** So the plugin fixes it?
> **Author:** It **warns** at save and never resolves at runtime. The two rules collide only because their reach overlaps — same post types *and* same taxonomy. Put them on different post types and there's no edge and no warning.
> **Dev:** The post-hierarchy rule is in *merge*. The parent drops Coastal — does the child lose it?
> **Author:** No. *merge* is **contributing**: it adds and never removes. That's the contract, not a defect. Switch it to *replace* and it becomes **owning** — the child's terms then equal the parent's, and Coastal goes.
> **Dev:** Why can't *replace* just own the terms it copied, and leave the rest?
> **Author:** Because that jurisdiction isn't statically enumerable. To remove a term it copied *last* time it would have to remember copying it, and no rule records what it applied. So *replace*'s **jurisdiction** widens to the entire taxonomy — that's the only set it can own without provenance. It's the same reason a scalar target always collides.
> **Dev:** And the third option, *skip*?
> **Author:** That's **deferring**: it copies down only where the child has no terms in that taxonomy at all. Once anything is there it stands down. Easy to mistake for *merge* — both add and neither removes — but under *merge* the parent's terms are always present, and under *skip* they may never arrive.
