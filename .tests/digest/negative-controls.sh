#!/usr/bin/env bash
# Each control breaks one fact the digest suite relies on and requires the matching assertion to FAIL,
# then re-seeds and requires it to pass again. Product code is never changed.
set -uo pipefail
ROOT=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)
SITE=/var/www/sites/ssp-changelog-emails/tests-pass-digest
EVID="$ROOT/.data/evidence/digest-negative"
mkdir -p "$EVID"
wpx() { wp --path="$SITE" "$@"; }
bad=0
expect() { local name=$1 want=$2; shift 2; local got=0; "$@" > "$EVID/$name.log" 2>&1 || got=$?; [[ $got -ne 0 ]] && got=1; printf '%s expected=%s actual=%s\n' "$name" "$want" "$got"; [[ $got == "$want" ]] || bad=$((bad+1)); }

# 1. A pass line whose renewal_date has passed is not a current pass: day 2 must no longer queue all three.
wpx eval-file "$ROOT/.tests/digest/seed.php" > "$EVID/seed-1.log" 2>&1
wpx eval '$f=get_option("digest_fixture_ids"); foreach($f["orders"] as $oid){$o=wc_get_order($oid); if((int)$o->get_customer_id()!==$f["users"]["pass_direct"])continue; foreach($o->get_items() as $i){ if((int)$i->get_variation_id()===$f["variations"]["pass_yearly"]){ $i->update_meta_data("renewal_date", gmdate("Y-m-d", strtotime("-1 day"))); $i->save(); } } }'
wpx eval-file "$ROOT/.tests/digest/01-digest.php" day1 > "$EVID/lapsed-day1.log" 2>&1
expect lapsed-pass-not-in-digest 1 wpx eval-file "$ROOT/.tests/digest/01-digest.php" day2

# 2. Without an Active digest record the per-plugin email must still reach the pass holder.
wpx eval-file "$ROOT/.tests/digest/seed.php" > "$EVID/seed-2.log" 2>&1
wpx eval-file "$ROOT/.tests/digest/02-per-plugin.php" none > "$EVID/none.log" 2>&1
wpx eval-file "$ROOT/.tests/digest/02-per-plugin.php" paused > "$EVID/paused.log" 2>&1
expect paused-digest-does-not-replace 1 wpx eval-file "$ROOT/.tests/digest/02-per-plugin.php" active

# Restored: the real sequence passes.
wpx eval-file "$ROOT/.tests/digest/seed.php" > "$EVID/seed-3.log" 2>&1
wpx eval-file "$ROOT/.tests/digest/01-digest.php" day1 > "$EVID/restored-day1.log" 2>&1
expect restored-digest 0 wpx eval-file "$ROOT/.tests/digest/01-digest.php" day2
exit "$bad"
