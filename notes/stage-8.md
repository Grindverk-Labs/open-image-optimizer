# Stage 8: Beta Testing and UX Tuning (Detailed Plan)

Parent plan: `notes/implementation.md`, milestone 8 ("A Site Health info section testers can copy into reports;
rounds of 0.9.x zips with a task script, across Apache and nginx shared hosts, a CDN or page cache, a library of
5,000+ images, Safari and Firefox, a low-memory device, and editor and author roles; triage and fixes each round,
and UX tuning of first-run setup, wording, and the queue, bulk and log screens").

## Goal

Before 1.0, the plugin has been used by people other than its authors, on hosts, browsers and libraries the dev
site can't stand in for, and what they ran into is fixed. Before the first tester sees it, the parts we can test
ourselves (other browsers, a large library, slow devices) are tested, and the screens have had a UX review, so
testers' time goes to what only they can find.

## What the survey found

| Area | Today | Gap |
|---|---|---|
| Reports | No telemetry by design (no outbound requests) | A tester has no way to describe their setup except by hand. Site Health has only the backup-exposure test; no Info section. The browser's capability check (`src/runner/support.js`) is never recorded on the server |
| Browsers | Playwright runs Chromium only | Firefox and Safari (WebKit) are claimed through Baseline but never run: workers, WASM SIMD, Web Locks, BroadcastChannel, the compare modal |
| Scale | e2e libraries hold a few images | Nothing measures a 5,000-image library: starting "all supported", the Queue and Logs queries, the Media list column, widget polling, backup usage |
| Slow devices | No throttling anywhere | The adaptive pool and lease timeouts (about 2 min) are untested on a slow CPU or a slow upload |
| Hosts | Local (nginx) and `php -S` test sites | Apache `.htaccess` guards, IIS `web.config`, CDNs and page caches are untested; only real hosts cover them |
| UX | Built screen by screen over seven stages | No pass over the whole flow as a new user sees it: first-run setup, empty states, wording consistency, error messages, what happens after each action |
| Distribution | `bin/package` builds a zip | No release notes per build, no place for testers to get builds or report, no task script. The GitHub repository is private |
| Deferred items | Thumbnail regeneration, one MetaGuard filter, CSV export | Taken up only if testing shows a need (Q9) |

## Decisions

Approved 2026-11-06, with Q2, Q3 and Q5 as answered below.

| # | Case | Proposal |
|---|---|---|
| Q1 | Diagnostics | A Site Health **Info** section "Image Optimizer" (`debug_information`), included in "Copy site info to clipboard": plugin and schema version; settings (automatic, backups, quality, metadata mode and list sizes, limits, retention, capability mapping, uninstall choices); backup directory (default, constant or filter), its usage and the last exposure result; queue counts by status and the oldest queued job's age; bulk run status; log outcome counts for the last 30 days by reason; the server's image editors and PHP memory and upload limits. **Browser:** the runner posts its capability result (`supported`, `missing`, `hardwareConcurrency`, user agent) once per session to a new `POST /diagnostics/browser`, stored per user (user meta, last value only), and the section lists the current user's last browser. Nothing leaves the site; uninstall's "settings" choice removes the meta. |
| Q2 | Distribution and reports | **Decided:** the GitHub repository. Each round is a tagged GitHub prerelease (`v0.9.1`, ...) with the zip from `bin/package` and its changelog; until 1.0, reports are collected in a markdown file the maintainer keeps; GitHub issues (with a bug-report form asking for the Site Health info, steps and browser) start after 1.0. Volunteers without repository access get the zip directly. |
| Q3 | Testers and rounds | **Decided:** the maintainer tests most of the matrix in person: about 20 browser and OS combinations and at least four hosting setups. Volunteers, if found, cover the rest. Rounds of about a week; a round closes when its reports are triaged, and the next build follows the fixes. |
| Q4 | Our own pre-beta testing | Before round 1, in this repository: (a) Playwright **Firefox and WebKit projects** running the specs that need no destructive server setup (setup, media optimize and compare, queue, bulk, logs, worker, a11y); (b) a **5,000-image library** on a throwaway site from `bin/compat` (generated images of mixed formats and sizes, never user photos), timing bulk start, the Queue, Logs and Media list pages, widget polling and the backup usage recount, with query counts, and fixing any page over 1 s or query that scans without an index; (c) a **slow-device run**: Chromium with CPU throttling (6x) and a slow-3G-like upload, checking the pool backs off, leases don't expire mid-item and nothing fails that wouldn't otherwise. Findings are fixed before round 1. |
| Q5 | Tester matrix | Covered mostly by the maintainer (Q3); what remains goes to volunteers. What only real setups cover: Apache shared hosting (guards honored), nginx shared hosting (Site Health warns, the rule works), IIS if available; a CDN or page cache (does the purge hook help, does the notice make sense); Safari on macOS and iOS/iPadOS; Firefox; a low-memory laptop or Chromebook; an existing library of thousands of real images; editor and author accounts; multisite if a tester runs one. |
| Q6 | Task script | `docs/beta-testing.md` (shipped in the repository, not the zip): install and setup; upload a few images both ways (Media › Add New and the block editor); optimize one by hand and compare; restore it; bulk-optimize part of the library and leave the page mid-run; check the Logs; change a setting; delete the plugin with and without the uninstall choices on a staging copy. Each task says what to expect and what to report, and that backups exist but a staging copy is still the safe place. |
| Q7 | UX review | Before round 1, a walkthrough of every screen and state as a new administrator, an editor and an author, with screenshots, judged on: first-run setup (what to choose, what happens next), empty states, wording (one term per thing: "optimize", "backup", "original"), error and skip messages a non-developer understands, feedback after each action, and the admin-bar widget's visibility. The result is a list of proposed changes for your approval; approved ones are implemented with tests. After each round, the same for what testers report. |
| Q8 | Versions | Each round's build is 0.9.x (0.9.1 for round 1) with a changelog entry. Tags and prereleases are made only after you confirm each one. |
| Q9 | Deferred items | **One MetaGuard filter:** done in Q4 (b) only if the large-library timing shows the per-call cost matters. **Thumbnail regeneration** and **CSV export:** only if testers ask; otherwise they stay after 1.0. |
| Q10 | Exit criteria | Stage 8 ends when: the Q4 tests pass and are in `bin/check` (the large-library run stays manual and is recorded); the matrix in Q5 is covered by at least one tester each, or recorded as uncovered; the last round brings no new data-loss, lockout or broken-flow report; and every report is fixed, declined with a reason, or recorded for after 1.0. |

## Steps (one commit each)

1. Diagnostics: Site Health Info section and the browser report (Q1). PHPUnit for the section's fields and the
   endpoint (permissions, per-user storage, removal on uninstall); e2e that the report arrives.
2. Firefox and WebKit projects (Q4 a); fixes for what they find.
3. Large library (Q4 b): a `bin/compat` command that fills a site with generated images; measurements recorded in
   Outcome; fixes for what they find.
4. Slow device (Q4 c): a throttled e2e run, opt-in like the sample suites; fixes for what it finds.
5. UX review (Q7): screenshots and the proposed list, for approval (the list goes in this plan, not a commit of
   its own if nothing changes yet); then the approved changes with tests.
6. Beta kit (Q2, Q6): `docs/beta-testing.md`, version 0.9.1 and changelog (the issue form waits for 1.0).
7. Rounds: per round, the triage table in Outcome, then one branch per group of related requests
   (`fix/s8-<topic>`, off `feat/stage-8`), one commit per request, a pull request into `feat/stage-8` with a
   Copilot review; trivial fixes go straight onto `feat/stage-8`. The round ends with `feat/stage-8` merged into
   `main`, the next 0.9.x with `languages/open-optimizer.pot` regenerated (`bin/pot`) and committed in the version
   bump (group PRs leave it alone; `bin/package` regenerates it for every zip anyway), and its tag (after
   confirmation). One checkout, no worktrees: the dev site's symlink and shared test data allow one tested branch
   at a time.
8. Outcome: the matrix coverage, what was deferred and why.

Steps 1 to 6 happen before any tester sees the plugin; step 7 repeats.

## Verification

- `bin/check` (all), now with Firefox and WebKit, plus `OO_SAMPLE_IMAGES`, plus the opt-in throttled run.
- The large-library measurements before and after any fix.
- Each tester report traced to a fix, a decline or a recorded deferral.

## Out of scope

- **Stage 9:** WordPress.org assets, submission, the SVN deploy script, 1.0.0.
- **Stage 10:** server-side optimization.
- Telemetry of any kind: reports are copied by testers, never sent by the plugin.

## Outcome

### Step 1: diagnostics

Done as Q1, with these differences:

- **Server image editors and PHP limits** are not repeated in the section: WordPress's own "Media Handling" and
  "Server" sections, in the same copy, already list the editors, GD and Imagick, memory limit, upload and post
  sizes.
- **The last exposure result** is kept in a new option, `open_optimizer_backup_exposure` (status and time),
  written whenever the check runs (Site Health status tests, the settings screen). The Info section shows it
  rather than running a loopback request while the page renders. Uninstall removes it with the settings.
- **The backup directory's path** is in the section but marked private, so the copy leaves it out: its random
  folder name is what keeps backups unguessable on servers that ignore `.htaccess`.
- **The browser report** is a user option (per site on multisite). The user agent comes from the request header
  rather than the payload.

### Feedback batch 1, G1 (`fix/s8-settings-copy`)

Tracker: `notes/testing-feedback/testing_01-tracker.md`; copy: `testing_01-copy-draft.md`.

- **1.2 rename without a migration.** The approved draft said an upgrade moves the old data and the old constant
  keeps working. A first version did that (schema 6, the old constant and filter honored until 1.0, the old
  folder name kept for its nginx rule); it was removed after review, since no install exists besides the dev site,
  which was reset. Names changed outright: folder `open-optimizer-originals-<random>`, constant
  `OPEN_OPTIMIZER_ORIGINALS_DIR`, filter `open_optimizer_originals_dir`. The schema stays 5. 0.9.0 data is not
  carried over (changelog).
- **Upgrades also run on `rest_api_init`**: a runner tab left open across an update works through REST without
  loading an admin page.
- **Reasons renamed with the rest**: `no-original`, `original-missing`, `original-failed`. Error codes
  `open_optimizer_original_missing`, `open_optimizer_no_originals`.

### Feedback batch 1, G3 (`fix/s8-queue-page`)

- **3.4 "Cancel all my jobs"** is `POST /queue/cancel`: the user's active bulk run, then each of their own jobs
  (held, queued, running, paused). Unowned jobs ("Any administrator") are left alone, unlike the queue-wide pause,
  which covers them for managers. `GET /queue` returns `mine` (`jobs` outside bulk runs, `run`) for the count.
- **Strings not in the draft**: singular forms of D6 ("Cancel your %d unfinished job? ..."), and for a user whose
  only work is the bulk run, "Cancel your bulk optimization? Files already optimized stay optimized." (D6 would
  have read "your 0 unfinished jobs and your bulk optimization").
- **E2E stubs the cancel request**: it would reach every job of the dev site's administrator. The server side is
  covered by PHPUnit.


### Feedback batch 1, G4 (`fix/s8-bulk-page`)

- 4.2's notice (not in the draft, approved during the PR #11 review): "Original copies are off
  (Settings › Image Optimizer), so this run keeps no new ones. Images it optimizes for the first time
  can't be restored, and optimized images without an original copy are skipped, since they can only be
  optimized once." Turning copies off keeps the existing ones, which still restore and still feed
  re-optimization.
- E4's example changed to "adding a thumbnail size": WordPress finds missing sizes by name only, so
  changing the dimensions of a size an image already has creates nothing.
- PR #11 review: the Bulk page, the Media list action and the bulk REST routes now require the optimize
  capability as well as manage (`BulkPage::allowed()`). Only the runner processes a run, and it loads only
  for users who can optimize.

### Feedback batch 1, G5 (`fix/s8-logs`)

- 5.1: core applies a filter named after the per-page user option when it renders Screen Options, so
  `open_optimizer_logs_per_page` is now a documented hook. `LogsPage::per_page()` applies it too, so the
  field and the app agree, and keeps the result within 1 to 100. Values over 100 are saved as 100 rather
  than refused (core's field allows up to 999).
- 5.2: Diagnostics shows "N records, no age limit" for an age of 0.

### Feedback batch 1, G7 (`fix/s8-media-settings`)

- G1's text was rewritten before implementing (approved): the draft promised that Bulk Optimize creates
  changed sizes, but WordPress finds missing sizes by name only, so changed dimensions apply only to new
  uploads. The row now says so.
- The row is shown to users who can run bulk work (`BulkPage::allowed()`), not every manager, so its
  Bulk Optimize link always opens. `Setup::url()` was added for its settings link.

### Step 2: Firefox and WebKit (`feat/s8-browsers`, 2026-11-17)

Playwright 1.64.1 with Firefox 157.0 and WebKit 27.2. Both run every spec except upload-baseline (opt-in
samples) and multisite; 160 passed, 8 skipped (sample-photo tests).

- **Opt-in, as approved:** `OO_BROWSERS=all` adds the two projects; `bin/check` stays Chromium only (about 7
  minutes, against about 25 with all three).
- **`.local` hosts:** Firefox waited 35 s on its first request to `oio.local` in every context and WebKit
  never reached it, while curl and Node resolve it at once. The projects go through a proxy started by
  global setup (`tests/e2e/site-proxy.mjs`) that forwards http and https only to the site's host.
- **Block-editor uploads:** WordPress 7.1 sends `Document-Isolation-Policy` only to Chromium 137+
  (`wp_start_cross_origin_isolation_output_buffer()`), so elsewhere there is no SharedArrayBuffer and the
  server makes the sizes during the upload (context `create`, no finalize). `uploadBlockEditor()` waits for
  the path the browser took; our queueing works on both.
- **Safari is 20-30x slower at optimizing.** Same codec worker, one worker, codecs loaded, per run:

  | File | Chrome 157 | Firefox 157 | Safari 27.2 (and Playwright WebKit) |
  |---|---|---|---|
  | photo.jpg (1600x900) | ~190 ms | ~250 ms | ~5,500-5,900 ms |
  | photo.webp | ~155 ms | ~165 ms | ~4,300 ms |
  | photo.png | ~2,900 ms | ~2,900 ms | ~38,000-39,000 ms |

  It is the codecs themselves (MozJPEG decode 430 ms against 20, encode 5,020 against 170), not our
  pipeline, codec loading, the JIT tiers, memory access or headless mode: plain WebAssembly loops run at
  Chrome's speed in WebKit. No matching report in WebKit Bugzilla, jSquash or Squoosh. Nothing fails:
  leases are renewed by the heartbeat and the runner has no per-item time limit. Decided (2026-11-17): a
  warning on the Bulk Optimize page for WebKit-only engines (Safari and every iOS/iPadOS browser,
  `slowEngine()` in `src/runner/support.js`) and the readme FAQ. Single images and uploads are unchanged.

### Step 3: large library (pre-audit plan step 4, `pre-audit/large-library`, 2026-11-30)

- **Setup:** a throwaway current WordPress (7.1.5) single site from `bin/compat setup <dir> current`, filled with
  `bin/compat fill` (generated JPEGs and one PNG in five, 800 to 3000 pixels wide, some over the 2560 threshold;
  about 0.33 MB per image with its sizes; 1,000 images in 10 minutes, 10,000 in 55 with three batches at once).
  Server side: `tests/perf/large-library.php` (start, prepare every image, REST timings, cancel); browser:
  `tests/perf/bulk-throughput.mjs` (the Bulk page open on a run for five minutes, headless Chromium).
- **1,000 images:** a bulk run over every image starts in 0.04 s; preparing them all (40 advance requests) takes
  7.5 to 9.4 s, about 9 ms an image, the slowest request 0.27 s, peak memory 19 MB, with WebP copies off, on, or
  on with every file already optimized (the copy-only path: 5,600 copy-only files). Bulk, queue and log REST
  responses under 20 ms and 1 KB (the log's first page 41 KB). Browser: 82 images and 473 files a minute with
  copies on (2,289 copies in five minutes); the copy-only path finished all 1,000 images (3,307 copies) within
  the five minutes.
- **10,000 images, before the fix:** preparing took 382 s, 38 ms an image: `SharedFiles::others()` scanned every
  `_wp_attached_file` row (meta values have no index) twice per image, so a run's preparation grew with the
  square of the library. **Fixed:** while a bulk advance prepares its images, `SharedFiles::batch()` lists the
  files more than one attachment stores in one scan (32 ms at 10,000) and looks up only those, and attachments
  whose stored file differs from what filters report (Real Media Library shortcuts). After: 90 s, 9 ms an
  image, as at 1,000; the slowest request 0.6 s.
- **Cancelling** a run with every image prepared took 44 s at 10,000: each job's completion counted the whole
  run's images. `maybe_finish()` now returns at once for a run no longer active: 21 s for 9,000 prepared jobs.
  A real run prepares only a few images ahead of the runner (it asks for more below twice its concurrency), so a
  cancel ends tens of jobs, not thousands.
- **Browser at 10,000:** 354 files a minute in a run that also skipped 1,000 already optimized images; no
  slowdown from the library size. REST responses stay under 80 ms.
- **Rows:** each run keeps a row per image in `oo_bulk_items` and a row per file in `oo_job_items` (about 5,800
  per 1,000 images with copies on); cancelled runs keep theirs until log retention prunes them.

