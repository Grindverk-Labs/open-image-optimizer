# Settings hash per format

Status: proposed 2026-12-14, waiting for the maintainer's decisions (below). Nothing is implemented.

## The problem

Each optimized file stores `settings_hash`: one md5 over every worker option (the quality of all three formats, the
lossy PNG checkbox, the metadata settings, the size limits). A bulk run optimizes a file again when its hash isn't the
current one. So any change makes every file out of date, whatever its format: ticking "lossy PNG" for one run redoes
all JPEGs, and the next run without it redoes them again.

On the copy of a 0.9.10 server (302 files) 291 are out of date. 33 of them are JPEGs made with the current JPEG
quality, in a run that had the lossy PNG checkbox on.

A second effect: WebP versions have no hash of their own. They are remade only because their file's hash changes with
the WebP quality. So a change of WebP quality also encodes every JPEG and PNG again, to the same result.

## The change

A hash covers only what can change that output (read from `src/worker/pipeline.js`):

| Output | Depends on |
|---|---|
| JPEG file | JPEG quality, metadata settings |
| PNG file, lossless | lossy off, metadata settings |
| PNG file, lossy | lossy on, PNG quality, metadata settings |
| WebP file | WebP quality, metadata settings |
| WebP version of a JPEG, or of a PNG in a lossy run | WebP quality, metadata settings |
| WebP version of a PNG in a lossless run | lossy off, metadata settings |

The size limits are left out: they decide whether a file is optimized, not what comes out. A file a raised limit lets
in has no record yet, so a bulk run still finds it.

- `JobService::settings_hash( $options, $mime, $version_format = null )` builds the hash for one output.
- Version records get a `settings_hash`, as files and declined versions have.
- A bulk run compares the file and each version separately:
  - file out of date: optimized again, versions included (as now);
  - only a version out of date: only that version is made again, with the existing `versionsOnly` path.
- No change to the screens' controls or the REST shapes, so no `REST_PROTOCOL` bump.

What people would notice:

| Change | Optimized again now | After |
|---|---|---|
| JPEG quality | everything | JPEGs |
| WebP quality | everything | WebP files; the WebP versions, without their files |
| Lossy PNG checkbox, PNG quality | everything | PNGs |
| Size limits | everything | only files not optimized yet |
| Metadata settings | everything | everything |

## Migration step 12

The stored hash can't be read back, but it can be matched: compute the old hash for candidate settings and look for it.
A match proves which settings made the file. Candidates: every quality that appears in the records (files and versions
store the quality they were encoded with), the current settings and the defaults, with lossy PNG on and off.

Tried on the server copy: all 7 distinct hashes matched. Those 7 were found by trying every quality from 1 to 100
(2 million combinations, 4.4 s), too slow for a web request; the candidate list must be shown to find the same 7.

- Matched: files, declined versions and versions get their new hashes. A version's stored quality must agree with the
  matched settings; otherwise it gets none.
- Not matched (other metadata settings or limits at the time): the old hash stays, so the file counts as out of date,
  as it does today, and the next bulk run redoes it from its original.
- Never a guess: no file is marked current without a match.

Expected on the server copy: 258 files out of date instead of 291, before any new run.

## Tests

- PHPUnit: each row of the second table; a WebP quality change makes only versions again; step 12 on 0.9.9 hashes
  (matched, not matched, a version with another quality), run twice, and with a failed read and write.
- `upgrade.spec`: still nothing to optimize again after an update, and originals restorable.
- apache.local from its snapshot: counts before and after, then every original put back.

## Decisions needed

1. **Version quality changes.** Make only the versions again when just the WebP quality changed (recommended), or
   leave existing versions until their file is optimized again?
2. **Old records.** Match them in step 12 (recommended), or skip the migration and let the first bulk run after the
   update redo everything once? Skipping is simpler, but on a large library that is hours of work for nothing.
3. **Files that didn't get smaller.** They get no record today, so every bulk run encodes them again to the same
   result. Remembering them, as is already done for versions (`declined`), would fit in the same change. Include it,
   or keep it separate (recommended: separate, after this)?
