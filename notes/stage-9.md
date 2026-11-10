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

(Filled in as the stage runs.)
