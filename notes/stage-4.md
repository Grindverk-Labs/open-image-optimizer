# Stage 4: Site-Wide Queue and Runner (Detailed Plan)

Parent plan: `notes/implementation.md`, milestone 4 ("Jobs/items, leases, priorities, retry-once, stale detection,
pause/resume/cancel/takeover, status widget on all admin pages, auto-enqueue on upload").

## Goal

Images are optimized without anyone waiting on a Media screen:

> upload an image (classic uploader, block editor, REST) → WordPress finishes the upload → the plugin queues a
> priority-1 job → the uploader's browser picks it up on whatever admin page is open → the files are optimized
> in a pool of workers sized to the device → a small status widget shows progress.

Work survives navigation, closed tabs and reloads: items are leased, not owned by a page, and an interrupted item
goes back to the queue. The owner resumes their own work automatically; an administrator can take over someone
else's. Jobs can be paused, resumed and cancelled. Manual Optimize (stage 3) goes through the same queue.

Not in stage 4: bulk jobs and size regeneration (stage 5, which adds priority-3 jobs to this queue), the logs UI
(stage 6).

## Definition requirements covered

| Requirement (project-definition.md) | Where |
|---|---|
| New supported uploads queued automatically by default; WordPress completes the upload first | `UploadHook` (step 3) |
| Administrators can choose manual instead of automatic | Existing `automatic` setting, gated by `setup_complete` |
| Nothing automatic until setup is confirmed | `UploadHook` checks `Settings::is_setup_complete()` |
| Browser can't run Workers/WASM → upload continues, skip is logged | Runner records `skipped: browser-unsupported` (step 4) |
| Automatic uploads always use lossless PNG | Upload jobs are created with `pngLossy: false` |
| One coordinated site-wide queue: uploads (1), manual (2), bulk (3) | Claim order: priority, then job, then item (step 1) |
| Adaptive worker concurrency; UI shows worker count and performance | `pool.js` + `controller.js` (step 4), widget (step 5) |
| Pause, resume, cancel; cancel keeps optimized files and logs the rest | Steps 1, 2, 7 |
| Interrupted work persisted and resumable; initiator resumes; admin can take over | Leases + takeover (steps 1, 2, 7) |
| Changed or deleted media while queued → skipped and logged | Fingerprint check (stage 3) + `delete_attachment` (step 1) |
| Failed optimization retried once | Server-side `attempts` (stage 3), unchanged |
| Per-site queues on multisite | Per-site tables (stage 1); lock and channel names include the blog ID |

## Decisions

All approved 2026-11-04 (Q6: keep the `localStorage` fallback for http admin pages).

| # | Case | Proposal |
|---|---|---|
| Q1 | Where the status widget lives | An **admin bar item** ("Optimizing 3 of 12") on every wp-admin page, with a popover: workers, speed, savings, Pause/Resume, link to the Queue page. Hidden when the user has nothing queued. The admin bar is on every admin screen and keyboard-reachable; a floating panel would cover page content. Known gap: the block editor's fullscreen mode hides the admin bar (the runner still works there; only the widget isn't visible). |
| Q2 | Who processes a job | The **owner's** browser only. Upload jobs belong to the uploader. A job with **no owner** (WP-CLI or cron uploads with no user, or a deleted user) can be claimed by any manager's runner. Anything else waits for its owner or an explicit **Take over**. Managers' browsers never silently process other people's jobs. |
| Q3 | Block editor uploads (client-side processing) | The browser pipeline creates the attachment with **no sizes**, then sideloads them, then calls `/finalize` (`notes/upload-baseline.md`). Enqueue **once, at finalize** (context `update` on the finalize route), so the job has every file. The server pipeline enqueues at `create`. If the editor tab closes before finalize, the image is not auto-optimized; its panel shows "Not optimized" with the Optimize button. |
| Q4 | Manual Optimize | Goes through the **site-wide runner** at priority 2, so it survives navigation like everything else. `src/runner/single-job.js` loses `runJob`; its REST and result helpers move to `runner/api.js`. The panel follows the runner's progress. |
| Q5 | Preview… | A preview job is created **held**: not claimable, so the runner can't optimize sub-sizes while the user is still deciding. The panel leases the main item itself (`POST /items/{id}/claim`), shows the comparison, and on **Replace** posts that result and releases the job to the queue; **Cancel** cancels it. |
| Q6 | Leader tab | One runner per (site, user) per browser: `navigator.locks.request( 'open-optimizer-runner-<blog>-<user>' )`. **Web Locks requires HTTPS** (MDN: "available only in secure contexts"), and the dev site's classic-uploader tests run on http. On insecure origins, a `localStorage` lease (tab ID plus expiry, renewed every 2 s, taken over after 6 s) elects the leader instead. Server leases still prevent double processing if two tabs ever both run. Other tabs mirror the leader's state over `BroadcastChannel` (Baseline, no HTTPS requirement). |
| Q7 | Leases | `POST /queue/claim` leases up to *n* items for **120 s** (filter `open_optimizer_lease_seconds`) with a fresh token per item. The runner renews in-flight items every 30 s (`POST /queue/heartbeat`). On `pagehide`, the runner sends `navigator.sendBeacon( '/queue/release' )` with its tokens, so the next page reclaims them right away; if the beacon is lost, the lease simply expires. Claiming is one conditional `UPDATE … WHERE status = 'queued' AND (lease_expires IS NULL OR lease_expires < NOW()) … LIMIT n` stamped with a claim ID, so two runners can't take the same item. Lease tokens are no longer issued when a job is created. |
| Q8 | Leaving a page mid-item | WordPress admin pages are full page loads, so an in-flight item is lost on navigation; it's released and restarts on the next page. A `SharedWorker` would survive navigation but isn't Baseline Widely Available, so it's not allowed. The stage 3 `beforeunload` warning is **removed** (work resumes on the next page); it stays only while a preview is open. |
| Q9 | Job statuses | `held` (preview) → `queued` (nothing claimed yet) → `running` (an item was claimed) ⇄ `paused` → `done` \| `cancelled`. Busy checks (Optimize, Restore, purge) treat `held`, `queued`, `running` and `paused` as active. "Delete all backups" still refuses while any job is active, and its message points to the Queue page. |
| Q10 | Pause | Per job, persisted on the server. In-flight items finish and their results are accepted; nothing new is claimed. The widget's **Pause** pauses all of the user's active jobs; **Resume** resumes them. New uploads while paused create new, unpaused jobs. |
| Q11 | Take over | A manager can take over any active job, including a running one: owner and `lease_owner` move to the manager, live leases are revoked (the old runner gets 409 on its next call and drops the item), and the log records both users. The confirmation says when the owner's browser is working on it right now. |
| Q12 | Adaptive concurrency | Start with **1 worker**; the ceiling is `min( hardwareConcurrency − 1, 4 )`, at least 1. Every 4 completed items, compare throughput in **megapixels per second** (items vary too much for items/min). Add a worker if it improved by at least 10%. Drop one on a worker crash, an out-of-memory error, a 5xx, or a slowdown over 25%, and hold for 8 items before climbing again. A **pixel budget** (twice `max_megapixels` in flight) keeps two huge images from decoding at once; claims carry each item's width and height. |
| Q13 | Idle discovery | When idle, the runner learns about new work from three signals: (1) WordPress **Heartbeat**, through a `heartbeat_received` filter that returns the user's queued count (no extra requests; 15 to 120 s), (2) upload events in this tab (`wp.Uploader` success, and an `apiFetch` middleware that sees `/wp/v2/media` and `/finalize`), (3) a `BroadcastChannel` "wake" from other tabs. While busy, it claims again as items finish. |
| Q14 | Unsupported browser | It claims its owner's items and records `skipped: browser-unsupported` (logged, final), as in stage 3 and as the definition says. The widget explains why. |
| Q15 | Deleted media | `delete_attachment` marks the attachment's queued items `skipped: deleted` and finishes their jobs (logged). This replaces the 404 → `failed: missing` path for deletions; a missing file on disk stays `failed: missing`. |
| Q16 | Where the runner loads | Every wp-admin page (not the network admin, not the front end) for users with the optimize capability once setup is complete. The entry script is small; the worker and codecs load only when there is work. |
| Q17 | Queue page | **Media › Optimization Queue**: active jobs (all users' for managers, own for others) with type, owner, progress, status, and Pause/Resume/Cancel/Take over; below it, jobs finished in the last 24 hours; at the top, this browser's runner stats. Per-file history is stage 6's logs. |

## Server design

### Schema (version 3)

- `oo_jobs`:
  - `status` gains `held` and `paused`.
  - Add `attachment_id bigint unsigned NOT NULL DEFAULT 0`, the job's attachment for single-attachment jobs; bulk
    (stage 5) leaves it 0.
  - Add `taken_over_from bigint unsigned NOT NULL DEFAULT 0`.
  - Index `(owner_id, status, priority)` for claims.
- `oo_job_items`:
  - Add `claim_id char(32) NOT NULL DEFAULT ''`.
  - Add `width`/`height int unsigned NOT NULL DEFAULT 0` (from `FileSet`) for the pixel budget.
  - Index `(status, lease_expires)`.

### Classes

- **`Queue/JobRepository`**:
  - `create()` takes a status and stops issuing lease tokens.
  - `claim( $user_id, $is_manager, $count )`: a conditional UPDATE in priority order (own jobs, plus unowned ones for
    managers), then a SELECT by claim ID.
  - `renew( $tokens )`, `release( $tokens )`, `set_status()` with allowed transitions, `reassign()`, `counts_for( $user )`,
    and `list( $filters )` for the Queue page.
- **`Queue/JobService`**:
  - `start()` gains `$type` and `$status` (`manual`/`upload`, `queued`/`held`).
  - Adds `pause()`, `resume()` and `take_over()`, each under `Lock::with()` on the job's attachment.
  - `record()` also requires an unexpired lease.
  - A job becomes `running` on its first claim and `done` when no item is queued or leased.
- **`Queue/UploadHook`** (new): `wp_generate_attachment_metadata` at priority 100 (after other plugins):
  - Context `create` with sizes, or with none on a request that didn't set `generate_sub_sizes=false` (server
    pipeline, WP-CLI, REST, app) → enqueue.
  - Context `create` on a REST request with `generate_sub_sizes=false` → wait.
  - Context `update` on the `/wp/v2/media/{id}/finalize` route → enqueue.
  - Only when `automatic` and `setup_complete` are set, the attachment is supported, it has eligible files, and it
    has no active job.
  - Owner: the current user, else the attachment's author, else 0 (unowned).
  - Filter `open_optimizer_enqueue_upload( bool, $attachment_id )`.
