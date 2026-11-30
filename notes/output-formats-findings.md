# Output formats: findings and recommendations

Investigation for the 1.0 "choose the output format" item (`notes/output-format-selection.md`). Written
2026-11-25. Questions answered 2026-11-26 (see the table at the end); the plan is `notes/output-formats.md`.

## Summary

- **Worth doing, as an opt-in.** On the sample photos, WebP at its default quality came out about 40% smaller
  than what the plugin writes today (MozJPEG q82), and a photo saved as PNG went from 1.2 MB to 36 KB. AVIF is
  now Baseline Widely Available (since 2026-07-25), so both formats pass the project's browser rule.
- **The hard part is not encoding, it is WordPress.** Changing a file's format changes its name and URL. Every
  plugin that does this either keeps the original file and adds a converted copy next to it ("sidecar"), then
  serves the copy, or rewrites the Media Library and post content. The first keeps the plugin's promise that
  existing URLs never break; the second doesn't.
- **Recommendation:** sidecar copies (WebP first, AVIF second), served in a `<picture>` element with the original format as
  fallback when WordPress renders attachment images (URL swap as a compatibility option). Off by default. Today's in-place optimization keeps working unchanged underneath.
- **Redesign size:** larger than the compare view. About 9 to 11 steps across the worker, PHP, settings, bulk,
  logs and a new front-end component (the plugin has no front-end code today). The compare view is the
  smallest part: it was built for this and needs a controls row and live re-encoding, not a redesign.
- **There is a free competitor.** Performance Lab's Modern Image Formats (WordPress Performance Team, 100,000+
  installs) is free, but it encodes on the server (needs GD or Imagick with WebP/AVIF support), only converts
  new uploads, and has no preview. Everything else surveyed gates AVIF, volume or delivery behind a paid plan.

## What the plugin does today

- The worker (`src/worker/pipeline.js`) re-encodes each file in its own format: MozJPEG for JPEG, libwebp for
  WebP, oxipng (plus libimagequant for lossy PNG). It then verifies the output by its own header: **same format,
  same dimensions**, and smaller.
- The server (`includes/Replace/Replacer.php`) checks again: the MIME type must match the file it replaces
  (`mime-mismatch`), the dimensions must match, the bytes must be smaller. Then it keeps the original copy and
  replaces the file atomically at the same path, so every URL stays valid.
- Restore puts the original copies back over the same paths. Caches are told through
  `open_optimizer_purge_cache` with the same URLs.
- Metadata is carried by format-aware writers (`src/metadata/write.js` takes the output format), with an Ultra
  HDR gain-map pass for JPEG.
- All PHP that runs is admin-side (`Plugin.php` only loads under `is_admin()`); nothing touches front-end HTML.
- Constraints that this feature reverses: CLAUDE.md "Never convert formats", and project-definition "It
  preserves the input format" and "Optimized files retain their WordPress attachment ID and existing file URLs".

## Measurements

Node 24, the plugin's own codecs (`@jsquash/jpeg` 1.6.0, `@jsquash/webp` 1.5.0 with SIMD, `@jsquash/oxipng`
2.3.0), single thread, full-size files. "Today" is what the plugin writes now (MozJPEG q82, or oxipng level 2).
WebP is libwebp at q80 (the plugin's WebP default) or lossless for PNG.

| Image | MP | Source | Today | WebP | WebP vs today |
|---|---|---|---|---|---|
| Test fixture photo (JPEG) | 1.4 | 260 KB | 63 KB | 38 KB | -40% |
| Phone photo, small (JPEG) | 0.5 | 145 KB | 81 KB | 70 KB | -14% |
| Screenshot (JPEG) | 0.8 | 96 KB | 41 KB | 27 KB | -34% |
| Photo (JPEG) | 7.1 | 809 KB | 486 KB | 324 KB | -33% |
| Stock photo (JPEG) | 3.5 | 690 KB | 418 KB | 383 KB | -8% |
| Phone photo, Ultra HDR (JPEG) | 9.1 | 1478 KB | 495 KB | 247 KB | -50% * |
| Stock photo, large (JPEG) | 22.9 | 1635 KB | 1104 KB | 487 KB | -56% |
| **JPEG total** | | 5113 KB | 2688 KB | 1576 KB | **-41%** |
| Photo saved as PNG | 1.4 | 1396 KB | 1224 KB | 1160 KB lossless, 36 KB lossy | -5% / -97% |
| Small graphic with alpha (PNG) | 0.3 | 5 KB | 4 KB | about 1 KB lossless | about -75% |

Encode time: WebP was as fast as or faster than MozJPEG on every file (for example 2.3 s vs 2.9 s at 22.9 MP).

Caveats:

- **Not equal quality.** WebP q80 and MozJPEG q82 are different scales; these numbers show direction, not a fair
  comparison. The plan should calibrate the WebP default against a perceptual metric (SSIMULACRA2 or
  Butteraugli) on the sample set so "WebP" doesn't quietly mean "lower quality". Measured in step 2 (luma SSIM,
  `notes/output-formats.md`, Outcome): at equal SSIM, WebP was a median 14% smaller, not 40%.
