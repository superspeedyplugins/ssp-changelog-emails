<?php
/**
 * Early access lifecycle emails: one step of the walk, run by run.sh as
 * `wp eval-file step.php <step>`, each in a fresh process. Asserts what reached the captured
 * mail folder (journey-mail/, written by the site's own pre_wp_mail capture), never what a
 * function returned.
 */

if ( false === strpos( ABSPATH, '/sites/ssp-licensing/journey-early-access/' ) ) {
	fwrite( STDERR, "Refusing: not the journey-early-access site\n" );
	exit( 2 );
}

const EAT_EMAIL   = 'ea-lifecycle@example.com';
const EAT_PRODUCT = 1692436; // Super Speedy Emails on the store copy.
const EAT_SLUG    = 'super-speedy-emails';
const EAT_STATE   = 'sspce_ea_test_state';

function eat_fail( $msg ) {
	fwrite( STDERR, "FAIL: $msg\n" );
	exit( 1 );
}
function eat_pass( $msg ) {
	echo "PASS: $msg\n";
}
function eat_state( $k = null, $v = null ) {
	$s = (array) get_option( EAT_STATE, array() );
	if ( null === $k ) {
		return $s;
	}
	if ( null === $v ) {
		return $s[ $k ] ?? null;
	}
	$s[ $k ] = $v;
	update_option( EAT_STATE, $s, false );
	return $v;
}
function eat_mail_dir() {
	return ABSPATH . 'journey-mail/';
}
/** Captured mail files (json paths), oldest first. */
function eat_mails() {
	$files = glob( eat_mail_dir() . '*.json' );
	natsort( $files );
	return array_values( $files );
}
/** Mails captured since the mark, to the test customer. */
function eat_new_mails() {
	$out = array();
	foreach ( array_slice( eat_mails(), (int) eat_state( 'mark' ) ) as $f ) {
		$j = json_decode( (string) file_get_contents( $f ), true );
		$to = is_array( $j['to'] ) ? implode( ',', $j['to'] ) : (string) $j['to'];
		if ( false !== stripos( $to, EAT_EMAIL ) ) {
			$out[] = array( 'json' => $f, 'html' => substr( $f, 0, -5 ) . '.html', 'subject' => (string) $j['subject'] );
		}
	}
	return $out;
}
function eat_mark() {
	eat_state( 'mark', count( eat_mails() ) );
}
function eat_user() {
	$u = get_user_by( 'email', EAT_EMAIL );
	return $u ? $u : eat_fail( 'test customer missing; run seed first' );
}
function eat_record( $uid ) {
	foreach ( SSE_Support_Rules::get_all() as $r ) {
		if ( $uid === (string) ( $r->uid ?? '' ) ) {
			return $r;
		}
	}
	eat_fail( "no Support Email record with uid $uid (the type did not seed it)" );
}
function eat_set_assets_version( $version ) {
	$dir = ABSPATH . 'sspce-ea-assets';
	wp_mkdir_p( $dir );
	file_put_contents( "$dir/" . EAT_SLUG . '.json', wp_json_encode( array( 'name' => 'Super Speedy Emails', 'version' => $version ) ) );
}
function eat_release( $key ) {
	$id = (int) eat_state( $key );
	return $id && get_post( $id ) ? $id : eat_fail( "release $key missing" );
}
/** A release like the ones Chat and the request form create: one customer, their words, a build folder. */
function eat_create_release( $key, $title, $version ) {
	$folder = EAT_SLUG . '-' . $version . '-eat-' . $key;
	$dir    = SSP_Early_Access::dir() . '/' . $folder;
	wp_mkdir_p( $dir );
	file_put_contents( "$dir/" . EAT_SLUG . "-$version.zip", 'test zip' );
	$id = wp_insert_post( array(
		'post_type'   => SSP_Early_Access::RELEASE,
		'post_status' => 'publish',
		'post_title'  => $title,
		'post_name'   => sanitize_title( $title . '-eat' ),
	), true );
	if ( is_wp_error( $id ) ) {
		eat_fail( $id->get_error_message() );
	}
	update_post_meta( $id, '_sspce_test', 1 );
	update_post_meta( $id, '_ssp_ea_stage', 'requested' );
	update_post_meta( $id, '_ssp_ea_request', "Could the Support Emails editor let me send a test to a different address? I keep forwarding them to my colleague." );
	update_post_meta( $id, '_ssp_ea_request_source', 'Your request, in chat on 28 November' );
	update_post_meta( $id, '_ssp_ea_summary', 'Send test to any address from the Support Email editor' );
	update_post_meta( $id, '_ssp_ea_prompts', array( array( 'label' => 'Test it for me', 'text' => "Install the Super Speedy Emails build from my early access page on my staging site. Open Emails > Support Emails, edit any email, use Send test with a different address, and check it arrives. Write me a short report with screenshots so I can paste it back to the developer." ) ) );
	if ( ! SSP_Early_Access::grant( $id, eat_user()->ID ) ) {
		eat_fail( 'grant failed' );
	}
	eat_state( $key, $id );
	eat_state( $key . '_folder', $folder );
	return $id;
}
function eat_set_build( $id, $key, $version ) {
	update_post_meta( $id, '_ssp_ea_folder', eat_state( $key . '_folder' ) );
	update_post_meta( $id, '_ssp_ea_version', $version );
}

