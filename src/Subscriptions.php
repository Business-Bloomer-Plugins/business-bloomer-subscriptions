<?php
/**
 * The local record of each Stripe subscription: a private post type, so
 * WordPress gives us storage and an admin list for free. Stripe stays the
 * source of truth for status and dates; these posts mirror it.
 *
 * @package BBSS
 */

namespace BBSS;

defined( 'ABSPATH' ) || exit;

class Subscriptions {

	const POST_TYPE = 'bbss_subscription';

	/**
	 * Meta fields kept on every subscription post.
	 */
	const FIELDS = array( 'mode', 'stripe_id', 'customer', 'order_id', 'item_id', 'product_id', 'variation_id', 'quantity', 'unit_amount', 'currency', 'interval', 'interval_count', 'status', 'period_end', 'cancel_at_period_end' );

	public function register() {
		add_action( 'init', array( $this, 'post_type' ) );
	}

	public function post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'          => array(
					'name'          => __( 'Subscriptions', 'business-bloomer-stripe-subscriptions' ),
					'singular_name' => __( 'Subscription', 'business-bloomer-stripe-subscriptions' ),
					'edit_item'     => __( 'Subscription', 'business-bloomer-stripe-subscriptions' ),
					'not_found'     => __( 'No subscriptions yet.', 'business-bloomer-stripe-subscriptions' ),
				),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => 'woocommerce',
				'supports'        => array( 'title' ),
				'capability_type' => 'shop_order',
				'map_meta_cap'    => true,
				'capabilities'    => array( 'create_posts' => 'do_not_allow' ),
			)
		);
	}

	/**
	 * @param array $data Field => value, see FIELDS. 'user_id' and 'title' too.
	 * @return int Post id, 0 on failure.
	 */
	public static function create( array $data ) {
		$id = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => $data['title'] ?? '',
				'post_author' => (int) ( $data['user_id'] ?? 0 ),
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return 0;
		}
		self::update( $id, $data );
		return $id;
	}

	/**
	 * @param int   $id
	 * @param array $data
	 */
	public static function update( $id, array $data ) {
		$changed = array();
		foreach ( self::FIELDS as $field ) {
			if ( array_key_exists( $field, $data ) ) {
				$old = get_post_meta( $id, '_bbss_' . $field, true );
				if ( (string) $old !== (string) $data[ $field ] ) {
					$changed[ $field ] = $old;
				}
				update_post_meta( $id, '_bbss_' . $field, $data[ $field ] );
			}
		}
		if ( $changed ) {
			/**
			 * Subscription fields changed, for example the status, the next
			 * payment date or cancel at period end.
			 *
			 * @since 1.0.0
			 * @param int   $id      Subscription post id.
			 * @param array $changed Changed field => its old value. The new values are in self::get( $id ).
			 */
			do_action( 'bbss_subscription_updated', (int) $id, $changed );
		}
	}

	/**
	 * @param int $id
	 * @return array|null Fields plus id, user_id, title.
	 */
	public static function get( $id ) {
		$post = get_post( $id );
		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			return null;
		}
		$sub = array(
			'id'      => $post->ID,
			'user_id' => (int) $post->post_author,
			'title'   => $post->post_title,
		);
		foreach ( self::FIELDS as $field ) {
			$sub[ $field ] = get_post_meta( $post->ID, '_bbss_' . $field, true );
		}
		return $sub;
	}

	/**
	 * @param string $stripe_id
	 * @return array|null
	 */
	public static function find_by_stripe_id( $stripe_id ) {
		if ( ! $stripe_id ) {
			return null;
		}
		$ids = get_posts(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'any',
				'meta_key'    => '_bbss_stripe_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'  => $stripe_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'fields'      => 'ids',
				'numberposts' => 1,
			)
		);
		return $ids ? self::get( $ids[0] ) : null;
	}

	/**
	 * @param int $user_id
	 * @return array[]
	 */
	public static function for_user( $user_id ) {
		if ( ! $user_id ) {
			return array();
		}
		$ids = get_posts(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'any',
				'author'      => (int) $user_id,
				'fields'      => 'ids',
				'numberposts' => 100,
			)
		);
		return array_filter( array_map( array( __CLASS__, 'get' ), $ids ) );
	}

	/**
	 * @param int $order_id
	 * @return array[]
	 */
	public static function for_order( $order_id ) {
		$ids = get_posts(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'any',
				'meta_key'    => '_bbss_order_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'  => (int) $order_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'fields'      => 'ids',
				'numberposts' => 100,
			)
		);
		return array_filter( array_map( array( __CLASS__, 'get' ), $ids ) );
	}

	/**
	 * Copies status and dates from a Stripe subscription object.
	 *
	 * @param int   $id
	 * @param array $stripe_sub
	 */
	public static function sync( $id, array $stripe_sub ) {
		self::update(
			$id,
			array(
				'status'               => (string) ( $stripe_sub['status'] ?? '' ),
				// Newer API versions keep the period on the subscription item.
				'period_end'           => (int) ( $stripe_sub['current_period_end'] ?? ( $stripe_sub['items']['data'][0]['current_period_end'] ?? 0 ) ),
				'cancel_at_period_end' => empty( $stripe_sub['cancel_at_period_end'] ) ? '' : 'yes',
			)
		);
	}

	/**
	 * Stripe's status, in words a shopper understands. A trial here is the
	 * already-paid first period, so it reads as Active.
	 *
	 * @param array $sub
	 * @return string
	 */
	public static function status_label( array $sub ) {
		$labels = array(
			'trialing'           => __( 'Active', 'business-bloomer-stripe-subscriptions' ),
			'active'             => __( 'Active', 'business-bloomer-stripe-subscriptions' ),
			'past_due'           => __( 'Payment failed', 'business-bloomer-stripe-subscriptions' ),
			'unpaid'             => __( 'Unpaid', 'business-bloomer-stripe-subscriptions' ),
			'canceled'           => __( 'Cancelled', 'business-bloomer-stripe-subscriptions' ),
			'incomplete'         => __( 'Incomplete', 'business-bloomer-stripe-subscriptions' ),
			'incomplete_expired' => __( 'Expired', 'business-bloomer-stripe-subscriptions' ),
			'paused'             => __( 'Paused', 'business-bloomer-stripe-subscriptions' ),
			'pending'            => __( 'Awaiting payment', 'business-bloomer-stripe-subscriptions' ),
		);
		$label  = $labels[ $sub['status'] ] ?? ucfirst( (string) $sub['status'] );
		if ( 'yes' === $sub['cancel_at_period_end'] && in_array( $sub['status'], array( 'trialing', 'active' ), true ) ) {
			$label = __( 'Ends at period end', 'business-bloomer-stripe-subscriptions' );
		}
		return $label;
	}

	/**
	 * @param array $sub
	 * @return bool
	 */
	public static function is_live( array $sub ) {
		return in_array( $sub['status'], array( 'trialing', 'active', 'past_due', 'pending' ), true );
	}

	/**
	 * "$9.00 every month" / "$90.00 every 3 months".
	 *
	 * @param array $sub
	 * @return string
	 */
	public static function amount_label( array $sub ) {
		$total = ( (int) $sub['unit_amount'] * max( 1, (int) $sub['quantity'] ) ) / 100;
		return wc_price( $total, array( 'currency' => strtoupper( (string) $sub['currency'] ) ) ) . ' ' . Product::period_label( $sub['interval'], (int) $sub['interval_count'] );
	}
}
