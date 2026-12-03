<?php
/**
 * Two Super Speedy Emails Support Email types for pass and pack holders:
 *
 *   changelog_digest  "Changelog digest (pass and pack holders)": one email covering every plugin their
 *                     current pass covers, with a section per plugin that released since they were last
 *                     told. Replaces the per-plugin changelog emails for those plugins while a record of
 *                     this type is Active (SSP_Changelog_Emails::should_send_to_user()).
 *   pass_expired      "Pass expired": the same sections for the plugins a lapsed pass covered, with the
 *                     renewal link. Its `band` setting picks "lapsed within 6 months" or "more than 6
 *                     months ago" (Dave, 3 December 2026: two emails), and while a record of a band is
 *                     Active, the per-plugin expired emails skip those people for plugins they hold only
 *                     through the pass.
 *
 * Both are per_user types that name their own recipients (Super Speedy Emails 1.44.3), product_support
 * (unsubscribable). Built the way the Super Speedy Emails add-on guide asks: one pure "due, or why not"
 * function, evaluate(), used by the gate, the content and on_sent alike; nothing written in a preview.
 *
 * What a person was last told about each plugin lives in user meta, one array per type and send mode
 * (sspce_digest_seen_<mode>, sspce_pass_expired_seen_<mode>), so a Log-only rehearsal never consumes the
 * live track. A plugin seen for the first time starts from the version the person runs (licence
 * telemetry); without telemetry, the digest starts from the current version (no backlog) and the pass
 * expired email from the last release before the pass lapsed.
 *
 * Plan: .docs/2026-12-03-changelog-digest-for-pass-holders.md.
 */
class SSPCE_Pass_Emails {

	const DIGEST  = 'changelog_digest';
	const EXPIRED = 'pass_expired';

	const BAND_RECENT = 'within_6_months';
	const BAND_OLDER  = 'over_6_months';

	/** @var array "kind:user" => evaluate() result, for the request (cleared after on_sent). */
	private static $evaluated = array();

	/** @var array|null type => bool: is a record of that type (and band) Active? */
	private static $active = null;

	public static function init() {
		if ( ! function_exists( 'sse_register_support_email_type' ) || ! method_exists( 'SSE_Support_Types', 'has_own_recipients' ) ) {
			return;
		}
		// Without ssp-licensing there is no way to tell who holds a pass. The types are then not
		// registered, so any record of them shows Super Speedy Emails' "type is not registered" note on
		// its plan row and sends nothing, rather than guessing.
		if ( ! function_exists( 'wpi_license_summary' ) ) {
			return;
		}
		add_action( 'sse_register_support_email_types', array( __CLASS__, 'register_types' ) );
	}

	public static function register_types() {
		$base = array(
			'mode'     => 'per_user',
			'category' => 'product_support',
			'stages'   => 1,
		);
		$tokens = array(
			'{digest}'         => __( 'A section per plugin with something new: version, date, the first changes and a link to the rest', 'ssp-changelog-emails' ),
			'{digest_summary}' => __( 'For the subject: "Scalability Pro 6.57.0, Super Speedy Search 5.104.0 and 2 more"', 'ssp-changelog-emails' ),
			'{plugin_count}'   => __( 'How many plugins have something new', 'ssp-changelog-emails' ),
		);
		sse_register_support_email_type( self::DIGEST, $base + array(
			'label'        => __( 'Changelog digest (pass and pack holders)', 'ssp-changelog-emails' ),
			'placeholders' => $tokens,
			'footer'       => __( "You're receiving this because your plugin pass covers these plugins. These are product-update emails.", 'ssp-changelog-emails' ),
			'help'         => array( 'recipients' => __( 'Everyone whose All Access Pass or plugin pack is current, for every plugin it covers. While this record is Active they get this one email instead of each plugin\'s changelog email.', 'ssp-changelog-emails' ) ),
			'callbacks'    => self::callbacks( self::DIGEST ),
		) );
		sse_register_support_email_type( self::EXPIRED, $base + array(
			'label'        => __( 'Pass expired', 'ssp-changelog-emails' ),
			'placeholders' => $tokens + array(
				'{renew_url}' => __( 'Where to renew: My Account > Renewals', 'ssp-changelog-emails' ),
			),
			'footer'       => __( "You're receiving this because your plugin pass has expired. These are product-update emails.", 'ssp-changelog-emails' ),
			'help'         => array( 'recipients' => __( 'Everyone whose pass or pack has lapsed, in the band you choose. While this record is Active they get this email instead of each plugin\'s expired-licence changelog email, for plugins they held only through the pass.', 'ssp-changelog-emails' ) ),
			'admin_fields' => array(
				'band' => array(
					'type'        => 'select',
					'label'       => __( 'Pass lapsed', 'ssp-changelog-emails' ),
					'description' => __( 'Make one record for each band.', 'ssp-changelog-emails' ),
					'default'     => self::BAND_RECENT,
					'options'     => array(
						array( 'value' => self::BAND_RECENT, 'label' => __( 'Within the last 6 months', 'ssp-changelog-emails' ) ),
						array( 'value' => self::BAND_OLDER, 'label' => __( 'More than 6 months ago', 'ssp-changelog-emails' ) ),
					),
				),
			),
			'callbacks'    => self::callbacks( self::EXPIRED ),
		) );
	}

