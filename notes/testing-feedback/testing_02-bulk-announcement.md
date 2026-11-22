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
