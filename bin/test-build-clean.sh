#!/usr/bin/env bash
# Self-test for bin/build.sh: what a clean build ships, and when it refuses (see its header).
#
# The test builds from a template: one commit of this checkout's tracked files, copied as they are on
# disk now, so the build script under test is this working tree's. The template is independent of
# the checkout's own HEAD, so the test runs on a checkout with uncommitted changes. It does not run
# on a checkout where a tracked file is missing from the disk (the template copy refuses that).
# Each case gets its own clone of the template and changes only that clone. The checkout itself is
# only read; the test checks at the end that its git status (ignored files included) is unchanged.
# Everything the test writes lives in one mktemp directory, removed on exit.
#
# Usage: bin/test-build-clean.sh
# Needs the tools bin/build.sh needs (git, rsync, zip, unzip, composer, php), plus sha256sum, cmp, stat.
# The dev build needs network for composer. If it cannot run, its case is SKIPPED, unless CI or
# GITHUB_ACTIONS was set when the test started, in which case it FAILS.
#
# The whole-zip check compares, for every file the zip holds, its bytes with its HEAD blob (except
# generated files), and its mode (directories 755; files 644, or 755 when HEAD tracks 100755). It
# also compares wporg's composer.json with HEAD's after removing the dev-updater script (as decoded
# JSON), and wporg's steadhand.php with HEAD's after removing exactly one Update URI line (the dev
# zip's steadhand.php equals HEAD's blob). The Update URI header cases check that a commit without
# the header, with it twice, or with another value, is refused by both variants. Generated files are NOT compared with HEAD: the contents of vendor/ (and includes/Dev/vendor/
# in dev) are written by composer in the stage. For wporg, the top level of vendor/ must be exactly
# autoload.php and composer. The version is read from the template's steadhand.php, so the test
# follows a version bump.

set -euo pipefail

# The environment decides whether a skipped dev build is a failure. Saved before the unset below.
ci_env=0
if [[ -n "${CI:-}" || -n "${GITHUB_ACTIONS:-}" ]]; then
	ci_env=1
fi
# Every case runs without CI or GITHUB_ACTIONS, except where it sets one itself.
unset CI GITHUB_ACTIONS

script_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
root=$(cd -- "$script_dir/.." && pwd -P)

# The Update URI header line that bin/build.sh expects in steadhand.php (SPEC §11).
update_uri_line=' * Update URI:        https://github.com/makr-holdings/steadhand'

die() {
	echo "test-build-clean: error: $*" >&2
	exit 1
}

for tool in git rsync zip unzip composer php sha256sum cmp stat; do
	command -v "$tool" >/dev/null 2>&1 || die "$tool is required"
done

work=$(mktemp -d "${TMPDIR:-/tmp}/steadhand-test-build-clean.XXXXXX")
trap 'if [[ "$work" == */steadhand-test-build-clean.* ]]; then rm -rf -- "$work"; fi' EXIT

git -C "$root" status --porcelain=v1 -z --ignored --untracked-files=all >"$work/status.before"

# --- Template -----------------------------------------------------------------------------------
template="$work/template"
git init -q "$template"
while IFS= read -r -d '' f; do
	[[ -e "$root/$f" || -L "$root/$f" ]] || die "tracked file missing from the checkout: $f (restore it or commit the deletion first)"
	mkdir -p -- "$template/$(dirname -- "$f")"
	cp -P -p -- "$root/$f" "$template/$f"
done < <(git -C "$root" ls-files -z --cached)
git -C "$template" -c core.autocrlf=false -c core.excludesFile=/dev/null add -f -A
git -C "$template" -c user.name=steadhand-test -c user.email=test@localhost -c commit.gpgsign=false commit -q -m "template: the checkout's tracked files"

# The version the template ships, read the way bin/build.sh reads it. The zip names follow it.
version=$(sed -n -E '/^[[:space:]*]*Version:[[:space:]]*/{s/^[[:space:]*]*Version:[[:space:]]*([^[:space:]]+).*/\1/p;q}' "$template/steadhand.php")
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || die "the template's steadhand.php has no X.Y.Z Version header"

# --- Helpers ------------------------------------------------------------------------------------
passed=0
failed=0
skipped=0
report() {
	# report <case> <pass|fail|skip> <detail>
	local tag
	case "$2" in
	pass) passed=$((passed + 1)); tag=PASS ;;
	fail) failed=$((failed + 1)); tag=FAIL ;;
	skip) skipped=$((skipped + 1)); tag=SKIP ;;
	esac
	printf '%-5s %-54s %s\n' "$tag" "$1" "$3"
}
check_result() {
	# check_result <case> <0 for pass, anything else for fail> <detail>
	if [[ "$2" == 0 ]]; then
		report "$1" pass "$3"
	else
		report "$1" fail "$3"
	fi
}

