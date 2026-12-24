<?php
/**
 * Microsoft Clarity and Google Tag Manager on the shop's pages, from an ID entered once under
 * Integrations: Clarity's session recordings and heatmaps, and the shop's own Tag Manager
 * container with whatever tags the owner sets up in it. Cartlum's own pages (checkout, landing
 * pages) get them too.
 *
 * Clarity skips the shop's own staff, so their sessions do not fill the recordings; Tag Manager
 * loads for everyone, so its Preview mode works while logged in.
 *
 * @package Cartlum
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cartlum_Tags.
 */
class Cartlum_Tags {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'cartlum_settings_before_fields', array( __CLASS__, 'status_box' ) );
		if ( '' === self::clarity_id() && '' === self::gtm_id() ) {
			return;
		}
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'scripts' ), 1 );
		add_action( 'wp_body_open', array( __CLASS__, 'gtm_noscript' ), 1 );
	}

	/**
	 * The Clarity project ID (letters and digits), or '' when none or not one.
	 *
	 * @return string
	 */
	public static function clarity_id() {
		$id = strtolower( trim( (string) Cartlum_Settings::get( 'clarity_id' ) ) );
		return preg_match( '/^[a-z0-9]{6,20}$/', $id ) ? $id : '';
	}

	/**
	 * The Tag Manager container ID (GTM-…), or '' when none or not one.
	 *
	 * @return string
	 */
	public static function gtm_id() {
		$id = strtoupper( trim( (string) Cartlum_Settings::get( 'gtm_id' ) ) );
		return preg_match( '/^GTM-[A-Z0-9]{4,12}$/', $id ) ? $id : '';
	}

	/**
	 * Both snippets in the page head, as early as WordPress allows.
	 */
	public static function scripts() {
		$gtm = self::gtm_id();
		if ( '' !== $gtm ) {
			wp_register_script( 'cartlum-gtm', false, array(), CARTLUM_VERSION, false );
			wp_enqueue_script( 'cartlum-gtm' );
			wp_add_inline_script( 'cartlum-gtm', "(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src='https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);})(window,document,'script','dataLayer'," . wp_json_encode( $gtm ) . ');' );
		}
		$clarity = self::clarity_id();
		if ( '' !== $clarity && ! current_user_can( 'manage_woocommerce' ) ) {
			wp_register_script( 'cartlum-clarity', false, array(), CARTLUM_VERSION, false );
			wp_enqueue_script( 'cartlum-clarity' );
			wp_add_inline_script( 'cartlum-clarity', '(function(c,l,a,r,i,t,y){c[a]=c[a]||function(){(c[a].q=c[a].q||[]).push(arguments)};t=l.createElement(r);t.async=1;t.src="https://www.clarity.ms/tag/"+i;y=l.getElementsByTagName(r)[0];y.parentNode.insertBefore(t,y);})(window,document,"clarity","script",' . wp_json_encode( $clarity ) . ');' );
		}
	}

	/**
	 * Tag Manager's fallback for browsers without JavaScript, right after <body>.
	 */
	public static function gtm_noscript() {
		$gtm = self::gtm_id();
		if ( '' !== $gtm ) {
			printf( '<noscript><iframe src="%s" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>', esc_url( 'https://www.googletagmanager.com/ns.html?id=' . $gtm ) );
		}
	}

	/**
	 * Top of Integrations → Microsoft Clarity / Google Tag Manager: on, off, or an ID that is not one.
	 *
	 * @param string $tab Tab.
	 */
	public static function status_box( $tab ) {
		if ( 'clarity' === $tab ) {
			$typed = trim( (string) Cartlum_Settings::get( 'clarity_id' ) );
			if ( '' !== self::clarity_id() ) {
				$kind = 'good';
				$line = __( 'On: Clarity records visits to your shop. Your own team’s visits while logged in are left out. Recordings and heatmaps show in Clarity within about two hours.', 'cartlum' );
			} elseif ( '' !== $typed ) {
				$kind = 'bad';
				$line = __( 'That is not a Clarity project ID. Copy it from Clarity → Settings → Overview: letters and digits, like k3l9x2abcd.', 'cartlum' );
			} else {
				$kind = 'info';
				$line = __( 'Off. Enter your Clarity project ID below and save.', 'cartlum' );
			}
		} elseif ( 'gtm' === $tab ) {
			$typed = trim( (string) Cartlum_Settings::get( 'gtm_id' ) );
			if ( '' !== self::gtm_id() ) {
				$kind = 'good';
				$line = __( 'On: your container loads on every page of the shop, for everyone, so Preview in Tag Manager works while you are logged in.', 'cartlum' );
			} elseif ( '' !== $typed ) {
				$kind = 'bad';
				$line = __( 'That is not a container ID. It looks like GTM-AB12CD3: copy it from the top of your Tag Manager workspace.', 'cartlum' );
			} else {
				$kind = 'info';
				$line = __( 'Off. Enter your container ID below and save.', 'cartlum' );
			}
		} else {
			return;
		}
		printf( '<div class="cl-banner cl-banner--%1$s cartlum-tags-status" role="status"><p>%2$s</p></div>', esc_attr( $kind ), esc_html( $line ) );
	}

	/**
	 * Words for the suggested privacy policy: only for what is switched on.
	 *
	 * @return string
	 */
	public static function policy_text() {
		$text = '';
		if ( '' !== self::clarity_id() ) {
			$text .= "\n\n" . __( 'We use Microsoft Clarity to see how visitors use our pages (clicks, scrolling and mouse movement) and to improve the shop. Clarity sets cookies and sends this to Microsoft; by default it masks what you type into forms. Microsoft’s privacy statement: https://privacy.microsoft.com/privacystatement', 'cartlum' );
		}
		if ( '' !== self::gtm_id() ) {
			$text .= "\n\n" . __( 'We use Google Tag Manager to load measurement and advertising tags on our pages. Google’s privacy policy: https://policies.google.com/privacy', 'cartlum' );
		}
		return $text;
	}
}
