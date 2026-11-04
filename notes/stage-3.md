# Stage 3: Single-Item Optimization (Detailed Plan)

Parent plan: `notes/implementation.md`, milestone 3 ("Media row action + attachment panel → source/result
endpoints → backup → atomic replace → restore/purge → compare modal → cache hook + notice").

## Goal

A user who may edit a Media Library image can optimize it, see the result, and undo it:

> click **Optimize** → the browser fetches each file of the attachment → the stage 2 worker optimizes it →
> the server validates the result, backs up the original, and swaps the file in place → same attachment ID,
> same URLs, smaller files.

**Restore** puts every original back. **Purge** deletes backups and keeps the optimized files. An optional
**before/after preview** comes before any replacement.

Stage 3 creates the server-side model used later: jobs and items in the stage 1 tables, the backup store, the
replacer, and log rows. It does **not** build the site-wide queue runner, leases shared across tabs,
pause/resume, priorities, or automatic upload processing; those are stage 4. In stage 3, the page that starts a
job also runs it, in one worker.

## Definition requirements covered

| Requirement (project-definition.md) | Where |
|---|---|
| Users can optimize items they are permitted to edit | `Capabilities::OPTIMIZE` + `edit_post` on every endpoint |
| Original and all currently generated sizes by default | `FileSet` |
| Optional before-and-after preview | Compare modal (step 6) |
| Same attachment ID and file URLs | In-place atomic replace (step 3) |
| Never larger; pixel dimensions unchanged | Worker (stage 2), plus server re-checks (step 3) |
| Unsupported formats get no controls | `Support::is_supported()` gates every UI entry point |
| Backups: byte-for-byte, protected, not Media Library URLs, kept until deletion or purge | `BackupStore` (step 2) |
| Restore everything together; purge one item or all; show storage used | Steps 2, 4, 5 |
| Re-optimization uses the backup as source; without one it's prevented | `FileSet::source_for()` + eligibility |
| Changed or deleted media while processing → skipped and logged | Fingerprint check at result time |
| Failed optimization retried once | In-page retry (stage 4 moves this into the runner) |
| Cache hook + purge notice after URL-preserving replacement | Step 5 |
| Logs: timestamps, item, user, outcome, reason, sizes, settings, elapsed | `Logger` writes rows now; the UI comes in stage 6 |

## Decisions (approved 2026-11-03)

| # | Case | Proposal |
|---|---|---|
| S1 | Where the controls live | A **"Optimization" column** in the Media list view (status + buttons), a panel in the **Attachment details** modal (grid view), and a **meta box** on the attachment edit screen. All three mount one React component. No row-hover action, because buttons in a column are easier to reach by keyboard. |
| S2 | Preview | **Off by default.** "Optimize" replaces right away; a separate **"Preview…"** button optimizes the main file, shows the comparison, then offers **Replace** or **Cancel**. |
| S3 | Which file previews | The file WordPress serves as "full" (the `-scaled` copy if there is one). That's what visitors see. |
| S4 | Processing order | Full/scaled file first (so the preview can reuse it), then sub-sizes from small to large, then `original_image` last. |
| S5 | Files shared by several size names | Processed once. Files are keyed by path, not by size name. |
| S6 | Sub-sizes in a different format (`image_editor_output_format`, e.g. WebP sizes of a JPEG) | Each file is handled by its **own** format. An unsupported file inside a supported attachment is skipped and logged. |
| S7 | Backups turned off | First optimization is allowed with no backup. Afterwards those files are "already optimized, no original kept": Optimize is disabled and the panel says why. |
| S8 | After Restore | Backups are **kept** (the definition keeps them until deletion or purge), so the item can be optimized again from them. |
| S9 | Two users optimizing the same item | The second start gets **409**: "already being optimized by *name*". An administrator can cancel the other job (full takeover is stage 4). |
| S10 | Leaving the page mid-job | A `beforeunload` warning. Unfinished items stay `queued` with the job `interrupted`; stage 4's runner resumes them. In stage 3 the item's panel offers **Resume** and **Cancel**. |
| S11 | Backup exposure check | A **Site Health test** writes a probe file into the backup directory and requests it with a loopback request to the site itself (like core's own loopback checks; not a third-party request). It passes if the request is refused (403/404). nginx ignores `.htaccess`/`web.config` (Local serves this site with nginx), so the folder's random part is 24 characters (nginx doesn't list directories by default), and a failing test is a **critical** issue that gives an nginx `location` rule and the `OPEN_OPTIMIZER_BACKUP_DIR` option; the setup screen repeats the warning. The dev site gets the deny rule in Local's nginx config (outside the repo); e2e checks both the protected case and that the warning fires without the rule. |
| S12 | Lossy PNG for one item | A "Use lossy PNG compression" checkbox next to Optimize, shown only when the attachment has PNG files. Unchecked by default, every time. |

## Server design

### Files and state

- **`includes/Media/Support.php`**
  - Supported MIME types (filter `open_optimizer_supported_mime_types`, default `image/jpeg`, `image/png`, `image/webp`).
  - `is_supported( $attachment_id )`.
  - Cheap server-side checks used again on results: animated APNG/WebP sniffing and the size/megapixel limits.
- **`includes/Media/FileSet.php`**
  - Resolves an attachment into files (`original_image`, the attached file, every `sizes[*]`), keyed by path
    relative to uploads and de-duplicated (S5).
  - Each file has: `key`, `size_names[]`, absolute path, MIME (by magic bytes, `wp_get_image_mime()`), bytes, width/height,
    fingerprint (`sha1_file`), backup (if any), eligibility, and the reason when not eligible.
  - `source_for( $file )` returns the backup path when one exists, otherwise the current file.
  - Paths are always built server-side and checked with `realpath()` to stay inside the uploads base directory.
- **Attachment post meta `_open_optimizer`**
  - Per file key: `{ optimized_at, source_bytes, optimized_bytes, settings_hash }`.
  - Plus `{ last_job_id }`.
- **`includes/Backup/BackupStore.php`**
  - Directory: `wp_upload_dir()['basedir']/open-optimizer-backups-<random>/`. The random part is stored in an option,
    so each multisite site has its own folder automatically. It can be overridden with the `OPEN_OPTIMIZER_BACKUP_DIR`
    constant or the `open_optimizer_backup_dir` filter.
  - Guards: `.htaccess` (`Require all denied` plus the 2.2 `Deny from all`), `web.config`, an empty `index.php`.
  - Layout mirrors the uploads subfolders: `<backups>/2026/11/photo.jpg`.
  - Manifest in post meta `_open_optimizer_backups`: `{ key: { file, bytes, sha1, created } }`.
  - `backup( $file )`: `copy()` to a temp name, verify the sha1, then rename. Never overwrites an existing backup.
  - `restore( $attachment_id )`: puts every backed-up file back with the same atomic write as the replacer.
  - `purge( $attachment_id )` and `purge_all()` (in batches).
  - `usage()`: total bytes, cached in an option and updated on backup/purge.
  - `delete_attachment` hook: removes that item's backups.
- **`includes/Replace/Replacer.php`**, `accept( $item, $upload )`. It writes only after every check passes:
  1. The item belongs to a running job owned by the current user (or the user can manage), and its lease
     token matches.
  2. The attachment still exists, and the current file's fingerprint equals the one recorded when the job
     started. Otherwise: `skipped: stale`.
  3. The upload's real MIME (magic bytes) equals the file's MIME. `getimagesize()` gives the same width and height. It
     isn't animated. It's smaller than the source bytes.
  4. The `open_optimizer_should_replace` filter (bool, `$attachment_id`, `$file`, `$result`) didn't veto it.
  5. Back up the current file first, if backups are on and none exists.
  6. Write to `<path>.oo-<random>.tmp` in the same directory, copy the permissions, then `rename()` over the
     target (atomic on one filesystem).
  7. Update `filesize` in attachment metadata (the top-level one for the attached file, and `sizes[*].filesize` for
     every size sharing the file) and update `_open_optimizer`.
  8. Fire `do_action( 'open_optimizer_file_replaced', $attachment_id, $file, $result )`.
- **`includes/Log/Logger.php`**: one `oo_log` row per attachment per job, with the per-file details in `files`
  JSON. Retention and the logs UI are stage 6.
- **`includes/Queue/JobRepository.php`**, the minimum stage 3 needs:
  - Create a `manual` job (priority 2) with one item per eligible file.
  - A lease token per item, issued to the owner.
  - Item status: `queued` → `done` | `skipped` | `failed`.
  - Retry count; the job finishes when every item is final.
  - Stage 4 extends this class rather than replacing it.

### REST endpoints (`open-optimizer/v1`)

| Method & route | Permission | Purpose |
|---|---|---|
| `GET /media/{id}` | optimize + `edit_post` | Status: supported, files (eligible / why not), optimized totals, backup info, active job |
| `POST /media/{id}/jobs` `{ pngLossy }` | same | Creates the job; returns items, lease tokens, and worker options built from settings |
| `GET /items/{id}/source` | job owner (or manage) + `edit_post` | Streams the source bytes (backup if there is one); `Cache-Control: no-store` |
| `POST /items/{id}/result` (multipart: `file`?, `report` JSON) | same, plus lease token | Optimized → Replacer; skipped/failed → recorded. Returns the item status |
| `POST /jobs/{id}/cancel` | owner or manage | Remaining items → `cancelled`, logged |
| `POST /media/{id}/restore` | optimize + `edit_post` | Restore all backed-up files |
| `DELETE /media/{id}/backups` | manage | Purge one item's backups |
| `DELETE /backups` · `GET /backups/usage` | manage | Purge all · storage used |

### Hooks added (documented in `docs/hooks.md`)

- **Filters:**
  - `open_optimizer_supported_mime_types`
  - `open_optimizer_backup_dir`
  - `open_optimizer_should_replace`
- **Actions:**
  - `open_optimizer_file_replaced`
  - `open_optimizer_item_optimized|skipped|failed`
  - `open_optimizer_job_completed`
  - `open_optimizer_restored`
  - `open_optimizer_purge_cache( $attachment_id, $urls )`, fired once per attachment after its files change
    (optimize or restore)

## Browser design

- **`src/runner/single-job.js`**: runs one job's items in sequence in one worker.
  1. Fetch the source with `apiFetch( { parse: false } )`.
  2. Run the worker with the job's options.
  3. POST the result.
  4. Retry once on a network or worker error.
  5. Report progress through callbacks.

  It uses `browserSupport()`; if that fails, it posts `skipped: browser-unsupported` for each item.
- **`src/admin/media/`**: the `OptimizationPanel` component, with three mount points:
  - the list-table column cell
  - the Attachment details modal, found via the `attachment_fields_to_edit` field plus a `MutationObserver`,
    because the modal re-renders
  - the edit-screen meta box
- **What the panel shows:**
  - Status: not optimized, optimized (−N% / −X KB), partially optimized, or already optimized without a backup.
  - Buttons: **Optimize** · **Preview…** · **Restore original** · (admins) **Delete backups**.
  - Progress: "Optimizing 3 of 7 files…" announced through `wp.a11y.speak` / an `aria-live` region.
  - Per-file results in a disclosure.
- **`CompareModal`** (`@wordpress/components` `Modal`):
  - Original and optimized views, either side by side or toggled with a keyboard-operable **Original / Optimized**
    switch, at 100% zoom with scrolling.
  - Byte sizes and the saving.
  - **Replace** / **Cancel**. Focus is trapped and returned on close.
- **Cache notice:** after replacement or restore, the panel shows an inline notice, and the next admin page
  shows a dismissible one: "Optimized files keep their URLs. If this site uses a page cache or CDN, purge it to
  serve the smaller files."

## Steps (one commit each)

1. **Files and support.** `Support`, `FileSet` (de-duplication, mixed formats, `original_image`, `-scaled`,
   eligibility, path containment), and the `_open_optimizer` meta helpers. PHPUnit with real uploads created by the
   test factory from `tests/fixtures/photo.*`.
2. **Backup store.** Directory and guards, backup/restore/purge/usage, `delete_attachment` cleanup, the Site Health
   test (S11), and multisite separation. PHPUnit.
3. **Jobs, replacer, logger.** `JobRepository` (manual jobs), `Replacer` with every validation path, `Logger`.
   PHPUnit for each rejection: wrong MIME, size mismatch, larger, animated, stale fingerprint, wrong lease,
   wrong user, filter veto.
4. **REST API.** All endpoints, permission matrix (admin / author on own and others' media / subscriber), 409 on a
   concurrent job (S9), streamed source, multipart result. PHPUnit, using `rest_get_server()`.
5. **Media UI and runner.** Column, modal panel, meta box, `single-job.js`, restore/purge buttons, cache hook and
   notice, and the backup usage figure on the setup screen. Playwright end to end:
   - Upload through **both** pipelines (classic uploader and HTTPS block editor).
   - Optimize from the list view and from the modal.
   - Check: files smaller, attachment ID and every URL unchanged, `getimagesize()` unchanged, backups present and
     **not reachable over HTTP**, Restore gives **byte-identical** originals, Purge keeps the optimized files.
   - An axe scan of the panel.
6. **Compare modal and preview.** Preview flow (S2, S3), keyboard and focus tests, an axe scan of the modal.
   Opt-in: your Pixel Ultra HDR photos through both pipelines keep their gain maps on disk after replacement.

## Verification

- `composer test` (single-site and multisite), `composer lint`, `composer phpstan`; `npm test`, `npm run lint:js`.
- `npx playwright test` (new `media.spec.mjs` and `compare.spec.mjs`).
- `OO_SAMPLE_IMAGES=… npx playwright test media` runs your photos through both pipelines.
- By hand, on https://oio.local: optimize, preview, restore, purge, and the Site Health backup check; confirm that
  `https://oio.local/wp-content/uploads/open-optimizer-backups-…/…` returns 403.

## Out of scope (later stages)

- **Stage 4:** the site-wide queue, automatic upload processing, the runner on every admin page, pause/resume/takeover,
  and adaptive concurrency.
- **Stage 5:** bulk jobs and regeneration of missing sizes.
- **Stage 6:** the logs UI and retention.
- **Stage 7:** uninstall removal of backups.

## Outcome (completed 2026-11-03)

All six steps are done, one commit each on `feat/stage-3`. Differences from the plan above:

- **nginx (S11):** Local serves the site with nginx, which ignores `.htaccess`. The backup folder name has a
  24-character random part, the Site Health test reports a critical issue with an nginx rule when the probe is
  downloadable, and the setup screen repeats the warning. The dev site has the deny rule in Local's nginx config.
- **Shared helpers:** `Media/State` (the two post meta records), `Media/Disk` (atomic replace, `filesize` upkeep,
  the cache hook) and `Queue/JobService` (start, record, cancel, finish) sit between the REST controller and the
  stores. `BackupStore::source_for()` replaces the planned `FileSet::source_for()`.
- **Retry once:** a worker-reported failure re-queues the item on the server once (`attempts`); the runner runs it
  again. Validation rejections (wrong format or size) are final.
- **Status without hashing:** `FileSet::for_attachment( $id, false )` skips `sha1_file()`, so list-table cells and
  `GET /media/{id}` stay cheap; fingerprints are taken when a job starts and when a result arrives.
- **Binary source:** `GET /items/{id}/source` returns a `FileResponse` that `rest_pre_serve_request` streams.
- **Runs outlive panels:** the media modal re-renders its panel often, so running jobs live in `runs.js` and a new
  panel re-attaches instead of offering Resume.
- **Preview:** "Preview…" starts the job, optimizes the first (full/scaled) file without posting it, and shows the
  compare modal; Replace posts that result and runs the rest, Cancel cancels the job (logged as `cancelled`).
  Focus returns to the Preview button on cancel and to the status line on replace.
- **Hooks:** documented in `docs/hooks.md`; `open_optimizer_job_created` was added.

Test counts: PHPUnit 61, Vitest 108 (+8 opt-in), Playwright 42 (+6 opt-in: samples and upload baseline).

Opt-in: `OO_SAMPLE_IMAGES=/Users/Shared/work/tuts/ai-ex/images npx playwright test compare` runs two Pixel Ultra
HDR photos through both pipelines; every file that had a gain map still has one after replacement.

### Code review fixes (2026-11-03)

- A job finishes once: `JobRepository::finish_job()` moves it out of `queued`/`running` with a conditional
  update, and only the winner logs and fires hooks.
- Concurrent starts: after inserting, the oldest active job for the attachment wins; a newer one is deleted and
  the request gets 409.
- A backup file without a manifest entry is adopted, never overwritten.
- Source errors: 404 posts `failed` (`missing` or `backup-missing`, no retry) and the run continues; 409 stops
  quietly; 401/403 stop resumably; 5xx and network errors are retried once.
- Upload limits: jobs carry `maxUploadBytes` (`wp_max_upload_size()`); larger results are skipped as
  `upload-too-large` without uploading, and PHP's `UPLOAD_ERR_INI_SIZE`/`FORM_SIZE` map to the same reason.
- `FileSet::file()` describes and hashes one file, for the source and result endpoints.
- Restore only overwrites files still the size this plugin wrote; others are reported as `skipped`.
- Purge subtracts recorded backup bytes even when the file is already gone.
- The edit-screen meta box no longer builds the status twice; JPEGs skip the animation read.

### PR #2 review fixes (2026-11-03)

- Per-attachment MySQL named lock (`Queue\Lock`, `open_optimizer_lock_timeout`) around job start, result
  recording, cancel, restore and single-image purge. The backup folder name is created at install with
  `INSERT IGNORE`.
- Backups are verified by SHA-1 before a file is replaced; restore overwrites only files whose SHA-1 is still
  the one this plugin wrote. Undeletable backups stay in the manifest and usage is recalculated.
- "Delete all backups" is refused while any job is active; eligibility is rechecked at source and result.
- Job creation checks every insert and removes a partial job. `file_key` is `text` (schema 2), since keys are
  upload paths and can exceed 191 characters.
- The exposure probe only requests this site's own host (never an uploads CDN), follows redirects only on that
  host, and also maps the folder against the document root. Outside every served folder counts as protected;
  without a document root it is unknown. nginx rules name the configured path.
- Animation detection walks PNG and WebP chunk headers instead of searching the first 64 KB.
- Declined: an atomic usage counter (display only; recalculated after purges).
