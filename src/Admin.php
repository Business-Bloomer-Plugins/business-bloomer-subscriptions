<?php
/**
 * WooCommerce > Subscriptions: list, details, a few buttons, and the
 * one-click Stripe webhook setup.
 *
 * @package BBSS
 */

namespace BBSS;

defined( 'ABSPATH' ) || exit;

class Admin {

	public function register() {
		$type = Subscriptions::POST_TYPE;
		add_filter( "manage_{$type}_posts_columns", array( $this, 'columns' ) );
		add_action( "manage_{$type}_posts_custom_column", array( $this, 'column' ), 10, 2 );
		add_filter( 'post_row_actions', array( $this, 'row_actions' ), 10, 2 );
		add_action( 'add_meta_boxes_' . $type, array( $this, 'boxes' ) );
		add_action( 'admin_notices', array( $this, 'setup_notice' ) );
		add_action( 'admin_post_bbss_admin', array( $this, 'handle' ) );
	}

	/**
	 * @param array $cols
	 * @return array
	 */
	public function columns( $cols ) {
		return array(
			'cb'            => $cols['cb'],
			'title'         => __( 'Subscription', 'business-bloomer-stripe-subscriptions' ),
			'bbss_customer' => __( 'Customer', 'business-bloomer-stripe-subscriptions' ),
			'bbss_status'   => __( 'Status', 'business-bloomer-stripe-subscriptions' ),
			'bbss_price'    => __( 'Price', 'business-bloomer-stripe-subscriptions' ),
			'bbss_next'     => __( 'Next payment', 'business-bloomer-stripe-subscriptions' ),
			'bbss_order'    => __( 'First order', 'business-bloomer-stripe-subscriptions' ),
		);
	}

	/**
	 * @param string $col
	 * @param int    $post_id
	 */
	public function column( $col, $post_id ) {
		$sub = Subscriptions::get( $post_id );
		if ( ! $sub ) {
			return;
		}
		switch ( $col ) {
			case 'bbss_customer':
				$user = get_userdata( $sub['user_id'] );
				echo $user ? '<a href="' . esc_url( get_edit_user_link( $user->ID ) ) . '">' . esc_html( $user->display_name ) . '</a>' : '-';
				break;
			case 'bbss_status':
				echo esc_html( Subscriptions::status_label( $sub ) );
				break;
			case 'bbss_price':
				echo wp_kses_post( Subscriptions::amount_label( $sub ) );
				break;
			case 'bbss_next':
				echo Subscriptions::is_live( $sub ) && $sub['period_end'] ? esc_html( wp_date( get_option( 'date_format' ), (int) $sub['period_end'] ) ) : '-';
				break;
			case 'bbss_order':
				$order = wc_get_order( $sub['order_id'] );
				echo $order ? '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a>' : '-';
				break;
		}
	}

	/**
	 * @param array    $actions
	 * @param \WP_Post $post
	 * @return array
	 */
	public function row_actions( $actions, $post ) {
		if ( Subscriptions::POST_TYPE !== $post->post_type ) {
			return $actions;
		}
		return array( 'edit' => '<a href="' . esc_url( get_edit_post_link( $post->ID ) ) . '">' . esc_html__( 'View', 'business-bloomer-stripe-subscriptions' ) . '</a>' );
	}

	public function boxes() {
		remove_meta_box( 'submitdiv', Subscriptions::POST_TYPE, 'side' );
		add_meta_box( 'bbss_details', __( 'Details', 'business-bloomer-stripe-subscriptions' ), array( $this, 'details_box' ), Subscriptions::POST_TYPE, 'normal' );
		add_meta_box( 'bbss_actions', __( 'Actions', 'business-bloomer-stripe-subscriptions' ), array( $this, 'actions_box' ), Subscriptions::POST_TYPE, 'side' );
	}

