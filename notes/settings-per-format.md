# Settings hash per format

Status: approved 2026-12-14 (decisions below), merged in PR #127.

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
| WebP file, lossy | WebP quality, metadata settings |
| WebP file, lossless | metadata settings |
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

Tried on the server copy: 100 combinations, 0.3 ms, and all 7 distinct hashes of its 302 files matched. The quality
of 252 of its 259 WebP versions agrees with their file's settings; the other 7 were made at another quality.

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

## Decisions (maintainer, 2026-12-14)

1. **Version quality changes:** only the versions are made again when just the WebP quality changed.
2. **Old records:** matched in step 12.
3. **Files that didn't get smaller:** remembered too, in the same branch.

## Files that didn't get smaller

They had no record, so every bulk run encoded them again to the same result. They now get an entry in `declined`, under
`file` beside the version formats: the file's checksum and settings hash. A bulk run leaves the file out while both
match, and still makes its missing versions. Optimizing an image yourself always tries again. The entry goes when the
file is optimized. Files tried before this update have no entry: the next bulk run tries them once more.

## Details decided while implementing

- A file without a kept original keeps the version it has when the WebP quality changes: a new one would be made from
  the compressed file.
- Step 12 tries the mode `whitelist` as well: step 9 renamed the mode only in hashes of the settings current then.
- It tries at most 25 qualities per format, so a batch stays fast whatever the records hold.

## After the review (maintainer, 2026-12-15)

- **A higher quality now takes effect.** Since stage 3.3 a new file replaced the current one only if it was smaller
  than it, so an image optimized at 65 stayed at 65 when 82 was chosen, and every bulk run encoded it again for
  nothing. Now a file optimized with other settings is replaced by any result smaller than its kept original. With the
  same settings the old rule stands. The same goes for a lossy PNG in a lossless run: it becomes lossless, and bigger.
  The Bulk Optimize page says so under the lossy PNG box while it is unticked, with the number of files and images in
  the chosen scope (`GET /bulk/lossy-png`, asked once when the form appears: `GET /bulk` is polled).
  It counts only files a job would take: there, within the limits, the size they were optimized to, and with the
  original on disk. With WP Offload Media's "Remove local media" on that is usually none, as for the run itself.
  Files aren't hashed: that would read every size of each image, or download them where uploads are on remote storage.
- Only runs a user starts may make an optimized file bigger. Automatic jobs always run without lossy PNG and cover the
  whole image, so a plugin that makes sizes again would otherwise undo lossy PNGs without anyone choosing it.
- A result that isn't smaller than the original is remembered for optimized files too, so it is tried once.
- Lossless WebP files stay lossless whatever the quality, so their hash leaves it out (also in step 12).

## Outcome

2026-12-14, on the server copy (apache.local, updated from 0.9.10):

- Schema 8 to 12 in 0.25 s. All 302 file hashes, 21 declined versions and 252 of 259 versions got their new hash;
  nothing else in the records changed, and no file on disk did.
- 258 files out of date in a lossless run, as expected. A bulk run takes 252: the other 6 are the old files of an
  image edited in WordPress, which bulk runs never touch.
- With JPEG 75 and WebP 72 (what most files were made with): 72 files and the versions of 9 others. With WebP changed
  to 60: the same 72 files, and only the versions of 206 others.
- All 302 originals put back byte for byte afterwards.

The upgrade test passes from 0.9.9 and 0.9.10, and checks the versions' hashes too.

Again with the 0.9.11 zip, after the review changes (2026-12-15, same server copy from 0.9.10): schema 8 to 12 in
0.17 s, the same counts, no image on disk changed, and all 302 originals put back byte for byte.
