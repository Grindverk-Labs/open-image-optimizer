# Open Image Optimizer: remove the metadata settings before 1.0

Hand-off plan for one PR in this repository. Read `AGENTS.md` first; its rules apply to every step.

## Goal
Remove the Metadata card and its saved settings. The plugin keeps carrying rights, orientation, color and HDR data into optimized files exactly as its defaults do today, and still removes GPS and the rest.

## Decided by the maintainer
- "Keep all metadata" and the other choices remain available only in code, through the `open_optimizer_settings` filter.
- The log keeps its per-file list of metadata kept, removed and not keepable. Only the "Metadata: kept rights, layout and color" line in the settings column goes, because it now says the same on nearly every record.
- Editing, storing and showing rights belongs to the future Image Rights plugin. Nothing for it is built here.
- PR #130 is closed; ignore it and its branch.

## Where to work
- Worktree `/Users/Shared/work/tuts/ai-ex/wt-metadata`, branch `investigate/lean-metadata`, cut from `main` at 17c08a2. Rebase if `main` has moved.
- Set up once: `source /Users/Shared/work/tuts/ai-ex/site/app/.envrc`, load nvm, `nvm use`, `composer install`, `npm ci`.
- Don't edit the main checkout: it is the live dev site's plugin folder. Never run this worktree's e2e on the dev site.
- `notes/lean-metadata.md` (uncommitted there) holds the findings. **Its section 4, item 2 is wrong; step 4 below replaces it.**

## Rules that are easy to break
- **The settings hash must not change for default sites.** `JobService::settings_hash()` covers `mode`, `keepIcc` and the whole `embedded` list. Don't reorder, add to or rename any of them, or every library is optimized again.
- **Keep the `all`, `strip` and ICC code** in `src/metadata/`. The filter still reaches it.
- **Keep `MetaGuard`** and its default key, `image_meta`.
- Migration steps are never deleted, and no reader accepts an old stored shape.

## Step 1: commit the notes
1. In `notes/lean-metadata.md`, correct section 4, item 2: steps 9 and 12 need no code change (reason in step 4).
2. Copy this plan to `notes/lean-metadata-plan.md` with an empty "Outcome" section, and record deviations there.

## Step 2: always keep the AI label field
1. `src/metadata/policy.js`, `keyFilter()`: return true for `xmp:Iptc4xmpExt:DigitalSourceType` in every mode, beside `exif:Orientation`. Add it to "Always kept" in the file header.
2. Don't add it to the default keep-list: that would change the hash.
3. `tests/js/metadata/xmp.test.js`: it survives in `keep-list` and `strip`, in element and attribute form. In `policy.test.js` or `write.test.js`: it reaches a WebP made from a JPEG.
4. Files already optimized are not redone, so a label removed earlier stays removed.

## Step 3: remove the card
1. Delete `src/admin/setup/metadata-card.js`.
2. `setup-screen.js`: remove the import, the `<MetadataCard>` element and the `defaults` prop. `index.js`: stop passing `defaults`.
3. `settings-payload.js`: remove `metadata` and the comment about blank keep-list lines.
4. `includes/Admin/Setup.php`: remove `defaults` from `window.openOptimizerSetup`.
5. `tests/js/settings-payload.test.js`: remove `metadata` from the sample, the expected keys and the edits; delete the blank-lines test; drop "a blank line" from the undone-edit test.
6. `tests/e2e/setup.spec.mjs`: delete "Restore defaults says so and keeps focus". Reduce "edits the keep-lists and who can do what" to the capability half. Assert that no "Metadata" heading is on the screen.

## Step 4: stop storing the settings
1. `includes/Settings/Settings.php`:
   - Move the `metadata` array, unchanged and in the same order, from `defaults()` to a new public static `metadata_defaults()`.
   - In `get()`, set `$merged['metadata'] = self::metadata_defaults();` before the filter. `stored()` and `update()` then no longer contain it, because `merge()` ignores unknown keys.
   - In `sanitize()`, remove the metadata lines and the `$keys` closure, which nothing else uses. Fix the "keep lists" remark on `merge()`.
2. `includes/Admin/Diagnostics.php`: compare with `Settings::metadata_defaults()['embedded']`. Keep the Site Health line; it shows when a filter changes something.
3. `JobService::worker_options()` and `MetaGuard` read `Settings::get()` and need no change.
4. `includes/Install/Migrations.php`: add `13 => array( self::class, 'metadata_settings' )`. It reads the raw option, removes the `metadata` key if present, saves through `self::check_write()` and returns true. Skip the write when the key is absent, because `update_option()` returns false for an unchanged value. Follow `bulk_run_columns()` for the unused cursor.
5. `includes/Install/Installer.php`: `SCHEMA_VERSION` 12 to 13. `includes/Plugin.php`: `REST_PROTOCOL` 9 to 10, once for the whole PR.
6. **Leave the code of steps 9 and 12 alone.** They will read the defaults (plus any filter) through `Settings::get()`, which is right:
   - Files made with the defaults match and stay current, even on a site that customized the settings later.
   - Files made with customized settings match nothing, stay out of date, and are redone by the next bulk run. That is intended, since the site is back on the defaults.
   - Only update their comments that say "current metadata settings".

## Step 5: tests for step 4
1. `SettingsTest`:
   - Keep the default checks on `get()`. Read the fixture comparison from `metadata_defaults()`.
   - In `malformed_sections`, use `formats` instead of `metadata`. Delete the malformed-list test and the metadata part of the sanitize test.
   - Add: `metadata` is absent from `stored()` and from the option after `update()`, even when sent; a leftover saved value has no effect; the filter still changes it.
