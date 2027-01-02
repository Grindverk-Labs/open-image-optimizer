=== Open Image Optimizer ===
Contributors: lonkoenig
Tags: images, optimization, compression, webp, media library
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.9.14
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Optimize JPEG, PNG, and WebP images in your browser with bundled WebAssembly codecs. No accounts, services, or server image libraries.

== Description ==

Open Image Optimizer reduces the size of Media Library images without sending them anywhere. Compression runs in your browser, in Web Workers, using WebAssembly codecs bundled with the plugin. It works on hosts that lack server-side image tools.

* JPEG, PNG, and WebP, always kept in their original format: a JPEG stays a JPEG at the same URL.
* Optionally, WebP versions next to your JPEG and PNG files, sent to browsers that support them.
* Originals are kept by default, so optimized images can be restored.
* No accounts, licenses, telemetry, or outbound requests.

Optimization needs a wp-admin page open in a browser. New uploads are queued automatically and optimized in the uploader's browser on whatever admin page is open; a status item in the admin bar shows progress. Media › Optimization Queue lists every job, and lets you pause, resume, cancel or (for administrators) take over another user's work. Administrators can optimize an existing library from Media › Bulk Optimize, or by selecting images in the Media Library and choosing Optimize.

== Installation ==

1. Install and activate the plugin from Plugins › Add New, or upload the zip there.
2. Settings › Image Optimizer opens. Review the originals, quality and automatic-processing settings and confirm them. Nothing is optimized automatically, and no bulk optimization can start, until you do.
3. Keep a wp-admin page open while images are optimized. Existing images can be optimized from Media › Bulk Optimize.

On multisite, the plugin can be activated per site or for the network; each site has its own settings, queue, log and originals, and is set up from its own Settings › Image Optimizer.

== Frequently Asked Questions ==

= Do I have to stay on one page while images are optimized? =

No. The queue keeps running on any wp-admin page. Moving to another page restarts the file that was in progress; nothing is lost. For a large queue, leaving one admin tab open lets it finish faster.

= What happens to images uploaded from the mobile app or WP-CLI? =

They are queued for the user who uploaded them and optimized the next time that user opens wp-admin. Uploads with no user (for example from a script) are picked up by any administrator's browser. An administrator can take over any job from Media › Optimization Queue.

= Is there a WP-CLI command? =

No. Images are optimized in the browser, and WP-CLI runs on the server, where the plugin never optimizes anything. With automatic optimization on, images added with WP-CLI (for example `wp media import`) are queued like any upload and optimized the next time their user, or for uploads with no user any administrator, opens wp-admin. Media › Bulk Optimize covers the rest of the library.

= How do I optimize images uploaded before the plugin was installed? =

Use Media › Bulk Optimize (administrators only). It can also generate image sizes your theme or plugins register that older images don't have yet, then optimize those too. The run is optimized in your browser after new uploads and single images, keeps going on any admin page, and can be paused, resumed or cancelled. Files already optimized with the current settings are left alone; with WebP versions on, they still get the WebP versions they are missing. After you change a setting, a run optimizes again only the files that setting affects, from their originals.

= Does it convert images to WebP? =

Not the files themselves. Each file is optimized in its own format, so a JPEG stays a JPEG with the same name and URL, and links, posts and other plugins keep working.

With "Also create WebP versions" on (Settings › Image Optimizer, off by default), the plugin also makes a WebP version of each JPEG and PNG file, next to it (`photo-1024x768.jpg.webp`), and keeps it only if it is smaller than the file. Visitors' browsers get the WebP version: the image's URLs point straight at the WebP versions. In browsers without WebP (such as Safari before version 14, from 2020), a small script in the page loads the JPEG or PNG instead. WebP versions use the WebP quality setting; those of PNG files are lossless unless the run uses lossy PNG.

New uploads get their WebP versions when they are optimized. For images optimized before you turned them on, start a run from Media › Bulk Optimize: it makes only the missing WebP versions and leaves the files as they are. In an image's Optimization panel, Preview… shows the optimized file or its WebP version next to the original, and lets you try other qualities for that image before optimizing it. The Optimization panel and the log show each WebP version's size, or why a file has none.

