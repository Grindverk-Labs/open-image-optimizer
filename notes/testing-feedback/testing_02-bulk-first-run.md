# Feedback batch 2: a first bulk run on a fresh install

Source: the user, testing 0.9.4 on a fresh install (2026-11-23):

- "shortly after installing fresh, I went to bulk optimize the existing media library. There was a screen that asked
  for the compression settings. One odd thing on that screen: there was a radio button that said something about all
  images and had a count. but there were no other options for radio."
- "After that screen, I got the bulk screen that said no images would be compressed while it was compressing images.
  Very confusing"
- The screenshot shows the "will not optimize anything until its settings are confirmed" notice above "Bulk
  optimization in progress", "Images 6 of 24 (0 skipped)", and Files and Saved twice with different numbers
  (44 and 53 skipped).

Branch `fix/bulk-first-run` off `main`, one commit per step, PR into `main`.

## What is there now

- Confirming the settings only gates automatic optimization of new uploads (`UploadHook`). `POST /bulk` and
  "Optimize this image" never check it, so a bulk run can compress the whole library with settings nobody has
  reviewed, under a notice that says nothing is optimized.
- The "screen that asked for the compression settings" is the Bulk page's start form (it has the lossy PNG box). Its
  Images radio group only gets a second option when the page is opened with a Media Library selection; otherwise it
  is one radio, "All supported images (24)".
- The run panel shows the run's counts (Images, Files, Saved, from the server), then the toolbar widget's `Stats` for
  this browser (Workers, Speed, Average time per file, and its own Files and Saved, which count everything this
  browser did since it loaded, queue work included).
- An image whose job finished counts as done even when none of its files was optimized.
- Why every file was skipped on that site is not known yet (the log has the reasons); this plan does not change it.

## Decisions (approved 2026-11-24)

1. A bulk run needs confirmed settings. Before confirmation the Bulk page shows, in place of the start form's
   controls, "Confirm the plugin's settings before a bulk run, so your images are optimized the way you want." with
   a "Review settings" link, and `POST /bulk` refuses with `open_optimizer_setup_incomplete` (409). "Optimize this
   image" stays allowed: it is an explicit action on one image. The notice becomes "Open Image Optimizer will not
   optimize new uploads or start a bulk optimization until its settings are confirmed."
2. With no Media Library selection, the start form says "All 24 supported images in the Media Library will be
   optimized." instead of a lone radio. The radios show only when a selection gives a second choice.
3. The run panel keeps the run's Images, Files and Saved; from this browser it shows only Workers, Speed and Average
   time per file.
4. An image none of whose files was optimized counts as skipped, so the run reads "6 of 24 (6 skipped)" there.

## Steps (one commit each)

1. This plan.
2. Settings must be confirmed before a bulk run: `POST /bulk` refuses, the Bulk page says so with a link, and the
   notice says what waits; PHPUnit and E2E.
3. The start form: a sentence instead of a lone radio; E2E.
4. The run panel: the browser's Files and Saved left out; E2E.
5. An image with nothing optimized counts as skipped; PHPUnit.

## Outcome

- Steps 2 to 5 as planned. The refusal (409) is in `BulkController::start`, not `BulkService::start`, so tests and
  code that start a run directly are unchanged; the controller tests confirm the settings (with automatic off, so
  their uploads get no jobs of their own).
- Before confirmation the Bulk page keeps its intro and shows the message as a warning `Notice` with the link, not
  announced (a standing remark); the radios, boxes and Start are left out.
- The sentence without a selection has a singular ("The 1 supported image in the Media Library will be optimized.")
  and an empty library ("There are no supported images in the Media Library.").
- `Stats` takes `totals` (default true): the Queue page's "Optimizing in this browser" card keeps the browser's Files
  and Saved, since it says what they count.
- docs/hooks.md: `open_optimizer_bulk_finished` says an image with nothing optimized is `skipped`. The readme's
  installation step says no bulk optimization starts before confirmation.
- Why every file was skipped on the tester's site is still open: it needs that site's log.
