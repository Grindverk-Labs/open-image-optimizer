# Max image size

Plan for option 1 of `notes/max-image-size-findings.md`, built before the audit (pre-audit plan, step 6). The
user's answers: M1 disk space is the problem, M2 start with option 1, M3 discarding full resolution is
acceptable as a clearly worded opt-in (as Imsanity does), M4 before 1.0. The decisions below were drafted as
defaults while the user was away (pre-audit decision 3) and approved by the user on 2026-11-30.

## What WordPress does (checked in 6.6, 6.7, 6.8 and 7.1 sources)

- Uploads over `big_image_size_threshold` (2560 by default) get a `-scaled` file that becomes the attached
  file; the full-size upload stays as `original_image` in the metadata. JPEG and WebP from 5.3; **PNG only from
  6.8** (6.6 and 6.7 skip PNGs, core #48736).
- 7.1's client-side media processing (block editor, HTTPS) skips server scaling (`big_image_size_threshold`
  forced to false on that upload) and sends its own `-scaled` file through the sideload endpoint. The browser
  gets the threshold from the REST index (`image_size_threshold`), read through the same filter with
  placeholder arguments (`2560, [0, 0], '', 0`), so one filter covers both paths if it doesn't need the file.
- Core reads `original_image` for: the originally uploaded dimensions when finding missing sizes
  (`wp_get_missing_image_subsizes`), the file sizes are regenerated from (`wp_update_image_subsizes`), the
  "Original image" link on the attachment edit screen and in the media modal (`wp_prepare_attachment_for_js`'s
  `originalImageURL`), matching an image file to its metadata (`wp_image_file_matches_image_meta`, for srcset),
  and deleting the attachment's files (`wp_delete_attachment_files`). Each falls back to the
  attached (scaled) file when the metadata has no `original_image`.

## Decisions (approved 2026-11-30)

1. **A setting for the largest size WordPress keeps as the main image**, on the Settings screen beside the
   output choices: "WordPress default (2560 pixels)", "Another size" (a number of pixels, 1000 to 10000), or
   "Don't scale large images". Stored as `max_size: { mode: default|custom|off, px }`. Applied through
   `big_image_size_threshold` at priority 10, so other plugins' filters can still change it after us. It works
   without the file, so the REST index value (client-side processing) follows it. New uploads only, as in core.
