#!/usr/bin/env bash
# Self-test for the clean-tree rule of bin/build.sh (see the header of that script).
#
# Each case gets its own clone of a template commit of this checkout's tracked files, as they are on
# disk now, so the build script under test is this working tree's. The cases:
#   - a clean tree builds; an ignored file neither blocks the build nor ships;
#   - an untracked file, a modified tracked file, a staged change, a deleted tracked file (not
#     staged, and staged), and an untracked file whose name holds a newline each refuse the build,
#     leave no zip, and name the file;
#   - with --allow-dirty, a modified tracked file is staged as it is on disk with a warning; an
#     untracked file is not staged and is listed as not included; a deleted tracked file still refuses;
#   - --allow-dirty is refused when CI is set;
#   - no workflow under .github uses --allow-dirty.
# The checkout is only read. Everything the test writes lives in one mktemp directory, which is
# removed on exit. The test checks at the end that the checkout's git status is unchanged.
#
# Usage: bin/test-build-clean.sh
# Needs git, rsync, zip, unzip, composer and php (the tools bin/build.sh needs).

set -euo pipefail

# The CI case sets CI on purpose; every other case runs without it.
unset CI GITHUB_ACTIONS

script_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
root=$(cd -- "$script_dir/.." && pwd)

die() {
	echo "test-build-clean: error: $*" >&2
	exit 1
}

for tool in git rsync zip unzip composer php; do
	command -v "$tool" >/dev/null 2>&1 || die "$tool is required"
done

work=$(mktemp -d "${TMPDIR:-/tmp}/steadhand-test-build-clean.XXXXXX")
trap 'if [[ "$work" == */steadhand-test-build-clean.* ]]; then rm -rf -- "$work"; fi' EXIT

git -C "$root" status --porcelain=v1 -z --untracked-files=all >"$work/status.before"

# --- Template: one commit of the checkout's tracked files, as they are on disk ------------------
template="$work/template"
git init -q "$template"
while IFS= read -r -d '' f; do
	[[ -e "$root/$f" ]] || die "tracked file missing from the checkout: $f (restore it or commit the deletion first)"
	mkdir -p -- "$template/$(dirname -- "$f")"
	cp -p -- "$root/$f" "$template/$f"
done < <(git -C "$root" ls-files -z --cached)
git -C "$template" add -A
git -C "$template" -c user.name=steadhand-test -c user.email=test@localhost -c commit.gpgsign=false commit -q -m "template: the checkout's tracked files"

# --- Helpers ------------------------------------------------------------------------------------
passed=0
failed=0
report() {
	# report <case> <0 for pass, 1 for fail> <detail>
	if [[ "$2" == 0 ]]; then
		passed=$((passed + 1))
		printf 'PASS  %-46s %s\n' "$1" "$3"
	else
		failed=$((failed + 1))
		printf 'FAIL  %-46s %s\n' "$1" "$3"
	fi
}

new_clone() {
	# new_clone <name>: a fresh clone of the template for one case; prints its path.
	local dir="$work/cases/$1"
	mkdir -p -- "$work/cases"
	git clone -q -- "$template" "$dir"
	printf '%s\n' "$dir"
}

zip_of() {
	# zip_of <repo>: prints the WordPress.org zip in its build/ directory, if there is one.
	local z
	shopt -s nullglob
	for z in "$1"/build/steadhand-[0-9]*.zip; do
		printf '%s\n' "$z"
	done
	shopt -u nullglob
}

has_entry() {
	# has_entry <zip> <entry>: true when the zip lists exactly that entry.
	local listing
	listing=$(unzip -Z1 -- "$1")
	grep -qxF -- "$2" <<<"$listing"
}

build_wp() {
	# build_wp <repo> [args]: runs the clone's bin/build.sh wporg; sets rc and out.
	local repo=$1
	shift
	rc=0
	out=$(cd -- "$repo" && bash bin/build.sh wporg "$@" 2>&1) || rc=$?
}

expect_refused() {
	# expect_refused <case> <repo> <needle> [build args]: the build must fail, leave no zip, and
	# name <needle> in its message.
	local name=$1 repo=$2 needle=$3 zip
	shift 3
	build_wp "$repo" "$@"
	zip=$(zip_of "$repo")
	if ((rc == 0)); then
		report "$name" 1 "the build succeeded; it should have been refused"
	elif [[ -n "$zip" ]]; then
		report "$name" 1 "refused, but a zip was left: $zip"
	elif ! grep -qF -- "$needle" <<<"$out"; then
		report "$name" 1 "refused, but the message does not name $needle"
	else
		report "$name" 0 "refused, no zip, names $needle"
	fi
}

# --- Cases: a clean tree and ignored files ------------------------------------------------------
repo=$(new_clone clean)
build_wp "$repo"
zip=$(zip_of "$repo")
if ((rc == 0)) && [[ -n "$zip" ]] && has_entry "$zip" steadhand/steadhand.php; then
	report "clean tree builds" 0 "built $(basename -- "$zip")"
else
	report "clean tree builds" 1 "exit $rc: $(head -n 3 <<<"$out" | tr '\n' ' ')"
