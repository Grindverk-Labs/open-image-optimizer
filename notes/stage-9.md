# Stage 9: Plugin Compatibility

Parent plan: `notes/implementation.md`, milestone 9. Inserted on 2026-11-10 ahead of the 1.0 release, which moves to
stage 10 (server-side optimization to 11, the after-1.0 list to 12). The stage 8 steps still open (Firefox and
WebKit projects, the 5,000-image library, the slow-device run, the beta kit) can run alongside it.

Status: done (2026-11-17). Summary at the end of Outcome.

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

- Q1. Which plugins? (The table above.) Answered: the 15 in the table, read in step 1.
- Q2. Are paid plugins with a free tier in scope, and only their free features? Answered (2026-11-13): free
  features only. A paid plugin is run on a test site when we have it (Media Cleaner Pro in step 2), never
  committed; paid-only features are out of scope.
- Q3. Does a known conflict we decline to fix get a Site Health warning, a notice, or only an FAQ entry? Answered
  (2026-11-13): every known conflict goes in readme.txt's "Known compatibility issues" section. A Site Health
  warning is added when another plugin's setting can damage images and we can tell it is on (N1). No admin notices.
- Q4. Do we add listeners for `open_optimizer_purge_cache` for popular caches ourselves, or document the hook for
  their authors? Answered (2026-11-13): our own listener only where a cache keeps image files and has a public
  purge-by-URL API: Super Page Cache (`swcfpc_purge_cache`, `Media\Caches`). Its action purges synchronously,
  bypassing its queue, so a job's last REST request waits for the Cloudflare call; an empty list purges the whole
  site, so it is never sent one. LiteSpeed's purge covers pages only. Other caches: the hook is documented in
  docs/hooks.md and the readme FAQ.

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
| Regenerate Thumbnails | 3.1.6 | Contact, likely fine (core paths; G1 covers `-scaled`; G3 with "delete old sizes") |
| LiteSpeed Cache | 7.9.3 | Page cache: likely fine. QUIC.cloud image optimization or "auto rescale original": likely conflict |
| Polylang | 3.9.2 | Likely conflict with media translation on (G7) |

#### Our own gaps the reading exposed

These are ours to fix whatever the plugin; most plugin conflicts below reduce to one of them.

