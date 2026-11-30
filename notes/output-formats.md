# Output formats: WebP (then AVIF) copies served with `<picture>`

Source: the user's brief (`notes/output-format-selection.md`). Investigation, measurements and the options
weighed: `notes/output-formats-findings.md`. Ships in 1.0, before the maximum image size item
(`notes/max-image-size-findings.md`).

Branch `feat/output-formats` off `main`, one commit per step, PR into `main`. Steps 2 to 10 can each be reviewed
on their own, but the feature stays hidden (no setting to turn it on) until step 5.

## What is there now

- The worker (`src/worker/pipeline.js`, `optimize()`) re-encodes each file in its own format and verifies the
  output: same format, same dimensions, smaller. One file in, at most one file out.
- The runner (`src/runner/item.js`) posts the report and the file to `POST /items/{id}/result`
  (`MediaController::post_result()`), which hands both to `JobService::record()` and `Replacer::accept()`: same
  MIME, same dimensions, smaller, original copy kept, file replaced at the same path.
- Every file of an attachment is one queue item (`FileSet::for_attachment()`: main file first, sizes small to
  large, `original_image` last). State is in `_open_optimizer` (`State::record_file()`), original copies in
  `_open_optimizer_originals`.
- `StaleGuard` drops original copies when WordPress writes a size file over one the plugin optimized.
- Nothing runs on the front end: everything is admin, REST or cron.

## Decisions (approved 2026-11-26)

From the findings' questions, all as recommended:

1. **Sidecar copies (Option A).** Every file stays where it is, optimized in its own format as today. A copy in
   another format is written next to it and served instead of it where WordPress renders the image.
2. **WebP first.** AVIF is the last step, after measuring `@jsquash/avif` in the browser worker.
3. **Off by default.** Turned on in the plugin's settings.
4. **Delivery:** `<picture>` with the original format as fallback (default when on); "Swap URLs" as a
   compatibility option.
5. **Compare view choices apply to that run only**, like lossy PNG today. No per-image settings.
6. **PNG copies are lossless WebP by default**; lossy when the run is lossy (a manual run with lossy PNG chosen, or
   a bulk run with it selected), as for PNG today.
7. **Ultra HDR (gain map) images get no copies**, logged with a reason. Their JPEGs keep HDR.
8. **Offloaded attachments get no copies** in this version.
9. **If Performance Lab's Modern Image Formats is active**, the settings warn and copies are not served.
10. **Ships in 1.0.**

Design (proposed here, for approval with the plan):

11. **Name and place.** The copy of `2026/11/photo-1024x768.jpg` is `2026/11/photo-1024x768.jpg.webp` (later
    `.jpg.avif`), in the same folder, public like the file. Keeping the full name means a copy can't clash with a
    real `photo-1024x768.webp` from another upload.
12. **Which files.** Copies are made for JPEG and PNG files that WordPress serves: the main file and its sizes.
    Not for `original_image` (WordPress never serves it; making its copy would cost the most time for nothing),
    not for WebP sources (AVIF only, in step 11), not for animated, CMYK or over-limit files (already skipped).
13. **One decode, several encodes.** The worker takes `targets` (for example `[ 'webp' ]`) and returns the
    optimized file as today plus one result per target. A copy is encoded from the same decoded pixels as the
    optimized file: from the original, never from the already-compressed output (no second generation).
14. **A copy must beat what it replaces.** It is kept only if it is smaller than the file that would be served
    without it: the optimized file when that was smaller, otherwise the current file. Otherwise it is skipped with
    `not-smaller`, per format, and not served. Same dimensions as its file, checked by header in the worker and
    again on the server.
15. **Orientation.** WordPress already rotates uploads with an EXIF orientation (the `-rotated` main file and its
    sizes are upright), and `original_image`, which keeps the tag, gets no copy. A served file that still has an
    Orientation other than 1 gets no copy (`orientation`), rather than relying on every engine honoring EXIF
    inside WebP and AVIF or adding a rotate step. Rare; revisit if logs show it.
16. **One request per file.** The copies are posted in the same multipart request as the optimized file
    (`file`, plus `webp`, later `avif`), with their reports inside the existing `report`. The server accepts or
    rejects each copy on its own: a rejected copy never fails the file. PHP's `post_max_size` covers the whole
    request; copies are smaller than their file, and a request over the limit is skipped as today
    (`upload-too-large`).
17. **State.** Each file's record in `_open_optimizer` gains `copies`: `{ webp: { bytes, quality, lossy } }`.
    That record is the only list of copies: the front end serves only recorded copies that exist on disk, and
    every delete path reads it. No change to WordPress's attachment metadata, so core and other plugins see an
    unchanged attachment.
