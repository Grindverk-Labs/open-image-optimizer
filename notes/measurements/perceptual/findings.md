# Perceptual target: what we measured (plan step 1.1)

Status: measured 2027-01-01. The maintainer approved the search and the new size limit the same day. The names and the default
level were approved too, with the note that large images can go lower still. Nothing ships from here.

## Short answer

- It works, and it is fast enough. One search per photo adds about 30% to encoding time.
- It makes quality even. It doesn't make everything much smaller. Claim the first, not the second.
- Today's numbers don't match: JPEG 82 scores about 84, WebP 80 about 76, and single WebP files drop to 59.

## The metric

SSIMULACRA2 scores a copy against its source: 100 is identical, 90 visually lossless, 80 very high, 70 high.

- **Build:** the Rust library `fast-ssim2` 0.10.1 (released 2026-12-14, BSD and MIT licences). Its authors report exact
  agreement with the C++ original on ordinary 8-bit images. We didn't run the C++ original ourselves.
- **Our change:** it did one arithmetic step in software, because plain WebAssembly SIMD lacks it. Multiplying and then
  adding instead is 7 times faster (425 to 58 ms on a 0.59 MP test image). Scores changed by 0.07 points (median) and
  1.3 at most, in 96 comparisons. `src/codecs/ssimulacra2/build.sh` makes the build; it is 153 KB.
- **Speed:** about the same in Chromium 159, Firefox 159 and WebKit 27.2. Per megapixel: prepare the source 0.06 s, score
  0.1 s. For comparison, encoding takes about 0.15 s (JPEG) and 0.1 s (WebP).
- **Memory:** about 107 MB per megapixel. A whole 24 MP photo would need about 2.6 GB, so large images can't be scored whole.

## Ways to search

| Way | Result |
|---|---|
| Score every size whole, two tries each | Accurate, but 3 to 5 times as long as now (estimate) |
| Join sample areas of large images | Cheap, but usually 2 points low and up to 7 |
| **Search at 1024 px, derive the other sizes** | **Close, and about 1.3 times as long as now** |

The third way tries one or two qualities per format on the 1024 px size. The other sizes get that quality plus a fixed
offset per size. It doesn't carry over to full-size camera originals (up to 21 points off): those need sample areas.

## The chosen way, on real files

16 photos in five WordPress sizes (78 files), each as JPEG and WebP. Time is decoding and encoding only.

| | Today | Target 70 | Target 75 | Target 80 |
|---|---|---|---|---|
| JPEG score, lowest / middle | 80 / 84 | 65 / 70 | 69 / 75 | 77 / 80 |
| WebP score, lowest / middle | 59 / 76 | 67 / 70 | 73 / 75 | 77 / 80 |
| Within 3 points of the target | | 136 of 156 | 148 of 156 | 150 of 156 |
| JPEG size | | -43% | -33% | -15% |
| WebP size | | -12% | +5% | +38% |
| Download, browsers with WebP (smaller file of the two) | 8.2 MB | -22% | -6% | +21% |
| Download, JPEG only | 11.9 MB | -43% | -33% | -15% |
| Time, average / worst photo | 1 | 1.3 / 1.9 | 1.3 / 1.9 | 1.3 / 1.9 |

- **JPEG gets smaller mostly because its score drops** from 84 to the target, not because the search is clever.
- **Against fixed numbers:** for 95% of these sizes to reach at least 73, fixed numbers would be JPEG 75 and WebP 84. They
  cost 2% (JPEG) and 10% (WebP) more in total than a perfect search, and 8% and 28% more for the middle file.
- **WebP is often not smaller:** at 75, 32 of 78 WebP versions are no smaller than the JPEG, and at 80, 46. The plugin
  already drops those.
- **Graphics vary most.** Red text on blue scores 68 as JPEG and 62 as WebP today. WebP can't get it past 72.
- WebP's sharper colour option didn't help, and its slower method saves only 3 to 4%.

## Large images can go lower

The maintainer's idea: a large image hides more loss than a thumbnail, so one score for every size is wrong. The
measurement agrees. A 2560 px file is usually shown smaller than its pixels or on a dense screen, so we also scored each
file at half its width and height (`viewed.mjs`, 17 photos, 80 files, no graphics). Middle scores for JPEG at 2560 px:

| JPEG quality | 40 | 50 | 60 | 70 |
|---|---|---|---|---|
| Pixel for pixel | 54 | 61 | 66 | 72 |
| Seen at half size | 73 | 77 | 79 | 83 |

Proposed levels: full target up to 768 px, falling evenly (by doubling of width) to 15 points lower at 2560 px and above.

