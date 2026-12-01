# Feedback batch 2: confirming the settings without scrolling, and unsaved edits

Source: `testing_02.md` (triage item S1 in `testing_02-triage-0.9.7.md`): "after a fresh install, I went to the
settings page and left without hitting save because it was at the bottom of the page and I didn't notice it."

Branch `pre-audit/settings-confirm` off `chore/pre-audit` (the settings screen changed there for max image size), PR into
`chore/pre-audit`, Copilot review.

## Research (2026-12-01)

- Plugins that need a first confirmation make it its own step: Yoast SEO's "First-time configuration" (steps with
  "Save and continue", reachable later), Redirection's "Start Setup" from a dashboard notice, Smush's first-run wizard.
  EWWW Image Optimizer and Imagify have none: the settings page is found by the user. Later saves are an ordinary button
  (Rank Math: "Save Changes" at the bottom, then a notice at the top after a reload).
- A save bar fixed to the viewport is rare on settings pages (Admin Menu Editor pins its toolbar to the top; core does it
  in the Customizer and the block editor, at the top).
- A fixed footer risks WCAG 2.2 SC 2.4.11 Focus Not Obscured (Minimum, AA): failure F110 is a sticky footer covering
  the focused control; technique C43 avoids it with scroll padding. It also takes space at 400% zoom (SC 1.4.10).
- So: no fixed bar. The first confirmation gets a button at the top; later saves stay at the bottom, as on core's
  settings pages.

## What is there now

- Before the first confirmation, the page starts with "Images are optimized in your browser using bundled codecs.
  Nothing is sent to outside services. Confirm these settings to start automatic optimization." The only button,
  "Confirm settings", is at the end of nine cards (`setup-screen.js`).
- Other admin pages say "Open Image Optimizer will not optimize new uploads or start a bulk optimization until its
  settings are confirmed." with a "Review settings" link to this page.
- Leaving the page with edits loses them silently. The media screens already warn while a preview is open
  (`src/admin/media/index.js`, `beforeunload`).

## Decisions (approved 2026-12-01)

1. **Confirm at the top, before the first confirmation.** The intro gets a second sentence and the button:
   "Images are optimized in your browser using bundled codecs. Nothing is sent to outside services. The settings below
   are the recommended ones: review them, or confirm them now to start automatic optimization." followed by a
   "Confirm settings" button. It is a second submit button of the same form, with the same name as the one at the
   bottom (same function, same name: SC 3.2.4), and both show busy while saving. After the first confirmation the
   intro and its button are gone, as the intro is today; "Save settings" stays at the bottom only.
2. **Warn before leaving with unsaved edits.** When what would be saved differs from what the page loaded, leaving
   (another admin link, reload, closing the tab) shows the browser's own "Leave site?" dialog, as the media screens do.
   No warning for a page left unchanged, confirmed or not (looking without confirming is allowed), and none for the
   page's own reload after a successful save. A failed save keeps the warning: the edits are still unsaved.
3. **"Changed" means the saved values.** The page compares the request body it would send (the same normalization as
   saving: blank keep-list lines dropped) for the current and the loaded settings. Choices that are not settings (the
   deletion preset radio itself, "Put the original images back now", "Delete WebP copies", "Delete full-size uploads")
   don't count; the immediate actions save themselves. A field typed back to its old value is not a change (numbers
   compared as numbers).
4. **Nothing new is announced** and focus doesn't move: the button is an ordinary submit, and the browser's dialog is
   its own.

## Steps (one commit each)

1. This plan, and S1 in the triage note updated to it.
2. The request body built by one function (`settingsPayload()`, new module), used for saving and for comparing; the
   top button in the intro. Vitest for the payload (normalization, numbers). E2E: on a fresh install the top button
   confirms without scrolling; the existing tests' "Confirm settings" locators name which button (two now match);
   axe already runs on the unconfirmed page, now with both buttons.
3. The unsaved-edits warning: `beforeunload` while the payload differs, not while leaving after a save. Vitest for
   the comparison. E2E: an edit then navigating away raises a `beforeunload` dialog (dismissed: the page and the edit
   stay; accepted: it leaves); no dialog without an edit, after an edit undone, or after saving. Confirm how
   Playwright surfaces `beforeunload` in Chromium, Firefox and WebKit before relying on it (`OO_BROWSERS=all`).
4. Outcome.

## Verification

`bin/check` before every commit; `OO_BROWSERS=all` for setup.spec (admin UI). No PHP changes expected.

## Outcome

Commits on `pre-audit/settings-confirm`: plan, the top button, the warning, this outcome.

- Step 2 as planned. `settingsPayload()` (`src/admin/setup/settings-payload.js`) builds the request body; the screen
  renders one submit button element twice before confirmation. The new E2E checks the top button is in view on load,
  after the intro, and confirms the defaults; the other tests click the bottom one (`confirmAtBottom`).
- Step 3 as planned. `hasUnsavedEdits()` compares the two request bodies key by key, in any key order, so the order
  the server sends keys in doesn't matter. The listener is added only while there are unsaved edits, and a ref set
  just before the reload after a successful save keeps it quiet then.
- Playwright reports the browser's leave dialog as a `dialog` event of type `beforeunload` when the page is left by
  clicking a link (the tests use the admin menu's Media link), in Chromium, Firefox and WebKit: dismissing it keeps the
  page and the edit, accepting it leaves. setup.spec passed with `OO_BROWSERS=all` (54 passed, 3 skipped: the
  throwaway-site test).
- No PHP changes; nothing new is announced.
