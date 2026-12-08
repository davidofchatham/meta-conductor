<?php
/**
 * mc-rules blueprint — manifest (data contract).
 *
 * Pure data. Consumers pin `version`. Composes on GBDTE core-structures
 * (`composes_on`) — never redefine its keys. Requirements provenance:
 * tools/fixtures/handler-fixture-matrix.md (row refs in comments).
 *
 * Value tokens resolved at seed time:
 *   {TODAY±N}  → date('Y-m-d') offset N days (time_based date windows)
 */

return array(
	'blueprint'   => 'mc-rules',
	'version'     => 22, // 22: item-alpha carries a seeded topic (ACF, both stores) and a pinned post_date with a single-digit month and day, so sweep-59-behaviour no longer depends on what an earlier sweep left. 21: three item-piecal-* subjects carrying Pie Calendar's event meta as raw post meta, in the shapes its two save paths store (FW-3 07); the plugin itself is not needed. 20: date-window rows name their term through a `during` action (FW-3 03). 19: `uses` — the core-structures structures this blueprint reads (FW-27); no seeded data changes. 18: the seeded field_from_related_post row carries no `name` (the Rule name control is gone; its title is assembled). 17: a DISABLED field_from_related_post row (inert in every other sweep; it shows the type in the Auto-Set tab and gives the round-trip sweeps a persisted row). 16: mc_peer_sections, a same-type ACF-bidirectional field on mc_section (FW-5 09); no seeded data changes. 15: group_mc_copy_group (mc_section) for FW-5 group mode; no seeded data changes. 14: group_mc_copy_fields (mc_section) for the FW-5 copy rule; no seeded data changes. 13: the ACF-reference rows are terms_from_related_post with relationship=acf and a claim in place of keep_in_sync (FW-61 04). 12: propagation baseline is now terms_from_related_post with relationship=parent (FW-61 03). 11: Term count limit baseline (disabled, non-default max_terms/per_level so a round-trip drop shows). 10: title_slug fixture rule uses the slug_escalation ladder (FW-51 02). 9: hierarchical mc_flat type + two parent/child pairs for the flat-URL sweep (FW-51). 8: roster-style repeater mc_cf_roster in group_mc_computed_fields (FW-4 06 row targets). 7: Computed field rule (FW-4) — group_mc_computed_fields (text sources, text + wysiwyg targets), the item-computed subject, and a field_from_pattern baseline. 6: ACF field-identity decoy (#25) — group_mc_decoy_fields declares a SECOND `mc_related_items` relationship field on mc_section, pointing at a different target post type, so bare-name resolution is provably wrong and key resolution provably right. 5: related_post_terms reverse-field coverage — explicit reverse (mc_parent_section, tier 1) on the existing rule + a native-bidi pair (mc_bidi_items/mc_bidi_sections on section-bidi/item-bidi, mc_flag, tier 2) for the #43 dependent-end sever. 4: section-child independent term moved native→ACF field (both channels agree; propagation ACF-merge no longer clobbers it). 3: item-solo-a/b clobber-free subjects. 2: composes_on two-key shape. 1: initial.
	// Family-standard shape — matches layout-states and view-structures.
	// bin/seed-all.sh --only builds its dependency graph from this.
	'composes_on' => array(
		'blueprint'   => 'core-structures',
		'min_version' => 4,
	),

	'defines' => array(
		'post_types' => array( 'mc_item', 'mc_section', 'mc_flat' ),
		'taxonomies' => array( 'mc_topic', 'mc_flag' ),
		'acf_groups' => array( 'group_mc_fields', 'group_mc_section_fields', 'group_mc_decoy_fields', 'group_mc_computed_fields', 'group_mc_copy_fields', 'group_mc_copy_group' ),
	),

	// Structures READ from another owner, mirroring `defines` (key => owner).
	// Only what this blueprint reads and does not define:
	//   staff      — schema.php registers mc_topic on it; verify.php section B reads the
	//                core staff posts as negative controls.
	//   department — verify.php B1/B2 read its term assignments on those posts.
	// core-structures' other taxonomies (kb_topic, access_tier), ACF groups, registered
	// meta and users are never read here, so they are not listed.
	'uses' => array(
		'post_types' => array( 'staff' => 'core-structures' ),
		'taxonomies' => array( 'department' => 'core-structures' ),
	),

	// ── mc_topic tree (hierarchical, 4 levels) + mc_flag (flat) ──────────
	// 'parent' = fixture slug of parent term; roots omit it.
	'terms' => array(
		'topic-region'   => array( 'taxonomy' => 'mc_topic', 'name' => 'Region', 'slug' => 'region' ),
		'topic-east'     => array( 'taxonomy' => 'mc_topic', 'name' => 'East', 'slug' => 'east', 'parent' => 'topic-region' ),
		'topic-coastal'  => array( 'taxonomy' => 'mc_topic', 'name' => 'Coastal', 'slug' => 'coastal', 'parent' => 'topic-east' ),
		'topic-harbor'   => array( 'taxonomy' => 'mc_topic', 'name' => 'Harbor', 'slug' => 'harbor', 'parent' => 'topic-coastal' ),
		'topic-inland'   => array( 'taxonomy' => 'mc_topic', 'name' => 'Inland', 'slug' => 'inland', 'parent' => 'topic-east' ),
		'topic-west'     => array( 'taxonomy' => 'mc_topic', 'name' => 'West', 'slug' => 'west', 'parent' => 'topic-region' ),
		'topic-status'   => array( 'taxonomy' => 'mc_topic', 'name' => 'Status', 'slug' => 'status' ),
		'topic-featured' => array( 'taxonomy' => 'mc_topic', 'name' => 'Featured', 'slug' => 'featured', 'parent' => 'topic-status' ),
		'topic-archived' => array( 'taxonomy' => 'mc_topic', 'name' => 'Archived', 'slug' => 'archived', 'parent' => 'topic-status' ),
		'flag-priority'  => array( 'taxonomy' => 'mc_flag', 'name' => 'Priority', 'slug' => 'priority' ),
	),

	// ── Posts ────────────────────────────────────────────────────────────
	// mc_item  — flat CPT: hierarchical/level-restriction/related/time-based/
	//            title-slug scenario subjects.
	// mc_section — hierarchical CPT: propagation chains + relationship holder.
	// 'parent' = fixture slug (post_parent), resolved at seed.
	'posts' => array(
		// Clean-slate scenario subjects (sweeps assign terms; alpha's one seeded
		// topic is in post_fields).
		// alpha/beta are referenced by section-holder's relationship field, so a
		// live related_post_terms rule PUSHES the holder's terms onto them on any
		// term edit (keep_in_sync source). Use them for related_post_terms and
		// interaction sweeps, NOT for isolated single-handler sweeps.
		'item-alpha' => array( 'post_type' => 'mc_item', 'post_name' => 'mc-item-alpha', 'post_title' => 'MC Item Alpha', 'post_date' => '2026-03-04 09:00:00' ),
		'item-beta'  => array( 'post_type' => 'mc_item', 'post_name' => 'mc-item-beta', 'post_title' => 'MC Item Beta' ),

		// Push-free subjects: referenced by NO holder, carry NO seeded terms — so
		// the related_post_terms *push* (holder → referenced item) can't reach
		// them. This removes the one non-obvious, reference-based clobber.
		//
		// It does NOT fully isolate a single handler: terms_from_trigger_term,
		// level_restriction and time_based all also scope mc_item + mc_topic, so
		// they still fire on any mc_topic edit here. Verified: assigning Harbor to
		// solo-a with all rules live yields [Region,Coastal,Harbor,Featured] — the
		// hierarchical expansion, PLUS related adds Featured (Coastal⇒Featured),
		// then deepest_only prunes everything but Harbor (the deepest term). All
		// three handlers correctly composing.
		//
		// So: use solo-a/b to dodge the confusing holder push; still empty the
		// OTHER mc_item rule arrays when you need a pure single-handler read.
		// (Per-request handler dedup applies regardless — one user-edit per eval.)
		'item-solo-a' => array( 'post_type' => 'mc_item', 'post_name' => 'mc-item-solo-a', 'post_title' => 'MC Item Solo A' ),
		'item-solo-b' => array( 'post_type' => 'mc_item', 'post_name' => 'mc-item-solo-b', 'post_title' => 'MC Item Solo B' ),

		// time_based filter subjects: gamma matches filter (holds Coastal),
		// delta does not.
		'item-gamma' => array( 'post_type' => 'mc_item', 'post_name' => 'mc-item-gamma', 'post_title' => 'MC Item Gamma' ),
		'item-delta' => array( 'post_type' => 'mc_item', 'post_name' => 'mc-item-delta', 'post_title' => 'MC Item Delta' ),

		// title_slug collision pair (same tokens → escalation ladder).
		'item-slug-a' => array( 'post_type' => 'mc_item', 'post_name' => 'mc-slug-probe-a', 'post_title' => 'Slug Probe' ),
		'item-slug-b' => array( 'post_type' => 'mc_item', 'post_name' => 'mc-slug-probe-b', 'post_title' => 'Slug Probe' ),

		// Computed field rule subject (FW-4): carries the two source values and
		// is the only mc_item with them, so the baseline rule writes here alone.
		'item-computed' => array( 'post_type' => 'mc_item', 'post_name' => 'mc-item-computed', 'post_title' => 'MC Item Computed' ),

		// Temporal rule Pie Calendar preset subjects (FW-3 07): a timed event, an
		// all-day event, and a post whose event flag was switched off. Their meta
		// is below in post_fields; no seeded terms.
		'item-piecal-timed'     => array( 'post_type' => 'mc_item', 'post_name' => 'mc-item-piecal-timed', 'post_title' => 'MC Item PieCal Timed' ),
		'item-piecal-allday'    => array( 'post_type' => 'mc_item', 'post_name' => 'mc-item-piecal-allday', 'post_title' => 'MC Item PieCal All Day' ),
		'item-piecal-unflagged' => array( 'post_type' => 'mc_item', 'post_name' => 'mc-item-piecal-unflagged', 'post_title' => 'MC Item PieCal Unflagged' ),

		// Propagation chain: grand → parent → child (+ draft sibling).
		'section-grand'  => array( 'post_type' => 'mc_section', 'post_name' => 'mc-grand', 'post_title' => 'MC Section Grand' ),
		'section-parent' => array( 'post_type' => 'mc_section', 'post_name' => 'mc-parent', 'post_title' => 'MC Section Parent', 'parent' => 'section-grand' ),
		'section-child'  => array( 'post_type' => 'mc_section', 'post_name' => 'mc-child', 'post_title' => 'MC Section Child', 'parent' => 'section-parent' ),
		'section-draft'  => array( 'post_type' => 'mc_section', 'post_name' => 'mc-draft-child', 'post_title' => 'MC Section Draft Child', 'parent' => 'section-parent', 'post_status' => 'draft' ),

		// related_post_terms: holder (relationship field) + second holder
		// (multi-holder pull-union case).
		'section-holder'  => array( 'post_type' => 'mc_section', 'post_name' => 'mc-holder', 'post_title' => 'MC Holder' ),
		'section-holder2' => array( 'post_type' => 'mc_section', 'post_name' => 'mc-holder-two', 'post_title' => 'MC Holder Two' ),

		// related_post_terms tier-2 (ACF native bidirectional) pair. Deliberately
		// its OWN posts + its OWN taxonomy (mc_flag) so it can't perturb any
		// existing subject: an explicit reverse_acf_field_name short-circuits
		// tier 2, so tier 1 and tier 2 cannot share a rule. Known interaction:
		// terms_from_trigger_term §3's taxonomy trigger (any mc_flag ⇒ Featured) fires on
		// item-bidi once it inherits Priority — expected, and contained here.
		'section-bidi' => array( 'post_type' => 'mc_section', 'post_name' => 'mc-bidi-holder', 'post_title' => 'MC Bidi Holder' ),
		'item-bidi'    => array( 'post_type' => 'mc_item', 'post_name' => 'mc-item-bidi', 'post_title' => 'MC Item Bidi' ),

		// FW-51 flat URLs: two parent/child pairs on a type with no rules of its
		// own. Names are unique across the type on purpose — the same-name twin
		// pair the sweep needs is created and deleted BY the sweep, because a
		// seeded twin would make mc_fixture_find_post() (oldest match) upsert
		// both fixtures onto one post.
		'flat-parent'   => array( 'post_type' => 'mc_flat', 'post_name' => 'mc-flat-parent', 'post_title' => 'MC Flat Parent' ),
		'flat-child'    => array( 'post_type' => 'mc_flat', 'post_name' => 'mc-flat-child', 'post_title' => 'MC Flat Child', 'parent' => 'flat-parent' ),
		'flat-parent-2' => array( 'post_type' => 'mc_flat', 'post_name' => 'mc-flat-other-parent', 'post_title' => 'MC Flat Other Parent' ),
		'flat-child-2'  => array( 'post_type' => 'mc_flat', 'post_name' => 'mc-flat-other-child', 'post_title' => 'MC Flat Other Child', 'parent' => 'flat-parent-2' ),
	),

	// ── Seeded term assignments (fixture slugs) ─────────────────────────
	'post_terms' => array(
		'item-gamma'      => array( 'topic-coastal' ),            // time_based filter match
		'section-holder'  => array( 'topic-coastal', 'topic-east' ), // push source set
		'section-bidi'    => array( 'flag-priority' ),              // tier-2 push source set
		// section-child's independent term is seeded via post_fields (ACF) so BOTH
		// the native store and the save_terms ACF mirror agree — see below.
	),

	// ── ACF field values (update_field at seed) ─────────────────────────
	'post_fields' => array(
		'item-alpha'     => array(
			'mc_event_date'     => '20300315',              // title_slug {meta:} token
			'mc_parent_section' => array( 'section-holder' ), // tier-1 reverse (see below)
			// A term for sweep-59-behaviour's {term:} tokens to resolve.
			'mc_topics'         => array( '{TERM:topic-coastal}' ),
		),
		'item-computed'  => array( 'mc_cf_first' => 'Ada', 'mc_cf_last' => 'Lovelace' ),
		'item-slug-a'    => array( 'mc_event_date' => '20300401' ),
		'item-slug-b'    => array( 'mc_event_date' => '20300401' ), // same date → slug collision
		// Relationship values: fixture slugs resolved to IDs at seed.
		'section-holder' => array( 'mc_related_items' => array( 'item-alpha', 'item-beta' ) ),
		// Explicit REVERSE side of the same link (tier 1). Must mirror
		// section-holder's forward field: once a rule pins
		// reverse_acf_field_name, source resolution reads THIS field instead of
		// scanning, so an unseeded reverse would make every dependent look
		// source-less. Clearing it on one item is the #43 dependent-end sever.
		'item-beta'      => array( 'mc_parent_section' => array( 'section-holder' ) ),
		// Tier-2 native-bidi pair. Only the holder side is seeded — ACF writes
		// item-bidi's mc_bidi_sections itself, which is the point of the case.
		'section-bidi'   => array( 'mc_bidi_items' => array( 'item-bidi' ) ),
		// section-child's independent term (removal-propagation must not strip it).
		// Seeded via the ACF taxonomy field (save_terms=1 syncs native too) so both
		// channels agree — a native-only seed would let propagation's ACF-merge
		// write clobber it. Taxonomy-field values use {TERM:slug} tokens.
		'section-child'  => array( 'mc_topics' => array( '{TERM:topic-west}' ) ),
		// Pie Calendar's event meta, written raw (no ACF field has these names), in
		// the shapes measured on free 1.3.1.2: the classic metabox stores
		// `Y-m-d\TH:i` and '0' for false, the block editor `Y-m-d\TH:i:s` and ''.
		// Switching an event off keeps its dates.
		'item-piecal-timed'     => array(
			'_piecal_is_event'   => '1',
			'_piecal_is_allday'  => '0',
			'_piecal_start_date' => '2030-06-10T19:00',
			'_piecal_end_date'   => '2030-06-10T21:30',
		),
		'item-piecal-allday'    => array(
			'_piecal_is_event'   => '1',
			'_piecal_is_allday'  => '1',
			'_piecal_start_date' => '2020-03-01T00:00:00',
			'_piecal_end_date'   => '2020-03-02T00:00:00',
		),
		'item-piecal-unflagged' => array(
			'_piecal_is_event'   => '',
			'_piecal_is_allday'  => '',
			'_piecal_start_date' => '2020-03-01T19:00:00',
			'_piecal_end_date'   => '2020-03-01T21:00:00',
		),
	),

	// ── Rule baselines (merged into bws_meta_conductor_settings LAST) ───
	// Canonical UI-written shape; positional arrays; `id` never persisted.
	// Term/field refs use fixture slugs ({TERM:slug} resolved to term_id at
	// seed). EVERY rule pins post_types to mc_* (isolation invariant).
	//
	// `checkboxes` fields (post_types, filter_taxonomies) MUST be a flat list
	// of slugs — array('mc_item') — never the {slug:bool} map. Handlers read
	// both (ConfigHelpers::selected_post_type_slugs, should_process_post), but
	// Wireframe's REST validator only accepts the list: given a map it
	// validates the VALUES, so `true` arrives as "1" and the save 400s with
	// `"1" is not a valid option`. The map shape seeded here previously made
	// every fixture tab unsaveable from the settings page.
	'mc_rules' => array(

		// matrix §1 — apply ancestors of hand-picked terms, all levels.
		// `inheritance_behavior` replaced the hierarchy_direction +
		// expansion_behavior pair in 0.8.0 (#16). The handler still reads the
		// legacy pair when the outcome key is absent, but a fixture is a
		// statement about the CURRENT schema, so it seeds the new key.
		'terms_from_term_hierarchy' => array(
			array(
				'enabled'              => true,
				'taxonomy'             => 'mc_topic',
				'post_types'           => array( 'mc_item' ),
				'inheritance_behavior' => 'ancestors',
				'inheritance_depth'    => 'all',
			),
		),

		// matrix §2 — deepest_only, ancestors off.
		'restrict_terms_by_level' => array(
			array(
				'enabled'           => true,
				'taxonomy'          => 'mc_topic',
				'post_types'        => array( 'mc_item' ),
				'restriction_mode'  => 'deepest_only',
				'include_ancestors' => false,
			),
		),

		// Term count limit. DISABLED on purpose: an enabled cap on mc_topic would
		// trim every other sweep's mc_item subjects. The values are non-default
		// (default is 1, per level on) so the settings round-trip sweep can tell a
		// dropped field from a defaulted one; sweep-term-count.php enables its own.
		'restrict_term_count' => array(
			array(
				'enabled'    => false,
				'taxonomy'   => 'mc_topic',
				'post_types' => array( 'mc_item' ),
				'max_terms'  => 2,
				'per_level'  => false,
			),
		),

		// matrix §3 — term trigger (Coastal ⇒ Featured, bidirectional) +
		// taxonomy trigger (any mc_flag ⇒ Featured).
		'terms_from_trigger_term' => array(
			array(
				'enabled'         => true,
				'post_types'      => array( 'mc_item' ),
				'trigger_type'    => 'term',
				'trigger_term_id' => array( '{TERM:topic-coastal}' ),
				'target_term_id'  => array( '{TERM:topic-featured}' ),
				'bidirectional'   => true,
			),
			array(
				'enabled'          => true,
				'post_types'       => array( 'mc_item' ),
				'trigger_type'     => 'taxonomy',
				'trigger_taxonomy' => 'mc_flag',
				'target_term_id'   => array( '{TERM:topic-featured}' ),
				'bidirectional'    => false,
			),
		),

		// One merged type, both relationships (FW-61): the parent row first (it
		// was the earlier type in the registry), then the two ACF rows.
		'terms_from_related_post' => array(
			// matrix §5 — merge propagation on mc_section chains.
			// post_types MUST be pinned (empty ⇒ all hierarchical incl. page).
			array(
				'enabled'           => true,
				'relationship'      => 'parent',
				'taxonomy'          => 'mc_topic',
				'post_types'        => array( 'mc_section' ),
				'conflict_handling' => 'merge',
			),

			// matrix §4 — push+Owning via relationship field, in BOTH reverse-
			// resolution styles. Two rules, deliberately on different taxonomies and
			// different post pairs, because an explicit reverse_acf_field_name
			// short-circuits the native-bidi tier — one rule can only prove one tier.
			// (Pull/post_object variant deferred to a sweep-time rule edit —
			// one field family per baseline keeps seeded state predictable.)
			// Tier 1 — explicit reverse field. Deterministic; proves the
			// dependent-end sever branch itself (#43).
			array(
				'enabled'                => true,
				'relationship'           => 'acf',
				'acf_field_name'         => 'mc_section:mc_related_items:field_mc_related_items',
				'reverse_acf_field_name' => 'mc_item:mc_parent_section:field_mc_parent_section',
				'holder_role'            => 'source',
				'taxonomy'               => 'mc_topic',
				'conflict_handling'      => 'replace',
			),
			// Tier 2 — ACF native bidirectional, no explicit reverse. The shape
			// that failed in production.
			array(
				'enabled'           => true,
				'relationship'      => 'acf',
				'acf_field_name'    => 'mc_section:mc_bidi_items:field_mc_bidi_items',
				'holder_role'       => 'source',
				'taxonomy'          => 'mc_flag',
				'conflict_handling' => 'replace',
			),
		),

		// matrix §6 — in-range / expired / future windows around seed day.
		//
		// [1] and [2] SHARE A TARGET TERM ON PURPOSE (topic-archived). They are a
		// deliberate collision pair: an out-of-range rule strips the target term
		// whoever applied it, so the two cancel — on save (§6g) and on the daily
		// cron (§6f). Tracked as #69, warned at authoring time by #65 once that
		// lands, and this is the ready-made fixture for its detector. Do NOT give
		// [2] a different target to make §6 read cleanly — the duplication IS the
		// case, and verify.php A7 already works around it deliberately.
		'terms_from_date_window' => array(
			array(
				'enabled'           => true,
				'post_types'        => array( 'mc_item' ),
				'start_date'        => '{TODAY-1}',
				'end_date'          => '{TODAY+7}',
				'actions' => array( array( 'slot' => 'during', 'term' => array( '{TERM:topic-featured}' ) ) ),
				'filter_taxonomies' => array( 'mc_topic' ),
			),
			array(
				'enabled'        => true,
				'post_types'     => array( 'mc_item' ),
				'start_date'     => '{TODAY-30}',
				'end_date'       => '{TODAY-2}',
				'actions' => array( array( 'slot' => 'during', 'term' => array( '{TERM:topic-archived}' ) ) ),
			),
			array(
				'enabled'        => true,
				'post_types'     => array( 'mc_item' ),
				'start_date'     => '{TODAY+10}',
				'end_date'       => '{TODAY+20}',
				'actions' => array( array( 'slot' => 'during', 'term' => array( '{TERM:topic-archived}' ) ) ),
			),
		),

		// matrix §7 — one rule per post type (first-match-wins).
		'title_slug_from_pattern' => array(
			array(
				'enabled'         => true,
				'name'            => 'MC item slug',
				'post_type'       => 'mc_item',
				'slug_pattern'    => '{default_slug}-{date_year:mc_event_date}',
				'slug_mode'       => 'replace',
				'slug_escalation' => '{date_year:mc_event_date}',
			),
		),

		// FW-4 — Computed field. Stored by ACF field KEY; the sweep authors the
		// html and multi-rule cases itself.
		'field_from_pattern' => array(
			array(
				'enabled'      => true,
				'name'         => 'MC computed display',
				'post_types'   => array( 'mc_item' ),
				'target_field' => 'field_mc_cf_display',
				'pattern'      => '{meta:mc_cf_first} {meta:mc_cf_last}',
				'output'       => 'text',
			),
		),

		// FW-5 — Set a field from a related post. DISABLED on purpose: an enabled
		// copy would fire in every other sweep and write mc_section posts. It is
		// stored in the Auto-Set list (the type's `kind()`) and would run in the
		// format pass, so a sweep that wants it live authors its own row.
		'field_from_related_post' => array(
			array(
				'enabled'           => false,
				'post_types'        => array( 'mc_section' ),
				'relationship'      => 'parent',
				'source_field'      => 'field_mc_cp_text',
				'copy_target'       => '',
				'conflict_handling' => 'merge',
				'post_status'       => array(),
			),
		),
	),
);
