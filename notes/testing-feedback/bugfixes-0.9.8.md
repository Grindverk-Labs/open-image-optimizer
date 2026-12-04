# Bugs found in 0.9.8

Feedback on 0.9.8 (the audit baseline), collected here first. No fixes start until the list is complete and the
maintainer has approved what to fix.

| # | Bug | Where | Status |
|---|---|---|---|
| 1 | WebP source without `sizes="auto"` for lazy-loaded images built inside post content | Visitor's page | Confirmed, not fixed |

## 1. WebP source without `sizes="auto"` for lazy-loaded images built inside post content

**Found:** 2026-12-04, while checking which loading attributes visitors get.

**What happens:** with the `<picture>` delivery, the `<img>` of a lazy-loaded image in a `[gallery]` shortcode has
`sizes="auto, (max-width: 1024px) 100vw, 1024px"`, but the WebP `<source>` has the same value without `auto`.

**Effect:** a browser that takes the WebP source can't use the image's real width on the page, so it may download a
larger WebP than it needs. In a gallery with several columns of large images, that could cancel out some of the
savings. The download sizes haven't been measured.

**Cause:** `wp_get_attachment_image()` runs while `the_content` is being filtered, and WordPress leaves loading
attributes out at that point. `Delivery::attachment_image()` wraps the image then, copying its `sizes` to the source.
Later `wp_filter_content_tags()` adds `loading="lazy"` and `auto` to the `<img>` only. `Delivery::content_image()`
doesn't update the source: these images have no `wp-image-{id}` class, so it gets no attachment ID, and the `<img>` is
already marked as wrapped.

**Not affected:** image blocks (wrapped after WordPress adds the attributes) and images built outside post content.
Both were checked. The swap delivery has no `<source>`.

**Reproduced with:** a temporary PHPUnit test on WordPress 7.1.5, based on `DeliveryTest`: an attachment with WebP
versions, in the main loop, with `[gallery size=large ids=...]` run through `the_content`.

**To decide with the fix:** how the source gets the final `sizes`. The fix needs a test that the source and the `<img>`
have the same `sizes` in a lazy-loaded gallery.
