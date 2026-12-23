<?php
/**
 * Order tracking in My Account: a progress bar (placed, processing, with the courier, delivered)
 * and the courier's consignment and status on each order's page, with the parcel's steps when the
 * courier details include them; My Account → Track order shows the recent orders' trackers together.
 *
 * Steadfast is read out of the box; other couriers can supply their details through the
 * cartlum_order_courier filter.
 *
 * @package Cartlum
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cartlum_Order_Tracking.
 */
class Cartlum_Order_Tracking {

	/**
	 * Hooks.
	 */
	public static function init() {
		if ( 'yes' !== Cartlum_Settings::get( 'order_tracking' ) ) {
			// Switched on again later, the Track order address needs its rewrite rule again.
			if ( get_option( 'cartlum_track_rules' ) ) {
				delete_option( 'cartlum_track_rules' );
			}
			return;
		}
		add_action( 'woocommerce_view_order', array( __CLASS__, 'output' ), 5 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		// My Account → Track order: every recent order's tracker on one page.
		add_filter( 'woocommerce_get_query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'init', array( __CLASS__, 'flush_once' ), 99 );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'menu' ) );
		add_filter( 'woocommerce_endpoint_track-order_title', array( __CLASS__, 'title' ) );
		add_action( 'woocommerce_account_track-order_endpoint', array( __CLASS__, 'page' ) );
	}

	/**
	 * The Track order address in My Account.
	 *
	 * @param array $vars WooCommerce's account query vars.
	 * @return array
	 */
	public static function query_vars( $vars ) {
		$vars['track-order'] = 'track-order';
		return $vars;
	}

	/**
	 * New endpoints need the rewrite rules rebuilt once, after WooCommerce added them.
	 */
	public static function flush_once() {
		if ( ! get_option( 'cartlum_track_rules' ) ) {
			flush_rewrite_rules( false );
			update_option( 'cartlum_track_rules', 1 );
		}
	}

	/**
	 * Track order in the My Account menu, after Orders.
	 *
	 * @param array $items Menu items.
	 * @return array
	 */
	public static function menu( $items ) {
		$out = array();
		foreach ( $items as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'orders' === $key ) {
				$out['track-order'] = __( 'Track order', 'cartlum' );
			}
		}
		if ( ! isset( $out['track-order'] ) ) {
			$out = array_slice( $out, 0, 1, true ) + array( 'track-order' => __( 'Track order', 'cartlum' ) ) + array_slice( $out, 1, null, true );
		}
		return $out;
	}

	/**
	 * The Track order page's title.
	 *
	 * @return string
	 */
	public static function title() {
		return __( 'Track order', 'cartlum' );
	}

	/**
	 * My Account → Track order: the customer's orders of the last 30 days, the ones still on their
	 * way first, each with its tracker.
	 */
	public static function page() {
		$orders = wc_get_orders(
			array(
				'customer_id'  => get_current_user_id(),
				'limit'        => 10,
				'status'       => array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) ),
				'date_created' => '>' . ( time() - 30 * DAY_IN_SECONDS ),
				'orderby'      => 'date',
				'order'        => 'DESC',
			)
		);
		$open = array();
		$done = array();
		foreach ( $orders as $order ) {
			$progress = self::progress( $order );
			if ( $progress['stopped'] || end( $progress['steps'] )[1] ) {
				$done[] = $order;
			} else {
				$open[] = $order;
			}
		}
		$orders = array_merge( $open, $done );
		if ( ! $orders ) {
			echo '<p class="clx-trackpage__empty">' . esc_html__( 'No orders in the last 30 days.', 'cartlum' ) . ' <a href="' . esc_url( wc_get_account_endpoint_url( 'orders' ) ) . '">' . esc_html__( 'See all your orders', 'cartlum' ) . '</a></p>';
			return;
		}
		foreach ( $orders as $order ) {
			?>
			<div class="clx-trackpage__order">
				<p class="clx-trackpage__head">
					<a href="<?php echo esc_url( $order->get_view_order_url() ); ?>"><?php /* translators: %s: order number */ echo esc_html( sprintf( __( 'Order #%s', 'cartlum' ), $order->get_order_number() ) ); ?></a>
					<span><?php echo esc_html( wc_format_datetime( $order->get_date_created() ) ); ?> · <?php echo wp_kses_post( $order->get_formatted_order_total() ); ?></span>
				</p>
				<?php self::output( $order->get_id() ); ?>
			</div>
			<?php
		}
	}

	/**
	 * The courier's details for an order, or null.
	 *
	 * @param WC_Order $order Order.
	 * @return array|null { name, id, status, status_label, url, steps }
	 */
	public static function courier( $order ) {
		$courier = null;
		// Steadfast keeps its data as post meta on the order id, with or without HPOS.
		$id = (string) get_post_meta( $order->get_id(), 'steadfast_consignment_id', true );
		if ( '' !== $id ) {
			$status  = (string) get_post_meta( $order->get_id(), 'stdf_delivery_status', true );
			$courier = array(
				'name'   => 'Steadfast',
				'id'     => $id,
				'status' => $status,
			);
		}

		/**
		 * Courier details for an order: { name, id, status } or null, optionally with url and
		 * steps: [ { time: timestamp, text } ] oldest first ("Reached Mirpur hub"). Status words
		 * such as "delivered", "cancelled", "hold" and "in_review" get friendly labels.
		 *
		 * @param array|null $courier Details.
		 * @param WC_Order   $order   Order.
		 */
		$courier = apply_filters( 'cartlum_order_courier', $courier, $order );
		if ( ! is_array( $courier ) || empty( $courier['id'] ) ) {
			return null;
		}
		$courier['status']       = isset( $courier['status'] ) ? (string) $courier['status'] : '';
		$courier['status_label'] = self::courier_status_label( $courier['status'] );
		$pattern                 = trim( (string) Cartlum_Settings::get( 'courier_tracking_url' ) );
		$courier['url']          = '' !== $pattern ? str_replace( '{consignment}', rawurlencode( $courier['id'] ), $pattern ) : (string) ( $courier['url'] ?? '' );
		$given                   = (array) ( $courier['steps'] ?? array() );
		$courier['steps']        = array();
		foreach ( $given as $step ) {
			if ( is_array( $step ) && '' !== trim( (string) ( $step['text'] ?? '' ) ) ) {
				$courier['steps'][] = array(
					'time' => (int) ( $step['time'] ?? 0 ),
					'text' => (string) $step['text'],
				);
			}
		}
		return $courier;
	}

	/**
	 * A courier status in words.
	 *
	 * @param string $status Status word.
	 * @return string
	 */
	private static function courier_status_label( $status ) {
		$labels = array(
			'in_review'                         => __( 'Being checked by the courier', 'cartlum' ),
			'pending'                           => __( 'On the way', 'cartlum' ),
			'hold'                              => __( 'On hold at the courier', 'cartlum' ),
			'delivered_approval_pending'        => __( 'Delivered', 'cartlum' ),
			'delivered'                         => __( 'Delivered', 'cartlum' ),
			'partial_delivered_approval_pending' => __( 'Partly delivered', 'cartlum' ),
			'partial_delivered'                 => __( 'Partly delivered', 'cartlum' ),
			'cancelled_approval_pending'        => __( 'Cancelled', 'cartlum' ),
			'cancelled'                         => __( 'Cancelled', 'cartlum' ),
			// Shared words for every courier (Cartlum Pro 0.12+).
			'created'                           => __( 'Handed to the courier', 'cartlum' ),
			'picked'                            => __( 'Picked up by the courier', 'cartlum' ),
			'in_transit'                        => __( 'On the way', 'cartlum' ),
			'out_for_delivery'                  => __( 'Out for delivery', 'cartlum' ),
			'returning'                         => __( 'Being returned', 'cartlum' ),
			'returned'                          => __( 'Returned', 'cartlum' ),
		);
		if ( isset( $labels[ $status ] ) ) {
			return $labels[ $status ];
		}
		return '' === $status ? __( 'Handed to the courier', 'cartlum' ) : ucfirst( str_replace( '_', ' ', $status ) );
	}

	/**
	 * Where an order is: steps done, and whether it stopped.
	 *
	 * @param WC_Order $order Order.
	 * @return array { steps: [ [label, done] ], stopped: string }
	 */
	public static function progress( $order ) {
		$courier   = self::courier( $order );
		$status    = $order->get_status();
		$delivered = 'completed' === $status || ( $courier && 0 === strpos( $courier['status'], 'delivered' ) );
		$shipped   = $delivered || (bool) $courier;
		$working   = $shipped || ! in_array( $status, array( 'pending', 'on-hold', 'failed', 'cancelled', 'refunded', 'checkout-draft' ), true );

		$stopped = '';
		if ( in_array( $status, array( 'cancelled', 'refunded', 'failed' ), true ) ) {
			$stopped = wc_get_order_status_name( $status );
		} elseif ( $courier && 0 === strpos( $courier['status'], 'cancelled' ) ) {
			$stopped = __( 'Cancelled by the courier', 'cartlum' );
		} elseif ( $courier && in_array( $courier['status'], array( 'returning', 'returned' ), true ) ) {
			$stopped = __( 'Returned by the courier', 'cartlum' );
		}

		return array(
			'steps'   => array(
				array( __( 'Order placed', 'cartlum' ), true ),
				array( __( 'Processing', 'cartlum' ), $working ),
				array( __( 'With the courier', 'cartlum' ), $shipped ),
				array( __( 'Delivered', 'cartlum' ), $delivered ),
			),
			'stopped' => $stopped,
		);
	}

	/**
	 * The tracker, above the order details on My Account → Orders → View.
	 *
	 * @param int $order_id Order.
	 */
	public static function output( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$progress = self::progress( $order );
		$courier  = self::courier( $order );
		// The store marked it delivered; an older courier update must not say otherwise.
		if ( $courier && end( $progress['steps'] )[1] ) {
			$courier['status_label'] = __( 'Delivered', 'cartlum' );
		}
		$current  = 0;
		foreach ( $progress['steps'] as $i => $step ) {
			if ( $step[1] ) {
				$current = $i;
			}
		}
		?>
		<section class="clx-track" aria-label="<?php esc_attr_e( 'Order tracking', 'cartlum' ); ?>">
			<?php if ( $progress['stopped'] ) : ?>
				<p class="clx-track__stopped"><?php echo esc_html( $progress['stopped'] ); ?></p>
			<?php else : ?>
				<ol class="clx-track__steps">
					<?php foreach ( $progress['steps'] as $i => $step ) : ?>
						<li class="clx-track__step<?php echo $step[1] ? ' is-done' : ''; ?><?php echo $i === $current ? ' is-current' : ''; ?>"<?php echo $i === $current ? ' aria-current="step"' : ''; ?>>
							<span class="clx-track__dot" aria-hidden="true"></span>
							<span class="clx-track__label"><?php echo esc_html( $step[0] ); ?></span>
						</li>
					<?php endforeach; ?>
				</ol>
			<?php endif; ?>

			<?php if ( $courier ) : ?>
				<div class="clx-track__courier">
					<div>
						<p class="clx-track__courier-name"><?php echo esc_html( $courier['name'] ); ?></p>
						<p class="clx-track__courier-meta">
							<?php /* translators: %s: consignment number */ echo esc_html( sprintf( __( 'Consignment %s', 'cartlum' ), $courier['id'] ) ); ?>
							· <?php echo esc_html( $courier['status_label'] ); ?>
						</p>
					</div>
					<?php if ( $courier['url'] ) : ?>
						<a class="clx-track__link" href="<?php echo esc_url( $courier['url'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Track parcel', 'cartlum' ); ?></a>
					<?php endif; ?>
				</div>
				<?php if ( $courier['steps'] ) : ?>
					<ol class="clx-track__journey" aria-label="<?php esc_attr_e( 'Parcel steps', 'cartlum' ); ?>">
						<?php foreach ( array_reverse( $courier['steps'] ) as $i => $step ) : ?>
							<li class="clx-track__event<?php echo 0 === $i ? ' is-latest' : ''; ?>">
								<span class="clx-track__event-text"><?php echo esc_html( $step['text'] ); ?></span>
								<?php if ( $step['time'] ) : ?>
									<time class="clx-track__event-time" datetime="<?php echo esc_attr( wp_date( 'c', $step['time'] ) ); ?>"><?php echo esc_html( wp_date( 'j M, g:i a', $step['time'] ) ); ?></time>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ol>
				<?php endif; ?>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Styles, on the order page and Track order only.
	 */
	public static function assets() {
		if ( ! function_exists( 'is_wc_endpoint_url' ) || ! ( is_wc_endpoint_url( 'view-order' ) || is_wc_endpoint_url( 'track-order' ) ) ) {
			return;
		}
		wp_enqueue_style( 'cartlum-tracking', CARTLUM_URL . 'assets/css/tracking.css', array(), CARTLUM_VERSION );
		wp_add_inline_style( 'cartlum-tracking', Cartlum_Checkout::accent_css( '.clx-track' ) );
	}
}
