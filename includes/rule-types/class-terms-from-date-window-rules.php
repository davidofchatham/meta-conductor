<?php
/**
 * Descriptor for `terms_from_date_window` rows.
 *
 * @since 0.10.0
 */

namespace BWS\MetaConductor\RuleTypes;

use BWS\MetaConductor\Admin\Config\ConfigHelpers;
use BWS\MetaConductor\Handlers\TermsFromDateWindowHandler;
use BWS\MetaConductor\Storage\OptionRuleStorage;
use BWS\MetaConductor\Storage\StorageFactory;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Named after the storage key `terms_from_date_window`, not a domain name — renaming a type for
 * authors edits `label()` only.
 */
final class TermsFromDateWindowRules extends RuleType {

    public function type(): string {
        return 'terms_from_date_window';
    }

    public function kind(): string {
        return OptionRuleStorage::KIND_TERM;
    }

    public function label(): string {
        return __('Set terms from dates', 'meta-conductor');
    }

    public function handler_class(): string {
        return TermsFromDateWindowHandler::class;
    }

    /** One target per action term; see `target_keys()`. */
    public function target_key(array $rule): ?string {
        return null;
    }

    public function target_keys(array $rule): array {
        return array_map(static fn(int $id): string => 'term|' . $id, self::action_terms($rule));
    }

    /**
     * The meta keys that confine a row to its own posts, for a window read
     * from post fields alone. Empty when a boundary is typed, none names a
     * field, or a field does not resolve, so the collision check still warns.
     *
     * @return string[]
     */
    public function boundary_keys(array $row): array {
        $rule = TermsFromDateWindowHandler::resolve_fields(TermsFromDateWindowHandler::canonical($row));
        $field_only = ['none', ...TermsFromDateWindowHandler::FIELD_SOURCES];
        if ($rule === null || array_diff([$rule['start']['source'], $rule['end']['source']], $field_only)) {
            return [];
        }

        return TermsFromDateWindowHandler::field_keys($rule);
    }

    /**
     * Date-first — the window is the most salient part of a manually
     * configured date rule — then a sentence:
     *   {start}–{end}: Apply {terms} to {scope}{ with {filter}}
     *   - a typed boundary is its date, then its time when one is set; a field
     *     boundary is its field or meta key name. The two are joined by an en
     *     dash, no surrounding spaces. A boundary whose source is none leaves
     *     its side of the dash empty. A source preset replaces the window with
     *     its label (its id once the preset is gone).
     *   - terms = the action terms in action order, each named once.
     *   - scope = "posts" (all types) or the post-type labels (when restricted).
     *   - filter clause only when set: specific terms → "with {Term, …}";
     *     else taxonomies → "with any {Taxonomy} term"; neither → omitted.
     *   e.g. "2026-05-26–2026-05-27 17:00: Apply Upcoming, On now to posts"
     *        "2026-05-26–2026-05-27: Apply … to Pages with Breakers: Term A"
     */
    public function row_title(array $row): string {
        $canonical = TermsFromDateWindowHandler::canonical($row);
        $boundary  = static fn(string $side): string => match (true) {
            $canonical[$side]['source'] === 'none' => '',
            in_array($canonical[$side]['source'], TermsFromDateWindowHandler::FIELD_SOURCES, true) => $canonical[$side]['field'],
            default => trim((string) $canonical[$side]['date'] . ' ' . (string) $canonical[$side]['time']),
        };
        $start = $boundary('start');
        $end   = $boundary('end');
        $terms = implode(', ', array_filter(array_map([Labels::class, 'term_label'], self::action_terms($row))));

        // en dash, no surrounding spaces.
        $window = ($start !== '' || $end !== '') ? $start . "\xE2\x80\x93" . $end . ': ' : '';
        $preset = $row['source_preset'] ?? '';
        if (is_string($preset) && $preset !== '') {
            $window = (TermsFromDateWindowHandler::presets()[$preset]['label'] ?? $preset) . ': ';
        }

        $sentence = sprintf(
            /* translators: 1: applied terms 2: post-type scope phrase */
            __('Apply %1$s to %2$s', 'meta-conductor'),
            $terms !== '' ? $terms : __('(no term)', 'meta-conductor'),
            self::scope_phrase($row['post_types'] ?? [])
        );

        return $window . $sentence . self::filter_clause($row);
    }

