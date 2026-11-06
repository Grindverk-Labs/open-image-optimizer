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
- **Stage 8:** server-side optimization.
