<?php
/*
Plugin Name:  Busha Pay for WooCommerce
Plugin URI:   https://busha.io/
Description:  Accept cryptocurrency payments in WooCommerce using Busha payment requests.
Version:      2.0.0
Author:       Busha
Author URI:   https://busha.io/
Text Domain:  busha-pay-woocommerce
*/

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BUSHA_WC_VERSION', '2.0.0' );
define( 'BUSHA_WC_PLUGIN_FILE', __FILE__ );
define( 'BUSHA_WC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'BUSHA_WC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

add_filter( 'cron_schedules', 'busha_add_cron_interval' );
add_action( 'before_woocommerce_init', 'busha_wc_declare_compatibility' );
add_action( 'woocommerce_loaded', 'busha_init_gateway' );

/**
 * Declare compatibility with current WooCommerce storage and checkout systems.
 */
function busha_wc_declare_compatibility() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', BUSHA_WC_PLUGIN_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', BUSHA_WC_PLUGIN_FILE, true );
	}
}

/**
 * Bootstrap the Busha gateway after WooCommerce loads.
 */
function busha_init_gateway() {
	require_once BUSHA_WC_PLUGIN_DIR . 'includes/class-busha-api-handler.php';
	require_once BUSHA_WC_PLUGIN_DIR . 'class-wc-gateway-busha.php';

	add_filter( 'woocommerce_payment_gateways', 'busha_wc_add_gateway_class' );
	add_action( 'busha_check_orders', 'busha_wc_check_orders' );
	add_action( 'woocommerce_admin_order_data_after_order_details', 'busha_order_meta_general' );
	add_action( 'woocommerce_order_details_after_order_table', 'busha_order_meta_general' );
	add_filter( 'woocommerce_email_order_meta_fields', 'busha_custom_woocommerce_email_order_meta_fields', 10, 3 );

	if ( class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
		require_once BUSHA_WC_PLUGIN_DIR . 'includes/class-busha-blocks-support.php';
		add_action( 'woocommerce_blocks_payment_method_type_registration', 'busha_register_blocks_support' );
	}
}

/**
 * Add the gateway class to WooCommerce.
 *
 * @param array $methods Registered gateways.
 * @return array
 */
function busha_wc_add_gateway_class( $methods ) {
	$methods[] = 'WC_Gateway_Busha';
	return $methods;
}

/**
 * Register the Blocks payment method integration.
 *
 * @param Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $payment_method_registry Registry instance.
 */
function busha_register_blocks_support( $payment_method_registry ) {
	$payment_method_registry->register( new Busha_Blocks_Support() );
}

/**
 * Add a recurring schedule for fallback order syncing.
 *
 * @param array $schedules WP cron schedules.
 * @return array
 */
function busha_add_cron_interval( $schedules ) {
	$schedules['busha_fifteen_minutes'] = array(
		'interval' => 15 * MINUTE_IN_SECONDS,
		'display'  => esc_html__( 'Every Fifteen Minutes', 'busha-pay-woocommerce' ),
	);

	return $schedules;
}

/**
 * Schedule the fallback sync event.
 */
function busha_activation() {
	if ( ! wp_next_scheduled( 'busha_check_orders' ) ) {
		wp_schedule_event( time(), 'busha_fifteen_minutes', 'busha_check_orders' );
	}
}
register_activation_hook( __FILE__, 'busha_activation' );

/**
 * Clear scheduled sync events on plugin deactivation.
 */
function busha_deactivation() {
	wp_clear_scheduled_hook( 'busha_check_orders' );
}
register_deactivation_hook( __FILE__, 'busha_deactivation' );

/**
 * Sync pending Busha orders through WP-Cron.
 */
function busha_wc_check_orders() {
	if ( ! class_exists( 'WC_Gateway_Busha' ) ) {
		require_once BUSHA_WC_PLUGIN_DIR . 'class-wc-gateway-busha.php';
	}

	$gateway = new WC_Gateway_Busha();
	$gateway->sync_pending_orders();
}

/**
 * Show Busha payment metadata on admin and customer order screens.
 *
 * @param mixed $order_or_post Order object or post object depending on the hook.
 */
