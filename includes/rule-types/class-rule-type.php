<?php
/**
 * Rule-type descriptor — the static facts of one rule type, stated once.
 *
 * @since 0.10.0
 */

namespace BWS\MetaConductor\RuleTypes;

use BWS\MetaConductor\Relationships\Relationship;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * One subclass per rule type, listed in `Registry`.
 *
 * A descriptor is NOT the handler. A handler is a runtime object whose
 * constructor registers capture hooks; a descriptor holds only facts that
 * admin and runtime both read, and names its handler class. Constructing one
 * does nothing.
 *
 * Subclasses are named after the STORAGE key (`TermsFromDateWindowRules` for
 * `terms_from_date_window`), not after the domain concept. The name is a mirror of
 * the key and must not be renamed on its own; renaming a rule type for
 * authors edits `label()` only. A label
 * is the type's name and nothing else (CONTEXT.md → Rule type).
 */
abstract class RuleType {

    /**
     * The storage key: the `type` value on every stored row of this type.
     *
     * @return string
     */
    abstract public function type(): string;

    /**
     * The persisted rule LIST the type is authored and stored in:
     * `OptionRuleStorage::KIND_TERM` (the Auto-Set & Restrict list) or
     * `KIND_FORMAT` (the Format & Transform list). Everything that handles the
     * list as a list — storage, the repeater configs, the collision scan, the
     * Apply picker — keys on this.
     *
     * @return string
     */
    abstract public function kind(): string;

    /**
     * The PASS that executes rows of this type: `KIND_TERM` (`TermDispatcher`)
     * or `KIND_FORMAT` (`FormatDispatcher`). Everything that runs rows keys on
     * this, never on `kind()`.
     *
     * The two coincide for every type but one. `field_from_related_post` is
     * authored in the Auto-Set list (it mirrors a value in) but writes through
     * the format pass's `$data` seam, so it is a `KIND_TERM` list row with a
     * `KIND_FORMAT` pass. Order is authored among the rows of one pass; across
     * the two passes it is fixed: terms, then fields and titles.
     *
     * @return string
     */
    public function pass(): string {
        return $this->kind();
    }

    /**
     * Author-facing label, as the `type` select shows it.
     *
     * @return string
     */
    abstract public function label(): string;

    /**
     * FQN of the handler that applies rows of this type.
     *
     * @return class-string<\BWS\MetaConductor\Handlers\UnifiedHandlerBase>
     */
    abstract public function handler_class(): string;

    /**
     * The collapsed row title for one row of this type.
     *
     * UNESCAPED, and without the position number or disabled marker —
     * `WireframeBootstrap::snapshot_row_titles()` adds both and escapes once.
     * The row arrives through `OptionRuleStorage::project_kind_rules()`, so
     * term ids and the ACF field value are already decoded. Shared label
     * helpers live on `Labels`.
     *
     * @param array $row Projected row.
     * @return string Unescaped.
     */
    abstract public function row_title(array $row): string;

    /**
     * Whether the kind-list repeater declares this type's subfields yet.
     *
     * A type may be declared (and therefore read) a change before its config
     * exists, but must not be offered or persisted until it does:
     * `RepeaterField::sanitize` drops undeclared subfields, so a row rendered
     * without them is gutted on the next save (architecture.md → Effect-kind rule lists).
     *
     * @return bool
     */
    public function has_subfields(): bool {
        return true;
    }

    /**
     * Whether the type can run on this site at all. False ⇒ the `type` select
     * does not offer it and its handler skips any row already stored (a type
     * that writes through a plugin that is not active). Distinct from
     * `has_subfields()`: the subfields stay declared either way, so a stored
     * row is not gutted by the next save.
     *
     * @return bool
     */
    public function available(): bool {
        return true;
    }

    /**
     * True when the type's own subfields head its scope fields, so the shared
     * "Limits" heading is not shown on its rows.
     */
    public function heads_own_limits(): bool {
        return false;
    }

    /**
     * Which of its kind's SHARED subfields a row of this type shows.
     *
     * The kind config builds every gated shared subfield's `conditions` from
     * these declarations. List every shared field the handler reads: a reader
     * missing here has that value hidden and DROPPED on the next save
     * (architecture.md → The ordered rule repeaters). A shared `html` note is listed by the types it
     * annotates. Subfields every type reads (`type`, `enabled`, `post_status`,
     * `row_title`, the format frame) are ungated and never listed.
     *
     * H11/H12's hand-written `$expected_visible` is the independent check on
     * this list; never derive it from here.
     *
     * @return string[] Shared subfield ids.
     */
    public function reads_shared_fields(): array {
        return [];
    }

