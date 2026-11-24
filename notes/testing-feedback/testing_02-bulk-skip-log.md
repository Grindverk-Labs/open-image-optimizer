# Feedback batch 2: skipped images in a bulk run and the log

Source: the user, testing 0.9.5 on a remote server (2026-11-24): "During bulk optimization, it said some images were
skipped. When I reviewed the log, I set the Outcome to skipped and it showed zero records".

Branch `fix/bulk-skip-log` off `main`, one commit per step, PR into `main`.

## What is there now

- A run settles some images as skipped before they get a job: every file already optimized with the current
  settings (`nothing-to-do`), another optimization under way (`busy`), an unsupported format, or files shared with
  another image. Only images deleted while waiting are logged (`Logger::log_bulk_skip`); the others never reach the
  log, though the Bulk page counts them as skipped.
- Since 0.9.5 (#50) an image none of whose files was optimized counts as skipped, but when some of its files failed,
  its log row says failed.

## Decisions (approved 2026-11-24)

1. Every image a run skips gets a log row with its reason, already-optimized ones included ("nothing left to
   optimize"), so the Outcome filter finds as many skipped rows as the run counts. A re-run over an optimized library
   adds a row per image; retention clears them.
2. The run's image counts follow the log's outcomes: an image with a file optimized is optimized, one with a failed
   file and none optimized is failed, the rest are skipped. The Images line reads "24 of 24 (18 optimized, 5 skipped,
   1 failed)".

## Steps (one commit each)

1. This plan.
2. Log every image a run skips before it gets a job, with its reason; PHPUnit.
3. Image counts by outcome: bulk images can be failed, the Images line names optimized, skipped and failed, and the
   end-of-run message and progress count failed images as finished; PHPUnit, E2E, docs/hooks.md.

## Outcome

- Steps 2 and 3 as planned. `settle_deleted` became `settle_skipped`, which logs any reason; the only other way an
  image was settled without a job (`settle`) now goes through it, so every skip is logged once, when the image's
  status changes.
- An already-optimized image's record names its main file only, as a deleted image's does; its reason reads
  "nothing left to optimize" in the log and the media panel's history.
- `BulkRepository::counts()` and the run summary have `failed`; the Bulk page's Images line, the end-of-run message,
  the Queue page and the toolbar progress count failed images as finished. A cancelled job's image stays cancelled.
- docs/hooks.md: `open_optimizer_bulk_finished` lists `failed` and what each image status means.
- The 0.9.5 release PR (#51) was still open when this branch was made off `main`; these changes need their own
  changelog entry.
