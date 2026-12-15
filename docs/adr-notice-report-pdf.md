# ADR: server-side PDF of the notice report (tc-lib-pdf)

Status: accepted (decision E4, 2026-12-14). Spike done 2026-12-15 in the gate image (`nextcloud:33`, PHP 8.4).

## Decision

The report of a notice (course type "notice") is also offered as a real PDF made on the server, next to the CSV. The library is **`tecnickcom/tc-lib-pdf` `^8.93`** (8.93.0), the font is **one merged font** for Latin, Cyrillic, Arabic and Chinese, and both ship inside the app.

## Spike result

| Check | Result |
|---|---|
| Licence | All 14 installed packages are `LGPL-3.0-or-later` (`composer licenses`), which is compatible with the app's AGPL-3.0. No dependency outside tecnickcom. `composer audit`: no advisory. |
| de / ru / uk / ar / zh_CN | The PDFs render correctly. `pdffonts`: one font, `CID TrueType`, `Identity-H`, embedded yes, subset yes, Unicode map yes. `pdftotext` gives back the names in every script. Arabic comes out in presentation forms, which NFKC turns back into the letters. Right to left (layout and bidi of mixed cells) checked visually. |
| Size | The prefixed library is 8.6 MB unpacked and 1.8 MB as tar.gz. The font is 3.8 MB unpacked and 2.9 MB as tar.gz. A dry run of the release copy (same directories as `make release`, current bundle) gave **9.99 MB** with the PDF parts against **5.32 MB** without them: **+4.7 MB**, below the 15 MB stop limit. That is not a signed App Store upload. `verify-release.sh` holds a 12 MB budget. |
| Speed | Final layout, PHP 8.4, as www-data: 200 rows 0.23 s / 46 MB peak, **20000 rows (the cap) 8.0 s / 109 MB peak, 4.7 MB PDF**. That is well inside Nextcloud's 512 MB and the PHP time limit, so the cap stays at 20000 lines (413 above it). |

## Why one merged font

tc-lib-pdf draws a text cell in **one** font and has no fallback per glyph. The spike showed two failures with separate fonts:

- DejaVu Sans has Arabic, but not the ligature U+FDF2. The library's Arabic shaping always writes that ligature for the word الله, so names like "عبد الله" got a missing-glyph box.
- Droid Sans Fallback (CJK) has no Latin glyphs, so "张伟 (Wei Zhang)" lost its Latin part.

`scripts/build-pdf-fonts.sh` therefore merges Noto Sans, Noto Sans Arabic (which has U+FDF2 and the presentation forms) and Droid Sans Fallback into `LearningReportSans` with fontTools. It scales the sources to 1000 units per em, drops hinting and layout tables, and renames the result. The library's own converter then turns it into `app/fonts/`. The output is committed together with the sha256 of each source (`app/fonts/SOURCES`).

- **Licence of the font:** the merge contains OFL glyphs, so the merged font is distributed under the SIL OFL 1.1. The Apache 2.0 notice of the Droid glyphs is kept (`app/fonts/LICENSE-*`, `app/fonts/README.md`, `ACKNOWLEDGEMENTS.md`).
- **One weight only:** a second, bold merged font would add about 3 MB. Headings are larger instead, and table headers are shaded.
- **Not CID-0 (`cid0cs`):** those fonts are not embedded, and viewers without Asian font packs show blank characters.

## Packaging

