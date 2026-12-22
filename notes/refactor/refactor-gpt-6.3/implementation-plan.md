# Media operations: proposed implementation plan

Start from `main`, not the investigation branch. See
[recommendations](recommendations.md) for the intended behavior and
[findings](findings.md) for the current call sites. No code changes yet.

Each numbered step is one reviewable commit, including its tests. Keep
behavior changes separate from extractions. Don't require all steps to
land together.

## 1. Make backup removal consistent

In `OriginalStore`, replace the repeated delete/manifest/accounting logic
in `keep`, `purge` and `forget_file` with one internal operation on a
listed entry. Keep batched manifest saves for purge. Distinguish failure
to purge from failure to discard an obsolete copy. Save the changed
manifest before crediting freed space; don't assume a void meta write
persisted. Verify the intended value when a write reports no change.

Extend `OriginalStoreTest` rather than adding a store mock. Veto deletion
of just the fixture through the WordPress filter, removed in `finally`.
Check the actual bytes, normal and stale-inclusive manifest reads, usage
and a second attempt. Include stale removal followed by a failed keep:
the next attempt must not deduct those bytes again. Preserve adoption of
an unlisted copy. Report persistence failures rather than claiming success.

**Done when:** each reason for removal has one tested outcome and only
one place decides when to subtract bytes. No new stored fields.

## 2. Separate a rename from a rewrite

Change `Reconciler` before moving the broad `forget_file` operation.
Resolve unambiguous matches before moving anything. Check both directions
of uniqueness, backup integrity and destination availability. On conflict
return an actionable error without dropping the old records. Propagate it
through job preparation, panel restore and `RestoreAll` (including failed
IDs for uninstall). Do not call old-key cleanup after a failed move.
Keep a recoverable association if a disk move succeeds but saving meta
fails; test that interruption before accepting the change.

`RenamedFilesTest.php:294` currently **expects** loss of the copy on a
failed move. Replace that expectation explicitly, not as incidental test
cleanup. Assert both files' contents, retained tracking and a successful
restore after clearing the collision. Add an ambiguous equal-bytes case.
Keep the tests for deleted sizes, existing pre-edit files and successful
renames. No new broad directory scan.

**Done when:** no unresolved rename falls through to destructive cleanup
or lets a job re-optimize the unresolved file. A genuine rewrite still
invalidates the old optimization.

## 3. Limit WebP changes to files we can identify

This can be developed independently of steps 1 and 2. In `FilePolicy`
and `FileStore`, apply the same absent/matching/unverified decision to
publish, delete and move. Keep the rule local to WebP, not shared with
original adoption. Use a complete temporary file and a no-overwrite
publication primitive for a free destination; if unsupported, fail
without overwriting. Verify the existing destination again at mutation
time. Document limits of coordination with external writers.

Exercise `Versions::settle` through a job: no WebP requested, rejected
candidate, accepted candidate, and an externally changed neighbor of the
same length. Use distinct bytes and check disk, records and rendered HTML.
Test a destination appearing during publication at the lower level.
Keep a successful replacement case so refusing all writes cannot pass.

**Done when:** unrelated bytes survive every path, including move fallback.
Neither the job nor Tools counts a conflict as a successful deletion.

## 4. Separate stopping delivery from removing bytes

Depends on step 3. **Decision (2026-12-17): report failed WebP deletion
and require manual cleanup.** If a verified WebP remains after deletion,
stop serving it, remove its version record and identify the remaining
file by its uploads-relative path in the failure report. Don't count it
as deleted. No automatic retry, cleanup queue or new persistent state.
This applies only to WebP versions, never to saved originals.

Have `Versions` distinguish removed, absent, conflict and failed outcomes.
Stop offering invalid versions and notify caches even on failed removal.
Preserve job-level batching where it already owns notifications. Check
the initiating action's result, not just a helper's return: one failed
WebP must not erase a successful JPEG result. Audit Tools counts,
uninstall and restore separately. Where a user can act, show what was
left rather than reporting all files deleted.

