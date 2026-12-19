# Changelog

## 1.0.0 (2026-12-19)

First release.

- *Tools → Translation Export* exports entries from one site of a multisite install into one or more other sites, as XLIFF 1.2 or CSV: one file per language, zipped when there are several. Entries are picked per collection, from several collections if needed.
- Only fields marked localizable are exported: text, textarea, markdown and Bard, also inside Replicator, Grid, Group and Bard sets. Other localizable fields are listed in the export summary and left as they are.
- Bard is split into one segment per paragraph and heading. Bold, italic, links and other marks become XLIFF inline tags, line breaks standalone tags, and they are put back as marks on import. Link addresses are not written into the file.
- Existing translations are filled in as targets and marked for review.
- Importing a file shows a preview per entry and field, with the current text next to the translation, before anything is saved. It warns about source text that changed since the export, entries deleted since, and segments that are missing or empty.
- Apply writes the ticked fields into the file's site only. A missing localization is created as a draft, with the origin Statamic would give it. A file imported as it was exported leaves the content unchanged, byte for byte.
- With revisions on, an import saves the entry directly, without a working copy or a revision. The preview warns when an entry has a working copy, because publishing it later would replace the imported text.
- Every export is listed with its date, person, entries, languages, format, status (sent, partly imported, imported, outdated), its files and the files imported into it. Exports can be deleted.
- A new permission, *Export entries for translation and import translated files*. Exporting needs access to the sites and permission to view each entry; importing needs permission to edit each entry in the target site. Both are checked on the server.
- Imported files must be signed by the site that exported them. XML is read without document type declarations, entities or network access, and uploads are limited in size and number of segments.
