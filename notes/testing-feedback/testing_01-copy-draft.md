# Feedback batch 1: copy draft (for approval)

Every user-facing string this batch adds or changes, before any code. Mark each line OK, or write the change
beside it. Strings not listed stay as they are.

## A. Vocabulary (decide first)

WordPress already uses "original image" on the same screens as ours: the attachment details show "Original
image: photo.jpg" for the full-size upload it keeps when it scales a large image down (the `-scaled` feature),
and the image editor has "Restore original image" (undo edits). Our copies cover every file of an image,
including that one. Calling ours "Original images" puts two different "originals" next to each other.

| Term | Proposal | Alternative |
|---|---|---|
| What we keep | **original copies** ("Keep a copy of each original file", "Original copies use 12 MB") | "original images" as you wrote it, accepting the clash |
| Putting them back | **Restore original images** (button), "Original images restored." (decided 2026-11-08) | Was proposed: "Undo optimization" |
| Settings section | **Original copies** | |
| Code names | `originals`: `OPEN_OPTIMIZER_ORIGINALS_DIR`, filter `open_optimizer_originals_dir`, setting `keep_originals`, REST `/originals`, `BackupStore` becomes `OriginalStore`, folder `open-optimizer-originals-<random>` | |

Migration for sites that already have copies (testers, the dev site), as a schema upgrade: rename the default
folder, the options, the post meta keys and the setting. If `OPEN_OPTIMIZER_BACKUP_DIR` is still defined and the
new constant isn't, keep using it and show administrators a notice to rename it. Otherwise copies kept outside
the web root would silently stop being found. The alias goes away at 1.0.

## B. Settings screen (G1)

| # | Where | Now | Proposed |
|---|---|---|---|
| B1 | Page heading | Open Image Optimizer Setup | Open Image Optimizer Settings |
| B2 | Processing, help | Uploads finish normally, then are optimized in the background while an administrator has a wp-admin page open. | When an upload finishes, the image goes into the optimization queue of the person who uploaded it. Their browser optimizes it in the background on any admin page they have open, so they can keep working. If they leave wp-admin first, it continues the next time they open an admin page; until then the image is used as uploaded. Leave this on to optimize every new image without thinking about it. Turn it off if another plugin or service already optimizes uploads, or to optimize only the images you choose, from the Media Library or Bulk Optimize. |
| B3 | Section heading | Backups | Original copies |
| B4 | Section intro (new) | | Before the plugin replaces an image file with a smaller one, it can keep a copy of the file exactly as it was. Copies are stored on your server, outside the Media Library, and never appear on your site. |
| B5 | Toggle | Keep original files | Keep a copy of each original file |
| B6 | Toggle help | Stores byte-for-byte copies so you can restore originals and re-optimize from them. Without backups, an image can only be optimized once. | With copies, you can restore the original images, and optimize an image again later with other settings, starting from the original instead of an already compressed file. Without copies, the originals can't be restored and each image is optimized only once. Copies take as much disk space as the original files. |
| B7 | Usage | Backups use %s. | Original copies use %s. |
| B8 | Location (new, 6.1) | | Default: "Stored in a folder with a random name in the uploads folder." Constant: "Stored in the folder set by OPEN_OPTIMIZER_ORIGINALS_DIR in wp-config.php." Filter: "Stored in the folder set by the open_optimizer_originals_dir filter." Then, for all: "To keep them outside the web root, define OPEN_OPTIMIZER_ORIGINALS_DIR in wp-config.php. Move the existing copies there first: copies left in the old folder are no longer found." |
| B9 | Delete all | Delete all backups… / Confirm deleting all backups / Delete every original kept by the optimizer? Optimized images stay, but they can no longer be restored or re-optimized. / Delete all backups / Keep backups | Delete all original copies… / Confirm deleting all original copies / Delete every original copy? Optimized images stay, but their originals can no longer be restored or optimized again. / Delete all original copies / Keep original copies |
| B10 | Exposed notice | Backups can be downloaded from the web. ... define OPEN_OPTIMIZER_BACKUP_DIR in wp-config.php to keep backups outside the web root: | Original copies can be downloaded from the web. This server ignores the .htaccess file that protects them (nginx does). Add this rule to the nginx configuration, or define OPEN_OPTIMIZER_ORIGINALS_DIR in wp-config.php to keep them outside the web root: |
| B11 | Quality intro (new) | | Higher numbers keep more detail and make larger files. Lower numbers make smaller files with more visible compression. The defaults balance the two for photos on the web. An optimized file is only kept if it's smaller than the one it replaces. |
| B12 | Metadata intro (new) | | Image files carry information besides the picture: the camera and its settings, the date, often the GPS location where a photo was taken, copyright and credit lines, and color profiles that tell browsers how to show colors. Phones and cameras add most of it; editing apps and photo agencies add more. Removing it makes files smaller and keeps locations private. Some of it is worth keeping: rights information credits the creator, the orientation keeps photos upright, and color profiles keep colors accurate. The recommended setting keeps those and removes the rest. |
| B13 | Logs intro (new) | | Every optimization is recorded in Media › Optimization Log: what changed, how much was saved, and why an image was skipped or failed. Keep more records for longer to look back over months of work or to track down a problem; keep fewer on busy sites to save database space. Deleting records never changes an image. |
| B14 | Logs age label (5.2) | Delete log records older than (days) | Delete log records older than (days, 0 for no limit) |
| B15 | Logs help (5.2) | Both limits apply: once a day, records older than the age limit are deleted, then the oldest beyond the count limit. At least 100 records and 1 day are kept. | Once a day, records older than the age limit are deleted, then the oldest beyond the count limit. With an age of 0, only the count limit applies. At least 100 records are kept. |
| B16 | Access intro | Who can use each part of the plugin, by the WordPress capability they need. Optimizing an image also needs permission to edit it. | Each part of the plugin is open to users who have the WordPress capability chosen for it. The defaults suit most sites. Change them for custom roles, for example to let editors manage the plugin. |
| B17 | Access: manage | Manage settings, backups and all jobs | Label: Manage the plugin. Help (new): Change these settings, run Bulk Optimize, delete original copies, and pause, cancel or take over anyone's jobs. Default manage_options (administrators). You can only choose a capability you have, so you don't lock yourself out. |
| B18 | Access: optimize | Optimize images they can edit | Label: Optimize images. Help (new): Optimize images they're allowed to edit, and restore their originals. Their uploads are optimized in their own browser; uploads by users without it wait for a manager's browser. They see their own log records. Default upload_files (authors, editors, administrators). |
| B19 | Access: view all logs | View everyone's log records | Label: See everyone's log records. Help (new): Without it, users see only the records of their own jobs. Default manage_options (administrators). |
| B20 | Uninstall: copies | Delete the backups of original files | Delete the original copies |
| B21 | Uninstall: copies help | Originals cannot be restored afterwards. Optimized images stay in the Media Library. | Original images can't be restored afterwards. Optimized images stay in the Media Library. |