= How do I turn WebP versions off? =

Uncheck "Also create WebP versions" in Settings › Image Optimizer. Browsers then get the JPEG and PNG files again, and no new WebP versions are made. They stay on disk until you choose "Delete WebP versions…" in Tools › Image Optimizer, which also tells you how much space they use. Your site works the same with or without them. Pages cached while WebP versions were on still name them, and without JavaScript a browser doesn't fall back to the JPEG when one is missing, so purge your page cache after deleting them.

If the optimizer removes the record but can't delete the WebP file, it stops offering that version and reports its path relative to uploads. Remove the leftover file manually after checking that it is yours. The optimizer won't retry deletion or overwrite it on the next run. A file that doesn't match the recorded version is left alone: it may belong to another tool. Cleanup problems during uninstall or WordPress background operations go to the PHP error log.

If WordPress can't remove the record itself, the WebP may still be served. The optimizer leaves the file in place. If this happens while preparing a changed image for optimization, that image is skipped. Check why WordPress couldn't update the record before trying again.

= Where are the WebP versions not used? =

WebP versions are sent with images in post content, featured images, galleries and other images WordPress builds for an attachment, and with MetaSlider's slides and Elementor's image widgets. They are not sent in the admin, feeds, embeds, REST API responses, WooCommerce order emails, emails built by WordPress's scheduled tasks or content loaded through `admin-ajax.php`, for CSS backgrounds (such as a fixed or repeated Cover block), for the enlarged image in WordPress's lightbox, for some gallery and slider plugins (see Known compatibility issues), for images WordPress doesn't know as attachments (for example a URL typed into a theme), for images offloaded to cloud storage, or while Performance Lab's Modern Image Formats is active. Developers can leave out any image with the `open_optimizer_deliver_versions` filter.

= Why does a file have no WebP version? =

The optimizer leaves an existing WebP file alone unless its contents match the version it recorded. It checks again immediately before putting a new file in place. Don't run another tool that writes to the same filenames at the same time: a file can still change between the last check and the rename.

The WebP version is kept only if it is smaller than the file. Ultra HDR photos (with an HDR gain map, from recent phones) get none, so they keep their HDR; so do files still stored rotated with a rotation tag, images over 16,383 pixels wide or high (the most WebP allows), and the full-size upload WordPress keeps beside a scaled image, which it never shows. WebP files need no WebP version. The Optimization panel and the log give the reason for each file.

= What happens to copyright, GPS and other metadata? =

Optimized files keep rights information (copyright, creator, credit, source and license fields), orientation, color profiles, HDR gain maps, focal point regions and the IPTC AI origin label (`DigitalSourceType`). GPS coordinates, camera and lens details, EXIF thumbnails and other extra metadata are removed. WebP files cannot store IPTC-only fields, so those are left out of WebP versions and noted in the log.

To edit, store or show image credits on your site, use a plugin made for that, such as Image Source Control. Developers who need another metadata policy can change it in code with the `open_optimizer_settings` filter.

= Where can I see what was optimized? =

Media › Optimization Log lists one record per image and run, with its outcome, the reason when it was skipped or failed, the bytes saved, the settings used and how long it took. Expand a record to see each file and the metadata kept or removed. Administrators see everyone's records; other users see their own. Records older than 90 days, and the oldest beyond 10,000, are deleted daily; both limits can be changed in Settings › Image Optimizer.

= Which browsers does it work in? =

Current versions of Chrome, Edge, Firefox and Safari. It needs Web Workers, WebAssembly and fetch, which these have supported for years. In a browser without them, uploads still work normally and the skipped optimization is logged.

