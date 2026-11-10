# Stage 9: Plugin Compatibility (Draft Plan)

Parent plan: `notes/implementation.md`, milestone 9. Inserted on 2026-11-10 ahead of the 1.0 release, which moves to
stage 10 (server-side optimization to 11, the after-1.0 list to 12). The stage 8 steps still open (Firefox and
WebKit projects, the 5,000-image library, the slow-device run, the beta kit) can run alongside it.

Status: draft. The plugin list (below) is the user's to fill in; the analysis starts after that, in a new session.

## Goal

Before 1.0, we know how the plugin behaves next to the plugins a typical site runs, where each conflict comes from,
and what we do about it: fix it, document it, detect it in Site Health, or decline to support it. The free or lite
editions are installed on our own test sites, so every finding can be reproduced.

## Plugins to focus on
These plugins can modify how images are stored, processed, or organized. They may integrate with other image optimizers. This is not an exaustive list but representative of the plugins I and my clients use.
Feel free to find additional popular (more than 20,000 installs) plugins.


| Plugin | Source | Installations |
|---|---|---|
| Modern Image Formats | https://wordpress.org/plugins/webp-uploads/ | 100,000+ |
| WP Offload Media Lite for Amazon S3, DigitalOcean Spaces, and Google Cloud Storage | https://wordpress.org/plugins/amazon-s3-and-cloudfront/ | 30,000+ |
| Auto Image Attributes From Filename With Bulk Updater | https://wordpress.org/plugins/auto-image-attributes-from-filename-with-bulk-updater/ | 100,000+ |
| Super Page Cache  | https://wordpress.org/plugins/wp-cloudflare-page-cache/ | 70,000+ |
| Simple Image Sizes | https://wordpress.org/plugins/simple-image-sizes/ | 60,000+ |
| Image Regenerate & Select Crop | https://wordpress.org/plugins/image-regenerate-select-crop/ | 7,000+ |
| Enable Media Replace | https://wordpress.org/plugins/enable-media-replace/ | 600,000+ |
| Phoenix Media Rename | https://wordpress.org/plugins/phoenix-media-rename/| 50,000+ |
| Media Sync | https://wordpress.org/plugins/media-sync/ | 50,000+ |
| Filebird | https://wordpress.org/plugins/filebird/ | 200,000+ |
| Real Media Library | https://wordpress.org/plugins/real-media-library-lite/ | 100,000+ |
| Media Cleaner | https://wordpress.org/plugins/media-cleaner/ | 90,000+ |
| Regenerate Thumbnails | https://wordpress.org/plugins/regenerate-thumbnails/ | 1,000,000+ |
| LiteSpeed Cache | https://wordpress.org/plugins/litespeed-cache/ | 7,000,000+ |
| Polylang (stand-in for WPML Media Translation, which is paid only) | https://wordpress.org/plugins/polylang/ | 900,000+ |

Added after step 1 (2026-11-10). Other image optimizers (EWWW, Smush, ShortPixel, Imagify, Optimole) are skipped:
sites run one optimizer, not two.

## Where we touch other plugins

The contact points the analysis checks each plugin against. Verified against the code on 2026-11-10.