	private static function callbacks( $kind ) {
		return array(
			'recipients'          => static function ( $context ) use ( $kind ) {
				return self::recipients( $kind, self::band_of( $context ) );
			},
			'should_send_to_user' => static function ( $send, $context ) use ( $kind ) {
				if ( ! $send ) {
					return false;
				}
				$uid = SSP_Changelog_Emails::user_id_for_context( $context );
				return $uid > 0 && self::evaluate( $kind, $uid, self::band_of( $context ), ! empty( $context->is_preview ) )['due'];
			},
			'content'             => static function ( $content, $context ) use ( $kind ) {
				return self::content( $kind, $content, $context );
			},
			'on_sent'             => static function ( $context ) use ( $kind ) {
				self::on_sent( $kind, $context );
			},
		);
	}

	private static function band_of( $context ) {
		if ( ! method_exists( $context, 'setting' ) ) {
			return self::BAND_RECENT;
		}
		return self::BAND_OLDER === $context->setting( 'band', self::BAND_RECENT ) ? self::BAND_OLDER : self::BAND_RECENT;
	}

	/** Pass holders this type emails: current passes for the digest, lapsed ones in the band otherwise. */
	public static function recipients( $kind, $band = self::BAND_RECENT ) {
		$out = array();
		foreach ( SSPCE_Passes::holders() as $uid ) {
			$state = SSPCE_Passes::state( $uid );
			if ( self::DIGEST === $kind ? (bool) $state['current'] : self::in_band( $state['lapsed_at'], $band ) ) {
				$out[] = (int) $uid;
			}
		}
		return $out;
	}

	/** Calendar-month bands, as the per-plugin expired audiences measure them. */
	public static function in_band( $lapsed_at, $band ) {
		if ( ! $lapsed_at ) {
			return false;
		}
		$lapsed_on = gmdate( 'Y-m-d', $lapsed_at );
		$six_ago   = gmdate( 'Y-m-d', strtotime( '-6 months' ) );
		return self::BAND_OLDER === $band ? $lapsed_on <= $six_ago : $lapsed_on > $six_ago;
	}

