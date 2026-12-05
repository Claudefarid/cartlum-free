<?php
/**
 * Zend SMS (Bangladesh) -- api.zendsms.com. JSON with a Bearer key; HTTP 202 with success true and
 * code 1000 means the SMS was accepted. Errors carry their own code and message (e.g. 2201
 * "Insufficient balance").
 *
 * @package Cartlum
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cartlum_SMS_ZendSMS.
 */
class Cartlum_SMS_ZendSMS extends Cartlum_SMS_Gateway {

	/** {@inheritdoc} */
	public function id() {
		return 'zendsms';
	}

	/** {@inheritdoc} */
	public function label() {
		return 'Zend SMS (Bangladesh)';
	}

	/** {@inheritdoc} */
	public function fields() {
		return array(
			'sms_zend_key'    => array(
				'label' => __( 'API key', 'cartlum' ),
				'type'  => 'password',
				'help'  => __( 'From your Zend SMS panel (app.zendsms.com). It starts with sk_.', 'cartlum' ),
			),
			'sms_zend_sender' => array(
				'label' => __( 'Sender ID', 'cartlum' ),
				'type'  => 'text',
				'help'  => __( 'An approved sender ID on your Zend SMS account, exactly as it shows there.', 'cartlum' ),
			),
		);
	}

	/** {@inheritdoc} */
	public function send( $phone, $message ) {
		if ( '' === $this->opt( 'sms_zend_key' ) || '' === $this->opt( 'sms_zend_sender' ) ) {
			return new WP_Error( 'cartlum_sms_config', __( 'Zend SMS API key or sender ID is missing.', 'cartlum' ) );
		}
		$response = wp_remote_post(
			'https://api.zendsms.com/api/v1/send-sms',
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . $this->opt( 'sms_zend_key' ),
					'Accept'        => 'application/json',
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'recipient' => $phone,
						'sender_id' => $this->opt( 'sms_zend_sender' ),
						'message'   => $message,
					)
				),
			)
		);
		return $this->result(
			$response,
			function ( $code, $body, $json ) {
				return $code >= 200 && $code < 300 && is_array( $json ) && true === ( $json['success'] ?? null ) && 1000 === (int) ( $json['code'] ?? 0 );
			}
		);
	}
}
