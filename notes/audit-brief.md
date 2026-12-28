# Open Image Optimizer: audit brief

> **Out of date: this describes 0.9.9.** Checked on 2026-12-27. The reasons in section 3 are still worth reading before
> changing something. For names, line numbers, counts and routes, read the code. What has changed most:
>
> - **Renamed:** `Media\Copies` is `Media\Versions`, `StatusPresenter` is `PanelStatus`, `Replace/Replacer.php` is
>   `Media/Replacer.php`, and the `/copies` routes are `/versions`.
> - **Moved:** everything about other plugins is in `includes/Integrations/`, one class each, listed in `Registry`. It
>   replaces `Media\Offload`, `Media\Caches` and `Originals\Scanners`.
> - **New:** `Media/FilePolicy.php` (which files may be replaced, restored or deleted), `Media/FileStore.php` (every
>   write to image files) and `Install/Migrations.php` (changes to stored data, `notes/upgrades.md`).

Written 2026-11-30 and 2026-12-01 (pre-audit plan, step 7) from branch `chore/pre-audit`: version 0.9.7 plus max
image size (pre-audit step 6); updated 2026-12-02 for version 0.9.8, which adds the second testing round's changes
(`notes/testing-feedback/testing_02-*.md`), and 2026-12-04 for how 0.9.9 sends WebP versions (`notes/delivery-fixes.md`).
Drafted by reading the code and the notes, then brought up to date with what the
pre-audit steps found and changed. Line counts come from `wc -l`; test counts from the last `bin/check` runs.
The team's process for the audit is in `notes/refactor/refactor.md` and `notes/refactor/refactor-ai.md`;
this brief is the map they start from.

## 1. Purpose and scope

Open Image Optimizer makes Media Library JPEG, PNG and WebP files smaller without a server image library, an
account or an outside service. The server lists the files to optimize as jobs; a runner in the administrator's
browser (any wp-admin page) leases them over REST, re-encodes each file in a Web Worker with bundled WebAssembly
codecs, and posts the result back. The server checks the result, keeps a byte-for-byte original, and writes the
new file over the old one at the same path. Optionally it also writes a WebP copy beside each JPEG and PNG
(`photo.jpg.webp`) and points the images on the front end to it. New uploads are queued
automatically once setup is confirmed; single images are optimized from the Media panel (with a before/after
preview); a bulk run covers the library and can first generate missing image sizes. Logs, retention, restore,
and uninstall choices complete it (`notes/project-definition.md`, `readme.txt`).

**Names:** screens, the readme and the hooks call the WebP files "WebP versions" (renamed from "copies" in 0.9.8,
`notes/testing-feedback/testing_02-versions.md`). The code, REST routes, post meta and table columns still say
`copies` (`Media\Copies`, `/copies`, `copies_made`); "original copies" are the originals kept for Restore.

Supported versions (`open-optimizer.php` header, `readme.txt`, `notes/project-definition.md`):
- WordPress 6.6 and later (tested up to 7.1); PHP 8.0 and later (`composer.json` pins platform PHP 8.0.30).
- Multisite: per-site tables, settings, queue, log and originals folder (`Install/Installer.php`).
- Browsers: APIs limited to Baseline Widely Available (`browserslist` in `package.json`).

Hard constraints (`AGENTS.md` Constraints, `notes/project-definition.md`):
- Images are only optimized in the browser (WASM in Web Workers). No server-side encoding.
- No outbound HTTP. The one exception is the Site Health loopback probe to the site itself
  (`OriginalStore::local_get()`, `includes/Originals/OriginalStore.php:951`).
- A file is rewritten in its own format at the same path: smaller, identical dimensions. Other formats are only
  separate copies beside the file; a file's name, format and URL never change.
- The plugin never resizes. WordPress scales uploads over its big image threshold, which the plugin may set.
- PHP 8.0 compatible; WordPress Coding Standards; PHPStan level 6.
- Text domain `open-optimizer`; hooks prefixed `open_optimizer_` and documented in `docs/hooks.md`.
- Accessibility: WCAG 2.2 AA for the admin UI; screen reader announcement rules in `AGENTS.md`.

## 2. Architecture map

### 2.1 PHP (`includes/`, namespace `OpenOptimizer\`, 51 files, 11,671 lines)

Loading: `open-optimizer.php` registers its own PSR-4 style `spl_autoload_register` (no Composer autoload at
runtime; `vendor/` is dev-only and left out of the zip by `.distignore`). It registers `Originals\Scanners`
before `plugins_loaded` (Media Cleaner reads its exclusions early), then `Plugin::boot()` on `plugins_loaded`.
`uninstall.php` loads the main file and calls `Install\Uninstaller::run()`.