function busha_order_meta_general( $order_or_post ) {
	$order = busha_get_wc_order_from_context( $order_or_post );

	if ( ! $order instanceof WC_Order || 'busha' !== $order->get_payment_method() ) {
		return;
	}

	$payment_request_id = $order->get_meta( WC_Gateway_Busha::META_PAYMENT_REQUEST_ID );
	$legacy_charge_id   = $order->get_meta( '_busha_charge_id' );
	$reference          = $order->get_meta( WC_Gateway_Busha::META_REFERENCE );
	$status             = $order->get_meta( WC_Gateway_Busha::META_STATUS );
	$amount             = $order->get_meta( WC_Gateway_Busha::META_SOURCE_AMOUNT );
	$currency           = $order->get_meta( WC_Gateway_Busha::META_SOURCE_CURRENCY );
	$network            = $order->get_meta( WC_Gateway_Busha::META_NETWORK );
	$address            = $order->get_meta( WC_Gateway_Busha::META_PAYIN_ADDRESS );

	echo '<div class="busha-order-meta">';
	echo '<h3>' . esc_html__( 'Busha Payment Data', 'busha-pay-woocommerce' ) . '</h3>';
	echo '<p>';

	if ( $payment_request_id ) {
		echo '<strong>' . esc_html__( 'Payment Request ID:', 'busha-pay-woocommerce' ) . '</strong> ' . esc_html( $payment_request_id ) . '<br />';
	}

	if ( $legacy_charge_id ) {
		echo '<strong>' . esc_html__( 'Legacy Charge ID:', 'busha-pay-woocommerce' ) . '</strong> ' . esc_html( $legacy_charge_id ) . '<br />';
	}

	if ( $reference ) {
		echo '<strong>' . esc_html__( 'Reference:', 'busha-pay-woocommerce' ) . '</strong> ' . esc_html( $reference ) . '<br />';
	}

	if ( $status ) {
		echo '<strong>' . esc_html__( 'Busha Status:', 'busha-pay-woocommerce' ) . '</strong> ' . esc_html( $status ) . '<br />';
	}

	if ( $amount && $currency ) {
		echo '<strong>' . esc_html__( 'Amount:', 'busha-pay-woocommerce' ) . '</strong> ' . esc_html( $amount . ' ' . $currency ) . '<br />';
	}

	if ( $network ) {
		echo '<strong>' . esc_html__( 'Network:', 'busha-pay-woocommerce' ) . '</strong> ' . esc_html( $network ) . '<br />';
	}

	if ( $address ) {
		echo '<strong>' . esc_html__( 'Address:', 'busha-pay-woocommerce' ) . '</strong> <code>' . esc_html( $address ) . '</code>';
	}

	echo '</p>';
	echo '</div>';
}

/**
 * Add Busha details to WooCommerce order emails.
 *
 * @param array    $fields        Existing meta fields.
 * @param bool     $sent_to_admin Whether the email is for admin recipients.
 * @param WC_Order $order         Woo order.
 * @return array
 */
function busha_custom_woocommerce_email_order_meta_fields( $fields, $sent_to_admin, $order ) {
	if ( ! $order instanceof WC_Order || 'busha' !== $order->get_payment_method() ) {
		return $fields;
	}

	$payment_request_id = $order->get_meta( WC_Gateway_Busha::META_PAYMENT_REQUEST_ID );
	$legacy_charge_id   = $order->get_meta( '_busha_charge_id' );

	if ( $payment_request_id ) {
		$fields['busha_payment_request_id'] = array(
			'label' => __( 'Busha Payment Request ID', 'busha-pay-woocommerce' ),
			'value' => $payment_request_id,
		);
	}

	if ( $legacy_charge_id ) {
		$fields['busha_legacy_charge_id'] = array(
			'label' => __( 'Busha Legacy Charge ID', 'busha-pay-woocommerce' ),
			'value' => $legacy_charge_id,
		);
	}

	return $fields;
}

/**
 * Normalize order objects for admin/customer hooks.
 *
 * @param mixed $order_or_post Hook argument.
 * @return WC_Order|null
 */
function busha_get_wc_order_from_context( $order_or_post ) {
	if ( $order_or_post instanceof WC_Order ) {
		return $order_or_post;
	}

	if ( is_numeric( $order_or_post ) ) {
		return wc_get_order( (int) $order_or_post );
	}

	if ( is_object( $order_or_post ) && ! empty( $order_or_post->ID ) ) {
		return wc_get_order( (int) $order_or_post->ID );
	}

	return null;
}
