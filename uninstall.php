<?php
/**
 * Removes the plugin settings when it is deleted.
 *
 * Subscription records are kept on purpose: their Stripe subscriptions keep
 * billing customers until they are cancelled in Stripe, and the records are
 * needed to match those payments and to answer customers. Cancel the
 * subscriptions first if you are closing them down.
 *
 * @package BBSS
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array( 'bbss_renewal_mode', 'bbss_grace_days', 'bbss_flush_rewrite', 'bbss_endpoint', 'bbss_portal_live', 'bbss_portal_test', 'bbss_webhook_secret_live', 'bbss_webhook_secret_test' ) as $bbss_option ) {
	delete_option( $bbss_option );
}

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'bbss' );
}
