# Changelog Emails regression tests

Run from this repository:

```bash
bash .tests/run-tests.sh
```

First install the owned browser dependency with `npm ci --prefix .tests/fleet/browser`. The native runner provisions and retains `http://tests-feature-regressions.ssp-changelog-emails.localhost:8081`, using this exact checkout. Shared tools resolve from `SUPERSPEEDY_WORKSPACE` or `$HOME/dev/super-speedy`, not the grouped repository's parent. The real WP shim pins its dedicated path last and refuses absent/mismatched environment; browser entry checks path, URL and real plugin checkout before navigation.

Dependencies are frozen copies of SSE 0766cf7 (settings f81447db), Renewals ce485a0e and Licensing 833addab, plus real installed WooCommerce 10.5.3 and Product Bundles 8.5.8. HPOS is enabled and asserted; coming-soon modes are off. Missing dependencies fail setup. The MU fixture blocks external HTTP and locally captures all mail; SSE is log_only. The one transport-failure case temporarily uses redirect to an example.invalid address and the local mail capture returns failure, then restores log_only for actual retry draining.

Both original callback contract checks run first. Their assertions remain lower-level evidence, not genuine ownership E2E; the baseline fixture's own assets override the site assets only in that process. Five new PHP groups reset named synthetic fixtures on entry and drive real discovery, WooCommerce/Renewals ownership, exact audience recipient IDs, support preview/run/queue/drain, independent baselines, fresh-process scheduled pause/resume and readme rendering. Runtime output stays in `.data/evidence/`. The final content preview is served by the retained native site and inspected by real Chromium at 1440/390 widths with visible-list/CTA, escaping, geometry, overflow and keyboard-focus assertions.

Group `06-pass-entitlement` (1.9.1) adds one customer with an expired direct Fleet release licence and a pass bought last month that licenses it only through a `group` rule in the fixture `license-config.json` (not a Product Bundle, so no ownership row). It must be excluded from every expired band and included in `active_licence`, through the real ssp-licensing `wpi_license_summary()` walk.

Run `bash .tests/negative-controls.sh` after the main suite. It moves one synthetic renewal date into a different audience band through the real ingestion path, requires the exact-recipient assertions to fail, resets on entry and requires restored pass. It then hides the rendered email list in the real browser, requires visibility failure, and requires restored pass. No product file changes or mail leaves the fixture. Tests never tear down their sites. Concurrent runs on this one fixture are forbidden.

For a selected PHP group: source `.tests/fleet/site.sh`, run `wp eval-file "$CHANGELOG_ROOT/.tests/fleet/seed.php"`, then `wp eval-file "$CHANGELOG_ROOT/.tests/fleet/03-lifecycle.php"` (substitute the desired group). Do not skip the entry reset: legacy baseline advancement examines all actual support records for that product.

Current SSE support sending uses synchronous fan-out and scheduled pause/resume, with no separate cancellable support-job API. Tests exercise those actual controls and do not invent cancellation. Fan-out completion advances the Changelog baseline when recipients are queued; mail delivery failure and retries happen later. No-owners and content-fault states retain the pending baseline; legitimate all-skipped recipients complete it.

## Early access lifecycle emails

```bash
bash .tests/early-access/run.sh
```

Runs on the retained store copy http://journey-early-access.ssp-licensing.localhost:8081 (ssp-licensing's parallel-dev site), with this checkout symlinked in and the test-only mu-plugin `.tests/early-access/mu/sspce-ea-test.php`, which stands in for ssp-licensing 1.38.0's `ssp_ea_stage_changed` / `ssp_ea_release_updated` until that version is installed and points `{slug}.json` at `sspce-ea-assets/`. Each step is a fresh wp-cli process; sends come from the real `sspce_ea_run` cron event, the scheduled `sse_support_email_check` and the queue drain, and are asserted from the site's captured mail (`journey-mail/`). The walk: requested, built (build-ready email), testing (none), released with the update server behind (none), update server caught up (released email), neither email carrying an unsubscribe link (both transactional since 1.7.1), an unsubscribe from all email through the global link, a second build (still sent: transactional), a hard bounce, a third build (refused), then four builds of one release before any run (one email, for the newest). The testers own no product and have no Super Speedy Emails subscriber row on the way in (1.6.8: the types supply their own recipients, which needs Super Speedy Emails 1.44.3). The default walk creates releases as ssp-licensing 1.38.0 does (`_ssp_ea_requested_by`, `_ssp_ea_plugin`, an uninformative `build.zip`, a second grantee who must get build-ready but not released); `SSPCE_RELEASE=legacy` creates them as before 1.38.0 (no meta, `<slug>-<version>.zip`, one grantee) to cover the fallbacks. The walk fails if either plugin logs a warning to the site's `debug.log` while it runs. The run resets its fixtures on entry and ends by setting the shared site back to Log-only with sending paused. `SSPCE_SSE` names the Super Speedy Emails checkout to link (default the canonical one; the walk needs 1.49.1 or later). Negative controls: `SSPCE_NEGATIVE=server-ahead` and `SSPCE_NEGATIVE=no-bounce` must each print "NEGATIVE CONTROL OK". Log: `.data/evidence/early-access/run.log` (`early-access-legacy/` for the legacy walk).

## Pass digest and pass expired emails

```bash
bash .tests/digest/run.sh
bash .tests/digest/negative-controls.sh
```

Runs on its own retained site, http://tests-pass-digest.ssp-changelog-emails.localhost:8081 (kept with `keep-site.sh`), provisioned by `.tests/digest/setup.sh` with this checkout and the CANONICAL Super Speedy Emails, ssp-product-renewals and ssp-licensing checkouts (the digest needs Super Speedy Emails 1.44.3's type-supplied recipients, which the fleet suite's frozen 1.19.36 lacks), plus WooCommerce and Product Bundles copied from the main install. HPOS on, log-only, mail captured to `digest-mail.jsonl`, external HTTP blocked by `.tests/digest/mu/sspce-digest-test.php`.

`seed.php` resets on entry to each case file: three plugins (`digest-alpha`, `-beta`, `-gamma`), a yearly pass on a `universal` rule excluding gamma and a lifetime collection on a `group` rule (neither a Product Bundle, as on live), and six customers bought through real orders with Renewals stamping: current pass, current pass plus an expired direct alpha licence, collection, direct-only, a pass that lapsed 2 months ago and one that lapsed 8 months ago (plus an expired direct alpha licence). Every "day" is its own wp-cli process, as the daily check is its own request; "a day passes" moves the record's log rows back 25 hours.

- `01-digest`: audience, first-sight tracks (no backlog), sections per release, preview writes nothing, same-day repeat, uncovered plugin never shown, two plugins in one email.
- `02-per-plugin`: no digest, paused digest and Active digest against `all`, `active_licence` and `expired_over_6_months` per-plugin records.
- `03-pass-expired`: the two bands, content since the lapse, the renewal link, same-day repeat.

Negative controls: a pass line whose `renewal_date` has passed must drop out of the digest, and a paused digest must not take pass holders out of per-plugin emails; each must make its assertion fail, then a restored run must pass. Logs: `.data/evidence/digest/`, `.data/evidence/digest-negative/`.
