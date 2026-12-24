<?php
/**
 * Stripe tells the site what happened: a renewal was paid, a payment
 * failed, a subscription changed or ended.
 *
 * @package BBSS
 */

namespace BBSS;

defined( 'ABSPATH' ) || exit;

class Webhook {

	const EVENTS = array( 'invoice.paid', 'invoice.payment_failed', 'customer.subscription.updated', 'customer.subscription.deleted' );

	/**
	 * @return string
	 */
	public static function secret_option() {
		return Stripe::is_live_mode() ? 'bbss_webhook_secret_live' : 'bbss_webhook_secret_test';
	}

	/**
	 * @return string
	 */
	public static function url() {
		return rest_url( 'bbss/v1/stripe' );
	}

	public function register() {
		add_action(
			'rest_api_init',
			function () {
				register_rest_route(
					'bbss/v1',
					'/stripe',
					array(
						'methods'             => 'POST',
						'callback'            => array( $this, 'handle' ),
						// Authenticity comes from the Stripe-Signature header.
						'permission_callback' => '__return_true',
					)
				);
			}
		);
	}

	/**
	 * Creates the webhook endpoint in Stripe and stores its signing secret.
	 *
	 * @return true|\WP_Error
	 */
	public static function create_endpoint() {
		$endpoint = Stripe::request(
			'POST',
			'webhook_endpoints',
			array(
				'url'            => self::url(),
				'enabled_events' => self::EVENTS,
				'api_version'    => Stripe::API_VERSION,
				'description'    => 'Business Bloomer Subscriptions',
			)
		);
		if ( is_wp_error( $endpoint ) ) {
			return $endpoint;
		}
		update_option( self::secret_option(), $endpoint['secret'], false );
		return true;
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle( \WP_REST_Request $request ) {
		$event = self::verify( $request->get_body(), (string) $request->get_header( 'stripe-signature' ), (string) get_option( self::secret_option() ) );
		if ( is_wp_error( $event ) ) {
			return new \WP_Error( 'bbss_bad_webhook', $event->get_error_message(), array( 'status' => 400 ) );
		}
		self::process( $event );
		return rest_ensure_response( array( 'received' => true ) );
	}

	/**
	 * Stripe's signature: HMAC-SHA256 of "{timestamp}.{body}" with the
	 * endpoint secret. Old timestamps are refused, so a captured request
	 * cannot be replayed.
	 *
	 * @param string $payload
	 * @param string $header
	 * @param string $secret
	 * @return array|\WP_Error
	 */
	public static function verify( $payload, $header, $secret ) {
		if ( ! $secret || ! $header ) {
			return new \WP_Error( 'bbss_webhook_not_configured', 'Missing signature or secret.' );
		}
		$t  = '';
		$v1 = array();
		foreach ( explode( ',', $header ) as $pair ) {
			$kv = explode( '=', trim( $pair ), 2 );
			if ( 2 !== count( $kv ) ) {
				continue;
			}
			if ( 't' === $kv[0] ) {
				$t = $kv[1];
			} elseif ( 'v1' === $kv[0] ) {
				$v1[] = $kv[1];
			}
		}
		if ( ! $t || ! $v1 ) {
			return new \WP_Error( 'bbss_bad_signature', 'Malformed signature header.' );
		}
		if ( abs( time() - (int) $t ) > 5 * MINUTE_IN_SECONDS ) {
			return new \WP_Error( 'bbss_bad_signature', 'Signature timestamp too old.' );
		}
		$expected = hash_hmac( 'sha256', $t . '.' . $payload, $secret );
		foreach ( $v1 as $sig ) {
			if ( hash_equals( $expected, $sig ) ) {
				$data = json_decode( $payload, true );
				return is_array( $data ) ? $data : new \WP_Error( 'bbss_bad_payload', 'Could not decode payload.' );
			}
		}
		return new \WP_Error( 'bbss_bad_signature', 'Signature mismatch.' );
	}

	/**
	 * @param array $event
	 */
	public static function process( array $event ) {
		$object = $event['data']['object'] ?? array();
		$type   = $event['type'] ?? '';

		/**
		 * Every verified Stripe event that reaches the webhook, before this
		 * plugin handles it. Add the event types you need to the webhook
		 * endpoint in Stripe.
		 *
		 * @since 1.0.0
		 * @param array  $event Stripe event.
		 * @param string $type  Event type, for example invoice.paid.
		 */
		do_action( 'bbss_stripe_event', $event, $type );

		if ( 0 === strpos( $type, 'customer.subscription.' ) ) {
			$sub = Subscriptions::find_by_stripe_id( $object['id'] ?? '' );
			if ( $sub ) {
				Subscriptions::sync( $sub['id'], $object );
				if ( 'customer.subscription.deleted' === $type ) {
					/**
					 * A subscription ended: cancelled, or Stripe gave up retrying.
					 *
					 * @param int $sub_id Subscription post id.
					 */
					do_action( 'bbss_subscription_ended', $sub['id'] );
				}
			}
			return;
		}

		if ( 0 !== strpos( $type, 'invoice.' ) ) {
			return;
		}
		// Newer Stripe API versions moved the subscription id under "parent".
		$stripe_id = (string) ( $object['subscription'] ?? ( $object['parent']['subscription_details']['subscription'] ?? '' ) );
		$sub       = Subscriptions::find_by_stripe_id( $stripe_id );
		if ( ! $sub ) {
			return;
		}

		// Read the invoice again in our pinned API version, so payment_intent
		// and charge are always where we expect them, whatever version the
		// event was sent in.
		$invoice = Stripe::request( 'GET', 'invoices/' . rawurlencode( (string) ( $object['id'] ?? '' ) ) );
		if ( is_wp_error( $invoice ) ) {
			return;
		}
		$object = $invoice;

		// The invoice does not carry the new status and dates; ask Stripe.
		$stripe_sub = Stripe::request( 'GET', 'subscriptions/' . rawurlencode( $stripe_id ) );
		if ( ! is_wp_error( $stripe_sub ) ) {
			Subscriptions::sync( $sub['id'], $stripe_sub );
		}

		// The $0 invoice at creation covers the period the first order paid.
		if ( 'invoice.paid' === $type && (int) ( $object['amount_paid'] ?? 0 ) > 0 ) {
			Orders::create_renewal( $sub, $object );
		}

		if ( 'invoice.payment_failed' === $type ) {
			/**
			 * A renewal payment failed. Stripe retries on its own schedule.
			 *
			 * @param int   $sub_id  Subscription post id.
			 * @param array $invoice Stripe invoice.
			 */
			do_action( 'bbss_renewal_failed', $sub['id'], $object );
		}
	}
}
