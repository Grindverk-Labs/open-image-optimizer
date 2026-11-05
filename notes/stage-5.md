# Stage 5: Bulk Regeneration and Optimization (Detailed Plan)

Parent plan: `notes/implementation.md`, milestone 5 ("Selection or 'all supported' jobs, optional regeneration of
missing sizes, progress UI", plus the stale-backup rule for regenerated files). Also carries the item deferred from
the PR #4 review: queue pagination and server-side pause/resume (`notes/stage-4.md`, Out of scope).

## Goal

An administrator can optimize an existing library:

> Media › Bulk Optimize (or select images in the Media list and choose "Optimize") → choose options (generate
> missing sizes, lossy PNG) → Start → the server lines the images up as a bulk run → the administrator's runner
> (stage 4, any admin page) works through them at priority 3, after uploads and manual jobs → a progress view shows
> images and files done, savings and speed → Pause, Resume or Cancel at any time.

A run of 10,000 images must start instantly, survive closed tabs and reloads, and never time out a request.

## Definition requirements covered

| Requirement (project-definition.md) | Where |
|---|---|
| Administrators run a bulk job for selected items or all supported images | Bulk page and list-table action (step 5), `BulkService::start` (step 1) |
| The job can generate every currently registered size before optimizing | `Regenerator` (step 2), run option `regenerate` |
| Generated files are detected through WordPress image-generation hooks and sent to the queue | `image_make_intermediate_size` + metadata after `wp_update_image_subsizes` (step 2) |
| A size WordPress can't generate is skipped, the job continues, the error is logged | Item `skipped: size-not-generated` (step 2) |
| Priority 3, after uploads and manual jobs | Bulk jobs use priority 3 (stage 4 claim order) |
| Lossy PNG only when selected for a bulk run | Run option `pngLossy` |
| Pause, resume, cancel; cancel keeps optimized files and logs the rest | Run actions (steps 1, 3) |
| Interrupted work persisted and resumable; admin can take over | Runs live on the server; leases (stage 4); run takeover (step 1) |
| Changed or deleted media while queued is skipped and logged | Jobs are made just in time (Q4); `delete_attachment` (step 1) |
| Repeated optimization uses the original backup; otherwise prevented | Existing `FileSet` rules (stage 3), Q7 |
| Live status and summaries in the UI | Bulk page progress, Queue page run row, widget (steps 5, 6) |

## Decisions

All approved 2026-11-04 (Q7: files optimized with other settings are always redone).

| # | Case | Proposal |
|---|---|---|
| Q1 | Where bulk starts | A **Media › Bulk Optimize** page (form, then progress), plus an **"Optimize"** bulk action in the Media list view that opens the page with the selection filled in. The grid view's bulk select only supports Delete in core, so it gets no action. |
| Q2 | Who may run it | Managers only (`Capabilities::MANAGE`; the definition says administrators), for both "all" and a selection. |
| Q3 | Runs at a time | **One active run per site.** Starting a second shows the active one instead. Its options apply to the whole run. |
| Q4 | Data model | A run (`oo_bulk_runs`) holds its options and owner; its images are rows in `oo_bulk_items` (attachment, status). Images become ordinary **per-attachment jobs** (type `bulk`, priority 3, `run_id`) **just in time**, a few at a time, not at Start: building a job hashes every file (and may regenerate sizes), which for 10,000 images would take minutes. Per-attachment jobs keep everything stage 3 and 4 built: the attachment lock, leases, the media panel, logs, stale checks. |
| Q5 | Making jobs (advance) | The runner calls `POST /bulk/advance` when its claimable count falls below twice its worker count and the claim response says a run has images waiting. The server prepares images, under a run lock (one advance at a time), until a **time budget** (8 s, filter `open_optimizer_bulk_advance_seconds`) or **25 images**. Uploads and manual jobs still go first, because claims order by priority. |
| Q6 | "All supported images" | A **snapshot at Start**: one `INSERT ... SELECT` of attachments with a JPEG, PNG or WebP mime type into `oo_bulk_items`. Images uploaded later get upload jobs (stage 4) as usual. |
| Q7 | Images already optimized | Bulk optimizes **files not yet optimized** (new sizes, never-touched images) and **re-optimizes files whose `settings_hash` differs** from the current settings, starting from their backups (a file optimized without a backup stays ineligible, as in stage 3). Files optimized with the current settings are never redone. An image with nothing to do becomes `skipped: nothing-to-do` (counted, not logged per file). |
| Q8 | Generating missing sizes | Run option **"Generate missing image sizes first"**, **off by default** (it writes new files and takes server time). Uses core's `wp_update_image_subsizes()`, which creates registered sizes the image lacks; it doesn't recreate existing sizes whose dimensions changed (that's "regenerate thumbnails", out of scope). Sizes still missing afterwards become items `skipped: size-not-generated` with the size name, so the job continues and the log shows them. An image is marked `preparing` before generating; if a request dies there (memory, timeout), the next advance optimizes its existing files without generating and logs `generation-failed`. |
| Q9 | Stale backups | Whenever WordPress writes a size file (`image_make_intermediate_size`: bulk generation, WP-CLI, another plugin) at a path that has an optimization record or a backup, the plugin **drops that file's record and deletes its backup**, because the backup no longer matches the file. This replaces stage 3's Restore-only guard as the main protection (the guard stays). |
| Q10 | Pause, Resume, Cancel, Take over | Per run. Pause pauses its active jobs and stops advancing; Resume reverses both; Cancel cancels its active jobs and marks waiting images `cancelled` (finished files stay). Take over moves the run and its active jobs to another manager, as stage 4 does for jobs. Each fires a hook (Q14). |
| Q11 | Bulk page | Before a run: scope (all supported images, with the count, or the N selected), the options, a note that work continues on any admin page while one stays open, Start. During a run: images and files done out of total, skipped and failed counts, bytes saved, this browser's runner numbers (stage 4 `Stats`), Pause/Resume/Cancel, link to the Queue page. After: a summary of the last run. Progress is announced through `wp.a11y.speak` at start, pause and finish only. |
| Q12 | Queue page and widget (deferred from PR #4) | A run shows as **one row** (progress and run actions) instead of one row per image. The other active jobs are **paginated** (50 per page, with totals). The widget's Pause and Resume call new **`POST /queue/pause`** and **`/queue/resume`**, which act on every job the user's runner works on (and their run), so they're complete at any queue size. |
| Q13 | Deleted or changed images | `delete_attachment` marks a waiting bulk image `skipped: deleted` (stage 4 already handles its job). Images changed while waiting need nothing extra: their job is built just in time, from the files as they are then. |
| Q14 | Hooks | Actions `open_optimizer_bulk_started( $run_id, $options, $total )` and `open_optimizer_bulk_finished( $run_id, $status, $counts )` (status `done` or `cancelled`); filters `open_optimizer_bulk_advance_seconds` and `open_optimizer_bulk_attachment_ids` (adjust the "all" snapshot). Per-job and per-item hooks fire as for any job. |

## Server design

### Schema (version 4)

- `oo_bulk_runs`: `id`, `owner_id`, `status` (`running`, `paused`, `done`, `cancelled`), `options` (JSON:
  `regenerate`, `pngLossy`), `scope` (`all` or `selected`), `total`, `taken_over_from`,
  `created_at`, `updated_at`, `finished_at`. KEY `status`.
- `oo_bulk_items`: `id`, `run_id`, `attachment_id`, `status` (`waiting`, `preparing`, `queued`, `done`,
  `skipped`, `cancelled`), `job_id`, `reason`, `updated_at`. KEY `run_status (run_id, status)`, UNIQUE
  `run_attachment (run_id, attachment_id)`.
- `oo_jobs`: new `run_id` (0 for none), KEY `run_id`.

### Classes

- `Bulk\BulkRepository`: runs and bulk items (create with the snapshot, next waiting images, counts by status,
  transitions).
- `Bulk\BulkService`: `start`, `advance`, `pause`, `resume`, `cancel`, `take_over`, `maybe_finish` (called when one
  of its jobs finishes), `on_delete_attachment`. Advance uses `Lock::with` on a run-scoped name.
- `Bulk\Regenerator`: missing sizes via `wp_update_image_subsizes()`, then reports the sizes still missing.
- `Backup\StaleGuard`: the `image_make_intermediate_size` filter (Q9).
- `Queue\JobService::start` gains run and file-filter arguments (Q7), so bulk jobs reuse it.
- `Rest\BulkController`: `GET /bulk` (active run and last finished, with counts), `POST /bulk` (start: `scope`,
  `ids`, options), `POST /bulk/advance`, `POST /bulk/{id}/pause|resume|cancel|takeover`.
- `Rest\QueueController`: `GET /queue` gains `page` and `per_page` (bulk jobs folded into a `runs` list);
  `POST /queue/pause|resume`; the claim response gains `bulkWaiting` (images waiting in the user's run).
- `Admin\BulkPage`: the page and the list-table bulk action (`bulk_actions-upload`,
  `handle_bulk_actions-upload` redirecting with the IDs).

## Browser design

- `src/runner/queue-runner.js`: after a claim, if `bulkWaiting > 0` and claimable items are fewer than twice the
  concurrency, call `restApi.bulkAdvance()` (one at a time), then claim again. Errors back off like claim errors.
- `src/admin/bulk/`: the Bulk page (form, progress from `GET /bulk` every 5 s and from runner events, actions).
- `src/admin/queue/queue-page.js`: run rows, pagination.
- `src/admin/runner/widget.js`: Pause and Resume through `/queue/pause|resume`.

## Steps (one commit each)

1. Schema 4, `BulkRepository`, `BulkService` (start with the snapshot, advance without generation, pause, resume,
   cancel, take over, finish, deleted images), `JobService::start` run and file filter. PHPUnit.
2. `Regenerator` and `StaleGuard`: generation during advance, `size-not-generated` and `generation-failed`
   items, dropping stale records and backups. PHPUnit against real uploads.
3. REST: `BulkController`, queue pagination and runs, `/queue/pause|resume`, `bulkWaiting` on claims. PHPUnit.
4. Runner: advance when bulk images wait. Vitest.
5. Bulk page and the Media list bulk action. E2E: all-images run with and without generation, a selected run,
   pause and resume, cancel, a run resumed after closing the tab, axe scan.
6. Queue page run rows and pagination; widget Pause/Resume through the server. E2E.
7. Docs (`docs/hooks.md`), readme FAQ, Outcome.

## Verification

- `bin/check` (all), plus `OO_SAMPLE_IMAGES` for the real-photo suites.
- E2E: a bulk run over 30 fixture images finishes with uploads still taking priority (an upload during the run is
  done first); generation creates a size added with `add_image_size` and optimizes it; a stale backup is dropped
  when a size is rewritten; closing the tab mid-run and opening another admin page resumes it.

## Out of scope (later stages)

- Recreating sizes whose registered dimensions changed (full thumbnail regeneration).
- **Stage 6:** the logs UI (bulk results appear there as per-image log entries).
- **Stage 8:** server-side processing.

## Outcome (completed 2026-11-04)

Implemented as planned, with these deviations and details:

- **Commits:** steps 1 and 2 are one commit (`d96f0a8`): advance calls the generator, so the run code and
  `Regenerator` landed together. Step 5's commit ran PHPUnit, lint and the bulk e2e spec; the full suite ran at
  step 6.
- **Busy images:** an image that already has an active job (an upload or manual job) when its turn comes is
  settled as `skipped: busy`; that job optimizes it anyway.
- **Skipped sizes:** a size WordPress couldn't generate is a job item with key `size:<name>` (no path) and
  `skipped: size-not-generated`; an image whose generation died is recorded once as `size:*`
  (`skipped: generation-failed`). A job with only such items finishes (and is logged) at once.
- **Locks:** `Lock::with_key()` serializes starting runs (`bulk-start`) and advancing or changing a run
  (`run-<id>`). An image moves from `waiting` to `preparing` with a conditional UPDATE, so two advances can't
  take the same image even where MySQL releases one named lock when another is taken (before 5.7).
- **Queue API:** `GET /queue` takes `page`, `per_page` (default 50) and `bulk` (the media panels' shared poll
  passes `bulk=1`, since a run only has a few jobs at a time). Finished bulk jobs aren't listed one by one; the
  last run shows as a row when it finished within 24 hours. `POST /queue/pause|resume` return the runner
  summary, so the widget updates at once.
- **Widget:** the runner state and the Heartbeat summary carry `bulkWaiting`, so the admin bar item shows
  "Bulk optimization: N images left" while a run's images wait to become jobs, and a paused run counts as
  paused (Resume is offered).
- **Tests:** e2e runs only cover images the tests import (`scope: selected`); the dev library holds real photos,
  so "all images" is covered by PHPUnit against the test database.

Test counts: PHPUnit 141 (single site: 1 multisite-only skip), Vitest 136 (+8 opt-in, all 144 pass with samples), Playwright 59
(+6 opt-in); the three sample-photo specs pass with `OO_SAMPLE_IMAGES` (42).

### Copilot review (PR #5)

All ten findings were accepted:

- **Stale backups that can't be deleted** keep their manifest entry, marked `stale`. `State::backups()` leaves stale
  entries out by default, so they are neither a source nor restored; the next backup of the file deletes the stale
  one first, and fails if it can't, and purging deletes them.
- **StaleGuard context:** `wp_update_image_subsizes()` doesn't fire `intermediate_image_sizes_advanced`, so the
  attachment is also taken from `wp_get_missing_image_subsizes`, cleared on `wp_generate_attachment_metadata`, and
  `Regenerator` names it explicitly with `StaleGuard::during()`. The update to the image's records takes the
  attachment's lock; on a lock timeout the file is forgotten anyway. Lock timeouts aren't tested in PHPUnit, because
  one connection can always take a lock it already holds.
- **Starting a run:** the run is `starting` (invisible) until all its images are listed, and is deleted if
  listing fails. Filtered "all images" IDs are deduplicated.
- **Advance:** reads the run again after taking its lock. It checks for an active job, generates sizes and creates
  the job under one hold of the attachment's lock; MySQL 5.7+ and MariaDB allow a connection to take a lock it
  already holds, which `JobService::start` does. Recovery links a job the run already made for the image.
- **Finishing an image:** its status and the run's file totals change in one multi-table UPDATE
  (`BulkRepository::finish_item`). The run's lock isn't used here: the run lock is taken before attachment locks
  elsewhere, so taking it here could deadlock.
- **Run actions:** claims skip jobs whose run isn't running or has another owner, so Pause, Cancel and Take over
  take effect at once. Repeating an action applies it to the jobs it missed, so Pause on a paused run or Cancel on a
  cancelled run succeeds. A job whose lock timed out makes the action return 503 (`open_optimizer_run_incomplete`).
