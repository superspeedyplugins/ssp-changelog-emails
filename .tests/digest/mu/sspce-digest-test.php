<?php
/**
 * Test-only: the pass digest site's fixture licence config, update-server assets, captured mail and
 * blocked external HTTP. Loaded only on tests-pass-digest.ssp-changelog-emails.
 */
if ( false === strpos( (string) realpath( ABSPATH ), '/ssp-changelog-emails/tests-pass-digest' ) ) {
	return;
}
define( 'SSP_LICENSE_CONFIG_PATH', ABSPATH . 'digest-license-config.json' );
add_filter( 'ssp_license_config_paths', fn() => array( SSP_LICENSE_CONFIG_PATH ) );
add_filter( 'sse_support_assets_dir', fn() => ABSPATH . 'digest-assets', 999 );
add_filter( 'pre_option_sse_test_mode', fn() => 'log_only' );
add_filter( 'pre_wp_mail', function ( $r, $args ) {
	file_put_contents( ABSPATH . 'digest-mail.jsonl', wp_json_encode( $args ) . "\n", FILE_APPEND );
	return true;
}, PHP_INT_MAX, 2 );
add_filter( 'pre_http_request', function ( $r, $args, $url ) {
	$host = (string) wp_parse_url( $url, PHP_URL_HOST );
	return ( '127.0.0.1' === $host || str_ends_with( $host, '.localhost' ) ) ? $r : new WP_Error( 'digest_external_blocked', 'No external HTTP from the digest fixture' );
}, 0, 3 );
