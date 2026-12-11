# Release Notes for Translation CSV Export

## 1.1.2 - 2026-12-11

### Security
- Require `phpoffice/phpspreadsheet` ^5.11. Since 5.11.0 the Xlsx reader also checks the metadata of encrypted workbooks for DOCTYPE and entity declarations before parsing it, like every other XML part of an uploaded file.

### Changed
- The developer name shown in the control panel is now Studio Point Black.

## 1.1.1 - 2026-11-02

### Security
- Require `phpoffice/phpspreadsheet` ^5.10. Versions up to 5.9.0 are affected by XML external entity and denial-of-service issues in the spreadsheet readers (GHSA-rxj4-h86g-25gc, GHSA-3x94-m842-937c, GHSA-j2w7-387v-m2rq, GHSA-2phh-27fw-q4gc). The plugin parses uploaded `.xlsx` files on import, so updating is recommended for every site with the import utility enabled. Craft CMS itself still allows older versions; this release makes Composer update the library when the plugin is updated.

### Added
- `SECURITY.md` with the coordinated vulnerability disclosure policy.

## 1.1.0 - 2026-09-14

### Added
- **Translations (Word, source | translation)** export type: a `.docx` with a heading and table per page, the source texts on the left and an empty column on the right, grey rows per block. Links, bold and italic are real Word formatting; the import converts them back to HTML and restores the original link attributes. Importable like the Excel workbook.
- Rich text is exported as **one column per text segment without HTML tags**: headings, paragraphs and styled spans each get a cell; lines of the same style separated by `<br>` stay together. On import the texts are put back into the existing HTML structure.
- Entries embedded in CKEditor fields (buttons, columns, …) are exported and imported like blocks, nested as deep as needed.
- Hyper link fields: the link text is exported and imported.
- Readable column labels built from block type and field names (e.g. "Tekstblok Titel"); the technical keys moved to a hidden first row.

### Changed
- Block columns are keyed by position and block type (`blocks[2:textBlock].field`); the `[n].id` columns are gone. Workbooks exported with 1.0.x can still be imported.

## 1.0.1 - 2026-09-09

### Fixed
- Declared `phpoffice/phpspreadsheet` and `moneyphp/money` as explicit dependencies instead of relying on Craft's, and require Craft CMS 5.9+, the first release that ships PhpSpreadsheet.

## 1.0.0 - 2026-09-03

### Added
- Initial release.
- **Flat (one column per field)** export type in the entries index **Export…** dialog.
- **Translations (Excel, one sheet per language)** export type: an .xlsx workbook for translation agencies.
- **CSV Export** utility to download a CSV for a section, site and status, with field selection.
- **CSV Import** utility (and an **Import translations…** button on the entries index) that imports translated workbooks or CSVs with a preview. Only translatable text fields are written, the source language is never touched, empty cells are ignored and existing translations are kept unless overwriting is enabled.
- `php craft csv-export/export` and `php craft csv-export/import` console commands.
- Matrix, Neo and Content Block fields flattened to columns; SEO Fields, SEOmatic and Ether SEO split into title/description/social columns.
- Settings for delimiter, UTF‑8 BOM, date format, multi-value separator, Matrix flattening mode and column labels.
- Control panel translations in English, Dutch, French and German.
