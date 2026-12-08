<?php
/**
 * Term dispatcher — the sole entry point to term-rule execution.
 *
 * @since 0.8.0
 */

namespace BWS\MetaConductor\Core;

use BWS\MetaConductor\Handlers\UnifiedHandlerBase;
use BWS\MetaConductor\RuleTypes\Registry;
use BWS\MetaConductor\Storage\OptionRuleStorage;
use BWS\MetaConductor\Storage\StorageFactory;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Owns the trigger union for the `term_rules` effect kind, coalesces triggers
 * into a dirty-entity queue, and drains that queue as full ordered passes.
 *
 * WHY THIS EXISTS (architecture.md invariant 17, #60). Handlers used to own their own
 * hooks, so execution order was whatever order `TaxonomyManager` happened to
 * construct them in, refracted through each handler's hook priorities. That is
 * not an order an author can express, and two of the four Phase-4 gates exist
 * because the resulting sequence was load-bearing and invisible. The dispatcher
 * takes the hooks; handlers become pure appliers on the `apply_to_post(int,
 * array): bool` seam that #31 already carved out for bulk apply. This inverts
 * handler-authoring invariant (a).
 *
 * THREE LAYERS, IN THIS ORDER. They are separate mechanisms and conflating any
 * two of them reintroduces a defect the design is built to avoid:
 *
 *   1. TRIGGERS mark an entity dirty. They never execute anything. A single
 *      editor save fires `save_post`, `acf/save_post` and one
 *      `set_object_terms` per taxonomy touched — six-ish entry points for one
 *      user action. Executing per trigger means six passes, five of them
 *      reading half-written state.
 *   2. The QUEUE coalesces. One save leaves one dirty entity, and the drain
 *      runs one pass for it. A write to a DIFFERENT entity during a pass (a
 *      child post, a related post) enqueues that entity, drained in the same
 *      flush — which is how cross-entity effects still happen without nesting.
 *      ACF field writes reach it as one more trigger (`acf/update_value`); the
 *      separate ACF write queue that used to feed it was folded in (FW-42).
 *   3. The LOCK is pass-scoped and keyed (entity, effect kind). It suppresses
 *      cascade: a rule's own write must not re-enter the pass it is inside.
 *
 * The queue sits ABOVE the lock. The lock decides whether a trigger for THIS
 * entity is a new signal or the pass's own echo; the queue decides when the
 * work happens.
 *
 * WHY A FULL PASS, NOT THE RULES WHOSE TRIGGER FIRED. Order is the composition
 * mechanism (CONTEXT.md → Order), and a rule that consumes an earlier rule's
 * write has no trigger of its own for that write — the earlier rule's
 * `wp_set_object_terms` is exactly what the lock suppresses. Filtering the pass
 * by trigger would therefore skip the consumer in precisely the case authored
 * order exists to settle. So every enabled rule in the kind list runs, in list
 * order, each recomputing from live state and doing nothing when nothing
 * changed. Idempotence is the handler's contract, not the dispatcher's.
 *
 * WHY THE LOCK IS NOT REQUEST-SCOPED, AND NOT PER-TAXONOMY. Request-scoped
 * would silence the author's own chain after its first rule wrote, which is the
 * whole chain. Per-taxonomy would let a cross-taxonomy write (`related` rules
 * are cross-taxonomy by construction) start a nested pass, reintroducing
 * cascade as a second composition mechanism competing with order — and making
 * termination depend on the taxonomy graph being acyclic. Keyed on
 * (entity, kind), a rule writing a different entity still starts that entity's
 * own pass and a genuine cycle terminates on the first entity's held lock.
 *
 * NOT EVERY PROVOCATION IS A HOOK. Bulk apply reaches the queue as an
 * ordinary caller (#61). A provocation's job is to name entities; what happens
 * to them is the pass's, which is what makes "the same pass however provoked"
 * true of a bulk run, or a cron sweep, as well as of a save.
 *
 * A CROSS-ENTITY RULE DECLARES, IT DOES NOT REACH. `apply_to_post()` writes the
 * entity it was handed; a rule whose effect lands on OTHER entities returns them
 * from `fan_out()` and the dispatcher marks them dirty (#62). Each then gets its
 * own full ordered pass, which is what stops the far entity being reconciled by
 * one rule out of authored order while the rest of the list runs against it from
 * whatever hooks fire — the shape of #35. Declaring neighbours rather than
 * closures keeps the recursion in the queue, where the drain's one-pass-per-
 * entity bound terminates it.
 *
 * A CAPTURE NAMES ENTITIES A FAN-OUT CANNOT REACH. An allow-listed capture
 * hook records what a write is about to destroy; the entity that record
 * concerns is, by construction, one nothing points at any more — a dependent
 * whose relationship was just severed, a deleted holder's dependents. So the
 * dispatcher asks every handler that drains captures for those entities at drain start
 * (`enqueue_captures()` → `UnifiedHandlerBase::drain_captures()`) and marks
 * them, which is what makes a sever reach a full ordered pass by the same route
 * a save does (#63).
 *
 * EVERY RULE TYPE IS A PURE APPLIER. A pass runs every row of its kind, and the
 * only hooks a handler may register are its descriptor's `capture_hooks()`
 * (FW-39). A future type that arrives hook-driven restores a descriptor field,
 * not a list here. H13 (tests/verify-term-dispatcher.php) checks each handler's
 * registrations against its descriptor.
 *
 * THE QUEUE IS SHARED, THE PASSES ARE NOT (#64). Cross-KIND order is derived,
 * not authored (architecture.md invariant 18): `title_slug` reads terms and writes none,
 * so terms must settle before a title is computed from them. This class owns
 * the triggers and the queue for BOTH kinds, and each drain step runs its own
 * ordered pass and then `FormatDispatcher::run_pass()` for the same entity.
 * Sequencing them inside one drain step is what makes the derived order hold by
 * construction rather than by the two accidents that held it before — a handler
 * registered at priority 99 and a handler constructed last, both of which a
 * coalesced pass would have inverted silently.
 */
class TermDispatcher {

    /** The effect kind this dispatcher owns. One dispatcher per kind (#64). */
    public const KIND = OptionRuleStorage::KIND_TERM;

    /** Shutdown drain priority. */
    private const DRAIN_PRIORITY = 20;

    /**
     * Editor-visible drain priority on `wp_after_insert_post`.
     *
     * WHY A SECOND DRAIN POINT AT ALL. `shutdown` is the only drain guaranteed
     * to fire, but it fires after the response has been built — so a block
     * editor save would render the author's raw term selection and only show
     * the pass's result on reload. Under the old per-handler hooks the apply
     * happened inside `set_object_terms`, i.e. before the REST response, so
     * deferring everything to shutdown would be a visible regression rather
     * than a change of timing.
     *
     * `wp_after_insert_post` is the hook for it: it fires at the end of
     * `wp_insert_post`, once per save, AFTER terms and meta have landed, on
     * the classic editor, the block editor and REST alike.
     *
     * WHAT IT COSTS. A block-editor save that also writes ACF fields writes
     * them on `rest_after_insert_*`, which lands after this — so that save
     * marks the post dirty a second time and gets a second pass at shutdown.
     * That is a second genuine write, not a re-run of the same one, and a pass
     * recomputes from live state, so the result is the same either way. One
     * pass per SAVE, not always one per request.
     */
    private const SAVE_DRAIN_PRIORITY = 999;

    /**
     * Passes one entity may get in a single drain.
     *
     * A TERMINATION BOUND, NOT A CORRECTNESS PROPERTY. Appliers are idempotent
     * and recompute from live state, so a re-pass over an entity nothing has
     * changed costs reads and writes nothing — but the queue is a fixpoint
     * iteration and something has to stop it. Two things could otherwise run
     * away: a declared fan-out is collected once per rule per pass whether or
     * not the apply changed anything (see enqueue_fan_out()), and a capture
     * or a bare ACF write landing mid-drain can mark an entity that then marks
     * it back.
     *
     * The common shapes need exactly one pass each — nothing fans UPWARD, so a
     * tree drained from its root passes every node once and this cap never
     * binds. It binds only when marks arrive out of dependency order, which
     * needs one extra pass per level that was drained early; three covers the
     * realistic case (a bulk edit touching a parent and its child) with room,
     * and bounds the total at 3× the entities in the queue.
     */
    private const MAX_PASSES_PER_DRAIN = 3;

    /**
     * Handlers keyed by stored rule type (`terms_from_term_hierarchy`).
     *
     * A kind-list row carries its rule type, so that is the key a pass has in
     * hand. Every handler is in the map, including format-kind ones — the map
     * is what `apply_rule()` resolves through, and a pass separately filters
     * to this kind's rules.
     *
     * @var array<string,UnifiedHandlerBase>
     */
    private array $handlers = [];

    /**
     * Entities awaiting a pass, as a hash SET (`[post_id => true]`) so the
     * six-ish triggers of one save coalesce into one entry.
     *
     * @var array<int,true>
     */
    private array $dirty = [];

    /** Drain re-entrancy guard — a pass's own writes must not nest a drain. */
    private bool $draining = false;

    /**
     * Pass locks, `"kind|entity"` => true.
     *
     * STATIC because the lock is a property of the request, not of the
     * dispatcher instance: `FormatDispatcher` takes it through `take_pass()`
     * without holding this dispatcher, and `pass_active()` answers callers
     * that hold neither.
     *
     * @var array<string,true>
     */
    private static array $passes = [];

    /**
     * Fingerprint of a disabled row passes run anyway; see `include_row()`.
     *
     * @var string|null
     */
    private static ?string $included = null;

    /**
     * The registered dispatcher, for callers that hold no reference to it.
     *
     * The existing-posts applier runs long after
     * boot and needs to ask for a pass rather than run rules themselves.
     * Set at register() rather than construction, so "the live dispatcher"
     * means one that actually owns the triggers.
     *
     * @var self|null
     */
    private static ?self $instance = null;

    /**
     * The format dispatcher this drain also drives (#64).
     *
     * Nullable so the dispatcher can still be constructed standalone; when it
     * is absent a drain simply runs term passes, which is what every caller
     * predating #64 expected.
     *
     * @var FormatDispatcher|null
     */
    private ?FormatDispatcher $format;

    /**
     * @param array<string,UnifiedHandlerBase> $handlers Handlers as built by
     *                                                   TaxonomyManager, keyed
     *                                                   by stored rule type.
     * @param FormatDispatcher|null            $format   Format-kind dispatcher
     *                                                   to run after each
     *                                                   entity's term pass.
     */
    public function __construct(array $handlers, ?FormatDispatcher $format = null) {
        $this->handlers = $handlers;
        $this->format   = $format;
    }

    /**
     * The registered dispatcher, or null before boot.
     *
     * @return self|null
     */
    public static function instance(): ?self {
        return self::$instance;
    }

    /**
     * Whether this pass executes this rule type — its descriptor's `pass()`,
     * not its `kind()`: a row in the Auto-Set list may run in the other pass.
     * False for a type with no descriptor.
     *
     * @param string $rule_type Rule type key.
     * @return bool
     */
    public static function owns(string $rule_type): bool {
        return Registry::get($rule_type)?->pass() === self::KIND;
    }

    /**
     * Register the trigger union and the drain.
     *
     * Every registration here is mark-only, so priority carries no meaning on
     * any of them — the pass happens at the drain. `set_object_terms` covers
     * both native term writes and anything that routes through
     * `wp_set_object_terms`; `deleted_term_relationships` covers the one term
     * write that does NOT — `wp_remove_object_terms()` fires it and nothing
     * else, so without it a term taken off a post by that route provokes no
     * pass at all (#62; propagation hooked it privately for this reason since
     * #47, and the gap was never propagation's alone); `save_post` covers a
     * save that touched no terms at all (a rule can key off post fields);
     * `acf/save_post` covers the ACF editor path; `acf/update_value` covers
     * every ACF write that fires no save at all (see on_acf_update_value()).
     */
    public function register(): void {
        self::$instance = $this;

        add_action('set_object_terms', [$this, 'on_terms_set'], 10, 6);
        add_action('deleted_term_relationships', [$this, 'on_terms_deleted'], 10, 3);
        add_action('save_post', [$this, 'on_save_post'], 10, 1);
        add_action('acf/save_post', [$this, 'on_acf_save_post'], 10, 1);
        // Max priority, so the mark sees every write whatever other filters do.
        add_filter('acf/update_value', [$this, 'on_acf_update_value'], PHP_INT_MAX, 3);

        // Editor-visible drain, then the guaranteed one. Both call the same
        // drain; the queue is what makes the pair produce one pass, not two.
        add_action('wp_after_insert_post', [$this, 'drain'], self::SAVE_DRAIN_PRIORITY, 0);
        add_action('shutdown', [$this, 'drain'], self::DRAIN_PRIORITY, 0);
    }

    // ---------------------------------------------------------------- triggers

    /**
     * Trigger: native term write. Marks only — see register().
     *
     * @param int    $object_id  Object the terms were set on.
     * @param mixed  $terms      Unused.
     * @param mixed  $tt_ids     Unused.
     * @param string $taxonomy   Unused — a pass is not scoped to a taxonomy.
     * @param mixed  $append     Unused.
     * @param mixed  $old_tt_ids Unused.
     */
    public function on_terms_set($object_id, $terms = null, $tt_ids = null, $taxonomy = '', $append = false, $old_tt_ids = null): void {
        $this->mark_dirty($object_id);
    }

    /**
     * Trigger: a term relationship was deleted. Marks only — see register().
     *
     * `wp_remove_object_terms()` fires this and NOT `set_object_terms`, so it
     * is a distinct entry point rather than a duplicate of one; on the plain
     * `wp_set_object_terms()` path it also fires first, for the terms WP drops
     * internally, and the mark it makes there simply coalesces with the one the
     * following `set_object_terms` makes.
     *
     * @param int    $object_id Object the terms were removed from.
     * @param mixed  $tt_ids    Unused — a pass is not scoped to a term.
     * @param string $taxonomy  Unused — a pass is not scoped to a taxonomy.
     */
    public function on_terms_deleted($object_id, $tt_ids = null, $taxonomy = ''): void {
        $this->mark_dirty($object_id);
    }

    /**
     * Trigger: post save.
     *
     * @param mixed $post_id Post ID.
     */
    public function on_save_post($post_id): void {
        $this->mark_dirty($post_id);
    }

    /**
     * Trigger: ACF save.
     *
     * @param mixed $post_id ACF target — a post ID, or a pseudo-target such as
     *                       'options' / 'user_5' / 'term_3', which mark_dirty
     *                       rejects.
     */
    public function on_acf_save_post($post_id): void {
        $this->mark_dirty($post_id);
    }

    /**
     * Trigger: any ACF field write (#42, folded in by FW-42). A pass-through
     * filter: the value is returned untouched and never inspected.
     *
     * The one door the save family leaves open. Admin Columns Pro v7 inline
     * and bulk edits, a bare `update_field()` (custom code, WP-CLI, cron) and
     * REST writes to an ACF field fire `acf/update_value` and nothing else, so
     * without this the field changes, no pass runs and the post keeps stale
     * terms with no warning.
     *
     * - PRE-WRITE, SO MARK ONLY. The filter fires before the value lands; the
     *   pass happens at a drain, after it has. No drain fires inside this
     *   filter, so the pass never reads the old value.
     * - GATE ON THE TARGET, NEVER THE FIELD TYPE. A positive integer excludes
     *   ACF's `options` / `user_N` / `term_N` targets; the rules key off
     *   relationship, post-object, taxonomy and plain-text fields, so any type
     *   filter would reopen a smaller version of #42.
     * - THE OFF SWITCH IS CONSULTED AT WRITE TIME TOO. `pass_enabled()` gates
     *   the pass, but a caller that holds `meta_conductor_acf_reapply_enabled`
     *   false only around its own `update_field()` (the fixture seeder, a
     *   sweep's put-back) means "this write provokes nothing"; checked only at
     *   the drain, the mark would outlive the filter and pass at shutdown.
     *   Imports stand down by default; reconcile with Apply to Existing Posts.
     * - A PASS'S OWN ECHO IS DROPPED BY THE LOCK, for both kinds. `mark_dirty()`
     *   checks the term lock; the format lock is checked here, because only an
     *   ACF write is a format pass's echo (its post-row write raises
     *   `save_post`, which is a real change and must be heard). A write to a
     *   DIFFERENT post (ACF's bidirectional reverse field) holds no lock and
     *   marks normally.
     *
     * @param mixed $value   Value being written (returned unchanged).
     * @param mixed $post_id ACF target: a post ID or a pseudo-target.
     * @param mixed $field   ACF field array (unused: type is not filtered).
     * @return mixed
     */
    public function on_acf_update_value($value, $post_id = 0, $field = []) {
        $id = is_numeric($post_id) ? (int) $post_id : 0;
        if ($id <= 0 || self::pass_active($id, FormatDispatcher::KIND)) {
            return $value;
        }
        if (self::reapply_enabled($id)) {
            $this->mark_dirty($id);
        }

        return $value;
    }

    /**
     * Enqueue an entity for a pass.
     *
     * The lock check is what makes a rule's own write invisible to the queue:
     * during a pass on this entity every `set_object_terms` the pass causes
     * arrives here, and enqueuing them would run a second pass per rule that
     * wrote — cascade, wearing the queue's clothes. A write to a DIFFERENT
     * entity has no lock held for it and enqueues normally, which is how a
     * cross-entity effect gets its own pass in the same flush.
     *
     * @param mixed $entity_id Post ID, or anything else — non-posts are dropped.
     */
    public function mark_dirty($entity_id): void {
        if (!is_numeric($entity_id)) {
            return;
        }
        $id = (int) $entity_id;
        if ($id <= 0) {
            return;
        }
        if (\wp_is_post_autosave($id) || \wp_is_post_revision($id)) {
            return;
        }
        if (self::pass_active($id)) {
            return;
        }

        $this->dirty[$id] = true;
    }

    // ------------------------------------------------------------------ drain

    /**
     * Run one pass for every dirty entity.
     *
     * Primary trigger: `shutdown`, the only hook guaranteed to fire whatever
     * wrote — a cron sweep, a WP-CLI run, a REST field write. Draining once,
     * late, is what makes the pass count one-per-entity rather than
     * one-per-trigger.
     *
     * A pass can enqueue further entities (a rule writing a child post, or a
     * declared fan-out), so this drains until empty; `$passes` bounds the loop
     * at `MAX_PASSES_PER_DRAIN` per entity.
     *
     * WHY THE BOUND IS NOT ONE (#62). It was, and one is not enough once a rule
     * declares a fan-out: nothing orders the queue, so an entity can be drained
     * BEFORE the entity it depends on. Two posts of one tree marked by the same
     * request — a bulk edit, an ACF flush — can arrive child-first; the child's
     * pass then reconciles against a parent that has not been passed yet, and
     * the parent's fan-out re-mark would be silently discarded as "already
     * seen", leaving the child settled against pre-pass state. Allowing a
     * re-pass is a fixpoint iteration, and the cap is what makes it terminate.
     */
    public function drain(): void {
        if ($this->draining) {
            return;
        }
        $this->draining = true;

        try {
            $this->enqueue_captures();

            $passes = [];
            while (!empty($this->dirty)) {
                $ids         = array_keys($this->dirty);
                $this->dirty = [];

                foreach ($ids as $id) {
                    if (($passes[$id] ?? 0) >= self::MAX_PASSES_PER_DRAIN) {
                        continue;
                    }
                    $passes[$id] = ($passes[$id] ?? 0) + 1;
                    $this->run_entity($id);
                }
            }
        } finally {
            $this->draining = false;
        }
    }

    /**
     * Run one pass for ONE entity immediately, ahead of the drain.
     *
     * For callers that build a response before `shutdown` and would otherwise
     * render pre-pass state — the Admin Columns v7 inline edit is the one that
     * exists today. Drops the entity from the queue first so the drain cannot
     * pass it a second time. The unset is inside the guard: outside it, a
     * re-entrant call would consume the entity without running it, leaving it
     * neither passed nor queued (architecture.md invariant 14).
     *
     * @param int $post_id Entity to pass over.
     * @return int Rules that changed the entity.
     */
    public function drain_post(int $post_id): int {
        if ($post_id <= 0 || $this->draining) {
            return 0;
        }
        $this->draining = true;

        try {
            unset($this->dirty[$post_id]);
            return $this->run_entity($post_id);
        } finally {
            $this->draining = false;
        }
    }

    /**
     * One entity's whole drain step: the term pass, then the format pass (#64).
     *
     * THE DERIVED CROSS-KIND ORDER, AS ONE STATEMENT. `title_slug` reads terms
     * and writes none, so terms must settle first; expressing that as two calls
     * in sequence is what replaces the priority-99 registration and the
     * constructed-last dependency that used to encode it. Both of those were
     * invisible, and both would have inverted the moment the term pass moved to
     * a late drain — the title would simply have been computed from the
     * PREVIOUS save's terms, which looks like a working title.
     *
     * The format pass's own write raises `save_post`, which marks this entity
     * dirty again. That is a real change to the post row, not the pass's echo —
     * the lock it would have to be echoing off is keyed on the format kind — so
     * it earns another drain iteration, which recomputes to the same state and
     * writes nothing. `MAX_PASSES_PER_DRAIN` bounds it.
     *
     * The format pass's declared children are marked after it (FW-62 03), so a
     * child reconciles against what this entity's pass wrote, and a grandchild
     * follows from the child's own pass.
     *
     * @param int $post_id Entity to run both kinds over.
     * @return int Rules that changed the entity, across both kinds.
     */
    private function run_entity(int $post_id): int {
        $changed = $this->run_pass($post_id);

        if ($this->format !== null) {
            $changed += $this->format->run_pass($post_id);

            // The format pass DECLARES the children a `{parent:…}` rule reads
            // this post through (FW-62 03); marking them is this dispatcher's,
            // because it owns the one queue. After the pass, so a child that
            // drains next reads the value this pass just wrote.
            foreach ($this->format->fan_out($post_id) as $child_id) {
                $this->mark_dirty($child_id);
            }
        }

        return $changed;
    }

    // ------------------------------------------------------------------- pass

    /**
     * One full ordered pass over one entity.
     *
     * Every enabled rule of this kind, in AUTHORED order, each recomputing from
     * live state. A row another pass owns is skipped (`owns()`). A row
     * whose type has no descriptor is skipped and logged (`Registry::known()`).
     *
     * The lock is taken for the whole pass and released in `finally`, so a
     * handler throwing cannot strand it and silence the entity for the rest of
     * the request. Re-entry returns 0 rather than queueing: the pass in
     * progress reads live state per rule, so whatever provoked the re-entry is
     * already visible to every rule that has not run yet.
     *
     * @param int $post_id Entity to pass over.
     * @return int Rules that actually changed the entity.
     */
    public function run_pass(int $post_id): int {
        if ($post_id <= 0 || self::pass_active($post_id)) {
            return 0;
        }
        if (!$this->pass_enabled($post_id)) {
            return 0;
        }

        self::$passes[self::pass_key(self::KIND, $post_id)] = true;
        $changed = 0;

        try {
            foreach ($this->ordered_rules() as $rule) {
                $type = (string) ($rule['type'] ?? '');

                if (!Registry::known($type)) {
                    continue;
                }
                if (!self::owns($type)) {
                    continue;
                }
                $handler = $this->handlers[$type] ?? null;
                if (!$handler) {
                    continue;
                }

                if (self::apply($post_id, $rule, $handler)) {
                    $changed++;
                }

                $this->enqueue_fan_out($post_id, $rule, $handler);
            }
        } finally {
            unset(self::$passes[self::pass_key(self::KIND, $post_id)]);
        }

        return $changed;
    }

    /**
     * Mark the entities a rule's effect reaches from this one (#62).
     *
     * A cross-entity rule does not write the far entity — it declares it, and
     * that entity gets its OWN full ordered pass. Which is the whole point:
     * a post written from inside another post's pass is reconciled by one rule
     * out of authored order, and the rest of the list then runs against it on
     * whatever hooks happen to fire. That is #35, and the queue is what
     * dissolves it.
     *
     * Called AFTER the apply and regardless of its result — the parent whose
     * terms a user just edited is precisely the case where the applier reports
     * no change to the parent and the children are what must be reconciled.
     *
     * Marking, not passing: `mark_dirty()` drops anything under its own pass
     * lock, so a parent/child cycle cannot nest, and `drain()` bounds the
     * queue at one pass per entity per drain, so a chain of any depth
     * terminates. The far entity may equally be marked by something else in
     * the same request; the queue coalesces that to one pass either way.
     *
     * @param int                $post_id Entity just passed over by this rule.
     * @param array              $rule    The rule.
     * @param UnifiedHandlerBase $handler Its handler.
     */
    private function enqueue_fan_out(int $post_id, array $rule, UnifiedHandlerBase $handler): void {
        foreach ($handler->fan_out($post_id, $rule) as $entity_id) {
            $this->mark_dirty($entity_id);
        }
    }

    /**
     * Mark the entities a handler's CAPTURE hooks named (#63).
     *
     * The second way into the queue that is not a trigger, and it exists for
     * the entities a fan-out structurally cannot reach: a capture fires because
     * a write is about to destroy the relationship that would have named the
     * far entity, so after the write nothing points at it. A severed dependent
     * or a deleted holder's dependents would otherwise be reconciled only if
     * some unrelated post happened to be saved in the same request.
     *
     * ASKED, NOT PUSHED. The handler hands its list over here rather than
     * marking dirty from inside the capture callback, which keeps "a capture
     * records and applies nothing" a property H13 can read off the callback
     * body, and keeps the dispatcher the only thing that touches the queue.
     *
     * ONCE PER DRAIN, BEFORE THE LOOP — deliberately not inside it.
     * `drain_captures()` consumes, but a handler that returned the same IDs
     * repeatedly would refill `$dirty` on every iteration and the while loop
     * would never see it empty; asking once bounds the drain regardless of what
     * a handler does. A capture that arrives later still gets a drain of its
     * own — `shutdown` always runs, and it is a second drain after the save
     * one.
     *
     * Only types whose descriptor `drains_captures()` are asked; H13 holds that
     * flag and the handler's override in step.
     */
    private function enqueue_captures(): void {
        foreach ($this->handlers as $type => $handler) {
            if (!Registry::get($type)?->drains_captures()) {
                continue;
            }
            foreach ($handler->drain_captures() as $entity_id) {
                $this->mark_dirty($entity_id);
            }
        }
    }

    /**
     * Whether a pass may run for this entity. THE authoritative off switch.
     *
     * It sits on `run_pass()`, the choke point every provocation funnels
     * through: gating the triggers instead would leave the direct entry points
     * (`drain_post()` from the Admin Columns bridge, `run_pass()` from bulk
     * apply) executing regardless, which is exactly what an admin is reaching
     * for while diagnosing something else.
     *
     * TWO FILTERS, DELIBERATELY. `meta_conductor_acf_reapply_enabled` is
     * consulted first because it is the established "do not recompute rules
     * for this post" switch, and every existing user of it means that here
     * too: WordPress imports (via `WP_IMPORTING`) and the fixture seeder's
     * empty-rules-then-restore window —
     * which would otherwise be reopened by this dispatcher, since the pass now
     * happens on a drain that lands after the seeder restores the rules. It
     * was named for the queue because the queue was the only thing that
     * recomputed out of band; the dispatcher inherits the meaning, not just
     * the name.
     *
     * `meta_conductor_term_pass_enabled` is then the finer control, for a site
     * that wants passes while the ACF reapply path is off.
     *
     * Bulk apply is gated too, unlike its unconverted-handler path. A site that
     * has turned recomputation off has turned it off; a bulk button that
     * quietly recomputed anyway would be the surprise, not the restriction.
     * Public so the existing-posts applier can ask BEFORE a batch and refuse
     * outright, rather than run a batch of no-op passes and report it done.
     *
     * @param int $post_id Entity a pass is about to run for.
     * @return bool
     */
    public function pass_enabled(int $post_id): bool {
        return (bool) apply_filters('meta_conductor_term_pass_enabled', self::reapply_enabled($post_id), $post_id);
    }

    /**
     * The established "do not recompute rules for this post" switch, read in
     * ONE place by both passes' `pass_enabled()` and by the ACF write trigger.
     * Imports stand down by default; `meta_conductor_acf_reapply_enabled`
     * overrides that either way. Callers hand it a real post ID, never one of
     * ACF's pseudo-targets.
     *
     * @param int $post_id Post a pass or a mark is about to happen for.
     * @return bool
     */
    public static function reapply_enabled(int $post_id): bool {
        $default = !(defined('WP_IMPORTING') && WP_IMPORTING);

        return (bool) apply_filters('meta_conductor_acf_reapply_enabled', $default, $post_id);
    }

    /**
     * Run one disabled row in every pass until cleared — the one-time run
     * over a disabled rule. Request-scoped; the stored row is never written.
     * Its caller must clear it in `finally`, so it cannot leak into a save
     * later in the same request.
     *
     * @param string $fingerprint `RuleChoice::fingerprint()` of the row.
     */
    public static function include_row(string $fingerprint): void {
        self::$included = $fingerprint;
    }

    /** Drop the `include_row()` override. */
    public static function clear_included_row(): void {
        self::$included = null;
    }

    /**
     * The enabled rules of this kind, plus the included row if any, in
     * authored order.
     *
     * @return array[] Rows carrying `type`.
     */
    private function ordered_rules(): array {
        return RuleChoice::pass_rows(
            StorageFactory::get_instance()->get_kind_rules(self::KIND),
            self::$included
        );
    }

    /**
     * Apply ONE rule to ONE entity. The sole caller of `apply_to_post()`.
     *
     * Private, and called only from `run_pass()`, which already holds the pass
     * lock — so every execution is inside an ordered pass. H13 checks both call
     * sites: this one, and `apply_to_post()`'s single one in here.
     *
     * @param int                $post_id Entity to apply to.
     * @param array              $rule    One enabled rule (canonical shape).
     * @param UnifiedHandlerBase $handler The rule type's handler.
     * @return bool Whether the rule actually changed the entity.
     */
    private static function apply(int $post_id, array $rule, UnifiedHandlerBase $handler): bool {
        return $handler->apply_to_post($post_id, $rule);
    }

    // ------------------------------------------------------------------- lock

    /**
     * The pass lock key. Both halves are load-bearing: dropping the entity
     * makes the lock request-scoped, dropping the kind makes it global across
     * kinds — see the class docblock for what each of those breaks.
     *
     * @param string $kind      Effect kind under pass.
     * @param int    $entity_id Entity under pass.
     * @return string
     */
    private static function pass_key(string $kind, int $entity_id): string {
        return $kind . '|' . $entity_id;
    }

    /**
     * Whether a pass of the given kind is running for this entity.
     *
     * @param string $kind      Effect kind; defaults to this dispatcher's.
     * @param int    $entity_id Entity to test.
     * @return bool
     */
    public static function pass_active(int $entity_id, string $kind = self::KIND): bool {
        return isset(self::$passes[self::pass_key($kind, $entity_id)]);
    }

    /**
     * Whether ANY entity is under a pass, of either kind.
     *
     * For a capture that must tell the author's write from rule output: a rule
     * writing a DIFFERENT entity (a child, a related post) holds no lock for
     * that entity, so `pass_active($entity)` alone would call its output an
     * outside write.
     *
     * @return bool
     */
    public static function any_pass_active(): bool {
        return self::$passes !== [];
    }

    /**
     * Take the pass lock for another kind's dispatcher (#64).
     *
     * The lock table is static and shared BY DESIGN — it is a property of the
     * request, and `pass_key()` already carries the kind, so one table keyed
     * (kind, entity) is the same mechanism architecture.md invariant 17 settled, not a
     * second one. `FormatDispatcher` reaches it through these two methods
     * rather than owning a table of its own, so `mark_dirty()` keeps consulting
     * ONE set of locks and a format write's term marks stay audible.
     *
     * @param string $kind      Effect kind taking the pass.
     * @param int    $entity_id Entity under pass.
     */
    public static function take_pass(string $kind, int $entity_id): void {
        self::$passes[self::pass_key($kind, $entity_id)] = true;
    }

    /**
     * Release a lock taken by take_pass(). MUST be called from a `finally` —
     * a stranded lock silences the entity for the rest of the request.
     *
     * @param string $kind      Effect kind releasing the pass.
     * @param int    $entity_id Entity under pass.
     */
    public static function release_pass(string $kind, int $entity_id): void {
        unset(self::$passes[self::pass_key($kind, $entity_id)]);
    }
}