Safari, and every browser on iPhone and iPad (they all use Safari's engine), currently optimizes images many times more slowly than Chrome, Edge or Firefox: in our tests a typical photo took several seconds instead of a fraction of a second. Single images and new uploads are fine there, but start bulk runs from Chrome, Edge or Firefox on a computer. The Bulk Optimize page says so when you open it in one of these browsers.

= Does it use ImageMagick (Imagick) or GD? =

Not for optimizing: that runs in your browser with the plugin's own codecs. WordPress itself uses the server's image editor to make each image's sizes when it is uploaded, and so does Bulk Optimize when it generates missing sizes. WordPress picks ImageMagick when the server has it, otherwise GD. Either works with this plugin, which then optimizes the files the editor made. ImageMagick keeps embedded color profiles in the sizes; GD drops them, so photos in wide-gamut color (from recent phones, for example) can look slightly duller.

= Can it limit the size of uploaded images? =

WordPress already does: an upload wider or taller than 2,560 pixels gets a scaled image that WordPress uses everywhere, for JPEG and WebP images, and for PNG images from WordPress 6.8. Under Large images (Settings › Image Optimizer) you can choose another limit, from 1,000 to 10,000 pixels, or turn the scaling off. WordPress does the scaling, as always; the plugin never resizes images itself.

The limit doesn't help with uploads the server refuses as too large: those never reach WordPress.

= Large uploads fail with "The server cannot process the image." =

This is WordPress's message when the server fails while making an image's sizes, and it happens with the plugin turned off too. Usually the server ran out of memory or time for a very large photo. On some hosts ImageMagick itself crashes on large images: the upload fails after a few seconds even though memory and time limits are generous. Ask your host to look at the web server's error log for that moment. Meanwhile, switching WordPress to GD may help: save `<?php add_filter( 'wp_image_editors', fn() => array( 'WP_Image_Editor_GD' ) );` as a file in `wp-content/mu-plugins/` (for example `use-gd.php`), and delete it to switch back. Or upload photos of fewer than about 25 megapixels.

= Does it contact any server? =

No. The codecs are part of the plugin and run in your browser, which only talks to your own site. The one request the plugin makes from the server is Site Health's check that the originals can't be downloaded, which asks your own site for a test file.

= Do page caches and CDNs serve the optimized files? =

Optimized files keep their URLs, so a cache or CDN can keep serving old files until they expire. With Super Page Cache, changed files are purged automatically, from Cloudflare too when it is connected, and so are WebP versions when they are written or deleted. For other caches, purge them after optimizing or restoring; developers can purge from the `open_optimizer_purge_cache` action. Browsers keep their own copies, which no purge reaches: see "Long image cache lifetimes" under Known compatibility issues.

= The plugin's screens say "Could not get a valid response from the server." What's wrong? =

On a site served over https, this usually means WordPress still has an http address. The browser then blocks the plugin's requests to your site as mixed content (the browser's developer console lists them). In Settings › General, make sure "WordPress Address (URL)" and "Site Address (URL)" both start with https://. If they already do and the site is behind a proxy or load balancer that handles https (such as Cloudflare's Flexible mode), WordPress has to be told the request was secure; your host can tell you how.

= How do I report a problem? =

Open Tools › Site Health › Info and choose "Copy site info to clipboard". The "Image Optimizer" section lists the plugin's settings, where the originals are kept and their last privacy check, the queue, the last 30 days of outcomes and the browser you last used on the site (its user agent, processor cores and whether it can run the optimizer). It stays on your site until you paste it; the path of their folder is left out of the copy.

= How does it work on multisite? =

Each site has its own settings, queue, log and originals. There are no network-wide settings.

* **Setup:** activate the plugin for the network or on single sites. Network activation doesn't open the settings: each site's administrators see a notice, and nothing is optimized automatically until the settings are confirmed on that site.
* **Optimizing:** a site's images are optimized while one of that site's own admin pages is open. Network Admin and other sites' admin pages don't run its queue.
* **Disk space:** originals and WebP versions are kept in the site's uploads folder, so they count towards its upload space limit. To keep originals elsewhere, set `OPEN_OPTIMIZER_ORIGINALS_DIR` in `wp-config.php`: each site gets its own folder there, named `site-` and its ID. This applies to every site at once, so first move the originals of each site that has optimized images; Settings › Image Optimizer on that site names the folders.
* **Deleting a site:** its originals are deleted with it. If they are kept outside its uploads, this needs the plugin to be active for the network or on the main site; otherwise, delete the site's folder yourself.
* **Deleting the plugin:** this affects every site, and each site's own "When the plugin is deleted" choice applies. On a large network, put originals back from each site's Tools › Image Optimizer first, so deleting doesn't run out of time.

