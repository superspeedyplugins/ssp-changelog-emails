<?php
/**
 * The digest replaces the per-plugin changelog emails for the plugins it covers, but only while an
 * Active digest record exists: until one is turned on, pass holders keep the 1.9.1 behaviour.
 */
require __DIR__ . '/lib.php';
$f = fx();
$step = $args[0] ?? 'none';
if ( 'none' === $step ) {
	release( 'digest-alpha', '1.1.0', array( 'Alpha change' ) );
$per_plugin = function ( $name, $scope ) use ( $f ) {
	return SSE_Support_Rules::create( array(
		'name'        => 'digest-perplugin-' . $name,
		'status'      => 'active',
		'type'        => 'changelog',
		'product_ids' => array( $f['products']['alpha'] ),
		'subject'     => '{product_name}: {version}',
		'body'        => '<p>Hello {first_name}</p>{changelog}',
		'settings'    => array( 'audience_scope' => $scope, 'send_current_on_first_run' => true ),
	) );
};
	update_option( 'digest_case_records', array( $per_plugin( 'all', 'all' ), $per_plugin( 'active', 'active_licence' ), $per_plugin( 'over6', 'expired_over_6_months' ) ) );
}
list( $all, $active, $over6 ) = get_option( 'digest_case_records' );

if ( 'none' === $step ) {
// No digest record: 1.9.1 behaviour. Alpha owners: pass_direct, direct, lapsed_old.
eq( subs( 'direct', 'lapsed_old', 'pass_direct' ), plan_ids( $all ), 'no digest: all-owners email reaches the pass holder with a direct row' );
eq( subs( 'direct', 'pass_direct' ), plan_ids( $active ), 'no digest: active_licence includes the pass holder (1.9.1)' );
eq( subs( 'lapsed_old' ), plan_ids( $over6 ), 'no digest: expired band has only the expired direct owner (1.9.1)' );

}

if ( 'paused' === $step ) {
// A paused digest changes nothing.
$digest = record( 'daily', 'changelog_digest', array(), 'paused' );
update_option( 'digest_case_record', $digest );
eq( subs( 'direct', 'pass_direct' ), plan_ids( $active ), 'paused digest: per-plugin audience unchanged' );

}

if ( 'activate' === $step ) {
	SSE_Support_Rules::update( (int) get_option( 'digest_case_record' ), array( 'status' => 'active' ) );
	ck( true, 'digest record set Active' );
}

if ( 'active' === $step ) {
// An Active digest takes the pass holder out of every per-plugin audience for a covered plugin.
eq( subs( 'direct', 'lapsed_old' ), plan_ids( $all ), 'active digest: all-owners email skips the pass holder' );
eq( subs( 'direct' ), plan_ids( $active ), 'active digest: active_licence skips the pass holder' );
eq( subs( 'lapsed_old' ), plan_ids( $over6 ), 'active digest: a lapsed pass with an expired DIRECT row still follows that row' );
}
done();
