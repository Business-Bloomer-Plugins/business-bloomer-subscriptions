<?php
/**
 * After the first payment: one Stripe subscription per subscribed line,
 * using the card the Stripe plugin just saved. Stripe charges from the next
 * period on; each paid invoice becomes a paid WooCommerce renewal order.
 *
 * @package BBSS
 */

namespace BBSS;

defined( 'ABSPATH' ) || exit;

class Orders {

	public function register() {
		add_action( 'woocommerce_payment_complete', array( $this, 'start' ) );
		add_action( 'woocommerce_order_status_processing', array( $this, 'start' ) );
		add_action( 'woocommerce_order_status_completed', array( $this, 'start' ) );
		// Stores still on posts storage ignore meta_query in wc_get_orders()
		// (HPOS supports it), so pass it through to WP_Query there.
		add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', array( $this, 'cpt_meta_query' ), 10, 2 );
	}

	/**
	 * @param array $query      WP_Query args.
	 * @param array $query_vars wc_get_orders() args.
	 * @return array
	 */
	public function cpt_meta_query( $query, $query_vars ) {
		if ( ! empty( $query_vars['bbss_meta'] ) ) {
			$query['meta_query'][] = $query_vars['bbss_meta']; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		}
		return $query;
	}

	/**
	 * Order ids with a meta value, on HPOS and posts storage alike.
	 *
	 * @param string $key
	 * @param string $value
	 * @param int    $limit
	 * @return int[]
	 */
	public static function ids_by_meta( $key, $value, $limit = 50 ) {
		$meta = array(
			'key'   => $key,
			'value' => (string) $value,
		);
		return wc_get_orders(
			array(
				'limit'      => $limit,
				'return'     => 'ids',
				'type'       => 'shop_order',
				'meta_query' => array( $meta ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'bbss_meta'  => $meta,
			)
		);
	}

	/**
	 * @param int $order_id
	 */
	public function start( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->get_meta( '_bbss_subscription' ) || $order->get_meta( '_bbss_started' ) ) {
			return;
		}
		if ( ! Cart::order_has_subscription( $order ) ) {
			return;
		}
		// Mark first, so the several hooks that fire on one payment never
		// start the same subscription twice.
		$order->update_meta_data( '_bbss_started', time() );
		$order->save_meta_data();

		if ( 'manual' === Settings::mode() ) {
			foreach ( $order->get_items() as $item ) {
				if ( $item->get_meta( '_bbss' ) ) {
					Manual::start_item( $order, $item );
				}
			}
			return;
		}

		$intent_id = $order->get_meta( '_stripe_intent_id' );
		if ( ! $intent_id ) {
			$this->note( $order, __( 'it was not paid with Stripe, so there is no saved card to charge.', 'business-bloomer-stripe-subscriptions' ) );
			return;
		}
		$intent = Stripe::request( 'GET', 'payment_intents/' . rawurlencode( $intent_id ) );
		if ( is_wp_error( $intent ) || empty( $intent['customer'] ) || empty( $intent['payment_method'] ) ) {
			$this->note( $order, is_wp_error( $intent ) ? $intent->get_error_message() : __( 'the payment has no saved card.', 'business-bloomer-stripe-subscriptions' ) );
			return;
		}

		// The card must sit on the customer to be charged again. Attaching
		// one that is already attached is harmless.
		$attached = Stripe::request( 'POST', 'payment_methods/' . rawurlencode( $intent['payment_method'] ) . '/attach', array( 'customer' => $intent['customer'] ) );
		if ( is_wp_error( $attached ) && false === stripos( $attached->get_error_message(), 'already' ) ) {
			$this->note( $order, $attached->get_error_message() );
			return;
		}

		foreach ( $order->get_items() as $item ) {
			if ( $item->get_meta( '_bbss' ) ) {
				$this->start_item( $order, $item, $intent['customer'], $intent['payment_method'] );
			}
		}
	}

