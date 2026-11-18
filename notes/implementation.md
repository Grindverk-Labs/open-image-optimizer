# Open Image Optimizer: Implementation Plan

## Context
We're building a new WordPress.org plugin from scratch (`open-optimizer`), as specified in
`notes/project-definition.md`. It losslessly or lossily recompresses JPEG, PNG and WebP Media Library files **in the
admin's browser**, using bundled WASM codecs in Web Workers. It needs no server image libraries, accounts or outbound requests.
The plugin directory currently contains only `notes/`. The dev site is Local (WP 7.1.4). PHP 8.2 and wp-cli come from
`site/app/.envrc`, because the system PHP is broken. Node must be upgraded globally to 20 or newer (the user will do this).

Decisions made with the user:
- **Queue runner on all admin pages.** A small status widget runs on every wp-admin screen for users who can optimize. One tab
  per browser runs the queue (Web Locks API). The other tabs mirror its status through BroadcastChannel.
- **Node:** the user upgrades globally. `package.json` has `"engines": {"node": "^22.22.2 || >=24.15.0"}` (the floor set by @wordpress/scripts 37 and vitest 5).
- **Lossy PNG uses libimagequant (GPL-3.0-or-later).** The header stays GPL-2.0-or-later, and readme.txt notes that distributions are GPLv3.
- **Backups use layered protection.** Backups go in `uploads/open-optimizer-backups-<random>/` with .htaccess, web.config and index.php guards.
  A Site Health test checks that backups aren't reachable over HTTP. Admins can relocate them with the `OPEN_OPTIMIZER_BACKUP_DIR` constant or a filter.
- **"Layout" metadata covers both groups:** render-affecting EXIF (Orientation, X/YResolution, ResolutionUnit,
  ColorSpace) and focal-point or crop data (XMP regions, plugin attachment-meta keys). Defaults ship for both.

