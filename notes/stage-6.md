# Stage 6: Logs (Detailed Plan)

Parent plan: `notes/implementation.md`, milestone 6 ("Per-media summary with expandable per-file rows,
own-vs-all visibility, retention cron").

## Goal

Anyone who optimizes media can see what happened to it:

> Media › Optimization Log → one row per image per job (date, image, user, outcome, reason, bytes saved, settings,
> time) → expand a row for its files (size, before and after, reason, metadata kept or dropped) → filter by outcome,
> image or bulk run → administrators see everyone's records, other users only their own → old records are pruned
> daily by count and age.

Stage 4 already writes the records (`Logger::log_job`, one `oo_log` row per attachment per finished job, with the
files as JSON). This stage fills the gaps in what gets logged, adds retention, the REST API and the screen.

## Definition requirements covered

| Requirement (project-definition.md) | Where |
|---|---|
| Logs include timestamps, media item, user, outcome, skip/error reason, source and optimized sizes, compression settings, elapsed time | Existing `oo_log` columns; shown on the Logs page (step 4) |
| Per-media summaries and expandable per-file details | Logs page rows and their expansion (step 4) |
| Administrators view all log records; other authorized users only their own | `LogRepository` visibility, `VIEW_ALL_LOGS` (steps 1, 3) |
| Administrators manage logs | Clear logs (step 3), retention settings (step 5) |
| Retention configurable, both limits, defaults 10,000 records and 90 days; oldest removed when either is exceeded | `Retention` cron (step 2), settings fields (step 5) |
| Logs cover image processing only; no CSV export | Nothing else is logged; no export |
| Animated PNG and WebP files are skipped and logged | Ineligible files become skipped items (Q4, step 1) |
| Changed or deleted media while queued is skipped and logged | Jobs already log `deleted`; waiting bulk images too (Q5, step 1) |

## Decisions

All approved 2026-11-05 as proposed.

| # | Case | Proposal |
|---|---|---|
| Q1 | Where the log lives | A **Media › Optimization Log** page (slug `open-optimizer-logs`), for users with the optimize capability. The media panel gets a **"View log"** link (the page filtered to that image), and the Bulk page's last run gets one (filtered to that run). |
| Q2 | Whose records a user sees | `VIEW_ALL_LOGS` (administrators by default) sees all and can filter by user. Everyone else sees records whose `user_id` (the job's owner when it finished) **or `taken_over_from`** is them, so a user whose job was taken over still sees it. Records of unowned jobs (`user_id` 0, uploads with no user) are visible to `VIEW_ALL_LOGS` only. |
| Q3 | Row layout | Columns: date (site time zone), image (thumbnail, title, edit link; for a deleted image the original file name and "(deleted)"), user, outcome (Optimized, Partly optimized, Skipped, Failed, Cancelled), reason in plain words, saved (bytes and percent), settings (JPEG and WebP quality, lossy PNG on or off, metadata mode), time. Expanding a row (a button with `aria-expanded`) shows one line per file: size name, status, before and after bytes, reason or error detail, time, and metadata kept, dropped and unretainable. 50 rows per page; filters for outcome and, for `VIEW_ALL_LOGS`, user; `attachment` and `run` filters come from the links in Q1. |
| Q4 | Ineligible files | Today a file that can't be optimized (animated, over the size or pixel limit, unsupported format) is left out of the job, and an image with only such files gets no job, so **an animated upload is never logged**. Upload and bulk jobs will include these files as **skipped items with their reason**, so they're logged; a job with only skipped items finishes and is logged immediately (the stage 5 mechanism). Files already optimized (with the current settings in bulk, or without a backup: `no-backup`) stay out, so repeated runs don't fill the log. Manual Optimize keeps its immediate "nothing to optimize" message and creates no job. |
| Q5 | Bulk images without a job | A waiting bulk image whose attachment is deleted is logged (`skipped: deleted`) with its run. `nothing-to-do` and `busy` aren't logged: the first would repeat on every run, the second is logged by the job that made it busy. |
| Q6 | Schema (version 5) | `oo_log` gains `run_id` (0 for none, KEY) for the run filter, and KEY `outcome`. Existing rows get 0. |
| Q7 | Retention | A daily WP-Cron event `open_optimizer_prune_logs` deletes rows older than `max_days`, then everything but the newest `max_records` (by ID), in batches of 1,000. It's scheduled on activation and on `admin_init` when missing (covers upgrades and multisite sites), and unscheduled on deactivation and uninstall. Setting values: at least 100 records and 1 day (the existing sanitizer). |
| Q8 | Clearing logs | Managers get **"Delete all log records"** on the Logs page, with a confirmation step (the Bulk page's Cancel pattern). Other users can't delete records. |
| Q9 | Retention settings | A **Logs** section in Settings › Image Optimizer with the two numbers and a note that both limits apply. |
| Q10 | Hooks | Action `open_optimizer_logs_pruned( int $deleted )` after a prune or clear removed rows. Nothing else new; the per-item and per-job hooks from stage 4 remain the way to observe processing. |

## Server design

- `Log\LogRepository`: `query( $viewer, $filters, $page, $per_page )` with the visibility rule (Q2), `count`,
  `delete_all`, `prune( $max_days, $max_records )`. `Logger` keeps writing rows and gains `run_id` and
  `log_bulk_skip()` (Q5).
- `Log\Retention`: cron registration, scheduling and the prune callback.
- `JobService::create_job`: ineligible files become skipped items for upload and bulk jobs (Q4).
- `Rest\LogsController`: `GET /logs` (`page`, `per_page`, `outcome`, `user`, `attachment`, `run`), returning rows
  with the image's title, thumbnail URL, edit link and the user's display name, plus `total` and `pages`;
  `DELETE /logs` (managers).
- `Admin\LogsPage`: the menu entry and the script config (`window.openOptimizerLogs`: `canViewAll`, `canManage`,
  initial filters from the URL).
- `Installer`: schema 5; `open-optimizer.php`: deactivation hook.

## Browser design

- `src/admin/logs/`: the Logs page (filters, table, expandable file rows, pager, delete-all confirmation). Reuses the
  byte and reason formatting in `src/admin/media/format.js`, moving it to a shared module if needed.
- Media panel and Bulk page: the "View log" links.
- Settings screen: the Logs section (Q9).

## Steps (one commit each)

1. Schema 5, `LogRepository` (query with visibility, delete, prune), `Logger` run IDs and bulk skips, ineligible
   files as skipped items. PHPUnit.
2. `Retention`: cron scheduling and unscheduling, batched pruning by age and count. PHPUnit.
3. `LogsController`: list with filters and visibility, delete for managers. PHPUnit.
4. Logs page and the "View log" links. E2E: an optimized upload and an animated upload appear with the right
   outcomes; expanding a row shows its files; an author sees only their records and no delete button; filters and
   paging; delete all; axe scan.
5. Retention settings in the Settings screen. E2E: saving the values.
6. Docs (`docs/hooks.md`), readme FAQ, Outcome.

## Verification

- `bin/check` (all), plus `OO_SAMPLE_IMAGES` for the real-photo suites.
- PHPUnit: pruning with both limits (rows over the count, rows over the age, both), batching beyond 1,000 rows,
  visibility for an administrator, an author, a taken-over job and an unowned job.

## Out of scope (later stages)

- CSV export (excluded from the first release by the definition).
- **Stage 7:** the uninstall choices screen, i18n and the WCAG pass across all screens.

## Outcome (completed 2026-11-05)

Implemented as planned, with these deviations and details:

- **Commits:** step 4 is two commits. A bare `logs/` rule in `.gitignore` (meant for the root) also ignored
  `src/admin/logs/`, so the first commit (`25ab61a`) lacked the page's sources; the rule is now `/logs/` and the
  sources are in the follow-up. Steps 1 to 3 and 5 were committed after the PHP checks (plus JS for step 5); the
  full suite ran at step 4.
- **Ineligible files (Q4):** a file counts as already optimized when it has an optimization record, whatever its
  ineligibility reason, so `no-backup` and a limit lowered after optimizing are both left out.
- **Logs page:** "Delete all log records" is offered only while no filter is set, so its count is the whole log.
  Record dates are formatted on the server in the site's time zone and formats (`date`), with `createdAt` in UTC.
- **Shared pager:** the Queue page's pager moved to `src/admin/common/pager.js` with a label property.
- **Reason texts:** `deleted`, `busy`, `nothing-to-do`, `size-not-generated`, `generation-failed` and `partial`
  were added to the panel's reason texts, which the Logs page shares.
- **Retention fields:** the inputs have browser minimums (100 records, 1 day), matching the server's sanitizer.
- **Incident:** the first version of the e2e "Delete all" stub matched only the `DELETE` method; apiFetch sends
  DELETE as POST with `X-HTTP-Method-Override`, so the request reached the server and deleted the dev site's 430
  log records (recoverable from the MySQL binlog; the user chose not to restore them). The stub now answers every
  non-GET request to `/logs`, and the spec was rerun with a check that records survive.

Test counts: PHPUnit 164 (single site: 1 multisite-only skip), Vitest 136 (+8 opt-in), Playwright 63 (+6 opt-in).

### Copilot review (PR #6)

All four findings were accepted:

- **Deleted image with an unlinked job:** when a `preparing` bulk image is deleted, a job the run already made for
  it is linked (its record and counts stand) instead of logging a second `deleted` record. Recovery during
  advance checks for such a job before checking whether the attachment still exists.
- **Naming deleted images:** a bulk image deleted while it waited records its main file (known during
  `delete_attachment`), so the Logs page names it; without a file name it shows "Image #ID (deleted)".
- **Skipped file sizes:** ineligible files recorded as skipped keep `source_bytes`, so the Before column shows
  them. `JobRepository::create` takes either a reason or result fields per skipped key.
- **Out-of-order answers:** the Logs page numbers its requests and shows only the newest one's answer or error.
