# Feedback batch 2: docs (S3, D1)

Source: `testing_02.md`, triage items S3 and D1 in `testing_02-triage-0.9.7.md`:

- S3: "What are the implications for offloaded media like s3 buckets?"
- D1: no WP-CLI command.

Branch `pre-audit/docs` off `chore/pre-audit`, PR into `chore/pre-audit` (docs only: no Copilot review).

## Decisions (from the triage, accepted 2026-12-01)

1. D1: a readme FAQ, "Is there a WP-CLI command?".
2. S3: first check Restore when WP Offload Media's "Remove local media" deleted the local files, then add a few
   sentences to the readme's WP Offload Media section.

## The S3 check (2026-12-02)

A fresh `bin/compat` site (current WordPress, this checkout), WP Offload Media Lite 3.4.4 from wordpress.org, the
user's test bucket under an `oo-test/` prefix, credentials from `AS3CF_SETTINGS` in a file outside the repository.
Offload Media: copy to bucket, serve from bucket, remove local media. Open Image Optimizer: automatic optimization.
A throwaway spec uploaded `photo.jpg` and clicked Restore; a probe listed the local files, the kept originals and the
bucket objects at each step.

- After optimizing: the six files in the bucket at their optimized sizes (main file 67,228 bytes from 266,294), no
  local files (Offload Media removed them after the job's single metadata save), every original kept in the
  originals folder on local disk.
- After Restore: every bucket object holds its original's bytes (main file 266,294 again), uploaded by Offload Media
  on Restore's metadata save; the local files removed again. The image counts as not optimized.
- A size with no original (its original dropped before Restore): its optimized object stays as it was; the others
  are restored. No PHP warnings or errors.
- Once the local files are gone, the image can't be optimized again, before or after Restore ("Cannot be optimized:
  file is missing"), although its originals are on disk: files are read from their place in uploads. A possible
  improvement after 1.0, not a fix for now.
- Cleanup: both test images deleted; Offload Media removed their objects (nothing left under `oo-test/`) and the
  plugin their originals. The compat site is kept for now (scratchpad `compat-s3`).

## Outcome

Commits on `pre-audit/docs`: D1, then S3 with this note.

- D1: "Is there a WP-CLI command?": no, images are optimized in the browser; with automatic optimization on, WP-CLI
  uploads are queued like any upload; Bulk Optimize covers the rest.
- S3: the WP Offload Media section says the originals stay on the server's disk (and the space Settings shows is
  local), that Restore works with "Remove local media" (originals uploaded over the optimized files at the same
  addresses, a size without an original keeps its optimized file), that optimized images whose local files are gone
  can't be optimized again, and to clear the CDN after a restore too.
