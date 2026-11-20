# Feedback batch 2: "originals" wording, the originals folder, and Replace files

Source: `testing_02.md`, three items:

- ""Original Copies" feels like an oxymoron. We should refer to original images as originals." and ""Original
  copies use 0 kB." -> "Original images currently use..."".
- The originals folder text on Settings ("Stored in a folder with a random name in the uploads folder. To keep
  them outside the web root, move everything in ... Copies left in the old folder are no longer found."): "It
  looks like the plugin has set up this folder? Or is this instructions that I, the site admin need to follow?"
- "In the preview, there is a "Replace files" button. Since files is plural, it is unclear what will happen if I
  press it."

Branch `feat/originals-wording` off `main`, one commit per step, PR into `main`.

## Decisions (approved 2026-11-19)

1. "Original copy/copies" becomes "original/originals" on every screen and in Site Health: "Delete originals…",
   "the original of this file is missing", "Originals left in the old folder are no longer found", "the originals
   folder". The storage line is "Original images currently use 12 MB."
2. The Settings card is "Originals", its toggle "Keep originals". Its explanation is reworded where "copy" was
   literally accurate: the plugin "can keep the original file exactly as it was"; "Originals take as much disk
   space as the files they replace."
3. The folder text is a status, then the instructions marked optional:
   - Default folder: "The plugin made this folder for them in the uploads folder, with a random name: <path>."
     Constant or filter: "They are kept in the folder set by ... ."
   - From the privacy check: "It can't be downloaded from the web." (protected), or "The plugin could not check
     whether it can be downloaded from the web." (unknown). When it can be downloaded, the red notice says so
     and the status sentence is left out.
   - "Optional: to keep originals outside the web root, move everything in ... Originals left in the old folder
     are no longer found." Not marked optional when the folder can be downloaded (the notice points to it).
4. "Replace files" becomes "Optimize this image"; the left-behind preview text says "without Optimize or Cancel".
5. The readme and `docs/hooks.md` follow, except changelog entries of released versions. Code comments and
   identifiers stay (the identifiers already say "originals").

Not changed: "Copy site info to clipboard" (core's button), "Browsers keep their own copies" (the browser cache),
the GPL note about copies of the plugin.

## Steps (one commit each)

1. This plan.
2. "Originals" on every screen and in Site Health; tests follow.
3. The originals folder status on Settings; E2E for the default folder and the filter.
4. "Optimize this image" in the preview; E2E.
5. Readme and `docs/hooks.md`.
6. Outcome.

## Verification

`bin/check` before every commit.

## Outcome

Commits on `feat/originals-wording`: plan, "originals" on every screen and in Site Health, the originals folder
status, "Optimize this image", readme and hooks.md, this outcome.

Small choices made while writing, within the decisions:

- **"Optional:" is a label before a full sentence** ("Optional: To keep originals outside the web root, ..."), so
  the move instructions are one string whether or not they are optional. The decision's preview had a lowercase
  "to".
- **Bulk Optimize names the setting**: "“Keep originals” is off (Settings › Image Optimizer), so this run keeps
  none." ("Originals are off" read oddly.)
- **"Delete every original? Optimized images stay, but they can no longer be restored or optimized again."**
  (was "their originals can no longer be restored", which no longer made sense once the noun was "originals").
- **Site Health › Info** labels: "Keep originals", "Originals location", "Originals folder", "Original images
  use", "Last privacy check of the originals", "Originals no image refers to".
- **The privacy status uses the last check's three outcomes**: "It can't be downloaded from the web." covers both
  a denied request and a folder outside the web root.

Still saying "copies", on purpose: "Copy site info to clipboard", the browser cache FAQ, the GPL note, released
changelog entries, and code comments.
