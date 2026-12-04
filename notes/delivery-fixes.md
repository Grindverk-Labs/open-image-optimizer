# Fixing how WebP versions are sent

Plan for the ten bugs in `notes/testing-feedback/bugfixes-0.9.8.md` (bug numbers below refer to it).

## Decisions

Agreed with the maintainer (2026-12-04):

1. **WebP versions are sent as a plain `<img>`** whose `src` and `srcset` point to them. The `<picture>` delivery and its
   setting are removed. They caused bugs 1, 3, 6, 7, 8 and 9, and two of those couldn't be fixed well inside `<picture>`: the
   plugin can't see a theme's own `<picture>` (6), and a script that changes an image needs the source removed (3). The
   removed code is in git at a8cd72d.
2. **A small script loads the JPEG or PNG where a WebP fails.** It covers browsers without WebP (Safari before 14) and cached
   pages that name a deleted WebP version. Without JavaScript there is no fallback.
3. **Fallback tests:** an undecodable WebP stands in for a browser without WebP, in Chromium, Firefox and WebKit. It hasn't
   been tried in a real Safari 13.

## PRs

Each has a Copilot review. They all change `includes/Front/Delivery.php`, so each one builds on the one before and is merged in
this order. Changelog lines wait for the release.

| PR | Bugs | Branch |
|---|---|---|
| 1 (#90) | 2: image URL isn't where the attachment's files are | `fix/webp-own-urls` |
| 2 | 1, 3, 6, 7, 8, 9: `<picture>` removed, fallback script | `fix/webp-plain-img` |
| 3 | 4: commas in `srcset` URLs | `fix/webp-srcset` |
| 4 | 5: a replaced image keeps its old WebP | `fix/webp-replaced-file` |
| 5 | 10: emails, and the readme's list of where WebP isn't used | `fix/webp-emails` |

- **PR 1:** a URL gets `.webp` only if it is the file's own address, in the uploads folder or beside `wp_get_attachment_url()`
  (which CDN plugins filter). The scheme and "www." don't matter. A CDN that WordPress doesn't know gets the JPEG or PNG.
- **PR 2:** also drops the code that looked for existing `<picture>` elements: changing an image's address inside one leaves its
  sources in effect.
- **PR 3:** `srcset` is read as browsers do: a URL ends at a space.
- **PR 4:** each WebP version records the size in bytes of the file it was made from, and is sent only while the file has that
  size. Versions made before this are sent as now.
- **PR 5:** nothing is rewritten in cron or in WooCommerce's order emails, where the script can't run.

## Outcome

All merged into `main` on 2026-12-04, for 0.9.9:

- **PR 1** (#90): as planned. Copilot's reviews led to comparing the whole address (a file of the same name in another folder
  still matched) and to ignoring a query in a CDN's address.
- **PR 2** (#91): as planned. GitHub merged #92 into its branch, so it brought the `srcset` fix (PR 3) with it.
- **PR 4** (#93): as planned. Declined from its review: not sending a WebP version whose source file is gone. It still shows the
  right picture.
- **PR 5** (#94): as planned. Emails built by a worker started from the command line aren't covered.

The maintainer tested the 0.9.9 zip on their servers. Not tried: a real browser without WebP; WooCommerce variations and order
emails were not confirmed separately.
