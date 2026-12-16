# Investigation plan: managing an image as one unit

## Question

Would one attachment-level object or service make the relationship between
WordPress image files, plugin originals, WebP versions and their records
simpler and safer than the current arrangement?

The initial source investigation was not approval to refactor. The maintainer
subsequently approved code for a behavior-preserving evaluation. Record the
results before proposing a broader implementation.

## Approach

1. **Map the current boundary.** Trace creation, optimization, restore,
   original deletion, version deletion, external file changes and attachment
   deletion. Identify who loads records, checks permissions and ownership,
   takes locks, changes files, saves records and reports errors.
2. **Test a proposed boundary against real scenarios.** Work through a normal
   operation and representative failures: missing or changed files, a
   sidecar collision, an original that cannot be moved or deleted, a failed
   metadata write, shared files, a WordPress image edit and an interrupted
   request. Include background jobs, WordPress hooks, bulk actions and
   uninstall; they do not all have the same user or lifecycle.
3. **Compare options.** Compare the existing organization, a single
   attachment-level operation boundary, and a per-file boundary where it
   materially differs. Identify which responsibilities and existing classes
   would actually be removed or simplified, and which complexities would
   remain. Do not count a new wrapper over unchanged coordination as a win.
4. **Recommend a direction.** Describe an illustrative API, authoritative
   data, lock and authorization boundaries, failure/recovery behavior, and
   how callers use it. Explicitly identify decisions that would change
   behavior, stored data or REST responses.
5. **Propose a safe evaluation path.** Suggest a narrow first operation and
   behavioral tests that would demonstrate whether the design is worthwhile.
   Separate design questions from implementation steps and do not assume the
   maintainer approves a rewrite.

## Evidence and limits

- Start with the existing [deletion findings](findings.md), current source,
  WordPress integration points and focused tests. Earlier 0.9.9 refactor
  metrics are historical, not a description of today's code.
- Prefer concrete call paths and examples over class counts or claims about
  elegance. Distinguish observed code behavior from proposed guarantees.
- Do not use the development site or run WordPress tests without permission.
  Any isolated reproduction must not touch the site's files or database.
- Save the investigation separately in this folder, with tradeoffs,
  unresolved decisions and a recommendation. Update this plan's outcome.

## Outcome

Completed the source investigation, a lock-scoped object pilot and a simpler
shared-restore comparison. The recommendation, alternatives, scenario
analysis, comparison and a second-operation assessment are in
[image-boundary-investigation.md](image-boundary-investigation.md).
The code on this branch is an experiment intended to preserve stored data and
observable behavior, not approval to extend the design. The behavior
decisions it exposes remain open.
