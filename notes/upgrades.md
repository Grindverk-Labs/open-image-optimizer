# Upgrades with breaking changes

How the plugin changes what it has stored without losing anything. The sections up to "Release process" describe how
it works now. "The two renames, step by step" is the plan of 2026-12-12 for the first steps, kept as a record, and
"Outcome" says what was built, step by step.

The principle (maintainer, 2026-12-12): updates are handled separately, and the plugin's code carries no
backward-compatibility checks. The code knows only the current shape of its data. Migration steps, kept apart in
one place, bring a site's data to that shape before the plugin does anything else.

## Where things stand

Checked against the code on 2026-12-31. `Installer::SCHEMA_VERSION` is 15, and `Migrations::STEPS` holds steps 9 to 15:

| Step | What it changes | First release with it |
|---|---|---|
| 9 | Metadata mode `whitelist` becomes `keep-list` | 0.9.11 |
| 10 | Bulk run columns `copies_*` become `versions_*` | 0.9.11 |
| 11 | `copies` becomes `versions` in records, jobs and logs | 0.9.11 |
| 12 | A settings hash covers only the settings that change that file or version | 0.9.11 |
| 13 | Metadata settings are no longer stored | 0.9.13 |
| 14 | The hold of a restore under way is an option, no longer a transient | 0.9.14 |
| 15 | Custom tables move from `oo_*` to `opimop_*` | Not released yet |

0.9.9, the oldest release a site can update from, has schema 8 (`Migrations::OLDEST`), and so does 0.9.10.

To add a step: write it in `Migrations.php` under the next number, set `SCHEMA_VERSION` to that number, add its tests to
`tests/php/MigrationsTest.php`, and update this table, "What is stored" and "Outcome".

Good to know:

- `dbDelta()` adds tables, columns and indexes. It never renames or drops a column and never touches rows: that takes a
  step.
- Settings have no version of their own. `Settings::sanitize()` turns an unknown value into the default, which
  hides a rename instead of carrying the user's choice over.
- Updates run per site: on a network, each site updates on its own first admin or REST request, or from WP-Cron.
- Finished jobs, job items and bulk runs are never deleted (only log rows are pruned), so a step that rewrites those
  tables takes longer the more a site has done. Worth fixing on its own.

## What is stored

Everything a breaking change can touch, per site:

| Where | What | Life | Restore depends on it |
|---|---|---|---|
| Option `open_optimizer_settings` | Settings, without the metadata settings (step 13) | Permanent | No |
| Options `open_optimizer_schema_version`, `_originals_suffix`, `_originals_bytes`, `_originals_exposure`, `_activation_redirect` | Bookkeeping | Permanent | Suffix: yes |
| User options `open_optimizer_browser`, `open_optimizer_logs_per_page` | Per user | Permanent | No |
| Options `open_optimizer_migration`, `open_optimizer_catch_up` | Progress of an update, and the uploads to queue after it | Until done | No |
| Option `open_optimizer_restoring` (`RestoreAll::RUNNING`), cache notice transients | Short-lived | Minutes to a day | No |
| Cron `open_optimizer_prune_logs` (daily), `open_optimizer_migrate`, `open_optimizer_catch_up` | Scheduled work | Daily, or until done | No |
| Post meta `_open_optimizer` | `files`, `versions` and `declined` (each entry with its `settings_hash`), `last_job_id` | Permanent | Yes (`files`) |
| Post meta `_open_optimizer_originals` | Originals manifest | Permanent | Yes |
| Table `opimop_jobs` | `options` JSON (worker options, `targets`, `versionsOnly`) | Grows | No |
| Table `opimop_job_items` | `result` JSON (`versions`) | Grows | No |
| Table `opimop_log` | `files` JSON (`versions` per file), `settings` JSON | Pruned by age and count | No |
| Tables `opimop_bulk_runs`, `opimop_bulk_items` | Columns `versions_made`, `versions_saved`; `options` JSON | Grows | No |
| Disk | Originals folder and its layout; `.webp` files beside uploads | Permanent | Yes |

Also part of the contract, though not stored:

- **Derived values.** `JobService::settings_hash()` is the md5 of the worker options that can change a file or version
  (its quality and the metadata options), stored with each of them. A bulk run makes it again when its hash differs from
  the current settings' hash. Renaming a value that is part of the hash changes it, so without a migration the next bulk
  run would optimize the whole library again.
