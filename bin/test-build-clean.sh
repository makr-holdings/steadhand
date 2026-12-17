#!/usr/bin/env bash
# Self-test for bin/build.sh: what a clean build ships, and when it refuses (see its header).
#
# The test builds from a template: one commit of this checkout's tracked files, copied as they are on
# disk now, so the build script under test is this working tree's. The template is independent of
# the checkout's own HEAD, so the test runs on a checkout with uncommitted changes. It does not run
# on a checkout where a tracked file is missing from the disk (the template copy refuses that).
# Each case gets its own clone of the template and changes only that clone. The checkout itself is
# only read; the test checks at the end that its git status (ignored files included) is unchanged.
# Everything the test writes lives in one mktemp directory, removed on exit. HOME and XDG_CONFIG_HOME
# point inside that directory for the whole run, so no Composer or git setting of the user's is read
# or written. The Composer cases set the variables they need in their own environment.
#
# Composer cases: a COMPOSER* variable, a global Composer home (its config, and a global plugin), a
# post-autoload-dump script, PHPRC's auto_prepend_file, a fallback clone's git hooks, and a .git entry
# in the stage each redirect the build if the build does not unset, disable or refuse them. Each such
# case first runs a control: a plain command with the same setting must do the thing the case checks
# for. If the control does not, the case is void and FAILS. The fallback clone runs the dev build over
# the network; without it the case is SKIPPED, unless CI or GITHUB_ACTIONS is set, when it FAILS. The
# dev zip's installed.php must name no git commit or branch (the version guess).
# Integrity cases: an object whose bytes do not hash to its ID (a blob or a tree) is refused. The
# shared-objects clone (objects read through alternates) is a control that builds.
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
# The Composer cases set the variables they need. The user's own Composer variables are not inherited.
while IFS= read -r composer_var; do
	unset "$composer_var"
done < <(compgen -e | grep '^COMPOSER' || true)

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
# Nothing below reads or writes the user's home or Composer home.
export HOME="$work/home" XDG_CONFIG_HOME="$work/home/.config" XDG_CACHE_HOME="$work/home/.cache"
mkdir -p -- "$HOME" "$XDG_CONFIG_HOME" "$XDG_CACHE_HOME"

git -C "$root" status --porcelain=v1 -z --ignored --untracked-files=all >"$work/status.before"

# --- Template -----------------------------------------------------------------------------------
template="$work/template"
# An unusual branch name, so a search for it in generated files cannot match other text.
git init -q -b steadhand-test-branch "$template"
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

build_with_env() {
	# build_with_env <repo> <variant> <VAR=value>...: runs the clone's bin/build.sh <variant> with those
	# variables set; sets rc and out.
	local repo=$1 variant=$2
	shift 2
	rc=0
	out=$(cd -- "$repo" && umask 077 && env "$@" bash bin/build.sh "$variant" 2>&1) || rc=$?
}

