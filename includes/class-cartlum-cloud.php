<?php
/**
 * Cartlum Cloud: sends this store's orders and products to the owner's Cartlum Cloud business, where
 * staff confirm, send and close them. Nothing is sent until the owner pastes the connection code
 * from the Cloud panel. Nothing talks to the cloud during checkout: a new order is only marked
 * (order meta) and a background job (Action Scheduler) sends it; when the cloud cannot be reached
 * the job tries again after 1, 5 and 30 minutes, 2 hours, then every hour for 3 days, and an hourly
 * sweep sends anything still marked. Every 5 minutes the store and the cloud compare notes
 * (shop_woo_sync): orders the cloud lacks are sent again, the statuses staff set in the cloud are
 * written on the store's orders, and, when the owner switches it on in the cloud, the stock of linked
 * products is set from the cloud's. The plugin asks; the cloud never calls the store.
 *
 * @package Cartlum
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cartlum_Cloud.
 */
class Cartlum_Cloud {

	const OPTION = 'cartlum_cloud';
	const WAIT   = '_cartlum_cloud_wait';
	const GROUP  = 'cartlum';
	const DAYS   = 3;
	const REFUSE = '_cartlum_cloud_refused';
	const EVERY  = 300;
	const BLOCK  = 'cartlum_cloud_block';

	/**
	 * True while the plugin writes what the cloud asked for, so those changes are not sent back.
	 *
	 * @var bool
	 */
	private static $writing = false;

