# Plan: safer image file operations

Status: approved and implemented. This plan implements the decisions
discussed in [image-boundary-investigation.md](image-boundary-investigation.md).

## Aim

Make the existing file and record operations safer without introducing an
image-object hierarchy, a background retry service or a general filesystem
framework. Keep the shared restore operation already evaluated on this
branch. Address the concrete failures in [findings.md](findings.md), not
the number of deletion calls or the number of classes.

An attachment operation must not claim a file was deleted, restored or
preserved when that did not happen. A file's name alone is not proof that
the plugin owns it. A filesystem write and a database update are not one
transaction.

## Decisions and limits

The discussion established:

- Never delete an unreferenced original merely because its manifest is
  missing. A restored database or an interrupted operation may need it.
- Do not add automatic retries for an original that cannot follow a rename.
  Preserve the bytes and log the conflict; a summary is optional.
- Prefer the simpler shared restore operation to the object pilot.

The approved tradeoffs are:

1. **Rename conflict:** preserve the old original for manual recovery and
   log its old and new names, rather than maintaining an automatic Restore
   association. This means the normal Restore action may not reach that
   copy, and logs can be pruned.
2. **Version ownership:** permit overwrite or deletion of an existing
   version only when a plugin record and matching checksum support it.
   Otherwise leave it alone, do not advertise it and report a conflict.
3. **Failed deletion:** while the attachment remains, retain the information
   needed for a user to try Delete again, but mark the version
   non-deliverable. After WordPress deletes the attachment, log cleanup
   failures without adding a site-wide retry ledger. This can leave a WebP
   file on disk with no later automatic retry.
4. **WordPress rewriting a size:** replace the current unlocked destructive
   fallback only after agreeing on a way to avoid using stale data while
   cleanup is deferred. Do not silently skip cleanup and trust old records.

In particular, logging alone does not make a retained original restorable,
and an attachment lock does not prevent another plugin from writing.

## Step 1: Preserve originals when a rename fails

**Goal:** a conflicting destination or failed move must not destroy the
only retained original.

- In [Reconciler](../../../includes/Originals/Reconciler.php), separate a
  successful move from a failed move. Leave both the old original and any
  conflicting destination untouched. Continue a normal successful rename
  as before.
- For the proposed log-only approach, record the attachment and the old and
  new relative names in an administrator-accessible log. Inspect the
  existing job-oriented [Logger](../../../includes/Log/Logger.php) before
  choosing how to record non-job events; do not assume it already supports
  them. Do not expose absolute server paths to unauthorized users.
- Ensure another reconciliation cannot later delete the preserved copy.
  [OriginalStore::keep](../../../includes/Originals/OriginalStore.php)
  currently adopts an unreferenced original at the expected path. A reused
  name must not cause the preserved copy to be adopted as the original of a
  different image. Prefer an explicit conflict and no optimization when
  ownership cannot be established; do not overwrite or delete the file.
  This also affects recovery of interrupted original writes, so document and
  test the tradeoff before changing adoption.
- Do not add a queue or automatic retry. Do not add a summary screen unless
  the log is inadequate and the maintainer approves one. If the operation
  cannot record or report a conflict, do not silently claim success.
- If the chosen preservation or logging mechanism changes stored data or the
  originals layout, apply the migration and upgrade rules below. A log is
  not durable protection against later deletion: it is subject to retention.

**Acceptance tests:** through a real reconciliation entry point, create a
renamed optimized image and a different file at the new original's
destination. Assert both copies' bytes, the reported/logged conflict and
the image state. Repeat reconciliation and reuse the old filename; neither
may delete or adopt the preserved original for the wrong image. Exercise
an actual move failure, a successful rename, and the interrupted-write
adoption case. Keep shared-attachment behavior intact.

**Depends on:** approval of the log-only/manual-recovery tradeoff.

## Step 2: Guard WebP ownership and report failed deletion

**Goal:** an unknown or externally replaced sidecar is never knowingly
overwritten or deleted, and a failed deletion is not reported as success.
Keep ownership checks and the failure result together so that an intermediate
commit does not refuse a deletion but then discard its only record.

