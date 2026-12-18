# Media files and their records

First pass, 2026-12-17. I traced production PHP on `main` at `1e9abe1`,
then compared [#130](https://github.com/lonmakes/open-optimizer/pull/130)
at `53a59fe`. Paths and line numbers below refer to **main** unless noted.
This is a code reading, not a runtime reproduction or a review of every test.

**There are three kinds of image file, not one CRUD interface.** WordPress
owns the image people use. The plugin can replace its contents, keeps an
optional copy to undo that change, and can publish a separate WebP. Those
three files have different reasons to exist and different rules for deletion.
The distinction worth making in code is between **removing bytes**, **stopping
delivery** and **forgetting a record**. Today one call can mean all three.

## Start with the seven `wp_delete_file()` calls

| What goes away | Call sites under `includes/` | What should change in the database |
|---|---|---|
| Failed temporary copy | `Media/Disk.php:47,51,60` | Nothing. Three failure exits from one write: copy/close, checksum, rename. |
| Site Health probe | `Originals/ExposureProbe.php:96` | No attachment data. The probe created the token file. |
| Directory guards | `Originals/OriginalStore.php:228` | No attachment data. Cleanup checks known names and contents and for remaining files. |
| Saved original | `Media/FileStore.php:187` | Caller manages the manifest and byte total. If removal fails, the reason for deletion determines whether the copy remains usable. |
| WebP beside an upload | `Media/FileStore.php:82` | The store drops the version record even if the file remains. Only confirmed removals enter its deleted-URL list. |

That is **two media deletion sites, both already in `FileStore`**. None
directly deletes the WordPress image. Moving the other five behind an
attachment API would make the code harder to follow. Conversely, a search
for deletes misses a destructive operation: `Disk::replace()` renames a
temporary file **over** the destination (`Media/Disk.php:28-64`).

## What identifies a file?

Take attachment 42 and key `2026/12/lake.jpg`. The key is relative to
uploads, not a size name. Several size names can point to one physical
file. Conversely, deleting one attachment need not end use of that file.

| Role | Example on disk | Records read or written |
|---|---|---|
| WordPress image | `uploads/2026/12/lake.jpg` | `_wp_attached_file`, `_wp_attachment_metadata` (`file`, `sizes[*].file`, `original_image`), and `_wp_attachment_backup_sizes[*].file` describe WordPress files. The plugin updates applicable `filesize` fields, not filenames or dimensions. |
| Plugin restore copy | `<originals root>/2026/12/lake.jpg` | `_open_optimizer_originals[key]`: `file`, `bytes`, `sha1`, `created`, optional `stale`. Options `open_optimizer_originals_suffix` and `open_optimizer_originals_bytes` identify the default store and cache the manifest total respectively. |
| Public version | `uploads/2026/12/lake.jpg.webp` | `_open_optimizer.versions[key][format]`: `created`, `bytes`, `sha1`, `source_sha1`, `source_bytes`, `settings_hash`, optional `lossy`, `quality`. Not another WordPress attachment or size. |

The first row has **two owners of information**. WordPress identifies the
file; `_open_optimizer.files[key]` describes the plugin's last replacement:
`optimized_at`, `source_bytes`, `optimized_bytes`, `optimized_sha1`,
`settings_hash`, optional `encoding`. It is **not** a list of every file.
A JPEG kept unchanged can have a WebP. A restored JPEG can still have a
restore copy. An optimized JPEG can have no restore copy.

Two other kinds of records do not establish ownership:

- `_open_optimizer.declined[key][file or format]` remembers a result that
  wasn't smaller (`reason`, `source_sha1`, `settings_hash`, `at`, and for
  the file, `lossy`). It avoids repeating work. There is no declined file
  to delete.
- `_open_optimizer.last_job_id` links to work history. `oo_job_items`
  records `attachment_id`, `file_key` and `fingerprint` for work on a
  particular input. Queue, bulk and log rows are not media inventories.

These are attachment **post meta** values, not one plugin table row per
file. `State` reads and rewrites whole maps. WordPress's `original_image`
is the upload before scaling; a WordPress edit backup is a previous image
or size. Neither means the plugin's restore copy.

Sources: `Media/FileSet.php:79-176`, `Media/State.php:13-58`,
`Media/Disk.php:78-116`, `Originals/OriginalStore.php:36-38,592-608`,
`Install/Installer.php:150-246`.

## Operations grouped by intent

