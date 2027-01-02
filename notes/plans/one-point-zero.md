# Plan to 1.0: perceptual target, then UI and messages

Status: merged 2027-01-01 (PR #157). Phase 0 is done. Step 1.1 is done: the search, the
three levels and the default are approved. Step 1.2 is built, and nothing uses it until step 1.3.

Goal: you choose how good images should look, and the plugin finds the smallest file that gets there, image by image,
in the browser. Then every screen, message and the readme are reworked around that. AVIF stays after 1.0.

## Decided (maintainer, 2026-12-31)

- Perceptual target replaces the quality settings. Three named levels take the place of the 1 to 100 sliders, for every
  site and every lossy format. There is no fixed-number mode: nobody uses the plugin yet except on test servers.
- The name is final: Open Image Optimizer, slug `open-image-optimizer`. It says what the plugin does, and the longer
  form avoids conflicts.
- The UI phase may merge, move or drop screens, not only reword them.
- From step 1.1 (2027-01-01): build the search, with SSIMULACRA2. The levels say how much loss is acceptable: nearly no
  visible loss (the default), detectable, slightly blurry. Large images go clearly lower than thumbnails.
- The size limit is now: smaller in total than today at the default level, and no file more than 7 points under its
  target. It replaces "smaller at equal or better scores".
- WordPress.org submission happens after phase 1, so the review wait overlaps with phase 2.

## Phase 0: start clean (done 2026-12-31)

- `main` pulled into the dev checkout and built, and the renamed plugin activated on oio.local. Migration step 15 ran
  there: schema 15, and all five tables kept their row counts.
- The dev site's guard against deleting the checkout (a must-use plugin outside the repo) looked for the old folder
  name, so it no longer worked. It now checks the current folder name.
- This plan and `roadmap.md` committed: perceptual target moved from 1.1 to 1.0.

## Phase 1: perceptual target

**1.1 Measure first, ship nothing.** A script and a short findings note, on the sample photos and real thumbnails.
Measured 2027-01-01: see [the findings](../measurements/perceptual/findings.md).

- Metric: SSIMULACRA2 is the first choice. It follows human judgment better than plain SSIM, which our November 2026
  measurements called crude. Plain SSIM is the fallback.
- Supply: the npm builds found are weak. `bytecut-ssimulacra2` is 0.1.0, for Node, with no repository listed.
  `calc-s2-rust` dates from 2022. We probably build our own WebAssembly from the original source, with a pinned
  toolchain and published build steps, since WordPress.org wants readable source for compiled files.
- Time and memory: compare measuring the whole image with measuring a few sample areas of it. Sampling should keep
  both almost flat for large photos. Check how far the sampled score is from the full one.
- Browsers: Chrome, Firefox and Safari. Safari already runs the codecs 20 to 30 times slower.
- Proposed limits to go on: a bulk run takes at most twice as long as now in Chrome and Firefox, a 24 MP photo causes
  no new failures, and total size is smaller than today's at equal or better scores.
- **Stop here for approval:** metric, limits, and the score behind each level. If the limits fail, we choose between
  plain SSIM and three levels that each stand for fixed numbers, with the real search after 1.0.

**1.2 The search, in the worker.** Built: see [the findings](../measurements/perceptual/findings.md), "What was built".

- `src/worker/search.js` tries a quality, scores the result and corrects it, for JPEG, lossy WebP and WebP versions.
  `src/worker/levels.js` holds what each level means, including how much lower large images go.
- The worker uses it when it gets a `level` instead of quality numbers. The server sends one from step 1.3 on.
- Lossless files stay lossless. For lossy PNG, each level sets the quality its encoder already aims for.
- A lowest and highest quality bound the search. If the target can't be reached, it keeps the best it got. If scoring
  fails, it uses the quality that suits most images and the log says so. An image never fails because of the search.
- Changed from the plan: an image's small files are now optimized first, as the large ones start from their result.

**1.3 Settings and stored data.** One level replaces the three stored quality numbers.

- Migration step 16 removes the numbers and sets every site to the default level, nearly no visible loss.
- `JobService::settings_hash()` covers the level's target instead of a number. So after the update, the next bulk run
  optimizes existing JPEG and lossy WebP files again, from their originals. That is intended, and the release notes say
  so. Files without a kept original stay as they are.
- The quality found goes in the `quality` field that records already have.
- The `open_optimizer_settings` filter and the `/jobs/{id}/quality` route change from numbers to a level. No aliases.
- Raise `REST_PROTOCOL`. Run the upgrade and restore test from the 0.9.9 zip.

**1.4 Showing it.** Settings, Bulk Optimize, the image panel, the compare view and the log.

- Compare opens on the site's level. Its quality slider becomes the same three levels, for that image only. The quality
  found is shown as information, not as a control.
- Keep the wording plain but provisional: phase 2 rewrites it.

**1.5 Release 0.10.0 to testers**, with a before and after table of sizes, scores and times on the sample photos.
Claim only what it shows. Don't claim to be first: Image Quality Control by Still BE (about 400 installs) already
does this with SSIM on the server, as a beta that is off by default. Ours runs in the browser, without server load.

## Submission, between the phases

- Check what in `notes/` and the git history can be public, then make the repo public.
- Check the name again just before submitting. Closed and reserved slugs don't show in the directory, so only the
  review settles it. Search outside WordPress.org too, for products with the same name.
- Run Plugin Check on the 0.10.0 zip and submit it. Don't publish a GitHub Release that isn't marked prerelease until
  1.0 is ready: that is what triggers the WordPress.org deploy.

## Phase 2: UI, messages and readme

**2.1 Review what exists.** No new features from here. Walk each persona in `audience.md` through first setup, one
image, a whole library, something going wrong, and undoing it. Screenshot every state and list every message.

**2.2 Propose a structure.** What each of the five screens is for, what merges or moves, and what a non-technical user
never needs to see. Two options with sketches. **Stop here for approval.**

**2.3 Agree on the words.** One short word list and style guide, then a table of every message, old and new, for
approval before code. It settles the open points in `review-rc.md` section 4: "restore" or "put back", contractions,
apostrophes. Every error says what happened, whether the images are safe, and what to do next.

**2.4 Build it, one screen per PR.** Settings first, then the image panel and compare, Bulk, Queue and Log, Tools.
Keyboard, screen reader, narrow screen and right-to-left checks each time. Hook and route renames happen here, last
chance before 1.0.

**2.5 Readme and directory page.** Lead with the perceptual target. Aim for about 10 KB (now 47 KB, mostly FAQ and
compatibility). Move the detail to `docs/`. Retake the screenshots.

**2.6 Beta, then 1.0.** Invite outside testers to the release candidate, ideally one per persona. Fix what they find,
then follow the release steps in `notes/wordpress-org-release.md`.

## Main risks

- **Time:** several trial encodes per file. Sampling is the answer, and step 1.1 proves it or stops us.
- **A wrong "looks the same":** faces, text and flat graphics can fool a metric. The sample set must include them, and
  the maintainer looks at the worst-scoring results before the levels are fixed.
- **Scope growth in phase 2:** the two approval stops, and no new features after 0.10.0.
