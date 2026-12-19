# Changelog

## 1.0.0 (2026-12-20)

First release.

- *Tools → Translation Export* exports entries from one site of a multisite install into one or more other sites, as XLIFF 1.2 or CSV: one file per language, zipped when there are several. Entries are picked per collection, from several collections if needed.
- Only fields marked localizable are exported: text, textarea, markdown and Bard, also inside Replicator, Grid, Group and Bard sets. Other localizable fields are listed in the export summary and left as they are.
- Bard is split into one segment per paragraph and heading. Bold, italic, links and other marks become XLIFF inline tags, line breaks standalone tags, and they are put back as marks on import. Link addresses are not written into the file.
- Existing translations are filled in as targets and marked for review.
- Importing a file shows a preview per entry and field, with the current text next to the translation, before anything is saved. It warns about source text that changed since the export, entries deleted since, segments that are missing or empty, and translations of text, textarea and markdown fields that add HTML or a `javascript:`, `vbscript:` or `data:` link the source text does not have. Such fields are not ticked.
- Apply writes the ticked fields into the file's site only. A missing localization is created as a draft, with the origin Statamic would give it; with `publish_new_localizations` on, it is published for people who may publish. A file imported as it was exported leaves the content unchanged, byte for byte.
- Entries are saved as the Control Panel saves them. With revisions on, a published entry is saved as a working copy for people who may not publish it, and the published text stays as it is; if it already has a working copy, it is not imported. People who may publish save the entry itself, and the preview warns when it has a working copy. The preview shows which entries become working copies.
- The list shows the exports the person has access to, with date, the name of the person who made it (and the email address, for super users), entries, languages, format, status (sent, partly imported, imported, outdated), its files and the files imported into it. The person who made an export, and super users, can delete it.
- A new permission, *Export entries for translation and import translated files*. Exporting needs access to the sites and permission to view each entry; importing needs permission to edit each entry in the target site. An export's files need permission to view all its entries, and for an entry deleted since, its collection. The preview shows nothing about entries the person may not view, and does not import them. All of this is checked on the server.
- Imported files must be signed by the site that exported them. XML must be UTF-8 or UTF-16 and is read without document type declarations, entities or network access. Uploads are limited in size, number of segments and inline tags per segment (2,000), and kept only when their preview could be made, under a unique name.
- CSV files quote every cell. A cell that would start a formula gets an apostrophe in front, which the import removes.