- **The browser protocol.** REST routes and the fields a runner tab sends and reads.
- **Public names.** Hooks, filters, the `OPEN_OPTIMIZER_ORIGINALS_DIR` constant and the REST routes, which other
  code may use.

## Rules

1. **The plugin's code knows only the current shape.** No reader accepts an old key or value, and no writer keeps
   one. Anything that converts old data is a migration step.
2. **Every change to stored data is an explicit, numbered migration step**, in `includes/Install/Migrations.php`.
   Never rely on `sanitize()` defaults.
3. **Steps are idempotent and resumable.** Running a step twice, or after it stopped halfway, gives the same
   result.
4. **The plugin doesn't work on old data.** While a site's steps are pending, the plugin pauses its own work on
   that site (below), so nothing reads or writes the old shape.
5. **Derived values are migrated too.** A step that changes a hash's input rewrites the stored hashes that it
   can prove unchanged in meaning (see step 9). Changing what a hash means is a separate, deliberate decision to
   optimize again, never a side effect.
6. **A newer database than the code is refused, not overwritten.** If the stored schema is ahead (a downgrade), the
   plugin pauses the same way and says why. Downgrading is: restore the database backup, or update again.
7. **Old and new browser code are told apart.** Pages send the REST protocol they were built for
   (`Plugin::REST_PROTOCOL`); a mismatch stops them. The protocol goes up only when what the browser and the
   server exchange changes, so most updates leave open pages working (decided 2026-12-13, instead of the plugin
   version: an overnight bulk run would otherwise stop at every automatic update).
8. **Steps are never deleted** (decided 2026-12-15; the plan first had them deleted with old releases). A site
   updates straight to the latest release from any release since 0.9.9, however many it skipped: WordPress only
   offers the latest one, so nobody is asked to find and install an older one first. `OLDEST` stays 8. A lower
   schema comes only from early test releases, some with the originals under names the plugin no longer knows:
   the plugin pauses there and says so.
9. **What restoring needs is tested from real old releases.** AGENTS.md rule: a change to `_open_optimizer`,
   `_open_optimizer_originals`, the suffix option or the originals folder is tested by updating a site from the
   oldest supported zip and then putting its originals back.

## Mechanism

### Steps

`includes/Install/Migrations.php` holds an ordered list of steps, each keyed by the schema version it brings the
site to. This file is the only place that knows old shapes.

```php
public const STEPS = array(
	9  => array( self::class, 'keep_list' ),
	10 => array( self::class, 'bulk_run_columns' ),
	11 => array( self::class, 'versions' ),
	12 => array( self::class, 'hash_per_format' ),
	13 => array( self::class, 'metadata_settings' ),
	14 => array( self::class, 'restore_hold' ),
	15 => array( self::class, 'table_prefix' ),
);
```

A step takes a cursor (null at first) and returns `true` when done, or the next cursor. A structural step (settings,
`ALTER TABLE`) finishes in one call. A data step works through rows by ID in batches (500 rows, and no more than
about two seconds per request), like `OriginalStore::purge_all()` and `LogRepository::prune()` do today.

`SCHEMA_VERSION` is the highest step number. `dbDelta()` keeps creating tables and columns for the current
shape, and runs after the steps.

### What starts an upgrade

Nothing fires on an update: the plugin notices that the stored schema version is behind the code's. Updating an
active plugin swaps its files and leaves it active. From wp-admin, core reactivates it silently
(`wp-admin/update.php` calls `activate_plugin()` with `$silent = true`), and the `activate_{$plugin}` hook behind
`register_activation_hook()` fires only when not silent. Automatic updates, git, SFTP and `wp plugin update` don't
activate anything. Only deactivating, replacing the files and activating again runs the activation hook.

That last path must not mark old data as converted: `Installer::activate()` runs `install()`, which stores
`SCHEMA_VERSION` only on a site with no schema option yet (a new install). A site that has one keeps it, and its steps
run as on any other request.

### Running them

- `Installer::maybe_upgrade()` runs on `admin_init` and `rest_api_init`, and a single WP-Cron event comes back while
  steps are left. On `init` (every request, front end included), a site with steps left and no event
  scheduled gets one, so sites updated without anyone opening wp-admin (automatic updates, deploys) still finish,
  on the next visit's cron spawn or the next system cron tick. The schema option is autoloaded, so this check
  costs no query. Steps never run inside a visitor's request.
