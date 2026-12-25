<?php
/**
 * "Ask for it as a gift" on product pages (Offers → Gift wish card): the shopper picks who to ask
 * (husband, boyfriend, dad…) and a line to say, and gets a picture card with the product's photo,
 * price, the words and a QR code to the product. They share the card on Messenger or WhatsApp,
 * or save it; the person who gets it lands on the product page with a note saying someone asked
 * them for it, and orders it cash on delivery.
 *
 * Everything is drawn on the shopper's phone (canvas); nothing is uploaded. The page gets only a
 * small script and styles; the card maker and its QR code library load on the first tap.
 * Counted: cards opened and shared, visits from cards, and orders placed within 7 days of a visit
 * from a card (cookie cartlum_gift, order meta _cartlum_gift_ask = the product's ID).
 *
 * @package Cartlum
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cartlum_Gift_Ask.
 */
class Cartlum_Gift_Ask {

	const STATS  = 'cartlum_gift_ask_stats'; // { opened, shared, visits, methods: { method: n } }.
	const META   = '_cartlum_gift_ask';
	const COOKIE = 'cartlum_gift';
	const SOURCE = 'cartlum_gift'; // utm_source on the card's link.

	/**
	 * Whether the button was already printed on this page.
	 *
	 * @var bool
	 */
	private static $printed = false;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'cartlum_settings_before_fields', array( __CLASS__, 'status_box' ) );
		if ( ! self::enabled() ) {
			return;
		}
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'woocommerce_after_add_to_cart_form', array( __CLASS__, 'button' ) );
		add_shortcode( 'cartlum_gift_ask', array( __CLASS__, 'shortcode' ) );
		add_action( 'wc_ajax_cartlum_gift_ask', array( __CLASS__, 'ajax' ) );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'mark_order' ), 5 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'mark_order' ), 5 );
	}

	/**
	 * Whether the store switched it on.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return 'yes' === Cartlum_Settings::get( 'gift_ask_enabled' );
	}

	/**
	 * A setting's lines, or the default lines when it is empty.
	 *
	 * @param string $key      Setting.
	 * @param array  $defaults Lines.
	 * @param int    $max      Most lines kept.
	 * @param int    $length   Most characters a line.
	 * @return string[]
	 */
	private static function lines( $key, array $defaults, $max, $length ) {
		$lines = array_values( array_filter( array_map( 'trim', explode( "\n", (string) Cartlum_Settings::get( $key ) ) ), 'strlen' ) );
		$lines = $lines ? $lines : $defaults;
		return array_map(
			function ( $line ) use ( $length ) {
				return mb_substr( $line, 0, $length );
			},
			array_slice( $lines, 0, $max )
		);
	}

	/**
	 * Who the shopper can ask.
	 *
	 * @return string[]
	 */
	public static function people() {
		return self::lines(
			'gift_ask_people',
			array(
				__( 'Husband', 'cartlum' ),
				__( 'Boyfriend', 'cartlum' ),
				__( 'Dad', 'cartlum' ),
				__( 'Brother', 'cartlum' ),
				__( 'Bestie', 'cartlum' ),
			),
			8,
			20
		);
	}

	/**
	 * The ready lines the shopper can pick.
	 *
	 * @return string[]
	 */
	public static function messages() {
		return self::lines(
			'gift_ask_messages',
			array(
				__( 'I really like this 🥺 Will you buy it for me?', 'cartlum' ),
				__( 'Just look, I’m not saying anything… 👀', 'cartlum' ),
				__( 'This would make a lovely birthday gift 😌', 'cartlum' ),
				__( 'You always ask what I want: this! 💝', 'cartlum' ),
				__( 'Cash on delivery: pay when it arrives 😁', 'cartlum' ),
			),
			8,
			110
		);
	}

	/**
	 * A setting's words, or the default when it is empty.
	 *
	 * @param string $key     Setting.
	 * @param string $default Default.
	 * @return string
	 */
	private static function text( $key, $default ) {
		$value = trim( (string) Cartlum_Settings::get( $key ) );
		return '' !== $value ? $value : $default;
	}

	/**
	 * A price as the shop shows it, as plain text ("৳ 799").
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	private static function money( $amount ) {
		return trim( str_replace( "\xc2\xa0", ' ', html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' ) ) );
	}

	/**
	 * The card's facts about a product, or null when it cannot be ordered.
	 *
	 * @param WC_Product $product Product.
	 * @return array|null
	 */
	public static function product_data( $product ) {
		if ( ! $product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			return null; // Never ask someone to buy what cannot be ordered.
		}
		$price   = (float) wc_get_price_to_display( $product );
		$regular = $product->get_regular_price() ? (float) wc_get_price_to_display( $product, array( 'price' => $product->get_regular_price() ) ) : 0;
		$image   = wp_get_attachment_image_url( $product->get_image_id(), 'large' );
		return array(
			'id'      => (int) $product->get_id(),
			'name'    => wp_strip_all_tags( $product->get_name() ),
			'price'   => self::money( $price ),
			'regular' => $regular > $price ? self::money( $regular ) : '',
			'url'     => add_query_arg(
				array(
					'utm_source' => self::SOURCE,
					'utm_medium' => 'share',
				),
				get_permalink( $product->get_id() )
			),
			'img'     => $image ? $image : '',
		);
	}

	/**
	 * The product on this page, if it can be asked for.
	 *
	 * @return array|null
	 */
	private static function current() {
		$product = is_product() ? wc_get_product( get_queried_object_id() ) : null;
		return $product ? self::product_data( $product ) : null;
	}

	/**
	 * The shop's address without www, for the card ("glowbagh.com").
	 *
	 * @return string
	 */
	private static function site() {
		return preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * Styles and the small script, on product pages. Also called by the button itself: block
	 * themes draw the page before wp_enqueue_scripts runs.
	 *
	 * @return bool Whether this page has a product that can be asked for.
	 */
	public static function assets() {
		if ( wp_script_is( 'cartlum-gift-ask', 'enqueued' ) ) {
			return true;
		}
		$data = self::current();
		if ( ! $data ) {
			return false;
		}
		wp_enqueue_style( 'cartlum-gift-ask', CARTLUM_URL . 'assets/css/gift-ask.css', array(), CARTLUM_VERSION );
		wp_enqueue_script( 'cartlum-gift-ask', CARTLUM_URL . 'assets/js/gift-ask.js', array(), CARTLUM_VERSION, true );
		wp_localize_script( 'cartlum-gift-ask', 'cartlumGiftAsk', self::script_data( $data ) );
		return true;
	}

	/**
	 * What the scripts need: the product, the words and where the card maker is.
	 *
	 * @param array $data Product, from product_data().
	 * @return array
	 */
	private static function script_data( array $data ) {
		return array(
			'product'  => $data,
			'ajax'     => WC_AJAX::get_endpoint( 'cartlum_gift_ask' ),
			'card'     => CARTLUM_URL . 'assets/js/gift-ask-card.js?ver=' . CARTLUM_VERSION,
			'qr'       => CARTLUM_URL . 'assets/js/vendor/qrcode.js?ver=' . CARTLUM_VERSION,
			'source'   => self::SOURCE,
			'photo'    => 'yes' === Cartlum_Settings::get( 'gift_ask_photo' ),
			'site'     => self::site(),
			'people'   => self::people(),
			'messages' => self::messages(),
			'words'    => array(
				'button'   => self::text( 'gift_ask_button', __( 'Ask for it as a gift', 'cartlum' ) ),
				'sub'      => self::text( 'gift_ask_sub', __( 'Ask someone who loves you to buy it', 'cartlum' ) ),
				'pill'     => __( 'Ask as a gift', 'cartlum' ),
				'footer'   => self::text( 'gift_ask_footer', __( 'Cash on delivery • Delivery all over the country', 'cartlum' ) ),
				'banner'   => self::text( 'gift_ask_banner', __( 'Someone has asked you for this as a gift! Cash on delivery: pay when it arrives. At checkout, give the name and address of the person it is for 🎁', 'cartlum' ) ),
				'bannerB'  => __( '💝 You have been asked for a gift!', 'cartlum' ),
				'title'    => __( '💝 Gift wish card', 'cartlum' ),
				'close'    => __( 'Close', 'cartlum' ),
				'preview'  => __( 'Preview of the gift wish card', 'cartlum' ),
				'design'   => __( 'Pick a design', 'cartlum' ),
				'who'      => __( 'Who are you asking?', 'cartlum' ),
				'noName'   => __( 'No name', 'cartlum' ),
				'say'      => __( 'What will you say?', 'cartlum' ),
				'own'      => __( '✍️ I’ll write my own', 'cartlum' ),
				'typeHere' => __( 'Write your message…', 'cartlum' ),
				'ownEmpty' => __( 'I really like this 💝', 'cartlum' ),
				'share'    => __( '📤 Share', 'cartlum' ),
				'msgr'     => __( 'Send on Messenger', 'cartlum' ),
				'wa'       => __( 'Send on WhatsApp', 'cartlum' ),
				'copy'     => __( '🔗 Copy link', 'cartlum' ),
				'save'     => __( '⬇️ Save picture', 'cartlum' ),
				'hint'     => __( 'If the picture does not save, press and hold it to save it', 'cartlum' ),
				'copied'   => __( 'Message and link copied ✅', 'cartlum' ),
				'noMsgr'   => __( 'If Messenger did not open: the message is copied, paste it in Messenger', 'cartlum' ),
				'cardPill' => __( '💌 I want this gift', 'cartlum' ),
				'scan'     => __( 'Scan to see it 💕', 'cartlum' ),
				'cod'      => __( '✅ Cash on delivery', 'cartlum' ),
				'pink'     => __( '💕 Pink', 'cartlum' ),
				'dreamy'   => __( '🦋 Dreamy', 'cartlum' ),
				'royal'    => __( '🌹 Royal', 'cartlum' ),
			),
		);
	}

	/**
	 * The button under Add to cart.
	 */
	public static function button() {
		if ( self::$printed || ! is_product() || ! self::assets() ) {
			return;
		}
		self::$printed = true;
		echo self::button_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in button_html().
	}

	/**
	 * The button's HTML.
	 *
	 * @return string
	 */
	private static function button_html() {
		return sprintf(
			'<div class="cartlum-gift-ask"><button type="button" class="cartlum-gift-ask__button" data-cartlum-gift-ask="button"><span>%1$s%2$s</span><small>%3$s</small></button></div>',
			'<svg class="cartlum-gift-ask__heart" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M12 21s-7.5-4.6-10-9.3C.6 8.9 2.1 5 5.8 4.4c2.1-.3 4 .8 5 2.5h.4c1-1.7 2.9-2.8 5-2.5 3.7.6 5.2 4.5 3.8 7.3C19.5 16.4 12 21 12 21z"/></svg>',
			esc_html( self::text( 'gift_ask_button', __( 'Ask for it as a gift', 'cartlum' ) ) ),
			esc_html( self::text( 'gift_ask_sub', __( 'Ask someone who loves you to buy it', 'cartlum' ) ) )
		);
	}

	/**
	 * [cartlum_gift_ask]: the button anywhere on a product page (page builders' own layouts).
	 *
	 * @return string
	 */
	public static function shortcode() {
		if ( self::$printed || ! is_product() || ! self::assets() ) {
			return '';
		}
		self::$printed = true;
		return self::button_html();
	}

	/**
	 * Counts from the shopper's browser: e = open (the card maker opened), share (m = how),
	 * visit (someone arrived from a card; sets the cookie that credits their order).
	 */
	public static function ajax() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- anonymous counts; nothing is changed but a counter.
		$event  = isset( $_POST['e'] ) ? sanitize_key( wp_unslash( $_POST['e'] ) ) : '';
		$method = isset( $_POST['m'] ) ? sanitize_key( wp_unslash( $_POST['m'] ) ) : '';
		$pid    = isset( $_POST['p'] ) ? absint( $_POST['p'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( ! in_array( $event, array( 'open', 'share', 'visit' ), true ) || ! $pid || 'product' !== get_post_type( $pid ) ) {
			wp_send_json_error( null, 400 );
		}
		if ( 'visit' === $event ) {
			wc_setcookie( self::COOKIE, (string) $pid, time() + 7 * DAY_IN_SECONDS );
		}
		if ( current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_success(); // The shop's own team trying it out is not counted.
		}
		$stats = self::stats();
		$key   = array(
			'open'  => 'opened',
			'share' => 'shared',
			'visit' => 'visits',
		)[ $event ];
		++$stats[ $key ];
		if ( 'share' === $event && in_array( $method, array( 'native', 'messenger', 'whatsapp', 'copy', 'save' ), true ) ) {
			$stats['methods'][ $method ] = (int) ( $stats['methods'][ $method ] ?? 0 ) + 1;
		}
		update_option( self::STATS, $stats, false );
		wp_send_json_success();
	}

	/**
	 * The counts so far.
	 *
	 * @return array { opened, shared, visits, methods }
	 */
	public static function stats() {
		$stats = get_option( self::STATS, array() );
		$stats = is_array( $stats ) ? $stats : array();
		return array(
			'opened'  => (int) ( $stats['opened'] ?? 0 ),
			'shared'  => (int) ( $stats['shared'] ?? 0 ),
			'visits'  => (int) ( $stats['visits'] ?? 0 ),
			'methods' => isset( $stats['methods'] ) && is_array( $stats['methods'] ) ? $stats['methods'] : array(),
		);
	}

	/**
	 * An order from someone who came from a card in the last 7 days: remembered on the order.
	 *
	 * @param int|WC_Order $order Order.
	 */
	public static function mark_order( $order ) {
		$pid = isset( $_COOKIE[ self::COOKIE ] ) ? absint( $_COOKIE[ self::COOKIE ] ) : 0;
		if ( ! $pid ) {
			return;
		}
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order );
		if ( ! $order || '' !== (string) $order->get_meta( self::META ) ) {
			return;
		}
		$order->update_meta_data( self::META, $pid );
		$order->save_meta_data();
		wc_setcookie( self::COOKIE, '', time() - HOUR_IN_SECONDS ); // One order per card visit.
	}

	/**
	 * Orders from cards in the last 30 days.
	 *
	 * @return array { count, total }
	 */
	public static function orders() {
		$ids   = wc_get_orders(
			array(
				'limit'        => 500,
				'return'       => 'ids',
				'status'       => array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-cancelled', 'wc-failed', 'wc-trash' ) ),
				'date_created' => '>' . ( time() - 30 * DAY_IN_SECONDS ),
				'meta_key'     => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- at most 500 orders, on the settings tab only.
				'meta_compare' => 'EXISTS',
			)
		);
		$total = 0.0;
		foreach ( $ids as $id ) {
			$order  = wc_get_order( $id );
			$total += $order ? (float) $order->get_total() : 0;
		}
		return array(
			'count' => count( $ids ),
			'total' => $total,
		);
	}

	/**
	 * Top of Offers → Gift wish card: on or off, and what it has done.
	 *
	 * @param string $tab Tab.
	 */
	public static function status_box( $tab ) {
		if ( 'gift_ask' !== $tab ) {
			return;
		}
		if ( ! self::enabled() ) {
			printf( '<div class="cl-banner cl-banner--info cartlum-gift-ask-status" role="status"><p>%s</p></div>', esc_html__( 'Off. Switch it on below and save: every product page that can be ordered gets the button under Add to cart.', 'cartlum' ) );
			return;
		}
		$stats  = self::stats();
		$orders = self::orders();
		$line   = sprintf(
			/* translators: 1: cards opened, 2: cards shared, 3: visits from cards */
			__( 'On. So far: %1$d cards made, %2$d shared, %3$d visits from shared cards.', 'cartlum' ),
			$stats['opened'],
			$stats['shared'],
			$stats['visits']
		) . ' ' . sprintf(
			/* translators: 1: number of orders, 2: their total */
			_n( 'Last 30 days: %1$d order from a card, %2$s.', 'Last 30 days: %1$d orders from a card, %2$s.', $orders['count'], 'cartlum' ),
			$orders['count'],
			self::money( $orders['total'] )
		);
		printf( '<div class="cl-banner cl-banner--good cartlum-gift-ask-status" role="status"><p>%s</p></div>', esc_html( $line ) );
	}

	/**
	 * Words for the suggested privacy policy, while it is on.
	 *
	 * @return string
	 */
	public static function policy_text() {
		return self::enabled() ? "\n\n" . __( 'When you open a product from a gift wish card someone shared with you, we set a cookie named cartlum_gift for 7 days that holds only the product’s number, so we know an order came from a card. The card itself is made on your own phone and is not sent to us.', 'cartlum' ) : '';
	}
}
