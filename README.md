# Karelia Translation Export

Send Statamic entries to translators as XLIFF or CSV, and import the translations back. **[Product page](https://ziroxonline111.github.io/karelia-labs/products/karelia-translation-export/)** · [Documentation](https://ziroxonline111.github.io/karelia-labs/products/karelia-translation-export/docs/) · [Support](https://ziroxonline111.github.io/karelia-labs/products/karelia-translation-export/support/) · [Security](https://ziroxonline111.github.io/karelia-labs/products/karelia-translation-export/security/) · [Privacy](https://ziroxonline111.github.io/karelia-labs/products/karelia-translation-export/privacy/) · [EULA](https://ziroxonline111.github.io/karelia-labs/products/karelia-translation-export/eula/)

Choose entries, a site to translate from and the sites to translate into, and download one file per language for your translators or translation agency. When the translation comes back, upload it: the addon shows each field's current text next to the translation, warns about text that changed in the meantime, and writes only the fields you tick into the target site. Bold, italic, links and line breaks in Bard come back where they were.

![Tools → Translation Export: the preview of an import, with the current Swedish text next to the translation](https://raw.githubusercontent.com/ziroxonline111/statamic-translation-export/main/docs/overview.png)

## Requires Statamic Pro

Translation Export works between the sites of a multisite install, and multisite is a Statamic Pro feature. On Statamic Core, with one site, there is nothing to translate into, and the addon's pages say so.

## Why

Statamic keeps each language of an entry as a localization, but it has no way to hand text to a translator. Copying field by field into a document loses the formatting in Bard, misses the text inside Replicator sets and Grid rows, and putting the translation back is the same work again. Translation agencies and translation tools work with XLIFF files; Statamic does not write or read them.

## Features

- **Export entries** from one site into one or more other sites: pick a collection, tick the entries (or all of them) and choose XLIFF 1.2 or CSV. You get one file per language, zipped when there are several.
- **Only the text that is translated.** Fields marked *localizable* in the blueprint: text, textarea, markdown and Bard, also inside Replicator, Grid, Group and Bard sets. Other localizable fields, such as numbers, toggles, selects and the slug, are listed in the export summary and stay as they are.
- **Bard formatting is kept.** Each paragraph and heading, also in lists and quotes, is one segment. Bold, italic, links and other marks are XLIFF inline tags around the words they belong to; line breaks are standalone tags. Link addresses stay on your site.
- **Existing translations are filled in** in the file, marked for review, so a translator can update a translation instead of starting over.
- **Preview before anything is saved.** Per entry and field: the text the target site shows now, next to the translation in the file, with formatting.
- **Warnings** for text that changed in the source after the export (each segment carries a hash of its source text), for entries deleted since, for segments that are missing or left empty, and for translations that add HTML or a link the source text does not have. Fields with such changes are not ticked.
- **Apply writes only the ticked fields**, only into the target site, and saves each entry as the Control Panel would for the importing person: with revisions on, someone who may not publish an entry gets a working copy. A missing localization is created, as a draft, with the origin Statamic would give it. Fields that are not ticked keep their values, and the files of the source entry and of other sites are not written.
- **A file imported as it was exported changes nothing.** We test this byte for byte, for XLIFF and CSV.
- **Your exports in one list** under *Tools → Translation Export*: every export you have access to, with date, person, entries, languages, format, status (*Sent*, *Partly imported*, *Imported*, *Outdated*), links to the exported and imported files, and *Delete* for the person who made it.
- **Statamic's permissions decide**, checked on the server. See [Who can do what](#who-can-do-what).
- **Careful with files.** XML is read without document type declarations, entities or network access. Uploads have a size and a segment limit, and only files exported by your own site are accepted.

## Requirements

- **Statamic Pro** 6.45 or later, with more than one site
- PHP 8.3 or later, with the `dom`, `libxml` and `zip` extensions (they are in most PHP builds)

## Installation

```bash
composer require karelialabs/statamic-translation-export
```

**Translation Export** appears under **Tools** in the Control Panel for super users. To give it to others, tick **Export entries for translation and import translated files** on their role, under *Translation Export*.

## Exporting

1. Open **Tools → Translation Export** and choose **New export**.
2. Choose the site to translate from and the sites to translate into.
3. Choose a collection and tick entries. You can tick entries in several collections before you export. Each entry shows whether it is already translated in the chosen sites.
4. Choose **XLIFF 1.2** or **CSV** and select **Export**. The download starts, and the summary lists the fields that were not exported.

The export is listed under **Tools → Translation Export**, where each language's file can be downloaded again.

## Translating

**XLIFF.** Send each language's `.xlf` file as it is. Translators fill in the `<target>` of each unit and keep the inline tags (such as `<g id="1">…</g>`) around the words they belong to. The `original` attribute of `<file>` identifies the export: leave it as it is. A unit can be left without a translation.

**CSV.** Open the file in a spreadsheet and write the translation in the **target** column. Keep the **unit** and **job** columns and the first row. The file can be saved with commas, semicolons or tabs, in UTF-8 or UTF-16. Formatting appears as the same inline tags as in XLIFF; keep them around the right words. Every cell is in quotes. A cell that a spreadsheet would run as a formula (starting with `=`, `+`, `-`, `@`, a tab or a carriage return) starts with an apostrophe in the file; the import removes it again. Open the file with commas as the separator (in Excel: *Data → From Text/CSV*): a spreadsheet app that splits on semicolons or tabs, as many do in Europe, can split a cell at a semicolon or tab in its text.

## Importing

1. Open **Tools → Translation Export** and choose **Import translation**.
2. Upload one language file. A zip from the export needs to be unzipped first.
3. Check the preview. Each changed field is ticked, except fields whose source text changed after the export and fields where a translation adds HTML or a link the source text does not have. Tick or untick fields as you like. The preview also says which entries will be saved as working copies, and why an entry cannot be imported.
4. Select **Apply**. Only the ticked fields are written, into that file's site only.

The import is added to the export in the list, and the file you uploaded is kept with it.

## How the text goes back in

- **Into an existing translation** laid out like the export (the same paragraphs, sets and rows), only the segments whose text differs are replaced. Everything else in the field stays as it is.
- **Into a translation laid out differently** since the export, the field gets the layout of the exported source, with the translation in it. The preview warns about this.
- **Into a new translation**, the field gets the layout of the exported source. Segments without a translation keep the source text.
- **New localizations are drafts**, so nothing goes live before someone publishes it. With `publish_new_localizations` on, they are published for people who may publish entries in the collection, and saved as drafts for everyone else. Their origin is the exported entry, or the root entry when the collection's origin setting is *root*. Like a localization made in the Control Panel, they get the source entry's slug: change it in the entry if each language should have its own URL.
- **Saving** works like saving in the Control Panel: Statamic's events run, and the entry shows the importing person as its last editor. With revisions on:
  - For people who may publish the entry, the import saves the entry itself, so a published translation shows the new text at once. If the entry has a working copy with unpublished changes, the preview warns: the import leaves the working copy as it is, and publishing it later would replace the imported text.
  - For everyone else, the import into a published entry is saved as a working copy, and the published text stays until someone who may publish the entry publishes it. If the entry already has a working copy, it is not imported, because the import would replace that copy; the preview says so.
  - Drafts are saved directly, as in the Control Panel.
- A markdown field is one segment, with its markdown signs (such as `-` before a list item) for the translator to keep. Text fields keep the spaces around their text.
- **Text, textarea and markdown fields are saved as they are in the file.** A translation that adds HTML tags, or a `javascript:`, `vbscript:` or `data:` link, that the source text does not have is flagged in the preview and not ticked. Check it before you tick it.

## Who can do what

- **Use Translation Export:** the permission *Export entries for translation and import translated files*, or super user.
- **Export:** access to the source site and to each target site, and permission to view each entry.
- **Import:** access to the file's site, and permission to edit each entry in that site. Entries the person may not edit are shown without their current text and cannot be applied. Entries the person may not view are shown only as *You may not view this entry*, without title, state or link, and are not imported. With revisions on, a published entry is imported as a working copy for people who may not publish it. These checks run on the server when the preview is made and again on Apply.
- **See an export in the list and download its files:** access to its sites and permission to view all its entries. For an entry deleted since the export, permission to view entries in its collection; if the collection was deleted too, only super users. The list shows who made each export by name; super users also see the email address.
- **Delete an export:** the person who made it, as long as they may still see it, or a super user.

## Configuration

To change the defaults, publish the config file:

```bash
php artisan vendor:publish --tag=statamic-translation-export-config
```

| Key | Default | |
|---|---|---|
| `path` | `storage/statamic/translation-export` | Where exports, their files and imported files are kept |
| `max_upload_kb` | `10240` | The largest file that can be imported |
| `max_segments` | `20000` | The most segments one imported file may contain |
| `publish_new_localizations` | `false` | Publish new localizations straight away, for people who may publish entries in the collection, instead of saving them as drafts |

PHP's own `upload_max_filesize` and `post_max_size` also limit uploads.

## Good to know

- **Entries only.** Globals, taxonomy terms, navigation and asset fields are not exported.
- **Not exported:** Bard fields saved as HTML, code blocks in Bard, and field types other than text, textarea, markdown and Bard. The export summary lists them.
- **One language per file.** A file contains one target site, and an import reads one file.
- **Up to 2,000 entries per export.** Export larger collections in parts.
- **Files are tied to your app key.** Each file is signed with the site's `APP_KEY`, so files exported before the key is changed can no longer be imported. Export them again.
- **XLIFF 1.2.** XLIFF 2 files are not read.
- **UTF-8 or UTF-16.** A file that declares another encoding is refused: save it as UTF-8.
- **Up to 2,000 inline tags in one segment.** A file with more is refused; real texts have a handful.
- **Link addresses are not in the file.** A link gets the address of the tag it carries: in a new translation that is the source entry's link, and the links of a translation that was filled in keep their own addresses as long as the translator keeps their tags. To point a link at another language's page, change it in the entry.
- **Files are kept on your site's disk**, one folder per export in `storage/statamic/translation-export`: the export record with a copy of the exported fields, the exported files, and the imported files as they were uploaded. They stay until you delete the export. A preview that is never applied is deleted after a day, and an upload whose preview cannot be made is not kept. Keep that folder when you deploy, as you keep the rest of `storage`.
- **Not tested:** entries stored in a database instead of files, and files made by specific translation tools. Our tests write and translate the files themselves.
- **Nothing leaves your server.** The addon makes no network requests and has no telemetry.

## Uninstalling

Run `composer remove karelialabs/statamic-translation-export`. Translations that were imported stay in your entries. The exports stay in `storage/statamic/translation-export` until you delete that folder.

## Support

Email **support@karelialabs.com** with your Statamic version and the addon version. Questions and bug reports are welcome.

## Licence

Commercial. A licence from the Statamic Marketplace covers one production site; development and staging copies are free. See [LICENSE.md](LICENSE.md) and the [end user licence agreement](https://ziroxonline111.github.io/karelia-labs/products/karelia-translation-export/eula/).
