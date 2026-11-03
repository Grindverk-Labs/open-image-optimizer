=== Open Image Optimizer ===
Contributors: schnoggo
Tags: images, optimization, compression, webp, media library
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Optimize JPEG, PNG, and WebP images in your browser with bundled WebAssembly codecs. No accounts, services, or server image libraries.

== Description ==

Open Image Optimizer reduces the size of Media Library images without sending them anywhere. Compression runs in your browser, in Web Workers, using WebAssembly codecs bundled with the plugin. It works on hosts that lack server-side image tools.

* JPEG, PNG, and WebP, always kept in their original format.
* Original files are backed up and can be restored.
* No accounts, licenses, telemetry, or outbound requests.

Optimization needs a wp-admin page open in a browser. Automatic optimization of new uploads runs in the background while an administrator is signed in.

== Bundled software and licenses ==

The plugin's own code is GPLv2 or later. It bundles these compiled WebAssembly codecs, unmodified from their npm packages:

* MozJPEG via @jsquash/jpeg (Apache-2.0; MozJPEG is under the IJG, BSD-3-Clause, and zlib licenses). Source: https://github.com/jamsinclair/jSquash
* libwebp via @jsquash/webp (Apache-2.0; libwebp is BSD-3-Clause). Source: https://github.com/jamsinclair/jSquash
* oxipng via @jsquash/oxipng (Apache-2.0; oxipng is MIT). Source: https://github.com/jamsinclair/jSquash
* PNG decoder via @jsquash/png (Apache-2.0). Source: https://github.com/jamsinclair/jSquash
* libimagequant via libimagequant-wasm (bindings MIT; libimagequant is GPL-3.0-or-later). Source: https://github.com/akshetpandey/libimagequant-wasm and https://github.com/ImageOptim/libimagequant

Because libimagequant is GPL-3.0-or-later, copies of this plugin as distributed, which include it, are covered by GPLv3.

The uncompiled source of the plugin's JavaScript is in the src/ directory, built with `npm run build`.

== Changelog ==

= 0.1.0 =
* Development scaffold.
