app_name=learning
build_dir=build
sign_dir=$(build_dir)/sign

all: build

.PHONY: build
build:
	npm install
	npm run build

.PHONY: clean
clean:
	rm -rf $(build_dir)
	rm -rf node_modules

.PHONY: release
# Same file set as RELEASE_SET (+ RELEASE_SET_PDF) in scripts/lifecycle-probe.sh. js/ and css/ come from the build;
# every other directory ships only git-tracked files, so gitignored local data (for example the
# copyright-sensitive starter-pool dump) can never reach the tarball. The version is read from
# appinfo/info.xml. This is a convenience build: the store release still follows the release
# checklist (signing in a throwaway Nextcloud) and must pass scripts/verify-release.sh.
version=$(shell sed -n 's:.*<version>\([0-9][^<]*\)</version>.*:\1:p' appinfo/info.xml | head -n 1)
#
# vendor-scoped/ (the PDF library of the notice report, prefixed) is not in git: it is built from
# vendor-bin/pdf/composer.lock by ../scripts/build-vendor.sh, and the release refuses a copy that
# was built from another lock. fonts/ (the report font) is tracked.
release_tracked=appinfo img l10n lib templates data fonts CHANGELOG.md LICENSE README.md
release: build
	@test -n "$(version)" || { echo "no <version> in appinfo/info.xml" >&2; exit 1; }
	../scripts/build-vendor.sh --check
	mkdir -p $(build_dir)
	rm -rf $(build_dir)/$(app_name)
	mkdir -p $(build_dir)/$(app_name)
	cp -r js css vendor-scoped $(build_dir)/$(app_name)/
	git ls-files -z -- $(release_tracked) | xargs -0 cp --parents -t $(build_dir)/$(app_name)/
	@for d in appinfo img l10n lib templates data fonts vendor-scoped; do \
		test -d $(build_dir)/$(app_name)/$$d || { echo "release: $$d/ missing from the package" >&2; exit 1; }; \
	done
	@test -f $(build_dir)/$(app_name)/vendor-scoped/autoload.php || { echo "release: vendor-scoped/autoload.php missing" >&2; exit 1; }
	@test -f $(build_dir)/$(app_name)/fonts/learningreportsans.json || { echo "release: the report font is missing" >&2; exit 1; }
	cd $(build_dir) && tar -czf $(app_name)-$(version).tar.gz $(app_name)
	@echo "Release tarball: $(build_dir)/$(app_name)-$(version).tar.gz"
