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

// The tester owns no product (a lead given a build), the case the Support Email engine could not
// reach before Super Speedy Emails 1.44.3's `recipients` callback.
const EAT_EMAIL     = 'ea-tester@example.com';
// A second grantee of the 1.38.0-shaped release, who also owns nothing and did not ask for it.
const EAT_COLLEAGUE = 'ea-colleague@example.com';
// Granted after the release reached testing (live case: release 1697311, 30 November 2026).
const EAT_LATE      = 'ea-late@example.com';
const EAT_SLUG      = 'super-speedy-emails';
const EAT_STATE     = 'sspce_ea_test_state';

/**
 * Which shape of release the walk creates. Default: as ssp-licensing 1.38.0 creates one from a
 * request (`_ssp_ea_requested_by`, `_ssp_ea_plugin`, a build zip whose name says nothing, two
 * grantees), so only the meta can identify the requester and the plugin. SSPCE_RELEASE=legacy: a
 * release created before 1.38.0 (no meta, `<slug>-<version>.zip`, one grantee), for the fallbacks.
 */
function eat_legacy() {
	return 'legacy' === getenv( 'SSPCE_RELEASE' );
}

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
/** Mails captured since the mark, to the tester (or another address). */
function eat_new_mails( $email = EAT_EMAIL ) {
	$out = array();
	foreach ( array_slice( eat_mails(), (int) eat_state( 'mark' ) ) as $f ) {
		$j = json_decode( (string) file_get_contents( $f ), true );
		$to = is_array( $j['to'] ) ? implode( ',', $j['to'] ) : (string) $j['to'];
		if ( false !== stripos( $to, $email ) ) {
			$out[] = array( 'json' => $f, 'html' => substr( $f, 0, -5 ) . '.html', 'subject' => (string) $j['subject'] );
		}
	}
	return $out;
}
function eat_mark() {
	eat_state( 'mark', count( eat_mails() ) );
}
function eat_user( $email = EAT_EMAIL ) {
	$u = get_user_by( 'email', $email );
	return $u ? $u : eat_fail( "test user $email missing; run seed first" );
}
/** A plain WordPress user with no order: owns nothing. */
function eat_ensure_user( $email, $first ) {
	$u = get_user_by( 'email', $email );
	if ( ! $u ) {
		$id = wp_insert_user( array( 'user_login' => sanitize_user( strtok( $email, '@' ) ), 'user_email' => $email, 'user_pass' => wp_generate_password( 24 ), 'first_name' => $first, 'role' => 'customer' ) );
		if ( is_wp_error( $id ) ) {
			eat_fail( $id->get_error_message() );
		}
		$u = get_user_by( 'id', $id );
	}
	return $u;
}
/** The user's ownership rows in Super Speedy Emails, through any subscriber row they have. */
function eat_owned( $email ) {
	$ids = array();
	foreach ( array( SSE_Subscribers::get_by_email( $email ), SSE_Subscribers::get_by_user_id( eat_user( $email )->ID ) ) as $s ) {
		if ( $s ) {
			$ids[] = (int) $s->id;
		}
	}
	return $ids ? SSE_Product_Owners::rows_for_subscribers( $ids, null ) : array();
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
	// A 1.38.0 release's zip name is deliberately uninformative: only `_ssp_ea_plugin` names the plugin.
	file_put_contents( "$dir/" . ( eat_legacy() ? EAT_SLUG . "-$version.zip" : 'build.zip' ), 'test zip' );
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
	if ( ! eat_legacy() ) {
		// What ssp-licensing 1.38.0 stores on a release created from a request.
		update_post_meta( $id, '_ssp_ea_requested_by', eat_user()->ID );
		update_post_meta( $id, '_ssp_ea_plugin', EAT_SLUG );
		if ( ! SSP_Early_Access::grant( $id, eat_user( EAT_COLLEAGUE )->ID ) ) {
			eat_fail( 'grant to the colleague failed' );
		}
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
		// Two plain users with no order: they own nothing. Their subscriber rows go on the way IN,
		// so every run proves the engine reaches someone it has never emailed.
		foreach ( array( EAT_EMAIL => 'Robin', EAT_COLLEAGUE => 'Sam', EAT_LATE => 'Lee' ) as $email => $first ) {
			$user = eat_ensure_user( $email, $first );
			delete_user_meta( $user->ID, '_sspce_ea_sent' );
			foreach ( SSE_Suppressions::get_scopes_for_email( $email ) as $scope ) {
				SSE_Suppressions::remove( $email, is_object( $scope ) ? $scope->scope : (string) $scope );
			}
			if ( SSE_Suppressions::is_suppressed( $email, 'product_support' ) ) {
				eat_fail( "could not clear the product_support unsubscribe for $email" );
			}
			foreach ( array( SSE_Subscribers::get_by_email( $email ), SSE_Subscribers::get_by_user_id( $user->ID ) ) as $sub ) {
				if ( $sub ) {
					SSE_Subscribers::delete( (int) $sub->id );
				}
			}
			if ( eat_owned( $email ) || wc_get_orders( array( 'customer' => $email, 'limit' => 1, 'return' => 'ids' ) ) ) {
				eat_fail( "$email owns something; the walk needs a tester who owns nothing" );
			}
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
		eat_pass( 'seeded: testers own nothing and have no subscriber row, records active, Live into the local capture, update server at 1.44.2, release shape ' . ( eat_legacy() ? 'pre-1.38.0 (legacy)' : '1.38.0' ) );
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
		SSP_Early_Access::flush_release_changes(); // ssp-licensing fires the hooks at the end of a writer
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
		foreach ( array( 'Robin', 'Super Speedy Emails', '1.44.3', esc_url( $url ), 'Write me a short report', 'testing an early build' ) as $needle ) {
			if ( false === strpos( $html, $needle ) ) {
				eat_fail( "build-ready email lacks '$needle'" );
			}
		}
		// Transactional (1.7.1): the build they asked for, so no unsubscribe link.
		if ( false !== strpos( $html, '/sse/u/' ) ) {
			eat_fail( 'build-ready email carries an unsubscribe link; it is transactional' );
		}
		if ( preg_match( '/\{[a-z_]+(\|[^}]*)?\}/', $html . $m[0]['subject'], $left ) ) {
			eat_fail( 'unfilled placeholder in the email: ' . $left[0] );
		}
		$sub = SSE_Subscribers::get_by_email( EAT_EMAIL );
		if ( ! $sub || (int) $sub->wp_user_id !== (int) eat_user()->ID || eat_owned( EAT_EMAIL ) ) {
			eat_fail( 'the tester should now have a subscriber row linked to their user and still own nothing' );
		}
		$colleague = eat_new_mails( EAT_COLLEAGUE );
		if ( count( $colleague ) !== ( eat_legacy() ? 0 : 1 ) ) {
			eat_fail( 'expected ' . ( eat_legacy() ? 0 : 1 ) . ' build-ready email to the other grantee, got ' . count( $colleague ) );
		}
		eat_state( 'build_mail', $m[0]['html'] );
		eat_pass( 'build-ready email captured for a tester who owns nothing: ' . $m[0]['subject'] . ' (' . basename( $m[0]['html'] ) . ')' . ( eat_legacy() ? '' : '; the other grantee got theirs too' ) );
		break;

	case 'testing':
		eat_mark();
		update_post_meta( eat_release( 'a' ), '_ssp_ea_stage', 'testing' );
		SSP_Early_Access::flush_release_changes(); // ssp-licensing fires the hooks at the end of a writer
		eat_pass( 'stage testing (same build)' );
		break;

	case 'late-grant':
		eat_mark();
		$id = eat_release( 'a' );
		if ( ! SSP_Early_Access::grant( $id, eat_user( EAT_LATE )->ID ) ) {
			eat_fail( 'grant to the late tester failed' );
		}
		eat_pass( "release $id granted to a third tester while at testing" );
		break;

	case 'expect-late-grant':
		$m = eat_new_mails( EAT_LATE );
		if ( 1 !== count( $m ) ) {
			eat_fail( 'expected exactly 1 build-ready email to the late tester, got ' . count( $m ) . ': ' . wp_json_encode( wp_list_pluck( $m, 'subject' ) ) );
		}
		$html = (string) file_get_contents( $m[0]['html'] );
		foreach ( array( 'Lee', '1.44.3', esc_url( SSP_Early_Access::account_url( get_post( eat_release( 'a' ) ) ) ) ) as $needle ) {
			if ( false === strpos( $html, $needle ) ) {
				eat_fail( "late tester's build-ready email lacks '$needle'" );
			}
		}
		$others = array_merge( eat_new_mails(), eat_new_mails( EAT_COLLEAGUE ) );
		if ( $others ) {
			eat_fail( 'the testers already emailed got another: ' . wp_json_encode( wp_list_pluck( $others, 'subject' ) ) );
		}
		// Back to the release's own grantees: a pre-1.38.0 release finds its requester only when it
		// has exactly one grantee, which the released step relies on.
		SSP_Early_Access::revoke( eat_release( 'a' ), eat_user( EAT_LATE )->ID );
		eat_pass( 'late tester got the build-ready email (' . basename( $m[0]['html'] ) . '); the others got nothing more' );
		break;

	case 'lost-run':
		// The effect of the cron race reproduced on 30 November 2026: the queued run is deleted.
		// The record's own scheduled hour is moved away from now, so only the hourly catch-up can send.
		eat_mark();
		$rec = eat_record( 'sspce-ea-build-ready' );
		$id  = eat_create_release( 'c', 'Catch-up build', '1.44.5' );
		eat_set_build( $id, 'c', '1.44.5' );
		update_post_meta( $id, '_ssp_ea_stage', 'testing' );
		SSP_Early_Access::flush_release_changes();
		if ( ! wp_next_scheduled( 'sspce_ea_run', array( (int) $rec->id ) ) ) {
			eat_fail( 'the new build queued no run, so this step cannot simulate losing it' );
		}
		wp_clear_scheduled_hook( 'sspce_ea_run', array( (int) $rec->id ) );
		SSE_Support_Rules::update( $rec->id, array( 'schedule' => array( 'days' => array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' ), 'hour' => ( (int) wp_date( 'G' ) + 12 ) % 24 ) ) );
		eat_pass( "release $id built at 1.44.5 and testing; its queued run deleted; the record's scheduled hour moved 12 hours away" );
		break;

	case 'expect-catchup':
		$m = eat_new_mails();
		if ( 1 !== count( $m ) || false === strpos( (string) file_get_contents( $m[0]['html'] ), '1.44.5' ) ) {
			eat_fail( 'expected exactly 1 build-ready email for 1.44.5 from the hourly catch-up, got ' . count( $m ) . ': ' . wp_json_encode( wp_list_pluck( $m, 'subject' ) ) );
		}
		// Back to this hour, so the released step's catch-up uses the record's own scheduled run.
		SSE_Support_Rules::update( eat_record( 'sspce-ea-build-ready' )->id, array( 'schedule' => array( 'days' => array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' ), 'hour' => (int) wp_date( 'G' ) ) ) );
		eat_pass( 'the hourly catch-up sent the build-ready email for 1.44.5 (' . basename( $m[0]['html'] ) . ')' );
		break;

	case 'expect-none':
		$m = array_merge( eat_new_mails(), eat_new_mails( EAT_COLLEAGUE ) );
		if ( $m ) {
			eat_fail( 'expected no email, got: ' . wp_json_encode( wp_list_pluck( $m, 'subject' ) ) );
		}
		eat_pass( 'no email to the customer' );
		break;

	case 'released':
		eat_mark();
		update_post_meta( eat_release( 'a' ), '_ssp_ea_stage', 'released' );
		SSP_Early_Access::flush_release_changes(); // ssp-licensing fires the hooks at the end of a writer
		eat_pass( 'stage released while the update server still says 1.44.2' );
		break;

	case 'update-server':
		eat_mark();
		eat_set_assets_version( '1.44.3' );
		// The next step uses the released record's real scheduled check, which only runs a record
		// at or after its hour on the same day. Seeding set that hour; a walk that crossed midnight
		// since is at an earlier hour and the check skipped it (Release desk gate, 2 December 2026,
		// 23:00 UTC; reproduced at 00:00 UTC). Set it to this hour, as expect-catchup does for the
		// build-ready record.
		SSE_Support_Rules::update( eat_record( 'sspce-ea-released' )->id, array( 'schedule' => array( 'days' => array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' ), 'hour' => (int) wp_date( 'G' ) ) ) );
		eat_pass( 'update server now offers 1.44.3' );
		break;

	case 'expect-released':
		$m = eat_new_mails();
		if ( 1 !== count( $m ) ) {
			eat_fail( 'expected exactly 1 released email, got ' . count( $m ) . ': ' . wp_json_encode( wp_list_pluck( $m, 'subject' ) ) );
		}
		$html = (string) file_get_contents( $m[0]['html'] );
		foreach ( array( 'Robin', 'Send test to any address from the Support Email editor', '1.44.3', esc_url( (string) apply_filters( 'ssp_my_account_request_url', home_url( '/contact/' ) ) ) /* ssp-licensing 1.38.0+: the request form */, 'asked for this change' ) as $needle ) {
			if ( false === strpos( $html, $needle ) ) {
				eat_fail( "released email lacks '$needle'" );
			}
		}
		if ( preg_match( '/\{[a-z_]+(\|[^}]*)?\}/', $html . $m[0]['subject'], $left ) ) {
			eat_fail( 'unfilled placeholder in the email: ' . $left[0] );
		}
		if ( false !== strpos( $html, '/sse/u/' ) ) {
			eat_fail( 'released email carries an unsubscribe link; it is transactional' );
		}
		if ( eat_new_mails( EAT_COLLEAGUE ) ) {
			eat_fail( 'the grantee who did not ask for the change got the released email' );
		}
		eat_state( 'released_mail', $m[0]['html'] );
		eat_pass( 'released email captured: ' . $m[0]['subject'] . ' (' . basename( $m[0]['html'] ) . '); found by ' . ( eat_legacy() ? 'the single-grantee and zip-name fallbacks' : '_ssp_ea_requested_by and _ssp_ea_plugin; the other grantee got none' ) );
		break;

	case 'unsub-url':
		// The "all emails from us" unsubscribe link (scope global), as the tester would reach it
		// from any other email: a global user_unsubscribe, the live case of 1 December 2026.
		$sub = SSE_Subscribers::get_by_email( EAT_EMAIL );
		echo $sub ? add_query_arg( array( 't' => SSE_Subscribers::ensure_unsubscribe_token( $sub ), 's' => 'global' ), home_url( '/sse/u/' ) ) : '';
		break;

	case 'expect-unsubscribed':
		if ( SSE_Suppressions::unsubscribe_reasons()[0] !== SSE_Suppressions::reason( EAT_EMAIL, 'global' ) ) {
			eat_fail( 'the link did not record a global user_unsubscribe for the customer: ' . wp_json_encode( SSE_Suppressions::reason( EAT_EMAIL, 'global' ) ) );
		}
		eat_pass( 'customer unsubscribed from all email through the link (global, user_unsubscribe)' );
		break;

	case 'second-build':
		eat_mark();
		$id = eat_create_release( 'b', 'Send history filter', '1.44.4' );
		eat_set_build( $id, 'b', '1.44.4' );
		update_post_meta( $id, '_ssp_ea_stage', 'built' );
		SSP_Early_Access::flush_release_changes(); // ssp-licensing fires the hooks at the end of a writer
		eat_pass( "second release $id built after the unsubscribe" );
		break;

	case 'expect-second-build-ready':
		// Dave, 2 December 2026: "Transactional emails cannot be unsubscribed".
		$m = eat_new_mails();
		if ( 1 !== count( $m ) ) {
			eat_fail( 'the customer who unsubscribed from all email should still get the build they asked for, got ' . count( $m ) . ': ' . wp_json_encode( wp_list_pluck( $m, 'subject' ) ) );
		}
		$row = $GLOBALS['wpdb']->get_row( $GLOBALS['wpdb']->prepare( "SELECT category, legal_basis FROM {$GLOBALS['wpdb']->prefix}sse_email_log WHERE email = %s ORDER BY id DESC LIMIT 1", EAT_EMAIL ) );
		if ( ! $row || 'transactional' !== $row->category || 'service' !== $row->legal_basis ) {
			eat_fail( 'the build-ready email should log as transactional / service: ' . wp_json_encode( $row ) );
		}
		eat_pass( 'second build-ready email reached the unsubscribed customer, logged transactional / service' );
		break;

	case 'bounce':
		SSE_Suppressions::add( EAT_EMAIL, 'global', SSE_Suppressions::REASON_BOUNCE_HARD, 'sspce-test' );
		eat_pass( 'customer address hard-bounced (global, bounce_hard)' );
		break;

	case 'third-build':
		eat_mark();
		$id = eat_create_release( 'c', 'Send history export', '1.44.5' );
		eat_set_build( $id, 'c', '1.44.5' );
		update_post_meta( $id, '_ssp_ea_stage', 'built' );
		SSP_Early_Access::flush_release_changes();
		eat_pass( "third release $id built" );
		break;

	case 'expect-refused':
		$m = eat_new_mails();
		if ( $m ) {
			eat_fail( 'bounced customer still got: ' . wp_json_encode( wp_list_pluck( $m, 'subject' ) ) );
		}
		$plan = SSE_Support_Emails::plan_support_email( eat_record( 'sspce-ea-build-ready' ), true );
		$row  = $plan['products'][0];
		if ( (int) $row['suppressed'] < 1 ) {
			eat_fail( 'the plan does not count the customer as suppressed: ' . wp_json_encode( array_intersect_key( $row, array_flip( array( 'owners', 'suppressed', 'filtered', 'status' ) ) ) ) );
		}
		eat_pass( 'no email to the bounced address; the plan counts the customer as suppressed' );
		break;

	case 'clear-bounce':
		// The tester can be emailed again; release c's refused build is then due and goes first.
		SSE_Suppressions::remove( EAT_EMAIL, 'global' );
		eat_pass( 'bounce cleared for the tester' );
		break;

	case 'rapid-builds':
		// Live, 2 December 2026: one release took eleven builds while its tester could not be
		// emailed, and the backlog then sent one email per build, oldest first. Four builds land
		// before any run here; only the newest may be sent.
		eat_mark();
		$id = eat_create_release( 'd', 'Send history columns', '1.45.0' );
		eat_set_build( $id, 'd', '1.45.0' );
		update_post_meta( $id, '_ssp_ea_stage', 'built' );
		SSP_Early_Access::flush_release_changes();
		foreach ( array( '1.45.1', '1.45.2', '1.45.3' ) as $v ) {
			eat_set_build( $id, 'd', $v );
			do_action( 'ssp_ea_release_updated', $id, $v ); // what ssp-licensing fires for a new build
		}
		$items = (array) ( get_option( 'sspce_ea_events' )[ $id ]['early_access_build_ready'] ?? array() );
		if ( 4 !== count( $items ) ) {
			eat_fail( 'expected four build events recorded for release d, got ' . count( $items ) );
		}
		eat_pass( "release $id took four builds (1.45.0 to 1.45.3) before any run" );
		break;

	case 'expect-newest-only':
		$m = eat_new_mails();
		if ( 1 !== count( $m ) ) {
			eat_fail( 'expected exactly 1 email for the four builds, got ' . count( $m ) . ': ' . wp_json_encode( wp_list_pluck( $m, 'subject' ) ) );
		}
		$html = (string) file_get_contents( $m[0]['html'] );
		if ( false === strpos( $html, '1.45.3' ) || preg_match( '/1\.45\.[012]\b/', $html ) ) {
			eat_fail( 'the one email should be for the newest build, 1.45.3, and name no older one' );
		}
		if ( null !== SSPCE_Early_Access::due( SSPCE_Early_Access::BUILD, eat_user()->ID ) ) {
			eat_fail( 'an older build of release d is still due: ' . wp_json_encode( SSPCE_Early_Access::due( SSPCE_Early_Access::BUILD, eat_user()->ID ) ) );
		}
		eat_pass( 'four builds, one email, for the newest (1.45.3); nothing older is due' );
		break;

	case 'beta-build':
		// Live, 3 December 2026: release 1697315 (Super Speedy Filters) sat at testing with build
		// 6.100.0-beta.13 and its build-ready email still due when Filters 6.101.0, which contains
		// that beta's changes, was released to customers. Here: a beta build at testing, not yet sent.
		eat_mark();
		$id = eat_create_release( 'e', 'Send history search', '1.46.0-beta.13' );
		// Its one tester is the late tester. The other two have each had five build-ready emails
		// by this point of the walk, the record's frequency cap for a day, so an email withheld
		// from them would prove nothing about this build (the first run of these steps passed for
		// that reason).
		foreach ( SSP_Early_Access::granted_users( $id ) as $uid ) {
			SSP_Early_Access::revoke( $id, $uid );
		}
		if ( ! SSP_Early_Access::grant( $id, eat_user( EAT_LATE )->ID ) || array( (int) eat_user( EAT_LATE )->ID ) !== array_map( 'intval', SSP_Early_Access::granted_users( $id ) ) ) {
			eat_fail( 'release e should be granted to the late tester alone' );
		}
		eat_set_build( $id, 'e', '1.46.0-beta.13' );
		update_post_meta( $id, '_ssp_ea_stage', 'testing' );
		SSP_Early_Access::flush_release_changes();
		if ( ! wp_next_scheduled( 'sspce_ea_run', array( (int) eat_record( 'sspce-ea-build-ready' )->id ) ) ) {
			eat_fail( 'the beta build queued no run of the build-ready email' );
		}
		eat_pass( "release $id at testing with build 1.46.0-beta.13, one tester; its build-ready run is queued, not yet run" );
		break;

	case 'customer-release':
		// The plugin is released to customers past the beta's base version before the run happens.
		// The early access release itself stays at testing: nobody moved it to released.
		eat_set_assets_version( '1.47.0' );
		if ( 'testing' !== get_post_meta( eat_release( 'e' ), '_ssp_ea_stage', true ) ) {
			eat_fail( 'release e should still be at testing' );
		}
		eat_pass( 'update server now offers 1.47.0 (past the beta base 1.46.0); release e still at testing' );
		break;

	case 'expect-build-superseded':
		// Dave, 3 December 2026: "a later release supersedes an earlier release, so if something
		// was queued for release 1 and then later release 2 comes along, release 1 should be stopped".
		$m = eat_new_mails( EAT_LATE );
		if ( $m ) {
			eat_fail( 'the customer release 1.47.0 is out, yet the build-ready email for 1.46.0-beta.13 was still sent: ' . wp_json_encode( array_map( static function ( $x ) { return $x['subject'] . ' (' . basename( $x['html'] ) . ')'; }, $m ) ) );
		}
		eat_pass( 'no build-ready email for a beta the customer release has overtaken' );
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