- Put the file-safety rule in
  [FilePolicy](../../../includes/Media/FilePolicy.php) and the corresponding
  writes and deletions in [FileStore](../../../includes/Media/FileStore.php).
  Check path safety, recorded identity and the on-disk checksum before
  destructive operations. Cover both writing and deletion, including
  rejected worker results and rename cleanup. A missing record or checksum
  is not proof of ownership.
- Treat a changed recorded sidecar as a conflict, not as a file the plugin
  can safely delete. Do not silently adopt a file solely because it occupies
  the expected name. Preserve shared-attachment handover.
- For a known file that cannot be deleted while its attachment exists,
  preserve its ownership information for a **user-initiated** retry and
  mark it non-deliverable. Update every reader, including
  [Delivery](../../../includes/Front/Delivery.php),
  [Versions](../../../includes/Media/Versions.php) and the media panel, so
  the retained cleanup record is not mistaken for a usable WebP. A
  conflicting file whose checksum changed is not safe to delete on retry
  unless ownership is established again.
- Propagate deleted, failed and conflicting outcomes to the relevant
  operation and [StorageController](../../../includes/Rest/StorageController.php).
  Make the Tools page report partial failure and accurate remaining usage,
  rather than a success count for attempted deletions. Announce results and
  errors once, following the existing accessibility conventions.
- Invalidate the affected page/version caches when a version becomes
  non-deliverable, even if its file remains. A previously cached or directly
  requested URL can still serve the file; do not promise otherwise.
- On attachment deletion, preserve the existing shared-file handover. If
  cleanup fails after WordPress removes the attachment, log it where
  possible; do not introduce a durable site-wide retry ledger in this plan.
  Never delete an unreferenced original. Be explicit that old logs can be
  pruned and an orphaned WebP may need manual cleanup.
- Review check-then-write races: the attachment lock does not bind other
  plugins or the filesystem. Do not present a pre-write checksum check as
  an atomic ownership guarantee. If a safe no-overwrite operation cannot be
  implemented on supported filesystems, stop and discuss the limitation.

**Acceptance tests:** start with known disk bytes and records and invoke real
worker and deletion entry points. Cover unrecorded sidecars, a recorded
sidecar replaced with different bytes, a matching owned version, a failed or
skipped worker version, and a `wp_delete_file` veto. Assert file bytes,
records, delivery, cache notification, response and usage. Remove the veto
and show that a user-initiated repeat deletes only the still-matching owned
file. Exercise partial site-wide deletion, attachment deletion and shared
handover. The shared-file test must prove version paths were not sent for
deletion, not merely prevent every deletion with a broad filter.

**Depends on:** approval of the ownership and cleanup tradeoffs. If Step 1
changes how reconciliation moves versions, complete Step 1 first.

## Step 3: Decide and test the WordPress rewrite boundary

**Goal:** a rewritten WordPress size must not use an older original or
sidecar, and a lock timeout must not run destructive cleanup against
concurrent plugin work without an agreed safety rule.

- Trace [StaleGuard](../../../includes/Originals/StaleGuard.php), job
  creation, source reads, restore and front-end delivery. The WordPress
  callback happens after the size write; waiting for the plugin lock cannot
  undo that write.
- Before coding, propose the smallest reliable way to make the affected
  file ineligible for stale-original use and stale-version delivery until
  it can be reconciled under the attachment lock. Include what happens if
  that invalidation cannot be persisted, and obtain approval. Do not replace
  the current fallback with a silent no-op, or add a background queue by
  default.
- Keep the queue's fresh lease check, file changes and result recording in
  the existing attachment lock. Do not introduce nested locks casually.
  State clearly what remains possible when another plugin writes after a
  check; no plugin-only lock can prevent it.
- If the chosen approach hashes files or changes other performance-sensitive
  work, measure the relevant operation before and after. Do not add hashing
  on every page view without a measured and approved tradeoff.

**Acceptance tests:** use a second database connection to hold the actual
attachment lock while WordPress rewrites a size. Verify the timeout path
does not delete an original or sidecar being used by the locked operation,
does not lose an unrelated record, and does not let the plugin use the old
original or advertise the old version after it detects the rewrite. Then
release the lock and verify the agreed cleanup/reconciliation behavior.
Also cover normal regeneration, upload metadata filtering, restore, and a
worker result racing cancellation or lease replacement.

**Depends on:** approval of the specific invalidation design. Coordinate
with Step 2's non-deliverable version state rather than inventing a second
one. The marker design below was approved.