2. **Opt-in "Delete the full-size upload"** (off by default), under that setting: once WordPress has made the
   `-scaled` file, the full-size upload is deleted and `original_image` removed from the metadata. Worded
   plainly: the full resolution is gone, sizes can never be made larger than the scaled image, and Restore can't
   bring it back. Runs on `wp_generate_attachment_metadata` before the upload hook queues the job (priority
   900; the job's at 1000), and at the client-side flow's finalize. Skipped for offloaded images (WP Offload
   Media: the bucket's copy would be left behind) and when the scaled file is missing.
3. **For images already in the library**, a "Delete full-size uploads now" button with the count and the space
   it frees, like "Put the original images back now": administrators only, batched with progress, the result
   announced; e2e stubs it on the dev site (`guardSiteWide`) and runs it for real on compat sites. It also
   deletes Open Image Optimizer's original copy of each such file and its records.
4. **The plugin still never resizes.** WordPress does the scaling, as today; the new destructive choice is the
   deletion. CLAUDE.md and the project definition say so.
5. **Readme and Site Health:** a FAQ ("Can it limit the size of uploaded images?"), the PNG-from-6.8 note in
   the setting's help, and the setting in Site Health's info section.
6. **Uninstall:** the setting goes with the others; deleted files stay deleted.

## Steps (one commit each)

1. Setting and threshold filter (PHP: Settings, a `Media\MaxSize` class; REST settings schema), with PHPUnit,
   including the placeholder-argument call and the REST index value.
2. Settings screen controls, help text, and e2e (axe, the saved value, an upload over the threshold scaled to
   it; the PNG case skips before 6.8 via `wpAtLeast()`).
3. Deleting the full-size upload on new uploads (server path and client-side finalize), with PHPUnit (files,
   metadata, originals and records, offloaded images skipped) and e2e on both upload paths.
4. The library action: REST endpoint, batched service with progress, Settings card, e2e (stubbed on the dev
   site, real on a compat site).
5. Docs: readme FAQ, hooks.md (any new hook), CLAUDE.md and project-definition wording, Site Health info.

## Outcome

- Built 2026-11-30 and 2026-12-01 on `pre-audit/max-size` (pre-audit step 6), with every decision as approved.
- **Order:** the full-size deletion for new uploads (plan step 3) came before the Settings card (step 2), so
  the card could show the toggle working; steps 2 and 4 then landed in one commit with their e2e.
- **The library action asks first.** "Delete full-size uploads…" opens an inline confirmation ("Keep them" is
  focused), like "Delete WebP copies…", since the deletion can't be undone; then batches with progress, one
  announcement at the start and one with the result. The result is announced before the count is refreshed
  (it lagged behind the text on the multisite compat site).
- **`MaxSize::drop_full_size()` returns what it did** (deleted, kept, failed) with the metadata, so the library
  action can count kept and failed images. A new filter, `open_optimizer_keep_full_size`, keeps chosen images'
  full-size uploads (docs/hooks.md).
- **Shared files are kept:** an image whose files another attachment names (`SharedFiles` owner or heir) keeps
  its full-size upload, since the other attachment's metadata still names it.
- **`UploadHook::should_enqueue()` is now public `ends_upload()`**, shared by the job queueing and the deletion,
  so both upload pipelines (server scaling on create, the block editor's client-side finalize) are covered.
- **Tests:** PHPUnit `MaxSizeTest` (threshold with and without the image, scaling, off, deletion and the job
  without the file, kept by default, by filter and outside uploads, sanitizing, the library service and its
  routes), `DiagnosticsTest` (the Site Health field); e2e `max-size.spec.mjs` (the card with axe, a classic
  and a block editor upload scaled to 2,000 pixels without their full-size file, the library action stubbed on
  the dev site and real on the compat sites). Dev site full `bin/check`: PHPUnit 363, Playwright 123 passed and
  11 skipped; the spec passes on the 6.6 and multisite compat sites.

- **Copilot review of #71** (handled 2026-12-02 with `/pr-feedback`, all seven accepted, fixed on
  `pre-audit/copilot-71` before 0.9.8 was tagged):
  1. The library action deleted the file before saving the metadata; a failed save left WordPress naming a
     missing file and the plugin's original forgotten. Now the metadata is saved first (nothing changes if that
     fails), the file deleted second (the metadata is put back if that fails), and the original forgotten last.
     The upload path can't be reordered: WordPress saves the metadata after the filter.
  2. and 3. A filtered `get_attached_file()` could point outside uploads, and both paths would delete a file
     there. `MaxSize::deletable()`, used by both, keeps the file unless the scaled image and the full-size path
     are inside uploads (`FileSet::key_for()`); the card doesn't count such files either.
  4. New uploads didn't check for shared files (importers and duplicators call `wp_generate_attachment_metadata()`
     on existing files). The check moved into `MaxSize::deletable()`, as one lookup (`SharedFiles::shared()`).
  5. The card counted a shared full-size file's bytes once per image; now once per file.
  6. The library batch looked up shared files per image; it now runs in `SharedFiles::batch()`.
  7. `docs/hooks.md`: `open_optimizer_keep_full_size` is also asked by the library action.
  Tests: `MaxSizeTest` gains a failed metadata save, a file that can't be deleted, a shared new upload, files
  outside uploads, the shared total and the batch's lookups; all but the undeletable file failed before.
- **Copilot review of #81** (handled 2026-12-02 with `/pr-feedback`, before 0.9.8 was tagged):
  1. and 2. Declined. Another plugin (a duplicator) could give a new attachment the same file between the
     shared-file check and the deletion, in the library action (the check is one scan per batch of 25) or at the
     end of an upload. The suggested fix, rechecking under the attachment's lock, doesn't close it: other
     plugins don't take that lock, and no hook lets us hold off attachment creation. A per-image recheck only
     narrows the window from seconds to milliseconds, at an unindexed query per image. If it happens, the new
     attachment still shows its scaled image; only its full-size file is missing. Recorded in
     `notes/audit-brief.md` section 4.
  3. Accepted. A library with an exact multiple of 25 full-size uploads makes one last request that finds no
     images; it still ran the shared-file scan. `FullSize::batch()` now returns early. Test: the library action
     test asks for the batch after the last one and counts scans.
- **Deletion removed before 0.9.8** (2026-12-03): decisions 2 and 3 (deleting the full-size upload, for new uploads
  and in the library) are out again. Copilot's review of #80 found that a file another attachment uses could be
  deleted, and posts may link to it too. Only the size limit (decision 1) ships. Reasons, and what the deletion
  needs before it returns: `notes/tools-page.md`. The code is in git at d761360.
