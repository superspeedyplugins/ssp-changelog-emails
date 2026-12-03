<?php
/**
 * Early access lifecycle emails: two Support Email types for the store's early access system
 * (ssp-licensing, My Account > Early access).
 *
 *   early_access_build_ready  "Your build is ready to try": to each grantee when a release's stage
 *                             moves into built or testing, or it gets a new build at that stage.
 *                             Not sent once the update server ({slug}.json) offers that version
 *                             or a later one.
 *   early_access_released     "The change you asked for is released": to the customer whose request
 *                             the release came from, once it is released AND the plugin version
 *                             containing it is on the update server ({slug}.json).
 *
 * Signals: ssp-licensing 1.38.0's `ssp_ea_stage_changed( $release_id, $new, $old )` and
 * `ssp_ea_release_updated( $release_id, $version )`. Each is recorded as an event (option
 * sspce_ea_events) with its recipients at that moment, then an event run of every Active record of
 * the type is queued a minute ahead. The run is core's own run_support_email(), so the send mode,
 * the suppression gate (transactional since 1.7.1: only a bounce, complaint or manual suppression
 * stops it), the frequency cap and the log all apply; the record's scheduled
 * run is the catch-up (a released email waiting for the update server, a run that hit the lock).
 *
 * Mode per_user: the email is about a person and a release, not a product. The type supplies its own
 * recipients (Super Speedy Emails 1.44.3's `recipients` callback): everyone with an item due, whether
 * or not they own a product, so a lead given a build through Chat is reached. next_stage names the
 * item for each. Who got what is a per-user marker keyed by send mode, so a Log-only rehearsal never
 * consumes a Live send.
 *
 * Plan: superspeedy-plugin-meta/ssp-changelog-emails/.docs/2026-11-28-early-access-lifecycle-emails.md
 * Copy source: super-speedy-ops/emails/early-access-lifecycle/
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class SSPCE_Early_Access {

    const BUILD    = 'early_access_build_ready';
    const RELEASED = 'early_access_released';

    const EVENTS   = 'sspce_ea_events';
    const SENT     = '_sspce_ea_sent';
    const SEEDED   = 'sspce_ea_seeded';
    const RUN_HOOK = 'sspce_ea_run';
    /**
     * Hourly: runs a record when someone is due an item and no event run is queued. WordPress
     * core's cron deletes a single event that another process queues while a long cron job is
     * mid-run (reproduced 30 November 2026), and the record's own scheduled run is daily.
     */
    const CATCHUP_HOOK = 'sspce_ea_catchup';
    const DELAY    = MINUTE_IN_SECONDS;
    /** An event not sent within this long is dropped (its recipient was unreachable or unsubscribed). */
    const EVENT_TTL = 60 * DAY_IN_SECONDS;

    const BUILD_STAGES = array( 'built', 'testing' );

    /** @var array kind => user_id => item. The item next_stage chose this request, for content and on_sent. */
    private static $picked = array();

    /** @var array{record:int,users:int[]}|null The event run in progress and who it queued. */
    private static $run = null;

    public static function init() {
        if ( ! function_exists( 'sse_register_support_email_type' ) ) {
            return;
        }
        // The types need Super Speedy Emails 1.44.3's `recipients` callback: on an older engine they
        // would reach only product owners, so they are not registered and wp-admin says why.
        if ( ! method_exists( 'SSE_Support_Types', 'has_own_recipients' ) ) {
            add_action( 'admin_notices', array( __CLASS__, 'engine_too_old_notice' ) );
            return;
        }
        add_action( 'sse_register_support_email_types', array( __CLASS__, 'register_types' ) );
        add_action( 'init', array( __CLASS__, 'maybe_seed' ), 20 );
        add_action( 'ssp_ea_stage_changed', array( __CLASS__, 'on_stage_changed' ), 10, 3 );
        add_action( 'ssp_ea_release_updated', array( __CLASS__, 'on_release_updated' ), 10, 2 );
        // ssp-licensing 1.47.1: a tester granted after the release was built.
        add_action( 'ssp_ea_granted', array( __CLASS__, 'on_granted' ), 10, 2 );
        add_action( self::RUN_HOOK, array( __CLASS__, 'run' ), 10, 1 );
        add_action( self::CATCHUP_HOOK, array( __CLASS__, 'catchup' ) );
        add_action( 'init', array( __CLASS__, 'schedule_catchup' ) );
    }

    public static function engine_too_old_notice() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        echo '<div class="notice notice-error"><p>' . esc_html__( 'Changelog Emails: the early access emails (build ready, change released) need Super Speedy Emails 1.44.3 or later, so they are switched off until it is updated.', 'ssp-changelog-emails' ) . '</p></div>';
    }

    /* --------------------------------------------------------------------- */
    /* Types                                                                  */
    /* --------------------------------------------------------------------- */

    public static function placeholders( $kind ) {
        $common = array(
            '{release_title}'   => __( 'The early access release title', 'ssp-changelog-emails' ),
            '{request_summary}' => __( "The release's one-line summary, or the customer's request in their own words (up to 200 characters)", 'ssp-changelog-emails' ),
            '{release_url}'     => __( "Their release page in My Account > Early access", 'ssp-changelog-emails' ),
            '{version}'         => self::BUILD === $kind
                ? __( 'The build version', 'ssp-changelog-emails' )
                : __( 'The plugin version on the update server that contains the change', 'ssp-changelog-emails' ),
        );
        if ( self::BUILD === $kind ) {
            $common['{ai_prompt}'] = __( 'The release\'s "give this to your AI" test prompt (a generic staging test prompt when the release has none)', 'ssp-changelog-emails' );
        } else {
            $common['{request_url}'] = __( 'Where to ask for the next change (the ssp_my_account_request_url filter, else /contact/)', 'ssp-changelog-emails' );
        }
        return $common;
    }

    public static function register_types() {
        $base = array(
            'mode'      => 'per_user',
            // Transactional (1.7.1, Dave 2 December 2026: "Transactional emails cannot be
            // unsubscribed"): each email is about a build or change the recipient asked for or was
            // given to test, so an unsubscribe does not stop it and it carries no unsubscribe link.
            // A bounce, complaint or manual suppression still does. Needs Super Speedy Emails
            // 1.49.1; an older one sends it as product_support with a _doing_it_wrong notice.
            'category'  => 'transactional',
            'stages'    => 1,
            'freq_cap'  => array( 'max' => 5, 'days' => 1 ),
        );
        sse_register_support_email_type( self::BUILD, $base + array(
            'label'        => __( 'Early access: your build is ready', 'ssp-changelog-emails' ),
            'placeholders' => self::placeholders( self::BUILD ),
            'footer'       => self::default_footer( self::BUILD ),
            'callbacks'    => self::callbacks( self::BUILD ),
        ) );
        sse_register_support_email_type( self::RELEASED, $base + array(
            'label'        => __( 'Early access: the change you asked for is released', 'ssp-changelog-emails' ),
            'placeholders' => self::placeholders( self::RELEASED ),
            'footer'       => self::default_footer( self::RELEASED ),
            'callbacks'    => self::callbacks( self::RELEASED ),
        ) );
    }

    private static function callbacks( $kind ) {
        return array(
            // Everyone with one of these due, product owner or not (a lead given a build).
            'recipients' => static function ( $context ) use ( $kind ) {
                return SSPCE_Early_Access::recipients( $kind );
            },
            'next_stage' => static function ( $context, $sent ) use ( $kind ) {
                return SSPCE_Early_Access::next_stage( $kind, $context );
            },
            'content'    => static function ( $content, $context ) use ( $kind ) {
                return SSPCE_Early_Access::content( $kind, $content, $context );
            },
            'on_sent'    => static function ( $context ) use ( $kind ) {
                SSPCE_Early_Access::on_sent( $kind, $context );
            },
        );
    }

    public static function default_footer( $kind ) {
        return self::BUILD === $kind
            ? "You're receiving this because you're testing an early build of {product_name}."
            : "You're receiving this because you asked for this change in {product_name}.";
    }

    /* --------------------------------------------------------------------- */
    /* Default copy (source: super-speedy-ops/emails/early-access-lifecycle/) */
    /* --------------------------------------------------------------------- */

    public static function default_copy( $kind ) {
        if ( self::BUILD === $kind ) {
            return array(
                'name'    => 'Early access: your build is ready',
                'subject' => 'Your {product_name} build is ready to try',
                'body'    => "Hi {first_name|there},\n\n"
                    . "The build you asked about is ready: {release_title}, in {product_name} {version}.\n\n"
                    . "Everything's on your early access page, the download, what I built and a few things to try:\n{release_url}\n\n"
                    . "Try it on a staging site first, not your live shop. If you'd rather not click through it yourself, give this to your AI assistant and paste its report back on the page:\n\n"
                    . "{ai_prompt}\n\n"
                    . "Then tell me on the page what worked and what didn't. Screenshots or a quick recording help a ton.\n\n"
                    . "Cheers,\nDave\n\n"
                    . "p.s. if something's broken, that's exactly what this is for. Just reply and tell me, I read every one.",
            );
        }
        return array(
            'name'    => 'Early access: the change you asked for is released',
            'subject' => 'The change you asked for is in {product_name} {version}',
            'body'    => "Hi {first_name|there},\n\n"
                . "The change you asked for is now in a proper release, {product_name} {version}.\n\n"
                . "You asked for: {request_summary}\n\n"
                . "Your site will offer it as a normal plugin update, so you can move off the early access build whenever suits you. Thanks for asking for it, and for testing it.\n\n"
                . "So what would you change next? Ask me here, and if it's easier, get your AI to write it for you:\n{request_url}\n\n"
                . "Cheers,\nDave\n\n"
                . "p.s. your early access page stays up if you want to look back at it: {release_url}",
        );
    }

    /**
     * Create one draft record of each type, once. Dave reviews the copy and sets them Active.
     * No products are ticked: the type supplies its own recipients.
     */
    public static function maybe_seed() {
        if ( get_option( self::SEEDED ) || ! class_exists( 'SSE_Support_Rules' ) || ! SSE_Support_Types::get( self::BUILD ) ) {
            return;
        }
        $have = array();
        foreach ( SSE_Support_Rules::get_all() as $r ) {
            $have[ (string) ( $r->uid ?? '' ) ] = true;
        }
        foreach ( array( self::BUILD => 'sspce-ea-build-ready', self::RELEASED => 'sspce-ea-released' ) as $kind => $uid ) {
            if ( isset( $have[ $uid ] ) ) {
                continue;
            }
            $copy = self::default_copy( $kind );
            $id   = SSE_Support_Rules::create( array(
                'uid'           => $uid,
                'type'          => $kind,
                'name'          => $copy['name'],
                'status'        => 'draft',
                'product_ids'   => array(),
                'subject'       => $copy['subject'],
                'body'          => $copy['body'],
                'footer'        => self::default_footer( $kind ),
                'stages'        => array( array( 'subject' => $copy['subject'], 'body' => $copy['body'] ) ),
                'freq_cap_max'  => 5,
                'freq_cap_days' => 1,
                'settings'      => array(),
            ) );
            if ( ! $id ) {
                global $wpdb;
                // Loud, and the flag stays unset so the next request tries again.
                trigger_error( 'ssp-changelog-emails: could not create the ' . esc_html( $kind ) . ' Support Email record: ' . esc_html( $wpdb->last_error ), E_USER_WARNING );
                return;
            }
        }
        update_option( self::SEEDED, 1, false );
    }

    /* --------------------------------------------------------------------- */
    /* Events                                                                 */
    /* --------------------------------------------------------------------- */

    public static function on_stage_changed( $release_id, $new_stage, $old_stage = '' ) {
        $release_id = (int) $release_id;
        if ( self::skip_release( $release_id ) ) {
            return;
        }
        $version = (string) get_post_meta( $release_id, '_ssp_ea_version', true );
        if ( in_array( $new_stage, self::BUILD_STAGES, true ) && ! in_array( (string) $old_stage, self::BUILD_STAGES, true ) ) {
            self::add_event( self::BUILD, $release_id, $version, SSP_Early_Access::granted_users( $release_id ) );
        }
        if ( 'released' === $new_stage ) {
            self::add_event( self::RELEASED, $release_id, $version, self::requesters( $release_id ) );
        }
    }

    public static function on_release_updated( $release_id, $version = '' ) {
        $release_id = (int) $release_id;
        if ( self::skip_release( $release_id ) ) {
            return;
        }
        $stage = (string) get_post_meta( $release_id, '_ssp_ea_stage', true );
        if ( in_array( $stage, self::BUILD_STAGES, true ) ) {
            $version = '' !== (string) $version ? (string) $version : (string) get_post_meta( $release_id, '_ssp_ea_version', true );
            self::add_event( self::BUILD, $release_id, $version, SSP_Early_Access::granted_users( $release_id ) );
        }
    }

    /** A tester given a release that is already built or testing gets that build's email. */
    public static function on_granted( $release_id, $user_id ) {
        $release_id = (int) $release_id;
        if ( self::skip_release( $release_id ) ) {
            return;
        }
        $stage = (string) get_post_meta( $release_id, '_ssp_ea_stage', true );
        if ( in_array( $stage, self::BUILD_STAGES, true ) ) {
            self::add_event( self::BUILD, $release_id, (string) get_post_meta( $release_id, '_ssp_ea_version', true ), array( (int) $user_id ) );
        }
    }

    private static function skip_release( $release_id ) {
        if ( ! class_exists( 'SSP_Early_Access' ) || SSP_Early_Access::RELEASE !== get_post_type( $release_id ) ) {
            return true;
        }
        // Free trials have their own follow-up series.
        return class_exists( 'SSP_Trials' ) && method_exists( 'SSP_Trials', 'is_trial_release' ) && SSP_Trials::is_trial_release( $release_id );
    }

    /**
     * The customer(s) a release's request came from: `_ssp_ea_requested_by`, which ssp-licensing
     * 1.38.0 stores on every release created from a request. Only a release without it (created
     * before 1.38.0) falls back to: a request and exactly one grantee (the shape Chat and the request
     * form created). A group release with a request but no requester names nobody.
     *
     * @return int[]
     */
    public static function requesters( $release_id ) {
        $ids = array_values( array_filter( array_map( 'intval', get_post_meta( $release_id, '_ssp_ea_requested_by', false ) ) ) );
        if ( $ids ) {
            return array_values( array_unique( $ids ) );
        }
        if ( '' === trim( (string) get_post_meta( $release_id, '_ssp_ea_request', true ) ) ) {
            return array();
        }
        $granted = SSP_Early_Access::granted_users( $release_id );
        if ( 1 === count( $granted ) ) {
            return $granted;
        }
        trigger_error( sprintf( 'ssp-changelog-emails: early access release %d has a request and %d grantees but no _ssp_ea_requested_by, so no "the change you asked for is released" email is sent.', (int) $release_id, count( $granted ) ), E_USER_WARNING );
        return array();
    }

    private static function events() {
        $e = get_option( self::EVENTS, array() );
        return is_array( $e ) ? $e : array();
    }

    private static function add_event( $kind, $release_id, $version, $users ) {
        $users = array_values( array_unique( array_filter( array_map( 'intval', (array) $users ) ) ) );
        if ( ! $users ) {
            return;
        }
        if ( self::RELEASED === $kind ) {
            $slug = self::plugin_slug( $release_id );
            if ( '' === $slug || '' === (string) $version ) {
                trigger_error( sprintf( 'ssp-changelog-emails: early access release %d was released but its plugin (%s) or version (%s) is unknown, so its "released" email cannot tell when the update server has it and will not send.', (int) $release_id, '' === $slug ? 'no slug' : $slug, '' === (string) $version ? 'none' : $version ), E_USER_WARNING );
                return;
            }
            if ( ! SSP_Changelog_Emails::plugin_ships( $slug ) ) {
                // Recorded anyway: the email goes once {slug}.json exists and reaches the version.
                trigger_error( sprintf( 'ssp-changelog-emails: early access release %d names plugin %s, which has no %s.json on the update server yet, so its "released" email waits until it does.', (int) $release_id, esc_html( $slug ), esc_html( $slug ) ), E_USER_WARNING );
            }
        }
        $events = self::events();
        $now    = time();
        foreach ( $events as $rid => $kinds ) {
            foreach ( (array) $kinds as $k => $items ) {
                $events[ $rid ][ $k ] = array_filter( (array) $items, static function ( $i ) use ( $now ) {
                    return (int) ( $i['at'] ?? 0 ) > $now - SSPCE_Early_Access::EVENT_TTL;
                } );
            }
            $events[ $rid ] = array_filter( $events[ $rid ] );
        }
        $events = array_filter( $events );
        $key    = $kind . ':' . $version;
        if ( isset( $events[ $release_id ][ $kind ][ $key ] ) ) {
            // The same build again: only someone new (a tester granted since) needs a run.
            $had   = array_map( 'intval', (array) $events[ $release_id ][ $kind ][ $key ]['users'] );
            $added = array_diff( $users, $had );
            if ( ! $added ) {
                return;
            }
            $events[ $release_id ][ $kind ][ $key ]['users'] = array_values( array_merge( $had, $added ) );
        } else {
            $events[ $release_id ][ $kind ][ $key ] = array( 'version' => (string) $version, 'at' => $now, 'users' => $users );
        }
        update_option( self::EVENTS, $events, false );
        self::queue_runs( $kind );
    }

    /** Records of a type; Active ones only by default. */
    public static function records( $kind, $active_only = true ) {
        $out = array();
        foreach ( SSE_Support_Rules::ids_of_type( $kind ) as $id ) {
            $r = SSE_Support_Rules::get( $id );
            if ( $r && ( ! $active_only || 'active' === (string) $r->status ) ) {
                $out[] = $r;
            }
        }
        return $out;
    }

    private static function queue_runs( $kind ) {
        foreach ( self::records( $kind ) as $r ) {
            $args = array( (int) $r->id );
            if ( false === wp_next_scheduled( self::RUN_HOOK, $args ) ) {
                wp_schedule_single_event( time() + self::DELAY, self::RUN_HOOK, $args );
            }
        }
    }

    /**
     * The event run: core's run of one record, as the follow-up series' order runs do. Paused
     * scheduled sending pauses this too. last_run_at is put back so the scheduled run still runs.
     */
    public static function run( $record_id ) {
        if ( SSE_Support_Emails::is_paused() ) {
            return;
        }
        $record = SSE_Support_Rules::get( (int) $record_id );
        $kind   = $record ? SSE_Support_Types::record_type( $record ) : '';
        if ( ! $record || 'active' !== (string) $record->status || ! in_array( $kind, array( self::BUILD, self::RELEASED ), true ) ) {
            return;
        }
        global $wpdb;
        $last_run  = $record->last_run_at;
        self::$run = array( 'record' => (int) $record_id, 'users' => array() );
        try {
            $result = SSE_Support_Emails::run_support_email( $record );
            $queued = self::$run['users'];
        } finally {
            self::$run = null;
        }
        if ( ! empty( $result['locked'] ) ) {
            wp_schedule_single_event( time() + self::DELAY, self::RUN_HOOK, array( (int) $record_id ) );
            return;
        }
        $stamped = SSE_Support_Rules::get( (int) $record_id )->last_run_at;
        if ( $stamped !== $last_run ) {
            $restored = $wpdb->update( SSE_Support_Rules::table(), array( 'last_run_at' => $last_run ), array( 'id' => (int) $record_id, 'last_run_at' => $stamped ) );
            if ( false === $restored ) {
                throw new RuntimeException( 'ssp-changelog-emails early access run could not restore last_run_at: ' . $wpdb->last_error );
            }
        }
        // One email per person per run: anyone this run reached who has another due gets the next run.
        foreach ( array_unique( $queued ) as $uid ) {
            if ( self::due( $kind, $uid ) ) {
                wp_schedule_single_event( time() + self::DELAY, self::RUN_HOOK, array( (int) $record_id ) );
                break;
            }
        }
    }

    /** Recurring, so cron re-adds it after each run; added again here if it is ever missing. */
    public static function schedule_catchup() {
        if ( false === wp_next_scheduled( self::CATCHUP_HOOK ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CATCHUP_HOOK );
        }
    }

    /**
     * Run each Active record that has someone due, would send to someone, and has no queued event
     * run. Sent markers keep it from sending anything twice. Logged, so a lost event run stays
     * visible.
     */
    public static function catchup() {
        foreach ( array( self::BUILD, self::RELEASED ) as $kind ) {
            $due = array();
            foreach ( self::events() as $kinds ) {
                foreach ( (array) ( $kinds[ $kind ] ?? array() ) as $item ) {
                    foreach ( (array) $item['users'] as $uid ) {
                        if ( ! isset( $due[ (int) $uid ] ) && self::due( $kind, (int) $uid ) ) {
                            $due[ (int) $uid ] = true;
                        }
                    }
                }
            }
            if ( ! $due ) {
                continue;
            }
            foreach ( self::records( $kind ) as $r ) {
                if ( false !== wp_next_scheduled( self::RUN_HOOK, array( (int) $r->id ) ) ) {
                    continue;
                }
                // Someone unsubscribed stays "due" until the event expires: only run when the
                // record would actually send to someone.
                $plan = SSE_Support_Emails::plan_support_email( $r, true );
                if ( (int) ( $plan['total_will_send'] ?? 0 ) < 1 ) {
                    continue;
                }
                error_log( sprintf( 'ssp-changelog-emails: early access catch-up: %d user(s) due a %s email and no event run queued for record %d; running it now.', count( $due ), $kind, (int) $r->id ) );
                self::run( (int) $r->id );
            }
        }
    }

    /* --------------------------------------------------------------------- */
    /* What is due                                                            */
    /* --------------------------------------------------------------------- */

    private static function sent_key( $kind, $release_id, $version ) {
        return SSE_Sender::current_mode() . '|' . (int) $release_id . '|' . $kind . '|' . $version;
    }

    /**
     * The item of this kind due for this user now, or null: across releases the oldest, and per
     * release only that release's NEWEST item for the user. An older build of a release that has
     * a newer one is superseded and never sent (1.8.1): on live, 2 December 2026, one release took
     * eleven builds while its tester could not be emailed, and the backlog then sent one email per
     * build, oldest first. If the newest is already sent, or not ready (the release moved on), the
     * release has nothing due; an older item never takes its place. A build the update server's
     * customer release has reached or passed is not ready either (1.9.1, item_ready()).
     *
     * @return array{release_id:int,version:string,at:int}|null
     */
    public static function due( $kind, $user_id ) {
        $user_id = (int) $user_id;
        if ( $user_id < 1 ) {
            return null;
        }
        $sent = get_user_meta( $user_id, self::SENT, true );
        $sent = is_array( $sent ) ? $sent : array();
        $best = null;
        foreach ( self::events() as $rid => $kinds ) {
            $newest = self::newest_item( (array) ( $kinds[ $kind ] ?? array() ), $user_id );
            if ( null === $newest ) {
                continue;
            }
            if ( isset( $sent[ self::sent_key( $kind, $rid, $newest['version'] ) ] ) ) {
                continue;
            }
            if ( ! self::item_ready( $kind, (int) $rid, (string) $newest['version'], $user_id ) ) {
                continue;
            }
            if ( null === $best || (int) $newest['at'] < $best['at'] ) {
                $best = array( 'release_id' => (int) $rid, 'version' => (string) $newest['version'], 'at' => (int) $newest['at'] );
            }
        }
        return $best;
    }

    /**
     * Of one release's items of one kind, the newest that names this user: the latest recorded,
     * and of items recorded in the same second the higher version. Null when none names them.
     */
    private static function newest_item( array $items, $user_id ) {
        $newest = null;
        foreach ( $items as $item ) {
            if ( ! in_array( (int) $user_id, array_map( 'intval', (array) ( $item['users'] ?? array() ) ), true ) ) {
                continue;
            }
            if ( null === $newest
                || (int) $item['at'] > (int) $newest['at']
                || ( (int) $item['at'] === (int) $newest['at'] && version_compare( (string) $item['version'], (string) $newest['version'], '>' ) ) ) {
                $newest = $item;
            }
        }
        return $newest;
    }

    /**
     * The type's recipients: every user with an item of this kind due now. Read-only, so it also
     * serves the engine's previews and counts.
     *
     * @return int[]
     */
    public static function recipients( $kind ) {
        $users = array();
        foreach ( self::events() as $kinds ) {
            foreach ( (array) ( $kinds[ $kind ] ?? array() ) as $item ) {
                foreach ( (array) $item['users'] as $uid ) {
                    $users[ (int) $uid ] = true;
                }
            }
        }
        $out = array();
        foreach ( array_keys( $users ) as $uid ) {
            if ( $uid > 0 && null !== self::due( $kind, $uid ) ) {
                $out[] = $uid;
            }
        }
        return $out;
    }

    private static function item_ready( $kind, $release_id, $version, $user_id ) {
        if ( ! SSP_Early_Access::can_see( $release_id, $user_id ) ) {
            return false;
        }
        $stage = (string) get_post_meta( $release_id, '_ssp_ea_stage', true );
        if ( self::BUILD === $kind && ! in_array( $stage, self::BUILD_STAGES, true ) ) {
            // A build overtaken by its release (or moved back to requested) is old news.
            return false;
        }
        if ( self::RELEASED === $kind && 'released' !== $stage ) {
            return false;
        }
        // Whether the update server offers customers this version or a later one. A beta sorts
        // below its base (6.100.0-beta.13 < 6.100.0), so this is also "at or past the beta's base".
        $slug     = self::plugin_slug( $release_id );
        $current  = '' !== $slug ? SSP_Changelog_Emails::current_version( $slug ) : '';
        $released = '' !== $current && '' !== (string) $version && version_compare( $current, $version, '>=' );
        // Released waits for it. A build notice stops at it (1.9.1, Dave, 3 December 2026: "a later
        // release supersedes an earlier release"): the customer release has overtaken the build,
        // whether or not anyone moved the early access release on. With no plugin, feed or build
        // version to compare, a build notice stays due.
        return self::BUILD === $kind ? ! $released : $released;
    }

    /**
     * The plugin a release is a build of. ssp-licensing 1.38.0 names it: the release spec's `plugin`
     * key, or the `_ssp_ea_plugin` meta behind it. Either present is authoritative, whether or not
     * its {slug}.json exists yet. Only a release with neither (created before 1.38.0) falls back to a
     * build zip named `<slug>-<version>.zip` (or `<slug>.zip`) whose {slug}.json ships, then the
     * first "Keep it" bundle product the changelog product map knows.
     */
    public static function plugin_slug( $release_id ) {
        $spec  = SSP_Early_Access::release_spec( $release_id );
        $named = sanitize_title( (string) ( $spec['plugin'] ?? '' ) );
        if ( '' === $named ) {
            $named = sanitize_title( (string) get_post_meta( $release_id, '_ssp_ea_plugin', true ) );
        }
        if ( '' !== $named ) {
            return $named;
        }
        foreach ( SSP_Early_Access::release_downloads( $release_id ) as $f ) {
            $name = strtolower( (string) $f['name'] );
            if ( preg_match( '/^([a-z0-9-]+?)(?:-v?\d[0-9a-z.\-]*)?\.zip$/', $name, $m ) && SSP_Changelog_Emails::plugin_ships( $m[1] ) ) {
                return $m[1];
            }
        }
        foreach ( array_map( 'intval', (array) get_post_meta( $release_id, '_ssp_ea_bundle', true ) ) as $pid ) {
            $slug = SSP_Changelog_Emails::slug_for_product( $pid );
            if ( '' !== $slug ) {
                return $slug;
            }
        }
        return '';
    }

    public static function plugin_name( $release_id ) {
        $slug = self::plugin_slug( $release_id );
        if ( '' === $slug ) {
            return '';
        }
        $pid = array_search( $slug, SSP_Changelog_Emails::product_map(), true );
        if ( ! $pid ) {
            $p   = get_page_by_path( $slug, OBJECT, 'product' );
            $pid = $p ? $p->ID : 0;
        }
        $title = $pid ? html_entity_decode( wp_strip_all_tags( get_the_title( $pid ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
        return '' !== $title ? $title : ucwords( str_replace( '-', ' ', $slug ) );
    }

    /* --------------------------------------------------------------------- */
    /* Callbacks                                                              */
    /* --------------------------------------------------------------------- */

    private static function user_id( $context ) {
        $sub = $context->subscriber ?? null;
        if ( ! $sub ) {
            return 0;
        }
        if ( ! empty( $sub->wp_user_id ) ) {
            return (int) $sub->wp_user_id;
        }
        $u = get_user_by( 'email', (string) $sub->email );
        return $u ? (int) $u->ID : 0;
    }

    public static function next_stage( $kind, $context ) {
        $uid  = self::user_id( $context );
        $item = $uid ? self::due( $kind, $uid ) : null;
        if ( null === $item ) {
            return null;
        }
        self::$picked[ $kind ][ $uid ] = $item;
        return 0;
    }

    /** What a Preview shows when nothing is due: their latest release, as a sample. */
    private static function preview_item( $uid ) {
        $releases = $uid ? SSP_Early_Access::user_releases( $uid ) : array();
        if ( ! $releases ) {
            $releases = get_posts( array( 'post_type' => SSP_Early_Access::RELEASE, 'post_status' => 'publish', 'numberposts' => 1, 'suppress_filters' => true ) );
        }
        if ( ! $releases ) {
            return null;
        }
        $rid = (int) $releases[0]->ID;
        return array( 'release_id' => $rid, 'version' => (string) get_post_meta( $rid, '_ssp_ea_version', true ), 'at' => time() );
    }

    public static function values( $kind, $item ) {
        $rid  = (int) $item['release_id'];
        $post = get_post( $rid );
        $spec = SSP_Early_Access::release_spec( $rid );
        $summary = trim( (string) $spec['summary'] );
        if ( '' === $summary ) {
            $summary = trim( preg_replace( '/\s+/', ' ', (string) $spec['request'] ) );
            if ( function_exists( 'mb_strlen' ) && mb_strlen( $summary ) > 200 ) {
                $summary = rtrim( mb_substr( $summary, 0, 199 ) ) . '…';
            }
        }
        $values = array(
            'release_title'   => $post ? html_entity_decode( $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '',
            'request_summary' => $summary,
            'release_url'     => $post ? SSP_Early_Access::account_url( $post ) : SSP_Early_Access::account_url(),
            'version'         => (string) $item['version'],
        );
        $name = self::plugin_name( $rid );
        if ( self::BUILD === $kind ) {
            $prompt = ! empty( $spec['prompts'][0]['text'] ) ? trim( (string) $spec['prompts'][0]['text'] ) : '';
            if ( '' === $prompt ) {
                $prompt = sprintf(
                    'Install the %1$s %2$s build from my early access page (%3$s) on my staging site, not my live site. Follow the steps on that page, check each one, and write me a short report with screenshots of anything that looks wrong, so I can paste it back to the developer.',
                    '' !== $name ? $name : 'plugin',
                    $values['version'],
                    $values['release_url']
                );
            }
            $values['ai_prompt'] = $prompt;
        } else {
            $slug              = self::plugin_slug( $rid );
            $current           = '' !== $slug ? SSP_Changelog_Emails::current_version( $slug ) : '';
            $values['version'] = '' !== $current ? $current : $values['version'];
            $values['request_url'] = (string) apply_filters( 'ssp_my_account_request_url', home_url( '/contact/' ) );
        }
        return array( $values, $name );
    }

    public static function content( $kind, $content, $context ) {
        $uid = self::user_id( $context );
        if ( ! $uid ) {
            return $content; // product-level pass: per-person tokens wait for the recipient render
        }
        $item = self::$picked[ $kind ][ $uid ] ?? null;
        if ( ! $item && ! empty( $context->is_preview ) ) {
            $item = self::preview_item( $uid );
        }
        if ( ! $item ) {
            // A real send with nothing chosen: leave the tokens, so the engine halts it as a content fault.
            return $content;
        }
        list( $values, $name ) = self::values( $kind, $item );
        $content            = (array) $content;
        $content['subject'] = SSE_Placeholders::render( (string) ( $content['subject'] ?? '' ), $values );
        $content['body']    = SSE_Placeholders::render( (string) ( $content['body'] ?? '' ), $values );
        if ( '' !== $name ) {
            $content['name'] = $name; // core fills {product_name} with this, footer included
        }
        // The footer reason line, on this recipient's own copy of the record.
        $stored = (string) ( $context->rule->footer ?? '' );
        $footer = '' !== trim( $stored ) ? $stored : self::default_footer( $kind );
        $footer = SSE_Placeholders::render( $footer, $values );
        if ( $footer !== $stored ) {
            $context->rule         = clone $context->rule;
            $context->rule->footer = $footer;
        }
        return $content;
    }

    public static function on_sent( $kind, $context ) {
        $uid  = self::user_id( $context );
        $item = self::$picked[ $kind ][ $uid ] ?? null;
        if ( ! $uid || ! $item ) {
            return;
        }
        $sent = get_user_meta( $uid, self::SENT, true );
        $sent = is_array( $sent ) ? $sent : array();
        $sent[ self::sent_key( $kind, $item['release_id'], $item['version'] ) ] = time();
        update_user_meta( $uid, self::SENT, $sent );
        unset( self::$picked[ $kind ][ $uid ] );
        if ( null !== self::$run ) {
            self::$run['users'][] = $uid;
        }
    }
}
