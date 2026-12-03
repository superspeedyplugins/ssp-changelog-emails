<?php
/**
 * One daily changelog digest for pass and pack holders (plan 2026-12-03-changelog-digest-for-pass-holders.md).
 * Real runs and the real email log; content from the engine's own render (preview_content).
 */
require __DIR__ . '/lib.php';
$f = fx();
global $wpdb;

ck( (bool) SSE_Support_Types::get( 'changelog_digest' ), 'changelog_digest type is registered' );
$def = SSE_Support_Types::get( 'changelog_digest' );
eq( 'per_user', $def['mode'] ?? null, 'digest is per_user (one email per person)' );
eq( 'product_support', $def['category'] ?? null, 'digest is product_support (unsubscribable)' );
$step = $args[0] ?? 'day1';
if ( 'day1' === $step ) {
	$id = record( 'daily', 'changelog_digest' );
	update_option( 'digest_case_record', $id );
} else {
	$id = (int) get_option( 'digest_case_record' );
}

$meta_rows = function () use ( $wpdb, $f ) {
	return $wpdb->get_results( "SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE meta_key LIKE 'sspce\\_%' AND user_id IN (" . implode( ',', array_map( 'intval', $f['users'] ) ) . ') ORDER BY umeta_id', ARRAY_A );
};

if ( 'day1' === $step ) {
// Day 1: nothing released since the pass holders were first seen. Audience known, nobody emailed.
$plan = SSE_Support_Emails::plan_support_email( rec( $id ), true );
eq( 3, (int) ( $plan['products'][0]['owners'] ?? -1 ), 'audience is exactly the 3 current pass and pack holders' );
$before = $meta_rows();
run( $id );
eq( array(), logged_ids( $id ), 'day 1: nothing new, nobody emailed' );
}

if ( 'day2' === $step ) {
// Day 2: alpha releases.
a_day_passes( $id );
release( 'digest-alpha', '1.1.0', array( 'Alpha change one', 'Alpha change two', 'Alpha change three', 'Alpha change four' ) );
$snap = $meta_rows();
eq( subs( 'collection', 'pass', 'pass_direct' ), plan_ids( $id ), 'day 2 plan: every current pass and pack holder, not the direct owner or lapsed passes' );
eq( $snap, $meta_rows(), 'preview writes nothing' );
$mail = email_for( $id, 'pass' );
ck( false !== strpos( $mail['html'], 'Digest Alpha' ) && false !== strpos( $mail['html'], '1.1.0' ), 'pass holder email has the alpha 1.1.0 section', $mail['html'] ?? $mail );
ck( false !== strpos( $mail['html'], 'Alpha change one' ) && false === strpos( $mail['html'], 'Alpha change four' ), 'section shows the first items, the rest behind the link', $mail['html'] ?? null );
ck( false === strpos( $mail['html'], 'Digest Beta' ), 'nothing new for beta, so no beta section', $mail['html'] ?? null );
ck( false !== strpos( $mail['subject'], 'Digest Alpha 1.1.0' ), 'subject names the release', $mail['subject'] ?? null );
eq( array(), $mail['unknown_tokens'] ?? array( 'missing' ), 'every digest token filled' );
run( $id );
eq( subs( 'collection', 'pass', 'pass_direct' ), logged_ids( $id ), 'day 2: exactly the three pass and pack holders queued' );
}

if ( 'day2-again' === $step ) {
// Same day again (a fresh request): told already, and the per-day guard.
run( $id );
eq( 3, count( logged_ids( $id ) ), 'second run the same day queues nobody' );
}

if ( 'day3' === $step ) {
// Day 3: beta and gamma release; nothing new for alpha.
a_day_passes( $id );
release( 'digest-beta', '2.0.0', array( 'Beta change' ) );
release( 'digest-gamma', '3.1.0', array( 'Gamma change' ) );
$mail = email_for( $id, 'pass' );
ck( false !== strpos( $mail['html'], 'Digest Beta' ) && false === strpos( $mail['html'], 'Digest Alpha' ), 'day 3: beta only, alpha was already told', $mail['html'] ?? null );
ck( false === strpos( $mail['html'], 'Digest Gamma' ), 'gamma is not covered by the pass, so never in its digest', $mail['html'] ?? null );
run( $id );
eq( 6, count( logged_ids( $id ) ), 'day 3: the three holders queued again' );
}

if ( 'day4' === $step ) {
// Day 4: alpha and beta both release: one email with two sections.
a_day_passes( $id );
release( 'digest-alpha', '1.2.0', array( 'Alpha later' ) );
release( 'digest-beta', '2.1.0', array( 'Beta later' ) );
$mail = email_for( $id, 'collection' );
ck( false !== strpos( $mail['html'], 'Digest Alpha' ) && false !== strpos( $mail['html'], 'Digest Beta' ), 'two releases, one email with two sections', $mail['html'] ?? null );
run( $id );
eq( 9, count( logged_ids( $id ) ), 'day 4: one email each, not one per plugin' );
}
done();