18. **Copies go when their file changes.** Whenever the file they were made from is restored, replaced by
    WordPress (`StaleGuard`'s cases: regenerate, image edit), deleted with the attachment, or removed by "Remove
    all", its copies are deleted and their record dropped. Turning the format off stops serving; a separate
    "Delete WebP copies" button frees the disk. Uninstall deletes copies together with the plugin's other files
    when its images choice says so, and otherwise leaves them (they are only extra files).
19. **Cache purge on delete.** Deleting copies fires `open_optimizer_purge_cache` with the copy URLs, as for
    changed files today. Page caches that still hold `<picture>` HTML naming a deleted copy will 404 that copy
    until they expire; the browser does not fall back from a `<source>` that fails to load. So restoring or
    deleting copies also purges the attachment's pages where a page-cache plugin offers it (the hook's
    documentation says so; built-in listeners only where there is a public API, as today).
20. **Settings.** In the settings screen (`src/admin/setup/setup-screen.js`), a new "Modern formats" section:
    - "Also create WebP copies" (checkbox; AVIF joins it in step 11).
    - Delivery: "Picture element with JPEG/PNG fallback (recommended)" or "Swap URLs (no fallback, for themes
      that break with the picture element)".
    - Quality: the existing WebP quality setting (`quality.webp`) is used for copies too. Step 2 measures whether
      80 is the right default against MozJPEG q82; if copies need another value, the setting splits.
    - Disk used by copies, beside the disk used by original copies, and "Delete WebP copies".
    Stored as `formats: { webp: false }` and `delivery: 'picture'`.
21. **Front end.** A new `Delivery` class, registered outside `is_admin()` and doing nothing unless a format is on
    (one option read per request). Filters:
    - `wp_content_img_tag` (content images with `wp-image-{id}`),
    - `wp_get_attachment_image` (featured images, galleries, blocks that call it).
    For each image it reads the attachment's copies once per request (static cache), keeps only copies that are
    recorded and exist, and rewrites:
    - **Picture:** wraps the untouched `<img>` in `<picture>`, with one `<source type="image/webp" srcset sizes>`
      built from the `<img>`'s own `srcset` (or `src`) by mapping each URL to its copy, leaving out URLs without
      one (changed after review: they keep their own URL, see Outcome). The `<img>` keeps every attribute and
      still does the layout.
    - **Swap:** replaces `src` and each `srcset` URL that has a copy.
    Not rewritten: feeds, REST, admin, embeds, `<img>` already inside a `<picture>`, images without an attachment
    ID, offloaded attachments, and everything when Performance Lab's Modern Image Formats is active. Filter
    `open_optimizer_deliver_copies` (bool, per image) for themes to opt an image out.
22. **New uploads.** With a format on, the upload job makes copies with the optimization. Already-optimized
    images get copies from a bulk run (step 9), which reads the original copy when it is kept, otherwise the
    current file (and says so: a second generation).
23. **Logs.** Each file entry in a log gains `copies: { webp: { status, bytes, reason } }`; the Logs page shows
    the copy's size and saving beside the file's, and its reason when skipped (`not-smaller`, `gain-map`,
    `orientation`, `too-large-for-webp` above 16383 px, `offloaded`).
24. **The rule, restated.** Optimizing still overwrites each file, in its own format, at the same path (a JPEG
    stays a JPEG, same name and URL, same dimensions, smaller). What the rule protects is a file's name, format
    and URL, not its bytes: another format is only ever an extra file beside it, never in its place, and the
    attachment still points at the original-format file. So links, posts and other plugins keep working, and
    turning the copies off leaves a working site. Only two places state the old rule today and change:
    - CLAUDE.md: "Never convert formats; output must be smaller with identical dimensions." becomes "Optimizing
      rewrites a file in its own format, at the same path: smaller, identical dimensions. Other formats are only
      separate copies beside the file; a file's name, format and URL never change."
    - Project definition: "It preserves the input format: it does not convert images to another format." becomes
      "It preserves each file's format: a JPEG stays a JPEG at the same URL. Optionally, it adds WebP (and AVIF)
      copies next to the files and serves them to browsers."
    The readme gains an FAQ entry in the same words (step 10). The setup screen and Site Health don't mention
    conversion today and need nothing.

After measuring WebP and AVIF (2026-11-26, see Outcome):

25. **WebP stays first**, as planned; AVIF stays step 11.
26. **AVIF copies carry metadata and color like WebP copies:** step 11 adds our own writer for AVIF's ICC
    (`colr`), EXIF and XMP boxes, since `@jsquash/avif` writes none.
27. **AVIF default quality 65.**
28. **WebP copies use the existing WebP quality setting (`quality.webp`), default 80** (decided 2026-11-27): one
    value for WebP files and WebP copies, the aggressive choice (17% smaller in total than the JPEGs, at some cost
    in quality on 8 of the 13 photos measured). It can split later if copies need their own value.

## Files

