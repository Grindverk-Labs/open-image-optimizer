# Feedback batch 2: the compare window

Source: `testing_02.md`, triage items C1 to C4 in `testing_02-triage-0.9.7.md`:

- C1: the optimized side doesn't name its format.
- C2: too much vertical space; two Close buttons.
- C3: "Scroll to zoom" (the trackpad pinch works too).
- C4: "I thought we included the ability to specify compression levels at the image level": the quality can only be
  chosen in Preview, before an image is optimized.

Branch `pre-audit/compare` off `chore/pre-audit`, PR into `chore/pre-audit`, Copilot review.

## Findings

- The optimized side is labelled "Optimized" (`compare-modal.js`, `sideName`); only the WebP output names its format.
- Under the title, a sizes line repeats what the side labels show ("Original: 1.2 MB. Optimized: 700 kB (−42%,
  lossy, quality 82).") and adds the encoding. When an output wasn't made, the line gives the reason instead.
- "Compare with original" (an optimized image with its originals) ends in a bottom row holding only Close; the
  header's X and Escape close it too.
- An optimized image already gets optimized again from its originals by a manual job (`JobService::create_job` takes
  every eligible file; `GET /items/{id}/source` serves the original). The panel only chooses not to: it opens
  "Compare with original" (no job) instead of Preview (a held preview job). Preview's parts (re-encoding at other
  qualities, "Optimize this image", Cancel) are what C4 needs.

## Decisions (from the triage, accepted 2026-12-01; 2 and 4 confirmed the same day)

1. C1: the file's side and output are named by format: "Optimized JPEG", "Optimized PNG", "Optimized WebP"; the copy
   stays "WebP version".
2. C2: "Compare with original" has no bottom row; the X and Escape close it. The sizes line goes in
   Preview too, and the encoding moves into each side's detail ("700 kB, −42%, quality 82"); the line stays only to
   say why an output wasn't made. Preview keeps its bottom row (Optimize this image, Cancel).
3. C3: "Scroll or pinch to zoom, drag to move."
4. C4: "Compare with original" opens as now, with no job: the original beside the file on disk. It also
   shows the quality control, set to the file's quality. The first change of quality creates the preview job (as
   Preview does, from the original) and encodes at that quality; from then on it is Preview: "Optimize this image"
   replaces every size with the quality chosen, and closing cancels the job. Until a new encode is shown, "Optimize
   this image" is disabled (it would redo the same file). Without originals there is nothing to encode from, so the
   window stays compare-only, as now.
   Not chosen: always starting a preview job (it would open on a fresh encode rather than the file on disk, and hold
   the image while open).

## Steps (one commit each)

1. This plan.
2. C1 and C3: the names and the help text; Vitest and E2E follow.
3. C2: the bottom row and the sizes line.
4. C4: quality in "Compare with original"; E2E: change the quality of an optimized image, optimize, and check every
   size was re-encoded from its original at that quality; closing after an encode cancels the job.
5. Outcome.

## Verification

`bin/check` before every commit; `OO_BROWSERS=all` for the compare, compare-formats and media specs.
