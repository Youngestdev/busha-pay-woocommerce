<?php

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Busha Cart and Checkout Blocks support.
 */
class Busha_Blocks_Support extends AbstractPaymentMethodType {

	/**
	 * Payment method name.
	 *
	 * @var string
	 */
	protected $name = 'busha';

	/**
	 * Gateway instance.
	 *
	 * @var WC_Gateway_Busha
	 */
	protected $gateway;

	/**
	 * Initialize the integration.
	 */
	public function initialize() {
		$this->settings = get_option( 'woocommerce_busha_settings', array() );
		$this->gateway  = new WC_Gateway_Busha();

		add_action( 'woocommerce_rest_checkout_process_payment_with_context', array( $this, 'bridge_payment_method_data' ), 5, 2 );
	}

	/**
	 * Whether the payment method should be active for Blocks.
	 *
	 * @return bool
	 */
	public function is_active() {
		return $this->gateway->is_available();
	}

	/**
	 * Register frontend script handles for Blocks checkout.
	 *
	 * @return array
	 */
	public function get_payment_method_script_handles() {
		$handle = 'busha-blocks-integration';

		wp_register_script(
			$handle,
			BUSHA_WC_PLUGIN_URL . 'assets/js/busha-blocks.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-i18n' ),
			BUSHA_WC_VERSION,
			true
		);

		return array( $handle );
	}

	/**
	 * Data exposed to the Blocks frontend integration.
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		return array(
			'title'           => $this->gateway->title,
			'description'     => $this->gateway->description,
			'supports'        => WC_Gateway_Busha::get_supported_features(),
			'payment_options' => array_values(
				array_map(
					function( $option ) {
						return array(
							'key'     => $option['key'],
							'label'   => WC_Gateway_Busha::format_payment_option_label( $option ),
							'summary' => WC_Gateway_Busha::get_payment_option_summary( $option ),
						);
					},
					$this->gateway->get_available_payment_options()
				)
			),
		);
	}

	/**
	 * Make the selected Busha option available to the legacy process_payment flow.
	 *
	 * @param object $context Payment context object from Woo Blocks.
	 * @param object $result  Payment result object.
	 */
	public function bridge_payment_method_data( $context, $result ) {
		if ( empty( $context->payment_method ) || $this->name !== $context->payment_method ) {
			return;
		}

		if ( empty( $context->payment_data ) || empty( $context->payment_data['busha_payment_option'] ) ) {
			return;
		}

		$_POST['busha_payment_option'] = sanitize_text_field( (string) $context->payment_data['busha_payment_option'] );
	}
}
