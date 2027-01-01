<?php

namespace BWS\MetaConductor\Tokens;

if (!defined('ABSPATH')) exit;

/**
 * Finds the author's own title inside a title that a pattern has already
 * written to. Strings only: the recorded titles come from the caller, and so
 * does the rendering of the pattern.
 *
 * @since Unreleased
 */
final class TitleRecovery {

    /**
     * Stands in for the base title, to read what a pattern puts around it. A
     * private-use character, which no real title is expected to hold.
     *
     * @since Unreleased
     */
    private const BASE_MARK = "\u{E000}";

    private readonly \Closure $filter;
    private readonly \Closure $balance;

    /**
     * @since Unreleased
     * @param callable|null $filter  string -> string, a title as filtered for a
     *                               user without `unfiltered_html`; `wp_kses`
     *                               when null.
     * @param callable|null $balance string -> string, tag pairs closed;
     *                               `force_balance_tags` when null.
     */
    public function __construct(?callable $filter = null, ?callable $balance = null) {
        $this->filter = $filter
            ? \Closure::fromCallable($filter)
            : static fn(string $title): string => wp_kses($title, 'title_save_pre');
        $this->balance = $balance
            ? \Closure::fromCallable($balance)
            : static fn(string $title): string => force_balance_tags($title);
    }

    /**
     * Whether two titles are one title, whoever saved each.
     *
     * WordPress filters a title only for a user without `unfiltered_html`:
     * `R&D` is stored as `R&amp;D`, and `H<sub>2</sub>O` as `H2O`. Compared
     * unfiltered, a title saved by one kind of user looks edited to the next.
     *
     * @since Unreleased
     */
    public function same_title(string $a, string $b): bool {
        return ($this->filter)($a) === ($this->filter)($b);
    }

    /**
     * The base title: what the author typed, without what the rule added.
     *
     * @since Unreleased
     * @param string   $pattern   Title pattern, holding `{default_title}`.
     * @param string   $submitted Title the post holds now.
     * @param string   $applied   Title the rule wrote last time; '' when none.
     * @param string   $raw       Base it wrote that title from; '' when none.
     * @param callable $render    (string $base, bool $guard) -> string: the
     *                            pattern rendered around a base, with or without
     *                            the duplicate-insertion guard.
     */
    public function base(string $pattern, string $submitted, string $applied, string $raw, callable $render): string {
        // Title untouched (only a source field or the pattern moved): the stored base.
        if ($applied !== '' && $this->same_title($submitted, $applied)) {
            return $raw !== '' ? $raw : $submitted;
        }

        // Retitled. Take off what the rule added last time: the field or the
        // pattern may have changed in the same save, so what it would add now is
        // not what the title carries.
        [$prefix, $suffix] = $this->recorded_ends($pattern, $raw, $applied);
        $unprefixed = $this->strip_end($submitted, $prefix, true);
        $base       = $this->strip_end($unprefixed, $suffix, false);

        // At an end that gave nothing, take off what the rule would add now: the
        // title carried it before the rule first ran, or its author typed the
        // field's new value too. Only when the rule puts it back, which it does
        // not where the rest also holds the value ("2026 Report 2026").
        $now = explode(self::BASE_MARK, $render(self::BASE_MARK, false), 2);
        if (count($now) === 2) {
            $stripped = $base;
            if ($unprefixed === $submitted) $stripped = $this->strip_end($stripped, $now[0], true);
            if ($base === $unprefixed) $stripped = $this->strip_end($stripped, $now[1], false);
            if ($stripped !== $base && str_contains(
                $this->folded($render(trim($stripped), true)), $this->folded($this->collapsed($base))
            )) {
                $base = $stripped;
            }
        }

        $base = trim($base);

        return $base === '' ? $submitted : $base;
    }

    /**
     * The text the rule put before and after the base last time, as filtered:
     * the applied title around the recorded base. Two empty strings when there
     * is no record or the base is not found in it.
     *
     * shortcut: a base that the added text repeats is taken at the end the
     * pattern has it, which can be wrong with text on both sides; record the
     * added text itself if that ever matters.
     *
     * @since Unreleased
     * @return string[] Prefix, suffix.
     */
    private function recorded_ends(string $pattern, string $raw, string $applied): array {
        $raw     = $this->collapsed(($this->filter)($raw));
        $applied = ($this->filter)($applied);
        if ($raw === '') {
            return ['', ''];
        }
        $at = str_starts_with($pattern, '{default_title}') ? strpos($applied, $raw) : strrpos($applied, $raw);

        return $at === false ? ['', ''] : [substr($applied, 0, $at), substr($applied, $at + strlen($raw))];
    }

    /**
     * A title without the given text at its start or its end. Letter case and
     * WordPress's per-user filtering are ignored in the match; the rest is
     * returned as typed.
     *
     * The title and the text can differ in length (`&` against `&amp;`), so the
     * cut is one whose two halves, each folded, are the text and the remainder
     * of the folded whole. Where the filter drops a tag beside the cut there are
     * several, and the first that leaves no half tag pair is taken.
     *
     * @since Unreleased
     */
    private function strip_end(string $title, string $affix, bool $at_start): string {
        $affix = $this->folded($affix);
        $whole = $this->folded($title);
        if ($affix === '' || !($at_start ? str_starts_with($whole, $affix) : str_ends_with($whole, $affix))) {
            return $title;
        }
        $rest  = $at_start ? substr($whole, strlen($affix)) : substr($whole, 0, -strlen($affix));
        $first = null;

        for ($taken = 1, $length = mb_strlen($title); $taken <= $length; $taken++) {
            $cut  = $at_start ? $taken : $length - $taken;
            $head = mb_substr($title, 0, $cut);
            $tail = mb_substr($title, $cut);
            if ([$this->folded($head), $this->folded($tail)] !== ($at_start ? [$affix, $rest] : [$rest, $affix])) {
                continue;
            }
            $kept = $at_start ? $tail : $head;
            if (($this->balance)($kept) === $kept) {
                return $kept;
            }
            $first ??= $kept;
        }

        return $first ?? $title;
    }

    /**
     * Spaces as TokenEngine leaves them, to find a typed base in rendered text.
     *
     * @since Unreleased
     */
    private function collapsed(string $title): string {
        return preg_replace('/\s{2,}/', ' ', $title);
    }

    /**
     * A title as filtered, with letter case folded.
     *
     * @since Unreleased
     */
    private function folded(string $title): string {
        return mb_convert_case(($this->filter)($title), MB_CASE_FOLD_SIMPLE);
    }
}