= What happens when I delete the plugin? =

By default nothing is removed: the settings, the log, queue history, each image's optimization record and the originals of your images stay, so reinstalling carries on where it left off, but the originals keep taking up disk space. Under "When the plugin is deleted" in Settings › Image Optimizer you can choose:

* **Keep everything** (the default).
* **Leave no trace**: the original images are put back, then everything the plugin added is removed.
* **Custom**: the images stay optimized and keep their originals, stay optimized and lose them, or are put back to their originals (which are then deleted); and any of the settings, the log, the queue history and the per-image records are removed.

The card says what deleting the plugin would do, and how much space the originals use. WebP versions are deleted unless both the original images and the per-image records stay, since only the plugin serves them.

When you choose to put the originals back, the plugin keeps an image's saved copies unless every usable original matches a current file of that image or a file WordPress kept from before an edit. Matching bytes at a former filename alone are not enough. The plugin does not overwrite an unrecognized edit.

The per-image records tell a reinstalled plugin which images are already optimized, so it doesn't compress them again, and let it put their originals back: keep them if you may reinstall. Putting the original images back skips images optimized while originals were off and files changed by another tool since they were optimized. An image that can't be put back (for example, a file that can't be written) keeps its original and its record, even with Leave no trace, so a reinstall can still put it back. On a large library, use "Put the original images back now" in Tools › Image Optimizer before deleting the plugin, so deleting doesn't run out of time. Removing the settings also removes each user's browser report for Site Health. Unless they are put back, optimized images stay in the Media Library as they are. Deactivating the plugin never removes anything.

= Why does it use more than one worker? =

The plugin starts with one worker and adds more while that makes it faster, up to one less than the device's processor cores (at most four). It backs off when the browser slows down or a worker fails.

== Known compatibility issues ==

= LiteSpeed Cache: "Auto Rescale Original Images" =

This option (LiteSpeed Cache › Page Optimization › Media Settings) replaces an image's original with its scaled version whenever the image's data is saved, not only on upload. The full-size original is lost. Before LiteSpeed Cache 7.9.4, an image from an earlier month could also end up pointing to the wrong file, and another image with the same file name could lose its original. Open Image Optimizer keeps the option out of its own changes, and Site Health shows a warning while it is on, but editing an image or other plugins' changes still trigger it. Turn it off.

= Elementor: images with a custom size =

For an Image widget set to a custom size, Elementor makes its own file, outside the Media Library's sizes. Open Image Optimizer doesn't optimize those files, and they get no WebP versions. Choose one of the listed sizes where you can.

= Gallery and slider plugins without WebP versions =

These plugins work with Open Image Optimizer, but their images are sent as JPEG or PNG, not WebP:

* **FooGallery and Envira Gallery** make their own thumbnails by default. Open Image Optimizer doesn't optimize those files. The larger image that opens when a visitor clicks one comes from the Media Library, so it is optimized.
* **NextGEN Gallery and Photo Gallery by 10Web** keep their images in their own folders, outside the Media Library. Open Image Optimizer doesn't optimize them.
* **Smart Slider 3** normally shows images straight from the Media Library, so they are optimized, but it adds them to the page in its own way.

WordPress's own Gallery block, Visual Portfolio and MetaSlider do get WebP versions.

= WP Offload Media =

Optimized and restored files are uploaded to the bucket once, when the image's optimization finishes. With "Remove local media" on, new uploads keep their local files until they are optimized, then WP Offload Media removes them. Images whose local files were removed can't be optimized, since the files are read from your site: images offloaded before this plugin was installed, and optimized images once their local files are gone (they can't be optimized again).

The originals this plugin keeps stay in its originals folder on your server's disk; they are never uploaded to the bucket, and the space Settings shows for them is local. Restore works with "Remove local media" on: it puts the originals back, WP Offload Media uploads them over the optimized files at the same addresses and removes them locally again. A size with no original keeps its optimized file. Offloaded images get no WebP versions. Offloaded files keep their names and WP Offload Media gives them a one-year cache lifetime, so browsers and a CDN in front of the bucket may keep serving the old files: optimize images before offloading them where you can, and clear the CDN after a bulk run or a restore.

= Long image cache lifetimes (Super Page Cache) =

Super Page Cache tells browsers to keep images for a year without checking for changes, and some hosts and other plugins set similar lifetimes. Optimized and restored files keep their URLs, so a visitor who already has an image keeps seeing the old file until that time runs out; purging caches doesn't reach browsers. After optimizing, those visitors only load a larger file than needed. If you restore an image because the optimized version looked wrong, clear your own browser's cache to see the restored file; returning visitors may still see the optimized one for a while.

= Other image optimizers (LiteSpeed Cache's Image Optimization and similar) =

Use one image optimizer, not two. Another optimizer that replaces files this plugin already optimized compresses them a second time, and its backups hold the optimized files rather than the originals. Restore then skips those files, because they are no longer the ones it wrote: the true originals stay with this plugin, but neither plugin puts them back. LiteSpeed Cache's Image Optimization (QUIC.cloud) also replaces files when it pulls its results without checking whether they changed since it sent them, so an image optimized here in the meantime is overwritten, sometimes with a larger file. If you switch to this plugin, turn the other optimizer off first, including any automatic requests.

= Modern Image Formats (Performance Lab) =

Modern Image Formats saves new uploads as AVIF where the server supports it, and keeps the uploaded JPEG only as the original. This plugin doesn't optimize AVIF, so for those images it optimizes only that JPEG, which visitors aren't shown. Set "Image output format" (Settings › Media) to WebP: then every size is optimized. With "Output fallback images" on, sizes are kept as JPEG and Modern Image Formats adds WebP versions made from them before they are optimized. Browsers that support WebP get those, so this plugin's work mostly reaches older browsers. Nothing is damaged in any of these setups, and Restore works in all of them. While Modern Image Formats is active, this plugin makes and sends no WebP versions of its own, and its settings say so: use one or the other.

= Plugins that rebuild image sizes =

Regenerate Thumbnails, Simple Image Sizes, Phoenix Media Rename, WP-CLI's `media regenerate` and similar tools make new size files from the main image. When that image is already optimized, the new sizes are made from the optimized file, and so are the originals kept of them. Restore then brings back the original main image, but those sizes stay as they were made. To make them from the original, restore the image before rebuilding its sizes.

When WordPress rebuilds an image's files, for example after Enable Media Replace put a new picture under the same name, the optimizer discards the old backup of each file that was rewritten and optimizes the new one. A different checksum alone only means the file's contents don't match the record. Even a metadata edit or an interrupted optimization can cause this. If there's a saved original, the optimizer leaves both copies alone and asks you to check the named files. Bulk Optimize skips that image, lists the affected files in the log and continues. If the live file and the saved copy both match the recorded original, optimization can proceed.

If another tool renames an image, the optimizer matches the new file to the old one by its contents. If more than one file matches or another copy occupies the new original's location, optimization and restore stop for that image. Check the names and saved copies before trying again. You can undo the rename and restore the image under its previous name.

If the image was also changed before it was renamed, nothing matches. An image replaced under a new name, such as with Enable Media Replace's "replace and search", looks the same. The optimizer then continues with the new file and keeps the original of the old one in the originals folder, with `~oo-kept-` in its name. The log names it. It isn't put back by Restore. It is deleted with the image, or when you delete the image's originals.

When an uploaded or replaced image can't be queued for automatic optimization, the log says why.

== Bundled software and licenses ==

This plugin is distributed under the GNU General Public License v3.0 or later (see `LICENSE`). Full third-party notices and license texts are in `THIRD-PARTY-LICENSES.txt`.

It bundles these compiled WebAssembly codecs, unmodified from their npm packages:

* MozJPEG via @jsquash/jpeg 1.6.0 (Apache-2.0; MozJPEG / libjpeg-turbo is under the IJG, BSD-3-Clause, and zlib licenses). Source: https://github.com/jamsinclair/jSquash
* libwebp via @jsquash/webp 1.5.0 (Apache-2.0; libwebp is BSD-3-Clause). Source: https://github.com/jamsinclair/jSquash
* oxipng via @jsquash/oxipng 2.3.0 (Apache-2.0; oxipng is MIT). Source: https://github.com/jamsinclair/jSquash
* PNG codec via @jsquash/png 3.1.1 (Apache-2.0; codec is BSD-3-Clause). Source: https://github.com/jamsinclair/jSquash
* libimagequant via libimagequant-wasm 0.5.0 (bindings MIT; libimagequant is GPL-3.0-or-later). Source: https://github.com/akshetpandey/libimagequant-wasm and https://github.com/ImageOptim/libimagequant

It also bundles one WebAssembly file that is built for this plugin, which scores how much a copy looks like its original:

* SSIMULACRA2 via fast-ssim2 0.10.1 (BSD-2-Clause, BSD-3-Clause and MIT). Source: https://github.com/imazen/fast-ssim2. The plugin's build script and its one change are in `src/codecs/ssimulacra2/`.

It also bundles these JavaScript libraries in its compiled scripts:

* wasm-feature-detect 1.10.1 (Apache-2.0). Source: https://github.com/GoogleChromeLabs/wasm-feature-detect
* saxes 6.0.0 (ISC). Source: https://github.com/lddubeau/saxes
* xmlchars 2.2.0 (MIT). Source: https://github.com/lddubeau/xmlchars

The uncompiled JavaScript, SCSS, and build configuration (`src/`, `package.json`, `webpack.config.js`) are published at https://github.com/Grindverk-Labs/open-image-optimizer and built with `npm ci && npm run build`.

== Screenshots ==

1. Compare before and after: preview an optimized image or its WebP version beside the original with a split slider and quality controls.

== Changelog ==

= 0.9.14 =
* MetaSlider: slides now get WebP versions, cropped and lazy-loaded slides included.
* Fixed: after a slide's crop position was changed in MetaSlider, the image could no longer be optimized again, and Restore skipped the changed files. If an image is already stuck because its files do not match the records, open the slide's Crop tab in MetaSlider and click "Re-crop image" once, then optimize the image again. Do this in each slideshow the error names a file from.
* Elementor: the Image Carousel and the v4 Image element now get WebP versions.
* Fixed: with Elementor, images could be broken after WebP was turned off and its versions deleted, until Elementor's Element Cache expired (a day by default).
* Fixed: feeds, REST responses and scheduled emails could name WebP versions on sites with Elementor.
* Fixed: while "Put the original images back now" was running, a new job could start or originals could be deleted before they were put back. The second could happen only on sites with a persistent object cache.
* Fixed: on multisite with `OPEN_OPTIMIZER_ORIGINALS_DIR` set, permanently deleting a site left its originals behind. They are now deleted with the site.
* Fixed: the notice to purge your page cache could be used up by the block editor, which doesn't show it.
* The readme now explains multisite, and lists the gallery and slider plugins whose images get no WebP versions.
* For developers: the code for other plugins moved to `OpenOptimizer\Integrations`. Code that removes `OpenOptimizer\Media\Caches::super_page_cache` from `open_optimizer_purge_cache` must now remove `OpenOptimizer\Integrations\SuperPageCache::purge`.

For earlier pre-1.0 releases (0.9.0 through 0.9.13), see `changelog.txt` or https://github.com/Grindverk-Labs/open-image-optimizer/blob/main/changelog.txt.

== Upgrade Notice ==

= 0.9.14 =
Back up your database first. The plugin updates its records after the update, usually within seconds, and pauses optimizing until that is done. Going back to an older release needs the backup.

= 0.9.13 =
Back up your database first. The metadata settings are gone and every site uses the defaults. If you had changed them, the next bulk run optimizes your images again. If updating from before 0.9.11, the plugin also converts its records.

= 0.9.12 =
Back up your database and uploads first. If updating from before 0.9.11, the plugin also converts its records.

= 0.9.11 =
Back up your database first. This release converts the plugin's records after the update, usually within seconds, and pauses optimizing until it is done. Your images aren't changed. Going back to an older release needs the backup.
