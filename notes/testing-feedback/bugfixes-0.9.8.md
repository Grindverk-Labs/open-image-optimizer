# Bugs found in 0.9.8

Feedback on 0.9.8 (the audit baseline), collected here before any fixes. The plan for fixing them is in
`notes/delivery-fixes.md`.

Bugs 2 to 10 come from a review of the image HTML (2026-12-04), read against WordPress 7.1.5. "Picture" and "swap" are
the two delivery settings. All of them need WebP versions turned on.

| # | Bug | Delivery | Priority | Status |
|---|---|---|---|---|
| 1 | WebP source without `sizes="auto"` for lazy-loaded images built inside post content | Picture | Medium | Confirmed |
| 2 | Broken image when a post's image URL isn't where the attachment's files are | Both | High | Confirmed |
| 3 | A script that changes an image has no effect (WooCommerce variations) | Picture | High | Confirmed on a stub page, not in WooCommerce |
| 4 | Broken images when `srcset` URLs contain commas (some image CDNs) | Both | High | Confirmed |
| 5 | A replaced image keeps showing its old picture while automatic optimization is off | Both | High | Confirmed |
| 6 | A theme's own `<picture>` loses its sources | Picture | Medium | Confirmed |
| 7 | The lightbox's enlarge button doesn't appear when hovering over the image | Picture | Medium | Confirmed |
| 8 | Too large a file on ordinary screens when `srcset` lists only a `2x` file | Picture | Low | Confirmed |
| 9 | An image block gets no WebP when the same image is built earlier in the content | Picture | Low | Confirmed |
| 10 | Emails built in the background get WebP addresses | Swap | Low | From the code |

## 1. WebP source without `sizes="auto"` for lazy-loaded images built inside post content

**Found:** 2026-12-04, while checking which loading attributes visitors get.

**What happens:** with the `<picture>` delivery, the `<img>` of a lazy-loaded image in a `[gallery]` shortcode has
`sizes="auto, (max-width: 1024px) 100vw, 1024px"`, but the WebP `<source>` has the same value without `auto`.

**Effect:** a browser that takes the WebP source can't use the image's real width on the page, so it may download a
larger WebP than it needs. In a gallery with several columns of large images, that could cancel out some of the
savings. On a stub page with a 150 px column, Chromium loaded the 1024 px WebP instead of the 300 px one.

**Cause:** `wp_get_attachment_image()` runs while `the_content` is being filtered, and WordPress leaves loading
attributes out at that point. `Delivery::attachment_image()` wraps the image then, copying its `sizes` to the source.
Later `wp_filter_content_tags()` adds `loading="lazy"` and `auto` to the `<img>` only. `Delivery::content_image()`
doesn't update the source: these images have no `wp-image-{id}` class, so it gets no attachment ID, and the `<img>` is
already marked as wrapped.

**Also affected:** featured images in a Latest Posts block inside post content (tested). The same should go for any other
image built with `wp_get_attachment_image()` there, such as a Query Loop on a static page.

**Not affected:** image blocks (wrapped after WordPress adds the attributes) and images built outside post content.
Both were checked. The swap delivery has no `<source>`.

**Reproduced with:** a temporary PHPUnit test on WordPress 7.1.5, based on `DeliveryTest`: an attachment with WebP
versions, in the main loop, with `[gallery size=large ids=...]` run through `the_content`.

**To decide with the fix:** how the source gets the final `sizes`. The fix needs a test that the source and the `<img>`
have the same `sizes` in a lazy-loaded gallery.

## 2. Broken image when a post's image URL isn't where the attachment's files are

**What happens:** `Delivery::copy_url()` matches by file name only and adds `.webp` to whatever URL the `<img>` has. With
`class="wp-image-8"` and `src="https://old-site.example/.../photo-1024x576.jpg"`, the page asks the old site for
`photo-1024x576.jpg.webp`. The same goes for a file of the same name in another uploads folder.

