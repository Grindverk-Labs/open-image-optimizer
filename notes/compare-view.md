# Compare view, phase 1: zoom, pan and a split slider

Source: the user's notes (2026-11-25): "Compare before and after" doesn't deal
well with large images, and side by side isn't synchronized. Reference UX: Squoosh's split slider with pan and
zoom. Investigation and the options weighed: `notes/compare-view-findings.md`.

Phase 1 (MVP) of the 1.0 comparison item. Branch `feat/compare-view` off `main`, one commit per step, PR into `main`.

## What is there now

- `src/admin/media/compare-modal.js`, opened from the media panel by **Preview…** (optimizes the main file, then
  **Optimize this image** or **Cancel**) and **Compare with original…** (an optimized image beside its original
  copy, **Close**). Only the main file (S3).
- Always 100% zoom: each pane is `overflow: auto; max-height: 60vh` around a natural-size `<img>`, in a `large`
  modal. Most of a 2560 px image is off screen, and nothing zooms past 100%.
- Side by side copies one pane's scroll position to the other on each `scroll` event. The copy fires the other
  pane's own `scroll` event, which writes back a stale position during momentum scrolling, so the panes jitter
  and can settle apart.

## Decisions (approved 2026-11-25)

Scope, answered 2026-11-25:

1. Viewer only: no quality control or re-encoding in the preview.
2. The main file only, as now.
3. The media panel only (Preview and Compare with original).
4. A plain mouse wheel zooms at the cursor, like Squoosh; the view is in a modal, so there is no page scroll to
   keep.
5. Desktop only: no vertical slider, stacked layout or pinch gestures.
6. Lean: no difference view, no smoothing toggle.
7. Choosing an output format, with live re-encoding, is likely later; phase 1 must leave room for it (decision 16).

Design:

8. **No new dependency.** `img-comparison-slider` has no zoom or pan and no slider semantics; Squoosh's
   `two-up-element` and `pinch-zoom-element` are unmaintained since 2022 and listen for keys on `window`. The
   split is a few lines of CSS; the shared pan/zoom state is ours to write either way.
9. **One view state, no scrolling.** Panes are `overflow: hidden`. One state `{ scale, x, y }` is written as CSS
   custom properties on the view container, and every image layer reads them in its `transform`. One write moves
   every pane in the same frame, so the panes can't drift. Drags and wheel write the properties in a
   `requestAnimationFrame` without re-rendering; React state catches up when a gesture ends. Pan is clamped so the
   image stays in view.
10. **Three modes** in one segmented control (buttons with `aria-pressed`), replacing the "Side by side" checkbox:
    **Slider** (the default): both images stacked, a divider at 50% clipping each with `clip-path: inset()`;
    dragging the divider moves it, dragging anywhere else pans. **Side by side**: two panes on the same state.
    **Toggle**: one pane with Original / Optimized, as now. Without an optimized file (not smaller), only the
    original is shown, as now.
11. **Zoom.** Opens at **Fit**: the whole image, never above 100%. Controls: Fit, 100%, zoom out, zoom in, and the
    percentage as text. The buttons step through 25, 50, 100, 200, 400, 800 and 1600% (from Fit up); the wheel
    zooms smoothly between Fit and 1600%. Above 100%, `image-rendering: pixelated`, so smoothing doesn't hide
    the artifacts being inspected.
12. **Room.** The modal is `size="fill"`; the view takes the height left under the sizes line and controls.
    Each side is labelled in its top corner with its size ("Original, 170.1 kB", "Optimized, 159.1 kB, -7%").
13. **Keyboard.** The pane is focusable (`role="region"`, labelled, as now): arrows pan, `+` and `-` zoom, `0`
    fits, `1` is 100%. The divider is `role="slider"`, labelled "Split position", `aria-valuenow` 0 to 100,
    arrows move 1%, Page Up and Page Down 10%, Home and End to the edges. Keys only while focused; no `window`
    listeners.
14. **Announcements.** None for zoom, pan, split or mode: they stay visible, and the mode buttons carry state
    in `aria-pressed`. Opening, the result line and closing behave as now.
15. **Loading.** Both images are decoded (`img.decode()`) before the view shows, with a spinner meanwhile, so the
    first frame is aligned and Fit is computed from the real size. The two must have the same dimensions (our own
    rule); if they don't, the view falls back to Toggle.
16. **Room for output formats** (no features, only boundaries):
    - The view takes two generic sides `{ src: Blob, label, detail }` and never reads the report, encoding or job.
      The modal builds the sides.
    - Zoom, position, split and mode belong to the view and survive a change of either side's blob.
    - A side swaps images only after the new one decodes, then revokes the old object URL, so a later re-encode
      won't flash and a late, stale result can be dropped.
    - Nothing keys off the MIME type.
    - One component renders a layer (`<img>` now), so a future format the browser can't show natively can be drawn
      on a `<canvas>` there without touching the view.
    - The modal keeps a place between the sizes line and the view for format and quality controls; empty for now.

