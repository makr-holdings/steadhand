#!/usr/bin/env bash
# Builds a release zip into build/.
#
# Usage: bin/build.sh <dev|wporg> [version] [--allow-dirty]
#   dev     -> build/steadhand-dev-<version>.zip   (includes the dev-only updater)
#   wporg   -> build/steadhand-<version>.zip       (no update-checker code; gated)
#   --allow-dirty  local work only; refused when CI or GITHUB_ACTIONS is set (see "Dirty tree").
#
# Contents. A clean build takes every file from the objects of HEAD, the commit the build names
# ("Commit:" in the summary). Each file's bytes are the blob's bytes exactly as git stores them: no
# working-tree copy is read, and no clean or smudge filter, end-of-line conversion or export
# attribute applies. Modes are set explicitly before zipping, so the umask and the disk do not change
# them: every directory is 755; every file is 644, or 755 when HEAD tracks it as 100755 (for
# --allow-dirty, when the index does). Generated files (vendor/, the composer.json rewrite) follow
# the same rule. The list and .distignore come from HEAD too. Any symbolic link, submodule or other non-file entry in HEAD
# refuses the build, whether or not .distignore lists it. Untracked and ignored files never ship.
# The environment cannot redirect git: every GIT_* variable is unset at the start (that covers
# GIT_DIR, GIT_WORK_TREE, GIT_INDEX_FILE, GIT_OBJECT_DIRECTORY, GIT_ALTERNATE_OBJECT_DIRECTORIES,
# GIT_NAMESPACE, GIT_COMMON_DIR, GIT_CEILING_DIRECTORIES, GIT_ATTR_SOURCE, GIT_CONFIG and the rest),
# and the repository's top level must be the directory that holds this script.
# The environment cannot redirect Composer either: every COMPOSER* variable is unset, and so are PHPRC
# and PHP_INI_SCAN_DIR (they can load an ini file with auto_prepend_file). Composer runs with
# COMPOSER_HOME set to an empty folder in the scratch directory, so the user's global config, auth,
# cache and global plugins are not read. Every Composer command goes through one helper, run_composer:
# no plugins, no scripts, no interaction, HOME set to that empty folder, git's global and system
# config off, git's protocols refused (GIT_ALLOW_PROTOCOL=none), and COMPOSER_ROOT_VERSION set to the
# plugin's version so Composer does not ask git for one. When a download fails and Composer falls back
# to a git clone, the clone is refused and the build fails. A .git entry left in the stage is still
# refused, as a backstop.
#
# Integrity. Before any content from HEAD is used, the commit and every tree reachable from it are
# hashed, and each must hash to its own ID. Each blob is hashed right after it is written to the
# stage (and HEAD's steadhand.php, readme.txt and .distignore are hashed before they are read), and
# must hash to the ID its tree gives. A mismatch refuses the build and names the path. If git itself
# refuses to read an object, git's message is what you see. Not covered: the tools on PATH (git,
# composer, php, rsync, zip, unzip), exported shell functions and BASH_ENV, PHP's installed ini files,
# and the proxy and CA-certificate variables are trusted.
#
# Dirty tree. The build also refuses when the working tree differs from HEAD: a tracked file that
# differs (staged or not, intent-to-add included), a deletion, or an untracked file that git does not
# ignore. This check is for the user's benefit, so uncommitted work is not taken for part of the
# zip. It is not what keeps the content right; the objects are.
# --allow-dirty stages the tracked files as they are on disk instead, prints a loud warning that the
# zip matches no commit, and names the zip steadhand-<variant>-<version>-dirty.zip (or
# steadhand-<version>-dirty.zip). Untracked files are never staged; they are listed as not included.
# With --allow-dirty on a clean tree, the build is exactly a clean build.
#
# Update URI. The dev build and the source carry the header "Update URI: https://github.com/makr-holdings/steadhand"
# in steadhand.php, so WordPress.org offers no update for the slug. The WordPress.org build removes that one
# line from the staged copy; the gate (check-wporg-build.sh) fails if any Update URI header is left. A build refuses
# when the staged steadhand.php does not have exactly one such line with the expected value.
#
# The version is read from the Version header of steadhand.php, which must match
# STEADHAND_VERSION, and readme.txt's Stable tag must match it. Both are checked in the staged copies,
# so the version checked is the version shipped. An optional version argument (with or without a
# leading "v") must equal it.
#
# A build that fails at any step leaves no zip and no stage directory behind. The one exception is a
# symbolic link: if build/ is one, nothing under it is removed; if only build/<variant> is one, the zip
# is removed and the link is left alone. The build reports which of these happened.

