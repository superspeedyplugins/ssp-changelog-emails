<?php
/**
 * Reset on entry, then build the digest fixtures. Nothing is torn down at the end of a run.
 *
 * Plugins: digest-alpha, digest-beta, digest-gamma (variable products, yearly and lifetime variations,
 * one `plugin` rule each). Passes, licensed only by license-config.json rules and NOT Product Bundles,
 * so they create no ownership row for the plugins they cover, exactly as live:
 *   - Digest All Access (yearly variation): `universal`, excluding digest-gamma.
 *   - Digest Lifetime Collection (simple, lifetime): `group` of alpha and beta.
 */
require __DIR__ . '/lib.php';
global $wpdb;

// --- reset on entry ---------------------------------------------------------------------------
foreach ( SSE_Support_Rules::get_all() as $r ) {
	if ( str_starts_with( $r->name, 'digest-' ) ) {
		SSE_Support_Rules::delete( $r->id );
	}
}
$old = fx() ?: array();
foreach ( $old['orders'] ?? array() as $id ) {
	( $o = wc_get_order( $id ) ) && $o->delete( true );
}
foreach ( array_merge( $old['variations'] ?? array(), $old['products'] ?? array() ) as $id ) {
	( $p = wc_get_product( $id ) ) && $p->delete( true );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
foreach ( $old['users'] ?? array() as $id ) {
	wp_delete_user( $id );
}
foreach ( $old['subs'] ?? array() as $id ) {
	foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}sse_email_log WHERE subscriber_id=%d", $id ) ) as $lid ) {
		$wpdb->delete( $wpdb->prefix . 'sse_email_queue', array( 'email_log_id' => $lid ) );
		$wpdb->delete( $wpdb->prefix . 'sse_email_log', array( 'id' => $lid ) );
	}
	SSE_Subscribers::delete( $id );
}
@unlink( ABSPATH . 'digest-mail.jsonl' );
delete_transient( SSP_Changelog_Emails::MAP_TRANSIENT );

// --- products ---------------------------------------------------------------------------------
$f = array( 'products' => array(), 'variations' => array(), 'users' => array(), 'orders' => array(), 'subs' => array() );
$plugins = array( 'alpha' => 'digest-alpha', 'beta' => 'digest-beta', 'gamma' => 'digest-gamma' );
$rules   = array();
wp_mkdir_p( assets_dir() );
foreach ( $plugins as $key => $slug ) {
	$p = new WC_Product_Variable();
	$p->set_name( 'Digest ' . ucfirst( $key ) );
	$p->set_slug( $slug );
	$p->set_status( 'publish' );
	$f['products'][ $key ] = $p->save();
	foreach ( array( 'yearly' => 'yes', 'lifetime' => 'no' ) as $term => $renew ) {
		$v = new WC_Product_Variation();
		$v->set_parent_id( $f['products'][ $key ] );
		$v->set_regular_price( '10' );
		$v->set_status( 'publish' );
		$v->update_meta_data( 'renewal_required', $renew );
		$f['variations'][ $key . '_' . $term ] = $v->save();
	}
	$rules[] = array(
		'type'     => 'plugin',
		'plugin'   => $slug,
		'products' => array(
			(string) $f['variations'][ $key . '_yearly' ]   => array( 'licensecount' => 1, 'islifetime' => false, 'ismonthly' => false ),
			(string) $f['variations'][ $key . '_lifetime' ] => array( 'licensecount' => 1, 'islifetime' => true, 'ismonthly' => false ),
		),
	);
	wp_mkdir_p( assets_dir() . '/' . $slug );
	file_put_contents( assets_dir() . '/' . $slug . '.json', wp_json_encode( array( 'version' => '1.0.0' ) ) );
	file_put_contents( assets_dir() . '/' . $slug . '/readme.txt', "=== Digest " . ucfirst( $key ) . " ===\n\n== Changelog ==\n\n= 1.0.0 (1st January 2025) =\n* First release\n" );
}

$pass = new WC_Product_Variable();
$pass->set_name( 'Digest All Access' );
$pass->set_slug( 'digest-all-access' );
$pass->set_status( 'publish' );
$f['products']['pass'] = $pass->save();
$v = new WC_Product_Variation();
$v->set_parent_id( $f['products']['pass'] );
$v->set_regular_price( '100' );
$v->set_status( 'publish' );
$v->update_meta_data( 'renewal_required', 'yes' );
$f['variations']['pass_yearly'] = $v->save();

$coll = new WC_Product_Simple();
$coll->set_name( 'Digest Lifetime Collection' );
$coll->set_slug( 'digest-lifetime-collection' );
$coll->set_status( 'publish' );
$coll->set_regular_price( '500' );
$coll->update_meta_data( 'renewal_required', 'no' );
$f['products']['collection'] = $coll->save();