- \* **Part of that saving is lost HDR.** Today's JPEG keeps the Ultra HDR gain map; WebP has no gain-map support
  in our encoder, so the WebP is SDR only. See "Other issues".
- **AVIF was not measured.** Running the downloaded `@jsquash/avif` package was blocked in this session. It
  should be measured in the browser worker (where it would actually run) before committing to it. Published
  claims put AVIF around half the size of WebP at similar quality (Converter for Media's readme), but those are
  vendor numbers.

## Browser support (front end and admin)

From `web-features` 3.47.0 (the data behind Baseline), checked 2026-11-25:

| Format | Baseline | Newly available | Widely available | Oldest engines |
|---|---|---|---|---|
| WebP | Widely available | 2020-09-16 | 2023-03-16 | Chrome 32, Firefox 65, Safari 14 |
| AVIF | Widely available | 2024-01-25 | 2026-07-25 | Chrome 85, Edge 121, Firefox 113, Safari 16.4 (iOS 16.1) |
| JPEG XL | Not Baseline | | | Safari 17, Chrome 155, Firefox 158, no Edge |
| `<picture>` | Widely available | 2016 | 2018 | |

So WebP and AVIF can both be shown in the admin (the compare view uses `<img>` with object URLs, which works
for both). JPEG XL is out.

The project rule is about the APIs the plugin uses. Site visitors are a different audience: a site owner may
still care about older iPhones (iOS before 16.1 can't show AVIF; iOS before 14 can't show WebP). That is the
case for an optional `<picture>` fallback, below.

## WordPress core's own mechanism

Verified in core 7.1.5 on the dev site (`wp-includes/media.php`, `wp-admin/includes/image.php`) and the
developer reference:

- `image_editor_output_format` (since 5.8) maps a source MIME type to an output MIME type for the **server-side**
  image editor. Since 6.1 it also receives the size name; since 6.7 its default maps HEIC/HEIF to JPEG
  (`wp_get_image_editor_output_format()`).
- With a mapping in place, core writes sub-sizes in the new format (new extensions, `sizes[*]['mime-type']`), and
  `wp_create_image_subsizes()` also converts the main file (making a `-scaled` style copy and keeping
  `original_image`), even when it isn't too big.
- WordPress 6.5 added AVIF uploads, dependent on the server's GD or Imagick.
- Core never rewrites existing content and only applies to new uploads or regeneration.

We can't use it as the encoder: it runs on the server, which is exactly what this plugin avoids (and many hosts
lack AVIF in GD/Imagick). It matters in two ways: a site may already have it active (through Performance Lab or a
snippet), and its metadata shape is the one other plugins expect.

How srcset finds sizes (`wp_calculate_image_srcset()`): it matches the `src` in the content against
`dirname + sizes[*]['file']`. If metadata says `photo-1024x768.webp` but a post's `src` still says
`photo-1024x768.jpg`, there is no match and the image loses its srcset. That is why renaming files in the
Media Library (Option B) breaks more than the renamed URLs.

## What other plugins do

From each plugin's WordPress.org listing (API, checked 2026-11-25):