$step = $args[0] ?? '';
switch ( $step ) {

	case 'reset':
		// Reset on the way IN: the type's records, so the next process seeds them afresh.
		foreach ( SSE_Support_Rules::get_all() as $r ) {
			if ( in_array( (string) ( $r->uid ?? '' ), array( 'sspce-ea-build-ready', 'sspce-ea-released' ), true ) ) {
				SSE_Support_Rules::delete( $r->id );
			}
		}
		delete_option( 'sspce_ea_seeded' );
		wp_clear_scheduled_hook( 'sspce_ea_run' );
		eat_pass( 'records and seeding flag cleared' );
		break;

	case 'seed':
		// Reset on the way IN: last run's releases, events, sent markers, unsubscribes.
		foreach ( get_posts( array( 'post_type' => 'ssp_early_access', 'post_status' => 'any', 'numberposts' => -1, 'meta_key' => '_sspce_test', 'meta_value' => 1 ) ) as $p ) {
			wp_delete_post( $p->ID, true );
		}
		delete_option( EAT_STATE );
		delete_option( 'sspce_ea_events' );
		$user = get_user_by( 'email', EAT_EMAIL );
		if ( ! $user ) {
			$uid = wc_create_new_customer( EAT_EMAIL, 'ea-lifecycle', wp_generate_password(), array( 'first_name' => 'Robin' ) );
			if ( is_wp_error( $uid ) ) {
				eat_fail( $uid->get_error_message() );
			}
			update_user_meta( $uid, 'first_name', 'Robin' );
			update_user_meta( $uid, 'billing_first_name', 'Robin' );
			$order = wc_create_order( array( 'customer_id' => $uid ) );
			$order->add_product( wc_get_product( wc_get_product( EAT_PRODUCT )->get_children()[0] ), 1 );
			$order->set_billing_email( EAT_EMAIL );
			$order->set_billing_first_name( 'Robin' );
			$order->calculate_totals();
			$order->update_status( 'completed' );
			$user = get_user_by( 'id', $uid );
		}
		delete_user_meta( $user->ID, '_sspce_ea_sent' );
		foreach ( SSE_Suppressions::get_scopes_for_email( EAT_EMAIL ) as $scope ) {
			SSE_Suppressions::remove( EAT_EMAIL, is_object( $scope ) ? $scope->scope : (string) $scope );
		}
		if ( SSE_Suppressions::is_suppressed( EAT_EMAIL, 'product_support' ) ) {
			eat_fail( 'could not clear the product_support unsubscribe' );
		}
		$sub = SSE_Subscribers::get_by_email( EAT_EMAIL );
		if ( ! $sub ) {
			eat_fail( 'the completed order did not create a Super Speedy Emails subscriber' );
		}
		if ( ! SSE_Product_Owners::rows_for_subscribers( array( (int) $sub->id ), array( EAT_PRODUCT ) ) ) {
			eat_fail( 'the test customer does not own the product in Super Speedy Emails' );
		}
		eat_set_assets_version( '1.44.2' );
		// The records the type seeded (draft), switched on for the walk, with the scheduled
		// check at the current hour so the catch-up step can use the real scheduled run.
		$hour = (int) wp_date( 'G' );
		foreach ( array( 'sspce-ea-build-ready', 'sspce-ea-released' ) as $uid ) {
			$r = eat_record( $uid );
			if ( 'draft' !== $r->status ) {
				eat_fail( "record $uid was not created as a draft (status {$r->status})" );
			}
			SSE_Support_Rules::update( $r->id, array( 'status' => 'active', 'schedule' => array( 'days' => array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' ), 'hour' => $hour ) ) );
			global $wpdb;
			$wpdb->update( SSE_Support_Rules::table(), array( 'last_run_at' => null ), array( 'id' => (int) $r->id ) );
		}
		update_option( 'sse_test_mode', 'live' ); // pre_wp_mail capture: nothing leaves the machine.
		SSE_Support_Emails::set_paused( false );
		eat_mark();
		eat_pass( 'seeded: customer owns Super Speedy Emails, records active, Live into the local capture, update server at 1.44.2' );
		break;

	case 'requested':
		eat_mark();
		$id = eat_create_release( 'a', 'Send test to any address', '1.44.3' );
		eat_pass( "release $id at requested, granted to the test customer" );
		break;

	case 'built':
		eat_mark();
		$id = eat_release( 'a' );
		eat_set_build( $id, 'a', '1.44.3' );
		update_post_meta( $id, '_ssp_ea_stage', 'built' );
		if ( ! wp_next_scheduled( 'sspce_ea_run', array( (int) eat_record( 'sspce-ea-build-ready' )->id ) ) ) {
			eat_fail( 'moving to built queued no run of the build-ready email' );
		}
		eat_pass( 'stage built queued the build-ready run' );
		break;

	case 'expect-build-ready':
		$m = eat_new_mails();
		if ( 1 !== count( $m ) ) {
			eat_fail( 'expected exactly 1 email to the customer, got ' . count( $m ) . ': ' . wp_json_encode( wp_list_pluck( $m, 'subject' ) ) );
		}
		$html = (string) file_get_contents( $m[0]['html'] );
		$url  = SSP_Early_Access::account_url( get_post( eat_release( 'a' ) ) );
		foreach ( array( 'Robin', 'Super Speedy Emails', '1.44.3', esc_url( $url ), 'Write me a short report', 's=product_support' ) as $needle ) {
			if ( false === strpos( $html, $needle ) ) {
				eat_fail( "build-ready email lacks '$needle'" );
			}
		}
		if ( preg_match( '/\{[a-z_]+(\|[^}]*)?\}/', $html . $m[0]['subject'], $left ) ) {
			eat_fail( 'unfilled placeholder in the email: ' . $left[0] );
		}
		eat_state( 'build_mail', $m[0]['html'] );
		eat_pass( 'build-ready email captured: ' . $m[0]['subject'] . ' (' . basename( $m[0]['html'] ) . ')' );
		break;

	case 'testing':
		eat_mark();
		update_post_meta( eat_release( 'a' ), '_ssp_ea_stage', 'testing' );
		eat_pass( 'stage testing (same build)' );
		break;

	case 'expect-none':
		$m = eat_new_mails();
		if ( $m ) {
			eat_fail( 'expected no email, got: ' . wp_json_encode( wp_list_pluck( $m, 'subject' ) ) );
		}
		eat_pass( 'no email to the customer' );
		break;

	case 'released':
		eat_mark();
		update_post_meta( eat_release( 'a' ), '_ssp_ea_stage', 'released' );
		eat_pass( 'stage released while the update server still says 1.44.2' );
		break;

	case 'update-server':
		eat_mark();
		eat_set_assets_version( '1.44.3' );
		eat_pass( 'update server now offers 1.44.3' );
		break;

	case 'expect-released':
		$m = eat_new_mails();
		if ( 1 !== count( $m ) ) {
			eat_fail( 'expected exactly 1 released email, got ' . count( $m ) . ': ' . wp_json_encode( wp_list_pluck( $m, 'subject' ) ) );
		}
		$html = (string) file_get_contents( $m[0]['html'] );
		foreach ( array( 'Robin', 'Send test to any address from the Support Email editor', '1.44.3', esc_url( home_url( '/contact/' ) ), 'asked for this change', 's=product_support' ) as $needle ) {
			if ( false === strpos( $html, $needle ) ) {
				eat_fail( "released email lacks '$needle'" );
			}
		}
		if ( preg_match( '/\{[a-z_]+(\|[^}]*)?\}/', $html . $m[0]['subject'], $left ) ) {
			eat_fail( 'unfilled placeholder in the email: ' . $left[0] );
		}
		if ( ! preg_match( '#href="([^"]*/sse/u/\?[^"]*s=product_support[^"]*)"#', $html, $u ) ) {
			eat_fail( 'no product_support unsubscribe link in the released email' );
		}
		eat_state( 'unsub', html_entity_decode( $u[1] ) );
		eat_state( 'released_mail', $m[0]['html'] );
		eat_pass( 'released email captured: ' . $m[0]['subject'] . ' (' . basename( $m[0]['html'] ) . ')' );
		break;

	case 'unsub-url':
		echo eat_state( 'unsub' );
		break;

	case 'expect-unsubscribed':
		if ( ! SSE_Suppressions::is_suppressed( EAT_EMAIL, 'product_support' ) ) {
			eat_fail( 'the unsubscribe link did not unsubscribe the customer from product updates' );
		}
		eat_pass( 'customer unsubscribed from product updates through the email link' );
		break;

	case 'second-build':
		eat_mark();
		$id = eat_create_release( 'b', 'Send history filter', '1.44.4' );
		eat_set_build( $id, 'b', '1.44.4' );
		update_post_meta( $id, '_ssp_ea_stage', 'built' );
		eat_pass( "second release $id built after the unsubscribe" );
		break;

	case 'expect-refused':
		$m = eat_new_mails();
		if ( $m ) {
			eat_fail( 'unsubscribed customer still got: ' . wp_json_encode( wp_list_pluck( $m, 'subject' ) ) );
		}
		$plan = SSE_Support_Emails::plan_support_email( eat_record( 'sspce-ea-build-ready' ), true );
		$row  = $plan['products'][0];
		if ( (int) $row['suppressed'] < 1 ) {
			eat_fail( 'the plan does not count the customer as suppressed: ' . wp_json_encode( array_intersect_key( $row, array_flip( array( 'owners', 'suppressed', 'filtered', 'status' ) ) ) ) );
		}
		eat_pass( 'no email after the unsubscribe; the plan counts the customer as suppressed' );
		break;

	case 'finish':
		// Put the shared journey site back in the mode the other sessions use it in.
		update_option( 'sse_test_mode', 'log_only' );
		SSE_Support_Emails::set_paused( true );
		eat_pass( 'journey site back to Log-only with scheduled sending paused' );
		break;

	default:
		eat_fail( "unknown step '$step'" );
}
