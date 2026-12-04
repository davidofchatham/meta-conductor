#!/usr/bin/env bash
#
# Run every tests/*.php gate on host PHP (no WordPress). All gates run even after a
# failure, so one run shows every break; exits non-zero if any gate failed.
# Used by .github/workflows/static-gates.yml, release.yml and locally.
#
# Run:  bash scripts/run-static-gates.sh        (PHP=/path/to/php to override)

cd "$(dirname "$0")/.." || exit 1

total=0
failed=()
for gate in tests/*.php; do
    total=$((total + 1))
    echo "== $gate"
    "${PHP:-php}" "$gate" || failed+=("$gate")
done

echo
if [ "${#failed[@]}" -gt 0 ]; then
    echo "${#failed[@]} of $total static gates FAILED:"
    printf 'FAIL %s\n' "${failed[@]}"
    exit 1
fi
echo "All $total static gates passed."
