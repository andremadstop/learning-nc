#!/usr/bin/env bash
# build-vendor.sh — build app/vendor-scoped: the PDF library of the notice report (tc-lib-pdf),
# installed from app/vendor-bin/pdf/composer.lock and prefixed to OCA\Learning\Vendor\ with
# php-scoper, so it cannot collide with another app's copy of the same library.
#
# Usage: scripts/build-vendor.sh                  build in a throwaway container into app/vendor-scoped
#        scripts/build-vendor.sh --check          exit 1 unless app/vendor-scoped matches the lock and
#                                                 its content manifest (MANIFEST.sha256)
#        scripts/build-vendor.sh --verify-tree <dir>
#                                                 exit 1 unless <dir> (an unpacked vendor-scoped/)
#                                                 matches its content manifest (verify-release.sh)
#        scripts/build-vendor.sh --inside <pdfdir> <outdir>
#                                                 the build itself, where PHP and composer exist
#                                                 (used by the host mode and by gate-container.sh)
#
# There is no PHP on the workstation: the host mode starts the pinned Nextcloud image, the same as
# the gates. The result is gitignored and goes into the release by `make release` (Makefile),
# which refuses a vendor-scoped that was built from another lock (BUILD-INFO, see --check).
# `composer audit` runs on every build: a known advisory in the locked versions fails it.
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
IMAGE="${GATE_IMAGE:-nextcloud:33@sha256:df735d59202b74546ca4f935ec860d8397995a6e4e353926c4876547f6c6c4a5}"
COMPOSER_VERSION="${GATE_COMPOSER_VERSION:-2.10.3}"
COMPOSER_SHA256="${GATE_COMPOSER_SHA256:-7a2d379d5b8ffdaa028580ef26494c36d2feef4b178d3dd1473a4dbc5e17c8d6}"
SCOPER_VERSION="${SCOPER_VERSION:-0.18.20}"
SCOPER_SHA256="${SCOPER_SHA256:-5e35e4a89ea53b2c70a19bfa8a856e4f9080aa12eb13a5bce650bb69d08eb122}"

# The fingerprint of what vendor-scoped is built from: the lock, the scoper configuration, the
# autoload generator and the php-scoper version.
fingerprint() {
	local dir="$1"
	{
		sha256sum < "$dir/composer.lock"
		sha256sum < "$dir/scoper.inc.php"
		sha256sum < "$dir/gen-autoload.php"
		echo "php-scoper $SCOPER_VERSION"
	} | sha256sum | cut -d' ' -f1
}

# The content manifest of a built vendor-scoped/: the sha256 of every file except BUILD-INFO and
# MANIFEST.sha256 themselves, with paths relative to the directory, in a fixed order. Signing
# hashes every shipped file, so --check and verify-release.sh compare the content, not only the
# fingerprint: an edited, stale, partly copied or extended copy with the right BUILD-INFO fails.
manifest() {
	( cd "$1" && find . -type f ! -path ./BUILD-INFO ! -path ./MANIFEST.sha256 -print0 \
		| LC_ALL=C sort -z | xargs -0 -r sha256sum )
}

# Writes <dir>/MANIFEST.sha256 and names its hash in <dir>/BUILD-INFO (the last step of a build).
write_manifest() {
	manifest "$1" > "$1/MANIFEST.sha256"
	printf 'manifest %s\n' "$(sha256sum < "$1/MANIFEST.sha256" | cut -d' ' -f1)" >> "$1/BUILD-INFO"
}

