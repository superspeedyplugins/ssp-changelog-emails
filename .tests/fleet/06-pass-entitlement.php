<?php
/**
 * A pass holder is not an expired owner (plan .docs/2026-12-02-expired-audience-ignores-pass-entitlement.md).
 *
 * Live, 2 December 2026: users 5688, 9126, 7054 and 9240 bought the All Access Pass or the
 * 2026 Lifetime Plugin Pack, whose entitlement exists only as a license-config.json rule, yet
 * kept receiving "since your licence expired" changelog emails because an old direct row for
 * the plugin carried an expired renewal_date.
 *
 * Fixture, reset on entry after seed.php: one customer with an expired direct Fleet release
 * licence (yearly variation bought 25 months ago, so renewal_date 13 months ago, stamped by the
 * real Renewals checkout) and a pass bought last month. The pass is a plain WooCommerce product,
 * NOT a Product Bundle, so it creates no ownership row for Fleet release, exactly as live. Its
 * entitlement is a `group` rule in the fixture license-config.json that ssp-licensing reads.
 */
require __DIR__ . "/bootstrap.php";
$f = fx();

// --- fixture -------------------------------------------------------------------------
$pass = new WC_Product_Simple();
$pass->set_name("Fleet pass");
$pass->set_slug("fleet-pass");
$pass->set_status("publish");
$pass->set_regular_price("100");
$pass->update_meta_data("renewal_required", "yes");
$pass_id = $pass->save();
$f["products"]["pass"] = $pass_id;

$config = json_decode((string) file_get_contents(SSP_LICENSE_CONFIG_PATH), true);
$config["rules"][] = [
    "type" => "group",
    "plugins" => ["fleet-release"],
    "products" => [
        (string) $pass_id => [
            "licensecount" => 1,
            "islifetime" => false,
            "ismonthly" => false,
        ],
    ],
];
file_put_contents(SSP_LICENSE_CONFIG_PATH, wp_json_encode($config));
touch(SSP_LICENSE_CONFIG_PATH, time());

$email = "fleet-changelog-pass@example.invalid";
$uid = wp_create_user("fleet-changelog-pass", "FleetSynthetic-2026!", $email);
if (is_wp_error($uid)) {
    throw new Exception($uid->get_error_message());
}
$f["users"]["pass"] = $uid;
$order = function ($product, $date) use (&$f, $uid, $email) {
    $o = wc_create_order(["customer_id" => $uid]);
    $o->set_billing_email($email);
    $o->set_date_created(strtotime($date));
    $o->add_product(wc_get_product($product), 1);
    $o->calculate_totals();
    $o->save();
    do_action("woocommerce_checkout_order_processed", $o->get_id(), [], $o);
    $o = wc_get_order($o->get_id());
    $o->set_status("completed");
    $o->set_date_completed(strtotime($date));
    $o->save();
    SSE_Product_Owners::rebuild_for_order($o->get_id());
    $f["orders"][] = $o->get_id();
};
$order($f["variations"]["yearly"], "-25 months");
$order($pass_id, "-1 month");
$f["subs"]["pass"] = (int) SSE_Subscribers::get_by_email($email)->id;
// Recorded so the next seed.php removes it on entry, like every other fleet fixture.
update_option("fleet_changelog_ids", $f);
$sub = $f["subs"]["pass"];

// --- preconditions: the fixture is the live shape --------------------------------------
$rows = SSE_Product_Owners::rows_for_subscribers([$sub], [$f["products"]["main"]]);
$meta = SSE_Product_Owners::owner_meta_for(wp_list_pluck($rows, "owner_id"));
eq(1, count($rows), "pass holder has exactly one ownership row for Fleet release (the direct one)");
eq(
    gmdate("Y-m-d", strtotime("-13 months")),
    $meta[(int) $rows[0]->owner_id]["renewal_date"] ?? null,
    "direct row carries an expired renewal_date from the real Renewals checkout",
);
eq([], SSE_Bundles::components_of($pass_id), "the pass is not a Product Bundle, as on live");
$pass_items = wc_get_order(end($f["orders"]))->get_items();
eq(
    gmdate("Y-m-d", strtotime("-1 month +1 year")),
    (string) reset($pass_items)->get_meta("renewal_date"),
    "pass line stamped with its future expiry by the real Renewals checkout",
);
$summary = wpi_license_summary($uid, "fleet-release");
ck(
    is_array($summary) && $summary["count"] > 0,
    "ssp-licensing says the pass licenses fleet-release",
    $summary,
);

// --- the defect ------------------------------------------------------------------------
foreach (
    [
        "expired_over_6_months" => false,
        "expired_over_12_months" => false,
        "expired_6_to_12_months" => false,
        "expired_within_6_months" => false,
        "active_licence" => true,
        "all" => true,
    ]
    as $scope => $included
) {
    $id = rule("pass-" . $scope, $scope);
    eq(
        $included,
        in_array($sub, plan_ids($id), true),
        "pass holder " . ($included ? "included in " : "excluded from ") . $scope,
    );
}

// The fix must not hide anyone else: the seeded expired owners stay in their bands.
$id = rule("pass-control", "expired_over_6_months");
$want = array_map(fn($k) => $f["subs"][$k], ["six", "twelve", "thirteen"]);
sort($want);
eq($want, plan_ids($id), "seeded expired_over_6_months audience unchanged");
done();
