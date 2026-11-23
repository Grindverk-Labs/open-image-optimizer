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

## Revised after review (approved 2026-11-23)

Copilot's review of PR #47 found that with "put back" and "delete the originals" both checked, an image whose
original couldn't be written back still had its original deleted. Looking at what each combination is for: putting
the originals back and keeping the folder has no use once the plugin is gone (the folder only duplicates uploads),
and the two boxes are one decision about the images. Replaces decisions 2 and 4:

1. The card offers three outcomes as radios (layout B of three sketched): **Keep everything** (the default),
   **Leave no trace** (put the original images back, then remove everything the plugin added) and **Custom**,
   which opens the detailed choices. The preset isn't stored: the card shows the one the saved choices match, or
   Custom.
2. In Custom, the images are one choice of three: leave them optimized and keep the originals, leave them optimized
   and delete the originals, or put the original images back and then delete the originals. Then "Also remove":
   settings, log, queue history, per-image records. Stored as `uninstall.images` (`keep`, `delete`, `restore`)
   beside the four data booleans.
3. "Put the original images back now" shows under Leave no trace, and under the third image choice in Custom.
4. When the images are put back, an image that can't be (a file that can't be written, its lock held) keeps its
   original and its per-image record, even under Leave no trace, so a reinstall can put it back. The rest is
   removed as chosen.
5. An image put back in part (some files changed by another tool since) is its own outcome: the result says so, and
   it still counts as left to put back, as the server counts it.

WordPress 6.6's RadioControl (components 28.0.3) has no per-option description, so the outcomes are a fieldset of
radios with their descriptions linked by `aria-describedby`.

Steps (one commit each): this revision; uninstall (the images choice, failed images kept); partly put back; the
card; readme FAQ; outcome.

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

### After the review

Commits: the revision (b83389f); the presets, the images choice and failed images kept (0df0e68); put back in part
(a1353f4); readme FAQ (b885280); this outcome.

- **Steps merged**: the uninstall change and the card went in one commit, as the settings shape changed under the
  card (its saved keys would have been dropped) and each commit has to pass the checks.
- **Site Health** lists the choices as before, by name: `restore, originals` when the images are put back,
  `originals` when they are deleted, then the data.
- **The descriptions** of Leave no trace and "Put the original images back, then delete the originals" say which
  images stay as they are, and to put them back now on a large library.
- **Choosing Custom** says nothing (it changes nothing); choosing a preset or a choice speaks the summary.
- **Failed images** are kept by ID: `RestoreAll::all()` returns them, `OriginalStore::purge_all()` takes IDs to skip,
  and the records of the same images stay.

Tests: PHPUnit for a failed image at deletion (originals, record and folder kept, the rest removed), an image put
back in part, the images choice's values and Site Health; Vitest for the presets, the summary and the result text;
the settings spec for Custom (saved, spoken), Leave no trace (saved, shown again on reload, Keep everything clears
it), the button under both, and an image put back in part (the button stays, with focus). The settings spec passed
in Firefox and WebKit.

Second review: records stay for every image whose originals are left once they are deleted (a copy that couldn't be
deleted too, not only an image that couldn't be put back) (529e126). Declined: migrating 0.9.3's
`uninstall.originals` (no migrations before 1.0; the fallback keeps the originals).
