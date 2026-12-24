<?php
/**
 * My Account > Subscriptions: what renews, when, and buttons to cancel,
 * resume or update the card (on Stripe's own secure billing page).
 *
 * @package BBSS
 */

namespace BBSS;

defined( 'ABSPATH' ) || exit;

class Account {

	/**
	 * The My Account URL part: /my-account/subscriptions/, the address
	 * customers know. While WooCommerce Subscriptions is active it owns that
	 * address, so this plugin uses /my-account/bb-subscriptions/ instead, and
	 * moves back once it is deactivated (for example after switching over).
	 *
	 * @return string
	 */
	public static function endpoint_slug() {
		$slug = class_exists( 'WC_Subscriptions' ) ? 'bb-subscriptions' : 'subscriptions';

		/**
		 * The My Account endpoint for subscriptions.
		 *
		 * @since 1.0.0
		 * @param string $slug Endpoint, without slashes.
		 */
		return sanitize_title( (string) apply_filters( 'bbss_account_endpoint', $slug ) );
	}

	public function register() {
		add_action( 'init', array( $this, 'endpoint' ) );
		add_action( 'init', array( $this, 'maybe_flush' ), 99 );
		add_filter( 'woocommerce_get_query_vars', array( $this, 'query_vars' ) );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'menu' ) );
		add_action( 'woocommerce_account_' . self::endpoint_slug() . '_endpoint', array( $this, 'render' ) );
		add_action( 'template_redirect', array( $this, 'actions' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'script' ) );
	}

	public function endpoint() {
		add_rewrite_endpoint( self::endpoint_slug(), EP_ROOT | EP_PAGES );
	}

	/**
	 * Rewrite rules are rebuilt once after activation, and again whenever
	 * the endpoint changes (WooCommerce Subscriptions turned on or off).
	 */
	public function maybe_flush() {
		$slug = self::endpoint_slug();
		if ( get_option( 'bbss_flush_rewrite' ) || get_option( 'bbss_endpoint' ) !== $slug ) {
			delete_option( 'bbss_flush_rewrite' );
			update_option( 'bbss_endpoint', $slug );
			flush_rewrite_rules( false );
		}
	}

	/**
	 * "Are you sure?" for buttons with a data-bbss-confirm message.
	 */
	public function script() {
		if ( ! function_exists( 'is_account_page' ) || ! is_account_page() ) {
			return;
		}
		wp_register_script( 'bbss-confirm', '', array(), BBSS_VERSION, true );
		wp_enqueue_script( 'bbss-confirm' );
		wp_add_inline_script( 'bbss-confirm', self::confirm_js() );
	}

	/**
	 * @return string
	 */
	public static function confirm_js() {
		return "document.addEventListener('click',function(e){var a=e.target.closest('[data-bbss-confirm]');if(a&&!window.confirm(a.getAttribute('data-bbss-confirm'))){e.preventDefault();}});";
	}

	/**
	 * @param array $vars
	 * @return array
	 */
	public function query_vars( $vars ) {
		$vars[ self::endpoint_slug() ] = self::endpoint_slug();
		return $vars;
	}

	/**
	 * @param array $items
	 * @return array
	 */
	public function menu( $items ) {
		if ( ! Subscriptions::for_user( get_current_user_id() ) ) {
			return $items;
		}
		$new = array();
		foreach ( $items as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'orders' === $key ) {
				$new[ self::endpoint_slug() ] = __( 'Subscriptions', 'business-bloomer-stripe-subscriptions' );
			}
		}
		return $new;
	}

	/**
	 * @param string $action
	 * @param int    $id
	 * @return string
	 */
	public static function action_url( $action, $id ) {
		return wp_nonce_url( add_query_arg( array( 'bbss_action' => $action, 'bbss_id' => $id ), wc_get_account_endpoint_url( self::endpoint_slug() ) ), 'bbss_' . $action . '_' . $id );
	}

	public function render() {
		$subs = Subscriptions::for_user( get_current_user_id() );
		if ( ! $subs ) {
			echo '<p>' . esc_html__( 'You have no subscriptions.', 'business-bloomer-stripe-subscriptions' ) . '</p>';
			return;
		}
		echo '<table class="shop_table shop_table_responsive bbss-subscriptions"><thead><tr>';
		foreach ( array( __( 'Subscription', 'business-bloomer-stripe-subscriptions' ), __( 'Status', 'business-bloomer-stripe-subscriptions' ), __( 'Price', 'business-bloomer-stripe-subscriptions' ), __( 'Next payment', 'business-bloomer-stripe-subscriptions' ), '' ) as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $subs as $sub ) {
			$live    = Subscriptions::is_live( $sub );
			$ending  = 'yes' === $sub['cancel_at_period_end'];
			$date    = $sub['period_end'] ? wp_date( get_option( 'date_format' ), (int) $sub['period_end'] ) : '';
			$buttons = array();
			if ( $live && ! $ending ) {
				$buttons[] = '<a class="button" href="' . esc_url( self::action_url( 'cancel', $sub['id'] ) ) . '" data-bbss-confirm="' . esc_attr__( 'Stop renewing? You keep access until the end of the period you paid for.', 'business-bloomer-stripe-subscriptions' ) . '">' . esc_html__( 'Cancel', 'business-bloomer-stripe-subscriptions' ) . '</a>';
			}
			if ( $live && $ending ) {
				$buttons[] = '<a class="button" href="' . esc_url( self::action_url( 'resume', $sub['id'] ) ) . '">' . esc_html__( 'Resume', 'business-bloomer-stripe-subscriptions' ) . '</a>';
			}
			$pay = Manual::is_manual( $sub ) ? Manual::pay_url( $sub ) : '';
			if ( $pay ) {
				$buttons[] = '<a class="button" href="' . esc_url( $pay ) . '">' . esc_html__( 'Pay now', 'business-bloomer-stripe-subscriptions' ) . '</a>';
			}
			if ( $live && ! Manual::is_manual( $sub ) ) {
				$buttons[] = '<a class="button" href="' . esc_url( self::action_url( 'card', $sub['id'] ) ) . '">' . esc_html__( 'Update card', 'business-bloomer-stripe-subscriptions' ) . '</a>';
			}

			/**
			 * Buttons on a subscription row in My Account. Each is escaped
			 * HTML. For a new action, link to Account::action_url( 'my_action', $sub['id'] )
			 * and handle it on bbss_account_action.
			 *
			 * @since 1.0.0
			 * @param array $buttons HTML links.
			 * @param array $sub     Subscription, see Subscriptions::get().
			 */
			$buttons = (array) apply_filters( 'bbss_account_buttons', $buttons, $sub );
			echo '<tr>';
			echo '<td data-title="' . esc_attr__( 'Subscription', 'business-bloomer-stripe-subscriptions' ) . '">' . esc_html( $sub['title'] ) . '</td>';
			echo '<td data-title="' . esc_attr__( 'Status', 'business-bloomer-stripe-subscriptions' ) . '">' . esc_html( Subscriptions::status_label( $sub ) ) . '</td>';
			echo '<td data-title="' . esc_attr__( 'Price', 'business-bloomer-stripe-subscriptions' ) . '">' . wp_kses_post( Subscriptions::amount_label( $sub ) ) . '</td>';
			echo '<td data-title="' . esc_attr__( 'Next payment', 'business-bloomer-stripe-subscriptions' ) . '">' . esc_html( $live && ! $ending ? $date : ( $ending && $live ? sprintf( /* translators: %s: date. */ __( 'Ends %s', 'business-bloomer-stripe-subscriptions' ), $date ) : '-' ) ) . '</td>';
			echo '<td>' . implode( ' ', $buttons ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	public function actions() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified below per action and id.
		if ( empty( $_GET['bbss_action'] ) || empty( $_GET['bbss_id'] ) || ! is_user_logged_in() ) {
			return;
		}
		$action = sanitize_key( wp_unslash( $_GET['bbss_action'] ) );
		$id     = absint( $_GET['bbss_id'] );
		// phpcs:enable
		check_admin_referer( 'bbss_' . $action . '_' . $id );

		$sub = Subscriptions::get( $id );
		$url = wc_get_account_endpoint_url( self::endpoint_slug() );
		if ( ! $sub || (int) $sub['user_id'] !== get_current_user_id() ) {
			wp_safe_redirect( $url );
			exit;
		}

		if ( 'card' === $action && ! Manual::is_manual( $sub ) ) {
			$portal = self::portal_url( $sub['customer'], $url );
			if ( is_wp_error( $portal ) ) {
				wc_add_notice( $portal->get_error_message(), 'error' );
				wp_safe_redirect( $url );
				exit;
			}
			wp_redirect( $portal ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Stripe's billing page.
			exit;
		}

		if ( ! in_array( $action, array( 'card', 'cancel', 'resume' ), true ) ) {
			/**
			 * A My Account action this plugin does not know, added with
			 * bbss_account_buttons. The nonce and the owner are already
			 * checked. Add a notice with wc_add_notice(); the customer is
			 * sent back to the Subscriptions page afterwards.
			 *
			 * @since 1.0.0
			 * @param string $action Action key.
			 * @param array  $sub    Subscription, see Subscriptions::get().
			 */
			do_action( 'bbss_account_action', $action, $sub );
		}

		if ( in_array( $action, array( 'cancel', 'resume' ), true ) ) {
			$result = self::set_cancel_at_period_end( $sub, 'cancel' === $action );
			if ( is_wp_error( $result ) ) {
				wc_add_notice( $result->get_error_message(), 'error' );
			} else {
				wc_add_notice( 'cancel' === $action ? __( 'Your subscription will not renew.', 'business-bloomer-stripe-subscriptions' ) : __( 'Your subscription will renew again.', 'business-bloomer-stripe-subscriptions' ) );
			}
		}
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * @param array $sub
	 * @param bool  $cancel
	 * @return true|\WP_Error
	 */
	public static function set_cancel_at_period_end( array $sub, $cancel ) {
		if ( Manual::is_manual( $sub ) ) {
			Subscriptions::update( $sub['id'], array( 'cancel_at_period_end' => $cancel ? 'yes' : '' ) );
			return true;
		}
		$stripe_sub = Stripe::request( 'POST', 'subscriptions/' . rawurlencode( $sub['stripe_id'] ), array( 'cancel_at_period_end' => $cancel ? 'true' : 'false' ) );
		if ( is_wp_error( $stripe_sub ) ) {
			return $stripe_sub;
		}
		Subscriptions::sync( $sub['id'], $stripe_sub );
		$order = wc_get_order( $sub['order_id'] );
		if ( $order ) {
			$order->add_order_note(
				$cancel
					/* translators: %d: subscription id. */
					? sprintf( __( 'Subscription #%d set to end at the end of the paid period.', 'business-bloomer-stripe-subscriptions' ), $sub['id'] )
					/* translators: %d: subscription id. */
					: sprintf( __( 'Subscription #%d resumed.', 'business-bloomer-stripe-subscriptions' ), $sub['id'] )
			);
		}
		return true;
	}

	/**
	 * A one-time link to Stripe's customer portal, where the customer
	 * updates their card and sees invoices. Creates a portal setup in
	 * Stripe the first time if the account has none.
	 *
	 * @param string $customer
	 * @param string $return_url
	 * @return string|\WP_Error
	 */
	public static function portal_url( $customer, $return_url ) {
		$option = Stripe::is_live_mode() ? 'bbss_portal_live' : 'bbss_portal_test';
		$args   = array(
			'customer'   => $customer,
			'return_url' => $return_url,
		);
		$config = get_option( $option );
		if ( $config ) {
			$args['configuration'] = $config;
		}
		$session = Stripe::request( 'POST', 'billing_portal/sessions', $args );
		if ( is_wp_error( $session ) && ! $config ) {
			$created = Stripe::request(
				'POST',
				'billing_portal/configurations',
				array(
					'features' => array(
						'payment_method_update' => array( 'enabled' => 'true' ),
						'invoice_history'       => array( 'enabled' => 'true' ),
					),
				)
			);
			if ( is_wp_error( $created ) ) {
				return $created;
			}
			update_option( $option, $created['id'], false );
			$args['configuration'] = $created['id'];
			$session               = Stripe::request( 'POST', 'billing_portal/sessions', $args );
		}
		return is_wp_error( $session ) ? $session : (string) $session['url'];
	}
}
