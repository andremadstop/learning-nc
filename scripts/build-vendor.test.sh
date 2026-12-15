#!/usr/bin/env bash
# Self-test for the content check of scripts/build-vendor.sh (vendor-scoped/, the PDF library).
#
# The signature of a release hashes every shipped file, so a vendor-scoped/ that differs from the
# one that was signed breaks occ integrity:check. --check and verify-release.sh therefore compare
# the content against MANIFEST.sha256 (named in BUILD-INFO), not only the lock fingerprint.
# This test builds a small fake tree and proves the check:
#   - passes for the tree as written
#   - fails for an edited, an added, a removed file, an edited MANIFEST.sha256 and a BUILD-INFO
#     without the manifest line
#   - writes the same manifest for the same content (no time or order dependence)
# and that the build writes no date into the tree (a rebuild on another day must give the same
# bytes, or the signature no longer fits).
#
# Usage: bash scripts/build-vendor.test.sh      (no Docker, no PHP; < 1 s)
set -u

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SCRIPT="$ROOT/scripts/build-vendor.sh"
T="$(mktemp -d "${TMPDIR:-/tmp}/build-vendor-test.XXXXXX")"
trap 'rm -r -- "$T"' EXIT
PASS=0; FAIL=0

# shellcheck source=build-vendor.sh
source "$SCRIPT"
set +e

ok() { echo "  PASS: $1"; PASS=$((PASS + 1)); }
ko() { echo "  FAIL: $1"; FAIL=$((FAIL + 1)); }

# expect <name> <0|1> : runs verify-tree on $T/tree as the release check does
expect() {
	local name="$1" want="$2" rc=0
	bash "$SCRIPT" --verify-tree "$T/tree" >"$T/out" 2>&1 || rc=$?
	if [ "$want" = 0 ] && [ "$rc" = 0 ]; then ok "$name"
	elif [ "$want" = 1 ] && [ "$rc" != 0 ]; then ok "$name (exit=$rc)"
	else ko "$name (exit=$rc, want $want)"; sed 's/^/      /' "$T/out"; fi
}

fresh() {
	[ ! -e "$T/tree" ] || rm -r -- "$T/tree"
	mkdir -p "$T/tree/tecnickcom/tc-lib-pdf/src" "$T/tree/tecnickcom/tc-lib-pdf-font/src"
	printf '<?php\nnamespace OCA\\Learning\\Vendor\\Com\\Tecnick\\Pdf;\nclass Tcpdf {}\n' > "$T/tree/tecnickcom/tc-lib-pdf/src/Tcpdf.php"
	printf '<?php\n// font\n' > "$T/tree/tecnickcom/tc-lib-pdf-font/src/Font.php"
	printf '<?php\n// autoload\n' > "$T/tree/autoload.php"
	printf 'modified copy\n' > "$T/tree/NOTICE"
	printf 'fingerprint abc\ntecnickcom/tc-lib-pdf 8.93.0\n' > "$T/tree/BUILD-INFO"
	write_manifest "$T/tree"
}

echo "build-vendor content check"
fresh; expect "a tree as written passes" 0

fresh; echo "// changed" >> "$T/tree/tecnickcom/tc-lib-pdf/src/Tcpdf.php"
expect "an edited library file fails" 1

fresh; printf 'x\n' > "$T/tree/tecnickcom/tc-lib-pdf/src/Extra.php"
expect "an added file fails" 1

fresh; rm -- "$T/tree/NOTICE"
expect "a removed file fails" 1

fresh; printf 'x  ./other\n' >> "$T/tree/MANIFEST.sha256"
expect "an edited MANIFEST.sha256 fails" 1

fresh; sed -i '/^manifest /d' "$T/tree/BUILD-INFO"
expect "BUILD-INFO without the manifest line fails" 1

fresh; rm -- "$T/tree/MANIFEST.sha256"
expect "a tree without MANIFEST.sha256 fails" 1

# the same content gives the same manifest, whatever the file times and creation order
fresh; cp "$T/tree/MANIFEST.sha256" "$T/first"
touch -d '2001-01-01' "$T/tree/autoload.php"
if [ "$(manifest "$T/tree")" = "$(cat "$T/first")" ]; then ok "the manifest depends on the content only"; else ko "the manifest depends on more than the content"; fi

# no date in what the build writes (NOTICE, BUILD-INFO): a rebuild must give the same bytes
if grep -nE '\$\(date|`date' "$SCRIPT" >"$T/out"; then ko "build-vendor.sh writes a date"; sed 's/^/      /' "$T/out"; else ok "build-vendor.sh writes no date"; fi

echo "build-vendor.test.sh: $PASS passed, $FAIL failed"
[ "$FAIL" = 0 ]