- Only one request migrates at a time: a non-blocking named lock (`Lock::with_key( 'migrate', ... )`). Other
  requests see the pause and go on.
- Progress is the option `open_optimizer_migration`: `{ step, cursor, started_at, last_error }`. The schema
  version moves forward after each finished step, never before; the last one only once the tables have their
  shape, so a request that ends in between leaves the last step to run again.
- A failing step records `last_error`, leaves the version where it was, and is retried by the next request or cron
  run. The admin notice and Site Health Info show the error; Info also shows the schema version. There is no Site
  Health test for it.
- Multisite: per site. A network-activated plugin migrates each site on that site's first request or
  cron run, so a network never upgrades all at once in one request.

### The pause

While a site's stored schema differs from `SCHEMA_VERSION`:

- The plugin's REST routes answer 503 `open_optimizer_updating` ("The image optimizer is finishing an update. Try
  again in a moment."). The gate runs before permission checks, so a failing step's error is not in this answer;
  managers see it in the admin notice and Site Health Info.
- New uploads wait: `UploadHook` doesn't queue them during the pause. When the last step finishes, WP-Cron queues
  the uploads that arrived meanwhile, 50 images per run (`Migrations::catch_up()`, option
  `open_optimizer_catch_up`): images added since an hour before the pause began, without a record. The hour
  covers an upload begun before the pause and finished during it.
- Other plugin work that reads its data waits too: the runner isn't loaded (and Heartbeat gets no summary), Site
  Health Info shows only the version line, the daily log prune skips, and the media panels ask the REST routes
  instead of rendering a status. Three things go on, by design: cleanup when an attachment is deleted (it works by
  attachment ID, and skipping it would leave originals behind), front-end delivery (below), and StaleGuard
  forgetting a size WordPress regenerated (skipping it would keep a record of the old file).
- Front-end delivery needs no special handling (discussed 2026-12-12). It knows only the new shape (rule 1), so an
  attachment a step hasn't reached yet has no versions it can see, and its pages get the JPEG or PNG; a migrated
  one gets its WebP versions. The steps for these renames don't touch files, and delivery checks each version
  file before naming it (`Versions::is_current()`), so no page can point to a missing file. Pages cached during the
  window keep JPEG and PNG addresses until they expire: correct, only larger. A future step that moves or deletes
  files delivery points to is different: delivery must then pause until the step is done.
- A runner already open stops on the 503 and shows the message in its widget; it tries again on its usual
  backoff. Leases expire and items go back to the queue.
- An admin notice, on every admin page and only for users who manage the plugin, says the update is being finished, or
  why it failed. It is shown, not announced: it is progress, and per AGENTS.md only a user's own actions and results
  are spoken.
- Uninstall runs the pending steps first, in the uninstall request (it already raises the time limit), so the
  uninstaller too knows only the current shape.

For the renames below, the pause lasts seconds on a typical site: a settings write, two `ALTER TABLE`s, and one
pass over the plugin's post meta and rows. `tests/perf/large-library.php` measures it on 10,000 attachments.

### Browser and server protocol

- `Plugin::REST_PROTOCOL` numbers what the browser and the server exchange. It goes up with any change to a
  route's request or response shape, or to anything else a page left open sends or reads (AGENTS.md).
- Every admin page sends the protocol it was built for as `X-Open-Optimizer-Protocol` on its requests to the
  plugin's routes (`window.openOptimizerProtocol`, printed by `Assets::enqueue()`).
- The plugin's REST routes compare it with the running protocol. On a mismatch they answer 409
  `open_optimizer_updated`.
- The runner stops on that error. The widget says "The image optimizer was updated. Reload the page to continue.",
  announced once. Its leases expire and the items go back to the queue (within the two-minute lease).
- This is a protocol check, not compatibility code: the server never accepts old field names. A missed bump is
  the one way old pages reach the new server with old shapes; review checks for it.

### Public names

- Before 1.0 (AGENTS.md): rename hooks, filters and routes outright, with a changelog line.
- From 1.0: renames of public names are what this plan can't make go away, because other people's code calls them.
  Either avoid them, or keep the old hook for one release through `apply_filters_deprecated()` and
  `do_action_deprecated()`, then delete it.

## Testing