## C. Titles and headings (G2)

Menu labels stay as they are (Media › Optimization Queue, Bulk Optimize, Optimization Log; Settings › Image
Optimizer). The page heading and the browser tab title name the plugin.

| # | Page | Now | Proposed |
|---|---|---|---|
| C1 | Settings | Open Image Optimizer Setup | Open Image Optimizer Settings (B1) |
| C2 | Queue | Optimization Queue | Open Image Optimizer: Queue |
| C3 | Bulk | Bulk Optimize | Open Image Optimizer: Bulk Optimize |
| C4 | Logs | Optimization Log | Open Image Optimizer: Log |
| C5 | Bulk card heading | Optimize many images | Bulk image operations |

## D. Queue page (G3)

| # | Where | Now | Proposed |
|---|---|---|---|
| D1 | Intro, moved above the card | Images are optimized in the browser of the person who queued them, on any admin page they have open. Large queues finish faster with an admin tab left open. | Images are optimized by the browser of the person who queued them, not by the server. It works on any admin page they have open: they can move around wp-admin and keep working, and leaving this page doesn't stop it. If they close every admin tab or log out, optimization stops and nothing is lost: files in progress go back to the queue (within two minutes if the browser closed suddenly) and continue the next time they open an admin page. Large queues finish faster with an admin tab left open. |
| D2 | Card heading | This browser | Optimizing in this browser |
| D3 | Card intro (new) | | One admin tab in this browser does the work, and the others show its progress. The counts start again when that tab opens another page. |
| D4 | Stats row, here and in the admin-bar widget | Files this session | Files |
| D5 | Cancel all (3.4), button in Active | | Cancel all my jobs… |
| D6 | Its confirmation | | Cancel your %d unfinished jobs? Files already optimized stay optimized. (With a bulk run: "Cancel your %d unfinished jobs and your bulk optimization? ...") Buttons: Cancel all my jobs / Keep them. Done: "Your jobs were cancelled." |

3.4 recommendation (matches your lean): the button cancels only the current user's unfinished jobs (queued,
running, paused, waiting for a preview) and their bulk run if they have one. It's shown to anyone with jobs,
administrators included, and never cancels other people's jobs: those have per-job Cancel and Take over. The
"Finished in the last 24 hours" list is left alone; it clears itself, and the log keeps the records.

