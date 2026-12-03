<?php
/**
 * Shared helpers for the pass digest suite. Every case runs in its own wp-cli process on
 * tests-pass-digest.ssp-changelog-emails and drives the real engine: real WooCommerce orders,
 * the real Renewals stamping, real ssp-licensing, real Super Speedy Emails plans, runs and log.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	throw new Exception( 'Digest suite entry requires WP-CLI' );
}
if ( false === strpos( (string) realpath( ABSPATH ), '/ssp-changelog-emails/tests-pass-digest' )
	|| realpath( WP_PLUGIN_DIR . '/ssp-changelog-emails' ) !== realpath( __DIR__ . '/../..' ) ) {
	throw new Exception( 'Refusing wrong digest site or checkout' );
}
if ( ! function_exists( 'wpi_license_summary' ) || ! method_exists( 'SSE_Support_Types', 'has_own_recipients' )
	|| ! \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()
	|| 'log_only' !== SSE_Sender::current_mode() ) {
	throw new Exception( 'Missing real dependencies, HPOS or log-only mode' );
}

$GLOBALS['dg_pass'] = 0;
$GLOBALS['dg_fail'] = 0;
function ck( $ok, $label, $actual = null ) {
	$GLOBALS[ $ok ? 'dg_pass' : 'dg_fail' ]++;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok ? '' : ' actual=' . wp_json_encode( $actual ) ) . "\n";
}
function eq( $expected, $actual, $label ) {
	ck( $expected === $actual, $label, $actual );
}
function done() {
	echo 'TOTAL ' . $GLOBALS['dg_pass'] . ' passed, ' . $GLOBALS['dg_fail'] . " failed\n";
	exit( $GLOBALS['dg_fail'] ? 1 : 0 );
}
function fx() {
	return get_option( 'digest_fixture_ids' );
}
function assets_dir() {
	return ABSPATH . 'digest-assets';
}

/** Publish a release on the fixture update server: {slug}.json and a new readme heading. */
function release( $slug, $version, $items, $date = null ) {
	$dir    = assets_dir() . '/' . $slug;
	$readme = $dir . '/readme.txt';
	$old    = (string) file_get_contents( $readme );
	$date   = $date ?? date_i18n( 'jS F Y' );
	$block  = '= ' . $version . ' (' . $date . ") =\n";
	foreach ( $items as $item ) {
		$block .= '* ' . $item . "\n";
	}
	file_put_contents( $readme, str_replace( "== Changelog ==\n\n", "== Changelog ==\n\n" . $block . "\n", $old ) );
	file_put_contents( assets_dir() . '/' . $slug . '.json', wp_json_encode( array( 'version' => $version ) ) );
}

/** A support email record of one of our types. */
function record( $name, $type, $settings = array(), $status = 'active', $product_ids = array() ) {
	return SSE_Support_Rules::create( array(
		'name'        => 'digest-' . $name,
		'status'      => $status,
		'type'        => $type,
		'product_ids' => $product_ids,
		'subject'     => '{digest_summary}',
		'body'        => '<p>Hello {first_name}</p>{digest}' . ( 'pass_expired' === $type ? '<p><a href="{renew_url}">Renew your pass</a></p>' : '' ),
		'settings'    => $settings,
	) );
}
function rec( $id ) {
	return SSE_Support_Rules::get( $id );
}

/** Subscriber IDs a plan would send to (preview: writes nothing). */
function plan_ids( $id ) {
	$p   = SSE_Support_Emails::plan_support_email( rec( $id ), true );
	$ids = array();
	foreach ( $p['products'] as $row ) {
		$ids = array_merge( $ids, array_column( $row['recipients'], 'subscriber_id' ) );
	}
	$ids = array_map( 'intval', $ids );
	sort( $ids );
	return $ids;
}

/** Subscriber IDs actually logged as queued by a record (current send mode). */
function logged_ids( $id ) {
	global $wpdb;
	$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
		"SELECT subscriber_id FROM {$wpdb->prefix}sse_email_log WHERE source_reference LIKE %s",
		'support:' . (int) $id . ':%'
	) ) );
	sort( $ids );
	return $ids;
}

/** Run a record for real, then drain the queue, as the daily check does. */
function run( $id ) {
	$r = SSE_Support_Emails::run_support_email( rec( $id ) );
	SSE_Email_Queue::drain();
	return $r;
}

/** "A day passes" for the per-day guard: move every log row this record wrote back 25 hours. */
function a_day_passes( $id ) {
	global $wpdb;
	$wpdb->query( $wpdb->prepare(
		"UPDATE {$wpdb->prefix}sse_email_log SET created_at = DATE_SUB(created_at, INTERVAL 25 HOUR), updated_at = DATE_SUB(updated_at, INTERVAL 25 HOUR) WHERE source_reference LIKE %s",
		'support:' . (int) $id . ':%'
	) );
}

/** The email the engine would render for one person (the same render path as a send). */
function email_for( $id, $key ) {
	$f = fx();
	return SSE_Support_Emails::preview_content( rec( $id ), 0, array( 'recipient' => 'digest-' . $key . '@example.invalid' ) );
}

function subs( ...$keys ) {
	$f   = fx();
	$ids = array_map( fn( $k ) => $f['subs'][ $k ], $keys );
	sort( $ids );
	return $ids;
}
