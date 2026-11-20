# Feedback batch 2: what deleting the plugin removes

Source: `testing_02.md`: "When the plugin is deleted: We should communicate that without any of these options
checked, deleting will keep all the settings and files. This will allow it to be easily re-enabled, but will take up
space".

Branch `feat/deletion-summary` off `main`, one commit per step, PR into `main`.

## What is there now

The "When the plugin is deleted" card on Settings › Image Optimizer says "By default everything is kept, so
reinstalling the plugin carries on where it left off. Deactivating never removes anything. These choices apply to
this site only." above four boxes (settings, log, queue and bulk run history, originals). Nothing says what the
current choices add up to, or that kept originals still take disk space.

## Decisions (approved 2026-11-20)

1. The text above the boxes becomes "Choose what deleting the plugin also removes. Deactivating never removes
   anything. These choices apply to this site only."
2. A line below the boxes spells out the current choices and changes as they are checked:
   - None: "Nothing is checked, so deleting the plugin keeps all its data. Reinstalling carries on where it left
     off, but the originals keep using 12 MB on the server."
   - Some: "Deleting the plugin removes the log and the originals, and keeps the settings and the queue history."
   - All: "Deleting the plugin removes all its data. Optimized images stay in the Media Library."
3. The size is the one the Originals card already loads. Without originals (or before the size is known) the
   sentence about space is left out.
4. The readme FAQ "What happens when I delete the plugin?" says the same. WordPress's own delete confirmation on the
   Plugins screen can't be changed, and no link is added there.

## Steps (one commit each)

1. This plan.
2. The summary and the new intro on the card; Vitest for every case, E2E on the card.
3. Readme FAQ.
4. Outcome.

## Verification

`bin/check` before every commit.
