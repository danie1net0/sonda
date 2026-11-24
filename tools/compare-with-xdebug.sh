#!/bin/bash
# Compares Sonda's coverage with Xdebug's (path coverage) on the project in the current directory.
#
# Usage, from the root of the measured project:
#   DB_DATABASE=<private database> tools/compare-with-xdebug.sh <output directory> [runner arguments...]
#
# Variables: PROCESSES (ParaTest workers or batch queues, default 3), XDEBUG_SO (path of xdebug.so,
# default xdebug.so in PHP's extension_dir; not needed when PHP already loads Xdebug)
# and BATCH (tests per batch; with it the Xdebug side runs in batches, see below; in batches only
# the tests directory, the first runner argument when it is a directory, is considered).
# Output: sonda.cov, xdebug.cov, compare.txt and summary.txt in the given directory.
#
# Xdebug with paths costs ~30x the time of the suite, and php-code-coverage accumulates, on every
# test, the test ids on every branch and path of the loaded files: in a large suite the cost per
# test grows until the run never finishes. BATCH=80 splits the test files into batches of up to 80
# tests, each in a new process, PROCESSES queues in parallel, and merges the .cov at the end with
# CodeCoverage::merge(). Each queue uses the database ${DB_DATABASE}_q<N>, created with createdb
# when available. Run on an idle machine (caffeinate keeps it from sleeping).

OUTPUT=${1:?give the output directory}
shift
ROOT=$(pwd)
SONDA=$(cd "$(dirname "$0")/.." && pwd)
PROCESSES=${PROCESSES:-3}
BATCH=${BATCH:-0}
CAFFEINATE=$(command -v caffeinate >/dev/null && echo "caffeinate -i" || echo "")

[ -f "$ROOT/phpunit.xml" ] || { echo "Run from the root of a project with phpunit.xml." >&2; exit 1; }
[ -f "$ROOT/vendor/autoload.php" ] || { echo "Missing vendor/autoload.php: run composer install." >&2; exit 1; }
# Xdebug in the workers: the one PHP already loads from its conf.d, or XDEBUG_SO. Loading it twice
# would fail, so the zend_extension line goes in only when PHP does not load Xdebug yet.
XDEBUG_LOAD=""
if php -m 2>/dev/null | grep -qix xdebug; then
    [ -n "$XDEBUG_SO" ] && echo "PHP already loads Xdebug: XDEBUG_SO=$XDEBUG_SO is not used." >&2
else
    XDEBUG_SO=${XDEBUG_SO:-$(php -r 'echo ini_get("extension_dir");')/xdebug.so}
    [ -f "$XDEBUG_SO" ] || { echo "Xdebug not found at $XDEBUG_SO (set XDEBUG_SO to the path of xdebug.so)." >&2; exit 1; }
    XDEBUG_LOAD="zend_extension=$XDEBUG_SO"
fi
RUNNER=vendor/bin/pest; [ -x "$RUNNER" ] || RUNNER=vendor/bin/paratest
[ -x "$RUNNER" ] || { echo "Missing vendor/bin/pest or vendor/bin/paratest." >&2; exit 1; }

mkdir -p "$OUTPUT/ini"
OUTPUT=$(cd "$OUTPUT" && pwd)
# pcov.enabled=0: PCOV, when PHP loads it, would compete with Xdebug for the coverage.
printf '%s\nxdebug.mode=coverage\npcov.enabled=0\nmemory_limit=-1\n' "$XDEBUG_LOAD" > "$OUTPUT/ini/xdebug.ini"

step() { echo "[$(date +%H:%M:%S)] $*" | tee -a "$OUTPUT/summary.txt"; }
tests_line() { sed 's/\x1b\[[0-9;]*m//g' "$1" | grep -E 'Tests:' | tail -1 | sed 's/^ *//'; }

