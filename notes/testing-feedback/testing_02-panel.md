# Feedback batch 2: progress in the optimization panel

Source: `testing_02.md`, two items:

- "On an image (media) screen, after clicking optimize, we get a progress notice showing "x of y." People might be
  surprised to see many 8 images being generated when clicking optimize on a single image."
- "In the Optimization panel, show a spinner or progress meter for each image until we have the final size and it
  is completed."

Branch `feat/panel-progress` off `main`, one commit per step, PR into `main`.

## What is there now

- While a job runs, the panel says "Optimizing 3 of 8 files…". Nothing says what the files are; the user clicked
  one image.
- "File details" is collapsed. Its rows show each file's current size until the file is done, so a file that is
  waiting, one being encoded and one that has not been looked at yet read the same.
- The panel learns per-file results from the runner's `finished` events (this browser only) and refreshes its
  status after every runner event, or every 5 s from the shared queue poll when another browser does the work.

## Decisions (approved 2026-11-19)

1. The progress line leads with the image, then counts sizes, WordPress's own word for them:
   "Optimizing this image…" with a spinner, a progress bar, and "3 of 8 sizes done".
2. The whole panel says "sizes" instead of "files": the paused text, the announcement when a job finishes, the
   summary's "6 of 8 sizes", the restore messages, and "File details" becomes "Sizes". Where two sizes share one
   file the count is by file, so it can be one lower than the size names listed.
3. Each size in the list shows its state: "1.2 MB, waiting", a spinner and "1.2 MB, optimizing…", then the
   result. When a job starts, the list opens in Attachment details and on the edit screen, and never closes on
   its own. The list-table column keeps it collapsed (eight rows would make the table row very tall).

## Design

### Server

`MediaController::status()` adds `activeJob.files`: the state of each of the attachment's files in the job, keyed
by file key, `{ status, reason }`, where `status` is `waiting` (queued, no live lease), `working` (queued, leased)
or the item's final status. No lease tokens. The panel already refreshes after each runner event and from the
queue poll, so this also works when the runner is in another browser.

### Panel

- A size's state is this browser's last result for it if there is one (it arrives before the refresh), else
  `activeJob.files`. The results of an earlier run are cleared when the panel sees a new job.
- `fileText()` gains the `waiting` and `working` states. The row of a working size has a spinner.
- The progress line keeps `role="status"`: "Optimizing this image…" and the count are announced as before; the
  bar is labelled "Sizes optimized" and the spinner is decorative.
- The list is a controlled `<details>`: it opens when a queued or running job appears (not in the column), and
  the user can close it.

## Steps (one commit each)

1. This plan.
2. Server: `activeJob.files`. PHPUnit.
3. Panel: progress line, per-size states, the list opening. Vitest for `fileText()`, E2E.
4. "Sizes" across the panel. E2E strings.
5. Outcome.

## Verification

`bin/check` before every commit. The panel is admin UI: `OO_BROWSERS=all bin/check e2e` once at the end.

## Out of scope

- The Media page strip and the admin bar widget (already in images, PR #39).
- Per-size bars: the worker reports no progress inside one encode, so a size can only be waiting, working or done.
- "Original copies" wording (a separate item of this batch).