fi

repo=$(new_clone ignored-file)
mkdir -p -- "$repo/vendor"
printf '<?php // steadhand-test-ignored\n' >"$repo/vendor/stray.php"
build_wp "$repo"
zip=$(zip_of "$repo")
if ((rc == 0)) && [[ -n "$zip" ]] && ! has_entry "$zip" steadhand/vendor/stray.php; then
	report "ignored file neither blocks nor ships" 0 "built, vendor/stray.php not in the zip"
else
	report "ignored file neither blocks nor ships" 1 "exit $rc, zip: ${zip:-none}"
fi

# --- Cases: refusals without the flag -----------------------------------------------------------
repo=$(new_clone untracked)
printf 'notes\n' >"$repo/steadhand-test-notes.txt"
expect_refused "untracked file refuses" "$repo" "steadhand-test-notes.txt"

repo=$(new_clone untracked-newline-name)
printf 'x\n' >"$repo/$(printf 'odd\nname.txt')"
expect_refused "untracked name with a newline refuses" "$repo" "odd?name.txt"

repo=$(new_clone modified)
printf '\n// steadhand-test-modified\n' >>"$repo/includes/Plugin.php"
expect_refused "modified tracked file refuses" "$repo" "includes/Plugin.php"

repo=$(new_clone staged)
printf '\n// steadhand-test-staged\n' >>"$repo/includes/Plugin.php"
git -C "$repo" add -- includes/Plugin.php
expect_refused "staged uncommitted change refuses" "$repo" "includes/Plugin.php"

repo=$(new_clone deleted)
rm -- "$repo/CHANGELOG.md"
expect_refused "deleted tracked file refuses" "$repo" "CHANGELOG.md"

repo=$(new_clone staged-deletion)
git -C "$repo" rm -q -- CHANGELOG.md
expect_refused "staged deletion of a tracked file refuses" "$repo" "CHANGELOG.md"

# --- Cases: --allow-dirty -----------------------------------------------------------------------
repo=$(new_clone allow-modified)
marker='// steadhand-test-allow-dirty-modified'
printf '\n%s\n' "$marker" >>"$repo/includes/Plugin.php"
build_wp "$repo" --allow-dirty
zip=$(zip_of "$repo")
content=""
if [[ -n "$zip" ]]; then
	content=$(unzip -p -- "$zip" steadhand/includes/Plugin.php)
fi
if ((rc == 0)) && [[ -n "$zip" ]] && grep -qF -- "$marker" <<<"$content" && grep -qF 'does NOT match any commit' <<<"$out"; then
	report "allow-dirty: modified file staged, warned" 0 "zip holds the on-disk edit; warning printed"
else
	report "allow-dirty: modified file staged, warned" 1 "exit $rc, zip: ${zip:-none}"
fi

repo=$(new_clone allow-untracked)
printf 'notes\n' >"$repo/steadhand-test-notes.txt"
build_wp "$repo" --allow-dirty
zip=$(zip_of "$repo")
if ((rc == 0)) && [[ -n "$zip" ]] && ! has_entry "$zip" steadhand-test-notes.txt && ! has_entry "$zip" steadhand/steadhand-test-notes.txt && grep -qF 'not included in the zip' <<<"$out" && grep -qF 'steadhand-test-notes.txt' <<<"$out"; then
	report "allow-dirty: untracked file not staged" 0 "zip lacks it; warning lists it as not included"
else
	report "allow-dirty: untracked file not staged" 1 "exit $rc, zip: ${zip:-none}"
fi

repo=$(new_clone allow-deleted)
rm -- "$repo/CHANGELOG.md"
expect_refused "allow-dirty: deleted tracked file refuses" "$repo" "missing from the working tree" --allow-dirty

# --- Cases: the flag is refused under CI, and no workflow uses it ------------------------------
repo=$(new_clone ci-refused)
rc=0
out=$(cd -- "$repo" && CI=true bash bin/build.sh wporg --allow-dirty 2>&1) || rc=$?
zip=$(zip_of "$repo")
if ((rc != 0)) && [[ -z "$zip" ]] && grep -qF 'refused when CI or GITHUB_ACTIONS is set' <<<"$out"; then
	report "allow-dirty refused under CI" 0 "refused, no zip"
else
	report "allow-dirty refused under CI" 1 "exit $rc, zip: ${zip:-none}"
fi

if grep -rqF -- '--allow-dirty' "$root/.github"; then
	report "no workflow uses --allow-dirty" 1 "found under $root/.github"
else
	report "no workflow uses --allow-dirty" 0 "none under .github"
fi

# --- The checkout must be as it was -------------------------------------------------------------
git -C "$root" status --porcelain=v1 -z --untracked-files=all >"$work/status.after"
if cmp -s -- "$work/status.before" "$work/status.after"; then
	report "checkout left as found" 0 "git status unchanged"
else
	report "checkout left as found" 1 "git status changed during the test"
fi

echo
echo "Summary: $passed passed, $failed failed"
((failed == 0)) || exit 1
exit 0
