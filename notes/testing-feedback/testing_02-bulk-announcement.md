# Feedback batch 2: the end of a bulk run, announced once

Source: the outcome of `testing_02-announcements.md` (PR #44): on the Bulk page, "Bulk optimization finished." and
the toolbar widget's "Image optimization finished: 20 images, 4.1 MB saved." are both spoken when a run ends.

Branch `feat/bulk-announcement` off `main`, one commit per step, PR into `main`.

## What is there now

- The Bulk page says "Bulk optimization finished." or "Bulk optimization cancelled." when a run it saw active ends,
  without the result, which the page shows.
- Cancelling from the page says "Bulk optimization cancelled." twice: once for the button, once when the page
  reloads and sees the run gone.
- The widget announces every run of work that drains, except jobs a media panel on the page announces. It can't tell
  bulk jobs apart: a claimed file carries its job and image, not its bulk run.

## Decisions (approved 2026-11-21)

1. The Bulk page owns a bulk run's end, with the result in the words of the page's counts: "Bulk optimization
   finished: 20 images, 4.1 MB saved." or "Bulk optimization cancelled after 5 images, 1.2 MB saved." (images done
   or skipped, with plural forms).
2. Cancel from the page is announced once, by that message.
3. A claimed file carries its bulk run (`runId`, 0 outside a run). The Bulk page records the runs it announces next
   to the panel's jobs, and the widget leaves out files of those runs, as it does for a panel's jobs. On any other
   page the widget still announces the run.

## Steps (one commit each)

1. This plan.
2. `runId` on claimed files (PHPUnit); the widget leaves out the page's runs (Vitest); the Bulk page's message and
   one cancel (E2E with the exact list spoken, for a finished and a cancelled run).
3. Outcome.

## Verification

`bin/check` before every commit; `OO_BROWSERS=all` for the bulk and announcement specs (runner and admin UI).

## Outcome

Commits on `feat/bulk-announcement`: plan, the change, this outcome.

Small choices made while writing, within the decisions:

- **The count is images done or skipped**, not the progress bar's "finished" (which includes cancelled images), so
  a cancelled run says how many images it got through.
- **The record of what the page announces became `{ jobs, runs }`** on `window.openOptimizerAnnounced`
  (`announcedHere()` in `src/admin/runner/run-summary.js`); the widget is quiet when every file of the run is a job
  or a run in it.
- **`runId` is on every lease**, from a claim or a single-item claim (a preview), 0 outside a run.
- **CLAUDE.md**: the "one owner" rule names the Bulk page too.

Tests: PHPUnit for `runId` on claims (in and outside a run); Vitest for the widget leaving a bulk run to the Bulk
page and still counting an upload in the same drain; `bulk.spec.mjs` asserts the exact list spoken for a finished run
(after the runner is idle) and a cancelled one. Both failed against the code before (the widget's message plus
"Bulk optimization finished.", and "Bulk optimization cancelled." twice). The bulk and announcement specs passed in
Firefox and WebKit. `runnerIdle` moved into `tests/e2e/speech.mjs`.