Root
- `Plugin`: wires every service to hooks; `on_delete_post()` runs deletion handlers for attachments turned into
  another post type (Media Cleaner's trash).
- `Capabilities`: maps meta caps `open_optimizer_manage`, `_optimize`, `_view_all_logs` to native caps
  (settings + `open_optimizer_capability_map`); `optimize` with an attachment ID also requires `edit_post`.

Install, Settings, Log
- `Install\Installer`: dbDelta schema (version 8), activation, multisite site init/drop, upgrade on `admin_init`
  and `rest_api_init`.
- `Install\Uninstaller`: applies the uninstall choices per site (keep, delete or restore originals; remove
  settings, logs, queue, records).
- `Settings\Settings`: the single option, defaults, merge, sanitize, `open_optimizer_settings` filter.
- `Log\Logger`: writes one `oo_log` row per attachment per job (per-file JSON), and bulk skip rows.
- `Log\LogRepository`: queries with the own/all visibility rule, delete all, prune, decode.
- `Log\Retention`: daily WP-Cron prune by age and count.

Media (files and per-attachment state)
- `Media\FileSet`: resolves an attachment into its files (full, sizes, `original_image`), keyed by uploads-relative
  path, with eligibility, fingerprints and recorded copies.
- `Media\State`: reads and writes the `_open_optimizer` and `_open_optimizer_originals` post meta.
- `Media\Support`: supported MIME types, animation detection (PNG acTL, WebP ANIM), size limits.
- `Media\Disk`: atomic replace (temp file + rename), `filesize` upkeep in attachment metadata, cache purge hook.
- `Media\Copies`: WebP copies beside files: targets, settle and accept, delete, usage, rename. A copy made but not
  kept (not smaller) is recorded as `declined` so bulk doesn't make it again for the same file and settings.
- `Media\MaxSize`: the `big_image_size_threshold` filter from the settings.
- `Media\MetaGuard`: puts listed attachment-meta keys back after the plugin's own metadata writes.
- `Media\RescaleGuard`: removes LiteSpeed Cache's rescale filter during the plugin's metadata saves.
- `Media\SharedFiles`: owner and heir among attachments that share one file (Polylang, duplicators). The lookup
  reads an unindexed meta value; `batch()` replaces it with one scan per bulk advance (pre-audit step 4).
- `Media\Offload`: WP Offload Media integration (defer uploads and local-file removal while a job is open).
- `Media\Caches`: purges Super Page Cache by URL on `open_optimizer_purge_cache`.

Originals
- `Originals\OriginalStore`: the originals folder (location, suffix, guards, constant/filter override), keep,
  restore, reconcile renamed files, purge, forget a file, usage, unreferenced scan, HTTP exposure probe,
  nginx rule text.
- `Originals\RestoreAll`: restores every restorable image in batches (tools page and uninstall).
- `Originals\StaleGuard`: drops originals and records of a file WordPress rewrote (regeneration, WP-CLI).
- `Originals\Scanners`: keeps Media Cleaner and Media Sync out of the originals folder.

Queue, Bulk, Replace
- `Queue\JobRepository`: `oo_jobs` and `oo_job_items` SQL: create, claim, renew, release, transitions, listings.
- `Queue\JobService`: job lifecycle: start, authorize, claim, record results (with retry once), pause, resume,
  cancel, release held, set quality, take over, finish and log.
- `Queue\Lock`: per-attachment and keyed MySQL named locks (`GET_LOCK`).
- `Queue\Progress`: a user's queue progress in images, for the widget and Media pages.
- `Queue\UploadHook`: queues a priority-1 job for new uploads on both upload pipelines (`notes/upload-baseline.md`).
- `Bulk\BulkRepository`: `oo_bulk_runs` and `oo_bulk_items` SQL.
- `Bulk\BulkService`: start, advance (turn waiting images into jobs just in time), pause, resume, cancel, take
  over, finish.
- `Bulk\Regenerator`: generates missing sizes with `wp_update_image_subsizes()` under MetaGuard and RescaleGuard.
- `Replace\Replacer`: validates an uploaded optimized file (fingerprint, eligibility, MIME, dimensions, not
  animated, smaller), keeps the original, writes atomically, records state.

Front, Admin, Rest
- `Front\Delivery`: points `<img>` tags of attachments to their WebP copies, and prints the script that loads the JPEG or
  PNG where a copy can't be shown.
- `Admin\Runner`: loads the runner bundle on every admin page for optimizers; admin bar node; Heartbeat summary.
- `Admin\Setup` (Settings > Image Optimizer), `ToolsPage` (Tools > Image Optimizer: actions on existing images), `QueuePage`, `BulkPage`, `LogsPage` (Media submenu pages),
  `MediaIntegration` (list column, modal field, meta box, cache notice), `MediaSettings` (row under Settings >
  Media), `Assets` (enqueue helper, worker URL), `SiteHealth` (tests), `Diagnostics` (Site Health Info section,
  browser report).
- `Rest\*Controller`: routes below. `Rest\FileResponse`: binary response streamed via `rest_pre_serve_request`.

### 2.2 JavaScript (`src/`, 64 `.js` files, 12,895 lines outside the codecs; 7 `.scss` files)

Entry points (`webpack.config.js`, two builds):
- Admin build (extends `@wordpress/scripts`): `setup`, `media`, `runner`, `queue`, `bulk`, `logs`
  (`src/admin/<name>/index.js`).
- Worker build (`target: 'webworker'`): `optimize-worker` (`src/worker/optimize.worker.js`); codec `.wasm` files
  are copied to `build/codecs/` from `src/codecs/manifest.json` and compiled at runtime from the plugin URL.

Main modules:
- `src/admin/runner/`: the runner on every admin page (`index.js`), admin bar widget, progress strip, run summary.
- `src/runner/`: `leader.js` (one tab per site and user: Web Locks, or a `localStorage` lease on http),
  `queue-runner.js` (claim, pool, heartbeat, release), `item.js` (fetch source, optimize, post result),
  `pool.js` (workers with a pixel budget), `controller.js` (adaptive worker count, pure state machine),
  `api.js` (REST client), `worker-client.js`, `preview.js`, `support.js`, `report.js`.
- `src/worker/pipeline.js`: `optimize()`, the per-file pipeline; `optimize.worker.js` wraps it.
- `src/codecs/`: jSquash MozJPEG, WebP (SIMD encoder when available), PNG decode, OxiPNG, libimagequant.
- `src/formats/`: byte-level JPEG, PNG, WebP parsers and writers; `inspect()` identifies a file from its bytes.
- `src/metadata/`: policy (modes, whitelist), EXIF, XMP, IPTC, ICC, Ultra HDR gain map, retarget to WebP, write.
- `src/admin/media/`: optimization panel, compare modal and view (`compare/`), shared queue poll, text helpers.
- `src/admin/setup/`, `queue/`, `bulk/`, `logs/`, `common/`: the other screens and shared bits.

### 2.3 Worker pipeline (`src/worker/pipeline.js`)

Per file, in the worker: size limit (bytes) -> `inspect()` (format, dimensions, animated, CMYK, megapixels) ->
skip unsupported, animated, CMYK, over megapixels -> encode in the same format (JPEG MozJPEG at `quality.jpeg`;
WebP lossy or kept lossless; PNG OxiPNG lossless or libimagequant when `pngLossy`) -> `carryMetadata()`
(collect per policy, filter, write into the new container; Orientation always kept; gain map kept when its
MPF index checks out) -> `inspect()` the output again (same format and dimensions, else `verify-failed`) ->
if `targets` asks for WebP and the file is JPEG or PNG, `makeCopy()` decodes once and encodes WebP from pixels,
skipped for gain maps, EXIF orientation other than 1, sides over 16,383 px, or not smaller than the file served
-> outcome `optimized` only if smaller than the source, else `skipped/not-smaller`. With `copiesOnly` (bulk),
only the copies are made, measured against `servedBytes`. The decoders keep stored pixel order; orientation is
carried as the EXIF tag (`notes/implementation.md`, Orientation).

### 2.4 Queue model

- Job (`oo_jobs`): one attachment, `type` upload | manual | bulk with priority 1 | 2 | 3
  (`JobRepository::PRIORITY`), `owner_id` (0 = any manager), options JSON (worker options, `targets`,
  `copiesOnly`). Statuses: `held` (a preview, not claimable) -> `queued` -> `running` <-> `paused` -> `done` |
  `cancelled` (`JobRepository` docblock).
- Item (`oo_job_items`): one file, with fingerprint, `attempts`, lease owner, token and expiry, result JSON.
  A failed item is re-queued once unless its reason is final (`JobService::FINAL_REASONS`).
- Leases: `POST /queue/claim` leases up to 8 items ordered by priority, job, item with one random token per
  claim; default 120 s (`open_optimizer_lease_seconds`, minimum 45), renewed by the runner's heartbeat every
  30 s. A result is accepted while its token matches; takeover or reclaim rotates the token
  (`notes/stage-4.md` Outcome).
- Held previews: a preview holds its job; the compare view renews the lease; held jobs with no live lease and
  unchanged for 15 minutes are cancelled (`JobService::HELD_SECONDS`).
- Runner: the leader tab claims as many items as the pool has room for; the pool grows from 1 worker toward
  `min(cores - 1, 4)` while throughput (megapixels per second) improves (`src/runner/controller.js`). Other tabs
  mirror state over BroadcastChannel. Heartbeat tells an idle runner about new work.
- Concurrency guards: per-attachment MySQL named lock around start, record, cancel, restore and purge
  (`Queue\Lock`); conditional UPDATEs for claims and transitions.

### 2.5 Bulk model

- Run (`oo_bulk_runs`): owner, `scope` (all or selected), options, totals (`files_done`, `files_skipped`,
  `files_failed`, `bytes_saved`, `source_bytes`, `copies_made`, `copies_saved`). Statuses: `starting` (invisible until listed) -> `running` <->
  `paused` -> `done` | `cancelled`.
- Image (`oo_bulk_items`): `waiting` -> `preparing` -> `queued` (has a job) -> `done` | `skipped` | `cancelled`.
- Starting lists the images only. The owner's runner calls `POST /bulk/advance`, which turns the next images
  (at most 25, time-limited by `open_optimizer_bulk_advance_seconds`) into ordinary per-attachment jobs at
  priority 3, generating missing sizes first when asked. Jobs are made just in time because creating one hashes
  every file (`BulkService` docblock). Files already optimized with the current settings hash are left out;
  files missing a requested copy get a copy-only item (`JobService::misses_copies()`), unless that copy was
  declined before for the same file and settings. The runner asks for more only while fewer than twice its
  concurrency are claimable, so a run has a few prepared jobs at a time, not the whole library.

### 2.6 REST routes (namespace `open-optimizer/v1`)

| Method | Path | Permission callback | Controller method |
|---|---|---|---|
| GET, POST/PUT/PATCH | `/settings` | `SettingsController::can_manage` | `get_settings`, `update_settings` |
| POST | `/setup` | `SettingsController::can_manage` | `complete_setup` |
| GET | `/media/{id}` | `MediaController::can_optimize` | `get_media` |
| POST | `/media/{id}/jobs` | `can_optimize` | `create_job` |
| POST | `/media/{id}/restore` | `can_optimize` | `restore` |
| DELETE | `/media/{id}/originals` | `MediaController::can_manage` | `purge` |
| GET | `/media/{id}/file` | `can_optimize` | `get_file` |
| GET | `/items/{id}/source` | `can_work_on_item` | `get_source` |
| POST | `/items/{id}/result` | `can_work_on_item` | `post_result` |
| POST | `/jobs/{id}/cancel` | `can_cancel_job` | `cancel_job` |
| DELETE | `/originals` | `can_manage` | `purge_all` |
| POST | `/originals/restore` | `can_manage` | `restore_all` |
| GET | `/originals/usage` | `can_manage` | `usage` |
| GET, DELETE | `/copies` | `can_manage` | `copies_usage`, `delete_copies` |
| GET | `/queue` | `QueueController::can_list` | `get_queue` |
| POST | `/queue/pause`, `/queue/resume` | `can_run` | `queue_action` |
| POST | `/queue/cancel` | `can_run` | `cancel_mine` |
| POST | `/queue/claim`, `/queue/heartbeat`, `/queue/release` | `can_run` | `claim`, `heartbeat`, `release` |
| POST | `/jobs/{id}/pause`, `/resume`, `/release` | `can_change_job` | `job_action` |
| POST | `/jobs/{id}/quality` | `can_change_job` | `set_quality` |
| POST | `/jobs/{id}/takeover` | `can_take_over` | `job_action` |
| POST | `/items/{id}/claim` | `can_claim_item` | `claim_item` |
| GET, POST | `/bulk` | `BulkController::can_run_bulk` | `get_bulk`, `start` |
| POST | `/bulk/advance` | `can_run_bulk` | `advance` |
| POST | `/bulk/{id}/pause`, `/resume`, `/cancel`, `/takeover` | `can_run_bulk` | `run_action` |
| GET, DELETE | `/logs` | `LogsController::can_read`, `can_manage` | `list_logs`, `delete_logs` |
| POST | `/diagnostics/browser` | inline closure: `current_user_can( OPTIMIZE )` | `save_browser` |

Permission meanings: `can_manage` = `open_optimizer_manage`; `can_run` and `can_read` = `open_optimizer_optimize`;
`can_optimize` = optimize on that attachment (adds `edit_post`); `can_work_on_item` also runs
`JobService::authorize()` (job active, owner or manager, lease token); `can_run_bulk` = `BulkPage::allowed()`
(manage and optimize). The owner-only rule for `/jobs/{id}/quality` is enforced inside `JobService::set_quality`
(`notes/output-formats.md` Outcome, review of PR #60).

### 2.7 Data stored

Custom tables, per site (`Installer::install()`, schema 8):
- `{prefix}oo_jobs`: id, type, priority, status, owner_id, attachment_id, taken_over_from, run_id, options,
  created_at, updated_at.
- `{prefix}oo_job_items`: id, job_id, attachment_id, file_key, file_path, fingerprint, status, attempts,
  lease_owner, lease_token, lease_expires, width, height, result, created_at, updated_at.
- `{prefix}oo_log`: id, created_at, job_id, run_id, attachment_id, user_id, taken_over_from, outcome, reason,
  source_bytes, optimized_bytes, settings, elapsed_ms, files.
- `{prefix}oo_bulk_runs`: id, owner_id, taken_over_from, status, scope, options, total, files_done,
  files_skipped, files_failed, bytes_saved, source_bytes (the optimized files' size before), copies_made,
  copies_saved (bytes the WebP versions save against the files they stand in for), created_at, updated_at,
  finished_at.
- `{prefix}oo_bulk_items`: id, run_id, attachment_id, status, job_id, reason, updated_at.

Options: `open_optimizer_settings`, `open_optimizer_schema_version`, `open_optimizer_activation_redirect`,
`open_optimizer_originals_suffix`, `open_optimizer_originals_bytes` (usage), `open_optimizer_originals_exposure`
(last probe). User option `open_optimizer_browser` (browser report). Transient
`open_optimizer_cache_notice_<user>` and `open_optimizer_restoring` (a restore from the Tools page is running). Cron hook `open_optimizer_prune_logs`.

Settings include `max_size` (`mode` default | custom | off, `px`).

Post meta: `_open_optimizer` (`files`, `copies`, `declined`, `last_job_id`) and `_open_optimizer_originals` (manifest of
original copies with sha1 and a `stale` flag); shapes in the `Media\State` docblock.

Files on disk:
- Originals: `uploads/open-optimizer-originals-<random>/`, mirroring the uploads layout, with `.htaccess`,
  `web.config` and `index.php` guards; overridable by `OPEN_OPTIMIZER_ORIGINALS_DIR` or
  `open_optimizer_originals_dir`. nginx ignores the guards; Site Health probes exposure.
- WebP copies: beside each file, named `<file>.<ext>.webp` (`Copies::path()`).

### 2.8 Flow

```
upload / Optimize / bulk advance
  -> JobService::start (FileSet, fingerprints, Lock)       oo_jobs + oo_job_items
runner tab (leader.js, queue-runner.js)
  -> POST /queue/claim                                     lease token per claim
  -> GET  /items/{id}/source                               original copy if kept (FileResponse)
  -> worker: pipeline.optimize() (codecs, metadata)        file + optional WebP copy
  -> POST /items/{id}/result (multipart: file, webp, report)
JobService::record (Lock, token re-check)
  -> Replacer::accept  (checks, OriginalStore::keep, Disk::replace, State)
  -> Copies::settle / Copies::accept (checks, Disk::replace, State)
  -> retry once or final status; job finished -> Logger, open_optimizer_purge_cache, BulkService
```

## 3. Deliberate decisions (discuss before changing)

- **Browser-only encoding.** The plugin's reason to exist: no server image library, account or service. Server
  encoding is listed only as a possible post-1.0 fallback (`notes/implementation.md` milestone 11).
- **No outbound HTTP.** Project rule; enforced by `bin/check outbound` (`tests/build/outbound.sh`), a PHPUnit
  bootstrap that throws on unanswered HTTP (`tests/bootstrap.php`), and an e2e fixture failing on other origins
  (`notes/stage-7.md` Outcome, Q10). The codecs load only from `build/codecs/` (`src/codecs/wasm.js`).
- **Same format, same path.** Links, posts and other plugins keep working; the attachment ID and URLs never
  change (`notes/project-definition.md`, Image Handling; readme FAQ "Does it convert images to WebP?").
- **Copies only beside files.** Output formats were added as separate copies, recorded apart from `files` in
  `_open_optimizer`, served only by the plugin (`notes/output-formats.md` decisions and Outcome, step 3).
- **WebP copies in a plain `<img>`, no `<picture>`.** `<picture>` broke scripts that change images, themes' own `<picture>`
  elements and the lightbox's button (`notes/delivery-fixes.md` Decisions).
- **Never fall back to the current file as a source.** It may already be optimized; re-optimization always
  starts from the original (`MediaController::get_source`, `notes/implementation.md` Runner flow).
- **Retry once, leases with tokens, conditional updates and named locks.** Each guard traces to a review finding
  (`notes/stage-3.md` and `notes/stage-4.md` Outcomes, code and Copilot review sections).
- **Bulk jobs made just in time.** Hashing every file up front would take minutes (`BulkService` docblock,
  `notes/stage-5.md`).
- **Orientation tag always carried, never pixels rotated.** Decoders keep stored order (`notes/implementation.md`
  Orientation; `src/metadata/policy.js` header).
- **Announcement rules.** One announcement per event, owned by one part of the UI; no per-file progress in live
  regions; `refocusIfLost` when an action removes the focused control (`AGENTS.md` Announcements;
  `notes/stage-7.md` Outcome, Q9). E2E asserts the exact spoken list (`tests/e2e/speech.mjs`).
- **Stored data is migrated; everything else is renamed outright before 1.0.** Any change to stored data is a numbered
  step (`notes/upgrades.md`), since real sites run released versions. Code, hooks and routes get no aliases. (Before
  0.9.11 there was no migration code: `notes/stage-8.md` Outcome, Feedback batch 1, G1.)
- **Tests against a real dev site.** PHPUnit runs against the live site's `wp-content/uploads` and must delete
  only what it creates (`tests/php/UploadsFixtures.php`); e2e creates real attachments; site-wide deletions are
  stubbed on the dev site by `guardSiteWide()` after an incident deleted 430 real log records
  (`notes/stage-6.md` Outcome).
- **Smaller ones:** the settings screen edits stored values, never filtered ones (`notes/stage-7.md` Outcome,
  Q6/Q7); `Scanners::register()` runs before `plugins_loaded` because Media Cleaner Pro reads its exclusions
  earlier (`notes/stage-9.md` Outcome); lossy PNG uses libimagequant (GPL-3.0-or-later) while the header stays
  GPL-2.0-or-later (`notes/implementation.md` decisions).
- **Raw SQL with `phpcs:ignore`.** Plugin Check's 44 `UnescapedDBParameter` warnings are table names and
  pre-escaped fragments, documented rather than rewritten (`notes/stage-7.md` Outcome, Q11). 95 `phpcs:ignore`
  lines in `includes/`, 53 of them `InterpolatedNotPrepared`, most in the repository classes.

## 4. Known issues, untested areas and deferred work

- **AVIF deferred after 1.0.** Step 11 of the output formats plan (`notes/output-formats.md` Outcome, last
  item; `notes/pre-audit.md` decision 7; `notes/plans/one-point-after-plan.md`). Measured: about 6x slower than
  MozJPEG, 3.3 MB encoder, no metadata or color profile writer.
- **Fixed in the pre-audit push** (`notes/pre-audit.md` Outcome): a WebP copy that wasn't smaller was retried
  on every bulk run (now recorded as `declined`); bulk preparation grew with the square of the library (an
  unindexed shared-file lookup per image, now one scan per advance); cancelling a fully prepared run counted the
  run once per job; on WordPress 6.6, disabled buttons dropped keyboard focus (`FOCUSABLE_WHEN_DISABLED` in
  `src/admin/common/focusable.js` passes the 6.6 prop too; drop it once 6.7 is the oldest supported); the
  readme overstated the browser requirements.
- **WP Offload Media checked on real S3 once** (2026-12-02, WP Offload Media Lite 3.4.4, "Remove local media"
  on; `notes/testing-feedback/testing_02-docs.md`): optimize and Restore both reach the bucket, originals stay
  on local disk. Offloaded images get no WebP versions (`Offload::offloads()`). Not automated: no test runs
  against a bucket. Limitation: once Offload Media has removed an image's local files, the image can't be
  optimized again, even from its kept originals (the readme says so; a possible improvement after 1.0).
- **Safari and every iOS/iPadOS browser are 20-30x slower** at the codecs themselves; a warning shows on Bulk
  Optimize (`slowEngine()`), nothing fails (`notes/stage-8.md` Outcome, step 2).
- **Slow-device testing deferred** (CPU throttling, slow upload) until the beta (`notes/pre-audit.md` decision 5;
  `notes/stage-8.md` Q4 c and step 4).
- **Large library:** measured at 1,000 and 10,000 images on a throwaway site (`notes/stage-8.md` Outcome,
  "Step 3: large library"): about 9 ms an image to prepare at either size, REST responses under 80 ms, browser
  throughput about 80 images and 470 files a minute with WebP copies. Not measured: 100,000 images, slow
  hosts. Each run keeps a row per image in `oo_bulk_items` and per file in `oo_job_items` (about 5,800 per 1,000
  images with copies) until log retention prunes them.
- **One intermittent e2e failure under load:** `progress.spec.mjs` "Add New, then a summary" sometimes finds the
  strip still shown on a page loaded after the batch finished. Seen twice, both while other test runs shared the
  machine (`notes/pre-audit.md` Outcome, steps 1 and 8); it passes alone. Not diagnosed: the test results were
  overwritten before the page snapshot was read.
- **Firefox and WebKit run only with `OO_BROWSERS=all`**; `bin/check` is Chromium only (`notes/stage-8.md`
  Outcome, step 2). upload-baseline and multisite specs never run in them.
- **WordPress versions:** large PNGs are scaled only from WordPress 6.8 (6.6 and 6.7 skip them, core #48736), so
  the size limit doesn't apply to PNGs there; tests check the version with `wpAtLeast()`.
- **Hosts:** Apache `.htaccess` and IIS `web.config` guards are only exercised on real hosts; the dev site is
  nginx (`notes/stage-8.md` survey table; `AGENTS.md` Testing notes).
- **Lock timeouts are not tested in PHPUnit** (one connection can always retake its own lock), and concurrent
  claims are covered by sequential tests, not two connections (`notes/stage-4.md` and `notes/stage-5.md`
  Outcomes).
- **Deleting all originals while a restore runs** is refused except in two unlikely timing cases
  (`notes/tools-page.md` Outcome, "Copilot review of #87").
- **MetaGuard per call site** adds unfiltered metadata reads per replaced file; a single filter-based guard was
  deferred (`notes/stage-7.md` Outcome, Deferred; `notes/stage-8.md` Q9).
- **Image imported from the originals folder before PR #24** still lists a copy as its file; deleting it deletes
  that copy (`notes/stage-9.md` Outcome, step 1).
- **Known compatibility issues** documented rather than fixed: N2, N4, N6, N8, N9 (`notes/stage-9.md` Outcome,
  Summary; `readme.txt` "Known compatibility issues": LiteSpeed Auto Rescale, WP Offload Media, Super Page
  Cache, other optimizers, Modern Image Formats, size rebuild plugins).
- **Minor recorded gaps:** with a persistent object cache, uninstall can't delete cache
  notices (they expire in a day, `notes/stage-7.md` Outcome, Q2); the upload baseline doesn't cover the media
  modal's upload tab, WebP uploads or `image_editor_output_format` (`notes/upload-baseline.md`, Known gaps).
- **Quality chosen in a preview** makes the job's settings hash differ, so a later bulk run re-optimizes that
  image with the settings' qualities (`notes/output-formats.md` Outcome, step 8). Same for lossy PNG.
- **Max image size** (`notes/max-image-size.md`): built in pre-audit step 6. Deleting the full-size uploads
  WordPress keeps was built too, and removed before 0.9.8: it could delete files still in use. It returns in a
  later release (`notes/tools-page.md`).
- **Post-1.0 list:** server-side fallback, CSV log export, settings as constants, excluding sizes
  (`notes/implementation.md` milestones 11 and 12); perceptual-target encoding, animated GIFs, rights metadata
  plugin (`notes/plans/`).
- **Stale plan text:** `notes/implementation.md` Layout names files that no longer exist (`Admin/Menu.php`,
  `Admin/Notices.php`, `Backup/BackupStore.php`, `Queue/Repository.php`, `Regenerate/`), mentions Composer
  autoload, and lists keep-list filters dropped in stage 7. Treat the code and Outcome sections as current.

## 5. Hotspots for review

### 5.1 Largest files

| # | PHP (`includes/`) | Lines | JS (`src/`) | Lines |
|---|---|---|---|---|
| 1 | `Originals/OriginalStore.php` | 1,044 | `admin/setup/setup-screen.js` | 950 |
| 2 | `Queue/JobService.php` | 886 | `admin/media/optimization-panel.js` | 888 |
| 3 | `Queue/JobRepository.php` | 757 | `admin/queue/queue-page.js` | 861 |
| 4 | `Rest/MediaController.php` | 745 | `admin/logs/logs-page.js` | 778 |
| 5 | `Bulk/BulkService.php` | 574 | `admin/bulk/bulk-page.js` | 695 |
| 6 | `Rest/QueueController.php` | 547 | `admin/media/compare/compare-view.js` | 470 |
| 7 | `Media/Copies.php` | 437 | `runner/queue-runner.js` | 427 |
| 8 | `Bulk/BulkRepository.php` | 418 | `worker/pipeline.js` | 403 |

Counts differ slightly from the snapshot in `notes/refactor/refactor-ai.md` (for example OriginalStore 1,025),
since code moved after it was written.

### 5.2 Classes and modules with many responsibilities

- `OriginalStore` (41 functions): folder location and naming, guard files, empty-folder cleanup, keep, restore,
  rename reconciliation, purge, forget a file (which also deletes copies), usage accounting, unreferenced scan,
  the HTTP exposure probe (`probe_exposure`, `local_get`, `url`, `document_root`) and nginx rule text.
- `JobService`: worker options, settings hash, job creation (including bulk copy-only selection), lease payloads,
  authorization, result recording with retry, pause/resume/cancel/take over/held/quality, deletion handling,
  report cleaning (`clean_report`, `clean_outcome`, `clean_encoding`).
- `MediaController`: per-image routes, item source/result, site-wide originals and copies routes, and status
  building (`status()`, `file_states()`, `item_state()`, `job_payload()`, `busy()`, lines 546-694).
- `optimization-panel.js`: status loading, optimize, preview and compare, quality, replace from preview, cancel,
  release, resume, restore, purge, runner events and the shared queue poll.
- `setup-screen.js`: the whole settings form plus presets, uninstall choices and keep-list editors
  (`KeepList`, line 825).
- `queue-page.js`: job table, run table, actions, "Cancel all my jobs", finished jobs.

### 5.3 Duplicated logic observed

- File and copy validation: `Replacer::accept()` (`includes/Replace/Replacer.php:50-66` and `:88-89`) and
  `Copies::accept()` (`includes/Media/Copies.php:210-228`) repeat the MIME check, `wp_getimagesize` dimension
  check, animation check, not-smaller check and `sha1_file` + `Disk::replace`. Both have a private `outcome()`.
- Worker result shape: `optimize()` and `makeCopy()` in `src/worker/pipeline.js` each define a `finish` closure
  (lines 112-121 and 312-321) and repeat the carry-metadata and verify blocks (219-245 and 366-391).
- Locked change helpers: `JobService::locked_change()` and `not_changed()` (`includes/Queue/JobService.php:735-757`)
  mirror `BulkService::change()` and `not_changed()` (`includes/Bulk/BulkService.php:518-538`).
- REST controllers: `can_manage()` is defined in `MediaController.php:223`, `LogsController.php:87` and
  `SettingsController.php:61`; the `ID` route pattern constant in `MediaController.php:34`,
  `QueueController.php:31`, `BulkController.php:28`. `/jobs/{id}/cancel` lives in MediaController while the
  other `/jobs/{id}/*` routes live in QueueController. `MediaController::can_cancel_job()` checks only
  `may_run()`, while `QueueController::can_change_job()` also checks `can_run()`: kept on purpose (a job's owner
  may stop their own work after losing the optimize capability; pre-audit step 2).
- Admin page polling: `bulk-page.js:63-87` and `queue-page.js:77-101` have the same effect (5 s interval, runner
  event listener, delayed reload on `finished`; 500 ms vs 300 ms, and only the bulk page skips hidden tabs).
  `queue-page.js` `act()` (107-136) and `actRun()` (141-169) follow the same pattern with different strings.
- `const wake = () => window.openOptimizerRunner?.wake?.()` is defined in `bulk-page.js:32`, `queue-page.js:37`
  and `optimization-panel.js:47`.
- REST access: `src/runner/api.js` (`restApi`) is the client for the runner, queue page and panel, while the bulk,
  setup, logs and originals/copies components call `apiFetch` with their own path constants; the namespace
  string `/open-optimizer/v1` appears in 10 places in `src/`.
- PHP and JS defaults: `DEFAULT_OPTIONS` in `src/worker/pipeline.js:22-30` repeats quality and limit defaults from
  `Settings::defaults()` (`includes/Settings/Settings.php:24-96`); the server always sends full options
  (`JobService::worker_options()`), so in production the JS copy is only a fallback; the Vitest pipeline tests call `optimize( source, {}, codecs )` and rely on it (`tests/js/pipeline.test.js`).
  The WebP side limit 16383 is in `pipeline.js:20` and again as a literal in `src/admin/media/format.js:150`.

### 5.4 Broad catch and fallback blocks

PHP has one `catch` (`OriginalStore.php:841`, unreadable folder returns null) and five `@`-silenced calls, each
with a reason comment: `Disk.php:30` and `:40`, `Copies.php:397`, `OriginalStore.php:640`, `JobService.php:390`
(missing file counts as 0 bytes).

JS, empty or swallowing handlers worth a look:
- `src/metadata/index.js:62-64`: a failed gain-map carry is caught by an empty block and the image is written
  without it; the fallback records `dropped: gain-map` and the note "HDR gain map removed", so the loss shows in
  the log (checked in pre-audit step 2). Parse errors return null or a default in
  `policy.js:92`, `gainmap.js:76`, `index.js:91`; unreadable EXIF/XMP is dropped but noted (`policy.js:260, 282`).
- `src/runner/queue-runner.js:344`: a failed heartbeat returns silently; `:157` and `:375` ignore release errors.
  Storage failures are ignored in `src/runner/leader.js:115-125, 162, 181` and `src/runner/report.js:30-49`.
- `.catch( () => {} )` on background reloads: `bulk-page.js:67, 75, 111`; `queue-page.js:80, 88, 182`;
  `optimization-panel.js:138, 160, 178, 251, 305`; `admin/runner/index.js:172`; `media/queue-watch.js:33`.
- `src/runner/item.js:246`: any worker exception becomes a posted `worker-error` failure (recorded, not hidden).

## 6. Tests and tooling

Suites (file counts measured; test counts are grep estimates):

| Suite | Location | Files | Tests (approx.) | Covers |
|---|---|---|---|---|
| PHPUnit | `tests/php` | 39 `*Test.php` (+ `UploadsFixtures.php`, 2 stubs) | 366 (run) | Services, repositories, REST controllers, uninstall, delivery HTML, compatibility stubs (Offload, LiteSpeed), translations |
| Vitest | `tests/js` | 24 `*.test.js` (+ `fixtures.js`, `node-codecs.js`) | 237 (run), 8 skipped | Format parsers, metadata policy and writers, pipeline with real codecs in Node, runner, controller, UI helpers |
| Playwright | `tests/e2e` | 18 `*.spec.mjs` (+ helpers, mu-plugin, worker harness) | 141 in Chromium (124 run on WordPress 6.6); 409 with Firefox and WebKit (389 passed, 19 skipped, 1 flaky) | Setup, media, compare, queue, bulk, logs, a11y (axe WCAG 2.2 AA), announcements, delivery, WebP versions, worker in a real browser, multisite, large images |
| Build checks | `tests/build` | `outbound.sh`, `script-handles.mjs` | n/a | No outbound calls; built scripts use only handles WordPress 6.6 registers |

Running (`AGENTS.md` Checks, `bin/check`):
- `bin/check` runs `phpunit phpunit-ms phpcs phpstan outbound vitest eslint stylelint build playwright`: the build
  first, then the rest at the same time (about 12 minutes; `OO_CHECK_SERIAL=1` or `--fail-fast` for one at a
  time). It prints one line per check in a fixed order; failures show an excerpt and `.check-logs/<check>.log`.
  Groups `php`, `js`, `e2e`; single checks by name; `OO_CHECK_LINES` caps excerpts. It sources Local's `.envrc`
  (or `OO_ENVRC`) and runs `nvm use`, also from a git worktree outside the site.
- `OO_SAMPLE_IMAGES=<dir>`: real-photo suites (Vitest and Playwright: worker, compare, upload baseline).
  `OO_LARGE_IMAGES=<dir>`: real photos over the size limits (`large-images.spec.mjs`). `OO_BROWSERS=all`: adds
  Firefox and WebKit through `tests/e2e/site-proxy.mjs` (about 25 minutes against 7).
- `bin/compat setup|serve|test|url|fill|destroy <dir> [site]`: throwaway WordPress 6.6 (`oldest`), current
  multisite (`multisite`) and current single (`current`) sites served by PHP's built-in server with
  `bin/compat-router.php`; ports and database names come from `<dir>`, so a worktree can have its own set.
  `bin/compat test` sets `OO_DISPOSABLE_SITE=1`, so site-wide deletions run for real there; on the dev site the
  flag is refused. `fill` adds generated images for the large library measurements (`tests/perf/`).
- `bin/package` checks header version against the readme Stable tag, builds, runs the handle check, regenerates
  `languages/open-optimizer.pot` (`bin/pot`) and zips to `dist/`.

What runs against the real dev site, and why:
- PHPUnit boots the dev site's WordPress files with its own database per checkout and mode (`local_tests`,
  `local_tests_ms`, a suffix per worktree), its own uploads folder (`wp-content/uploads/oot*`), temporary folder
  and empty must-use plugins folder (`tests/wp-tests-config.php`, `tests/bootstrap.php`), and temporary plugin
  tables per test (`Installer::install()` in `set_up`); tests delete only what they create.
- Playwright runs against `oio.local` (`playwright.config.mjs`, `workers: 1`), creates real attachments and
  cleans up with `cleanUpAfterAll()`. A test-only mu-plugin records hooks during uploads. Site-wide actions are
  stubbed because the dev site holds the owner's real library: `guardSiteWide()` for `/logs`, `/originals` and
  `/copies` (`tests/e2e/disposable.mjs`), and `page.route` stubs for `/queue/cancel` (`queue.spec.mjs:338`) and
  `/originals/restore` (`tools.spec.mjs`).
- Why real: uploads, sizes, the two WordPress upload pipelines, and the codecs in a real browser are what the
  plugin depends on (`notes/upload-baseline.md`). The dev site serves only the main checkout, so one e2e run at a
  time there; other branches run e2e on their own `bin/compat` sites (`AGENTS.md` Parallel work).
- The main checkout is the dev site's plugin folder: deleting the plugin from the Plugins screen deletes the
  repository. A must-use plugin outside the repository on the dev site blocks that.

Static analysis: PHPCS with WordPress, PHPCompatibilityWP (8.0+, WP 6.6) (`phpcs.xml.dist`); PHPStan level 6
with szepeviktor/phpstan-wordpress (`phpstan.neon.dist`); ESLint and Stylelint from `@wordpress/scripts`
(`no-bitwise` off for formats and metadata).

## 7. Where the reasoning lives

| File | Holds |
|---|---|
| `AGENTS.md` | Constraints, environment, checks, announcement rules, workflow, testing notes |
| `notes/project-definition.md` | What the plugin must do: formats, flows, queue, limits, metadata, backups, permissions, logs |
| `notes/implementation.md` | Original plan: stack, layout (partly outdated), data model, runner flow, milestones 1-12 |
| `notes/upload-baseline.md` | What WordPress 7.1 does with uploads on each pipeline, before the plugin |
| `notes/stage-2.md` ... `stage-9.md` | Per-stage plan, decisions and Outcome (deviations, review fixes, test counts) |
| `notes/output-format-selection.md` | The user's brief for output formats |
| `notes/output-formats-findings.md` | Research and measurements behind WebP copies |
| `notes/output-formats.md` | WebP copies plan, decisions and long Outcome (steps 1-10, AVIF deferred) |
| `notes/compare-view-findings.md`, `compare-view.md` | Compare view research, plan and Outcome |
| `notes/max-image-size-findings.md` | Upload size limiting research, questions M1-M4 answered |
| `notes/max-image-size.md` | Max image size plan, decisions (approved) and Outcome |
| `notes/pre-audit.md` | This push: steps 1-8, lanes, decisions, and what each step found and changed |
| `notes/testing-feedback/testing_02-*.md` | The second testing round (0.9.8): triage, then a plan and Outcome per group |
| `notes/plans/one-point-after-plan.md`, `image-rights-plugin.md` | After-1.0 ideas |
| `notes/refactor/refactor.md`, `refactor-ai.md`, `00-tooling.md` | The audit and refactor process and tooling research |
| `docs/hooks.md` | Every filter and action, plus behavior notes (regeneration, offload, renames, scanners) |
| `readme.txt` | User-facing behavior, FAQ, known compatibility issues, bundled licenses, changelog |

Private, not for the audit: `notes/design-notes.md`, `notes/notes.md`, and the testers' own reports in
`notes/testing-feedback/` (the plans beside them are listed above).
