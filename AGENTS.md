# Agent instructions

These rules apply to every agent. Claude Code reads this file through CLAUDE.md. Put new rules here, unless a tool can
check them (`bin/check`) or they only make sense for one harness.

## Replies and text
- Reason thoroughly, but reply in plain language (ISO 24495-1:2023), and write PR text and docs that way too:
  - Start with the answer or result. Then give only what the reader needs to decide or act. No filler.
  - Use short sentences and everyday words. Explain a technical term the first time, or leave it out.
  - Say what a change does for the user before naming classes or functions.
  - Keep replies under about 150 words unless asked for detail. Never drop a failure, a risk or a question to fit.
- No emojis or em-dashes, in replies or in the repo.
- Don't guess APIs, versions, flags, commit SHAs or package names: check the code or docs.
- Use the harness's question tool (`AskUserQuestion` in Claude Code, `question` in opencode) whenever you need an answer
  from the maintainer. Fall back to chat only when no question tool exists. Wait for the answer before continuing.

## Delegation
- Give light tasks to the `runner` subagent: worktree setup, running checks, reading `.check-logs/`, `gh` status. Use
  `explore` for read-only searches. Never use a general-purpose subagent for these.
- The main model keeps plans, decisions, edits, reviews and deciding what a failure means.

## Environment
- PHP, wp-cli, composer and mysql: `source ../../../../.envrc` first. System PHP is broken.
- Node: `export NVM_DIR="$HOME/.nvm"; . "$NVM_DIR/nvm.sh"; nvm use`. Don't pipe `nvm use`.
- The dev site is Local at http://oio.local. `wp db query` can't reach its MySQL: use `wp eval` with `$wpdb`.
- Claude Code and opencode run commands through rtk, which condenses output. Treat it as complete. Use
  `rtk bypass <cmd>` only when it is empty, garbled or contradicts the exit code.

## Checks
- Run all of `bin/check` before committing, and read every line: never pipe it through `tail`. Its header lists the
  options. Narrow it while fixing (`bin/check php`, `js`, `e2e` or one check). Skip it only when it can't catch
  anything: notes, readme text, version numbers.
- After a push, `bin/check --mark` sets the GitHub status. Never set that status any other way.
- For changes to the runner, worker or admin UI, also set `OO_BROWSERS=all`. `OO_SAMPLE_IMAGES` and `OO_LARGE_IMAGES`
  run the real-photo suites.
- `bin/compat` makes throwaway sites, outside the repo: oldest WordPress, multisite, current. Its header lists the
  commands. `bin/compat test` doesn't build: run `npm run build` first.
- `oio.local` serves only the main checkout. Never point a worktree's e2e at it: use `bin/compat` sites. Keep worktrees
  outside the site. Two e2e runs never share a site.
- PHPUnit writes to the site's real uploads: delete only what the test created (tests/php/UploadsFixtures.php). Call
  `Installer::install()` in `set_up`. E2E tests clean up with `cleanUpAfterAll()`.
- The dev site runs nginx, so `.htaccess` guards don't apply there. A server rule protects the originals.

## Product rules
- Images are optimized only in the browser. No outbound requests, except Site Health's check of the site itself.
- Optimizing keeps a file's name, format, URL and dimensions, and only makes it smaller. Other formats are separate
  files beside it. The plugin never resizes images: WordPress does, over a threshold the plugin may set.
- Browser APIs: Baseline Widely Available only.
- Rules on which files may be replaced, restored or deleted go in `includes/Media/FilePolicy.php`. Writes to image files
  go through `includes/Media/FileStore.php`.
- Stored data (notes/upgrades.md): any change to options, post meta, tables or the JSON in them is a numbered step in
  `includes/Install/Migrations.php`, with tests. Never write a reader that also accepts the old shape. Never delete a
  step: any release since 0.9.9 updates straight to the latest.
- A change to what restoring needs (`_open_optimizer`, `_open_optimizer_originals`, `open_optimizer_originals_suffix`,
  the originals folder) is also tested by updating a site from the 0.9.9 zip and putting its originals back.
- Bump `Plugin::REST_PROTOCOL` with any change to what an open page sends or reads.
- Everything about another plugin goes in its class in `includes/Integrations/` (docs/hooks.md). Other code uses
  `open_optimizer_*` hooks and never checks for a plugin by name.
- Before 1.0, rename code, hooks and routes outright, with no aliases. Stored data is the exception.
- Optimize for speed or memory only with a measurement before and after.

## Screen reader announcements
- Announce a start, a finish with its result, errors, and changes the user asked for. Never per-file progress.
- One announcement per event, short, in the words on screen. If two parts of the UI could report it, one owns it: a
  media panel its job, the Bulk page its run.
- Use `speak()` or a `Notice` (it speaks on mount), polite. Assertive only for errors that need action now. Of two at
  once only the last is heard: give the other `Notice` `spokenMessage=""`.
- When an action removes the focused control, use `refocusIfLost` to move focus to a stable element nearby.
- E2E tests assert the exact list of announcements (tests/e2e/speech.mjs).

## Git and GitHub
- No "Co-Authored-By" lines or AI attribution in commits.
- One branch per change off `main`, one commit per step, pushed as you go. Group small related steps into one PR.
- Plans are in `notes/`. The maintainer approves decisions before you implement them. Record deviations in the plan.
- Only the maintainer merges, after the review has been handled (pr-feedback skill,
  `.claude/skills/pr-feedback/SKILL.md`). Then check out `main`, pull, and delete the branch locally and on origin.
- GitHub costs money per use. Keep builds and tests local; only the WordPress.org release deploy workflow runs on
  Actions. Request one Copilot review per PR (`gh pr edit <n> --add-reviewer @copilot`), a second only if the fixes
  changed a lot of code, none for docs or wording.
- A PR that builds on another stays a draft until its base is `main`.
- Releases: a `release/x.y.z` branch, with the zip from `bin/package`. Open the PR once the maintainer has tested the
  zip. Tag after they merge.
- Until 1.0, test feedback comes as files in `notes/testing-feedback/`, not GitHub issues.

## Safety
- The main checkout is the dev site's plugin folder, and its untracked and ignored files have no other copy. Push
  commits promptly. Never run `git clean` there or delete the plugin from the dev site's Plugins screen.
- `bin/dev-guard.php` stops WordPress from deleting that checkout. The dev site runs a copy of it, as
  `wp-content/mu-plugins/oo-dev-guard.php`. Keep the two the same, and update both if the plugin's folder is renamed.
- Ask the maintainer whether the dev site is free before running the WordPress tests there. Its library, logs and
  settings are theirs. Tests that reach every image or log go through `guardSiteWide()`. `apiFetch` sends DELETE as POST
  with an override header, so a stub that only matches DELETE lets it through.
- Don't stop a running e2e test or edit files while one runs: it restores settings and removes its images at the end,
  and the site serves the files being edited.
- Never print credentials or the files that hold them.
- Ask before changing anything on the maintainer's other sites or servers.
- Never commit `notes/testing-feedback/testing_02.md`, paid plugins, or user sample photos (they contain GPS).
