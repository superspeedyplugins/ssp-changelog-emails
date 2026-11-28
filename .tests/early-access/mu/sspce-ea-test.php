<?php
/**
 * TEST ONLY, early access lifecycle emails (ssp-changelog-emails .tests/early-access).
 *
 * 1. Stands in for ssp-licensing 1.38.0's actions until that version is installed:
 *    ssp_ea_stage_changed( $release_id, $new, $old ) when `_ssp_ea_stage` really changes, and
 *    ssp_ea_release_updated( $release_id, $version ) when `_ssp_ea_version` or `_ssp_ea_folder`
 *    changes. It does nothing once SSP_LICENSING_VERSION is 1.38.0 or later, so the real actions
 *    never fire twice.
 * 2. Points the update-server assets directory ({slug}.json) at a folder the test controls.
 *
 * Refuses to load anywhere but the journey-early-access parallel-dev site.
 */
if ( ! defined( 'ABSPATH' ) || false === strpos( ABSPATH, '/sites/ssp-licensing/journey-early-access/' ) ) {
	return;
}

add_filter( 'sse_support_assets_dir', static function () {
	return ABSPATH . 'sspce-ea-assets';
}, 999 );

add_action( 'plugins_loaded', static function () {
	if ( ! defined( 'SSP_LICENSING_VERSION' ) || version_compare( SSP_LICENSING_VERSION, '1.38.0', '>=' ) ) {
		return;
	}
	$old = array();
	add_filter( 'update_post_metadata', static function ( $check, $id, $key ) use ( &$old ) {
		if ( in_array( $key, array( '_ssp_ea_stage', '_ssp_ea_version', '_ssp_ea_folder' ), true ) && 'ssp_early_access' === get_post_type( $id ) ) {
			$old[ $id ][ $key ] = (string) get_post_meta( $id, $key, true );
		}
		return $check;
	}, 10, 3 );
	$fire = static function ( $meta_id, $id, $key, $value ) use ( &$old ) {
		// Only the three watched keys: other release meta (the prompts, the try steps) is an array.
		if ( ! in_array( $key, array( '_ssp_ea_stage', '_ssp_ea_version', '_ssp_ea_folder' ), true ) || 'ssp_early_access' !== get_post_type( $id ) ) {
			return;
		}
		$was = (string) ( $old[ $id ][ $key ] ?? '' );
		unset( $old[ $id ][ $key ] );
		if ( $was === (string) $value ) {
			return;
		}
		if ( '_ssp_ea_stage' === $key ) {
			do_action( 'ssp_ea_stage_changed', (int) $id, (string) $value, $was );
		} elseif ( in_array( $key, array( '_ssp_ea_version', '_ssp_ea_folder' ), true ) && '' !== $was ) {
			do_action( 'ssp_ea_release_updated', (int) $id, (string) get_post_meta( $id, '_ssp_ea_version', true ) );
		}
	};
	add_action( 'updated_post_meta', $fire, 10, 4 );
	add_action( 'added_post_meta', $fire, 10, 4 );
}, 1 );