| Contact point | Code | What could go wrong |
|---|---|---|
| New uploads are enqueued on `wp_generate_attachment_metadata` at priority 1000 | `Queue/UploadHook.php` | A plugin that runs later rewrites, moves or deletes the files; one that runs earlier has already compressed them (double work, "not smaller" skips); uploads that never call it are never queued |
| Uploads through REST are recognized with `rest_pre_dispatch` / `rest_post_dispatch` | `Queue/UploadHook.php` | Plugins that upload through their own routes or admin-ajax |
| The browser reads each file from disk (`GET /items/{id}/source`, streamed by `Rest/FileResponse.php` through `rest_pre_serve_request`) | `Rest/FileResponse.php` | Offload plugins that remove local copies; plugins that filter REST output or add to it |
| Files are replaced in place, atomically, at the same path and URL; `filesize` in the metadata is updated | `Replace/Replacer.php`, `Media/Disk.php` | Sibling files another plugin derived from the old file (WebP or AVIF copies, offloaded copies, CDN caches) are now stale |
| `open_optimizer_file_replaced` and `open_optimizer_purge_cache` fire after a replace or restore | `Replace/Replacer.php`, `Media/Disk.php` | Only our own "clear your caches" notice listens: caches and CDNs keep serving the old bytes until they expire |
| Listed attachment-meta keys are put back when the plugin's own changes lose them | `Media/MetaGuard.php` | Plugins that store data in `_wp_attachment_metadata` (focal points, crops, offload info) |
| When anything rewrites a size file the plugin optimized, its original copy and record are dropped | `Originals/StaleGuard.php` (`intermediate_image_sizes_advanced`, `wp_get_missing_image_subsizes`, `image_make_intermediate_size`, `wp_generate_attachment_metadata`) | Regenerators and editors that write files without these filters go unnoticed, leaving an original copy that no longer matches |
| Original copies live in `uploads/open-optimizer-originals-<random>/`, guarded by `.htaccess`, `web.config` and `index.php` | `Originals/OriginalStore.php`, `Admin/SiteHealth.php` | Backup plugins double their archive size; media scanners and "unused file" cleaners list or delete them; security plugins rewrite the guards |
| Bulk "generate missing sizes" calls core's `wp_update_image_subsizes()` | `Bulk/Regenerator.php` | Plugins that add sizes conditionally, or skip generation on some requests |
| Deleting an attachment removes its jobs, bulk entries and original copies (`delete_attachment`) | `Plugin.php`, `Bulk/BulkService.php`, `Originals/OriginalStore.php` | Plugins that "trash" media differently, or delete files without deleting the attachment |
| The runner loads on every admin page (admin bar, Heartbeat, Web Workers, WASM from `build/codecs/`) | `Admin/Runner.php` | Admin-optimizing plugins that dequeue scripts, block Heartbeat, or set a CSP without `wasm-unsafe-eval` |
| The REST namespace `open-optimizer/v1` with cookie and nonce authentication | `Rest/*Controller.php` | Security plugins that disable REST for logged-in users or rate-limit it |
| Capabilities map to native ones (`map_meta_cap`) | `Capabilities.php` | Role editors and membership plugins; custom roles with `manage_options` but not `upload_files` |
| Media list column, row action, attachment-details panel, Settings › Media row | `Admin/MediaIntegration.php`, `Admin/MediaSettings.php` | Media library replacements and folder plugins that render their own grid or list |
| Multisite: per-site tables and settings | `Install/Installer.php` | Network media-sharing plugins |

## Categories

Each with what to look for. Candidates are only examples until the list above is filled in.

| Category | Examples (free or lite) | What to check |
|---|---|---|
| Other image optimizers | EWWW Image Optimizer, Smush, ShortPixel, Imagify, Optimole | Both acting on the same upload; whose output wins; double compression; their own backups next to ours |
| Next-gen format converters | WebP Express, Converter for Media, Performance Lab's Modern Image Formats | WebP or AVIF siblings made from the file before we replace it, and not remade after |
| Offload and CDN | WP Offload Media Lite, Media Cloud, Jetpack's image CDN | Local files removed or rewritten; replaced bytes never reaching the bucket or CDN |
| Page and object caches | LiteSpeed Cache, W3 Total Cache, WP Super Cache, WP Fastest Cache | Purging after a replace through `open_optimizer_purge_cache`; LiteSpeed's own image optimization |
| Thumbnail regeneration | Regenerate Thumbnails, Force Regenerate Thumbnails, WP-CLI `media regenerate` | Whether StaleGuard sees their writes |
| Image editing and cropping | Post Thumbnail Editor, Manual Image Crop, core's editor | Edited files and `-e123` names; restore after an edit |
| Media organizers and replacers | FileBird, Real Media Library, Enable Media Replace | Replacing a file under an attachment we optimized; their list or grid views |
| Security | Wordfence, Solid Security, All In One WP Security, Disable REST API | REST blocked, uploads folder rules, file-change alerts on our replacements |
| Backup and migration | UpdraftPlus, Duplicator, All-in-One WP Migration | The originals folder in archives; the random suffix after a migration |
| Multilingual | Polylang, WPML Media Translation | Attachments duplicated per language sharing one file |
| Page builders and themes | Elementor, Beaver Builder, block themes | Their own image sizes; files they write themselves |
| Admin and performance tweaks | Asset CleanUp, Perfmatters, Heartbeat Control | The runner's scripts dequeued, Heartbeat slowed or off |

## Method (proposed)

1. **Read before installing.** For each plugin on the list, read its code at the contact points above and write down
   which ones it touches and how. This sorts the list into "no contact", "contact, likely fine" and "likely conflict".
2. **Reproduce.** Install the likely conflicts on the test sites (Local, plus the 6.6 and multisite compat sites from
   `bin/compat`), one at a time, and run the scenario that would show the conflict: upload, bulk, restore,
   regenerate, delete.
