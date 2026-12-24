<?php
/**
 * Product feeds for Facebook, Google Merchant Center and TikTok catalogs: one address each, which
 * the catalog fetches on its own schedule. One line per product, with the product's own ID, the
 * same ID the Facebook and TikTok pixels send, so catalog ads can match visitors to products.
 *
 * Integrations → Product feeds also shows a health check: how many products are in the feeds, and
 * why the others are not.
 *
 * @package Cartlum
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cartlum_Feeds.
 */
class Cartlum_Feeds {

	const MAX = 5000; // Products in a feed.

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'cartlum_settings_after_fields', array( __CLASS__, 'health_box' ) );
		if ( 'yes' === Cartlum_Settings::get( 'feeds_enabled' ) ) {
			add_action( 'wp_loaded', array( __CLASS__, 'request' ), 40 );
		}
	}

	/**
	 * The feeds: id => { name, format, where }.
	 *
	 * @return array
	 */
	public static function formats() {
		return array(
			'facebook' => array(
				'name'  => 'Facebook / Instagram',
				'where' => __( 'Meta Commerce Manager → Catalog → Data sources → Add items → Data feed → Scheduled feed: paste this address, fetch daily.', 'cartlum' ),
			),
			'google'   => array(
				'name'  => 'Google Merchant Center',
				'where' => __( 'Merchant Center → Products → Add product source → Add products from a file → Enter a link to your file: paste this address. Which countries Google shows products in is up to Google.', 'cartlum' ),
			),
			'tiktok'   => array(
				'name'  => 'TikTok',
				'where' => __( 'TikTok Ads Manager → Assets → Catalogs → your catalog → Products → Add products → Data feed schedule: paste this address, update daily.', 'cartlum' ),
			),
		);
	}

	/**
	 * A feed's address.
	 *
	 * @param string $id facebook, google or tiktok.
	 * @return string
	 */
	public static function url( $id ) {
		return add_query_arg( 'cartlum_catalog', $id, home_url( '/' ) );
	}

	/* ---------- The products ---------- */

	/**
	 * Every published product shoppers can find, newest first, and the hidden ones counted.
	 *
	 * @return array { products: WC_Product[], hidden: int }
	 */
	private static function products() {
		$products = array();
		$page     = 1;
		do {
			$batch    = wc_get_products(
				array(
					'status'  => 'publish',
					'limit'   => 200,
					'page'    => $page,
					'orderby' => 'date',
					'order'   => 'DESC',
				)
			);
			$products = array_merge( $products, $batch );
			++$page;
		} while ( count( $batch ) === 200 && count( $products ) < self::MAX );
		$hidden = 0;
		foreach ( $products as $i => $product ) {
			if ( 'hidden' === $product->get_catalog_visibility() ) {
				unset( $products[ $i ] );
				++$hidden;
			}
		}
		return array(
			'products' => array_values( array_slice( $products, 0, self::MAX ) ),
			'hidden'   => $hidden,
		);
	}

	/**
	 * One product as a feed line, or why it cannot be one.
	 *
	 * @param WC_Product $product Product.
	 * @return array { row: array|null, why: '', no_photo, no_price or grouped, notes: string[] }
	 */
	public static function row( $product ) {
		$notes = array();
		if ( $product->is_type( 'grouped' ) ) {
			return array(
				'row'   => null,
				'why'   => 'grouped',
				'notes' => $notes,
			);
		}
		$image = (string) wp_get_attachment_url( $product->get_image_id() );
		if ( '' === $image ) {
			return array(
				'row'   => null,
				'why'   => 'no_photo',
				'notes' => $notes,
			);
		}
		if ( $product->is_type( 'variable' ) ) {
			$regular  = (float) $product->get_variation_regular_price( 'min', true );
			$current  = (float) $product->get_variation_price( 'min', true );
			$in_stock = false;
			$backlog  = false;
			foreach ( $product->get_children() as $child_id ) {
				$child = wc_get_product( $child_id );
				if ( $child && $child->is_purchasable() ) {
					$in_stock = $in_stock || ( $child->is_in_stock() && 'onbackorder' !== $child->get_stock_status() );
					$backlog  = $backlog || 'onbackorder' === $child->get_stock_status();
				}
			}
			$stock = $in_stock ? 'in' : ( $backlog ? 'backorder' : 'out' );
		} else {
			$regular = (float) wc_get_price_to_display( $product, array( 'price' => $product->get_regular_price() ) );
			$current = (float) wc_get_price_to_display( $product );
			$stock   = 'onbackorder' === $product->get_stock_status() ? 'backorder' : ( $product->is_in_stock() ? 'in' : 'out' );
		}
		$regular = $regular > 0 ? $regular : $current;
		if ( $regular <= 0 ) {
			return array(
				'row'   => null,
				'why'   => 'no_price',
				'notes' => $notes,
			);
		}
		$text = Cartlum_AI_Shop::text( $product->get_description() ? $product->get_description() : $product->get_short_description(), 900 );
		if ( '' === $text ) {
			$text    = $product->get_name();
			$notes[] = 'no_description';
		}
		if ( 'out' === $stock ) {
			$notes[] = 'out_of_stock';
		}
		$gtin = method_exists( $product, 'get_global_unique_id' ) ? preg_replace( '/\D/', '', (string) $product->get_global_unique_id() ) : '';
		$row  = array(
			'id'          => (string) $product->get_id(),
			'title'       => mb_substr( self::plain( $product->get_name() ), 0, 150 ),
			'description' => mb_substr( self::plain( $text ), 0, 5000 ),
			'link'        => $product->get_permalink(),
			'image'       => $image,
			'images'      => array_slice( array_values( array_filter( array_map( 'wp_get_attachment_url', $product->get_gallery_image_ids() ) ) ), 0, 10 ),
			'stock'       => $stock,
			'price'       => Cartlum_AI_Shop::money( $regular ),
			'sale_price'  => $current > 0 && $current < $regular ? Cartlum_AI_Shop::money( $current ) : '',
			'brand'       => self::plain( Cartlum_AI_Shop::brand( $product ) ),
			'type'        => self::category( $product ),
			'gtin'        => in_array( strlen( $gtin ), array( 8, 12, 13, 14 ), true ) ? $gtin : '',
		);
		return array(
			'row'   => $row,
			'why'   => '',
			'notes' => $notes,
		);
	}

	/**
	 * Text as people read it: WordPress keeps & as &amp; and dashes as &#8211;.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function plain( $text ) {
		return html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * The product's category as a path, e.g. "Bags > Leather bags"; WooCommerce's default
	 * category (Uncategorized) only when it has no other.
	 *
	 * @param WC_Product $product Product.
	 * @return string
	 */
	private static function category( $product ) {
		$terms = wc_get_product_terms( $product->get_id(), 'product_cat' );
		$own   = array_values(
			array_filter(
				$terms,
				function ( $t ) {
					return (int) get_option( 'default_product_cat' ) !== (int) $t->term_id;
				}
			)
		);
		$term  = $own ? $own[0] : ( $terms ? $terms[0] : null );
		if ( ! $term ) {
			return '';
		}
		$path = array();
		foreach ( array_reverse( get_ancestors( $term->term_id, 'product_cat', 'taxonomy' ) ) as $id ) {
			$parent = get_term( $id, 'product_cat' );
			if ( $parent && ! is_wp_error( $parent ) ) {
				$path[] = $parent->name;
			}
		}
		$path[] = $term->name;
		return self::plain( implode( ' > ', $path ) );
	}

	/**
	 * Feed lines, and the health check's counts.
	 *
	 * @return array { rows, total, hidden, out: { why => [product…] }, notes: { note => count } }
	 */
	public static function check() {
		$all    = self::products();
		$result = array(
			'rows'   => array(),
			'total'  => count( $all['products'] ),
			'hidden' => $all['hidden'],
			'out'    => array(),
			'notes'  => array(),
		);
		foreach ( $all['products'] as $product ) {
			$line = self::row( $product );
			if ( $line['row'] ) {
				$result['rows'][] = $line['row'];
			} else {
				$result['out'][ $line['why'] ][] = $product;
			}
			foreach ( $line['notes'] as $note ) {
				$result['notes'][ $note ] = ( $result['notes'][ $note ] ?? 0 ) + 1;
			}
		}
		return $result;
	}

	/* ---------- The feeds ---------- */

	/**
	 * ?cartlum_catalog=facebook|google|tiktok.
	 */
	public static function request() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a public feed, only read.
		$id = isset( $_GET['cartlum_catalog'] ) ? sanitize_key( wp_unslash( $_GET['cartlum_catalog'] ) ) : '';
		if ( '' === $id || is_admin() || ! isset( self::formats()[ $id ] ) ) {
			return;
		}
		$rows = self::check()['rows'];
		nocache_headers();
		if ( 'google' === $id ) {
			header( 'Content-Type: application/xml; charset=utf-8' );
			echo self::google( $rows ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML, each value escaped with esc_xml().
		} else {
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: inline; filename="products-' . $id . '.csv"' );
			echo self::csv( $rows, $id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV, not HTML.
		}
		exit;
	}

	/**
	 * Facebook (Meta) or TikTok catalog CSV.
	 *
	 * @param array[] $rows Rows.
	 * @param string  $id   facebook or tiktok.
	 * @return string
	 */
	private static function csv( array $rows, $id ) {
		$stock = array(
			'in'        => 'in stock',
			'out'       => 'out of stock',
			'backorder' => 'available for order',
		);
		$head  = array( 'facebook' === $id ? 'id' : 'sku_id', 'title', 'description', 'availability', 'condition', 'price', 'sale_price', 'link', 'image_link', 'additional_image_link', 'brand', 'product_type', 'gtin' );
		$lines = array( self::csv_line( $head ) );
		foreach ( $rows as $r ) {
			$lines[] = self::csv_line( array( $r['id'], $r['title'], $r['description'], $stock[ $r['stock'] ], 'new', $r['price'], $r['sale_price'], $r['link'], $r['image'], implode( ',', $r['images'] ), $r['brand'], $r['type'], $r['gtin'] ) );
		}
		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * One CSV line, every field quoted.
	 *
	 * @param string[] $fields Fields.
	 * @return string
	 */
	private static function csv_line( array $fields ) {
		return implode(
			',',
			array_map(
				function ( $f ) {
					return '"' . str_replace( '"', '""', (string) $f ) . '"';
				},
				$fields
			)
		);
	}

	/**
	 * Google Merchant Center RSS 2.0 feed.
	 *
	 * @param array[] $rows Rows.
	 * @return string
	 */
	private static function google( array $rows ) {
		$stock = array(
			'in'        => 'in_stock',
			'out'       => 'out_of_stock',
			'backorder' => 'backorder',
		);
		$tag   = function ( $name, $value ) {
			return '' === (string) $value ? '' : "\t\t\t<g:" . $name . '>' . esc_xml( (string) $value ) . '</g:' . $name . ">\n";
		};
		$out   = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		$out  .= '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">' . "\n\t<channel>\n";
		$out  .= "\t\t<title>" . esc_xml( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ) . "</title>\n";
		$out  .= "\t\t<link>" . esc_xml( home_url( '/' ) ) . "</link>\n";
		$out  .= "\t\t<description>" . esc_xml( wp_specialchars_decode( get_bloginfo( 'description' ), ENT_QUOTES ) ) . "</description>\n";
		foreach ( $rows as $r ) {
			$out .= "\t\t<item>\n";
			$out .= $tag( 'id', $r['id'] ) . $tag( 'title', $r['title'] ) . $tag( 'description', $r['description'] ) . $tag( 'link', $r['link'] ) . $tag( 'image_link', $r['image'] );
			foreach ( $r['images'] as $image ) {
				$out .= $tag( 'additional_image_link', $image );
			}
			$out .= $tag( 'availability', $stock[ $r['stock'] ] ) . $tag( 'price', $r['price'] ) . $tag( 'sale_price', $r['sale_price'] ) . $tag( 'condition', 'new' ) . $tag( 'brand', $r['brand'] ) . $tag( 'product_type', $r['type'] );
			$out .= '' !== $r['gtin'] ? $tag( 'gtin', $r['gtin'] ) : $tag( 'identifier_exists', 'no' );
			$out .= "\t\t</item>\n";
		}
		return $out . "\t</channel>\n</rss>\n";
	}

	/* ---------- Settings screen ---------- */

	/**
	 * Integrations → Product feeds: the addresses and the health check.
	 *
	 * @param string $tab Tab.
	 */
	public static function health_box( $tab ) {
		if ( 'feeds' !== $tab ) {
			return;
		}
		if ( 'yes' !== Cartlum_Settings::get( 'feeds_enabled' ) ) {
			echo '<div class="cl-banner cl-banner--info cartlum-feeds-health" role="status"><p>' . esc_html__( 'Off. Turn on the product feeds above and save to get their addresses and the health check.', 'cartlum' ) . '</p></div>';
			return;
		}
		$check = self::check();
		$in    = count( $check['rows'] );
		$why   = array(
			'no_photo' => __( 'No main photo (Product image): catalogs refuse a product without one.', 'cartlum' ),
			'no_price' => __( 'No price.', 'cartlum' ),
			'grouped'  => __( 'Grouped product: its products are listed one by one instead.', 'cartlum' ),
		);
		$kind  = $check['out'] ? 'warn' : 'good';
		?>
		<div class="cl-banner cl-banner--<?php echo esc_attr( $kind ); ?> cartlum-feeds-health" role="status">
			<p><strong>
				<?php
				/* translators: 1: products in the feeds, 2: products */
				echo esc_html( sprintf( __( 'In the feeds: %1$d of %2$d products.', 'cartlum' ), $in, $check['total'] ) );
				?>
			</strong></p>
			<?php if ( $check['hidden'] ) : ?>
				<p>
					<?php
					/* translators: %d: products */
					echo esc_html( sprintf( _n( '%d more is hidden from your shop (Catalog visibility: Hidden) and left out.', '%d more are hidden from your shop (Catalog visibility: Hidden) and left out.', $check['hidden'], 'cartlum' ), $check['hidden'] ) );
					?>
				</p>
			<?php endif; ?>
			<?php if ( ! empty( $check['notes']['no_description'] ) ) : ?>
				<p>
					<?php
					/* translators: %d: products */
					echo esc_html( sprintf( _n( '%d product has no description, so its name is used. Catalogs show products with a real description better.', '%d products have no description, so their name is used. Catalogs show products with a real description better.', $check['notes']['no_description'], 'cartlum' ), $check['notes']['no_description'] ) );
					?>
				</p>
			<?php endif; ?>
			<?php if ( ! empty( $check['notes']['out_of_stock'] ) ) : ?>
				<p>
					<?php
					/* translators: %d: products */
					echo esc_html( sprintf( _n( '%d product is out of stock: it stays in the feeds, marked out of stock, so ads do not show it.', '%d products are out of stock: they stay in the feeds, marked out of stock, so ads do not show them.', $check['notes']['out_of_stock'], 'cartlum' ), $check['notes']['out_of_stock'] ) );
					?>
				</p>
			<?php endif; ?>
		</div>
		<?php if ( $check['out'] ) : ?>
			<h3><?php esc_html_e( 'Not in the feeds', 'cartlum' ); ?></h3>
			<table class="widefat striped cartlum-feeds-out">
				<thead><tr><th><?php esc_html_e( 'Why', 'cartlum' ); ?></th><th><?php esc_html_e( 'Products', 'cartlum' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( $check['out'] as $key => $products ) : ?>
					<tr data-why="<?php echo esc_attr( $key ); ?>">
						<td><?php echo esc_html( $why[ $key ] ); ?> <strong>(<?php echo esc_html( number_format_i18n( count( $products ) ) ); ?>)</strong></td>
						<td>
							<?php
							$links = array();
							foreach ( array_slice( $products, 0, 20 ) as $product ) {
								$links[] = '<a href="' . esc_url( (string) get_edit_post_link( $product->get_id() ) ) . '">' . esc_html( $product->get_name() ) . '</a>';
							}
							echo wp_kses_post( implode( ', ', $links ) . ( count( $products ) > 20 ? ' …' : '' ) );
							?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<h3><?php esc_html_e( 'Feed addresses', 'cartlum' ); ?></h3>
		<table class="form-table cartlum-feeds-urls" role="presentation">
			<?php foreach ( self::formats() as $id => $format ) : ?>
				<tr>
					<th scope="row"><?php echo esc_html( $format['name'] ); ?></th>
					<td>
						<input type="text" class="large-text code" readonly value="<?php echo esc_attr( self::url( $id ) ); ?>">
						<p class="description"><?php echo esc_html( $format['where'] ); ?></p>
					</td>
				</tr>
			<?php endforeach; ?>
		</table>
		<?php
	}
}
