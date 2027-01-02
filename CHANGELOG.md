# Changelog

All notable changes to Meta Conductor are documented in this file.

Format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).
Versioning follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Fixed

- **The plugin can no longer be activated on a WordPress version older than 6.5**, the version it requires.
- **Imports and scripts no longer miss posts created partway through a run.** If a rule had already processed a parent (or a related post) and the script then added a child (or a post pointing to it) and changed the terms, the new post got none of them until it was saved again.
- **A rule that restricts terms to the shallowest level no longer removes the terms it should keep.** With *Keep ancestor terms* also on, each save could strip the kept terms and leave only the top-level one. *Keep ancestor terms* now has no effect with the shallowest level, and its help text says so. Terms already removed do not come back.
- **Scheduled and pending child posts now follow their parent's terms.** When a parent post changed, only published, draft, and private children were updated, so a scheduled child could go live with a term its parent had lost.
- **A slug pattern that comes out empty now leaves the post's slug alone.** In *replace* mode, a pattern such as `{parent:slug}` on a post with no parent replaced a hand-set slug with one built from the title. The post now keeps the slug it has, including one the rule wrote earlier. Slugs already replaced do not come back, so correct those by hand.
- **Pending posts are no longer saved several extra times** when the person saving cannot publish and a rule sets the slug. The slug is set when the post is published.
- **Changing a post's title no longer makes a title rule add its text twice.** With `Event: {default_title}`, changing `Event: Alpha` to `Event: Beta` gave `Event: Event: Beta`. The rule now takes off the text it added last time, even when a field in the pattern changes in the same save. A post retitled before this update may get its old text once more when a field in the pattern changes.
- **A title rule containing `&`, `<`, or a tag no longer adds its text again** when an administrator and an author save the same post in turn.
- **A title with a backslash no longer gets a title rule's text twice** when a field in the pattern changes.
- **Titles already doubled by any of these stay as they are.** Correct them by hand.
- **Terms are no longer saved under the wrong name for a nested ACF taxonomy field.** For a field inside a Group, Repeater, or prefixed Clone field, rules wrote a hidden value under the bare subfield name; they now leave these fields alone. A taxonomy field from a *Seamless* Clone field with no name prefix is now written. Hidden values already saved stay in the database.
- **Fields from a *Seamless* Clone field are now copied and computed.** *Set a field from a related post* and *Computed field* listed these fields but never wrote them. A field from a Clone field with a name prefix is now left out of the settings.
- **An *Owning* copy rule no longer empties its target when its source field is gone.** If the source field was deleted, the rule treated it as empty and cleared the target; it now does nothing.

## [0.13.0] — 2026-12-08

### Highlights

- **Breaking:** *Set terms from a date window* is now *Set terms from dates*. Existing date rules do nothing until you add an action to each one. *(Changed)*
- A date rule can apply different terms before, during and after its window, with dates typed on the rule or read from each post. Posts change over without being saved. *(Added)*
- A date rule owns every term its actions name: it removes inactive ones from posts it covers, even terms added by hand. *(Changed)*
- *Apply to Existing Posts* and the date sweep no longer stall on large trees of posts. *(Fixed)*
- Deleting the plugin now cleans up after itself, with an option to delete all its data. *(Added, Fixed)*

### Added

- **A fuller *Set terms from dates* rule.**
  - **Before, during and after.** A rule can apply different terms before its window, during it and after it, from one list of actions.
  - **Dates from each post.** A start or end can be typed on the rule, with an optional time of day, or read from each post's ACF date or date-time field or from a meta key. All dates and times are in the site timezone.
  - **Near-boundary actions and *Supersedes*.** Four more action slots apply a term shortly before or after the start or the end, by a number of minutes, hours or days. *Supersedes* lets one action remove another's term while it is active, so *Starting soon* can displace *Upcoming*.
  - **Missing dates, all-day posts and presets.** *Missing date handling* either uses the one date alone or fills in the other from a duration. An all-day meta key makes both dates cover whole days. The *Pie Calendar* source preset reads that plugin's start, end, all-day and event values; other calendar plugins can register one through the `meta_conductor_temporal_source_presets` filter.
  - **Posts change phase without a save.** The rule has its own hourly and daily sweep, which catches a window opening as well as closing. A run handles a capped number of posts (filter `meta_conductor_temporal_sweep_cap`, default 200) within the same time limit as the Apply page, and a follow-up run a minute later continues.
