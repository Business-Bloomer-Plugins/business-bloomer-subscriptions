<?php
/**
 * Product settings: a "Subscription" checkbox (simple products, or each
 * variation) and a billing period dropdown next to the price.
 *
 * @package BBSS
 */

namespace BBSS;

defined( 'ABSPATH' ) || exit;

class Product {

	public function register() {
		add_filter( 'product_type_options', array( $this, 'checkbox' ) );
		add_action( 'woocommerce_product_options_pricing', array( $this, 'fields' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save' ) );
		add_action( 'woocommerce_variation_options', array( $this, 'variation_checkbox' ), 10, 3 );
		add_action( 'woocommerce_variation_options_pricing', array( $this, 'variation_fields' ), 10, 3 );
		add_action( 'woocommerce_admin_process_variation_object', array( $this, 'save_variation' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'script' ) );
		add_filter( 'woocommerce_get_price_html', array( $this, 'price_html' ), 10, 2 );
	}

	/**
	 * @return array
	 */
	public static function periods() {
		/**
		 * Billing periods in the product dropdown. Add one here and map it
		 * to a Stripe interval with the bbss_period_settings filter.
		 *
		 * @since 1.0.0
		 * @param array $periods Key => label.
		 */
		return (array) apply_filters(
			'bbss_periods',
			array(
			'day'     => __( 'Daily', 'business-bloomer-stripe-subscriptions' ),
			'week'    => __( 'Weekly', 'business-bloomer-stripe-subscriptions' ),
			'month'   => __( 'Monthly', 'business-bloomer-stripe-subscriptions' ),
			'quarter' => __( 'Every 3 months', 'business-bloomer-stripe-subscriptions' ),
			'year'    => __( 'Yearly', 'business-bloomer-stripe-subscriptions' ),
			)
		);
	}

	/**
	 * Simple products: a checkbox next to Virtual and Downloadable.
	 * Variations get their own checkbox instead.
	 *
	 * @param array $options
	 * @return array
	 */
	public function checkbox( $options ) {
		$options['bbss_subscription'] = array(
			'id'            => '_bbss_subscription',
			'wrapper_class' => 'show_if_simple',
			'label'         => __( 'Subscription', 'business-bloomer-stripe-subscriptions' ),
			'description'   => __( 'Charge this product again on a schedule.', 'business-bloomer-stripe-subscriptions' ),
			'default'       => 'no',
		);
		return $options;
	}

	/**
	 * Billing period dropdown under the simple product price.
	 */
	public function fields() {
		global $product_object;
		woocommerce_wp_select(
			array(
				'id'            => '_bbss_interval',
				'label'         => __( 'Billing period', 'business-bloomer-stripe-subscriptions' ),
				'value'         => self::period( $product_object ),
				'options'       => self::periods(),
				'wrapper_class' => 'bbss-period-field show_if_simple',
			)
		);

		/**
		 * After the billing period field of a simple product.
		 *
		 * @since 1.0.0
		 * @param \WC_Product $product_object Product being edited.
		 */
		do_action( 'bbss_product_fields', $product_object );
	}

	/**
	 * @param int      $loop
	 * @param array    $data
	 * @param \WP_Post $variation
	 */
	public function variation_checkbox( $loop, $data, $variation ) {
		printf(
			'<label class="tips" data-tip="%1$s">%2$s <input type="checkbox" class="checkbox bbss-variation-toggle" name="bbss_subscription[%3$d]" %4$s /></label>',
			esc_attr__( 'Charge this variation again on a schedule.', 'business-bloomer-stripe-subscriptions' ),
			esc_html__( 'Subscription', 'business-bloomer-stripe-subscriptions' ),
			(int) $loop,
			checked( 'yes', get_post_meta( $variation->ID, '_bbss_subscription', true ), false )
		);
	}

	/**
	 * Billing period dropdown next to the variation prices.
	 *
	 * @param int      $loop
	 * @param array    $data
	 * @param \WP_Post $variation
	 */
	public function variation_fields( $loop, $data, $variation ) {
		woocommerce_wp_select(
			array(
				'id'            => 'bbss_interval_' . (int) $loop,
				'name'          => 'bbss_interval[' . (int) $loop . ']',
				'label'         => __( 'Billing period', 'business-bloomer-stripe-subscriptions' ),
				'value'         => self::period( $variation->ID ),
				'options'       => self::periods(),
				'wrapper_class' => 'bbss-period-field form-row form-row-full',
			)
		);

		/**
		 * After the billing period field of a variation.
		 *
		 * @since 1.0.0
		 * @param int      $loop      Variation loop index, for field names.
		 * @param \WP_Post $variation Variation post.
		 */
		do_action( 'bbss_variation_fields', $loop, $variation );
	}

	/**
	 * Shows the dropdown only while its Subscription box is ticked, for
	 * variations loaded later too.
	 */
	public function script() {
		$screen = get_current_screen();
		if ( ! $screen || 'product' !== $screen->id ) {
			return;
		}
		$js = <<<'JS'
jQuery( function ( $ ) {
	function bbssToggle() {
		$( '#woocommerce-product-data .bbss-period-field' ).each( function () {
			var row       = $( this );
			var variation = row.closest( '.woocommerce_variation' );
			row.toggle( variation.length ? variation.find( '.bbss-variation-toggle' ).is( ':checked' ) : $( '#_bbss_subscription' ).is( ':checked' ) );
		} );
	}
	$( document.body ).on( 'change', '#_bbss_subscription, .bbss-variation-toggle', bbssToggle );
	$( '#woocommerce-product-data' ).on( 'woocommerce_variations_loaded woocommerce_variations_added', bbssToggle );
	bbssToggle();
} );
JS;
		wp_enqueue_script( 'jquery' );
		wp_add_inline_script( 'jquery', $js );
	}

	/**
	 * @param \WC_Product $product
	 * @param bool        $on
	 * @param string      $interval
	 */
	public static function store( $product, $on, $interval ) {
		$interval = sanitize_key( $interval );
		$product->update_meta_data( '_bbss_subscription', $on ? 'yes' : 'no' );
		$product->update_meta_data( '_bbss_interval', isset( self::periods()[ $interval ] ) ? $interval : 'month' );

		/**
		 * A simple product or variation's subscription settings were saved
		 * (before the product itself is saved).
		 *
		 * @since 1.0.0
		 * @param \WC_Product $product Product or variation.
		 * @param bool        $on      Subscription box ticked.
		 */
		do_action( 'bbss_product_saved', $product, $on );
	}

	/**
	 * @param \WC_Product $product
	 */
	public function save( $product ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the product form nonce before this hook.
		self::store( $product, isset( $_POST['_bbss_subscription'] ), isset( $_POST['_bbss_interval'] ) ? sanitize_text_field( wp_unslash( $_POST['_bbss_interval'] ) ) : '' );
		// phpcs:enable
	}

	/**
	 * @param \WC_Product_Variation $variation
	 * @param int                   $i Loop index.
	 */
	public function save_variation( $variation, $i ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the variations nonce before this hook.
		self::store( $variation, isset( $_POST['bbss_subscription'][ $i ] ), isset( $_POST['bbss_interval'][ $i ] ) ? sanitize_text_field( wp_unslash( $_POST['bbss_interval'][ $i ] ) ) : '' );
		// phpcs:enable
	}

	/**
	 * @param \WC_Product|int $product A simple product or a variation.
	 * @return \WC_Product|null
	 */
	private static function settings_product( $product ) {
		$product = is_numeric( $product ) ? wc_get_product( $product ) : $product;
		return $product instanceof \WC_Product ? $product : null;
	}

	/**
	 * Settings live on the simple product or on each variation; a variable
	 * parent is never a subscription itself.
	 *
	 * @param \WC_Product|int $product
	 * @return bool
	 */
	public static function is_subscription( $product ) {
		$source = self::settings_product( $product );
		$is = $source && ! $source->is_type( 'variable' ) && 'yes' === $source->get_meta( '_bbss_subscription' );

		/**
		 * Whether a product or variation is sold as a subscription.
		 *
		 * @since 1.0.0
		 * @param bool             $is      Subscription or not.
		 * @param \WC_Product|null $product Product or variation.
		 */
		return (bool) apply_filters( 'bbss_is_subscription', $is, $source );
	}

	/**
	 * The billing period picked for a product, one of the periods() keys.
	 *
	 * @param \WC_Product|int $product
	 * @return string
	 */
	public static function period( $product ) {
		$source = self::settings_product( $product );
		$period = $source ? (string) $source->get_meta( '_bbss_interval' ) : '';
		return isset( self::periods()[ $period ] ) ? $period : 'month';
	}

	/**
	 * The period as Stripe takes it: a quarter is 3 months.
	 *
	 * @param \WC_Product|int $product
	 * @return array{interval:string,interval_count:int}
	 */
	public static function settings( $product ) {
		$period = self::period( $product );

		/**
		 * A billing period as Stripe takes it. Stripe intervals are day,
		 * week, month and year, with a count (up to 3 years in total).
		 *
		 * @since 1.0.0
		 * @param array           $settings interval and interval_count.
		 * @param string          $period   Key from bbss_periods.
		 * @param \WC_Product|int $product  Product or variation.
		 */
		return (array) apply_filters(
			'bbss_period_settings',
			array(
				'interval'       => 'quarter' === $period ? 'month' : $period,
				'interval_count' => 'quarter' === $period ? 3 : 1,
			),
			$period,
			$product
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
		if ( 1 === $count ) {
			$single = array(
				'day'   => __( 'every day', 'business-bloomer-stripe-subscriptions' ),
				'week'  => __( 'every week', 'business-bloomer-stripe-subscriptions' ),
				'month' => __( 'every month', 'business-bloomer-stripe-subscriptions' ),
				'year'  => __( 'every year', 'business-bloomer-stripe-subscriptions' ),
			);
			return $single[ $interval ] ?? $single['month'];
		}
		$names = array(
			/* translators: %d: number of days, 2 or more. */
			'day'   => _n( 'every %d day', 'every %d days', $count, 'business-bloomer-stripe-subscriptions' ),
			/* translators: %d: number of weeks, 2 or more. */
			'week'  => _n( 'every %d week', 'every %d weeks', $count, 'business-bloomer-stripe-subscriptions' ),
			/* translators: %d: number of months, 2 or more. */
			'month' => _n( 'every %d month', 'every %d months', $count, 'business-bloomer-stripe-subscriptions' ),
			/* translators: %d: number of years, 2 or more. */
			'year'  => _n( 'every %d year', 'every %d years', $count, 'business-bloomer-stripe-subscriptions' ),
		);
		return sprintf( $names[ $interval ] ?? $names['month'], $count );
	}

	/**
	 * "$9.00 every month".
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
		return $html . ' <span class="bbss-period">' . esc_html( self::period_label( $s['interval'], $s['interval_count'] ) ) . '</span>';
	}
}