## Stack
- PHP 8.0+, namespaced `OpenOptimizer\`, Composer autoload (classmap built into `vendor/` for release).
  Dev: PHPUnit + `wp-phpunit`, WPCS, PHPStan (szepeviktor/phpstan-wordpress).
- JS: `@wordpress/scripts` (webpack), React with `@wordpress/components`, `@wordpress/i18n`, `@wordpress/api-fetch`.
  Codecs: `@jsquash/jpeg` (MozJPEG), `@jsquash/webp`, `@jsquash/png` (decode), `@jsquash/oxipng` (lossless),
  libimagequant WASM (lossy PNG). The `.wasm` files are copied to `build/codecs/` and loaded only from the plugin URL.
- Tests: Vitest (JS unit), PHPUnit integration against a separate Local MySQL DB (`local_tests`), Playwright e2e
  against the Local site.
- Browser APIs limited to Baseline Widely Available: module Workers, WASM + SIMD, Web Locks, BroadcastChannel,
  `navigator.hardwareConcurrency`, `fetch`/`FormData`. No OffscreenCanvas, no `deviceMemory`.

## Layout
```
open-optimizer.php        header, constants, autoload, Plugin::boot()
uninstall.php             honors the "remove data on uninstall" choices
readme.txt  composer.json  package.json  phpcs.xml  phpstan.neon
includes/
  Plugin.php                     wires services and hooks
  Install/Installer.php          dbDelta tables, schema version, multisite (per-site on activate + wp_initialize_site, drop on wp_uninitialize_site)
  Settings/Settings.php          single option `open_optimizer_settings`, defaults, sanitize, `open_optimizer_settings` filter
  Capabilities.php               meta caps (oo_manage, oo_optimize, oo_view_all_logs) mapped through map_meta_cap; mapping filter + setting
  Media/Support.php              mime check, animated detection (PNG acTL, WebP ANIM), limits (25 MB / 24 MP)
  Media/FileSet.php              resolves original_image, the -scaled file, and every size in metadata → absolute paths + fingerprints
  Queue/Repository.php           tables {prefix}oo_jobs, {prefix}oo_job_items
  Queue/QueueService.php         enqueue, claim (leases), heartbeat, complete, retry-once, pause/resume/cancel, takeover
  Queue/UploadHook.php           wp_generate_attachment_metadata (late priority, both 'create' and 'update' contexts) → enqueue a
                                 priority-1 job when auto mode is on and setup is complete. Handles WP 7.1's browser pipeline
                                 (empty sizes at create, sub-sizes arrive via /sideload, then /finalize); see notes/upload-baseline.md
  Regenerate/Regenerator.php     wp_get_missing_image_subsizes + wp_update_image_subsizes; image_make_intermediate_size
                                 captures new files; logs failed sizes and continues
  Backup/BackupStore.php         byte-copy before first replace, restore all, purge item/all, usage total, delete_attachment cleanup
  Replace/Replacer.php           validates upload (mime, getimagesize dims == source, not animated, smaller than source, fingerprint
                                 unchanged), writes atomically (temp file + rename), updates filesize in metadata, fires the cache hook
  Log/Logger.php, Log/Retention  table {prefix}oo_log (one row per media item, per-file JSON details); daily cron prune by count AND age
  Rest/*Controller.php           namespace open-optimizer/v1: settings, setup, jobs, items(claim/source/result), media(preview/restore/purge, file for comparing), logs
  Admin/Menu.php                 Media › Optimizer (Queue / Bulk / Logs), Settings › Open Optimizer, setup screen redirect on activation
  Admin/MediaIntegration.php     list-table column + row action, attachment-details panel (grid modal), hidden for unsupported mime
  Admin/Notices.php              setup-required notice, cache-purge notice after replacement
  Admin/SiteHealth.php           backup-dir exposure test
src/
  worker/optimize.worker.js      decode → encode → metadata splice → return Blob + stats; one codec instance per worker
  metadata/{jpeg,png,webp}.js    read/strip/reinsert EXIF, XMP, IPTC, ICC by whitelist (JPEG APPn, PNG iCCP/eXIf/iTXt, WebP VP8X chunks)
  runner/                        QueueRunner (Web Locks leader, adaptive pool, lease heartbeat, retry-once, priority), api client
  admin/{setup,settings,bulk,logs,status-widget,compare-modal}/   React apps
tests/php  tests/js  tests/e2e  tests/fixtures (orientation 1–8, CMYK JPEG, ICC, animated PNG/WebP, 16-bit PNG, large)
languages/
docs/hooks.md
```

## Key designs

**Data model.** `oo_jobs` has id, type (upload|manual|bulk), priority (1/2/3), owner_user_id, status
(queued|running|paused|cancelled|done), options JSON (quality overrides, lossy PNG, regenerate flag), and timestamps.
`oo_job_items` has job_id, attachment_id, file_key ('original'|'full'|size name), relative path, source fingerprint (size + mtime + sha1),
status, attempts, lease_user, lease_token, lease_expires, and result JSON. Each item is one file, so per-file logging and retry are natural.

**Runner flow.** The leader tab calls `POST /items/claim` (n items, ordered by priority then id, restricted to jobs it owns, plus
jobs it has taken over) → `GET /items/{id}/source` (streams the backup if one exists, otherwise the current file, so re-optimization always
starts from the original) → worker → `POST /items/{id}/result` (multipart). A lease expiry of about 2 min with heartbeats lets
interrupted work become claimable by the owner again. On the Queue page, an admin can "Take over", which reassigns the owner.
Concurrency starts at 1 and climbs toward `hardwareConcurrency - 1` (capped at 4) while per-item throughput keeps
improving. It backs off on slowdowns or errors. The widget shows active workers, items/min, average encode time and bytes saved.

**Capability check.** The `GET /items/{id}/source` endpoint checks `current_user_can('edit_post', $attachment_id)` and
`oo_optimize` before streaming anything.

**Orientation.** The jsquash decoders don't apply EXIF rotation. We keep the raw pixel order and *always* carry the Orientation
tag forward, even in strip mode, so the visual orientation is preserved.

**Metadata modes.** There are three: default whitelist, preserve all, or strip nonessential. The worker extracts segments from the source,
filters them by the whitelist, and reinserts them after encoding. ICC is always kept unless the admin strips it. Fields that can't be
retained are returned in the result and logged. Attachment-meta whitelist keys are copied back if a regeneration
rewrites metadata.

**New uploads and the setup gate.** Nothing is enqueued automatically until the setup screen has been confirmed
(`setup_complete` flag). If the browser fails the capability probe (Worker/WASM/SIMD), the runner marks the claimed
items "skipped: unsupported browser" and logs them, and the upload itself is unaffected.

**Hooks (documented in docs/hooks.md).** Filters: `open_optimizer_settings`, `open_optimizer_supported_mime_types`,
`open_optimizer_embedded_metadata_whitelist`, `open_optimizer_attachment_meta_whitelist`, `open_optimizer_should_replace`,
`open_optimizer_backup_dir`, `open_optimizer_capability_map`.
Actions: `open_optimizer_job_created|paused|resumed|cancelled|completed`, `open_optimizer_item_optimized|skipped|failed`,
`open_optimizer_file_replaced`, `open_optimizer_purge_cache` (attachment id + URLs).

## Milestones (each ends runnable and tested)
1. **Scaffold.** Plugin header, autoload, build tooling, lint/test configs, installer + tables, settings + capabilities, setup screen.
2. **Codec worker.** Encode and decode for the 3 formats, metadata splicing, animated detection, limits. Vitest against fixtures.
3. **Single-item vertical slice.** Media row action and attachment panel → source/result endpoints → backup → atomic replace →
   restore/purge → before/after compare modal → cache hook and notice.
4. **Queue and runner.** Jobs/items, leases, priorities, retry-once, stale detection, pause/resume/cancel/takeover, status
   widget on all admin pages, auto-enqueue on upload.
5. **Bulk.** Selection or "all supported" jobs, optional regeneration of missing sizes, progress UI.
   Regeneration must keep backups honest: when WordPress rewrites a size at the same path (regeneration here,
   WP-CLI or another plugin), drop that file's optimization record and backup, since the backup no longer
   matches. Stage 3 only guards Restore against overwriting such files (code review, 2026-11-03).
6. **Logs.** Per-media summary with expandable per-file rows, own-vs-all visibility, retention cron.
7. **Release hardening.** Uninstall choices, multisite verification, i18n (`wp i18n make-pot`, JS translations), WCAG 2.2 AA
   pass (keyboard, focus, live regions for progress, contrast), readme.txt with codec source and license notes,
   Plugin Check plugin, no outbound requests (verified with `pre_http_request` logging during e2e).
8. **Beta testing and UX tuning.** A Site Health info section testers can copy into reports (the plugin sends
   nothing itself); rounds of 0.9.x zips with a task script, across Apache and nginx shared hosts, a CDN or page
   cache, a library of 5,000+ images, Safari and Firefox, a low-memory device, and editor and author roles;
   triage and fixes each round, and UX tuning of first-run setup, wording, and the queue, bulk and log screens.
9. **Plugin compatibility.** How the plugin behaves next to the plugins a typical site runs (other optimizers,
   format converters, offload and CDN, caches, regenerators, security, backup, multilingual): read each one's code at
   our contact points, reproduce likely conflicts on the test sites, then fix, document, detect or decline
   (`notes/stage-9.md`). Inserted 2026-11-10; the milestones after it moved down one.
10. **1.0 release.** WordPress.org banner, icon and screenshots; plugin submission (started during the last beta
   round, as review can take weeks); an SVN deploy script; support and FAQ pass; version 1.0.0.
11. **Server-side optimization (investigate, then build), after 1.0.** An optional fallback for items no browser
   will process (REST/WP-CLI/app uploads), e.g. Imagick/GD recompression or local `cwebp`/`jpegtran` binaries
   when present, behind a setting and limited to what the host provides. Beta feedback decides whether it is
   needed and for which hosts.

12. **After 1.0, from beta feedback.** Log export (CSV of the current filter). Settings as wp-config constants
   overriding the saved values. Excluding chosen image sizes from optimization, if users ask
   (`notes/testing-feedback/testing_01-tracker.md`).

## Verification
- `source ../../../../.envrc` (Local's PHP and wp-cli) → `composer test` (PHPUnit), `composer lint`, `composer phpstan`.
- `npm run build`, `npm run test` (Vitest: byte-level metadata round-trips, orientation, size-never-grows rule).
- `npx playwright test` against the Local site: upload a JPEG/PNG/WebP and see it auto-optimized; check the file URL and attachment ID are unchanged,
  `getimagesize` dimensions are unchanged, a backup exists and isn't reachable over HTTP; restore returns byte-identical files; bulk with regeneration;
  close the tab mid-bulk, reopen and resume; an animated WebP gets skipped and logged; an editor sees only their own logs.
- `wp plugin activate open-optimizer --network` on a multisite test install to check per-site tables and settings.
- Manual: run the Plugin Check plugin and an axe scan of every admin screen.
