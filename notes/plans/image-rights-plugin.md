# Image rights plugin: rough shape

A sketch, not a plan. Written 2026-11-25 after deciding that recording rights metadata doesn't belong in Open
Image Optimizer (see "Rights metadata" in `notes/output-formats-findings.md`). Items marked "verify" have not
been checked against code or documentation yet.

## Purpose

Take the rights information photographers already embed in their files (creator, credit, copyright, license page,
licensor), keep it in WordPress where editors can see and fix it, and publish it: as structured data for search
engines and as a visible credit for readers.

Working name: **Open Image Rights** (same family as Open Image Optimizer; free, no paid tier, no outbound
requests).

## Split with Open Image Optimizer

| Job | Where |
|---|---|
| Keep embedded metadata inside files when they are re-encoded | Open Image Optimizer (already does) |
| Read embedded rights into WordPress, edit them, publish them | New plugin |

Neither requires the other. The new plugin works with any optimizer or none. They fit together without code
dependencies:

- Open Image Optimizer never touches other plugins' post meta, so rights stored there survive optimization.
- The new plugin reads files at upload, before any browser optimization runs, so even Open Image Optimizer's
  "strip metadata" mode doesn't lose the rights for WordPress.
- Optional later: a filter so the new plugin can read an image's original copy (kept by Open Image Optimizer)
  when the current file was stripped. Only worth it if users ask.

## What exists

- **WordPress core** reads `credit`, `copyright`, `caption`, `title`, `keywords` and camera fields from IPTC and
  EXIF into `image_meta` at upload (`wp_read_image_metadata()`, verified in 7.1.5). It doesn't read XMP rights
  fields (license page, licensor, creator contact), doesn't show `credit`/`copyright` in the UI, and doesn't
  output them anywhere.
- **Image Licensing Schema** (30 installs, v1.3): one site-wide Creative Commons or custom license, output as
  schema.org data. No per-image data, nothing read from files.
- **MMWW** (200 installs, since 2012): templates that fill title, caption, alt text and description from file
  metadata at upload. Covers images, audio, video, PDF. Doesn't publish rights.
- **SEO plugins** (Yoast, Rank Math) output `ImageObject` nodes in their own schema graphs. Overlap to handle,
  not compete with (verify their filters before relying on them).

The gap: nothing reads embedded rights, keeps them editable per image, and publishes them.

## What Google uses

From Google's "Image metadata in Google Images" documentation: a license page (schema.org `license`, or IPTC
"Web Statement of Rights") or an acquire-license page (`acquireLicensePage`, or IPTC "Licensor URL") makes an
image eligible for the Licensable badge. Either structured data or embedded IPTC photo metadata is enough. The
documentation's examples also use `creditText`, `creator` and `copyrightNotice` (verify which are required vs
recommended).

## Data

Own post meta per attachment, for example `_open_image_rights`:

```
{
  creator: [ "Name" ],
  credit: "Credit line",
  copyright: "Copyright notice",
  license: "https://…",          // license page (Web Statement of Rights)
  acquire_license: "https://…",  // Licensor URL
  source: "embedded" | "edited", // per field, so a re-read never overwrites an edit
}
```

Not stored in `image_meta`: core owns it and rewrites it when metadata is regenerated.

Sources, in priority order, read once at upload and on demand for the existing library:

1. Edits made in WordPress (never overwritten).
2. XMP (`dc:creator`, `dc:rights`, `photoshop:Credit`, `xmpRights:WebStatement`, `plus:Licensor`).
3. IPTC IIM (By-line, Credit, CopyrightNotice) through PHP's `iptcparse()`.
4. EXIF (Artist, Copyright).
5. Site defaults (a default license and licensing page, like Image Licensing Schema), applied at output time,
   not stored, so changing the default updates every image without its own value.

XMP parsing in PHP needs an XML parser with external entities off (PHP 8 disables entity loading by default;
verify for the extension used) and a fallback when no XML extension is present.

## Admin UI

- Fields in the attachment details (media modal and edit screen) through `attachment_fields_to_edit` and
  `attachment_fields_to_save`. Small: creator, credit, copyright, license URL, licensor URL, each showing whether
  it came from the file or was edited.
- Settings: default license (Creative Commons list plus "custom page"), default licensing page, whether to show
  visible credits, structured data on/off.
- Media Library: a column or filter for "no license information", and a bulk "read from files" action for the
  existing library (PHP, server-side: no browser queue needed).

## Output

- **Structured data:** collect the attachment IDs rendered on a page (the same `wp_content_img_tag` and
  `wp_get_attachment_image` hooks Open Image Optimizer would use), then print one JSON-LD block of
  `ImageObject`s in the footer with `contentUrl`, `license`, `acquireLicensePage`, `creditText`, `creator`,
  `copyrightNotice`. When an SEO plugin already outputs `ImageObject`s, add the properties to its nodes instead of
  duplicating them (verify the hooks).
- **Visible credit:** optional credit line under images, for example appended to the image block's caption, or a
  block binding that pulls the attachment's credit into a caption (Block Bindings API; verify what it supports
  for core/image in 6.6).

## Not in scope (first version)

- Writing rights back into files: it changes file bytes, which Open Image Optimizer and caches would see as a
  new file. Maybe later, as an explicit action.
- Audio, video, PDF (MMWW's territory).
- GPS and other privacy stripping: that's the optimizer's metadata mode.
- Watermarks, license sales, outbound license lookups.

## Open questions

1. Which URL does Google associate with an image served through `<picture>` (the `<img>` fallback or the chosen
   `<source>`)? It decides whether `contentUrl` should name the original or the WebP copy, and whether
   embedded IPTC-only fields in the original still count. Relevant to both plugins.
2. Per-author defaults (a photographer's user profile supplies creator and credit for their uploads)?
3. Same repository as Open Image Optimizer (shared tooling) or its own? Its own is simpler for WordPress.org
   review and releases.
4. Is there demand? The two existing plugins have 30 and 200 installs. Worth asking a few photographer or
   publisher sites before building.

## Rough effort

PHP-heavy, little JavaScript, no WebAssembly. About six steps: reader (XMP, IPTC, EXIF) with fixtures; post meta
and attachment fields; settings and defaults; structured data output; visible credits; bulk read for the existing
library. Smaller than the output-formats feature.
