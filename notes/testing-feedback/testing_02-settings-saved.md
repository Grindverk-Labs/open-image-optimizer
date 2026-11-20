# Feedback batch 2: the notice after saving settings

Source: `testing_02.md`:

- ""Settings confirmed. New uploads will be optimized as configured. Go to the Media Library" this notice appears a
  long way away from the Save settings button and the change is not visible".
- From the discussion: reloading or revisiting the settings page still shows the bar. Settings › Discussion goes back
  to the top of the page after saving.

Branch `feat/settings-saved` off `main`, one commit per step, PR into `main`.

## What is there now

- The page saves through `POST /setup` and stays where it is. The success notice is drawn at the top of the form,
  which is scrolled out of view when the button at the bottom is clicked.
- The notice shows whenever setup is confirmed (`done` starts from `setup_complete`), so it is there on every visit.
- Core's settings pages post to `options.php`, which redirects back. `options-head.php` (loaded by `admin-header.php`
  for every page under Settings, ours included) shows the dismissible "Settings saved." notice when the address has
  `updated=1`, and `updated` is one of core's removable query args, so `wp_admin_canonical_url()` takes it out of
  the address bar and a reload does not show it again.

## Decisions (approved 2026-11-20)

1. Saving stays on the REST endpoint. After a successful save the page goes to its own URL with `updated=1`, so
   core shows "Settings saved." in its usual place, the new page starts at the top, and core cleans the address.
2. The first confirmation goes to the page with `open-optimizer-confirmed=1` instead. The page shows, through
   `wp_admin_notice()`, "Settings confirmed. New uploads will be optimized as configured. Go to the Media Library",
   only when setup is complete. The arg is added to `removable_query_args`, so it is cleaned the same way.
3. The React success notice is removed, so a visit or reload shows no saved message.
4. A failed save does not leave the page, so the edits stay. The error notice at the top is scrolled into view and
   focused (the `Notice` component already announces it to screen readers).
5. The intro ("Images are optimized in your browser ... Confirm these settings to start automatic optimization.")
   shows only before the first confirmation.

## Steps (one commit each)

1. This plan.
2. PHP: the URLs to go to after saving, the confirmed notice and the removable arg; PHPUnit.
3. The settings screen: go to those URLs after saving, no success notice, the error in view, the intro only before
   confirmation; E2E for the first confirmation, a later save from the bottom of the page, a reload, and a failed
   save.
4. Outcome.

## Verification

`bin/check` before every commit.

## Outcome

Commits on `feat/settings-saved`: plan, the confirmed notice and the URLs to go to (PHP), the settings screen, this
outcome.

Small choices made while writing, within the decisions:

- **The URLs come from PHP** (`savedUrl`, `confirmedUrl`), so the arg names live in one place. The "Go to the Media
  Library" link moved into the PHP notice with them, and `mediaUrl` is gone from the screen's data.
- **The button stays busy until the new page loads** instead of turning back on for a moment before the reload.
- **The error notice is in a wrapper with `tabIndex -1`** that takes focus without scrolling, then is scrolled to
  the middle of the window: scrolled to the top edge, the admin bar would cover it.
- **The confirmed notice needs setup to be complete**, so the arg on its own shows nothing.

Tests: `SetupTest` (PHPUnit) for the notice, where it shows, and the removable arg. `setup.spec.mjs` covers the first
confirmation (notice, cleaned address, no intro, nothing after a reload), a later save from the bottom of the page
(core's "Settings saved." in view, scrolled to the top, nothing after a reload) and a failed save (edits kept, error
in view and focused); it also passed in Firefox and WebKit. `multisite.spec.mjs` now expects "Settings saved."; it
is skipped on the single-site dev site and was not run.
