<?php
/**
 * Pass expired emails (Dave, 3 December 2026): "two expired pass emails - one recently expired (within
 * 6 months) one after". One type, `pass_expired`, with a band setting; each record covers one band.
 */
require __DIR__ . '/lib.php';
$f = fx();

ck( (bool) SSE_Support_Types::get( 'pass_expired' ), 'pass_expired type is registered' );
$def = SSE_Support_Types::get( 'pass_expired' );
eq( 'per_user', $def['mode'] ?? null, 'pass expired is per_user' );
eq( 'product_support', $def['category'] ?? null, 'pass expired is product_support' );
$step = $args[0] ?? 'day1';
if ( 'day1' === $step ) {
	$recent = record( 'pass-recent', 'pass_expired', array( 'band' => 'within_6_months' ) );
	$older  = record( 'pass-older', 'pass_expired', array( 'band' => 'over_6_months' ) );
	update_option( 'digest_case_records', array( $recent, $older ) );
} else {
	list( $recent, $older ) = get_option( 'digest_case_records' );
}

if ( 'day1' === $step ) {
// Day 1: nothing released since the passes lapsed (1.0.0 is from January 2025).
run( $recent );
run( $older );
eq( array(), logged_ids( $recent ), 'day 1: nothing new since the lapse, nobody emailed (recent band)' );
eq( array(), logged_ids( $older ), 'day 1: nothing new since the lapse, nobody emailed (older band)' );
}

if ( 'day2' === $step ) {
// Day 2: alpha releases.
a_day_passes( $recent );
a_day_passes( $older );
release( 'digest-alpha', '1.1.0', array( 'Alpha change one' ) );
eq( subs( 'lapsed_recent' ), plan_ids( $recent ), 'recent band: only the pass that lapsed 2 months ago' );
eq( subs( 'lapsed_old' ), plan_ids( $older ), 'older band: only the pass that lapsed 8 months ago' );
$mail = email_for( $recent, 'lapsed_recent' );
ck( false !== strpos( $mail['html'], 'Digest Alpha' ) && false !== strpos( $mail['html'], '1.1.0' ), 'pass expired email lists what changed since the lapse', $mail['html'] ?? $mail );
ck( false !== strpos( $mail['html'], '/renewals/' ), 'pass expired email carries the renewal link', $mail['html'] ?? null );
eq( array(), $mail['unknown_tokens'] ?? array( 'missing' ), 'every pass expired token filled' );
run( $recent );
run( $older );
eq( subs( 'lapsed_recent' ), logged_ids( $recent ), 'recent band queued exactly the recently lapsed pass' );
eq( subs( 'lapsed_old' ), logged_ids( $older ), 'older band queued exactly the long-lapsed pass' );
}

if ( 'day2-again' === $step ) {
run( $recent );
eq( 1, count( logged_ids( $recent ) ), 'second run the same day queues nobody' );
}
done();