	/**
	 * @param \WC_Order              $order
	 * @param \WC_Order_Item_Product $item
	 * @param string                 $customer
	 * @param string                 $payment_method
	 */
	private function start_item( $order, $item, $customer, $payment_method ) {
		$product = $item->get_product();
		if ( ! $product ) {
			$this->note( $order, __( 'the product no longer exists.', 'business-bloomer-stripe-subscriptions' ) );
			return;
		}
		$stripe_product = Stripe::product_id_for( $product );
		if ( is_wp_error( $stripe_product ) ) {
			$this->note( $order, $stripe_product->get_error_message() );
			return;
		}

		$qty      = max( 1, (int) $item->get_quantity() );
		$unit     = (int) round( ( (float) $item->get_subtotal() + (float) $item->get_subtotal_tax() ) * 100 / $qty );
		$interval = (string) $item->get_meta( '_bbss_interval' );
		$count    = max( 1, (int) $item->get_meta( '_bbss_interval_count' ) );
		$currency = strtolower( $order->get_currency() );
		// The first period is already paid by this order, so Stripe's first
		// charge is one period from now.
		$next = strtotime( '+' . $count . ' ' . $interval );

		$args = array(
			'customer'               => $customer,
			'default_payment_method' => $payment_method,
			'items'                  => array(
				array(
					'quantity'   => $qty,
					'price_data' => array(
						'currency'    => $currency,
						'product'     => $stripe_product,
						'unit_amount' => $unit,
						'recurring'   => array(
							'interval'       => $interval,
							'interval_count' => $count,
						),
					),
				),
			),
			'trial_end'              => $next,
			'proration_behavior'     => 'none',
			'metadata'               => array(
				'wc_order_id' => $order->get_id(),
				'wc_item_id'  => $item->get_id(),
				'site'        => home_url(),
			),
		);

		/**
		 * The request that creates the Stripe subscription after the first
		 * order is paid. Add a trial, coupons, add_invoice_items, metadata
		 * and so on. See Stripe's "Create a subscription" API.
		 *
		 * @since 1.0.0
		 * @param array          $args  Stripe API parameters.
		 * @param \WC_Order      $order First order.
		 * @param \WC_Order_Item $item  The subscription line.
		 */
		$args = (array) apply_filters( 'bbss_stripe_subscription_args', $args, $order, $item );

		$stripe_sub = Stripe::request( 'POST', 'subscriptions', $args, 'bbss-sub-' . $item->get_id() );
		if ( is_wp_error( $stripe_sub ) ) {
			$this->note( $order, $stripe_sub->get_error_message() );
			return;
		}
		// The args may have been filtered, so take the first charge date from Stripe.
		$next = ! empty( $stripe_sub['trial_end'] ) ? (int) $stripe_sub['trial_end'] : (int) ( $stripe_sub['current_period_end'] ?? $next );

		$id = Subscriptions::create(
			array(
				'title'          => $item->get_name(),
				'user_id'        => $order->get_customer_id(),
				'mode'           => 'automatic',
				'stripe_id'      => $stripe_sub['id'],
				'customer'       => $customer,
				'order_id'       => $order->get_id(),
				'item_id'        => $item->get_id(),
				'product_id'     => $item->get_product_id(),
				'variation_id'   => $item->get_variation_id(),
				'quantity'       => $qty,
				'unit_amount'    => $unit,
				'currency'       => $currency,
				'interval'       => $interval,
				'interval_count' => $count,
			)
		);
		Subscriptions::sync( $id, $stripe_sub );

		$order->add_order_note(
			sprintf(
				/* translators: 1: subscription edit link, 2: date of the next charge. */
				__( 'Subscription %1$s started. Stripe charges the next payment on %2$s.', 'business-bloomer-stripe-subscriptions' ),
				'<a href="' . esc_url( get_edit_post_link( $id, 'url' ) ) . '">#' . $id . '</a>',
				wp_date( get_option( 'date_format' ), $next )
			)
		);

		/**
		 * A subscription was created after its first payment.
		 *
		 * @param int       $id    Subscription post id.
		 * @param \WC_Order $order First order.
		 */
		do_action( 'bbss_subscription_started', $id, $order );
	}

	/**
	 * A subscribed line without a Stripe subscription will not renew, so
	 * say so loudly on the order.
	 *
	 * @param \WC_Order $order
	 * @param string    $reason
	 */
	private function note( $order, $reason ) {
		/* translators: %s: why the subscription could not start. */
		$order->add_order_note( sprintf( __( 'Subscription NOT started, this order will not renew: %s', 'business-bloomer-stripe-subscriptions' ), $reason ) );
	}

