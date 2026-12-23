<?php
/**
 * A product's video in its photo gallery, and a pre-order's "Pre-order · probable delivery 28–30 Dec" under its price.
 *
 * Both are set on the product's edit screen (General tab, under "Cartlum"), or by Cartlum Cloud when it owns the store.
 * The video is a YouTube, Facebook or Vimeo link, or an MP4/WebM file (from the media library or any https address); it is
 * added as the second slide of WooCommerce's gallery. A pre-order has a date it ships from, or ships a number of days after
 * the order; it can be ordered at no stock, and the line's dates are worked out again in the browser, so a cached page
 * still shows today's dates.
 *
 * @package Cartlum
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cartlum_Product_Media.
 */
class Cartlum_Product_Media {

	const VIDEO = '_cartlum_video';
	const FROM  = '_cartlum_preorder_from';
	const DAYS  = '_cartlum_preorder_days';

	/**
	 * Products whose video slide was already added on this page.
	 *
	 * @var array
	 */
	private static $shown = array();

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'fields' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );

		add_filter( 'woocommerce_single_product_image_thumbnail_html', array( __CLASS__, 'gallery' ), 20, 2 );
		add_action( 'woocommerce_single_product_summary', array( __CLASS__, 'print_line' ), 11 );
		add_shortcode( 'cartlum_preorder', array( __CLASS__, 'shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );

		// A pre-order can be ordered when there is no stock.
		add_filter( 'woocommerce_product_get_stock_status', array( __CLASS__, 'stock_status' ), 20, 2 );
		add_filter( 'woocommerce_product_variation_get_stock_status', array( __CLASS__, 'stock_status' ), 20, 2 );
		add_filter( 'woocommerce_product_backorders_allowed', array( __CLASS__, 'backorders' ), 20, 3 );
		add_filter( 'woocommerce_get_availability_text', array( __CLASS__, 'availability' ), 20, 2 );
	}

	// ---- The product's settings -----------------------------------------------------------------------------------------------

	/**
	 * A video address the product page can show: https only, at most 480 characters; '' otherwise.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public static function clean_video( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url || strlen( $url ) > 480 || ! preg_match( '#^https://[^\s"<>]+$#i', $url ) ) {
			return '';
		}
		return esc_url_raw( $url, array( 'https' ) );
	}

	/**
	 * The product (a variation reads its parent) whose settings count.
	 *
	 * @param WC_Product|int $product Product or id.
	 * @return int
	 */
	private static function owner_id( $product ) {
		if ( is_numeric( $product ) ) {
			$product = wc_get_product( (int) $product );
		}
		if ( ! $product ) {
			return 0;
		}
		return $product->is_type( 'variation' ) ? (int) $product->get_parent_id() : (int) $product->get_id();
	}

	/**
	 * Today in the store's time zone.
	 *
	 * @return string Y-m-d.
	 */
	private static function today() {
		return wp_date( 'Y-m-d' );
	}

	/**
	 * The product's pre-order: array( 'from' => 'Y-m-d' ) while that day is still to come, array( 'days' => N ), or null.
	 *
	 * @param WC_Product|int $product Product or id.
	 * @return array|null
	 */
	public static function preorder( $product ) {
		$id = self::owner_id( $product );
		if ( ! $id ) {
			return null;
		}
		$from = (string) get_post_meta( $id, self::FROM, true );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) && $from > self::today() ) {
			return array( 'from' => $from );
		}
		$days = (int) get_post_meta( $id, self::DAYS, true );
		return $days > 0 ? array( 'days' => $days ) : null;
	}

	/**
	 * Sets a product's video and pre-order (from Cartlum Cloud or the edit screen). Null leaves one as it is.
	 *
	 * @param WC_Product  $product  Product (not a variation).
	 * @param string|null $video    Address, '' to take it off.
	 * @param array|null  $preorder {from} | {days} | {} (none).
	 * @return bool Whether anything changed.
	 */
	public static function set( $product, $video = null, $preorder = null ) {
		$changed = false;
		if ( null !== $video ) {
			$video = self::clean_video( $video );
			if ( $video !== (string) $product->get_meta( self::VIDEO ) ) {
				if ( '' === $video ) {
					$product->delete_meta_data( self::VIDEO );
				} else {
					$product->update_meta_data( self::VIDEO, $video );
				}
				$changed = true;
			}
		}
		if ( is_array( $preorder ) ) {
			$from = isset( $preorder['from'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $preorder['from'] ) ? (string) $preorder['from'] : '';
			$days = '' === $from && isset( $preorder['days'] ) ? max( 0, min( 365, (int) $preorder['days'] ) ) : 0;
			if ( $from !== (string) $product->get_meta( self::FROM ) || $days !== (int) $product->get_meta( self::DAYS ) ) {
				foreach ( array( self::FROM => $from, self::DAYS => $days ) as $key => $value ) {
					if ( $value ) {
						$product->update_meta_data( $key, (string) $value );
					} else {
						$product->delete_meta_data( $key );
					}
				}
				$changed = true;
			}
		}
		return $changed;
	}

	/**
	 * The fields on the product's General tab.
	 */
	public static function fields() {
		global $product_object;
		if ( ! $product_object instanceof WC_Product ) {
			return;
		}
		$from = (string) $product_object->get_meta( self::FROM );
		$days = (int) $product_object->get_meta( self::DAYS );
		echo '<div class="options_group cartlum-product-media">';
		wp_nonce_field( 'cartlum_product_media', 'cartlum_product_media_nonce' );
		woocommerce_wp_text_input(
			array(
				'id'          => 'cartlum_video',
				'value'       => (string) $product_object->get_meta( self::VIDEO ),
				'label'       => __( 'Video (Cartlum)', 'cartlum' ),
				'type'        => 'url',
				'placeholder' => 'https://',
				'desc_tip'    => true,
				'description' => __( 'A YouTube, Facebook or Vimeo link, or an MP4 file. It shows as the second picture of the product’s photos.', 'cartlum' ),
			)
		);
		printf( '<p class="form-field"><label></label><button type="button" class="button cartlum-video-pick">%s</button></p>', esc_html__( 'Choose a video from the media library', 'cartlum' ) );
		woocommerce_wp_select(
			array(
				'id'      => 'cartlum_preorder',
				'value'   => $from ? 'date' : ( $days ? 'days' : '' ),
				'label'   => __( 'Pre-order (Cartlum)', 'cartlum' ),
				'options' => array(
					''     => __( 'Not a pre-order', 'cartlum' ),
					'date' => __( 'Ships from a date', 'cartlum' ),
					'days' => __( 'Ships some days after the order', 'cartlum' ),
				),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'          => 'cartlum_preorder_from',
				'value'       => $from,
				'label'       => __( 'Ships from', 'cartlum' ),
				'type'        => 'date',
				'desc_tip'    => true,
				'description' => __( 'From this day on it is no longer a pre-order.', 'cartlum' ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => 'cartlum_preorder_days',
				'value'             => $days ? (string) $days : '',
				'label'             => __( 'Ships after (days)', 'cartlum' ),
				'type'              => 'number',
				'custom_attributes' => array(
					'min' => '1',
					'max' => '365',
				),
				'desc_tip'          => true,
				'description'       => __( 'The page shows “Pre-order · probable delivery …” with these days plus the delivery days set under Cartlum → Checkout → Buy now & buttons.', 'cartlum' ),
			)
		);
		echo '</div>';
	}

	/**
	 * Saves the fields.
	 *
	 * @param WC_Product $product Product being saved.
	 */
	public static function save( $product ) {
		if ( ! isset( $_POST['cartlum_product_media_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['cartlum_product_media_nonce'] ) ), 'cartlum_product_media' ) ) {
			return;
		}
		$mode     = isset( $_POST['cartlum_preorder'] ) ? sanitize_key( wp_unslash( $_POST['cartlum_preorder'] ) ) : '';
		$preorder = array();
		if ( 'date' === $mode && isset( $_POST['cartlum_preorder_from'] ) ) {
			$preorder['from'] = sanitize_text_field( wp_unslash( $_POST['cartlum_preorder_from'] ) );
		} elseif ( 'days' === $mode && isset( $_POST['cartlum_preorder_days'] ) ) {
			$preorder['days'] = absint( $_POST['cartlum_preorder_days'] );
		}
		$video = isset( $_POST['cartlum_video'] ) ? sanitize_text_field( wp_unslash( $_POST['cartlum_video'] ) ) : '';
		self::set( $product, $video, $preorder );
	}

	/**
	 * The media library picker and the pre-order fields shown by mode, on the product edit screen.
	 *
	 * @param string $hook Admin page.
	 */
	public static function admin_assets( $hook ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) || ! $screen || 'product' !== $screen->post_type ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_script( 'cartlum-product-media-admin', CARTLUM_URL . 'assets/js/product-media-admin.js', array( 'jquery' ), CARTLUM_VERSION, true );
		wp_localize_script( 'cartlum-product-media-admin', 'cartlumProductMedia', array( 'title' => __( 'Choose a video', 'cartlum' ) ) );
	}

	// ---- The product page --------------------------------------------------------------------------------------------------

	/**
	 * What to put in the page for a video address: array( 'frame', src, tall ) or array( 'file', src, false ), or null.
	 *
	 * @param string $url Address.
	 * @return array|null
	 */
	public static function embed( $url ) {
		$url = self::clean_video( $url );
		if ( '' === $url ) {
			return null;
		}
		if ( preg_match( '#^https://(?:(?:www|m)\.)?youtube\.com/(?:watch\?(?:[^\#]*&)?v=|shorts/|embed/)([\w-]{6,20})#i', $url, $m ) || preg_match( '#^https://youtu\.be/([\w-]{6,20})#i', $url, $m ) ) {
			return array( 'frame', 'https://www.youtube-nocookie.com/embed/' . $m[1] . '?rel=0', false !== stripos( $url, '/shorts/' ) );
		}
		if ( preg_match( '#^https://(?:www\.|player\.)?vimeo\.com/(?:video/)?(\d{4,14})#i', $url, $m ) ) {
			return array( 'frame', 'https://player.vimeo.com/video/' . $m[1], false );
		}
		if ( preg_match( '#^https://(?:(?:www|m|web)\.)?(?:facebook\.com|fb\.watch)/#i', $url ) ) {
			return array( 'frame', 'https://www.facebook.com/plugins/video.php?href=' . rawurlencode( $url ) . '&show_text=false', false !== stripos( $url, '/reel/' ) );
		}
		if ( preg_match( '#\.(mp4|webm)(\?\S*)?$#i', $url ) ) {
			return array( 'file', $url, false );
		}
		return null;
	}

	/**
	 * The video as a gallery slide.
	 *
	 * @param array  $embed From embed().
	 * @param string $name  Product name.
	 * @return string
	 */
	private static function slide( array $embed, $name ) {
		$thumb = 'data:image/svg+xml,' . rawurlencode( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><rect width="100" height="100" fill="#1f1f1f"/><circle cx="50" cy="50" r="22" fill="#fff"/><path d="M44 39l17 11-17 11z" fill="#1f1f1f"/></svg>' );
		/* translators: %s: product name */
		$title = sprintf( __( 'Video of %s', 'cartlum' ), $name );
		if ( 'file' === $embed[0] ) {
			$media = sprintf( '<video src="%s" controls playsinline preload="metadata"></video>', esc_url( $embed[1] ) );
		} else {
			$media = sprintf( '<iframe src="%1$s" title="%2$s" loading="lazy" allow="autoplay; encrypted-media; picture-in-picture" allowfullscreen></iframe>', esc_url( $embed[1] ), esc_attr( $title ) );
		}
		return sprintf(
			'<div data-thumb="%1$s" data-thumb-alt="%2$s" class="woocommerce-product-gallery__image cartlum-video-slide"><div class="cartlum-video%3$s">%4$s</div></div>',
			esc_attr( $thumb ),
			esc_attr( $title ),
			$embed[2] ? ' is-tall' : '',
			$media
		);
	}

	/**
	 * Adds the video right after the product's main photo (or the placeholder when it has none).
	 *
	 * @param string $html          The photo's slide.
	 * @param int    $attachment_id The photo.
	 * @return string
	 */
	public static function gallery( $html, $attachment_id ) {
		global $product;
		if ( ! $product instanceof WC_Product || ! is_product() || isset( self::$shown[ $product->get_id() ] ) ) {
			return $html;
		}
		$main = (int) $product->get_image_id();
		if ( $main ? (int) $attachment_id !== $main : false === strpos( (string) $html, 'placeholder' ) ) {
			return $html;
		}
		$embed = self::embed( (string) $product->get_meta( self::VIDEO ) );
		if ( ! $embed ) {
			return $html;
		}
		self::$shown[ $product->get_id() ] = true;
		return $html . self::slide( $embed, $product->get_name() );
	}

	/**
	 * "28–30 Dec", "30 Dec – 2 Jan".
	 *
	 * @param string $a Y-m-d.
	 * @param string $b Y-m-d.
	 * @return string
	 */
	public static function range( $a, $b ) {
		$tz = wp_timezone();
		$x  = new DateTimeImmutable( $a, $tz );
		$y  = new DateTimeImmutable( $b, $tz );
		if ( $a === $b ) {
			return wp_date( 'j M', $x->getTimestamp(), $tz );
		}
		if ( $x->format( 'Y-m' ) === $y->format( 'Y-m' ) ) {
			return wp_date( 'j', $x->getTimestamp(), $tz ) . '–' . wp_date( 'j M', $y->getTimestamp(), $tz );
		}
		return wp_date( 'j M', $x->getTimestamp(), $tz ) . ' – ' . wp_date( 'j M', $y->getTimestamp(), $tz );
	}

	/**
	 * The pre-order line for a product, or ''.
	 *
	 * @param WC_Product $product Product.
	 * @return string
	 */
	public static function line( $product ) {
		$pre = self::preorder( $product );
		if ( ! $pre ) {
			return '';
		}
		$today = self::today();
		$ship  = isset( $pre['from'] ) ? $pre['from'] : gmdate( 'Y-m-d', strtotime( $today . ' +' . (int) $pre['days'] . ' days' ) );
		$in    = (int) Cartlum_Settings::get( 'preorder_days_inside' );
		$out   = max( $in, (int) Cartlum_Settings::get( 'preorder_days_outside' ) );
		$a     = gmdate( 'Y-m-d', strtotime( $ship . ' +' . $in . ' days' ) );
		$b     = gmdate( 'Y-m-d', strtotime( $ship . ' +' . $out . ' days' ) );
		/* translators: %s: dates, e.g. "28–30 Dec" */
		$text = __( 'Pre-order · probable delivery %s', 'cartlum' );
		return sprintf(
			'<p class="cartlum-preorder" data-from="%1$s" data-days="%2$s" data-in="%3$d" data-out="%4$d" data-text="%5$s">%6$s</p>',
			esc_attr( isset( $pre['from'] ) ? $pre['from'] : '' ),
			esc_attr( isset( $pre['days'] ) ? (string) $pre['days'] : '' ),
			$in,
			$out,
			esc_attr( $text ),
			esc_html( sprintf( $text, self::range( $a, $b ) ) )
		);
	}

	/**
	 * Under the price on the product page.
	 */
	public static function print_line() {
		global $product;
		if ( $product instanceof WC_Product ) {
			echo self::line( $product ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts in line().
		}
	}

	/**
	 * [cartlum_preorder] or [cartlum_preorder id="12"]: the line, for page builders.
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function shortcode( $atts ) {
		$atts    = shortcode_atts( array( 'id' => 0 ), $atts, 'cartlum_preorder' );
		$product = wc_get_product( $atts['id'] ? absint( $atts['id'] ) : get_the_ID() );
		return $product ? self::line( $product ) : '';
	}

	/**
	 * The styles and the date script on product pages with a video or a pre-order.
	 */
	public static function assets() {
		if ( ! is_product() ) {
			return;
		}
		$id = get_queried_object_id();
		if ( ! get_post_meta( $id, self::VIDEO, true ) && ! self::preorder( $id ) && ! has_shortcode( (string) get_post_field( 'post_content', $id ), 'cartlum_preorder' ) ) {
			return;
		}
		wp_enqueue_style( 'cartlum-product-media', CARTLUM_URL . 'assets/css/product-media.css', array(), CARTLUM_VERSION );
		wp_enqueue_script( 'cartlum-preorder', CARTLUM_URL . 'assets/js/preorder.js', array(), CARTLUM_VERSION, true );
	}

	// ---- Ordering a pre-order ---------------------------------------------------------------------------------------------

	/**
	 * A pre-order with no stock is "on backorder", so it can be ordered.
	 *
	 * @param string     $status  Stock status.
	 * @param WC_Product $product Product.
	 * @return string
	 */
	public static function stock_status( $status, $product ) {
		if ( 'outofstock' === $status && $product instanceof WC_Product && self::preorder( $product ) ) {
			return 'onbackorder';
		}
		return $status;
	}

	/**
	 * A pre-order may be ordered beyond its stock.
	 *
	 * @param bool       $allowed    Allowed.
	 * @param int        $product_id Product.
	 * @param WC_Product $product    Product.
	 * @return bool
	 */
	public static function backorders( $allowed, $product_id, $product = null ) {
		return $allowed || self::preorder( $product instanceof WC_Product ? $product : (int) $product_id );
	}

	/**
	 * "Pre-order" instead of "Available on backorder" / "Out of stock".
	 *
	 * @param string     $text    Text.
	 * @param WC_Product $product Product.
	 * @return string
	 */
	public static function availability( $text, $product ) {
		if ( $product instanceof WC_Product && self::preorder( $product ) && ( ! $product->managing_stock() || (int) $product->get_stock_quantity() <= 0 ) ) {
			return __( 'Pre-order', 'cartlum' );
		}
		return $text;
	}
}