2. `JobServiceTest`: add a test that builds the expected hash by hand (JPEG quality 82, `keep-list`, `keepIcc` true, the list in `tests/fixtures/default-embedded.json`) and compares it with `settings_hash()`. Run it before step 4 as well: it must pass both times.
3. `SettingsControllerTest`: use `quality.webp` for the two "stored, not filtered" tests. Add: `POST /settings` with `metadata` saves and returns none.
4. `MetaGuardTest`: set the keys with an `open_optimizer_settings` filter instead of `Settings::update()`.
5. `MigrationsTest`:
   - The assertions that read `['metadata']['mode']` from the option become "the option has no `metadata`". Those on jobs and log records stay.
   - Rewrite `test_step_9_leaves_hashes_alone_for_the_other_modes`. A site saved as `strip` ends without the setting, its files made with the defaults are current, and its files made with `strip` are not.
   - Step 13: from schema 12 with defaults (hashes unchanged and current), with custom values (removed, other settings kept), with no `metadata` key, run twice, and retried after a failed write.
6. `DiagnosticsTest` already uses the filter and should pass unchanged.
7. `tests/e2e/upgrade.spec.mjs`: replace the `SAVED_MODE` check with "the saved settings have no `metadata`". Its check that nothing is out of date must still pass.

## Step 6: simplify the log line
1. `src/admin/logs/logs-page.js`: remove `METADATA_MODES`, the "Metadata: %s" block in `SettingsCell` and `metadata` in its doc comment. Keep `MetadataCell` and the Metadata column.
2. `includes/Rest/LogsController.php`: remove `metadata` from the record's `settings`. Keep `metadata` on each file. Stored log records don't change.
3. `LogsControllerTest`: assert that the record's settings have no `metadata` and that its files still do.

## Step 7: documentation
1. `readme.txt`:
   - Installation step 2: remove "metadata" from the settings to review.
   - New FAQ, "What happens to copyright, GPS and other metadata?": rights, orientation, color and the AI label stay in the file; GPS, camera details and the rest are removed; WebP can't hold IPTC-only fields; to edit or show credits, use a plugin made for it, such as Image Source Control. Don't mention Image Rights until it exists.
   - Changelog: add an entry under the next version, or ask the maintainer for the number. Cover the removed settings, the filter, the return to the defaults on sites that changed them (the next bulk run redoes those images; metadata already removed comes back only where an original was kept), and the AI label. Don't change the plugin version.
2. `docs/hooks.md`, "Metadata keep-lists and capabilities in code": metadata is now changed only through the filter; capabilities are still settings. Keep the existing example and add `mode` (`keep-list`, `all`, `strip`) and `keep_icc`. Say that changing them makes the next bulk run redo the library.
3. `notes/project-definition.md`: update the Metadata section and the two later mentions of metadata in setup and filters. `notes/upgrades.md`: add step 13.
4. Don't regenerate `languages/*.pot`; `bin/package` does that at release.

## Checks
1. After each step: the narrow check (`bin/check vitest eslint` or `bin/check phpunit phpcs phpstan`). Before the PR: `bin/check php js build`. Read every line and never pipe it through `tail`.
2. e2e on throwaway sites: `bin/compat setup /Users/Shared/work/tuts/ai-ex/compat-metadata`, serve `oldest` in the background with `bin/compat serve`, then `bin/compat test <dir> oldest`. Repeat on `multisite`.
3. Updates: `OO_UPGRADE_FROM=<zip> bin/compat test <dir> oldest upgrade.spec`, with the 0.9.9 and 0.9.12 zips from the main checkout's `dist/`. Pass absolute paths.
4. By hand on a compat site: the settings screen saves without the card, unsaved-changes warnings still work, an expanded log record still lists metadata, and a photo with GPS and copyright loses the first and keeps the second.

## Done when
- No metadata control is on the settings screen, and `open_optimizer_settings` holds no `metadata` after an update or a save.
- A default site updated from 0.9.9 or 0.9.12 has nothing to redo in a bulk run.
- The filter example in `docs/hooks.md` works.
- `grep -rn "metadata-card\|METADATA_MODES\|defaults()\['metadata'\]" src includes tests` finds nothing.
- All the checks above pass, with any skipped one named in the PR.

## Delivery
- One commit per step (steps 4 and 5 together), pushed as you go, with no AI attribution.
- Open a PR into `main` that states the effect on sites with customized settings. Request one Copilot review and handle it with the `pr-feedback` skill.
- Run `bin/check --mark` after pushing; if it refuses, say so in the PR and don't set the status another way.
- Don't merge: only the maintainer does. Destroy the compat sites afterwards with `bin/compat destroy <dir>`.

## Outcome

Implemented on `investigate/lean-metadata` in steps 1 through 7 (steps 4 and 5 in one commit).

Deviations from the plan:

- Step 3 (`tests/e2e/setup.spec.mjs`): also removed the `Keep rights, layout, and color` radio check from `shows defaults and confirms setup`, and placed the check that no `Metadata` heading is rendered there.
- Step 5 (`tests/e2e/upgrade.spec.mjs`): replaced both the pre-update and post-update `SAVED_MODE` checks with `HAS_METADATA` (`yes` before the update, `no` after) so the spec works against both 0.9.9 (`whitelist`) and 0.9.12 (`keep-list`). Also wrapped `versionsOf( before[ id ].state )` in `withoutHash()` because 0.9.12 already stores `settings_hash` on versions.
- Step 7 (`readme.txt`): added the changelog entry under `= 0.9.13 =` (confirmed by the maintainer) without changing the plugin version.