inside() {
	local src="$1" out="$2" work
	[ -f "$src/composer.json" ] && [ -f "$src/composer.lock" ] || { echo "build-vendor: $src has no composer.json/composer.lock" >&2; exit 2; }
	[ ! -e "$out" ] || [ -z "$(ls -A "$out")" ] || { echo "build-vendor: $out is not empty" >&2; exit 2; }
	mkdir -p "$out"
	work="$(mktemp -d)"
	cp "$src/composer.json" "$src/composer.lock" "$src/scoper.inc.php" "$src/gen-autoload.php" "$work/"
	if ! command -v php-scoper >/dev/null 2>&1; then
		curl -fsSL -o /usr/local/bin/php-scoper "https://github.com/humbug/php-scoper/releases/download/$SCOPER_VERSION/php-scoper.phar"
		echo "$SCOPER_SHA256  /usr/local/bin/php-scoper" | sha256sum -c --quiet
		chmod +x /usr/local/bin/php-scoper
	fi
	(
		cd "$work"
		export COMPOSER_ALLOW_SUPERUSER=1
		composer install -q --no-dev --no-interaction --no-progress --classmap-authoritative
		echo "==> composer audit"
		composer audit --locked --no-dev --no-interaction
		php-scoper add-prefix --config=scoper.inc.php --output-dir="$out/tecnickcom" --no-interaction -q
		php gen-autoload.php vendor/tecnickcom "$out"
	)
	php -r 'require $argv[1]; exit(class_exists("OCA\\Learning\\Vendor\\Com\\Tecnick\\Pdf\\Tcpdf") ? 0 : 1);' "$out/autoload.php" \
		|| { echo "build-vendor: the prefixed Tcpdf class does not load" >&2; exit 1; }
	if grep -rqE '^namespace Com\\Tecnick' "$out/tecnickcom"; then
		echo "build-vendor: an unprefixed namespace is left in the output" >&2
		exit 1
	fi
	printf 'fingerprint %s\n' "$(fingerprint "$src")" > "$out/BUILD-INFO"
	# name and version only: the description column depends on the terminal width
	( cd "$work" && COMPOSER_ALLOW_SUPERUSER=1 composer show --locked --no-dev --format=text ) \
		| awk 'NF >= 2 { print $1, $2 }' | LC_ALL=C sort > "$work/packages"
	cat "$work/packages" >> "$out/BUILD-INFO"
	# LGPL-3.0 section 4: the prefixed copy is a modified version; say so, and what changed.
	{
		echo "This directory holds a modified copy of the tecnickcom tc-lib-pdf libraries"
		echo "(LGPL-3.0-or-later; the licence text, LGPL with the GPL it extends, is the LICENSE"
		echo "file in each package directory)."
		echo
		echo "Modification: every PHP namespace is prefixed with OCA\\Learning\\Vendor\\ by"
		echo "php-scoper $SCOPER_VERSION, so the copy cannot collide with another Nextcloud app's"
		echo "copy. Tests, examples, tools and documentation of the packages are left out, and"
		echo "autoload.php is generated. Nothing else is changed."
		echo
		# no build date: the same lock must give the same bytes, or a rebuild after signing breaks
		# the signature (the versions below say what it was built from)
		echo "Upstream versions:"
		sed -n 's/^\(tecnickcom\/[^ ]*\) \([^ ]*\)$/  \1 \2/p' "$work/packages"
		echo
		echo "Rebuild from the unmodified sources: scripts/build-vendor.sh in the app's"
		echo "source repository (app/vendor-bin/pdf/composer.lock names the exact versions)."
	} > "$out/NOTICE"
	write_manifest "$out"
	rm -r -- "$work"
	echo "==> vendor-scoped: $(du -sh "$out" | cut -f1)"
}

check() {
	local src="$REPO_ROOT/app/vendor-bin/pdf" out="$REPO_ROOT/app/vendor-scoped"
	[ -f "$out/BUILD-INFO" ] && [ -f "$out/autoload.php" ] || { echo "build-vendor: app/vendor-scoped is missing; run scripts/build-vendor.sh" >&2; exit 1; }
	local want have
	want="$(fingerprint "$src")"
	have="$(sed -n 's/^fingerprint //p' "$out/BUILD-INFO")"
	[ "$want" = "$have" ] || { echo "build-vendor: app/vendor-scoped was built from another lock or configuration; run scripts/build-vendor.sh" >&2; exit 1; }
	verify_manifest "$out" || { echo "build-vendor: app/vendor-scoped was changed after the build; run scripts/build-vendor.sh" >&2; exit 1; }
	echo "build-vendor: app/vendor-scoped matches app/vendor-bin/pdf"
}

