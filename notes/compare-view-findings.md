# Compare view: findings and recommendations

Investigation for the 1.0 "better before/after comparison" item: the user's notes said the compare window doesn't
deal well with large images, side by side isn't synchronized, and pointed to Squoosh's split slider with pan and zoom
as the reference. Written 2026-11-25; decisions added the same day. This is phase 1 (MVP); the approved plan is
`notes/compare-view.md`.

## Decisions (2026-11-25)

| # | Question | Answer |
|---|---|---|
| D1 | Live re-encoding (quality control in the preview)? | No. Viewer only for now. |
| D2 | Which files? | The main file only (S3, as now). |
| D3 | Where? | The media panel only (both the Preview and Compare flows). |
| D4 | Mouse wheel | A plain wheel zooms at the cursor, like Squoosh. The view is in a modal, so there is no page scroll to protect. |
| D5 | Small screens | Desktop only. No vertical slider, no stacked layout, no pinch. |
| D6 | Extras (difference view, smoothing toggle) | None. Keep it lean. |
| D7 | Future | Choosing another output format (with live re-encoding) is likely later. Phase 1 must not make that harder; see "Room for output formats". |

## What we have today

`src/admin/media/compare-modal.js` (stage 3, S2/S3), opened from the media panel in two flows:

- **Preview** (not yet optimized): the worker optimizes the main file, the modal compares it, then
  **Optimize this image** or **Cancel**.
- **Compare** (already optimized): the panel fetches the file and its original copy through
  `restApi.mediaFile( id, key, copy )` and shows them with **Close**.

The modal is `size="large"`. The view is always at 100% zoom: each pane is a `div` with
`overflow: auto; max-height: 60vh` holding a natural-size `<img>`. Original / Optimized buttons choose one pane;
the "Side by side" checkbox shows two, and `syncScroll` copies `scrollTop`/`scrollLeft` from the scrolled pane to
the other on each `scroll` event.

### Why it falls short

1. **No zoom.** A 2560 px "-scaled" image in a pane about 850 px wide shows a third of its width at most. Users
   can't see the whole image, so they can't pick where to look, and can't zoom past 100% to see artifacts.
2. **Scroll sync fights itself.** Setting `scrollTop` on pane B fires B's own `scroll` event (asynchronously),
   which writes back to A. During trackpad momentum A has already moved on, so the write-back pulls it to a stale
   position; the panes jitter and can settle apart, as in the screenshot. The same happens when the two scroll
   ranges differ for a moment (one image decoded, the other not). Scrolling is the wrong primitive: each pane owns
   its position and the browser drives them independently.
3. **Small viewport.** `60vh` inside a `large` modal with the controls above leaves little room, and side by side
   halves it.
4. **No split view.** Flipping A/B is good for spotting change, but there is no view with the same region of both
   images next to each other.

## Reference: how Squoosh does it

Read from the Squoosh source (branch `dev`, `src/client/lazy-app/Compress/Output/`), Apache-2.0:

- **Split slider (`two-up` custom element).** Both images are stacked in one CSS grid cell (`grid-area: 1/1`). A
  custom property `--split-point` drives `clip-path: inset(...)` on each layer. Dragging is on the handle only.
  Keyboard: a `window` `keydown` listener for the digits 1/2/3; no arrow keys, no ARIA, no `tabindex` on the handle.
- **Pan and zoom (`pinch-zoom`).** One element per side, each with its own transform. The left one is the master:
  input on the whole view is re-dispatched to it, and on each `change` its scale and offset are copied to the
  right one. Wheel zooms at the cursor (`deltaY / 300`, `/ 100` with `ctrlKey` for trackpad pinch).
- **Controls.** Zoom out / in (x1.25 around the center) and an editable percentage.
- **Rendering.** `<canvas>`, because Squoosh holds decoded pixel data. We have encoded blobs, so `<img>` fits us.
- **Live sizes** come from re-encoding as settings change (out of scope, D1).

## Libraries considered

| Library | Version, license, size | Zoom/pan | Accessibility | Fit for us |
|---|---|---|---|---|
| `img-comparison-slider` (sneas) | 8.0.7, MIT, `dist/index.js` 11 KB, no deps | None | Focusable, Left/Right arrows; no `role="slider"`, no `aria-value*` (checked in the 8.0.7 bundle) | Gives only the split. We'd still write zoom, pan and sync, and wrap it to add slider semantics. Shadow DOM. |
| `two-up-element` | 1.0.1, Apache-2.0, last published 2022 | None | Digits 1/2/3 on `window`, no ARIA | A global key listener would act on WordPress admin keystrokes. Unmaintained. |
| `pinch-zoom-element` | 1.1.1, Apache-2.0, last published 2022, dep `pointer-tracker` | Yes, one element per side | None for keyboard | Squoosh uses a modified fork. Two instances synced by copying. Unmaintained. |

Apache-2.0 is the license of the `@jsquash` codecs we already ship, so licensing is not the blocker; fit is.

## Recommendation

**Build it ourselves, no new dependency.** The hard part (one pan/zoom state shared by every view) is the part no
library gives us, and the split itself is a few lines of CSS. Everything needed is Baseline Widely Available (MDN,
checked 2026-11-25): `clip-path: inset()`, pointer events with `setPointerCapture`, `HTMLImageElement.decode()`,
`image-rendering` (MDN marks "some parts" with varying support, so `pixelated` is an enhancement only).

### One view state, no scrolling

