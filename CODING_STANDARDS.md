# Coding standards

Read before writing code and again at review time by the standards reviewer, on top of `CONTEXT.md` and `docs/architecture.md`. It is an index, not a second rulebook: a rule with an owner is listed here as the consequence a reviewer checks, with a pointer to the owner, and the rule's own text stays there. Written out in full are the code-comment rule, the rules that have no other home, and the judgment checks that no harness can run.

## Text style

Owned outside this repo by the maintainer and copied here verbatim, so edit no line of the list. Check each against the diff.

- Prose in a changed file is one paragraph per line, as are GitHub issue and PR bodies and comments. Table rows and list items keep one line each, and code blocks stay as written. Commit messages, code comments, and docblocks stay wrapped, in the file's existing style or else the language's usual one.
- All prose (docs, comments, commit messages), and every new or renamed identifier, uses American English.
- A list of three or more uses the Oxford comma, in "and" and "or" lists alike.
- New or changed user-facing prose (README, docs, admin help text, and CHANGELOG copy) does not use the em dash as sentence punctuation. "No choice" dropdown options framed like "— Select —" (WordPress style) are allowed. Code comments, commit bodies, and PR bodies are exempt.
- "&" appears only in Title Case or ALL CAPS text; sentence case writes "and".
- These rules apply to text being written or edited anyway; untouched lines are not rewritten for style unless asked.

In this repo, `readme.txt` and the Wireframe field labels and descriptions also count as user-facing prose.

## Rules owned elsewhere

Check each against the diff. The owner decides what the rule says.

| What the reviewer checks | Owner |
|---|---|
| The static gates pass (`bash scripts/run-static-gates.sh`). A failing gate is a blocker, and the gates' own checks are not restated here. | `scripts/run-static-gates.sh`; each gate's header |
| Every cited id carries its marker: `FW-n`, `#n`, or `<feature-slug>/NN`. A bare integer is a defect. | `docs/agents/issue-tracker.md`, "Never a bare integer" |
| A committed file never cites a `.scratch/` path. A live plan is cited through its `FW-N` row. | `docs/agents/issue-tracker.md`; `scripts/check-private-citations.sh` |
| A changed `docs/future-work.md` row states progress in a few sentences naming what shipped and in which version, never a per-slice build narrative. | `docs/future-work.md` §Progress, not status |
| `[Unreleased]` in `CHANGELOG.md` is the difference from the last release, not a work log. | `docs/releasing.md` §Changelog |
| New code says `@since Unreleased`. | §New code says `@since Unreleased`, below |

## Rules with no other home

### New code says `@since Unreleased`

A new symbol, or one whose signature changes, carries `@since Unreleased`, not a guessed version. The release commit replaces each with the version it ships in, so a release can move from a patch to a minor without editing tags. Existing tags are never rewritten. The release step is in `docs/releasing.md` §Version and notes, and the release workflow fails a tag build that still has one.

### A global class is written with a leading backslash

Every file under `includes/` is namespaced, so `new WP_Query`, `catch (Exception $e)`, `instanceof WP_Post`, or `WP_CLI::` without a leading `\` resolves into the plugin namespace and fatals at runtime. `php -l` and the autoload gate both pass it, so only a reader catches it. Global functions are fine unqualified.

### A rule type in live use changes shape only with a migration or a re-save note

The plugin runs on live sites. A schema change to a rule type nobody uses yet is free and needs no migration code. A breaking change to a rule type in live use is deliberate: it ships a migration step, or the CHANGELOG and `readme.txt` Upgrade Notice tell the site owner to re-save. It never silently breaks stored rules. When it is unclear which types are live, the reviewer asks.

### A data migration gates on the data, never on the version

A migration in `bws_taxonomy_manager_check_version()` runs when the old shape is found (the migration class's own `run()` check, or a schema flag), not on a `version_compare` against the stored version. The testbed runs the working copy, whose stored version may already equal the dev version, so a version-gated branch would be skipped there and look dead while it runs in production, or the reverse. Reason about an install upgrading from a released version.

### Public text names no real site

The repo is public. Commits, PRs, CHANGELOG, and every tracked doc name no real client site, hostname, field key, local path, or private project. Refer to a site generically ("a live site", "Site H"). Real names belong only under `.scratch/` and in gitignored files. Lifting a spec into `docs/design-history/` strips them as part of the move (`docs/design-history/README.md`).

### A CHANGELOG entry is written for a site admin upgrading

It says what changes for the person running the plugin, in the Keep a Changelog buckets under the release's Highlights. It carries no `FW-N`, no `docs/` link, and no internal class or file name. The engineering story stays in the commit.

## Code comments

**A comment states the CURRENT rule and its reason, once, as short as it stays true.** Keep every invariant, every "never X, because Y" guard, and anything a doc points at (a "see `fn()`'s PHPDoc" citation makes that docblock load-bearing). Cut what only explains how the code got here: what it replaced, what a draft did, which release fixed what. `git log -S` finds that. The test: would the sentence be true had the instance never happened? Cite `FW-n` or `#n` only where it points to live work or a decision, never as provenance. An id may close a `@since` line, or label a test that guards against a regression, as a lookup key after one clause of what changed; the story behind it stays in the commit and the CHANGELOG. One reason gets stated once; other sites point to it.

