# Review brief: bugs in 0.9.11

Written 2026-12-15, after the 0.9.11 release, for a reviewer on another model than the one that wrote most of this
code. Read `AGENTS.md` first: its rules apply here.

## The question

**Can any sequence of events lose an original, replace or delete the wrong file, or leave the plugin's records
disagreeing with the files on disk?**

"Any sequence" includes two tabs, a page closed halfway, a request that dies or is sent twice, a failed database or
disk write, another plugin changing files meanwhile, and an update in the middle of it all.

This is a bug review. It is not a refactoring pass, a style review or a search for things to speed up: the refactor
(PRs #99 to #108), a hardening pass (#117 to #119) and a review of names, comments and structure (#120, #121) are
done.

## Scope

`git diff v0.9.10 v0.9.11`, about 100 files in `includes/`, `src/` and `bin/`. In this order:

| | What | PRs | Start in |
|---|---|---|---|
| 1 | Migration steps 9 to 12, the pause, the uploads caught up afterwards | #122, #123, #124, #127 | `Install/Migrations.php`, `Install/Installer.php` |
| 2 | Settings hash per format; when a file may get bigger; results remembered as "not smaller" | #127 | `Queue/JobService.php`, `Media/Replacer.php`, `Media/Versions.php`, `Bulk/BulkRepository.php` |
| 3 | Originals of files from before an image edit | #125 | `Media/FileSet.php`, `Originals/OriginalStore.php`, `Originals/Reconciler.php` |
| 4 | Pages left open during an update | #122, #128 | `Migrations::gate()`, `Admin/Runner.php`, `src/admin/common/protocol.js`, `src/runner/` |
| 5 | Access checks, leases, path checks and metadata parsers: did the hardening break a valid case? | #117 to #119 | `Rest/`, `Media/FilePolicy.php`, `src/metadata/` |

Follow a call into older code when a question needs it. Don't review older code for its own sake.

## Where to read

- `notes/upgrades.md`: the rules for stored data, the pause, the protocol check, and each step's outcome.
- `notes/settings-per-format.md`: what each hash covers, and the maintainer's decisions on replacing files.
- `notes/audit-brief.md`: the map of the code. It describes 0.9.9, so these parts are out of date:
  - `Copies` is now `Versions`, `StatusPresenter` is `PanelStatus`, `Replace/Replacer.php` is `Media/Replacer.php`,
    and the `/copies` routes are `/versions`.
  - It doesn't know `Media/FilePolicy.php` (the rules on which files may be replaced, restored or deleted, and when),
    `Media/FileStore.php` (every write to image files goes through it) or `Install/Migrations.php`.
  - Its decision "No legacy or migration code before 1.0" no longer holds. `notes/upgrades.md` replaces it.

## What must stay true

Check the code against these. A case that breaks one is a finding.

1. With "keep originals" on, a file is replaced only when a verified original of it exists. An existing original is
   never overwritten.
2. Restoring writes over a file only when it is the one the plugin wrote, and gives back the original byte for byte.
3. A file's name, format, dimensions and URL never change. No file gets larger than its original. An automatic job
   never makes an optimized file larger.
4. A file is optimized again from its kept original, never from the optimized file.
5. A file another attachment uses isn't deleted or changed behind its back.
6. A migration step can run twice, stop after any batch, and fail on any read or write, and still end with the right
   records. No record is marked current by a guess.
7. A page built for another REST protocol can't claim, upload or change anything.
8. WebP versions are only sent to visitors while they match the file they were made from.

## Leads

Places I would look first. They are questions from reading the code, not confirmed bugs.

- **File written, record not.** `FileStore::replace_optimized()` replaces the file, updates the file sizes, and then
  saves the record. If the request ends in between, what do Restore and the next bulk run do?
  `FilePolicy::restore_decision()` treats a file without a matching checksum as changed by another tool.
- **Failed saves.** The migration steps check that their writes worked. Do the everyday writes in `Media/State.php`,
  and the callers that rely on them?
- **Real concurrency.** The locks are MySQL named locks, which one connection can always take again, so PHPUnit can't
  test two requests at once. Check lock order and what is read before the lock is taken. Two parallel requests to a
  compat site can show it.
- **Step 12** works out which settings made each file by matching its old hash. Can a wrong candidate match, or a
  version get a hash that doesn't fit it?
- **The schema that stayed at 8.** Once in four runs, the first admin page after an update left it there without any
  progress recorded; the next request finished it. The cause was never found (`notes/upgrades.md`, PR 2).
- **The pause's exceptions.** Deleting an attachment, front-end delivery and StaleGuard go on while steps run. Can
  one of them read or write a record in its old shape?
- **Remote storage.** The per-format logic has not been tried with WP Offload Media and a real bucket.

## Already known, don't report

- `notes/audit-brief.md` section 4, and the two restore timing cases in the Outcome of `notes/tools-page.md`.
- "Known compatibility issues" in `readme.txt`, and the deviations listed in `notes/upgrades.md`.
- A file handed out just as its page closes waits up to two minutes for its lease to end.
- A page from 0.9.10 or older keeps showing its last progress after the update, without saying to reload. That text is
  the old release's.
- Anything the maintainer decided in those notes. If a decision causes data loss, do report it and name the decision.

## How to work

- **Don't change the plugin's code, and don't open a PR.** The maintainer picks what gets fixed first. Throwaway
  tests and scripts that reproduce a finding are fine.
- Work in your own git worktree outside the site, made from `main` (the tag doesn't have this brief). Run
  `composer install`, `npm ci` and `npm run build` there. If `main` has newer code than `v0.9.11`, say which commit you
  reviewed.
- Use your own compat sites: `bin/compat setup <new folder> oldest`, then `serve` and `test`. Don't use another
  worktree's sites.
- Don't use the dev site (`oio.local`), the maintainer's servers or `apache.local`. Ask if a finding needs one.
- For updates: `bin/compat upgrade <folder> oldest <zip>`, then `bin/compat link <folder> oldest`. The old zips are in
  the main checkout's `dist/`.
- Reproduce before reporting: a failing test, a script, or a break forced at an exact line. If you can't, say so and
  give the call path.
- Read the code before calling something a bug. Earlier reviews often found a real problem and gave the wrong cause.
- Stop after the five scope rows and the leads. A short list of real bugs is the goal, and "found nothing" is a valid
  result for a row.

## What to hand over

One file in your worktree, `notes/review-0.9.11-findings.md`, worst first. Give the maintainer its full path:

| Field | Content |
|---|---|
| Finding | What goes wrong, in one sentence, and for whom |
| Severity | **Data loss** (original lost, wrong file changed), **Wrong result** (records, sizes or versions wrong), or **Minor** |
| Where | `file:line` |
| Steps | The exact sequence, and how you reproduced it, or "not reproduced" and why |
| In 0.9.10 too? | Yes, no, or not checked |
| Suggested fix | One or two sentences. Say if it changes stored data (needs a migration step) or a REST shape (needs a `REST_PROTOCOL` bump) |

Then list:

- each scope row and lead, with what you checked and the result, including those with no finding;
- structure that caused a finding, if any. This is the only place for refactoring ideas;
- anything slow, only with a measurement: what you ran, on how many images, and the time or memory it took.

## Prompt to start with

> Read AGENTS.md, then notes/review-0.9.11.md, and do the review it describes. Don't change the plugin's code or open
> a PR. Write your findings to notes/review-0.9.11-findings.md and tell me when they are ready.