new_clone() {
	# new_clone <name>: a fresh clone of the template for one case; prints its path.
	local dir="$work/cases/$1"
	mkdir -p -- "$work/cases"
	git -c core.autocrlf=false -c core.excludesFile=/dev/null clone -q -- "$template" "$dir"
	git -C "$dir" config core.autocrlf false
	git -C "$dir" config core.excludesFile /dev/null
	printf '%s\n' "$dir"
}

commit_in() {
	# commit_in <repo> <message>
	git -C "$1" -c user.name=steadhand-test -c user.email=test@localhost -c commit.gpgsign=false commit -q -m "$2"
}

zips_in() {
	# zips_in <repo>: every zip in its build/ directory.
	local z
	shopt -s nullglob
	for z in "$1"/build/*.zip; do
		printf '%s\n' "$z"
	done
	shopt -u nullglob
}

stage_in() {
	# stage_in <repo>: true when either variant's stage directory is left in build/.
	[[ -e "$1/build/wporg/steadhand" || -e "$1/build/dev/steadhand" ]]
}

build_as() {
	# build_as <repo> <variant> [args]: runs the clone's bin/build.sh <variant>; sets rc and out.
	local repo=$1 variant=$2
	shift 2
	rc=0
	out=$(cd -- "$repo" && umask 077 && bash bin/build.sh "$variant" "$@" 2>&1) || rc=$?
}

build_wp() {
	# build_wp <repo> [args]: runs the clone's bin/build.sh wporg; sets rc and out.
	local repo=$1
	shift
	build_as "$repo" wporg "$@"
}

expect_refused_as() {
	# expect_refused_as <case> <variant> <repo> <needle> [build args]: the build must fail, leave no zip
	# and no stage, and name <needle> in its message.
	local name=$1 variant=$2 repo=$3 needle=$4
	shift 4
	build_as "$repo" "$variant" "$@"
	if ((rc == 0)); then
		check_result "$name" 1 "the build succeeded; it should have been refused"
	elif [[ -n "$(zips_in "$repo")" ]]; then
		check_result "$name" 1 "refused, but a zip was left"
	elif stage_in "$repo"; then
		check_result "$name" 1 "refused, but a stage directory was left"
	elif ! grep -qF -- "$needle" <<<"$out"; then
		check_result "$name" 1 "refused, but the message does not name $needle"
	else
		check_result "$name" 0 "refused; no zip or stage; names $needle"
	fi
}

expect_refused() {
	# expect_refused <case> <repo> <needle> [build args]: as expect_refused_as, for wporg.
	local name=$1 repo=$2 needle=$3
	shift 3
	expect_refused_as "$name" wporg "$repo" "$needle" "$@"
}

set_update_uri() {
	# set_update_uri <repo> <none|twice|other>: changes the Update URI line of the clone's steadhand.php
	# (the caller commits). none removes it, twice repeats it, other gives it another value.
	php -r '
		$path = $argv[1];
		$mode = $argv[2];
		$exact = $argv[3];
		$other = " * Update URI:        https://wordpress.org/plugins/steadhand/";
		$lines = explode("\n", (string) file_get_contents($path));
		$out = array();
		$hits = 0;
		foreach ($lines as $line) {
			if ($line !== $exact) {
				$out[] = $line;
				continue;
			}
			$hits++;
			if ($mode === "none") {
				continue;
			}
			if ($mode === "twice") {
				$out[] = $line;
				$out[] = $line;
				continue;
			}
			$out[] = $other;
		}
		if ($hits !== 1) {
			fwrite(STDERR, "expected one Update URI line in the template, found $hits\n");
			exit(1);
		}
		file_put_contents($path, implode("\n", $out));
	' "$1/steadhand.php" "$2" "$update_uri_line" || die "could not change the Update URI line in $1"
}

zip_has_text() {
	# zip_has_text <zip> <path in steadhand/> <text>: true when the file's bytes contain the text.
	local content
	content=$(unzip -p -- "$1" "steadhand/$2")
	grep -qF -- "$3" <<<"$content"
}

problems=""
problem() {
	problems+="$1; "
}

check_zip_matches_head() {
	# check_zip_matches_head <case> <repo> <zip> <wporg|dev>: strict. Every file in the zip is either
	# generated (vendor/, includes/Dev/vendor/) or byte-identical to its blob in HEAD. Every HEAD blob
	# the build should ship is in the zip. Nothing else is in the zip. Modes: every directory 755;
	# every file 644, or 755 when HEAD tracks it as 100755. wporg's composer.json equals HEAD's with
	# only the dev-updater script removed (decoded JSON). Generated contents are not compared.
	local name=$1 repo=$2 zip=$3 variant=$4
	local extract="$work/extract/$(tr -c 'a-zA-Z0-9' '-' <<<"$name")"
	local -A want=() wmode=() seen=()
	local -a dist_pats=()
	local rec meta path mode type sha entry rel got exp line pat excluded count typ m p expect_mode names
	problems=""
	while IFS= read -r line; do
		line=${line%$'\r'}
		[[ -z "$line" || "$line" == \#* ]] && continue
		dist_pats+=("${line#/}")
	done < <(git -C "$repo" show HEAD:.distignore)
	while IFS= read -r -d '' rec; do
		meta=${rec%%$'\t'*}
		path=${rec#*$'\t'}
		read -r mode type sha <<<"$meta"
		[[ "$type" == blob ]] || continue
		excluded=0
		for pat in "${dist_pats[@]}"; do
			if [[ "$path" == "$pat" || "$path" == "$pat"/* ]]; then
				excluded=1
				break
			fi
		done
		((excluded == 0)) || continue
		if [[ "$variant" == wporg && "$path" == includes/Dev/* ]]; then
			continue
		fi
		want[$path]=$sha
		wmode[$path]=$mode
	done < <(git -C "$repo" ls-tree -r -z --full-tree HEAD)
	rm -rf -- "$extract"
	mkdir -p -- "$extract"
	# umask 000 so the modes unzip restores are the modes the zip holds.
	(umask 000 && unzip -q -- "$zip" -d "$extract")
	count=0
	while IFS= read -r entry; do
		[[ "$entry" == */ ]] && continue
		count=$((count + 1))
		if [[ "$entry" != steadhand/* ]]; then
			problem "outside steadhand/: $entry"
			continue
		fi
		rel=${entry#steadhand/}
		case "$rel" in
		vendor/* | includes/Dev/vendor/*) continue ;;
		esac
		if [[ -z "${want[$rel]:-}" ]]; then
			problem "not in HEAD: $rel"
			continue
		fi
		seen[$rel]=1
		if [[ "$variant" == wporg && "$rel" == composer.json ]]; then
			continue
		fi
		got=$(sha256sum <"$extract/$entry" | cut -d' ' -f1)
		exp_file="$work/expected-blob"
		git -C "$repo" cat-file blob "${want[$rel]}" >"$exp_file"
		if [[ "$variant" == wporg && "$rel" == steadhand.php ]]; then
			# WordPress.org: HEAD's steadhand.php minus exactly one Update URI line, byte for byte.
			if php -r '
				$lines = explode("\n", (string) file_get_contents($argv[1]));
				$line = $argv[2];
				$kept = array_values(array_filter($lines, static fn (string $l): bool => $l !== $line));
				if (count($lines) - count($kept) !== 1) {
					fwrite(STDERR, "not exactly one Update URI line\n");
					exit(1);
				}
				print implode("\n", $kept);
			' "$exp_file" "$update_uri_line" >"$work/expected-wporg"; then
				exp_file="$work/expected-wporg"
			else
				problem "HEAD's steadhand.php does not have exactly one Update URI line to remove"
				continue
			fi
		fi
		exp=$(sha256sum <"$exp_file" | cut -d' ' -f1)
		[[ "$got" == "$exp" ]] || problem "differs from its expected content (HEAD's blob; wporg's steadhand.php without the Update URI line): $rel"
	done < <(unzip -Z1 -- "$zip")
	for rel in "${!want[@]}"; do
		[[ -n "${seen[$rel]:-}" ]] && continue
		[[ "$(basename -- "$rel")" == composer.lock ]] && continue
		problem "in HEAD but not in the zip: $rel"
	done
	# Modes, from the extracted tree.
	while IFS= read -r line; do
		typ=${line%% *}
		rest=${line#* }
		m=${rest%% *}
		p=${rest#* }
		case "$typ" in
		d)
			[[ "$m" == 755 ]] || problem "directory mode $m, not 755: $p"
			;;
		f)
			expect_mode=644
			if [[ "${wmode[$p]:-}" == 100755 ]]; then
				expect_mode=755
			fi
			[[ "$m" == "$expect_mode" ]] || problem "file mode $m, not $expect_mode: $p"
			;;
		*)
			problem "not a plain file or directory (type $typ): $p"
			;;
		esac
	done < <(find "$extract/steadhand" -mindepth 1 -printf '%y %m %P\n')
	if [[ "$variant" == wporg ]]; then
		# composer.json: HEAD's, minus the dev-updater script, as decoded JSON.
		git -C "$repo" show HEAD:composer.json >"$work/head-composer.json"
		if ! php -r '
			$h = json_decode((string) file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
			unset($h["scripts"]["dev-updater:install"]);
			$z = json_decode((string) file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);
			exit($h === $z ? 0 : 1);
		' "$work/head-composer.json" "$extract/steadhand/composer.json"; then
			problem "composer.json differs from HEAD's other than the dev-updater script"
		fi
		names=$(find "$extract/steadhand/vendor" -mindepth 1 -maxdepth 1 -printf '%f\n' | sort | tr '\n' ' ')
		[[ "$names" == "autoload.php composer " ]] || problem "vendor/ top level is '$names', not 'autoload.php composer'"
	fi
	if [[ -z "$problems" ]]; then
		check_result "$name" 0 "$count files: each is its HEAD blob or generated; modes as HEAD says"
	else
		check_result "$name" 1 "$problems"
	fi
}

# --- Clean builds ---------------------------------------------------------------------------------
repo=$(new_clone clean)
build_wp "$repo"
zip=$(zips_in "$repo" | head -n 1)
head_sha=$(git -C "$repo" rev-parse HEAD)
if ((rc == 0)) && [[ -n "$zip" ]] && grep -qxF "Commit: $head_sha" <<<"$out"; then
	check_result "clean tree builds, names its commit" 0 "$(basename -- "$zip"), Commit: ${head_sha:0:12}"
else
	check_result "clean tree builds, names its commit" 1 "exit $rc: $(head -n 3 <<<"$out" | tr '\n' ' ')"
fi
check_zip_matches_head "clean wporg zip matches HEAD blob by blob" "$repo" "$zip" wporg
wporg_header=
if [[ -n "$zip" ]]; then
	wporg_header=$(unzip -p -- "$zip" steadhand/steadhand.php) || wporg_header=
fi
if [[ -z "$wporg_header" ]]; then
	check_result "wporg zip has no Update URI" 1 "no wporg zip, or no steadhand.php in it"
elif grep -qiE -- 'update[[:space:]]*uri' <<<"$wporg_header"; then
	check_result "wporg zip has no Update URI" 1 "a line of steadhand.php matches 'update uri'"
else
	check_result "wporg zip has no Update URI" 0 "none in steadhand.php"
fi

repo=$(new_clone clean-dev)
rc=0
out=$(cd -- "$repo" && umask 077 && bash bin/build.sh dev 2>&1) || rc=$?
dev_zip=$(zips_in "$repo" | grep -- '-dev-' | head -n 1 || true)
if ((rc == 0)) && [[ -n "$dev_zip" ]]; then
	check_zip_matches_head "clean dev zip matches HEAD blob by blob" "$repo" "$dev_zip" dev
	dev_header=$(unzip -p -- "$dev_zip" steadhand/steadhand.php)
	dev_any=$(grep -ciE -- 'update[[:space:]]*uri' <<<"$dev_header" || true)
	dev_exact=$(grep -cxF -e "$update_uri_line" <<<"$dev_header" || true)
	if [[ "$dev_any" == 1 && "$dev_exact" == 1 ]]; then
		check_result "dev zip has exactly one Update URI, with the right value" 0 "one line, exactly the expected value"
	else
		check_result "dev zip has exactly one Update URI, with the right value" 1 "lines matching 'update uri': $dev_any; exact lines: $dev_exact"
	fi
elif ((ci_env == 1)); then
	check_result "clean dev build" 1 "exit $rc in CI: $(head -n 3 <<<"$out" | tr '\n' ' ')"
else
	report "clean dev build and whole-zip check" skip "the dev build could not run here (exit $rc, usually no network): $(head -n 1 <<<"$out")"
fi

repo=$(new_clone ignored-file)
printf '{}\n' >"$repo/includes/.wp-env.override.json"
if git -C "$repo" check-ignore -q includes/.wp-env.override.json; then
	build_wp "$repo"
	zip=$(zips_in "$repo" | head -n 1)
	if ((rc == 0)) && [[ -n "$zip" ]] && ! unzip -Z1 -- "$zip" | grep -qxF "steadhand/includes/.wp-env.override.json"; then
		check_result "ignored file neither blocks nor ships" 0 "includes/.wp-env.override.json is ignored and not in the zip"
	else
		check_result "ignored file neither blocks nor ships" 1 "exit $rc, zip: ${zip:-none}"
	fi
else
	check_result "ignored file neither blocks nor ships" 1 "the test file is not ignored by git; the case is void"
fi

# --- Refusals without the flag --------------------------------------------------------------------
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

repo=$(new_clone intent-to-add)
printf 'x\n' >"$repo/steadhand-test-ita.txt"
git -C "$repo" add -N steadhand-test-ita.txt
expect_refused "intent-to-add file refuses" "$repo" "steadhand-test-ita.txt"

repo=$(new_clone stale-after-refusal)
build_wp "$repo"
[[ "$rc" == 0 && -n "$(zips_in "$repo")" && -e "$repo/build/wporg/steadhand" ]] || die "the earlier clean build in $repo did not leave a zip and stage to test"
printf 'notes\n' >"$repo/steadhand-test-notes.txt"
expect_refused "refused build leaves no old zip or stage" "$repo" "steadhand-test-notes.txt"

# --- Symbolic links where build/ or build/<variant> should be -------------------------------------
# outside_listing <dir>: every entry under the directory, recursively, with its type and name.
outside_listing() {
	find "$1" -mindepth 1 -printf '%y %p\n' | sort
}

repo=$(new_clone build-is-symlink)
outside="$work/outside-build"
mkdir -p -- "$outside"
printf 'keep\n' >"$outside/keep.txt"
before_list=$(outside_listing "$outside")
ln -s "$outside" "$repo/build"
build_wp "$repo"
if ((rc != 0)) && [[ "$before_list" == "$(outside_listing "$outside")" ]] && grep -qF 'is a symbolic link' <<<"$out"; then
	check_result "build/ as a symbolic link refuses, target untouched" 0 "refused; nothing new or removed under the target"
else
	check_result "build/ as a symbolic link refuses, target untouched" 1 "exit $rc; the target's entries changed or the message is missing"
fi

repo=$(new_clone variant-is-symlink)
outside="$work/outside-variant"
mkdir -p -- "$outside" "$repo/build"
printf 'keep\n' >"$outside/keep.txt"
before_list=$(outside_listing "$outside")
ln -s "$outside" "$repo/build/wporg"
build_wp "$repo"
if ((rc != 0)) && [[ "$before_list" == "$(outside_listing "$outside")" ]] && grep -qF 'is a symbolic link' <<<"$out"; then
	check_result "build/wporg as a symbolic link refuses, target untouched" 0 "refused; nothing new or removed under the target"
else
	check_result "build/wporg as a symbolic link refuses, target untouched" 1 "exit $rc; the target's entries changed or the message is missing"
fi

repo=$(new_clone variant-link-after-build)
build_wp "$repo"
[[ "$rc" == 0 && -n "$(zips_in "$repo")" ]] || die "the clean build in $repo did not leave a zip to test"
outside="$work/outside-after"
mkdir -p -- "$outside"
printf 'keep\n' >"$outside/keep.txt"
before_list=$(outside_listing "$outside")
rm -rf -- "$repo/build/wporg"
ln -s "$outside" "$repo/build/wporg"
build_wp "$repo"
if ((rc != 0)) && [[ -z "$(zips_in "$repo")" ]] && [[ "$before_list" == "$(outside_listing "$outside")" ]] && grep -qF 'was left alone' <<<"$out"; then
	check_result "build/wporg link after a clean build: old zip removed" 0 "refused; old zip gone; target untouched"
else
	check_result "build/wporg link after a clean build: old zip removed" 1 "exit $rc; zips left: $(zips_in "$repo" | wc -l); target changed or message missing"
fi

# --- Files that differ from HEAD on disk but not in the index --------------------------------------
repo=$(new_clone assume-unchanged)
printf '\n// steadhand-test-assume-unchanged\n' >>"$repo/includes/Plugin.php"
git -C "$repo" update-index --assume-unchanged includes/Plugin.php
build_wp "$repo"
zip=$(zips_in "$repo" | head -n 1)
if ((rc == 0)) && [[ -n "$zip" ]] && ! zip_has_text "$zip" includes/Plugin.php steadhand-test-assume-unchanged; then
	check_result "assume-unchanged edit does not ship" 0 "built; the zip holds HEAD's content"
elif ((rc != 0)) && [[ -z "$(zips_in "$repo")" ]]; then
	check_result "assume-unchanged edit does not ship" 0 "refused; no zip"
else
	check_result "assume-unchanged edit does not ship" 1 "exit $rc; the edit may have shipped"
fi

repo=$(new_clone skip-worktree)
printf '\n// steadhand-test-skip-worktree\n' >>"$repo/includes/Plugin.php"
git -C "$repo" update-index --skip-worktree includes/Plugin.php
build_wp "$repo"
zip=$(zips_in "$repo" | head -n 1)
if ((rc == 0)) && [[ -n "$zip" ]] && ! zip_has_text "$zip" includes/Plugin.php steadhand-test-skip-worktree; then
	check_result "skip-worktree edit does not ship" 0 "built; the zip holds HEAD's content"
elif ((rc != 0)) && [[ -z "$(zips_in "$repo")" ]]; then
	check_result "skip-worktree edit does not ship" 0 "refused; no zip"
else
	check_result "skip-worktree edit does not ship" 1 "exit $rc; the edit may have shipped"
fi

repo=$(new_clone clean-filter)
printf 'includes/Plugin.php filter=steadhand-strip\n' >"$repo/.git/info/attributes"
git -C "$repo" config filter.steadhand-strip.clean "sed /steadhand-test-filter-marker/d"
git -C "$repo" config filter.steadhand-strip.smudge cat
printf '// steadhand-test-filter-marker\n' >>"$repo/includes/Plugin.php"
build_wp "$repo"
zip=$(zips_in "$repo" | head -n 1)
if ((rc == 0)) && [[ -n "$zip" ]] && ! zip_has_text "$zip" includes/Plugin.php steadhand-test-filter-marker; then
	check_result "clean filter cannot hide an edit from the zip" 0 "built; the zip holds HEAD's content"
elif ((rc != 0)) && [[ -z "$(zips_in "$repo")" ]]; then
	check_result "clean filter cannot hide an edit from the zip" 0 "refused; no zip"
else
	check_result "clean filter cannot hide an edit from the zip" 1 "exit $rc; the filtered edit may have shipped"
fi

repo=$(new_clone autocrlf)
git -C "$repo" config core.autocrlf true
sed -i 's/$/\r/' "$repo/includes/Plugin.php"
build_wp "$repo"
zip=$(zips_in "$repo" | head -n 1)
if ((rc == 0)) && [[ -n "$zip" ]]; then
	got=$(unzip -p -- "$zip" steadhand/includes/Plugin.php | sha256sum)
	exp=$(git -C "$repo" cat-file blob HEAD:includes/Plugin.php | sha256sum)
	if [[ "$got" == "$exp" ]]; then
		check_result "core.autocrlf=true does not change bytes" 0 "zip's Plugin.php is byte-identical to its blob"
	else
		check_result "core.autocrlf=true does not change bytes" 1 "zip's Plugin.php differs from its blob"
	fi
else
	check_result "core.autocrlf=true does not change bytes" 1 "exit $rc: $(head -n 2 <<<"$out" | tr '\n' ' ')"
fi

repo=$(new_clone filemode)
git -C "$repo" config core.fileMode false
chmod 777 -- "$repo/includes/Plugin.php"
rc=0
# umask 077 makes a missing explicit chmod visible: the default would give 644 anyway.
out=$(cd -- "$repo" && umask 077 && bash bin/build.sh wporg 2>&1) || rc=$?
zip=$(zips_in "$repo" | head -n 1)
if ((rc == 0)) && [[ -n "$zip" ]]; then
	unzip -q -o -- "$zip" -d "$work/filemode-extract"
	mode=$(stat -c %a -- "$work/filemode-extract/steadhand/includes/Plugin.php")
	if [[ "$mode" == 644 ]]; then
		check_result "core.fileMode=false + chmod 777 ships 644" 0 "mode in the zip: 644"
	else
		check_result "core.fileMode=false + chmod 777 ships 644" 1 "mode in the zip: $mode"
	fi
	check_zip_matches_head "umask 077 + core.fileMode=false: every mode as HEAD says" "$repo" "$zip" wporg
else
	check_result "core.fileMode=false + chmod 777 ships 644" 1 "exit $rc"
fi

# --- Environment cannot redirect git --------------------------------------------------------------
# The other repository is a complete plugin too, so a build that reads it would succeed.
other="$work/other"
git -c core.autocrlf=false -c core.excludesFile=/dev/null clone -q -- "$template" "$other"
printf 'other repository\n' >"$other/steadhand-test-other.txt"
git -C "$other" add -A
commit_in "$other" "other"
repo=$(new_clone git-env)
rc=0
out=$(cd -- "$repo" && GIT_DIR="$other/.git" GIT_WORK_TREE="$other" bash bin/build.sh wporg 2>&1) || rc=$?
zip=$(zips_in "$repo" | head -n 1)
if ((rc == 0)) && [[ -n "$zip" ]]; then
	check_zip_matches_head "GIT_DIR/GIT_WORK_TREE set: builds this repo only" "$repo" "$zip" wporg
elif ((rc != 0)) && [[ -z "$zip" ]] && ! stage_in "$repo"; then
	check_result "GIT_DIR/GIT_WORK_TREE set: builds this repo only" 0 "refused; no zip or stage"
else
	check_result "GIT_DIR/GIT_WORK_TREE set: builds this repo only" 1 "exit $rc; zip: ${zip:-none}"
fi

repo=$(new_clone git-namespace)
rc=0
out=$(cd -- "$repo" && GIT_NAMESPACE=steadhand-test-ns bash bin/build.sh wporg 2>&1) || rc=$?
zip=$(zips_in "$repo" | head -n 1)
if ((rc == 0)) && [[ -n "$zip" ]]; then
	check_zip_matches_head "GIT_NAMESPACE set: still builds this repo" "$repo" "$zip" wporg
else
	check_result "GIT_NAMESPACE set: still builds this repo" 1 "exit $rc: $(head -n 2 <<<"$out" | tr '\n' ' ')"
fi

repo=$(new_clone git-index-file)
rc=0
out=$(cd -- "$repo" && GIT_INDEX_FILE="$work/no-such-index" bash bin/build.sh wporg 2>&1) || rc=$?
zip=$(zips_in "$repo" | head -n 1)
if ((rc == 0)) && [[ -n "$zip" ]]; then
	check_zip_matches_head "GIT_INDEX_FILE set: still builds this repo" "$repo" "$zip" wporg
else
	check_result "GIT_INDEX_FILE set: still builds this repo" 1 "exit $rc: $(head -n 2 <<<"$out" | tr '\n' ' ')"
fi

# --- HEAD itself must be a set of plain files -----------------------------------------------------
repo=$(new_clone gitlink-in-head)
git -C "$repo" update-index --add --cacheinfo "160000,$(git -C "$repo" rev-parse HEAD),steadhand-test-sub"
commit_in "$repo" "gitlink"
expect_refused "gitlink in HEAD refuses" "$repo" "steadhand-test-sub"

repo=$(new_clone symlink-in-head)
ln -s README.md "$repo/steadhand-test-link.txt"
git -C "$repo" add -- steadhand-test-link.txt
commit_in "$repo" "symlink"
expect_refused "symlink in HEAD refuses" "$repo" "steadhand-test-link.txt"

# --- The Update URI header: exactly one expected line, in both variants ---------------------------
repo=$(new_clone update-uri-missing)
set_update_uri "$repo" none
git -C "$repo" add -- steadhand.php
commit_in "$repo" "steadhand.php without its Update URI header"
expect_refused "no Update URI header: wporg refuses" "$repo" "exactly one Update URI"
expect_refused_as "no Update URI header: dev refuses" dev "$repo" "exactly one Update URI"

repo=$(new_clone update-uri-twice)
set_update_uri "$repo" twice
git -C "$repo" add -- steadhand.php
commit_in "$repo" "steadhand.php with its Update URI header twice"
expect_refused "Update URI header twice: wporg refuses" "$repo" "exactly one Update URI"
expect_refused_as "Update URI header twice: dev refuses" dev "$repo" "exactly one Update URI"

repo=$(new_clone update-uri-other-value)
set_update_uri "$repo" other
git -C "$repo" add -- steadhand.php
commit_in "$repo" "steadhand.php with another Update URI value"
expect_refused "Update URI with another value: wporg refuses" "$repo" "Update URI header in steadhand.php must be exactly"
expect_refused_as "Update URI with another value: dev refuses" dev "$repo" "Update URI header in steadhand.php must be exactly"

# --- --allow-dirty -----------------------------------------------------------------------------------
repo=$(new_clone allow-modified)
build_wp "$repo"
prior=$(zips_in "$repo" | head -n 1)
marker='// steadhand-test-allow-dirty-modified'
printf '\n%s\n' "$marker" >>"$repo/includes/Plugin.php"
build_wp "$repo" --allow-dirty
dirty_zip="$repo/build/steadhand-$version-dirty.zip"
if ((rc == 0)) && [[ -f "$dirty_zip" ]] && zip_has_text "$dirty_zip" includes/Plugin.php "$marker" && grep -qF 'does NOT match any commit' <<<"$out" && [[ ! -e "$prior" ]]; then
	check_result "allow-dirty: edited file staged, -dirty name, warned" 0 "zip holds the on-disk edit; the clean name is gone"
else
	check_result "allow-dirty: edited file staged, -dirty name, warned" 1 "exit $rc; out: $(head -n 2 <<<"$out" | tr '\n' ' ')"
fi

repo=$(new_clone allow-untracked)
printf 'notes\n' >"$repo/steadhand-test-notes.txt"
build_wp "$repo" --allow-dirty
dirty_zip="$repo/build/steadhand-$version-dirty.zip"
if ((rc == 0)) && [[ -f "$dirty_zip" ]] && ! unzip -Z1 -- "$dirty_zip" | grep -q 'steadhand-test-notes.txt' && grep -qF 'not included in the zip' <<<"$out" && grep -qF 'steadhand-test-notes.txt' <<<"$out"; then
	check_result "allow-dirty: untracked file not staged" 0 "zip lacks it; warning lists it as not included"
else
	check_result "allow-dirty: untracked file not staged" 1 "exit $rc"
fi

repo=$(new_clone allow-deleted)
rm -- "$repo/CHANGELOG.md"
expect_refused "allow-dirty: deleted tracked file refuses" "$repo" "missing from the working tree" --allow-dirty

repo=$(new_clone allow-clean-tree)
build_wp "$repo" --allow-dirty
zip=$(zips_in "$repo" | head -n 1)
if ((rc == 0)) && [[ -n "$zip" && "$(basename -- "$zip")" == "steadhand-$version.zip" ]] && ! grep -qF 'NOT match' <<<"$out"; then
	check_zip_matches_head "allow-dirty on a clean tree: a clean build" "$repo" "$zip" wporg
else
	check_result "allow-dirty on a clean tree: a clean build" 1 "exit $rc; zip: ${zip:-none}"
fi

# --- The flag is refused under CI, and no workflow uses it ----------------------------------------
repo=$(new_clone ci-refused)
rc=0
out=$(cd -- "$repo" && CI=true bash bin/build.sh wporg --allow-dirty 2>&1) || rc=$?
if ((rc != 0)) && [[ -z "$(zips_in "$repo")" ]] && grep -qF 'refused when CI or GITHUB_ACTIONS is set' <<<"$out"; then
	check_result "CI=true alone refuses --allow-dirty" 0 "refused, no zip"
else
	check_result "CI=true alone refuses --allow-dirty" 1 "exit $rc"
fi

repo=$(new_clone actions-refused)
rc=0
out=$(cd -- "$repo" && GITHUB_ACTIONS=true bash bin/build.sh wporg --allow-dirty 2>&1) || rc=$?
if ((rc != 0)) && [[ -z "$(zips_in "$repo")" ]] && grep -qF 'refused when CI or GITHUB_ACTIONS is set' <<<"$out"; then
	check_result "GITHUB_ACTIONS=true alone refuses --allow-dirty" 0 "refused, no zip"
else
	check_result "GITHUB_ACTIONS=true alone refuses --allow-dirty" 1 "exit $rc"
fi

if grep -rqF -- '--allow-dirty' "$root/.github"; then
	check_result "no workflow uses --allow-dirty" 1 "found under $root/.github"
else
	check_result "no workflow uses --allow-dirty" 0 "none under .github"
fi

# --- The checkout must be as it was ----------------------------------------------------------------
git -C "$root" status --porcelain=v1 -z --ignored --untracked-files=all >"$work/status.after"
if cmp -s -- "$work/status.before" "$work/status.after"; then
	check_result "checkout left as found (ignored files too)" 0 "git status unchanged"
else
	check_result "checkout left as found (ignored files too)" 1 "git status changed during the test"
fi

echo
echo "Summary: $passed passed, $failed failed, $skipped skipped"
((failed == 0)) || exit 1
exit 0