3. **Record** each finding in this plan's Outcome: plugin and version, the contact point, what happens, and a proposed
   response (fix, document, Site Health check, or decline).
4. **Decide and fix** in groups, as in stage 8: decisions approved first, a branch per group off main, one commit
   per item, a PR with a Copilot review.
5. **Keep it tested.** Where a conflict is fixed, an e2e or PHPUnit test with the plugin installed (or its behavior
   simulated with the same hooks) keeps it fixed.

## Open questions

- Q1. Which plugins? (The table above.)
- Q2. Are paid plugins with a free tier in scope, and only their free features?
- Q3. Does a known conflict we decline to fix get a Site Health warning, a notice, or only an FAQ entry?
- Q4. Do we add listeners for `open_optimizer_purge_cache` for popular caches ourselves, or document the hook for
  their authors?

## Out of scope

- Paid-only plugins and features we can't install.
- Server-level caches and CDNs that no plugin controls (stage 8's host testing covers those).

## Outcome

### Step 1: code reading (2026-11-10)

Read from the wordpress.org stable zips, nothing installed. Plugin citations are `file:line` in that version's
source; the claims about our own code were checked against `includes/`.

| Plugin | Version | Verdict |
|---|---|---|
| Modern Image Formats (webp-uploads) | 2.7.1 | WebP output: contact, likely fine. AVIF output (the default where the server can encode it): likely conflict, we optimize almost nothing |
| WP Offload Media Lite | 3.4.4 | Likely conflict |
| Auto Image Attributes | 4.9.1 | Contact, likely fine (post fields only; commas in upload names) |
| Super Page Cache | 5.3.10 | Contact, likely fine; images stay cached for a year unless we purge them |
| Simple Image Sizes | 3.2.6 | Likely conflict |
| Image Regenerate & Select Crop | 8.2.2 | Likely conflict |
| Enable Media Replace | 4.2.3 | Likely conflict |
| Phoenix Media Rename | 3.13.6 | Likely conflict |
| Media Sync | 1.5.3 | Likely conflict, if the user imports our originals folder (listed by default) |
| FileBird Lite | 6.5.9 | Contact, likely fine |
| Real Media Library Lite | 4.23.7 | Likely conflict, only with shortcuts |
| Media Cleaner | 7.3.7 | Likely conflict |

#### Our own gaps the reading exposed

These are ours to fix whatever the plugin; most plugin conflicts below reduce to one of them.

- **G1. A changed file is re-optimized from its old original.** `FileSet::describe()` trusts an `_open_optimizer`
  record and its manifest copy without comparing the file's current sha1 (already computed as the fingerprint) to
  `optimized_sha1`. `OriginalStore::source_for()` then serves the old copy, and `Replacer::accept()` only checks the
  fingerprint taken at job start, so a job writes the old picture over the new one when type and dimensions match.
  Upload and manual jobs include optimized files (`JobService` filters by settings hash only for bulk runs). Reached
  by Enable Media Replace (main and `-scaled` files), Simple Image Sizes and SIRSC (size files, same name, new crop),
  SIRSC's sharpen, and any direct write. Restore is safe (it skips files matching neither sha1).
- **G2. StaleGuard misses writes with no attachment ID.** `remember()` reads the ID from the filter's third argument;
  Simple Image Sizes applies `intermediate_image_sizes_advanced` with one argument, and SIRSC saves through its own
  editor calls with none of the hooks. G1's sha1 check covers these without plugin-specific code.
- **G3. Restore writes to keys that are no longer the attachment's files.** `OriginalStore::restore()` writes a copy
  when the target is missing, so after a rename (Phoenix, EMR "replace and search", SIRSC SEO rename, SIS and SIRSC
  dropping `-scaled`) Restore recreates old-name orphan files and restores none of the current ones. Old keys' records
  and copies linger until the attachment is deleted.
- **G4. Renamed files are optimized a second time.** The renamed main file has no record, so the next job stores the
  already-optimized bytes as its "original" and re-encodes them (a second lossy generation). Matching a new file's
  sha1 against the old keys' `optimized_sha1` would let us re-key the record and copy instead.
- **G5. Deletion without `delete_attachment`.** Media Cleaner's trash changes `post_type` to `wmpc-trash`; Empty
  Trash then calls `wp_delete_post()`, which never fires `delete_attachment`. Our copies and job rows are orphaned.
  `before_delete_post` for any post carrying `_open_optimizer_originals` would cover it.
- **G6. Scanners see the originals folder.** Media Sync lists it and imports copies as attachments (sizes are then
  generated inside it, we queue it, and deleting that attachment deletes our backup). Media Cleaner Pro's file scan
  would likely trash it (Pro code not available; free only counts it). SIRSC's uploads inspector lists it (read-only).
  Exclusion filters exist: `media_sync_filter_is_scan_object_ignored`, `wpmc_excluded_dirs`. We should also refuse
  attachments whose file is inside `OriginalStore::dir()`.

#### Per plugin

- **Modern Image Formats.** `wp_generate_attachment_metadata` at 10 (before our 1000). With the JPEG fallback off
  (default unless the theme supports `picture`), `_wp_image_meta_replace_original()` makes the WebP/AVIF the attached
  file and the JPEG becomes `original_image`, while `post_mime_type` stays `image/jpeg` (`hooks.php:134-174`). AVIF is
  the default format when the server can encode it (`helper.php:31,355-366`): every file except `original_image` is
  skipped as unsupported, yet the attachment counts as supported in bulk and the media UI. With the fallback on, the
  `-jpg.webp`/`.avif` siblings in `sources` are made from the original and served by the front end, so visitors
  rarely get our optimized JPEGs. It never regenerates siblings on our re-save (`image-edit.php:302-321` acts only
  inside the core editor). Our re-save keeps `sources`, but `sources[*].filesize` goes stale. Options: a docs snippet
  for `webp_uploads_upload_image_mime_transforms`, a Site Health note when the attached file is AVIF, optimizing WebP
  siblings listed in `sources`.
- **WP Offload Media Lite.** Offloads on `wp_update_attachment_metadata` at 110, inside `wp_create_image_subsizes()`,
  before our enqueue (`integrations/media-library.php:74,201-361`). "Remove local media" (in Lite) deletes all local
  files right after the upload (`core.php:36-63`), so our job finds nothing. Without it, our later metadata re-save
  re-uploads every existing file to the same key (no comparison, `upload-handler.php:107-292`), but is skipped when
  any registered size is missing from the metadata (`media-library.php:279-285`). Keys are versioned only when an
  item is created and uploads carry `max-age=31536000`; Lite has no CDN invalidation, so a CDN keeps old bytes. With
  "copy to bucket" on, our re-save offloads media that was never offloaded (and strips it locally if removal is on).
  Hooks: `as3cf_pre_update_attachment_metadata` (delay the offload while our job is pending),
  `as3cf_preserve_file_from_local_removal`, `as3cf_remove_local_files`.
- **Auto Image Attributes.** `add_attachment` for title, caption, alt; `wp_handle_upload_prefilter` replaces commas
  in names (option); blanks `image_meta['title']` on read. No file or metadata writes.
- **Super Page Cache.** Caches HTML only, but writes a one-year `immutable` header for images to the root
  `.htaccess` and its Cloudflare rule respects it (`Htaccess_Writer.php:57-84`). Its attachment hooks purge the
  attachment's pages, never file URLs, and it doesn't listen to metadata updates. URL purge works in the free edition
  with Cloudflare connected: `\SPC\Modules\Cache_Controller::purge_urls( $urls )` (`Cache_Controller.php:563`), or
  `do_action( 'swcfpc_purge_cache', $urls )`, where an empty array purges the whole site. It drops URLs on other
  hosts. "Heartbeat disabled" in admin deregisters `heartbeat` at `admin_enqueue_scripts` 100
  (`Heartbeat_Control.php:63-71`): the runner still loads but its Heartbeat wake-up stops. REST is never cached.
- **Simple Image Sizes.** Regenerates with its own copy of old core code (`Admin/Main.php:251-332`) from the
  filtered attached file, overwrites same-name size files through core's `image_make_intermediate_size()`, and
  applies `wp_generate_attachment_metadata` with `create`, which queues our upload job. With G1 and G2 that job
  writes the old crop back. On `-scaled` images it names sizes `name-scaled-WxH`, orphaning the old size files and
  our records for them (G3).
- **Image Regenerate & Select Crop.** On upload (priority 1, before us) it removes `-scaled` by default
  (`sirsc_keep_scaled` forced false, `inc/debug.php:17`) and deletes some size files. Regenerate and crop save through
  `wp_get_image_editor()` to the same paths with none of StaleGuard's hooks and no re-queue (G1, G2); they also
  `update_attached_file()` away from `-scaled`. Optional sharpen re-encodes every size in place on every
  `wp_generate_attachment_metadata`, including our "generate missing sizes". The SEO add-on renames files (G3, G4).
  Hooks: `sirsc_image_processed( $id, $size )`, `sirsc_image_file_deleted`, `sirsc_seo_file_renamed( $id, $old, $new )`,
  `sirsc_keep_scaled`. It replaces the media grid templates but keeps the compat fields (our details field should
  still show; to confirm).
- **Enable Media Replace.** Deletes the old files with `wp_delete_attachment_files()` (no `delete_attachment`),
  copies the new file in, then calls `wp_generate_attachment_metadata` (`create`, which queues us) and saves
  (`ReplaceController.php:105-251`). Size files are caught by StaleGuard; the main and `-scaled` files are not, so G1
  reverts a same-dimensions replacement. "Replace and search" renames (G3). It flushes several page caches itself and
  fires `wp_handle_replace` (`['post_id' => $id]`, before any file changes), `emr_after_remove_current` and
  `enable-media-replace-upload-done`. Hooking `wp_handle_replace` to drop our records and copies fixes it outright.
  It can also replace a file's bytes with a different type under the same name (JS warning only).
- **Phoenix Media Rename.** Copies and unlinks the main file and `-scaled` to new names, deletes the sizes and calls
  `wp_generate_attachment_metadata` (`create`) (`class-media-rename.php:636-806`): G3 and G4. Its only action,
  `pmr_renaming_successful`, carries names but no ID; core's `update_attached_file` filter fires with the ID first.
  It handles ShortPixel by name only. Our bulk action value must not be `rename` or `retitle` (its `load-upload.php`
  redirect).
- **Media Sync.** Recursive scan of uploads that skips only a few exact names (`MediaSync.class.php:1250-1348`), so
  our originals folder is listed and importable (G6). Filter: `media_sync_filter_is_scan_object_ignored` (true for a
  directory skips its subtree).
- **FileBird Lite.** Virtual folders only. Caches `fb_filesize` on the first metadata insert, so sorting by size
  goes stale after we optimize (the displayed size reads `filesize`, which we update). Its `posts_clauses` folder
  filter applies to attachment queries only on the upload screen. Our column, row action, bulk action and details
  field should still show.
- **Real Media Library Lite.** Virtual folders. Shortcuts (reachable in Lite through `bulk/move` with `isCopy`) are
  extra attachments whose file and metadata meta are redirected to the source (`Shortcut.php:125-195`), but our
  `_open_optimizer*` meta is not: a shortcut looks unoptimized and would re-encode the source's optimized files.
  Skip with `wp_attachment_is_shortcut( $id )`.
- **Media Cleaner.** The free scan works from the media library. Trash moves files with `rename()` into
  `wp-content/.media-cleaner-private-*/trash/` and back on restore (bytes intact, our state stays valid); Empty Trash
  is G5. Its scan fingerprint makes trashing fail safely when we optimized between scan and clean. Exclude our folder
  with `wpmc_excluded_dirs` (exact basename match).

#### Candidates for step 2

Likely conflicts to reproduce first, by expected impact: Enable Media Replace and Simple Image Sizes (G1, visible
damage), SIRSC, Media Cleaner (G5), Media Sync (G6), Phoenix (G3, G4), Offload Media (bucket needed: MinIO or a test
bucket), Modern Image Formats on an AVIF-capable server, Real Media Library shortcuts. The cache check for Super
Page Cache needs a Cloudflare zone; its Heartbeat check doesn't.

- EMR: optimize a JPEG (under and over 2560 px, keep originals on), "Just replace" with a different picture of the
  same dimensions, let the runner run: the full and `-scaled` files show the old picture. Then "replace and
  search" and Restore: old-name files reappear.
- SIS and SIRSC: optimize, change a cropped size's position (same dimensions), regenerate: look at that size's
  pixels after our job (SIS) or after Restore and re-optimize (SIRSC), and our records for it.
- Media Cleaner: optimize an unused image, scan, trash, restore (state intact?), trash, Empty Trash: copies and job
  rows left behind.
- Media Sync: scan with originals kept, import one copy, delete that attachment, try Restore on the real image.
- Phoenix: rename an optimized image (with and without `-scaled`): old keys remain, the new "original" copy's sha1
  equals the old optimized bytes, Restore writes old names.
- Offload Media: upload with removal off and on, optimize, compare bucket objects; register a new size, then
  optimize an old image (no re-upload expected).
- Modern Image Formats: default settings on an AVIF-capable server, then WebP without fallback, then with fallback
  and `<picture>`.
- Real Media Library: optimize, make a shortcut, run bulk: is the source re-encoded?
