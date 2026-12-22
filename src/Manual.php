<?php
/**
 * Manual renewals: no Stripe subscription. When a period ends, a pending
 * renewal order is created and the customer is emailed a link to pay it,
 * with any payment method. Paying it starts the next period; leaving it
 * unpaid past the grace days ends the subscription.
 *
 * Uses Action Scheduler, which ships with WooCommerce.
 *
 * @package BBSS
 */

namespace BBSS;

defined( 'ABSPATH' ) || exit;

class Manual {

	const GROUP = 'bbss';

	public function register() {
		add_action( 'bbss_manual_due', array( $this, 'due' ) );
		add_action( 'bbss_manual_expire', array( $this, 'expire' ), 10, 2 );
		add_action( 'woocommerce_payment_complete', array( $this, 'paid' ) );
		add_action( 'woocommerce_order_status_processing', array( $this, 'paid' ) );
		add_action( 'woocommerce_order_status_completed', array( $this, 'paid' ) );
	}

	/**
	 * @param array $sub
	 * @return bool
	 */
	public static function is_manual( array $sub ) {
		return 'manual' === ( $sub['mode'] ?? '' );
	}

	/**
	 * The first order already paid period one; schedule the first renewal.
	 *
	 * @param \WC_Order              $order
	 * @param \WC_Order_Item_Product $item
	 */
	public static function start_item( $order, $item ) {
		$interval = (string) $item->get_meta( '_bbss_interval' );
		$count    = max( 1, (int) $item->get_meta( '_bbss_interval_count' ) );
		$qty      = max( 1, (int) $item->get_quantity() );
		$next     = self::advance( time(), $interval, $count );

		$id = Subscriptions::create(
			array(
				'title'          => $item->get_name(),
				'user_id'        => $order->get_customer_id(),
				'mode'           => 'manual',
				'order_id'       => $order->get_id(),
				'item_id'        => $item->get_id(),
				'product_id'     => $item->get_product_id(),
				'variation_id'   => $item->get_variation_id(),
				'quantity'       => $qty,
				'unit_amount'    => (int) round( ( (float) $item->get_subtotal() + (float) $item->get_subtotal_tax() ) * 100 / $qty ),
				'currency'       => strtolower( $order->get_currency() ),
				'interval'       => $interval,
				'interval_count' => $count,
				'status'         => 'active',
				'period_end'     => $next,
			)
		);
		self::schedule_due( $id, $next );

		$order->add_order_note(
			sprintf(
				/* translators: 1: subscription link, 2: date. */
				__( 'Subscription %1$s started (manual renewals). The first renewal order is created on %2$s.', 'business-bloomer-stripe-subscriptions' ),
				'<a href="' . esc_url( get_edit_post_link( $id, 'url' ) ) . '">#' . $id . '</a>',
				wp_date( get_option( 'date_format' ), $next )
			)
		);

		/** This action is documented in src/Orders.php */
		do_action( 'bbss_subscription_started', $id, $order );
	}

	/**
	 * @param int    $from     Timestamp.
	 * @param string $interval
	 * @param int    $count
	 * @return int
	 */
	public static function advance( $from, $interval, $count ) {
		return (int) strtotime( '+' . max( 1, (int) $count ) . ' ' . $interval, (int) $from );
	}

	/**
	 * @param int $id
	 * @param int $when
	 */
	private static function schedule_due( $id, $when ) {
		as_unschedule_all_actions( 'bbss_manual_due', array( (int) $id ), self::GROUP );
		as_schedule_single_action( $when, 'bbss_manual_due', array( (int) $id ), self::GROUP );
	}

