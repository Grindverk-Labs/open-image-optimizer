# Investigation: should an image manage its own files and records?

Reviewed 2026-12-16 on `1e9abe1`. This is a design investigation, not an
implementation plan or approval to change behavior.

## Recommendation

**Yes, try an attachment-level operation boundary, but do not build a new
object model for the entire plugin first.** An image operation should own the
coordination of its file changes and the records that describe those changes.
The benefit is that callers ask for a complete operation instead of knowing
which combination of `FileSet`, `State`, `OriginalStore`, `Versions` and
`FileStore` to call.

The meaningful change is the boundary, not the PHP syntax. A small object
identified by attachment ID is reasonable; a service accepting that ID could
provide the same guarantee. Neither is useful if it only forwards to all the
same public methods and leaves callers responsible for coordinating them.

Try this on **restore**, where both single-image and site-wide paths already
repeat the same coordination. Then evaluate it against a second operation
before deciding whether to extend it to optimization and deletion. Keep
urgent data-loss fixes independently actionable while this is considered.

## Why the current boundary is hard to reason about

An image is not represented by one record:

| What | Where | Authority and limitation |
|---|---|---|
| Current file, sizes, pre-scaling image and edit backups | WordPress attachment and post meta | WordPress and other plugins can change these. Some file names can be shared. |
| Optimized files, version records and declined outcomes | `_open_optimizer` post meta | Plugin's description of what it wrote or tried, keyed by uploads-relative path. |
| Kept originals | `_open_optimizer_originals` post meta plus the originals directory | The manifest is needed to find and restore the bytes. A file can exist without an entry, and vice versa. |
| Actual bytes | Uploads and originals directories | The filesystem can disagree with metadata or reject an operation. |
| Jobs, leases and results | Plugin queue/bulk tables | Work state, not the authoritative list of all image files. |
| Original storage total | `open_optimizer_originals_bytes` option | Cached aggregate, recalculated from manifests. |