| Level | Target up to 768 px | At 2560 px | Same, seen at half size | Download, browsers with WebP | JPEG only |
|---|---|---|---|---|---|
| Nearly no visible loss | 80 | 65 | 80 | -20% | -42% |
| Detectable | 70 | 55 | 73 | -44% | -58% |
| Slightly blurry | 60 | 45 | 67 | -58% | -68% |

- Without the drop, 80 everywhere would make downloads in browsers with WebP 23% larger than today.
- These are the sizes a perfect search would reach. The quick search needs new offsets, and qualities well below its
  present floor of 50 (20 to 45 is common at the lowest level).
- The cost: someone who views a large image pixel for pixel, such as a photographer's visitors, sees the lower score.
- The names are working names. Phase 2 settles the wording.

## Proposed limits from the plan

| Limit | Result |
|---|---|
| A bulk run at most twice as long | Met for encoding (1.3). Not yet measured as a whole bulk run |
| No new failures at 24 MP | Not tested. The search itself only needs about 65 MB |
| Smaller in total at equal or better scores | **Not met as written.** At 75 the total is 17% smaller, but JPEG scores drop |

## What this doesn't show

- The source files were already JPEGs at quality 82, as WordPress makes them. That favours JPEG over WebP.
- The offsets were fitted on the same photos. In left-one-out checks at
  2560 px the worst file was about 3 points under the target for WebP and 6 for JPEG.
- Lossy PNG, WebP sources, transparent images and images without a 1024 px size weren't tried with the chosen way.
- The set is 16 photos and 5 graphics. Scores aren't people: the maintainer's eye decides the levels.

## Safari may no longer be slow

The same 1600x900 file took WebKit about 5 s to encode in November (`notes/stage-8.md`). Here it took 0.19 s, against
0.16 s in Chromium, both in a worker. Repeat this with the plugin in real Safari. If it holds, remove the Safari warning.

## What was built (step 1.2)

`src/worker/levels.js` and `src/worker/search.js`. Each file now has its own search, as the plan first said, instead of one
search at 1024 px. Files of one image are handled separately, maybe by different browsers, and this is more accurate.

- **Try, encode, check:** the real encode is scored, and redone if it is more than 2.5 points off. Images over a
  megapixel are scored on nine areas cut from the real encode. Encoding a cut-out by itself misled the search for WebP
  by up to 15 points.
- **Small files first:** the next size starts from what the last one found. Without that, the default level takes 1.8 times as long instead of
  1.5.
- **Steeper for large images:** 14 points lower each time the longest side doubles over 768 px, at most 30, and never
  under a score of 40 or an encoder quality of 20. At 2560 px that is 24 points, not 15.

On 17 photos (80 files) against today's fixed numbers, encoding in Node (`search.mjs`):

| Level | Encoding time | Download, browsers with WebP | JPEG only | Kept files more than 3 points under |
|---|---|---|---|---|
| Nearly no visible loss | 1.5 | -36% | -51% | 0 of 126 |
| Detectable | 1.3 | -52% | -64% | 2 of 147 |
| Slightly blurry | 1.3 | -61% | -70% | 7 of 141 |

- **Small files hardly shrink at the default level:** 768 px files even grow by 6% in browsers with WebP, because today's
  WebP scores under 80 there. All of the saving comes from 1024 px and up.
- **The gain depends on the drop for large images.** With one score for all sizes, the default level would be larger than
  today. That drop is the maintainer's judgment by eye, not something the score proves.
- Lossy PNG has no search. Its encoder gets 90, 70 or 55, which gave three photos scores of about 81, 68 and 58.
- **24 MP photo:** works, in 10.6 s instead of 7.5 s, with a peak of 1.35 GB instead of 1.0 GB (in Node).
- No file was more than 7 points under its target, at any level.
- Not measured yet: a whole bulk run, a 24 MP photo in the browsers, graphics with this search, and real Safari.

## Decisions

1. **Search:** yes (maintainer, 2027-01-01), described as "every image gets the same visible quality".
2. **Size limit:** replaced (maintainer, 2027-01-01) by "smaller in total than today at the default level, and no file
   more than 7 points under its target". The target is the one for that file's size.
3. **Levels** (maintainer, 2027-01-01): nearly no visible loss (the default), detectable, slightly blurry. Targets 80, 70
   and 60. "We're probably still too conservative at large sizes", so the drop for large images becomes steeper than in
   the table above. Step 1.2 sets it, as one number that is easy to change.

## Running it again

The comments in `search.mjs`, `scheme.mjs`, `grid.mjs` and `viewed.mjs` say how to run them, from the plugin's root. The
photos stay out of the repo.
