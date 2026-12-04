# Fixing how WebP versions are sent

Plan for the ten bugs in `notes/testing-feedback/bugfixes-0.9.8.md` (bug numbers below refer to it). Each fix is its own
branch off `main` and its own PR into `main`, with a Copilot review. Bugs share a PR only where one change fixes both.

## Decision needed: the default delivery

**Proposed: new sites get "swap" (the image's own URLs point to the WebP versions) instead of `<picture>`.** `<picture>`
stays as an option.

- **Why:** bugs 1, 3, 6, 7, 8 and 9 come from the added element. Two of them can't be fixed well inside it: the plugin
  can't see a theme's own `<picture>` around an image it filters (6), and undoing the WebP source when a script changes
  the image (3) needs a script on every page.
- **Cost:** browsers without WebP get a broken image: Safari before 14, Chrome before 32, Firefox before 65. WebP has been
  Baseline Widely Available since March 2023. "Save image as" gives a WebP. When AVIF comes, swap can send only one format.
- **If `<picture>` stays the default:** PR 6 becomes a small front-end script for bug 3, and bug 6 stays a documented
  limitation.

## PRs

| PR | Bugs | Branch | Depends on the decision |
|---|---|---|---|
| 1 | 2: image URL isn't where the attachment's files are | `fix/webp-own-urls` | No |
| 2 | 4 and 8: reading and writing `srcset` | `fix/webp-srcset` | No |
| 3 | 5: a replaced image keeps its old WebP | `fix/webp-replaced-file` | No |
| 4 | 1 and 9: images wrapped before WordPress has finished them | `fix/webp-late-wrap` | No |
| 5 | 7: the lightbox's enlarge button | `fix/webp-lightbox-button` | No |
| 6 | 3 and 6: what `<picture>` can't do | `fix/webp-default-delivery` | Yes |
| 7 | 10: emails, and the readme's list of where WebP isn't used | `fix/webp-emails` | No |

PRs 1 to 4 and 7 change `includes/Front/Delivery.php`, so each later one is brought up to date with `main` after a merge.

### PR 1: only the attachment's own URLs (bug 2)

- A URL gets `.webp` only if its path ends with the file's path in the uploads folder (`2026/12/photo-1024x576.jpg`, the
  file key), and its host is that of the uploads URL or of `wp_get_attachment_url()`, which CDN plugins filter. URLs
  without a host count as the site's own.
- A CDN that changes only the HTML, with a host WordPress doesn't know, gets JPEG and PNG instead of a possible broken image.
- **Tests:** another host, another folder with the same file name, a CDN host set through `wp_get_attachment_url`, a
  relative URL, and both deliveries.

### PR 2: `srcset` (bugs 4 and 8)

- `split_srcset()` follows the HTML rules: a URL runs to the next space, so commas inside it stay.
- With `<picture>`, a `srcset` without widths and without a `1x` file gets the image's `src` as its first entry, as browsers
  do for the `<img>`.
- **Tests:** CDN URLs with commas in both deliveries, `srcset` without spaces after commas, and a `2x`-only `srcset`.

### PR 3: a replaced file (bug 5)

- `Copies::accept()` also records the size in bytes of the file the version was made from. `Delivery` sends the version only
  while the file still has that size. This costs one file check, works when a plugin rewrites a file without telling
  WordPress, and survives a site move, which dates don't.
- Versions made before this have no size recorded and are sent as now.
- **Tests:** a replaced main file with automatic optimization off, and a version still sent after optimizing.

### PR 4: wrap once WordPress has finished the image (bugs 1 and 9)

- An image built while post or widget content is being filtered isn't wrapped yet. It gets a temporary attribute with its
  attachment ID, and `content_image()` wraps it after WordPress has added the loading attributes, then removes the
  attribute. `note_pictures()` then no longer finds our own `<picture>` elements.
- Where a theme has removed WordPress's image pass from its content, these images stay JPEG or PNG, with the attribute.
- **Tests:** a lazy-loaded gallery and Latest Posts block have the same `sizes` on the source and the `<img>`; a gallery and
  an image block of the same image both get WebP; the template pass still changes nothing.

### PR 5: the lightbox button (bug 7)

- One CSS rule, loaded only with the image block: `.wp-lightbox-container .open-optimizer-picture:hover + button`. Checked on
  a stub page in Chromium.
- **Tests:** `delivery.spec.mjs` hovers over the image and expects the button.

### PR 6: the default delivery (bugs 3 and 6)

- First, reproduce bug 3 in WooCommerce on a throwaway `bin/compat` site, with both deliveries.
- `Settings` defaults to `swap`. The setting's two choices and the readme say what each one can't do. Sites with a saved
  setting keep it.
- **Tests:** the default, and that swap leaves a theme's `<picture>` sources in effect.

### PR 7: emails and the readme (bug 10)

- `Delivery::active()` is off during cron (`wp_doing_cron()`).
- The readme's "Where are the WebP versions not used?" adds emails built in the background, the enlarged lightbox image, CSS
  backgrounds and content loaded through `admin-ajax.php`.
- **Tests:** nothing is rewritten during cron.

## Outcome

Filled in as the PRs are merged.
