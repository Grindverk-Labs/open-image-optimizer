# Feedback batch 1: tracker

Source: `testing_01.md` (mostly UX). Workflow: one branch per group (`fix/s8-<topic>` off `feat/stage-8`), one
commit per item, a PR into `feat/stage-8` with a Copilot review. This batch also stands in for stage 8 step 5
(UX review).

Status: `open` (not started), `research`, `draft` (copy or design awaiting approval), `approved`, `doing`, `done`,
`declined` (with the reason), `later` (after 1.0).

## Answers that need no code

| # | Question | Answer |
|---|---|---|
| Q-a | What is `wp-admin/includes/file.php`? | A WordPress core file, not ours: file system helpers (uploads, `WP_Filesystem`, `get_home_path`, ...). The plugin doesn't modify it. |
| Q-b | Is `my-hacks.php` real? | Core's list of file descriptions for the theme and plugin file editors still names it; it was a pre-2.0 way to add custom code, kept for old sites. Not ours. |
| Q-c | Can originals be stored somewhere the user picks? | Not in the UI. Only the `OPEN_OPTIMIZER_BACKUP_DIR` constant and the `open_optimizer_backup_dir` filter. See G6. |
| Q-d | Unlimited log age? | Yes since G5: 0 days means no age limit; the count limit (at least 100) still applies. |
| Q-e | Is log export still planned? | Deferred in the stage 8 plan (Q9): "only if testers ask". This counts as asking. See G5. |
| Q-f | Several "This browser" cards when several users run queues? | No. The card shows only the queue runner in the viewer's browser. Other users' jobs show in the job list with their owner, and a bulk run shows "Running in NAME's browser". See G3. |
| Q-g | Settings in `wp-config.php`? | Only the backup location (`OPEN_OPTIMIZER_BACKUP_DIR`). Everything else goes through the `open_optimizer_settings` filter. See G6. |
| Q-h | Are changes to image sizes handled automatically? | No, nor in WordPress itself: a newly registered size is not created for existing images. Bulk Optimize can "Generate missing image sizes first". When anything rewrites a size file the plugin optimized, its original copy and record are dropped and the next optimization starts from the new file (`docs/hooks.md`, "Regenerated files"). See G7. |

## Groups

| Group | Branch | Items | Recommendation |
|---|---|---|---|
| G1 Settings copy | `fix/s8-settings-copy` | 1.1 to 1.7 | Do. Draft every string here first. |
| G2 Names and titles | `fix/s8-titles` | 2.1 to 2.3 | Do. Titles after research R2. |
| G3 Queue page | `fix/s8-queue-page` | 3.1 to 3.4 | Do 3.1 to 3.3. 3.4 depends on intent. |
| G4 Bulk page | `fix/s8-bulk-page` | 4.1 to 4.2 | Do. |
| G5 Logs | `fix/s8-logs` | 5.1 to 5.3 | Do 5.1 and 5.2. 5.3 depends on intent. |
| G6 Configuration | none yet | 6.1 to 6.2 | Decline the UI for 6.1, but show the location. 6.2 after research. |
| G7 Media settings tie-in | `fix/s8-media-settings` | 7.1 to 7.3 | Do 7.1 and 7.2. 7.3 after research. |
| G8 Hooks doc audit | none (notes only) | 8.1 | Do now: report differences, change no code. |

G1 and G2 touch the same strings as G3 and G4 (the "backup" rename runs through every screen), so the
terminology in 1.2 is decided first and the groups follow in order.

## Tasks

| # | Item | Status | Notes |
|---|---|---|---|
| 1.1 | Processing: rewrite "Uploads finish normally ...", and explain enough to choose | done | The current text is also inaccurate: an upload is optimized in the uploader's browser (any manager's when the uploader can't optimize it, as with uploads through WP-CLI), not "while an administrator has a page open" (`UploadHook::owner`). |
| 1.2 | Rename "Backups" to "Original images" in all user-facing text | done | "Original copies", button "Restore original images"; code `originals`, no migration (only the dev site exists; it was reset). See the stage-8 Outcome. |
| 1.3 | Quality: higher means better quality and generally larger files | done | |
| 1.4 | Metadata: an introduction (what it is, where it comes from, why keep it) | done | |
| 1.5 | Logs: an introduction (why keep more or less, for longer or shorter) | done | |
| 1.6 | Access: the implications of each option | done | |
| 1.7 | Draft table of every changed string, for approval before code | approved | `testing_01-copy-draft.md`. |
| 2.1 | The plugin's name in page titles: Settings, Queue, Bulk, Logs | done | Page title (heading and browser tab) only; menu labels unchanged (decision 4). |
| 2.2 | Bulk page heading "Optimize many images" to "Bulk image operations" | done | |
| 2.3 | Menu placement (Media vs Tools) | done | R1: keep Media. Bulk and tool pages under Media are the common pattern (ShortPixel, EWWW, Kraken). |
| 3.1 | Explain how the browser runs the queue, before the card: leaving the page, moving around wp-admin, closing the site, logging out | done | |
| 3.2 | Rename the "This browser" card so it says it's the runner in this browser | done | |
| 3.3 | "Session": the widget's "Files this session" (since this tab started running). Replace the term, or define it | done | |
| 3.4 | Clear or reset the queue | done | Draft D5, D6: cancels the current user's unfinished jobs and their bulk run, nobody else's. |
| 4.1 | Rewrite the bulk page's explanations | done | |
| 4.2 | Explain what happens without original copies (each image is optimized once, there's no restore, and files done with other settings aren't redone) | done | Verified: `FileSet::ineligible_reason` skips an optimized file without a copy (`no-original`) whatever its settings, and with copies off `Replacer` keeps none. Shown only when copies are off. |
| 5.1 | Screen Options: results per page on the log | done | R3: `add_screen_option( 'per_page' )` on the page's load hook, saved through `set_screen_option_open_optimizer_logs_per_page`, passed to the app. 1 to 100 (the REST limit). |
| 5.2 | No age limit for logs (keep the count limit) | done | Proposal: 0 days means no age limit. The count limit keeps the table bounded. |
| 5.3 | Log export (CSV) | later | Decision 3: after 1.0. Recorded in `notes/implementation.md`. |
| 6.1 | Choose where original copies are stored, in the UI | declined | Decision: no location picker. The location line (draft B8) says where copies are and how to move them; done in G1. |
| 6.2 | More settings from `wp-config.php` constants | later | R5: EWWW lets any setting be overridden by a constant of the same name. Useful for agencies; after 1.0, with the export. |
| 7.1 | Link from Settings › Media to the plugin | done | A line under Image sizes, linking to settings and to Bulk ("generate missing sizes"). R4 for the hook points. |
| 7.2 | Explain what happens when image sizes change (Q-h) | done | On the bulk page (E4, done in G4), and in the 7.1 line. |
| 7.3 | Exempt specific image sizes from optimization | later | R6: ShortPixel ("Exclude thumbnail sizes") and Smush ("Image sizes: Custom") offer it, mainly to save paid API credits. We have no credits, and sizes another tool already optimized come out "not smaller" and are skipped anyway. After 1.0 if asked. |
| 8.1 | Review `docs/hooks.md` against the code; record differences, change no code | done | No differences in hook names, arguments or timing. One small gap, fixed on `fix/s8-hooks-doc`: `open_optimizer_bulk_advance_seconds` has a floor of 1 second that the doc didn't mention. The rename (1.2) changes `open_optimizer_backup_dir` and the constant; the doc follows with G1. |

