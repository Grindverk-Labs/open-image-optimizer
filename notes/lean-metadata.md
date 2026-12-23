# Leaner metadata before 1.0, and what belongs in Image Rights

Findings, 2026-12-22, read from `main` at 17c08a2 (branch `investigate/lean-metadata`). Implemented per `notes/lean-metadata-plan.md`.

Maintainer's brief: remove the metadata UI from Open Image Optimizer before 1.0, move functions out where that makes
sense, and recommend other plugins (Image Source Control, the planned Image Rights) for the rest.

## 1. What the plugin has

| Part | Where | Needed for optimizing? |
|---|---|---|
| Metadata card: mode, ICC toggle, two keep-list boxes | `src/admin/setup/metadata-card.js` (176 lines), `settings-payload.js`, `Admin/Setup.php` | No |
| Saved settings `metadata.{mode,keep_icc,embedded,attachment_meta}` | `Settings/Settings.php` | No: the defaults are enough |
| Filter that carries metadata into the new file | `src/metadata/` (about 1,770 lines), run by the worker | Yes |
| Guard that puts `image_meta` back after the plugin's own saves | `Media/MetaGuard.php` | Yes, small |
| Log: "Metadata: kept rights, layout and color" for each record | `logs-page.js`, `LogsController.php` | No: the same on nearly every record |
| Log: kept, removed and could not keep, for each file | `logs-page.js` | Useful: shows that GPS went and what a WebP lost |
| Site Health line | `Admin/Diagnostics.php` | Useful for support |

There is no rights data in WordPress: no table, post meta, field or output. Nothing has to be moved to another plugin.

## 2. Can the embedded filter move to another plugin?

No.

- Re-encoding produces a file without metadata. Only the code that has both the old and the new bytes can carry it
  over, and that is the worker in the browser.
- The same code keeps the orientation, color profiles and HDR gain maps, and removes GPS. Rights are 15 of the 22 keys in
  its list, so taking them out would save almost no code.
- Image Source Control Lite doesn't read files. If the optimizer dropped the rights, its users would lose them, except
  where an original was kept.
- Image Rights will read files, but only from the day it is installed. Images optimized before that would have nothing
  left to read.
- Google reads the same fields from the file, and advises keeping them:
  https://developers.google.com/search/docs/appearance/structured-data/image-license-metadata

The other direction, writing another plugin's data into the files, needs a metadata writer the plugin doesn't have and
ties it to that plugin's storage. Not recommended.

## 3. What other plugins can take over

Editing, storing and showing rights: all of it. The optimizer should say so in `readme.txt`, not in the admin.

Image Source Control Lite 3.16.0, read from its source:

- Stores per image: `isc_image_source`, `isc_image_source_url`, `isc_image_source_own`, `isc_image_licence` (a name from
  a list in its settings) and `isc_ai_label` (`ai`, `ai-modified`, `ai-generated`).
- Shows them as captions and lists. No structured data output was found in its code.
- Doesn't read embedded metadata. Showing IPTC copyright is a Pro feature; Pro was not examined.
- Needs WordPress 6.9; Open Image Optimizer supports 6.6.

Image Rights can use that data through post meta, or the `isc_raw_attachment_get_*` filters, as one more source beside
embedded and edited values. That belongs in Image Rights. The optimizer needs no code for it.

## 4. Traps when removing the settings

1. **Settings hash.** `JobService::settings_hash()` includes the whole metadata section, keep-list and all. Any change to
   it makes the next bulk run optimize the whole library again. With the current defaults left as they are, sites
   that never changed them keep their hashes.
2. **Migration steps 9 and 12** rebuild old hashes from `Settings::get()['metadata']`. They need no code change: reading
   the defaults (plus any filter) matches files made with the defaults so they stay current, even on a site that
   customized the settings later, while files made with customized settings match nothing, stay out of date, and are
   redone by the next bulk run, which is intended since the site is back on the defaults.
3. **Customized sites.** Leaving saved values in place would keep, for example, "Keep all metadata" (GPS included) on
   with no visible setting. Deleting them returns the site to the default; its next bulk run redoes those files.
   Metadata that was stripped comes back only where an original was kept.
4. **REST.** `GET`/`POST /settings`, `POST /setup` and the log response change shape, so `REST_PROTOCOL` goes up.
5. **Numbers on `main`:** the schema is at 12, so the new migration step is 13. `REST_PROTOCOL` is 9 and becomes 10.

## 5. A gap found on the way

`Iptc4xmpExt:DigitalSourceType`, the field Google reads to label AI images, is not in the default keep-list, so the
plugin removes it. Adding it to the list would change every settings hash (trap 1). Treating it as always kept in
`keyFilter()` (`src/metadata/policy.js`), as Orientation is, doesn't.

## 6. Code that could go as well

"Keep all" and "ICC off" have their own branches in `policy.js`, `write.js` and `retarget.js`, and `icc.js` (82 lines)
is used only for "ICC off". They stay reachable through the `open_optimizer_settings` filter. Removing them changes the
hashed options, so it needs a migration that rewrites the hashes in every image's record. That is more risk than the
few hundred lines are worth just before 1.0.
