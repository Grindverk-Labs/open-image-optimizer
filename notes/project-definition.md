# Open Image Optimizer: Project Definition

## Purpose

Open Image Optimizer is a free WordPress plugin that reduces the size of
Media Library images without third-party image-processing services, accounts,
or licenses. It uses browser-based WebAssembly codecs running in Web Workers,
so image optimization happens on the administrator's device.

The plugin supports JPEG, PNG, and WebP files. It preserves each file's format:
a JPEG stays a JPEG at the same URL. Optionally, it adds WebP versions next to
the files and serves them to browsers.

## Distribution and Compatibility

- **Plugin name:** Open Image Optimizer
- **Plugin slug and text domain:** `open-optimizer`
- **License:** GPL-2.0-or-later
- **Distribution:** WordPress.org
- **WordPress:** 6.6 and later
- **PHP:** 8.0 and later
- **Multisite:** Basic support with settings and queues per site
- **Browser support:** Browser APIs must be Baseline Widely Available when a
  plugin release ships.
- **Accessibility:** Administrator UI meets WCAG 2.2 AA.
- **Translations:** All administrator-facing text is translation-ready.

The plugin makes no outbound requests for processing, telemetry, error
reporting, or codec downloads. Its only request is to the site itself, to
check that the originals can't be downloaded (Site Health and Settings).
WordPress makes its standard plugin update checks.

## Processing Model

Open Image Optimizer bundles its WebAssembly codecs and runs them in browser
Web Workers. Browser processing is the only optimization architecture in the
first release.

WordPress's native image-generation process creates missing registered image
sizes during a bulk regeneration job. The plugin detects the generated files
through WordPress image-generation hooks, then sends them to the browser queue
for optimization.

If WordPress cannot generate a requested size, that size is skipped, the job
continues, and the native-generation error is logged.

## Image Handling

- Supported formats are JPEG, PNG, and WebP.
- Unsupported formats, including GIF, AVIF, HEIC, TIFF, and SVG, are left
  untouched and have no optimization controls.
- Animated PNG and animated WebP files are skipped and logged.
- Optimization preserves pixel dimensions and visual orientation. It never
  resizes, crops, rotates, or otherwise changes image content beyond the
  selected compression mode. WordPress itself scales uploads over its "big
  image" threshold, which the plugin can set (max image size,
  `notes/max-image-size.md`).
- Optimized files retain their WordPress attachment ID and existing file URLs.
- If an optimized file would be larger than its source, the source remains in
  place and the skipped optimization is logged.
- Media stored by WP Offload Media is supported. Other offload/storage plugins
  are out of scope for the first release.

## Optimization Flows

### New Uploads

New supported uploads are queued for background optimization automatically by
default. WordPress completes the upload first, then the browser processes the
original and all generated sizes. Administrators can globally choose manual
rather than automatic optimization.

If the browser cannot run the required Web Worker or WebAssembly features,
WordPress continues the upload normally and the skipped optimization is logged.

### Individual Optimization

Users can optimize an individual Media Library item they are permitted to edit.
The action processes the original and all currently generated sizes by default.
It offers an optional before-and-after preview before replacement.

### Bulk Regeneration and Optimization

Administrators can run a bulk job for selected Media Library items or all
supported images. The bulk job can generate every currently registered
WordPress, theme, and plugin image size before optimizing the resulting files.

## Queue Behavior

The plugin uses one coordinated, site-wide queue. Its priority order is:

1. New uploads
2. Individual manual jobs
3. Bulk jobs

Worker concurrency is adaptive to the browser/device. The UI shows active
worker count and enough performance information for users to evaluate it.

Authorized users can pause, resume, and cancel jobs. Cancellation leaves
already optimized files in place and logs unfinished items. Interrupted work is
persisted and resumable: the initiating user resumes it by default, while an
administrator can take over.

If a media item changes or is deleted while queued, its stale job item is
skipped and logged. A failed optimization is retried once automatically before
being marked failed.

## Safety Limits

The plugin skips and clearly explains images that exceed configurable browser
processing limits. Defaults are:

- Maximum source file size: 25 MB
- Maximum decoded image size: 24 megapixels

## Compression Settings

Quality settings are global and per format.

- JPEG default quality: 82
- WebP default quality: 80
- PNG optimization is lossless by default.

Lossy PNG compression is available only when explicitly selected for an
individual manual optimization or a selected bulk run. Automatic uploads always
use lossless PNG optimization.

## Metadata

By default, the plugin preserves:

- Standard embedded rights metadata, including copyright, creator, credit, and
  license fields
- Embedded layout metadata keys (orientation, resolution, color space, and
  focal point and crop regions)
- The IPTC `DigitalSourceType` XMP field (AI origin label), always kept
- WordPress attachment metadata `image_meta` (restored if altered during the
  plugin's own saves)
- ICC color profiles

Metadata is not exposed in the settings UI or stored in the option. Sites that
need to preserve all metadata, strip nonessential metadata, change sRGB ICC
handling, or customize the embedded or attachment-meta keep-lists can do so in
code through the `open_optimizer_settings` filter.

When a codec or target format does not preserve a required embedded field
directly, the plugin attempts to reinsert the kept metadata after encoding and
logs any fields that still could not be retained.

## Backups and Restoration

Replacement mode is the default and retained original backups are enabled by
default. Backups:

- Are byte-for-byte copies of pre-optimization source files, including original
  metadata
- Are stored in a protected, plugin-managed location
- Are retained until the media item is deleted or an administrator purges them
- Are not exposed as Media Library URLs

Administrators can restore the original upload and all backed-up generated
sizes together, or purge backups for individual items or all items without
deleting optimized media. The settings UI shows total backup storage usage.

Repeated optimization uses the original backup as its source when one exists;
otherwise it is prevented.

## Permissions

The plugin uses native WordPress capabilities by default, with configurable
custom capability mapping.

- Administrators configure settings and manage logs.
- Users with upload capabilities can optimize media they are allowed to edit.
- Administrators can view all log records.
- Other authorized users can view only their own log records.

## Logging and Feedback

The administrator UI provides live queue status and summaries only; it does not
send email notifications.

Logs include timestamps, media item, user, outcome, skip/error reason, source
and optimized sizes, compression settings, and elapsed time. They provide both
per-media summaries and expandable per-file details.

Log retention is configurable and uses both limits. The defaults are:

- 10,000 records
- 90 days

The oldest records are removed when either limit is exceeded. Logs cover image
processing activity only, not configuration changes, and are not exported as
CSV in the first release.

## Administration and Extensibility

Activation requires a setup screen that confirms backup, format, quality, and
automatic-processing settings before any automatic optimization begins.

The plugin provides a small documented set of stable WordPress actions and
filters for settings (including metadata policy and keep-lists), supported
media, queue events, replacement behavior, and cache handling. It emits a
documented cache hook
and presents a cache-purge notice after URL-preserving replacement, allowing
site-specific cache integrations. Support for specific plugins, such as Super
Page Cache, WP Offload Media and Elementor, is bundled, one class each, in
`includes/Integrations/` (`docs/hooks.md`).

On uninstall, administrators can choose whether plugin settings, logs, queue
state, and retained backups are removed or retained.