### 1. Read the image, select an input, or serve a version

- `FileSet::for_attachment()` and `file()` join WordPress paths, live disk
  facts and both plugin maps. Fingerprinted reads detect changed bytes.
  `with_backups()` adds pre-edit files for restore, not normal optimization.
- `OriginalStore::source_for()` selects the saved copy when present,
  otherwise the live image. The normal manifest read hides stale entries.
  Compare can request the live file, saved copy or version separately
  (`Rest/MediaController.php:255,300`).
- `Front/Delivery.php:231` starts from recorded versions.
  `Media/Versions.php:111-135` distinguishes existence from a delivery
  check: the latter compares source length when available, not a hash of
  the WebP. A fast display check is not proof that a file is safe to erase.
- Usage is an accounting read. Version totals come from records; original
  totals can be recomputed from manifests. `OriginalStore::unreferenced()`
  compares disk to manifests for diagnostics. **A missing manifest does
  not authorize deleting the copy.**

### 2. Create or update bytes

| Intent | Disk | Associated writes |
|---|---|---|
| Generate missing sizes | `Bulk/Regenerator.php:42` asks WordPress to create them. | WordPress writes size metadata. A rewrite can invalidate existing plugin records (below). |
| Keep before replacing | `OriginalStore::keep()` verifies an existing copy, adopts a surviving unlisted copy at that key, or copies the live file. A tracked stale copy must go first. | Save manifest and adjust usage for a new entry. With retention enabled, failure blocks replacement. |
| Optimize in place | `Media/Replacer.php:40-98` checks the input, candidate and settings, then `FileStore::replace_optimized()` replaces the live bytes. | Refresh WordPress lengths for matching paths, record `files[key]`, clear the file decline. The job settles versions separately. |
| Publish a WebP | `Versions::accept()` validates against the image now served, then `FileStore::write_version()` writes beside it. | Record `versions[key][format]`; `settle()` clears that format's decline on success. No WordPress size change. |
| Keep a result unchanged | No replacement for a candidate that isn't smaller. | Record the decline for the matching input/settings. WebP settlement can still create or remove a version. |

The four copy operations (keep, optimize, publish, restore) share
`Disk::replace()`. Its rename makes **one file** atomic, not the file plus
post meta. For example, `FileStore.php:34-62` returns success after calling
void `State` writers. `State.php:69-90,180-185` does not confirm persistence.
An interrupted or failed metadata write can leave disk ahead of the record.
That is a different problem from an incomplete temporary file.

### 3. Undo, purge, invalidate or transfer

These actions are easy to confuse because they reach the same two deletes.

| User or system event | Live WordPress file | Saved original | WebP and other records |
|---|---|---|---|
| Restore | Copy back if missing or still the plugin's bytes. Leave already-original and externally modified files alone. | Keep it. | Refresh lengths and remove `files` only for actual restores. Delete versions attachment-wide **except failed keys**, including versions of skipped and already-original files. |
| Purge originals | Leave alone. | Remove listed copies, including stale ones. Drop entries and subtract bytes only when gone or already absent. | Keep optimization and version records. A failed purge does not itself make a good copy stale. |
| Remove versions | Leave alone. | Leave alone. | Delete sidecars and forget their records. Site-wide traversal starts from attachments with recorded versions. |
| WordPress rewrites a size, or job preparation detects changed bytes | Leave the new file alone. | Delete the obsolete copy; on failure retain and count it as `stale`, not restorable. | `OriginalStore::forget_file()` also removes versions, `files[key]` and declines for that key. |
| WordPress deletes an attachment | WordPress handles its own files. | Transfer manifest to a sharing heir if found; otherwise purge. | Transfer maps and latest job ID to the heir without moving bytes; otherwise delete versions before WordPress removes meta. |
| Uninstall | Keep or attempt restore per settings. | Purge when requested, except failed restore IDs. Preserve the folder identity if files remain. | Remove versions if not keeping images or removing records. Record cleanup protects IDs selected for retained originals. |

Entry points: `Originals/OriginalStore.php:70-80,454-552`,
`Media/FilePolicy.php:214-229`, `Media/State.php:194-272`,
`Originals/StaleGuard.php:99-112`, `Queue/JobService.php:224-232`,
`Media/Versions.php:306-362`, `Install/Uninstaller.php:82-123,185-197`.
Site-wide restore and purge reuse attachment operations; they aren't new
file types. Cache notifications concern changed public URLs, not private
copies (`Media/Disk.php:135`, `Queue/JobService.php:916`).