    /**
     * An extra value condition on a SHARED subfield this type reads, beside the
     * `type` gate: `[field => value, …]`, every pair must hold (`equals`).
     *
     * `[]` ⇒ the field shows on every row of this type. A type with several
     * relationships uses it to hide a note that describes only one of them.
     * Must not name a field the type does not list in `reads_shared_fields()`.
     * Never gate a field that carries a VALUE the other branch also reads: the
     * hidden value is dropped on save.
     *
     * @param string $field Shared subfield id.
     * @return array<string,string>
     */
    public function shared_field_when(string $field): array {
        return [];
    }

    /**
     * This type's own subfields, in render order.
     *
     * Returned UNGATED: the kind config stamps a `type in [this type]` gate on
     * every one, overwriting any `conditions` set here. A subfield may carry a
     * `when` (`[field => value, …]`, as `shared_field_when()`), which the config
     * strips and turns into a second gate beside the type; a value-carrying
     * subfield that is `when`-gated drops on save whenever the condition fails,
     * which is the point. A subfield may also carry a `group` that says where
     * it sits in the row, never whether it shows: `body` (the default, in
     * declaration order), `result` (below the shared target term it qualifies),
     * or `limit` (with the scope limits, below them). The config strips it;
     * see `ConfigHelpers::type_subfield_groups()`. Ids must be unique
     * across the whole kind repeater (H11/H12), so a field two types read is
     * a shared one, declared by the config and listed in
     * `reads_shared_fields()`, not here.
     *
     * @return array[] Wireframe subfield definitions.
     */
    public function subfields(): array {
        return [];
    }

    /**
     * This type's branch of the stored-shape projection.
     *
     * Runs AFTER `OptionRuleStorage::normalize_rule_shape()` has applied the
     * cross-type coercions (checkbox gates, term ids), so a row arrives with
     * its shared fields already canonical. Read-only, like the projection:
     * nothing writes the result back.
     *
     * @param array $row Stored row, shared fields already projected.
     * @return array
     */
    public function normalize(array $row): array {
        return $row;
    }

    /**
     * The effect target a row writes, as a comparable key.
     *
     * Two rows contend when their keys are EQUAL (`CollisionDetector`), so the
     * scheme prefix is part of the contract: `taxonomy|<slug>` for a whole
     * taxonomy, `term|<id>` for one term, `fields|<name>` for post fields.
     * Null ⇒ nothing resolvable yet — a half-authored row — and the row takes
     * no part in the scan.
     *
     * Abstract on purpose: a type that inherited one would be compared under a
     * scheme nobody chose for it.
     *
     * @param array $rule Projected row.
     * @return string|null
     */
    abstract public function target_key(array $rule): ?string;

    /**
     * Every effect target a row writes — `target_key()` for a row with one, more
     * for a row that writes a SET (a group copy: one field per member).
     *
     * This, not `target_key()`, is what the collision scan and the Apply report
     * read, so a type with a set overrides it and keeps `target_key()` null.
     *
     * @param array $rule Projected row.
     * @return string[] Empty ⇒ nothing resolvable yet.
     */
    public function target_keys(array $rule): array {
        $key = $this->target_key($rule);

        return $key === null ? [] : [$key];
    }

    /**
     * The post types a row WRITES — not the ones it looks at.
     *
     * Empty ⇒ every post type, which keeps both readers permissive in the
     * right direction: the collision check over-reports, the Apply page's
     * reach over-selects (a post the rule's own gate then skips costs a no-op
     * pass). The default reads `post_types`; `any` is `should_process_post()`'s
     * "don't gate" sentinel, so it reads as every post type too.
     *
     * @param array $rule Projected row.
     * @return string[] Post-type slugs; [] = every post type.
     */
    public function written_post_types(array $rule): array {
        $slugs = $rule['post_types'] ?? [];

        if ($slugs === [] || ($slugs[0] ?? '') === 'any') {
            return [];
        }

        return $slugs;
    }

