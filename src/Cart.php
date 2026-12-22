<?php
/**
 * Cart line data and the checkout rules a renewal needs:
 * an account, a saved card, and the Stripe card gateway only.
 *
 * @package BBSS
 */

namespace BBSS;

defined( 'ABSPATH' ) || exit;

class Cart {

	public function register() {
		add_filter( 'woocommerce_add_cart_item_data', array( $this, 'add_item_data' ), 10, 3 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'show_item_data' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'order_item_meta' ), 10, 3 );

		add_filter( 'woocommerce_checkout_registration_required', array( $this, 'require_account' ) );
		add_filter( 'woocommerce_checkout_registration_enabled', array( $this, 'require_account' ) );
		add_filter( 'wc_stripe_force_save_payment_method', array( $this, 'force_save' ), 10, 2 );
		add_filter( 'wc_stripe_is_adaptive_pricing_supported', array( $this, 'no_adaptive_pricing' ) );
		add_filter( 'woocommerce_available_payment_gateways', array( $this, 'only_stripe' ) );
		add_filter( 'wc_stripe_payment_request_supported_types', array( $this, 'no_express_in_cart' ) );
		add_filter( 'wc_stripe_hide_payment_request_on_product_page', array( $this, 'no_express_on_product' ), 10, 2 );
	}

	/**
	 * @param array $data
	 * @param int   $product_id
	 * @param int   $variation_id
	 * @return array
	 */
	public function add_item_data( $data, $product_id, $variation_id = 0 ) {
		$id = $variation_id ? $variation_id : $product_id;
		if ( ! Product::is_subscription( $id ) ) {
			return $data;
		}
		$data['bbss'] = 1;
		return $data;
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
			'key'   => __( 'Subscription', 'business-bloomer-stripe-subscriptions' ),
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
		$order_item->add_meta_data( __( 'Subscription', 'business-bloomer-stripe-subscriptions' ), ucfirst( Product::period_label( $s['interval'], $s['interval_count'] ) ), true );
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
	 * renewal needs a saved card, so a subscription needs an account. Used
	 * for both "required" and "enabled": a store that has signup at
	 * checkout turned off would otherwise tell guests to log in first.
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
	 * Adaptive Pricing (pay in the shopper's own currency) pays through a
	 * Stripe Checkout Session, which never saves the card. The Stripe plugin
	 * turns it off for WooCommerce Subscriptions; do the same here.
	 *
	 * @param bool $supported
	 * @return bool
	 */
	public function no_adaptive_pricing( $supported ) {
		return $supported && ( 'manual' === Settings::mode() || ! self::cart_has_subscription() );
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
		$product = wc_get_product( $post ? $post->ID : get_the_ID() );
		if ( ! $product ) {
			return false;
		}
		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $child ) {
				if ( Product::is_subscription( $child ) ) {
					return true;
				}
			}
			return false;
		}
		return Product::is_subscription( $product );
	}
}
