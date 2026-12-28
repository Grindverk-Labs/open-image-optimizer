# Hooks

Filters and actions provided by Open Image Optimizer. All names start with `open_optimizer_`.

## Filters

| Filter | Arguments | Purpose |
|---|---|---|
| `open_optimizer_settings` | `array $settings` | Settings after merging over defaults. |
| `open_optimizer_capability_map` | `array $map` | Plugin capability → native capability (`manage`, `optimize`, `view_all_logs`). |
| `open_optimizer_supported_mime_types` | `string[] $types` | MIME types to optimize. Only `image/jpeg`, `image/png` and `image/webp` are honored. |
| `open_optimizer_originals_dir` | `string $dir` | Absolute folder for the originals, no trailing slash. Prefer a path outside the web root on nginx. The `OPEN_OPTIMIZER_ORIGINALS_DIR` constant does the same (one subfolder per site on multisite, `site-<ID>`). Changing the folder doesn't move existing originals: move them first, or they are no longer found. On multisite, return a different folder for each site: when a site is deleted, its originals are deleted from its folder, but a folder another site uses too is left alone. Site Health and the setup screen name the default folder while originals are left in it. |
| `open_optimizer_enqueue_upload` | `bool $enqueue, int $attachment_id` | Return `false` to keep a new upload out of the automatic queue. Only asked when automatic optimization is on and setup is confirmed. |
| `open_optimizer_lease_seconds` | `int $seconds` | How long a runner's lease on a file lasts without a heartbeat (runners renew every 30 seconds). Default 120, at least 45. An abandoned file is claimable again after this long. |
| `open_optimizer_lock_timeout` | `int $seconds` | How long a request waits for another one working on the same attachment (starting a job, recording a result, cancelling, restoring, deleting originals). Default 10; the waiting request gets a 409 when it runs out. |
| `open_optimizer_bulk_attachment_ids` | `int[] $ids, array $options` | The images a bulk run over the whole library includes (supported attachments outside the originals folder, oldest first), taken once when the run starts. `$options` has `regenerate` and `pngLossy`. |
| `open_optimizer_bulk_advance_seconds` | `int $seconds` | How long one request may spend turning a bulk run's next images into jobs (generating missing sizes first when asked). Default 8, at least 1; at most 25 images per request either way. |
| `open_optimizer_logs_per_page` | `int $per_page` | Records per page on the Optimization Log, after the user's Screen Options choice (default 50). Kept between 1 and 100. Named after the user option, as WordPress list tables do. |
| `open_optimizer_versions_blocked` | `bool $blocked` | Whether the plugin makes and serves no WebP versions because another plugin makes modern formats. `true` while Performance Lab's Modern Image Formats is active (it defines `WEBP_UPLOADS_VERSION`); the settings then say so. Return `true` for another converter, or `false` to make WebP versions anyway. |
| `open_optimizer_deliver_versions` | `bool $deliver, int $attachment_id, string $html, string $context` | Return `false` to send an image without its WebP versions (URLs unchanged). Asked per `<img>` on the front end; `$context` is `the_content`, `wp_get_attachment_image`, `template`, `metaslider`, `elementor`, and so on. |
| `open_optimizer_should_replace` | `bool $replace, int $attachment_id, array $file, array $result` | Return `false` to keep the current file. `$result` holds `source_bytes` and `optimized_bytes`. The item is logged as skipped (`vetoed`). |
| `open_optimizer_is_offloaded` | `bool $offloaded, int $attachment_id` | Whether an image's files are served from somewhere else, such as a bucket. WebP versions stay on the site's disk, so such an image gets none and none are sent. `true` for images WP Offload Media handles; return `true` for another offload plugin's. |
| `open_optimizer_rescale_filters` | `array[] $filters` | Class and method (`array( 'LiteSpeed\Media', 'rescale_ori' )`) of other plugins' `wp_update_attachment_metadata` callbacks to leave out while this plugin saves metadata. See "Other plugins' rescale filters". |

## Actions