- **G1. A changed file is re-optimized from its old original.** `FileSet::describe()` trusts an `_open_optimizer`
  record and its manifest copy without comparing the file's current sha1 (already computed as the fingerprint) to
  `optimized_sha1`. `OriginalStore::source_for()` then serves the old copy, and `Replacer::accept()` only checks the
  fingerprint taken at job start, so a job writes the old picture over the new one when type and dimensions match.
  Upload and manual jobs include optimized files (`JobService` filters by settings hash only for bulk runs). Reached
  by Enable Media Replace (main and `-scaled` files), Simple Image Sizes and SIRSC (size files, same name, new crop),
  SIRSC's sharpen, and any direct write. Restore is safe (it skips files matching neither sha1).
  **Fixed in PR #19** (fix/s9-changed-files): a job start forgets the record and copy of a file whose sha1 matches
  neither what we wrote nor, after a restore, the kept copy.
  **Changed since.** PR #136 stops the job instead when such a file has an original, because an interrupted
  optimization looks the same. That also refused replaced and regenerated images, so StaleGuard now starts over
  files rewritten by the time `wp_generate_attachment_metadata` runs with `create`. Direct writes without that filter
  (SIRSC's crop and sharpen) are still refused.
- **G2. StaleGuard misses writes with no attachment ID.** `remember()` reads the ID from the filter's third argument;
  Simple Image Sizes applies `intermediate_image_sizes_advanced` with one argument, and SIRSC saves through its own
  editor calls with none of the hooks. Core also writes `-scaled` and `-rotated` before
  `intermediate_image_sizes_advanced` fires, so every re-run of `wp_generate_attachment_metadata` (Regenerate
  Thumbnails, EMR, Phoenix) rewrites them unseen (`big_image_size_threshold` carries the ID earlier). G1's sha1 check
  covers all of these at the next job start without plugin-specific code; the record stays stale until then.
  **Covered by G1, checked in PR #25** (fix/s9-unseen-writes): no code change. `JobServiceTest` regenerates a
  `-scaled` file through core and writes a size the way Simple Image Sizes does (the size filter without the
  attachment, then `image_make_intermediate_size()`): StaleGuard misses both, Restore leaves the new picture alone
  (skipped), and the next job forgets the record and copy and starts from the new file. Until that job the
  attachment still shows the file as optimized.
  **Changed since #136:** see G1. `-scaled` is started over as soon as the metadata is generated.
- **G3. Restore writes to keys that are no longer the attachment's files.** `OriginalStore::restore()` writes a copy
  when the target is missing, so after a rename (Phoenix, EMR "replace and search", SIRSC SEO rename, SIS and SIRSC
  dropping `-scaled`) Restore recreates old-name orphan files and restores none of the current ones. Old keys' records
  and copies linger until the attachment is deleted. Regenerate Thumbnails' "delete old sizes" (off by default) and
  SIRSC's cleanups delete size files the same way, and Restore brings them back outside the metadata.
  **Fixed in PR #22** (fix/s9-renamed-files): Restore only writes the attachment's current files, and a job start or
  restore first drops records and copies under names whose files are gone. Names whose files still exist are kept
  (the copy may be their only original) and purged with the attachment. Deviation: no separate `gone` list in
  Restore's result, since after reconcile no such name is the attachment's or shown anywhere.
- **G4. Renamed files are optimized a second time.** The renamed main file has no record, so the next job stores the
  already-optimized bytes as its "original" and re-encodes them (a second lossy generation). Matching a new file's
  sha1 against the old keys' `optimized_sha1` would let us re-key the record and copy instead.
  **Fixed in PR #22**: the same reconcile step moves a gone name's record and copy to a current file with no record
  that holds the bytes last known under it (what we wrote, or the original after a restore). When the copy can't move
  (its new place is taken), the record still moves and the copy is dropped, so the file stays optimized without
  an original rather than being re-encoded (PR #22 review). Sizes regenerated from the optimized main file are still new files, encoded from it.
- **G5. Deletion without `delete_attachment`.** Media Cleaner's trash changes `post_type` to `wmpc-trash`; Empty
  Trash then calls `wp_delete_post()`, which never fires `delete_attachment`. Our copies and job rows are orphaned.
  `before_delete_post` for any post carrying `_open_optimizer_originals` would cover it. LiteSpeed's DB optimizer
  "clean trashed posts" deletes trashed posts and their meta with raw SQL (attachments are trashed only with
  `MEDIA_TRASH`), which no hook sees: only a sweep for copies whose attachment is gone would catch that.
  **Fixed in PR #23**: `before_delete_post` runs the `delete_attachment` handlers for a post with an attached file
  that is no longer of type `attachment` (`_wp_attached_file` rather than our meta, so waiting bulk images and
  queued jobs of never-optimized images are settled too). The raw SQL case isn't swept: Site Health info counts
  files in the originals folder that no manifest lists, and nothing deletes them (a restored database backup would
  list them again).
- **G6. Scanners see the originals folder.** Media Sync lists it and imports copies as attachments (sizes are then
  generated inside it, we queue it, and deleting that attachment deletes our backup). Media Cleaner Pro's file scan
  would likely trash it (Pro code not available; free only counts it). SIRSC's uploads inspector lists it (read-only).
  Exclusion filters exist: `media_sync_filter_is_scan_object_ignored`, `wpmc_excluded_dirs`. We should also refuse
  attachments whose file is inside `OriginalStore::dir()`.
  **Fixed in PR #24**: both filters are used while the folder is inside uploads, and an image whose file is inside
  the folder is unsupported (never optimized). Media Cleaner Pro 7.3.7 (bought for this) confirmed the risk: its
  filesystem scan reported every copy and the guard files as `ORPHAN_FILE`. Deviation: the filters are registered
  when the plugin file loads, since Pro reads `wpmc_excluded_dirs` in a `plugins_loaded` callback that runs before
  ours (plugins load alphabetically). Review: bulk runs over the whole library listed such an image (the query
  checked the format only) and, with missing sizes on, generated its sizes inside the folder before it was
  refused; the list and the estimate now leave it out (images whose `_wp_attached_file` names the folder are checked
  with `Support::is_supported`, so a same-named folder elsewhere stays in), and a bulk image is
  checked before its sizes are made. Not covered: an image imported from the folder before the fix still lists a
  copy as its file, and deleting it deletes that copy.
- **G7. Attachments sharing one file.** State is per attachment but original copies are per file key, so two
  attachments with the same `_wp_attached_file` share copies. Polylang media translations (and Real Media Library
  shortcuts) do this: the second attachment looks unoptimized and is re-encoded from optimized bytes, adopts the
  first one's copy, and deleting either purges the copies the other relies on. Since G1, the first attachment's next
  job also sees its file as changed and deletes the shared copy. Treating attachments that share a file as one owner
  (or checking for other owners before purging or forgetting) would cover it; Polylang does the same for WP Offload
  Media (`integrations/wp-offload-media/as3cf.php:26-28`). **Fixed in PR #21** (fix/s9-shared-files): the oldest
  attachment with the same `_wp_attached_file` owns the files, the others are refused (`open_optimizer_shared`) and
  skipped by bulk, and deleting the owner hands its records and copies to the next one. The media list still shows a
  non-owner as "Not optimized" (the lookup is an unindexed meta scan, too slow per row). Review: the hand-over also
  carries the owner's `last_job_id`.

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
  applies `wp_generate_attachment_metadata` with `create`, which queues our upload job. Before G1's fix that job
  wrote the old crop back; it now starts from the new size file (G2). On `-scaled` images it names sizes `name-scaled-WxH`, orphaning the old size files and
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

- **Regenerate Thumbnails.** One REST request per attachment (`regenerate-thumbnails/v1/regenerate/{id}`) that
  calls core `wp_generate_attachment_metadata()` from `original_image` (`class-regeneratethumbnails-regenerator.php`
  `:139-143,202`): StaleGuard sees the sizes (core passes the ID), not `-scaled` (G2, now caught by G1), and our upload
  hook queues a job (`create`). "Skip existing correctly sized thumbnails" (default on) leaves our optimized sizes
  alone. New sizes are made from our optimized `original_image`, so their copies are of derived bytes. "Delete
  thumbnail files for old unregistered sizes" deletes files directly (G3).
- **LiteSpeed Cache.** Its image optimization needs a QUIC.cloud account (no local encoding). When used, it
  overwrites files on pull without checking they still match what it sent (`img-optm-pull.trait.php:309-370`), keeps
  `x.bk.jpg` backups and `x.jpg.webp` siblings beside the files, and serves the siblings in the HTML when WebP is on
  (the non-essential presets turn on auto-request and WebP). Our rewrites never refresh its siblings. "Auto rescale
  original images" (off by default) runs on `wp_update_attachment_metadata` at 9 in every context
  (`media.cls.php:97-100,150-188`): it builds the path from the current month's upload subdir, so our metadata re-save
  of an older `-scaled` attachment rewrites `file` to the wrong month and drops `original_image`, and in the current
  month moves `-scaled` over the original. Its URL purge tags cached pages only, not static files; nothing to purge
  for images. Browser cache (all presets) sends one-year expiry for images. Backend Heartbeat control at TTL 0
  deregisters Heartbeat. Hooks: `litespeed_img_pull_ori`, `litespeed_media_rename`, `litespeed_media_reset`,
  `litespeed_media_check_webp`.
- **Polylang.** With media translation, a translation is a new attachment with the same `_wp_attached_file` and a
  copy of the metadata (`translated-post.php:322-391`); our underscore meta is not copied (`pll_copy_post_metas`),
  and no `wp_generate_attachment_metadata` runs, so it isn't queued but bulk counts and optimizes it (G7). Metadata
  updates sync across translations, but only if the user can edit every translation (`sync-metas.php:48-50`), so a
  filesize re-save by an author can silently fail. Its `wp_delete_file` filter keeps files another attachment still
  references, not our copies. Admin attachment queries are filtered by the admin language; our bulk uses SQL and is
  unaffected. Hooks: `pll_translate_media`, `pll_get_post_translations()`.

#### Candidates for step 2

Likely conflicts to reproduce first, by expected impact: Enable Media Replace and Simple Image Sizes (G1), SIRSC,
Media Cleaner (G5), Media Sync (G6), Phoenix (G3, G4), Offload Media (bucket needed: MinIO or a test bucket), Modern
Image Formats on an AVIF-capable server, Real Media Library shortcuts. The cache check for Super Page Cache needs a
Cloudflare zone; its Heartbeat check doesn't.

Gaps already fixed (G1 in #19, G7 in #21, G3 and G4 in #22, G5 in #23, G6 in #24, G2 covered by G1 in #25) are run
as checks that the fix holds; the expected results below are the fixed behavior.

- EMR: optimize a JPEG (under and over 2560 px, keep originals on), "Just replace" with a different picture of the
  same dimensions, let the runner run: the full and `-scaled` files keep the new picture and get new copies of it
  (G1). Then "replace and search" and Restore: no old-name files appear, and the new names are restored or reported
  as never optimized (G3).
- SIS and SIRSC: optimize, change a cropped size's position (same dimensions), regenerate: after our next job (SIS),
  or after Restore and re-optimize (SIRSC), that size shows the new crop and its record and copy describe it (G1).
- Media Cleaner: optimize an unused image, scan, trash, restore: state and copies intact. Trash again (with a job
  queued for it), Empty Trash: its copies are deleted, usage drops, and the job finishes with the item skipped as
  `deleted` (G5). Site Health info shows no unlisted copies.
- Media Sync: scan with originals kept: the originals folder isn't listed. Media Cleaner Pro: filesystem scan with
  originals kept: nothing in the folder is reported. An image pointed at a copy shows no optimization controls (G6).
- Phoenix: rename an optimized image (with and without `-scaled`), then start a job: the renamed main (and
  `-scaled`) files keep their records and copies under the new names, the copy's sha1 is the true original, the old
  size keys are gone, and Restore writes no old names (G3, G4).
- Offload Media: upload with removal off and on, optimize, compare bucket objects; register a new size, then
  optimize an old image (no re-upload expected).
- Modern Image Formats: default settings on an AVIF-capable server, then WebP without fallback, then with fallback
  and `<picture>`.
- Real Media Library: optimize, make a shortcut, run bulk: the shortcut is skipped as `shared` and the source isn't
  re-encoded; delete the source: its shortcuts and copies go (G7).
- Regenerate Thumbnails: optimize a large JPEG, regenerate with skip on and off (sizes rewritten unseen are caught
  at the next job, G1/G2); then "delete old sizes" after unregistering a size, and Restore: the deleted size doesn't
  reappear and its copy is dropped (G3).
- LiteSpeed Cache: "auto rescale original" on, optimize an older `-scaled` attachment and inspect `file`,
  `original_image`, `_wp_attached_file`. With a QUIC.cloud account: optimize, then request and pull (and the reverse).
- Polylang: EN and FR with media translation; optimize in EN, translate, run bulk (FR skipped as `shared`),
  re-optimize EN (the shared copies are kept), Restore FR (refused or nothing to do), delete EN (FR inherits the
  records and copies) (G7).

### Step 2: reproduction (2026-11-12)

On a separate Local site (mediacleaner-test.local, WordPress with our plugin from main at 0305709, keep originals on,
automatic optimization on), one plugin active at a time. Our plugin's optimization ran in a real browser (the queue
runner on an admin page, Playwright); the other plugins were driven through their own code paths (WP-CLI commands,
their REST routes, or the controller their form calls). Files and copies were compared by sha1 before and after each
step. Not run (need an account or server): Offload Media, Modern Image Formats on an AVIF server, LiteSpeed with
QUIC.cloud, Super Page Cache with Cloudflare.

Fixed gaps, all holding:

- **Media Cleaner Pro 7.3.7** (G5): trash and recover keep records, copies and file bytes. Trash with a manual job
  queued, then Empty Trash: copies deleted, usage drops by the image's share, the job is logged skipped (`deleted`),
  no unlisted copies. Filesystem scan (G6): nothing from the originals folder is reported.
- **Media Sync 1.5.3** (G6): its scan lists no file from the originals folder.
- **Enable Media Replace** (G1, G3): "Just replace" with a different picture of the same size, on a 1600 px JPEG and a
  3200 px one (`-scaled`): EMR's metadata pass queues our upload job, whose start drops every record and copy; after
  the runner each copy is the new picture (main, `-scaled`, `original_image`, sizes). "Replace and search" to a new
  name: Restore reports no copies, writes no old names, and the old copies are gone; once optimized, Restore brings
  the renamed files back byte-identical.
- **Simple Image Sizes 3.2.6** (G1): crop position changed on a 400x400 size, then its regenerate: its metadata pass
  queues our upload job, which drops the regenerated sizes' records and copies; after the runner each copy is the new
  crop.
- **Image Regenerate & Select Crop 8.2.2** (G1, G2): on upload it removes `-scaled` before our job, so the full file
  is optimized and nothing is orphaned. A re-crop rewrites the size unseen; the record shows it changed but the image
  still counts as optimized until the next job (G2). Restore skips that size and restores the rest byte-identical; a
  manual job then keeps the new crop as its copy.
- **Phoenix Media Rename 3.13.6** (G3, G4), `do_rename()`: the main file (or `original_image`) keeps its record and
  true original copy under the new name. Phoenix deletes the sizes and has core rebuild them, and for a `-scaled`
  image it hands core the original, so `-scaled` is rebuilt too: those are new files and their old copies are dropped.
  After the runner, Restore restores every current name and adds or removes none.
- **Real Media Library Lite 4.23.7** (G7): a shortcut is an attachment with no meta rows of its own (RML's meta filter
  returns the source's file); `SharedFiles` names the source as owner. Bulk skips the shortcut as `shared` and leaves
  the source's files alone. Deleting the source deletes the shortcut (RML) and the copies.
- **Regenerate Thumbnails 3.1.6** (G1, G2, G3): with "skip existing" on, core still rebuilds `-scaled` from the
  original on every run; our upload job (queued by its metadata pass) drops its record and copy and re-optimizes it.
  With skip off every size is rebuilt and handled the same way. An unregistered size deleted by "delete old sizes"
  keeps our record and copy until the next Restore or job, which drops them; Restore doesn't recreate the file.
- **Polylang 3.9.2** (G7): the FR media translation shares the EN file. Bulk skips FR as `shared`; re-optimizing EN
  keeps the shared copies; Restore on FR answers that there are no copies; deleting EN leaves the files (Polylang) and
  FR inherits the records and copies, after which Restore on FR works. Polylang redirects the first admin page after
  activation to its wizard, where our runner doesn't load; harmless.

New findings:

- **N1. LiteSpeed "Auto rescale original images" and our metadata save (likely conflict confirmed, worse than
  read).** `Disk::update_filesizes()` saves the metadata with `wp_update_attachment_metadata()` after each job, which
  runs LiteSpeed's `rescale_ori` (priority 9, every context). For a `-scaled` image uploaded in an earlier month it
  builds paths in the current month: the metadata `file` moves to the wrong month and `original_image` is dropped.
  When the current month holds files of the same names (another attachment), it moves that attachment's `-scaled` over
  its original and points `_wp_attached_file` at it: two attachments damaged (reproduced: an October `big-a` image
  took over a November `big-a` image's files). In the current month it does what the option promises (the original
  is replaced by `-scaled`), and our copy of the replaced original is dropped as for any rewritten file. Core's own
  image editing and other plugins' metadata saves trigger the same code; ours makes it happen on every optimization.
  Decided (2026-11-13) and done in PR #27: `RescaleGuard::during()` removes LiteSpeed's `rescale_ori` callback
  (matched by class and method, at whatever priority it is hooked) only around the plugin's two metadata saves,
  `Disk::update_filesizes()` (after a job or restore) and `Regenerator::fill_missing()` (missing sizes in a bulk
  run), and puts it back at the same priority in a `finally`, so also when the save throws. Every other metadata
  save on the site still runs it. Tests (`RescaleGuardTest`, with a stand-in `LiteSpeed\Media`) check that both
  saves skip it, that other filters on the hook still run, that a later unrelated save runs it with both arguments,
  and that it is back after an exception. The older-month and same-name damage happens entirely inside that
  callback, so not calling it covers both; the older-month case was also rerun on mc-test with LiteSpeed 7.9.3 and
  the option on (optimize and restore of a September `-scaled` image keep its path and `original_image`, files
  byte-identical). Site Health warns (`open_optimizer_rescale`) while the callback is hooked, since edits and
  other plugins still trigger it, and readme.txt has a known compatibility issues section.
- **N2. Copies of rebuilt sizes are of derived bytes.** SIS, Regenerate Thumbnails and Phoenix rebuild sizes (and
  `-scaled`) from the attached or original file, which is already optimized. We handle them correctly as new files,
  but their copies are re-encodes of the optimized file, so Restore after such a rebuild brings back the true main
  file and `original_image` while sizes and `-scaled` stay re-encodes. A quality loss in derived files, not loss of
  the original. Decided (2026-11-13): document it in the known compatibility issues section.

WP Offload Media Lite 3.4.4 against a real bucket (2026-11-14; mc-test, copy to bucket on, delivery off, object
versioning on):

- With removal off, our job's metadata save re-uploads the optimized files to the same keys and Restore re-uploads
  the originals; no original copies reach the bucket. Step 1 overstated the skip on a missing size: Offload only
  waits when the missing sizes are among those being generated in that request, so our saves always upload.
  Generating a missing size in a bulk run offloads it, then its optimized bytes.
- **N3. "Remove local media" deletes a new upload's files before its job exists**: every item skipped `missing`,
  the bucket keeps the originals. No damage, no optimization.
- **N4. Objects keep their keys and `Cache-Control: max-age=31536000`** when optimized or restored, so browsers and
  a CDN in front of the bucket keep old bytes up to a year; Lite has no invalidation.
- **N5. Each replaced file re-uploads every file of the image**: `Replacer` saves file sizes once per file and each
  save makes Offload upload all of them (up to 64 uploads for an 8-file job).

  Decided (2026-11-14): N3 and N5 fixed together (`Media\Offload`): Offload skips metadata saves while the image has
  an unfinished job; removal is held then, and for a supported image automatic optimization is about to queue
  (never queued); the finished or cancelled job saves the metadata once. N4 documented. Checked on the bucket with
  removal on: the upload keeps its 8 local files, the job uploads the optimized bytes in one pass, then Offload
  removes them; Restore writes the originals, uploads them and they are removed again; a new job on the removed
  files answers `nothing_to_do` and every copy stays.
  Review follow-up: deleting an image ends its job inside the deletion, and the end-of-job save uploaded it just
  before Offload removed its objects; the save is now skipped for images being deleted, including those deleted
  from Media Cleaner's trash (`before_delete_post`).

Apache 2.4.43 (2026-11-14; a fresh Local site, PHP 8.5.12, WordPress 7.1.4, plugin from the `bin/package` zip):

- The originals guard holds: the folder, a copy and each guard file answer 403 (`mod_authz_core`); with the
  `.htaccess` removed the same copy answers 200. `exposure()` reports `protected`.
- `.wasm` is served with no `Content-Type` (Local's `mime.types` has no wasm entry), so the codecs compile from
  bytes. The media, upload, bulk and setup e2e suites pass there, apart from the block editor test pinned to
  `https://oio.local`.
- **N6. Super Page Cache's image header reaches browsers.** With its cache on (no Cloudflare needed), it writes
  `Cache-Control: public, ..., immutable, max-age=31536000` for images to the root `.htaccess`, and to an
  `nginx.conf` for nginx sites to include. It needs `mod_headers`, which Local's Apache doesn't load; with it
  loaded, images carry the header. Our purge clears Cloudflare and Super Page Cache's caches but not browsers, so
  a visitor who has an image keeps the old bytes up to a year after it is optimized or restored. Our own views
  are unaffected: sources are read through REST (`no-store`) and the compare modal shows blobs.

  Decided (2026-11-16): document it. We never change URLs, so nothing on the server reaches a browser's copy.

WordPress 6.6 and multisite (2026-11-16; `bin/compat` sites, plugin at main 899013d):

- Baseline e2e passes on both (one 6.6 failure, an administrator taking over an author's job, passed three of three
  on rerun: timing).
- 6.6: Enable Media Replace, Regenerate Thumbnails, Phoenix Media Rename, LiteSpeed's rescale guard and Site Health
  test, Real Media Library shortcuts and Media Cleaner's trash behave as on the current WordPress (Restore
  byte-identical, no unlisted copies). LiteSpeed damages an older-month upload at upload time (N1); the original it
  moves is then skipped as `missing` and the job ends partial. Polylang needs WordPress 6.8, so it wasn't run there.
- Multisite, on the second site: the originals folder is per site and protected; Enable Media Replace, Restore,
  LiteSpeed (network-activated, guard and Site Health test on the subsite), Polylang shared media (FR inherits
  the copies when EN is deleted), Real Media Library and Media Cleaner's trash as on a single site. A new site gets
  the plugin's tables; deleting it drops them and removes its originals folder.
- **N7. Setting `OPEN_OPTIMIZER_ORIGINALS_DIR` after images were optimized loses every copy**: the records resolve
  to the new folder, so each copy is missing until the old folder's contents are moved there (on multisite into
  `<dir>/site-<ID>`), which brings them back. The setup screen says to move them first but not where on multisite;
  Site Health's exposed-folder text says to "move the original copies outside the web root by defining" the
  constant, which moves nothing.

  Decided (2026-11-16): fix the wording. Both say to move the copies, naming the current folder and, on multisite,
  the site's subfolder.
  Review follow-up (PR #31): when the `open_optimizer_originals_dir` filter sets the folder, the text says to change
  the filter (the constant has no effect then), and the setup screen shows it whenever the folder is exposed. While
  the default folder still holds copies after the folder changed, Site Health and the setup screen name it and say
  to move its contents (`OriginalStore::leftover_dir()`).

LiteSpeed Cache 7.9.3 with QUIC.cloud (2026-11-17; mc-test through the tunnel, plugin at main 871cab7):

- Linking needs a Server IP when the domain is behind a proxy; the Cloudflare edge address works for a tunnel, and
  QUIC.cloud's CDN step can be aborted without changing DNS. Image optimization with originals on, AVIF output,
  backups kept; QUIC.cloud notified within a minute.
- LiteSpeed first, then us: our job skips its files as `not-smaller` (no copies kept) and optimizes only the sizes
  it hasn't done; its `.bk.jpg` backups are the true originals and its `.avif` siblings still match. No conflict.
- **N8. LiteSpeed's pull overwrites files we optimized.** Us first, then a request and pull: our output is
  recompressed, its `.bk.jpg` is our optimized file, and our Restore skips the file (not the bytes we wrote), so the
  true original is only in our copy and neither plugin puts it back. A request made before our job and pulled
  after it overwrites our files unchecked (`img-optm-pull.trait.php:309-370`), two of five with larger files. The
  pull runs no filter beforehand, only `litespeed_img_pull_*` actions after writing.

  Decided (2026-11-17): document it (readme, Known compatibility issues: use one image optimizer). No code change.

Modern Image Formats 2.7.1 on an AVIF-capable server (2026-11-17; mc-test, WordPress 7.1.4, Imagick encodes AVIF,
plugin at main 34f77ea):

- **N9. With AVIF output we optimize only the kept JPEG.** By default the attached file and every size are AVIF and
  the JPEG becomes `original_image`, while `post_mime_type` stays `image/jpeg`. Our upload job optimizes that JPEG
  (162 KB to 62 KB, copy kept) and skips the six AVIF files as `unsupported-format`; the media UI and bulk count
  the image as supported. With WebP output and no fallback, all seven files are optimized (WebP sizes 7-14%
  smaller). With the JPEG fallback and `<picture>`, our eight JPEGs are optimized but browsers get MIF's
  `-jpg.webp` siblings, made from the unoptimized JPEGs and still 30-45% smaller than ours. In every mode our
  re-save keeps `file`, `sources` and `original_image`; `sources[*].filesize` goes stale, which MIF reads only when
  creating files (`helper.php:321-341`). Restore and deletion work in every mode. Nothing is damaged.

  Decided (2026-11-17): document it (readme, Known compatibility issues: "Modern Image Formats"). No Site Health
  note (Q3: warnings are for settings that damage images) and no optimizing of MIF's siblings.

### Summary

All 15 plugins were read (step 1) and every likely conflict was reproduced (step 2), on the current WordPress, 6.6,
multisite, Apache, a real S3 bucket, Cloudflare and QUIC.cloud.

- Fixed: G1-G7 (#19, #21-#25), N1 (#27), N3 and N5 (#29), the Super Page Cache purge listener (#28), N7 (#31).
- Documented in readme.txt's Known compatibility issues: N2, N4, N6, N8, N9.
- Not taken up: paid-only features (Q2), optimizing other plugins' derived files (N9).
