# Agent instructions

These rules apply to every agent and harness. opencode and VS Code Copilot read this file directly; Claude Code reads it
through CLAUDE.md, which adds only what is specific to Claude Code. Put a new rule here, not in a harness's own file or
in a home-folder config, unless it only makes sense for one harness.

## Git Commits
- Do not add "Co-Authored-By" lines or any AI attribution to git commit messages.

## Models and delegation
- The maintainer picks the main model in each harness. Light tasks go to a subagent on a cheaper model:

  | Harness | Main model | Light tasks | Set in |
  |---|---|---|---|
  | Claude Code | Opus 5.6 | `runner` on Haiku; Sonnet for medium work | `.claude/settings.json`, `.claude/agents/` |
  | opencode | `google/gemini-4-neon` | `runner` and `explore` on `github-copilot/gpt-6-luna` | `.opencode/opencode.jsonc`, `.opencode/agents/` |
  | VS Code Copilot | GPT 6.1 Terra | Copilot Fusion, chosen in the model picker | the model picker |

- A subagent runs on its parent's model unless its agent file names one. For light tasks, call the named `runner` (or
  `explore` for read-only searches), never a general-purpose subagent.
- Light tasks: creating a worktree and installing its dependencies (`git worktree add`, `composer install`, `npm ci`),
  running `bin/check` or a narrowed check, reading `.check-logs/`, `gh` status queries (is the review in, PR state),
  finding where something is in the code.