### 4. Reconcile a rename or disappearance

Before a job or restore, `Originals/Reconciler.php:42-138` compares known
keys with current WordPress names. An old path that still exists is left
alone. For a gone path it looks for an unclaimed current file matching
the last known checksum (optimized bytes, non-stale original, or version
source). No match leads to invalidation. A match moves plugin records,
copies and versions, **not** the live image, which someone else moved.

The important distinction is between **no match** and **a match whose
backup couldn't move**. On main the latter still moves the optimization
record, then calls `forget_file()` on the old key. That can delete the only
restore copy even though the image was identified. A destination collision
is not evidence that the old backup is obsolete.

## Where simplification would help

1. **Separate permission to delete from finding a path.** On main,
   `Versions::settle()` (`Media/Versions.php:155-198`) deletes non-target
   formats after replacement or a stale input, even with no WebP requested.
   `FileStore.php:75-93` constructs `lake.jpg.webp` without requiring a
   matching record. A neighbor made by another tool can be removed. The
   write path can overwrite it too. Use one ownership decision for replace,
   move and delete: absent, matches our record, or occupied but unverified.
   The last case should leave the bytes alone.
2. **Give each deletion an explicit outcome.** A failed original purge
   keeps a usable record; failed invalidation keeps an unusable record;
   failed WebP deletion loses the record to stop delivery. The last case
   conflates "do not serve" and "nothing left to clean up". Even the
   site-wide counts are attachments visited, not proof of removals
   (`OriginalStore.php:584-590`, `Versions.php:352-362`). Decide what
   callers need to report and retry before adding persistent states.
3. **Keep the reason for changing a key visible.** `forget_file()` sounds
   like a metadata edit but can delete two files. Use it only for a source
   known to be obsolete, not as the final step of a failed move. Keep
   restore, purge and invalidate distinct. Share the small step that
   reconciles an original deletion with manifest and usage, not a generic
   "delete everything" operation.

I would keep `FileSet` for discovery, `FilePolicy` for decisions,
`FileStore`/`Disk` for physical changes and `State` for persistence.
The missing clarity is **which operation owns the final outcome**.
For example, version deletion changes state inside `FileStore`, whereas
original deletion returns a disk fact and three callers (`keep`, `purge`,
`forget_file`) interpret it. A new class wrapping every file would not
resolve those differences.

## Tests and comparison with #130

The tests sampled are not empty. `tests/php/FileStoreTest.php:32` checks
final bytes, WordPress length and saved checksum. Its name also claims
atomicity, but an in-place write could pass all three assertions.
`tests/php/OriginalStoreTest.php:361` checks retained keys, freed bytes,
manifest and usage after a blocked purge; the setup depends on directory
permissions actually preventing deletion. `tests/php/VersionLifecycleTest.php:114,135`
distinguishes failed restores from skips. Those are useful behavioral
distinctions to preserve.

For each disputed rule, prefer a test through the initiating action with
an observable counterexample:

| Action | What would prove the rule |
|---|---|
| Optimize without WebP while an unrelated neighbor exists | Neighbor's exact bytes survive; no version is claimed or served. |
| Block deletion of a recorded WebP | Check the remaining bytes, actual rendered URL, reported result and what a second attempt can find. |
| Rename into an occupied backup location | Both copies retain their bytes; after resolving the conflict, restore the right image and verify its checksum. |
| Fail a replacement before publication | Old destination bytes, metadata and records survive; no temporary file remains. This tests failure behavior, not concurrent visibility. |

The [earlier findings](https://github.com/lonmakes/open-optimizer/blob/53a59fe509cb4c0e404250fbeecc100d1fac0e05/notes/refactor/refactor-gpt/findings.md) agree on the two media
deletes, WebP ownership and rename conflict. The branch goes further:
it changes rename handling (`1a7f2c1`), WebP ownership (`1c49ef5`),
adds persistent rewrite markers (`4304de0`) and changes publication and
recovery (`53a59fe`). Those are separate decisions, not prerequisites
for describing the files. This comparison is not a verdict on the PR.

**Suggested first decision:** agree on the three outcomes for an occupied
WebP path and a failed delete: whose bytes are there, whether the browser
may use them, and what must remain for retry. Then judge that slice of
#130 against those examples. Review rename preservation separately. Neither
requires starting with a new attachment model or rewriting the queue.
