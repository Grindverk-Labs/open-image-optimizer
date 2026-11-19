# Feedback batch 2: optimization progress on the Media pages

Source: `testing_02.md`, "Especially when bulk uploading, it would be nice to see a compression progress on the
Media page". Branch `feat/media-progress` off `main`, one commit per step, PR into `main`.

## Goal

While images are optimized, the Media Library and Media > Add New show how far the user's queue has got, counted
in images, and the admin bar widget shows the same figure on every admin page without being opened.

## What is there now

- The leader tab's runner state reaches every admin tab (BroadcastChannel, then the `open-optimizer:runner`
  window event). It counts files (job items), and only since the page loaded.
- The admin bar widget says "Optimizing: N files left". An image is 5 to 10 files, so 10 uploads read as 80.
- List view panels follow their own image. Grid view and Add New show nothing while uploads are optimized.
- The classic uploader wakes the runner only when the whole upload queue has finished, so during a long upload
  nothing is optimized until the end (or the next Heartbeat tick). On Media > Add New it never did (see Outcome).

## Decisions (approved 2026-11-18)

1. Two surfaces from one model: a progress notice ("strip") under the heading of the Media Library (list and
   grid) and Media > Add New, and a progress ring with an image count on the closed admin bar widget.
   No block editor snackbar and no site-wide strip.
2. The unit is images (jobs). The bar and the ring advance by files, so they keep moving through a large image;
   a spinner and the name of the image in progress show that work is going on.
3. "Your queue": what this user's runner works on (their jobs, plus unowned jobs for managers), as the widget
   already counts. Other users' work is not shown.
4. A bulk run gets its own line ("Bulk optimization: 412 of 2,300 images") next to the uploads line, because
   uploads jump ahead of the run and one merged total would move around. Only the run's owner sees it.

## Design

### The batch

There is no "batch" in the data: every upload is its own job. The server derives one, without storing anything:

- Start from the claimable jobs (queued or running) outside bulk runs that the user's runner works on.
- Add finished (done) and paused jobs of the same scope whose last change is at most 60 seconds before the
  earliest job already in the batch was created, newest first, repeating as the batch grows backwards. With
  nothing claimable the batch is anchored at the current time, so a batch that just finished is still reported
  for 60 seconds.
- Cancelled jobs are left out. Only the last day and at most 2000 jobs are looked at.

The 60 seconds joins uploads that arrive more slowly than they are optimized into one batch instead of many
batches of one.

`Queue\Progress::for_user()` returns:

```
batch: { id, total, finished, paused, uploads, filesTotal, filesFinished, bytesSaved }
bulk:  { total, finished, status } or null
```

`id` is the lowest job ID of the batch (0 for none), so a page can tell a new batch from the one it dismissed.
`bytesSaved` sums the log records of the batch's jobs.

It is carried by what already travels: `Runner::summary()` (page load, Heartbeat, pause and resume answers) and
the answer to `POST /queue/claim`, which the runner asks for after every file. No new route and no polling. The
claim answer also names each job's main file, for "Working on photo.jpg".

### Runner

- State gains `progress` (from each claim) and `inFlight[].name`.
- The uploaders wake the runner after every file, not only when the upload queue has emptied.

### Widget

- Closed label: "Optimizing: 7 of 20 images", or "Bulk optimization: 412 of 2,300 images" when only the run is
  left. A ring replaces the dot while the figures are known; it is decorative (the label has the numbers).
- The panel's numbers stay per file, as they describe this browser's runner.

### Strip

- PHP prints a hidden mount point at `admin_notices` on the `upload` and `media` screens; core moves notices
  under the heading. The runner bundle renders it from the same store as the widget.
- Shown when the batch has two or more images, or any upload, or the user's bulk run is active. One manual
  Optimize click is left to its panel, so the list does not shift under the pointer.
- When the batch finishes it stays ("20 images optimized, 3.4 MB saved") until dismissed, again to avoid a
  shift a few seconds later. A page that loads after the batch finished shows nothing.
- `<progress>` elements with labels; no live region (the widget already announces the end of a run).

## Steps (one commit each)

1. This plan.
2. Server: `Queue\Progress`, `progress` in the summary and the claim answer, the file name per claimed job.
   PHPUnit.
3. Runner: `progress` and names in the state, wake after each uploaded file. Vitest.
4. Widget: ring and image counts. E2E.
5. Strip on the Media pages. PHPUnit for the mount point, E2E with axe.
6. Outcome. (The readme changelog is written with the next version bump, as for 0.9.2.)

## Verification

`bin/check` before every commit. Step 5 changes the admin UI, so `OO_BROWSERS=all bin/check e2e` once at the end.

## Out of scope

- Badges on grid tiles (option 3) and status on the Add New file rows (option 4).
- A snackbar in the block editor.
- Other users' queues, and site-wide totals for managers.
- The "x of y" wording inside the panel and the per-file spinner there (separate items of this batch).

## Outcome

Commits on `feat/media-progress`: plan, server (`Queue\Progress`), runner state and per-file wake, a fix for
the classic uploader, widget and strip together, this outcome.

Deviations:

- **Steps 4 and 5 are one commit.** The widget and the strip share the progress helpers
  (`src/admin/runner/progress.js`) and the store, and were finished together.
- **A pre-existing bug, fixed in its own commit.** On Media > Add New, core makes the classic uploader in a jQuery
  ready callback, which jQuery 3 runs after `window.load`. The runner bound its listeners on `load`, when
  `window.uploader` did not exist yet, so classic uploads were never woken by the uploader: they waited for the
  next Heartbeat tick (15 to 60 s). It now binds on jQuery ready and looks once more after the other ready
  callbacks.
- **Files still uploading count as images to come** (`withUploads`, `uploading` in the store, this tab only).
  Without it, when optimization outpaced a multi-file upload, the strip said "Optimization finished: 1 image"
  while the second file was still uploading. Their files are estimated from the batch's average per image, so the
  bar doesn't jump back when they arrive. Other tabs don't know about them.
- **Widget label without a batch.** "Optimizing images" (no count) when the runner works but the batch has
  nothing left, e.g. the only work is a preview's held job.

Notes:

- The batch exists only to give "of how many" (the bar and the finished summary). Kept by the user's choice
  (2026-11-18) with a fallback: if testers find it confusing, replace it with the plain queue state ("13 images
  left" and a spinner). That keeps the image counts, the strip, and the uploader fix, and drops `Queue\Progress`'s
  batch query, `withUploads` and `nextShown`.
- Continuous activity chains into one batch: the e2e suite, which uploads every few seconds, builds batches of
  dozens of images. The tests match counts with patterns for that reason.
- The REST claim answer gains `progress` and a `name` per job; `Runner::summary()` (page config, Heartbeat,
  pause and resume answers) gains `progress`. No new route and no polling.
