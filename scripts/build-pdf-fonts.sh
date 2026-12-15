#!/usr/bin/env bash
# build-pdf-fonts.sh — rebuild app/fonts/: the one font of the notice report PDF.
#
# Usage: scripts/build-pdf-fonts.sh
#
# The PDF library has no per-glyph fallback: a text cell is drawn in one font. A name or title can
# mix Latin, Cyrillic, Arabic and Chinese, so the report uses one merged font
# (scripts/pdf-fonts/merge-fonts.py), in this order (the first font wins for a shared character):
#   1. Noto Sans Regular        Latin, Greek, Cyrillic                 SIL OFL 1.1
#   2. Noto Sans Arabic Regular Arabic incl. the presentation forms
#                               and the ligature U+FDF2 that the
#                               library's shaping writes               SIL OFL 1.1
#   3. Droid Sans Fallback      Chinese, Japanese, Korean (TrueType)   Apache 2.0
# The sources are the Debian packages in the pinned Nextcloud image; their sha256 is written to
# app/fonts/SOURCES. The merged font is converted with the library's own converter
# (tc-lib-pdf-font util/convert.php, the version in app/vendor-bin/pdf/composer.lock) into the
# files the library reads: <name>.json (metrics), <name>.z (the font, compressed) and
# <name>.ctg.z (the character-to-glyph map). Each PDF embeds a subset with the glyphs it uses.
# The output is committed; run this again only to change the fonts or after a converter change.
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
IMAGE="${GATE_IMAGE:-nextcloud:33@sha256:df735d59202b74546ca4f935ec860d8397995a6e4e353926c4876547f6c6c4a5}"
COMPOSER_VERSION="${GATE_COMPOSER_VERSION:-2.10.3}"
COMPOSER_SHA256="${GATE_COMPOSER_SHA256:-7a2d379d5b8ffdaa028580ef26494c36d2feef4b178d3dd1473a4dbc5e17c8d6}"
FAMILY=LearningReportSans
NAME="learning-pdf-fonts-$$"
TMP="$(mktemp -d "${TMPDIR:-/tmp}/learning-fonts.XXXXXX")"
trap 'docker rm -f -v "$NAME" >/dev/null 2>&1 || true; rm -r -- "$TMP"' EXIT

docker run -d --name "$NAME" --entrypoint sleep "$IMAGE" infinity >/dev/null
docker exec "$NAME" mkdir -p /build/src
docker cp "$REPO_ROOT/app/vendor-bin/pdf/." "$NAME:/build/src"
docker cp "$REPO_ROOT/scripts/pdf-fonts/merge-fonts.py" "$NAME:/build/merge-fonts.py"
docker exec -e COMPOSER_VERSION="$COMPOSER_VERSION" -e COMPOSER_SHA256="$COMPOSER_SHA256" -e FAMILY="$FAMILY" "$NAME" bash -euc '
	export DEBIAN_FRONTEND=noninteractive
	apt-get update -qq >/dev/null
	apt-get install -y -qq --no-install-recommends fonts-noto-core fonts-droid-fallback python3-fonttools >/dev/null
	curl -fsSL -o /usr/local/bin/composer "https://getcomposer.org/download/$COMPOSER_VERSION/composer.phar"
	echo "$COMPOSER_SHA256  /usr/local/bin/composer" | sha256sum -c --quiet
	chmod +x /usr/local/bin/composer
	cd /build/src
	COMPOSER_ALLOW_SUPERUSER=1 composer install -q --no-dev --no-interaction --no-progress
	SOURCES=(
		/usr/share/fonts/truetype/noto/NotoSans-Regular.ttf
		/usr/share/fonts/truetype/noto/NotoSansArabic-Regular.ttf
		/usr/share/fonts/truetype/droid/DroidSansFallbackFull.ttf
	)
	python3 /build/merge-fonts.py /build/$FAMILY.ttf "$FAMILY" "${SOURCES[@]}"
	mkdir -p /build/out
	php vendor/tecnickcom/tc-lib-pdf-font/util/convert.php --outpath=/build/out --type=TrueTypeUnicode \
		--flags=32 --encoding_id=10 --fonts=/build/$FAMILY.ttf >/dev/null
	{
		echo "# The report font of the notice PDF: built by scripts/build-pdf-fonts.sh, do not edit."
		echo "family $FAMILY"
		echo "converter tecnickcom/tc-lib-pdf-font $(COMPOSER_ALLOW_SUPERUSER=1 composer show --locked tecnickcom/tc-lib-pdf-font | sed -n "s/^versions : \* //p")"
		echo "packages $(dpkg-query -W -f "\${Package}=\${Version} " fonts-noto-core fonts-droid-fallback python3-fonttools)"
		for f in "${SOURCES[@]}"; do echo "source $(sha256sum "$f")"; done
		echo "merged $(sha256sum /build/$FAMILY.ttf | cut -d" " -f1)"
	} > /build/out/SOURCES
	# the licence paragraph of debian/copyright: "License: OFL-1.1" followed by the indented text
	awk '"'"'/^License: OFL-1.1$/ { getline nxt; if (nxt ~ /^ PREAMBLE/) { on = 1; print substr(nxt, 2) }; next }
		on && /^ / { line = substr($0, 2); print (line == ".") ? "" : line; next }
		on { exit }'"'"' /usr/share/doc/fonts-noto-core/copyright > /build/out/LICENSE-OFL-1.1
	grep -q "SIL OPEN FONT LICENSE\|PREAMBLE" /build/out/LICENSE-OFL-1.1
	cp /usr/share/common-licenses/Apache-2.0 /build/out/LICENSE-Apache-2.0
	ls -la /build/out
'
docker cp "$NAME:/build/out/." "$TMP/"
mkdir -p "$REPO_ROOT/app/fonts"
for f in "$TMP"/*; do
	cp -- "$f" "$REPO_ROOT/app/fonts/"
done
echo "==> app/fonts: $(du -sh "$REPO_ROOT/app/fonts" | cut -f1)"
