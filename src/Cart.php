<?php
/**
 * Product page choice, cart pricing and the checkout rules a renewal needs:
 * an account, a saved card, and the Stripe card gateway only.
 *
 * @package BBSS
 */

namespace BBSS;

defined( 'ABSPATH' ) || exit;

class Cart {

	public function register() {
		add_action( 'woocommerce_before_add_to_cart_button', array( $this, 'choice' ) );
		add_filter( 'woocommerce_add_cart_item_data', array( $this, 'add_item_data' ), 10, 2 );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'apply_discount' ), 20 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'show_item_data' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'order_item_meta' ), 10, 3 );

		add_filter( 'woocommerce_checkout_registration_required', array( $this, 'require_account' ) );
		add_filter( 'wc_stripe_force_save_payment_method', array( $this, 'force_save' ), 10, 2 );
		add_filter( 'woocommerce_available_payment_gateways', array( $this, 'only_stripe' ) );
		add_filter( 'wc_stripe_payment_request_supported_types', array( $this, 'no_express_in_cart' ) );
		add_filter( 'wc_stripe_hide_payment_request_on_product_page', array( $this, 'no_express_on_product' ), 10, 2 );
	}

	/**
	 * "Buy once" or "Subscribe and save" radios, for products set to choice.
	 */
	public function choice() {
		global $product;
		if ( ! $product instanceof \WC_Product || ! Product::is_subscription( $product ) ) {
			return;
		}
		$s = Product::settings( $product );
		if ( 'choice' !== $s['mode'] ) {
			return;
		}

		$period = Product::period_label( $s['interval'], $s['interval_count'] );
		$sub    = $s['discount'] > 0
			/* translators: 1: discount percent, 2: billing period like "every month". */
			? sprintf( __( 'Subscribe and save %1$s%%, billed %2$s', 'bb-stripe-subscriptions' ), wc_format_localized_decimal( $s['discount'] ), $period )
			/* translators: %s: billing period like "every month". */
			: sprintf( __( 'Subscribe, billed %s', 'bb-stripe-subscriptions' ), $period );

		if ( $product->is_type( 'simple' ) && '' !== $product->get_price() ) {
			$price = (float) wc_get_price_to_display( $product );
			$sub  .= ': ' . wc_price( $price * ( 1 - $s['discount'] / 100 ) );
			$once  = __( 'Buy once', 'bb-stripe-subscriptions' ) . ': ' . wc_price( $price );
		} else {
			$once = __( 'Buy once', 'bb-stripe-subscriptions' );
		}
		?>
		<div class="bbss-choice" style="margin:0 0 1em">
			<label style="display:block"><input type="radio" name="bbss_plan" value="once" checked> <?php echo wp_kses_post( $once ); ?></label>
			<label style="display:block"><input type="radio" name="bbss_plan" value="subscribe"> <?php echo wp_kses_post( $sub ); ?></label>
		</div>
		<?php
	}

	/**
	 * @param array $data
	 * @param int   $product_id
	 * @return array
	 */
	public function add_item_data( $data, $product_id ) {
		if ( ! Product::is_subscription( $product_id ) ) {
			return $data;
		}
		$s = Product::settings( $product_id );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- add to cart has no nonce in WooCommerce.
		$picked = isset( $_POST['bbss_plan'] ) ? sanitize_key( wp_unslash( $_POST['bbss_plan'] ) ) : '';
		if ( 'only' === $s['mode'] || 'subscribe' === $picked ) {
			$data['bbss'] = 1;
		}
		return $data;
	}

	/**
	 * Subscribe-and-save price for subscribed lines. Starts from the
	 * catalog price each time, so recalculating never stacks the discount.
	 *
	 * @param \WC_Cart $cart
	 */
	public function apply_discount( $cart ) {
		foreach ( $cart->get_cart() as $item ) {
			if ( empty( $item['bbss'] ) ) {
				continue;
			}
			$s = Product::settings( $item['data'] );
			if ( 'choice' !== $s['mode'] || $s['discount'] <= 0 ) {
				continue;
			}
			$fresh = wc_get_product( $item['data']->get_id() );
			if ( $fresh && '' !== $fresh->get_price() ) {
				$item['data']->set_price( (float) $fresh->get_price() * ( 1 - $s['discount'] / 100 ) );
			}
		}
	}

	/**
	 * @param array $rows
	 * @param array $item
	 * @return array
	 */
	public function show_item_data( $rows, $item ) {
		if ( empty( $item['bbss'] ) ) {
			return $rows;
		}
		$s      = Product::settings( $item['data'] );
		$rows[] = array(
			'key'   => __( 'Subscription', 'bb-stripe-subscriptions' ),
			'value' => ucfirst( Product::period_label( $s['interval'], $s['interval_count'] ) ),
		);
		return $rows;
	}

	/**
	 * @param \WC_Order_Item_Product $order_item
	 * @param string                 $key
	 * @param array                  $values
	 */
	public function order_item_meta( $order_item, $key, $values ) {
		if ( empty( $values['bbss'] ) ) {
			return;
		}
		$s = Product::settings( $values['data'] );
		$order_item->add_meta_data( '_bbss', 1, true );
		$order_item->add_meta_data( '_bbss_interval', $s['interval'], true );
		$order_item->add_meta_data( '_bbss_interval_count', $s['interval_count'], true );
		$order_item->add_meta_data( __( 'Subscription', 'bb-stripe-subscriptions' ), ucfirst( Product::period_label( $s['interval'], $s['interval_count'] ) ), true );
	}

	/**
	 * @return bool
	 */
	public static function cart_has_subscription() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return false;
		}
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( ! empty( $item['bbss'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param \WC_Order $order
	 * @return bool
	 */
	public static function order_has_subscription( $order ) {
		foreach ( $order->get_items() as $item ) {
			if ( $item->get_meta( '_bbss' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The Stripe plugin only saves a card for a logged-in customer, and a
	 * renewal needs a saved card, so a subscription needs an account.
	 *
	 * @param bool $required
	 * @return bool
	 */
	public function require_account( $required ) {
		return $required || self::cart_has_subscription();
	}

	/**
	 * @param bool     $force
	 * @param int|null $order_id
	 * @return bool
	 */
	public function force_save( $force, $order_id = null ) {
		if ( $force || 'manual' === Settings::mode() ) {
			return $force;
		}
		$order = $order_id ? wc_get_order( $order_id ) : null;
		return $order ? self::order_has_subscription( $order ) : self::cart_has_subscription();
	}

	/**
	 * Renewals are charged by Stripe, so a subscription can only be paid
	 * with the Stripe card gateway.
	 *
	 * @param array $gateways
	 * @return array
	 */
	public function only_stripe( $gateways ) {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return $gateways;
		}
		if ( 'manual' === Settings::mode() || ! self::cart_has_subscription() ) {
			return $gateways;
		}
		return array_intersect_key( $gateways, array( 'stripe' => true ) );
	}

	/**
	 * Express buttons (Apple Pay, Google Pay, Link) skip the card saving
	 * a renewal needs, so they are hidden for subscriptions.
	 *
	 * @param array $types
	 * @return array
	 */
	public function no_express_in_cart( $types ) {
		return 'automatic' === Settings::mode() && self::cart_has_subscription() ? array() : $types;
	}

	/**
	 * @param bool          $hide
	 * @param \WP_Post|null $post
	 * @return bool
	 */
	public function no_express_on_product( $hide, $post = null ) {
		if ( $hide || 'manual' === Settings::mode() ) {
			return $hide;
		}
		$id = $post ? $post->ID : get_the_ID();
		return $id && Product::is_subscription( $id );
	}
}