- `src/worker/pipeline.js`: `targets`, one result per target, verification by header, never-larger per target.
- `src/codecs/index.js`: WebP encoding from decoded pixels (already used for WebP sources), lossless option.
- `src/metadata/write.js`: `writeMetadata( 'webp', ... )` reused for copies; IPTC-only fields reported as
  unretainable, as today.
- `src/runner/item.js`, `src/runner/api.js`: post copies with the result.
- `includes/Rest/MediaController.php`, `includes/Queue/JobService.php`: accept copies.
- `includes/Media/Copies.php` (new): accept, path, delete, list, disk used. Checks like `Replacer::accept()`
  (MIME by header, dimensions, smaller, inside uploads), atomic write.
- `includes/Media/State.php`, `includes/Media/FileSet.php`: record and list copies.
- `includes/Originals/OriginalStore.php`, `RestoreAll.php`, `StaleGuard.php`, `includes/Install/Uninstaller.php`:
  delete copies with their file.
- `includes/Front/Delivery.php` (new): the front-end filters.
- `includes/Settings/Settings.php`, `includes/Rest/SettingsController.php`, `src/admin/setup/`: settings.
- `src/admin/media/optimization-panel.js`, `src/admin/media/compare/compare-modal.js`: per-format sizes, format
  and quality controls.
- `includes/Bulk/`, `src/admin/bulk/`: create copies for already-optimized images.
- `src/admin/logs/logs-page.js`, `includes/Log/Logger.php`: copies in log entries.
- `docs/hooks.md`, `readme.txt`, `CLAUDE.md`, `notes/project-definition.md`.

## Steps (one commit each)

1. This plan and the decisions in the findings files.
2. **Worker.** `targets` in the pipeline, one WebP result per target with header verification and never-larger
   against the served file, the reasons in decision 23, metadata through the existing writer. Vitest on the
   fixtures, including a gain-map JPEG, an oriented JPEG, a PNG (lossless and lossy) and a panorama over 16383 px.
   Measure WebP q80 against MozJPEG q82 on the sample photos with a perceptual metric (an offline script, not
   shipped) and record the default chosen in the Outcome.
3. **Server: accept and record copies.** The runner posts copies with the result; `Copies::accept()`; State and
   FileSet; the copy for each file in the REST responses the panel reads. Hidden: copies are only requested when
   the (not yet exposed) setting is on. PHPUnit: accepted, rejected (wrong format, dimensions, larger, outside
   uploads), a rejected copy leaves the file's result alone.
4. **Copy lifecycle.** Delete with restore, Restore all, attachment deletion, `StaleGuard` (regenerate, image
   edit), Remove all, uninstall; purge hook with the copy URLs. PHPUnit for each path; nothing left on disk.