	/**
	 * THE rule: is this person due, and with which sections? Used by the gate, the content and on_sent.
	 *
	 * @return array{due:bool, why:string, sections:array} Each section: slug, name, current, releases
	 *   (newest first, everything since the version they were last told about), installed.
	 */
	public static function evaluate( $kind, $user_id, $band, $is_preview ) {
		// A preview's answer never stands in for a real run's: only the real run writes first-sight tracks.
		$key = $kind . ':' . (int) $user_id . ':' . ( $is_preview ? 'preview' : 'run' );
		if ( isset( self::$evaluated[ $key ] ) ) {
			return self::$evaluated[ $key ];
		}
		$state = SSPCE_Passes::state( $user_id );
		if ( self::DIGEST === $kind ) {
			if ( ! $state['current'] ) {
				return self::$evaluated[ $key ] = array( 'due' => false, 'why' => 'no current pass', 'sections' => array() );
			}
			$slugs = array_values( array_filter( $state['current'], fn( $s ) => SSPCE_Passes::licensed( $user_id, $s ) ) );
		} else {
			if ( ! self::in_band( $state['lapsed_at'], $band ) ) {
				return self::$evaluated[ $key ] = array( 'due' => false, 'why' => 'pass not lapsed in this band', 'sections' => array() );
			}
			$slugs = $state['lapsed'];
		}

		$told     = self::told( $kind, $user_id );
		$seeded   = false;
		$sections = array();
		foreach ( $slugs as $slug ) {
			$current = SSP_Changelog_Emails::current_version( $slug );
			if ( '' === $current ) {
				continue;
			}
			$installed = function_exists( 'ssp_licensing_installed_version' ) ? (string) ssp_licensing_installed_version( $user_id, $slug ) : '';
			if ( ! isset( $told[ $slug ] ) ) {
				$told[ $slug ] = '' !== $installed
					? $installed
					: ( self::DIGEST === $kind ? $current : self::version_at( $slug, $state['lapsed_at'] ) );
				$seeded        = true;
			}
			if ( version_compare( $current, $told[ $slug ], '<=' ) ) {
				continue;
			}
			$releases = SSP_Changelog_Emails::releases_since( $slug, $told[ $slug ] );
			if ( ! $releases ) {
				continue;
			}
			$sections[] = array(
				'slug'      => $slug,
				'name'      => SSP_Changelog_Emails::name_for_slug( $slug ),
				'current'   => $current,
				'releases'  => $releases,
				'installed' => '' !== $installed,
			);
		}
		// First sight of a plugin starts its track. Never in a preview.
		if ( $seeded && ! $is_preview ) {
			update_user_meta( $user_id, self::meta_key( $kind ), $told );
		}
		// Plugins they run first, then by name.
		usort( $sections, function ( $a, $b ) {
			return $a['installed'] === $b['installed'] ? strcasecmp( $a['name'], $b['name'] ) : ( $a['installed'] ? -1 : 1 );
		} );

		return self::$evaluated[ $key ] = array(
			'due'      => (bool) $sections,
			'why'      => $sections ? '' : 'nothing new since the last email',
			'sections' => $sections,
		);
	}

	/** The version current when the pass lapsed: the newest release dated on or before that day. */
	private static function version_at( $slug, $lapsed_at ) {
		$all = SSP_Changelog_Emails::releases_since( $slug, '0' );
		foreach ( $all as $release ) {
			$when = '' !== $release['date'] ? strtotime( $release['date'] ) : false;
			if ( $when && $when <= $lapsed_at ) {
				return $release['version'];
			}
		}
		// Every release is newer than the lapse (or undated): they missed all of them.
		return '0';
	}

	private static function meta_key( $kind ) {
		$mode = class_exists( 'SSE_Sender' ) ? SSE_Sender::current_mode() : 'live';
		return ( self::DIGEST === $kind ? 'sspce_digest_seen_' : 'sspce_pass_expired_seen_' ) . sanitize_key( $mode );
	}

	/** slug => the version this person was last told about, in the current send mode. */
	private static function told( $kind, $user_id ) {
		$v = get_user_meta( $user_id, self::meta_key( $kind ), true );
		return is_array( $v ) ? $v : array();
	}

