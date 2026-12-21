# Refactoring media operations

Based on [the findings](findings.md), `main` at `1e9abe1`. Proposal, not
an implementation. [Implementation plan](implementation-plan.md).

## Make the common case readable

For one JPEG, I want to be able to answer three questions without following
a job through the queue, the REST controller and several storage classes:

1. What image will WordPress serve?
2. Can the user undo what we did?
3. Is there a WebP we can offer instead?

Those answers are independent. A JPEG that didn't get smaller may have a
WebP. A restored JPEG can still have a saved original. **Don't introduce a
single image status or a class for every combination.** Keep the three
answers separate and put the few operations that change more than one in
plain sight.

### The shape I'd aim for

| Operation | Responsible code | What a reader should see there |
|---|---|---|
| Accept a browser result | `Replacer` for the image, `Versions` for the alternative | Check the leased image, keep a copy if requested, replace and record, then settle versions against what is actually served. A WebP failure doesn't turn a successful JPEG replacement into a failure. |
| Restore an attachment | One restore operation used by the panel, Tools and uninstall | Reconcile names, enumerate once including edit backups, decide and copy per key, update lengths and records, retire versions, notify once. |
| Keep or purge restore copies | `OriginalStore` | Own the manifest and usage together. Never change an upload or a WebP merely to free backup space. |
| Publish, retire or move WebP | `Versions` | Decide whether to offer it, whether we may touch the bytes, and what to report. One decision for all callers, not separate exceptions for jobs, Tools and uninstall. |
| React to an external change | `Reconciler` and the WordPress size hook | Distinguish a known rewrite, a proven rename and an unresolved change. Only a known obsolete source calls for invalidation. |
| Delete an attachment | Existing deletion hook and `SharedFiles` | Hand over to a remaining owner **or** purge copies and versions. WordPress handles the upload. |

These are responsibilities, not six new classes. Keep `FileSet` as the
read view, `FilePolicy` for decisions, `FileStore` for checked physical
changes, `Disk` for the mechanics of publishing a complete file, and
`State` for post meta. Don't move methods just to match that diagram.
In particular, leave the unrelated temporary, probe and guard deletes alone.

**One concrete change:** today `OriginalStore::forget_file()` can delete a
WebP, delete a backup, and clear optimization and decline records. A
failed rename calls it too. Replace that call pattern with an explicit
`invalidate_rewritten_file` operation near reconciliation. It asks
`Versions` to retire the alternatives, `OriginalStore` to discard the
obsolete copy and `State` to clear the old result. A rename failure never
calls it. This removes a reason to know about WebP from backup management.
It doesn't require a generic lifecycle service, event bus or new table.

## Rules worth keeping distinct

### A saved original is not a disposable derivative

Use one removal routine within `OriginalStore` for a **listed** copy. Let
the caller say why it is going away. On confirmed absence remove the entry
and deduct its recorded bytes once. If the copy remains:

| Reason | What remains true |
|---|---|
| User asked to free space | The original is still usable if it was usable before. Report it as kept. |
| WordPress wrote a new image at that key | The previous copy is still counted but must not be used. Mark it stale. |
| A new backup needs the stale copy's place | Don't replace the upload. Report the failed keep. |

Persist removal of a stale entry even if the subsequent keep fails. Do not
deduct its bytes twice on retry. Usage is derived from manifests, not an
independent authority. Never delete a copy just because its manifest is
missing. Do not turn the existing interrupted-write adoption rule into a
general-purpose directory cleanup.

**Refinement before 0.9.12:** distinguish a WordPress size write we
observed from a mismatch discovered later. A checksum identifies bytes,
not the writer. A request can stop after recording the next optimization
but before publishing it. Retire affected WebPs, but never discard a
saved original on this evidence. Stop and name the files for review
unless the live and saved bytes both match the recorded original.

### WebP: make the filename a location, not proof of ownership

For `lake.jpg.webp`, compare the existing bytes with the recorded **WebP**
checksum before a destructive change. `source_sha1` answers a different
question: whether the JPEG changed.