**A comment that states a rule another site owns may MOVE to the owner** (an invariant migrates to PHPDoc on the enforcing class, or to a named `docs/architecture.md` anchor), leaving a pointer. Relocation, never duplication. Trim only a comment the diff already touches; whole-file passes only when asked.

## Judgment checks no harness runs

### A change to a shared helper is checked at every function that uses it

Follow a changed helper, trait method, config key, or constant into each function that reads it, not only the call site the issue names. A caller the change reaches by a path the issue never mentions is where the regression shows up. Base-class primitives live in the `TermOperations` and `AcfBridge` traits, so grep their files, not only the base class.

### A change to how an entity is marked dirty is checked on every route it arrives by

Name each provocation that reaches the changed code and check them all: a post save, a term edit (including `wp_remove_object_terms()`, which fires only `deleted_term_relationships`), a bare ACF write, a captured relationship sever, a bulk Apply, and the cron sweep. A change that works on save and misses a bare ACF write or a sever is the usual miss. Owner of the routes: `docs/architecture.md` invariant 17.

### A claim about runtime behavior rests on a measurement or an assertion

Each sentence the diff adds about what the code does at runtime (in the CHANGELOG, a doc, a PHPDoc, or a test) traces to a run in the change's own record or to a harness assertion. A consequence that only follows from reading the code is flagged: say it was not measured, measure it, or drop it.

### A fix that makes a rule repeatable states what the rule should keep

A rule can give the same answer twice and still be wrong. The change names the expected result for a mixed input (terms at several levels, some of them ancestors of others; a title already carrying the pattern), and a test asserts that result after one pass. The sweep runner's repeat check proves only that a second pass changes nothing.

### A `require` or `include` of an `export-ignore` path is `file_exists`-guarded

A path `.gitattributes` marks `export-ignore` is present in the dev checkout and absent from the released ZIP, so an unguarded `require` of it works locally and fatals on every install. The guard carries a comment saying the build strips the path. To sweep: `grep -rnE "'[^']*(tools|docs|tests|debug|scripts)/" --include=*.php includes meta-conductor.php autoload.php uninstall.php` lists every single-quoted path under those roots in shipped PHP. Each hit that reaches a `require` or `include`, directly or through a variable, needs its guard. A double-quoted path, or any other excluded root, needs its own pattern. `.gitattributes` is the only exclusion list; a new excluded root goes there and nowhere else.

### A hand-vendored library lives in `libs/`

A library dropped in by hand, such as Plugin Update Checker, goes in `libs/<lib>/`, never `vendor/`, which means Composer-managed. It is runtime-required, so it is never `export-ignore`d.

## Judgment checks owned elsewhere

Each is one line here. The owner holds the rule.

- A change to a Wireframe config gate, or to a descriptor's `subfields()`, runs `sweep-58-roundtrip.php` on the testbed, because a condition-hidden subfield drops on save and a wrong gate is silent data loss. Owner: `docs/architecture.md` §The ordered rule repeaters.
- Code that runs rows keys on `pass()`, never on `kind()`; `kind()` is only the list a type is authored in. Owner: `docs/architecture.md` §A list is not a pass.
- A cross-entity rule declares and never writes the far entity, and an empty source means "nothing to say", never "empty the target". Owner: `docs/architecture.md` invariant 17; `TermsFromRelatedPostHandler::fan_out()` PHPDoc.
- Live-state removal keeps its floors: the `should_process_post()` gate, `trigger_resolvable()` on the trigger rule, and the filter gate and inert malformed window on the date rule. Owner: PHPDoc on `TermsFromTriggerTermHandler::apply_to_post()` and `TermsFromDateWindowHandler::apply_to_post()`.
- A rule type enters a persisted kind list only once its descriptor's `has_subfields()` is true, or the next save guts its rows. Owner: `docs/architecture.md` §Effect-kind rule lists.
- A runtime reader gets the expanded one-taxonomy rows; anything that names a stored row (an Apply choice, a row title) uses the stored view. Owner: `docs/architecture.md` §A row names several taxonomies.
- Rules are read through `StorageFactory::get_instance()->get_rules()`, never `get_option('bws_meta_conductor_settings')`, which skips shape normalization. Owner: `docs/architecture.md` §Canonical shape adapter.

## Do not flag

A reviewer has flagged each of these wrongly. A new entry needs the same history, one line, and its owner.

- None yet.