Test a scoped deletion veto in `VersionLifecycleTest`, rendered output in
`DeliveryTest`, and the actual Tools result. Verify that a second cleanup
leaves the now-unclaimed bytes alone, publication refuses to overwrite
them, and generation can resume after manual removal. A REST shape change requires a protocol
bump and matching client changes. A stored shape change requires a numbered
migration and upgrade tests. Keep any such change visible in review.

**Done when:** a remaining file, the HTML, the cache notice and the user
report all agree, even though "not served" need not mean "deleted".

## Before step 5: protect the primary image on a failed record write

Separate fix, not part of the WebP change. Reproduced during #133 review
in PHPUnit: keep one original, veto `_open_optimizer` updates for that
attachment, then call `FileStore::replace_optimized`. It returned success
with new bytes and no file record. Lift the veto and uninstall with
`images=restore`: the new bytes remain and the only saved copy is gone.
`RestoreAll::restorable` skipped the attachment, so it was not on the
list excluded from the subsequent purge.

1. Turn that probe into a regression test. Also exercise a second
   optimization with an existing record and a file changed by another
   writer. Check the actual bytes and ability to restore, not just status.
2. Make success require a persisted matching record. Preserve the prior
   live bytes and record on a failed write. Do not use the WebP discard
   policy: the previous live file need not equal the saved original.
3. Protect sites already in this state. Before restore-on-uninstall
   purges a saved copy, distinguish a live file already back to its
   original bytes from a missing or unverifiable optimization record.
   Preserve ambiguous copies without overwriting the live file. Test
   both the single-file and mixed-size cases and the 0.9.9 upgrade.

## 5. Make the two cross-file operations explicit

After the deletion and rename rules are settled, replace `forget_file`
with an explicitly named invalidation operation near `Reconciler`. Route
known rewrites from `StaleGuard` and `JobService` through it. Do not change
lock timeout policy in a code move. Remove redundant forwarding methods
only where their replacement leaves one clear owner.

Share the locked restore work between `MediaController` and `RestoreAll`.
Preserve the panel's no-originals error, batch selection/counting,
uninstall's inactive-job exception and hook timing. Keep the lock through
the panel status read. Reuse one post-reconciliation file set. Do not
force all three callers through an HTTP-shaped result.

Use `MediaControllerTest`, `RestoreAllTest` and `VersionLifecycleTest` to
compare the same mixed outcome: restored, modified and failed keys. Check
the actual restored bytes, WordPress lengths (including edit backups),
retained originals, surviving versions and one cache notification. Keep
the owner-deletion handover case in `SharedFilesTest`. If the extraction
only moves conditionals into flags or duplicates the loop, leave it out.

**Done when:** the common path reads in operation order and the screens
only differ where their contracts differ. No storage or protocol changes
in this step.

## Review and stopping rules

- Start with steps 1 and 2 as the originals work. Review 3 and 4 as
  WebP work. Reassess step 5 against the resulting code, not a target
  class count. Stop if the remaining complexity describes real differences.
- Change tests alongside the rule they protect. For example, rename
  `FileStoreTest.php:32` to describe final bytes, length and state unless
  it actually observes publication. A failed-copy test proves preservation
  on failure, not concurrent visibility. Don't delete a test just because
  it uses synthetic bytes below the image-validation boundary.
- During implementation use `bin/check php` for PHP changes and the
  relevant JS and browser checks for UI changes. Run the full project
  check before each commit. Use disposable sites for real site-wide
  deletion, failed-restore uninstall and reinstall. Exercise the 0.9.9
  upgrade and restore path for changes affecting restore data. Verify
  shared-file behavior with the existing simulated integration and label
  it as such, not as a live Polylang test.
- No queue redesign, new file inventory, automated orphan cleanup or
  general compatibility pass. Record any approved deviation and the
  observed test results here when implementation starts.

## Outcome