- The main model keeps: plans, decisions, code and test edits, reviewing changes, triaging review comments, and deciding
  what a failure means. A runner reports check results as printed (each line, and a failure's excerpt and log path); it
  doesn't call a failure flaky or fix it.
- To ask the maintainer, use the harness's question tool (`AskUserQuestion` in Claude Code, `question` in opencode), and
  ask in chat only when there is none. Wait for the answer.

## Command output
- In Claude Code and opencode, shell commands go through rtk, which condenses their output while keeping every signal.
  Treat it as the complete result: run commands normally, and batch related commands into one call. A truncated result
  states how to get the rest. Re-run a command as `rtk bypass <cmd>` only when its result is unusable: empty when output
  was clearly expected, contradicting its exit code, or garbled.

## Approach
- Read existing files before writing. Don't re-read unless changed.
- Reason thoroughly, but reply in plain language (ISO 24495-1:2023), and write PR text and docs that way too:
  - Start with the answer or result. Then give only what the reader needs to decide or act.
  - Use short sentences and everyday words. Explain a technical term the first time, or leave it out.
  - Say what a change does for the user before naming classes or functions.
  - Keep replies under about 150 words unless asked for detail. Never drop a failure, a risk or a question to fit.
- Skip files over 100KB unless required.
- No sycophantic openers or closing fluff.
- No emojis or em-dashes, in replies or in code, comments and user-facing strings.
- Do not guess APIs, versions, flags, commit SHAs, or package names. Verify by reading code or docs before asserting.

## Environment
- PHP, wp-cli, composer and mysql come from Local: run `source ../../../../.envrc` first. System PHP is broken.
- Node: `export NVM_DIR="$HOME/.nvm"; . "$NVM_DIR/nvm.sh"; nvm use` (.nvmrc). Don't pipe `nvm use`.
- Build before e2e: `npm run build` (`bin/check e2e` does both). `bin/compat test` doesn't build: after it ran on
  another branch, build again.
- The dev site is Local at http://oio.local. `wp db query` can't reach Local's MySQL; query through `wp eval` with `$wpdb`.

## Checks (run all before committing)
- `bin/check` runs them all at once (after the build) and prints one line per
  check, in a fixed order; a failing check shows only its failure excerpt and the path to the
  full log in `.check-logs/`. It sources Local's .envrc and runs `nvm use` itself. Use it
  instead of calling the tools directly. `OO_CHECK_SERIAL=1` runs one check at a time. Never
  pipe it through `tail`: read every line (a failure was missed that way).
- After pushing a commit, `bin/check --mark` shows on GitHub that its files passed a full run (notes and Markdown don't
  count). It refuses when they didn't. Never set that status any other way.
- Narrow while fixing: `bin/check php`, `bin/check js`, `bin/check e2e`, or single checks
  (`phpunit phpunit-ms phpcs phpstan vitest eslint stylelint build playwright`). `--fail-fast` stops early.
- Read the full log only when the excerpt isn't enough. Opt-in: set `OO_SAMPLE_IMAGES` to run
  the real-photo suites, `OO_LARGE_IMAGES` for real photos over the size limits (large-images.spec),
  and `OO_BROWSERS=all` to run e2e in Firefox and WebKit too (about three
  times as long; `npx playwright install firefox webkit` once). Use it for changes to the runner,
  worker or admin UI.
- Oldest WordPress and multisite: `bin/compat setup <dir> [sites]` (outside the repo) makes throwaway
  6.6 (`oldest`), `multisite` and, when asked, `current` sites; `bin/compat serve <dir> <site>` and
  `bin/compat test <dir> <site>` run the e2e suite there (`bin/compat url` prints the address; ports
  and databases come from `<dir>`). `bin/compat test` sets `OO_DISPOSABLE_SITE=1`, so site-wide deletions
  (all logs, all originals, put every image back) reach the server and are checked for real;
  on the dev site `guardSiteWide()` (tests/e2e/disposable.mjs) stubs them, and the flag is refused.
  `bin/compat upgrade <dir> <site> <zip>` installs a release on a rebuilt site, and `bin/compat reset <dir> <site>`
  rebuilds it with this checkout; both delete the site's database and uploads. Release zip: `bin/package` (dist/); it regenerates languages/*.pot.

## Parallel work
- PHPUnit gets its own database (`local_tests`, `local_tests_ms`, plus a suffix per worktree) and
  its own uploads and temporary folders (`wp-content/uploads/oot*`, `$TMPDIR/oo-phpunit*`)
  per checkout and mode, so runs overlap safely. Database names and the folder are set in tests/wp-tests-config.php.
- The dev site (`oio.local`) serves only the main checkout. A git worktree (kept outside the site,
  e.g. in the scratchpad; `git worktree add <dir> <ref>`, then `composer install` and `npm ci` there)
  runs `bin/check php js build` (it finds the main checkout's .envrc and WordPress files itself), and
  its e2e on its own `bin/compat` sites. Never point a worktree's
  e2e at the dev site.
- Lanes: the dev site (main checkout; the HTTPS and real-photo suites need it), compat sites (one
  set per worktree), and read-only work (reading, notes). Two e2e runs never share a site.

## Constraints
- Images are only optimized in the browser (WASM in Web Workers). No outbound HTTP requests;
  the one exception is the Site Health loopback probe to the site itself.
- Optimizing rewrites a file in its own format, at the same path: smaller, identical dimensions. Other formats are
  only separate copies beside the file; a file's name, format and URL never change.
- The plugin never resizes images. WordPress scales uploads over its big image threshold, which the plugin may set.
- PHP 8.0 compatible (no array_is_list, etc.). WordPress Coding Standards, PHPStan level 6.
- Browser APIs: Baseline Widely Available only.
- Text domain `open-optimizer`; hooks prefixed `open_optimizer_` and documented in docs/hooks.md.
- Stored data (notes/upgrades.md): the code knows only the current shape. Any change to what the plugin stores
  (options, post meta, table rows or columns, JSON inside them) is a numbered step in
  `includes/Install/Migrations.php`, with its tests; never a reader that also accepts the old shape. Steps are never
  deleted: any release since 0.9.9 updates straight to the latest, and no message asks for an older version first.
- Other plugins: what the plugin knows about one is in its class in `includes/Integrations/`, listed in `Registry`
  (docs/hooks.md, "Integrations with other plugins"). Other code asks through `open_optimizer_*` hooks and never checks
  for a plugin by name.
- Bump `Plugin::REST_PROTOCOL` with any change to a REST request or response shape, or to anything else a page left
  open sends or reads: pages built for the old protocol are then told to reload. Review checks for a missed bump.

## Announcements (screen readers)
- Announce a start, a finish with its result, errors, and changes the user asked for (pause, resume,
  cancel). Never per-file or per-size progress: it stays visible, outside live regions.
- One announcement per event: if two parts of the UI could report it, one owns it (a media panel
  owns its job, the Bulk page its run; the toolbar widget leaves them out).
- `speak()` from `@wordpress/a11y` or a `Notice` (it speaks on mount), polite; assertive only for
  errors that need action now. Two messages spoken at once leave only the last: give a `Notice`
  that would cut off a result `spokenMessage=""`.
- Short, in the words shown on screen.
- When an action removes the focused control, move focus to a stable nearby element
  (`refocusIfLost`), only if focus was lost.
- E2E: `tests/e2e/speech.mjs` records what is spoken; assert the exact list.

## Workflow
- Each stage has a plan in notes/stage-N.md; decisions are approved before implementing.
- One commit per plan step on a feature branch; push after each. Record deviations in the
  plan's Outcome section.
- notes/design-notes.md and notes/notes.md are private (gitignored).
- Never commit user sample photos (they contain GPS).
- Handle PR review comments with the pr-feedback skill (`.claude/skills/pr-feedback/SKILL.md`; opencode loads it as a
  skill, other harnesses read the file).
- Branch per change off `main`; PR into `main`. Only the maintainer merges, after the PR's review has arrived and been handled.
  Request Copilot's review with `gh pr edit <n> --add-reviewer @copilot`. After a merge: check out `main`, pull, and delete
  the branch locally and on origin.
- Until 1.0, the maintainer's test feedback comes as Markdown files in `notes/testing-feedback/`, not GitHub issues.
- A PR that builds on another one stays a draft until its base is `main`: GitHub doesn't move it when the first is merged.
- Skip the full check when it can't catch anything: notes, readme text, version numbers.
- GitHub costs money per use: no Actions workflows, one Copilot review per PR (a second only if the fixes changed a lot of
  code), none for docs, version numbers or wording. Group small related steps into one PR.
- Releases: version and changelog on a `release/x.y.z` branch, zip from `bin/package`. Open the PR once the maintainer has
  tested the zip on their servers; tag after they merge.
- Before 1.0, rename and restructure code, hooks, filters and routes outright: no aliases or old names. **Stored data is
  the exception:** real sites run released versions, so any change to it is a migration step (Constraints, "Stored data").
- A change to what restoring needs (the `_open_optimizer` and `_open_optimizer_originals` post meta, the
  `open_optimizer_originals_suffix` option, the originals folder's name or layout) is also tested by updating a site from
  the 0.9.9 zip and then putting its originals back.

## Current work: a bug review of 0.9.11
- The refactor (`notes/refactor/`, PRs #99 to #108) is finished. Don't continue it or start another broad pass.
- The review's brief is `notes/review-0.9.11.md`: findings first, no code changes until the maintainer has picked which
  to fix. Restructure only where a finding shows the structure caused the bug.
- `notes/audit-brief.md` is the map of the code, with the decisions to discuss before changing. It describes 0.9.9; the
  review's brief lists what has changed since.
- The rules on which files may be replaced, restored or deleted, and when, are in `includes/Media/FilePolicy.php`, and
  writes to image files go through `includes/Media/FileStore.php`. Add new rules and writes there, not in their callers.
- Optimize for speed or memory only with a measurement before and after.
- Ask the maintainer whether the dev site is free before running the WordPress tests there.

## Safety
- The main checkout is the dev site's plugin folder, and its untracked and ignored files have no other copy. Push commits
  promptly. Never run `git clean` there or delete the plugin from the dev site's Plugins screen.
- Don't stop a running e2e test or edit files while one runs: it restores settings and removes its images at the end, and
  the site serves the files being edited.
- The dev site's library, logs and settings are the maintainer's. Tests that reach every image or log go through
  `guardSiteWide()`. `apiFetch` sends DELETE as POST with an override header, so a stub that only matches DELETE lets it through.
- Never print credentials or the files that hold them.
- Ask before changing anything on the maintainer's other sites or servers.
- Never commit `notes/testing-feedback/testing_02.md` or paid plugins.

## Testing notes
- PHPUnit runs against the live site's wp-content/uploads; tests must delete only what they
  create (see tests/php/UploadsFixtures.php). Plugin tables are temporary per test:
  call Installer::install() in set_up.
- E2E creates real attachments; clean up with cleanUpAfterAll() (tests/e2e/media-helpers.mjs).
- The dev site is served by nginx, so .htaccess guards don't apply; the original copies are protected
  by a deny rule in the server config (for `open-optimizer-originals-`).
