<?php
/**
 * WooCommerce > Settings > Products > Subscriptions.
 *
 * @package BBSS
 */

namespace BBSS;

defined( 'ABSPATH' ) || exit;

class Settings {

	public function register() {
		add_filter( 'woocommerce_get_sections_products', array( $this, 'section' ) );
		add_filter( 'woocommerce_get_settings_products', array( $this, 'fields' ), 10, 2 );
	}

	/**
	 * automatic: Stripe charges the saved card.
	 * manual: a pending renewal order is emailed and paid by the customer.
	 *
	 * @return string
	 */
	public static function mode() {
		return 'manual' === get_option( 'bbss_renewal_mode', 'automatic' ) ? 'manual' : 'automatic';
	}

	/**
	 * Days a manual renewal order stays payable before the subscription ends.
	 *
	 * @return int
	 */
	public static function grace_days() {
		return max( 1, (int) get_option( 'bbss_grace_days', 7 ) );
	}

	/**
	 * @return string
	 */
	public static function url() {
		return admin_url( 'admin.php?page=wc-settings&tab=products&section=bbss' );
	}

	/**
	 * @param array $sections
	 * @return array
	 */
	public function section( $sections ) {
		$sections['bbss'] = __( 'Subscriptions', 'business-bloomer-stripe-subscriptions' );
		return $sections;
	}

	/**
	 * @param array  $settings
	 * @param string $section
	 * @return array
	 */
	public function fields( $settings, $section ) {
		if ( 'bbss' !== $section ) {
			return $settings;
		}
		$fields = array(
			array(
				'title' => __( 'Subscriptions', 'business-bloomer-stripe-subscriptions' ),
				'type'  => 'title',
				'desc'  => __( 'Applies to new subscriptions. Existing ones keep the way they were started.', 'business-bloomer-stripe-subscriptions' ),
				'id'    => 'bbss_options',
			),
			array(
				'title'    => __( 'Renewals', 'business-bloomer-stripe-subscriptions' ),
				'id'       => 'bbss_renewal_mode',
				'type'     => 'radio',
				'default'  => 'automatic',
				'options'  => array(
					'automatic' => __( 'Automatic: Stripe charges the saved card and a paid renewal order is created (Stripe card payments only)', 'business-bloomer-stripe-subscriptions' ),
					'manual'    => __( 'Manual: a pending renewal order is created and the customer gets an email with a link to pay it (any payment method)', 'business-bloomer-stripe-subscriptions' ),
				),
				'autoload' => true,
			),
			array(
				'title'             => __( 'Days to pay a manual renewal', 'business-bloomer-stripe-subscriptions' ),
				'desc'              => __( 'If the renewal order is still unpaid after this many days, the subscription ends and the order is cancelled.', 'business-bloomer-stripe-subscriptions' ),
				'id'                => 'bbss_grace_days',
				'type'              => 'number',
				'default'           => '7',
				'custom_attributes' => array(
					'min'  => '1',
					'max'  => '60',
					'step' => '1',
				),
			),
		);

		/**
		 * Fields on WooCommerce > Settings > Products > Subscriptions,
		 * before the section end.
		 *
		 * @since 1.0.0
		 * @param array $fields WooCommerce settings fields.
		 */
		$fields   = (array) apply_filters( 'bbss_settings_fields', $fields );
		$fields[] = array(
			'type' => 'sectionend',
			'id'   => 'bbss_options',
		);
		return $fields;
	}
}
