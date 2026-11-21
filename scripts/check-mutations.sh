#!/usr/bin/env bash
# Mutation gate: no mutant may survive in the covered lines of the files of src/ that changed since the base.
# MUTATION_BASE picks the base (default: origin/master). Without the base, or with MUTATION_SCOPE=all, the whole of
# src/ is mutated. A changed test brings in the class it mirrors: tests/Unit/Report/UncoveredTest.php brings in
# src/Report/Uncovered.php. composer check and the mutation job of the CI run it.
set -euo pipefail

cd "$(dirname "$0")/.."

EVERYTHING="everything"

require_coverage_driver() {
    if php -r 'exit((extension_loaded("pcov") && ini_get("pcov.enabled")) || extension_loaded("xdebug") ? 0 : 1);'; then
        return
    fi

    echo "Mutation testing needs a coverage driver to map tests to lines: PCOV (pcov.enabled=1) or Xdebug."
    exit 1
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

changed_files() {
    local base="${MUTATION_BASE:-origin/master}"

    if [ "${MUTATION_SCOPE:-}" = "all" ] || ! git rev-parse --verify --quiet "$base^{commit}" >/dev/null; then
        echo "$EVERYTHING"

        return
    fi

    git diff --name-only --diff-filter=d "$base"
    git ls-files --others --exclude-standard
}

class_of_test() {
    local test="$1"
    local relative

    relative="${test#tests/Unit/}"
    relative="${relative%Test.php}"

    if [ -f "src/$relative.php" ]; then
        echo "src/$relative.php"
    fi
}

files_to_mutate() {
    local changed="$1"
    local test

    grep -E '^src/.*\.php$' <<<"$changed" || true

    while read -r test; do
        class_of_test "$test"
    done < <(grep -E '^tests/Unit/.*Test\.php$' <<<"$changed" || true)
}

mutate() {
    # No --processes: the plugin passes it on to each mutant without --parallel, PHPUnit refuses it and every mutant
    # counts as killed (a false 100%).
    php vendor/bin/pest --mutate --parallel --no-cache --covered-only --min=100 \
        --ignore-min-score-on-zero-mutations "$@"
}

require_coverage_driver
refuse_cached_compilation

changed=$(changed_files)

if [ "$changed" = "$EVERYTHING" ]; then
    echo "No base, or MUTATION_SCOPE=all: mutating the whole of src/."
    mutate --everything

    exit
fi

files=$(files_to_mutate "$changed" | sort -u | sed '/^$/d')

if [ -z "$files" ]; then
    echo "Nothing to mutate: no file of src/ and no test that mirrors a class changed."

    exit 0
fi

echo "Mutating:"
echo "$files"

mutate --path="$(paste -sd, - <<<"$files")"