| Destination | Publish | Retire |
|---|---|---|
| Absent | Check again just before publishing. | No disk work; clear obsolete record. |
| Matches our recorded WebP | Replace when the new candidate is accepted. | Remove it and check the result. |
| Unrecorded, changed, or unverifiable | Leave it alone; report a conflict. | Leave it alone; stop advertising it. Don't count it as deleted. |

A move needs both a verified source and a free destination. Check at the
write boundary, not just when scheduling a job. Use staged rename without
requiring hard links. This cannot exclude an external writer between the
last check and rename. Keep hashing off the
page-render path. Invalidate cached public URLs when delivery changes,
even if no bytes were removed.

**Decision (2026-12-17):** if deletion of a verified WebP is blocked, stop
serving it, report that the file remains and relinquish the claim rather
than build automatic retry machinery. A later run treats that occupied
path as unverified. This can leave a file requiring manual cleanup and
prevent regeneration there. It is a deliberate limitation, not successful
deletion. Identify the remaining file by its uploads-relative path so the
administrator can remove it manually. This rule never applies to a restore
copy.

### Restore: share the work, not the presentation

`Rest/MediaController.php:431` and `Originals/RestoreAll.php:68` both
coordinate a lock, a busy check, reconciliation and restore. They have
legitimate differences. The panel returns a no-originals error and fresh
status. Tools preselects candidates and counts outcomes. Uninstall runs
deactivated and ignores abandoned jobs.

Keep those differences at the edges. Share the work **inside** the existing
attachment lock. Let the caller supply an already-checked attachment, not
flags for every screen. In particular, decide "no originals" after
reconciliation but before touching versions. Today the panel enumerates
files to check, then `OriginalStore::restore()` enumerates them again.
Use one snapshot for that decision and the loop. Preserve the existing
distinction between failed, skipped and already-original files. Do not
silently change which versions restore removes as part of this extraction.

## Where I'd narrow support

**Support ordinary renames, not forensic reconstruction.** An unchanged
file moved to a unique, previously unclaimed WordPress path can follow its
record. Require a one-to-one match: two identical thumbnails and two new
names do not establish which backup goes where. If ambiguous, or the
backup destination is occupied, keep the evidence, leave both copies
alone and stop the affected operation with a useful error. Let the user
resolve the conflict and retry. Don't add per-renamer adapters, guessed
matches, a second naming scheme or a background repair queue. A genuinely
removed size is a separate case; preserve the existing deleted-size
behavior in the first pass. Missing local bytes alone do not prove deletion.

**Keep shared attachment support.** It is mostly one lookup and one choice
on deletion (`Media/SharedFiles.php:70-115`). Removing it doesn't eliminate
the need to avoid double optimization or losing the surviving attachment's
backup. Limit the promise to the same attached path, not detecting every
possible shared thumbnail, URL alias or reference in post content. The
other plugin remains responsible for keeping WordPress's shared upload.

**Keep the existing integration boundaries.** Offload's final metadata
save is intentional even with no changed size keys. Removing its hooks
would change a documented workflow, not simplify restore. Keep the
metadata guards and Modern Image Formats opt-out. Don't expand this work
into fetching missing cloud objects or coordinating competing optimizers.
See `Media/Offload.php:13-26,96-112` and `readme.txt:132-152`.

## Would a file-based store simplify this?

| Keep attachment meta | Store one record per site and file key |
|---|---|
| WordPress already supplies the attachment, its size names, edit history and deletion hook. Shared files require an owner and handover. | Shared attachments could point at one record. Deleting a non-final reference would not transfer the file's history. |
| A write updates a whole map. The attachment lock matters. | Independent writes are possible, but membership still has to follow edits, regeneration, reassignment and deletion. A path changes on rename and can be reused. |
| Existing restores and upgrades keep working. | Requires migration, a rule for conflicting histories, a way to find the last reference, and a recovery strategy for mismatches. Still no transaction with the filesystem. |

**Keep attachment meta.** The alternative trades a bounded handover for a
second inventory to keep in sync with WordPress. Revisit if supported
workflows routinely share individual sizes across otherwise unrelated
attachments, not just because several IDs can share a main file.

## What counts as simpler

A maintainer can trace a restore in one place, find one rule for an
occupied WebP, and see why a backup may be removed at each call site.
Tests fail if those rules are broken. Fewer classes, fewer tests or a
smaller diff alone would not demonstrate that.
