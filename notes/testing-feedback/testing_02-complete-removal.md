# Feedback batch 2: removing the plugin without a trace

Source: testing the uninstall with everything checked but the originals. Each image's optimization record
(`_open_optimizer` post meta) stayed, and nothing on screen said so. As a site maintainer, the user finds records
left by an unknown plugin annoying, and wants testers to be able to leave no trace.

Branch `feat/complete-removal` off `main`, one commit per step, PR into `main`.

## What is there now

- "When the plugin is deleted" has four boxes: settings, log, queue history, originals. The summary under them and
  the readme FAQ name only those four.
- Each image's record is removed only when all four are checked and every original was deleted. With anything kept,
  the records stay, so a reinstall knows which images are optimized. This is not said anywhere.
- Deleting never puts the original images back. Restore exists per image only (media panel), on the server: it
  overwrites a file only while it is still the one the plugin wrote (the record's checksum), and keeps the
  originals.
- Deleting a plugin is one request (the Plugins screen shows "Deleting…"), and the plugin is deactivated first, so
  no job runs meanwhile. The uninstaller doesn't boot the plugin, so cache purges (Super Page Cache) aren't hooked.

## Decisions (approved 2026-11-22)

1. A fifth box, "Remove each image's optimization records", unchecked by default. Its help says what they are for:
   a reinstall uses them to know which images are optimized, so it doesn't compress them again, and to put their
   originals back. It is always available; with the originals kept (and not put back), the help and the summary
   warn that a reinstall can't restore them. It replaces the "removed with everything else" rule.
2. A sixth box, "Put the original images back", unchecked by default: deleting restores every image that has
   originals before anything is removed. Images optimized while originals were off, and files changed since they
   were optimized, stay as they are, and the help says so.
3. Under it, a "Put the original images back now" button with a progress bar, run from the Settings page in
   batches, so a large library is restored with visible progress before deleting. Deletion then restores what is
   left (usually nothing). Like "Delete originals…", it waits while optimizations are running.
4. "Completely remove Open Image Optimizer" above the six boxes checks or unchecks them all, and is partly checked
   when only some are. Its help: it puts the original images back, then removes everything the plugin added.
5. The summary and the readme FAQ follow the six choices.

## Steps (one commit each)

1. This plan.
2. Uninstall: the `records` and `restore` choices (settings, uninstaller, Site Health info). Deleting with restore
   checked raises the time limit where allowed, hooks the cache purges and restores before removing anything.
   PHPUnit.
3. `POST /originals/restore`: restores the next batch of images that are still optimized and have originals, and
   says how many are left; `GET /originals/usage` gives that count. Refused while jobs are active. PHPUnit.
4. Settings card: the two boxes, "Completely remove", the button with its progress, the summary. Announced: the
   start and end of the restore with its result, and the summary on each change. Vitest for the summary; E2E with
   the restore requests stubbed (site-wide and destructive), including focus and what is spoken.
5. Readme FAQ.
6. Outcome.

## Verification

`bin/check` before every commit; `OO_BROWSERS=all` for the settings spec (admin UI). CheckboxControl's
`indeterminate` is in WordPress 7.1's components; check it on 6.6 with `bin/compat`.

## Outcome

Commits on `feat/complete-removal`: plan, uninstall, REST, the Settings card, readme FAQ, this outcome.

Small choices made while writing, within the decisions:

- **`Originals\RestoreAll`** restores in batches by attachment ID, each image under its lock, as the media panel
  does: 25 images per request from the Settings page, 100 at a time when deleting. It counts images restored, left
  as they were (every file changed since it was optimized) and failed (a file that couldn't be written, or the
  image's lock held elsewhere).
- **The button waits for every running optimization**, like "Delete all originals…", rather than skipping busy
  images.
- **The count of images to put back** comes with the Originals card's usage request (`restorable`), which the
  deletion card now shares. After a run it is the images left or failed, and the button goes when it is 0.
- **Order on the card**: "Completely remove", then "Put the original images back" with its button, then settings,
  log, queue, records and originals, indented under it. The intro now says "Choose what deleting the plugin also
  does."
- **The records warning** shows only when the records go, the originals stay and they aren't put back first.
- **Deleting with "put back" checked** hooks the cache purges (the uninstaller doesn't boot the plugin) and lifts
  the time limit where the host allows.
- **The result text** is in `restore-result.js`, so Vitest can load it (it doesn't read JSX).
- **WordPress 6.6**: its `@wordpress/components` is 28.0.3 (wordpress-develop's 6.6 `package.json`), whose
  CheckboxControl has `indeterminate`; no `bin/compat` run was needed.

Tests: PHPUnit for the uninstaller (records by their own choice, putting back before removing, putting back alone),
`RestoreAll` (batches and cursor, an image changed since, a held lock) and the REST route (admin only, refused while
a job runs, the count); Vitest for the summary and the result text; `setup.spec.mjs` for "Completely remove" (partly
checked, all, saved, none), the button's progress, focus and exact speech with the restore requests stubbed, and an
error. The setup spec passed in Firefox and WebKit.
