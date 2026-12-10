# Releasing

Pushing a `v*` tag publishes a GitHub Release, and installed sites update from it. Finish every check before the tag.

## Checks

1. Static gates: `bash scripts/run-static-gates.sh`.
2. Behavior sweeps on the testbed: `tools/fixtures/mc-rules/run-all.sh` (its header says how to run it).

Only some releases need more:

- A change that depends on real content or relationships: check it on a clone of a live site that uses what changed. Sites use different rule types, so pick the clone by the change.
- A migration or a breaking change: update a site from the previous release's ZIP and check its rules.

## Changelog

`CHANGELOG.md` is the only changelog, in [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) form. `readme.txt` has no `== Changelog ==` section.

`[Unreleased]` is the difference from the last release, not a work log: a change a user would notice has an entry, a change to something itself new in `[Unreleased]` edits that entry, a fix to a bug that only unreleased work introduced adds none, and work added and then removed leaves nothing. Tests, fixtures, tooling, and developer docs add nothing.

## Version and notes

1. Set the version in the plugin header `Version:` and `META_CONDUCTOR_VERSION` (both in `meta-conductor.php`) and in `Stable tag:` in `readme.txt`.
2. Replace every `@since Unreleased` with `@since X.Y.Z` (`grep -rln --include='*.php' '@since Unreleased' includes meta-conductor.php autoload.php uninstall.php`). The release workflow fails if one remains.
3. In `CHANGELOG.md`, rename `[Unreleased]` to `[X.Y.Z] - YYYY-MM-DD`.
4. In `readme.txt`, head the Upgrade Notes section with the version, and add an Upgrade Notice entry if a site owner must act.

## Publish

Commit as `chore: release X.Y.Z`, push `main`, then push the tag `vX.Y.Z`. The release workflow runs `scripts/check-release.sh`, the static gates, and the private-citation guard, checks the ZIP contents, and publishes the version's `CHANGELOG.md` section as the release body. It fails if a stated version differs from the tag, that section is missing, `readme.txt` has a changelog, or a `@since Unreleased` remains.

To check before tagging, run `bash scripts/check-release.sh vX.Y.Z <notes-file>`. To rebuild a failed release without moving its tag, run the Release workflow by hand (Actions, Run workflow) and give it the tag. This works for tags that contain `scripts/check-release.sh`.
