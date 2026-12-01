# Feedback batch 2: "WebP versions", and the Next-gen formats card

Source: `testing_02.md`, triage item S2 in `testing_02-triage-0.9.7.md`:

- ""Also create WebP copies" We should probably lead with this and also call them "versions" instead of copies."
- ""turning this off returns the site to them" seems very odd."
- "Our intro text should also explain the tradeoff: additional disk space slightly larger HTML in exchange for smaller
  images being delivered to the visitor".
- The "Next-Gen" naming note.

Branch `pre-audit/versions` off `chore/pre-audit`, PR into `chore/pre-audit`, Copilot review. First of the round: it
touches the most files, so the other groups start after it.

## Decisions (approved 2026-12-01)

1. "WebP copy/copies" becomes "WebP version/versions" in every string on screen (27 strings: Settings, the media
   panel and its reasons, the log, Bulk, the deletion summary), in the readme (except changelog entries of released
   versions) and in `docs/hooks.md`.
2. The hooks are renamed, with no aliases (no legacy code before 1.0):
   - `open_optimizer_copies_blocked` becomes `open_optimizer_versions_blocked`;
   - `open_optimizer_deliver_copies` becomes `open_optimizer_deliver_versions`;
   - the `copies_made` count passed to `open_optimizer_bulk_finished` becomes `versions_made`.
3. Internal names stay: the `Copies` class, the `copies` keys in the per-image state and job results, the `/copies`
   REST route, the `copies_made` column, JS identifiers. They are not shown to anyone; the audit can rename them.
4. The card is titled "Next-gen formats" and leads with the toggle, "Also create WebP versions". The explanation
   becomes the toggle's help, so a screen reader hears it with the toggle (`aria-describedby`): "Each JPEG and PNG
   file gets a WebP version when it is optimized, made with the WebP quality above and kept only when it is smaller.
   Browsers that support WebP download it instead: smaller images for visitors, for some extra disk space and, with
   the picture element, slightly larger page HTML. Your JPEG and PNG files stay where they are, at the same addresses.
   Turning this off sends browsers those files again; delete the WebP versions below to free the space." The
   paragraph above the toggle goes; the Modern Image Formats warning stays first when it applies. Then the delivery
   choice and the disk use, as now. Not "Convert" (no file is converted), and no AVIF until it ships.
5. In the readme, WordPress's "scaled copy" (max image size) becomes "scaled image", so "copy" no longer means two
   things there.

## Steps (one commit each)

1. This plan.
2. Screens: the strings and the card; Vitest and E2E follow the new words.
3. Hooks: the new names and the `versions_made` key; PHPUnit; `docs/hooks.md`.
4. Readme.
5. Outcome.

## Verification

`bin/check` before every commit; `OO_BROWSERS=all` for the specs whose strings change (setup, webp-copies, bulk,
media).

## Outcome

Commits on `pre-audit/versions`: plan, screens, hooks with `docs/hooks.md`, readme, this outcome.

- Screens as planned. Besides the 27 strings in the POT, the same words appeared in places sharing a string (the log's
  settings line, the compare window's output name "WebP version", its quality label and region name) and in translator
  comments; all follow. The log's `_x` context "copy status and reason" became "WebP version status and reason".
- The card as decided in 4: the explanation is the toggle's help, the paragraph above it is gone.
- Hooks as planned: `open_optimizer_versions_blocked`, `open_optimizer_deliver_versions`, and `versions_made` in the
  counts passed to `open_optimizer_bulk_finished` (the run's `copies_made` column keeps its name). PHPUnit checks the
  old key is gone.
- Readme: every "WebP copy" outside the changelog, the FAQ titles included; "scaled copy" became "scaled image", and
  "the largest original WordPress keeps of a big upload" became "the full-size upload WordPress keeps beside a scaled
  image", the term Large images uses. Left as they are: "Copy site info to clipboard" (core's button), "Browsers keep
  their own copies" (the browser cache), the GPL note, and released changelog entries. The 0.9.8 changelog will name
  the rename.
- Specs whose strings changed (setup, webp-copies, bulk, compare-formats, media) passed with `OO_BROWSERS=all`
  (138 passed, 3 skipped: the throwaway-site test).
