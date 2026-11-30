# Maximum image size: findings

Investigation of limiting the size of uploaded images: very large photos are never shown anywhere near full
resolution, cost disk space, and can fail the site's upload limit. Written 2026-11-25. Separate from the
output-formats work (`notes/output-formats-findings.md`). Questions answered 2026-11-26 (see the end); no code
changed.

## Summary

- **WordPress already stops serving huge images.** Since 5.3, images over 2560 px get a `-scaled` copy that is
  used everywhere; the full-size upload stays on disk as `original_image`. The remaining costs are disk space and
  the upload itself.
- **WordPress 7.1 resizes in the browser, but after the upload.** Its new client-side media processing (wasm-vips,
  block editor, on by default over HTTPS) uploads the full original first, then makes `-scaled` and the other
  sizes in the browser. Files over the upload limit are rejected before any processing.
- **Scaling in the browser before upload is possible** with Baseline APIs plus our own WebAssembly codecs, but
  getting past the upload limit means intercepting WordPress's uploaders before their size checks, which is
  fragile and never stores the full-resolution original.
- **Recommendation:** start small (option 1: expose core's threshold, optionally drop the full-size original).
  Take on pre-upload scaling (option 3) only if users ask for beating the upload limit, and only after checking
  where core's client-side processing is heading.
- Any option that changes stored pixels reverses the project rule "Optimization preserves pixel dimensions ... It
  never resizes", as output formats reverse "never convert formats".

## What exists

### WordPress core

Verified in core 7.1.5 on the dev site.

- **Big image threshold (since 5.3).** `wp_create_image_subsizes()` (`wp-admin/includes/image.php`) scales an
  image larger than `big_image_size_threshold` (default 2560, filterable, `false` disables) into a `-scaled` file,
  which becomes the attached file. The upload is kept and recorded as `original_image`. Sub-sizes are made from
  the scaled file.
- **Upload limit.** `wp_max_upload_size()` is the smaller of PHP's `upload_max_filesize` and `post_max_size`,
  filterable through `upload_size_limit`. The filter changes what WordPress reports and checks in the browser; it
  can't raise PHP's limits, which are set per directory or server, not at runtime.
- **Client-side media processing (7.1).** `wp_is_client_side_media_processing_enabled()` is true on HTTPS or
  localhost (filter `wp_client_side_media_processing_enabled`). The block editor's `upload-media` package then:
  1. checks the file against `maxUploadFileSize` and rejects it if larger (`validateFileSize()`);
  2. uploads the full file with `generate_sub_sizes: false` (the server skips sub-sizes, EXIF rotation and the
     big image threshold);
  3. makes the `-scaled` file (`isThresholdResize`) and every sub-size in the browser with wasm-vips and sends each
     to `POST /wp/v2/media/{id}/sideload`;
  4. calls `POST /wp/v2/media/{id}/finalize`, which saves the metadata and fires `wp_generate_attachment_metadata`
     with context `update`.
  Images too large for its memory budget (`exceedsClientProcessingMemory()`, about 0.9 GB of RGBA) fall back to a
  plain upload. The Media Library's own uploader (plupload) is not part of this.
- Open Image Optimizer already handles this flow: `UploadHook::should_enqueue()` skips the first pass of a
  `generate_sub_sizes: false` upload and queues on the `finalize` request.

### Plugins

- **Imsanity** (WordPress.org): scales uploads down to a configured maximum width and height on the server (hooks
  `wp_handle_upload`), and a Bulk Resizer does the same for existing images. Files named `-noresize` are skipped;
  filters `imsanity_get_max_width_height` and `imsanity_skip_image`. The upload must still pass the limit, and the
  server must have the memory to open the image.

## Browser capabilities

From `web-features` 3.47.0, checked 2026-11-25:

| API | Status |
|---|---|
| `createImageBitmap` with `resizeWidth` / `resizeHeight` | Widely available (2024-09-08) |
| `createImageBitmap` `imageOrientation: 'from-image'` | Widely available (2025-10-06) |
| `createImageBitmap` `resizeQuality` | Newly available only (2026-03-24, Firefox 149) |
| `OffscreenCanvas` and `convertToBlob()` | Widely available (2025-09-27) |
| `imageSmoothingQuality` (canvas and offscreen canvas) | Not Baseline (no Firefox) |

So the browser can scale with Baseline APIs, but can't be asked for high-quality resampling everywhere, and a
canvas round trip strips EXIF, ICC and XMP, converts to sRGB, and encodes with the browser's own encoder.

Better: our own pipeline. Decode with MozJPEG (as today), resize in WebAssembly, encode with MozJPEG, carry
metadata. `@jsquash/resize` 2.1.1 (Apache-2.0, last published 2026-01-05) is the Squoosh resizer (Lanczos and
others) packaged like our other codecs. Metadata needs adjusting after a resize (EXIF pixel dimensions), and an
Ultra HDR gain map must be resized too or dropped.

## Options

### 1. Expose core's threshold (recommended first)

- A setting for the maximum size WordPress serves (`big_image_size_threshold`; default 2560, or off).
- Optionally, "Don't keep the full-size upload": after core has made the `-scaled` file, delete `original_image`
  and remove it from the metadata, freeing disk. Must be explicit: the full resolution is gone, so sizes can never
  be regenerated larger than the `-scaled` file. Which core features read `original_image` needs checking
  before deleting it.
- Server-only, small. Doesn't help with the upload limit. Doesn't conflict with "never resizes": WordPress does the
  scaling, as it does today.
- Open questions: how this interacts with Open Image Optimizer's original copies of `original_image`, and with the
  client-side flow (which ignores the server threshold and sends its own `-scaled` file; verify it reads the
  filtered value).

### 2. Scale stored originals in the browser, after upload

- A new job type in the queue: decode the oversized upload, resize, encode, replace it through the existing
  Replacer (with the dimension check changed for this job type), keeping an original copy as today if enabled.
- Bulk mode for the existing library, like Imsanity's Bulk Resizer, without needing server memory.
- Saves disk; doesn't help with the upload limit. Reverses "never resizes" for this job type only.

### 3. Scale before upload, in the browser

- Intercept the file when it is added, resize it in a worker with our pipeline, and hand the uploader a smaller
  file. The only option that gets past the upload limit, and it also avoids server out-of-memory failures on very
  large photos.
- Two interception points, both before their size checks:
  - plupload (Media Library grid, media modal, `media-new.php`), which checks `max_file_size` from
    `wp_plupload_default_settings()`;
  - the block editor's `upload-media` store, which validates in `addItems` before `prepareItem`.
  Both mean depending on WordPress JavaScript internals, and core is actively changing the second.
- Not covered: the mobile app, other REST clients, WP-CLI, imports, FTP. Those still hit the limit, so the server
  needs its own fallback (option 1 or 2).
- When the browser can't process a file (unsupported format, too large for memory, worker failure), the user sees
  the normal "exceeds the maximum upload size" error; ours would have to explain why.
- The full-resolution original never reaches the server. Original copies can't help. This is the point of the
  feature, but it must be stated plainly in settings.
- Largest and most fragile. Worth it only with real demand, and after checking whether core's `upload-media`
  plans pre-upload scaling itself.

## Shared pieces with output formats

- A WebAssembly resize step in the worker would serve options 2 and 3.
- Both features change a constraint in CLAUDE.md and the project definition; if both land, update the wording once.
- Both touch the upload flow. The e2e suite already runs block editor uploads over HTTPS with core 7.1's
  client-side processing on (`media.spec.mjs`, "block editor pipeline (https)"); the rest of the suite runs over
  HTTP with it off. New upload tests for either feature should cover both.

## Questions

| # | Question | Recommendation |
|---|---|---|
| M1 | Which problem matters most: disk space, the upload limit, or server memory failures on huge photos? | Decides the option |
| M2 | Start with option 1 (threshold setting, optional removal of the full-size upload)? | Yes |
| M3 | Is permanently discarding full resolution acceptable as an opt-in? | Opt-in, clearly worded |
| M4 | Before 1.0, after 1.0, or not at all? | After output formats |

Answered 2026-11-26:

- M1: disk space. Note on memory: deleting the full-size upload saves the later work on it (Open Image Optimizer's
  own pass over `original_image`, and regenerating sizes, which reads `original_image` when it exists, through
  `wp_get_original_image_path()`), but not the first decode: WordPress, or the browser under 7.1's client-side
  processing, still opens the full upload once to make the `-scaled` file. Only pre-upload scaling (option 3)
  avoids that.
- M2: yes, start with option 1.
- M3: yes, opt-in, as Imsanity does.
- M4: before 1.0, after output formats.

## Sources

- WordPress core 7.1.5 on the dev site: `wp_create_image_subsizes()` in `wp-admin/includes/image.php`;
  `wp_max_upload_size()`, `wp_plupload_default_settings()`, `wp_is_client_side_media_processing_enabled()` in
  `wp-includes/media.php`; sideload and finalize routes in
  `wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php`; `prepareItem()`,
  `validateFileSize()`, `exceedsClientProcessingMemory()` in `wp-includes/js/dist/upload-media.js`.
- [Imsanity](https://wordpress.org/plugins/imsanity/), [Imsanity FAQ](https://wordpress.org/plugins/imsanity/faq/)
- `web-features` 3.47.0 `data.json` (`createimagebitmap`, `offscreen-canvas`, `canvas-2d`).
- `@jsquash/resize` on npm (`npm view`, 2026-11-25).
