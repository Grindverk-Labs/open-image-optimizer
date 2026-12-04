# Pre-audit cleanup

Started 2026-11-30. The last push before the plugin goes to the team for a code audit and possible refactor
(`notes/refactor/`). Goal: a complete, verified, tagged 1.0 candidate, so the auditors review code that stops
moving.

## Decisions (the user's, 2026-11-30)

1. **One collector branch**, `chore/pre-audit`, off main. Each step below gets its own branch off the collector,
   `pre-audit/<topic>`, and a PR into the collector (Copilot requested, except docs-only). Claude merges a step PR
   into the collector once `bin/check` passes, so later steps build on it. Copilot findings wait for the user, in
   `/pr-feedback` batches, and are fixed on the collector. Only the user merges into main.
2. **Worktrees and sub-agents are allowed** for this push (the usual rule is one checkout). Step 1 makes the
   tooling safe for it.
3. **Max image size is built before the audit**: plan first, then build, following
   `notes/max-image-size-findings.md` and the answers M1-M4. New decisions become defaults, listed for the user's
   review at the release pause.
4. **The bulk retry cost gets fixed**: a WebP copy that wasn't smaller is retried on every later bulk run today.
5. **Stage 8 step 3 (large library) is done here**; step 4 (slow device) waits for the beta.
6. **Releases pause the work**: when a release zip is ready for the user's remote servers, Claude stops and says
   so. Tags only after the user confirms.
7. **AVIF stays after 1.0** (`notes/plans/one-point-after-plan.md`).

## What can run at the same time

Today only one thing can be tested at a time: the dev site (`oio.local`) serves the plugin through a symlink to
the main checkout, PHPUnit and e2e share its uploads folder, both PHPUnit runs share the `local_tests` database,
and `bin/compat` uses fixed ports and database names. After step 1 there are three lanes:

| Lane | Where | Runs |
|---|---|---|
| Dev site | The main checkout (`oio.local`) | Steps whose e2e needs the dev site (HTTPS block editor, the real-photo suites) |
| Compat sites | A worktree with its own `bin/compat` sites | 6.6 and multisite runs of a pinned commit; the large library; e2e of a worktree's branch |
| Read-only | A sub-agent, no test runs | The audit brief draft, code reading |

Inside one `bin/check`, independent checks also run at once (step 1), and PHPUnit gets its own database and
uploads folder per run, so two checkouts can run PHPUnit together.

## Steps

### 1. Tooling for parallel work (first; blocks the compat lane)

- **PHPUnit isolation:** each run uses its own database (`WP_TESTS_DB_NAME`, derived from the checkout and
  single/multisite) and its own uploads base folder (an `upload_dir` filter in the bootstrap), so the two
  PHPUnit runs, a worktree's runs and the dev site's e2e never touch each other's files. Tests keep deleting
  only what they create.
- **`bin/check` in parallel:** `phpunit`, `phpunit-ms` and the static checks run at once; `build` then
  `playwright` after them. The output stays one line per check, in the same order. `OO_CHECK_SERIAL=1` keeps
  today's behavior.
- **Worktrees:** `bin/check` finds Local's `.envrc` and the WordPress path from the main checkout when run in a
  worktree (`git rev-parse --git-common-dir`), or from `OO_ENVRC` / `WP_TESTS_ABSPATH`.
- **`bin/compat` per directory:** ports and database names come from the site directory, so two sets of compat
  sites can run at once; a `current` single site joins `oldest` and `multisite`; the Playwright site proxy port
  can be set (`OO_PROXY_PORT`).
- **CLAUDE.md:** a "Parallel work" section: which lane a task belongs to, and that a worktree's e2e runs on its
  own compat sites, never on the dev site.
- Verified by running PHPUnit in two checkouts at once and two compat site sets at once.

### 2. Verify the merged output formats work (compat and dev lanes at once)