5. **Settings.** The "Modern formats" section, off by default; disk used and "Delete WebP copies"; the Performance
   Lab warning (detection checked against that plugin's current code, not guessed); jobs request copies when on.
   E2E: turning it on makes an upload produce copies; turning it off and deleting removes them.
6. **Front-end delivery.** `Delivery` with both modes and the exclusions in decision 21. PHPUnit on the HTML
   (content images, featured image, gallery, srcset mapping, missing copy left out, already in `<picture>`, feed).
   E2E on a published post in all three engines: the browser loads the WebP (checked by the response's content
   type), the image lays out exactly as without copies, the core image lightbox still opens.
7. **Media panel and logs.** Per-format sizes in the panel ("WebP 324 KB, -60%"), the copy's reason when skipped,
   copies in the Logs page.
8. **Compare view.** Format (Same as original / WebP) and quality controls in the modal's reserved slot, live
   re-encode of the main file through the preview worker (debounced, stale results dropped, busy state on the
   optimized side only), results already computed listed for flipping. The choice applies to that run (decision
   5). One polite announcement when a requested re-encode settles. E2E with speech recorded.
9. **Bulk.** "Create WebP copies" for already-optimized images, without re-optimizing their files. E2E.
10. **Docs and wording.** Hooks in `docs/hooks.md`, readme FAQ (what the copies are, how to turn them off, what
    isn't rewritten), CLAUDE.md constraint and project definition (decision 24). `bin/check` with
    `OO_BROWSERS=all`.
11. **AVIF.** Add `@jsquash/avif` (single-thread encoder only; measured, see Outcome), default quality 65
    (decision 27), and a metadata writer for AVIF's ICC, EXIF and XMP boxes (decision 26); then the setting, a
    second `<source>` before WebP, and WebP sources as AVIF candidates. May split into two commits (codec and
    writer, then setting and delivery). **Deferred until after the 1.0 release** (2026-11-30): steps 1 to 10
    ship WebP copies in 1.0; see `notes/plans/one-point-after-plan.md`.

## Outcome

- Step 2: `optimize()` takes `targets` and returns `copies.webp` beside the optimized file (outcome, reason,
  output, encoding, metadata report, notes). Codecs gained `decode()` (JPEG, PNG through `@jsquash/png`, now in
  the worker build, WebP) and `encodeWebp()` from pixels; a JPEG is decoded once for both encodes, and the
  optimized JPEG is byte-identical with or without a copy. PNG copies are lossless without `exact` (RGB under
  fully transparent pixels may change, which is invisible). A 16-bit PNG's copy is 8-bit, with a note.
  Metadata: `carryMetadata()` takes the target format; `retarget()` moves the bundle into WebP: EXIF, XMP and ICC
  (a PNG's inflated iCCP) carry over; IPTC, JPEG comments and APPn ("all" mode), Extended XMP parts ("all" mode),
  PNG text chunks, `pHYs` and HDR color chunks are reported as unretainable; `sRGB`, and `gAMA`/`cHRM` beside a
  profile, are implied. The worker transfers each copy's buffer. Skip reasons: `gain-map`, `orientation`,
  `too-large-for-webp`, `not-smaller`; failures as for files, without failing the file.
- **Measurement (decision 20, open):** WebP against MozJPEG q82 on 13 sample JPEGs (0.5 to 24 MP), SSIM on luma
  (8x8 windows, stride 4) against the decoded source, with the plugin's own codecs. A scratch script, not
  committed; no SSIMULACRA2 or Butteraugli was available locally.

  | WebP quality | Total size vs MozJPEG q82 | Images at or above MozJPEG's SSIM |
  |---|---|---|
  | 80 (today's WebP setting) | -17% | 5 of 13 |
  | 85 | +5% | 10 of 13 |
  | 90 | +39% | 11 of 13 |

  At equal SSIM (interpolated per image), WebP was smaller by a median of 14% (from -3% to -45%; the screenshot and
  a soft 7 MP photo -43% and -45%); two sharp high-SSIM photos (23 and 24 MP) didn't reach MozJPEG's SSIM below
  q90. So the 41% in the findings was mostly lower quality: at the same quality, WebP copies save little over the
  JPEGs the plugin already writes. Luma SSIM is a crude metric (no color, no perceptual weighting), so this shows
  direction more than exact numbers. The default is left to decide before step 5.
- **AVIF measurement (2026-11-26, after step 2, the user's choice):** `@jsquash/avif` 2.1.1 in headless Chromium,
  not cross-origin isolated (so the single-thread encoder, as in wp-admin), speed 6 (its default), 4:2:0, same
  13 JPEGs and metric. A scratch page, not committed.

  | Image | MP | AVIF vs MozJPEG q82, equal SSIM | WebP, equal SSIM |
  |---|---|---|---|
  | Photo | 7.1 | -59% | -45% |
  | Photo | 9.4 | -43% | -14% |
  | Mountain | 17.9 | -30% | -19% |
  | Phone, small | 0.5 | -20% | -3% |
  | Phone | 9.1 | above q80 (q80: -32%, SSIM 0.0006 lower) | -8% |
  | Phone | 9.1 | -37% | -10% |
  | Phone | 9.1 | -37% | -11% |
  | Screenshot | 0.8 | -65% | -43% |
  | Stock | 3.5 | -43% | -29% |
  | Stock, sharp | 22.9 | above q80 (q80: -55%, SSIM 0.001 lower) | above q90 |
  | Stock, sharp | 24.0 | above q80 (q80: -22%, SSIM 0.001 lower) | above q90 |
  | Stock | 12.5 | -29% | -13% |
  | Stock | 16.7 | -37% | -16% |

  - At equal SSIM, AVIF was a median 37% smaller than the JPEGs (WebP: 14%). The quality that matched varied
    from under 50 to over 80, median about 60. At a fixed q60: 37% smaller in total, at or above the JPEG's SSIM
    on 6 of 13; q70: 19% smaller, 10 of 13.
  - Time: about 1.0 s per megapixel (MozJPEG: 0.17 s, so about 6 times slower): a 24 MP file 37 s, a 2560 px
    `-scaled` file (4.9 MP) about 5 s. No failures at 24 MP; memory not measured.
  - Weight: the single-thread encoder is 3.3 MB of WebAssembly, downloaded once per browser (the 1.1 MB decoder is
    only needed to read AVIF, which browsers do natively).
  - No metadata or color: the encoder takes pixels and quality options only, so EXIF, XMP and the ICC profile
    would need our own writer for AVIF's boxes. Without one, a copy of an image in a wide-gamut profile (Display
    P3) would show wrong colors; such files would have to be skipped until the writer exists.
- Step 3: the server accepts copies with the file's result.
  - **Requested per file.** Job options gain `targets` (the formats turned on, `Copies::enabled()`); each lease
    payload carries the item's own `targets`, empty for `original_image`, and the runner passes them to the
    worker (`itemOptions()`), so the largest file is never encoded for nothing. `settings_hash` leaves `targets`
    out: turning a format on doesn't make bulk optimize every file again (step 9 makes the missing copies).
  - **Setting stored, not shown.** `formats: { webp: false }` is in the settings now, without UI (step 5).
    `delivery` waits for step 6.
  - **Posting.** The runner posts each copy as a multipart field named after its format (`webp`), with its
    report in `report.copies`. If the file and its copies together would pass the upload limit, the copies are
    left out first (reported as `upload-too-large`) and the file is posted alone.
  - **Accepting (`Copies::settle()` and `accept()`).** Copies are only considered when the file stands as served:
    replaced now, or kept because the optimized file wasn't smaller (the copy may still beat it). Then each
    target format ends with this run's accepted copy or none: a copy the worker skipped, or the server rejected,
    also deletes an older copy of that file. Checks as for files: source JPEG or PNG, WebP by header, same
    dimensions, not animated, smaller than the file now on disk, inside uploads; written atomically
    (`Disk::replace()`). A rejected copy never changes the file's outcome. The job's cache purge includes the
    copy URLs it wrote or deleted.
  - **Deviation from decision 17: where copies are recorded.** In `_open_optimizer` under `copies: { key:
    { webp: { created, bytes, sha1, lossy, quality } } }`, beside `files` rather than inside each file's record:
    a record in `files` means "this file was optimized" (FileSet and Restore rely on it), and a kept file can
    still have a copy. FileSet lists each file's `copies` (recorded and on disk); `GET /media/{id}` returns them
    per file (`bytes`, `lossy`, `quality`). Attachment metadata is unchanged. Shared files handed to another
    attachment on delete take their copy records along.
- Step 4: copies go when their file changes or goes.
  - **Restore** (one image, "Put the original images back now", uninstall's restore) deletes the image's copies,
    except those of a file that couldn't be put back (still optimized); one purge for the restored files and the
    deleted copies.
  - **Attachment deletion** deletes every recorded copy; when another attachment keeps the shared files, it
    takes the copy records along (step 3).
  - **WordPress writing a file again** (`StaleGuard`: regenerating sizes) and **a file rewritten behind our back**
    (found when a job starts) go through `OriginalStore::forget_file()`, which now also deletes the file's copies,
    including a file that only has a copy.
  - **Renamed files** (`reconcile()`): the copy moves with the record to the new name; if something holds its new
    place, it is deleted. A name with only a copy record is reconciled too.
  - **Image edits** write new files under new names; the old files stay on disk (WordPress keeps them for its own
    "Restore original image"), so their copies stay valid for content that still links them, and go with the
    attachment.
  - **"Remove all" in decision 18:** no such action exists; the nearest is "Delete all originals", which leaves
    the files as they are, so copies stay. Turning the format off and "Delete WebP copies" come with step 5.
  - **Uninstall (deviation from decision 18):** copies are deleted when the images choice deletes or restores the
    originals, and also when the per-image records are removed: copies are only served by the plugin, and
    without records nothing could find them again. They are kept only when both stay. The deletion summary in the
    settings doesn't mention copies yet (step 5).
  - **Purge:** every deletion fires `open_optimizer_purge_cache` with the copy URLs (settle's deletions purge with
    the job). The hook's documentation (in code and `docs/hooks.md`) now says page caches should also purge the
    pages showing the attachment when copies are deleted.
- Step 5: settings.
  - **"Modern formats" card** after Quality: what the copies are and that the files keep their addresses; "Also
    create WebP copies" (off by default); when on, "How browsers get the copies" (picture element, recommended,
    or replaced addresses without fallback), stored as `delivery`; the space the copies use and "Delete WebP
    copies…" with a confirmation, as for the originals (focus goes to the usage line afterwards). Copies use the
    WebP quality above (decision 28), so no slider of their own.
  - **REST:** `GET /copies` (bytes, files, images, from the records) and `DELETE /copies` (every image; refused
    while a job is active, as "Delete all originals" is; answers `deleted` and the usage left). Managers only.
  - **Modern Image Formats (decision 9):** detected by `WEBP_UPLOADS_VERSION`, which its main file defines
    (read in version 2.7.1 from wordpress.org, not guessed). While it is active the card warns, and jobs request
    no copies at all (not only none served): its own WebP files would make ours redundant. Added the filter
    `open_optimizer_copies_blocked` (in docs/hooks.md) so a site can say the same for another converter, or
    override it; it also lets the test turn the check on without defining that plugin's constant.
  - **Deletion summary:** names "the WebP copies" when there are some, removed with the originals or the records
    (step 4's rule), kept otherwise.
  - **Jobs request copies when on:** already true since step 3 (`worker_options()['targets']`).
  - **E2E** (`webp-copies.spec.mjs`): an upload with copies on gets a copy for each file that is smaller, served
    as `image/webp` and smaller than its file, and a recorded outcome for every file; the settings turn copies
    off (saved) and "Delete WebP copies" works with its confirmation and focus. The deletion request is stubbed
    (it reaches every image on the dev site; PHPUnit covers the deletion itself). The setup spec now stubs the
    copies' usage, so its deletion-summary assertions don't depend on the site having copies.
- Step 6: front-end delivery (`includes/Front/Delivery.php`, registered in every request; does nothing unless
  WebP copies are on).
  - **Picture mode** wraps the `<img>` in `<picture class="open-optimizer-picture" style="display: contents;">`
    with one `<source type="image/webp">`: its `srcset` maps each of the image's candidates (or its `src`) to the
    copy, by file name, leaving out files without a copy (since the second review of #59, they keep their own
    URL); `sizes` is copied. `display: contents` (as Performance
    Lab's Modern Image Formats does) means the wrapper adds no box: the image lays out exactly as before, which
    the e2e test checks. **Swap mode** points `src` and each `srcset` URL that has a copy to it.
  - **Wrapped once.** Block themes run `wp_filter_content_tags()` again over the whole template (context
    `template`), so a content image comes back to `wp_content_img_tag` already wrapped. The wrapped `<img>` carries
    `data-open-optimizer-picture` and is skipped (the same approach as Modern Image Formats' `data-wp-picture-wrapped`);
    swap mode is naturally idempotent. This is the one attribute added to the `<img>` (decision 21 said
    "untouched").
  - **Already inside a `<picture>`** (another plugin's, or hand-written): read from the content just before
    WordPress filters its image tags (`the_content`, `the_excerpt`, widget content, priority 11), and skipped.
    Not detected in the `template` pass, where a hand-written `<picture>` in a template is rare.
  - **Not rewritten:** the admin, feeds, embeds, REST responses (`wp_is_serving_rest_request()`), images without an
    attachment ID, while copies are off or Modern Image Formats is active, and per image through
    `open_optimizer_deliver_copies` (docs/hooks.md). Before the main query exists, nothing is rewritten.
  - **Offloaded attachments (decision 8):** `Offload::offloads()` asks WP Offload Media (3.4.4, read from its
    source): its `copy-to-s3` setting, or `is_attachment_served_by_provider( $id, true )`. Such images get no
    copies (empty `targets`; each copy logged as skipped, `offloaded`) and none are sent: their URLs point to the
    bucket, where the copies aren't.
  - Only recorded copies whose file exists are sent; no per-request cache beyond WordPress's meta cache and PHP's
    stat cache.
  - **Tests:** PHPUnit on the HTML (content image, missing copy left out, no copies, featured image, gallery,
    wrapped once through the template pass, already in a picture, swap, feed, admin, off, blocked, opted out,
    offloaded). E2E on a published post in Chromium, Firefox and WebKit: the content and featured images load the
    WebP (response type `image/webp`), the content image's box is identical with and without copies, core's
    lightbox opens and closes, and swap mode loads the copy without a `<picture>`. In WebKit, Escape doesn't close
    core's lightbox even without copies, so the test uses its Close button.
- Step 7: copies in the media panel and the Logs page.
  - **Panel.** Each size in "Sizes" gains a line for its copy: "WebP copy: 400 kB (−60%), lossy, quality 80"
    (lossless for PNG copies), or, when the last run made none, "No WebP copy:" and the reason. The percentage
    is against the file before optimization, the same base as the file's own "1 MB → 600 kB (−40%)", so the two
    read side by side (a file kept as it was is measured against its current size). Nothing is shown while a
    size waits or is being optimized. The panel's one-line summary is unchanged.
  - **Copy reasons** have their own wording (`copyReasonText()`): `not-smaller` ("not smaller than the file"),
    `gain-map`, `orientation`, `too-large-for-webp`, `offloaded`, `missing-copy`, `outside-uploads`,
    `upload-too-large`; other reasons (encoder failures) fall back to the files' texts.
  - **REST.** `lastRun` and the active job's `files` in `GET /media/{id}` carry each file's copy outcomes
    (`copies: { webp: { status, reason } }`) once it has them. Log rows already stored them since step 3 (the
    item's result goes into the record); `GET /logs` now returns them per file (`status`, `reason`, `detail`,
    `bytes`, the metadata the copy could not keep) and the formats the job asked for (`settings.copies`).
  - **Logs page.** The Settings column says "WebP copies" when the job asked for them; the file table gains a
    "WebP copy" column, only for records with a copy outcome: the copy's size and saving (same base as the
    panel), or "Skipped:"/"Failed:" and the reason, with its detail (such as "EXIF orientation 6") and what the
    copy could not keep (IPTC).
  - **Decision 24's wording, moved up from step 10:** CLAUDE.md and the project definition are updated with the PR
    for steps 1-7, so main never says "never convert formats" while it makes WebP copies. The project definition
    leaves out "(and AVIF)" until step 11; the readme FAQ stays in step 10.
  - **Tests:** vitest for the copy texts; PHPUnit for the copy outcomes in `lastRun`, the active job and the log
    rows; e2e on a real upload: the panel's line for each size and the Logs page's column agree with what the
    server recorded.
- Review of PR #59 (steps 1-7):
  - **A kept file must still be the leased one.** When the optimized file wasn't smaller, the copy was accepted
    without checking that the file was unchanged since the job read it (a replaced file is checked by
    `Replacer`). `Copies::accept()` now takes the lease's fingerprint for a kept file and refuses the copy if
    the file changed (`skipped`, `stale`); an older copy goes, as for any copy not accepted.
  - **Copies only for JPEG and PNG files.** `targets_for()` asked WebP files for WebP copies, which the worker
    rightly never makes, so each was recorded as `failed`, `missing-copy`. It now checks each file's own type by
    name (WordPress can write sizes in another format than the upload).
  - **The `<picture>` list.** Images WordPress builds (`wp_get_attachment_image()`) no longer consult the list
    of images found inside a `<picture>` in content, so a featured image of the same file still gets its copy.
    The list now builds up over the request instead of emptying at each content filter, so the template pass of
    a block theme never wraps a content `<picture>`'s image after a later excerpt or widget was filtered.
  - Restore already deletes the copies of files it skipped or found original (only files it couldn't put back
    keep theirs); a test now pins it.
- Second review of PR #59:
  - **Picture mode keeps every width (changes decision 21's "leaving out URLs without one").** A browser that
    takes the `<source>` never falls back to the `<img>`'s `srcset`, so leaving out a size without a copy (say
    1536w, whose copy wasn't smaller) made it load a smaller WebP where it needed the larger file. The
    `<source>` now lists every candidate of the `<img>`: the copy where there is one, the file's own URL where
    not (as swap mode does; browsers decode an image by its content, `type` only picks the source). No
    `<picture>` when no candidate has a copy.
  - **A file that changed loses its other copies.** `Copies::settle()` returned early when a run asked for no
    copies (copies off) or the result was `stale`, so a re-optimized file kept a copy of its old pixels, served
    again once copies were turned back on. Now a replaced file loses its copies in formats the run didn't make,
    and a file found changed since the lease loses all of them, each purged. A kept file's copies stay: they
    still match.
  - **A kept file's `source_bytes`.** A file kept because the optimized one wasn't smaller had no
    `source_bytes`, so the Logs showed its copy's size without the saving. The result now carries it (the kept
    original's size, or the file's own), whether the browser or `Replacer` found it not smaller; totals and bulk
    savings only count replaced files, so they don't change.
- Third review of PR #59:
  - **Uninstall purges the copies it deletes.** It passed `false` to `delete_everywhere()`, so no purge fired
    and cached pages kept naming deleted copies. It now hooks the cache listeners (`Caches::register()`, as its
    restore does; the plugin isn't booted) and purges.
  - **A copy records the file it was made from (`source_sha1`).** A file kept as it was has no other record, so
    a rewrite by another plugin went unnoticed and its old copy stayed served, and a rename lost the copy.
    `FileSet::is_changed()` now checks `source_sha1` when the file has no record or original (the next job start
    forgets the copy), and `OriginalStore::renamed_to()` falls back to it (the copy moves with the file).
  - **"Delete WebP copies" is announced:** "Deleting the WebP copies." at the start and "Deleted the WebP copies
    of N images." at the end; errors stay with the `Notice`. The e2e test asserts the exact speech.
- Step 8: compare view controls (`src/admin/media/compare/encodes.js`, `compare-modal.js`).
  - **Only in a preview.** "Compare with original" of an optimized image shows the files as they are, with no
    controls: its files are written already.
  - **Output and quality.** An "Output" group (the file's format, "JPEG", and "WebP copy") appears when the run
    makes copies for the main file. One quality control for the output shown: JPEG, lossy PNG or lossy WebP for
    the file, WebP for the copy (the same `webp` value, decision 28); none for lossless outputs or a copy that was
    never encoded (gain map, rotation tag), which say so. The file keeps the words it had ("Optimized") in the
    sizes line and on its side; the copy is "WebP copy" and, when it isn't smaller, "No WebP copy: …" with the
    original alone in the view.
  - **Each change encodes the whole main file** (the file and its copies) in a worker kept while the modal is
    open, not only the output shown: whether a copy is kept depends on the file it would replace. So every result
    can be posted as it is, and "Optimize this image" posts the one shown. A quality held for 400 ms is encoded;
    a newer request drops an older one's result. "Optimize this image" waits while encoding.
  - **Results so far** is a select listing every result (each output's encoding and size); choosing one shows it
    without encoding.
  - **The run's qualities.** New route `POST /jobs/{id}/quality` (held jobs only, their owner only, 1 to 100
    per key) sets them on the job before the main file is posted; the other files are optimized with them and the
    settings stay as they were (decision 5). As with lossy PNG today, the job's settings hash then differs from
    the settings', so a later bulk run optimizes such an image again with the settings' qualities.
  - **Announcements:** one polite message when a requested result is shown, in the words of the sizes line
    ("WebP copy, lossy, quality 50: 324 kB (−60%)." or "…: not smaller than the file."); none while the quality
    changes; switching outputs is a view change, like the view modes, and isn't announced.
  - **Fix in `CompareView`:** a side that went away (an output with no image) could still be decoded, so the
    slider mode rendered a missing side and the modal crashed. Matching now needs a second side.
  - **Tests:** Vitest for the helpers (outputs, quality keys, result text); PHPUnit for the route; e2e
    `compare-formats.spec.mjs` (copies on): both outputs, a copy that isn't smaller, results so far, the exact
    speech, axe, and the run's qualities on every file and copy.
  - **Review of PR #60:**
    - The client skipped `/quality` when the chosen qualities matched the job's options as the preview opened,
      so a manager changing them meanwhile (by a hand-made request: no screen does) would have mixed the run's
      qualities. Only the job's owner may set them now (403 for anyone else, managers too), and the client always
      sends them and runs with the options the server returns.
    - A failed `/quality` (job taken over, network) ran before the `try/finally` that marks the preview closed.
      It is inside now: the error shows and the held job waits for Cancel, or Continue once its lease lapses,
      as when posting the file fails. e2e covers it.
- Step 9: bulk makes the copies optimized images miss.
  - **No separate action (deviation from "Create WebP copies").** A bulk run already leaves files optimized with
    the current settings alone; with copies on, those that miss a copy the settings ask for now get a copy-only
    item in the image's job, so one run both optimizes what needs it and makes the missing copies. Turning WebP
    on for an optimized library means starting one bulk run. The Bulk page says so when copies are on.
  - **Copy-only items.** The job's options list them (`copiesOnly`, left out of the settings hash like
    `targets`); their lease carries `copiesOnly` and `servedBytes` (the file's size now). The worker skips the
    file's own encode and makes only the copies, from the source it is given (the original copy when kept, as
    for re-optimizing), each kept only if smaller than `servedBytes`; its outcome is `skipped`, `copies-only`.
    The server never replaces such a file, whatever the runner posts, and settles its copies like a kept file's
    (the lease's fingerprint must still match). The result carries `source_bytes` for the copy's saving.
  - **Without an original** a file isn't optimized again (`no-original`), but can still get copies: the source
    route serves the file itself for a copy-only item, and each copy's notes say "made from the optimized file:
    no original kept" (decision 22's second generation).
  - **Counts.** Runs gain `copies_made` (schema 7), summed from the copies each image's files got; the Bulk page
    shows "WebP copies: N made" and the end message adds "N WebP copies made." An image that only got copies
    still counts as skipped (no file was optimized), with the file reason "already optimized; only its missing
    copies were made".
  - **Known cost:** a file whose copy isn't smaller has no record of that, so each later bulk run tries again.
  - **Tests:** Vitest (the worker makes only copies, measured against `servedBytes`); PHPUnit (copy-only items,
    a runner's file ignored, the no-original source and note, the run's count); e2e in `bulk.spec.mjs` (files
    unchanged, copies made, counts and the exact speech).
  - **Review of PR #61:**
    - `open_optimizer_bulk_finished` now passes `copies_made` with the other run totals (docs/hooks.md
      updated); BulkTest asserts it.
    - A file without an original, optimized with other settings than today's, got no copy: copy-only work
      required today's settings hash and normal work an original. Such a file is now copy-only whatever its
      hash (the hash still decides for files that can be optimized again).
    - A copy-only file skipped before its copies were tried (browser unsupported) was relabelled
      `copies-only` and its copy logged as `failed/missing-copy`. Only a result that carries copy reports (or
      an optimized file, from a runner that ignored `copiesOnly`) becomes `copies-only` now; other skips keep
      their reason.
- Step 10: docs and wording.
  - **Readme:** the description says files keep their format and URL and copies are optional; new FAQ entries
    "Does it convert images to WebP?", "How do I turn WebP copies off?", "Where are the WebP copies not used?"
    and "Why does a file have no WebP copy?"; the bulk, cache, deletion, WP Offload Media and Modern Image
    Formats entries say what happens to copies. It describes steps 8 and 9 (PRs #60 and #61), so it merges after
    them.
  - **Hooks:** `docs/hooks.md` already had `open_optimizer_copies_blocked`, `open_optimizer_deliver_copies` and the
    copies in `open_optimizer_purge_cache` (steps 5 and 6); steps 8 and 9 added no hooks. The constraint wording
    (CLAUDE.md, project definition) came with step 7 (decision 24).
- Step 11 (AVIF): deferred until after the 1.0 release (2026-11-30, the user's call). Steps 1 to 10 (PRs #59 to
  #62) are the output formats work in 1.0.