## E. Bulk page (G4)

| # | Where | Now | Proposed |
|---|---|---|---|
| E1 | Intro (replaces the paragraph under the options) | Files already optimized with the current settings are left alone; files optimized with other settings are optimized again from their backups. Images are optimized in this browser, after new uploads and single images, on any admin page you keep open. | Optimize images already in your Media Library. Your browser does the work after anything else in your queue, on any admin page you keep open in it. You can leave this page; the run continues the next time you open an admin page, and you can pause or cancel it at any time. |
| E2 | What gets redone (new) | | Images already optimized with the current settings are left alone. Images optimized with other settings are optimized again from their original copies, so they're never compressed twice. |
| E3 | Without copies (new; shown when copies are off) | | Original copies are off (Settings › Image Optimizer). Images that are already optimized are skipped, since they can only be optimized once, and the originals of what this run optimizes can't be restored. |
| E4 | Generate sizes help | Creates the sizes your theme and plugins register that an image doesn't have yet, then optimizes them too. This writes new files and takes server time. | Creates the image sizes your theme and plugins register that an image doesn't have yet (for example after switching themes or adding a thumbnail size), then optimizes them too. This writes new files and uses server time. |
| E5 | bulk.js:258 | "...optimized again from their backups..." | Replaced by E1 and E2 |

## F. Logs (G5)

| # | Where | Proposed |
|---|---|---|
| F1 | Screen Options (5.1) | WordPress's own field: "Number of items per page:", 1 to 100, default 50, saved per user. |

## G. Settings › Media (G7)

| # | Where | Proposed |
|---|---|---|
| G1 | New row under Image sizes, label "Image optimization" (users who can run Bulk Optimize) | WordPress doesn’t create image sizes for existing images when a new size is added, for example by a new theme or plugin. Changing the dimensions of a size above applies only to new uploads. To generate the missing sizes and optimize them, run [Bulk Optimize] with “Generate missing image sizes first”. Optimization settings are in [Settings › Image Optimizer]. |

## H. Other renamed strings (vocabulary A)

| # | Where | Now | Proposed |
|---|---|---|---|
| H1 | Site Health test | Image optimizer backups are private | The image optimizer's original copies are private |
| H2 | Site Health | Original images kept as backups cannot be downloaded from the web. | Copies of original images kept by the optimizer can't be downloaded from the web. |
| H3 | Site Health | Image optimizer backups can be downloaded from the web | The image optimizer's original copies can be downloaded from the web |
| H4 | Site Health | Could not check whether image optimizer backups are private | Could not check whether the image optimizer's original copies are private |
| H5 | Site Health | The site could not request a test file from its own backup directory. Make sure the directory is not reachable from the web. | The site could not request a test file from the folder of original copies. Make sure that folder isn't reachable from the web. |
| H6 | Site Health | This server ignores the .htaccess and web.config files that protect the backup directory (nginx does). Anyone who knows a backup's address can download the original image, including any location data it contains. | This server ignores the .htaccess and web.config files that protect the folder of original copies (nginx does). Anyone who knows a copy's address can download the original image, including any location data it contains. |
| H7 | Site Health | Or move backups outside the web root by defining %s in wp-config.php. | Or move the original copies outside the web root by defining %s in wp-config.php. |
| H8 | REST error | The backup of this file is missing. | The original copy of this file is missing. |
| H9 | REST error | This image has no backups to restore. | This image has no original copies to restore. |
| H10 | Log reason | the backup of this file is missing | the original copy of this file is missing |
| H11 | Log reason | the original could not be backed up | the original copy could not be saved |
| H12 | Log reason | already optimized and no original was kept | already optimized, and no original copy was kept |
| H13 | Media panel | Restore original | Restore original images |
| H14 | Media panel | Original files restored. / %d file could not be restored. | Original images restored. / %d file could not be restored. |
| H15 | Media panel | Delete backups… / Confirm deleting backups / Delete backups / Keep backups | Delete original copies… / Confirm deleting original copies / Delete original copies / Keep original copies |
| H16 | Media panel | Delete the original files? The optimized files stay, but you will no longer be able to restore or re-optimize this image. | Delete this image's original copies? The optimized files stay, but this image can no longer be restored or optimized again. |
| H17 | Media panel | Backups deleted. / %d backup could not be deleted. | Original copies deleted. / %d original copy could not be deleted. |
| H18 | readme.txt and docs | "backup" throughout | "original copies", and the new constant and filter names |

The compare modal's "Original" and "Optimized" labels stay: there they mean before and after.
