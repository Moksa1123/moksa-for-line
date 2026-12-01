#!/usr/bin/env bash
#
# Build the distributable zip.
#
# wordpress.org takes the plugin slug from the folder inside the zip, and that
# folder must match the text domain. This script writes that folder name
# explicitly rather than inheriting whatever the working copy happens to be
# called, so a checkout directory named anything at all still produces a
# correct package.

set -euo pipefail

SLUG="moksa-for-line"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DIST="${ROOT}/dist"
STAGE="${DIST}/${SLUG}"

# Only what belongs in an install. An allowlist, not a denylist: excluding
# known rubbish means anything new that appears in the working tree ships by
# accident -- which is exactly how a set of screenshots and a browser
# automation log once ended up inside the package.
INCLUDE_FILES=(
	"moksa-for-line.php"
	"uninstall.php"
	"readme.txt"
	"LICENSE"
)

INCLUDE_DIRS=(
	"src"
	"views"
	"assets"
	"languages"
	"lib"
)

version_from_header() {
	grep -m1 -E '^\s*\*\s*Version:' "${ROOT}/${SLUG}.php" | sed -E 's/.*Version:[[:space:]]*//' | tr -d '[:space:]'
}

version_from_readme() {
	grep -m1 -E '^Stable tag:' "${ROOT}/readme.txt" | sed -E 's/^Stable tag:[[:space:]]*//' | tr -d '[:space:]'
}