# Batches of up to $BATCH tests (whole test files), spread by count over $PROCESSES queues; each
# batch is a new process, each queue has its own database; the .cov files are merged at the end.
xdebug_in_batches() {
    local tests_root=$1
    mkdir -p "$OUTPUT/batches" "$OUTPUT/queues"
    rm -f "$OUTPUT/batches"/* "$OUTPUT/queues"/*
    for test_file in $(find "$tests_root" -name '*Test.php' | sort); do
        # Pest tests (it, test, arch) or PHPUnit test* methods; at least one per file.
        echo "$(grep -cE '^\s*(it|test|arch)\(|function test' "$test_file" | awk '{print ($1 > 0) ? $1 : 1}') $test_file"
    done > "$OUTPUT/queues/files.txt"
    python3 - "$OUTPUT/queues" "$PROCESSES" "$BATCH" <<'PY'
import sys
directory, queues, capacity = sys.argv[1], int(sys.argv[2]), int(sys.argv[3])
files = sorted(((int(count), path) for count, path in (line.split() for line in open(f"{directory}/files.txt"))), reverse=True)
batches = []
for count, path in files:
    for batch in batches:
        if batch[0] + count <= capacity:
            batch[0] += count; batch[1].append(path); break
    else:
        batches.append([count, [path]])
batches.sort(key=lambda batch: -batch[0])
loads = [0] * queues
lists = [[] for queue in range(queues)]
for number, (count, paths) in enumerate(batches, start=1):
    emptiest = loads.index(min(loads))
    loads[emptiest] += count
    lists[emptiest].append(f"batch-{number:03d} " + " ".join(paths))
for number, items in enumerate(lists, start=1):
    open(f"{directory}/queue-{number}.txt", "w").write("\n".join(items) + "\n")
PY
    local total; total=$(cat "$OUTPUT/queues"/queue-*.txt | grep -c .)
    step "xdebug in batches: start, $total batches of up to $BATCH tests in $PROCESSES queues"
    local start; start=$(date +%s)
    local queue
    for queue in $(seq 1 "$PROCESSES"); do
        (
            database=${DB_DATABASE:-}
            if [ -n "$database" ]; then
                database="${database}_q${queue}"
                command -v createdb >/dev/null && createdb "$database" 2>/dev/null
            fi
            while read -r name files; do
                [ -z "$name" ] && continue
                batch_start=$(date +%s)
                # Pest takes several paths; PHPUnit, one only: then each file of the batch runs alone.
                if [ "$RUNNER" = vendor/bin/pest ]; then
                    DB_DATABASE=$database php "$RUNNER" -c "$OUTPUT/phpunit.xdebug.xml" --do-not-cache-result --coverage-php="$OUTPUT/batches/$name.cov" $files > "$OUTPUT/batches/$name.log" 2>&1
                    status=$?
                else
                    status=0
                    index=0
                    for file in $files; do
                        index=$((index + 1))
                        DB_DATABASE=$database php vendor/bin/phpunit -c "$OUTPUT/phpunit.xdebug.xml" --do-not-cache-result --coverage-php="$OUTPUT/batches/$name-$index.cov" "$file" >> "$OUTPUT/batches/$name.log" 2>&1 || status=$?
                    done
                fi
                echo "BATCH queue $queue $name exit=$status $(( $(date +%s) - batch_start ))s | $(tests_line "$OUTPUT/batches/$name.log")" >> "$OUTPUT/queues/progress.txt"
            done < "$OUTPUT/queues/queue-$queue.txt"
        ) &
    done
    wait
    step "xdebug in batches: done, $(( $(date +%s) - start ))s | $(grep -c '^BATCH' "$OUTPUT/queues/progress.txt") batches, $(grep -c 'exit=0' "$OUTPUT/queues/progress.txt") with exit 0, $(grep -oE '[0-9]+ failed' "$OUTPUT/queues/progress.txt" | awk '{total+=$1} END {print total+0}') failed tests"
    # php-code-coverage 14 (PHPUnit 13) merges serialized .cov files with its Merger and writes the
    # result in its own format; older versions load each .cov as a CodeCoverage and merge objects.
    php -d memory_limit=-1 -r '
        require "vendor/autoload.php";
        if (class_exists(SebastianBergmann\CodeCoverage\Serialization\Merger::class)) {
            $files = glob($argv[1] . "/batches/*.cov");
            if ($files === []) { fwrite(STDERR, "no batch .cov\n"); exit(1); }
            $merged = new SebastianBergmann\CodeCoverage\Serialization\Merger()->merge($files, false, false, false);
            file_put_contents($argv[1] . "/xdebug.cov", "<?php // phpunit/php-code-coverage serialization format " . SebastianBergmann\CodeCoverage\Serialization\Serializer::SERIALIZATION_FORMAT . PHP_EOL . "return \\unserialize(<<<'"'"'END_OF_COVERAGE_SERIALIZATION'"'"'" . PHP_EOL . serialize($merged) . PHP_EOL . "END_OF_COVERAGE_SERIALIZATION" . PHP_EOL . ");");
            echo "merge: " . count($files) . " batches\n";
            exit(0);
        }
        $merged = null; $count = 0;
        foreach (glob($argv[1] . "/batches/*.cov") as $file) { $coverage = require $file; $count++; if ($merged === null) { $merged = $coverage; continue; } $merged->merge($coverage); unset($coverage); }
        if ($merged === null) { fwrite(STDERR, "no batch .cov\n"); exit(1); }
        new SebastianBergmann\CodeCoverage\Report\PHP()->process($merged, $argv[1] . "/xdebug.cov");
        echo "merge: $count batches\n";
    ' "$OUTPUT" > "$OUTPUT/merge.log" 2>&1
    step "merge exit=$? | $(tail -1 "$OUTPUT/merge.log")"
}

: > "$OUTPUT/summary.txt"
step "project $ROOT, tree: $(git -C "$ROOT" status --short 2>/dev/null | wc -l | tr -d ' ') modified file(s)"

# 1. Sonda, with the <source> of the project's phpunit.xml.
step "sonda: start"
start=$(date +%s)
# XDEBUG_MODE=off: an Xdebug that PHP loads from its conf.d would slow the Sonda side for nothing.
XDEBUG_MODE=off $CAFFEINATE "$SONDA/bin/sonda" test --cov="$OUTPUT/sonda.cov" "$@" > "$OUTPUT/sonda.log" 2>&1
step "sonda: exit=$? $(( $(date +%s) - start ))s | $(tests_line "$OUTPUT/sonda.log") | $(sed 's/\x1b\[[0-9;]*m//g' "$OUTPUT/sonda.log" | grep -E '^Coverage: lines' | tail -1)"

# 2. phpunit.xml with absolute paths and pathCoverage on: --path-coverage does not go through ParaTest,
#    and a config outside the root resolves relative paths from its own directory.
sed -e "s#bootstrap=\"\([^/\"][^\"]*\)\"#bootstrap=\"$ROOT/\1\"#" \
    -e "s#\(<directory[^>]*>\)\([^/]\)#\1$ROOT/\2#" \
    -e "s#\(<file[^>]*>\)\([^/]\)#\1$ROOT/\2#" \
    "$ROOT/phpunit.xml" > "$OUTPUT/phpunit.xdebug.xml"
if ! grep -q '<coverage' "$OUTPUT/phpunit.xdebug.xml"; then
    sed 's#</source>#</source>\n  <coverage pathCoverage="true"/>#' "$OUTPUT/phpunit.xdebug.xml" > "$OUTPUT/phpunit.tmp" && mv "$OUTPUT/phpunit.tmp" "$OUTPUT/phpunit.xdebug.xml"
elif ! grep -q 'pathCoverage=' "$OUTPUT/phpunit.xdebug.xml"; then
    sed 's#<coverage#<coverage pathCoverage="true"#' "$OUTPUT/phpunit.xdebug.xml" > "$OUTPUT/phpunit.tmp" && mv "$OUTPUT/phpunit.tmp" "$OUTPUT/phpunit.xdebug.xml"
fi

# 3. Xdebug in the workers via PHP_INI_SCAN_DIR (the -d option does not reach child processes). The
#    leading ":" keeps PHP's own scan directory, so the extensions of its conf.d still load (Debian,
#    Alpine and Docker builds load dom, tokenizer and pdo_* from there); this script's directory only
#    adds Xdebug and turns PCOV off.
export PHP_INI_SCAN_DIR=":$OUTPUT/ini" XDEBUG_MODE=coverage LARAVEL_PARALLEL_TESTING=1
if [ "$BATCH" -gt 0 ]; then
    # The tests directory is the first runner argument when it is a directory; the others do not reach the batches.
    tests_root=tests; [ $# -gt 0 ] && [ -d "$1" ] && tests_root=$1
    xdebug_in_batches "$tests_root"
else
    step "xdebug: start, $PROCESSES workers"
    start=$(date +%s)
    # Pest needs --parallel to hand the run to ParaTest; ParaTest itself does not know the option.
    PARALLEL=""; [ "$RUNNER" = vendor/bin/pest ] && PARALLEL="--parallel"
    $CAFFEINATE php "$RUNNER" $PARALLEL --processes="$PROCESSES" -c "$OUTPUT/phpunit.xdebug.xml" --coverage-php="$OUTPUT/xdebug.cov" "$@" > "$OUTPUT/xdebug.log" 2>&1
    step "xdebug: exit=$? $(( $(date +%s) - start ))s | $(tests_line "$OUTPUT/xdebug.log")"
fi
unset PHP_INI_SCAN_DIR XDEBUG_MODE LARAVEL_PARALLEL_TESTING

# 4. Comparison line by line and method by method.
[ -f "$OUTPUT/xdebug.cov" ] || { step "xdebug.cov was not written: see $OUTPUT/xdebug.log"; exit 1; }
php -d memory_limit=-1 "$SONDA/tools/compare.php" "$OUTPUT/xdebug.cov" "$OUTPUT/sonda.cov" -v > "$OUTPUT/compare.txt" 2>&1
step "compare: exit=$?"
grep -E 'LINES|only|hit,|BRANCH|METHOD|SOUNDNESS' "$OUTPUT/compare.txt" | tee -a "$OUTPUT/summary.txt"
step "done"
