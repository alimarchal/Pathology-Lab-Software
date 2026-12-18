#!/usr/bin/env sh
# Rewrites docs/migration-baseline.txt: the list of migrations that shipped in the last release.
# Run it when you cut a release (bin/make-release.sh does), and commit the result.
# Rule it feeds (tests/Feature/Ops/MigrationOrderTest.php): a NEW migration must sort AFTER the newest baseline entry, because installations run
# only the migrations they have not run yet, in file-name order. See docs/upgrade.md.
set -eu
cd "$(dirname "$0")/.."
LC_ALL=C ls database/migrations | grep '\.php$' | LC_ALL=C sort > docs/migration-baseline.txt
echo "docs/migration-baseline.txt: $(wc -l < docs/migration-baseline.txt) migrations, newest $(tail -n 1 docs/migration-baseline.txt)"