# The content of a vendor-scoped/ (the build tree or one unpacked from a tarball) is exactly what
# its build wrote: MANIFEST.sha256 is the one BUILD-INFO names, and every file, no more and no
# less, has the hash it lists. Used by --check and by --verify-tree (verify-release.sh).
verify_manifest() {
	local dir="$1" listed actual
	[ -f "$dir/MANIFEST.sha256" ] || { echo "build-vendor: $dir has no MANIFEST.sha256" >&2; return 1; }
	listed="$(sed -n 's/^manifest //p' "$dir/BUILD-INFO")"
	actual="$(sha256sum < "$dir/MANIFEST.sha256" | cut -d' ' -f1)"
	[ -n "$listed" ] && [ "$listed" = "$actual" ] || { echo "build-vendor: $dir/MANIFEST.sha256 is not the one BUILD-INFO names" >&2; return 1; }
	local differences
	if ! differences="$(diff <(manifest "$dir") "$dir/MANIFEST.sha256")"; then
		echo "build-vendor: the files in $dir differ from MANIFEST.sha256:" >&2
		printf '%s\n' "$differences" | sed -n '1,10p' >&2
		return 1
	fi
}

host() {
	local name="learning-build-vendor-$$" tmp target="$REPO_ROOT/app/vendor-scoped" old=""
	tmp="$(mktemp -d "${TMPDIR:-/tmp}/learning-vendor.XXXXXX")"
	trap 'docker rm -f -v "'"$name"'" >/dev/null 2>&1 || true; rm -r -- "'"$tmp"'"' EXIT
	docker run -d --name "$name" --entrypoint sleep "$IMAGE" infinity >/dev/null
	docker exec "$name" mkdir -p /build/src
	docker cp "$REPO_ROOT/app/vendor-bin/pdf/." "$name:/build/src"
	docker cp "$REPO_ROOT/scripts/build-vendor.sh" "$name:/build/build-vendor.sh"
	docker exec -e COMPOSER_VERSION="$COMPOSER_VERSION" -e COMPOSER_SHA256="$COMPOSER_SHA256" "$name" sh -euc '
		curl -fsSL -o /usr/local/bin/composer "https://getcomposer.org/download/$COMPOSER_VERSION/composer.phar"
		echo "$COMPOSER_SHA256  /usr/local/bin/composer" | sha256sum -c --quiet
		chmod +x /usr/local/bin/composer
	'
	docker exec "$name" bash /build/build-vendor.sh --inside /build/src /build/out
	docker cp "$name:/build/out" "$tmp/out"
	if [ -e "$target" ]; then
		old="$(mktemp -d "${TMPDIR:-/tmp}/learning-vendor-old.XXXXXX")"
		mv -- "$target" "$old/vendor-scoped"
	fi
	mv -- "$tmp/out" "$target"
	[ -z "$old" ] || rm -r -- "$old"
	echo "==> app/vendor-scoped built ($(du -sh "$target" | cut -f1))"
}

# sourced by scripts/build-vendor.test.sh for its functions: no action then
[ "${BASH_SOURCE[0]}" = "$0" ] || return 0

case "${1:-}" in
	--inside) inside "${2:?pdfdir}" "${3:?outdir}" ;;
	--check)  check ;;
	--verify-tree) verify_manifest "${2:?vendor-scoped dir}" && echo "build-vendor: ${2} matches its MANIFEST.sha256" ;;
	"")       host ;;
	*)        echo "usage: $0 [--check | --verify-tree <vendor-scoped dir> | --inside <pdfdir> <outdir>]" >&2; exit 2 ;;
esac
