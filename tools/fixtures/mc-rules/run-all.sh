#!/usr/bin/env bash
#
# Run every mc-rules behavior sweep on the testbed: seed, verify, all steps, seed and verify again.
# Run from a WSL shell, or: MSYS_NO_PATHCONV=1 wsl -e bash -l <repo in WSL>/tools/fixtures/mc-rules/run-all.sh
# Name sweeps (`run-all.sh 59-behaviour 67-post-status`, no `sweep-` or `.php`) to run only those, still
# in this file's order and between the two seeds. Naming none runs all.
# Prints failures only; the full output goes to the log it names. Exits non-zero on any failure.
#
# This file is the list of sweeps and their step order. A sweep file it does not name fails the run.
# shortcut: a step added to a listed sweep is not detected, add it to that sweep's line here.

HERE="$(cd "$(dirname "$0")" && pwd)"
only=" $* "
for n in "$@"; do
    [ "$n" = golden-token-engine ] || { [ "$n" != lib ] && [ -f "$HERE/sweep-$n.php" ]; } || { echo "No sweep named $n"; exit 1; }
done
want() { [ "$only" = "  " ] || [[ $only == *" $1 "* ]]; }
for f in "$HERE"/sweep-*.php; do
    n="$(basename "$f" .php)"; n="${n#sweep-}"
    [ "$n" = lib ] && continue
    grep -qE "(^| )(run|one) +$n( |$)|^# listed: .*$n" "$HERE/run-all.sh" || { echo "run-all.sh does not run sweep-$n.php"; exit 1; }
done

cd "${WP_LITESPEED_ROOT:-${HOME}/wp-litespeed}" || exit 1
D=/var/www/vhosts/testbed/html/wp-content/plugins/meta-conductor/tools/fixtures/mc-rules
LOG="$(mktemp /tmp/mc-run-all.XXXXXX)"
failed=()

w() { bin/wp.sh testbed eval-file "$@" </dev/null 2>&1 | grep -vE '^ *Container '; return "${PIPESTATUS[0]}"; }

# check <label> <wp eval-file args...>
check() {
    local label=$1 out rc; shift
    out="$(w "$@")"; rc=$?
    printf '#### %s (exit %s)\n%s\n' "$label" "$rc" "$out" >>"$LOG"
    if [ "$rc" -ne 0 ] || grep -qE '^(Warning: )?FAIL' <<<"$out"; then
        failed+=("$label")
        printf '== FAILED %s\n' "$label"
        grep -E 'FAIL|^Error|Fatal' <<<"$out" | head -15
    fi
}

# run <sweep> <step...>   one WordPress boot, one forked child per step; `-` for a sweep with no steps
run() { local f=$1; shift; want "$f" || return 0; check "$f $*" "$D/run-sweep.php" "sweep-$f.php" "$@"; }
one() { local f=$1; shift; want "$f" || return 0; check "$f $*" "$D/sweep-$f.php" "$@"; }

check seed "$D/seed.php"
check verify "$D/verify.php"

for f in 58-roundtrip 59-behaviour 59-roundtrip hierarchical-double-save pre08-guard slug-ladder flat-notice flat-slugs acf-nested-fields acf-seamless-fields; do run "$f" -; done
# listed: 58-roundtrip 59-behaviour 59-roundtrip hierarchical-double-save pre08-guard slug-ladder flat-notice flat-slugs acf-nested-fields acf-seamless-fields
for f in fw5-zero-source fw5-field-from-acf fw5-field-from-parent fw5-parent-fan-out fw51-tokens fw62-parent-fan-out fw62-parent-tokens fw62-refs-tokens fw67-status-gate; do run "$f" run; done
# listed: fw5-zero-source fw5-field-from-acf fw5-field-from-parent fw5-parent-fan-out fw51-tokens fw62-parent-fan-out fw62-parent-tokens fw62-refs-tokens fw67-status-gate
one fw5-acf-off run --skip-plugins=advanced-custom-fields-pro,acf-extended,acf-quickedit-fields
if want golden-token-engine; then check golden-token-engine "$D/golden-token-engine.php" check; fi
run flat-urls run restore
run 60-dispatch order provoke s1 s2 retired-mode restore
run 61-appliers related ordered ordered-swap publish ghost-setup ghost restore
run 62-propagation pull remove claim order order-swap restore
run 63-acf-reference order order-swap sever-a sever-b bare-a bare-b bare-c pull defer scope identity-a identity-b identity-key cross-a cross-b restore
run 64-format terms provoke bulk idempotent s1 s2 separators restore
run title-slug-repeats empty-slug pending backslash users retitle unrecorded
run 65-collisions seeded config surfaces restore
run 67-cross-order order order-swap restore
run 67-post-status standard source-gate restore
run apply-existing enabled disabled stale off fanout rpt revisions limit continue restart preview first pterm pall page fields fcollide fselfref restore
run computed-field text verbatim html unchanged empty disabled other multi-type no-types save s1 s2 two-fields same-field title-after title-before title-first-match self-ref rows rows-unchanged rows-shape rows-tokens rows-self-ref rows-verbatim rows-preview rows-s1 rows-s2 array-write meta-helper restore
run fw3-temporal phases times lone offsets mutual fields piecal apply cron-open cron-pending cron-close cron-daily cron-acf cron-piecal cron-cap restore
run fw37-date-window leave-filter expired-save malformed restore
run fw42-acf-trigger trigger echo
run fw61-mirror restore
run 63-acf-reference restore
run fw61-mirror matrix first status sever-a sever-b restore
run 63-acf-reference restore
run fw5-field-from-acf-sever sever-replace sever-merge sever-skip delete other-row cycle
run fw56-multi-taxonomy equivalence apply restore
run term-count flat tree-on tree-off stable acf scope newest newest-multi rule-output hier-after fallback acf-delta acf-field-only bulk expiry restore

run related-post-terms-sever s1a s1b s2a s2b s3a s3b s4a s4b s5 s6
# s7 fails by design (see the sweep's header): exactly one assertion. Anything else is a failure.
if want related-post-terms-sever; then
    s7="$(w "$D/sweep-related-post-terms-sever.php" s7)"
    printf '#### related-post-terms-sever s7 (expected failure)\n%s\n' "$s7" >>"$LOG"
    grep -q 's7: 1 passed, 1 FAILED' <<<"$s7" || { failed+=("s7"); printf '== s7 did not fail as designed\n%s\n' "$s7"; }
fi
run related-post-terms-sever s8a s8b s7b s9 s10

check "final seed" "$D/seed.php"
check "final verify" "$D/verify.php"

echo "Full log: $LOG"
if [ "${#failed[@]}" -gt 0 ]; then
    echo "${#failed[@]} sweep run(s) FAILED:"; printf 'FAIL %s\n' "${failed[@]}"
    exit 1
fi
if [ $# -gt 0 ]; then echo "Passed: $*"; else echo "All sweeps passed."; fi
