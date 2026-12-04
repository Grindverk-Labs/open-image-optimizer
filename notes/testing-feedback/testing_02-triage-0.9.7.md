# Feedback batch 2: triage of testing_02.md after 0.9.7

Source: `testing_02.md` as updated 2026-12-01 (the original notes, then "Nov 30: .97"). Each item is quoted
briefly, checked against the code on `chore/pre-audit`, and given a recommendation. Decided 2026-12-01: the
recommendations are accepted, and this round goes in before the code audit (release 0.9.8). S1 first.

## Already done in earlier rounds (no action)

| Item | Where it was handled |
|---|---|
| "Original copies" is an oxymoron; "Original images currently use..." | `testing_02-originals.md` (#1, #2): "originals" everywhere, "Original images currently use 12 MB." |
| The originals folder text reads like the plugin did something, or like instructions | `testing_02-originals.md` (#3): a status sentence, then "Optional: to keep originals outside the web root..." |
| "Replace files" in the preview is unclear | `testing_02-originals.md` (#4): now "Optimize this image" |
| Deleting with nothing checked should say everything is kept | `testing_02-deletion.md`, then `testing_02-complete-removal.md`: a live summary under the boxes |
| "Settings confirmed..." notice far from the button, change not visible | `testing_02-settings-saved.md`: saving reloads to the top with core's notice |
| "x of y" on one image is surprising (8 files for one image) | `testing_02-panel.md`: "Optimizing this image...", "3 of 8 sizes done" |
| Spinner or progress per size in the panel | `testing_02-panel.md`: each size shows waiting, optimizing (spinner), then its result |
| Progress on the Media page during uploads | `testing_02-progress.md`: progress strip on the Media Library and Add New, ring on the admin bar |

## Settings page

### S1. The Confirm/Save button is easy to miss

"after a fresh install, I went to the settings page and left without hitting save because it was at the bottom of the
page". The settings-saved round fixed the notice after saving, not this. The button is still only at the end of a long
page (`setup-screen.js:886`).

Decided 2026-12-01, after research: no fixed bar (rare on WordPress settings pages, and a fixed footer risks
WCAG 2.4.11). Before the first confirmation the intro at the top gets its own "Confirm settings" button; leaving with
unsaved edits shows the browser's "Leave site?" warning. Plan: `testing_02-settings-confirm.md`.

### S2. The "Modern formats" card

- "turning this off returns the site to them" reads oddly. It means: with the box off, browsers get the JPEG and PNG
  files again; the WebP files stay on disk until "Delete WebP copies".
- Lead with the toggle; call them "versions" rather than "copies".
- The intro should state the trade: more disk space and slightly larger HTML (the picture element) for smaller downloads.
- Your note on naming: "Next-Gen" / "Convert to Modern Formats" / "WebP or AVIF".

Recommend: **do**, with two limits:
- Not "Convert": the plugin never converts a file (a constraint; the JPEG stays at its address). "Also create WebP
  versions" says what happens.
- No AVIF in the text until it ships (deferred until after 1.0).

Proposed card: title "Next-gen formats" (the term Lighthouse users search for) or keep "Modern formats" (your call);
toggle first; then one paragraph: "Each JPEG and PNG file gets a WebP version, made with the WebP quality above and kept
only when it is smaller. Browsers that support WebP download it instead. It costs disk space for the WebP files and
makes the page HTML slightly larger. Your JPEG and PNG files stay where they are, so turning this off sends browsers
those files again." Then the delivery choice and the disk use, as now.

Decided 2026-12-01: the card title is "Next-gen formats"; the rename to "versions" includes the hook names.

The rename from "copies" to "versions" reaches every screen that names them: the panel, the log reasons, Bulk, Settings,
Site Health, the readme. Before 1.0 the hook names (`open_optimizer_copies_blocked`, `open_optimizer_deliver_copies`) can
change too, with no aliases (no legacy code before 1.0). Recommend renaming the words on screen and in the docs, and the
hooks too, now, while it is free.

### S3. Originals and offloaded media (S3 buckets)

"What are the implications for offloaded media like s3 buckets?" The readme's WP Offload Media section covers optimized
files and WebP copies, not originals. The originals stay in the originals folder on the server's disk; they are never
uploaded to the bucket, and the "Original images currently use" figure is that local space.

Recommend: **document, after checking one case.** What Restore does when WP Offload Media's "Remove local media" deleted
the local files has not been tested (stage 9 planned a bucket test that needed MinIO or a real bucket). Check that case,
then add two or three sentences to the readme section.

## Bulk Optimize

### B1. What "Saved 46.5 MB" means

It is the bytes saved on the image files themselves (`BulkService.php:345`); the WebP files are only counted ("WebP
copies: 312 made"), and their savings are in no figure.

Recommend: **do.** Label it "Saved on the files", add the percentage (needs the bytes before, which runs don't record
yet: one more column), and give the WebP versions their own line: "312 made, 18 MB smaller than the files they stand in
for".

### B2. Setting quality and formats from the Bulk screen

Recommend: **skip the controls; show the settings instead.** A second place to set quality would have to decide whether
it changes the site's settings or only the run, and "already optimized with the current settings" (what a re-run skips)
depends on there being one set. Instead the start form shows one line, "Uses: JPEG quality 82, WebP quality 80, WebP
versions on" (the site's values), with a "Change settings" link. The lossy PNG box stays (it is a per-run choice today).

## Media panel

### M1. "Sizes" is a small target with no pointer

The `<summary>` (`optimization-panel.js:845`) has no styling: browser default cursor, a small marker.

Recommend: **do.** Pointer cursor, a full-width row with hover background and a visible chevron, focus ring kept.

### M2. "original_image: image is over the pixel limit"

The limit is `limits.max_megapixels` (24) in the settings, with no field on screen; the message gives no number. The
file named is the full-size upload WordPress keeps beside the scaled image: it is never shown on the site, which is why
it is the one over 24 megapixels.

Recommend: **do the message, skip the setting.** Say the number ("over the 24-megapixel limit") and, for the full-size
upload, say what it is: "full-size upload, not shown on the site: over the 24-megapixel limit". The limit protects the
browser's memory (each worker decodes the whole image); with WordPress scaling uploads to 2560 px by
default, only full-size uploads reach it, and "Delete the full-size upload" (0.9.8) removes those. A field for it can
come after 1.0 if anyone asks.

## Compare window

### C1. The optimized side doesn't name its format

Recommend: **do.** "Optimized JPEG" / "WebP version" in the side labels and the sizes line.

### C2. Vertical space; two Close buttons

Recommend: **do.** In "Compare with original", drop the bottom Close (the header X and Escape stay), and with it the
bottom row. Drop the sizes line under the title: each side's label already shows its size and the percentage saved.
In Preview the bottom row stays (Optimize this image, Cancel), as it holds the action.

### C3. "Scroll to zoom"

Recommend: **do.** "Scroll or pinch to zoom, drag to move." (the mouse wheel and the trackpad both work).

### C4. Changing the quality of one image after it is optimized

"I thought we included the ability to specify compression levels at the image level". It is there, in Preview, before an
image is optimized. Once it is optimized the button becomes "Compare with original..." (`optimization-panel.js:532`),
which has no quality controls; today the way is Restore, then Preview.

Recommend: **do, before 1.0.** When the image has its originals, "Compare with original" gets the same quality control
and "Optimize this image" as Preview, encoding from the original. The parts exist (Preview's encoder and its replace
step); the new part is reading the source from the original rather than the current file.

## Docs only

### D1. No WP-CLI command

Recommend: **do, one FAQ.** "Is there a WP-CLI command?": images are optimized in the browser, so a command can't
optimize them; uploads from WP-CLI are queued and optimized the next time an administrator opens wp-admin (the existing
FAQ's wording).

## Suggested order and parallel lanes

1. The rename to "versions" first, alone: it touches the most files.
2. Then, in parallel (separate files): Settings page (S1, S2 text), Bulk (B1, B2), media panel (M1, M2), compare
   window (C1 to C4).
3. Docs (S3 after its check, D1) with the readme changes of the others.