| Plugin | Installs | Encodes where | How it serves | Free limits |
|---|---|---|---|---|
| Modern Image Formats (Performance Lab) | 100k+ | Server (GD/Imagick) | Sub-sizes become WebP/AVIF in the library; optional "Output fallback images" keeps JPEG/PNG sub-sizes too; optional `<picture>` | Free. New uploads only (existing images need `wp media regenerate`). Default AVIF if the server can, else WebP. Skips a WebP that would be larger. |
| Converter for Media | 500k+ | Server | Rewrite rules: the same JPEG URL returns WebP/AVIF to browsers that accept it | AVIF is PRO |
| WebP Express | 300k+ | Server (cwebp, GD, Imagick, or a paid cloud) | "Varied image responses" (rewrite + `Vary: Accept`) or "CDN friendly" (alter HTML: `<picture>` tags) | Free, WebP only |
| EWWW Image Optimizer | 1M+ | Server binaries, or paid CDN | Rewrite rules, JS rewriting, or `<picture>` rewriting | AVIF only through the paid Easy IO CDN |
| ShortPixel | 300k+ | Cloud API | Generates WebP/AVIF copies; delivers through `<picture>` or rewrite rules | Credit-based |
| Imagify | 900k+ | Cloud API | WebP and/or AVIF copies; "display" option; fallback automatic | 20 MB/month free |
| Smush | 1M+ | Cloud | Serves WebP/AVIF automatically | WebP/AVIF is PRO |

What users will expect, from these:

1. **"Generate" and "Deliver" are separate settings.** Every sidecar plugin has a checkbox (or two) for which
   formats to create, and a separate choice of how to serve them.
2. **Originals stay.** Converted files are extra copies; turning the feature off or deactivating the plugin
   returns the site to its JPEG/PNG files. Only Performance Lab's default (no fallback) and EWWW's separate
   "conversion" feature replace files.
3. **The existing library gets converted too**, in bulk, not only new uploads. Performance Lab is the exception: its readme
   says its settings "only affect newly uploaded images".
4. **A copy that isn't smaller is skipped** (Performance Lab says so explicitly). That matches our never-larger rule.
5. **AVIF is the paid upsell** almost everywhere. A free, local AVIF option would stand out.
6. **PageSpeed's "next-gen formats" advice** is what sends people looking (Smush answers it in its FAQ).

Interface patterns worth borrowing:

- **Squoosh**: each side of the compare view has a format menu and a quality slider; the size and percentage
  update after each re-encode. The compare view already has the slot for this (see below).
- **Performance Lab**: a short Settings > Media section: output format (WebP / AVIF), "also keep the original
  format" (fallback) and "use `<picture>`". Plain words, few choices.
- **Imagify / ShortPixel**: "WebP, AVIF, or both" as checkboxes, and a separate delivery option.
- **WebP Express**: names its delivery modes by trade-off ("Varied image responses" vs "CDN friendly"), which is
  a good way to explain the choice to non-experts.

## Implementation options

### Option A: sidecar copies, served with `<picture>` (recommended)

Keep every file where it is, optimized in its own format as today. For each file, the browser also encodes a
WebP (later AVIF) copy and the server writes it next to the file, for example `photo-1024x768.jpg.webp` (keeping
the full name avoids clashing with a real `photo-1024x768.webp` from another upload). The plugin records the
copies in its own post meta (`_open_optimizer`), not in WordPress's `sizes`, so core and other plugins see an
unchanged attachment.

Serving: front-end filters rewrite image HTML only where WordPress renders an attachment image and knows its
ID: `wp_content_img_tag` (content images with a `wp-image-{id}` class, since 6.0) and `wp_get_attachment_image`
(the whole `<img>` from `wp_get_attachment_image()`, since 5.6: featured images, galleries, blocks that call it).
Both hand us the `<img>` HTML and take back replacement HTML. Both modes below use the same hooks and cover the
same images; the HTML is the same for every visitor, so page caches and CDNs stay correct.

- **`<picture>` with fallbacks** (default when enabled): wraps the untouched `<img>`, putting the copies in front
  of it, best first:

  ```html
  <picture>
    <source type="image/avif" srcset="…/photo-300x225.jpg.avif 300w, …" sizes="…">
    <source type="image/webp" srcset="…/photo-300x225.jpg.webp 300w, …" sizes="…">
    <img src="…/photo-1024x768.jpg" srcset="…jpg…" sizes="…" class="wp-image-42" alt="…" …>
  </picture>
  ```

  The browser uses the first `<source>` whose type it supports, otherwise the original `<img>`. The `<img>` still
  does the layout and keeps its attributes. It offers AVIF and WebP in one tag and falls back to the original
  format in old browsers (iOS before 14 for WebP, before 16.1 for AVIF). The cost is a new element around the
  image: theme CSS that targets `figure > img` stops matching, and scripts that expect the `<img>` as a direct
  child of `figure` (the core image lightbox, lazy-load plugins, page builders) need testing with it. A `<source>`
  is only listed for a size whose copy exists.
