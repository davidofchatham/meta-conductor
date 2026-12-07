<?php
/**
 * Existing-posts applier — a rule's pass over the posts that predate it.
 *
 * @since 0.9.0
 */

namespace BWS\MetaConductor\Core;

use BWS\MetaConductor\Admin\Config\ConfigHelpers;
use BWS\MetaConductor\RuleTypes\Registry;
use BWS\MetaConductor\Storage\OptionRuleStorage;
use BWS\MetaConductor\Storage\StorageFactory;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Runs the full ordered pass a save would run over every post in a chosen
 * rule's reach, and reports which posts it changed.
 *
 * A PROVOCATION, NOT A PASS. It names posts to the term dispatcher —
 * `drain_post()` for each, then `drain()` for the fan-out that post raised, so
 * the time box counts it (#99) — and never calls an applier, a
 * dispatcher's `apply()` or a write primitive. That is what makes "bulk and
 * save cannot disagree" true by construction: there is only one pass, and this
 * is one more way of asking for it. H13 group 13 holds the body to it.
 *
 * WHY THE WHOLE LIST, NOT THE CHOSEN RULE. Order is the composition mechanism
 * (CONTEXT.md → Order): a rule's result can depend on what the rows before it
 * wrote, and a later row may consume it. Running one row alone would produce a
 * state no save ever produces. The choice decides WHICH posts are passed (its
 * reach); the pass decides what happens to them.
 *
 * A DISABLED CHOICE is a one-time run: the dispatcher's request-scoped
 * override includes the row at its authored position for this batch only,
 * cleared in `finally` so it cannot leak into a save later in the request. The
 * stored row is never written, so a later save neither re-applies nor undoes
 * what the run did.
 *
 * A RUN SPANS REQUESTS. Each batch stops at a post boundary once the time box
 * has elapsed, and its state (cursor, counts, report sample, limit) waits in a
 * transient keyed by user + choice value for the next Continue. The cursor is
 * the last post ID passed, never an offset, so posts created, trashed or
 * edited between batches neither shift nor duplicate the sequence. The choice
 * value carries the row's fingerprint, so an edited rule starts a fresh run.
 *
 * A PREVIEW WRITES NOTHING. It never drains; a format rule's result comes from
 * `FormatDispatcher::compute()`, the pass minus its write.
 *
 * Takes a rule choice (`RuleChoice` value), not a page request, so the Apply
 * page and any later entry point share it. Knows nothing about Wireframe.
 */
final class ExistingPostsApplier {

    /** Changed posts a report lists; the count covers the rest. */
    public const REPORT_ROWS = 20;

    /** Seconds a batch runs before it stops at the next post boundary. */
    public const TIME_BOX = 20;

    /** Posts a format preview computes. */
    public const PREVIEW_SAMPLE = 5;

    /** Posts a term preview lists. */
    public const PREVIEW_POSTS = 10;

    /**
     * Pass the next batch of posts in the choice's reach.
     *
     * Starts a run when none is in progress for this user and choice, else
     * resumes the one that is. Refuses — writing nothing — when the choice is
     * malformed or stale, or when either pass's off switch would refuse any
     * post left in the run: a batch of no-op passes reported as done is the
     * "lying button" #31 removed.
     *
     * No revision per post: term writes create none, and the format pass
     * suppresses the one its row update would create.
     *
     * @param string $value A `RuleChoice` dropdown value.
     * @param int    $limit Posts the run stops after, 0 for all. Read when a
     *                      run starts; a Continue keeps the run's own limit.
     * @return array `{status: 'success'|'error', message}`, plus on success
     *               the run's `processed` / `total`, `done`, `changed`, `rows`
     *               (its first REPORT_ROWS changes, see diff()) and `note`.
     */
    public static function run_batch(string $value, int $limit = 0): array {
        $chosen = self::choose($value);
        if (isset($chosen['status'])) {
            return $chosen;
        }
        ['choice' => $choice, 'row' => $row, 'rows' => $rows] = $chosen;

        $terms  = TermDispatcher::instance();
        $format = FormatDispatcher::instance();
        if ($terms === null) {
            return self::error(__('Rule passes are not running on this request, so nothing was applied.', 'meta-conductor'));
        }

        $key   = self::state_key($value);
        $state = get_transient($key);
        $fresh = !is_array($state);
        if ($fresh) {
            $state = ['cursor' => 0, 'processed' => 0, 'total' => 0, 'changed' => 0, 'rows' => [], 'limit' => max(0, $limit)];
        }

        // A stored run is always short of its limit: reaching it completes
        // the run, and completion deletes the state.
        $post_ids = self::reach(
            $rows,
            RuleChoice::reach_statuses($row),
            $state['cursor'],
            $state['limit'] > 0 ? $state['limit'] - $state['processed'] : 0
        );
        if ($fresh) {
            $state['total'] = count($post_ids);
        }

        // ponytail: gates the run's whole remaining tail, outside the time box
        // (one ID fetch + one filter call per post). Chunk the fetch if a
        // reach ever grows large enough for that to matter.
        foreach ($post_ids as $post_id) {
            if (!$terms->pass_enabled($post_id) || ($format !== null && !$format->pass_enabled($post_id))) {
                return self::error(__('Rule passes are switched off (an import, a filter or the fixture seeder), so nothing was applied.', 'meta-conductor'));
            }
        }

        $deadline = microtime(true) + (float) apply_filters('meta_conductor_apply_time_box', self::TIME_BOX);
        $done     = true;
        $fields   = self::field_names($choice, $row);

        try {
            if ($row !== null) {
                if (FormatDispatcher::owns((string) ($row['type'] ?? ''))) {
                    FormatDispatcher::include_row($choice['fingerprint']);
                } else {
                    TermDispatcher::include_row($choice['fingerprint']);
                }
            }

            foreach ($post_ids as $i => $post_id) {
                // Between posts only, and never before the first: a batch
                // always moves the run on.
                if ($i > 0 && microtime(true) >= $deadline) {
                    $done = false;
                    break;
                }

                $before = self::snapshot($post_id, $fields);
                $terms->drain_post($post_id);
                $diff = self::diff($post_id, $before, self::snapshot($post_id, $fields));
                // The post's fan-out passes here, inside the time box, so a
                // large tree cannot outrun the deadline with nothing saved (#99).
                // shortcut: one tree whose fan-out alone outlasts PHP's time
                // limit still stalls the run; bound the drain itself (FW-82)
                // once a real site has such a tree.
                $terms->drain();

                $state['cursor'] = $post_id;
                $state['processed']++;
                if ($diff !== null) {
                    $state['changed']++;
                    if (count($state['rows']) < self::REPORT_ROWS) {
                        $state['rows'][] = $diff;
                    }
                }
            }

            // Safety net: each post drained its own fan-out above.
            $terms->drain();
        } finally {
            TermDispatcher::clear_included_row();
            FormatDispatcher::clear_included_row();
        }

        if ($done) {
            delete_transient($key);
        } else {
            set_transient($key, $state, DAY_IN_SECONDS);
        }

        return [
            'status'    => 'success',
            'message'   => sprintf(
                /* translators: 1: posts processed so far, 2: posts in the run, 3: posts changed */
                __('%1$d / %2$d posts processed, %3$d changed.', 'meta-conductor'),
                $state['processed'],
                $state['total'],
                $state['changed']
            ),
            'processed' => $state['processed'],
            'total'     => $state['total'],
            'done'      => $done,
            'changed'   => $state['changed'],
            'rows'      => $state['rows'],
            'note'      => __('Changes the run made to other posts through fan-out (children, dependents) are not listed, and a post that an earlier post\'s fan-out already updated shows as unchanged.', 'meta-conductor'),
        ];
    }

    /**
     * What a run on this choice would touch, writing nothing.
     *
     * A format rule's result is shown, not described: `FormatDispatcher::compute()`
     * over the newest PREVIEW_SAMPLE posts in reach, with a disabled chosen row
     * included exactly as a run includes it — so a disabled title/slug row
     * ordered before an enabled one wins first match here as it would in the
     * run. A term rule has no dry run (FW-32), so it gets the size of the run
     * and the posts it would start from. "All enabled rules" gets the size,
     * plus the format sample when any format rule is enabled.
     *
     * @param string $value A `RuleChoice` dropdown value.
     * @return array `{status: 'success'|'error', message}`, plus on success
     *               `total` (posts in reach), `posts` (term choice: the newest
     *               PREVIEW_POSTS as `{post_id, title, edit_link}`), `sample`
     *               (format: `{post_id, title: [current, result], slug:
     *               [current, result], fields: {name: [stored, result]}}` —
     *               `fields` only the computed fields whose value would
     *               change) and `note` ('' without a sample).
     */
    public static function preview(string $value): array {
        $chosen = self::choose($value);
        if (isset($chosen['status'])) {
            return $chosen;
        }
        ['choice' => $choice, 'row' => $row, 'rows' => $rows] = $chosen;

        $statuses = RuleChoice::reach_statuses($row);
        $post_ids = self::reach($rows, $statuses, 0, 0);
        $result   = [
            'status'  => 'success',
            'message' => sprintf(
                /* translators: %d: posts a run would pass */
                _n('%d post in reach.', '%d posts in reach.', count($post_ids), 'meta-conductor'),
                count($post_ids)
            ),
            'total'   => count($post_ids),
            'posts'   => [],
            'sample'  => [],
            'note'    => '',
        ];

        if ($row !== null && TermDispatcher::owns((string) ($row['type'] ?? ''))) {
            foreach (array_slice(array_reverse($post_ids), 0, self::PREVIEW_POSTS) as $post_id) {
                $result['posts'][] = [
                    'post_id'   => $post_id,
                    'title'     => get_the_title($post_id),
                    'edit_link' => (string) get_edit_post_link($post_id, 'raw'),
                ];
            }
            return $result;
        }

        $format_rows = array_values(array_filter($rows, fn(array $rule): bool => FormatDispatcher::owns((string) ($rule['type'] ?? ''))));
        if ($format_rows === []) {
            return $result;
        }
        $format = FormatDispatcher::instance();
        if ($format === null) {
            return self::error(__('Rule passes are not running on this request, so nothing can be previewed.', 'meta-conductor'));
        }

        try {
            if ($row !== null) {
                FormatDispatcher::include_row($choice['fingerprint']);
            }

            // For "All enabled rules" the sample is the format rules' own
            // reach: a post only a term rule reaches would show no change.
            $sample_ids = $row !== null ? $post_ids : self::reach($format_rows, $statuses, 0, 0);
            foreach (array_slice(array_reverse($sample_ids), 0, self::PREVIEW_SAMPLE) as $post_id) {
                $computed = $format->compute($post_id);
                if ($computed === null) {
                    continue;
                }
                $result['sample'][] = [
                    'post_id' => $post_id,
                    'title'   => [$computed['before']['post_title'], $computed['after']['post_title']],
                    'slug'    => [$computed['before']['post_name'], $computed['after']['post_name']],
                    'fields'  => self::field_changes($post_id, $computed['after']),
                ];
            }
        } finally {
            FormatDispatcher::clear_included_row();
        }

        if ($result['sample'] === []) {
            return $result;
        }
        $result['note'] = __('Slugs are checked against posts as stored now, not against each other, so a run may number a slug differently. Terms are read as the posts hold them now; a run passes term rules first, and a pattern that reads terms sees their result.', 'meta-conductor');

        return $result;
    }

    /**
     * Decode a choice and re-read the rows it names.
     *
     * @param string $value A `RuleChoice` dropdown value.
     * @return array `{choice, row, rows}` — `row` the chosen row, null for "All
     *               enabled rules"; `rows` those whose reach the choice covers —
     *               or an error result when the choice is malformed or stale,
     *               or names a row whose type has no descriptor.
     */
    private static function choose(string $value): array {
        $choice = RuleChoice::decode($value);
        if ($choice === null) {
            return self::error(__('Unknown rule choice — reload the page.', 'meta-conductor'));
        }

        $storage = StorageFactory::get_instance();
        if ($choice['all']) {
            $rows = array_merge(
                RuleChoice::pass_rows($storage->get_kind_rules(OptionRuleStorage::KIND_TERM), null),
                RuleChoice::pass_rows($storage->get_kind_rules(OptionRuleStorage::KIND_FORMAT), null)
            );
            if ($rows === []) {
                return self::error(__('There are no enabled rules.', 'meta-conductor'));
            }
            return ['choice' => $choice, 'row' => null, 'rows' => $rows];
        }

        // The STORED rows: the choice names one, and its position and
        // fingerprint are over the row as stored (FW-56).
        $row = RuleChoice::resolve($choice, $storage->get_stored_kind_rules($choice['kind']));
        if ($row === null) {
            return self::error(__('Rules changed since this page loaded — reload the page and choose the rule again.', 'meta-conductor'));
        }
        if (Registry::get((string) ($row['type'] ?? '')) === null) {
            return self::error(sprintf(
                /* translators: %s: the stored rule type key. */
                __('This rule\'s type (%s) is not one this version of Meta Conductor knows, so it never runs and cannot be applied. Update the plugin or delete the rule.', 'meta-conductor'),
                (string) ($row['type'] ?? '')
            ));
        }

        return ['choice' => $choice, 'row' => $row, 'rows' => [$row]];
    }

    /**
     * Discard this user's run of a choice, so the next batch starts from the
     * first post.
     *
     * @param string $value A `RuleChoice` dropdown value.
     * @return void
     */
    public static function start_over(string $value): void {
        delete_transient(self::state_key($value));
    }

    /**
     * Whether this user has a run of a choice waiting for its next batch.
     *
     * @param string $value A `RuleChoice` dropdown value.
     * @return bool
     */
    public static function in_progress(string $value): bool {
        return self::progress($value) !== null;
    }

    /**
     * @param string $value A `RuleChoice` dropdown value.
     * @return array{processed:int,total:int,changed:int}|null The stored run's tally; null when none is waiting.
     */
    public static function progress(string $value): ?array {
        $state = get_transient(self::state_key($value));
        return is_array($state)
            ? ['processed' => (int) $state['processed'], 'total' => (int) $state['total'], 'changed' => (int) $state['changed']]
            : null;
    }

    /**
     * @param string $value A `RuleChoice` dropdown value.
     * @return string Transient name for this user's run of it.
     */
    private static function state_key(string $value): string {
        return 'mc_apply_run_' . md5(get_current_user_id() . '|' . $value);
    }

    /**
     * Post IDs in the reach of these rows, ascending from the cursor. Public
     * for the temporal sweep, whose gate set starts here.
     *
     * Post types are `RuleChoice::reach_post_types()`. Deliberately
     * conservative (CONTEXT.md → Reach): a post the rule's own gate then skips
     * costs a no-op pass.
     *
     * @param array[]  $rows     Projected rows.
     * @param string[] $statuses `RuleChoice::reach_statuses()`.
     * @param int      $after    Cursor: only IDs above it.
     * @param int      $limit    At most this many, 0 for all.
     * @return int[]
     */
    public static function reach(array $rows, array $statuses, int $after, int $limit): array {
        $types = RuleChoice::reach_post_types($rows) ?? array_values(get_post_types(['public' => true]));

        // [] reaches nothing (and `IN ()` is not SQL).
        if ($statuses === [] || $types === []) {
            return [];
        }

        global $wpdb;
        $sql = sprintf(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type IN (%s) AND post_status IN (%s) AND ID > %%d ORDER BY ID ASC",
            implode(',', array_fill(0, count($types), '%s')),
            implode(',', array_fill(0, count($statuses), '%s'))
        );
        $args = array_merge($types, $statuses, [$after]);
        if ($limit > 0) {
            $sql   .= ' LIMIT %d';
            $args[] = $limit;
        }

        return array_map('intval', $wpdb->get_col($wpdb->prepare($sql, $args)));
    }

    /**
     * The ACF field NAMES the format pass writes, for the report: the target of
     * every Computed field row the pass runs (the enabled rows, plus the chosen
     * one when it is a disabled format row), resolved from the stored key (a plain
     * meta target is its own name). A row
     * rule's target is `repeater[].subfield`, which `snapshot()` expands per post
     * to the rows that post holds.
     *
     * @param array      $choice A decoded `RuleChoice`.
     * @param array|null $row    The chosen row, null for "All enabled rules".
     * @return string[]
     */
    private static function field_names(array $choice, ?array $row): array {
        $include = $row !== null && FormatDispatcher::owns((string) ($row['type'] ?? '')) ? $choice['fingerprint'] : null;
        $names   = [];
        foreach (FormatDispatcher::pass_rows($include) as $rule) {
            // A group copy names one field per member, which is why this reads
            // the set, not the one key.
            foreach (Registry::get((string) ($rule['type'] ?? ''))?->target_keys($rule) ?? [] as $key) {
                if (str_starts_with($key, 'row|')) {
                    [$repeater, $sub] = explode('|', substr($key, strlen('row|')), 2);
                    $repeater         = ConfigHelpers::acf_field_name($repeater);
                    $sub              = ConfigHelpers::acf_field_name($sub);
                    $name             = $repeater !== '' && $sub !== '' ? $repeater . '[].' . $sub : '';
                } elseif (str_starts_with($key, 'field|')) {
                    $name = ConfigHelpers::acf_field_name(substr($key, strlen('field|')));
                } elseif (str_starts_with($key, 'meta|')) {
                    // A plain meta target is already a name.
                    $name = substr($key, strlen('meta|'));
                } else {
                    continue;
                }
                if ($name !== '') {
                    $names[] = $name;
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * A field value as the report shows it. A scalar reads as its string; a raw
     * array (a post ID list, a gallery) as JSON, since a string cast of an array
     * is the word "Array" and a PHP warning.
     *
     * @param mixed $value
     */
    private static function show($value): string {
        return is_array($value) || is_object($value) ? (string) wp_json_encode($value) : (string) $value;
    }

    /**
     * The computed values that differ from what a post stores, `name =>
     * [stored, computed]`.
     *
     * Repeater-row cells are listed beside the fields, labelled
     * `repeater[row].subfield`.
     *
     * @param int   $post_id
     * @param array $after   A format pass's final data (`fields` and `rows`).
     * @return array<string,array{0:string,1:string}>
     */
    private static function field_changes(int $post_id, array $after): array {
        $changes = [];
        foreach ($after['fields'] as $name => $value) {
            $stored = self::show(get_post_meta($post_id, (string) $name, true));
            if ($stored !== self::show($value)) {
                $changes[$name] = [$stored, self::show($value)];
            }
        }
        foreach ($after['rows'] as $by_row) {
            foreach ($by_row as $cells) {
                foreach ($cells as $cell) {
                    $stored = self::show(get_post_meta($post_id, $cell['meta'], true));
                    if ($stored !== self::show($cell['value'])) {
                        $changes[$cell['label']] = [$stored, self::show($cell['value'])];
                    }
                }
            }
        }

        return $changes;
    }

    /**
     * What the report compares: title, slug, the terms (id => name) the post
     * holds in each of its type's taxonomies, and the named computed fields.
     *
     * @param int      $post_id
     * @param string[] $fields Computed field names to read, from `field_names()`.
     * @return array|null Null when the post is gone.
     */
    private static function snapshot(int $post_id, array $fields): ?array {
        $post = get_post($post_id);
        if (!$post instanceof \WP_Post) {
            return null;
        }

        $terms = [];
        foreach (get_object_taxonomies($post->post_type) as $taxonomy) {
            $held             = wp_get_object_terms($post_id, $taxonomy, ['fields' => 'id=>name']);
            $terms[$taxonomy] = is_wp_error($held) ? [] : $held;
        }

        $values = [];
        foreach ($fields as $name) {
            if (!str_contains($name, '[].')) {
                $values[$name] = self::show(get_post_meta($post_id, $name, true));
                continue;
            }
            [$repeater, $sub] = explode('[].', $name, 2);
            $rows             = (int) get_post_meta($post_id, $repeater, true);
            for ($row = 1; $row <= $rows; $row++) {
                $values[$repeater . '[' . $row . '].' . $sub] = self::show(get_post_meta($post_id, $repeater . '_' . ($row - 1) . '_' . $sub, true));
            }
        }

        return ['title' => $post->post_title, 'slug' => $post->post_name, 'terms' => $terms, 'fields' => $values];
    }

    /**
     * One report row, or null when nothing changed.
     *
     * @param int        $post_id
     * @param array|null $before snapshot() before the pass.
     * @param array|null $after  snapshot() after it.
     * @return array|null `{post_id, title: [before, after]|null, slug:
     *                    [before, after]|null, terms: {taxonomy: {added:
     *                    names[], removed: names[]}}, fields: {name: [before,
     *                    after]}}`.
     */
    private static function diff(int $post_id, ?array $before, ?array $after): ?array {
        if ($before === null || $after === null) {
            return null;
        }

        $row = ['post_id' => $post_id, 'title' => null, 'slug' => null, 'terms' => [], 'fields' => []];
        foreach (['title', 'slug'] as $field) {
            if ($before[$field] !== $after[$field]) {
                $row[$field] = [$before[$field], $after[$field]];
            }
        }
        foreach (array_keys($after['terms'] + $before['terms']) as $taxonomy) {
            $old     = $before['terms'][$taxonomy] ?? [];
            $new     = $after['terms'][$taxonomy] ?? [];
            $added   = array_values(array_diff_key($new, $old));
            $removed = array_values(array_diff_key($old, $new));
            if ($added || $removed) {
                $row['terms'][$taxonomy] = ['added' => $added, 'removed' => $removed];
            }
        }

        foreach ($after['fields'] as $name => $value) {
            if ($value !== ($before['fields'][$name] ?? '')) {
                $row['fields'][$name] = [$before['fields'][$name] ?? '', $value];
            }
        }

        return $row['title'] === null && $row['slug'] === null && $row['terms'] === [] && $row['fields'] === [] ? null : $row;
    }

    /**
     * @param string $message
     * @return array
     */
    private static function error(string $message): array {
        return ['status' => 'error', 'message' => $message];
    }
}