Files:

- `src/admin/media/compare/compare-modal.js`: the modal, sizes line, mode control, actions. Replaces
  `src/admin/media/compare-modal.js`; `optimization-panel.js` keeps its props (`original`, `optimized`, `report`,
  `busy`, `onReplace`, `onCancel`).
- `src/admin/media/compare/compare-view.js`: panes, modes, pointer, wheel and keys, zoom controls.
- `src/admin/media/compare/image-layer.js`: one side's image (load, decode, swap, revoke).
- `src/admin/media/compare/split-handle.js`: the divider.
- `src/admin/media/compare/view-math.js`: Fit, zoom about a point, zoom steps, clamping. Pure, for vitest.
- `src/admin/media/compare/compare.scss`: the compare styles, moved out of `panel.scss`.

## Steps (one commit each)

1. This plan and the findings.
2. `view-math.js` and `image-layer.js`, with vitest for the math.
3. The new modal and view in Toggle mode on the shared state: Fit, 100%, zoom buttons and readout, wheel, drag,
   keys, `size="fill"`, decode before showing. `compare.spec.mjs`: opens at Fit (replacing the 100%-width check),
   zoom buttons, wheel zooms at the cursor, drag and keys pan; speech recorded with `tests/e2e/speech.mjs`.
4. Slider mode and the divider, as the default mode. E2E: the divider's keys and ARIA values, dragging it, and
   panning beside it.
5. Side by side on the shared state; remove the old modal and its styles. E2E: both panes show the same transform
   after a pan and a zoom; axe in each mode; nothing spoken while using the view; focus returns on close.
   `bin/check` with `OO_BROWSERS=all`, since pointer and wheel handling differ by engine. Changelog entry in
   `readme.txt`.

## Outcome

- Step 2 as planned. `image-layer.js` holds a `useDecodedImage( blob )` hook (decode, swap, revoke) beside the
  `ImageLayer` component, so the view keeps both sides decoded while modes mount and unmount panes.
- Step 3: the modal moved to `compare/` and its styles to `compare.scss` here rather than in step 5, since the new
  modal replaces the old one outright. The position is written to the CSS properties in the pointer and wheel
  handlers, not in a `requestAnimationFrame`: browsers already deliver those events once per frame. Added a line of
  help under the controls ("Scroll to zoom, drag to move. ...") that each pane names with `aria-describedby`, since
  the keys can't be discovered otherwise. Zoom out is disabled at Fit and zoom in at 1600%, with
  `accessibleWhenDisabled` as elsewhere in the plugin (WordPress 6.6 ignores it, so focus then moves to the image).
  E2E measures the image relative to its pane and divides out the modal's opening animation, which scales
  `getBoundingClientRect` for a moment.
- Step 4 as planned. The mode buttons are a "View" group (Slider, Toggle); the Original / Optimized switch shows
  only in Toggle. Each image sits in a layer that is clipped, so the clip stays in pane coordinates while the image
  inside is transformed. The slider pane is named "Original and Optimized". The divider is a 24 px hit area around
  a 2 px line with a round grip (Dashicons `leftright`); its keys stop at the divider, so they don't pan the image.
- Step 5: side by side as planned; the first pane sizes the view, the second is the same size. The old modal and
  styles were already gone (step 3). E2E compares views within layout rounding, since WebKit lays out in 1/64 px.
  Checked with `OO_BROWSERS=all`. No changelog entry in `readme.txt`: entries are written in the release commit, as
  for #50 and #52.
- After the PR opened (2026-11-25), from the user's testing: the wheel zoomed at the cursor only once the image
  was larger than the pane both ways. At Fit a landscape photo fills the pane's height but not its width, and the
  clamp kept it centered across, so for most of the first zoom the image grew from the middle. Now a direction where
  the image is smaller than the pane keeps the zoom point too, held inside the pane instead of centered; Fit (and
  zooming back down to it) centers it again, and panning moves only a direction where the image is larger. The
  wheel handler measures the pane in its own pixels, so a turn during the modal's opening animation lands right.
  E2E waits for that animation before measuring.
- Copilot's second review: with the divider focused, `+`, `-`, `0` and `1` reached the pane and zoomed the image.
  The divider now stops them (the list is `ZOOM_KEYS` in `view-math.js`, shared with the pane), so the zoom keys
  work with the image focused, as the help says; Tab and Escape go on as usual.

Summary: the compare window opens full size at Fit, in a slider mode with a draggable, keyboard-operable divider,
or side by side, or one image at a time. One zoom and position drives every pane through CSS custom properties, so
the panes can't drift. Zoom with the wheel, buttons or keys, from Fit to 1600%, pixelated above 100%; pan by
dragging or with the arrow keys. Nothing is spoken while using the view. No PHP or REST changes.