	/**
	 * @param \WP_Post $post
	 */
	public function details_box( $post ) {
		$sub = Subscriptions::get( $post->ID );
		if ( ! $sub ) {
			return;
		}
		$order    = wc_get_order( $sub['order_id'] );
		$renewals = array_filter( array_map( 'wc_get_order', Orders::ids_by_meta( '_bbss_subscription', $sub['id'] ) ) );
		$stripe   = 'https://dashboard.stripe.com/' . ( Stripe::is_live_mode() ? '' : 'test/' ) . 'subscriptions/' . rawurlencode( $sub['stripe_id'] );
		$user     = get_userdata( $sub['user_id'] );
		$rows     = array(
			__( 'Status', 'business-bloomer-stripe-subscriptions' )       => esc_html( Subscriptions::status_label( $sub ) ),
			__( 'Price', 'business-bloomer-stripe-subscriptions' )        => wp_kses_post( Subscriptions::amount_label( $sub ) ),
			__( 'Next payment', 'business-bloomer-stripe-subscriptions' ) => $sub['period_end'] ? esc_html( wp_date( get_option( 'date_format' ), (int) $sub['period_end'] ) ) : '-',
			__( 'Customer', 'business-bloomer-stripe-subscriptions' )     => $user ? esc_html( $user->display_name . ' (' . $user->user_email . ')' ) : '-',
			__( 'First order', 'business-bloomer-stripe-subscriptions' )  => $order ? '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a>' : '-',
			__( 'Renewals', 'business-bloomer-stripe-subscriptions' )     => Manual::is_manual( $sub ) ? esc_html__( 'Manual: the customer pays each renewal order', 'business-bloomer-stripe-subscriptions' ) : esc_html__( 'Automatic: Stripe charges the saved card', 'business-bloomer-stripe-subscriptions' ),
			__( 'Stripe', 'business-bloomer-stripe-subscriptions' )       => $sub['stripe_id'] ? '<a href="' . esc_url( $stripe ) . '" target="_blank" rel="noopener">' . esc_html( $sub['stripe_id'] ) . '</a>' : '-',
		);
		$links = array();
		foreach ( $renewals as $r ) {
			$links[] = '<a href="' . esc_url( $r->get_edit_order_url() ) . '">#' . esc_html( $r->get_order_number() ) . '</a> (' . wp_kses_post( wc_price( $r->get_total(), array( 'currency' => $r->get_currency() ) ) ) . ', ' . esc_html( wc_format_datetime( $r->get_date_created() ) ) . ')';
		}
		$rows[ __( 'Renewal orders', 'business-bloomer-stripe-subscriptions' ) ] = $links ? implode( '<br>', $links ) : '-';

		echo '<table class="form-table"><tbody>';
		foreach ( $rows as $label => $value ) {
			echo '<tr><th>' . esc_html( $label ) . '</th><td>' . $value . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
		}
		echo '</tbody></table>';
	}

	/**
	 * @param string $do
	 * @param int    $id
	 * @return string
	 */
	private static function action_url( $do, $id = 0 ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=bbss_admin&do=' . $do . '&id=' . (int) $id ), 'bbss_admin_' . $do );
	}

	/**
	 * @param \WP_Post $post
	 */
	public function actions_box( $post ) {
		$sub = Subscriptions::get( $post->ID );
		if ( ! $sub ) {
			return;
		}
		$buttons = Manual::is_manual( $sub ) ? array() : array( 'sync' => __( 'Refresh from Stripe', 'business-bloomer-stripe-subscriptions' ) );
		if ( Subscriptions::is_live( $sub ) ) {
			if ( 'yes' === $sub['cancel_at_period_end'] ) {
				$buttons['resume'] = __( 'Resume renewals', 'business-bloomer-stripe-subscriptions' );
			} else {
				$buttons['cancel_end'] = __( 'Cancel at period end', 'business-bloomer-stripe-subscriptions' );
			}
			$buttons['cancel_now'] = __( 'Cancel now', 'business-bloomer-stripe-subscriptions' );
		}

		/**
		 * Buttons in the Actions box of a subscription. Handle a new one on
		 * bbss_admin_action.
		 *
		 * @since 1.0.0
		 * @param array $buttons Action key => label.
		 * @param array $sub     Subscription, see Subscriptions::get().
		 */
		$buttons = (array) apply_filters( 'bbss_admin_actions', $buttons, $sub );
		foreach ( $buttons as $do => $label ) {
			$confirm = 'cancel_now' === $do ? __( 'Cancel now? No refund is made, and renewals stop right away.', 'business-bloomer-stripe-subscriptions' ) : '';
			printf(
				'<p><a class="button%1$s" href="%2$s"%3$s>%4$s</a></p>',
				'cancel_now' === $do ? ' button-link-delete' : '',
				esc_url( self::action_url( $do, $post->ID ) ),
				$confirm ? ' data-bbss-confirm="' . esc_attr( $confirm ) . '"' : '', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped here.
				esc_html( $label )
			);
		}
		wp_add_inline_script( 'common', Account::confirm_js() );
	}