	/**
	 * Turns a paid Stripe invoice into a paid WooCommerce renewal order,
	 * once per invoice.
	 *
	 * @param array $sub     Local subscription.
	 * @param array $invoice Stripe invoice.
	 * @return int Renewal order id, 0 if skipped.
	 */
	public static function create_renewal( array $sub, array $invoice ) {
		if ( self::ids_by_meta( '_bbss_invoice', $invoice['id'], 1 ) ) {
			return 0;
		}

		$order = self::build_renewal_order( $sub );
		if ( ! $order ) {
			return 0;
		}
		$parent = wc_get_order( $sub['order_id'] );

		$order->set_payment_method( 'stripe' );
		$order->set_payment_method_title( $parent->get_payment_method_title() );
		$order->update_meta_data( '_bbss_invoice', $invoice['id'] );
		// Lets the Stripe plugin refund this renewal from the order screen.
		if ( ! empty( $invoice['payment_intent'] ) ) {
			$order->update_meta_data( '_stripe_intent_id', $invoice['payment_intent'] );
		}
		$order->update_meta_data( '_stripe_customer_id', $sub['customer'] );
		$order->save();

		$paid = (int) ( $invoice['amount_paid'] ?? 0 );
		if ( abs( (int) round( (float) $order->get_total() * 100 ) - $paid ) > 1 ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: amount Stripe charged. */
					__( 'Note: Stripe charged %s, which differs from this order total (tax rates or prices may have changed).', 'business-bloomer-stripe-subscriptions' ),
					wc_price( $paid / 100, array( 'currency' => $order->get_currency() ) )
				)
			);
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1: subscription link, 2: Stripe invoice id. */
				__( 'Renewal for subscription %1$s, charged by Stripe (invoice %2$s).', 'business-bloomer-stripe-subscriptions' ),
				'<a href="' . esc_url( get_edit_post_link( $sub['id'], 'url' ) ) . '">#' . $sub['id'] . '</a>',
				esc_html( $invoice['id'] )
			)
		);
		$order->payment_complete( (string) ( $invoice['charge'] ?? '' ) );

		/**
		 * A renewal was paid and its order created.
		 *
		 * @param int       $sub_id Subscription post id.
		 * @param \WC_Order $order  Renewal order.
		 * @param array     $invoice Stripe invoice.
		 */
		do_action( 'bbss_renewal_paid', $sub['id'], $order, $invoice );

		return $order->get_id();
	}

	/**
	 * A new renewal order copying the subscribed line from the first order:
	 * same customer, addresses, product, quantity, price and tax.
	 *
	 * @param array $sub Local subscription.
	 * @return \WC_Order|null Unsaved changes are saved; status is pending.
	 */
	public static function build_renewal_order( array $sub ) {
		$parent      = wc_get_order( $sub['order_id'] );
		$parent_item = $parent ? $parent->get_item( (int) $sub['item_id'] ) : null;
		if ( ! $parent || ! $parent_item ) {
			return null;
		}

		$order = wc_create_order(
			array(
				'customer_id' => (int) $sub['user_id'],
				'created_via' => 'bbss_renewal',
			)
		);
		if ( is_wp_error( $order ) ) {
			return null;
		}
		$order->set_address( $parent->get_address( 'billing' ), 'billing' );
		$order->set_address( $parent->get_address( 'shipping' ), 'shipping' );
		$order->set_currency( $parent->get_currency() );
		$order->set_prices_include_tax( $parent->get_prices_include_tax() );

		$item = new \WC_Order_Item_Product();
		$product = $parent_item->get_product();
		if ( $product ) {
			$item->set_product( $product );
		}
		$item->set_name( $parent_item->get_name() );
		$item->set_quantity( $parent_item->get_quantity() );
		$item->set_subtotal( $parent_item->get_subtotal() );
		$item->set_total( $parent_item->get_subtotal() );
		$taxes = $parent_item->get_taxes();
		$item->set_taxes(
			array(
				'subtotal' => $taxes['subtotal'] ?? array(),
				'total'    => $taxes['subtotal'] ?? array(),
			)
		);
		foreach ( $parent_item->get_meta_data() as $meta ) {
			$item->add_meta_data( $meta->key, $meta->value, true );
		}
		$order->add_item( $item );
		$order->update_taxes();
		$order->calculate_totals( false );

		$order->update_meta_data( '_bbss_subscription', $sub['id'] );
		$order->save();
		return $order;
	}
}