1. Consolidated listed-copy removal and checked manifest saves. Moved
   reconciliation error propagation forward from step 2 so a failed
   manifest update can stop a job or restore. Full checks passed on a
   disposable current WordPress site (133 browser tests passed, 19 skipped).
   The dev site's newer schema pauses this branch, so it was not downgraded.
2. Required unique matches in both directions and verified the original
   before moving it. A failed metadata save attempts to move the copy back.
   Bulk now skips a conflict with a named reason instead of leaving it
   waiting indefinitely; the new browser-facing reason bumps the protocol.
   Both PHP suites passed (450 tests each, 3 single-site skips), as did
   the full check on disposable WordPress (133 browser passes, 19 skips).
   The failure tests veto writes, not a process kill between writes.
3. Checked recorded WebP checksums at the write boundary. New names
   require hard links; hosts without them fail closed. Owned replacements
   recheck after staging, but cannot lock out unrelated external writers
   between the final check and rename or delete. The first browser run
   found six test versions without recorded checksums. Corrected the
   delivery fixture, not the ownership rule. Full checks passed on the
   disposable site (458 PHP tests per mode, 133 browser passes).
4. Withdraw delivery records before deleting verified WebPs. If deletion
   fails, notify caches and report the remaining path for manual cleanup.
   If withdrawing the record fails, leave the bytes alone. Background
   operations without a result screen report problems in the PHP error log.
   No retry state was added. The new responses bump the REST protocol to 6.
   PHP tests blocked real deletions and checked delivery, cache notification
   and regeneration. The browser test used a stubbed failure to check the
   visible and spoken warning. Full checks passed on disposable WordPress
   (461 PHP tests per mode, 283 JavaScript passes, 134 Chromium passes).
   Review found that a failed withdrawal still deleted the file. It now
   stops before deletion. Replacements withdraw the old record first;
   publication and rename both verify and remove unregistered output on
   a failed save. The obsolete WebP name is still retired. Restore keeps
   the original-file hook separate from the caller's cleanup report.

Before step 5: reproduced the first and second replacement failures and
the loss of a previously unrecorded image's backup on uninstall. Stage
the replacement, read back the saved record, then recheck the live and
staged bytes before publishing. A failed publish attempts to undo the
record. The database and filesystem are not one transaction: process
termination between saving and publishing or a failed undo can still
leave a mismatched record. Restore-on-uninstall now checks the live bytes
against all usable originals before purging an attachment's copies,
independently of restore selection and counts. Explicit deletion is
unchanged. Full checks passed (470 PHP tests per mode, 283 JS passes,
135 Chromium passes including upgrade and restore from 0.9.9).

5. `Reconciler::invalidate_file` coordinates WebP retirement, obsolete
   copy removal and record cleanup for both rewrites and removals.
   `OriginalStore::discard_obsolete` handles only the saved copy. Removed
   the forwarding `Versions::move` method. Panel and batch restore share
   reconciliation and selection, then pass that same snapshot to restore.
   Kept lock scope, busy checks and the panel's empty-selection error in
   the callers rather than introducing mode flags. No storage or protocol
   changes.

   Used one mixed fixture in `VersionLifecycleTest` through both the panel
   REST route and Tools batch instead of duplicating it across test classes.
   Verified restored edit backups, a later edit, a missing copy, retained
   WebP, WordPress file length and one cache notification per operation.
   Full checks passed (477 PHP tests per mode including simulated sharing,
   283 JS passes, 135 Chromium passes including the 0.9.9 upgrade and
   restore). No live Polylang installation was used.

## Rule refinements before releasing 0.9.12

1. Supersede step 3's hard-link requirement. Use the same staged rename
   for new and existing WebPs. Keep both ownership checks, but do not
   promise coordination with another writer between the last check and
   rename. Verify creation with PHP's `link` disabled.