	public function handle() {
		$do = isset( $_REQUEST['do'] ) ? sanitize_key( wp_unslash( $_REQUEST['do'] ) ) : '';
		check_admin_referer( 'bbss_admin_' . $do );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'business-bloomer-stripe-subscriptions' ) );
		}
		$id   = isset( $_REQUEST['id'] ) ? absint( $_REQUEST['id'] ) : 0;
		$back = $id ? get_edit_post_link( $id, 'url' ) : admin_url( 'edit.php?post_type=' . Subscriptions::POST_TYPE );
		$msg  = '';

		if ( 'webhook' === $do ) {
			$r   = Webhook::create_endpoint();
			$msg = is_wp_error( $r ) ? $r->get_error_message() : __( 'Stripe webhook created.', 'business-bloomer-stripe-subscriptions' );
		} elseif ( 'secret' === $do && isset( $_REQUEST['secret'] ) ) {
			update_option( Webhook::secret_option(), sanitize_text_field( wp_unslash( $_REQUEST['secret'] ) ), false );
			$msg = __( 'Webhook secret saved.', 'business-bloomer-stripe-subscriptions' );
		} else {
			$sub = Subscriptions::get( $id );
			if ( $sub ) {
				if ( Manual::is_manual( $sub ) && 'cancel_now' === $do ) {
					Manual::end( $sub );
					$r = true;
				} elseif ( Manual::is_manual( $sub ) && 'sync' === $do ) {
					$r = true;
				} elseif ( 'sync' === $do ) {
					$r = Stripe::request( 'GET', 'subscriptions/' . rawurlencode( $sub['stripe_id'] ) );
				} elseif ( 'cancel_now' === $do ) {
					$r = Stripe::request( 'DELETE', 'subscriptions/' . rawurlencode( $sub['stripe_id'] ) );
				} elseif ( in_array( $do, array( 'cancel_end', 'resume' ), true ) ) {
					$r = Account::set_cancel_at_period_end( $sub, 'cancel_end' === $do );
				} else {
					/**
					 * An admin action added with bbss_admin_actions. The nonce
					 * and manage_woocommerce are already checked.
					 *
					 * @since 1.0.0
					 * @param true|\WP_Error $result Return a WP_Error to show its message.
					 * @param string         $do     Action key.
					 * @param array          $sub    Subscription, see Subscriptions::get().
					 */
					$r = apply_filters( 'bbss_admin_action', true, $do, $sub );
				}
				if ( is_array( $r ) ) {
					Subscriptions::sync( $sub['id'], $r );
				}
				$msg = is_wp_error( $r ) ? $r->get_error_message() : __( 'Done.', 'business-bloomer-stripe-subscriptions' );
			}
		}
		set_transient( 'bbss_admin_msg_' . get_current_user_id(), $msg, 60 );
		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * On the Subscriptions screens: last action result, plus webhook setup
	 * until a webhook secret exists.
	 */
	public function setup_notice() {
		$screen = get_current_screen();
		if ( ! $screen || Subscriptions::POST_TYPE !== $screen->post_type ) {
			return;
		}
		$msg = get_transient( 'bbss_admin_msg_' . get_current_user_id() );
		if ( $msg ) {
			delete_transient( 'bbss_admin_msg_' . get_current_user_id() );
			echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
		}
		if ( 'manual' === Settings::mode() ) {
			return;
		}
		if ( ! Stripe::is_configured() ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Connect the WooCommerce Stripe plugin first: subscriptions use its account.', 'business-bloomer-stripe-subscriptions' ) . '</p></div>';
			return;
		}
		if ( get_option( Webhook::secret_option() ) ) {
			return;
		}
		?>
		<div class="notice notice-warning"><p>
			<?php esc_html_e( 'Renewals need a Stripe webhook, so Stripe can tell this site when a payment happens.', 'business-bloomer-stripe-subscriptions' ); ?>
			<a class="button button-primary" href="<?php echo esc_url( self::action_url( 'webhook' ) ); ?>"><?php esc_html_e( 'Create it in Stripe', 'business-bloomer-stripe-subscriptions' ); ?></a>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><p>
			<?php esc_html_e( 'Or add it yourself in Stripe and paste its signing secret:', 'business-bloomer-stripe-subscriptions' ); ?>
			<code><?php echo esc_html( Webhook::url() ); ?></code>
			<input type="hidden" name="action" value="bbss_admin"><input type="hidden" name="do" value="secret">
			<?php wp_nonce_field( 'bbss_admin_secret', '_wpnonce', false ); ?>
			<input type="text" name="secret" placeholder="whsec_..." size="30"> <button class="button"><?php esc_html_e( 'Save', 'business-bloomer-stripe-subscriptions' ); ?></button>
		</p></form></div>
		<?php
	}
}