- `app/vendor-bin/pdf/` is its own composer project (`composer.json`, `composer.lock`, `config.platform.php = 8.2`). **This deviates from the spec**, which named `app/composer.json`. The dev tools there need PHP ≥ 8.4.1 (PHPUnit 13), so a platform of 8.2 cannot resolve there. It would also put an unprefixed copy into `vendor/`.
- `scripts/build-vendor.sh` builds the library in the pinned image:
  - `composer install --no-dev`
  - `composer audit`
  - php-scoper 0.18.20, with the phar pinned by sha256, using the prefix `OCA\Learning\Vendor\`
  - a generated PSR-4 autoloader that answers only for that prefix, with no Composer ClassLoader
  - output to `app/vendor-scoped/` (gitignored), with a fingerprint in `BUILD-INFO`
  - a content manifest `MANIFEST.sha256` (sha256 of every file), whose own hash is in `BUILD-INFO`
- The build is reproducible: no date and no terminal-width output in `NOTICE` or `BUILD-INFO`. Two builds of the same lock gave identical trees (`diff -r`). This matters because the signature hashes every shipped file: a rebuild after signing must give the same bytes.
- Two apps that ship tc-lib cannot collide, because the classes have different names. This was checked in one PHP process, and later with two installed apps on NC 33 and NC 35 (see Follow-ups): an unprefixed tc-lib loaded first, the other side defining `K_PATH_FONTS`, then our renderer from the packaged copy. It rendered with our own font. The app never defines `K_PATH_FONTS`. The font is passed as a file, and the library may read only the font directory: `allowedPaths`, no markup paths, no hosts.
- The library itself defines `K_PATH_CACHE` as the system temp directory, if no one did before. A render with the app tree read-only, as www-data, wrote no file anywhere (`find -newer`), so `occ integrity:check` will not see extra files.
- **Release:**
  - `make release` refuses a `vendor-scoped/` built from another lock, or changed after its build (`build-vendor.sh --check` compares the fingerprint and every file against `MANIFEST.sha256`), copies it, and ships `fonts/`.
  - `lifecycle-probe.sh` builds it for the state under test (`RELEASE_SET_PDF`).
  - `verify-release.sh` checks that the prefixed library, the autoloader and the font are in the published tarball, that its `vendor-scoped/` matches its manifest (`build-vendor.sh --verify-tree`), plus the size budget.
  - `scripts/build-vendor.test.sh` proves the content check (edited, added, removed file; edited manifest) without Docker.
  - `signature.json` covers the files, because they are in the tarball before signing.
- **Gates:** `gate-container.sh` builds `vendor-scoped/` (and runs `composer audit`) before PHPStan (`scanDirectories`) and PHPUnit. It installs `poppler-utils`, so the renderer tests read real PDFs back.

## Runtime behaviour

- `TcLibNoticeRenderer` loads `vendor-scoped/autoload.php` only when the export runs and only if it exists. Without it, or without the font:
  - `isAvailable()` is false
  - `GET /api/notices/{id}/report/export/pdf` answers 503 `pdf_unavailable`
  - the report hides the button (`pdf_available` in the report and in the manager view)
- The report also names `pdf_max_rows` (20000). Above it the report disables the PDF button and says to filter first. The button fetches the PDF (axios, blob) and does not navigate. A 413 `too_many_rows`, a 503 `pdf_unavailable`, a 429 or a 500 is shown as a translated message under the button, and the report stays on screen. The CSV still downloads by navigation (it has no cap and no 503).
- Text goes only through `getTextCell()`, never through the HTML parser, because names and titles are typed by people.
- The footer names the sha256 of the CSV body **without** the BOM (`NoticeReportCsv::body()`) and the head of the audit chain. To compare against a CSV download, take the CSV with the same filters and in the same language, at the same moment, then hash it without its first 3 bytes: `tail -c +4 report.csv | sha256sum`.
- Access is the same as the CSV route: `build()` runs first and is the instructor check, so a learner gets 403, never 503. Each export is written to the audit log as `notice.report.exported {format: pdf}`.

## Alternatives that were ruled out

- mPDF: GPL-2.0-only, so it cannot be combined with AGPL.
- TCPDF < 7: every version is blocked by an advisory. 7.x is a shim over tc-lib-pdf.
- dompdf: no Arabic shaping or bidi.
- FPDF/tFPDF: no bidi.
- A browser print page, as the certificate uses: this contradicts E4 (a real server-side PDF). It remains the fallback if the size is ever unacceptable. The cheaper step first would be to drop the CJK part of the font (≈ 2 MB compressed) and leave zh_CN on the CSV only.

## Follow-ups

- Updating tc-lib: run `composer update` in `app/vendor-bin/pdf` (in a container), then `scripts/build-vendor.sh`. After a change to the font converter's format, also run `scripts/build-pdf-fonts.sh`. Weekly upstream releases are expected, and `composer audit` in the gate reports advisories.
- Release checks after the review (2026-12-15), with `scripts/signed-release-probe.sh` on a tarball from `make release` (staged tree, 9.6 MB):
  - Signed with a throwaway CA in the container (CN=learning; the real key was not used), installed from the signed tarball: `occ integrity:check-app learning` clean on **NC 33.0.9** (pinned gate image) and **NC 35.0.3**. An edited file in `vendor-scoped/` gave `INVALID_HASH`, an extra one `EXTRA_FILE` (so the check was not vacuous). Still clean after the exports: the render writes nothing into the app.
  - A published notice exported over HTTP by its instructor: 200, `%PDF-`, one embedded font, the German, Arabic and Chinese names extractable; a learner: 403.
  - Two apps on a real instance: a second app with its own unprefixed tc-lib-pdf (composer `^8.93`), loaded on every request and defining `K_PATH_FONTS`. The export still worked and used our font (NC 33 and NC 35).
- Still open for the release:
  - `lifecycle-probe.sh` with `RELEASE_SET_PDF` (fresh install and upgrade, pgsql and mysql). Its edit is checked only by `bash -n`.
  - The signature with the real key, then `occ integrity:check-app` on that tarball (the probe above shows the file sets match; the key itself is the release checklist's step).
  - An App Store test upload.
  - NC 34 (33 and 35 were checked).
