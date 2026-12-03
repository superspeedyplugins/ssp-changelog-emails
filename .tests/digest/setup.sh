#!/usr/bin/env bash
# Pass digest and pass expired emails: provision the retained site
# http://tests-pass-digest.ssp-changelog-emails.localhost:8081 (parallel-dev; never torn down).
# Dependencies are the CANONICAL checkouts (current code, as live), not frozen copies: the digest needs
# Super Speedy Emails 1.44.3+ (type-supplied recipients), which the fleet suite's frozen 1.19.36 lacks.
set -euo pipefail
ROOT=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)
source "${SUPERSPEEDY_WORKSPACE:-$HOME/dev/super-speedy}/tools/parallel-dev/bin/lib.sh"
SITE=/var/www/sites/ssp-changelog-emails/tests-pass-digest
[[ -f "$SITE/wp-config.php" ]] || PATH=${PATH#*:} bash "$WORKSPACE/tools/parallel-dev/bin/create-site.sh" ssp-changelog-emails tests-pass-digest >/dev/null
case "$(cd "$SITE" && pwd -P)" in /var/www/sites/*|/mnt/wsl/sites/*) ;; *) pd_die "refusing a site outside the parallel-dev tree";; esac
P="$SITE/wp-content/plugins"
ln -sfn "$ROOT" "$P/ssp-changelog-emails"
ln -sfn "${SSPCE_SSE:-$WORKSPACE/super-speedy-emails}" "$P/super-speedy-emails"
ln -sfn "${SSPCE_SSPR:-$WORKSPACE/superspeedyplugins.com/ssp-product-renewals}" "$P/ssp-product-renewals"
ln -sfn "${SSPCE_SSPL:-$WORKSPACE/superspeedyplugins.com/ssp-licensing}" "$P/ssp-licensing"
for slug in woocommerce woocommerce-product-bundles; do [[ -d "$P/$slug" ]] || cp -a "$MAIN_SITE/wp-content/plugins/$slug" "$P/$slug"; done
mkdir -p "$SITE/wp-content/mu-plugins"
ln -sfn "$ROOT/.tests/digest/mu/sspce-digest-test.php" "$SITE/wp-content/mu-plugins/sspce-digest-test.php"
wpx() { wp --path="$SITE" "$@"; }
wpx plugin activate woocommerce >/dev/null
wpx option update woocommerce_custom_orders_table_enabled yes >/dev/null
wpx option update woocommerce_coming_soon no >/dev/null
wpx option update woocommerce_store_pages_only no >/dev/null
wpx option update sse_test_mode log_only >/dev/null
wpx plugin activate woocommerce-product-bundles super-speedy-emails ssp-product-renewals ssp-licensing ssp-changelog-emails >/dev/null
wpx eval 'if(!\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()||!function_exists("wpi_license_summary")||!method_exists("SSE_Support_Types","has_own_recipients"))throw new Exception("Missing real dependencies or HPOS");echo "Site: ".home_url()."\nWC ".WC_VERSION."; SSE ".SSE_VERSION."; HPOS yes; send mode ".SSE_Sender::current_mode()."\n";'
