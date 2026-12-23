<?php
/**
 * Sends SMS through the chosen gateway and records the result on the cart's timeline.
 *
 * @package Cartlum
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cartlum_SMS.
 */
class Cartlum_SMS {

	/**
	 * Whether the last send_raw() was accepted but not confirmed (the provider answered too slowly).
	 *
	 * @var bool
	 */
	public static $unconfirmed = false;

	/**
	 * Option holding the empty-balance alert while it lasts: since, failed, error, gateway, mailed.
	 */
	const EMPTY_OPTION = 'cartlum_sms_empty';

	/**
	 * Available gateways, id => instance.
	 *
	 * @return Cartlum_SMS_Gateway[]
	 */
	public static function gateways() {
		static $gateways = null;
		if ( null === $gateways ) {
			$list = array( new Cartlum_SMS_ESMS(), new Cartlum_SMS_BulkSMSBD(), new Cartlum_SMS_SSLWireless(), new Cartlum_SMS_Alpha(), new Cartlum_SMS_MiMSMS(), new Cartlum_SMS_ZendSMS(), new Cartlum_SMS_Twilio(), new Cartlum_SMS_Custom() );

			/**
			 * Adds SMS gateways. Each must extend Cartlum_SMS_Gateway.
			 *
			 * @param Cartlum_SMS_Gateway[] $list Gateways.
			 */
			$list     = apply_filters( 'cartlum_sms_gateways', $list );
			$gateways = array();
			foreach ( $list as $gateway ) {
				if ( $gateway instanceof Cartlum_SMS_Gateway ) {
					$gateways[ $gateway->id() ] = $gateway;
				}
			}
		}
		return $gateways;
	}