    /**
     * Page-level advisory, null when there is nothing to say: an enabled row
     * with two actions that supersede each other's terms. Built from the stored
     * rows, as `DuplicateNameNotice` is.
     */
    public static function supersedes_notice(): ?array {
        $self  = new self();
        $names = [];
        foreach (StorageFactory::get_instance()->get_rules('terms_from_date_window', ['enabled' => true]) as $row) {
            if (TermsFromDateWindowHandler::mutual_supersedes(TermsFromDateWindowHandler::canonical($row))) {
                $names[] = $self->row_title($row);
            }
        }
        if ($names === []) {
            return null;
        }

        return [
            'id'      => 'terms_from_date_window_supersedes',
            'type'    => 'html',
            'columns' => 12,
            'args'    => [
                'variant' => 'warning',
                'content' => '<p>' . esc_html__('Two actions supersede each other\'s terms, so a post gets neither term while both are active. Rules:', 'meta-conductor') . ' ' . ConfigHelpers::notice_list($names) . '</p>',
            ],
        ];
    }

    /**
     * The terms the row's actions apply — its phase term-space.
     *
     * @return int[]
     */
    private static function action_terms(array $row): array {
        return array_values(array_unique(array_column(TermsFromDateWindowHandler::canonical($row)['actions'], 'term')));
    }

    /**
     * Scope phrase for the title's "to …" clause: "posts" when the rule
     * applies to all post types (empty post_types), else the human post-type
     * labels ("Pages", "Posts, Pages"). Unescaped.
     *
     * @param string[] $post_types Slug list.
     * @return string
     */
    private static function scope_phrase(array $post_types): string {
        $labels = Labels::post_type_labels($post_types);
        return empty($labels) ? __('posts', 'meta-conductor') : implode(', ', $labels);
    }

    /**
     * Filter clause for the title: " with {specific terms}" when filter_terms
     * is set; else " with any {taxonomy} term" when filter_taxonomies is set;
     * else '' (no filter). Unescaped.
     *
     * @param array $row
     * @return string
     */
    private static function filter_clause(array $row): string {
        $terms = Labels::trigger_terms_label($row['filter_terms'] ?? []);
        if ($terms !== '') {
            return ' ' . sprintf(__('with %s', 'meta-conductor'), $terms);
        }

        $labels = [];
        foreach ($row['filter_taxonomies'] ?? [] as $slug) {
            $label = Labels::taxonomy_label((string) $slug);
            if ($label !== '') {
                $labels[] = $label;
            }
        }
        if (!empty($labels)) {
            return ' ' . sprintf(__('with any %s term', 'meta-conductor'), implode(', ', $labels));
        }

        return '';
    }

    public function reads_shared_fields(): array {
        return ['post_types'];
    }

    public function heads_own_limits(): bool {
        return true;
    }

