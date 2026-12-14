<?php
/**
 * Per-order lock for everything that applies a UAPAY payment result.
 *
 * The callback and the buyer's return from the payment page arrive at the same moment and are
 * handled by two PHP workers. Both read an unpaid order, so checking is_paid() and then calling
 * payment_complete() was not enough: the order was completed twice (two order emails, doubled
 * notes and payment meta).
 *
 * A MySQL named lock works across PHP workers and does not depend on the object cache. Whoever
 * holds it re-reads the order (fresh_order()) and applies the result only if it is still needed.
 * Same approach as MRKV_MONO_ORDER_LOCK (fleet rule: .claude/knowledge/development-guidelines.md,
 * «Вебхуки оплати»).
 *
 * @package MrkvUapayGateway
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GET_LOCK / RELEASE_LOCK per order.
 */
class MRKV_UAPAY_ORDER_LOCK {

	/** Seconds to wait for another request working on the same order. */
	const TIMEOUT = 10;

	/**
	 * Locks held by this request: order ID => depth, so a nested call does not wait for itself.
	 *
	 * @var array
	 */
	private static $held = array();

	/**
	 * Waits for the order lock.
	 *
	 * @param int $order_id Order ID.
	 * @param int $timeout  Seconds to wait.
	 * @return bool|null True when held; false when another request still holds it after $timeout;
	 *                   null when the database cannot do named locks (the caller goes on without one).
	 */
	public static function acquire( $order_id, $timeout = self::TIMEOUT ) {
		global $wpdb;

		$order_id = absint( $order_id );

		if ( ! $order_id ) {
			return null;
		}

		if ( ! empty( self::$held[ $order_id ] ) ) {
			++self::$held[ $order_id ];
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock is not data to cache.
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::name( $order_id ), absint( $timeout ) ) );

		if ( null === $result ) {
			return null;
		}

		if ( '1' !== (string) $result ) {
			return false;
		}

		self::$held[ $order_id ] = 1;

		return true;
	}

	/**
	 * Releases a lock taken by acquire().
	 *
	 * @param int $order_id Order ID.
	 */
	public static function release( $order_id ) {
		global $wpdb;

		$order_id = absint( $order_id );

		if ( empty( self::$held[ $order_id ] ) ) {
			return;
		}

		--self::$held[ $order_id ];

		if ( self::$held[ $order_id ] > 0 ) {
			return;
		}

		unset( self::$held[ $order_id ] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock is not data to cache.
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::name( $order_id ) ) );
	}

	/**
	 * Loads the order from the database, not a copy cached before the lock was taken
	 * (persistent object cache, HPOS order cache, WooCommerce meta cache).
	 *
	 * @param int $order_id Order ID.
	 * @return WC_Order|false
	 */
	public static function fresh_order( $order_id ) {
		$order_id = absint( $order_id );

		if ( ! $order_id ) {
			return false;
		}

		if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'orders_cache_usage_is_enabled' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::orders_cache_usage_is_enabled()
			&& function_exists( 'wc_get_container' )
			&& class_exists( '\Automattic\WooCommerce\Caches\OrderCache' ) ) {
			wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order_id );
		}

		// HPOS data cache (WooCommerce 9+: groups orders_data / orders_meta). Without this the order
		// is read as it was before the other request paid it — checked on WooCommerce 11.3 with the
		// HPOS cache on: the lock was taken in turn, yet both requests completed the order.
		if ( self::clear_hpos_data_cache( $order_id ) === false && class_exists( 'WC_Cache_Helper' ) ) {
			foreach ( array( 'orders_data', 'orders_meta', 'order_objects' ) as $group ) {
				WC_Cache_Helper::invalidate_cache_group( $group );
			}
		}

		if ( class_exists( 'WC_Cache_Helper' ) ) {
			WC_Cache_Helper::invalidate_cache_group( 'object_' . $order_id );
		}

		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( $order_id );
		}

		return wc_get_order( $order_id );
	}

	/**
	 * Clears the HPOS data store's own cache of one order.
	 *
	 * @param int $order_id Order ID.
	 * @return bool|null True when cleared; false when the HPOS store is in use but cannot clear one
	 *                   order (older WooCommerce) — the caller drops the cache groups instead;
	 *                   null when orders are not in HPOS tables.
	 */
	private static function clear_hpos_data_cache( $order_id ) {
		$hpos = '\Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore';

		if ( ! class_exists( 'WC_Data_Store' ) || ! function_exists( 'wc_get_container' ) || ! class_exists( $hpos ) ) {
			return null;
		}

		try {
			$class = WC_Data_Store::load( 'order' )->get_current_class_name();
		} catch ( Exception $e ) {
			return null;
		}

		if ( ltrim( $hpos, '\\' ) !== ltrim( (string) $class, '\\' ) ) {
			return null;
		}

		if ( ! method_exists( $hpos, 'clear_cached_data' ) ) {
			return false;
		}

		wc_get_container()->get( $hpos )->clear_cached_data( array( $order_id ) );

		return true;
	}

	/**
	 * Lock name: unique per site and order, well under MySQL's 64-character limit.
	 *
	 * @param int $order_id Order ID.
	 * @return string
	 */
	private static function name( $order_id ) {
		$blog_id = function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 1;

		return 'mrkv_uapay_order_' . $blog_id . '_' . absint( $order_id );
	}
}
