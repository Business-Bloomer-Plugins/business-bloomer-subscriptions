<?php
/**
 * Small Stripe REST client. It reuses the secret key the official
 * WooCommerce Stripe plugin already stores, and follows its test/live mode.
 *
 * @package BBSS
 */

namespace BBSS;

defined( 'ABSPATH' ) || exit;

class Stripe {

	/**
	 * Pinned so request and webhook payloads keep one shape
	 * (current_period_end on the subscription, subscription on the invoice).
	 */
	const API_VERSION = '2024-06-20';

	/**
	 * @return bool
	 */
	public static function is_live_mode() {
		$settings = get_option( 'woocommerce_stripe_settings' );
		return is_array( $settings ) && 'no' === ( $settings['testmode'] ?? 'yes' );
	}

	/**
	 * @return string
	 */
	public static function secret_key() {
		$settings = get_option( 'woocommerce_stripe_settings' );
		if ( ! is_array( $settings ) ) {
			return '';
		}
		return (string) ( $settings[ self::is_live_mode() ? 'secret_key' : 'test_secret_key' ] ?? '' );
	}

	/**
	 * @return bool
	 */
	public static function is_configured() {
		return '' !== self::secret_key();
	}

	/**
	 * @param string $method   GET, POST or DELETE.
	 * @param string $endpoint Relative to https://api.stripe.com/v1/.
	 * @param array  $body     Form params, nested arrays allowed.
	 * @param string $idempotency_key Optional, so a retried POST is not applied twice.
	 * @return array|\WP_Error
	 */
	public static function request( $method, $endpoint, array $body = array(), $idempotency_key = '' ) {
		$key = self::secret_key();
		if ( ! $key ) {
			return new \WP_Error( 'bbss_stripe_not_configured', __( 'The WooCommerce Stripe plugin has no secret key for the current mode.', 'business-bloomer-stripe-subscriptions' ) );
		}

		$args = array(
			'method'  => $method,
			'timeout' => 30,
			'headers' => array(
				'Authorization'  => 'Bearer ' . $key,
				'Stripe-Version' => self::API_VERSION,
			),
		);
		if ( $idempotency_key ) {
			$args['headers']['Idempotency-Key'] = $idempotency_key;
		}
		if ( $body ) {
			$args['body'] = 'GET' === $method ? $body : http_build_query( $body, '', '&' );
		}

		$url = 'https://api.stripe.com/v1/' . ltrim( $endpoint, '/' );
		if ( 'GET' === $method && $body ) {
			$url = add_query_arg( $body, $url );
			unset( $args['body'] );
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code >= 400 ) {
			$message = isset( $data['error']['message'] ) ? $data['error']['message'] : __( 'Stripe request failed.', 'business-bloomer-stripe-subscriptions' );
			return new \WP_Error( 'bbss_stripe_error', $message, array( 'status' => $code ) );
		}

		return is_array( $data ) ? $data : array();
	}

	/**
	 * One Stripe product per WooCommerce product (or variation), created on
	 * first use and remembered in its meta. Prices are sent inline with each
	 * subscription, so no Stripe price objects need to be kept in sync.
	 *
	 * @param \WC_Product $product
	 * @return string|\WP_Error
	 */
	public static function product_id_for( \WC_Product $product ) {
		$meta_key = self::is_live_mode() ? '_bbss_stripe_product_live' : '_bbss_stripe_product_test';
		$existing = $product->get_meta( $meta_key );
		if ( $existing ) {
			return $existing;
		}

		$created = self::request(
			'POST',
			'products',
			array(
				'name'     => wp_strip_all_tags( $product->get_name() ),
				'metadata' => array( 'wc_product_id' => $product->get_id() ),
			),
			'bbss-product-' . $product->get_id() . '-' . ( self::is_live_mode() ? 'live' : 'test' )
		);
		if ( is_wp_error( $created ) ) {
			return $created;
		}

		$product->update_meta_data( $meta_key, $created['id'] );
		$product->save_meta_data();

		return $created['id'];
	}
}