- **Swap URLs** (compatibility option): keeps the `<img>` and points its `src` and `srcset` at one format's
  copies. The HTML structure doesn't change, so nothing in the theme can notice, but there is no fallback (an
  old browser gets a broken image) and only one format is served. For themes or plugins that turn out to break
  with `<picture>`.

Not rewritten (left as JPEG/PNG, so nothing breaks): feeds, REST and admin screens, `og:image` and other URLs that
plugins build themselves, hardcoded `<img>` without the `wp-image-` class, CSS backgrounds (Cover block in
parallax/fixed mode, page builders).

Pros: no URL ever breaks; turning it off, deactivating, or restoring is just "stop serving, delete copies";
today's optimize/replace/restore code stays as is; page caches are safe in both directions while copies exist.
Cons: extra disk (the copies, though each is smaller than its source); coverage is partial (only images
WordPress renders with an ID); first front-end code in the plugin, which needs to be cheap and well tested.

Work, roughly one plan of 9 to 11 steps:

1. Worker: one decode, several encodes. The pipeline gains `targets` (for example `['webp']`), returns one output
   per target, verifies each by header (target format, same dimensions after orientation), applies never-larger
   per target. Orientation baked into pixels for copies (see "Other issues").
2. Metadata into WebP: reuse `writeMetadata( 'webp', ... )` as it is (EXIF, XMP, ICC). Fields it can't carry are
   reported as unretainable, as today. Mapping IPTC-only fields into XMP is deferred (see "Rights metadata").
3. PHP: accept a copy upload (new endpoint or a `target` on the existing one), checks like `Replacer::accept()`
   but writing a new file, recorded in State; FileSet lists copies; deleting an attachment, restore, and "Remove
   all" delete copies; uninstall choice includes them.
4. Settings and setup screen: formats to create (WebP; AVIF later), quality per format, delivery mode. Off by
   default. Storage used by copies shown next to the originals' storage.
5. Front-end delivery: the filters above, with a static per-request cache of each attachment's copies; skip
   feeds, REST, admin, and attachments whose copies are missing on disk.
6. Media panel and compare view: format and quality controls in the existing slot, live re-encode of the main
   file, per-format sizes in the panel.
7. Bulk: "Create WebP copies" for already-optimized images without re-optimizing them (source: the original copy
   when kept, otherwise the current file, with a note about the second generation).
8. Logs: a row per output (format column), reasons such as `not-smaller` per format.
9. Docs: hooks (`open_optimizer_output_formats`, `open_optimizer_deliver_copy`, ...), readme, CLAUDE.md
   constraints, project definition.
10. AVIF: add `@jsquash/avif`, measure, then enable in settings (separately releasable).

### Option B: convert in the library

Replace each file with a WebP file under a new name, update `_wp_attached_file`, `post_mime_type`, metadata
(`file`, `sizes[*].file`, `sizes[*]['mime-type']`, `filesize`), and rewrite old URLs in post content (and
optionally postmeta and options). This is what the user's note literally describes, and what Performance Lab does
without fallbacks and EWWW's conversion feature do.

Pros: one copy per file, so the least disk; the Media Library and downloads show WebP; no front-end filter.
Cons:

- Every old URL that isn't rewritten breaks: links from other sites, Google Images, emails, RSS readers, social
  shares, page builders that store URLs in their own JSON or serialized meta, theme options. Keeping the old files
  to avoid that is Option A with extra steps.
- Content rewriting needs to understand block markup, escaped JSON (`\/`), serialized PHP and multisite. It is the
  riskiest code the plugin would own, and it must be reversible for Restore.
- Restore becomes a full reverse migration (names, MIME, metadata, content).
- Offload plugins: the bucket holds the old names.
- Rewrites Replacer, State, OriginalStore, Restore and FileSet assumptions ("same path").

I'd only consider B for new uploads before anything references them, and the block editor inserts an image's URL
the moment the upload finishes, so even that window is closed.

### Option C: sidecar copies, served by the web server (not recommended)