### Rewrite marker design

The maintainer accepted logging, rather than a fail-closed guarantee, if the
marker cannot be saved. Avoid checksumming images on page views.

- When WordPress reports a size write, immediately add a separate marker for
  that file before waiting for the attachment lock. Keep markers outside the
  serialized image state so a concurrent state update cannot overwrite one.
  Each write gets its own marker: cleanup removes only the markers it observed,
  never a newer concurrent write.
- While marked, do not serve the old WebP or use the old original for a
  preview, optimization, or restore. Recheck before accepting worker results
  under the attachment lock. Invalidate affected caches when marking.
- With the lock, reconcile the marked file's old original, version and
  records. Clear the observed   marker only after the remaining state is safe
  and saved. If the lock or a required save fails, leave it marked. A later
  job start, restore, or worker result for the marked file can reconcile it
  under the lock; do not schedule a background retry. Keep failed WebP cleanup
  non-deliverable using Step 2's existing state.
- If adding the marker fails, log the attachment and relative file key. If
  the plugin log also fails, use the existing server-log fallback. WordPress
  has already written the size: an old record may still be used. This is the
  accepted failure tradeoff, not a fail-closed guarantee.
- Account for markers when shared-file ownership is handed over, attachments
  are deleted and plugin data is uninstalled. Add the numbered migration and
  tests required for the new stored data.

The marker protects only writes the callback observes. It cannot cover a
write before the callback runs, an external write that bypasses it, or a
third party changing a file after a check. It also cannot recall cached pages
or direct URLs. The separate Step 2 case where an externally replaced WebP
cannot be marked non-deliverable remains unresolved.

Test a real second-connection lock timeout, including unrelated records,
original and WebP reads, concurrent newer markers, failed marker and state
saves, cache notification, successful later reconciliation, shared handover,
normal size generation, restore, and a cancelled or replaced worker lease.

## Compatibility, validation and workflow

- Keep changes to rules and file writes in `FilePolicy` and `FileStore`;
  use existing helpers and preserve PHP 8.0 and WordPress 6.6 support.
- Any change to stored options, meta, table rows or JSON gets a numbered,
  resumable, idempotent step in
  [Migrations.php](../../../includes/Install/Migrations.php), with migration
  tests. Readers use only the current shape. Do not assume a new optional
  field is exempt.
- Any change to REST request/response shapes or other data read by an open
  page requires a `Plugin::REST_PROTOCOL` bump. Update directly related
  documentation and [hooks.md](../../../docs/hooks.md) if hook behavior
  changes.
- Any change to `_open_optimizer`, `_open_optimizer_originals`, the originals
  suffix or originals layout requires a real 0.9.9 zip upgrade and byte-for-
  byte restore test on a disposable compat site. The existing
  [upgrade.spec.mjs](../../../tests/e2e/upgrade.spec.mjs) documents the
  `OO_UPGRADE_FROM` invocation. Never reset a site containing the
  maintainer's data.
- Use focused PHP tests plus relevant JavaScript and end-to-end tests for
  each step. Run destructive site-wide behavior only on a disposable compat
  site; development-site stubs test the UI, not server deletion. Ask whether
  the development site is free before WordPress or end-to-end tests there.
- Run the full `bin/check` before each code commit, and do not edit files
  while its end-to-end tests run. Commit one approved step at a time, push it,
  and use `bin/check --mark` only after a passing full run. Record results
  and deviations below.

## Outside this plan

The unchecked metadata-write failure identified in
[findings.md](findings.md) needs its own decision and focused fault tests.
Do check and report writes introduced or changed by the approved steps; do
not claim those checks fix all interrupted-write recovery. Broader lifecycle
redesign, deletion of unknown files, a new automatic recovery service and
general test cleanup are also out of scope.

## Outcome

PR review follow-up: WebP copies are now verified at a temporary path and
published without overwriting an occupied destination. Publication requires
hard-link support; when it is unavailable the write fails, and an earlier
WebP may already have been removed. Original copies still use exclusive
creation without hard links. If a source replacement fails after invalidation,
only unchanged, verified versions without a pending rewrite are made
deliverable again. The failed source write is still reported. Other processes
can change files after these checks.

The full check passed after these fixes: both PHPUnit modes (486 tests each),
PHP and JavaScript checks, build, and Chromium (143 passed, 13 skipped).