	/**
	 * The configured gateway.
	 *
	 * @return Cartlum_SMS_Gateway|null
	 */
	public static function gateway() {
		$all = self::gateways();
		$id  = (string) Cartlum_Settings::get( 'sms_gateway' );
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/**
	 * Sends an SMS to a cart's customer.
	 *
	 * @param object $cart    Row.
	 * @param string $message Text (already rendered).
	 * @param string $context manual|automation.
	 * @param array  $meta    Extra details for the timeline event (step, variant ...).
	 * @return true|WP_Error
	 */
	public static function send_to_cart( $cart, $message, $context = 'manual', array $meta = array() ) {
		if ( '' === $cart->phone ) {
			return new WP_Error( 'cartlum_no_phone', __( 'This cart has no phone number.', 'cartlum' ) );
		}
		if ( Cartlum_Restore::is_opted_out( $cart->phone ) ) {
			return new WP_Error( 'cartlum_optout', __( 'This customer has unsubscribed from reminders.', 'cartlum' ) );
		}
		$result = self::send_raw( $cart->phone, $message );

		Cartlum_Events::add(
			$cart->id,
			is_wp_error( $result ) ? 'sms_failed' : 'sms_sent',
			array(
				'channel' => 'sms',
				'message' => $message,
				'meta'    => array_merge(
					$meta,
					array(
						'context'     => $context,
						'gateway'     => (string) Cartlum_Settings::get( 'sms_gateway' ),
						'error'       => is_wp_error( $result ) ? $result->get_error_message() : '',
						'unconfirmed' => self::$unconfirmed ? 1 : 0,
					)
				),
			)
		);
		if ( ! is_wp_error( $result ) ) {
			Cartlum_Contact::mark_contacted( $cart );
		}
		return $result;
	}

	/**
	 * Sends to any number. Used by the settings "send test" button.
	 *
	 * @param string $phone   Normalized phone.
	 * @param string $message Text.
	 * @return true|WP_Error
	 */
	public static function send_raw( $phone, $message ) {
		$gateway = self::gateway();
		if ( ! $gateway ) {
			return new WP_Error( 'cartlum_no_gateway', __( 'Choose an SMS gateway in Cartlum → Messages → SMS.', 'cartlum' ) );
		}
		// Caught here, so a mistyped number gets a clear message and never reaches the gateway.
		$invalid = Cartlum_Phone::invalid_reason( $phone );
		if ( '' !== $invalid ) {
			return new WP_Error( 'cartlum_bad_phone', $invalid );
		}
		self::$unconfirmed = false;
		$result            = $gateway->send( $phone, $message );
		// Connected and sent, but no answer in time: providers such as eSMS are sometimes slow to
		// reply while the SMS still goes out. Counted as sent (a login code stays valid, nothing is
		// sent twice); callers can say it was not confirmed. A failed connection is still an error.
		if ( is_wp_error( $result ) && preg_match( '/Operation timed out after \d+ milliseconds with \d+ (out of \d+ )?bytes received/i', $result->get_error_message() ) ) {
			self::$unconfirmed = true;
			$result            = true;
		}
		self::watch_balance( $result );
		return $result;
	}

	/**
	 * Hooks for the empty-balance alert.
	 */
	public static function init() {
		add_action( 'cartlum_sms_empty_mail', array( __CLASS__, 'empty_mail' ) );
		add_action( 'admin_notices', array( __CLASS__, 'empty_notice' ) );
	}

	/**
	 * Notices an empty SMS balance. The first refusal that says so starts the alert (an email to
	 * the site's admin, at most once a day while it lasts, and a notice in WordPress admin); the
	 * next SMS that goes out ends it. An SMS cannot carry this alert, since none go out.
	 *
	 * @param true|WP_Error $result The gateway's answer.
	 */
	private static function watch_balance( $result ) {
		$state = get_option( self::EMPTY_OPTION );
		if ( true === $result ) {
			if ( $state ) {
				delete_option( self::EMPTY_OPTION );
			}
			return;
		}
		// Each provider says it its own way: "Insufficient balance", "not enough balance", ...
		if ( ! is_wp_error( $result ) || ! preg_match( '/balance|insufficient (fund|credit)|recharge/i', $result->get_error_message() ) ) {
			return;
		}
		$state            = is_array( $state ) ? $state : array(
			'since'  => time(),
			'failed' => 0,
			'mailed' => 0,
		);
		$state['failed']  = (int) $state['failed'] + 1;
		$state['error']   = substr( $result->get_error_message(), 0, 200 );
		$state['gateway'] = (string) Cartlum_Settings::get( 'sms_gateway' );
		$mail             = time() - (int) $state['mailed'] >= DAY_IN_SECONDS;
		if ( $mail ) {
			$state['mailed'] = time();
		}
		update_option( self::EMPTY_OPTION, $state, false );
		if ( $mail ) {
			// In the background: login codes are sent while the customer waits.
			if ( function_exists( 'as_enqueue_async_action' ) ) {
				as_enqueue_async_action( 'cartlum_sms_empty_mail', array(), 'cartlum' );
			} else {
				self::empty_mail();
			}
		}
	}

	/**
	 * The empty-balance alert's words: the gateway's answer and how many SMS failed since when.
	 *
	 * @param array $state The alert.
	 * @return string
	 */
	private static function empty_words( array $state ) {
		$gateways = self::gateways();
		$name     = isset( $gateways[ $state['gateway'] ] ) ? $gateways[ $state['gateway'] ]->label() : $state['gateway'];
		$since    = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $state['since'] );
		return sprintf(
			/* translators: 1: number of SMS, 2: date and time, 3: SMS gateway name, 4: the gateway's answer */
			_n( '%1$d SMS has failed since %2$s. %3$s answered: %4$s', '%1$d SMS have failed since %2$s. %3$s answered: %4$s', (int) $state['failed'], 'cartlum' ),
			(int) $state['failed'],
			$since,
			$name,
			$state['error']
		);
	}