    /**
     * The graph this row pulls from, when it copies from a related post.
     *
     * The format dispatcher asks a format-kind row for its `dependents_of()`,
     * so an edit to a source reaches the posts that read it (FW-5 05); it
     * never asks a term-kind type. Null for a row with no relationship, or one
     * this build cannot walk.
     *
     * @param array $rule Projected row.
     * @return Relationship|null
     */
    public function relationship(array $rule): ?Relationship {
        return null;
    }

    /**
     * Whether the FIRST rule of this type that applies to an entity ends the
     * type's turn in a format pass — the rest are skipped.
     *
     * True only for a rule set that is a lookup table keyed by post type
     * (`title_slug_from_pattern`, #59). False ⇒ every applicable rule runs in authored
     * order and a later write supersedes an earlier one. Meaningful for the
     * format kind only; the term dispatcher never asks.
     *
     * @return bool
     */
    public function first_match_wins(): bool {
        return false;
    }

    /**
     * The row keys that hold a token pattern.
     *
     * Format kind only. The dispatcher scans these for `{parent:...}` tokens to
     * decide whether a type's rows fan out to children, so a new pattern field
     * is declared here and nowhere else.
     *
     * @return string[]
     */
    public function pattern_keys(): array {
        return [];
    }

    /**
     * Whether `post_status` gates a SOURCE post rather than the post written.
     *
     * When true, the rule's status gate must not narrow the posts a run
     * writes (`RuleChoice::reach_statuses()`). Takes the row because a type
     * with several relationships answers per row.
     *
     * @param array $rule Projected row.
     * @return bool
     */
    public function status_gates_source(array $rule): bool {
        return false;
    }

    /**
     * The hooks this type's handler may register — its pre-write CAPTURES.
     *
     * Every other hook belongs to the dispatchers; a handler that registers
     * one not listed here runs its rules outside a pass (H13). A capture only
     * snapshots state the write is about to destroy into a request-scoped
     * record, which the handler's applier consumes during a pass — so the
     * dispatcher stays the sole caller of `apply_to_post`. Listing a hook here
     * does not register it; the handler's constructor does.
     *
     * @return string[] Hook names.
     */
    public function capture_hooks(): array {
        return [];
    }

    /**
     * The READ-TIME hooks this type's handler serves — filters that shape what
     * a visitor sees (a permalink, a request), as opposed to the writes the
     * dispatchers own.
     *
     * Shape: `hook => [handler method, priority = 10, accepted args = 1]`.
     * `TaxonomyManager::init_handlers()` registers them next to the
     * dispatchers; the handler registers nothing itself, so "handlers register
     * nothing" stays a property H13 can read off the source. A callback may
     * read and may redirect; it must not write (H13). Not `capture_hooks()`:
     * that list is for pre-write snapshots a pass consumes, and folding these
     * into it would blur "a capture applies nothing".
     *
     * @return array<string, array{0: string, 1?: int, 2?: int}>
     */
    public function runtime_hooks(): array {
        return [];
    }

    /**
     * Whether this type's captures name entities the queue must be TOLD about.
     *
     * True ⇒ the handler overrides `drain_captures()` and
     * `TermDispatcher::enqueue_captures()` asks it at drain start. Not implied
     * by `capture_hooks()`: a capture consumed by an applier the queue runs
     * anyway needs no hand-over, while one naming an entity nothing points at
     * any more (a severed dependent) is recorded and then silently never acted
     * on without it (#63). H13 holds the flag and the override in step.
     *
     * @return bool
     */
    public function drains_captures(): bool {
        return false;
    }

    /**
     * `target_key()` for a type whose target is the whole `taxonomy`.
     *
     * @param array $rule Projected row.
     * @return string|null
     */
    protected static function taxonomy_target(array $rule): ?string {
        $taxonomy = trim((string) ($rule['taxonomy'] ?? ''));

        return $taxonomy === '' ? null : 'taxonomy|' . $taxonomy;
    }

    /**
     * `target_key()` for a term-pairing type: ONE term, `target_term_id`.
     *
     * Keyed on the term, not its taxonomy: two date-window rules in one
     * taxonomy with different targets need not contend, and taxonomy-level
     * keying would warn on every such pair.
     *
     * @param array $rule Projected row.
     * @return string|null
     */
    protected static function term_target(array $rule): ?string {
        $term_id = $rule['target_term_id'] ?? 0;

        return $term_id <= 0 ? null : 'term|' . $term_id;
    }
}