2. A checksum mismatch does not establish a rewrite. Preserve saved
   originals on unexplained changes, withdraw affected WebPs, and report
   the file for manual review. Skip the attachment in Bulk. If both the
   live file and the saved copy match the original checksum, clear the
   outdated result and proceed. Keep the existing rules for observed
   WordPress rewrites and for missing local files. No new deletion action.

### Outcome

- Verified new WebP creation and a move with PHP `link` disabled on the
  disposable site. An occupied, unclaimed name was refused.
- Reproduced a stopped second optimization by saving its record without
  publishing its file. Two retries leave the first optimized image and
  the saved original intact. Restore skips the unrecognized bytes.
  `Reconciler` now prepares files for job selection separately from
  invalidating known rewrites. No new stored state or recovery queue.
- The standard checks passed, including upgrade and restore from 0.9.9.
  The new Bulk test verified the affected size's filename in the log
  and completion of the other image in Chromium, Firefox and WebKit.
  The optional full browser run was not clean: four Firefox crashes in
  accessibility scans and one WebKit navigation failure also occurred
  on unchanged main. A WebKit queue timeout on rerun passed in isolation.
  WP Offload Media coverage uses simulated hooks, not a live bucket.
- PR #136 review: a selective veto of WebP record removal let the JPEG
  record disappear and a job start. That hid the mismatch on retry.
  Finish checking all changed sizes, then stop before clearing any JPEG
  records if withdrawal failed. Bulk logs the affected WebP paths and
  skips the image (protocol 8). A later attempt can withdraw the records
  once writes work again. A leftover file after successful withdrawal
  still calls for manual cleanup, not a blocked job.

### Follow-up: replaced and regenerated images

The second rule also refused images replaced under the same name and
`-scaled` files WordPress had just rebuilt, which #19 and #25 had handled.
Those files are written before WordPress names the attachment, so
`StaleGuard` couldn't observe the write. It now checks again when
`wp_generate_attachment_metadata` runs with `create`: a file that differs
from its record and is newer than it was rewritten, so it starts over.
A record is saved before its file is published, so after an interrupted
optimization the file isn't newer than the record and the original stays.
Equal times (whole seconds) don't tell which came first, so they stop too.
Mismatches found at any other time still stop the image.

Checked with Enable Media Replace 4.2.3 and Regenerate Thumbnails 3.1.6 on
WordPress 7.2: refused before, queued and optimized from the new file after.
`wp media regenerate` worked both before and after.

### Follow-up: originals of files changed and then renamed

A file changed by another tool and then renamed matches nothing, so
`Reconciler::reconcile()` took it for deleted and deleted its original, on
Restore and on every job start. A file replaced under a new name looks the
same afterwards (Enable Media Replace's "replace and search"; Phoenix Media
Rename copies and unlinks), so stopping would refuse ordinary replacements.

- The original of a main file is now moved to a name of its own
  (`photo~oo-kept-xxxxxxxx.jpg`) when the attachment has a new main file
  that matches nothing. The image goes on; the log names the copy.
- Kept originals are recognized by that name. WordPress strips `~` from
  upload names, so an upload can't be called like one (Copilot on #139:
  with a dot, a kept copy that was downloaded and uploaded again could).
- The new name matters: `OriginalStore::keep()` adopts an unlisted copy at
  a file's path, so a later upload with the old name would have taken the
  other image's original for its own.
- Sizes, `-scaled` and `-rotated` files are still forgotten, as is a main
  file deleted without a new one. Their originals can be made again, or
  the deletion was meant.
- No new stored fields: the manifest entry only has another key.
- An automatic job that is refused or can't be queued gets a log record
  (protocol 9 for the new reasons).

Cost: each replacement under a new name leaves the old original until the
image or its originals are deleted. There is no automatic cleanup: the kept
file may be the only untouched copy of a picture (maintainer, 2026-12-22).

After 0.9.12: a line in the Optimization panel that says an older original is
kept and how big it is, with a button that deletes only that file. "Delete
originals" also deletes the current picture's original.
