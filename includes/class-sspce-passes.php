<?php
/**
 * Pass and pack entitlement: who holds a pass, which plugins it covers, and whether it is current or
 * lapsed (and since when).
 *
 * A "pass" is any product that licenses more than one plugin in auth-server's license-config.json:
 * the products of every `group`, `universal` and `global_exclude` rule, plus a product named in the
 * `plugin` rules of two or more plugins (the monthly Super Speedy Pack, the Cache Upgrader Kit). The
 * file is the single source of truth, so nothing here knows a product by name or ID.
 *
 * Line status mirrors ssp-licensing's wpi_collect_licenses(): upgrade-consumed and refunded lines grant
 * nothing; a lifetime line never lapses; an annual line is current while its stored `renewal_date`
 * (stamped by ssp-product-renewals) is today or later, and a line with no stamp counts for nothing;
 * a monthly line is current while its subscription is active or pending-cancel, else for a month after
 * the order. ssp-licensing has no per-line API, so whether a PLUGIN is licensed is still asked of
 * wpi_license_summary() (licensed()).
 *
 * Plan: .docs/2026-12-03-changelog-digest-for-pass-holders.md.
 */
class SSPCE_Passes {

	/** @var array|null product ID => array{slugs:string[], lifetime:bool, monthly:bool} */
	private static $products = null;

	/** @var array user ID => state, for the request. */
	private static $states = array();

	/** @var array "user:slug" => bool, for the request. */
	private static $licensed = array();

	/** Forget everything memoised (a test that changes orders or the config in one process). */
	public static function flush() {
		self::$products = null;
		self::$states   = array();
		self::$licensed = array();
	}

	/**
	 * Every pass product (variation ID, or product ID for a simple product) and the plugin slugs it
	 * covers, as update-server slugs (aliases resolved back to the slug that ships).
	 */
	public static function products() {
		if ( null !== self::$products ) {
			return self::$products;
		}
		self::$products = array();
		$config         = SSP_Changelog_Emails::license_config_data();
		$rules          = isset( $config['rules'] ) && is_array( $config['rules'] ) ? $config['rules'] : array();
		$all            = self::all_plugins( $config, $rules );

		$by_plugin_rule = array(); // product => slugs, from `plugin` rules
		foreach ( $rules as $rule ) {
			$type     = isset( $rule['type'] ) ? $rule['type'] : '';
			$products = isset( $rule['products'] ) && is_array( $rule['products'] ) ? $rule['products'] : array();
			if ( 'plugin' === $type ) {
				foreach ( $products as $pid => $terms ) {
					$by_plugin_rule[ (int) $pid ][] = (string) $rule['plugin'];
				}
				continue;
			}
			if ( 'group' === $type ) {
				$slugs = isset( $rule['plugins'] ) ? (array) $rule['plugins'] : array();
			} elseif ( in_array( $type, array( 'universal', 'global_exclude' ), true ) ) {
				$slugs = array_diff( $all, isset( $rule['exclude_plugins'] ) ? (array) $rule['exclude_plugins'] : array() );
			} else {
				continue;
			}
			foreach ( $products as $pid => $terms ) {
				self::add_product( (int) $pid, $slugs, $terms );
			}
		}
		foreach ( $by_plugin_rule as $pid => $slugs ) {
			if ( count( array_unique( $slugs ) ) > 1 ) {
				foreach ( $rules as $rule ) {
					if ( 'plugin' === ( $rule['type'] ?? '' ) && isset( $rule['products'][ $pid ] ) ) {
						self::add_product( $pid, $slugs, $rule['products'][ $pid ] );
						break;
					}
				}
			}
		}
		return self::$products;
	}

	private static function add_product( $pid, $slugs, $terms ) {
		if ( $pid <= 0 ) {
			return;
		}
		$shipping = array();
		foreach ( $slugs as $slug ) {
			$s = self::shipping_slug( (string) $slug );
			if ( '' !== $s ) {
				$shipping[] = $s;
			}
		}
		$prev = isset( self::$products[ $pid ] ) ? self::$products[ $pid ]['slugs'] : array();
		// Later rules win for terms, as auth-server resolves; the covered plugins accumulate.
		self::$products[ $pid ] = array(
			'slugs'    => array_values( array_unique( array_merge( $prev, $shipping ) ) ),
			'lifetime' => ! empty( $terms['islifetime'] ),
			'monthly'  => ! empty( $terms['ismonthly'] ),
		);
	}