main() {
	local header_version readme_version
	header_version="$(version_from_header)"
	readme_version="$(version_from_readme)"

	# A stable tag that disagrees with the plugin header is the single most
	# common reason a wordpress.org release ships the wrong code.
	if [[ "${header_version}" != "${readme_version}" ]]; then
		echo "Version mismatch: ${SLUG}.php says ${header_version}, readme.txt Stable tag says ${readme_version}." >&2
		exit 1
	fi

	echo "Building ${SLUG} ${header_version}"

	rm -rf "${DIST}"
	mkdir -p "${STAGE}"

	local item
	for item in "${INCLUDE_FILES[@]}"; do
		if [[ ! -f "${ROOT}/${item}" ]]; then
			echo "Missing required file: ${item}" >&2
			exit 1
		fi

		cp "${ROOT}/${item}" "${STAGE}/"
	done

	for item in "${INCLUDE_DIRS[@]}"; do
		if [[ ! -d "${ROOT}/${item}" ]]; then
			echo "Missing required directory: ${item}" >&2
			exit 1
		fi

		mkdir -p "${STAGE}/${item}"
		# Copy the tree, then drop anything that is not a shipped asset type.
		tar -C "${ROOT}/${item}" -cf - . | tar -C "${STAGE}/${item}" -xf -
	done

	# Belt and braces: nothing hidden, and no development leftovers.
	find "${STAGE}" -name '.*' -not -name '.' -prune -exec rm -rf {} + 2>/dev/null || true
	find "${STAGE}" \( -name '*.log' -o -name '*.yml' -o -name '*.map' -o -name '*.zip' \) -delete 2>/dev/null || true

	# languages/ ships the template and the bundled translations only:
	# .pot, .po, .mo and the scripts' .json (bin/make-translations.py).
	# A language pack from translate.wordpress.org still wins on the site.
	find "${STAGE}/languages" -type f -not \( -name '*.pot' -o -name "${SLUG}-*.po" -o -name "${SLUG}-*.mo" -o -name "${SLUG}-*-*.json" \) -delete 2>/dev/null || true
	# WordPress reads the .mo, not the .po: a .po shipped alone, or one
	# committed after its .mo, ships translations nobody sees.
	for po in "${STAGE}"/languages/*.po; do
		[ -e "$po" ] || continue
		mo="${po%.po}.mo"
		if [ ! -f "$mo" ]; then
			echo "Missing ${mo##*/}: run python bin/make-translations.py" >&2
			exit 1
		fi
		po_time="$(git -C "${ROOT}" log -1 --format=%ct -- "languages/${po##*/}" 2>/dev/null || echo 0)"
		mo_time="$(git -C "${ROOT}" log -1 --format=%ct -- "languages/${mo##*/}" 2>/dev/null || echo 0)"
		if [ -n "$po_time" ] && [ -n "$mo_time" ] && [ "$po_time" -gt "$mo_time" ]; then
			echo "${mo##*/} is older than ${po##*/} in git: run python bin/make-translations.py and commit" >&2
			exit 1
		fi
	done

	# Empty folders are not in git, so a stray one in the working tree would
	# change the zip.
	find "${STAGE}" -mindepth 1 -type d -empty -delete 2>/dev/null || true

	# Syntax check what is actually going out, not what is in the working copy.
	if ! command -v php >/dev/null 2>&1; then
		echo "php is not on PATH, so the package cannot be syntax checked." >&2
		echo "Refusing to build unverified code. Add php to PATH and try again." >&2
		exit 1
	fi

	local file
	while IFS= read -r file; do
		if ! php -l "${file}" >/dev/null 2>&1; then
			echo "Syntax error in ${file}:" >&2
			php -l "${file}" >&2 || true
			exit 1
		fi
	done < <(find "${STAGE}" -name '*.php')

	# git stores LF (.gitattributes); a CRLF copy in the working tree would
	# change the zip. Checked in PHP: Git Bash's grep misses a lone CR.
	local crlf_stage="${STAGE}" crlf_files
	command -v cygpath >/dev/null 2>&1 && crlf_stage="$(cygpath -w "${STAGE}")"
	if ! crlf_files="$(php "${ROOT}/bin/crlf-check.php" "${crlf_stage}")"; then
		echo "CRLF line endings in shipped files (git has LF; check them out again):" >&2
		echo "${crlf_files}" >&2
		exit 1
	fi

	# And the JavaScript. A broken .js does not stop the plugin loading, it just
	# makes an editor quietly stop working in the browser, which is how a string
	# containing a literal newline shipped once and was only found by opening
	# the console. node is optional so the build still works without it, but a
	# release should not be cut blind.
	if command -v node >/dev/null 2>&1; then
		while IFS= read -r file; do
			if ! node --check "${file}" >/dev/null 2>&1; then
				echo "Syntax error in ${file}:" >&2
				node --check "${file}" >&2 || true
				exit 1
			fi
		done < <(find "${STAGE}" -name '*.js')
	else
		echo "node is not on PATH, so the JavaScript was not syntax checked." >&2
	fi

	# Same commit, same bytes: entries sorted, one timestamp, fixed
	# permissions (bin/zip-dir.php). The timestamp is the last commit that
	# touched a shipped file, so commits to docs or scripts do not change it.
	local shipped=( "${INCLUDE_FILES[@]}" "${INCLUDE_DIRS[@]}" )
	if [[ -z "${SOURCE_DATE_EPOCH:-}" ]]; then
		SOURCE_DATE_EPOCH="$(git -C "${ROOT}" log -1 --format=%ct -- "${shipped[@]}" 2>/dev/null || true)"
	fi
	if [[ -z "${SOURCE_DATE_EPOCH}" ]]; then
		echo "Cannot read a commit time for the shipped files; set SOURCE_DATE_EPOCH." >&2
		exit 1
	fi
	export SOURCE_DATE_EPOCH

	if [[ -n "$(git -C "${ROOT}" status --porcelain -- "${shipped[@]}" 2>/dev/null)" ]]; then
		echo "Note: shipped files have uncommitted changes; this zip matches the working copy, not a commit." >&2
	fi

	local stage_arg="${STAGE}" zip_arg="${DIST}/${SLUG}.zip"
	if command -v cygpath >/dev/null 2>&1; then
		stage_arg="$(cygpath -w "${STAGE}")"
		zip_arg="$(cygpath -w "${DIST}/${SLUG}.zip")"
	fi
	# A PHP without a php.ini (Laragon's bare binaries) has the zip extension
	# on disk but not loaded.
	local php_zip=()
	if ! php -r 'exit( class_exists( "ZipArchive" ) ? 0 : 1 );' >/dev/null 2>&1; then
		local ext_dir
		ext_dir="$(dirname "$(command -v php)")/ext"
		command -v cygpath >/dev/null 2>&1 && ext_dir="$(cygpath -w "${ext_dir}")"
		php_zip=( -d "extension_dir=${ext_dir}" -d extension=zip )
	fi
	php "${php_zip[@]}" "${ROOT}/bin/zip-dir.php" "${stage_arg}" "${zip_arg}" "${SLUG}"

	echo "Wrote dist/${SLUG}.zip"
	echo "Files: $(find "${STAGE}" -type f | wc -l)"
	echo "Commit time: ${SOURCE_DATE_EPOCH}"
}

main "$@"
