# Stage 7: Release Hardening (Detailed Plan)

Parent plan: `notes/implementation.md`, milestone 7 ("Uninstall choices, multisite verification, i18n, WCAG 2.2 AA
pass, readme.txt with codec source and license notes, Plugin Check plugin, no outbound requests").

## Goal

The plugin can be submitted to WordPress.org: everything the definition promises works, including on the oldest
WordPress it claims (6.6) and on multisite. Deleting it removes exactly what the administrator chose. Every screen is
translatable and meets WCAG 2.2 AA. It makes no outbound requests, and Plugin Check passes. A release zip is built
by one command.

## What the survey found

| Area | Today | Gap |
|---|---|---|
| Uninstall | `uninstall.php` drops tables and settings per the `uninstall` setting, on every site | No screen sets the choices; backups (files, `_open_optimizer_backups` meta, suffix and usage options) are never removed; `_open_optimizer` state meta and cache-notice transients are left; the plugin's classes aren't loaded during uninstall |
| Minimum WordPress | `Requires at least: 6.4` | Every built script depends on the `react-jsx-runtime` handle, which core added in 6.6, so on 6.4 and 6.5 no screen loads. Nothing has run on the minimum version |
| Settings | Processing, Backups, Quality, Metadata (mode, ICC), Logs | The definition asks for the two metadata keep-lists to be editable in the settings UI, and for configurable capability mapping; both exist only as settings and filters |
| Multisite | Per-site tables on network activation and `wp_initialize_site`, per-site uninstall; PHPUnit runs a multisite suite | Never run in a browser on a network; no test covers network activation or uninstall |
| i18n | Strings use the text domain; `wp_set_script_translations` for every script | No `.pot`, no `languages/`; translator comments and plurals not audited |
| Accessibility | axe scans on six e2e specs | Not every screen and state is scanned; keyboard paths, focus after actions and WCAG 2.2 additions (target size, focus not obscured) are unaudited |
| Outbound requests | Only the Site Health loopback calls `wp_remote_get` | Nothing enforces it |
| Release | `readme.txt` with codec licenses | No Plugin Check run, no `.distignore` or zip build, version 0.1.0 "Development scaffold" |

## Decisions

Q4 to Q7 and the version in Q12 were decided 2026-11-05; the rest approved as proposed 2026-11-06.

| # | Case | Proposal |
|---|---|---|
| Q1 | Uninstall choices screen | A **"When the plugin is deleted"** card in Settings › Image Optimizer (managers), with four checkboxes, all off by default: settings, logs, queue and bulk history, backups. The backups box says the originals can't be recovered afterwards. On multisite each site keeps its own choices, and uninstall applies each site's. |
| Q2 | What each choice removes | **Settings:** the settings, activation-redirect and schema options. **Logs:** `oo_log`. **Queue:** the job and bulk tables. **Backups:** each attachment's backup files (from its manifest), the `_open_optimizer_backups` meta, the backup directory if the plugin made it and it's empty, and the suffix and usage options; a directory set by `OPEN_OPTIMIZER_BACKUP_DIR` or the filter loses only the plugin's files. **Always:** the cron event and cache-notice transients. **Only when all four are chosen:** the `_open_optimizer` optimization records and the schema option, so a reinstall that kept anything still knows which files are optimized. |
| Q3 | Uninstall code | `uninstall.php` loads the plugin's autoloader and calls a new `Install\Uninstaller::run()`, so the logic uses `BackupStore` and is tested directly with PHPUnit. |
| Q4 | Minimum WordPress | **Approved 2026-11-05: raise to 6.6.** `Requires at least: 6.6` in the plugin header, `readme.txt` and `notes/project-definition.md`; 6.4 and 6.5 are about 2.3% of sites (WordPress.org stats, 2026-11-05) and 6.6 or newer about 87%. The build is unchanged. A test fails if any `build/*.asset.php` lists a script handle core 6.6 doesn't register. |
| Q5 | Verifying 6.6 and multisite | **Approved 2026-11-05.** Two throwaway installs in the scratchpad, never committed: WordPress 6.6 single site and the current WordPress as a subdirectory multisite, each with its own Local MySQL database, served by `wp server`. This requires downloading WordPress 6.6 core and creating two databases. A small opt-in Playwright project (`OO_COMPAT_URL`) runs a smoke test on each: setup, an upload optimized in the browser, the Logs page, and on the network a second site with its own settings and queue. |
| Q6 | Metadata keep-lists in Settings | **Approved 2026-11-05.** In the Metadata card, shown while the mode is "Keep rights and layout metadata": two text areas, one key per line, for embedded keys and attachment-meta keys, with "Restore defaults". The existing sanitizer validates them; filters still apply on top. |
| Q7 | Capability mapping in Settings | **Approved 2026-11-05.** An **Access** card (managers) with three fields: who can manage, who can optimize, who can view all logs, each a choice of native capabilities (`manage_options`, `upload_files`, `edit_others_posts`, `publish_posts`, `edit_posts`). Saving refuses a manage capability the saving user lacks, so nobody locks themselves out. The `open_optimizer_capability_map` filter still applies on top. |
| Q8 | i18n | `languages/open-optimizer.pot` generated by `wp i18n make-pot` from the PHP and the built scripts, committed and regenerated at release by the package command. Audit: translator comments on every placeholder, `_n` for counts, no concatenated sentences. A PHPUnit test loads a generated test translation (PHP `.mo` and JS `.json`) for a fake locale and checks a PHP string and a script's strings are translated. |
| Q9 | Accessibility | axe scans for every screen and state (setup, settings with each card, media list and modal panel, compare modal, queue, bulk running and finished, logs expanded, admin-bar widget open). Keyboard-only e2e for optimize, compare, pause/resume and delete-all confirmations. Focus moves to the result or the next control after each action and back after dialogs close. Progress keeps polite live regions. Manual check against the WCAG 2.2 additions (2.4.11 focus not obscured, 2.5.7 dragging, 2.5.8 target size, 3.3.7 redundant entry), recorded in Outcome. |
| Q10 | No outbound requests | PHPUnit: a test runs the plugin's REST and cron paths with `pre_http_request` failing on any request except the loopback probe. Playwright: a shared fixture fails a test when the browser requests any origin but the site. `bin/check` adds a source scan for `wp_remote_`, `curl_`, `fsockopen`, `file_get_contents( 'http` outside the probe. |
| Q11 | Plugin Check | Install the Plugin Check plugin from WordPress.org on the dev site (deactivated when not in use), run `wp plugin check` on the built package, and fix every error and warning or record why one doesn't apply. |
| Q12 | Package and version | `.distignore` and `bin/package`: builds, regenerates the `.pot`, and zips `open-optimizer/` with the main file, `uninstall.php`, `includes/`, `build/`, `languages/`, `src/` (the readme points to it as the JS source), `readme.txt` and `LICENSE`. Version **0.9.0** (approved 2026-11-05) in the header, constant, `package.json` and `Stable tag`, with a real changelog. Screenshots for WordPress.org stay out of this stage. |

## Steps (one commit each)

1. Uninstall: `Uninstaller` (Q2, Q3) and the Settings card (Q1). PHPUnit for each choice and for all four,
   including backups in a custom directory and on multisite; e2e saving the choices.
2. Settings: metadata keep-lists (Q6) and the Access card (Q7). PHPUnit for the lockout guard; e2e editing both.
3. Minimum WordPress 6.6: header, readme, definition, the asset-handle test (Q4).
4. Compatibility installs and the opt-in smoke project (Q5); fixes for what they find; network activation and
   uninstall tests in the multisite PHPUnit suite.
5. i18n: audit, `.pot`, the translation-loading test (Q8).
6. Accessibility pass and its tests (Q9).
7. Outbound-request guards (Q10).
8. Plugin Check, packaging, version, readme and changelog, docs, Outcome (Q11, Q12).

## Verification

- `bin/check` (all), plus `OO_SAMPLE_IMAGES`, plus the opt-in compatibility smoke on the 6.6 and multisite installs.
- `wp plugin check` clean on the zip; the zip installs on a fresh site and passes the smoke test.

## Out of scope

- WordPress.org screenshots, banner and icon.
- **Stage 10:** server-side optimization (stage 8 is beta testing, stage 9 the 1.0 release).

## Outcome (completed 2026-11-06)

Implemented as planned, with these deviations and findings:

- **Commits:** plan `5d22d9a`, steps 1 to 8 `9addacd`, `358ee09`, `16cbc56`, `d1e1fa8`, `64808c8`, `82fe489`,
  `7752e06` and `877ef1e`. The e2e `Show|Hide N files?` locator change (step 5's plural) went into
  step 4's commit with the same file's username fix.
- **Uninstall (Q2):** the schema version option goes when both table groups (queue and logs) are removed, not
  with the settings: it describes the tables. Cache notices are deleted through the options table; with a
  persistent object cache they aren't stored there and expire within a day.
- **Settings (Q6, Q7):** the screen now edits the stored settings, not the filtered ones, so saving it never
  writes values that came from `open_optimizer_settings`; `POST /settings` and `/setup` answer with the stored
  settings. The embedded list shows only in the "Keep rights, layout, and color" mode; the attachment-metadata
  list shows in every mode, since modes concern embedded metadata.
- **Attachment-metadata list (decided 2026-11-06):** it was stored but read nowhere. `Media\MetaGuard` now
  puts listed top-level keys of `_wp_attachment_metadata` back when the plugin's own changes (file-size
  updates on replace and restore, generating missing sizes) lose or alter them, for example through another
  plugin's filter. The dedicated keep-list filters named in `notes/implementation.md`
  (`open_optimizer_embedded_metadata_whitelist`, `open_optimizer_attachment_meta_whitelist`) were dropped;
  `docs/hooks.md` shows how to change the lists with `open_optimizer_settings`.
- **Compatibility sites (Q5):** WP-CLI's `wp server` router doesn't serve a subdirectory multisite's
  `/<site>/wp-...` paths, so `bin/compat` serves through its own router (`bin/compat-router.php`), which also
  denies the backup directories as the dev site's nginx does. Instead of a separate smoke project, the whole e2e
  suite runs on both sites (`bin/compat test`): 63 passed on 6.6, 9 skipped (https-only and opt-in); on the
  multisite 62 passed and 2 failed on usernames, and both passed when rerun after the fix below. Test-only fixes it needed: a site without stored settings,
  `?rest_route=` URLs, multisite usernames (a-z, 0-9), and https-only tests skipped there.
- **Widget bug found on 6.6:** while the runner waited for its first claim, the admin-bar widget hid itself
  and said "Optimization done" although work was queued (the runner reported 0 claimable until a claim
  answered). The dev site's test passed only by clicking first. The runner now reports `counted`, and the
  widget uses the page's summary until then; the test waits for the claim, and fails without the fix.
- **i18n (Q8):** the `%1$s: %2$s` pattern had two meanings and now has a context for each; counts in the Queue
  page and the Logs page's file toggle use plural forms. The template is generated by `bin/pot` from the PHP
  and `build/`, whose paths the language packs' JSON files use.
- **Accessibility (Q9):** none of the five inline confirmations (delete all backups, delete all log records,
  cancel a bulk run, take over a job, delete an image's backups) managed focus: the asking button was replaced,
  so focus fell to the page (2.4.3). `common/confirm-focus.js` moves focus to the safe choice when one opens,
  back to the asking button when it closes, or to a fallback (the usage line, the record count, the panel
  summary) when the action removed that button; the question is the group's description. Pause, Resume and
  Take over on the Bulk and Queue pages swap their buttons, so focus goes to the panel's heading when it was
  lost. `a11y.spec.mjs` scans every screen with the WCAG 2.2 AA tags and checks target size (2.5.8, with the
  spacing exception) in the plugin's areas. Manual review of the 2.2 additions: no dragging anywhere (2.5.7);
  no step asks for information twice (3.3.7); nothing of the plugin's is sticky or overlays focused content
  except the widget panel, which the user opens and Escape closes (2.4.11); no authentication (3.3.8).
- **No outbound requests (Q10):** the PHPUnit bootstrap throws on any HTTP request no test answers, and every
  test passes with it. The e2e `test` (`tests/e2e/test.mjs`) fails a test whose browser context requested
  another origin, apart from WordPress core's gravatar.com and s.w.org; contexts a test creates itself are not
  watched. `bin/check outbound` scans PHP for HTTP functions outside the probe and scripts for literal outside
  addresses.
- **Plugin Check (Q11):** 2.1.0, run on the unpacked release zip on the 6.6 site rather than the dev site
  (deactivated afterwards): no errors; 44 warnings, all `PluginCheck.Security.DirectDB.UnescapedDBParameter`
  in the four repository classes. Each is a table name from `$wpdb->prefix` and a constant, or a fragment
  built with `prepare()` or `intval` (status and ID lists), interpolated into prepared SQL, each with a
  `phpcs:ignore` giving the reason. `%i` placeholders would cover the table names but not the fragments, so
  they are recorded here rather than rewritten.
- **Package (Q12):** `bin/package` checks the header version against the Stable tag, builds, runs the handle
  check, regenerates the template and zips everything not in `.distignore` (917 KB). The zip installed with
  WP-CLI on the 6.6 site passed the settings, log, accessibility and upload specs, and uninstalled correctly
  both keeping everything (default) and removing everything. The worker spec loads a harness from `tests/`,
  which the zip doesn't ship, so it skips there. PHP's built-in server caches resolved paths per worker:
  after swapping a symlinked plugin for a copy, restart `bin/compat serve`.
- **Code review fixes (after step 8):** saving checks the manage capability only when it changes, so a user who
  manages the plugin through `open_optimizer_capability_map` can save; capabilities that aren't names are
  refused (400); `GET /settings` returns the stored settings like saving does. MetaGuard writes slashed values
  (backslashes survived only one level before) and never puts back the keys the plugin's changes write
  (`file`, `width`, `height`, `filesize`, `sizes`, `original_image`). Uninstall no longer recurses on an
  unreadable folder, and in a directory set by the constant or filter removes only the folders deleted backups
  were in. Moving the takeover confirmation between Queue rows keeps focus on the one that opened. The outbound
  scan exempts only the probe's one request.
- **Deferred:** MetaGuard wraps each call site (the size update and the Regenerator), which adds unfiltered
  metadata reads per replaced file. A single guard on the `wp_update_attachment_metadata` filter while the
  plugin writes would cover every write path; left for a later stage, as the cost is a few cached meta reads.
