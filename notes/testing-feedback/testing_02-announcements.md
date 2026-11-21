# Feedback batch 2: what screen readers hear

Source: the PR #43 review (the deletion summary was not announced) led to a review of every screen, and research on
announcing ongoing and bulk work without a chatty interface.

Branch `feat/announcements` off `main`, one commit per step, PR into `main`.

## Research (2026-11-20)

- Announce the start, the finish with its result, and errors; not every step. WCAG 4.1.3's progress example has
  "intermittent announcements" and warns of "making an application too 'chatty'"; design systems announce
  milestones only (W3C Understanding 4.1.3, eBay and Trimble progress bars).
- Progress stays visible and readable on demand; a progress bar is not a live region (W3C ARIA25).
- Polite by default; assertive only for important, time-sensitive errors (a listed 4.1.3 failure otherwise).
- One short announcement per event, in the words on screen (Soueidan, `@wordpress/a11y`, core accessibility
  standards: "audible feedback ... for important changes, like a successful save").
- When an action removes the focused control, place focus deliberately nearby, not on the body (Primer, WCAG 3
  draft "focus placed", Roselli, core ticket #32740).

## What is there now

One Optimize in the media panel says, in order: "Optimization started.", "Optimizing this image…" and "0 of 8 sizes
done" through "8 of 8" (the panel's progress area is a status region), "Optimization finished. 6 of 8 sizes
replaced.", then the toolbar widget's "Image optimization finished: 6 files optimized, 1.2 MB saved." The widget's
counts are files, not images, add up since the page loaded, and have no singular. Cancel in the panel says nothing.
Optimize, Resume, Continue optimizing, Cancel optimization and Restore original images remove the button that had
focus, so focus falls to the page. A failed load of the panel or of the Originals card shows plain text, which is
not announced. "Restore defaults" under the keep-lists says nothing.

## Decisions (approved 2026-11-20)

1. Panel: "Optimization started.", the finish, and a new "Optimization cancelled." are announced. The per-size count
   and "Optimizing this image…" stay visible but are not announced. The preview and compare waits ("Optimizing the
   main image to compare it with the original…") stay announced: each starts a wait.
2. Panel: after an action, if the button that had focus is gone, focus goes to the panel summary (the
   `refocusIfLost` helper Bulk and Queue use).
3. Widget: when the runner drains, it announces that run only, in images, with plural forms: "Image optimization
   finished: 3 images, 1.2 MB saved." It stays quiet when every job in the run was announced by a panel on this
   page.
4. A failed load of the panel or the Originals card is an error `Notice` (announced), as on Bulk, Queue and Logs.
5. "Restore defaults" announces "Defaults restored."
6. The rules go into CLAUDE.md as a short "Announcements" section.

## Steps (one commit each)

1. This plan.
2. Panel: quieter progress, "Optimization cancelled.", focus after actions. E2E records every announcement during
   an Optimize, a Cancel and a Restore, and where focus ends.
3. Widget: per-run counts in images, quiet for jobs a panel announced. Vitest for the count; E2E that one Optimize
   is announced once.
4. Load failures as error notices; E2E with the request stubbed to fail.
5. "Restore defaults" announced; E2E. After PR #43 is merged (it changes the same file).
6. CLAUDE.md "Announcements".
7. Outcome.

## Verification

`bin/check` before every commit; `OO_BROWSERS=all` for the panel and widget steps (runner and admin UI).

## Outcome

Commits on `feat/announcements`: plan, the media panel, the toolbar widget, load failures, CLAUDE.md, "Restore
defaults" (after PR #43, rebased onto it), this outcome. CLAUDE.md came before step 5 because step 5 waited for
#43.

Found and changed while writing, within the decisions:

- **A cancel is announced with its result**: "Optimization cancelled. 0 of 6 sizes replaced." The panel's end-of-job
  message would otherwise have followed a separate "Optimization cancelled." for the same event.
- **The cache notice ("Optimized files keep their URLs...") is no longer spoken.** It appears with a result, and a
  `Notice` speaks on mount, so it replaced "Original images restored." (and could replace the finish message). Two
  messages spoken at once leave only the last. It stays on screen.
- **Focus also moves to the summary when the job ends** while the user is on "Cancel optimization", which the end
  removes.
- **The widget counts a run from the runner's events** (images by attachment, bytes from the results), and is
  quiet for an empty run. A panel records the jobs it announces in a set on `window` (the panel and the widget are
  separate scripts) and removes them when it closes, so a job whose modal was closed is announced by the widget.
- **An error before the page has loaded is not spoken**: WordPress adds its live regions when the page is ready.
  It shows on screen while the screen reader reads the new page; the E2E answers the stubbed request after a
  second.
- **"Restore defaults" keeps focus** (it is disabled with `accessibleWhenDisabled`), so only the message was
  needed.

Tests: `tests/e2e/speech.mjs` records what WordPress's live regions say. `announcements.spec.mjs` asserts the exact
list for an Optimize and a Restore, a Cancel, a job finished on a page without its panel, and the two load failures,
with focus where it applies; `setup.spec.mjs` covers "Restore defaults". `run-summary.test.js` (Vitest) covers the
widget's count. The panel and widget tests failed against the code before (the cache notice and the widget's
repeat). Media, queue and announcement specs passed in Firefox and WebKit.

Not changed: on the Bulk page, "Bulk optimization finished." and the widget's run message are both spoken at the
end of a run (asked of the user).