$rules[] = array(
	'type'            => 'universal',
	'exclude_plugins' => array( 'digest-gamma' ),
	'products'        => array( (string) $f['variations']['pass_yearly'] => array( 'licensecount' => 1, 'islifetime' => false, 'ismonthly' => false ) ),
);
$rules[] = array(
	'type'       => 'group',
	'collection' => true,
	'plugins'    => array( 'digest-alpha', 'digest-beta' ),
	'products'   => array( (string) $f['products']['collection'] => array( 'licensecount' => 25, 'islifetime' => true, 'ismonthly' => false ) ),
);
file_put_contents( SSP_LICENSE_CONFIG_PATH, wp_json_encode( array(
	'plugin_aliases' => array(),
	'plugins'        => array_values( $plugins ),
	'rules'          => $rules,
) ) );
touch( SSP_LICENSE_CONFIG_PATH, time() );

// --- customers --------------------------------------------------------------------------------
$cases = array(
	'pass'          => array( array( 'pass_yearly', '-1 month' ) ),
	'pass_direct'   => array( array( 'alpha_yearly', '-25 months' ), array( 'pass_yearly', '-1 month' ) ),
	'collection'    => array( array( 'collection', '-2 months' ) ),
	'direct'        => array( array( 'alpha_yearly', '-2 months' ) ),
	'lapsed_recent' => array( array( 'pass_yearly', '-14 months' ) ),
	'lapsed_old'    => array( array( 'alpha_yearly', '-25 months' ), array( 'pass_yearly', '-20 months' ) ),
);
foreach ( $cases as $key => $buys ) {
	$email = 'digest-' . $key . '@example.invalid';
	$uid   = wp_create_user( 'digest-' . $key, 'DigestSynthetic-2026!', $email );
	if ( is_wp_error( $uid ) ) {
		throw new Exception( $uid->get_error_message() );
	}
	wp_update_user( array( 'ID' => $uid, 'first_name' => ucfirst( str_replace( '_', ' ', $key ) ) ) );
	$f['users'][ $key ] = $uid;
	foreach ( $buys as list( $what, $when ) ) {
		$product = $f['variations'][ $what ] ?? $f['products'][ $what ];
		$o = wc_create_order( array( 'customer_id' => $uid ) );
		$o->set_billing_email( $email );
		$o->set_billing_first_name( ucfirst( str_replace( '_', ' ', $key ) ) );
		$o->set_date_created( strtotime( $when ) );
		$o->add_product( wc_get_product( $product ), 1 );
		$o->calculate_totals();
		$o->save();
		do_action( 'woocommerce_checkout_order_processed', $o->get_id(), array(), $o );
		$o = wc_get_order( $o->get_id() );
		$o->set_status( 'completed' );
		$o->set_date_completed( strtotime( $when ) );
		$o->save();
		SSE_Product_Owners::rebuild_for_order( $o->get_id() );
		$f['orders'][] = $o->get_id();
	}
	$f['subs'][ $key ] = (int) SSE_Subscribers::get_by_email( $email )->id;
}
update_option( 'digest_fixture_ids', $f );
SSE_Support_Emails::set_paused( true );

// --- the fixture is the live shape --------------------------------------------------------------
foreach ( array( 'pass', 'pass_direct', 'lapsed_recent', 'lapsed_old' ) as $key ) {
	$items = array();
	foreach ( $f['orders'] as $oid ) {
		$o = wc_get_order( $oid );
		if ( (int) $o->get_customer_id() === $f['users'][ $key ] ) {
			foreach ( $o->get_items() as $item ) {
				if ( (int) $item->get_variation_id() === $f['variations']['pass_yearly'] ) {
					$items[] = (string) $item->get_meta( 'renewal_date' );
				}
			}
		}
	}
	ck( 1 === count( $items ) && '' !== $items[0], $key . ': pass line stamped with a renewal_date by Renewals', $items );
}
$lic = fn( $k, $slug ) => ( $s = wpi_license_summary( $f['users'][ $k ], $slug ) ) && $s['count'] > 0;
ck( $lic( 'pass', 'digest-alpha' ) && $lic( 'pass', 'digest-beta' ) && ! $lic( 'pass', 'digest-gamma' ), 'ssp-licensing: the pass licenses alpha and beta, not gamma' );
ck( $lic( 'collection', 'digest-alpha' ) && ! $lic( 'collection', 'digest-gamma' ), 'ssp-licensing: the collection licenses alpha, not gamma' );
ck( ! $lic( 'lapsed_recent', 'digest-alpha' ) && ! $lic( 'lapsed_old', 'digest-alpha' ), 'ssp-licensing: lapsed passes license nothing' );
eq( array(), SSE_Bundles::components_of( $f['products']['pass'] ), 'the pass is not a Product Bundle' );
done();
