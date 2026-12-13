#!/usr/bin/env bash
# Mutation gate: no mutant may survive in the covered lines of the files of src/ that changed since the merge base
# with the base. MUTATION_BASE picks the base (default: origin/master). Without the base, or with
# MUTATION_SCOPE=all, the whole of src/ is mutated. A changed test brings in every file of src/ that it covers, run
# alone with the coverage driver. A deleted test, or a change to the rest of tests/ (the helpers, tests/Pest.php, the
# fixtures), may weaken any test, and mutates the whole of src/. The installed PHPUnit measures no compatibility file
# of the php-code-coverage versions it does not install: the gate refuses such a file, naming the PHPUnit to mutate
# it on, or leaves it to the mutation job of that version with MUTATION_OTHER_VERSIONS=skip, as the CI runs it.
# MUTATION_SHARD=<shard>/<shards> mutates only that shard of the files (tools/mutation-shard.php), so that the CI can
# split a mutation over parallel jobs. composer check and the mutation jobs of the CI run it.
set -euo pipefail

cd "$(dirname "$0")/.."

clover=$(mktemp)
trap 'rm -f "$clover"' EXIT

require_coverage_driver() {
    if php -r 'exit(extension_loaded("pcov") && ini_get("pcov.enabled") ? 0 : 1);'; then
        return
    fi

    if ! php -r 'exit(function_exists("xdebug_info") && in_array("coverage", xdebug_info("mode"), true) ? 0 : 1);'; then
        echo "Mutation testing needs a coverage driver to map tests to lines: PCOV (pcov.enabled=1), or else Xdebug with coverage in xdebug.mode."
        exit 1
    fi

    echo "Warning: PCOV is not enabled; falling back to Xdebug, which is slow and heavy. Enable PCOV (pcov.enabled=1) to run the gate with it." >&2
}

refuse_cached_compilation() {
    if php -r 'exit(ini_get("opcache.enable_cli") ? 1 : 0);'; then
        return
    fi

    # With the opcache on in the CLI, consecutive constant assignments drop out of the line coverage, and their
    # mutants pass as untested.
    echo "Mutation testing needs opcache.enable_cli=0: the opcache hides lines from the coverage the mutants rely on."
    exit 1
}

# The commit where the branch left the base, as Sonda\Git\Git::base takes it: the base itself where the two share no
# history (a shallow clone). Nothing when there is no base to compare with.
since_commit() {
    local base="${MUTATION_BASE:-origin/master}"

    if [ "${MUTATION_SCOPE:-}" = "all" ] || ! git rev-parse --verify --quiet "$base^{commit}" >/dev/null; then
        return
    fi

    git merge-base "$base" HEAD 2>/dev/null || git rev-parse --verify "$base^{commit}"
}

# One line for a path, after the letter of its change. A line break would split the path into two lines, neither of
# them the path: the gate refuses it rather than leave the file unmutated.
path_line() {
    if [[ "$2" == *$'\n'* ]]; then
        echo "The mutation gate cannot take a path with a line break: $2" >&2

        return 1
    fi

    printf '%s %s\n' "$1" "$2"
}

# Every path changed since the commit (committed, modified or new), after the letter of its change: D for deleted.
# git ends each path with a NUL (-z) and then writes it as it is; otherwise it quotes a path with a byte outside ASCII
# (core.quotePath) or a quote, which then matches no pattern of the gate, and the file goes unmutated. A command
# substitution does not inherit set -e: a failure returns here, by hand.
changed_paths() {
    local status
    local path

    git diff --name-status --no-renames --no-color -z "$1" | while IFS= read -r -d '' status && IFS= read -r -d '' path; do
        path_line "$status" "$path" || exit 1
    done || return 1

    git ls-files --others --exclude-standard -z | while IFS= read -r -d '' path; do
        path_line A "$path" || exit 1
    done
}

is_test() {
    [[ "$1" =~ ^tests/(Unit|Feature)/.*Test\.php$ ]]
}

# Why the whole of src/ is mutated, when a change below tests/ may weaken any test: a deleted test, whose mutants
# nothing may kill now, or a file of tests/ that is not a test. Nothing otherwise.
reason_for_everything() {
    local status
    local path

    while read -r status path; do
        if is_test "$path" && [ "$status" != "D" ]; then
            continue
        fi

        if is_test "$path"; then
            echo "$path was deleted, and the mutants it killed may survive now"

            return
        fi

        echo "$path changed, and any test may depend on it"

        return
    done < <(grep -E '^[A-Z] tests/' <<<"$1" || true)
}