## Research before implementing

| # | Topic | For | Method |
|---|---|---|---|
| R1 | Where image optimizers and similar plugins put their tool pages (Media, Tools, their own menu), and the plugin handbook's menu guidance | 2.3 | Web: handbook, and current versions of Smush, EWWW, ShortPixel, Imagify, Optimole, Regenerate Thumbnails |
| R2 | Page title conventions that name the plugin without cluttering menus (title vs menu label), and the review team's guidance | 2.1 | Same plugins, plugin handbook |
| R3 | Screen Options on a React admin page: `add_screen_option( 'per_page' )`, `set_screen_option_{$option}`, reading the value into the app; accessibility of the tab | 5.1 | Core code (`WP_Screen`, list tables), handbook |
| R4 | Adding a field or note to Settings › Media (`add_settings_field` on the `media` page, which section) | 7.1 | Core `options-media.php` |
| R5 | Whether plugins of this kind offer settings as wp-config constants, and which | 6.2 | Web |
| R6 | Whether excluding image sizes is offered and used (and why: sizes another plugin already optimizes, sizes served through a CDN, lossless-only sizes) | 7.3 | Web: competitors' docs and support forums |
| R7 | "Original image" already means something in WordPress: the pre-scaling upload kept as `original_image` (the `-scaled` feature). Wording that avoids the clash | 1.2 | Core code and the terms core uses on screen |

## Questions about intent

1. Rename scope (1.2): user-facing text only, or also code names (`open_optimizer_backup_dir`,
   `OPEN_OPTIMIZER_BACKUP_DIR`, REST routes)? Before 1.0 renaming is cheap, but the constant's name is what admins
   type into wp-config. And R7: WordPress calls the pre-scaling upload the "original image", so is "Original
   images" right, or something like "Original copies"?
2. Clear or reset the queue (3.4): cancel everything unfinished (every user's, for managers), or also clear the
   "Finished in the last 24 hours" list, or both?
3. Log export (5.3): this batch, or after 1.0?
4. Page titles (2.1): the name in the page heading only (keeping short menu labels under Media), or in the menu
   labels too?
5. Copy review (1.7): approve a draft table of strings before code, or review in the PR?

## Research results

| # | Result |
|---|---|
| R1 | No handbook rule for Media. Plugins with a single settings page go under Settings (the handbook's advice). Image optimizers put bulk tools under Media: "Bulk ShortPixel", EWWW's legacy Bulk Optimizer, "Bulk Optimize with Kraken.io". Keep our layout. |
| R2 | No review-team rule on headings. Plugins name themselves in the menu label ("Bulk ShortPixel"); we keep short menu labels (decision 4) and put the name in the page heading and browser title, which come from the same `page_title`. |
| R3 | Core only saves custom screen options whose name ends in `_page`, through `set_screen_option_{$option}` (WordPress 5.4.2+). The Screen Options tab renders the field when `add_screen_option( 'per_page' )` ran on the page's load hook; the value is a user option. |
| R4 | `add_settings_field( ..., 'media', 'default' )` renders a row right under Image sizes on Settings › Media. |
| R5 | EWWW: any setting can be overridden by a wp-config constant of the same name. |
| R6 | ShortPixel and Smush offer excluding sizes, framed around API credits. |
| R7 | Core shows "Original image:" (the pre-scaling upload) in attachment details and "Restore original image" in the image editor. |

## Decisions

| # | Decision (2026-11-07) |
|---|---|
| 1 | Rename user-facing text and code names. The term itself is in the copy draft, section A. |
| 2 | Clear the queue: cancel the current user's own unfinished jobs (recommended in draft D5 and D6). |
| 3 | Log export: after 1.0. |
| 4 | Plugin name in page headings only; menu labels stay short. |
| 5 | Copy is approved before code: `testing_01-copy-draft.md`. Approved 2026-11-08, with the restore button reading "Restore original images". |