[FileSet](../../../includes/Media/FileSet.php#L26) already brings several of
these together for **reading**. It is not the owner of their lifecycle.
[State](../../../includes/Media/State.php#L46) writes post meta;
[FileStore](../../../includes/Media/FileStore.php#L21) writes some files and
some records; [OriginalStore](../../../includes/Originals/OriginalStore.php#L31),
[Versions](../../../includes/Media/Versions.php#L20) and
[Reconciler](../../../includes/Originals/Reconciler.php#L22) coordinate
different parts of a change.

For example, the single-image restore endpoint takes the attachment lock,
checks whether a job is active, reconciles, checks for originals and calls
restore ([MediaController.php](../../../includes/Rest/MediaController.php#L431)).
The site-wide restore takes a lock, checks for a job, reconciles and calls the
same restore separately
([RestoreAll.php](../../../includes/Originals/RestoreAll.php#L64)).
`OriginalStore::restore()` then writes files, updates sizes, removes
optimization records, removes versions and purges caches. Knowing what
restore means requires following all of these pieces.

The worker result has a similar split: the queue locks and rechecks the
lease, [Replacer](../../../includes/Media/Replacer.php#L31) keeps an original
and replaces the file, and
[Versions::settle](../../../includes/Media/Versions.php#L155) handles its
sidecars. The queue then records the job outcome
([JobService.php](../../../includes/Queue/JobService.php#L508)).

## Alternatives

| Option | Benefit | Cost / limitation |
|---|---|---|
| Strengthen the existing functions and keep today's organization | Smallest immediate changes. `FileStore` can enforce sidecar ownership and report failures without a new abstraction. | Callers still need to assemble whole operations, locks and records correctly. This is a valid fallback if a pilot cannot reduce that coordination. |
| Attachment-level image operation boundary | Fits WordPress's attachment ID, post meta, current attachment locks and multi-file restore. Can give callers one place to request a complete operation. | Must still handle file-level identity and shared files; careless locking can conflict with the queue. An extra facade alone adds complexity. |
| Independent object per physical file | Makes a source, its original and its sidecars explicit at file granularity. | WordPress exposes an attachment containing multiple sizes, possible edit backups and shared files. Whole-image restore, metadata and locks would still need a coordinator. A file object per size is not justified yet. |
| New image table or a single serialized record | Could consolidate some plugin-owned metadata. | A database migration and recovery design would be required. WordPress metadata, external changes and disk writes would remain separate. No evidence yet that moving the records is needed to improve the operation boundary. |

The recommended experiment is the second option, using the existing stored
data initially. Do not introduce a persistent row, a file-object hierarchy or
a new generic filesystem framework as a prerequisite.

## What the boundary would own

The following is illustrative, not a proposed final API:

```text
image(id).restore()
image(id).purgeOriginals()
image(id).acceptResult(fileKey, result)
image(id).reconcileExternalChanges()
```

An operation would:

1. Work with the attachment ID and resolve the relevant current and recorded
   files. A missing file is a state to report, not a reason an image object
   cannot exist.
2. Coordinate the necessary lock and re-read state inside it. Check ownership,
   path containment, checksums and the specific operation's preconditions.
3. Perform the file and record changes together as a **lifecycle operation**.
   Keep the differing rules for originals, optimized files and versions.
4. Report complete, partial or failed outcomes with enough detail for its
   caller to act. Trigger or return the information needed for cache purges
   and WordPress metadata updates.

`Disk`-like byte operations and WordPress metadata access can remain small
internal helpers. WordPress hook adapters, REST controllers, queue scheduling,
site-wide iteration and presentation should remain outside the image boundary.
The design only wins if the moved orchestration and obsolete forwarding
methods actually disappear.

### Permissions are more than one check

An image operation should centralize **file safety**: whether the path is
within the permitted root, whether the plugin can establish ownership, what
bytes are present, whether the filesystem accepts the write or delete, and
whether another operation conflicts.

**User authorization stays at the entry point.** REST currently distinguishes
permission to optimize from permission to delete originals
([MediaController.php](../../../includes/Rest/MediaController.php#L169)).
Upload hooks, uninstall and WordPress deletion hooks do not all have the same
interactive user. Do not make those paths impersonate an administrator or
provide a public flag that skips authorization. For worker results, the queue
must also recheck the job and lease under the lock before writing
([JobService.php](../../../includes/Queue/JobService.php#L508)).

### Locks must cover the whole operation, not just the image call

The current attachment lock also coordinates queue changes. In particular,
`JobService::record()` checks the fresh lease and writes the result while
holding it. Bulk preparation holds the attachment lock while generating
sizes and creating a job
([BulkService.php](../../../includes/Bulk/BulkService.php#L230)).
Wrapping only `image.acceptResult()` in a new lock would leave the job check
outside the protected operation, or introduce nested locking whose order is
unclear.

One possible shape is a **lock-scoped image operation**: the caller enters
one attachment-locked scope, rechecks any job/lease there, and invokes image
changes in that same scope. The restore gate remains coordinated as it is
today. The exact API must make it clear who owns the lock and prevent callers
from accidentally using an unlocked write path. This is a design constraint,
not a claim that the current locks protect changes by WordPress or other
plugins: they generally do not participate in them.

There are existing exceptions that cannot be hidden:

- [StaleGuard](../../../includes/Originals/StaleGuard.php#L88) deliberately
  forgets a rewritten size even if it cannot acquire the attachment lock.
  Changing that tradeoff requires an explicit decision.
- Site-wide original and version deletion currently check for active jobs at
  the site-action boundary; unlike restore, their iteration does not simply
  call the existing locked per-image REST action. A new per-image boundary
  must account for both operation-wide and per-image concurrency rather than
  assuming the initial check locks the site.
- On attachment deletion,
  [OriginalStore](../../../includes/Originals/OriginalStore.php#L70) hands
  records to an heir or purges; WordPress then removes the post meta. A
  return value from the deletion hook does not itself stop WordPress deleting
  the attachment. What happens when cleanup fails needs its own decision.

## Does it handle the difficult cases?

| Scenario | What the image boundary can do | What still needs a rule or external cooperation |
|---|---|---|
| File missing or changed | Compare the current file and plugin records at operation time; report missing, changed or restorable. | Other plugins can change bytes after a check. A plugin lock cannot prevent their writes. |
| Unknown or changed WebP sidecar | Put the check and resulting record update in the same version operation. | Decide what counts as ownership and whether to leave, adopt or replace an unrecorded file. A recorded checksum helps detect change but is not a filesystem transaction. |
| Delete vetoed or disk full | Keep a useful outcome and enough tracking to retry or report the failure. | A non-servable WebP and a retained original have different safety requirements. A failed operation must not masquerade as success. |
| Original cannot move after rename | Stop the rename operation from discarding a recoverable original. | Decide where the old original remains recorded and how the next reconcile and restore find it. Merely moving a method to an object does not solve this. |
| Database save fails or request ends | Check writes, define ordering and recover from recorded intermediate states where possible. | Disk rename and WordPress database writes are not one atomic transaction. Recovery and idempotent retry must be designed and tested. |
| Shared attachments | Coordinate handover before plugin-owned files are removed. | [SharedFiles](../../../includes/Media/SharedFiles.php#L12) currently identifies shared attachments mainly by `_wp_attached_file`; it does not prove that every size or arbitrary path has one owner. Two attachment objects can describe the same physical file. |
| WordPress image edit | Include the pre-edit files WordPress keeps when restoring; do not treat them as normal current files to optimize. | Preserve the distinction in [FileSet::backups](../../../includes/Media/FileSet.php#L70). |
| Attachment deleted | Perform plugin cleanup or handover from the WordPress hook while metadata still exists. | A failed cleanup can outlive the post and its manifest. Durable recovery, if required, cannot be guaranteed solely by an object tied to that post. |
| Multisite / uninstall | Create the image boundary in the current site's context; reuse the operation where appropriate. | Uninstall intentionally skips the active-job check for restore and may remove the tables; it is not just an ordinary REST request. Preserve its choice and failure handling. |

One more important integration: upload jobs are created **before** WordPress
saves the final metadata. [UploadHook](../../../includes/Queue/UploadHook.php#L160)
temporarily filters the metadata read so the job sees the new sizes. A new
image loader that always bypasses filters or assumes saved metadata is final
would break uploads. The design must either preserve that behavior or replace
it explicitly, with tests.

## A concrete pilot: restore

Restore is a better first experiment than inventing the full model:

- It has two real entry points that already perform almost the same image
  coordination: the media endpoint and the site-wide batch.
- It exercises current files, edit backups, originals, optimization records,
  versions, metadata sizes and cache notifications.
- The expected behavior is already covered by focused tests. The pilot can
  preserve the stored shape and REST response while showing whether the
  boundary reduces duplicated coordination.

A possible pilot would move the shared **locked reconcile-and-restore**
operation behind one attachment-level entry point and remove that duplicated
orchestration from both callers. Do not merely add a method that forwards to
the old methods while the callers still take care of their ordering.

There are differences to preserve: the single-image endpoint reports no
originals as an error; the batch filters for restorable images and counts
partial, skipped and failed outcomes; uninstall intentionally avoids the
active-job check because the plugin is deactivated. The job check bypass
should be restricted to the uninstall path, not exposed to REST clients.
Restore leaves originals in place, does not overwrite externally changed
files, includes pre-edit backups, and deletes versions except where a file
could not be restored.

**Success criterion:** both entry points use the same operation and no longer
independently assemble its lock, reconcile and file/record steps; existing
observable behavior and safety tests remain intact. If achieving that adds a
class but leaves the same ordering and checks duplicated, stop: strengthening
the existing functions is simpler.

Afterward, evaluate a second operation, such as a worker result, to see
whether the boundary also reduces coordination between the queue, original
and sidecar changes. Do not assume the restore pilot proves that every file
action belongs in the same class.

## Tests for a pilot and subsequent decisions

Test through real operation entry points against disposable fixtures, not a
mock object that only verifies method calls:

1. Single restore and batch restore of an optimized attachment: compare
   original bytes, optimization records, WordPress sizes, sidecars and cache
   notifications.
2. Mixed outcomes: an externally changed file stays untouched; a missing
   original reports failure; the affected version remains as currently
   specified. Check the batch counts and the single-image error separately.
3. WordPress pre-edit backups are restored correctly, and originals remain
   available afterward. Include a shared attachment handover case where
   relevant to a later deletion pilot.
4. An active job and a second connection holding the attachment lock are
   handled correctly. The existing
   [JobServiceTest](../../../tests/php/JobServiceTest.php#L553) already uses a
   second database connection for lock contention; reuse that idea rather
   than claiming a single connection simulates concurrency.
5. Add fault-injection tests when the related failure behavior is chosen:
   metadata save failure, interrupted operation, blocked deletion and a
   sidecar collision. Assert bytes, records and the reported outcome.

Use the existing PHP tests and a disposable compatibility site where needed.
A storage-shape change needs a numbered migration and tests, including the
0.9.9 upgrade and original restore check when restore data changes. A change
to REST or other open-page data needs a `REST_PROTOCOL` bump. A
behavior-preserving internal pilot needs neither merely because it adds an
object.

## Decisions before implementation

1. Is a small restore pilot preferable to strengthening the existing
   functions without introducing an image object? The pilot should be judged
   by removed coordination, not class count.
2. Should an original that cannot follow a rename always be retained and
   recoverable, and how should a conflict be shown?
3. What evidence is sufficient to overwrite or delete a WebP sidecar that
   already exists? What should happen when ownership is unknown?
4. Should a failed deletion remain tracked for retry, and how should partial
   failure be presented, including after WordPress deletes an attachment?
5. Which exceptions to attachment locking are acceptable when WordPress
   changes a file outside the plugin? The existing StaleGuard fallback is a
   concrete case.

These are behavior and recovery choices; they should not be smuggled into a
supposedly mechanical refactor.

## Evidence and limits

Traced the plugin's REST, upload, bulk, worker-result, restore, deletion,
WordPress-edit and uninstall paths; compared the current locks, records and
focused tests. This was source investigation, not an implementation or a
complete concurrency audit. The isolated sidecar probe in
[findings.md](findings.md) is the only runtime experiment relevant here.
No WordPress tests or development-site operations were run.