replace_object() {
	# replace_object <repo> <blob|tree> <object ID> <content>: replaces the clone's loose object with a
	# valid zlib object of other bytes (the header matches the content, so only the ID is wrong).
	local obj="$1/.git/objects/${3:0:2}/${3:2}"
	[[ -f "$obj" ]] || die "no loose object $3 in $1 to replace"
	rm -f -- "$obj"
	php -r '
		$type = $argv[2];
		$content = $argv[3];
		file_put_contents($argv[1], gzcompress($type . " " . strlen($content) . "\0" . $content));
	' "$obj" "$2" "$4" || die "could not write the replacement object"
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
dev_ran=0
if ((rc == 0)) && [[ -n "$dev_zip" ]]; then
	dev_ran=1
	check_zip_matches_head "clean dev zip matches HEAD blob by blob" "$repo" "$dev_zip" dev
	dev_header=$(unzip -p -- "$dev_zip" steadhand/steadhand.php)
	dev_any=$(grep -ciE -- 'update[[:space:]]*uri' <<<"$dev_header" || true)
	dev_exact=$(grep -cxF -e "$update_uri_line" <<<"$dev_header" || true)
	if [[ "$dev_any" == 1 && "$dev_exact" == 1 ]]; then
		check_result "dev zip has exactly one Update URI, with the right value" 0 "one line, exactly the expected value"
	else
		check_result "dev zip has exactly one Update URI, with the right value" 1 "lines matching 'update uri': $dev_any; exact lines: $dev_exact"
	fi
	# Composer must not ask git for a version: a guessed one would write the clone's HEAD and branch.
	dev_installed=$(unzip -p -- "$dev_zip" steadhand/includes/Dev/vendor/composer/installed.php)
	head_full=$(git -C "$repo" rev-parse HEAD)
	branch=$(git -C "$repo" symbolic-ref --short -q HEAD || true)
	if grep -qF -- "$head_full" <<<"$dev_installed" || { [[ -n "$branch" ]] && grep -qF -- "$branch" <<<"$dev_installed"; }; then
		check_result "dev zip's installed.php names no git commit or branch" 1 "it names the clone's HEAD or branch ($branch)"
	else
		check_result "dev zip's installed.php names no git commit or branch" 0 "no HEAD ID, no branch name ($branch)"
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

# --- Environment cannot redirect composer ---------------------------------------------------------
# plain_composer <dir> <VAR=value>...: a plain composer dump-autoload in <dir> (no --no-scripts or
# --no-plugins), with those variables set. Each case below first runs it as a control.
plain_composer() {
	local dir=$1
	shift
	(cd -- "$dir" && env "$@" composer dump-autoload --no-interaction >/dev/null 2>&1) || true
}

# zip_mentions <zip> <text>: true when a file under steadhand/vendor/ in the zip holds the text.
zip_mentions() {
	local dir="$work/zip-mentions"
	rm -rf -- "$dir"
	mkdir -p -- "$dir"
	unzip -q -- "$1" -d "$dir"
	[[ -d "$dir/steadhand/vendor" ]] && grep -rqF -- "$2" "$dir/steadhand/vendor"
}

repo=$(new_clone composer-env-paths)
alt="$work/composer-alt"
mkdir -p -- "$alt/vendor"
printf '%s\n' '{"name":"steadhand-test/alt","autoload":{"psr-4":{"SteadhandAlt\\":"src/"}}}' >"$alt/composer.json"
build_with_env "$repo" wporg "COMPOSER=$alt/composer.json" "COMPOSER_VENDOR_DIR=$alt/vendor"
zip=$(zips_in "$repo" | head -n 1)
if ((rc == 0)) && [[ -n "$zip" ]]; then
	check_zip_matches_head "COMPOSER and COMPOSER_VENDOR_DIR set: zip matches HEAD" "$repo" "$zip" wporg
else
	check_result "COMPOSER and COMPOSER_VENDOR_DIR set: zip matches HEAD" 1 "exit $rc: $(head -n 2 <<<"$out" | tr '\n' ' ')"
fi
if [[ -z "$(find "$alt/vendor" -mindepth 1 -print -quit)" ]]; then
	check_result "COMPOSER_VENDOR_DIR folder stays empty" 0 "nothing written there"
else
	check_result "COMPOSER_VENDOR_DIR folder stays empty" 1 "the build wrote into $alt/vendor"
fi

# A global config that sets autoloader-suffix, in COMPOSER_HOME and in HOME/XDG_CONFIG_HOME.
suffix=SteadhandTestGlobal
suffix_ctl="$work/suffix-control"
mkdir -p -- "$suffix_ctl/src"
printf '%s\n' '{"name":"steadhand-test/suffix-control","autoload":{"psr-4":{"SteadhandControl\\":"src/"}}}' >"$suffix_ctl/composer.json"
home_global="$work/composer-home-suffix"
home_xdg="$work/home-suffix"
mkdir -p -- "$home_global" "$home_xdg/.composer" "$home_xdg/.config/composer"
suffix_config="{\"config\":{\"autoloader-suffix\":\"$suffix\"}}"
printf '%s\n' "$suffix_config" >"$home_global/config.json"
printf '%s\n' "$suffix_config" >"$home_xdg/.composer/config.json"
printf '%s\n' "$suffix_config" >"$home_xdg/.config/composer/config.json"

rm -rf -- "$suffix_ctl/vendor"
plain_composer "$suffix_ctl" "COMPOSER_HOME=$home_global"
if grep -rqF -- "$suffix" "$suffix_ctl/vendor" 2>/dev/null; then
	check_result "control: plain composer with COMPOSER_HOME writes the suffix" 0 "the suffix is in its vendor/"
	repo=$(new_clone composer-home-suffix)
	build_with_env "$repo" wporg "COMPOSER_HOME=$home_global"
	zip=$(zips_in "$repo" | head -n 1)
	if ((rc == 0)) && [[ -n "$zip" ]] && ! zip_mentions "$zip" "$suffix"; then
		check_result "COMPOSER_HOME set: global autoloader-suffix not used" 0 "the suffix is in no file under vendor/"
	else
		check_result "COMPOSER_HOME set: global autoloader-suffix not used" 1 "exit $rc; the suffix reached the zip, or no zip"
	fi
else
	check_result "control: plain composer with COMPOSER_HOME writes the suffix" 1 "it did not; the case below is void"
fi

rm -rf -- "$suffix_ctl/vendor"
plain_composer "$suffix_ctl" "HOME=$home_xdg" "XDG_CONFIG_HOME=$home_xdg/.config"
if grep -rqF -- "$suffix" "$suffix_ctl/vendor" 2>/dev/null; then
	check_result "control: plain composer with HOME and XDG_CONFIG_HOME writes the suffix" 0 "the suffix is in its vendor/"
	repo=$(new_clone home-suffix)
	build_with_env "$repo" wporg "HOME=$home_xdg" "XDG_CONFIG_HOME=$home_xdg/.config"
	zip=$(zips_in "$repo" | head -n 1)
	if ((rc == 0)) && [[ -n "$zip" ]] && ! zip_mentions "$zip" "$suffix"; then
		check_result "HOME and XDG_CONFIG_HOME set: global autoloader-suffix not used" 0 "the suffix is in no file under vendor/"
	else
		check_result "HOME and XDG_CONFIG_HOME set: global autoloader-suffix not used" 1 "exit $rc; the suffix reached the zip, or no zip"
	fi
else
	check_result "control: plain composer with HOME and XDG_CONFIG_HOME writes the suffix" 1 "it did not; the case below is void"
fi

# A global plugin, installed offline from a path repository with packagist disabled. Activated, it
# writes a marker file.
plugin="$work/marker-plugin"
marker_c="$work/c-marker"
mkdir -p -- "$plugin/src"
printf '%s\n' '{"name":"steadhand-test/marker-plugin","type":"composer-plugin","version":"1.0.0","require":{"composer-plugin-api":"^2.0"},"autoload":{"psr-4":{"SteadhandTestMarker\\":"src/"}},"extra":{"class":"SteadhandTestMarker\\Plugin"}}' >"$plugin/composer.json"
cat >"$plugin/src/Plugin.php" <<'PHP'
<?php
namespace SteadhandTestMarker;

use Composer\Composer;
use Composer\IO\IOInterface;
use Composer\Plugin\PluginInterface;

final class Plugin implements PluginInterface
{
	public function activate(Composer $composer, IOInterface $io): void
	{
		file_put_contents('@MARKER@', 'active');
	}

	public function deactivate(Composer $composer, IOInterface $io): void
	{
	}

	public function uninstall(Composer $composer, IOInterface $io): void
	{
	}
}
PHP
sed -i "s|@MARKER@|$marker_c|" "$plugin/src/Plugin.php"
c_home="$work/c-home"
mkdir -p -- "$c_home"
printf '%s\n' '{"require":{"steadhand-test/marker-plugin":"*"},"repositories":[{"packagist.org":false},{"type":"path","url":"'"$plugin"'"}],"config":{"allow-plugins":{"steadhand-test/marker-plugin":true}}}' >"$c_home/composer.json"
if ! (cd -- "$c_home" && env COMPOSER_HOME="$c_home" composer install --no-interaction >"$work/c-install.log" 2>&1); then
	die "could not install the test global plugin offline; see $work/c-install.log"
fi
c_ctl="$work/c-control"
mkdir -p -- "$c_ctl"
printf '%s\n' '{"name":"steadhand-test/c-control"}' >"$c_ctl/composer.json"
rm -f -- "$marker_c"
plain_composer "$c_ctl" "COMPOSER_HOME=$c_home"
if [[ -f "$marker_c" ]]; then
	check_result "control: plain composer with COMPOSER_HOME activates the plugin" 0 "marker written"
	rm -f -- "$marker_c"
	repo=$(new_clone global-plugin)
	build_with_env "$repo" wporg "COMPOSER_HOME=$c_home"
	zip=$(zips_in "$repo" | head -n 1)
	if ((rc == 0)) && [[ -n "$zip" ]] && [[ ! -e "$marker_c" ]]; then
		check_result "global plugin in COMPOSER_HOME does not run in the build" 0 "no marker: the plugin was not activated"
	else
		check_result "global plugin in COMPOSER_HOME does not run in the build" 1 "exit $rc; marker written: $([[ -e "$marker_c" ]] && echo yes || echo no)"
	fi
else
	check_result "control: plain composer with COMPOSER_HOME activates the plugin" 1 "it did not; the case below is void"
fi

# A post-autoload-dump script in the committed composer.json.
repo=$(new_clone post-autoload-dump)
marker_d="$work/d-marker"
php -r '
	$path = $argv[1];
	$data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
	$data["scripts"]["post-autoload-dump"] = "touch " . $argv[2];
	file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
' "$repo/composer.json" "$marker_d" || die "could not add the post-autoload-dump script to the clone's composer.json"
git -C "$repo" add -- composer.json
commit_in "$repo" "composer.json with a post-autoload-dump script"
d_ctl="$work/d-control"
mkdir -p -- "$d_ctl"
cp -- "$repo/composer.json" "$d_ctl/composer.json"
rm -f -- "$marker_d"
plain_composer "$d_ctl"
if [[ -f "$marker_d" ]]; then
	check_result "control: plain composer runs the post-autoload-dump script" 0 "marker written"
	rm -f -- "$marker_d"
	build_wp "$repo"
	zip=$(zips_in "$repo" | head -n 1)
	if ((rc == 0)) && [[ -n "$zip" ]] && [[ ! -e "$marker_d" ]]; then
		check_result "post-autoload-dump script in composer.json does not run" 0 "no marker: the script was not run"
	else
		check_result "post-autoload-dump script in composer.json does not run" 1 "exit $rc; marker written: $([[ -e "$marker_d" ]] && echo yes || echo no)"
	fi
else
	check_result "control: plain composer runs the post-autoload-dump script" 1 "it did not; the case below is void"
fi

# A Composer command's own environment: the PHP ini it loads, and the auth JSON it reads.
php_prepend="$work/php-prepend.php"
php_marker="$work/php-marker"
php_ini="$work/php-prepend.ini"
printf '<?php\nfile_put_contents(%s, "ran");\n' "'$php_marker'" >"$php_prepend"
printf 'auto_prepend_file = %s\n' "$php_prepend" >"$php_ini"
php_ctl="$work/php-control"
mkdir -p -- "$php_ctl"
printf '%s\n' '{"name":"steadhand-test/php-control"}' >"$php_ctl/composer.json"
rm -f -- "$php_marker"
plain_composer "$php_ctl" "PHPRC=$php_ini"
if [[ -f "$php_marker" ]]; then
	check_result "control: plain composer loads PHPRC's auto_prepend_file" 0 "marker written"
	rm -f -- "$php_marker"
	repo=$(new_clone phprc)
	build_with_env "$repo" wporg "PHPRC=$php_ini"
	zip=$(zips_in "$repo" | head -n 1)
	if ((rc == 0)) && [[ -n "$zip" ]] && [[ ! -e "$php_marker" ]]; then
		check_result "PHPRC set: auto_prepend_file does not run in the build" 0 "no marker"
	else
		check_result "PHPRC set: auto_prepend_file does not run in the build" 1 "exit $rc; marker written: $([[ -e "$php_marker" ]] && echo yes || echo no)"
	fi
else
	check_result "control: plain composer loads PHPRC's auto_prepend_file" 1 "it did not; the case below is void"
fi

auth_json='{"autoloader-suffix":"SteadhandTestAuth"}'
auth_ctl="$work/auth-control"
mkdir -p -- "$auth_ctl/src"
printf '%s\n' '{"name":"steadhand-test/auth-control","autoload":{"psr-4":{"SteadhandControl\\":"src/"}}}' >"$auth_ctl/composer.json"
rm -rf -- "$auth_ctl/vendor"
plain_composer "$auth_ctl" "COMPOSER_AUTH=$auth_json"
if grep -rqF -- SteadhandTestAuth "$auth_ctl/vendor" 2>/dev/null; then
	check_result "control: plain composer reads COMPOSER_AUTH's autoloader-suffix" 0 "the suffix is in its vendor/"
	repo=$(new_clone composer-auth)
	build_with_env "$repo" wporg "COMPOSER_AUTH=$auth_json"
	zip=$(zips_in "$repo" | head -n 1)
	if ((rc == 0)) && [[ -n "$zip" ]] && ! zip_mentions "$zip" SteadhandTestAuth; then
		check_result "COMPOSER_AUTH set: its autoloader-suffix does not reach the zip" 0 "the suffix is in no file under vendor/"
	else
		check_result "COMPOSER_AUTH set: its autoloader-suffix does not reach the zip" 1 "exit $rc; the suffix reached the zip, or no zip"
	fi
else
	check_result "control: plain composer reads COMPOSER_AUTH's autoloader-suffix" 1 "it did not; the case below is void"
fi

# A .git entry in the stage is refused. A wrapper creates one after composer's dump-autoload; this
# case looks for bin/build.sh's own message, because the leak gate refuses a .git entry in wporg too.
real_composer=$(command -v composer)
gitdir_wrap="$work/wrap-git-dir"
mkdir -p -- "$gitdir_wrap"
cat >"$gitdir_wrap/composer" <<'SH'
#!/usr/bin/env bash
"@REAL@" "$@" || exit $?
if [[ "$1" == dump-autoload ]]; then
	mkdir -p -- .git
fi
SH
sed -i "s|@REAL@|$real_composer|" "$gitdir_wrap/composer"
chmod +x "$gitdir_wrap/composer"
repo=$(new_clone git-dir-in-stage)
build_with_env "$repo" wporg "PATH=$gitdir_wrap:$PATH"
zip=$(zips_in "$repo" | head -n 1)
if ((rc != 0)) && [[ -z "$zip" ]] && ! stage_in "$repo" && grep -qF -- 'error: .git is in the stage' <<<"$out"; then
	check_result ".git entry in the stage refuses; no zip or stage" 0 "refused; the message names .git"
else
	check_result ".git entry in the stage refuses; no zip or stage" 1 "exit $rc; zip: ${zip:-none}; out: $(head -n 2 <<<"$out" | tr '\n' ' ')"
fi

# A Composer fallback to a git clone. Control, offline: a plain install that clones a local package
# (--prefer-source) runs the git hook that HOME's .gitconfig names.
fb_pkg="$work/fallback-pkg"
git init -q -- "$fb_pkg"
printf '%s\n' '{"name":"steadhand-test/fallback-pkg","version":"1.0.0","type":"library"}' >"$fb_pkg/composer.json"
git -C "$fb_pkg" add -- composer.json
commit_in "$fb_pkg" "fallback package"
git -C "$fb_pkg" tag 1.0.0
fb_home="$work/home-fallback"
fb_hooks="$work/fallback-hooks"
fb_marker="$work/fallback-marker"
mkdir -p -- "$fb_home" "$fb_hooks"
printf '#!/bin/sh\ntouch -- %s\n' "$fb_marker" >"$fb_hooks/post-checkout"
chmod +x -- "$fb_hooks/post-checkout"
printf '[core]\n\thooksPath = %s\n' "$fb_hooks" >"$fb_home/.gitconfig"
fb_ctl="$work/fallback-control"
mkdir -p -- "$fb_ctl"
printf '%s\n' "{\"name\":\"steadhand-test/fallback-control\",\"repositories\":[{\"packagist.org\":false},{\"type\":\"vcs\",\"url\":\"$fb_pkg\"}],\"require\":{\"steadhand-test/fallback-pkg\":\"1.0.0\"}}" >"$fb_ctl/composer.json"
rm -f -- "$fb_marker"
(cd -- "$fb_ctl" && env HOME="$fb_home" COMPOSER_HOME="$work/fallback-chome" composer install --no-interaction --no-plugins --no-scripts --prefer-source >"$work/fallback-control.log" 2>&1) || true
if [[ -f "$fb_marker" ]]; then
	check_result "control: a Composer clone runs the git hook named in HOME" 0 "marker written"
	rm -f -- "$fb_marker"
	if ((dev_ran == 1)); then
		# Network case: every package of the dev build is cloned with git.
		fb_wrap="$work/wrap-prefer-source"
		mkdir -p -- "$fb_wrap"
		cat >"$fb_wrap/composer" <<'SH'
#!/usr/bin/env bash
for arg in "$@"; do
	if [[ "$arg" == install ]]; then
		exec "@REAL@" "$@" --prefer-source
	fi
done
exec "@REAL@" "$@"
SH
		sed -i "s|@REAL@|$real_composer|g" "$fb_wrap/composer"
		chmod +x "$fb_wrap/composer"
		repo=$(new_clone fallback-dev-build)
		build_with_env "$repo" dev "HOME=$fb_home" "PATH=$fb_wrap:$PATH"
		if [[ -e "$fb_marker" ]]; then
			check_result "dev build: a Composer fallback clone runs no git hook" 1 "the hook ran: the dev build used the user's git config"
		elif ((rc != 0)) || ! grep -qF -- "transport 'https' not allowed" <<<"$out"; then
			check_result "dev build: a Composer fallback clone runs no git hook" 1 "exit $rc; no sign that a clone was tried and refused, so the case is void"
		else
			check_result "dev build: a Composer fallback clone runs no git hook" 0 "git refused the clone; no marker"
		fi
	elif ((ci_env == 1)); then
		check_result "dev build: a Composer fallback clone runs no git hook" 1 "the dev build did not run in CI"
	else
		report "dev build: a Composer fallback clone runs no git hook" skip "the dev build could not run here, so the clone case is not run"
	fi
else
	check_result "control: a Composer clone runs the git hook named in HOME" 1 "it did not; the fallback cases are void (see $work/fallback-control.log)"
fi

# --- Objects whose bytes do not hash to their IDs -------------------------------------------------
repo=$(new_clone object-blob-altered)
blob_sha=$(git -C "$repo" rev-parse HEAD:includes/Plugin.php)
replace_object "$repo" blob "$blob_sha" "$(printf '<?php // steadhand-test-altered-object\n')"
expect_refused "blob altered in the object store: refused" "$repo" "includes/Plugin.php"
if [[ "$(git -C "$template" cat-file blob "$blob_sha" | git hash-object --stdin)" == "$blob_sha" ]]; then
	check_result "template's copy of that blob is intact" 0 "the clone's object was replaced, not the template's"
else
	check_result "template's copy of that blob is intact" 1 "the template's object changed"
fi

repo=$(new_clone object-tree-altered)
tree_sha=$(git -C "$repo" rev-parse HEAD:includes)
replace_object "$repo" tree "$tree_sha" ""
expect_refused "tree altered in the object store: refused" "$repo" "the tree at includes"
if [[ "$(git -C "$template" cat-file tree "$tree_sha" | git hash-object -t tree --stdin)" == "$tree_sha" ]]; then
	check_result "template's copy of that tree is intact" 0 "the clone's object was replaced, not the template's"
else
	check_result "template's copy of that tree is intact" 1 "the template's object changed"
fi

# A clone whose objects are read through alternates (git clone --shared) is a control: it builds.
shared="$work/cases/shared-objects"
mkdir -p -- "$work/cases"
git -c core.autocrlf=false -c core.excludesFile=/dev/null clone -q --shared -- "$template" "$shared"
git -C "$shared" config core.autocrlf false
git -C "$shared" config core.excludesFile /dev/null
build_wp "$shared"
zip=$(zips_in "$shared" | head -n 1)
if ((rc == 0)) && [[ -n "$zip" ]]; then
	check_zip_matches_head "clone with --shared (objects through alternates): zip matches HEAD" "$shared" "$zip" wporg
else
	check_result "clone with --shared (objects through alternates): zip matches HEAD" 1 "exit $rc: $(head -n 2 <<<"$out" | tr '\n' ' ')"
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
