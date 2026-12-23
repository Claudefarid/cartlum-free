<?php
/**
 * The store funnel: product views, adds to cart, checkouts started, orders and sales, by day, by
 * product and by where the visitor came from (Facebook, TikTok, Google …).
 *
 * Views, adds to cart and checkouts are counted into one small table, a row per day, product and
 * source (product 0 = the whole store, used for checkouts). Nothing about the visitor is kept: the
 * only cookie, cartlum_src, holds the source word. Orders and sales are read from the orders
 * themselves when the report is drawn, each order carrying its source in _cartlum_src.
 *
 * A product view is counted by assets/js/analytics.js (once per product a day in a browser), so it
 * still counts behind a page cache, and robots that run no script are left out. The shop's own staff
 * are never counted.
 *
 * @package Cartlum
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cartlum_Analytics.
 */
class Cartlum_Analytics {

	const COOKIE = 'cartlum_src';
	const META   = '_cartlum_src';
	const KEEP   = 400;
	const LIMIT  = 3000;

	/**
	 * True while Cartlum puts a saved cart back (a cart link): those are not new adds to cart.
	 *
	 * @var bool
	 */
	public static $quiet = false;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wc_ajax_cartlum_seen', array( __CLASS__, 'ajax_seen' ) );
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'on_add' ), 10, 2 );
		add_action( 'template_redirect', array( __CLASS__, 'on_checkout' ), 20 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'mark_order' ), 5 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'mark_order' ), 5 );
		add_action( 'cartlum_cleanup', array( __CLASS__, 'cleanup' ) );
	}

	/**
	 * Where visitors can come from, with their names.
	 *
	 * @return array
	 */
	public static function sources() {
		return array(
			'facebook'  => 'Facebook',
			'instagram' => 'Instagram',
			'tiktok'    => 'TikTok',
			'google'    => 'Google',
			'youtube'   => 'YouTube',
			'whatsapp'  => 'WhatsApp',
			'ai'        => __( 'AI assistants', 'cartlum' ),
			'sms'       => __( 'SMS', 'cartlum' ),
			'email'     => __( 'Email', 'cartlum' ),
			'other'     => __( 'Other websites', 'cartlum' ),
			'direct'    => __( 'Direct or unknown', 'cartlum' ),
		);
	}

	/**
	 * A source word, or 'direct' when it is not one of ours.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function clean( $value ) {
		$value = sanitize_key( (string) $value );
		return isset( self::sources()[ $value ] ) ? $value : 'direct';
	}

	/**
	 * This visitor's source, from the cookie analytics.js sets.
	 *
	 * @return string
	 */
	public static function current() {
		return self::clean( isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_key( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '' );
	}

	/**
	 * The source of a host name or a utm_source value, or ''.
	 *
	 * @param string $value Host or utm_source.
	 * @return string
	 */
	public static function source_for( $value ) {
		$value = strtolower( trim( (string) $value ) );
		if ( '' === $value ) {
			return '';
		}
		if ( '' !== Cartlum_AI_Shop::source_for( $value ) ) {
			return 'ai';
		}
		$words = array(
			'instagram' => '/(^|[^a-z])(instagram|ig)([^a-z]|$)/',
			'facebook'  => '/(^|[^a-z])(facebook|fb|meta|messenger)([^a-z]|$)/',
			'tiktok'    => '/tiktok/',
			'youtube'   => '/(youtube|youtu\.be)/',
			'google'    => '/(^|[^a-z])google([^a-z]|$)/',
			'whatsapp'  => '/(whatsapp|wa\.me)/',
			'sms'       => '/(^|[^a-z])sms([^a-z]|$)/',
			'email'     => '/(e-?mail|newsletter)/',
		);
		foreach ( $words as $source => $pattern ) {
			if ( preg_match( $pattern, $value ) ) {
				return $source;
			}
		}
		return '';
	}

	/**
	 * Is this request from the shop's own staff (never counted)?
	 *
	 * @return bool
	 */
	private static function staff() {
		return is_user_logged_in() && current_user_can( 'manage_woocommerce' );
	}

	/**
	 * The script: remembers where the visitor came from, and counts a product page once a day.
	 */
	public static function assets() {
		if ( ! function_exists( 'is_woocommerce' ) || self::staff() ) {
			return;
		}
		wp_enqueue_script( 'cartlum-analytics', CARTLUM_URL . 'assets/js/analytics.js', array(), CARTLUM_VERSION, true );
		wp_localize_script(
			'cartlum-analytics',
			'cartlumStats',
			array(
				'url'     => WC_AJAX::get_endpoint( 'cartlum_seen' ),
				'product' => is_product() ? (int) get_queried_object_id() : 0,
				'ai'      => array_keys( Cartlum_AI_Shop::sources() ),
			)
		);
	}

	/**
	 * Today in the site's time zone, or a day back.
	 *
	 * @param int $back Days back.
	 * @return string Y-m-d
	 */
	public static function day( $back = 0 ) {
		return wp_date( 'Y-m-d', time() - (int) $back * DAY_IN_SECONDS );
	}

	/**
	 * Adds one to a counter.
	 *
	 * @param int    $product_id Product (0 = the whole store).
	 * @param string $source     Source.
	 * @param string $what       views|carts|checkouts.
	 */
	public static function bump( $product_id, $source, $what ) {
		global $wpdb;
		if ( ! in_array( $what, array( 'views', 'carts', 'checkouts' ), true ) ) {
			return;
		}
		$table = Cartlum_Install::table( 'stats' );
		$day   = self::day();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a counter.
		$add_one = function () use ( $wpdb, $table, $what, $day, $product_id, $source ) {
			return $wpdb->query( $wpdb->prepare( 'UPDATE %i SET %i = %i + 1 WHERE day = %s AND product_id = %d AND source = %s', $table, $what, $what, $day, (int) $product_id, $source ) );
		};
		if ( $add_one() ) {
			return;
		}
		$row = array(
			'day'        => $day,
			'product_id' => (int) $product_id,
			'source'     => $source,
			'views'      => 0,
			'carts'      => 0,
			'checkouts'  => 0,
		);
		$row[ $what ] = 1;
		$suppress     = $wpdb->suppress_errors( true );
		$added        = $wpdb->insert( $table, $row, array( '%s', '%d', '%s', '%d', '%d', '%d' ) );
		$wpdb->suppress_errors( $suppress );
		if ( ! $added ) {
			// Another request made the row in the meantime.
			$add_one();
		}
		// phpcs:enable
	}

	/**
	 * Counts a product view (from analytics.js).
	 */
	public static function ajax_seen() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- an anonymous counter that page caches must not break; it only adds one view of a published product.
		$id = isset( $_POST['product'] ) ? absint( $_POST['product'] ) : 0;
		if ( $id && ! self::staff() && 'product' === get_post_type( $id ) && 'publish' === get_post_status( $id ) ) {
			self::bump( $id, self::current(), 'views' );
		}
		wp_send_json_success();
	}

	/**
	 * Counts an add to cart, once per product a day in a visit.
	 *
	 * @param string $key        Cart item key.
	 * @param int    $product_id Product.
	 */
	public static function on_add( $key, $product_id ) {
		if ( self::$quiet || self::staff() || ! WC()->session ) {
			return;
		}
		$seen = (array) WC()->session->get( 'cartlum_stat_carts', array() );
		$day  = self::day();
		$ids  = isset( $seen[ $day ] ) ? (array) $seen[ $day ] : array();
		if ( in_array( (int) $product_id, $ids, true ) ) {
			return;
		}
		$ids[] = (int) $product_id;
		WC()->session->set( 'cartlum_stat_carts', array( $day => $ids ) );
		self::bump( (int) $product_id, self::current(), 'carts' );
	}

	/**
	 * Counts a checkout started, once a day in a visit: the store row and each product in the cart.
	 */
	public static function on_checkout() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() || is_checkout_pay_page() ) {
			return;
		}
		if ( self::staff() || ! WC()->session || ! WC()->cart || WC()->cart->is_empty() ) {
			return;
		}
		$day = self::day();
		if ( WC()->session->get( 'cartlum_stat_checkout' ) === $day ) {
			return;
		}
		WC()->session->set( 'cartlum_stat_checkout', $day );
		$source = self::current();
		self::bump( 0, $source, 'checkouts' );
		$done = array();
		foreach ( WC()->cart->get_cart() as $item ) {
			$id = (int) ( $item['product_id'] ?? 0 );
			if ( $id && ! isset( $done[ $id ] ) ) {
				$done[ $id ] = true;
				self::bump( $id, $source, 'checkouts' );
			}
		}
	}

	/**
	 * Keeps the visitor's source on an order placed at the checkout.
	 *
	 * @param int|WC_Order $order Order or its id.
	 */
	public static function mark_order( $order ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order );
		if ( ! $order || '' !== (string) $order->get_meta( self::META ) ) {
			return;
		}
		$order->update_meta_data( self::META, self::current() );
		$order->save_meta_data();
	}

	/**
	 * An order's source: the one Cartlum kept, else WooCommerce's own order attribution.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function order_source( $order ) {
		$kept = (string) $order->get_meta( self::META );
		if ( '' !== $kept && 'direct' !== $kept ) {
			return self::clean( $kept );
		}
		foreach ( array( '_wc_order_attribution_utm_source', '_wc_order_attribution_referrer' ) as $key ) {
			$value = (string) $order->get_meta( $key );
			if ( '_wc_order_attribution_referrer' === $key ) {
				$value = (string) wp_parse_url( $value, PHP_URL_HOST );
			}
			$found = self::source_for( $value );
			if ( '' !== $found ) {
				return $found;
			}
		}
		$type = (string) $order->get_meta( '_wc_order_attribution_source_type' );
		if ( in_array( $type, array( 'referral', 'organic', 'utm' ), true ) ) {
			return 'other';
		}
		return 'direct';
	}

	/**
	 * Order statuses that are real orders (not unpaid drafts or failed payments).
	 *
	 * @return string[]
	 */
	private static function placed_statuses() {
		$all = array_keys( wc_get_order_statuses() );
		return array_values( array_diff( $all, array( 'wc-pending', 'wc-failed', 'wc-checkout-draft' ) ) );
	}

	/**
	 * The funnel of the last days (today included), cached for 10 minutes.
	 *
	 * @param int  $days  Days.
	 * @param bool $fresh Ignore the cache.
	 * @return array { days: string[], total: {views, carts, checkouts, orders, sales}, by_day: {day: {…}},
	 *               by_product: {id: {name, views, carts, checkouts, orders, sales}}, by_source: {source: {…}}, at }
	 */
	public static function report( $days, $fresh = false ) {
		global $wpdb;
		$days   = max( 1, (int) $days );
		$key    = 'cartlum_funnel_' . $days;
		$cached = $fresh ? false : get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$zero  = array(
			'views'     => 0,
			'carts'     => 0,
			'checkouts' => 0,
			'orders'    => 0,
			'sales'     => 0.0,
		);
		$since = self::day( $days - 1 );
		$out   = array(
			'days'       => array(),
			'total'      => $zero,
			'by_day'     => array(),
			'by_product' => array(),
			'by_source'  => array(),
			'capped'     => false,
		);
		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$out['days'][]                    = self::day( $i );
			$out['by_day'][ self::day( $i ) ] = $zero;
		}

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT day, product_id, source, views, carts, checkouts FROM %i WHERE day >= %s', Cartlum_Install::table( 'stats' ), $since ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cached in a transient.
		foreach ( (array) $rows as $row ) {
			$day    = (string) $row['day'];
			$id     = (int) $row['product_id'];
			$source = self::clean( $row['source'] );
			if ( ! isset( $out['by_day'][ $day ] ) ) {
				continue;
			}
			$out['by_source'][ $source ] = $out['by_source'][ $source ] ?? $zero;
			if ( 0 === $id ) {
				// The store row: checkouts once per visit, whatever the cart held.
				$out['total']['checkouts']                += (int) $row['checkouts'];
				$out['by_day'][ $day ]['checkouts']       += (int) $row['checkouts'];
				$out['by_source'][ $source ]['checkouts'] += (int) $row['checkouts'];
				continue;
			}
			$out['by_product'][ $id ] = $out['by_product'][ $id ] ?? $zero;
			foreach ( array( 'views', 'carts' ) as $col ) {
				$out['total'][ $col ]                += (int) $row[ $col ];
				$out['by_day'][ $day ][ $col ]       += (int) $row[ $col ];
				$out['by_source'][ $source ][ $col ] += (int) $row[ $col ];
			}
			foreach ( array( 'views', 'carts', 'checkouts' ) as $col ) {
				$out['by_product'][ $id ][ $col ] += (int) $row[ $col ];
			}
		}

		$start  = strtotime( $since . ' 00:00:00 ' . wp_timezone_string() );
		$orders = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => self::placed_statuses(),
				'date_created' => '>=' . $start,
				'limit'        => self::LIMIT,
				'orderby'      => 'date',
				'order'        => 'DESC',
			)
		);
		$out['capped'] = count( $orders ) >= self::LIMIT;
		foreach ( $orders as $order ) {
			$created = $order->get_date_created();
			$day     = $created ? wp_date( 'Y-m-d', $created->getTimestamp() ) : '';
			if ( ! isset( $out['by_day'][ $day ] ) ) {
				continue;
			}
			$counts = ! $order->has_status( array( 'cancelled', 'refunded' ) );
			$money  = $counts ? (float) $order->get_total() - (float) $order->get_total_refunded() : 0.0;
			$source = self::order_source( $order );

			++$out['total']['orders'];
			$out['total']['sales'] += $money;
			++$out['by_day'][ $day ]['orders'];
			$out['by_day'][ $day ]['sales'] += $money;
			$out['by_source'][ $source ]     = $out['by_source'][ $source ] ?? $zero;
			++$out['by_source'][ $source ]['orders'];
			$out['by_source'][ $source ]['sales'] += $money;

			$seen = array();
			foreach ( $order->get_items() as $item ) {
				$id = (int) $item->get_product_id();
				if ( ! $id ) {
					continue;
				}
				$out['by_product'][ $id ] = $out['by_product'][ $id ] ?? $zero;
				if ( ! isset( $seen[ $id ] ) ) {
					$seen[ $id ] = true;
					++$out['by_product'][ $id ]['orders'];
				}
				if ( $counts ) {
					$out['by_product'][ $id ]['sales'] += (float) $item->get_total() + (float) $item->get_total_tax();
				}
			}
		}
		foreach ( $out['by_product'] as $id => $row ) {
			$product                           = wc_get_product( $id );
			$out['by_product'][ $id ]['name'] = $product ? wp_strip_all_tags( $product->get_name() ) : '#' . $id;
		}
		uasort(
			$out['by_product'],
			function ( $a, $b ) {
				return array( $b['sales'], $b['views'] ) <=> array( $a['sales'], $a['views'] );
			}
		);
		uasort(
			$out['by_source'],
			function ( $a, $b ) {
				return array( $b['orders'], $b['views'] ) <=> array( $a['orders'], $a['views'] );
			}
		);
		$out['at'] = time();
		set_transient( $key, $out, 10 * MINUTE_IN_SECONDS );
		return $out;
	}

	/**
	 * Counted rows of the last days, for Cartlum Cloud.
	 *
	 * @param int $days Days (today included).
	 * @return array[] { day, product_id, source, views, carts, checkouts }
	 */
	public static function rows( $days = 2 ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT day, product_id, source, views, carts, checkouts FROM %i WHERE day >= %s ORDER BY day DESC, product_id LIMIT 2000', Cartlum_Install::table( 'stats' ), self::day( max( 1, (int) $days ) - 1 ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- every 5 minutes, 2000 rows at most.
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'day'        => (string) $row['day'],
				'product_id' => (string) (int) $row['product_id'],
				'source'     => self::clean( $row['source'] ),
				'views'      => (int) $row['views'],
				'carts'      => (int) $row['carts'],
				'checkouts'  => (int) $row['checkouts'],
			);
		}
		return $out;
	}

	/**
	 * Daily job: forgets counts older than about 13 months.
	 */
	public static function cleanup() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s', Cartlum_Install::table( 'stats' ), self::day( self::KEEP ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- daily cleanup.
	}
}
