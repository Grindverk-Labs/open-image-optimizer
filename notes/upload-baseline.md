# WordPress Upload Baseline (WP 7.1.4, 2026-11-02)

What WordPress itself does with uploads before this plugin changes anything. Measured with
`tests/e2e/upload-baseline.spec.mjs` and its hook recorder on https://oio.local, using the samples in
`/Users/Shared/work/tuts/ai-ex/images`. Raw results: `test-results/upload-baseline/*.json`. These are
not committed, so rerun with `OO_SAMPLE_IMAGES=… npx playwright test upload-baseline`.

## Three upload paths, two pipelines

| Path | Who makes the sub-sizes | Notes |
|---|---|---|
| Media › Add New (`async-upload.php`) | Server (Imagick) | Classic plupload uploader |
| `POST /wp/v2/media` | Server (Imagick) | Same results as above |
| Block editor (HTTPS) | **Browser** (WP 7.1 client-side media processing) | Turned on by `wp_is_client_side_media_processing_enabled()`: HTTPS or `*.localhost`. The editor page is cross-origin isolated. |

### Server pipeline hook order (per attachment)
`wp_handle_upload` → `add_attachment` → `big_image_size_threshold` → `intermediate_image_sizes_advanced` →
(`image_make_intermediate_size` + `wp_update_attachment_metadata`) **once per sub-size** →
`wp_generate_attachment_metadata` (context `create`, all sizes) → `wp_update_attachment_metadata`.

### Browser pipeline hook order (per attachment)
1. `POST /wp/v2/media` with `generate_sub_sizes=false` → `add_attachment` → `wp_generate_attachment_metadata`
   (context `create`, **sizes empty**, no `-scaled` copy yet).
2. One `POST /wp/v2/media/{id}/sideload` per sub-size, **plus one for `scaled`**. Each goes through
   `wp_handle_upload`, and they run concurrently across attachments.
3. `POST /wp/v2/media/{id}/finalize` → `wp_generate_attachment_metadata` (context `update`, all sizes,
   `original_image` set) → `wp_update_attachment_metadata`.

The whole sequence took about 3–6 s per image. No `image_make_intermediate_size` fires on this path.

## What survives in which file

| | Server pipeline | Browser pipeline |
|---|---|---|
| `original_image` (unscaled upload) | Untouched: EXIF, GPS, ICC, XMP, Extended XMP, MPF, C2PA, gain map | Same |
| `-scaled` and sub-sizes, Pixel Ultra HDR | EXIF **with GPS**, XMP (with dangling `hdrgm:`); **no gain map, MPF, or ICC** | EXIF **without GPS**, **MPF, ICC, and the gain map kept**, no XMP |
| Sub-sizes, Unsplash (ICC only) | JFIF + ICC | ICC |
| Sub-sizes, screenshot (EXIF + ICC) | EXIF + ICC | ICC only |
| PNG sub-sizes | All metadata dropped | `pHYs` only |
| Small originals under 2560 px (e.g. `PXL_20250120…`, 796×587) | Served file **is** the original: keeps gain map, MPF, IPTC, GPS | Same |

## Size: total of served files per image (excluding `original_image`)

| Image | Server | Browser |
|---|---|---|
| Gemini PNG (2816×1536) | 8.71 MB | **14.31 MB** |
| Pixel 2268×4032 | 1.43 MB | 1.42 MB |
| Unsplash 3344×4990 | 1.40 MB | 1.68 MB |
| Screenshot | 0.20 MB | 0.22 MB |

The browser pipeline's PNGs are about 65% larger than the server's, and its JPEGs about 20% larger. That's where this
plugin saves the most.

## Consequences for the plan

1. **Stage 2, D1 (keep Ultra HDR gain maps) is required, not optional.** On the browser pipeline,
   *every* sub-size carries a gain map. Dropping it would undo HDR that WordPress itself kept.
   Gain maps must also be supported on small sub-sizes (≈10 KB thumbnails).
2. **Stage 2, metadata policy:** the whitelist mode removes GPS that the server pipeline leaves in every
   sub-size. Keep that behavior, and report "GPS removed" in the log.
3. **Stage 4, upload detection.** Enqueue from `wp_generate_attachment_metadata` in both contexts:
   - `create` with sizes → server pipeline, so enqueue everything.
   - `create` with **no sizes** on a REST request with `generate_sub_sizes=false` → browser pipeline is
     still running. Enqueue only the original and wait.
   - `update` from `/finalize` → enqueue the sideloaded sizes and `-scaled`, de-duplicated by
     (attachment, file).
   - Don't rely on `image_make_intermediate_size`, which the browser pipeline never fires.
4. **Stage 4, optional coordination:** in the block editor we could hook WP's client-side pipeline
   and optimize the sub-sizes before they're sideloaded. That's a v2 idea. v1 stays post-upload.
5. **Testing:** e2e tests for stages 3 and 4 must cover both pipelines: HTTPS block-editor upload and the classic
   uploader.

## Known gaps in this baseline

- Not covered: the media modal's upload tab, WebP uploads (no WebP sample), and `image_editor_output_format`
  conversions.
- The first run recorded hook arguments named `context` under the request type instead. That's fixed
  (`via` is now the request type), and the tables above take hook order from the request URIs.
