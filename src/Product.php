<?php
/**
 * Product settings: a "Subscription" checkbox next to Virtual/Downloadable,
 * plus billing period and an optional "subscribe and save" choice.
 * Variations follow their parent's settings and keep their own price.
 *
 * @package BBSS
 */

namespace BBSS;

defined( 'ABSPATH' ) || exit;

class Product {

	public function register() {
		add_filter( 'product_type_options', array( $this, 'checkbox' ) );
		add_action( 'woocommerce_product_options_general_product_data', array( $this, 'fields' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save' ) );
		add_filter( 'woocommerce_get_price_html', array( $this, 'price_html' ), 10, 2 );
	}

	/**
	 * @param array $options
	 * @return array
	 */
	public function checkbox( $options ) {
		$options['bbss_subscription'] = array(
			'id'            => '_bbss_subscription',
			'wrapper_class' => 'show_if_simple show_if_variable',
			'label'         => __( 'Subscription', 'bb-stripe-subscriptions' ),
			'description'   => __( 'Charge this product again on a schedule, through Stripe.', 'bb-stripe-subscriptions' ),
			'default'       => 'no',
		);
		return $options;
	}

	public function fields() {
		echo '<div class="options_group bbss-fields show_if_simple show_if_variable">';

		woocommerce_wp_select(
			array(
				'id'      => '_bbss_mode',
				'label'   => __( 'Customers can', 'bb-stripe-subscriptions' ),
				'options' => array(
					'only'   => __( 'Only subscribe', 'bb-stripe-subscriptions' ),
					'choice' => __( 'Buy once or subscribe', 'bb-stripe-subscriptions' ),
				),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'                => '_bbss_discount',
				'label'             => __( 'Subscribe and save (%)', 'bb-stripe-subscriptions' ),
				'description'       => __( 'Discount on every payment for subscribers. Leave empty for none.', 'bb-stripe-subscriptions' ),
				'desc_tip'          => true,
				'type'              => 'number',
				'custom_attributes' => array(
					'min'  => '0',
					'max'  => '90',
					'step' => '1',
				),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'                => '_bbss_interval_count',
				'label'             => __( 'Bill every', 'bb-stripe-subscriptions' ),
				'type'              => 'number',
				'value'             => max( 1, (int) get_post_meta( get_the_ID(), '_bbss_interval_count', true ) ),
				'custom_attributes' => array(
					'min'  => '1',
					'max'  => '12',
					'step' => '1',
				),
			)
		);

		woocommerce_wp_select(
			array(
				'id'      => '_bbss_interval',
				'label'   => __( 'Period', 'bb-stripe-subscriptions' ),
				'value'   => get_post_meta( get_the_ID(), '_bbss_interval', true ) ? get_post_meta( get_the_ID(), '_bbss_interval', true ) : 'month',
				'options' => array(
					'day'   => __( 'Day(s), for testing', 'bb-stripe-subscriptions' ),
					'week'  => __( 'Week(s)', 'bb-stripe-subscriptions' ),
					'month' => __( 'Month(s)', 'bb-stripe-subscriptions' ),
					'year'  => __( 'Year(s)', 'bb-stripe-subscriptions' ),
				),
			)
		);

		echo '</div>';
		?>
		<script>
		jQuery( function ( $ ) {
			function bbssToggle() {
				var on = $( '#_bbss_subscription' ).is( ':checked' );
				$( '.bbss-fields' ).toggle( on );
				$( '._bbss_discount_field' ).toggle( on && 'choice' === $( '#_bbss_mode' ).val() );
			}
			$( document.body ).on( 'change', '#_bbss_subscription, #_bbss_mode', bbssToggle );
			$( document.body ).on( 'woocommerce-product-type-change', bbssToggle );
			bbssToggle();
		} );
		</script>
		<?php
	}

	/**
	 * @param \WC_Product $product
	 */
	public function save( $product ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the product form nonce before this hook.
		$product->update_meta_data( '_bbss_subscription', isset( $_POST['_bbss_subscription'] ) ? 'yes' : 'no' );
		$mode = isset( $_POST['_bbss_mode'] ) ? sanitize_key( wp_unslash( $_POST['_bbss_mode'] ) ) : 'only';
		$product->update_meta_data( '_bbss_mode', 'choice' === $mode ? 'choice' : 'only' );
		$interval = isset( $_POST['_bbss_interval'] ) ? sanitize_key( wp_unslash( $_POST['_bbss_interval'] ) ) : 'month';
		$product->update_meta_data( '_bbss_interval', in_array( $interval, array( 'day', 'week', 'month', 'year' ), true ) ? $interval : 'month' );
		$count = isset( $_POST['_bbss_interval_count'] ) ? absint( $_POST['_bbss_interval_count'] ) : 1;
		$product->update_meta_data( '_bbss_interval_count', min( 12, max( 1, $count ) ) );
		$discount = isset( $_POST['_bbss_discount'] ) ? (float) wp_unslash( $_POST['_bbss_discount'] ) : 0;
		$product->update_meta_data( '_bbss_discount', $discount > 0 ? min( 90, $discount ) : '' );
		// phpcs:enable
	}

	/**
	 * The product that holds the settings: the parent for a variation.
	 *
	 * @param \WC_Product|int $product
	 * @return \WC_Product|null
	 */
	private static function settings_product( $product ) {
		$product = is_numeric( $product ) ? wc_get_product( $product ) : $product;
		if ( ! $product instanceof \WC_Product ) {
			return null;
		}
		return $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : $product;
	}

	/**
	 * @param \WC_Product|int $product
	 * @return bool
	 */
	public static function is_subscription( $product ) {
		$source = self::settings_product( $product );
		return $source && 'yes' === $source->get_meta( '_bbss_subscription' );
	}

	/**
	 * @param \WC_Product|int $product
	 * @return array{mode:string,interval:string,interval_count:int,discount:float}
	 */
	public static function settings( $product ) {
		$source   = self::settings_product( $product );
		$interval = $source ? (string) $source->get_meta( '_bbss_interval' ) : '';
		$interval = $interval ? $interval : 'month';
		$count    = $source ? max( 1, (int) $source->get_meta( '_bbss_interval_count' ) ) : 1;
		// Stripe bills at most once a year.
		if ( 'year' === $interval ) {
			$count = 1;
		}
		return array(
			'mode'           => $source && 'choice' === $source->get_meta( '_bbss_mode' ) ? 'choice' : 'only',
			'interval'       => $interval,
			'interval_count' => $count,
			'discount'       => $source ? (float) $source->get_meta( '_bbss_discount' ) : 0.0,
		);
	}

	/**
	 * "every month", "every 3 months".
	 *
	 * @param string $interval
	 * @param int    $count
	 * @return string
	 */
	public static function period_label( $interval, $count = 1 ) {
		$count = max( 1, (int) $count );
		$names = array(
			/* translators: %d: number of days. */
			'day'   => _n( 'every day', 'every %d days', $count, 'bb-stripe-subscriptions' ),
			/* translators: %d: number of weeks. */
			'week'  => _n( 'every week', 'every %d weeks', $count, 'bb-stripe-subscriptions' ),
			/* translators: %d: number of months. */
			'month' => _n( 'every month', 'every %d months', $count, 'bb-stripe-subscriptions' ),
			/* translators: %d: number of years. */
			'year'  => _n( 'every year', 'every %d years', $count, 'bb-stripe-subscriptions' ),
		);
		return sprintf( $names[ $interval ] ?? $names['month'], $count );
	}

	/**
	 * "$9.00 every month" for subscribe-only products. Products with a
	 * choice keep their normal price; the choice itself shows the rest.
	 *
	 * @param string      $html
	 * @param \WC_Product $product
	 * @return string
	 */
	public function price_html( $html, $product ) {
		if ( ! $html || ! self::is_subscription( $product ) ) {
			return $html;
		}
		$s = self::settings( $product );
		if ( 'only' !== $s['mode'] ) {
			return $html;
		}
		return $html . ' <span class="bbss-period">' . esc_html( self::period_label( $s['interval'], $s['interval_count'] ) ) . '</span>';
	}
}
