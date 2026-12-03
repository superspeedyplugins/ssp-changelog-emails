#!/usr/bin/env bash
# Early access lifecycle emails, end to end on the store copy
# http://journey-early-access.ssp-licensing.localhost:8081 (parallel-dev, retained, never torn down).
# Every step is its own wp-cli process; sends come from the real cron events and the real queue
# drain, and are asserted from the site's captured mail folder (journey-mail/).
set -uo pipefail
ROOT=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)
SITE=/var/www/sites/ssp-licensing/journey-early-access
URL=http://journey-early-access.ssp-licensing.localhost:8081
[[ -f "$SITE/wp-config.php" ]] || { echo "FAIL: $SITE is not a WordPress site"; exit 2; }
case "$(cd "$SITE" && pwd -P)" in /var/www/sites/*|/mnt/wsl/sites/*) ;; *) echo "FAIL: refusing a site outside the parallel-dev tree"; exit 2;; esac
STEP="$ROOT/.tests/early-access/step.php"
EVID="$ROOT/.data/evidence/early-access${SSPCE_RELEASE:+-$SSPCE_RELEASE}"
mkdir -p "$EVID"
echo "Site: $URL  ($SITE)"
echo "Plugin: $ROOT"
echo "Release shape: ${SSPCE_RELEASE:-1.38.0} (SSPCE_RELEASE=legacy for a release created before ssp-licensing 1.38.0)"

wpx() { wp --path="$SITE" "$@"; }

# Setup: this checkout on the site, plus the test-only mu-plugin (1.38.0 stand-in + assets dir).
ln -sfn "$ROOT" "$SITE/wp-content/plugins/ssp-changelog-emails"
# ssp-licensing: the canonical checkout unless SSPCE_SSPL names another (a branch worktree).
SSPL=${SSPCE_SSPL:-$(cd "$ROOT/../.." && pwd)/superspeedyplugins.com/ssp-licensing}
[[ -f "$SSPL/ssp-licensing.php" ]] || { echo "FAIL: no ssp-licensing at $SSPL"; exit 2; }
ln -sfn "$SSPL" "$SITE/wp-content/plugins/ssp-licensing"
echo "ssp-licensing: $SSPL"
# super-speedy-emails: the canonical checkout unless SSPCE_SSE names another (a branch worktree).
SSE=${SSPCE_SSE:-$(cd "$ROOT/../.." && pwd)/super-speedy-emails}
[[ -f "$SSE/super-speedy-emails.php" ]] || { echo "FAIL: no super-speedy-emails at $SSE"; exit 2; }
ln -sfn "$SSE" "$SITE/wp-content/plugins/super-speedy-emails"
echo "super-speedy-emails: $SSE"
ln -sfn "$ROOT/.tests/early-access/mu/sspce-ea-test.php" "$SITE/wp-content/mu-plugins/sspce-ea-test.php"
wpx plugin activate ssp-changelog-emails >/dev/null || { echo "FAIL: activate"; exit 1; }

status=0
step() { wpx eval-file "$STEP" "$@" 2>&1 | tee -a "$EVID/run.log"; return "${PIPESTATUS[0]}"; }
must() { step "$@" || { status=1; echo "(stopping: step $1 failed)"; finish; exit 1; }; }
runs() { # the real events: the type's event run, then the queue drain
	wpx cron event run sspce_ea_run >>"$EVID/run.log" 2>&1 || true
	wpx eval 'do_action( "sse_drain_email_queue" );' >>"$EVID/run.log" 2>&1 || true
}
finish() { step finish || status=1; }
: >"$EVID/run.log"
# The site logs PHP warnings to its debug.log, not to wp-cli's output: note where it ends now.
DEBUG_LOG="$SITE/wp-content/debug.log"
debug_from=$(( $(stat -c %s "$DEBUG_LOG" 2>/dev/null || echo 0) + 1 ))

must reset
must seed
must requested
runs
must expect-none
must built
runs
must expect-build-ready
must testing
runs
must expect-none
# A tester granted after the release reached testing (live: release 1697311, 30 November 2026).
must late-grant
runs
must expect-late-grant
# A queued run lost to the core cron race (live: release 1697279): only the hourly catch-up runs.
must lost-run
wpx cron event run sspce_ea_catchup >>"$EVID/run.log" 2>&1 || echo "(no sspce_ea_catchup event to run)" | tee -a "$EVID/run.log"
wpx eval 'do_action( "sse_drain_email_queue" );' >>"$EVID/run.log" 2>&1 || true
must expect-catchup
if [[ ${SSPCE_NEGATIVE:-} == server-ahead ]]; then
	# Negative control: the update server already has the version, so the released email must go
	# at once and the "nothing until the update server has it" assertion must FAIL.
	must update-server
	must released
	runs
	if step expect-none; then echo "NEGATIVE CONTROL FAILED: expect-none passed with the update server ahead"; finish; exit 1; fi
	echo "NEGATIVE CONTROL OK: expect-none failed as intended"; finish; exit 0
fi
must released
runs
must expect-none
must update-server
# Catch-up: the scheduled hourly check (record schedule = this hour), not the event run.
wpx eval 'do_action( "sse_support_email_check" );' >>"$EVID/run.log" 2>&1 || true
wpx eval 'do_action( "sse_drain_email_queue" );' >>"$EVID/run.log" 2>&1 || true
must expect-released
unsub=$(wpx eval-file "$STEP" unsub-url 2>/dev/null)
[[ "$unsub" == http* ]] || { echo "FAIL: no unsubscribe URL"; finish; exit 1; }
code=$(curl -s -o "$EVID/unsubscribe.html" -w '%{http_code}' "$unsub")
echo "Unsubscribe (all email) GET: HTTP $code" | tee -a "$EVID/run.log"
must expect-unsubscribed
# Transactional (1.7.1): the build they asked for still reaches them after an unsubscribe.
must second-build
runs
must expect-second-build-ready
if [[ ${SSPCE_NEGATIVE:-} == no-bounce ]]; then
	# Negative control: without the bounce, the third build's email must arrive and the
	# "refused for a bounced address" assertion must FAIL.
	must third-build
	runs
	if step expect-refused; then echo "NEGATIVE CONTROL FAILED: expect-refused passed without a bounce"; finish; exit 1; fi
	echo "NEGATIVE CONTROL OK: expect-refused failed as intended"; finish; exit 0
fi
# A hard bounce still stops it.
must bounce
must third-build
runs
must expect-refused
# A backlog of builds of one release sends only the newest (live, 2 December 2026).
must clear-bounce
# Nothing schedules an event run for release c's build: the hourly catch-up is what sends it.
wpx cron event run sspce_ea_catchup >>"$EVID/run.log" 2>&1 || true
wpx eval 'do_action( "sse_drain_email_queue" );' >>"$EVID/run.log" 2>&1 || true
must rapid-builds
for _ in 1 2 3 4; do runs; done
must expect-newest-only
# A beta build still due when the customer release overtakes it (live: release 1697315, 3 December 2026).
must beta-build
if [[ ${SSPCE_NEGATIVE:-} == feed-behind ]]; then
	# Negative control: the update server stays behind the beta's base, so the build-ready email
	# must go and the "no email for an overtaken beta" assertion must FAIL.
	runs
	if step expect-build-superseded; then echo "NEGATIVE CONTROL FAILED: expect-build-superseded passed with the update server behind the beta"; finish; exit 1; fi
	echo "NEGATIVE CONTROL OK: expect-build-superseded failed as intended"; finish; exit 0
fi
must customer-release
runs
must expect-build-superseded
# The testers own nothing, and the engine reaches them through the type's recipients callback:
# nothing this plugin or the engine logged during the walk may warn (1.6.7 warned that each tester
# was outside the audience).
tail -c "+$debug_from" "$DEBUG_LOG" 2>/dev/null > "$EVID/debug-during-walk.log"
if grep -E "ssp-changelog-emails|super-speedy-emails|sspce|SSE_" "$EVID/debug-during-walk.log" | grep -E "Warning|Fatal|Notice|Deprecated|doing_it_wrong|owns none"; then
	echo "FAIL: warnings from Changelog Emails or Super Speedy Emails during the walk ($EVID/debug-during-walk.log)"; status=1
else
	echo "PASS: no warnings from Changelog Emails or Super Speedy Emails during the walk"
fi
finish
[[ $status == 0 ]] && echo "ALL PASS" || echo "FAILED"
exit "$status"
