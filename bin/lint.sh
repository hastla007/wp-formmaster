#!/usr/bin/env bash
# PHP syntax check of all shipped and test PHP files (P1-02, P6-18).
# Compile-time deprecations (e.g. reserved words as constant names in PHP 8.6) fail the check too.
set -euo pipefail
cd "$(dirname "$0")/.."
status=0
while IFS= read -r -d '' file; do
	if ! out=$(php -d error_reporting=-1 -d display_errors=1 -l "$file" 2>&1) || grep -q 'Deprecated:' <<<"$out"; then
		echo "$out"
		status=1
	fi
done < <(find . -name '*.php' -not -path './vendor/*' -not -path './node_modules/*' -not -path './build/*' -print0)
[ $status -eq 0 ] && echo "PHP lint OK"
exit $status
