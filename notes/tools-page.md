# Tools page, and full-size deletion out of 0.9.8

Plan for two changes to 0.9.8, from the maintainer's review of the release (2026-12-03):

- Settings describe what happens from now on, but the page also has buttons that act on files already there. They
  move to a new page, **Tools > Image Optimizer**.
- Deleting full-size uploads (`original_image`) can delete files still in use, and can't be undone. It leaves 0.9.8
  and comes back in a later release, on the Tools page. The size limit setting stays.

## Why full-size deletion waits

1. **Another item can use the file (Copilot on #80, confirmed).** `MaxSize::deletable()` checks whether another
   attachment has the same *main* file (`photo-scaled.jpg`), but deletes `photo.jpg`. In temporary tests, an
   attachment with `photo.jpg` as its main file lost it, through the Settings button and at the end of an upload. So
   did one that keeps `photo.jpg` as its own `original_image` under a different main file.
2. **Posts can link to the file (from the code, not tested).** `wp_create_image_subsizes()` scales whenever metadata
   is made, not only at upload. An image added at full size and scaled later (thumbnails regenerated) has posts that
   still point to `photo.jpg`. The setting is affected too: regenerating passes the context `create`, which
   `UploadHook::ends_upload()` takes for a new upload.

## Decisions

Agreed with the maintainer:

1. Tools gets "Put the original images back now", "Delete all originals" and "Delete WebP versions".
2. Bulk Optimize stays under Media, with the queue and the log. Tools links to it.
3. Both full-size deletion options leave 0.9.8.

Defaults, to approve with this plan:

4. **The code is removed, not hidden,** so the auditors don't review code nobody can run. It is in git at d761360.
5. **The page** is `open-optimizer-tools`, for people who can manage the plugin (`Capabilities::MANAGE`, as Settings
   and Bulk Optimize). It works before the settings are confirmed, for a reinstall that finds old files.
6. **Settings keeps what is about configuration:** where originals are stored, the warning when they can be
   downloaded, and the sizes in the uninstall summary. The "currently use" lines move to Tools with their buttons.
7. **"What deleting the plugin does"** has "Put the original images back now" inside two of its choices. A link to
   Tools replaces it.
8. **Settings links to Tools once the settings are confirmed,** so first-time setup doesn't mention it.

## Steps

Each step is its own PR into `chore/pre-audit`, merged after its Copilot review is handled.

### 1. Remove full-size deletion

- **PHP:** delete `Media\FullSize`; in `Media\MaxSize` keep only the threshold; remove the `max_size.keep_full_size`
  setting, the `/full-size` routes in `MediaController`, its part of the Site Health field, the
  `open_optimizer_keep_full_size` filter and `SharedFiles::shared()` (nothing else uses it). `ends_upload()` becomes
  private again. A saved `keep_full_size` needs no migration: `Settings::merge()` drops keys without a default.
- **JS:** delete `full-size-status.js` and the "Delete the full-size upload" toggle.
- **Tests:** `MaxSizeTest`, `DiagnosticsTest`, `settings-payload.test.js` and `max-size.spec.mjs` keep the limit's
  tests. New: a scaled upload keeps its full-size file, also with a saved `keep_full_size: false`.
- **Docs:** readme (FAQ and the 0.9.8 changelog), `docs/hooks.md`, `CLAUDE.md`, `notes/project-definition.md`,
  `notes/audit-brief.md` (classes, routes, settings, the race in section 4), `notes/max-image-size.md` (outcome).
- **After the merge:** reply to Copilot's thread on #80 and resolve it.

### 2. The Tools page

- **PHP:** `Admin\ToolsPage` (`add_management_page()`), modelled on `Admin\BulkPage`.
- **JS:** a `tools` entry in `webpack.config.js` and `src/admin/tools/`. `restore-originals.js`, `restore-result.js`
  and `copies-status.js` move there. `originals-status.js` is split: location and warnings stay in Settings, the
  usage line and "Delete all originals" move. Settings still loads both sizes for the uninstall summary.
- **Layout:** an Originals card (put back, then delete), a WebP versions card, and a link to Bulk Optimize.
  Confirmations, progress, announcements and focus stay as they are now.
- **Tests:** the tests of the three actions in `setup.spec`, `webp-copies.spec` and `a11y.spec` open the new page,
  with `guardSiteWide` as now. The page joins the axe screens in `a11y.spec`. New: Settings has none of the action
  buttons, before or after confirming; an editor can't open Tools.
- **Docs:** readme (where to find each action, changelog), `notes/audit-brief.md` (screens).

### 3. Release

Bring `release/0.9.8-main` up to date, regenerate the POT (strings change), rebuild the zip and update #80. The
maintainer tests the zip on their server and merges #80; then the tag and the pre-release.

## Full-size deletion, when it comes back

- Keep the file if another attachment uses it, as its main file or its `original_image`: one lookup per upload, one
  per batch of 25 for the library action.
- The setting deletes only for genuinely new uploads, not when thumbnails are regenerated.
- The library action also searches post content and custom fields, and keeps files found there. It can't find every
  link (theme files, other sites), so the confirmation says so instead of "Visitors keep seeing the same images".
- The library action is on the Tools page; the setting for new uploads is in Settings.
- Tests for each case above. First, reproduce the regenerated-thumbnails case.

## Outcome

- **Step 1** (2026-12-03, `pre-audit/no-full-size-deletion`): as planned. `MaxSizeTest` keeps the limit's tests and
  gains one: a scaled upload keeps its full-size file, also with a `keep_full_size: false` saved by a test version.
- **Step 2** (2026-12-03, `pre-audit/tools-page`): as planned, with these additions:
  - Only one action runs at a time. The buttons are now side by side, and originals deleted during a restore would
    leave the remaining images optimized for good.
  - The WebP versions' size loads again after a restore, which deletes them.
  - Settings links to Tools in three places: the Originals and Next-gen formats cards, and the uninstall choices that
    put the originals back.
  - The restore tests moved from `setup.spec` to `tools.spec`.
- **Copilot review of #87** (handled 2026-12-03 with `/pr-feedback`): partly accepted. The page's one-at-a-time rule
  holds in one tab only. Deleting the originals from another tab during a restore would leave the images not reached
  yet optimized for good. A named lock, as suggested, can't span the restore's requests, so each batch sets a
  transient (`RestoreAll::RUNNING`), and `DELETE /originals` answers 409 until the last batch, or two minutes after
  an abandoned one. Not for deleting WebP versions (they can be made again, and a restore deletes them anyway), or
  for a restore started during a deletion (the originals were being deleted already).
  Its second review had two more findings. Accepted: a restore stopped by a new job keeps the originals for two
  minutes too, so it can be started again. Declined: with two restores running, the first to finish lifts the hold
  for both; it has been through every image by then, so the other has next to nothing left to put back.
  (2026-12-26: the transient is now an option, read straight from the database. An object cache could drop the
  transient mid-restore, and a request that had already looked kept its first answer, even under the restore gate.)
  Its third review left two unlikely timing cases, accepted as known limitations: a restore started while the
  originals are already being deleted finds some of them gone, and a single batch of 25 images that takes over two
  minutes outlasts the hold, so the originals could be deleted from another tab while it runs. Each needs someone to
  confirm "Delete every original?" at that moment.
- **Cache warning** (2026-12-03, before the server test): "Delete WebP versions" and "Put the original images back
  now" both delete WebP files that cached pages may still name, and a browser doesn't fall back from a missing one.
  The page now says to purge the page cache afterwards, and that restoring deletes the WebP versions.
