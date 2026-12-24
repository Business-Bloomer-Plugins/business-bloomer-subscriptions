<?php
/**
 * Plugin Name: Business Bloomer Subscriptions for WooCommerce Stripe Payment Gateway
 * Description: Lean recurring payments for WooCommerce. Stripe charges the renewals; WooCommerce gets a paid renewal order each time.
 * Version: 1.0.0
 * Author: Business Bloomer
 * Author URI: https://www.businessbloomer.com
 * Text Domain: business-bloomer-subscriptions
 * Requires at least: 6.9
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce, woocommerce-gateway-stripe
 * WC requires at least: 9.0
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package BBSS
 */

defined( 'ABSPATH' ) || exit;

define( 'BBSS_VERSION', '1.0.0' );
define( 'BBSS_FILE', __FILE__ );

spl_autoload_register(
	function ( $class ) {
		if ( 0 !== strpos( $class, 'BBSS\\' ) ) {
			return;
		}
		$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class, 5 ) ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		( new BBSS\Subscriptions() )->register();
		( new BBSS\Product() )->register();
		( new BBSS\Cart() )->register();
		( new BBSS\Orders() )->register();
		( new BBSS\Webhook() )->register();
		( new BBSS\Account() )->register();
		( new BBSS\Admin() )->register();
		( new BBSS\Settings() )->register();
		( new BBSS\Manual() )->register();
		( new BBSS\Abilities() )->register();

		/**
		 * The plugin is loaded and its hooks are registered. Add-ons start here.
		 *
		 * @since 1.0.0
		 */
		do_action( 'bbss_loaded' );
	}
);

register_activation_hook(
	__FILE__,
	function () {
		update_option( 'bbss_flush_rewrite', 1 );
	}
);
