# Feedback batch 2: the Sizes toggle, and the limits named

Source: `testing_02.md`, triage items M1 and M2 in `testing_02-triage-0.9.7.md`:

- "Sizes" in the media panel is a small target with no pointer.
- "original_image: image is over the pixel limit" names neither the limit nor what the file is.

Branch `pre-audit/panel-limits` off `chore/pre-audit`, PR into `chore/pre-audit`, Copilot review.

## Findings

- The `<summary>` (`optimization-panel.js`) has no styles: the browser's cursor and small marker.
- The limits are `limits.max_bytes` (25 MB) and `limits.max_megapixels` (24) in the settings, with no field on
  screen. `Support::limit_reason()` returns `too-large-bytes` or `too-many-pixels`; the worker checks the megapixels
  again. `reasonText()` (`format.js`) turns them into "file is over the size limit" and "image is over the pixel
  limit", shown in the panel's summary and Sizes list, the compare window and the log.
- The pages that show a reason get no limits today: `window.openOptimizerMedia` (the panel) and
  `window.openOptimizerLogs` (the log).
- The file under `original_image` is the full-size upload WordPress keeps beside the scaled image. It is never shown on
  the site, and it is the one that reaches 24 megapixels, since WordPress scales uploads to 2560 px by default.

## Decisions (from the triage, accepted 2026-12-01; the byte limit confirmed the same day)

1. M1: the summary becomes a full-width row: pointer cursor, a hover background, a chevron that turns when open (the
   browser's marker is hidden), and a visible focus outline (an outline, not a box-shadow, so forced colors keep it).
   It stays a native `<details>`, so the keyboard and screen readers keep working as they do.
2. M2: the reasons name the limit: "image is over the 24-megapixel limit", and the same for bytes, "file is over the
   25 MB limit" (the same gap, one more string). Without the limits on the page (none is expected) the texts stay
   as now.
3. M2: for `original_image`, the Sizes list and the log say what the file is: "the full-size upload, not shown on the
   site, is over the 24-megapixel limit".
4. No field for the limits (after 1.0 if anyone asks). A log record shows the limits as they are now, not as they were
   when it was written; they have no field, so they rarely change.

## Steps (one commit each)

1. This plan.
2. M1: the summary's styles; E2E: it toggles by click and keyboard, and keeps a focus outline.
3. M2: the limits in the media and log configs; the texts; Vitest for the texts; PHPUnit for the configs if they are
   built in PHP; E2E: a file over the limit shows the number.
4. Outcome.

## Verification

`bin/check` before every commit; `OO_BROWSERS=all` for the media and logs specs (the summary's marker differs by
engine).

## Outcome

Commits on `pre-audit/panel-limits`: plan, the Sizes toggle, the limits named, this outcome.

- M1 as planned: a 32 px full-width row with a pointer, a hover background, a CSS chevron (right when closed, down
  when open, turning only without reduced motion) and an outline on `:focus-visible`. The browser's own focus style
  for a click is left alone (no `:focus` reset). E2E checks the row's width, height and cursor, the keyboard toggle
  (Enter, Space) and the outline. In Firefox the outline shows only when the toggle is reached by keyboard, so the test
  tabs to it.
- M2 as planned. `Assets::limits()` gives `{ maxBytes, maxMegapixels }` to `window.openOptimizerMedia` and
  `window.openOptimizerLogs`; each page passes them to `setLimits()` in `format.js`, and `reasonText( reason,
  sizeNames )` names the limit ("image is over the 24-megapixel limit", "file is over the 25 MB limit"). For a file
  that is only `original_image`: "the full-size upload, not shown on the site, is over the ... limit". The panel's
  Sizes list (also after a run, "Not replaced: ...") and the log's file rows pass the size names; the summary line and
  the log's image rows don't (they are about the image). Without limits the old words stay.
- Tests: Vitest for the texts, PHPUnit for `Assets::limits()` and the media config, E2E with a 1-megapixel limit (the
  panel's Sizes list, and the log page's config), in Chromium, Firefox and WebKit.