- Panes use `overflow: hidden`. Position is a single state `{ scale, x, y }` owned by the view and written as CSS
  custom properties (`--oo-scale`, `--oo-x`, `--oo-y`) on the view container. Every image layer uses
  `transform: translate( var(--oo-x), var(--oo-y) ) scale( var(--oo-scale) )`. One write moves every layer in the
  same frame, so the panes cannot drift (unlike Squoosh's copy-on-change).
- Drags and wheel write the properties directly in a `requestAnimationFrame`, not through React state, so they
  don't re-render. React state catches up when a gesture ends (for the zoom readout and button states).
- Pan is clamped so the image can't leave the pane.
- The math (fit scale, zoom about a point, clamp) lives in a pure module covered by vitest.

### Three modes, one control

A segmented control (buttons with `aria-pressed`, like today's switch) replaces the checkbox:

- **Slider** (default): stacked layers, divider at 50%, `clip-path: inset()` driven by `--oo-split`. Dragging the
  handle moves the split; dragging anywhere else pans. Labels in the top corners with each side's size.
- **Side by side:** two panes on the same state. Panning or zooming either moves both.
- **Toggle:** one pane, Original / Optimized buttons (today's behavior), best for flicking.

### Zoom (D4)

- Opens at **Fit** (whole image visible, never above 100%). Buttons: Fit, 100%, zoom out, zoom in (steps such as
  25, 50, 100, 200, 400, 800%), and the current percentage as text.
- Any wheel zooms at the cursor (mouse wheel and trackpad pinch alike, with the `ctrlKey` ratio Squoosh uses for
  pinch); `preventDefault` stops the modal from scrolling. Dragging pans.
- Above 100%, `image-rendering: pixelated`, so smoothing doesn't hide the artifacts being inspected. Always on
  above 100%, no toggle (D6).
- Modal `size="fill"` (supported by our `@wordpress/components`); the view fills the remaining height.

### Keyboard and screen readers

- The pane is focusable (`role="region"`, labelled, as now): arrows pan, `+`/`-` zoom, `0` fit, `1` 100%. Keys
  only while the pane has focus; no window listeners.
- The divider is a real slider: `role="slider"`, `aria-label` "Split position", `aria-valuenow` 0-100, arrows 1%,
  Page Up/Down 10%, Home/End.
- Announcements (CLAUDE.md): none for zoom, pan or split; they stay visible. Mode buttons convey state through
  `aria-pressed`. `compare.spec.mjs` doesn't record speech yet; the new tests should, with
  `tests/e2e/speech.mjs`, and assert that using the view says nothing.
- Each image keeps its `alt`.

### Loading and large images

- Wait for `img.decode()` on both before showing the view (spinner meanwhile), so the first frame is aligned and
  Fit is computed from `naturalWidth`.
- Memory: two decoded images. A 50 MP PNG is about 200 MB decoded; the browser already decodes it today.
  Transforms are GPU composited, so pan and zoom stay smooth.

## Room for output formats (D7)

Live re-encoding and format choice will feed the same view a new "after" image many times, possibly in another
format. Phase 1 keeps that open without building any of it:

- **The view knows nothing about optimizing.** It takes two generic sides, for example
  `{ src: Blob, label, detail }`, where `detail` is the text under the label ("159.1 kB, -7%"). The modal builds
  those from the report; the view never reads `report`, `encoding` or job state. A later "WebP, quality 75" label
  is just another string.
- **View state is separate from the images.** Zoom, position, split and mode live in the view and survive a change
  of either side's blob. Swapping the "after" image must keep the user's place, which is what makes live
  re-encoding usable.
- **Swap only after decode.** A side's layer loads a new blob into a fresh `<img>`, awaits `decode()`, then
  replaces the old one and revokes its object URL. Phase 1 does this once per side; later, re-encodes don't
  flash or show a blank pane, and a stale result that finishes late can be dropped.
- **Don't assume the same MIME type.** Nothing keys off the file type. Dimensions stay the same (format conversion
  keeps them), and the view checks they match rather than assuming it.
- **One place renders a layer.** Everything uses `<img>` from an object URL now. If a future output format can't
  be displayed by every supported browser, that one layer component can switch to drawing decoded pixels on a
  `<canvas>` (as Squoosh does) without touching the view.
- **The modal owns the controls area.** Its layout has a slot between the sizes line and the view where format
  and quality controls can go later; phase 1 leaves it empty.

None of this adds features to phase 1; it is about where the boundaries sit.

## Files

- `src/admin/media/compare/compare-modal.js`: the modal, sizes line, mode control, actions (replaces
  `compare-modal.js`; `optimization-panel.js` keeps passing `original`, `optimized`, `report`).
- `src/admin/media/compare/compare-view.js`: panes, modes, pointer/wheel/keyboard handling, zoom controls.
- `src/admin/media/compare/image-layer.js`: one side's image (load, decode, swap, revoke).
- `src/admin/media/compare/split-handle.js`: the slider.
- `src/admin/media/compare/view-math.js`: fit, zoom about a point, clamp (pure, vitest).
- `src/admin/media/compare/compare.scss` (moved out of `panel.scss`).

## Tests

- vitest for `view-math.js`.
- e2e (`compare.spec.mjs`): opens at Fit; zoom buttons and readout; wheel zooms at the cursor; drag pans and both
  panes report the same transform in side by side; the slider's keys and ARIA values; mode buttons; axe in each
  mode; speech recorded and empty while using the view; focus returns on close as now. Run with
  `OO_BROWSERS=all`, since pointer and wheel handling differ by engine.

## Effort

One plan, about four steps, all JavaScript and CSS (no PHP or REST changes):

1. `view-math.js` with vitest; `image-layer.js`.
2. The view in toggle mode on the shared state: Fit, 100%, zoom buttons, wheel, drag, keys. Modal `fill`.
3. Slider mode with the split handle.
4. Side by side on the shared state; e2e and axe across modes; remove the old file and styles.
