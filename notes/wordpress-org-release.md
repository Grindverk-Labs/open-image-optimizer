# WordPress.org Release Research and Plan

Researched 2026-12-31 against `main` (`8cf0c27`), `origin/release/0.9.14` (`a46a335`), the WordPress.org Plugin
Handbook, and Plugin Check 2.2.0.

Parent plan: `notes/implementation.md`, milestone 10 ("1.0 release: WordPress.org banner, icon and screenshots;
plugin submission; an SVN deploy script; support and FAQ pass; version 1.0.0"). Note: `notes/plans/roadmap.md`
does not exist in the repository; `notes/implementation.md` and `notes/plans/one-point-after-plan.md` were
checked instead.

## Current packaging state

`bin/package` builds scripts (`npm run build`), verifies core 6.6 script handles (`tests/build/script-handles.mjs`),
regenerates `languages/open-optimizer.pot` (`bin/pot`), and zips everything not listed in `.distignore` into
`dist/open-optimizer-<version>.zip` under an `open-optimizer/` folder.

Files currently included in the zip:

| Path | Size | Notes |
|---|---|---|
| `open-optimizer.php`, `uninstall.php` | ~2 KB | Entry point and uninstaller |
| `includes/` | 67 PHP files | All have `ABSPATH` direct-access guards |
| `build/` | 2.30 MB (33 files) | Admin bundles, worker, 7 `.asset.php` files, no `.map` files |
| `build/codecs/` | 1.93 MB (8 `.wasm` files) | Part of `build/` |
| `src/` | 425 KB (89 files) | JS, SCSS, 1 SVG, 1 JSON; no tests or fixtures |
| `languages/open-optimizer.pot` | 67 KB | Translation template |
| `readme.txt` | 46.6 KB (`main`) / ~48 KB (`0.9.14`) | Directory readme |
| `LICENSE` | 17.7 KB | Currently GPLv2 text |
| `package.json` | 1.3 KB | Includes `"private": true`; not excluded by `.distignore` |

`bin/package` verifies that `open-optimizer.php` header `Version:`, `readme.txt` `Stable tag:`, `package.json`,
and `package-lock.json` match. It does not currently verify `OPEN_OPTIMIZER_VERSION`.

## 1. What would fail or delay review

### Likely blockers (fix before submitting)

1. **Slug, Plugin Name, and Text Domain mismatch (`open-optimizer` vs `open-image-optimizer`).**
   - WordPress.org generates the initial plugin slug from `Plugin Name:` (`Open Image Optimizer` becomes
     `open-image-optimizer`). Once approved, the slug cannot be renamed.
   - Our folder, main file (`open-optimizer.php`), zip root (`open-optimizer/`), text domain (`open-optimizer`),
     and `.pot` file all assume the slug `open-optimizer`.
   - WordPress.org expects the folder, main file, and text domain to match the slug. Plugin Check flags a mismatch
     (`textdomain_mismatch`), and WordPress.org language packs (GlotPress) will not load if the text domain differs
     from the slug.
   - Neither `open-optimizer` nor `open-image-optimizer` is currently published in the public directory API (closed
     or reserved slugs are not shown there).
   - **Recommendation:** Keep slug `open-optimizer` (use the one-time slug edit on the submission page before review
     begins, or request it in the review email) while keeping the display name "Open Image Optimizer". This avoids
     renaming the text domain everywhere and lets 0.9.x beta installs update cleanly.

2. **License mismatch with bundled libraries (GPLv2 vs Apache-2.0 and GPLv3).**
   - `open-optimizer.php`, `readme.txt`, and `package.json` declare `GPL-2.0-or-later` / `GPLv2 or later`, and
     `LICENSE` contains the GPLv2 text.
   - The zip bundles `libimagequant` via `libimagequant-wasm` (GPL-3.0-or-later) and `@jsquash/*` plus
     `wasm-feature-detect` (Apache-2.0). Apache-2.0 and GPL-3.0-or-later are compatible with **GPLv3**, not GPLv2.
     `readme.txt` line 210 already notes that distributed copies are covered by GPLv3.
   - Declaring `GPLv2 or later` tells recipients they can redistribute the zip under GPLv2, which the bundled
     libraries do not permit. GPLv3 and Apache-2.0 also require shipping the GPLv3 text and third-party license
     notices.
   - **Recommendation:** Declare `GPLv3 or later` (`GPL-3.0-or-later`, `https://www.gnu.org/licenses/gpl-3.0.html`)
     identically in `open-optimizer.php`, `readme.txt`, and `package.json`. Replace `LICENSE` with GPLv3 and ship a
     third-party notices file covering all bundled packages. WordPress.org accepts `GPLv3 or later`.

3. **Unverifiable build and private repository URL (Guideline 4 and GPLv3 source rules).**
   - `open-optimizer.php` sets `Plugin URI: https://github.com/lonmakes/open-optimizer` (and `bin/pot` points
     `Report-Msgid-Bugs-To` there), but `lonmakes/open-optimizer` is currently private and returns 404 to reviewers.
   - `readme.txt` says the uncompiled JS source is in `src/` and built with `npm run build`. `.distignore` ships
     `src/` and `package.json`, but excludes `webpack.config.js` and `package-lock.json`, so `npm run build` fails
     from the zip alone.
   - Human reviewers check compiled binaries (`build/codecs/*.wasm`, 1.93 MB) against Guideline 4 and "Not permitted
     files". `File_Type_Check` in Plugin Check does not block `.wasm`, but reviewers will expect clear upstream
     source links and exact versions.
   - `readme.txt`'s "Bundled software and licenses" section omits three bundled JS dependencies:
     - `wasm-feature-detect` 1.10.1 (Apache-2.0, imported by `src/codecs/index.js`)
     - `saxes` 6.0.0 (ISC, imported by `src/metadata/xmp.js`)
     - `xmlchars` 2.2.0 (MIT, dependency of `saxes`)
     It also omits the BSD-style Google codec license noted in `@jsquash/png`'s `codec/LICENSE.codec.md`.
   - **Recommendation:** Make the GitHub repo public before submission (or point `Plugin URI` at a public site),
     document exact pinned versions and build steps in `readme.txt`, add the missing bundled libraries to "Bundled
     software and licenses", and either ship `webpack.config.js` + `package-lock.json` alongside `src/` or exclude
     `src/` and `package.json` from the zip once GitHub is public.

4. **Stale Plugin Check run and `set_time_limit( 0 )` finding.**
   - Plugin Check was last run on 0.9.0 (Plugin Check 2.1.0, 2026-11-06). Plugin Check is now 2.2.0, with new
     checks including `React_Usage_Check` (React 19 compatibility) and `Menu_Image_Icon_Check`.
   - Code added after 0.9.0 calls `set_time_limit( 0 )` in `includes/Install/Uninstaller.php` (lines 45 and 171)
     without a suppression or justification. Plugin Check's `plugin-review` ruleset (`Squiz.PHP.DiscouragedFunctions`)
     flags `set_time_limit`.
   - **Recommendation:** Install Plugin Check 2.2.0 on a throwaway `bin/compat` site and run
     `wp plugin check --categories=plugin_repo` (plus the full check set) against an unpacked `bin/package` zip.
     Fix every error and review all 103 `phpcs:ignore` / 15 `phpcs:disable` lines (human reviewers inspect
     suppressions around direct filesystem calls and SQL).

### Likely delays or cleanup items

5. **`readme.txt` file size (~46.6 KB on `main`, ~48 KB on `release/0.9.14`).**
   - WordPress.org's readme handbook warns that files over 10 KB may cause errors and recommends keeping only recent
     releases in `== Changelog ==` and moving older entries to `changelog.txt`.
   - Checked against Plugin Check's `Parser.php` word-truncation limits:
     - `Description` (173 words) + `Known compatibility issues` (1,205 words) + `Bundled software and licenses`
       (110 words) = 1,488 words. The parser merges custom sections into `Description` and truncates at 2,500 words.
     - `Frequently Asked Questions`: 2,628 words (limit: 5,000 words).
     - `Changelog`: 3,376 words on `main` (~20 KB alone; limit: 5,000 words).
     - Short description: 134 characters (limit: 150). Upgrade notices: 110 to 235 characters (limit: 300).
   - **Recommendation:** Move pre-1.0 changelog entries into `changelog.txt` (or start `== Changelog ==` cleanly at
     1.0.0) to cut ~20 KB immediately.

6. **Two-letter database table prefix (`oo_`).**
   - Options, hooks, post meta, capabilities, REST routes, constants, and script handles all use `open_optimizer` or
     `OPEN_OPTIMIZER_`. Only the five custom tables in `includes/Install/Installer.php` use `oo_` (`oo_jobs`,
     `oo_job_items`, `oo_log`, `oo_bulk_runs`, `oo_bulk_items`).
   - WordPress.org's Common Issues guide warns against 2- or 3-letter prefixes.
   - **Recommendation:** Decide before 1.0 whether to rename the tables to `open_optimizer_*` (with a migration step
     in `Migrations.php`) or keep `oo_*` unless a reviewer asks.

7. **Minor header and packaging checks.**
   - `open-optimizer.php`'s `Description:` header is 157 characters; the Header Requirements guide recommends fewer
     than 140 characters.
   - `open-optimizer.php` lists `Author: lonmakes` (no `Author URI`), while `readme.txt` lists
     `Contributors: lonkoenig` (confirmed valid WordPress.org username; `lonmakes` does not exist on WordPress.org).
     This is allowed since `Author` is a display name, but confirm both and whether to add `Author URI`.
   - Extend `bin/package` to verify `OPEN_OPTIMIZER_VERSION` matches the plugin header `Version:`.

## 2. What is missing

### WordPress.org directory assets

All directory images go in the top-level SVN `/assets/` folder (never in `trunk/`, `tags/`, or the release zip).
Keep source copies in `.wordpress-org/` in git and add `/.wordpress-org` to `.distignore`.

| Asset | Required filenames | Optional filenames | Max size | Notes |
|---|---|---|---|---|
| Icon | `icon-128x128.(png\|jpg)` and `icon-256x256.(png\|jpg)` | `icon.svg` | 1 MB | If `icon.svg` is provided, PNG fallback is required. Without an icon, WordPress.org generates a placeholder. |
| Banner | `banner-772x250.(png\|jpg)` | `banner-1544x500.(png\|jpg)`, `-rtl` or locale variants | 4 MB | High-DPI `1544x500` cannot be used without `772x250`. Avoid text placement that breaks in RTL layouts. |
| Screenshots | `screenshot-1.(png\|jpg)`, `screenshot-2.(png\|jpg)`, ... | Locale variants (e.g. `screenshot-1-de.png`) | 10 MB each | Lowercase filenames only. Every screenshot needs a matching numbered caption in `== Screenshots ==` in `readme.txt`. |

Suggested screenshots: Settings screen, Media Library / Optimization panel, Before/after Compare modal, Bulk
Optimize progress, Optimization Log.

Every image committed to SVN must carry `svn:mime-type` (`image/png`, `image/jpeg`, or `image/svg+xml`) so clicking
it on WordPress.org displays it instead of triggering a download.

### Account, submission, and optional extras

- **First-time manual submission:** Upload the release zip at `https://wordpress.org/plugins/developers/add/` (or
  via the WordPress.org MCP server). Manual review takes roughly 1 to 10 business days (up to 14). SVN access
  (`https://plugins.svn.wordpress.org/<slug>/`) is provisioned only after approval.
- **WordPress.org account (`lonkoenig`):**
  - Generate an SVN-specific password at `https://profiles.wordpress.org/me/profile/edit/group/3/?screen=svn-password`.
  - Confirm 2FA is active and the account email reaches you directly (no shared inbox or ticket auto-responder).
  - Remember SVN usernames are case-sensitive.
- **Public source repository:** Make `lonmakes/open-optimizer` public (or host source/docs at a public URL) before
  submission.
- **Optional Playground Live Preview:** Add `.wordpress-org/blueprints/blueprint.json` (deployed to SVN
  `assets/blueprints/blueprint.json`) and set previews to public in the plugin's Advanced view on WordPress.org.
  Test whether Web Workers and WASM codecs run cleanly in WordPress Playground before enabling.

## 3. Release flow from tag to wordpress.org

Keep all development, `bin/check`, compatibility and upgrade tests, Plugin Check, and zip testing local so PRs and
branch pushes spend zero GitHub Actions minutes.

### Deploy options

- **Option A (Recommended): Tag-only GitHub Action deploy**
  - Add `.github/workflows/deploy-wporg.yml`, triggered only on `push: tags: ['v*']`.
  - Store `SVN_USERNAME` (`lonkoenig`) and `SVN_PASSWORD` (the SVN-specific password) as repository secrets.
  - Steps: check out the tag, verify the tag matches `open-optimizer.php` header `Version:`, `OPEN_OPTIMIZER_VERSION`,
    and `readme.txt` `Stable tag:`, run `npm ci && npm run build && node tests/build/script-handles.mjs`, then run
    `10up/action-wordpress-plugin-deploy@2.3.0` (pinned by commit SHA).
  - That action uses `.distignore` to populate `trunk/`, syncs `.wordpress-org/` to `assets/` with `svn:mime-type`
    properties, runs `svn cp trunk tags/<version>`, and pushes a single SVN commit (complying with Guideline 14).
  - **Minutes cost:** Free (unlimited) once `lonmakes/open-optimizer` is public; while private, roughly 1 to 2
    minutes per release (out of GitHub Free's 2,000 min/month quota).
  - Optional: add a manual-only (`workflow_dispatch`) workflow using `10up/action-wordpress-plugin-asset-update` for
    readme-only or screenshot-only updates (such as `Tested up to` bumps) without creating a new version tag.

- **Option B: Local SVN deploy script (`bin/deploy-wporg`)**
  - `svn` 1.14.5 is already installed locally (`/usr/local/bin/svn`).
  - A local script checks out a shallow copy of `https://plugins.svn.wordpress.org/<slug>/`, refuses if the working
    tree is dirty or `tags/<version>` already exists, verifies the git tag matches the versions, unpacks the already
    tested `dist/open-optimizer-<version>.zip` into `trunk/` with `rsync --delete`, syncs `.wordpress-org/` to
    `assets/` with `svn:mime-type`, runs `svn cp trunk tags/<version>`, prints `svn status` for confirmation, and
    commits in one SVN revision.
  - Zero GitHub minutes and ships the exact tested zip; runs only from a maintainer's machine.

### End-to-end release sequence

1. Branch `release/x.y.z` off `main`. Bump `open-optimizer.php` (header + `OPEN_OPTIMIZER_VERSION`), `readme.txt`
   (`Stable tag`, changelog, and `== Upgrade Notice ==` when data migrates), `package.json`, and `package-lock.json`.
2. Run `bin/package` locally to build scripts, verify handles, update `languages/open-optimizer.pot`, and produce
   `dist/open-optimizer-x.y.z.zip`.
3. Run local checks: `bin/check`, upgrade and restore test from the oldest supported zip on a `bin/compat` site,
   and Plugin Check 2.2.0 (`wp plugin check`) on the unpacked zip on a `bin/compat` site.
4. Test the zip on your servers and confirm finished migrations in Site Health.
5. Open the release PR (recording upgrade test results), merge to `main`, and delete `release/x.y.z`.
6. Tag `vx.y.z` on `main` and push the tag. Create the GitHub Release with the zip and its SHA-256 checksum.
7. Publish to WordPress.org SVN (automatically via Option A on tag push, or by running `bin/deploy-wporg vx.y.z`
   under Option B).
8. Complete post-commit WordPress.org steps:
   - **Release Confirmation (opt-in):** if enabled, confirm the release via the emailed link on
     `https://wordpress.org/plugins/developers/releases/`. Note that once confirmed, files inside `tags/x.y.z/`
     cannot be modified, including `readme.txt` (`Tested up to` changes require a new tag or leaving confirmation off).
   - **Automated Security Review cooldown (introduced June/September 2026):** every release waits in a cooldown
     while WordPress.org runs automated AI and Jetpack Scan checks before publishing to the update API. No email
     means it passed. If blocked, committers receive an email with file/line findings; resolving a block normally
     means fixing the finding and tagging a new version.

## 4. Decisions (approved 2026-12-31)

Repo moved to `https://github.com/Grindverk-Labs/open-image-optimizer` (currently private; will be made public before
WordPress.org submission).

| # | Topic | Decision |
|---|---|---|
| Q1 | Plugin slug | Confirmed: use longer form `open-image-optimizer` (folder, main file `open-image-optimizer.php`, zip name, text domain, `.pot` file). Existing `open_optimizer_*` options, post meta, hooks, constants, and `OpenOptimizer\` namespace stay as-is. |
| Q2 | Declared license | Confirmed: update `open-image-optimizer.php`, `readme.txt`, `package.json`, `composer.json`, and `LICENSE` to `GPL-3.0-or-later` (`GPLv3 or later`, `https://www.gnu.org/licenses/gpl-3.0.html`), and include third-party license notices. |
| Q3 | Repo visibility and `src/` in zip | Confirmed: repo will be public before submission; drop `src/` and `package.json` from the zip, and point `readme.txt` to `https://github.com/Grindverk-Labs/open-image-optimizer` for the uncompiled JS source and build steps (Guideline 4) as well as older changelog history. |
| Q4 | Table prefix | Confirmed: rename the 5 custom tables to `opimop_` (`opimop_jobs`, `opimop_job_items`, `opimop_log`, `opimop_bulk_runs`, `opimop_bulk_items`) with a numbered migration step in `Migrations.php` and upgrade/restore tests from 0.9.9. |
| Q5 | `readme.txt` size and PHP header | Move 0.9.x changelog entries out of `readme.txt` into `changelog.txt` and shorten `open-image-optimizer.php` `Description:` under 140 characters. |
| Q6 | Deploy method | Deploy on GitHub Release creation (`on: release: types: [published]`, skipping drafts and prereleases) via GitHub Action (`10up/action-wordpress-plugin-deploy@2.3.0`, pinned by SHA). Keep all builds, checks, and tests local. |
| Q7 | Author and Plugin URI | Leave `Author: lonmakes` and `Contributors: lonkoenig` as-is for now. Update `Plugin URI`, `bin/pot`, and `composer.json` to `Grindverk-Labs/open-image-optimizer`. |
| Q8 | Directory assets | Store assets in `.wordpress-org/` at repo root (excluded by `.distignore`) and sync to SVN `/assets/` on release. Add matching `== Screenshots ==` captions to `readme.txt`. |

## 5. Outcome (`chore/wporg-prep`, 2026-12-31)

Implemented on `chore/wporg-prep` in worktree `/Users/Shared/work/tuts/ai-ex/wt-wporg`:

- Renamed `.wordpress-org/open-image-optimizer-banner.png` to `banner-1544x500.png` and generated `banner-772x250.png`. Added `/.wordpress-org`, `/src`, and `/package.json` to `.distignore`.
- Switched license declarations to `GPL-3.0-or-later` (`GPLv3 or later`, `https://www.gnu.org/licenses/gpl-3.0.html`), replaced `LICENSE` with verbatim GNU GPLv3, added `THIRD-PARTY-LICENSES.txt`, and documented all bundled packages (including `wasm-feature-detect`, `saxes`, `xmlchars`, and `@jsquash/png`'s codec license) plus the GitHub source/build instructions in `readme.txt`.
- Updated repository URLs to `Grindverk-Labs/open-image-optimizer`, moved 0.9.0 through 0.9.13 changelog entries into `changelog.txt`, added `== Screenshots ==` for `screenshot-1.png`, trimmed `open-image-optimizer.php`'s `Description:` to 134 characters, and added an `OPEN_OPTIMIZER_VERSION` check to `bin/package`.
- Added `.github/workflows/deploy-wporg.yml` (runs on published non-prerelease GitHub Releases only, pinned action SHAs, builds scripts, verifies versions, deploys to WordPress.org SVN with `10up/action-wordpress-plugin-deploy@2.3.0`) and updated `AGENTS.md`.
- Renamed the plugin slug, main file (`open-image-optimizer.php`), zip folder/archive, `.pot` file (`languages/open-image-optimizer.pot`), and all PHP/JS text domains to `open-image-optimizer`, while keeping `bin/compat upgrade` compatible with older `open-optimizer-0.9.x.zip` archives.
- Renamed the five custom tables from `oo_*` to `opimop_*` (`opimop_jobs`, `opimop_job_items`, `opimop_log`, `opimop_bulk_runs`, `opimop_bulk_items`) with migration step 15 (`Installer::SCHEMA_VERSION = 15`), keeping steps 9 to 11 compatible with sites upgrading from 0.9.9, plus PHPUnit tests and `notes/upgrades.md`.
- Plugin Check 2.2.0 against the unpacked 1.0 MB `dist/open-image-optimizer-0.9.14.zip` on a throwaway WordPress 7.2 `bin/compat` site: 0 errors in `--categories=plugin_repo` and 0 errors in the full check set after documenting `set_time_limit( 0 )` in `Uninstaller.php` and `suppress_filters => true` in `BulkRepository.php`; 60 `PluginCheck.Security.DirectDB.UnescapedDBParameter` warnings remain on `$wpdb->prefix` table-name variables (same category recorded in `notes/stage-7.md`).

## References checked (2026-12-31)

- Detailed Plugin Guidelines (updated 2026-03-11): `https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/`
- Common Issues (updated 2026-03-20): `https://developer.wordpress.org/plugins/wordpress-org/common-issues/`
- Header Requirements (updated 2026-03-11): `https://developer.wordpress.org/plugins/the-basics/header-requirements/`
- Plugin Readmes (updated 2026-03-11): `https://developer.wordpress.org/plugins/wordpress-org/how-your-readme-txt-works/`
- Readme Standard: `https://wordpress.org/plugins/readme.txt`
- Plugin Assets (updated 2025-01-31): `https://developer.wordpress.org/plugins/wordpress-org/plugin-assets/`
- Using Subversion (updated 2025-03-26): `https://developer.wordpress.org/plugins/wordpress-org/how-to-use-subversion/`
- Subversion Access / SVN Passwords (updated 2026-08-25): `https://make.wordpress.org/meta/handbook/tutorials-guides/svn-access/`
- Release Confirmation Emails (updated 2022-11-01): `https://developer.wordpress.org/plugins/wordpress-org/release-confirmation-emails/`
- Automated Security Review (published 2026-09-09): `https://developer.wordpress.org/plugins/wordpress-org/automated-security-review/`
- Previews and Blueprints (updated 2026-11-03): `https://developer.wordpress.org/plugins/wordpress-org/previews-and-blueprints/`
- Plugin Review Checklist (updated 2026-10-14): `https://make.wordpress.org/plugins/handbook/performing-reviews/review-checklist/`
- Plugin Check (PCP) 2.2.0 (updated 2026-11-06): `https://wordpress.org/plugins/plugin-check/` and `https://github.com/WordPress/plugin-check`
- 10up WordPress.org Plugin Deploy Action 2.3.0: `https://github.com/10up/action-wordpress-plugin-deploy`