| Level | What | How |
|---|---|---|
| PHPUnit, per step | Seed the old shape, run the step, check the new one | Fixtures in the migration tests write old-shape meta, rows and settings directly |
| PHPUnit, idempotency | Run every step twice; stop after one batch and resume | Same fixtures |
| PHPUnit, activation | Activating over old data leaves the schema behind and the steps run; a new install starts current | Set the stored schema behind, call `Installer::activate()` |
| PHPUnit, pause | REST answers 503 and uploads wait while steps are pending | Set the stored schema behind |
| PHPUnit, hash | After step 9, files optimized with the current settings keep matching them | Hash captured from 0.9.9 |
| e2e, upgrade | Install the last release on a `bin/compat` site, fill it, update to the build, finish, check | `bin/compat upgrade <dir> <site> <zip>`, then `tests/e2e/upgrade.spec.mjs` |
| e2e, open tab | A runner tab from the old build hits the new server and stops with the reload message | Fake the build header |
| e2e, restore | After the upgrade, put every original back and compare checksums with the uploads | Required by AGENTS.md |
| perf | Pause length on 10,000 attachments | `tests/perf/large-library.php` |

The upgrade fill on the old release creates:

- optimized images with originals and WebP versions;
- one image that was declined a version;
- non-default settings, with `metadata.mode` on its default;
- a finished and a paused bulk run;
- an active job with a leased item;
- log records.

After the update, the test checks that a bulk run with unchanged settings optimizes nothing again.

Only the migration tests know old shapes; the rest of the suite seeds data through the current code. They stay as
long as their steps do (rule 8).

Every released zip stays in `dist/` (not committed) so upgrades can be tested from any supported one.

## Release process

1. Migration steps and their tests land in the same PR as the code that needs the new shape: one change, one
   schema version.
2. The release branch's PR records the upgrade test: from which zip, on which `bin/compat` site, and the restore
   check's result.
3. readme.txt gets an `== Upgrade Notice ==` entry for releases that migrate data: what changes, that the plugin
   pauses briefly while it finishes, and that a backup first is advised.
4. The maintainer updates their own servers from the zip before the PR opens (as today), and checks Site Health
   for a finished migration.

## The two renames, step by step

The plan of 2026-12-12, carried out in 0.9.11. "Outcome" lists where the code differs.

### Step 9: `whitelist` to `keep-list`

1. Settings: if `metadata.mode` is `whitelist`, set it to `keep-list` and save. `sanitize()` knows only
   `keep-list`, `all` and `strip`.
2. Hashes: for each of the two worker option sets the settings can produce (lossy PNG on and off), compute the hash
   the old release stored (the options with `whitelist`) and the new one. Every `files.*.settings_hash` in
   `_open_optimizer` equal to an old hash becomes the matching new hash. Those files were optimized with exactly
   the current settings, so nothing changes in meaning. Any other hash belongs to files optimized with other
   settings, which a bulk run optimizes again in either release, so it is left alone.
3. Active jobs: their `options` say `whitelist`. The step rewrites `metadata.mode` in the options of unfinished
   jobs and bulk runs. Finished ones are history, but rule 1 still applies to anything the code reads: the step
   rewrites them all, in batches.
4. Log records: `settings` JSON with `whitelist` is rewritten in batches, so the log page shows the current name.

### Step 10: bulk run columns

`ALTER TABLE oo_bulk_runs CHANGE copies_made versions_made ...` and the same for `copies_saved`, each guarded by a
check that the old column exists, so the step can run twice. `install()`'s `CREATE TABLE` uses the new names, so
new sites get them directly. REST fields `copiesMade` and `copiesSaved` become `versionsMade` and `versionsSaved`.

### Step 11: `copies` to `versions` in records

| Data | Change |
|---|---|
| `_open_optimizer` post meta | `copies` -> `versions` |
| `oo_log.files` | each file's `copies` -> `versions` |
| `oo_job_items.result` | `copies` -> `versions` |
| `oo_jobs.options` | `copiesOnly` -> `versionsOnly` |

Each batched by ID. Then the code: `Copies` becomes `Versions` and `FileStore`'s copy methods are renamed; the
route `/copies` becomes `/versions`; JS identifiers follow the keys; the runner and the server use `versions`
(rule 7 covers open tabs); and the comments that call originals "copies" say "originals".

### PRs