	/**
	 * Products the cloud made or changed in this request. WooCommerce saves a variable product once more at shutdown,
	 * after the writing is over; that save is not sent back either.
	 *
	 * @var array<int, true>
	 */
	private static $written = array();

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'cartlum_cloud_send', array( __CLASS__, 'send' ), 10, 2 );
		add_action( 'cartlum_cloud_sweep', array( __CLASS__, 'sweep' ) );
		add_action( 'cartlum_cloud_products', array( __CLASS__, 'send_products' ) );
		add_action( 'cartlum_cloud_product', array( __CLASS__, 'send_product' ) );
		add_action( 'cartlum_cloud_sync', array( __CLASS__, 'sync' ) );
		add_action( 'cartlum_cloud_cart', array( __CLASS__, 'send_cart' ), 10, 2 );
		add_action( 'cartlum_settings_before_fields', array( __CLASS__, 'screen' ) );
		if ( ! self::connected() ) {
			return;
		}
		add_action( 'woocommerce_new_order', array( __CLASS__, 'mark' ), 20 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'mark' ), 20 );
		add_action( 'woocommerce_process_shop_order_meta', array( __CLASS__, 'mark' ), 60 );
		add_action( 'woocommerce_new_product', array( __CLASS__, 'mark_product' ) );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'mark_product' ) );
		add_action( 'cartlum_cart_abandoned', array( __CLASS__, 'mark_cart' ) );
	}

	/**
	 * Admin handlers.
	 */
	public static function admin_init() {
		add_action( 'admin_post_cartlum_cloud_connect', array( __CLASS__, 'handle_connect' ) );
		add_action( 'admin_post_cartlum_cloud_test', array( __CLASS__, 'handle_test' ) );
		add_action( 'admin_post_cartlum_cloud_products', array( __CLASS__, 'handle_products' ) );
		add_action( 'admin_post_cartlum_cloud_disconnect', array( __CLASS__, 'handle_disconnect' ) );
	}

	/**
	 * The saved connection: url, site_key, secret, and what the cloud last said.
	 *
	 * @return array
	 */
	public static function state() {
		$state = get_option( self::OPTION );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Whether the store is connected.
	 *
	 * @return bool
	 */
	public static function connected() {
		$state = self::state();
		return ! empty( $state['url'] ) && ! empty( $state['site_key'] ) && ! empty( $state['secret'] );
	}

	/**
	 * Saves part of the state.
	 *
	 * @param array $changes Keys to set.
	 */
	private static function save_state( array $changes ) {
		update_option( self::OPTION, array_merge( self::state(), $changes ), false );
	}

	/**
	 * Reads a connection code: "cl1." + base64url of {u: cloud address, k: site key, s: key}.
	 *
	 * @param string $code Code.
	 * @return array|WP_Error { url, site_key, secret }.
	 */
	public static function parse_code( $code ) {
		$code = preg_replace( '/\s+/', '', (string) $code );
		$bad  = new WP_Error( 'cartlum_cloud_code', __( 'That code is not a Cartlum Cloud connection code. Copy it again from Online orders → WooCommerce in your Cartlum Cloud panel.', 'cartlum' ) );
		if ( 0 !== strpos( $code, 'cl1.' ) ) {
			return $bad;
		}
		$json = base64_decode( strtr( substr( $code, 4 ), '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the code's own format, not obfuscation.
		$data = false === $json ? null : json_decode( $json, true );
		if ( ! is_array( $data ) || empty( $data['u'] ) || empty( $data['k'] ) || empty( $data['s'] ) ) {
			return $bad;
		}
		$url  = untrailingslashit( esc_url_raw( (string) $data['u'] ) );
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$safe = 0 === strpos( $url, 'https://' ) || ( 0 === strpos( $url, 'http://' ) && in_array( $host, array( 'localhost', '127.0.0.1' ), true ) );
		if ( ! $safe || ! preg_match( '/^[A-Za-z0-9_-]{8,100}$/', (string) $data['k'] ) || ! preg_match( '/^[A-Za-z0-9_-]{16,200}$/', (string) $data['s'] ) ) {
			return $bad;
		}
		return array(
			'url'      => $url,
			'site_key' => (string) $data['k'],
			'secret'   => (string) $data['s'],
		);
	}

	/**
	 * One action on the cloud, through its server-to-server bridge.
	 *
	 * @param string     $action Action.
	 * @param array      $args   Arguments.
	 * @param array|null $conn   Connection (default: the saved one).
	 * @return array|WP_Error The answer's data. WP_Error code: the cloud's error code, or http_failed.
	 */
	public static function call( $action, array $args, $conn = null ) {
		$conn = $conn ? $conn : self::state();
		$res  = wp_remote_post(
			$conn['url'] . '/functions/v1/connect-wp-bridge',
			array(
				'timeout' => 15,
				'headers' => array(
					'Content-Type'         => 'application/json',
					'x-fcc-bridge-secret'  => $conn['secret'],
				),
				'body'    => wp_json_encode(
					array(
						'site_key' => $conn['site_key'],
						'user'     => array(
							'id'   => '0',
							'name' => 'WooCommerce',
							'role' => 'front_desk',
						),
						'action'   => $action,
						'args'     => $args,
					)
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'http_failed', $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( $code >= 200 && $code < 300 && is_array( $body ) && array_key_exists( 'data', $body ) ) {
			return is_array( $body['data'] ) ? $body['data'] : array();
		}
		if ( $code >= 400 && $code < 500 && is_array( $body ) && ! empty( $body['error'] ) ) {
			return new WP_Error( sanitize_key( $body['error'] ), (string) $body['error'] );
		}
		/* translators: %d: HTTP status code */
		return new WP_Error( 'http_failed', sprintf( __( 'Cartlum Cloud answered %d.', 'cartlum' ), $code ) );
	}

	/**
	 * Tells the cloud about this store; the answer says its location and whether it takes orders.
	 *
	 * @param array|null $conn Connection.
	 * @return array|WP_Error
	 */
	public static function hello( $conn = null ) {
		return self::call(
			'shop_woo_hello',
			array(
				'url'      => home_url( '/' ),
				'currency' => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
				'version'  => CARTLUM_VERSION,
			),
			$conn
		);
	}

	/**
	 * Marks an order to send and queues the job. Only database writes: safe during checkout.
	 *
	 * @param int $order_id Order.
	 */
	public static function mark( $order_id ) {
		if ( self::$writing ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || 'shop_order' !== $order->get_type() ) {
			return;
		}
		if ( ! $order->get_meta( self::WAIT ) ) {
			$order->update_meta_data( self::WAIT, time() );
			$order->delete_meta_data( self::REFUSE );
			$order->save_meta_data();
		}
		self::queue( 'cartlum_cloud_send', array( (int) $order_id, 1 ) );
	}

	/**
	 * Queues a background job once.
	 *
	 * @param string $hook Hook.
	 * @param array  $args Arguments.
	 */
	private static function queue( $hook, array $args ) {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( $hook, $args, self::GROUP ) ) {
			as_enqueue_async_action( $hook, $args, self::GROUP );
		}
	}

	/**
	 * Money as minor units (a string, as the cloud reads it).
	 *
	 * @param float|string $amount Amount.
	 * @return string
	 */
	private static function minor( $amount ) {
		return (string) max( 0, (int) round( (float) $amount * 100 ) );
	}

	/**
	 * What the cloud is sent for an order. Nothing that changes by itself (dates) is in it, so the
	 * cloud can tell a real change from a status ping.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function payload( $order ) {
		$lines = array();
		foreach ( $order->get_items() as $item ) {
			$qty     = max( 1, (int) $item->get_quantity() );
			$product = $item->get_product();
			$lines[] = array(
				'product_id'   => (string) $item->get_product_id(),
				'variation_id' => (string) $item->get_variation_id(),
				'sku'          => $product ? (string) $product->get_sku() : '',
				'name'         => wp_strip_all_tags( $item->get_name() ),
				'qty'          => (string) $qty,
				'price_minor'  => (string) (int) round( ( (float) $item->get_subtotal() + (float) $item->get_subtotal_tax() ) * 100 / $qty ),
			);
		}
		$extra_discount = 0.0;
		foreach ( $order->get_fees() as $fee ) {
			$amount = (float) $fee->get_total() + (float) $fee->get_total_tax();
			if ( $amount < 0 ) {
				$extra_discount += -$amount;
			} elseif ( $amount > 0 ) {
				$lines[] = array(
					'name'        => wp_strip_all_tags( $fee->get_name() ),
					'qty'         => '1',
					'price_minor' => self::minor( $amount ),
				);
			}
		}
		$first   = $order->get_shipping_first_name() ? $order->get_shipping_first_name() : $order->get_billing_first_name();
		$last    = $order->get_shipping_first_name() ? $order->get_shipping_last_name() : $order->get_billing_last_name();
		$ship    = '' !== trim( $order->get_shipping_address_1() );
		$address = $ship ? array( $order->get_shipping_address_1(), $order->get_shipping_address_2() ) : array( $order->get_billing_address_1(), $order->get_billing_address_2() );
		$country = $ship ? $order->get_shipping_country() : $order->get_billing_country();
		$state   = $ship ? $order->get_shipping_state() : $order->get_billing_state();
		$city    = $ship ? $order->get_shipping_city() : $order->get_billing_city();
		$states  = ( $country && function_exists( 'WC' ) && WC()->countries ) ? WC()->countries->get_states( $country ) : array();
		$paid    = $order->get_date_paid() && 'cod' !== $order->get_payment_method();
		$phone   = $order->get_billing_phone() ? $order->get_billing_phone() : $order->get_shipping_phone();
		return array(
			'id'             => (string) $order->get_id(),
			'number'         => (string) $order->get_order_number(),
			'status'         => (string) $order->get_status(),
			'name'           => trim( $first . ' ' . $last ),
			'phone'          => (string) $phone,
			'address'        => trim( implode( ', ', array_filter( array_map( 'trim', $address ) ) ) ),
			'district'       => is_array( $states ) && isset( $states[ $state ] ) ? html_entity_decode( $states[ $state ] ) : (string) $state,
			'area'           => (string) $city,
			'note'           => (string) $order->get_customer_note(),
			'delivery_minor' => self::minor( (float) $order->get_shipping_total() + (float) $order->get_shipping_tax() ),
			'discount_minor' => self::minor( (float) $order->get_discount_total() + (float) $order->get_discount_tax() + $extra_discount ),
			'paid_minor'     => $paid ? self::minor( $order->get_total() ) : '0',
			'paid_via'       => $paid ? (string) $order->get_payment_method_title() : '',
			'src'            => Cartlum_Analytics::order_source( $order ),
			// The ad campaign from WooCommerce's order attribution: the Cloud's order analysis shares that campaign's ad spend by its orders.
			'campaign'       => mb_substr( trim( (string) $order->get_meta( '_wc_order_attribution_utm_campaign' ) ), 0, 150 ),
			'lines'          => $lines,
		);
	}

	/**
	 * The job: sends one order, and plans the next try when the cloud cannot be reached.
	 *
	 * @param int $order_id Order.
	 * @param int $attempt  Attempt, from 1.
	 */
	public static function send( $order_id, $attempt = 1 ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! self::connected() ) {
			return;
		}
		$res = self::call( 'shop_woo_order', self::payload( $order ) );
		if ( is_wp_error( $res ) && in_array( $res->get_error_code(), array( 'http_failed', 'server_error' ), true ) ) {
			self::save_state( array( 'last_error' => $res->get_error_message() ) );
			$since  = (int) $order->get_meta( self::WAIT );
			$delays = array( 60, 300, 1800, 7200 );
			$delay  = $delays[ $attempt - 1 ] ?? HOUR_IN_SECONDS;
			if ( function_exists( 'as_schedule_single_action' ) && ( ! $since || time() + $delay < $since + self::DAYS * DAY_IN_SECONDS ) ) {
				as_schedule_single_action( time() + $delay, 'cartlum_cloud_send', array( (int) $order_id, (int) $attempt + 1 ), self::GROUP );
			}
			return;
		}
		// Sent, skipped, or refused for good (a wrong key, an order the cloud cannot read): not sent again
		// (a refused order not even by the 5-minute check, until it changes).
		$order->delete_meta_data( self::WAIT );
		if ( is_wp_error( $res ) || ! empty( $res['error'] ) ) {
			$order->update_meta_data( self::REFUSE, time() );
		}
		$order->save_meta_data();
		if ( is_wp_error( $res ) ) {
			self::save_state( array( 'last_error' => self::error_text( $res->get_error_code() ) ) );
		} elseif ( ! empty( $res['error'] ) ) {
			/* translators: 1: order number, 2: the cloud's reason */
			self::save_state( array( 'last_error' => sprintf( __( 'Order %1$s was not taken: %2$s', 'cartlum' ), $order->get_order_number(), self::error_text( (string) $res['error'] ) ) ) );
		} else {
			self::save_state(
				array(
					'last_sent'   => time(),
					'last_number' => (string) $order->get_order_number(),
					'last_error'  => '',
				)
			);
		}
	}

	/**
	 * A cloud error code in words.
	 *
	 * @param string $code Code.
	 * @return string
	 */
	public static function error_text( $code ) {
		$texts = array(
			'invalid_phone'       => __( 'the phone number could not be read', 'cartlum' ),
			'invalid_order'       => __( 'the order could not be read (no products, or more than 100 of one)', 'cartlum' ),
			'bridge_forbidden'    => __( 'Cartlum Cloud refused the connection. Make a new code in the panel and connect again.', 'cartlum' ),
			'site_not_allowed'    => __( 'Cartlum Cloud refused the connection. Make a new code in the panel and connect again.', 'cartlum' ),
			'module_locked'       => __( 'Online orders are not in your Cartlum Cloud package.', 'cartlum' ),
			'store_not_connected' => __( 'The store is not connected yet. Press Test connection.', 'cartlum' ),
		);
		return $texts[ $code ] ?? $code;
	}

	/**
	 * Hourly: orders still marked (a job lost, the cloud down for long) are queued again; orders
	 * marked more than 3 days ago are given up.
	 */
	public static function sweep() {
		if ( ! self::connected() ) {
			return;
		}
		self::schedule();
		$ids = wc_get_orders(
			array(
				'limit'      => 50,
				'return'     => 'ids',
				'type'       => 'shop_order',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- hourly, 50 orders at most.
					array(
						'key'     => self::WAIT,
						'value'   => time() - 10 * MINUTE_IN_SECONDS,
						'compare' => '<',
						'type'    => 'NUMERIC',
					),
				),
			)
		);
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			if ( (int) $order->get_meta( self::WAIT ) < time() - self::DAYS * DAY_IN_SECONDS ) {
				$order->delete_meta_data( self::WAIT );
				$order->save_meta_data();
				continue;
			}
			$pending = function_exists( 'as_get_scheduled_actions' ) ? as_get_scheduled_actions(
				array(
					'hook'   => 'cartlum_cloud_send',
					'status' => ActionScheduler_Store::STATUS_PENDING,
					'group'  => self::GROUP,
					'search' => '[' . (int) $id . ',',
				),
				'ids'
			) : array();
			if ( ! $pending ) {
				self::queue( 'cartlum_cloud_send', array( (int) $id, 1 ) );
			}
		}
	}

	/**
	 * How many orders wait to be sent.
	 *
	 * @return int
	 */
	public static function waiting() {
		return count(
			wc_get_orders(
				array(
					'limit'      => 200,
					'return'     => 'ids',
					'type'       => 'shop_order',
					'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the settings screen only.
						array(
							'key'     => self::WAIT,
							'compare' => 'EXISTS',
						),
					),
				)
			)
		);
	}

	/**
	 * A product (and its variations) as the cloud reads them.
	 *
	 * @param WC_Product $product Product.
	 * @return array
	 */
	public static function product_rows( $product ) {
		$rows = array();
		$add  = function ( $p, $parent_id ) use ( &$rows ) {
			$rows[] = array(
				'product_id'   => (string) ( $parent_id ? $parent_id : $p->get_id() ),
				'variation_id' => (string) ( $parent_id ? $p->get_id() : 0 ),
				'sku'          => substr( (string) $p->get_sku(), 0, 80 ),
				'name'         => substr( wp_strip_all_tags( $p->get_name() ), 0, 200 ),
				'price_minor'  => '' === (string) $p->get_price() ? '' : self::minor( $p->get_price() ),
				'stock'        => $p->managing_stock() ? (string) (int) $p->get_stock_quantity() : '',
			);
		};
		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $child_id ) {
				$child = wc_get_product( $child_id );
				if ( $child ) {
					$add( $child, $product->get_id() );
				}
			}
		} else {
			$add( $product, 0 );
		}
		return $rows;
	}

	/**
	 * The job: all published products, a page at a time (each page its own job).
	 *
	 * @param int $page Page, from 1.
	 */
	public static function send_products( $page = 1 ) {
		if ( ! self::connected() ) {
			return;
		}
		$page     = max( 1, (int) $page );
		$products = wc_get_products(
			array(
				'status'  => 'publish',
				'limit'   => 25,
				'page'    => $page,
				'orderby' => 'ID',
				'order'   => 'ASC',
				'type'    => array( 'simple', 'variable' ),
			)
		);
		$rows = array();
		foreach ( $products as $product ) {
			$rows = array_merge( $rows, self::product_rows( $product ) );
		}
		foreach ( array_chunk( $rows, 100 ) as $chunk ) {
			$res = self::call( 'shop_woo_products', array( 'products' => $chunk ) );
			if ( is_wp_error( $res ) ) {
				self::save_state( array( 'last_error' => self::error_text( $res->get_error_code() ) ) );
				return;
			}
		}
		if ( 25 === count( $products ) && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'cartlum_cloud_products', array( $page + 1 ), self::GROUP );
		} else {
			self::save_state( array( 'products_at' => time() ) );
		}
	}

	/**
	 * A product saved: queued for the cloud.
	 *
	 * @param int $product_id Product.
	 */
	public static function mark_product( $product_id ) {
		if ( self::$writing || isset( self::$written[ (int) $product_id ] ) ) {
			return;
		}
		self::queue( 'cartlum_cloud_product', array( (int) $product_id ) );
	}

	/**
	 * The job: one product.
	 *
	 * @param int $product_id Product.
	 */
	public static function send_product( $product_id ) {
		$product = wc_get_product( $product_id );
		if ( ! $product || ! self::connected() || 'publish' !== $product->get_status() ) {
			return;
		}
		if ( $product->is_type( 'variation' ) ) {
			$product = wc_get_product( $product->get_parent_id() );
		}
		if ( $product && ( $product->is_type( 'simple' ) || $product->is_type( 'variable' ) ) ) {
			self::call( 'shop_woo_products', array( 'products' => array_slice( self::product_rows( $product ), 0, 100 ) ) );
		}
	}

	/**
	 * The background jobs that repeat: the hourly sweep and the 5-minute sync.
	 */
	private static function schedule() {
		if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( 'cartlum_cloud_sweep', array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS, 'cartlum_cloud_sweep', array(), self::GROUP );
		}
		if ( ! as_has_scheduled_action( 'cartlum_cloud_sync', array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + self::EVERY, self::EVERY, 'cartlum_cloud_sync', array(), self::GROUP );
		}
	}

	/**
	 * Queues an abandoned cart with a phone number for the cloud (an incomplete order to call). Only a
	 * background job is added: the cart's own save is not slowed down.
	 *
	 * @param int $cart_id Cart.
	 */
	public static function mark_cart( $cart_id ) {
		$cart = Cartlum_Carts::get( $cart_id );
		if ( ! $cart || '' === (string) $cart->phone ) {
			return;
		}
		self::queue( 'cartlum_cloud_cart', array( (int) $cart_id, 1 ) );
	}

	/**
	 * What the cloud is sent for a cart: the customer, the products (price of one) and the total.
	 *
	 * @param object $cart Cart row.
	 * @return array
	 */
	public static function cart_payload( $cart ) {
		$lines = array();
		foreach ( (array) json_decode( (string) $cart->cart_contents, true ) as $line ) {
			$qty     = max( 1, min( 100, (int) ( $line['quantity'] ?? 1 ) ) );
			$pid     = absint( $line['product_id'] ?? 0 );
			$name    = trim( wp_strip_all_tags( (string) ( $line['name'] ?? '' ) ) );
			$lines[] = array(
				'product_id'   => $pid ? (string) $pid : '',
				'variation_id' => (string) absint( $line['variation_id'] ?? 0 ),
				'name'         => mb_substr( '' !== $name ? $name : '#' . $pid, 0, 160 ),
				'qty'          => (string) $qty,
				'price_minor'  => (string) max( 0, (int) round( (float) ( $line['line_total'] ?? 0 ) * 100 / $qty ) ),
			);
		}
		return array(
			'id'          => (string) $cart->id,
			'status'      => (string) $cart->status,
			'name'        => mb_substr( (string) $cart->name, 0, 120 ),
			'phone'       => (string) $cart->phone,
			'total_minor' => self::minor( $cart->cart_total ),
			'started_at'  => gmdate( 'c', (int) strtotime( $cart->created_at . ' UTC' ) ),
			'lines'       => array_slice( $lines, 0, 50 ),
		);
	}

	/**
	 * The job: sends one cart, and tries again later when the cloud cannot be reached (for a day).
	 *
	 * @param int $cart_id Cart.
	 * @param int $attempt Attempt, from 1.
	 */
	public static function send_cart( $cart_id, $attempt = 1 ) {
		$cart = Cartlum_Carts::get( $cart_id );
		if ( ! $cart || ! self::connected() || '' === (string) $cart->phone || ! in_array( $cart->status, array( 'abandoned', 'lost', 'recovered', 'converted' ), true ) ) {
			return;
		}
		$res = self::call( 'shop_woo_cart', self::cart_payload( $cart ) );
		if ( is_wp_error( $res ) && in_array( $res->get_error_code(), array( 'http_failed', 'server_error' ), true ) ) {
			$delays = array( 60, 300, 1800, 7200, 21600, 43200 );
			if ( isset( $delays[ $attempt - 1 ] ) && function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + $delays[ $attempt - 1 ], 'cartlum_cloud_cart', array( (int) $cart_id, (int) $attempt + 1 ), self::GROUP );
			}
		}
	}

	/**
	 * The store's carts with a number that changed in the last 2 days (id and status), so the cloud
	 * hears when one is bought and can ask for those it lacks.
	 *
	 * @return array
	 */
	public static function recent_carts() {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, status FROM %i WHERE phone <> '' AND status IN ('abandoned','lost','recovered','converted') AND ( abandoned_at > %s OR closed_at > %s ) ORDER BY id DESC LIMIT 200", Cartlum_Install::table( 'carts' ), $since, $since ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- every 5 minutes, 200 rows at most.
		$out   = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'id'     => (string) $row->id,
				'status' => (string) $row->status,
			);
		}
		return $out;
	}

	/**
	 * Calls staff logged in the cloud, written on the store's carts like a call logged here: the
	 * cart's timeline and last answer, contacted (unless nobody was reached), and the automatic
	 * reminders stopped once someone was reached.
	 *
	 * @param array $calls { id, answer, note }.
	 */
	public static function apply_calls( array $calls ) {
		foreach ( $calls as $row ) {
			$cart   = Cartlum_Carts::get( absint( $row['id'] ?? 0 ) );
			$answer = sanitize_key( (string) ( $row['answer'] ?? '' ) );
			if ( ! $cart || ! isset( Cartlum_Contact::call_outcomes()[ $answer ] ) ) {
				continue;
			}
			$note = trim( sanitize_text_field( (string) ( $row['note'] ?? '' ) ) );
			/* translators: %s: the staff member's note, may be empty */
			Cartlum_Contact::log_call( $cart, $answer, trim( sprintf( __( 'Cartlum Cloud: %s', 'cartlum' ), $note ) ) );
			if ( ! in_array( $answer, array( 'no_answer', 'wrong_number' ), true ) && ! (int) $cart->flow_stopped ) {
				Cartlum_Flow::stop( $cart );
			}
		}
	}

	/**
	 * The store's orders changed in the last 2 days, as the cloud compares them: id and status.
	 * Orders already waiting to be sent, and those the cloud refused, are left out.
	 *
	 * @return array
	 */
	public static function recent() {
		$rows   = array();
		$orders = wc_get_orders(
			array(
				'limit'         => 200,
				'type'          => 'shop_order',
				'date_modified' => '>' . ( time() - 2 * DAY_IN_SECONDS ),
				'orderby'       => 'modified',
				'order'         => 'DESC',
			)
		);
		foreach ( $orders as $order ) {
			if ( $order->get_meta( self::WAIT ) || $order->get_meta( self::REFUSE ) ) {
				continue;
			}
			$rows[] = array(
				'id'     => (string) $order->get_id(),
				'status' => (string) $order->get_status(),
			);
		}
		return $rows;
	}

	/**
	 * The cloud's order statuses in words, for the order note.
	 *
	 * @return array
	 */
	private static function cloud_labels() {
		return array(
			'new'       => __( 'taken up again', 'cartlum' ),
			'confirmed' => __( 'confirmed', 'cartlum' ),
			'sent'      => __( 'sent to the customer', 'cartlum' ),
			'delivered' => __( 'delivered', 'cartlum' ),
			'partial'   => __( 'partly delivered', 'cartlum' ),
			'returned'  => __( 'returned', 'cartlum' ),
			'cancelled' => __( 'cancelled', 'cartlum' ),
		);
	}

	/**
	 * Whether the cloud may move an order from one status to another (never back from a closed one).
	 *
	 * @param string $from Status now.
	 * @param string $to   Status asked for.
	 * @return bool
	 */
	public static function may_move( $from, $to ) {
		$from_ok = array(
			'processing' => array( 'pending', 'on-hold', 'cancelled', 'failed' ),
			'completed'  => array( 'pending', 'on-hold', 'processing' ),
			'cancelled'  => array( 'pending', 'on-hold', 'processing', 'completed' ),
		);
		return isset( $from_ok[ $to ] ) && in_array( $from, $from_ok[ $to ], true );
	}

	/**
	 * Writes what the cloud asked for: order statuses (with a note), stock, and prices (when the cloud
	 * owns the store's products). Returns what was done, for the cloud.
	 *
	 * @param array $res The cloud's answer.
	 * @return array { orders, stock, prices, created, create_failed, content }
	 */
	public static function apply( array $res ) {
		$done   = array(
			'orders'        => array(),
			'stock'         => array(),
			'prices'        => array(),
			'created'       => array(),
			'create_failed' => array(),
			'content'       => array(),
		);
		$labels = self::cloud_labels();
		self::$writing = true;
		foreach ( (array) ( $res['orders'] ?? array() ) as $row ) {
			$id    = absint( $row['id'] ?? 0 );
			$cloud = sanitize_key( (string) ( $row['status'] ?? '' ) );
			if ( ! $id || ! isset( $labels[ $cloud ] ) ) {
				continue;
			}
			$order = wc_get_order( $id );
			$now   = '';
			if ( $order && 'shop_order' === $order->get_type() ) {
				/* translators: 1: what happened, e.g. "delivered", 2: the order's number in Cartlum Cloud */
				$note = sprintf( __( 'Cartlum Cloud: %1$s (%2$s).', 'cartlum' ), $labels[ $cloud ], sanitize_text_field( (string) ( $row['number'] ?? '' ) ) );
				if ( 'steadfast' === ( $row['courier'] ?? '' ) && ! empty( $row['tracking'] ) ) {
					/* translators: %s: Steadfast tracking code */
					$note .= ' ' . sprintf( __( 'Steadfast tracking: %s', 'cartlum' ), sanitize_text_field( (string) $row['tracking'] ) );
				}
				$to   = sanitize_key( (string) ( $row['woo'] ?? '' ) );
				if ( $to && self::may_move( $order->get_status(), $to ) ) {
					$order->update_status( $to, $note );
				} else {
					$order->add_order_note( $note );
				}
				$now = (string) $order->get_status();
			}
			$done['orders'][] = array(
				'id'     => (string) $id,
				'status' => $cloud,
				'woo'    => $now,
			);
		}
		foreach ( (array) ( $res['stock'] ?? array() ) as $row ) {
			$pid = absint( $row['product_id'] ?? 0 );
			$vid = absint( $row['variation_id'] ?? 0 );
			$qty = max( 0, (int) ( $row['qty'] ?? 0 ) );
			if ( ! $pid ) {
				continue;
			}
			$product = wc_get_product( $vid ? $vid : $pid );
			if ( $product ) {
				if ( ! $product->get_manage_stock() ) {
					$product->set_manage_stock( true );
					$product->set_stock_quantity( $qty );
					$product->save();
				} elseif ( (int) $product->get_stock_quantity() !== $qty ) {
					wc_update_product_stock( $product, $qty, 'set' );
				}
			}
			$done['stock'][] = array(
				'product_id'   => (string) $pid,
				'variation_id' => (string) $vid,
				'qty'          => (string) $qty,
			);
		}
		foreach ( (array) ( $res['prices'] ?? array() ) as $row ) {
			$pid   = absint( $row['product_id'] ?? 0 );
			$vid   = absint( $row['variation_id'] ?? 0 );
			$price = (string) ( $row['price_minor'] ?? '' );
			if ( ! $pid || ! preg_match( '/^[0-9]{1,12}$/', $price ) ) {
				continue;
			}
			$product = wc_get_product( $vid ? $vid : $pid );
			if ( $product && ! $product->is_type( 'variable' ) ) {
				if ( self::minor( $product->get_regular_price() ) !== $price || '' !== (string) $product->get_sale_price() ) {
					$product->set_regular_price( wc_format_decimal( (int) $price / 100 ) );
					$product->set_sale_price( '' );
					$product->set_date_on_sale_from( '' );
					$product->set_date_on_sale_to( '' );
					$product->save();
				}
			}
			$done['prices'][] = array(
				'product_id'   => (string) $pid,
				'variation_id' => (string) $vid,
				'price_minor'  => $price,
			);
		}
		foreach ( array_slice( (array) ( $res['create'] ?? array() ), 0, 10 ) as $row ) {
			if ( ! is_array( $row ) || ! preg_match( '/^[0-9a-f-]{36}$/', (string) ( $row['ref'] ?? '' ) ) ) {
				continue;
			}
			try {
				$done['created'][] = self::create_product( $row );
			} catch ( Exception $e ) {
				$done['create_failed'][] = array(
					'ref'   => (string) $row['ref'],
					'error' => substr( wp_strip_all_tags( $e->getMessage() ), 0, 200 ),
				);
			}
		}
		// The shop's delivery days, for the pre-order line (sent while the cloud owns the store).
		if ( isset( $res['delivery_days'] ) && is_array( $res['delivery_days'] ) ) {
			$all = Cartlum_Settings::all();
			$in  = max( 0, min( 30, (int) ( $res['delivery_days']['inside'] ?? 1 ) ) );
			$out = max( 0, min( 30, (int) ( $res['delivery_days']['outside'] ?? 3 ) ) );
			if ( (int) $all['preorder_days_inside'] !== $in || (int) $all['preorder_days_outside'] !== $out ) {
				$all['preorder_days_inside']  = $in;
				$all['preorder_days_outside'] = $out;
				Cartlum_Settings::save( $all );
			}
		}
		foreach ( array_slice( (array) ( $res['content'] ?? array() ), 0, 50 ) as $row ) {
			$pid = absint( is_array( $row ) ? ( $row['product_id'] ?? 0 ) : 0 );
			if ( ! $pid ) {
				continue;
			}
			self::set_content( $pid, $row );
			$done['content'][] = array( 'product_id' => (string) $pid );
		}
		self::$writing = false;
		return $done;
	}

	/**
	 * A product's name, description and photo changed in the cloud (it owns the store): set here. A field the cloud
	 * leaves out stays as the store has it; a photo is fetched only when its address is new.
	 *
	 * @param int   $product_id Product (never a variation).
	 * @param array $row        {name, description?, image?, video?, preorder?}.
	 */
	public static function set_content( $product_id, array $row ) {
		$product = wc_get_product( $product_id );
		if ( ! $product || $product->is_type( 'variation' ) ) {
			return;
		}
		$changed = false;
		$name    = sanitize_text_field( (string) ( $row['name'] ?? '' ) );
		if ( '' !== $name && $name !== $product->get_name() ) {
			$product->set_name( $name );
			$changed = true;
		}
		$text = trim( (string) ( $row['description'] ?? '' ) );
		if ( '' !== $text ) {
			$html = self::description_html( $text );
			if ( $html !== $product->get_description() ) {
				$product->set_description( $html );
				$changed = true;
			}
		}
		$url = (string) ( $row['image'] ?? '' );
		if ( '' !== $url && $url !== (string) $product->get_meta( '_cartlum_cloud_img' ) ) {
			$seen  = array();
			$image = self::sideload( $url, $product_id, $seen );
			if ( $image ) {
				$product->set_image_id( $image );
				$product->update_meta_data( '_cartlum_cloud_img', $url );
				$changed = true;
			}
		}
		// The video ('' takes it off) and the pre-order ({} = none), when the cloud sends them.
		$video    = array_key_exists( 'video', $row ) ? (string) $row['video'] : null;
		$preorder = isset( $row['preorder'] ) && is_array( $row['preorder'] ) ? $row['preorder'] : null;
		if ( Cartlum_Product_Media::set( $product, $video, $preorder ) ) {
			$changed = true;
		}
		if ( $changed ) {
			$product->save();
			self::$written[ $product->get_id() ] = true;
		}
	}

	/**
	 * The cloud's plain-text description as the product's: paragraphs and line breaks kept, anything like a tag shown as text.
	 *
	 * @param string $text Plain text.
	 * @return string
	 */
	private static function description_html( $text ) {
		return trim( wpautop( esc_html( wp_check_invalid_utf8( str_replace( "\r", '', $text ) ) ) ) );
	}

	/**
	 * A product made in the cloud, created here: published, with its price, stock and photo. One the
	 * store already made from the same cloud product (an answer that never reached the cloud) is used again.
	 *
	 * @param array $row {ref, name, description, image, attributes: [{name, values}], variants: [{ref, sku, price_minor, qty, image, options}]}.
	 * @return array {ref, product_id, variants: [{ref, variation_id, qty}]}.
	 * @throws Exception When WooCommerce refuses it.
	 */
	public static function create_product( array $row ) {
		$ref      = (string) $row['ref'];
		$variants = array_values( array_filter( (array) ( $row['variants'] ?? array() ), 'is_array' ) );
		$attrs    = array_values( array_filter( (array) ( $row['attributes'] ?? array() ), 'is_array' ) );
		$name     = sanitize_text_field( (string) ( $row['name'] ?? '' ) );
		if ( '' === $name || ! $variants ) {
			throw new Exception( esc_html__( 'No name or no variants.', 'cartlum' ) );
		}
		$made = self::made_from( $ref );
		if ( $made ) {
			return $made;
		}
		foreach ( $variants as $v ) {
			$sku = sanitize_text_field( (string) ( $v['sku'] ?? '' ) );
			if ( '' !== $sku && wc_get_product_id_by_sku( $sku ) ) {
				/* translators: %s: a product code (SKU) */
				throw new Exception( esc_html( sprintf( __( 'The SKU %s is already used by another product in the store.', 'cartlum' ), $sku ) ) );
			}
		}
		$product = $attrs ? new WC_Product_Variable() : new WC_Product_Simple();
		$product->set_name( $name );
		$product->set_status( 'publish' );
		$text = trim( (string) ( $row['description'] ?? '' ) );
		if ( '' !== $text ) {
			$product->set_description( self::description_html( $text ) );
		}
		$product->update_meta_data( '_cartlum_cloud_ref', $ref );
		Cartlum_Product_Media::set( $product, isset( $row['video'] ) ? (string) $row['video'] : null, isset( $row['preorder'] ) && is_array( $row['preorder'] ) ? $row['preorder'] : null );
		if ( $attrs ) {
			$list = array();
			foreach ( $attrs as $i => $a ) {
				$att = new WC_Product_Attribute();
				$att->set_name( sanitize_text_field( (string) ( $a['name'] ?? '' ) ) );
				$att->set_options( array_map( 'sanitize_text_field', array_map( 'strval', (array) ( $a['values'] ?? array() ) ) ) );
				$att->set_position( $i );
				$att->set_visible( true );
				$att->set_variation( true );
				$list[] = $att;
			}
			$product->set_attributes( $list );
		} else {
			self::fill_variant( $product, $variants[0] );
		}
		$id     = $product->save();
		$images = array();
		self::$written[ $id ] = true;
		$image  = self::sideload( (string) ( $row['image'] ?? '' ), $id, $images );
		if ( $image ) {
			$product->set_image_id( $image );
			$product->update_meta_data( '_cartlum_cloud_img', (string) $row['image'] );
			$product->save();
		}
		$out = array();
		if ( ! $attrs ) {
			$out[] = array(
				'ref'          => (string) ( $variants[0]['ref'] ?? '' ),
				'variation_id' => '0',
				'qty'          => (string) (int) $product->get_stock_quantity(),
			);
		} else {
			foreach ( $variants as $v ) {
				$var  = new WC_Product_Variation();
				$var->set_parent_id( $id );
				$opts = array();
				foreach ( (array) ( $v['options'] ?? array() ) as $key => $value ) {
					$opts[ sanitize_title( (string) $key ) ] = sanitize_text_field( (string) $value );
				}
				$var->set_attributes( $opts );
				$var->update_meta_data( '_cartlum_cloud_ref', (string) ( $v['ref'] ?? '' ) );
				self::fill_variant( $var, $v );
				$pic = (string) ( $v['image'] ?? '' );
				if ( $pic && $pic !== (string) ( $row['image'] ?? '' ) ) {
					$var->set_image_id( self::sideload( $pic, $id, $images ) );
				}
				$out[] = array(
					'ref'          => (string) ( $v['ref'] ?? '' ),
					'variation_id' => (string) $var->save(),
					'qty'          => (string) (int) $var->get_stock_quantity(),
				);
			}
			WC_Product_Variable::sync( $id );
			wc_delete_product_transients( $id );
		}
		return array(
			'ref'        => $ref,
			'product_id' => (string) $id,
			'variants'   => $out,
		);
	}

	/**
	 * Price, SKU and stock from one of the cloud's variants.
	 *
	 * @param WC_Product $product Product or variation.
	 * @param array      $v       {sku, price_minor, qty}.
	 */
	private static function fill_variant( $product, array $v ) {
		$price = (string) ( $v['price_minor'] ?? '' );
		if ( preg_match( '/^[0-9]{1,12}$/', $price ) ) {
			$product->set_regular_price( wc_format_decimal( (int) $price / 100 ) );
		}
		$sku = sanitize_text_field( (string) ( $v['sku'] ?? '' ) );
		if ( '' !== $sku ) {
			$product->set_sku( $sku );
		}
		$product->set_manage_stock( true );
		$product->set_stock_quantity( max( 0, (int) ( $v['qty'] ?? 0 ) ) );
	}

	/**
	 * The product already made here from a cloud product, as the answer the cloud waits for.
	 *
	 * @param string $ref The cloud product.
	 * @return array|null
	 */
	private static function made_from( $ref ) {
		$ids = wc_get_products(
			array(
				'limit'      => 1,
				'return'     => 'ids',
				'status'     => array( 'publish', 'draft', 'pending', 'private' ),
				'meta_key'   => '_cartlum_cloud_ref', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $ref, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		$product = $ids ? wc_get_product( $ids[0] ) : null;
		if ( ! $product ) {
			return null;
		}
		$out = array();
		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $child_id ) {
				$child = wc_get_product( $child_id );
				if ( $child && $child->get_meta( '_cartlum_cloud_ref' ) ) {
					$out[] = array(
						'ref'          => (string) $child->get_meta( '_cartlum_cloud_ref' ),
						'variation_id' => (string) $child_id,
						'qty'          => (string) (int) $child->get_stock_quantity(),
					);
				}
			}
		} else {
			$out[] = array(
				'ref'          => $ref,
				'variation_id' => '0',
				'qty'          => (string) (int) $product->get_stock_quantity(),
			);
		}
		return array(
			'ref'        => $ref,
			'product_id' => (string) $product->get_id(),
			'variants'   => $out,
		);
	}

	/**
	 * A photo from the cloud added to the media library (once per address in one product); 0 when it cannot be fetched.
	 *
	 * @param string $url     Address.
	 * @param int    $post_id Product it belongs to.
	 * @param array  $seen    Photos already added, by address.
	 * @return int
	 */
	private static function sideload( $url, $post_id, array &$seen ) {
		if ( ! preg_match( '#^https?://#i', $url ) ) {
			return 0;
		}
		if ( isset( $seen[ $url ] ) ) {
			return $seen[ $url ];
		}
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$id           = media_sideload_image( esc_url_raw( $url ), $post_id, null, 'id' );
		$seen[ $url ] = is_wp_error( $id ) ? 0 : (int) $id;
		return $seen[ $url ];
	}

	/**
	 * The job, every 5 minutes: asks the cloud what changed, writes it, and tells the cloud what was
	 * written (in the same run, or the next one when the cloud cannot be reached).
	 */
	public static function sync() {
		if ( ! self::connected() ) {
			return;
		}
		$state = self::state();
		$done  = isset( $state['sync_done'] ) && is_array( $state['sync_done'] ) ? $state['sync_done'] : array();
		$args  = array(
			'block_v' => self::block_v(),
			'recent'  => self::recent(),
			'carts'   => self::recent_carts(),
			'stats'   => Cartlum_Analytics::rows( 2 ),
			'done'   => array(
				'orders'        => array_values( (array) ( $done['orders'] ?? array() ) ),
				'stock'         => array_values( (array) ( $done['stock'] ?? array() ) ),
				'prices'        => array_values( (array) ( $done['prices'] ?? array() ) ),
				'created'       => array_values( (array) ( $done['created'] ?? array() ) ),
				'create_failed' => array_values( (array) ( $done['create_failed'] ?? array() ) ),
				'content'       => array_values( (array) ( $done['content'] ?? array() ) ),
			),
		);
		$marketing = self::marketing( $state );
		if ( $marketing ) {
			$args['marketing'] = $marketing;
		}
		for ( $round = 0; $round < 5; $round++ ) {
			$res = self::call( 'shop_woo_sync', $args );
			if ( is_wp_error( $res ) ) {
				self::save_state(
					array(
						'sync_done'  => $args['done'],
						'sync_error' => self::error_text( $res->get_error_code() ) . ( 'http_failed' === $res->get_error_code() ? ' ' . $res->get_error_message() : '' ),
					)
				);
				return;
			}
			if ( 0 === $round ) {
				foreach ( (array) ( $res['missing'] ?? array() ) as $id ) {
					self::mark( absint( $id ) );
				}
				foreach ( (array) ( $res['missing_carts'] ?? array() ) as $id ) {
					self::mark_cart( absint( $id ) );
				}
				self::save_state( array( 'store_status' => sanitize_key( (string) ( $res['status'] ?? '' ) ) ) );
			}
			self::apply_calls( (array) ( $res['cart_calls'] ?? array() ) );
			if ( isset( $res['blocklist'] ) && is_array( $res['blocklist'] ) ) {
				self::take_blocklist( $res['blocklist'] );
			}
			$args = array(
				'done'    => self::apply( $res ),
				'block_v' => self::block_v(),
			);
			if ( ! array_filter( $args['done'] ) ) {
				break;
			}
		}
		self::save_state(
			array(
				'sync_done'    => $args['done'],
				'synced_at'    => time(),
				'sync_error'   => '',
				'marketing_at' => $marketing ? time() : (int) ( $state['marketing_at'] ?? 0 ),
			)
		);
	}

	/**
	 * What the store's marketing did so far, for the Cloud's Store funnel page: sent with the sync once an hour.
	 * Counts are totals since the store started counting; the Cloud keeps one a day and works out a period from them.
	 * Pro adds its own through the cartlum_cloud_marketing filter.
	 *
	 * @param array $state Connection state.
	 * @return array Feature => numbers; empty when it is not time yet.
	 */
	private static function marketing( array $state ) {
		if ( time() - (int) ( $state['marketing_at'] ?? 0 ) < HOUR_IN_SECONDS ) {
			return array();
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- once an hour.
		$popup = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, COALESCE(SUM(status IN ('recovered','converted')), 0) AS ordered FROM %i WHERE source = 'popup'", Cartlum_Install::table( 'carts' ) ) );
		$gift  = Cartlum_Gift_Ask::stats();
		$rows  = array(
			'popup' => array(
				'on'      => 'yes' === Cartlum_Settings::get( 'popup_enabled' ),
				'numbers' => $popup ? (int) $popup->n : 0,
				'ordered' => $popup ? (int) $popup->ordered : 0,
			),
			'gift'  => array(
				'on'         => Cartlum_Gift_Ask::enabled(),
				'opened'     => $gift['opened'],
				'shared'     => $gift['shared'],
				'visits'     => $gift['visits'],
				'orders_30d' => Cartlum_Gift_Ask::enabled() || $gift['visits'] ? Cartlum_Gift_Ask::orders()['count'] : 0,
			),
		);
		/**
		 * Marketing numbers sent to Cartlum Cloud once an hour.
		 *
		 * @param array $rows Feature => { on, counts… }.
		 */
		return (array) apply_filters( 'cartlum_cloud_marketing', $rows );
	}

	/**
	 * The version of the Cloud's blocklist this store has ('' = none yet).
	 *
	 * @return string
	 */
	private static function block_v() {
		$block = get_option( self::BLOCK );
		return is_array( $block ) ? (string) ( $block['v'] ?? '' ) : '';
	}

	/**
	 * The Cloud's blocklist (fake-order protection): numbers the checkout refuses, and what it says then. Sent by the
	 * 5-minute check only when it changed; kept here, so the checkout never asks the Cloud.
	 *
	 * @param array $list {v, numbers, message}.
	 */
	public static function take_blocklist( array $list ) {
		$numbers = array();
		foreach ( array_slice( (array) ( $list['numbers'] ?? array() ), 0, 2000 ) as $raw ) {
			$phone = Cartlum_Phone::normalize( is_scalar( $raw ) ? (string) $raw : '' );
			if ( '' !== $phone ) {
				$numbers[ $phone ] = true;
			}
		}
		update_option(
			self::BLOCK,
			array(
				'v'       => substr( sanitize_key( (string) ( $list['v'] ?? '' ) ), 0, 40 ),
				'numbers' => array_map( 'strval', array_keys( $numbers ) ), // Numeric keys come back as integers.
				'message' => substr( sanitize_text_field( (string) ( $list['message'] ?? '' ) ), 0, 200 ),
			),
			false
		);
	}

	/**
	 * The Cloud's blocklist as the checkout reads it.
	 *
	 * @return array { numbers: string[] normalized, message: string }
	 */
	public static function blocklist() {
		$block = get_option( self::BLOCK );
		return array(
			'numbers' => is_array( $block ) ? array_values( (array) ( $block['numbers'] ?? array() ) ) : array(),
			'message' => is_array( $block ) ? (string) ( $block['message'] ?? '' ) : '',
		);
	}

	/**
	 * Back to the Cartlum Cloud tab with a notice.
	 *
	 * @param string $message Text.
	 * @param string $type    success|error.
	 */
	private static function back( $message, $type = 'success' ) {
		wp_safe_redirect( Cartlum_Admin::url( 'cartlum-cloud', array_merge( array( 'tab' => 'cloud' ), Cartlum_Admin::notice_args( $message, $type ) ) ) );
		exit;
	}

	/**
	 * Checks the request: the right person and the form's nonce.
	 *
	 * @param string $action Nonce action.
	 */
	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cartlum' ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Connect: the code is checked with the cloud before it is kept.
	 */
	public static function handle_connect() {
		self::guard( 'cartlum_cloud_connect' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by guard() just above.
		$conn = self::parse_code( isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '' );
		if ( is_wp_error( $conn ) ) {
			self::back( $conn->get_error_message(), 'error' );
		}
		$res = self::hello( $conn );
		if ( is_wp_error( $res ) ) {
			/* translators: %s: reason */
			self::back( sprintf( __( 'Could not connect: %s', 'cartlum' ), self::error_text( $res->get_error_code() ) . ( 'http_failed' === $res->get_error_code() ? ' ' . $res->get_error_message() : '' ) ), 'error' );
		}
		update_option( self::OPTION, array_merge( $conn, self::store_info( $res ), array( 'connected_at' => time() ) ), false );
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'cartlum_cloud_products', array( 1 ), self::GROUP );
		}
		self::schedule();
		self::back( __( 'Connected to Cartlum Cloud. New orders will appear there within seconds; your products are being sent now.', 'cartlum' ) );
	}

	/**
	 * What the cloud's hello says, to keep.
	 *
	 * @param array $res Answer.
	 * @return array
	 */
	private static function store_info( array $res ) {
		return array(
			'store_status' => sanitize_key( $res['status'] ?? '' ),
			'branch'       => sanitize_text_field( (string) ( $res['branch'] ?? '' ) ),
			'checked_at'   => time(),
			'last_error'   => '',
		);
	}

	/**
	 * Test the connection.
	 */
	public static function handle_test() {
		self::guard( 'cartlum_cloud_test' );
		$res = self::hello();
		if ( is_wp_error( $res ) ) {
			$text = self::error_text( $res->get_error_code() ) . ( 'http_failed' === $res->get_error_code() ? ' ' . $res->get_error_message() : '' );
			self::save_state( array( 'last_error' => $text ) );
			self::back( $text, 'error' );
		}
		self::save_state( self::store_info( $res ) );
		self::back( __( 'Cartlum Cloud answered. The connection works.', 'cartlum' ) );
	}

	/**
	 * Send all products again.
	 */
	public static function handle_products() {
		self::guard( 'cartlum_cloud_products' );
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'cartlum_cloud_products', array( 1 ), self::GROUP );
		}
		self::back( __( 'Your products are being sent to Cartlum Cloud.', 'cartlum' ) );
	}

	/**
	 * Disconnect: the code is forgotten and nothing more is sent.
	 */
	public static function handle_disconnect() {
		self::guard( 'cartlum_cloud_disconnect' );
		delete_option( self::OPTION );
		delete_option( self::BLOCK );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			foreach ( array( 'cartlum_cloud_send', 'cartlum_cloud_sweep', 'cartlum_cloud_products', 'cartlum_cloud_product', 'cartlum_cloud_sync' ) as $hook ) {
				as_unschedule_all_actions( $hook, null, self::GROUP );
			}
		}
		self::back( __( 'Disconnected. Nothing more is sent to Cartlum Cloud.', 'cartlum' ) );
	}

	/**
	 * A time as "5 minutes ago".
	 *
	 * @param int $time Timestamp.
	 * @return string
	 */
	private static function ago( $time ) {
		/* translators: %s: time, e.g. "5 mins" */
		return $time ? sprintf( __( '%s ago', 'cartlum' ), human_time_diff( (int) $time ) ) : __( 'not yet', 'cartlum' );
	}

	/**
	 * The Cartlum Cloud tab.
	 *
	 * @param string $tab Tab.
	 */
	public static function screen( $tab ) {
		if ( 'cloud' !== $tab ) {
			return;
		}
		$state = self::state();
		$form  = function ( $action, $label, $class = 'button' ) {
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin:0 6px 6px 0">
				<?php wp_nonce_field( $action ); ?>
				<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
				<button type="submit" class="<?php echo esc_attr( $class ); ?>"><?php echo esc_html( $label ); ?></button>
			</form>
			<?php
		};
		if ( ! self::connected() ) {
			?>
			<div class="cl-card" data-cartlum-cloud="off">
				<h2><?php esc_html_e( 'Connect to Cartlum Cloud', 'cartlum' ); ?></h2>
				<ol>
					<li><?php esc_html_e( 'In your Cartlum Cloud panel, open Online orders → WooCommerce and press “Make a connection code”.', 'cartlum' ); ?></li>
					<li><?php esc_html_e( 'Paste the code here and press Connect.', 'cartlum' ); ?></li>
				</ol>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'cartlum_cloud_connect' ); ?>
					<input type="hidden" name="action" value="cartlum_cloud_connect">
					<p><textarea name="code" rows="3" class="large-text code" required placeholder="cl1.…" autocomplete="off"></textarea></p>
					<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Connect', 'cartlum' ); ?></button></p>
				</form>
				<p class="description"><?php esc_html_e( 'After you connect, this store sends its orders (customer name, phone, address and products) and its product list to your Cartlum Cloud business. Nothing is sent before.', 'cartlum' ); ?></p>
			</div>
			<?php
			return;
		}
		$waiting = self::waiting();
		?>
		<div class="cl-card" data-cartlum-cloud="on">
			<h2><?php esc_html_e( 'Connected to Cartlum Cloud', 'cartlum' ); ?></h2>
			<p>
				<?php
				/* translators: %s: Cartlum Cloud address */
				echo esc_html( sprintf( __( 'Orders go to %s.', 'cartlum' ), (string) wp_parse_url( $state['url'], PHP_URL_HOST ) ) );
				if ( ! empty( $state['branch'] ) ) {
					echo ' ';
					/* translators: %s: location name */
					echo esc_html( sprintf( __( 'Stock is taken from: %s.', 'cartlum' ), $state['branch'] ) );
				}
				?>
			</p>
			<?php if ( 'off' === ( $state['store_status'] ?? '' ) ) : ?>
				<p class="cl-warn"><?php esc_html_e( 'Taking orders is switched off in Cartlum Cloud: orders are not added there until it is switched on again.', 'cartlum' ); ?></p>
			<?php endif; ?>
			<ul>
				<li data-cartlum-cloud-last>
					<?php
					/* translators: 1: order number, 2: time ago */
					echo esc_html( ! empty( $state['last_sent'] ) ? sprintf( __( 'Last order sent: #%1$s, %2$s.', 'cartlum' ), $state['last_number'] ?? '', self::ago( $state['last_sent'] ) ) : __( 'No order sent yet.', 'cartlum' ) );
					?>
				</li>
				<li data-cartlum-cloud-waiting>
					<?php
					/* translators: %d: number of orders */
					echo esc_html( sprintf( _n( '%d order waiting to be sent.', '%d orders waiting to be sent.', $waiting, 'cartlum' ), $waiting ) );
					?>
				</li>
				<li>
					<?php
					/* translators: %s: time ago */
					echo esc_html( sprintf( __( 'Products last sent: %s.', 'cartlum' ), self::ago( $state['products_at'] ?? 0 ) ) );
					?>
				</li>
				<li data-cartlum-cloud-sync>
					<?php
					/* translators: %s: time ago */
					echo esc_html( sprintf( __( 'Last check with Cartlum Cloud (every 5 minutes: missed orders, statuses set there, stock): %s.', 'cartlum' ), self::ago( $state['synced_at'] ?? 0 ) ) );
					?>
				</li>
			</ul>
			<?php if ( ! empty( $state['sync_error'] ) ) : ?>
				<p class="cl-warn" data-cartlum-cloud-sync-error>
					<?php
					/* translators: %s: problem */
					echo esc_html( sprintf( __( 'The last check failed: %s', 'cartlum' ), $state['sync_error'] ) );
					?>
				</p>
			<?php endif; ?>
			<?php if ( ! empty( $state['last_error'] ) ) : ?>
				<p class="cl-warn" data-cartlum-cloud-error>
					<?php
					/* translators: %s: problem */
					echo esc_html( sprintf( __( 'Last problem: %s', 'cartlum' ), $state['last_error'] ) );
					?>
				</p>
			<?php endif; ?>
			<p>
				<?php
				$form( 'cartlum_cloud_test', __( 'Test connection', 'cartlum' ), 'button button-primary' );
				$form( 'cartlum_cloud_products', __( 'Send products again', 'cartlum' ) );
				$form( 'cartlum_cloud_disconnect', __( 'Disconnect', 'cartlum' ), 'button-link button-link-delete' );
				?>
			</p>
		</div>
		<?php
	}
}