Rewrite rules return the copy at the original URL when the browser's `Accept` header includes `image/webp`
(Converter for Media, WebP Express "varied responses", EWWW). Covers every URL including CSS backgrounds, but:
Apache only (nginx, including the dev site, needs manual config), `Vary: Accept` defeats many CDNs, and it depends on server
configuration the plugin can't check reliably on every host. With WebP and AVIF Baseline, negotiation gains little. Could be a
documented recipe later, building on Option A's files.

### Separate plugin?

The queue, runner, workers, logs and compare view are all here; a separate plugin would either duplicate them or
depend on this one through hooks. An opt-in section in this plugin, off by default, keeps "never changes your
files' format" true for anyone who doesn't turn it on (and with Option A it stays true even for those who do: the
JPEG/PNG files are never replaced by another format).

## The compare view

Smaller than expected, because phase 1 prepared for it (`notes/compare-view-findings.md`, "Room for output
formats"): sides are generic `{ src, label, detail }`, view state survives a blob swap, swaps happen after
decode, nothing keys off MIME type, and the modal has an empty slot above the view.

What's needed:

- **Controls row** in the slot: Format (Same as original / WebP / AVIF), Quality slider (per format), and for PNG
  a Lossless toggle. The right side shows the chosen output; the left stays Original. A small list of results
  already computed ("JPEG 486 KB, WebP 324 KB") lets users flip between them without re-encoding.
- **Live re-encoding** through the existing preview worker (`src/runner/preview.js`): debounce slider changes,
  cancel or drop stale results (the layer already drops late swaps), show a busy state on the right side only.
  AVIF may take seconds per change at large sizes; the UI should say "Encoding..." rather than freeze.
- **What the choice applies to.** Today lossy PNG chosen in the preview applies to that run only. The same rule
  for format and quality keeps settings global and avoids per-image settings storage (question Q5).
- **Announcements:** one polite announcement when a requested re-encode settles ("WebP, quality 75: 324 KB,
  -60%"), none while dragging; the visible size text updates silently.
- **Labels:** "Optimized" becomes the format name ("WebP") when it differs from the original.

## Other issues

- **Ultra HDR gain maps.** Ultra HDR phone photos (the Pixel samples here) carry an HDR gain map that the
  plugin preserves in JPEG today. Our WebP encoder has no gain-map support, and `@jsquash/avif` ships libavif
  1.0.1, which predates AVIF gain maps. A WebP or AVIF copy is SDR. Either skip copies for gain-map images, or
  make them SDR and say so (Q7).
- **Orientation.** We keep JPEG pixels in stored order and carry the EXIF Orientation tag. Whether every engine
  honors EXIF orientation inside WebP and AVIF needs testing in all three engines; baking the rotation into the
  copy's pixels avoids the question, but then a 90-degree image's copy has swapped width and height, which the
  dimension checks must allow.
- **Rights metadata (deferred, 2026-11-25).** Out of scope for this feature; recording rights metadata in WordPress
  may become its own plugin. Copies carry what the existing writers carry: XMP, which holds the fields Google
  Images reads for its Licensable badge (`xmpRights:WebStatement`, `plus:Licensor`), survives into WebP.
  WebP and AVIF have no IPTC (APP13) container, so IPTC-only fields are reported as unretainable. AVIF has no
  metadata writer in the plugin yet; until it has one, AVIF copies carry no metadata (decide when AVIF is planned).
- **WebP's size limit.** WebP can't exceed 16383 px on either side. A long panorama within our 24 MP limit can
  exceed it; skip with a reason.
- **Bit depth and color.** WebP is 8-bit; 16-bit PNGs lose precision. ICC profiles are supported in both
  formats' containers (to verify in our writer for AVIF).
- **Codec weight.** Today's codecs total about 1.7 MB. `@jsquash/avif` 2.1.1 (Apache-2.0, last published
  2025-05-20) has a 3.3 MB single-thread encoder and a 1.1 MB decoder. The threaded build needs
  `SharedArrayBuffer`, which needs cross-origin isolation that wp-admin can't safely turn on, so we would ship
  only the single-thread encoder; parallelism comes from our worker pool.
- **Upload time.** Each extra format multiplies browser work per upload. New uploads already wait for the
  browser; with AVIF this could be noticeable on large images.
- **Offload plugins.** WP Offload Media knows nothing about the copies; with "Remove local media" the copies
  never reach the bucket and copy URLs in the HTML would 404. First version: don't create or serve copies for offloaded
  attachments.
- **Performance Lab coexistence.** If Modern Image Formats is active, sub-sizes may already be WebP/AVIF (our
  plugin optimizes WebP but not AVIF), and two plugins could rewrite the same `<img>`. Detect it and step aside, or
  refuse to enable (Q9).
- **Deleting copies vs cached HTML.** Copy URLs live in cached pages. Deleting copies (restore, turning the
  feature off, purge) while a page cache still holds HTML pointing at them causes 404s until the cache expires.
  Fire `open_optimizer_purge_cache` with the affected page context, or keep copies until a later purge.
- **Disk usage reporting.** Settings already shows original-copy storage; copies need the same.
- **Never-larger per format.** A WebP that isn't smaller than the optimized JPEG is skipped, logged, and not
  served. Small sizes (thumbnails) sometimes lose.
- **Uploaded AVIF sources.** Out of scope: optimizing AVIF files that users upload is a different feature (it
  would need the AVIF decoder and our own AVIF metadata writer).
- **Messaging.** CLAUDE.md ("Never convert formats") and the project definition ("It preserves the input format")
  state the rule; the readme, setup screen and Site Health don't mention conversion. Under Option A the rule
  becomes: a file keeps its name, format and URL (optimizing still rewrites it in its own format); other formats
  are only extra copies beside it. Wording in `notes/output-formats.md`, decision 24.

## Questions

Answered 2026-11-26: Q1 to Q9 as recommended; Q10, ship in 1.0.

| # | Question | Recommendation |
|---|---|---|
| Q1 | Model: sidecar copies (A), convert in the library (B), or server rewrite (C)? | A |
| Q2 | Formats: WebP first and AVIF in a later step after measuring it in the browser, or both together? | WebP first |
| Q3 | Default: off until enabled in settings, or on for new installs? | Off |
| Q4 | Delivery: `<picture>` with original-format fallbacks by default, with "swap URLs" as a compatibility option for themes that break? | Yes |
| Q5 | A format or quality chosen in the compare view applies to: that run only (like lossy PNG today), or saved per image? | That run only |
| Q6 | PNG copies: lossless WebP by default (small gain, no quality loss), or lossy (huge gain, visible on graphics)? | Lossless by default, lossy as for PNG today (manual or selected bulk run) |
| Q7 | Ultra HDR images: skip copies (keep HDR) or make SDR copies? | Skip, with a logged reason |
| Q8 | Offloaded media: excluded in the first version? | Yes |
| Q9 | If Performance Lab's Modern Image Formats is active: step aside, warn, or ignore? | Warn and don't serve copies |
| Q10 | Ship in 1.0, or release 1.0 without it and add it in 1.1? | Your call; A is 9 to 11 steps. Decided: 1.0 |

## Sources

- WordPress core 7.1.5 on the dev site: `wp_get_image_editor_output_format()` and `wp_calculate_image_srcset()` in
  `wp-includes/media.php`, `wp_create_image_subsizes()` in `wp-admin/includes/image.php`.
- [image_editor_output_format (developer reference)](https://developer.wordpress.org/reference/hooks/image_editor_output_format)
- [Changeset 50943 (filter added, 5.8)](https://core.trac.wordpress.org/changeset/50943),
  [changeset 54097 (size name argument)](https://core.trac.wordpress.org/changeset/54097)
- [WordPress 6.5 adds AVIF support](https://make.wordpress.org/core/2024/02/23/wordpress-6-5-adds-avif-support/)
- [Modern Image Formats](https://wordpress.org/plugins/webp-uploads/), and the WordPress.org plugin API entries for
  `webp-converter-for-media`, `webp-express`, `ewww-image-optimizer`, `shortpixel-image-optimiser`, `imagify`,
  `wp-smushit`.
- `web-features` 3.47.0 `data.json` (features `avif`, `webp`, `jpegxl`, `picture`);
  [AVIF in the web-features explorer](https://web-platform-dx.github.io/web-features-explorer/features/avif).
- `@jsquash/avif` 2.1.1 package contents (`encode.js`, `meta.js`, `codec/enc/`), and
  [jSquash](https://github.com/jamsinclair/jSquash).