	/**
	 * Emails the site's admin that SMS are not going out.
	 */
	public static function empty_mail() {
		$state = get_option( self::EMPTY_OPTION );
		if ( ! is_array( $state ) ) {
			return; // An SMS went out since.
		}
		$lines = array(
			__( 'Order messages, login codes and reminders are not reaching your customers or your staff, because your SMS balance is empty.', 'cartlum' ),
			self::empty_words( $state ),
			__( 'Recharge your SMS account, then send a test SMS from Cartlum:', 'cartlum' ),
			admin_url( 'admin.php?page=cartlum-integrations&tab=int_sms' ),
			__( 'If SMS still fail, Cartlum emails you again after a day. It stops as soon as an SMS goes out.', 'cartlum' ),
		);
		wp_mail(
			get_option( 'admin_email' ),
			/* translators: %s: site name */
			sprintf( __( '[%s] SMS are not going out: the SMS balance is empty', 'cartlum' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
			implode( "\n\n", $lines )
		);
	}

	/**
	 * The notice in WordPress admin while SMS fail for an empty balance.
	 */
	public static function empty_notice() {
		$state = get_option( self::EMPTY_OPTION );
		if ( ! is_array( $state ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error" data-cartlum-sms-empty><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a></p></div>',
			esc_html__( 'Cartlum: SMS are not going out, the SMS balance is empty.', 'cartlum' ),
			esc_html( self::empty_words( $state ) ),
			esc_url( admin_url( 'admin.php?page=cartlum-integrations&tab=int_sms' ) ),
			esc_html__( 'Recharge, then send a test SMS', 'cartlum' )
		);
	}
}

/**
 * Shared bookkeeping for any channel that reaches the customer.
 */
class Cartlum_Contact {

	/**
	 * Counts a contact, which is what later makes an order "recovered" rather than "converted".
	 *
	 * @param object $cart Row.
	 */
	public static function mark_contacted( $cart ) {
		Cartlum_Carts::update(
			$cart->id,
			array(
				'contact_count' => (int) $cart->contact_count + 1,
				'contacted_at'  => Cartlum_Carts::now(),
			)
		);
		$cart->contact_count = (int) $cart->contact_count + 1;
	}

	/**
	 * Call outcomes staff can log.
	 *
	 * @return array
	 */
	public static function call_outcomes() {
		return array(
			'no_answer'      => __( 'No answer', 'cartlum' ),
			'call_back'      => __( 'Asked to call back', 'cartlum' ),
			'will_order'     => __( 'Will order', 'cartlum' ),
			'ordered_phone'  => __( 'Ordered on the phone', 'cartlum' ),
			'not_interested' => __( 'Not interested', 'cartlum' ),
			'wrong_number'   => __( 'Wrong number', 'cartlum' ),
		);
	}

	/**
	 * Logs a phone call on a cart: the timeline, the cart's last outcome, contact (unless nobody
	 * was reached), and closes the cart as lost when the customer is not interested or the number
	 * is wrong.
	 *
	 * @param object $cart    Row.
	 * @param string $outcome One of call_outcomes().
	 * @param string $note    Staff note.
	 * @return bool
	 */
	public static function log_call( $cart, $outcome, $note = '' ) {
		if ( ! isset( self::call_outcomes()[ $outcome ] ) ) {
			return false;
		}
		Cartlum_Events::add(
			$cart->id,
			'call_logged',
			array(
				'channel' => 'call',
				'message' => $note,
				'meta'    => array( 'outcome' => $outcome ),
			)
		);
		Cartlum_Carts::update( $cart->id, array( 'call_outcome' => $outcome ) );
		// A call that reached nobody is not contact.
		if ( ! in_array( $outcome, array( 'no_answer', 'wrong_number' ), true ) ) {
			self::mark_contacted( $cart );
		}
		if ( in_array( $outcome, array( 'not_interested', 'wrong_number' ), true ) && in_array( $cart->status, Cartlum_Carts::OPEN, true ) ) {
			Cartlum_Carts::update(
				$cart->id,
				array(
					'status'    => 'lost',
					'closed_at' => Cartlum_Carts::now(),
				)
			);
		}
		return true;
	}
}