	/** Every plugin a universal rule can cover: the config's plugin list, else every plugin rule. */
	private static function all_plugins( $config, $rules ) {
		if ( ! empty( $config['plugins'] ) && is_array( $config['plugins'] ) ) {
			return array_map( 'strval', $config['plugins'] );
		}
		$out = array();
		foreach ( $rules as $rule ) {
			if ( 'plugin' === ( $rule['type'] ?? '' ) && ! empty( $rule['plugin'] ) ) {
				$out[] = (string) $rule['plugin'];
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** The slug whose {slug}.json ships, for a config slug that may be the canonical side of an alias. */
	private static function shipping_slug( $slug ) {
		$slug = sanitize_title( $slug );
		if ( '' === $slug ) {
			return '';
		}
		if ( SSP_Changelog_Emails::plugin_ships( $slug ) ) {
			return $slug;
		}
		$config = SSP_Changelog_Emails::license_config_data();
		foreach ( (array) ( $config['plugin_aliases'] ?? array() ) as $alias => $canonical ) {
			if ( $canonical === $slug && SSP_Changelog_Emails::plugin_ships( sanitize_title( $alias ) ) ) {
				return sanitize_title( $alias );
			}
		}
		return '';
	}

	/**
	 * A user's pass state.
	 *
	 * @return array{current:string[], lapsed_at:int, lapsed:string[]} `current`: plugins covered by a
	 *   current pass line. `lapsed_at`/`lapsed`: only when the user has pass lines and none is current;
	 *   the latest lapse time and the plugins the lapsed lines covered. A pass with no known lapse time
	 *   (an annual line nobody stamped) leaves lapsed_at 0.
	 */
	public static function state( $user_id ) {
		$user_id = (int) $user_id;
		if ( isset( self::$states[ $user_id ] ) ) {
			return self::$states[ $user_id ];
		}
		$state = array( 'current' => array(), 'lapsed_at' => 0, 'lapsed' => array() );
		if ( $user_id <= 0 || ! self::products() || ! function_exists( 'wc_get_orders' ) ) {
			return self::$states[ $user_id ] = $state;
		}

		$current = array();
		$lapsed  = array();
		$latest  = 0;
		foreach ( self::lines( $user_id ) as $line ) {
			if ( $line['current'] ) {
				$current = array_merge( $current, $line['slugs'] );
			} elseif ( $line['lapsed_at'] ) {
				$lapsed = array_merge( $lapsed, $line['slugs'] );
				$latest = max( $latest, $line['lapsed_at'] );
			}
		}
		$state['current'] = array_values( array_unique( $current ) );
		if ( ! $current && $lapsed ) {
			$state['lapsed_at'] = $latest;
			$state['lapsed']    = array_values( array_unique( $lapsed ) );
		}
		return self::$states[ $user_id ] = $state;
	}

	/** Every pass line the user bought: array{slugs, current, lapsed_at}. */
	private static function lines( $user_id ) {
		$products = self::products();
		$lines    = array();

		$subscribed = array(); // pass product IDs in an active or pending-cancel subscription
		if ( function_exists( 'wcs_get_users_subscriptions' ) ) {
			foreach ( wcs_get_users_subscriptions( $user_id ) as $sub ) {
				if ( ! $sub->has_status( array( 'active', 'pending-cancel' ) ) ) {
					continue;
				}
				foreach ( $sub->get_items() as $item ) {
					$pid = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
					if ( isset( $products[ $pid ] ) ) {
						$subscribed[ $pid ] = true;
						$lines[]            = array( 'slugs' => $products[ $pid ]['slugs'], 'current' => true, 'lapsed_at' => 0 );
					}
				}
			}
		}

		$orders = wc_get_orders( array(
			'limit'       => -1,
			'customer_id' => $user_id,
			'status'      => array( 'completed', 'upgraded' ),
		) );
		$today = gmdate( 'Y-m-d' );
		foreach ( $orders as $order ) {
			foreach ( $order->get_items() as $item ) {
				$pid = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
				if ( ! isset( $products[ $pid ] ) ) {
					continue;
				}
				// Granted nothing, exactly as ssp-licensing and auth-server read these stamps.
				if ( '' !== (string) $item->get_meta( '_ssp_upgrade_consumed' )
					|| '' !== (string) $item->get_meta( '_ssp_upgrade_refunded' )
					|| '' !== (string) $item->get_meta( '_ssp_line_refunded' ) ) {
					continue;
				}
				$p = $products[ $pid ];
				if ( $p['lifetime'] ) {
					$lines[] = array( 'slugs' => $p['slugs'], 'current' => true, 'lapsed_at' => 0 );
				} elseif ( $p['monthly'] ) {
					if ( isset( $subscribed[ $pid ] ) ) {
						continue; // the subscription line above already counts it
					}
					$created = $order->get_date_created();
					$ends    = $created ? strtotime( '+1 month', $created->getTimestamp() ) : 0;
					$lines[] = array( 'slugs' => $p['slugs'], 'current' => $ends > time(), 'lapsed_at' => $ends > time() ? 0 : $ends );
				} else {
					$renewal = (string) $item->get_meta( 'renewal_date' );
					if ( '' === $renewal ) {
						continue; // no stamp: not current and no known lapse (ssp-licensing has no fallback either)
					}
					$lines[] = array(
						'slugs'     => $p['slugs'],
						'current'   => $renewal >= $today,
						'lapsed_at' => $renewal >= $today ? 0 : (int) strtotime( $renewal . ' 23:59:59 UTC' ),
					);
				}
			}
		}
		return $lines;
	}

	/** Does the user hold a CURRENT pass covering this plugin slug? */
	public static function current_covers( $user_id, $slug ) {
		return in_array( (string) $slug, self::state( $user_id )['current'], true );
	}

	/** Is the user a lapsed pass holder whose lapsed pass covered this plugin slug? */
	public static function lapsed_covers( $user_id, $slug ) {
		$s = self::state( $user_id );
		return $s['lapsed_at'] > 0 && in_array( (string) $slug, $s['lapsed'], true );
	}

	/** ssp-licensing's answer for one plugin: a current licence of any kind. Memoised. */
	public static function licensed( $user_id, $slug ) {
		$key = (int) $user_id . ':' . $slug;
		if ( ! isset( self::$licensed[ $key ] ) ) {
			$summary                = function_exists( 'wpi_license_summary' ) ? wpi_license_summary( (int) $user_id, $slug ) : null;
			self::$licensed[ $key ] = is_array( $summary ) && (int) ( $summary['count'] ?? 0 ) > 0;
		}
		return self::$licensed[ $key ];
	}

	/**
	 * WordPress user IDs of everyone who ever bought a pass product, from Super Speedy Emails' own
	 * ownership index (one lookup per pass product; no order scan). Who is current or lapsed is then
	 * state()'s job.
	 */
	public static function holders() {
		$parents = array();
		foreach ( array_keys( self::products() ) as $pid ) {
			$parent              = (int) wp_get_post_parent_id( $pid );
			$parents[ $parent ?: $pid ] = true;
		}
		$sub_ids = array();
		foreach ( array_keys( $parents ) as $pid ) {
			$sub_ids = array_merge( $sub_ids, (array) SSE_Product_Owners::subscriber_ids_owning( $pid, true ) );
		}
		$users = array();
		foreach ( array_unique( array_map( 'intval', $sub_ids ) ) as $sid ) {
			$sub = SSE_Subscribers::get( $sid );
			if ( ! $sub ) {
				continue;
			}
			$uid = ! empty( $sub->wp_user_id ) ? (int) $sub->wp_user_id : 0;
			if ( ! $uid && ! empty( $sub->email ) ) {
				$u   = get_user_by( 'email', $sub->email );
				$uid = $u ? (int) $u->ID : 0;
			}
			if ( $uid ) {
				$users[ $uid ] = true;
			}
		}
		return array_keys( $users );
	}
}
