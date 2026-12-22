<?php
/**
 * Abilities (WordPress Abilities API), so AI agents can set up subscription
 * products and look after subscriptions. Does nothing on WordPress versions
 * without the API.
 *
 * @package BBSS
 */

namespace BBSS;

defined( 'ABSPATH' ) || exit;

class Abilities {

	const PREFIX = 'business-bloomer-stripe-subscriptions';

	public function register() {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'abilities' ) );
	}

	public function category() {
		wp_register_ability_category(
			self::PREFIX,
			array(
				'label'       => __( 'Subscriptions', 'business-bloomer-stripe-subscriptions' ),
				'description' => __( 'Subscription products, subscriptions and renewals.', 'business-bloomer-stripe-subscriptions' ),
			)
		);
	}

	public function abilities() {
		$id = array(
			'type'    => 'integer',
			'minimum' => 1,
		);

		$this->add(
			'setup-product',
			__( 'Set up subscription product', 'business-bloomer-stripe-subscriptions' ),
			__( 'Turn a simple product or one variation into a subscription, or back into a one-time purchase, and set its billing period. The price is not changed. Subscriptions already sold keep their own terms. For a variable product send the variation ID.', 'business-bloomer-stripe-subscriptions' ),
			array(
				'product_id'     => $id + array( 'description' => 'ID of a simple product or of a variation.' ),
				'subscription'   => array(
					'type'        => 'boolean',
					'description' => 'true = subscription, false = one-time purchase.',
				),
				'billing_period' => array(
					'type'        => 'string',
					'enum'        => array_keys( Product::periods() ),
					'description' => 'Left out: keeps the current one (month if never set).',
				),
			),
			array( 'product_id', 'subscription' ),
			array( $this, 'setup_product' ),
			'edit_products',
			false
		);

		$this->add(
			'list-subscriptions',
			__( 'List subscriptions', 'business-bloomer-stripe-subscriptions' ),
			__( 'List subscriptions, newest first, with status, price, next payment date and first order.', 'business-bloomer-stripe-subscriptions' ),
			array(
				'status'      => array(
					'type'        => 'string',
					'enum'        => array( 'all', 'live', 'ended' ),
					'default'     => 'all',
					'description' => 'live includes subscriptions with a failed or awaited payment.',
				),
				'customer_id' => $id + array( 'description' => 'Only subscriptions of this WordPress user.' ),
				'limit'       => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 100,
					'default' => 50,
				),
			),
			array(),
			array( $this, 'list_subscriptions' ),
			'edit_shop_orders',
			true
		);

		$this->add(
			'view-subscription',
			__( 'View subscription', 'business-bloomer-stripe-subscriptions' ),
			__( 'One subscription with its renewal orders.', 'business-bloomer-stripe-subscriptions' ),
			array( 'id' => $id ),
			array( 'id' ),
			array( $this, 'view_subscription' ),
			'edit_shop_orders',
			true
		);

		$this->add(
			'set-renewal',
			__( 'Stop or resume renewals', 'business-bloomer-stripe-subscriptions' ),
			__( 'renew false: the subscription ends when the paid period ends, with no refund and no further charge. renew true: undo that before the period ends. It cannot restart a subscription that has ended.', 'business-bloomer-stripe-subscriptions' ),
			array(
				'id'    => $id,
				'renew' => array( 'type' => 'boolean' ),
			),
			array( 'id', 'renew' ),
			array( $this, 'set_renewal' ),
			'edit_shop_orders',
			false,
			true
		);

		$this->add(
			'get-settings',
			__( 'Get subscription settings', 'business-bloomer-stripe-subscriptions' ),
			__( 'Renewal mode, days to pay a manual renewal, and whether Stripe is connected and in test or live mode.', 'business-bloomer-stripe-subscriptions' ),
			array(),
			array(),
			array( $this, 'get_settings' ),
			'manage_woocommerce',
			true
		);

		$this->add(
			'update-settings',
			__( 'Update subscription settings', 'business-bloomer-stripe-subscriptions' ),
			__( 'Change how new subscriptions renew. Only keys sent change. Existing subscriptions keep the mode they started with.', 'business-bloomer-stripe-subscriptions' ),
			array(
				'renewal_mode' => array(
					'type'        => 'string',
					'enum'        => array( 'automatic', 'manual' ),
					'description' => 'automatic: Stripe charges the saved card. manual: the customer pays an emailed renewal order.',
				),
				'grace_days'   => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'maximum'     => 60,
					'description' => 'Days an unpaid manual renewal stays payable before the subscription ends.',
				),
			),
			array(),
			array( $this, 'update_settings' ),
			'manage_woocommerce',
			false
		);
	}

	/**
	 * @param string   $name
	 * @param string   $label
	 * @param string   $description
	 * @param array    $properties
	 * @param string[] $required
	 * @param callable $callback
	 * @param string   $capability
	 * @param bool     $readonly
	 * @param bool     $destructive
	 */
	private function add( $name, $label, $description, array $properties, array $required, $callback, $capability, $readonly, $destructive = false ) {
		$schema = array(
			'type'                 => 'object',
			'additionalProperties' => false,
		);
		// An empty PHP array would become [] in JSON, which is not a valid schema.
		if ( $properties ) {
			$schema['properties'] = $properties;
		}
		if ( $required ) {
			$schema['required'] = $required;
		} else {
			$schema['default'] = array();
		}
		wp_register_ability(
			self::PREFIX . '/' . $name,
			array(
				'label'               => $label,
				'description'         => $description,
				'category'            => self::PREFIX,
				'input_schema'        => $schema,
				'execute_callback'    => $callback,
				'permission_callback' => function () use ( $capability ) {
					return current_user_can( $capability );
				},
				'meta'                => array(
					'show_in_rest' => true,
					'mcp'          => array( 'public' => true ),
					// Explicit hints: MCP clients treat a missing "destructive" as true.
					'annotations'  => array(
						'readonly'    => $readonly,
						'destructive' => $destructive,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * @param array $input
	 * @return array|\WP_Error
	 */
	public function setup_product( $input ) {
		$product = wc_get_product( $input['product_id'] );
		if ( ! $product ) {
			return new \WP_Error( 'bbss_no_product', __( 'Product not found.', 'business-bloomer-stripe-subscriptions' ) );
		}
		if ( ! current_user_can( 'edit_post', $product->get_parent_id() ? $product->get_parent_id() : $product->get_id() ) ) {
			return new \WP_Error( 'bbss_forbidden', __( 'You cannot edit this product.', 'business-bloomer-stripe-subscriptions' ) );
		}
		if ( $product->is_type( 'variable' ) ) {
			return new \WP_Error(
				'bbss_variable',
				sprintf(
					/* translators: %s: comma separated variation IDs. */
					__( 'This is a variable product. Send one of its variation IDs: %s', 'business-bloomer-stripe-subscriptions' ),
					implode( ', ', $product->get_children() )
				)
			);
		}
		if ( ! $product->is_type( array( 'simple', 'variation' ) ) ) {
			return new \WP_Error( 'bbss_type', __( 'Only simple products and variations can be subscriptions.', 'business-bloomer-stripe-subscriptions' ) );
		}
		Product::store( $product, (bool) $input['subscription'], $input['billing_period'] ?? Product::period( $product ) );
		$product->save();

		return array(
			'product_id'     => $product->get_id(),
			'name'           => $product->get_name(),
			'price'          => $product->get_price(),
			'subscription'   => Product::is_subscription( $product ),
			'billing_period' => Product::period( $product ),
		);
	}

	/**
	 * @param array $input
	 * @return array
	 */
	public function list_subscriptions( $input = array() ) {
		$live = array( 'trialing', 'active', 'past_due', 'pending' );
		$args = array(
			'post_type'   => Subscriptions::POST_TYPE,
			'post_status' => 'any',
			'fields'      => 'ids',
			'numberposts' => (int) ( $input['limit'] ?? 50 ),
		);
		if ( ! empty( $input['customer_id'] ) ) {
			$args['author'] = (int) $input['customer_id'];
		}
		$status = $input['status'] ?? 'all';
		if ( 'all' !== $status ) {
			$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				array(
					'key'     => '_bbss_status',
					'value'   => $live,
					'compare' => 'live' === $status ? 'IN' : 'NOT IN',
				),
			);
		}
		return array( 'subscriptions' => array_map( array( $this, 'data' ), array_values( array_filter( array_map( array( Subscriptions::class, 'get' ), get_posts( $args ) ) ) ) ) );
	}

	/**
	 * @param array $input
	 * @return array|\WP_Error
	 */
	public function view_subscription( $input ) {
		$sub = Subscriptions::get( $input['id'] );
		if ( ! $sub ) {
			return self::not_found();
		}
		$renewals = array();
		foreach ( Orders::ids_by_meta( '_bbss_subscription', $sub['id'] ) as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order ) {
				$renewals[] = array(
					'order_id' => $order->get_id(),
					'status'   => $order->get_status(),
					'total'    => $order->get_total(),
					'date'     => $order->get_date_created() ? $order->get_date_created()->date( 'Y-m-d' ) : '',
				);
			}
		}
		return array( 'subscription' => $this->data( $sub ) + array( 'renewal_orders' => $renewals ) );
	}

	/**
	 * @param array $input
	 * @return array|\WP_Error
	 */
	public function set_renewal( $input ) {
		$sub = Subscriptions::get( $input['id'] );
		if ( ! $sub ) {
			return self::not_found();
		}
		if ( ! Subscriptions::is_live( $sub ) ) {
			return new \WP_Error( 'bbss_ended', __( 'This subscription has already ended.', 'business-bloomer-stripe-subscriptions' ) );
		}
		$result = Account::set_cancel_at_period_end( $sub, ! $input['renew'] );
		return is_wp_error( $result ) ? $result : array( 'subscription' => $this->data( Subscriptions::get( $sub['id'] ) ) );
	}

	/**
	 * @return array
	 */
	public function get_settings() {
		return array(
			'renewal_mode'     => Settings::mode(),
			'grace_days'       => Settings::grace_days(),
			'stripe_connected' => Stripe::is_configured(),
			'stripe_mode'      => Stripe::is_live_mode() ? 'live' : 'test',
		);
	}

	/**
	 * @param array $input
	 * @return array
	 */
	public function update_settings( $input = array() ) {
		if ( isset( $input['renewal_mode'] ) ) {
			update_option( 'bbss_renewal_mode', 'manual' === $input['renewal_mode'] ? 'manual' : 'automatic' );
		}
		if ( isset( $input['grace_days'] ) ) {
			update_option( 'bbss_grace_days', (string) min( 60, max( 1, (int) $input['grace_days'] ) ) );
		}
		return $this->get_settings();
	}

	/**
	 * @return \WP_Error
	 */
	private static function not_found() {
		return new \WP_Error( 'bbss_not_found', __( 'Subscription not found.', 'business-bloomer-stripe-subscriptions' ) );
	}

	/**
	 * @param array $sub
	 * @return array
	 */
	private function data( array $sub ) {
		$live = Subscriptions::is_live( $sub );
		$ends = 'yes' === $sub['cancel_at_period_end'];
		$date = $sub['period_end'] ? wp_date( 'Y-m-d', (int) $sub['period_end'] ) : '';
		return array(
			'id'             => $sub['id'],
			'name'           => $sub['title'],
			'status'         => Subscriptions::status_label( $sub ),
			'live'           => $live,
			'renewals'       => Manual::is_manual( $sub ) ? 'manual' : 'automatic',
			'price'          => html_entity_decode( wp_strip_all_tags( Subscriptions::amount_label( $sub ) ), ENT_QUOTES, 'UTF-8' ),
			'next_payment'   => $live && ! $ends ? $date : '',
			'ends_on'        => $live && $ends ? $date : '',
			'customer_id'    => $sub['user_id'],
			'product_id'     => (int) ( $sub['variation_id'] ? $sub['variation_id'] : $sub['product_id'] ),
			'first_order_id' => (int) $sub['order_id'],
			'stripe_id'      => (string) $sub['stripe_id'],
			'edit_link'      => admin_url( 'post.php?post=' . $sub['id'] . '&action=edit' ),
		);
	}
}