set -euo pipefail

# Modes come from the explicit normalisation below, not from the caller's umask.
umask 022

usage() {
	echo "Usage: bin/build.sh <dev|wporg> [version] [--allow-dirty]" >&2
	exit 2
}

die() {
	echo "build.sh: error: $*" >&2
	exit 1
}

# Git reads its repository from these variables before it looks at the directory, so an environment
# that sets one could point this build at another repository. Unset every GIT_* variable, and read
# objects without replacement refs.
while IFS= read -r git_var; do
	unset "$git_var"
done < <(compgen -e | grep '^GIT_' || true)
export GIT_NO_REPLACE_OBJECTS=1

# Composer reads its settings from the environment too (COMPOSER_HOME, COMPOSER, COMPOSER_VENDOR_DIR,
# COMPOSER_AUTH and the rest), so unset every COMPOSER* variable as well. PHPRC and PHP_INI_SCAN_DIR
# choose the ini files PHP loads, and an ini file can set auto_prepend_file, so they go too.
while IFS= read -r composer_var; do
	unset "$composer_var"
done < <(compgen -e | grep '^COMPOSER' || true)
unset PHPRC PHP_INI_SCAN_DIR

allow_dirty=0
positional=()
for arg in "$@"; do
	case "$arg" in
	--allow-dirty) allow_dirty=1 ;;
	-*) usage ;;
	*) positional+=("$arg") ;;
	esac