- **`Rest/QueueController`** (new):

  | Method & route | Permission | Purpose |
  |---|---|---|
  | `POST /queue/claim` `{ count }` | optimize | Lease up to `count` (at most 8) items: id, job, fileKey, token, width, height, plus each job's options and `maxUploadBytes` |
  | `POST /queue/heartbeat` `{ tokens[] }` | optimize | Renew leases; returns the tokens no longer valid (cancelled, paused or taken over) |
  | `POST /queue/release` `{ tokens[] }` | optimize | Return leased items to the queue (`sendBeacon` posts form data with `_wpnonce`) |
  | `GET /queue` `{ scope: mine\|all, finished }` | optimize; `all` needs manage | Jobs for the widget and the Queue page |
  | `POST /jobs/{id}/pause` · `/resume` | owner or manage | |
  | `POST /jobs/{id}/takeover` | manage | |
  | `POST /items/{id}/claim` | owner | Lease one item of a held job (preview) |
  | `POST /jobs/{id}/release` | owner | Held → queued (after Replace) |

  `GET /items/{id}/source` and `POST /items/{id}/result` stay, now checking the lease.
- **`Admin/QueuePage`** (new): the submenu page and mount point.
- **`Admin/Runner`** (new): enqueues the runner bundle on every admin page and adds the admin bar node and
  Heartbeat filter.

