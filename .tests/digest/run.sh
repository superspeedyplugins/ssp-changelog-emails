#!/usr/bin/env bash
# Pass digest and pass expired emails, end to end on
# http://tests-pass-digest.ssp-changelog-emails.localhost:8081 (retained; reset on entry, never torn down).
set -uo pipefail
ROOT=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)
SITE=/var/www/sites/ssp-changelog-emails/tests-pass-digest
EVID="$ROOT/.data/evidence/digest"
mkdir -p "$EVID"
bash "$ROOT/.tests/digest/setup.sh" || exit 2
status=0
cases=(
	"01-digest day1" "01-digest day2" "01-digest day2-again" "01-digest day3" "01-digest day4"
	"02-per-plugin none" "02-per-plugin paused" "02-per-plugin activate" "02-per-plugin active"
	"03-pass-expired day1" "03-pass-expired day2" "03-pass-expired day2-again"
)
seeded=""
for entry in "${cases[@]}"; do
	read -r c step <<<"$entry"
	if [[ "$seeded" != "$c" ]]; then
		# Reset on entry to every case file, never at the end.
		wp --path="$SITE" eval-file "$ROOT/.tests/digest/seed.php" > "$EVID/seed-$c.log" 2>&1 || { cat "$EVID/seed-$c.log"; status=1; }
		seeded=$c
	fi
	echo "== $c $step"
	wp --path="$SITE" eval-file "$ROOT/.tests/digest/$c.php" "$step" > "$EVID/$c-$step.log" 2>&1 || status=1
	cat "$EVID/$c-$step.log"
done
exit "$status"