# The files of src/ that the tests cover, run on their own with the coverage driver. A command substitution does not
# inherit set -e: a failing test returns here, by hand.
covered_by() {
    if ! php vendor/bin/pest --no-progress --colors=never --coverage-clover="$clover" "$@" >&2; then
        echo "The changed tests fail: fix them before mutating the code they cover." >&2

        return 1
    fi

    # shellcheck disable=SC2016 # The variables are PHP's own.
    php -r '
        $root = realpath(getcwd()) . "/src/";

        foreach (simplexml_load_file($argv[1])->xpath("//file[line[@count > 0]]") as $file) {
            $path = (string) $file["name"];

            if (str_starts_with($path, $root)) {
                echo "src/", substr($path, strlen($root)), "\n";
            }
        }
    ' "$clover"
}

files_to_mutate() {
    local tests=()
    local test

    grep -E '^[^D] src/.*\.php$' <<<"$1" | cut -c3- || true

    while read -r test; do
        tests+=("$test")
    done < <(grep -E '^[^D] tests/' <<<"$1" | cut -c3- || true)

    if [ "${#tests[@]}" -gt 0 ]; then
        covered_by "${tests[@]}"
    fi
}

# The files of the list that the installed PHPUnit measures (tools/mutation-scope.php). A failure of the tool, when it
# refuses a file, ends the gate where its output is assigned.
measured_here() {
    local paths=()
    local path

    while IFS= read -r path; do
        paths+=("$path")
    done <<<"$1"

    php tools/mutation-scope.php "${MUTATION_OTHER_VERSIONS:-refuse}" "${paths[@]}"
}

mutate() {
    # No --processes: the plugin passes it on to each mutant without --parallel, PHPUnit refuses it and every mutant
    # counts as killed (a false 100%). The process that runs the mutants keeps the output of each of them: over the
    # whole of src/ it outgrows the usual memory_limit of 128M. The plugin runs each mutant with the script that runs
    # the plugin, and tools/mutation-pest.php repairs the filters that would leave a mutant without tests.
    php -d memory_limit=-1 tools/mutation-pest.php --mutate --parallel --no-cache --covered-only --min=100 \
        --ignore-min-score-on-zero-mutations "$@"
}

# The files of the list, or with MUTATION_SHARD only those of its shard.
mutate_files() {
    local paths=()
    local path
    local files="$1"

    while IFS= read -r path; do
        paths+=("$path")
    done <<<"$1"

    if [ -n "${MUTATION_SHARD:-}" ]; then
        files=$(php tools/mutation-shard.php "$MUTATION_SHARD" "${paths[@]}")
        echo "Shard $MUTATION_SHARD of the files."
    fi

    if [ -z "$files" ]; then
        echo "Nothing to mutate in this shard."

        exit 0
    fi

    echo "Mutating:"
    echo "$files"

    mutate --path="$(paste -sd, - <<<"$files")"
}

# The whole of src/: in one run, or with MUTATION_SHARD the files of its shard.
mutate_everything() {
    local files

    files=$(php tools/mutation-scope.php everything)

    if [ -z "${MUTATION_SHARD:-}" ]; then
        mutate --everything

        exit
    fi

    mutate_files "$files"

    exit
}

require_coverage_driver
refuse_cached_compilation

since=$(since_commit)

if [ -z "$since" ]; then
    echo "No base, or MUTATION_SCOPE=all: mutating the whole of src/."
    mutate_everything
fi

changed=$(changed_paths "$since")
reason=$(reason_for_everything "$changed")

if [ -n "$reason" ]; then
    echo "Mutating the whole of src/: $reason."
    mutate_everything
fi

files=$(files_to_mutate "$changed" | sort -u | sed '/^$/d')

if [ -z "$files" ]; then
    echo "Nothing to mutate: no file of src/ changed, and no changed test covers one."

    exit 0
fi

files=$(measured_here "$files")

if [ -z "$files" ]; then
    echo "Nothing to mutate here: the mutation jobs of the other PHPUnit versions mutate what changed."

    exit 0
fi

mutate_files "$files"
