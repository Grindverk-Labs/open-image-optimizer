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
      one. The `<img>` keeps every attribute and still does the layout.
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
11. **AVIF.** Add `@jsquash/avif` (single-thread encoder only), measure it in the browser worker (size, time,
    memory at 24 MP), decide its default quality and whether it needs a metadata writer before it ships; then the
    setting, a second `<source>` before WebP, and WebP sources as AVIF candidates. Can be released separately if
    the measurements disappoint.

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
