#!/usr/bin/env bash
# Runs every test against a throwaway WordPress and exits non-zero when one fails.
#
#   bash tests/run.sh <path-to-wordpress>
#
# tests/ci-setup.sh builds such an install. PHP=/path/to/php picks the version.
set -u

wp="${1:?usage: tests/run.sh <path-to-wordpress>}"
tests="$(cd "$(dirname "$0")" && pwd)"
failed=""

for test in "$tests"/*.php; do
	name="$(basename "$test")"
	echo "== $name"
	"${PHP:-php}" "$test" "$wp" || failed="$failed $name"
done

# Shown and not counted: WordPress and other plugins log here too.
if [ -s "$wp/wp-content/debug.log" ]; then
	echo "== debug.log, last lines"
	tail -n 20 "$wp/wp-content/debug.log"
fi

if [ -n "$failed" ]; then
	echo "Failed:$failed"
	exit 1
fi

echo "Every test passed"