| Action | Arguments | When |
|---|---|---|
| `open_optimizer_job_created` | `int $job_id` | A job was created (manual, preview, automatic upload, or one image of a bulk run). |
| `open_optimizer_bulk_started` | `int $run_id, array $options, int $total` | A bulk run started. `$options` has `regenerate` and `pngLossy`. |
| `open_optimizer_bulk_finished` | `int $run_id, string $status, array $counts` | A bulk run finished (`done`) or was cancelled. `$counts` has images by status (`waiting`, `preparing`, `queued`, `done`, `skipped`, `failed`, `cancelled`), with the outcome of the image's log record: `done` when a file was optimized, `failed` when none was and one failed, `skipped` otherwise (already optimized, nothing smaller, busy, unsupported, shared or deleted) plus `files_done`, `files_skipped`, `files_failed`, `bytes_saved` (on the files optimized), `source_bytes` (their size before), `versions_made` (WebP versions written) and `versions_saved` (bytes the WebP versions save against the files they stand in for). |
| `open_optimizer_job_paused` | `int $job_id` | A job was paused. Files already being optimized still finish. |
| `open_optimizer_job_resumed` | `int $job_id` | A paused job was resumed. |
| `open_optimizer_job_taken_over` | `int $job_id, int $from_user, int $to_user` | A manager took over another user's job (`$from_user` is 0 for an unowned job). |
| `open_optimizer_file_replaced` | `int $attachment_id, array $file, array $result` | One file was replaced in place. |
| `open_optimizer_item_optimized` | `int $attachment_id, string $file_key, array $result` | An item finished and its file was replaced. |
| `open_optimizer_item_skipped` | same | An item finished without a replacement (e.g. `not-smaller`, `stale`). Items of a deleted image are skipped as `deleted` without this action. |
| `open_optimizer_item_failed` | same | An item failed after its retry. |
| `open_optimizer_job_completed` | `int $job_id, string $status` | A job finished (`done`) or was cancelled. |
| `open_optimizer_restored` | `int $attachment_id, array $result` | Originals were restored. `$result` has `restored`, `failed` and `skipped` file keys. |
| `open_optimizer_purge_cache` | `int $attachment_id, string[] $urls` | After an attachment's files changed at the same URLs (optimize or restore), or its WebP versions (`.webp` beside each file) were written or withdrawn, even when deletion failed. Purge page caches and CDNs here; when WebP versions are withdrawn, also purge the pages that show the attachment, since their images name them. The plugin itself passes the URLs to Super Page Cache (`swcfpc_purge_cache`, never with an empty list, which would purge the whole site); remove `OpenOptimizer\Integrations\SuperPageCache::purge` from this action to stop it. |
| `open_optimizer_logs_pruned` | `int $deleted` | Log records were removed, by the daily retention run or by "Delete all log records". |

File keys are paths relative to the uploads base directory, e.g. `2026/11/photo-300x200.jpg`.

## Integrations with other plugins

Everything the plugin knows about another plugin is in one class in `includes/Integrations/`: its hooks, class names
and constants. The rest of the code never names another plugin in a condition or call. It asks through its own
filters and actions above, and the integrations answer, so another plugin or a site can answer the same way.

To support another plugin, add a class that implements `Integration`, and list it in `Registry`:

- `AT_BOOT`, on `plugins_loaded`: the usual place.
- `AT_LOAD`, when the plugin file loads: only when the hooks must be there before that, or during uninstall, which
  loads the file without booting the plugin. These can't rely on jobs or tables.

The rules for the class itself are in `Integration`'s comment. Each integration has a PHPUnit test, with a
stand-in for the other plugin's classes where it needs them (`tests/php/stubs/`).

## Regenerated files

When WordPress writes a size file over one the plugin optimized (a bulk run generating missing sizes, WP-CLI
`media regenerate`, another plugin), that file's original is deleted and its optimization record dropped, since
neither matches the new file. The next optimization starts from the new file.

The same goes for files written before WordPress names the attachment (`-scaled`, or a main file replaced under the
same name). They are found on `wp_generate_attachment_metadata` with context `create`, at priority 999: a file that
no longer matches its record and was written after it counts as rewritten. A plugin that rewrites files itself should
apply that filter afterwards, with the attachment ID. Otherwise the next optimization stops for that image, since a
changed file alone doesn't say whether its original is still needed.

Sizes rebuilt from an image that is already optimized are made from optimized bytes, and so are the originals kept
of them: Restore brings back the original attached file and `original_image`, but not those sizes' originals.
Restoring before rebuilding sizes avoids this.

## MetaSlider

MetaSlider crops slides into its own size files, which are optimized with the image. The plugin uses two of its hooks:

- `metaslider_after_resize_image` (an action MetaSlider doesn't document): a slide cropped again, at another crop
  position, is written over the same file, so that file's original and record are dropped as for a regenerated file.
  The new crop is optimized the next time the image is.
- `metaslider_image_{flex|nivo|coin|responsive}_slider_markup`: image slides are sent as WebP, cropped or not, also
  with MetaSlider's lazy loading on.

`tests/e2e/metaslider.spec.mjs` runs against the real plugin, on a `bin/compat` site where it is installed and active;
elsewhere it is skipped. Run it alone: MetaSlider draws its own rows on the Add New screen, where other tests upload.

## Elementor

Most Elementor widgets show images WordPress builds, so they are sent as WebP without help. Two things need it:

- Elementor saves the HTML of its widgets (post meta `_elementor_element_cache`, for a day by default), with the URLs
  of WebP versions in it. The plugin deletes that meta on every page when WebP versions are written or deleted
  (`open_optimizer_purge_cache`) and when the setting is turned on or off. Elementor builds it again on the next visit.
  It has no hook for this, and its own `clear_cache()` also deletes the pages' CSS files, which pages in a page cache
  still load.
- `elementor/widget/render_content`: the Image Carousel (also with lazy loading) and the v4 Image element build their
  own `<img>` tags, which are sent as WebP here. The context passed to `open_optimizer_deliver_versions` is `elementor`.

Images with a custom size are files Elementor makes itself in `uploads/elementor/thumbs`. They aren't part of the
attachment, so they are not optimized and get no WebP version.

Known limit: a feed uses the same saved HTML. If a post's page was visited first, the feed has its WebP addresses too,
although WebP versions are otherwise not sent in feeds.

`tests/e2e/elementor.spec.mjs` runs against the real plugin, on a `bin/compat` site where it is installed and active;
elsewhere it is skipped.

## Other plugins' rescale filters

LiteSpeed Cache's "Auto Rescale Original Images" filters `wp_update_attachment_metadata` and moves an image's
`-scaled` file over its original on every metadata save (before LiteSpeed Cache 7.9.4 it also looked for both files in
the current month's folder, not the image's own). The plugin removes that filter while it saves metadata itself (file
sizes after a job or restore, missing sizes in a bulk run) and puts it back at the same priority afterwards. Site Health
has a warning (`open_optimizer_rescale`) while the filter is hooked.

## WP Offload Media

WP Offload Media uploads an image's files whenever its metadata is saved, and with "Remove local media" on deletes
the local files right after. The plugin uses two of its filters:

- `as3cf_pre_update_attachment_metadata`: while an image has an unfinished job, Offload Media skips its metadata
  saves (the plugin saves file sizes once per replaced file, which would re-upload every file each time). When the
  job finishes or is cancelled, the plugin saves the metadata once, so Offload Media uploads the result. A job
  that finishes because its image is being deleted skips that save.
- `as3cf_remove_local_files`: the local files are kept while the image has an unfinished job, or when automatic
  optimization is on and the image is supported but has never been queued (Offload Media removes files during the
  upload, before the plugin queues its job). If no job follows (`open_optimizer_enqueue_upload` returned false),
  the files stay local.

Restore writes the originals locally and saves once, so Offload Media uploads them and removes them again. An image
whose local files were removed before it was optimized can't be optimized: the browser reads the files from the
site.

## Renamed and deleted files

Restore only writes the attachment's current files (its attached file, sizes and `original_image` in the metadata).
When another plugin renamed or deleted a file the plugin optimized, its original is never written back under the old
name. Before a job starts or a restore runs, records and originals kept under names the attachment no longer uses are
settled when the file at that name is gone: if one of the attachment's current files holds the same bytes and has
no record of its own, the file was renamed, and its record and original move to the new name (it isn't optimized a
second time, and Restore still brings back the original; if something already holds the original's new place, the
original is dropped and the file stays optimized without one). Otherwise they are dropped. When the file at the old name
still exists, they stay (it may be the file's only original) until the attachment is deleted.

## Deleted attachments

Deleting an attachment deletes its originals (or hands them to another attachment with the same file), and
settles its queued files and waiting bulk images as skipped (`deleted`). This runs on `delete_attachment`, and on
`before_delete_post` for a post with an attached file that is no longer of type `attachment`: some plugins move
images to their own trash by changing the post type (Media Cleaner's `wmpc-trash`), and WordPress then deletes them
as posts, without `delete_attachment`. While such an image is only in a trash, everything is kept, so restoring it
from there needs nothing from this plugin.

## Uploads scanners

Plugins that walk the uploads folder see the originals as files no image uses. While the originals folder is
inside uploads, the plugin keeps it out of their scans with their own filters: Media Cleaner's `wpmc_excluded_dirs`
(which skips a name at any depth, so a folder outside uploads isn't added) and Media Sync's
`media_sync_filter_is_scan_object_ignored`. They are added when the plugin file loads, since Media Cleaner reads its
list in a `plugins_loaded` callback that can run first.
An image whose file is inside the originals folder (imported before the folder was left out, or by another
scanner) is never optimized: doing so would replace the original it was made from. Bulk runs over the whole
library leave it out, and missing sizes are never generated for it.

## Server image editor

The plugin never encodes images on the server. WordPress's image editor (ImageMagick through Imagick, or GD) still
makes each image's sizes on upload, and Bulk Optimize's "generate missing sizes" calls core's
`wp_update_image_subsizes()`, which uses it too. Core's `wp_image_editors` filter picks the editor: by default
`WP_Image_Editor_Imagick` when Imagick is loaded, otherwise `WP_Image_Editor_GD`.

| | ImageMagick (Imagick) | GD |
|---|---|---|
| Memory | Its own resource limits (Site Health › Info › Media Handling), not PHP's `memory_limit` | Counts against PHP's `memory_limit`; a 45-megapixel photo peaked at about 270 MB in our test |
| Color profiles | Kept in the sizes (core strips other metadata) | Dropped, so wide-gamut photos can look duller |
| Failures | Some host builds crash the PHP process on large images, with no PHP error logged | Fails with a PHP memory error when the image doesn't fit |

When uploads of large photos fail with "The server cannot process the image." and the error log shows no PHP error,
compare with GD. Seen on a LiteSpeed server with ImageMagick 7.1.2-35 Q16-HDRI: a 5464 × 8192 JPEG crashed the web
request (503) after a few seconds, while the same call worked from WP-CLI and with GD. To use GD, add a must-use
plugin, for example `wp-content/mu-plugins/use-gd.php`:

```php
<?php
add_filter( 'wp_image_editors', fn() => array( 'WP_Image_Editor_GD' ) );
```

The optimized files depend on the sizes the editor made, but the plugin's codecs and settings are the same with
either editor.

## Logs and retention

Each finished job writes one log record per image, with its files. Upload and bulk jobs also record files that
can't be optimized (animated, over a size or pixel limit, unsupported format) as skipped, unless they were
optimized before, so such an upload is logged too. A bulk image deleted while it waited is logged as skipped
(`deleted`) with its run.

The WP-Cron event `open_optimizer_prune_logs` runs daily on each site: it deletes records older than
`log_retention.max_days` (0 for no age limit), then all but the newest `log_retention.max_records`. It is scheduled on activation and
by any admin page that finds it missing, and removed on deactivation and uninstall.

## Metadata keep-lists and capabilities in code

Metadata is no longer a stored setting and is changed only through `open_optimizer_settings`. Capabilities are still settings (Settings › Image Optimizer), so the screen and the REST endpoint (`GET`/`POST open-optimizer/v1/settings`) read and write the saved values; the filter applies on top of them.

```php
add_filter( 'open_optimizer_settings', function ( array $settings ): array {
	// Mode: 'keep-list' (default), 'all', or 'strip'.
	$settings['metadata']['mode'] = 'keep-list';
	// Keep ICC color profiles (default true; non-sRGB profiles are always kept).
	$settings['metadata']['keep_icc'] = true;
	// Embedded keys kept in 'keep-list' mode.
	$settings['metadata']['embedded'][] = 'xmp:photoshop:Headline';
	// Top-level keys of the attachment metadata the plugin puts back if they
	// are lost or changed while it updates an image (in every mode).
	$settings['metadata']['attachment_meta'][] = 'my_focal_point';
	return $settings;
} );
```

Changing `mode`, `keep_icc` or `embedded` changes the settings hash, so the next bulk run optimizes the library again from its originals.

`open_optimizer_capability_map` overrides the mapping after the settings. Saving refuses a change of
the manage capability to one the saving user doesn't have.

## Diagnostics

Tools › Site Health › Info has an "Image Optimizer" section (`debug_information`, key `open-optimizer`): settings
after the filter, where the originals folder comes from (default, constant or filter), the space the originals use,
their last privacy check (stored in `open_optimizer_originals_exposure` whenever the check runs), files in the
folder that no image's records list, unfinished jobs, the bulk run, log outcomes of the last 30 days, and the
current user's browser. The folder's path is marked private, so "Copy site info to clipboard" leaves it out.

Files no image's records list are counted, never deleted. They are usually the originals of an image deleted with raw
SQL, which no hook sees (a database cleanup removing trashed attachments, for example), but a missing record doesn't
prove an original is unwanted: a database restored from a backup lists it again.

The runner sends its capability check once per browser session to `POST open-optimizer/v1/diagnostics/browser`
(`supported`, `missing`, `cores`; the user agent comes from the request). The last report per user and site is
kept in the user option `open_optimizer_browser`, and removed on uninstall with the settings.