### Hooks added (documented in `docs/hooks.md`)

- **Filters:**
  - `open_optimizer_enqueue_upload`
  - `open_optimizer_lease_seconds`
- **Actions:**
  - `open_optimizer_job_paused`, `open_optimizer_job_resumed` (`$job_id`)
  - `open_optimizer_job_taken_over` (`$job_id, $from_user, $to_user`)

## Browser design

- **`src/runner/api.js`**: REST calls (claim, heartbeat, release, source, result), moved from `single-job.js`.
- **`src/runner/leader.js`**: `becomeLeader( name, onLead )`, using Web Locks or the `localStorage` fallback
  (Q6), with state shared over `BroadcastChannel`.
- **`src/runner/pool.js`**: N workers built with `createWorkerClient()`, the pixel budget, and per-item timing.
- **`src/runner/controller.js`**: a pure function from a history of (workers, megapixels, ms, errors) to the next
  worker count (Q12), so it can be unit-tested without timers.
- **`src/runner/queue-runner.js`**: the claim loop, the heartbeat timer, release on `pagehide`, wake signals (Q13),
  and per-item processing (reusing stage 3's `runItem` logic: source errors, upload limit, retry once). It emits
  state: `{ workers, maxWorkers, inFlight, queued, done, mpPerSecond, avgEncodeMs, bytesSaved, paused, unsupported }`.
- **`src/admin/runner/`**: the entry script for every admin page. It starts the runner when this tab leads, and
  renders the admin bar widget in all tabs. The popover uses `@wordpress/components` `Popover`/`Dropdown`, and
  completion messages go through `wp.a11y.speak`.
- **`src/admin/queue/`**: the Queue page (a `DataViews`-free table, to keep the bundle small).
- **`src/admin/media/`**: Optimize posts the job and wakes the runner; the panel subscribes to runner state for its
  attachment. Preview uses the held-job flow (Q5).

## Steps (one commit each)

1. **Schema and repository.** Schema 3, statuses and transitions, claim/renew/release with leases, pause, resume,
   take over, `delete_attachment` handling. PHPUnit, including two `wpdb` connections claiming at once (no item
   leased twice), lease expiry, and every transition.
2. **Queue REST API.** `QueueController`, lease checks on source and result, held jobs and item claim, takeover
   revoking live leases, and the `GET /media/{id}` changes (no tokens in the payload). PHPUnit permission matrix
   (admin / author / editor / subscriber; own and others' jobs; unowned jobs).
3. **Upload enqueue.** `UploadHook` for both pipelines, the setup and automatic gates, the owner rules, and the
   filter. PHPUnit simulating each context; e2e follows in step 5.
4. **Runner core.** `api`, `leader`, `pool`, `controller`, `queue-runner`. Vitest with fake workers, a fake
   `navigator.locks`, `localStorage` and `BroadcastChannel`, and a fake clock: priority order, retry once, release,
   lease loss, adaptive steps up and down, the pixel budget.
5. **Runner on every admin page and widget.** `Admin/Runner`, admin bar widget, Heartbeat wake, upload wake.
   Playwright:
   - Upload through the classic uploader (http) and the block editor (https). Both get optimized without visiting
     the Media screen.
   - Navigate mid-queue; the work resumes.
   - Two tabs; only one runs workers.
   - axe on the widget.
6. **Media panel on the queue.** Optimize and preview through the runner; `beforeunload` removed except during a
   preview; existing `media.spec`/`compare.spec` updated.
7. **Queue page.** List, Pause/Resume/Cancel/Take over, stats. Playwright: an author's job taken over by an
   administrator in a second browser context, with the author's tab dropping its item; pause and resume; axe.
8. **Docs and outcome.** `docs/hooks.md`, readme FAQ ("keep an admin tab open for large queues"), and the Outcome
   section here.

## Verification

- `composer test` (single-site and multisite), `composer lint`, `composer phpstan`; `npm test`,
  `npx wp-scripts lint-js src tests`; `npm run build`, then `npx playwright test`.
- Opt-in: `OO_SAMPLE_IMAGES=… npx playwright test` runs the Pixel photos through automatic upload on both pipelines
  and checks that their gain maps survive.
- By hand on https://oio.local: upload several large photos in the block editor, then move between admin pages.
  Watch the widget's worker count climb and the queue drain. Pause, resume, and close the tab mid-item, then
  reopen. Take over from a second user.

## Out of scope (later stages)

- **Stage 5:** bulk jobs (priority 3) and regenerating missing sizes; the stale-backup rule for regenerated files.
- **Stage 5 (from PR #4 review):** `GET /queue` lists the newest 100 active jobs with no pagination, so a larger
  queue (bulk makes one job per image) is cut off on the Queue page, and the widget's Pause/Resume, which act on
  that list, miss the rest. Stage 5 adds pagination (or grouping by bulk run) to the Queue page and server-side
  pause/resume of every job the runner works on.
- **Stage 6:** the logs UI and retention.
- **Stage 8:** processing for uploads whose owner never opens wp-admin (they wait in the queue until then, or until
  a manager takes them over).

## Outcome (completed 2026-11-04)

All eight steps are done, one commit each on `feat/stage-4`. Differences from the plan above:

- **Runner before setup:** the runner loads for users who may optimize even before setup is confirmed, because
  manual Optimize needs it. Automatic upload jobs still wait for setup (`UploadHook`).
- **Lease tokens:** one random token per claim, shared by the items leased together; `lease_token` doubles as the
  claim ID, so no `claim_id` column. A result is accepted while its token still matches, even after the lease
  time ran out; a reclaim or takeover rotates or clears the token, which is the real guard.
- **Schema 3:** `oo_jobs.attachment_id` and `taken_over_from`, `oo_job_items.width`/`height`, and
  `oo_log.taken_over_from` (the log keeps both users after a takeover).
- **Steps 1 to 5 kept the stage 3 page runner working** by leasing a whole job to its owner when the panel loaded
  it (`JobRepository::lease_all()`); step 6 removed it with the page runner (`single-job.js`). The shared per-item
  logic is `src/runner/item.js`; the preview is `src/runner/preview.js`.
- **Claim response** also carries `claimable` (queued items left), so the widget's count stays current without
  waiting for a heartbeat.
- **Widget panel:** the admin bar resets every descendant's styles (`#wpadminbar *`), so the panel is a disclosure
  rendered in a portal on `<body>` instead of a `Popover` inside the bar. Escape and outside clicks close it.
- **Takeover:** a 403 `open_optimizer_not_owner` on the old owner's next call is treated like a 409, so its runner
  drops the item quietly.
- **Media panel:** `GET /media/{id}` returns the active job's summary (status, counts, `can`) and `lastRun` (each
  file's outcome in the last finished job), so per-file results survive a reload. While a job is active the panel
  refreshes on runner events and when a shared page-wide poll of `GET /queue` (every 5 seconds) sees its job
  change (the runner may be in another browser). The summary now updates
  per file, so the e2e `optimize()` helper waits for the Cancel button to go away.
- **Deleted media:** queued items become `skipped: deleted` without `open_optimizer_item_skipped` (the attachment is
  being deleted); the job finishes and is logged.
- **Controller:** on a plateau (less than 10% gain, less than 25% loss) the worker count stays; it doesn't step back.
- **Tests:** PHPUnit's plugin tables are temporary, so a second `wpdb` connection can't see them; concurrent claims
  are covered by the conditional UPDATE plus sequential claim, renew and takeover tests rather than two
  connections. The stage 3 manual-optimize e2e specs run with automatic optimization off (`settingsDuringAll`).
  `authCookies()` in `tests/e2e/wp.mjs` signs in any user (the takeover test uses an author).

Test counts: PHPUnit 118 (single site: 1 multisite-only skip), Vitest 128 (+8 opt-in), Playwright 50 (+6 opt-in);
`OO_SAMPLE_IMAGES` compare suite 4 passed.

### Code review fixes (PR #4)
- **Runner:** an auth stop (401/403) is undone by the next wake, which Heartbeat only sends while signed in.
  `open_optimizer_locked` (the image is busy) is retried three times, 2 seconds apart, instead of being taken as
  "closed". Heartbeat wakes keep an error backoff; uploads, other tabs and Resume still cut it short. A lost
  lease is forgotten when its item ends, so the same runner can claim and record it again.
- **Held previews:** the compare view renews the previewed file's lease every 30 seconds; leaving the page
  cancels the held job by beacon; the server cancels held jobs with no live lease and unchanged for 15 minutes
  (`JobService::HELD_SECONDS`) when a job starts, a runner claims, or the queue is listed.
- **Uploads:** core's retry for sizes that failed part-way (REST `/post-process`, admin-ajax
  `media-create-image-subsizes`) also queues the upload, unless the first pass already made a job.
- **Widget:** Pause and Resume act on the jobs the runner claims: the user's own, plus unowned ones for
  managers. The summary counts the same jobs, with one `GROUP BY status` query.
- **Leader on http:** the `localStorage` lease lasts 90 seconds (renewed every 2), which outlasts the
  once-a-minute timers of a throttled background tab; a closing leader removes it and the other tabs take over
  on the `storage` event.

Test counts after the review: PHPUnit 122, Vitest 133 (+8 opt-in), Playwright 52 (+6 opt-in).

### Copilot review fixes (PR #4)
- **Claims:** the lease UPDATE checks the job's status and owner again, so a job paused or taken over between the
  claim's SELECT and UPDATE isn't leased.
- **Held jobs:** taking over a held job queues it. A held job with no live lease (its preview was left, or
  Replace failed) offers "Continue optimizing" in the panel and "Continue" on the Queue page (`can.release`).
- **Panel:** a panel that loads its own status (the media modal) also loads `lastRun`.
- **Runner:** `stop()` aborts the run's signal, so items still downloading are dropped before encoding, retrying
  or posting; the pool only subtracts the pixels of workers it still holds after `terminate()`.
- **Deferred:** pagination of the queue (see Out of scope, stage 5).

Test counts after the Copilot review: PHPUnit 124, Vitest 135 (+8 opt-in), Playwright 54 (+6 opt-in).
