# File deletion and originals: initial findings

Reviewed 2026-12-16, checkout `1e9abe1`. This is a focused first pass from
`wp_delete_file()` through image files, originals, records and relevant tests,
not a review of the entire plugin. No plugin code was changed.

## Summary

The main problem is not the number of calls to `wp_delete_file()`. In
production there are seven call sites: three clean up an incomplete temporary
write, two delete managed image files, one removes a temporary Site Health
probe and one removes guard files. These are not all the same operation.

The deeper issue is that ownership, file changes and records do not always
move together. In particular, a sidecar can be deleted or overwritten
without a record saying the plugin owns it; a failed version deletion loses
its record; and an original can be deleted when its rename fails. The
existing `FileStore` is a useful starting point, but it does not yet enforce a
single lifecycle invariant.

I would address the specific failure modes below before undertaking another
large refactor. The earlier metrics report predates the extraction of
`FilePolicy`, `FileStore` and `Reconciler`; class counts and proposed moves in
that report should not be treated as today's design.

## How it fits together

- WordPress owns attachments and their main, generated and pre-edit files.
  Their references are in WordPress post meta. `FileSet` combines those with
  the plugin's state: [FileSet.php](../../../includes/Media/FileSet.php#L26).
- The plugin's `_open_optimizer` post meta records optimized files, WebP
  versions and declined results; `_open_optimizer_originals` is a separate
  manifest of retained originals:
  [State.php](../../../includes/Media/State.php#L13). Queue and bulk tables
  describe work and results; they are not the file ownership manifest.
- Originals are in a plugin-managed directory keyed by uploads-relative path.
  WebP versions are sidecars next to the uploads. They have different
  failure semantics: originals are needed for restore; a stale version
  must stop being served.
- `FilePolicy` checks paths and operation rules; `FileStore` performs file
  operations; `Disk` provides atomic replacement; `OriginalStore`,
  `Versions`, `Reconciler` and `StaleGuard` orchestrate the lifecycle.
  Attachment deletion starts in WordPress and invokes the plugin's
  `delete_attachment` hook before WordPress deletes the attachment metadata.
- A `wp_delete_file()` filter may veto or redirect a deletion. A validated
  path before that filter is not a guarantee of deletion, nor of what the
  filter will do. WordPress 6.6 is supported, so code cannot rely on the
  newer return value alone.

## Findings

### 1. A sidecar's name is treated as proof of ownership

**Risk: another file can be deleted or overwritten.**

[FileStore::delete_version_files](../../../includes/Media/FileStore.php#L75)
constructs `photo.jpg.webp` from the source key and deletes it if it exists,
without checking for a version record. This is reachable even when versions
are disabled: after replacing or finding a stale file,
[Versions::settle](../../../includes/Media/Versions.php#L155) calls delete
for formats the run did not make. It also deletes a target after a failed or
skipped version result. A file placed at that name by another tool can
therefore disappear.

Similarly, [Versions::accept](../../../includes/Media/Versions.php#L230)
passes that deterministic destination to
[FileStore::write_version](../../../includes/Media/FileStore.php#L57), which
can atomically overwrite a pre-existing, unrecorded sidecar. A record alone
would not protect a recorded sidecar that another tool has since replaced.

**Evidence:** an isolated probe ran the actual `FileStore` and `Disk` methods
with filesystem fixtures and minimal WordPress/state stubs. It observed both
the deletion and overwrite of an unrecorded sidecar. The path from a real job
to these methods was traced in code, not exercised in WordPress. No existing
file belonging to another plugin was touched.

**Direction:** define when a sidecar is owned and safe to replace or delete.
Check the manifest and, where needed, the recorded checksum before a
destructive operation. Decide explicitly what happens to an unrecorded file:
it might be someone else's, or the plugin's own write interrupted before its
record was saved. Blindly adopting or deleting it does not distinguish those
cases. Add job-level tests for both unrecorded and externally replaced
sidecars, covering a failed result as well as a successful write.

### 2. A failed sidecar deletion is reported as success and becomes untracked

**Risk: misleading results, orphaned files and stale cached URLs.**

`delete_version_files()` deliberately removes the state entry whether or not
the file was deleted, to avoid serving an old version. If deletion is vetoed
or fails, the file remains, but `Versions::usage()` and
`Versions::delete_everywhere()` only enumerate recorded versions
([FileStore.php](../../../includes/Media/FileStore.php#L82),
[Versions.php](../../../includes/Media/Versions.php#L307)). The Tools page
can announce that the versions of an image were deleted and show zero usage
even though files remain
([StorageController.php](../../../includes/Rest/StorageController.php#L132),
[versions-status.js](../../../src/admin/tools/versions-status.js#L41)).
Only successfully deleted paths are passed to the cache purge hook, so a
failed stale file can also remain at a URL already held by a cache.

**Evidence:** the isolated `FileStore` probe simulated a delete veto: the
file stayed, the record went, and the deleted-path list was empty. The
site-wide response and UI consequence are traced, not reproduced in a real
browser. In contrast, originals that fail deletion are retained in the
manifest and counted
([OriginalStore.php](../../../includes/Originals/OriginalStore.php#L505)).

**Direction:** separate *not deliverable* from *not tracked*, rather than
making one record serve both purposes. Preserve enough information to retry
or report an undeleted file, without serving it. Report partial failure to the
administrator and decide when to invalidate cached pages/URLs. This may need
a stored-data migration and a REST protocol bump; the exact representation
and response are design decisions, not a mechanical rename.

### 3. A rename failure can discard the only retained original

**Risk: loss of the retained original, not just an untidy filename.**

When reconciliation identifies a renamed file,
[Reconciler::move](../../../includes/Originals/Reconciler.php#L124) attempts
to move its original. If the destination already exists or `rename()` fails,
it still moves the optimization record, then calls `forget_file()` on the old
name. If the old original can be deleted, it is deleted. This means a
recoverable failure to move a backup can destroy that backup even though the
renamed optimized file still exists. The source comments describe this
behavior, so it is an explicit current tradeoff, not an accidental reading of
the code.

**Evidence:** code trace only; not reproduced. For a concrete test, optimize
an image with an original, rename the image and update its attachment, put a
different file at the new original's destination, then reconcile. Assert the
old original's bytes and usable tracking are preserved, and that the
conflicting destination is not overwritten.

**Direction:** failure to move an original should retain it and surface a
recoverable conflict, rather than fall through to deletion. Work out how
restore and the next reconciliation find it before choosing a storage
representation. Keeping an old manifest key without changing reconciliation
is not sufficient: the next pass can forget that key too. Any changed stored
shape needs a migration and the 0.9.9 upgrade/restore test.

### 4. File writes and record writes can disagree

**Risk: success without a usable restore record.**

[OriginalStore::keep](../../../includes/Originals/OriginalStore.php#L384)
copies or adopts an original, calls `State::save_originals()`, then returns
true without checking whether the manifest was saved.
[Replacer::accept](../../../includes/Media/Replacer.php#L80) then replaces
the attachment. Likewise, `FileStore::replace_optimized()` writes the file
before `State::record_file()`, whose metadata update has no checked result
([FileStore.php](../../../includes/Media/FileStore.php#L34),
[State.php](../../../includes/Media/State.php#L66)). A failed metadata write
or interrupted request can leave bytes on disk but no record Restore can use.
The original may still exist physically; do not describe this as proven
physical loss.

**Evidence:** code trace only; no database failure or interruption was forced.
This is also a lead in the 0.9.11 bug-review brief, not a new independent
reproduction.

**Direction:** first make metadata writes observable and test a refused write
at each boundary. In particular, do not report a verified original as ready
until its manifest is verifiably saved. A file rename and a database write
cannot be made atomic merely by putting them in the same class; recovery
after interruption needs an explicit ordering and recovery policy. Account
for WordPress metadata updates returning false when the value is unchanged,
not just on failure.

### 5. Attachment deletion has a different failure boundary

[OriginalStore::on_delete_attachment](../../../includes/Originals/OriginalStore.php#L70)
hands records to an heir, or purges originals and versions. On a normal
WordPress deletion, the hook runs before WordPress removes the attachment's
post meta. If an original cannot be deleted, `purge()` leaves its manifest
entry for retry, but WordPress then removes that attachment and its meta.
The original becomes unreferenced; Site Health can count it, but cannot tie
it back to the deleted attachment or retry the original purge from that
manifest. This is distinct from a per-image purge while the attachment
survives.

**Evidence:** code trace through WordPress's `wp_delete_attachment()` and
plugin code; deletion failure was not reproduced end-to-end.

**Direction:** decide whether orphan detection and manual recovery are
acceptable for this case, or whether durable retry ownership is required.
Do not delete unreferenced originals just because they lack a manifest:
[OriginalStore::unreferenced](../../../includes/Originals/OriginalStore.php#L609)
deliberately preserves files that a restored database might reference.
Also preserve the existing shared-attachment handover and respect that
WordPress or another plugin controls deletion of WordPress's own files.

## Tests: what they do and do not establish

There are meaningful tests here. For example,
[FileStoreTest.php](../../../tests/php/FileStoreTest.php#L59) checks both
disk and state on a successful version deletion;
[OriginalStoreTest.php](../../../tests/php/OriginalStoreTest.php#L46) checks
original bytes; and
[BulkTest.php](../../../tests/php/BulkTest.php#L606) exercises a vetoed
original deletion and its stale state. It would be inaccurate to call the
whole suite empty.

One specific test can give false confidence:
[VersionLifecycleTest.php](../../../tests/php/VersionLifecycleTest.php#L179)
installs `__return_empty_string` on **every** `wp_delete_file` call while
deleting a shared attachment. It proves records were handed over and files
remain, but it would still pass its file-existence assertion if the plugin
wrongly attempted to delete the versions, because the filter prevents that
deletion too. Narrow the filter to WordPress's shared source files, or record
and assert the version paths were never passed for deletion. This does not
mean the production handover is currently broken.

The site-wide browser tests intentionally stub destructive requests on the
maintainer's dev site
([disposable.mjs](../../../tests/e2e/disposable.mjs#L56)). That is a safety
feature, not a meaningless test: it checks the UI and request, but cannot
prove server deletion in that lane. The WebP test checks actual disk paths
when run against a disposable site
([webp-versions.spec.mjs](../../../tests/e2e/webp-versions.spec.mjs#L143)).
The restore-progress test always stubs responses and is a UI test
([tools.spec.mjs](../../../tests/e2e/tools.spec.mjs#L39)); backend restore
needs separate coverage. Label such tests by the boundary they exercise.

For the changes above, prefer a few tests that begin with known bytes and
records, invoke a real lifecycle entry point, then assert disk bytes, state,
result and cache notification. Include a vetoed deletion, a conflicting
sidecar, and a failed original move. An assertion that only checks an
internally mocked return value is not a substitute.

## Simplification worth considering

1. Make the ownership and failure rules explicit per file type, then make
   the existing `FileStore` operations enforce them. Use a small set of
   outcomes that callers can act on, rather than adding another generic
   filesystem layer. Keep temporary/probe/guard cleanup separate from
   attachment lifecycle management.
2. Keep the distinction between *servable*, *tracked for cleanup* and
   *needed for restore*. Originals and WebP versions cannot safely share one
   unconditional delete-and-forget rule.
3. Keep reconciliation, shared attachment handover, WordPress image-edit
   backups and interrupted-write recovery unless a decision explicitly drops
   that compatibility. They are sources of complexity, but not all are
   arbitrary special cases. Document which scenarios each exists to protect.
4. Make failure and partial-success contracts consistent at the boundaries:
   per-file operation, attachment operation, site-wide action, and UI. Do not
   claim a file was deleted simply because its record was removed.
5. Only after these rules and tests are agreed, see whether the thin
   `Versions::delete()`/`move()` forwarding methods and the split of
   `OriginalStore::forget_file()` across classes still help. Removing a
   wrapper alone will not solve the ownership problem.

The decisions most likely to change the design are whether preserving an
unmatched original across renames is mandatory, and what to do when a WebP
sidecar exists without a trustworthy ownership record. No implementation
choice is assumed here.

## Validation and limits

- Reviewed production `wp_delete_file()` call sites and the deletion,
  restore, rename, shared-attachment and uninstall paths they lead to.
- Ran the isolated three-case `FileStore` probe described above; it used no
  WordPress database or development-site files. It is not a substitute for
  a WordPress integration test.
- Did not run PHPUnit, browser tests, or a full project audit. No claim is
  made that the listed scenarios cover every failure or that all tests are
  effective.