- **Delete all data when the plugin is deleted.** A new *Uninstall* section on the General tab, off by default. On, deleting the plugin removes every rule, every other plugin option (including the update checker's) and the plugin's post meta (`_bws_auto_terms`, `_bws_raw_title`, `_bws_applied_title`). Terms and titles already written to posts stay. On multisite only the main site is cleaned.

### Changed

- **Breaking: *Set terms from a date window* is now *Set terms from dates*, and existing rules need their terms re-entered.** The single target term is replaced by *Actions*. A saved rule keeps its dates but has no actions, so it does nothing until you add one; a *During the window* action gives the old effect, and *Apply to Existing Posts* brings posts already inside or past a window up to date. Nothing is converted. See the upgrade note in readme.txt.
  - **The rule owns every term its actions name.** Each time it runs on a post it adds the terms of the active actions and removes the others, whoever applied them.
  - **Its taxonomy and term filters now limit removal as well as apply.** A post outside the filters is never touched by the rule. Before, the rule added its term only to posts inside the filters but removed it from every post once the window closed, whether or not the post ever matched. A post that leaves the filters now keeps what it holds, as a post that leaves the rule's *Post status* limit does.
  - **The collision check no longer pairs two date rules that read every date from different post fields**, even when they name the same term.
- **ACF field writes now reach rules directly, without a separate write queue** (FW-42). A rule's own ACF write no longer causes a second full pass over the same post at the end of the request. A bare `update_field()` is now picked up by the next save in the same request, not only at its end. A field copy into a bidirectional ACF relationship field now runs the rules of the posts on the other side, whose reverse field ACF rewrites; before, that write provoked nothing. The `meta_conductor_acf_reapply_enabled` filter works as before.

### Fixed

- **A large tree of posts no longer stalls *Apply to Existing Posts* or the date sweep** (#99). Children and other dependents a post updates now count against the run's time limit. Before, they all ran after the time limit was checked, so a rule over many parents with many children could hit PHP's own limit before saving progress. *Continue* then restarted from the first post, and the sweep repeated the same window every run. The Apply report can now show a post as unchanged when an earlier post's update already reached it.
- **A date rule with an invalid window does nothing.** If a typed date is not a real date, or a typed start is not before its typed end, the rule neither adds nor removes any term, on save or in a sweep. Before, an unreadable start date removed the term from every post the rule covered, an unreadable end date kept adding it forever, and a reversed window removed it.
- **The settings page is no longer built on every AJAX and REST request.** Heartbeats, front-end AJAX and the block editor's REST calls loaded every term of every public taxonomy. Only wp-admin page loads and the plugin's own REST routes build it now. (#100)
- **Deleting the plugin now cleans up after it** (#97). The uninstall routine was never wired up, so a deleted plugin left everything in the database. It now always clears its scheduled events, its activation notices, its caches and its leftover tables. Rules and settings stay unless *Delete all data when the plugin is deleted* is on, so a delete-and-reinstall keeps them by default.

## [0.12.0] — 2026-11-19

### Highlights

- A new *Set a field from a related post* rule copies a field's value, or a whole ACF field group, from a post's parent or from a post an ACF relationship field names. *(Added)*
- Title, slug and field patterns can read another post: `{parent:...}` reads the parent post, `{refs:<field>:...}` reads the first post an ACF relationship or post-object field names. *(Added)*
- A parent edit now updates its children's computed titles, slugs and fields. *(Added)*
- An Owning *Set terms from a related post* rule with an ACF relationship keeps a post's terms when all of its sources are unpublished. *(Changed)*

### Added

- **Set a field from a related post.** A new rule in the *Auto-Set & Restrict* list, beside *Set terms from a related post*, copies a field's value from a post's parent, or from a post an ACF relationship or post-object field names, onto the post being saved. It copies the raw stored value (so a list of posts, an image or a whole repeater arrives intact) of one field or a whole ACF field group, under a *Contributing*, *Owning* or *Deferring* claim. It runs after the term rules and before the *Format & Transform* rules, and a rule that needs ACF stays saved but idle while ACF is off. See *Copying a field from a related post* in readme.txt.
- **Cross-post tokens.** A *Set title and slug from a pattern* or *Set a field from a pattern* rule can read a value off a related post: `{parent:<inner>}` reads the post's parent and `{refs:<field>:<inner>}` reads the first post an ACF relationship or post-object field names, such as `{parent:meta:address}` or `{refs:venue:meta:season}`. One hop, and only a published related post is read (see Changed below). See *Cross-post tokens* in readme.txt.
- **Parent edits reach their children.** When a title, slug or field pattern reads `{parent:...}`, saving the parent (or changing its terms) re-runs the rule on its children, and their children in turn. `refs` does not fan out: a post that a `refs` token reads does not update the posts that read it, so they refresh when saved or through *Apply to Existing Posts*.

### Changed

- **A `{parent:...}` or `{refs:...}` token reads only a published related post.** This includes `{parent:slug}`, which shipped earlier and used to read the parent whatever its status. A token behind a draft, pending, scheduled, private or trashed post renders empty and drops out like any empty token. A pattern whose every token is held back is skipped, so the title, slug or field it would have written keeps its value instead of being written from the literals alone; a title & slug rule with both patterns skips each on its own. When a parent publishes its children update; a `refs` receiver updates when it is next saved or through *Apply to Existing Posts*. A rule that relied on reading a draft or private parent stops writing until that parent is published. For `refs`, a field that lists a draft post and a published one now reads the published one.
- **An Owning *Set terms from a related post* rule with an ACF relationship no longer empties a post whose sources are all unpublished.** A source that fails the rule's *Post status* limit, or has been deleted, counts as absent, and a post with no eligible source is left alone, as it already was through a parent post. Before, unpublishing a source to edit it could clear the terms of every post that read from it. A mixed set behaves as before, and removing a link still clears the terms. A status limit of *any* now means no limit on this relationship. No stored shape changes.
- **A *Set a field from a pattern* rule with no post type checked now writes to every public post type that shows its field, where before it did nothing.** *Limit to post types* now reads the same on every rule: leave all unchecked for every type. Media is never included, and a type whose ACF field groups do not show the field is skipped rather than given orphan meta. Checking a type still writes there as before. A saved rule with no type checked starts running on its next post save (a `{parent:...}` pattern in it now updates children of every post type), so check a type on any rule you want kept idle, or turn it off. No stored shape changes.
- **The *Apply to Existing Posts* picker groups rules under the tab names.** Its groups read *Auto-Set & Restrict* and *Format & Transform*, where they read *Term rules* and *Format rules*. The *Auto-Set & Restrict* list is headed *Rules, in order*, since it now holds a field copy as well as term rules.
- **A rule's controls now read what it does before what it is limited to.** In both lists, the limiting controls (post types, post statuses, and a date window's taxonomy and term filters) now sit at the foot of the row under a *Limits* heading, and each rule's other controls are reordered to follow its source and target. Placement only: no value is stored differently, and no rule behaves differently.
- **A few controls now show only when they apply.** On a trigger-term rule, *Trigger term* and *Trigger taxonomy* follow the *Trigger* choice. On a title & slug rule, *Slug mode* and *Collision avoidance — where to add them* show once a slug pattern or collision tokens are entered. Their "only used when…" help text is gone. A hidden control's value is discarded on save, so it returns empty or at its default.
- **A rule title names each taxonomy once.** Where a *Set terms from a trigger term* trigger or a date window's *Filter by specific terms* lists several terms, the terms of one taxonomy now share one label, as in *Category: News, Events*, instead of repeating it for every term. Terms from different taxonomies are separated by a semicolon. Display only: no stored value or rule behavior changes.

## [0.11.1] — 2026-11-13

### Fixed

- **Upgrading to 0.11.0 showed "unknown rule type" on the first admin load.** The rule-type id conversion ran on `admin_init`, after the rules tab had already rebuilt each row's saved title from the old ids, so the first load after upgrading showed the old ids as unknown types and a refresh cleared it. The conversion now runs on `init`, before the rules tab loads, and on every request type, so front-end, cron and REST requests no longer wait for someone to open wp-admin. No rule was changed or lost, but until the conversion ran, a rule still on an old id was skipped, and its title stayed wrong until the next admin load.

## [0.11.0] — 2026-11-13

### Highlights

- A new *Restrict how many terms a post holds* rule caps the terms a post keeps in a taxonomy, on flat and hierarchical taxonomies. *(Added)*
- *Set terms from a related post* merges the parent-post and ACF-reference rules into one rule type with a *Relationship* option. *(Added)*
- One rule can name several taxonomies. *(Added)*
- Rule types are renamed *Verb effect from basis*, and their stored ids convert automatically on upgrade. *(Changed)*
- **ACF rules now read and write ACF taxonomy fields, so a field left empty on purpose gets filled. Review ACF rules before updating.** *(Changed)*

### Added

- **Restrict how many terms a post holds.** A new term rule type for "at most N terms in this taxonomy", on flat and hierarchical taxonomies.
  - Settings: a maximum (default 1) and *Apply the cap to each level* (default on), which counts each tree depth separately on a hierarchical taxonomy and makes no difference on a flat one. Post types and statuses scope it like every other rule. A cap is a hard cap; to keep ancestors, place a hierarchy inheritance rule after it.
  - **Which terms survive an over-cap post:** the terms the editor just added in that save, where the plugin can tell; otherwise the deepest terms, then the lowest term ID. Bulk apply, the daily cron, a save that touched no terms and a field-only ACF write use the deepest-then-lowest-ID order, so a re-run never reshuffles survivors.
  - An ACF taxonomy field on the post is pruned first, then the native terms.
  - **Collision warnings:** against another count rule, a level restriction rule or a hierarchy inheritance rule on the same taxonomy and post types, as order-sensitive. With a parent-to-child or both-direction inheritance rule the warning says the two want opposite results, because the cap removes terms the other rule adds back on every pass.

- **Set terms from a related post.** One term rule replaces *From parent post* and *From referenced post (ACF)*: a post takes terms from a related post, and a *Relationship* option picks the edge.
  - **Relationship** is *Parent post* (a post takes terms from its `post_parent`, and a parent's change reaches its children) or *ACF field* (a post takes terms across an ACF relationship or post-object field, with the holder, direction and reverse-field settings *From referenced post (ACF)* had).
  - *ACF field* is offered only while ACF is active. A stored ACF row survives ACF being off: it runs nothing and shows a *requires ACF* notice.
  - *Post types* scopes the post that receives terms, for both relationships. It is optional on *ACF field*; empty means no extra narrowing.

- **One rule can name several taxonomies.** On the four rule types that scope by a taxonomy (Restrict how many terms a post holds, Set terms from a related post, Set terms from the term hierarchy and Restrict terms by tree level), the *Taxonomies* field is now a multi-select, so one rule no longer needs a near-identical row per taxonomy.
  - A row naming several behaves exactly as if it were repeated once per taxonomy, in the order listed; the rule list, its numbering and the collapsed row title (*Categories, Tags, +2 more* past three) still show it as one row.
  - Collision warnings name the row by its place in the list and the taxonomy that clashes. The Apply to Existing Posts dropdown offers it once, and a run covers every taxonomy it names.
  - At least one taxonomy is still required; an empty selection is rejected on save.

### Changed

- **Rule types are renamed in the *Rule type* dropdown, and the explanation after the dash is gone.** Each name now reads *Verb effect from basis*: *Set* for a rule that writes a value, *Restrict* for one that only removes. Rules behave as before.
  - *Hierarchy* → *Set terms from the term hierarchy*
  - *Related term* → *Set terms from a trigger term*
  - *Date window* → *Set terms from a date window*
  - *Level restriction* → *Restrict terms by tree level*
  - *Title & slug pattern* → *Set title and slug from a pattern*
  - *Computed field* → *Set a field from a pattern*
- **Rule type ids are renamed to match their labels, and stored rules are converted once on upgrade.** Each id is its label minus the leading verb, with no `_rules` suffix: `hierarchical_rules` → `terms_from_term_hierarchy`, `related_rules` → `terms_from_trigger_term`, `time_based_rules` → `terms_from_date_window`, `hierarchical_level_restriction_rules` → `restrict_terms_by_level`, `title_slug_rules` → `title_slug_from_pattern`, `field_transformation_rules` → `field_from_pattern`.
  - The upgrade rewrites each stored rule's type string in place, in both rule lists. Row order and every other setting are unchanged, and a second run changes nothing. No rule needs re-saving.
  - Stored *From parent post* and *From referenced post (ACF)* rows are converted the same way, to `terms_from_related_post` (*Parent post* and *ACF field*), with the field reference kept whole.
  - A row whose type is not a registered id reads as an unknown type and is skipped; no older id is accepted at read time.
  - An Apply run in progress on a converted type, or on a rule type whose rows now store a taxonomy list, starts over once, because its stored identity includes the row's type and taxonomy.
- **A single claim control replaces *Keep in sync* on ACF rows, and two stored settings change meaning once.** *Keep in sync* is removed. Parent and ACF rows now share the *Claim on terms* control (*Owning*, *Contributing*, *Deferring*); ACF rows gain *Deferring*, which fills only a post that holds no terms yet.
  - **Upgrade mapping:** *Keep in sync* on becomes *Owning* (`replace`), off becomes *Contributing* (`merge`). A row set up either way behaves as before; nothing needs re-saving.
  - **Removal still differs by relationship, and the help text says so.** On a parent row, a term the parent lost in that request is withdrawn whatever the claim. On an ACF row, *Contributing* only adds and never removes; *Owning* is how an ACF author gets removal.
- **ACF rows now read and write ACF taxonomy fields, not only native terms. This changes live ACF rows.** A source's terms are its native terms plus any ACF taxonomy field attached to it for that taxonomy, and the receiving post's native terms and each attached ACF taxonomy field are written to the same end state, each against its own current value. An ACF taxonomy field that is attached but empty now receives its first write. A site whose ACF rows used to leave such a field untouched will see it filled on the next pass of each affected post; check those fields before updating.
- **A stored single `taxonomy` is rewritten as a one-element list the first time the rules tab loads in the admin.** The new multi-select shows a stored single value as an empty selection and would drop it on the next save, so it is rewritten up front. Rules behave the same before and after; a rule set up from WP-CLI or a fixture with a single value still runs unchanged.
- **Level restriction offers only *Deepest only* and *Shallowest only*.** *One term per level* moved to *Restrict how many terms a post holds*, where it no longer sits under a depth rule or needs a hierarchical taxonomy; there it keeps the deepest-then-lowest-ID term, where the old mode kept the alphabetically last. The *Keep ancestor terms* text and the row title drop their *one term per level* wording. The type is not known to be in use on any live site, so there is no migration; a stored row still holding the old mode runs as *Deepest only*, the same as a row with no mode.
- **Apply to Existing Posts result cards can be dismissed.** Each button keeps its own result card until that same button runs again, so a Preview card, the first batch's card and the latest batch's card piled up. Each card now has a close button; running that button again shows its new card.
- **Apply no longer silently resumes a run in progress.** Pressing Apply while a run of the chosen rule is in progress used to ask for confirmation and then behave as Continue. It now says to press Continue, or Start over to restart, and shows how far the run got (posts processed, total, changed).

### Fixed

- **Apply to Existing Posts result cards are spaced apart.** Wireframe stacked them flush against each other and the buttons; they now have a gap.

### Removed

- **Dead admin-ajax endpoints.** `bws_get_taxonomy_terms`, `bws_get_post_type_taxonomies`, `bws_test_related_posts` and `bws_preview_level_restrictions` no longer respond. Nothing in the plugin called them since the settings UI moved to Wireframe; a request to one now gets admin-ajax's standard `0`.
- The activation notice no longer warns that Admin Columns Pro is not active. Quick-edit integration is simply absent without it. The ACF Pro warning stays.

## [0.10.0] — 2026-11-02

### Highlights

- A new *Computed field* rule type stores a token pattern in an ACF field on every post of the post types you choose, including one subfield in every row of a repeater. *(Added)*
- Hierarchical post types can serve children at `/base/child/` instead of `/base/parent/child/`, with a 301 from the old nested URL and names unique across the type. *(Added)*
- Collision avoidance is an ordered ladder of tokens (year, month, day, parent slug, term, meta value) in place of the date-escalation toggle. Stored rules convert automatically. *(Added)*
- Title and slug patterns can use `{mod_*}` (last-modified date) and `{parent:slug}`. *(Added)*
- A date-window rule missing a start or end date no longer strips its term from every post in scope. *(Fixed)*
- Empty tokens no longer leave stray separators in titles, and date tokens now read the site's timezone. *(Fixed)*

### Added

- **Computed field rule.** A new *Format & Transform* rule type that stores a pattern's output in an ACF field on every post of the chosen post types. The type appears only while ACF is active.
  - Settings: one or more post types (none checked does nothing), the target field (text, text area, editor, number, email or URL; the rule remembers the field itself, so renaming it in ACF does not break it), a pattern built from the same tokens as title & slug patterns, and *Text* or *HTML* output.
  - Text stores values exactly as they resolve; HTML keeps your markup and escapes the values placed into it. The field is rewritten only when its value changes, and cleared when every token is empty.
  - Order: rules for different fields both apply; for the same field the later one wins. A title or slug rule ordered after a Computed field rule reads the value just computed in the same save; ordered before, it reads the stored value. Title & slug rules keep first-match-wins. A pattern that names its own target field reads it as empty, so the value does not grow on every save.
  - Repeaters: pick a *Repeater › Subfield* entry in the *Target field* list and each row gets its own value from its own other subfields.
    - `{meta:x}` and `{date_*:x}` read the row's subfield `x`; term, publish-date and default-title tokens read the post. There is no fallback from a row to the post's fields, and a subfield inside a nested repeater, group, flexible content or clone reads as empty.
    - Added, removed or reordered rows are picked up on the next save, and only a row whose value changed is written.
  - Collision check: two enabled rules for the same field on overlapping post types are flagged (the lower rule decides, so the notice says order matters); different fields or disjoint post types are not. A rule whose pattern names its own target field is marked on its row title until the pattern is fixed.
  - *Apply to Existing Posts*: the preview adds a *Fields* column showing each computed value against what the post stores now, and a run fills the field across the existing posts of the rule's post type and lists the changes in its report. Posts of other types are untouched.
  - Repeater targets appear as `repeater[row].subfield` in the collision notice, preview and report.
- **Title and slug patterns can use the modified date and the parent's slug.**
  - `{mod_year}`, `{mod_month}`, `{mod_day}`, `{mod_hour}` and `{mod_minute}` render the last-modified date as the `{pub_*}` tokens render the publish date (site time, same month format). Unlike `{pub_*}`, it moves whenever a rule rewrites the post, so `{mod_hour}` or `{mod_minute}` can change a title or slug on every re-save.
  - `{parent:slug}` renders the immediate parent's slug; it is empty when there is no parent, so its separator drops like any empty token.
  - Both are listed in the *Available tokens* table. Repeater-row patterns (Computed field rules over a row) resolve both empty.
- **Collision avoidance on a title & slug rule is an ordered ladder of tokens.** *Collision avoidance — tokens to add* takes any of `{pub_year}`, `{mod_year}`, `{date_year:field}`, `{parent:slug}`, `{term:taxonomy}` and `{meta:field}`; blank means WordPress numbering only, as before. It replaces the *date escalation* toggle and its *date field*.
  - When a generated slug is taken, tokens are added one at a time, in order, until the slug is free. A token that resolves empty is skipped, and WordPress numbering finishes the job.
  - A date adds one finer part per step (year, month, day, hour, minute) next to the date already in the slug (`event-2026-03` becomes `event-2026-03-14`); name `{date_day:field}` to skip straight to the day.
  - *Collision avoidance — where to add them* (suffix by default) places every other token, and a date when the slug shows none.
  - A modified-date token (`{mod_year}`) makes the slug depend on the last save; order it last.
  - Stored rows are converted by a one-time upgrade (see *Changed*).
- **Flat URLs for hierarchical post types.** A title & slug rule has a new *Flat URLs* toggle (hierarchical post types only; ignored for any other type). On, a child post is served at `/base/child/` instead of `/base/parent/child/`, while the parent stays at `/base/parent/` and the child keeps its parent. The change reaches every link WordPress builds from the permalink: sitemaps, the REST `link`, and attachment links.
  - **Turning the toggle off reverts every URL to the nested form**, and old flat links then stop working.
  - The old nested URL redirects (301) to the flat one, paging suffix kept, but only when its ancestor chain exactly matches the post's real one; a stale or invented chain is left to WordPress.
  - Posts sharing a name across parents resolve to the published one, then the lowest ID, then any status.
  - **Names are unique per type, not per parent, in a flat type:** a taken name runs the collision ladder first, then is numbered (`-2`, `-3`…) across the whole type. A type without the toggle keeps WordPress's per-parent numbering.
  - A child named `page`, `feed`, `embed`, `attachment`, a bare number or `page` plus a number is numbered rather than allowed to shadow the base's paging and feed URLs.
  - **A redirect that sends a flat URL to that post's own nested URL is refused** (from a redirect plugin or anything else using `wp_redirect`). A rule recorded before the toggle was on (`/base/child/` → `/base/parent/child/`) therefore no longer overrides the flat URL or loops with the nested → flat redirect. Every other redirect is untouched.
  - Existing duplicates are not renamed until their post is next saved. A notice on the *Format & Transform* tab lists them, for every post type with an enabled *Flat URLs* rule: same-type posts with the same name (under different parents, or a published and a draft twin), with parent and edit link.
    - It is advisory: the published post, then the lowest ID, is served at the shared URL.
    - It is computed only while the Meta Conductor settings page loads (one grouped query, limited to those types), never on the front end or on another admin request, and does not appear when there are no flat rules or no duplicates.

### Changed

- **Collision avoidance no longer needs a date token in the slug pattern, and stored rows are migrated automatically, once.**
  - The old toggle silently fell back to WordPress `-2` numbering unless the pattern already held a date token. A date token in the collision field now starts at the year when the slug shows none.
  - The upgrade rewrites each title & slug rule's old *Date-based collision* settings: toggle on with no date field becomes `{pub_year}`, on with a date field becomes `{date_year:field}`, off becomes blank. The two old settings are removed from the row; other rule types and rows already on the ladder are not touched.
  - **One row changes behavior:** a rule with the toggle on, no date field and no date token in its slug pattern used to fall through to `-2` numbering on a collision; it now appends the publication year first, then month, day and so on, before numbering. A rule with a date field behaves as before.
- **The *Available tokens* reference now sits above the *Format & Transform* rules list, and each token copies on click.** It used to live inside the title & slug rule, so a Computed field rule never showed it. It is collapsed by default and shared by both rule types; its note says Computed field rules read the *Title output* column, and that `{default_slug}` and the *Slug output* column are for title & slug rules only.
- **The settings pages now run on WP Wireframe 1.1.0** (was 1.0.6). Its validation library moves from the abandoned `rakit/validation` to `magewirephp/validation`, which silences PHP 8.4 deprecation notices.
  - The *Apply* and *Check for collisions* buttons no longer sit below a blank label-height gap.
  - If another active plugin bundles a newer Wireframe, Meta Conductor's settings pages run on that newer copy.
- **A site updating from before 0.8.0 must pass through 0.9.x.** The one-time migrations off the pre-0.8.0 rule storage are gone (see *Removed*).
  - A site that still holds pre-0.8.0 rules and no ordered rule lists now shows an admin error notice telling its author to install 0.9.x first; until then those rules do not run. Empty pre-0.8.0 rule arrays (an old install with no rules) raise no notice.
  - A fresh install now seeds only the two ordered rule lists (`term_rules`, `format_rules`), not the seven per-type arrays.
- Each rule type is now declared once, in a descriptor listed by a single registry, where the storage lists, the editor, the handler map and both rule passes each used to keep their own list of types. No stored rule changes shape and no rule changes behavior beyond the fixes below.

### Fixed

- **A date-window rule missing a start or end date now does nothing.** An empty end date compared as long expired, so the rule stripped its target term from every post in scope on every save and on the daily cleanup. The editor requires both dates, but a row written by hand or by an import was not held to that.
- **A stored rule of a type this version does not know is no longer treated as reaching every post type.** On *Apply to Existing Posts* such a rule reached every public post type; now the dropdown marks it *(unknown type)*, choosing it is refused with a message, and it adds nothing to an *All enabled rules* run. The collision check reports it instead of skipping it, its row title says so on the rules page, and rule passes skip it with one debug-log line per request.
- **A title or slug pattern with an empty token in the middle no longer leaves its punctuation behind.** `{a} - {blank} - {b}` renders `a - b` (was `a - - b`), and `{a} ({blank})` renders `a` (was `a)`). Unit punctuation (`. ' "`) attached to the empty token goes with it, a comma or colon flanking it on both sides collapses to one, and a bracket pair or floating separator (`· • / | - – —`) beside it is dropped. There is no setting: **existing posts whose titles carry an orphaned separator correct themselves on their next format pass.** The final slug is unchanged in practice. A pattern with no empty token renders as before.
- **Title/slug date tokens now read dates in the site's timezone.** A `{date_*:field}` token over a unix timestamp or a date string, and slug date escalation, used the server's timezone, so a date near midnight could render as the neighboring day, month or year when the two differ. `Ymd` and `Y-m-d` values render as before, and a date-only value now gives `00` for `{date_hour:}`/`{date_minute:}` instead of the current clock time.
- **A level-restriction rule no longer rewrites a post it has nothing to change on.** Restricting could return the same terms in a different order, which counted as a change: every pass made a redundant term write and reordered the value stored in the post's ACF taxonomy field.
- **A release without its zip no longer installs the source tree.** A release tagged without its built `.zip` now offers installed sites no update, instead of installing the repository source tree with its dev files (the Plugin Update Checker call in `meta-conductor.php` passes `REQUIRE_RELEASE_ASSETS`).

### Removed

- Title/slug rules no longer record a per-rule *last applied* status. Nothing displayed it, and it was filed under the rule's position, so reordering or deleting a rule attached the record to a different rule. The stored `bws_title_slug_rule_status` option is deleted on upgrade.
- The post-type and post-status gates no longer fall back to a pre-0.2.0 `source_filters` key when a rule has no `post_types` / `post_status`. The fallback only ever held a single post type as a string, which the gate already read as "every post type", so no rule changes behavior. Rules now reach handlers in one guaranteed shape: slug lists for the checkbox gates, whole numbers for term ids.
- The rule storage's `post_type` read filter ([#72](https://github.com/davidofchatham/meta-conductor/issues/72)). Nothing called it, and it disagreed with the handlers' post-type gate: it dropped unscoped rules and rules scoped to *any* post type, and it dropped every title/slug and ACF-reference rule, which store a single post type. Post-type gating lives only on the handler base.
- The rule storage's unused methods: `validate_rule()` (it checked fields three rule types no longer have, so it would have rejected every real rule of those types) and the programmatic write API (`save_rule()`, `delete_rule()` and related), with the handler-base `save_rule()` / `delete_rule()` wrappers, the storage factory's configuration, statistics and backend-migration helpers, the `bws_meta_conductor_storage_type` / `bws_meta_conductor_storage_info` filters and the `BWS_RULE_STORAGE_TYPE` constant. Nothing called them; rules are written by the settings page.
- The pre-0.8.0 storage migrations: the read-time upgrade off the seven per-type rule arrays, the admin-load persist of the ordered lists, and the one-time ACF-reference rewrite and field-key backfill. The upgrade routine deletes their `bws_mc_kind_schema` and `bws_mc_acfref_schema` options. A two-part ACF-reference value (a field name that matched more than one field) still reads by name.
- The shape repairs that ran on every settings-page load and every rule read: the hierarchical direction/expansion pair rewritten to the single *inheritance behavior* choice, scalar related-rule term ids rewritten to lists, and the ACF-reference key rename (`source_taxonomy`/`bidirectional`/`conflict_handling` to `taxonomy`/`keep_in_sync`, plus an invented `holder_role` default). No stored rule was still in those shapes. The settings page still fills in a missing row title.

## [0.9.0] — 2026-09-24

### Added

- **Apply to Existing Posts** — a new page under the Meta Conductor menu. Pick a rule (term or format, disabled ones included) or "All enabled rules", optionally cap the run at the first N posts, then Preview or Apply. A run passes every enabled rule, in your order, over the posts the chosen rule can reach — the same pass a save runs; a disabled rule runs once without being enabled. Batches stop after about 20 seconds and report "processed / total" plus the first 20 posts changed; Continue resumes, Start over restarts. Apply asks for confirmation first: writes cannot be undone, so take a backup. Both rule tabs link to the page, replacing the format tab's "coming soon" notice.

### Changed

- The rules page's entry under the Meta Conductor menu is now labeled *Configure Rules*. The top-level menu keeps the plugin name, and the page's URL is unchanged.

### Fixed

- **An ACF-reference rule now points at the field you picked, even when another field shares its name.** Rules stored only the field name, and ACF resolves a bare name to whichever match it finds first — then caches that for the request — so on a site with two same-named relationship fields a rule could intermittently read the wrong field's configuration. Symptoms: a reverse lookup that found no partner and silently fell back to the slow scan, and posts skipped because the wrong field's target post types were checked.

  Rules now store and resolve by field key. Existing rules upgrade in place on the next admin page load, **except** one whose name matches more than one field, which is left as-is rather than guessed at: re-pick its field — every option in both field dropdowns now names its field group. The same-name warning is gone from the *Monitored relationship field* help text.

- **A title/slug rule's first rename of a post no longer leaves a revision.** Suppression only applied once the post already had a revision history.

### Removed

- **The Data Conversion page and the `wp bws-conversion` WP-CLI command**, superseded by *Apply to Existing Posts*; Copy and Map return later as rule types applied through that page. The update unschedules the page's hourly cleanup event and drops its two scratch tables (`bws_acf_conversion_preview`, `bws_acf_conversion_sessions`), which held only previews and in-flight sessions. The unused `includes/support/` classes went with it.
- **The plugin's three other database tables** (`bws_meta_conductor_log`, `bws_relationship_log`, `bws_batch_queue`). Nothing read or wrote them. Activation no longer creates them and the update drops them; uninstall, which used to leave the last two behind, now drops every table the plugin has ever created.
- The *Enable bulk "Apply to Existing Posts" actions* toggle on the General tab. Nothing read it; the update deletes its saved value.
- The unused generic rule engine (`RuleEngine`, `ConditionEvaluator`, `ActionExecutor`, `Entity`) and the handler-base methods that fed it — `process_rule()`, `process_all_rules()`, `bulk_process()`, `process_post()`, `get_statistics()`, `clear_cache()`, `get_defaults()`, `convert_legacy_rule()` — with their run logging. No rule type had used it since the dispatcher took over, and its rule-shape check silently rejected every related-post-terms and title/slug rule (#26). The `bws_meta_conductor_before_process_*` / `after_process_*` / `clear_*_cache` actions no longer fire.
- The per-handler bulk path — `process_existing_posts()` with its time-based and title/slug overrides, and `TitleSlugHandler::preview_rule()` — superseded by the existing-posts applier.
- Four unused admin AJAX endpoints: `bws_validate_acf_field`, `bws_get_acf_fields`, `bws_title_slug_preview`, `bws_title_slug_process_existing`.

## [0.8.2] — 2026-09-18

### Fixed

- **A related-term rule pointing at a term that cannot be read no longer validates clean.** Validation asked WordPress for each trigger and target term and treated any answer as success — but the answer for a term id of `0`, or for a term whose taxonomy is no longer registered (a deactivated plugin, a renamed taxonomy), is an error object, which counts as an answer. Such a rule passed validation silently and then did nothing on every post it covered. Both slots now require a term that is actually readable in a registered taxonomy, and the handler asks that same question everywhere it resolves a term rather than in two places out of five.

## [0.8.1] — 2026-09-10

### Fixed

- **A title/slug pattern that composes from scratch no longer eats its own tokens.** The duplicate-insertion guard, which stops a rule that folds the existing title back into itself from doubling its own prefix or suffix, was measuring every token against the title already on the post, including for patterns that discard it. On a post titled *John Smith*, `{meta:name_pre} {meta:name_first} {meta:name_last} {meta:name_post}` dropped the two tokens that had resolved correctly and saved *Mr. III*; the next save measured against *Mr. III* and put *John Smith* back. The guard now runs only where the base survives into the output: a title pattern naming `{default_title}`, a slug in `prefix`/`suffix` mode, or a `replace` slug naming `{default_slug}`.

  Posts saved while such a rule was active hold the mangled title and slug until re-saved, `post_name` included — so a published post's permalink will change. Check the affected post type before and after.

- **A rule preview can no longer show a blank title.** The pass has always kept the existing title when a pattern resolves to nothing; the preview resolved the same pattern down a second code path that did not, so it could display an empty title the save would never write. Both now run one resolution.

- **The *Slug mode* help text no longer swallows the token it names.** It read "Automatically forced to Replace when the pattern contains ." — Wireframe interpolates a description against the row's own values, and `{default_slug}` matched nothing. Reworded, and a static check now fails on any bare `{word}` in a description on either rule list. Tokens carrying a colon (`{meta:x}`, `{term:tax}`) and the *Available tokens* table were never affected.

## [0.8.0] — 2026-09-09

**Phase 4: rules are an ordered list, and that order is what runs.** The settings page is three tabs instead of five, and no tab holds a per-type section any more. Every rule that writes terms is a row in one repeater; every rule that formats a title or slug is a row in another. Each row has a *Rule type* select at the top, type-specific settings that show and hide on it, and drag-to-reorder. A central dispatcher then executes those lists — one full ordered pass per post, term rules first, then format rules — on every path a post can change by. Drag a rule above another and the result changes; that is the point.

The page also speaks the domain's vocabulary. What a rule does about terms a post already has is a **claim** — *owning*, *contributing*, *deferring* — and every dropdown, row title and doc uses those words.

Four behavior changes are marked ⚠️ below. Read them before upgrading if you run related-term or title/slug rules.

### Added

- **Two ordered rule lists.** `term_rules` holds the six term types — propagation, date window, hierarchy inheritance, level restriction, related terms, terms from a referenced post (ACF). `format_rules` holds title/slug. Each row carries its own `type`; order is array position, and it is the only stored shape ([ADR 0003](docs/adr/0003-ordered-rule-list-and-dispatcher.md)).
- **A central dispatcher per list.** One ordered pass per post: every enabled term rule top to bottom, then every format rule, each recomputing from the post's current state and doing nothing if nothing changed. The same pass runs for an editor save, a bulk apply, the nightly expiry sweep, a programmatic `wp_set_object_terms()` or `wp_remove_object_terms()`, and a bare ACF `update_field()` or REST field write. No rule type registers apply hooks of its own any more, and re-entrancy is one pass-scoped lock per *(post, effect kind)* instead of seven per-handler booleans — a rule's own write cannot restart the pass it is inside, but it stays visible to every rule below it.
- **Cross-type order is now something you author.** A level-restriction rule can sit above a propagation rule; two rules of one type can sit either side of a rule of another. Ordering between rule types used to be decided by hook priorities and by the sequence the plugin happened to construct its handlers in — neither visible nor changeable.
- **Rules that affect other posts declare them instead of writing them.** Propagation reconciles each post against its parent and marks its children; each child then gets its own full pass, so propagation and hierarchy inheritance compose on a child exactly as they do on the post you edited. Deep chains settle one level at a time instead of gaining a level per generation.
- **Both rule tabs lead with a *Rule collisions* panel.** Two rules collide when they write the same thing on posts that can be the same posts — not an error, and nothing is blocked; it means their combined result depends on where they sit in the list, which you now control. The panel is filled in on save and shown on the next load, so a rule set nobody thought to check still gets flagged; a **Check for collisions** button re-runs the test over what is on screen, unsaved rows included. Where the pair is diagnosable the warning names the contradiction: a hierarchy rule adding ancestor terms beside a level restriction that does not keep them (**#51**), two date-window rules that both apply and remove one term (**#69**), two title/slug rules on one post type where the lower never runs. It compares like with like — a taxonomy-wide rule is not yet paired with a term rule aimed at a term inside it ([ADR 0004](docs/adr/0004-claim-axis-and-jurisdiction.md)).
- **Every rule row is numbered**, and a collision warning cites that number, so the rule it names can be found by scrolling.
- **Every rule type gained *Limit to post statuses*.** It was previously offered only by the ACF-reference rule. Empty means every status, so no existing rule changes behavior.
- **New filters.** `meta_conductor_term_pass_enabled` and `meta_conductor_format_pass_enabled` stand a pass down. Everything that already stood the ACF reapply path down — `meta_conductor_acf_reapply_enabled`, a WordPress import, the conversion tool's own writes — now stands both passes down too.
- **Domain model: `jurisdiction`** — the values within one effect target that a rule governs, which is what makes a date-window rule's *owning* (its configured terms) differ from propagation's (the whole taxonomy). See [ADR 0004](docs/adr/0004-claim-axis-and-jurisdiction.md) and `CONTEXT.md`.
- **Five new static harnesses**, host PHP, no WP: H10 kind lists, H11 term-rules config, H12 format-rules config, H13 dispatcher, H14 collision detector. H11 and H12 are the load-bearing ones — a `conditions`-hidden subfield is dropped at sanitize, so a wrong gate silently stops persisting a value rather than erroring, and both run Wireframe's real `Conditions::evaluate()` to assert the exact visible subfield set per rule type. H13 pins the dispatcher's hook registrations and call-site counts, none of which has a runtime signature until it is already wrong on a live site. Six new behavior sweeps drive the real save path on the testbed.

### Changed

- **Five tabs became three: *Auto-Set & Restrict*, *Format & Transform*, *General*.** The empty *Personalize* placeholder is gone — it described rule types that do not exist yet. Restrict is no longer a tab of its own, because a level-restriction rule writes terms like every other rule in that list.
- **Shared settings are genuinely shared** — one *Enabled*, one *Taxonomy*, one *Limit to post types*, one *Limit to post statuses*, one *Claim on terms* — rather than four near-identical copies that had drifted apart in wording. *Limit to post types* is offered only to the five types whose handlers read it; the ACF-reference rule's post type is pinned by the field it monitors. **Changing a row's type discards that row's type-specific settings** — correct, but silent, so the *Rule type* select now says so. Shared settings survive the change.
- **Collapsed rows carry a snapshot title on every rule type**, with the `[Disabled]` marker and the post-type scope: `#3 MC Items: Inherit Topics: ancestors (all levels)`, `Restrict Topics to the deepest level, keeping ancestors`, `MC item slug (MC Items)`. A rule that reached storage without passing through the settings page — a fixture, an import, WP-CLI — is backfilled on the next admin load, at most one write per rule set.
- **Hierarchy rules: one outcome selector instead of two mechanism controls.** *Hierarchy direction* × *child expansion behavior* offered nine combinations for six outcomes, including one pairing that did nothing at all while looking configured. They collapse into **What to apply automatically**, whose five options are the five useful outcomes. *How far to follow the tree* is unchanged. Stored as `inheritance_behavior`; the handler still reads the old pair, and a one-time rewrite on admin load converts a stored row to the outcome it was already behaving as. The pairing that applied nothing converts to a **disabled** rule rather than being given a behavior it never had.
- **Level restriction: *Keep ancestor terms* has one meaning in every mode** — also keep the parent chain of whatever the rule kept. It used to add ancestors in *deepest only* and suppress a pruning pass in *one term per level*, where that pass could never remove anything anyway. *Shallowest only* gains behavior it did not have, and *one term per level* can now end up with more than one term on a level when a kept term's ancestors are added back, which is what asking for the lineage means.
- **Claim vocabulary on every author-visible surface.** The three options now read `Owning: only this rule's terms are allowed here; anything else is removed` / `Contributing: add this rule's terms, leave everything else alone` / `Deferring: add only if the child has no terms in this taxonomy yet`. "Replace existing terms" hid the most consequential fact about that option — it replaces *everything* in the taxonomy, including terms placed by hand or by another rule. `skip` is documented as a fourth claim, *deferring*, rather than as contributing on the strength of "never removes". The words "mode" and "conflict" leave the author-visible strings; both remain as stored keys. **Storage is untouched**: `conflict_handling` still stores `merge` | `replace` | `skip`. No migration, no re-save.
- **⚠️ A *bidirectional* related rule now removes its target term whenever no trigger term is present**, not only at the moment a trigger is removed. An ordered pass hands over rules, not the before/after term IDs `set_object_terms` gives, so the question becomes one about the post's current state. A post carrying the target that never carried a trigger now loses it on the next save or pass. **Rules with *Bidirectional* off are unaffected, and it is off by default.** If you have a bidirectional rule whose target is also applied by hand or by another rule, turn the toggle off or give that rule its own target. A rule whose trigger term no longer exists does nothing at all rather than removing.
- **⚠️ Two *terms from a referenced post (ACF)* rules in the same taxonomy now compose by their position in the list** instead of being unioned. If both have *Keep in sync* on, the **lower one wins** — keep-in-sync means "only this rule's terms belong here", and the rule that runs last is the one that gets to say so. Turn *Keep in sync* off on the second, or reorder them. For the same reason, a dependent that loses its last source under a keep-in-sync rule is emptied by that rule even if an add-only rule still has sources for it; the add-only rule re-adds its contribution when it runs, so put it below. **One rule with several source posts is unaffected** — a rule still unions its own sources. Severing at either end, source deletion, the reverse-field and add-only paths are all unchanged.
- **⚠️ Title and slug rules are applied *after* the post is saved, in every case.** A rule reading no custom fields used to be resolved before WordPress wrote the row, which meant a `{term:}` or `{terms:}` pattern there resolved against the *previous* save's terms and produced a plausible, quietly stale title. A save that changes a title or slug now costs one extra row update; the extra revision is suppressed and the "View Post" link is flushed to the new slug.
- **⚠️ Title and slug rules also run when a post's terms change without the post being saved** — a parent propagating down, a relationship severed, a field written by code. They used to listen only for a save, so those posts kept a stale `{term:}` title until somebody re-saved them. **A term edit on a parent can therefore rename a published child's slug, and WordPress leaves no redirect behind.** If your patterns read terms and your posts are public, review the rules before updating. Narrowing this, and putting a redirect behind a rule-driven slug change, is tracked in [docs/future-work.md](docs/future-work.md).
- **A title pattern reading terms sees the terms your rules just wrote.** Terms-then-title is now how the pass is built rather than a side effect of which hook priority a handler registered at; a rule adding `Coastal` and a pattern reading `{term:Topics}` agree on the first save instead of the second.
- **The nightly expiry sweep runs an ordered pass, not a private removal.** It selects the posts whose window closed and hands them to the dispatcher, so a term a date-window rule writes at 3am is visible to every rule below it. What it removes is unchanged: the expired rule's own out-of-range branch still strips its target whoever put it there ([ADR 0001](docs/adr/0001-temporal-rule-general-model-constrained-ui.md)). It now honours the rule's *Limit to post statuses* — the old run consulted no gate at all, so it stripped terms from drafts overnight that a save of the same draft left alone.
- **A propagation rule's *Limit to post statuses* now applies to the post being written**, so a rule scoped to published posts no longer copies terms onto draft children. The descendant walk consulted no status gate, so the same rule behaved differently depending on which post you saved. Rules leaving the setting empty are unaffected.
- **A rule that would not change a post's terms no longer writes them.** What *owning* / *contributing* / *deferring* mean is computed in one place now, used by both the write itself and the check that decides whether the write is worth making.
- **Rules are stored as the two ordered lists and nothing else.** Since the lists landed the plugin kept the seven per-type arrays alongside them, reconciled on every read and every save — the safe half of an expand-then-contract that let each rule type move one at a time. **No rule changes behavior and no re-save is needed.** A site upgrading from before the lists is migrated on read, not only on admin load, so front-end and cron requests see their rules whether or not anybody has opened the settings page; the migration is additive and order-preserving, and the per-type arrays are dropped from storage on the first write afterwards. One reconciliation rule goes with them: a rule written outside the settings page — WP-CLI, a fixture, an import — used to rebuild the list in a fixed type order, silently re-sequencing every rule in it. Such a rule is now **appended to the end**, where it cannot change what the list already does.
- **A post can be reconciled up to three times in one drain**, not once. Nothing orders the queue, so a bulk edit or an ACF flush can hand the dispatcher a child before its parent, and under a strict one-pass rule the parent's fan-out would then be discarded as already done. Passes are idempotent. In the ordinary case — a save, or a tree reconciled from its root — every post is still passed exactly once.
- **Programmatic reads now see the pre-rule value.** Rules apply once at the end of a save rather than the instant a term is written, so code reading terms back immediately after `wp_set_object_terms()` in the *same* request sees what it wrote, where the expansion used to have happened inline. The editor is unaffected — the pass runs before the response is built — and the Admin Columns inline edit asks for its pass directly.
- **Bulk "apply to existing posts" runs a pass**, for term and format rules alike, so the button and an ordinary save cannot produce different results.
- **A relationship edit made by code alone now reconciles.** A bare `update_field()` used to record the severed link and then never act on it, so the dependent kept a term whose source was gone until somebody re-saved the post. Imports and CLI scripts no longer need to fire `acf/save_post` afterwards to flush.

### Removed

- **The `Settings` compat shell** — `includes/class-settings.php` existed only for the legacy handlers and has had no live caller since 0.6.0. Its blunt top-level `array_merge` in `update_settings()` goes with it, the last clobber that could overwrite sibling rule arrays on a partial write. Handlers and `TaxonomyManager::init_handlers()` no longer pass or accept a settings argument; `flatten_conflict_overrides()` was rehomed to `Storage\OptionRuleStorage` beside `normalize_rule_shape()` first. **The per-taxonomy claim default is still read by nobody** — a rule omitting its own claim continues to fall back to a hard-coded `merge`. The value saves, reads back and flattens correctly; wiring the last leg means settling rule-level-vs-taxonomy-level precedence.
- **Six per-type config classes** — propagation, time-based, hierarchical, level-restriction, title/slug, and the `PersonalizeConfig` placeholder — leaving `ConfigHelpers` and the two ordered-list configs.
- **The duplicated option and field builders in `ConfigHelpers`** (**#38** cluster 1): seven copies of the same "registered objects → slug ⇒ label" loop became one `label_options()`, and two near-identical checkbox builders became one `gate_field()` so the non-overridable-id contract is written once. The hierarchical-only post-type field goes with them — propagation's parent/child requirement is now a note on its rows rather than enforcement by withholding options, which never worked anyway (a flat post type has no children, so a propagation rule scoped to one matches nothing).
- **`remove_conflicting_ancestors()`** on the level-restriction handler, reachable only on the path where it could not remove anything.
- **Two unreachable methods on `TaxonomyManager`**: `ajax_get_dashboard_stats()` (its registration was dropped in Phase 2c and no script requests the action) and `get_dashboard_stats()`, its only caller.
- **`TitleSlugHandler`'s hooks and request state**: the `wp_insert_post_data` pre-write filter, the `acf/save_post`/`save_post` priority-99 pair, the `redirect_post_location` fix (moved onto the dispatcher with the write it compensates for), `find_matching_rule()`, `process_for_post()`, `reapply_for_post()` and five request-scoped maps. The handler holds no state at all now: one method takes post data and returns post data.
- **The type-keyed storage path**: the seven per-type rule arrays, the derived kind-list read and its per-request memo, the save-time projection of the ordered lists back onto those arrays, and the reconciliation that decided on every admin load whether the stored list could still be trusted. `get_rules()` / `save_rule()` / `import_rules()` and the rest still speak in rule types; a type is now a filter over its kind list.

### Fixed

- **Saving a rule that already matches what is stored no longer reports a failure** (**#27**). `update_option()` answers `false` both for a genuine write failure and for a write that was not needed because the value was already there, and the storage mutators treated the second as the first — so a programmatic save or an import of a rule identical to one already stored came back as an error, counted by `import_rules()` under *errors* rather than *imported*. The data was correct in every case; only the report was wrong. Storage now re-reads and answers failure only when the data really did not persist.
- **Propagation into a *descendants* hierarchy rule no longer gives children a level of terms nobody asked for** (**#35**). Saving a parent used to walk every descendant and write it directly, so the written child never got a rule pass of its own: one rule reached it, out of the authored order, and whatever else was listening then ran against that write on its own hooks. Each post now reconciles itself against its parent under the whole list, in your order.
- **Removing a term from a parent still removes it from descendants**, including a removal made with `wp_remove_object_terms()`, which fires none of the usual save hooks. Current state cannot answer that case — once the parent no longer has the term, nothing distinguishes it from a term the child was given independently — so the removal is recorded at the moment it happens and each child subtracts it. Two consequences: a term removed and re-added to the parent in the same request is now **kept** on the children, and a parent whose ACF mirror lags its native terms within one request can no longer bounce the removed term back down.
- **Level restriction no longer replaces a post's terms with the contents of its ACF field.** When it found an ACF taxonomy field to prune it pruned the field and then overwrote the post's whole taxonomy with the result — survivable on an ACF save, where the field was authoritative for the save in hand, but not inside an ordered pass, where it would wipe terms a rule earlier in the list had just added. It now prunes the field and leaves the taxonomy to the native half of the same rule.
- **`deleted_term_relationships` is now one of the dispatcher's triggers.** `wp_remove_object_terms()` fires it and nothing else, so a term taken off a post that way previously provoked no rule pass at all. Propagation had hooked it privately since 0.6.2; the gap was never propagation's alone.
- **Row titles for General-tab claim overrides** no longer interpolate the raw stored value (`category: replace`); they read `Categories: owning`. Existing rows show the new title after their next save.
- **A related rule saved before the Wireframe admin is repaired on load** rather than rendered with config defaults. Such a row may carry scalar term ids, which would render its selects empty and persist *that* on the next save, silently disarming a live rule. The repair also sheds the old three-token title keys; related rows use the shared row-title snapshot, keeping the `Topics: Coastal → Status: Featured (MC Items)` shape.
- **Two `mc-rules` fixture bugs** (dev tooling only — not shipped). `verify.php`'s only cron coverage was a false green: it asserted the cleanup event was scheduled, which it is at plugin load and stays under `DISABLE_WP_CRON`, so it passed on a site where `cleanup_expired_rules()` had never run. It is now behavioral and drives its subject through the handler rather than planting a term. And `post_types` / `filter_taxonomies` were seeded as `{slug: true}` maps, which Wireframe's REST validator rejects — it validates the map's *values*, so `true` arrived as `"1"` — leaving four tabs unsaveable on a seeded testbed. Handlers read both shapes, which is why it went unnoticed.
- **Known, not fixed:** two date-window rules naming the same target term cancel each other, because an out-of-range rule strips that term whoever applied it ([#69](https://github.com/davidofchatham/meta-conductor/issues/69)). That is the same property that gives the rule type its retroactive ownership, and provenance is rejected ([ADR 0001](docs/adr/0001-temporal-rule-general-model-constrained-ui.md), [ADR 0002](docs/adr/0002-cross-rule-composition.md)), so the remedy is the collision warning above.

## [0.7.0] — 2026-08-12

Term sync now follows ACF itself: a new write queue on `acf/update_value` catches every ACF write, including Admin Columns edits, bare `update_field()`, and REST, not just the ones that fire a save hook. Also repairs the Data Conversion tool, the bulk "process existing posts" button, and three propagation/severance gaps. Two behavior changes are flagged ⚠ below: imports no longer sync terms, and keep-in-sync rules can now clear a taxonomy from the dependent end.

### Added

- **AC-agnostic ACF write queue (#42).** New `Core\AcfWriteQueue` watches ACF's own `acf/update_value` filter — the one signal that fires for *every* ACF write — records the posts touched, and reapplies every handler once those writes have landed. This covers all the paths that fire no `save_post`-family hook and therefore silently skipped term sync: Admin Columns Pro v7 inline/bulk edits, bare programmatic `update_field()` (custom code, WP-CLI, cron), and REST writes to an ACF field. The 0.6.0 AC-only fallback (#37) is retained but reduced to a single `flush_post()` call, so inline-edit responses stay accurate while all apply logic lives in one module. Ordinary editor/REST post saves are unaffected — the queue *claims* those posts above every handler priority, so they run through the existing path exactly as before.
  - New filter `meta_conductor_acf_reapply_enabled` (bool, post ID) — force the behavior on or off per site. The gate sits on the apply step every flush path funnels through, so returning `false` disables reapply everywhere including the Admin Columns inline-edit path. The filter is always handed a real post ID, never one of ACF's `options` / `user_N` / `term_N` pseudo-targets.
  - **The conversion tool suppresses reapply for its own writes.** It writes target fields with `update_field()`, so without this every converted post would be reapplied at shutdown or at the bounded flush — a second wave of rule processing on top of the heaviest run the plugin does. Suppression is scoped to the conversion call, not the request. Reconcile afterwards with "Apply to Existing Posts", as with imports.
  - A bounded mid-request flush past a fixed cap (100 pending posts) keeps a long single-process run writing progressively instead of deferring everything to shutdown. The cap is deliberately NOT filterable yet: no site has needed to tune it, and adding a filter later is non-breaking whereas removing a published one is not.
  - Regression guard `tests/verify-acf-write-queue.php` (H8) pins the four properties that make the mechanism correct and that a refactor could silently break: claim priority above the latest handler, the import gate, the positive-integer post-ID target gate, and the bounded flush skipping the post currently mid-write.

### Changed

- **⚠️ Imports no longer sync terms (#42).** The write queue stands down entirely while `WP_IMPORTING` is set (WP core importers and WP All Import both set it), so an import of thousands of posts does not trigger thousands of rule recomputes. **Reconcile afterwards with "Apply to Existing Posts".** Override with `meta_conductor_acf_reapply_enabled`.
- **⚠️ Behavior change for live `related_post_terms` rules with `keep_in_sync`.** With #43 fixed, a dependent that loses its **last** source now reaches the existing true-orphan path, which performs an *empty replace* on that taxonomy — clearing manually assigned terms alongside the inherited ones. This is the pre-existing keep-in-sync contract (the same already happened on a holder-end sever), but it is now reachable from the end editors actually touch. **If you run a live rule of this type, audit that taxonomy before upgrading.**
- **`UnifiedHandlerBase` split into traits (agent-friendliness; no behavior change).** The shared term + ACF primitives moved out of the 1067-line base into two composed traits: `TermOperations` (`apply_terms_to_post`/`remove_terms_from_post`/`post_has_terms`/`terms_fingerprint`) and `AcfBridge` (`get_acf_taxonomy_value`/`set_acf_taxonomy_value`/`get_acf_taxonomy_fields`). Both are `use`d on the base itself, so every handler still resolves them via `$this->…` unchanged — pure structural refactor. Base drops to ~800 lines. H2 autoload harness now `trait_exists`-checks both.
- **Phase 2b rename sweep (internal identifiers).** Completes the branding pass begun in 2c:
  - Text domain unified to `meta-conductor` across all `__()`/`_e()` calls (510 args, 29 files). Cosmetic (private plugin, no `.po` files) but removes the mixed `bws-meta-manager`/`bws-taxonomy-manager` domains.
  - Plugin constants renamed `BWS_META_MANAGER_*` → `META_CONDUCTOR_*` (`VERSION`/`PLUGIN_DIR`/`PLUGIN_URL`). The 3 dead `BWS_TAX_MANAGER_*` defines (zero references) were dropped. No back-compat aliases — no external consumer references them.
  - Nonce action `bws_taxonomy_manager_nonce` → `bws_meta_conductor_nonce` (21 sites).
  - Core hooks (rule-engine, condition/action, storage-factory, unified-base) renamed `bws_meta_manager_*` → `bws_meta_conductor_*`, including the dynamic `before/after_process_{type}` and `clear_{type}_cache` actions and paired transient key. No aliases (no external listeners). Conversion-subsystem hooks (cron/AJAX/transients) and the JS localized object deferred to Phase 7.
  - Fixed a latent stale admin-page slug (`bws-meta-manager` → `meta-conductor`) in the conversion tab-URL builder.

### Removed

- **Dead `validate_rule()` handler overrides + orphaned helpers (#40).** The public `validate_rule()` overrides on the time-based, propagation, level-restriction, and title-slug handlers had **zero call sites** (whole-tree grep confirmed) — rule saving goes through Wireframe → storage normalization, never a handler `validate_rule`. Removed the 4 overrides plus their sole-caller-orphaned `sanitize_rule_data` (×3) and `is_valid_date` (×1). Live paths (`validate_rule_internal`, the base compat wrapper) untouched. Net −254/+33 lines across the handlers; H1–H6 green.

### Migrated

- **Core log table renamed** `{prefix}bws_meta_manager_log` → `{prefix}bws_meta_conductor_log` via an idempotent `RENAME TABLE` in the `admin_init` version-check seam (fires on the first admin request after upgrading; guarded so it runs at most once and preserves existing rows). Uninstall now drops all three historical table names.

### Fixed

- **ACF Reference: a dependent dropping its own relationship now severs (#43).** For a push rule with `keep_in_sync`, clearing the reverse relationship field on the *dependent* post — the natural way to say "this item no longer belongs to that group" — left the inherited term in place forever. The sever capture recognised only two shapes (a push rule's forward field edited on the holder, a pull rule's reverse field edited on an eligible source); the third, a push rule's reverse field edited on an eligible dependent, was missing. Both reverse-resolution styles are covered — an explicitly configured `reverse_acf_field_name` and an ACF native bidirectional partner. Clearing the relationship from either end now does the same thing. Rules with neither a configured reverse field nor a native bidi partner still have no reverse field name to match, so their edit-sever remains covered at delete time only — unchanged, and documented at the enforcing code.
  - Side effect: because the #42 flush routes through the handler's normal ACF-save entry point, it also drains pending severs — closing the previously documented gap where a bare `update_field()` captured a sever that nothing ever processed.
  - The `$severed` bookkeeping's key contract changed from "the source that severed" to "the post whose save drains the entry"; a dependent-end sever keys under itself, since that is the only post saved in the request.
- **Fixture blueprint `mc-rules` v5.** Adds the reverse-field surface the matrix already called for: an explicit reverse field (`mc_parent_section`, tier 1) on the existing `related_post_terms` rule, plus a self-contained ACF native-bidirectional pair (`mc_bidi_items` ⇄ `mc_bidi_sections` on new `section-bidi`/`item-bidi`, taxonomy `mc_flag`, tier 2). Two rules are required because an explicit reverse short-circuits the bidi tier — one rule can only prove one tier.
- **Value-independent ACF field discovery in level-restriction + related handlers (#41).** Both handlers discovered ACF taxonomy fields via `get_field_objects($post_id)`, which returns `FALSE` for a post with no saved ACF meta — so an attached-but-empty ACF taxonomy field was never found and the ACF path silently no-opped. Rewired to the shared `get_acf_taxonomy_fields()` (resolves fields from field-group *location* rules, value-independent; same fix landed for propagation in `f9f4926`). Level-restriction now writes by field **key** so a first write registers the ACF reference row. Verified on the local testbed: a previously-empty subject's ACF taxonomy field is discovered and pruned to `one_per_level`, native + ACF channels agree.
- **Data Conversion tool was completely unusable — every selector stayed empty and no conversion could run.** The eight `wp_ajax_bws_meta_manager_conversion_*` endpoints in `TaxonomyManager` were divergent local copies that shadowed the canonical, correctly-shaped handlers on `ConversionUi`, each emitting a payload the client couldn't consume:
  - **Fields** (`get_fields`) returned each group's `fields` as a key-preserved PHP array → JSON object `{}`, so `conversion-admin.js`'s `group.fields.forEach` silently no-op'd ("Total fields added: 0"). It also ignored `content_type`/`post_types`/`taxonomies`/`field_type_filter`, returning all groups unfiltered.
  - **Taxonomies / terms / options** were wrapped (`{taxonomies:…}`, `{terms:…}`, `{options:…}` with the wrong inner key) where the client expected bare arrays → Source/Target Taxonomy dropdowns rendered blank, term and option mapping broke.
  - **Estimate-size** and **process-chunk** were unimplemented stubs returning hardcoded zeros (size dialog showed `undefined`; chunked runs did nothing yet reported complete).
  - **Process** and **preview** read a nested `$_POST['config']` array the client never sends — the form posts a flat `FormData` — so conversions ran on empty config.

  All eight endpoints now delegate to `ConversionUi` via a lazily-built instance on `ConversionManager` (`get_conversion_ui()`), which owns the canonical response shapes and reads the flat POST through `sanitize_conversion_config()`. The five `ConversionUi` handlers that lacked auth checks (`handle_get_fields`/`get_options`/`get_taxonomies`/`conversion`/`preview` — chunk/estimate/terms were already guarded) gained the nonce + `manage_options` check the old stubs carried, so rerouting is not a security regression.
- **Bulk "process existing posts" now works for the hook-driven handlers (was an inert, over-reporting button).** `process_existing_posts()` drove bulk re-apply through `process_post()`, which the hook-driven handlers (related, propagation, level-restriction) override as a no-op — so bulk did nothing yet reported every scanned post as processed. The base now routes bulk through a new `apply_to_post(int, array): bool` primitive that each hook-driven handler overrides from its own per-post logic (level-restriction wires the long-kept-ready `apply_level_restrictions()`; related re-uses its add-only `process_related_terms`; propagation runs its down/up walk; time-based its date-range apply). `apply_to_post` returns whether the post's terms *actually changed* (measured by a before/after taxonomy fingerprint — target-term taxonomy for related/time-based, self∪descendants for propagation), and the batch message now reports changed-of-scanned per batch, so the count is honest instead of "Processed N of N" while writing nothing. (#31)
- **Propagation: removing a term from a parent now sticks on its descendants.** When a parent carried an ACF taxonomy mirror field (the normal case), a down-removal was undone within the same request: the removal pass stripped the term from every descendant, then the add pass re-read the parent as native∪ACF and — because the parent's ACF mirror still held the pre-removal value — re-pushed the just-removed term back onto them. The add pass now excludes the same-request removals from its source, so removals persist. Method-independent (`wp_set_object_terms([])` and `update_field([])` both hit it). (#45)
- **Propagation: `wp_remove_object_terms()` on a parent now propagates the removal down.** That function fires `deleted_term_relationships`, not `set_object_terms`, so the removal-propagation path was never reached and descendants silently kept the term (sibling gap to #45, which fixed the `set_object_terms` path). A new `deleted_term_relationships` hook runs the removal walk under the same reentrancy guard. On the plain `wp_set_object_terms` path — where WordPress removes dropped terms via an internal `wp_remove_object_terms` and both hooks would see the same removal — the delete hook records the handled term-taxonomy IDs so the set hook does not walk them a second time. (#47)

## [0.6.1] — 2026-07-17

### Fixed

- **Admin settings page now loads on symlinked installs.** When the plugin is symlinked into `wp-content/plugins` (a common local-dev layout), PHP's `realpath()` resolves the Wireframe package to a path outside `WP_PLUGIN_DIR`, so Wireframe's asset-URL derivation failed and emitted a broken script/style base (e.g. `https://site.testindex.js`) — the admin UI never rendered. The Wireframe bootstrap now passes an explicit `assets_url` derived from `plugins_url()` (which honors the symlink), so the React bundle and stylesheet load correctly. Non-symlinked installs are unaffected.

## [0.6.0] — 2026-07-10

Phase 3 complete: the last three legacy handlers migrate to the unified base, the legacy base class and the redundant save loop are removed, and each migrated rule type gets a config/label pass. Also fixes the Admin Columns integration for Admin Columns Pro v7.

### Changed

- **Level Restriction, Propagation, and Date Window (time-based) rules migrated to the unified handler base.** These were the last three rule types still on the old handler base. Behavior is unchanged for existing rules, with the fixes and polish below.
- **"Limit to post types" is now multi-select on every rule type.** Propagation, Level Restriction, and Date Window rules previously took a single post type; they now use the shared post-type checkboxes (empty = all). Propagation offers only hierarchical post types (it needs a parent/child relationship). *Existing single-post-type rules of these three types need a one-time re-save to pick up the new field.*
- **Clearer collapsed row titles:**
  - Propagation: e.g. "Pages: Copy Breakers terms to children (replace)" — post-type scope shown only when restricted.
  - Date Window: e.g. "2026-05-26–2026-05-27: Apply Shakers: Grandchild ii to posts with Breakers: Term A" — date window first, then the target term, scope, and any post filter.
- **Level Restriction "Keep ancestor terms"** (was "Include ancestors") now has an accurate description of what it does in each mode and only appears in the modes where it has an effect.

### Fixed

- **New child posts now inherit their parent's terms on their own save** (propagation), honoring the rule's conflict handling (merge / replace / skip). Previously a new child did not receive inherited terms until the parent was re-saved.
- **Propagation no longer writes/logs a redundant term update** when a post already has the terms — both directions (a child inheriting from its parent, and a parent cascading to its children). A no-op parent save no longer re-writes terms to every descendant.
- **Propagation now populates a child's ACF taxonomy field even when the child had no ACF value yet.** Field discovery used `get_field_objects()`, which returns nothing for a post with no saved ACF meta, so a never-populated child could never receive its first ACF write (native terms applied, ACF field left empty). Fields are now resolved from ACF location rules (value-independent), and the first write uses the field key so ACF registers the field reference correctly. The child-inheriting and parent-cascading paths, the ACF-only source read, and the term-removal path all use the same discovery.
- **Prevented a latent crash**: propagation and level-restriction rules that act on an ACF taxonomy field would have hit an undefined-method error after the base migration; the ACF read/write helpers are now on the unified base. (Only reachable with an ACF taxonomy field configured; native-taxonomy rules were unaffected.)
- **Date Window daily cleanup no longer runs twice** — the scheduled expired-term cleanup was registered both directly by the handler and via a redundant relay; the relay is removed.
- **Date Window "Filter by taxonomies" now works** — the taxonomy filter read the checkbox field in the wrong shape, so a rule with a taxonomy filter set never matched any post. Filtering by specific terms was unaffected.
- **Post-status gating hardened** — the shared post-status filter didn't normalize its checkbox value, so a status gate could be silently bypassed. (No rule type gates on status via this path yet; fixed proactively.)
- **Post-type gating normalized consistently** — the shared post-type gate hand-rolled its checkbox extraction while the post-status gate used the canonical helper; both now go through the same extractor, removing a drift risk. No behavior change for correctly-saved rules.
- **Level Restriction ACF saves no longer re-enter the handler** — saving a post whose ACF taxonomy field is under a level-restriction rule wrote terms without setting the reentrancy guard, so the handler ran a second (redundant) restriction pass in the same request. The guard is now symmetric with the native-terms path. (Idempotent before; the fix removes the wasted work and an edge-case extra write.)
- **Bulk "process existing posts" reads the correct post-type key** — the bulk tool still read the old scalar `source_filters['post_type']` and so would have scanned only the `post` type for the migrated rule types (which now store the plural `post_types` checkboxes). It now reads `post_types` (empty = all), falling back to the legacy key. (Not yet reachable via UI — see [#31](https://github.com/davidofchatham/meta-conductor/issues/31).)
- **Admin Columns Pro v7 edits reapply rules again** — the Admin Columns integration used pre-v7 hook names and signatures, so on AC/ACP v7+ its hooks never fired and inline/quick/bulk-edit changes stopped driving rule reapply. AC v7 writes ACF fields via `update_field()`, which fires `acf/update_value` only — never the save hooks the handlers listen on. A new `ac/editing/saved` fallback now reapplies every ACF-listening handler's sync (ACF reference, Related Term Mapping, Level Restriction, Propagation, Title & Slug) after an AC v7 edit; native taxonomy-column edits were already covered. ([#37](https://github.com/davidofchatham/meta-conductor/issues/37))
- **Admin Columns Pro is detected correctly on v7** — the "Admin Columns Pro" diagnostics status checked for a class that no longer exists in v7, so it reported "Not Active" even when ACP was active. It now checks the `ACP_VERSION` constant.

### Removed

- **Legacy `BWS_Handler_Base` class deleted** — all seven rule handlers now share `UnifiedHandlerBase`.
- **Redundant global save loop removed** — each handler registers its own hooks; the Date Window rule no longer runs twice per save.
- **Dead pre-v7 Admin Columns integration deleted** — the old `class-admin-columns-integration.php` (legacy hook names, an unreachable scheduled reapply event) is replaced by the `ac/editing/saved` fallback above.

### Known interactions (filed, not blocking)

- Propagation + hierarchical rules on the same taxonomy compose: children can gain one extra expansion level ([#35](https://github.com/davidofchatham/meta-conductor/issues/35)).
- Propagation has no inherited-vs-manual term tracking; a mode switch can strand a previously inherited term ([#34](https://github.com/davidofchatham/meta-conductor/issues/34)).
- Bulk "process existing posts" is inert for hook-driven handlers and has no UI trigger yet; systemic fix deferred to the Migration/Preview tool ([#31](https://github.com/davidofchatham/meta-conductor/issues/31)).
- Propagation treats a post's native terms and its ACF taxonomy field as one merged set and mirrors that set into **both** stores on the children. With the ACF field's Load/Save Terms ON (the default) the two stores are already identical, so this is invisible. With Load/Save Terms OFF — where the native and ACF values are intentionally kept separate — propagation collapses that separation on the children (a parent's native-only term appears in the child's ACF field and vice-versa). Propagation is not channel-preserving by design; if a "keep native and ACF separate" model is needed, file an issue.
- ACF Reference (Related Post Terms) does not strip a synced term when the **dependent** end drops a bidirectional relationship (e.g. clearing the relationship on the event rather than the schedule). The term-removal sever is missed on both the editor and Admin Columns paths; adding a relationship still syncs correctly ([#43](https://github.com/davidofchatham/meta-conductor/issues/43)).
- The Admin Columns v7 reapply is Admin-Columns-coupled. An AC-agnostic version driven from `acf/update_value` (covering bare `update_field()` and REST writes) is tracked separately ([#42](https://github.com/davidofchatham/meta-conductor/issues/42)).

## [0.5.0] — 2026-06-30

### Added

- **Disabled rules are flagged in their collapsed row title** — ACF reference and Related Term Mapping rules now show a `[Disabled]` prefix on the row label when switched off, so a disabled rule is recognizable without expanding it. (The marker updates when you save the rule.)

### Changed

#### ACF reference rules ("From referenced post") reworked

- **Direction is now selectable.** Each rule's ACF field pins the "field holder" post type; a new **Authoritative end** option says which end owns the terms — *Field holder is the source* pushes the holder's terms out to the related posts, *Related posts are the source* pulls their terms onto the holder (the old behavior). Existing rules keep the pull behavior automatically; only newly added rules default to push.
- **Single taxonomy.** The separate Source/Target taxonomy selectors are collapsed into one **Taxonomy** field. Copying terms across two *different* taxonomies never actually worked (terms are copied by ID, and an ID belongs to one taxonomy), so the second selector was a footgun. Existing rules keep their source taxonomy.
- **"Bidirectional" → "Keep in sync."** Clearer name for the same idea: when on, copied terms are removed from the target once the source no longer has them; when off, terms are only added, never removed.
- **Source publication-status filter.** New **Limit to source statuses** option — only copy terms from source posts with the chosen statuses (e.g. published only). Empty = any status. Gates the *source*, not the target.
- **Optional reverse relationship field** for faster two-way lookups; auto-detects ACF native bidirectional fields, falling back to a query when none is configured.
- **Rule row titles** rebuilt: e.g. "Copy Sport Connectors terms to Team schedule on Published".
- **Conflict handling option removed** — "Keep in sync" now controls add-only vs replace. Existing rules map automatically (merge → off, replace → on).

### Heads-up (existing ACF reference rules)

- Migration is automatic and behavior-preserving — existing rules continue to pull onto the field holder, in their source taxonomy, with the same add/remove behavior. **Re-save a rule to refresh its row title** and to adopt the new single-taxonomy/direction wording. A rule that previously used the rare `skip` conflict mode is migrated to add-only; re-check those.

### Internal

- ACF reference handler migrated to the unified handler base (Phase 3). Sync is now **declarative and source-authoritative**: a post's terms in the synced taxonomy are recomputed from its current related posts on every relevant save, rather than tracked incrementally — safer under multiple rules and reorders.
- **Removed** the legacy `AcfIntegration` term-sync engine — a parallel reimplementation of several rule types on the old rule schema. Redundant for taxonomy fields that load/save terms to the post (ACF mirrors native ↔ field, so the handlers reading native terms already see everything). The migrated handlers are the sole writers; engine-off parity was verified on real data before removal. The `bws_mc_acf_sync_engine_enabled` filter is gone with it.

## [0.4.3] — 2026-06-22

### Fixed

- **Fatal error when ACF or Admin Columns integrations read handler rules.** `get_enabled_rules()` was `protected` on both handler base classes but called cross-class by the ACF and Admin Columns integrations, throwing `Call to protected method ... from scope ... AcfIntegration`. Now `public`.

## [0.4.2] — 2026-06-20

### Changed

- **All rule rows now start collapsed** on the settings page, matching the Related Term Mapping rows from 0.4.1. Applies to every rule type (hierarchical, propagation, time/date window, ACF reference, level restriction, title/slug, and the general taxonomy overrides). Click a row to expand it. Improves orientation when many rules are configured.

## [0.4.1] — 2026-06-19

### Added

#### Phase 3b — multi-trigger Related Term Mapping + UX fixes

- **Related Term Mapping rules now accept multiple trigger terms.** Previously limited to one trigger term per rule; now any number can be listed and the rule fires if the post has **any** of them (OR semantics). Previously, if you had already entered a second trigger term in the UI, it was stored but silently ignored at runtime — after this update it fires. Check existing rules and remove any stray second terms if that isn't the intended behavior. Row labels now display all trigger terms joined by ", ".
- **Term picker now sorted alphabetically** — trigger-term and target-term dropdowns list taxonomies in label order, terms in name order. Previously taxonomies appeared in registration order, which looked arbitrary on sites with many taxonomies.
- **Related rule rows start collapsed** — all rules load collapsed on the settings page. Click to expand. Improves orientation when many rules are configured.
- **Search re-enabled after first term selection** — the prior `max: 1` cap on the trigger-term field disabled the search input after one pick; removing the cap restores continuous search.

## [0.4.0] — 2026-06-19

> Combined release: the Phase 2a PSR-4 restructure (internal, no behavior change) plus the Phase 3a multi-post-type Related Term Mapping work. Still the unstable `0.x` line — no migration path guaranteed pre-1.0.

### Changed

#### Phase 2a — PSR-4 namespacing (internal; no user-visible or behavior change)

- **All `includes/` classes namespaced under `BWS\MetaConductor\`** and loaded via a new root `autoload.php` (kebab `class-{name}.php` map). The 12 manual `require_once` chains in the main file — and surviving ones in method bodies — were removed; classes now autoload on demand.
- **Class + file renames**: dropped the `BWS_` prefix, CamelCase with acronyms lowered (`Acf`/`Cli`/`Ui`) to satisfy the autoloader's no-consecutive-caps rule. Subnamespaces map to directories: `Core\`, `Handlers\`, `Storage\`, `Conversion\`, `Admin\`/`Admin\Config\`, `Integrations\`, and `Support\`.
- **`includes/abstracts/` and `includes/lib/` eliminated**: abstract bases co-located into `handlers/`/`storage/`; the reusable modules (`BatchProcessor`, `TermMigrator`, `FieldConverter`, `ValueMapper` + interfaces) moved to `includes/support/` as their own `Support\` namespace (renamed from `lib/` to avoid collision with the vendored `libs/`).
- **Global classes leading-backslash qualified** under the new namespaces (`\WP_Query`, `\DateTime`, `catch (\Exception`, `\WP_CLI::`, …).

### Added

- **`tests/` dev harnesses** (export-ignored from the release ZIP): `verify-autoload.php` proves all class FQNs resolve without booting WordPress; `lint.php` runs a `php -l` sweep plus static checks that no manual plugin-file `require` survives and no global class is left unqualified in code.

#### Phase 3a — multi-post-type Related Term Mapping

- **Related Term Mapping rules now apply across multiple post types.** The single post-type dropdown became a "Limit to post types" checkbox set — leave all unchecked to apply to every post type using the taxonomy. One rule can now cover a cross-post-type term mapping instead of one rule per post type. **Existing related rules must be re-saved** (the stored scalar `post_type` key is no longer read; pre-1.0, no migration — see the `0.x` note above).
- **`RelatedHandler` migrated off the legacy `BWS_Handler_Base` onto `UnifiedHandlerBase`** (Phase 3 step 1). Post-type gating now flows through the unified base's `should_process_post`, which reads the Wireframe checkbox shape natively.

### Added

- **`ConfigHelpers::post_types_field()`** — the canonical "Limit to post types" checkboxes subfield, shared by every rule type that scopes by post type. Single source of truth for the field id, label, and empty-means-all semantics.
- **Term-utility primitives on `UnifiedHandlerBase`** (`apply_terms_to_post`, `remove_terms_from_post`, `post_has_terms`, `debug_log`), ported verbatim from `BWS_Handler_Base` so handlers migrated off the legacy base inherit them.
- **Readable related-rule row titles** — collapsed rows now read "_Taxonomy_: _Trigger term_ → _Taxonomy_: _Target term_" (e.g. "Shakers: Parent 1 → Breakers: Grandchild ii") instead of a bare term ID; an "any term from taxonomy" trigger shows just the taxonomy name. Rules limited to specific post types get a suffix (e.g. "… (Posts, Pages)"); rules applying to all post types show none. Names are snapshot into the rule at save (via the `wp-wireframe/save/payload` filter); renaming a term shows the old name until the rule is re-saved.

### Changed

#### Hierarchical rules UX

- **Post-types field relabeled** "Post types (optional)" → "Limit to post types" with a clearer empty-means-all description, and **moved up** to sit directly under Taxonomy (scope before behavior). Now uses the shared `ConfigHelpers::post_types_field()`.

## [0.3.1] — 2026-06-19

> Post-`0.3.0` review pass. Addresses correctness findings from the Phase 2c code review (PR #17).

### Added

- **`BWS_Rule_Storage::get_raw_settings()`** — exposes the raw cached settings option (including non-rule global keys like `conflict_handling_overrides` and `manual_processing_enabled`) so callers avoid a second `get_option()` round-trip. The interface now defines 16 methods; any future storage backend must implement it.

### Changed

- **`save_rule()` return-value contract** — now returns `-1` on failure and the zero-based rule index on success (previously `0` meant *both* failure and the first-ever rule). **External callers must guard with `>= 0`, not `> 0` or `!== 0`.**

### Fixed

- **`save_rule()` reported the first-ever rule as a failure** — index 0 is a valid first rule, so `import_rules()` (and any `> 0` caller) flagged the first imported/duplicated rule as failed. Failure now returns `-1`. Input guard added: any `rule_id < -1` is rejected (`-1` is the sole "create new" sentinel) so a failure return can't be silently round-tripped as a create.
- **`import_rules()` duplicate detection used a fuzzy substring match** — `search_rules()` (`strpos`-based) flagged a rule named "Foo" as a duplicate of an existing "Food" and skipped it. Now an exact-name comparison.
- **`{pub_*}` date tokens used PHP's server timezone, not WordPress's** — `get_pub_part()` built a `DateTime` from `post_date` (stored in WP's configured tz) without binding a timezone, so `{pub_year}`/`{pub_hour}` etc. were wrong on hosts where PHP tz ≠ WP tz. Now uses `new DateTimeImmutable($post->post_date, wp_timezone())`. **Behavior change:** computed titles/slugs for posts published near a day/hour boundary may differ from prior output on affected hosts; re-saving a post recomputes against the corrected timezone.
- **`log_results()` re-read the settings option on every rule run** — bypassed the storage cache with a fresh `get_option()` per processed rule. Now memoized once per request per handler instance.
- **`BWS_Settings::get_settings()` issued a second `get_option()`** for the non-rule global keys after the storage layer had already cached the option. Now reads those keys from the storage cache via `get_raw_settings()`.

## [0.3.0] — 2026-06-18

> Pre-1.0 development line. The `0.x` series is unstable: schema, option keys, and public API may change between any two pre-release versions without a major bump. First production-ready cut ships as `1.0.0`.
>
> This line absorbs the unified framework, conversion tooling, Title/Slug rules, the Wireframe UI swap, and the rename. `@since` tags track three dev generations: `0.1.0` (original legacy handlers), `0.2.0` (unified rewrite + storage/conversion), `0.3.0` (Wireframe admin + diagnostics).

### Added

#### Unified framework
- **`BWS_Entity`** — polymorphic wrapper over posts, terms, users, comments.
- **`BWS_Rule_Engine`** — orchestrator pipeline (source filters → conditions → targets → actions).
- **`BWS_Condition_Evaluator`** and **`BWS_Action_Executor`**.
- **`BWS_Unified_Handler_Base`** — abstract base for unified-framework handlers with storage abstraction methods (`get_enabled_rules`, `get_all_rules`, `get_rule`, `save_rule`, `delete_rule`).
- **PHP 8.1 enforcement** at activation, on `plugins_loaded`, and via syntax usage.

#### Storage
- **Storage abstraction layer** — `BWS_Rule_Storage` interface (15 methods), `BWS_Option_Rule_Storage` (wp_options implementation), `BWS_Storage_Factory` with migration tooling. Prepares plugin for a CPT-backed storage backend.
- **Six database tables** created on activation: `wp_bws_meta_manager_log`, `wp_bws_acf_conversion_preview`, `wp_bws_acf_conversion_sessions`, `wp_bws_relationship_log`, `wp_bws_batch_queue`, `wp_bws_taxonomy_manager_log`. Validation + admin notice on failure.

#### Rules and handlers
- **Hierarchical Handler** rewrite with smart child expansion (3 explicit modes) and bidirectional hierarchy propagation.
- **Propagation Handler: term removal propagation** — `on_parent_terms_set()` diffs `$old_tt_ids` against `$tt_ids` and removes terms from children before re-applying current terms. New `propagate_term_removals_to_children()`.
- **Title & Slug Rules** — new rule type that customizes post titles and slugs from a pattern of tokens (`{meta:field}`, `{default_title}`, `{default_slug}`, `{date_year|month|day|hour|minute:field}`, `{pub_*}`, `{term:tax}`, `{terms:tax}`).
  - Token engine with separator auto-trimming for empty tokens (no dangling `(` / `:` / `-`) and a duplicate-insertion guard that skips tokens whose value already appears in the base title or slug.
  - Slug modes: `replace`, `prefix`, `suffix`. Server-side enforcement forces `replace` when slug pattern contains `{default_slug}` (prefix/suffix would double-insert).
  - Slug collision avoidance with optional date escalation ladder (year → month → day → hour → minute) before falling back to `wp_unique_post_slug()`. Escalated date parts insert adjacent to existing date tokens in the slug (e.g. `2026-post-1` → `2026-05-post-1` → `2026-05-27-post-1`).
  - Idempotency on re-save via `_bws_raw_title` / `_bws_applied_title` postmeta with inverse-strip recovery when the user edits the computed title.
  - Hybrid hook timing: non-meta rules compute title+slug in `wp_insert_post_data` (pre-write) so the editor shows correct values immediately; meta-dependent rules (`{meta:*}`, `{date_*:field}`) defer to `acf/save_post` (99) / `save_post` (99) with `redirect_post_location` cache flush for correct "View Post" link.
  - Single `wp_update_post()` call writes title and slug together; suppresses duplicate revisions. Pre-write path avoids the second write entirely.
  - Preview AJAX endpoint and bulk apply-to-existing endpoint with batched progress.
  - Last-applied status and capped warnings log stored in `bws_title_slug_rule_status` option.
- **`BWS_Title_Slug_Handler`** — first handler properly built on `BWS_Unified_Handler_Base`. Legacy `BWS_Handler_Base` handlers migrate during the 0.x cycle.

#### Conversion
- **ACF Conversion Tooling** — new `includes/conversion/` module (ConversionManager, DataProcessor, FieldMapper, PreviewSystem, ConversionCLI) plus dedicated `conversion-admin.css` / `conversion-admin.js`.
  - AJAX endpoints: `get_fields`, `get_taxonomies`, `get_taxonomy_terms`, `get_options`, `estimate_size`, `process_chunk`, `process`, `preview`.
- **Conversion Infrastructure (`includes/lib/`)** — BatchProcessor, FieldConverter, ValueMapper, TermMigrator with interfaces. Slated for absorption into the `Conversion\` namespace.

#### Admin UI rewrite (Phase 2c — Wireframe swap)
- **WP Wireframe library** (`tdrayson/wp-wireframe ~1.0.5`) via Composer; vendor folder committed.
- **`BWS_Wireframe_Bootstrap`** boots Wireframe under top-level `meta-conductor` menu slug, option key `bws_meta_conductor_settings`, REST namespace `bws-meta-conductor/v1`.
- **Per-tab config builders** under `includes/admin/config/`: hierarchical implemented; remaining 6 rule types in progress.
- **Data Conversion** registered as subpage under Meta Conductor menu (not a settings tab).
- **`BWS_Diagnostics`** — permanent dev/user-level diagnostics subpage. Storage section dumps option contents under `WP_DEBUG`; filter `bws_meta_conductor_show_diagnostics` exposes future user sections.
- **Generic rule AJAX helpers** — `ajax_toggle_rule_enabled` and `ajax_delete_rule` on the main manager class, both built on the storage abstraction.

#### Naming surface (Phase 2b — in progress)
- Public identity drops `BWS`: plugin folder, main file, text domain, admin page slug all become `meta-conductor`. Main file renamed `bws-taxonomy-manager.php` → `meta-conductor.php`; header `Plugin Name`/`Text Domain` updated. (Internal `__()` text-domain string sweep and PSR-4 namespace deferred to the full Phase 2a/2b pass.)
- Collision-safe layers keep `BWS\`/`bws_` prefix: PHP namespace, option keys, nonce action prefix, JS localized object, hook prefix.

#### Release infrastructure
- **Plugin Update Checker (YahnisElsts 5.7)** vendored at `libs/plugin-update-checker/`, booted in the main file against public GitHub releases in release-assets mode. Self-hosted updates pull the `meta-conductor.zip` asset attached to each release; PUC slug `meta-conductor` matches the installed folder.
- **GitHub Actions release workflow** (`.github/workflows/release.yml`): on a `v*` tag, verifies the plugin header `Version:` matches the tag, builds a distribution ZIP via `git archive` (root dir `meta-conductor/`, dev files dropped via `.gitattributes export-ignore`), and publishes a GitHub Release with the ZIP attached.
- `.gitattributes` `export-ignore` rules exclude dev-only paths (`.github`, `docs`, `debug`, `ROADMAP.md`, `CONTEXT.md`, `composer.*`) from distribution archives; `vendor/` and `libs/` ship (runtime-required).

### Changed
- Intermediate branding rename from "BWS Taxonomy Manager" to "BWS Meta Manager" to "Meta Conductor". Backward-compatible `BWS_TAX_MANAGER_*` constant aliases for any third-party code.
- Settings UI labels and descriptions reworked from user feedback.
- Date Window rule fields regrouped into Source → When → Effect order: taxonomy/term filters now sit directly under Post type instead of below the date boundaries, keeping all source-filter options together. Subfield reorder only; storage keys and saved rules unchanged.
- Expansion behavior simplified to three clear options.
- Admin CSS overhaul for rule list, header chrome, preview modal, and reorder buttons. (Legacy CSS deleted as Wireframe UI completes.)
- Strategic roadmap consolidated into [ROADMAP.md](ROADMAP.md).
- `.gitignore` ignores `CLAUDE.md`, `*.code-workspace`, and `/.claude` (the previously tracked `.claude/settings.local.json` remains tracked).
- **WP Wireframe upgraded 1.0.5 → 1.0.6** (constraint `~1.0.6`). Picks up three fixes for bugs reported during the Phase 2c swap: single-page `App::boot()` now honors `menu_slug` (#5), the admin-screen body class anchors on the `_page_{menu_slug}` suffix instead of a substring (#6), and the React root is wrapped in `SlotFillProvider` (#4, silences the console warning + fixes popover positioning). Also unlocks repeater-subfield `conditions` (#13) and the `action` field type for future use.

### Fixed
- Nonce mismatch in conversion AJAX (`verify_ajax_request()` now aligns with the nonce action the JS actually sends).
- Option-key bug in `BWS_Unified_Handler_Base::log_results()` that prevented the logging setting from ever being read. Final fix updates the lookup to `bws_meta_conductor_settings` after the option-key rename.
- Dead pre-1.1.0 upgrade stub (`bws_taxonomy_manager_upgrade()`) still read/wrote the legacy `bws_taxonomy_manager_settings` key. Replaced with a placeholder `bws_meta_conductor_version` tracker; no upgrade branches yet since no version has shipped to a deployment.
- Hierarchical handler `apply_rule()` re-added taxonomy_exists + hierarchical guard so invalid rules (deleted or non-hierarchical taxonomy) short-circuit cleanly instead of silently no-oping deep in the expansion logic.
- Wireframe boot gated to admin + REST contexts. Front-end requests no longer trigger `BWS_Config_Helpers::all_term_options()`, which does a full `get_terms()` scan across every public taxonomy. REST detection uses the URL prefix (`rest_get_url_prefix()`) because the `REST_REQUEST` constant isn't defined until `parse_request`, well after our `init`-priority-10 boot.
- Subpage `#wpcontent` padding workaround **removed** — the underlying Wireframe body-class substring bug (#6) is fixed in 1.0.6, so `BWS_Wireframe_Bootstrap::subpage_padding_fix()` and its `admin_enqueue_scripts` hook are gone. (Was: inline style restoring the standard 20px on non-Wireframe subpages mis-tagged `wireframe-admin`.)
- Activation admin notice + `plugin_action_links` pointed to the legacy `options-general.php?page=bws-taxonomy-manager` URL and used the old plugin name. Now reads "Meta Conductor" and links to `admin.php?page=meta-conductor`. Stale `bws-taxonomy-manager` text-domain calls in this file replaced with `bws-meta-manager`. Speculative docs/support links removed; GitHub link points to the real repo.
- Term dropdown loading for time-based rules (pre-load on rule add, proper Select2 refresh, nonce passing).
- Title/Slug preview/process/save errors — resolved by Wireframe REST + repeater pipeline replacing the legacy template-clone save path.
- Date escalation produced no ladder when slug was derived from title pattern (no explicit slug pattern) — now falls back to title pattern for date precision detection.
- Date escalation appended parts to end of slug instead of inserting adjacent to existing date tokens — rewrote to anchor-and-splice approach.
- Title/slug handler routed through generic `BWS_Rule_Engine` via base-class `process_post()`, causing `Undefined array key "action"` warnings — handler now overrides `process_post()` as no-op since it uses its own hook-based processing.
- **Hierarchical handler** rewritten to work directly with flat Wireframe fields instead of routing through the unified engine. Previous version silently failed because `validate_rule_internal()` required `action['type']` which Wireframe-stored rules never have.
- **Hierarchical handler** "both" direction flooded the entire tree — ancestors were added, then their children were expanded back down. Fixed by tracking auto-added terms in post meta (`_bws_auto_terms`) and expanding only from user-selected terms. Promotion logic handles terms that were auto-added but intentionally kept by the user.
- **Hierarchical handler** re-expansion on unrelated term changes (e.g., related handler removing a target) — per-request `$processed` guard plus auto-term tracking prevent cascading re-expansion from previously auto-added terms.
- **Related handler** removed target term on every save where the trigger term was absent, even if the trigger was never involved — `process_related_terms()` (called from ACF save path) ran removal without checking whether the trigger was actually removed vs just never present. Removal now only happens in `apply_related_terms()` which has the old/new term-taxonomy-ID diff.
- **`should_process_post()` checkbox normalization** — Wireframe checkboxes store `{slug: bool}` associative arrays; `in_array()` was checking values (booleans) instead of keys (slugs). Affects all handlers using checkbox post_types fields.

### Removed
- `ARCHITECTURE_DECISION_CPT_VS_OPTIONS.md` — superseded by the per-rule-type storage decision framework in the strategic roadmap.
- `TESTING_PLAN_V2.md` — superseded by per-feature plans under `.claude/plans/`.
- Relocated `test-conversion-integration.php` into `debug/` and out of the plugin runtime path.

## Pre-0.2.0 (legacy handlers, before the unified-framework rewrite)

History before the unified-framework rewrite is not catalogued in this changelog. This is the original BWS Taxonomy Manager generation (tagged `@since 0.1.0` in source). See `git log` prior to commit `08bce63` ("Phase 1: Unified Framework Foundation").