	/**
	 * A period ended: create the renewal order and email the pay link, or
	 * end the subscription if the customer cancelled.
	 *
	 * @param int $id
	 */
	public function due( $id ) {
		$sub = Subscriptions::get( $id );
		if ( ! $sub || ! self::is_manual( $sub ) || 'active' !== $sub['status'] ) {
			return;
		}
		if ( 'yes' === $sub['cancel_at_period_end'] ) {
			self::end( $sub );
			return;
		}

		$order = Orders::build_renewal_order( $sub );
		if ( ! $order ) {
			return;
		}
		$order->update_meta_data( '_bbss_period_end', (int) $sub['period_end'] );
		$order->set_status( 'pending' );
		$order->add_order_note(
			sprintf(
				/* translators: %s: subscription link. */
				__( 'Renewal for subscription %s, waiting for the customer to pay.', 'business-bloomer-stripe-subscriptions' ),
				'<a href="' . esc_url( get_edit_post_link( $sub['id'], 'url' ) ) . '">#' . $sub['id'] . '</a>'
			)
		);
		$order->save();

		Subscriptions::update( $sub['id'], array( 'status' => 'pending' ) );
		update_post_meta( $sub['id'], '_bbss_pending_order', $order->get_id() );
		as_schedule_single_action( time() + Settings::grace_days() * DAY_IN_SECONDS, 'bbss_manual_expire', array( (int) $sub['id'], $order->get_id() ), self::GROUP );

		// WooCommerce's own "Order details" email, which carries the pay link.
		$emails = WC()->mailer()->get_emails();
		if ( isset( $emails['WC_Email_Customer_Invoice'] ) ) {
			$emails['WC_Email_Customer_Invoice']->trigger( $order->get_id(), $order );
		}

		/**
		 * A manual renewal order was created and the customer emailed.
		 *
		 * @param int       $sub_id Subscription post id.
		 * @param \WC_Order $order  Pending renewal order.
		 */
		do_action( 'bbss_renewal_due', $sub['id'], $order );
	}

	/**
	 * A manual renewal order was paid: start the next period from where the
	 * last one ended, so paying late does not shift the schedule.
	 *
	 * @param int $order_id
	 */
	public function paid( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->get_meta( '_bbss_invoice' ) || $order->get_meta( '_bbss_counted' ) ) {
			return;
		}
		$sub = Subscriptions::get( (int) $order->get_meta( '_bbss_subscription' ) );
		if ( ! $sub || ! self::is_manual( $sub ) ) {
			return;
		}
		$order->update_meta_data( '_bbss_counted', time() );
		$order->save_meta_data();

		$from = (int) $order->get_meta( '_bbss_period_end' );
		$next = self::advance( $from ? $from : time(), $sub['interval'], (int) $sub['interval_count'] );
		Subscriptions::update(
			$sub['id'],
			array(
				'status'     => 'active',
				'period_end' => $next,
			)
		);
		delete_post_meta( $sub['id'], '_bbss_pending_order' );
		as_unschedule_all_actions( 'bbss_manual_expire', array( (int) $sub['id'], $order->get_id() ), self::GROUP );
		self::schedule_due( $sub['id'], $next );

		/** This action is documented in src/Orders.php */
		do_action( 'bbss_renewal_paid', $sub['id'], $order, array() );
	}

	/**
	 * Grace days passed: if the order is still unpaid, cancel it and end
	 * the subscription.
	 *
	 * @param int $id
	 * @param int $order_id
	 */
	public function expire( $id, $order_id ) {
		$sub   = Subscriptions::get( $id );
		$order = wc_get_order( $order_id );
		if ( ! $sub || ! $order || $order->is_paid() || 'pending' !== $sub['status'] ) {
			return;
		}
		$order->update_status( 'cancelled', __( 'Renewal not paid in time; subscription ended.', 'business-bloomer-stripe-subscriptions' ) );
		self::end( $sub );
	}

	/**
	 * @param array $sub
	 */
	public static function end( array $sub ) {
		Subscriptions::update( $sub['id'], array( 'status' => 'canceled' ) );
		as_unschedule_all_actions( 'bbss_manual_due', array( (int) $sub['id'] ), self::GROUP );
		/** This action is documented in src/Webhook.php */
		do_action( 'bbss_subscription_ended', $sub['id'] );
	}

	/**
	 * @param array $sub
	 * @return string Pay link for an unpaid renewal, or ''.
	 */
	public static function pay_url( array $sub ) {
		$order = wc_get_order( (int) get_post_meta( $sub['id'], '_bbss_pending_order', true ) );
		return $order && $order->needs_payment() ? $order->get_checkout_payment_url() : '';
	}
}