    /**
     * Read top to bottom: Source (which posts), When (the window), Effect (the
     * actions). The shared post type and status fields sit under the Source
     * heading, so When and Effect are placed after the scope limits.
     *
     * @return array[]
     */
    public function subfields(): array {
        $heading = static fn(string $id, string $title, string $note = '', string $group = 'tail'): array => [
            'id'      => $id,
            'group'   => $group,
            'type'    => 'html',
            'columns' => 12,
            'args'    => [
                'content' => '<h3>' . esc_html($title) . '</h3>' . ($note !== '' ? '<p>' . esc_html($note) . '</p>' : ''),
            ],
        ];
        // A stored preset whose plugin is off stays an option, or a save of the
        // page would clear it.
        /* translators: %s: the stored source preset id */
        $gone    = ConfigHelpers::stored_options(['source_preset'], __('%s (not available)', 'meta-conductor'));
        $presets = array_map(static fn(array $preset): string => $preset['label'], TermsFromDateWindowHandler::presets()) + $gone;
        // A chosen preset supplies the boundaries and the all-day key, so the
        // row's own settings for them hide (and drop on save).
        $no_preset = ['source_preset' => ConfigHelpers::not(...array_keys($presets))];
        $source = static fn(string $id, string $label): array => [
            'id'      => $id,
            'group'   => 'tail',
            'type'    => 'select',
            'label'   => $label,
            'default' => 'typed',
            'columns' => 12,
            'when'    => $no_preset,
            'args'    => [
                'options' => [
                    'typed' => __('Typed on this rule', 'meta-conductor'),
                    'acf'   => __('ACF date field on each post', 'meta-conductor'),
                    'meta'  => __('Meta key on each post', 'meta-conductor'),
                    'none'  => __('None', 'meta-conductor'),
                ],
            ],
        ];
        // By exclusion rather than "typed": a row stored without a source is typed.
        $typed = static fn(string $side): array => [$side . '_source' => ConfigHelpers::not('none', ...TermsFromDateWindowHandler::FIELD_SOURCES)] + $no_preset;
        $acf   = static fn(string $side, string $label): array => [
            'id'          => $side . '_acf_field',
            'group'       => 'tail',
            'type'        => 'select',
            'label'       => $label,
            'description' => __('A date picker covers the whole day. A date-time picker is an exact moment, midnight included. Only top-level fields are listed.', 'meta-conductor'),
            'default'     => '',
            'required'    => true,
            'columns'     => 12,
            'when'        => [$side . '_source' => 'acf'] + $no_preset,
            'args'        => ['options' => ConfigHelpers::acf_date_field_options()],
        ];
        $meta  = static fn(string $side, string $label): array => [
            'id'          => $side . '_meta',
            'group'       => 'tail',
            'type'        => 'text',
            'label'       => $label,
            'description' => __('Reads YYYYMMDD, YYYY-MM-DD or DD/MM/YYYY as a whole day, and YYYY-MM-DD with a time, or a Unix timestamp, as an exact moment. Any other value counts as empty.', 'meta-conductor'),
            'default'     => '',
            'required'    => true,
            'columns'     => 12,
            'when'        => [$side . '_source' => 'meta'] + $no_preset,
        ];
        $date  = static fn(string $side, string $label): array => [
            'id'       => $side . '_date',
            'group'    => 'tail',
            'type'     => 'date',
            'label'    => $label,
            'required' => true,
            'columns'  => 6,
            'when'     => $typed($side),
        ];
        $time = static fn(string $side, string $label): array => [
            'id'          => $side . '_time',
            'group'       => 'tail',
            'type'        => 'time',
            'label'       => $label,
            'description' => __('Leave empty to count the whole day.', 'meta-conductor'),
            'columns'     => 6,
            'when'        => $typed($side),
        ];
        $derive = ['missing_boundary' => 'derive'];
        $units  = array_combine(TermsFromDateWindowHandler::UNITS, [
            __('Minutes', 'meta-conductor'),
            __('Hours', 'meta-conductor'),
            __('Days', 'meta-conductor'),
        ]);
        // A nested row's condition reads its own siblings, so no type gate here.
        $offset_slot = [
            'field'    => 'slot',
            'operator' => 'in',
            'value'    => array_keys(TermsFromDateWindowHandler::OFFSET_SLOTS),
        ];

        return [
            $heading('source_heading', __('Source', 'meta-conductor'), __('With no post type chosen, posts change phase on their own only in public post types. Others change when saved.', 'meta-conductor'), 'body'),
            [
                'id'          => 'filter_taxonomies',
                'group'       => 'limit',
                'type'        => 'checkboxes',
                'label'       => __('Filter by taxonomies (optional)', 'meta-conductor'),
                'description' => __('Only apply to posts with terms in these taxonomies. Leave empty for all posts.', 'meta-conductor'),
                'columns'     => 12,
                'args'        => [
                    'options' => ConfigHelpers::taxonomy_checkbox_options(),
                ],
            ],
            [
                'id'          => 'filter_terms',
                'group'       => 'limit',
                'type'        => 'select',
                'label'       => __('Filter by specific terms (optional)', 'meta-conductor'),
                'description' => __('Only apply to posts with these terms. Leave empty to use taxonomy filter only.', 'meta-conductor'),
                'columns'     => 12,
                'args'        => [
                    'multiple' => true,
                    'options'  => ConfigHelpers::all_term_options(),
                ],
            ],
            $heading('when_heading', __('When', 'meta-conductor'), __('Dates and times are in the site timezone. The window runs from the start up to the end. A typed date left empty or invalid, or a typed start that is not before its typed end, makes the rule do nothing. So does setting both to None. A rule that reads a field only touches posts that have at least one of its fields, and leaves a post as it is when its dates are all empty or unreadable, or its start is not before its end.', 'meta-conductor')),
            [
                'id'          => 'source_preset',
                'group'       => 'tail',
                'type'        => 'select',
                'label'       => __('Source preset', 'meta-conductor'),
                'description' => __('Reads the start, end and all-day values a calendar plugin stores on each post, so no field needs picking. Where the plugin marks posts as events, only those posts are considered.', 'meta-conductor'),
                'default'     => '',
                'columns'     => 12,
                'args'        => [
                    'options' => ['' => __('None: set the start and end below', 'meta-conductor')] + $presets,
                ],
            ],
            $source('start_source', __('Start', 'meta-conductor')),
            $date('start', __('Start date', 'meta-conductor')),
            $time('start', __('Start time (optional)', 'meta-conductor')),
            $acf('start', __('Start field', 'meta-conductor')),
            $meta('start', __('Start meta key', 'meta-conductor')),
            $source('end_source', __('End', 'meta-conductor')),
            $date('end', __('End date', 'meta-conductor')),
            $time('end', __('End time (optional)', 'meta-conductor')),
            $acf('end', __('End field', 'meta-conductor')),
            $meta('end', __('End meta key', 'meta-conductor')),
            [
                'id'          => 'allday_field',
                'group'       => 'tail',
                'type'        => 'text',
                'label'       => __('All-day meta key (optional)', 'meta-conductor'),
                'description' => __('When a post holds a true value under this key, its start and end each count as whole days, whatever time they carry. Empty, 0 or no value reads as false.', 'meta-conductor'),
                'default'     => '',
                'columns'     => 12,
                'when'        => $no_preset,
            ],
            [
                'id'          => 'missing_boundary',
                'group'       => 'tail',
                'type'        => 'select',
                'label'       => __('Missing date handling', 'meta-conductor'),
                'description' => __('What to do when only one of the two dates is there. Used alone, a date without a time counts as during for that whole day. A date with a time has only a before and an after, so an action during the window, shortly after the start or shortly before the end never fires on it.', 'meta-conductor'),
                'default'     => 'collapse',
                'columns'     => 12,
                'args'        => [
                    'options' => [
                        'collapse' => __('Use the one date alone', 'meta-conductor'),
                        'derive'   => __('Fill in the missing one from a duration', 'meta-conductor'),
                    ],
                ],
            ],
            [
                'id'          => 'fallback_amount',
                'group'       => 'tail',
                'type'        => 'number',
                'label'       => __('Fallback duration', 'meta-conductor'),
                'description' => __('A missing end is the start plus this. A missing start is the end minus it.', 'meta-conductor'),
                'default'     => 1,
                'columns'     => 6,
                'when'        => $derive,
                'args'        => ['integer' => true, 'min' => 1],
            ],
            [
                'id'      => 'fallback_unit',
                'group'   => 'tail',
                'type'    => 'select',
                'label'   => __('Unit', 'meta-conductor'),
                'default' => 'days',
                'columns' => 6,
                'when'    => $derive,
                'args'    => ['options' => $units],
            ],
            $heading('effect_heading', __('Effect', 'meta-conductor')),
            [
                'id'          => 'actions',
                'group'       => 'tail',
                'type'        => 'repeater',
                'label'       => __('Actions', 'meta-conductor'),
                'description' => __('The rule owns every term named here. Each time it runs on a post, it adds the terms of the actions active at that moment and removes the others, whoever applied them. An action with no term, or a "shortly" action with no duration, is ignored. If a post has dates for two rules that name the same term, the lower rule decides, even when no collision is reported.', 'meta-conductor'),
                'columns'     => 12,
                'args'        => [
                    'sortable'      => true,
                    'add_label'     => __('Add action', 'meta-conductor'),
                    'empty_message' => __('No actions configured.', 'meta-conductor'),
                    'subfields'     => [
                        [
                            'id'      => 'slot',
                            'type'    => 'select',
                            'label'   => __('When', 'meta-conductor'),
                            'default' => 'during',
                            'columns' => 6,
                            'args'    => [
                                'options' => array_combine(
                                    array_merge(TermsFromDateWindowHandler::PHASES, array_keys(TermsFromDateWindowHandler::OFFSET_SLOTS)),
                                    [
                                        __('Before the start', 'meta-conductor'),
                                        __('During the window', 'meta-conductor'),
                                        __('After the end', 'meta-conductor'),
                                        __('Shortly before the start', 'meta-conductor'),
                                        __('Shortly after the start', 'meta-conductor'),
                                        __('Shortly before the end', 'meta-conductor'),
                                        __('Shortly after the end', 'meta-conductor'),
                                    ]
                                ),
                            ],
                        ],
                        [
                            'id'      => 'term',
                            'type'    => 'select',
                            'label'   => __('Term to apply', 'meta-conductor'),
                            'default' => '',
                            'columns' => 6,
                            'args'    => [
                                'multiple' => true,
                                'max'      => 1,
                                'options'  => ConfigHelpers::all_term_options(),
                            ],
                        ],
                        [
                            'id'          => 'offset_amount',
                            'type'        => 'number',
                            'label'       => __('How long', 'meta-conductor'),
                            'description' => __('Measured from the start or the end, never reaching across it. A rule with one of these is swept hourly, so a window shorter than an hour can be missed unless the post is saved inside it.', 'meta-conductor'),
                            'default'     => 1,
                            'columns'     => 6,
                            'conditions'  => $offset_slot,
                            'args'        => ['integer' => true, 'min' => 1],
                        ],
                        [
                            'id'         => 'offset_unit',
                            'type'       => 'select',
                            'label'      => __('Unit', 'meta-conductor'),
                            'default'    => 'days',
                            'columns'    => 6,
                            'conditions' => $offset_slot,
                            'args'       => ['options' => $units],
                        ],
                        [
                            'id'          => 'supersedes',
                            'type'        => 'select',
                            'label'       => __('Supersedes (optional)', 'meta-conductor'),
                            'description' => __('Terms to remove while this action is active. Main terms are those of the actions covering the whole of the same phase. Only terms this rule applies are removed, and never this action\'s own.', 'meta-conductor'),
                            'columns'     => 12,
                            'args'        => [
                                'multiple' => true,
                                'options'  => [TermsFromDateWindowHandler::MAIN_TERMS => __('This phase\'s main terms', 'meta-conductor')]
                                    + ConfigHelpers::all_term_options(),
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}