1. Migration framework, the pause, the build handshake and the upgrade test harness. No renames.
2. Step 9 with the keep-list rename.
3. Steps 10 and 11 with the versions rename, tested from the 0.9.9 zip (`dist/open-optimizer-0.9.9.zip`) with a
   restore afterwards.
4. Separately: prune finished jobs, job items and bulk runs older than the log retention. Not done as of 2026-12-27.

## How long the window lasts

The window runs from the moment the new plugin files are on disk to the moment the site's last step finishes.

| How the update arrives | What starts the steps | Window |
|---|---|---|
| An administrator updates from wp-admin | The next admin page load | Seconds |
| Automatic update, or a deploy (git, SFTP, Composer, `wp plugin update`) | The cron event scheduled on the next request; runs on that visit's cron spawn or the next system cron tick | Until the next visit or cron tick, then seconds |
| `DISABLE_WP_CRON` without a system cron | The next admin or REST request | Until someone opens wp-admin |
| Multisite | Each site on its own, by the rows above | Longer on quiet sites |
| A step keeps failing | Nothing until it is fixed; Site Health says so | Until fixed |

During the window, visitors see JPEG and PNG files for images not migrated yet, runners pause, and uploads wait.

## Decisions (2026-12-12)

1. No WP-CLI command: cron finishes migrations.
2. Upgrades work from 0.9.9, the release on the maintainer's servers. That is the first zip the upgrade test uses.
3. Front-end delivery: no pause needed for these renames (see The pause).
4. Uploads wait during the pause and are queued when it ends.
5. (2026-12-13) Data updates run on their own, with no prompt and no "update complete" notice, as WooCommerce
   (automatic by default since 9.9.0) and Yoast SEO do. Backup advice goes only in readme.txt's Upgrade Notice for
   releases that change stored data (Release process, step 3).

## Outcome

### PR 1: migration framework (`feat/migration-framework`)

- `includes/Install/Migrations.php`: steps (none yet; `OLDEST` is 8, 0.9.9), the run under a non-blocking lock
  (`Lock::with_key()` gained a timeout argument), progress and errors, the REST gate (503 while paused, 409 for a
  page built for another REST protocol), the admin notice, the cron event scheduled on `init`, and the catch-up of uploads.
- `Installer::install()` stores the schema version only on a new site; `tables()` is split out and runs after the
  steps. The schema option is now autoloaded when written; existing sites keep it unautoloaded until their next
  schema change (step 9), when `update_option()` writes it again.
- Browser: `src/admin/common/protocol.js`, imported by every admin bundle, sends `Plugin::REST_PROTOCOL` (1) from
  `window.openOptimizerProtocol` (printed by `Assets::enqueue()`). The runner stops for good on
  `open_optimizer_updated`; the widget shows it and announces it once. First built to compare the plugin
  version; changed to a protocol number before the PR opened, so routine updates don't stop open pages.
- Uninstall runs pending steps first and keeps the site's data when they can't finish.
- `bin/compat upgrade <dir> <site> <zip>` and `bin/compat link <dir> <site>`; `tests/e2e/upgrade.spec.mjs` fills a
  compat site through the old release and checks the update (records, log, settings hashes, restoring every
  original byte for byte).

Deviations from the plan:

- Site Health shows the migration state in Info (schema line) only; there is no Site Health test. The admin
  notice already tells managers on every admin page.
- No progress REST route: nothing in the browser needs one, since the notice is server-rendered.
- The step runner passes a step list and time budget as arguments (`Migrations::run( $steps, $seconds )`), so tests
  inject steps without a filter in production code. A concurrency test (a second request skipping a held lock)
  was left out: MySQL named locks are re-entrant within one connection, so it needs a second database connection.
- Uploads caught up after a pause: an upload from the block editor's client-side flow that is still between its
  first request and `/finalize` when the steps finish would be queued before its sizes exist. The window is the
  pause itself (seconds); its sizes would then stay unoptimized until a bulk run.

Changed after review (Copilot, 2026-12-14):

- The pause covered only REST. It now also covers the runner and Heartbeat, Site Health Info, the log prune and
  the media panels; the three exceptions are listed under The pause.
- The last step's version was stored before `Installer::tables()`: a request ending in between left the tables
  behind for good. It is stored after them now.
- The REST 503 included a failing step's raw error, to any caller (the gate runs before permission checks). It
  says only that the update will be tried again.
