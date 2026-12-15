# The report font of the notice PDF

`learningreportsans.*` is one font for the server-side PDF of a notice report (`lib/Service/Notice/TcLibNoticeRenderer.php`). The PDF library draws a text cell in a single font, and a name or title can mix Latin, Cyrillic, Arabic and Chinese, so the font is merged from three free fonts. Each PDF embeds a subset with only the glyphs it uses.

| Part | Covers | Copyright | Licence |
|---|---|---|---|
| Noto Sans Regular | Latin, Greek, Cyrillic | 2010–2020 Google Inc. / Google LLC | SIL Open Font License 1.1 (`LICENSE-OFL-1.1`) |
| Noto Sans Arabic Regular | Arabic, with the presentation forms and the ligature U+FDF2 | 2010–2020 Google Inc. / Google LLC | SIL Open Font License 1.1 (`LICENSE-OFL-1.1`) |
| Droid Sans Fallback | Chinese, Japanese, Korean | 2006–2010 Google Corp. ("Droid" is a trademark of Google Corp.) | Apache License 2.0 (`LICENSE-Apache-2.0`) |

The merged font is a modified version of these fonts and is distributed under the SIL Open Font License 1.1, with the Apache 2.0 notice of the Droid Sans Fallback glyphs kept. It carries its own name (`LearningReportSans`), not the names of its sources.

- `learningreportsans.json`: metrics, `learningreportsans.z`: the font (zlib), `learningreportsans.ctg.z`: the character-to-glyph map, in the format of tc-lib-pdf-font.
- `SOURCES`: the source files with their sha256, the Debian package versions and the converter version.
- Rebuild: `scripts/build-pdf-fonts.sh` (runs in the pinned Nextcloud image; there is no PHP on the workstation). Why one merged font: `docs/adr-notice-report-pdf.md`.