	public static function content( $kind, $content, $context ) {
		$body    = isset( $content['body'] ) ? (string) $content['body'] : '';
		$subject = isset( $content['subject'] ) ? (string) $content['subject'] : '';
		$uid     = ! empty( $context->subscriber ) ? SSP_Changelog_Emails::user_id_for_context( $context ) : 0;
		if ( $uid <= 0 ) {
			// The product-level pass: no person, so the per-person tokens stay for the per-recipient pass.
			return $content;
		}
		$eval    = self::evaluate( $kind, $uid, self::band_of( $context ), ! empty( $context->is_preview ) );
		$as_html = class_exists( 'SSE_Sender' ) && SSE_Sender::looks_like_html( $body );

		$parts = array();
		$names = array();
		foreach ( $eval['sections'] as $s ) {
			$parts[] = SSP_Changelog_Emails::render_section( $s['slug'], $s['name'], $s['releases'], $as_html );
			$names[] = $s['name'] . ' ' . $s['current'];
		}
		$digest  = implode( $as_html ? '' : "\n\n", $parts );
		$summary = self::summary( $names );
		$renew   = (string) apply_filters( 'sspce_pass_renew_url', function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( 'renewals' ) : home_url( '/my-account/renewals/' ), $uid );

		$find    = array( '{digest}', '{{digest}}', '{digest_summary}', '{{digest_summary}}', '{plugin_count}', '{{plugin_count}}', '{renew_url}', '{{renew_url}}' );
		$replace = array( $digest, $digest, $summary, $summary, (string) count( $names ), (string) count( $names ), $renew, $renew );
		return array(
			'body'    => str_replace( $find, $replace, $body ),
			'subject' => str_replace( array_slice( $find, 2 ), array_slice( $replace, 2 ), $subject ),
		);
	}

	/** "A 1.1.0", "A 1.1.0 and B 2.0.0", "A 1.1.0, B 2.0.0 and 3 more". */
	private static function summary( $names ) {
		$n = count( $names );
		if ( $n <= 2 ) {
			return implode( __( ' and ', 'ssp-changelog-emails' ), $names );
		}
		/* translators: 1: two "Plugin version" phrases joined by a comma, 2: how many more plugins */
		return sprintf( __( '%1$s and %2$d more', 'ssp-changelog-emails' ), $names[0] . ', ' . $names[1], $n - 2 );
	}

	/** Real sends only: what this person has now been told about each plugin in their email. */
	public static function on_sent( $kind, $context ) {
		$uid = SSP_Changelog_Emails::user_id_for_context( $context );
		if ( $uid <= 0 ) {
			return;
		}
		$eval = self::evaluate( $kind, $uid, self::band_of( $context ), false );
		$told = self::told( $kind, $uid );
		foreach ( $eval['sections'] as $s ) {
			$told[ $s['slug'] ] = $s['current'];
		}
		update_user_meta( $uid, self::meta_key( $kind ), $told );
		unset( self::$evaluated[ $kind . ':' . $uid . ':run' ], self::$evaluated[ $kind . ':' . $uid . ':preview' ] );
	}

	/**
	 * Is a record of this type Active (for pass_expired, of this band, or of any band when $band is
	 * null)? The per-plugin emails only stand aside for pass holders while one is, so pass holders are
	 * never left with neither email.
	 */
	public static function has_active( $kind, $band = null ) {
		if ( null === self::$active ) {
			self::$active = array();
			if ( class_exists( 'SSE_Support_Rules' ) ) {
				foreach ( SSE_Support_Rules::get_active() as $r ) {
					$type = SSE_Support_Types::record_type( $r );
					if ( self::DIGEST === $type ) {
						self::$active[ self::DIGEST ] = true;
					} elseif ( self::EXPIRED === $type ) {
						$settings = is_array( $r->settings ?? null ) ? $r->settings : (array) json_decode( (string) ( $r->settings ?? '' ), true );
						$b        = self::BAND_OLDER === ( $settings['band'] ?? '' ) ? self::BAND_OLDER : self::BAND_RECENT;
						self::$active[ self::EXPIRED . ':' . $b ] = true;
						self::$active[ self::EXPIRED ]            = true;
					}
				}
			}
		}
		$k = ( self::EXPIRED === $kind && $band ) ? self::EXPIRED . ':' . $band : $kind;
		return ! empty( self::$active[ $k ] );
	}

	/** Forget memoised answers (tests that change records or releases inside one process). */
	public static function flush() {
		self::$evaluated = array();
		self::$active    = null;
	}
}