- The catch-up of uploads ran in one unbounded query while holding the migrate lock, after the progress (with
  the pause's start) was deleted: a timeout lost the rest. It is a WP-Cron batch job with its own option, started
  before the progress goes, and looks back an hour before the pause.
- Not done: detecting a `dbDelta()` failure. It reports none, and `$wpdb->last_error` only shows its last query;
  steps that change columns run and check their own `ALTER TABLE` instead.

### PR 2: step 9, `whitelist` to `keep-list` (`feat/keep-list`)

- `Migrations::keep_list()`: the settings first, then in batches of 500 the `settings_hash` of files and of declined
  WebP versions in `_open_optimizer`, then the mode inside `oo_jobs.options` and `oo_log.settings` by ID range. The
  hashes are built in the step from the settings (the 0.9.9 shape of the worker options), so a later change to
  `JobService::worker_options()` can't change what step 9 matches. `SCHEMA_VERSION` 9, `REST_PROTOCOL` 2.
- Tested from both released zips with schema 8, `open-optimizer-0.9.9.zip` and `open-optimizer-0.9.10.zip` (#116,
  not tagged), on the WordPress 6.6 compat site, with every original put back.

Deviations from the plan:

- `oo_bulk_runs.options` holds only `regenerate` and `pngLossy`, so step 9 leaves it alone.
- Declined WebP versions carry a settings hash too, and are rewritten with the files.
- The harness needed three fixes to test a real update: `bin/compat serve` runs without the opcode and realpath
  caches (after `upgrade` swapped the plugin folder, the running server kept loading the old path, and the old
  release's scripts pointed at the worktree); `bin/compat upgrade` clears the plugin's data, so the old release
  never runs on a newer schema; and `upgrade.spec.mjs` puts the site's settings back, since later specs failed on
  WebP versions and automatic optimization it had turned on.
- Once in four runs the first admin page after the update left the schema at 8 with no progress recorded; the next
  request finished it. The cause wasn't found. The test reloads until the update is done, as later requests or
  WP-Cron would on a real site.

Changed after review (Copilot, 2026-12-14, two rounds):

- A failed read returned no rows, which the step took for the end of the table: it finished at schema 9 with rows
  left. Each batch read is followed by `check_read()`, which throws with the database's error.
- A failed write was ignored: the settings save (the hashes were then matched against the old mode and skipped)
  and the meta save of each image record. `check_write()` throws when either returns false, as the `UPDATE` of
  jobs and logs already did. Both only write a changed value, so false means the write failed.
- Thrown, the step keeps its cursor and the next request tries the batch again. Steps 10 and 11 get the same checks.
- The upgrade test asserts the saved mode exactly: `whitelist` before the update, `keep-list` after.

### PR 3: steps 10 and 11, `copies` to `versions` (`feat/versions`)

- Step 10 (`Migrations::bulk_run_columns()`): `ALTER TABLE ... CHANGE` for each of `copies_made` and `copies_saved`
  while it exists. Step 11 (`Migrations::versions()`), in batches of 500: `_open_optimizer` meta rows that hold a
  `copies` key (found with `LIKE 's:6:"copies";'`) get it as `versions`; then `oo_jobs.options`, `oo_job_items.result`
  and `oo_log` (`settings`, `files`, `reason`) by ID range with `REPLACE()`. Step 9's job and log batches now use the
  same helper (`replace_batch()`). `SCHEMA_VERSION` is 11, `REST_PROTOCOL` 4.
- The code: `Copies` is `Versions`; `State::record_version()`, `forget_versions()`; `FileStore::write_version()`,
  `delete_version_files()`, `move_version_files()`; the route `/versions`; REST `versionsMade`, `versionsSaved`, and
  `versions` in media, item and log responses; `versionsOnly` in job options. Tests and e2e follow
  (`VersionsTest`, `VersionLifecycleTest`, `webp-versions.spec`).
- Comments that called originals "original copies" say "originals". "Copy" stays where it means a duplicate: PHP's
  `copy()`, test helpers that write a recompressed copy, attachments that share a file (`SharedFilesTest`), the S3
  `copy-to-s3` setting. Test method names that call an original a copy are unchanged.
- Upgrade test from `open-optimizer-0.9.9.zip` and `open-optimizer-0.9.10.zip` on the WordPress 6.6 compat site: passed
  both; afterwards the bulk run table has `versions_made` and `versions_saved`, and no `_open_optimizer` row has
  `copies`. The test also checks that each image's WebP version records carry over and that no `copies` key is left.

Deviations:

- Step 11 also renames the reason codes `copies-only` and `missing-copy` (`versions-only`, `missing-version`) in item
  results and in the log (`files`, and `oo_log.reason`), and `copiesOnly` in `oo_log.settings` (the job's options are
  stored there too). The plan's table didn't list them.
- Method names: `bulk_run_columns` and `versions`, not the plan's sketch names.
- Not changed: the `.htaccess` guard text in the originals folder ("original copies are not public"). Its contents are
  compared with the file on disk, so changing it would make existing sites' guard look like a file someone added.
- PHPUnit: `ALTER TABLE` commits the test's transaction, so step 10 has its own test that calls the step directly
  (nothing a later test would see is written before it), and step 11's test starts from schema 10. A first version
  that ran steps 8 to 11 left the stored schema at 9 for every later test.
- Rebased onto `main` after #123 (2026-12-14). Its read and write checks apply here too: `replace_batch()` (step 9's
  job and log batches and step 11's tables), step 10's `SHOW COLUMNS` (a failed read would look like the columns were
  already renamed, and `Installer::tables()` would add empty `versions_*` columns beside the old ones) and its
  `ALTER TABLE`, and step 11's meta read and save.
- Rebased again after #125 (2026-12-15), which took `REST_PROTOCOL` 3. Its `FileSet::backups()` still read the
  `copies` key and called `Copies`: Git merged that without a conflict. It uses `versions` now, and the edited-image
  test checks the WebP versions of the pre-edit files.

Updates on real data (steps 9 to 11 together, 2026-12-14):

- Dev site (`oio.local`, schema 8, nginx): one REST request ran all three steps in about two seconds. 6,058 jobs,
  34,840 items and 5,968 log rows converted with every count unchanged; bulk run totals unchanged. It had no optimized
  images, so the post meta phases had nothing to do. Full `bin/check` with `OO_SAMPLE_IMAGES` afterwards: all passed
  but one real-photo worker test, a sample added after its expectations were written (26 MP, over the test's limit).
- A copy of one of the maintainer's 0.9.10 servers (`apache.local`, Apache, WordPress 7.2): installed a zip of
  `feat/versions` with `wp plugin install --force`, then one REST request ran the steps in about a second. 46 records
  and their 259 WebP version records carried over unchanged; the saved mode became `keep-list`; step 9 rewrote the
  settings hashes of 8 records' current files, so the count a bulk run would redo stayed the same (291 of 302, from
  older settings); originals, the manifest, the folder name and the guard files unchanged, and an original still
  answers 403 over HTTP. Putting everything back restored 46 images, all files byte for byte except 6: the
  pre-edit sizes WordPress keeps for an image edited after optimizing (`_wp_attachment_backup_sizes`). That gap is
  in 0.9.10 too (the restore file set didn't change); fixed in #125.
- The same server copy again, reset to its 0.9.10 snapshot, with a zip of the stack rebased after #125 (2026-12-15):
  every image record, job, item, log row and bulk run compared value by value, the same but for the renames and
  step 9's hashes; no old name left; none of the 922 files in uploads changed. Putting everything back restored all
  302 originals byte for byte, the edited image's pre-edit files included. When WP-Cron ran the steps, REST requests
  got the pause's 503 for about two seconds.

### After the stack: upgrade tests on a rebuilt site (`fix/compat-upgrade-reset`)

- `bin/compat upgrade` rebuilds the site (new database, no uploads) before it installs the release zip. It used to
  delete only the plugin's own data, so the images of an earlier run stayed without records: the update queued them,
  correctly, and they were optimized in the middle of later specs (extra announcements in `bulk.spec`).
- `bin/compat reset <dir> <site>` does the same with this checkout. `upgrade.spec.mjs` ends with it, so it can run
  before the suite or in it, and several times on one site.
- `upgrade`, `link` and `reset` first check that `setup` made the site. They used to delete its plugin folder
  unchecked, which on the dev site is the main checkout.
- The test sometimes failed because 0.9.9's jobs were never claimed. The cause was the test server, not 0.9.9: after
  `upgrade` swapped the plugin's folder, PHP kept running the old folder's code from its opcode cache, so pages and
  WP-CLI ran different releases. `serve` tried to turn that cache off with `opcache.enable_cli`, which doesn't cover
  PHP's built-in web server. The cache now stays on but looks paths up again (`opcache.revalidate_path`), checked
  2026-12-15 by asking the server which file it runs after each swap. Turning it off (`opcache.enable=0`) was right too,
  but slowed requests so much that a file being handed out as a page closed was often left until its lease ran out
  (two minutes), and `queue.spec` timed out.
  Passing runs were real: current code on 0.9.9's data would have renamed the `whitelist` mode the test looks for.

`bin/compat upgrade` unpacks and checks the zip before it removes the plugin, so a damaged or wrong zip changes nothing.
Later (maintainer, 2026-12-15): releases will get a published checksum. The upgrade test should then check each old
zip against it.

### Pages left open from 0.9.10 or older (2026-12-15)

Found by the maintainer testing the first 0.9.11 zip: a new image got no WebP versions ("no optimized file was
received"). A tab opened before the update still ran the queue. Pages up to 0.9.10 send no protocol header, and the
gate let requests without one through, for beacons and other clients. The old script loaded the new worker file,
which returns `versions` where it expects `copies`, so it reported the versions without sending them. A tab whose
old worker was already running would have dropped metadata instead: it doesn't know the mode `keep-list`.

- The gate also refuses a request with the REST nonce in a header and no protocol: only admin pages send that.
  Beacons carry the nonce in the form.
- The queue's lock and channel names include `REST_PROTOCOL`, so a refused tab can't keep the queue from new tabs.
- `upgrade.spec` keeps the old release's page open through the update.

### Step 12: a settings hash per file and version (`feat/per-format-settings`)

- `Migrations::hash_per_format()`, `SCHEMA_VERSION` 12, released in 0.9.11. How it finds the settings behind each stored
  hash, and the decisions, are in `notes/settings-per-format.md`.

### Step 13: remove stored metadata settings (`investigate/lean-metadata`)

- `Migrations::metadata_settings()`: reads `open_optimizer_settings`, removes the `metadata` key if present, and saves
  through `check_write()`. Skips the write when the key is absent (idempotent). `SCHEMA_VERSION` 13, `REST_PROTOCOL` 10.
- `Settings::metadata_defaults()` keeps the exact default metadata array in the same order and supplies it in
  `Settings::get()` before `open_optimizer_settings`, so default sites keep identical settings hashes and nothing is
  optimized again.
- Steps 9 and 12 remain unchanged in code: they read the effective metadata settings (defaults plus any filter) via
  `Settings::get()`, so files made with the defaults stay current while files made with customized metadata settings
  stay out of date and are redone on the next bulk run.

### Step 14: the restore hold is an option (`fix/restore-lock-and-site-deletion`)

- `Migrations::restore_hold()`: turns the transient `open_optimizer_restoring` of a restore under way into the option of
  the same name (the Unix time it runs out) and deletes the transient. Without a restore it writes nothing.
  `SCHEMA_VERSION` 14; `REST_PROTOCOL` stays 10.
- A restore running in an open page can get the pause's 503 for its next batch and stop there with its message. Its
  originals stay held, and it can be started again. Tested 2026-12-27 by updating a 6.6 site from the 0.9.13 zip
  between two batches: deleting all originals got 503, then 409, and was allowed once the restore had finished.
- Found in review of PR #145: until the restore's next batch, the new code saw no hold, and "Delete all originals" in
  another tab could delete originals not put back yet.
- Known limit: a batch still running on the old code when the step runs sets the transient again as it ends. The gap
  lasts until the page asks for the next batch, which it does at once.

### Step 15: custom tables move from `oo_*` to `opimop_*` (`chore/wporg-prep`)

- `Migrations::table_prefix()`: renames `oo_jobs`, `oo_job_items`, `oo_log`, `oo_bulk_runs`, and `oo_bulk_items` to
  `opimop_*` when the old table exists. Skips tables already renamed (idempotent), replaces an empty destination table
  left by an interrupted setup, and throws without losing data if both the old table and a non-empty new table exist.
  Steps 9, 10, and 11 resolve `oo_*` while it still exists so sites updating from 0.9.9 migrate straight to schema 15.
  `SCHEMA_VERSION` 15; `REST_PROTOCOL` stays 10.