- Dev lane: `OO_BROWSERS=all bin/check` on the collector; then `OO_SAMPLE_IMAGES` and `OO_LARGE_IMAGES` with WebP
  copies on (also a data point for the copies' default quality, 80).
- Compat lane: `bin/compat test` on 6.6 and multisite, from a worktree pinned to the same commit.
- Fixes, each on its own step branch. Not covered, recorded for the auditors: WP Offload Media with copies on a
  real S3 bucket (the test bucket is gone; the readme documents the behavior).

### 3. Bulk retry cost (dev lane)

- Record, per file and copy format, that a copy wasn't smaller, with the file's checksum and the copy's quality.
  Bulk skips such files until the file, the setting's quality or the formats change. Delivery, the panel, the
  Logs page and uninstall ignore or remove the record as for copies.
- PHPUnit for the record and its lifecycle; the bulk e2e checks that a second run makes no copy-only items.

### 4. Large library (compat lane, stage 8 step 3)

- `bin/compat fill <dir> <site> <count>`: generated JPEGs and PNGs of mixed sizes, imported with wp-cli.
- Measure with WebP copies off and on, at 1,000 and 10,000 images: bulk prepare and run time, scanner and Logs
  page response times, queue throughput, REST payload sizes, PHP memory peaks, database rows. Results in
  `notes/stage-8.md` Outcome; fixes on step branches.

### 5. Release 0.9.7 (pause)

- Collector into main (the user merges), then `release/0.9.7`: changelog (output formats #59-#62 and steps 2-4),
  `languages/open-optimizer.pot` regenerated, `bin/package` zip.
- **Pause:** the user installs the zip on their remote servers. Tag `v0.9.7` and the GitHub pre-release after they
  confirm. Work on step 6 continues meanwhile, on the collector, since it doesn't touch the release.

### 6. Max image size (dev lane; plan then build)

- `notes/max-image-size.md`: option 1 of the findings. A setting for the largest size WordPress serves
  (`big_image_size_threshold`: WordPress's 2560, another value, or off), and an opt-in "Don't keep the full-size
  upload" that deletes `original_image` once WordPress has made the `-scaled` file (M1 disk space, M3 opt-in
  like Imsanity). To check while planning: which core features read `original_image`, how Open Image Optimizer's
  originals of it behave, and whether 7.1's client-side processing reads the filtered threshold.
- Then the steps that plan lists, each with tests, docs and the constraint wording ("never resizes") updated in
  CLAUDE.md and the project definition.
- **Changed before 0.9.8:** only the size setting ships. Deleting the full-size upload was removed and waits for a
  later release (`notes/tools-page.md`).

### 7. Audit brief (read-only lane, drafted early, finished last)

- `notes/audit-brief.md`: how the parts fit (PHP namespaces, JS entry points, worker pipeline, REST routes, data
  stored); the deliberate decisions an auditor shouldn't "fix" (browser-only encoding, no outbound HTTP, copies
  only beside files, announcements); known issues and untested areas; the largest files as starting points; how
  to run the checks.
- A sub-agent drafts it from the code and notes while steps 2-6 run; Claude finishes it after step 6.

### 8. Release 0.9.8, the audit baseline (pause)

- As step 5, with max image size and the brief. **Pause** for the user's servers and the tag. Then the hand-off.

## Order

1 first. Then 2 and 4 start together (dev and compat lanes) with 7's draft (read-only lane); 3 follows 2 in the
dev lane. 5 when 2 and 3 are merged into the collector; 4's fixes join it if ready, or 0.9.8 if not. 6 after 5's pause starts. 7 finished after 6, then 8.

## Outcome

- **Baseline (2026-11-30, before step 1):** `bin/check` one check at a time: PHPUnit 264 s, multisite 265 s,
  Playwright 707 s, the rest under 50 s; about 21 minutes in all.
- **Audit brief draft** (read-only agent, in the scratchpad until step 7). Its "to verify" items, checked in step 2:
  - the readme says the plugin needs WebAssembly SIMD and module workers; `src/runner/support.js` checks only
    Worker, WebAssembly and fetch, and `src/runner/worker-client.js` starts a classic worker;
  - `notes/implementation.md`'s file layout is out of date (files that no longer exist, Composer autoload);
  - `MediaController::can_cancel_job` checks only `may_run()`, `QueueController::can_change_job` also the
    optimize capability;
  - an empty catch in `src/metadata/index.js` drops an Ultra HDR gain map that fails to carry over: is it logged?
- **Step 1 (PR #64, merged into the collector):** the full `bin/check` takes about 12 minutes (from 21). Overlaps
  found and fixed on the way: two tests used fixed temporary names (both PHPUnit modes then raced); e2e's hook
  recorder in the site's mu-plugins was loaded by PHPUnit when they overlapped; a worktree's longer uploads folder
  name pushed upload URLs over core's 255 characters; the script translations test needs the plugin inside the
  plugins folder (skipped in worktrees). Seen once under a four-way overlap and not again: `progress.spec` (strip
  still visible after the batch) and `compare.spec` zoom; both pass alone.
- **Step 2, WordPress 6.6** (compat sites from a worktree, at b800698): 100 passed, 5 failed.
  - Disabled buttons lost focus: 6.6's Button reads `__experimentalIsFocusable`, not `accessibleWhenDisabled`
    (read from 6.7). The plugin's fallbacks (focus to the image or the result) worked, but the intended behavior
    is that focus stays. Default chosen (approved by the user 2026-11-30): `FOCUSABLE_WHEN_DISABLED` (`src/admin/common/focusable.js`) passes both;
    7.1 maps the old prop to the new one without a deprecation notice. Drop the old prop once 6.7 is the oldest.
  - WordPress scales large PNGs only from 6.8 (6.6 and 6.7 skip them, core #48736): the PNG case of
    `large-images.spec` skips there (new `wpAtLeast()` in tests/e2e/wp.mjs). **Matters for step 6:** a size
    threshold does nothing to PNGs on 6.6 and 6.7.
  - Test bugs: `compare-formats.spec` read the settings option (absent on a fresh site; now `Settings::get()`),
    and its `/quality` stub was a URL glob that misses `?rest_route=` URLs (plain permalinks, as on the compat
    sites); now matched on the decoded URL like the other specs.
- **Step 2, multisite** (current WordPress): 116 passed, 1 failed (the same settings-option test bug).
- **Audit brief items checked:** the readme overstated the browser needs (fixed: Web Workers and WebAssembly;
  SIMD is optional, workers are classic); `can_cancel_job` lets a job's owner cancel it without the optimize
  capability, kept (stopping your own work is harmless); the gain-map catch is fine: the fallback records
  `dropped: gain-map` and the note "HDR gain map removed"; `notes/implementation.md` is out of date (step 7 marks
  it historical in the brief).
- **Step 3, bulk retry cost** (`pre-audit/copy-retry`): a copy made but not kept (not smaller than the file) is
  recorded in the image's state, apart from its copies: `declined[key][format] = { reason, source_sha1,
  settings_hash, at }`, with the file as served (just written, or as leased) and the job's settings hash (it
  covers the qualities, metadata and PNG choices, and lossless copies have no quality). A bulk run leaves the
  file out while both still match; a copy kept later clears the entry; an entry that no longer matches is
  ignored and overwritten. Delivery, usage and deletion never read it; complete removal deletes it with the
  rest of the meta. **Deviation:** PHPUnit only, no bulk e2e: a WebP copy reliably not smaller in a bulk run
  needs fragile quality settings, and the runner side didn't change.
- **Step 4, large library** (`pre-audit/large-library`): tooling (`bin/compat fill`, `tests/perf/`) and
  measurements at 1,000 and 10,000 images, recorded in `notes/stage-8.md` (step 3). Two fixes: bulk preparation
  grew with the square of the library (one unindexed shared-file lookup per image, twice); now one scan per
  advance, 9 ms an image at 10,000 as at 1,000. Cancelling a fully prepared run counted the run once per job;
  now skipped for a run no longer active.
- **Step 6, max image size** (`pre-audit/max-size`): built as planned in `notes/max-image-size.md` (its Outcome
  lists the deviations): the Large images card, `MaxSize` (threshold filter), readme FAQ, Site Health field,
  constraint wording in CLAUDE.md and the project definition. It also built the deletion of full-size uploads
  (`FullSize`, REST `/full-size`), which was removed before 0.9.8 (#86, `notes/tools-page.md`).
- **Step 7, audit brief:** `notes/audit-brief.md`, drafted by a read-only agent during steps 2 to 6 and brought
  up to date after step 6: the architecture map, deliberate decisions, known issues (with what this push fixed),
  hotspots, tests and tooling, and an index of the notes.
- **Step 8, release 0.9.8** (`pre-audit/release-0.9.8`): the second testing round (`notes/testing-feedback/testing_02-*`,
  PRs #73 to #78) went in first, as decided 2026-12-01. The audit brief is brought up to date (schema 8, "WebP
  versions" on screen and in hooks while the code keeps `copies`, the S3 check, test counts). Regenerating the POT
  warned that two shared strings (`%1$s, %2$s` and `%1$s (−%2$s)`) had different translator comments in each
  place; each now has one comment that fits every use. Checks on the release commit's code: `OO_BROWSERS=all
  bin/check` passed except one Chromium e2e failure, `progress.spec` "Add New, then a summary" (the strip still
  shown on a page loaded after the batch), the flake seen in step 1, again while the compat run shared the
  machine; it passed 4 of 4 alone and in Firefox and WebKit. PHPUnit 366 (single site and multisite), Vitest
  237, Playwright 389 passed and 19 skipped in three browsers. Compat sites at 59f81fd: WordPress 6.6 124 passed,
  17 skipped; multisite 129 passed, 12 skipped.
- **Step 8, the maintainer's server check of 0.9.8** (2026-12-02, Firefox, WordPress 7.1.5, over 0.9.7's data):
  "Compare with original…" showed only the file on disk, without its WebP version, and offered the JPEG / WebP
  choice only after a quality change started an encode; the choice then appeared above the slider and moved the
  window. Just after making a WebP version there, it couldn't be seen in the window that made it (C4 in
  `notes/testing-feedback/testing_02-triage-0.9.7.md` had compared the file alone). Decided: in 0.9.8, comparing
  starts on the file and its versions on disk. `GET /media/{id}/file` takes `format=webp` (only a version the
  file's record lists, on disk); the panel loads it with the file and the original and describes it as a worker
  report would, so the window has both outputs from the start. `compare-formats.spec` "comparing an optimized image
  starts on its file and WebP version on disk" replaces the test of the old behavior and failed on it. Also
  found there (#83): in the media window the panel's field overflowed its row by 2px (WordPress's 1px field
  margin on a field widened to 100%), and the row clips, so a button at the start of a line lost its left border
  and focus ring; the field now has no margin and padding for the focus ring.
- **Copilot review of #84** (handled 2026-12-03 with `/pr-feedback`, before 0.9.8 was tagged): accepted. A version
  whose record doesn't say how it was encoded was called lossless in the compare window. The plugin's encoder
  always reports it, so only another client's report could leave it out. The label now leaves it out, and so does
  the line under the choice (the suggested fix alone would have made it "Not encoded").