**Effect:** the WebP doesn't exist there and browsers don't fall back, so visitors see a broken image that worked before.
Likely on migrated or staging sites whose posts still name the old address.

**To decide with the fix:** how to recognize the attachment's own URLs. Matching the folder too is simple, but doesn't
cover an old host with the same folders, and a CDN's host must keep working.

## 3. A script that changes an image has no effect (WooCommerce variations)

**What happens:** when a script sets `src` and `srcset` on an `<img>` inside our `<picture>`, the browser keeps showing the
WebP source. WooCommerce's `add-to-cart-variation.js` does this to the main product image, which WooCommerce builds with
`wp_get_attachment_image()` (both read from its trunk).

**Effect:** choosing another variation should leave the old product photo on screen. Other galleries and sliders that
change `src` would be affected too. Reproduce in WooCommerce before fixing. The swap delivery has no `<source>`.

## 4. Broken images when `srcset` URLs contain commas (some image CDNs)

**What happens:** `Delivery::split_srcset()` splits at every comma. An address such as
`/cdn-cgi/image/width=300,quality=75/photo.jpg` is cut in two and written back with a space after the comma. Its comment
says such a URL is left out, which isn't so.

**Effect:** on a stub page Chromium requested `cdn/width=300`. With the swap delivery the `<img>`'s own `srcset` is
damaged as well.

## 5. A replaced image keeps showing its old picture while automatic optimization is off

**What happens:** another plugin writes a new picture to the same path and WordPress regenerates the sizes. The sizes'
WebP versions are dropped, but the main file's isn't, and it is still sent.

**Tested:** with automatic optimization on, the upload job drops it. With it off, the old one is sent until the image is
optimized again. A plugin that rewrites a file without regenerating metadata should have the same effect in both cases.

## 6. A theme's own `<picture>` loses its sources

**What happens:** a theme that writes `<picture><source media="..."> + wp_get_attachment_image()` gets our `<picture>` nested
inside its own. The browser then ignores the theme's sources.

**Effect:** a phone gets the desktop image instead of the theme's mobile crop. The readme says images a theme already wraps
are left alone. The known gap for `<picture>` in block theme templates (`notes/audit-brief.md`) is related.

## 7. The lightbox's enlarge button doesn't appear when hovering over the image

**What happens:** WordPress shows it with `.wp-lightbox-container img:hover + button`. Our `<picture>` goes around the `<img>`
only, so the button is no longer next to it.

**Effect:** the button stays invisible until the pointer or the keyboard reaches it. Clicking the image still opens the
lightbox, which is all the e2e test checks. Theme CSS with similar selectors (`figure > img`) breaks the same way.

## 8. Too large a file on ordinary screens when `srcset` lists only a `2x` file

For `<img src="m.jpg" srcset="l.jpg 2x">`, browsers use `src` at 1x. Our source lists only the `2x` file, so ordinary
screens load that one. WordPress writes widths instead, so this needs a theme or plugin that sets its own `srcset`.

## 9. An image block gets no WebP when the same image is built earlier in the content

`Delivery::note_pictures()` is meant to find other people's `<picture>` elements, but also notes ours. With a `[gallery]`
and an image block showing the same file, only the gallery's image got WebP.

## 10. Emails built in the background get WebP addresses

`Delivery::active()` doesn't exclude cron, so a newsletter plugin that runs `the_content` there gets rewritten images.
With the swap delivery there is no JPEG to fall back to in mail apps without WebP.

WooCommerce's newer order emails include product photos too. They are built where the order is placed, not in cron (read in
its trunk).

## Not bugs, but missing from the readme's "Where are the WebP versions not used?"

Read from the code: the enlarged image in WordPress's lightbox, CSS backgrounds (a fixed or repeated Cover block), content
loaded through `admin-ajax.php`, and images a theme passes through `wp_kses_post()` (this one tested).