Step 3 is implemented. A separate marker prevents an observed rewritten size
from using its old original or WebP while reconciliation waits for the lock.
The marker is removed only after the old state is safely reconciled; a newer
marker is not cleared with it. A failed marker write is logged but can leave
old data usable, as accepted above. The separate external-WebP metadata failure
remains unresolved.

The full check passed: both PHPUnit modes (480 tests each), PHP and JavaScript
checks, build, and Chromium (136 passed, 20 skipped). The rewrite-failure log
test also passed in Chromium, Firefox and WebKit. The 0.9.9 upgrade and
byte-for-byte restore passed on the disposable WordPress 6.6 site.

A local in-process benchmark used one image, warm caches and the median of
three samples. One thousand delivery calls took 61.1 ms before and 63.8 ms
after. Three hundred simulated size callbacks took 28.4 ms before and
192.6 ms after, about 0.55 ms extra per callback. This excludes real resizing
and does not measure a remote database or filesystem.

For Step 2, the maintainer chose to defer one fail-closed case to the Step 3
design: if another process replaces a recorded WebP and the plugin cannot
persist its non-deliverable state, the old record may still advertise that
file. Plugin-controlled source replacements are stopped before the source is
changed if invalidation cannot be saved. Checksum checks and a plugin lock
cannot prevent another process from changing a file after a check.

Step 2 is implemented. An owned version needs a record and matching checksum;
unknown and changed files are preserved. Failed cleanup remains recorded and
non-deliverable while the attachment exists, for a user-initiated retry.
Attachment deletion logs cleanup failures instead. A failed exclusive copy can
leave an unreferenced file requiring manual inspection. Direct URLs and cached
pages may still serve a retained file.

The final full check passed: both PHPUnit modes (470 tests each), PHP and
JavaScript checks, build, and Chromium (135 passed, 20 skipped). The focused
partial-deletion tests also passed in Chromium, Firefox and WebKit on the
disposable site. The 0.9.9 upgrade and byte-for-byte restore passed on
WordPress 6.6 with the final code. The full cross-browser limitation described
below still applies.

Step 1 is implemented. New copies are created exclusively rather than
overwriting an existing path; moving an original copies it to an exclusively
created destination before removing its old path. An interrupted or failed
copy can leave an incomplete, unreferenced file that blocks later creation and
requires manual inspection. This avoids depending on hard links and does not
make filesystem and manifest writes atomic. A failed manifest write is
reported and the copy is left on disk. The existing unlocked WordPress rewrite
fallback can also leave an unreferenced copy that is no longer adopted; its
replacement is the separate Step 3 decision.

The 0.9.9 upgrade-and-restore test passed on a disposable WordPress 6.6 site.
The first full check passed PHP, JavaScript, the build and Chromium; Firefox
and WebKit were missing and were installed for a repeat. On the repeat, PHP,
JavaScript and the build passed. Four Firefox tests crashed during axe
analysis, and the run ended during WebKit with a Node `ECONNRESET` before a
final Playwright summary. The new log test was reached in all three browsers
without a reported failure. All four Firefox crashes also reproduced against
the unchanged `59f8a7a` baseline on the disposable site. A subsequent
standard full check passed, including Chromium (141 passed, 12 skipped).
The new rename-conflict log test also passed separately in Firefox and WebKit
on the disposable site. The cross-browser check remains incomplete; the
connection reset remains unexplained.

Firefox 159's content process segfaults during the failing scans. On a
selected-images Bulk form, the `aria-allowed-attr` rule alone reproduces the
crash; disabling only that rule does not prevent it. The same form copied into
a static page scans successfully. All four failures also reproduced against
unmodified `main` (`1e9abe1`), before this investigation's code changes.
These observations do not explain why earlier agents' Firefox runs passed.

Separately, a local test reproduced an unhandled `EPIPE` in the test proxy:
a rejected CONNECT request can reset before its socket has an error handler.
This confirms a proxy bug, but does not prove it caused the earlier
`ECONNRESET`.

The installed npm packages match the lockfile, but are not all current:
Playwright is 1.65.2 (latest 1.66.0); axe-playwright and axe-core are
current at 4.14.1. The project selects Node 24 LTS; its latest 24.24.0
runtime was installed after the check. No npm dependencies were updated.
