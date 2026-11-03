# Stage 2: Codec Worker — Detailed Plan

Parent plan: `notes/implementation.md`, milestone 2 ("Codec worker: encode/decode for 3 formats,
metadata splicing, animated detection, limits").

## Goal

Make the Web Worker a complete, tested, single-file optimizer:

> bytes in → inspect → check limits → encode → reinsert the allowed metadata → check it's smaller →
> bytes out, plus a report of what was kept, dropped, or skipped and why.

The server-side parts (REST endpoints, backups, replacement) come in stage 3. Stage 2 has no PHP changes.

## What testing on the sample images showed (2026-11-02)

Source: `/Users/Shared/work/tuts/ai-ex/images`, run through the temporary spike page with all metadata dropped.

- JPEG: 35–66% smaller, 0.1–6.8 s per image. PNG lossless: 7%, 7.8 s for 4.3 MP. PNG lossy: 86%.
  Every output kept its pixel dimensions.
- **The Pixel JPEGs are Ultra HDR.** After the main image's end marker there's a second JPEG (the
  gain map, 7–63 KB). It's described by an MPF APP2 segment and by `hdrgm:` XMP, including Extended XMP
  split across several APP1 segments. A plain re-encode loses the HDR rendering.
- `PXL_20260727…jpg` has **C2PA / JUMBF** (APP11) content credentials. Re-encoding makes their hash invalid.
- The Pixel photos contain GPS. The default whitelist mode must remove it.
- `portraits-of-modern-dairy…jpg` is 44.8 MP, above the 24 MP default limit, so it should be skipped.
  It still decoded fine (6.8 s, headless Chromium on Apple silicon).
- None of the samples is WebP, CMYK, grayscale, rotated (orientation ≠ 1), or animated PNG/WebP.
  Those fixtures get generated.

Savings will drop a little once metadata is reinserted.

## Decisions (approved 2026-11-02)

| # | Case | Proposal | Alternative |
|---|---|---|---|
| D1 | Ultra HDR gain map | **Keep it. Required:** WP 7.1's browser pipeline keeps gain maps in every sub-size (see `upload-baseline.md`). Re-encode the main image only, append the original gain-map bytes unchanged, keep the `hdrgm:` XMP, and rebuild MPF with corrected offsets. If any step fails, drop the gain map and its MPF/XMP and log "HDR gain map removed". | Always drop it and log. |
| D2 | C2PA / JUMBF credentials | **Drop and log** "content credentials removed (invalidated by re-encoding)", in every mode. Keeping a manifest that no longer matches makes verifiers show the image as tampered. | Keep in "preserve all" mode. |
| D3 | CMYK / YCCK JPEG | **Skip and log** ("CMYK JPEG not supported"). The decoder outputs RGB, so its CMYK ICC profile would then be wrong. | Convert to sRGB (that changes color and breaks "preserve format"). |
| D4 | Lossless WebP (VP8L) source | **Stays lossless** (re-encode losslessly at a higher effort setting). Lossy WebP gets the WebP quality setting. Same reasoning as PNG being lossless by default. | Use the quality setting for all WebP. |
| D5 | ICC profile in "strip" mode | **Still keep non-sRGB profiles** (Display P3, Adobe RGB…), because removing them visibly shifts colors. Drop sRGB profiles. | Strip every profile when `keep_icc` is off. |
| D6 | Grayscale JPEG | Encode as grayscale (1 component) so the file doesn't grow. | n/a |
| D7 | EXIF thumbnail (IFD1) | Drop it in whitelist and strip modes. Keep it in "preserve all". | n/a |

The Orientation tag is **always** kept, in every mode, because the decoder keeps the stored pixel order.

## Worker contract (v1)

Request: `{ type: 'optimize', id, source: ArrayBuffer, codecBase, options }`

```js
options = {
  quality: { jpeg: 82, webp: 80, png_lossy: 80 },
  pngLossy: false,                 // only individual or bulk runs can set this to true
  metadata: { mode: 'whitelist'|'all'|'strip', keepIcc: true, embedded: [ 'exif:Copyright', … ] },
  limits: { maxBytes, maxMegapixels },
}
```

Reply:

```js
{ type: 'result', id, outcome: 'optimized'|'skipped'|'failed',
  reason?: 'unsupported-format'|'animated'|'cmyk'|'too-large-bytes'|'too-many-pixels'
          |'not-smaller'|'decode-failed'|'encode-failed',
  output?: ArrayBuffer, mime, width, height, sourceBytes, outputBytes, elapsedMs,
  metadata: { kept: [...], dropped: [...], unretainable: [...] }, notes: [...] }
```

- The format comes from the file's **magic bytes**, never from its MIME type or extension.
- Limits are checked from the **header** before decoding, so oversized images are never decoded.
- "Not smaller" compares the **final** bytes, after metadata is reinserted. A larger result is never returned.

## Module layout

```
src/formats/
  bytes.js        DataView readers/writers, CRC32 (PNG), RIFF size helpers
  jpeg.js         segment parser/writer: APPn list, SOF (dims, components, progressive),
                  end-of-image location, trailing data (gain map), MPF parse/rebuild, ICC chunk split/join
  png.js          chunk parser/writer: IHDR, acTL (animated), iCCP/sRGB/gAMA/cHRM/pHYs, eXIf, text chunks
  webp.js         RIFF parser/writer: VP8 / VP8L / VP8X, ALPH, ANIM/ANMF (animated), ICCP, EXIF, XMP
  inspect.js      sniff → { format, width, height, animated, cmyk, grayscale, lossless, hdrGainMap }
src/metadata/
  exif.js         TIFF IFD read/filter/write (IFD0, ExifIFD; GPS IFD dropped unless 'all')
  xmp.js          property-level filter of the XMP packet (incl. Extended XMP reassembly)
  iptc.js         Photoshop APP13 8BIM 0x0404 IIM record filter
  policy.js       turns settings into a keep/drop decision per item and builds the report
src/codecs/       (exists) + grayscale JPEG, lossless WebP; takes a loadModule() function so codecs run in Node tests
src/worker/
  pipeline.js     inspect → limits → encode → splice → size check → report (pure, testable)
  optimize.worker.js  thin message wrapper around pipeline
src/runner/support.js  browser capability probe (Worker, WebAssembly; SIMD optional)
```

**XMP in a worker:** `DOMParser` isn't available in workers. I'll use a small namespace-aware XML
parser (preferably `saxes`, ISC license, no dependencies) to pick out whitelisted properties. It writes a
new minimal packet, not an edited copy of the original.

## Steps (one commit each)

1. **Container parsers and inspect.** `formats/*` + `inspect.js`, plus a fixture generator script and the generated
   fixtures: orientation 1–8, CMYK, grayscale, progressive, 16-bit PNG, APNG, animated WebP,
   lossless and lossy WebP with alpha, ICC-tagged, an Ultra HDR sample built from parts. Vitest tests.
2. **Pipeline and limits.** Worker contract v1, skip reasons, the not-smaller rule, grayscale JPEG (D6),
   lossless WebP (D4), CMYK skip (D3). Codecs load WASM from disk under Node, so Vitest runs real
   encodes.
3. **Metadata filters.** EXIF, IPTC and XMP filtering, plus `policy.js` and the report. Tests check that GPS is
   removed, rights and layout tags survive, and Orientation survives even in strip mode.
4. **Metadata reinsertion per container.** JPEG APPn order and ICC chunking, PNG chunk placement before
   IDAT, WebP conversion to VP8X (flags, canvas size, chunk order). Round-trip tests: parse(output) matches the
   expected kept set, and the image still decodes.
5. **Ultra HDR and C2PA** (D1, D2). Gain-map pass-through with MPF offset rebuild, plus a fallback that drops
   the gain map. Tested with a generated Ultra HDR fixture and an opt-in test on the Pixel samples.
6. **Browser test harness; spike removed.** A static `tests/e2e/worker-harness.html` (tests/ isn't
   shipped) runs the real built worker in Chromium. Playwright checks every fixture in a real browser.
   Delete `includes/Admin/Spike.php` and `src/admin/spike/`.
   An opt-in suite runs `OO_SAMPLE_IMAGES=/Users/Shared/work/tuts/ai-ex/images` (your photos are not committed,
   because they contain GPS).

## Verification

- `npm test`: unit tests for parsers, filters, policy and pipeline, with real codec runs in Node.
- `npm run test:e2e`: worker harness in Chromium on all fixtures; setup screen tests still pass.
- `OO_SAMPLE_IMAGES=… npm run test:e2e -- --grep samples`: the Pixel files keep their gain map (2nd SOI
  present, MPF offsets valid, output decodes); GPS is gone; ICC is kept; the 44.8 MP file is skipped with
  `too-many-pixels`; the GIF is never touched.
- The existing PHP suite, phpcs and phpstan still pass (no PHP changes are expected).

## Outcome (completed 2026-11-02)

All six steps are done, one commit each on `feat/scaffold`. Differences from the plan above:

- **More outcome reasons:** `metadata-failed` (the writer can't parse codec output), `verify-failed` (output
  format or dimensions differ from the source), and `worker-error`.
- **Metadata modules:** split into `policy.js` (collect + filter → bundle + report), `write.js` (per container),
  `gainmap.js` (MPF/Ultra HDR), `exif.js`, `xmp.js`, `iptc.js` and `icc.js`. `carryMetadata()` in
  `src/metadata/index.js` connects them.
- **Ultra HDR:** secondary images are found by their MPF offsets, and the camera-written primary size is ignored,
  because Pixel's is off by several KB. ISO 21496-1 APP2 segments are kept along with the gain map.
- **Unused PNG decoder:** no longer bundled (the worker is 154 KB plus ~1.7 MB of codec `.wasm`).
- **Whitelist in tests:** the default whitelist used by JS tests lives in `tests/fixtures/default-embedded.json`,
  and a PHPUnit test keeps it in sync with `Settings::defaults()`.
- **Capability probe:** `src/runner/support.js` was added for the stage 4 runner.

Test counts: Vitest 97 (+8 opt-in sample tests), Playwright 34 (+ the opt-in samples and upload baseline), PHPUnit 15.

Run the opt-in suites with `OO_SAMPLE_IMAGES=/Users/Shared/work/tuts/ai-ex/images` set
(`npx vitest run`, `npx playwright test worker`).