done
((${#positional[@]} >= 1 && ${#positional[@]} <= 2)) || usage
variant=${positional[0]}
arg_version_raw=${positional[1]:-}
case "$variant" in
dev | wporg) ;;
*) usage ;;
esac

script_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
root=$(cd -- "$script_dir/.." && pwd -P)

# --- Tools ------------------------------------------------------------------
missing=()
for tool in git rsync zip unzip composer php; do
	command -v "$tool" >/dev/null 2>&1 || missing+=("$tool")
done
if ((${#missing[@]} > 0)); then
	die "missing required tool(s): ${missing[*]}"
fi

# --- Repository and HEAD ----------------------------------------------------
cd -- "$root"
git rev-parse --is-inside-work-tree >/dev/null 2>&1 || die "build.sh needs a git checkout: the zip is built from git's objects"
toplevel=$(git rev-parse --show-toplevel)
[[ "$toplevel" == "$root" ]] || die "the git repository that holds this script is $toplevel, not $root. Build from the plugin's own repository, not from a folder inside another one."
head=$(git rev-parse --verify -q 'HEAD^{commit}') || die "this repository has no commit yet, so there is no HEAD to build from"

# --- Output paths and cleanup -----------------------------------------------
build_dir="$root/build"
variant_dir="$build_dir/$variant"
stage="$variant_dir/steadhand"
scratch=""
zip_clean=""
zip_dirty=""
zip_path=""
finished=0
on_exit() {
	if ((finished == 0)); then
		# Never remove through a symbolic link. A link at build/ stops all removal under it; a link at
		# build/<variant> stops only the stage removal, and the zip in build/ is still removed.
		if [[ -L "$build_dir" ]]; then
			echo "build.sh: the build did not finish. build/ is a symbolic link, so no zip or stage was removed." >&2
		else
			if [[ -n "$zip_clean" ]]; then
				rm -f -- "$zip_clean" "$zip_dirty"
			fi
			if [[ -L "$variant_dir" ]]; then
				echo "build.sh: the build did not finish. The zip was removed; build/$variant is a symbolic link and was left alone." >&2
			else
				# Only build/<variant>, never more.
				if [[ "$variant_dir" == "$root/build/$variant" ]]; then
					rm -rf -- "$variant_dir"
				fi
				echo "build.sh: the build did not finish. No zip or stage was left in build/$variant." >&2
			fi
		fi
	fi
	# Only the scratch directory this script made with mktemp -d.
	if [[ -n "$scratch" && -d "$scratch" && "$scratch" == */steadhand-build.* ]]; then
		rm -rf -- "$scratch"
	fi
}
trap on_exit EXIT
scratch=$(mktemp -d "${TMPDIR:-/tmp}/steadhand-build.XXXXXX")

# Composer's global home holds the user's config, auth, cache and global plugins. The build gets an
# empty one in the scratch directory (its cache goes there too, so it is removed on exit).
composer_home="$scratch/composer-home"
mkdir -p -- "$composer_home"
export COMPOSER_HOME="$composer_home"

# --- Objects from HEAD ------------------------------------------------------
# verify_id <expected ID> <what> <actual ID>: refuses when the bytes do not hash to their own ID.
# <what> names the object (a path, or the commit or tree) in the message.
verify_id() {
	[[ "$3" == "$1" ]] || die "$2 hashes to ${3:-nothing}, not to its ID $1. The object store is damaged or was altered, so nothing was built."
}

# The commit and every tree are checked before anything read from them is used. ls-tree -t lists each
# tree below the root too, so each one is checked as an entry.
verify_id "$head" "the commit $head" "$(git cat-file commit "$head" | git hash-object -t commit --literally --stdin)"
root_tree=$(git rev-parse --verify -q "$head^{tree}") || die "could not find the root tree of HEAD"
verify_id "$root_tree" "the root tree" "$(git cat-file tree "$root_tree" | git hash-object -t tree --literally --stdin)"
git ls-tree -r -t -z --full-tree "$head" >"$scratch/all-tree"
while IFS= read -r -d '' rec; do
	meta=${rec%%$'\t'*}
	path=${rec#*$'\t'}
	read -r _mode type sha <<<"$meta"
	if [[ "$type" == tree ]]; then
		verify_id "$sha" "the tree at $path" "$(git cat-file tree "$sha" | git hash-object -t tree --literally --stdin)"
	fi
done <"$scratch/all-tree"

# --- Files from HEAD --------------------------------------------------------
read_head_file() {
	# read_head_file <path in HEAD> <destination>: the blob's bytes, checked against its ID, or refuse.
	git cat-file -e "$head:$1" 2>/dev/null || die "$1 is not in HEAD"
	git cat-file blob "$head:$1" >"$2"
	verify_id "$(git rev-parse --verify -q "$head:$1")" "$1" "$(git hash-object --no-filters -- "$2")"
}
read_head_file steadhand.php "$scratch/steadhand.php"
read_head_file readme.txt "$scratch/readme.txt"
read_head_file .distignore "$scratch/distignore"

# --- Version ----------------------------------------------------------------
semver_re='^[0-9]+\.[0-9]+\.[0-9]+$'

# read_plugin_version <steadhand.php> <readme.txt>: sets file_version, or refuses.
read_plugin_version() {
	local php=$1 readme=$2 header const readme_stable
	header=$(sed -n -E '/^[[:space:]*]*Version:[[:space:]]*/{s/^[[:space:]*]*Version:[[:space:]]*([^[:space:]]+).*/\1/p;q}' "$php")
	const=$(sed -n -E "/^define\( 'STEADHAND_VERSION'/{s/^define\( 'STEADHAND_VERSION', '([^']*)' \);.*/\1/p;q}" "$php")
	[[ "$header" =~ $semver_re ]] || die "the Version header in steadhand.php is '$header'; it must be X.Y.Z digits"
	[[ "$const" =~ $semver_re ]] || die "STEADHAND_VERSION in steadhand.php is '$const'; it must be X.Y.Z digits"
	if [[ "$header" != "$const" ]]; then
		die "steadhand.php disagrees with itself: Version header is $header but STEADHAND_VERSION is $const"
	fi
	# readme.txt is the WordPress.org readme. It ships in both zips, and its Stable tag must be the version.
	readme_stable=$(sed -n -E '/^Stable tag:[[:space:]]*/{s/^Stable tag:[[:space:]]*([^[:space:]]+).*/\1/p;q}' "$readme")
	if [[ "$readme_stable" != "$header" ]]; then
		die "readme.txt has Stable tag '$readme_stable' but the version is $header. Set Stable tag to $header."
	fi
	file_version=$header
}

read_plugin_version "$scratch/steadhand.php" "$scratch/readme.txt"
version=$file_version
arg_version=$arg_version_raw
if [[ -n "$arg_version" ]]; then
	arg_version=${arg_version#v}
	[[ "$arg_version" =~ $semver_re ]] || die "version argument '$arg_version_raw' must be X.Y.Z digits (a leading v is allowed)"
	if [[ "$arg_version" != "$version" ]]; then
		die "requested version $arg_version does not match steadhand.php ($version). Bump the Version header and STEADHAND_VERSION first."
	fi
fi

if [[ "$variant" == "dev" ]]; then
	zip_base="steadhand-dev-$version"
else
	zip_base="steadhand-$version"
fi
zip_clean="$build_dir/$zip_base.zip"
zip_dirty="$build_dir/$zip_base-dirty.zip"

if [[ "$allow_dirty" == 1 ]] && [[ -n "${CI:-}" || -n "${GITHUB_ACTIONS:-}" ]]; then
	die "--allow-dirty is for local work and is refused when CI or GITHUB_ACTIONS is set"
fi

# A zip or stage from an earlier run must never survive into this one, whichever way this run ends.
# A symbolic link at build/ refuses before anything is removed. A link at build/<variant> refuses
# after the stale zip (which lives in build/ itself) is removed, and before the stage is touched.
if [[ -L "$build_dir" ]]; then
	die "build/ is a symbolic link; refusing to remove or write through it. Replace it with a directory or remove it."
fi
rm -f -- "$zip_clean" "$zip_dirty"
if [[ -L "$variant_dir" ]]; then
	die "build/$variant is a symbolic link; refusing to remove or write through it. Replace it with a directory or remove it."
fi
[[ -n "$variant_dir" && "$variant_dir" == "$root/build/$variant" ]] || die "refusing to clean '$variant_dir'"
rm -rf -- "$variant_dir"
mkdir -p -- "$stage"

# --- Listings and the dirty-tree check --------------------------------------
# Every list is NUL-separated and goes to a file in the scratch directory.
git ls-tree -r -z --full-tree "$head" >"$scratch/tree"
git ls-files -s -z >"$scratch/index"
git ls-files -z --others --exclude-standard >"$scratch/untracked"
git diff -z --name-only --no-renames "$head" >"$scratch/dirty"

# Lists the NUL-separated paths in a file, up to 20, with control characters shown as '?'.
show_paths() {
	local p n=0 total
	total=$(tr -cd '\0' <"$1" | wc -c | tr -d '[:space:]')
	while IFS= read -r -d '' p; do
		n=$((n + 1))
		((n <= 20)) || continue
		printf '    %s\n' "${p//[[:cntrl:]]/?}" >&2
	done <"$1"
	if ((total > 20)); then
		printf '    ... and %d more\n' $((total - 20)) >&2
	fi
}
count_nul() {
	tr -cd '\0' <"$1" | wc -c | tr -d '[:space:]'
}

# A submodule staged in the index is refused in any case.
if grep -aqz '^160000 ' "$scratch/index"; then
	sub=$(tr '\0' '\n' <"$scratch/index" | grep '^160000 ' | cut -f2- | sed -n '1p')
	die "the index holds a submodule at $sub (mode 160000); a release zip cannot carry one"
fi

untracked_n=$(count_nul "$scratch/untracked")
dirty_n=$(count_nul "$scratch/dirty")
from_disk=0
if ((untracked_n + dirty_n > 0)); then
	if ((allow_dirty == 0)); then
		echo "build.sh: error: the working tree is not clean, so the zip would not match a commit. Commit or remove these, then build again." >&2
		if ((dirty_n > 0)); then
			echo "  Tracked files that differ from HEAD ($dirty_n):" >&2
			show_paths "$scratch/dirty"
		fi
		if ((untracked_n > 0)); then
			echo "  Untracked files that git does not ignore ($untracked_n):" >&2
			show_paths "$scratch/untracked"
		fi
		echo "  For local work only, bin/build.sh <variant> --allow-dirty stages the tracked files as they are on disk." >&2
		exit 1
	fi
	from_disk=1
	zip_path=$zip_dirty
	if ((dirty_n > 0)); then
		echo "build.sh: WARNING: --allow-dirty: this zip does NOT match any commit. Tracked files are staged as they are on disk, and the zip is named $(basename -- "$zip_dirty"). Files that differ from HEAD ($dirty_n):" >&2
		show_paths "$scratch/dirty"
	fi
	if ((untracked_n > 0)); then
		echo "build.sh: WARNING: --allow-dirty: these untracked files are not included in the zip ($untracked_n):" >&2
		show_paths "$scratch/untracked"
	fi
else
	zip_path=$zip_clean
	if [[ "$allow_dirty" == 1 ]]; then
		echo "build.sh: note: --allow-dirty was given, but the working tree is clean; this is a clean build from $head." >&2
	fi
fi

# --- Stage ------------------------------------------------------------------
# .distignore, read from HEAD: its entries are plain root-anchored paths ("/name"). Anything else is
# refused rather than guessed at. rsync ignores its exclude rules for file lists, so this script
# applies the list itself.
excludes=()
while IFS= read -r line || [[ -n "$line" ]]; do
	line=${line%$'\r'}
	[[ -z "$line" || "$line" == \#* ]] && continue
	[[ "$line" == /* ]] || die ".distignore entry '$line' must start with / (root-anchored paths only)"
	[[ "$line" != *[*?[]* ]] || die ".distignore entry '$line' uses wildcards, which this script does not support"
	excludes+=("${line#/}")
done <"$scratch/distignore"

excluded() {
	# excluded <path>: true when .distignore lists the path or a folder above it.
	local f=$1 pat
	for pat in "${excludes[@]}"; do
		if [[ "$f" == "$pat" || "$f" == "$pat"/* ]]; then
			return 0
		fi
	done
	return 1
}

check_path() {
	local p=$1
	[[ -n "$p" ]] || die "HEAD has an entry with an empty path"
	[[ "$p" != /* ]] || die "HEAD has an absolute path: $p"
	case "/$p/" in
	*/../*) die "HEAD has a path with a .. component: $p" ;;
	esac
}

stage_from_objects() {
	local rec meta path mode type sha dest
	# The paths HEAD tracks as 100755, for the mode normalisation before zipping.
	{ grep -az '^100755 ' "$scratch/tree" || true; } | while IFS= read -r -d '' rec; do
		printf '%s\0' "${rec#*$'\t'}"
	done >"$scratch/exec"
	while IFS= read -r -d '' rec; do
		meta=${rec%%$'\t'*}
		path=${rec#*$'\t'}
		read -r mode type sha <<<"$meta"
		check_path "$path"
		case "$mode" in
		120000) die "$path is a symbolic link in HEAD; a zip must not carry links" ;;
		160000) die "$path is a submodule in HEAD; a zip cannot carry one" ;;
		100644 | 100755) ;;
		*) die "$path has mode $mode in HEAD; only regular files (644 or 755) can ship" ;;
		esac
		[[ "$type" == blob ]] || die "$path in HEAD is not a file ($type)"
		if excluded "$path"; then
			continue
		fi
		dest="$stage/$path"
		mkdir -p -- "$(dirname -- "$dest")"
		git cat-file blob "$sha" >"$dest"
		verify_id "$sha" "$path" "$(git hash-object --no-filters -- "$dest")"
		if [[ "$mode" == 100755 ]]; then
			chmod 755 -- "$dest"
		else
			chmod 644 -- "$dest"
		fi
	done <"$scratch/tree"
}

stage_from_disk() {
	# --allow-dirty only: the tracked files as they are on disk. A file the index tracks as 100755 is
	# executable in the zip; every other file is 644, whatever its disk mode.
	local f rec
	{ grep -az '^100755 ' "$scratch/index" || true; } | while IFS= read -r -d '' rec; do
		printf '%s\0' "${rec#*$'\t'}"
	done >"$scratch/exec"
	git ls-files -z --cached >"$scratch/tracked"
	: >"$scratch/gone"
	while IFS= read -r -d '' f; do
		if [[ ! -e "$root/$f" && ! -L "$root/$f" ]]; then
			printf '%s\0' "$f" >>"$scratch/gone"
		fi
	done <"$scratch/tracked"
	if [[ -s "$scratch/gone" ]]; then
		echo "build.sh: error: tracked files are missing from the working tree (deleted, or their disk copy is gone). Restore them, or commit the deletion and build again:" >&2
		show_paths "$scratch/gone"
		exit 1
	fi
	: >"$scratch/list"
	while IFS= read -r -d '' f; do
		if ! excluded "$f"; then
			printf '%s\0' "$f" >>"$scratch/list"
		fi
	done <"$scratch/tracked"
	rsync -a --from0 --files-from="$scratch/list" "$root/" "$stage/"
}

assert_no_symlinks() {
	local links
	links=$(find "$stage" -type l)
	if [[ -n "$links" ]]; then
		echo "build.sh: error: the stage contains symbolic links (a zip must not carry links):" >&2
		sed -e 's/^/  /' <<<"$links" >&2
		exit 1
	fi
}

if ((from_disk == 0)); then
	stage_from_objects
else
	stage_from_disk
fi
assert_no_symlinks

# The version and Stable tag that ship: checked in the staged copies, not in the HEAD copies alone.
read_plugin_version "$stage/steadhand.php" "$stage/readme.txt"
[[ "$file_version" == "$version" ]] || die "the staged steadhand.php has version $file_version, not $version"

# The Update URI header (SPEC §11). The source and the dev build carry this exact line, so WordPress.org
# offers no update for this slug (it skips a plugin whose Update URI is not on WordPress.org). The WordPress.org build removes it, because WordPress.org
# refuses the header. The check is on the stage, so it holds for --allow-dirty builds too: exactly one
# line may match 'update uri' (any case, any spacing), and that line must be the expected one.
update_uri_line=' * Update URI:        https://github.com/makr-holdings/steadhand'
update_uri_re='update[[:space:]]*uri'
stage_php="$stage/steadhand.php"
update_uri_any=$(grep -ciE -- "$update_uri_re" "$stage_php" || true)
update_uri_exact=$(grep -cxF -e "$update_uri_line" "$stage_php" || true)
if ((update_uri_any != 1)); then
	die "steadhand.php must have exactly one Update URI header line; the staged copy has $update_uri_any. The one line must be: $update_uri_line"
fi
if ((update_uri_exact != 1)); then
	die "the Update URI header in steadhand.php must be exactly: $update_uri_line"
fi

if [[ "$variant" == "dev" ]]; then
	[[ -f "$stage/includes/Dev/Updater.php" ]] || die "dev build needs includes/Dev/Updater.php, which is not in HEAD. Add the dev updater and re-run."
	[[ -f "$stage/includes/Dev/composer.lock" ]] || die "dev build needs includes/Dev/composer.lock, which is not in HEAD. Add it and re-run."
fi

if [[ "$variant" == "wporg" ]]; then
	[[ "$stage" == "$root/build/wporg/steadhand" ]] || die "refusing to remove includes/Dev from '$stage'"
	rm -rf -- "$stage/includes/Dev"
	# WordPress.org refuses the Update URI header, so the staged copy loses that one exact line.
	php -r '
		$path = $argv[1];
		$line = $argv[2];
		$lines = explode("\n", (string) file_get_contents($path));
		$kept = array_values(array_filter($lines, static fn (string $l): bool => $l !== $line));
		if (count($kept) !== count($lines) - 1) {
			fwrite(STDERR, "expected to remove exactly one line\n");
			exit(1);
		}
		file_put_contents($path, implode("\n", $kept));
	' "$stage_php" "$update_uri_line" || die "could not remove the Update URI header from the staged steadhand.php"
	update_uri_left=$(grep -ciE -- "$update_uri_re" "$stage_php" || true)
	((update_uri_left == 0)) || die "Update URI text is still in the staged steadhand.php after removal; nothing was zipped"
	# The dev-only composer script that installs the updater's library names includes/Dev,
	# which the WordPress.org build must not mention. Drop that one script from the staged copy.
	php -r '
		$path = $argv[1];
		$data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
		if (isset($data["scripts"]["dev-updater:install"])) {
			unset($data["scripts"]["dev-updater:install"]);
			file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
		}
	' "$stage/composer.json" || die "could not strip the dev-only script from the staged composer.json"
fi

# --- Composer -----------------------------------------------------------------
# run_composer <dir> <composer arguments>: one Composer command in <dir>. The variables are set for this
# command only. See the header for what each one turns off.
run_composer() {
	local dir=$1
	shift
	(cd -- "$dir" && env HOME="$composer_home" GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1 GIT_ALLOW_PROTOCOL=none COMPOSER_ROOT_VERSION="$version" composer "$@" --no-interaction --no-plugins --no-scripts)
}

# --- Autoloader ---------------------------------------------------------------
# The plugin has no production dependencies. The root composer.lock is not staged (.distignore),
# so `composer install` here would resolve the dev packages over the network. Generate only the
# PSR-4 autoloader for Steadhand\ instead: no network, no lock, no dev packages.
run_composer "$stage" dump-autoload --no-dev --optimize

if [[ "$variant" == "dev" ]]; then
	# The updater's library is pinned by includes/Dev/composer.lock, which must stay in the stage until this install is done.
	run_composer "$stage/includes/Dev" install --no-dev --no-progress
fi

# Backstop. A failed download makes Composer clone from git, and run_composer refuses that clone. A
# .git entry in the stage should therefore never appear; if one does, refuse it, because a clone
# carries git metadata.
if [[ -n "$(find "$stage" -name .git -print -quit)" ]]; then
	die ".git is in the stage: Composer may have cloned a package from git, and a .git entry would ship its metadata. Nothing was zipped; run the build again."
fi

# Lock files are build inputs, not release content.
find "$stage" -name composer.lock -type f -delete

# --- Checks on the stage ------------------------------------------------------
if [[ "$variant" == "dev" ]]; then
	# Positive checks: the dev build must contain the updater, its library, and the library's
	# GitHub API class. The glob keeps working when the library's version folder changes.
	[[ -f "$stage/includes/Dev/vendor/autoload.php" ]] || die "dev build: the updater library did not install (includes/Dev/vendor/autoload.php is missing)"
	github_api=$(find "$stage/includes/Dev/vendor" -path '*/Puc/v*/Vcs/GitHubApi.php' -type f)
	[[ -n "$github_api" ]] || die "dev build: no Puc/v*/Vcs/GitHubApi.php in the installed updater library; the library layout may have changed"
	grep -qE "^[[:space:]]*require_once STEADHAND_DIR \. 'includes/Dev/Updater\.php';[[:space:]]*\$" "$stage/steadhand.php" ||
		die "dev build: steadhand.php does not contain the guarded require of includes/Dev/Updater.php"
fi

if [[ "$variant" == "wporg" ]]; then
	"$script_dir/check-wporg-build.sh" "$stage" || die "the WordPress.org build failed its leak check; nothing was zipped"
fi

# --- Modes ----------------------------------------------------------------------
# Nothing below may follow a link: refuse again now that composer has written into the stage.
assert_no_symlinks
# Directories 755; files 644, or 755 for the paths listed in exec. Generated files get the same rule.
find "$stage" -type d -exec chmod 755 {} +
find "$stage" -type f -exec chmod 644 {} +
while IFS= read -r -d '' p; do
	if [[ -f "$stage/$p" ]]; then
		chmod 755 -- "$stage/$p"
	fi
done <"$scratch/exec"

# --- Zip ----------------------------------------------------------------------
# -y stores symbolic links as links instead of following them (there are none: see above).
(cd -- "$variant_dir" && zip -rqXy "$zip_path" steadhand)

if [[ "$variant" == "wporg" ]]; then
	# The gate runs on the finished zip too, so what is uploaded is what was checked.
	"$script_dir/check-wporg-build.sh" "$zip_path" || die "the WordPress.org zip failed its leak check; the zip has been removed"
else
	listing=$(unzip -Z1 "$zip_path")
	grep -qxF "steadhand/includes/Dev/Updater.php" <<<"$listing" || die "dev zip is missing steadhand/includes/Dev/Updater.php"
	grep -qxF "steadhand/includes/Dev/vendor/autoload.php" <<<"$listing" || die "dev zip is missing steadhand/includes/Dev/vendor/autoload.php"
	grep -qE '^steadhand/includes/Dev/vendor/.*/Puc/v[^/]+/Vcs/GitHubApi\.php$' <<<"$listing" || die "dev zip is missing the updater library's GitHub API class"
fi

finished=1
file_count=$(find "$stage" -type f | wc -l | tr -d '[:space:]')
echo "Built $zip_path"
echo "Variant: $variant  Version: $version  Files: $file_count"
if ((from_disk == 1)); then
	echo "Commit: $head (plus uncommitted changes, taken from disk: see the warning above)"
else
	echo "Commit: $head"
fi
