# Feedback batch 2: what Bulk saved, and the settings it uses

Source: `testing_02.md`, triage items B1 and B2 in `testing_02-triage-0.9.7.md`:

- B1: what "Saved 46.5 MB" means.
- B2: setting quality and formats from the Bulk screen.

Branch `pre-audit/bulk-savings` off `chore/pre-audit`, PR into `chore/pre-audit`, Copilot review.

## Findings

- "Saved" is `bytes_saved` of the run: for each file optimized, its size before minus after
  (`BulkService::on_job_completed`). The WebP versions are only counted (`copies_made`); what they save is in no figure.
- A run doesn't record the size before, so no percentage can be shown.
- A WebP version is kept only when it is smaller than the file on disk at that moment (`Copies::store`): the file just
  optimized, or for a file left alone (copies only, or not smaller), the file as it is. The job item's result has that
  size (`optimized_bytes`, or `source_bytes` for a file left alone) and each copy's `bytes`.
- The start form shows no settings; the quality is set on the Settings screen only. "Use lossy PNG compression" is a
  per-run choice.
- A new column is added by `dbDelta` when `Installer::SCHEMA_VERSION` goes up: no migration code.

## Decisions (from the triage, accepted 2026-12-01)

1. B1: two columns on the runs table, `source_bytes` (the size before of the files optimized) and `copies_saved`
   (what the WebP versions save against the files they stand in for, the files visitors would otherwise download).
   `SCHEMA_VERSION` goes up.
2. B1: the counts read "Saved on the files: 46.5 MB (−38%)" and "WebP versions: 312 made, 18 MB smaller than the
   files they stand in for". The spoken end message keeps its words ("..., 46.5 MB saved.").
3. B2: no controls. The start form gets one line with the site's values and a link: "Uses your settings: JPEG quality
   82, WebP quality 80, WebP versions on. Change settings". The lossy PNG box stays.

## Steps (one commit each)

1. This plan.
2. B1: the columns, the sums, the REST fields; PHPUnit for the sums (an optimized file, a file left alone with a
   version, a version not kept); the counts on the page; E2E.
3. B2: the settings line; E2E.
4. Outcome.

## Verification

`bin/check` before every commit; `OO_BROWSERS=all` for the bulk spec.
