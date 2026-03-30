<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Busha WooCommerce payment gateway.
 */
class WC_Gateway_Busha extends WC_Payment_Gateway {

	const META_PAYMENT_REQUEST_ID = '_busha_payment_request_id';
	const META_REFERENCE          = '_busha_reference';
	const META_STATUS             = '_busha_status';
	const META_SOURCE_CURRENCY    = '_busha_source_currency';
	const META_TARGET_CURRENCY    = '_busha_target_currency';
	const META_NETWORK            = '_busha_network';
	const META_SOURCE_AMOUNT      = '_busha_source_amount';
	const META_TARGET_AMOUNT      = '_busha_target_amount';
	const META_QUOTE_AMOUNT       = '_busha_quote_amount';
	const META_QUOTE_CURRENCY     = '_busha_quote_currency';
	const META_EXPIRES_AT         = '_busha_expires_at';
	const META_PAYIN_ADDRESS      = '_busha_payin_address';
	const META_OPTION_KEY         = '_busha_option_key';
	const META_OPTION_LABEL       = '_busha_option_label';
	const META_LAST_SYNCED_AT     = '_busha_last_synced_at';

	/** @var bool Whether logging is enabled. */
	public static $log_enabled = false;

	/** @var WC_Logger|false Logger instance. */
	public static $log = false;

	/** @var bool Avoid registering duplicate hooks when the gateway is instantiated more than once. */
	protected static $hooks_registered = false;

	/** @var bool */
	protected $testmode = false;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = 'busha';
		$this->has_fields         = true;
		$this->method_title       = __( 'Busha', 'busha-pay-woocommerce' );
		$this->method_description = __( 'Accept cryptocurrency payments through Busha payment requests.', 'busha-pay-woocommerce' );
		$this->order_button_text  = __( 'Place order', 'busha-pay-woocommerce' );
		$this->supports           = self::get_supported_features();

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title', __( 'Busha', 'busha-pay-woocommerce' ) );
		$this->description = $this->get_option( 'description', __( 'Pay with Busha using your preferred configured crypto payment option.', 'busha-pay-woocommerce' ) );
		$this->debug       = 'yes' === $this->get_option( 'debug', 'no' );
		$this->testmode    = 'yes' === $this->get_option( 'testmode', 'yes' );

		self::$log_enabled = $this->debug;

		if ( ! self::$hooks_registered ) {
			add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
			add_action( 'woocommerce_api_wc_gateway_busha', array( $this, 'handle_webhook' ) );
			add_action( 'admin_enqueue_scripts', array( $this, 'busha_admin_scripts' ) );
			add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'maybe_sync_order_on_thankyou' ), 5 );
			add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'render_thankyou_content' ), 20 );

			self::$hooks_registered = true;
		}
	}

	/**
	 * Register admin assets for the gateway settings page.
	 */
	public function busha_admin_scripts() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || 'woocommerce_page_wc-settings' !== $screen->id ) {
			return;
		}

		wp_enqueue_script(
			'woocommerce_busha_admin',
			plugins_url( 'assets/js/admin-busha.js', __FILE__ ),
			array( 'jquery' ),
			defined( 'BUSHA_WC_VERSION' ) ? BUSHA_WC_VERSION : '2.0.0',
			true
		);
	}

	/**
	 * Gateway logger.
	 *
	 * @param string $message Log message.
	 * @param string $level   Optional log level.
	 */
	public static function log( $message, $level = 'info' ) {
		if ( self::$log_enabled ) {
			if ( empty( self::$log ) ) {
				self::$log = wc_get_logger();
			}

			self::$log->log( $level, $message, array( 'source' => 'busha' ) );
		}
	}

	/**
	 * Gateway settings fields.
	 */
	public function init_form_fields() {
		$webhook_url = $this->get_webhook_url();

		$this->form_fields = array(
			'enabled'                => array(
				'title'   => __( 'Enable/Disable', 'woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable Busha payments', 'busha-pay-woocommerce' ),
				'default' => 'yes',
			),
			'title'                  => array(
				'title'       => __( 'Title', 'woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Title shown to customers at checkout.', 'busha-pay-woocommerce' ),
				'default'     => __( 'Busha', 'busha-pay-woocommerce' ),
				'desc_tip'    => true,
			),
			'description'            => array(
				'title'       => __( 'Description', 'woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'Description shown to customers at checkout.', 'busha-pay-woocommerce' ),
				'default'     => __( 'Pay with Busha using one of the configured crypto payment options.', 'busha-pay-woocommerce' ),
				'desc_tip'    => true,
			),
			'testmode'               => array(
				'title'       => __( 'Sandbox mode', 'busha-pay-woocommerce' ),
				'label'       => __( 'Use Busha sandbox credentials', 'busha-pay-woocommerce' ),
				'type'        => 'checkbox',
				'description' => __( 'Enable sandbox mode for testing against the Busha sandbox environment.', 'busha-pay-woocommerce' ),
				'default'     => 'yes',
				'desc_tip'    => true,
			),
			'sandbox_public_key'     => array(
				'title'       => __( 'Sandbox Public API Key', 'busha-pay-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Used to create and retrieve sandbox payment requests.', 'busha-pay-woocommerce' ),
			),
			'sandbox_webhook_secret' => array(
				'title'       => __( 'Sandbox Webhook Secret', 'busha-pay-woocommerce' ),
				'type'        => 'text',
				'description' => sprintf(
					/* translators: %s webhook URL. */
					__( 'Register this WooCommerce webhook URL in Busha sandbox and paste the shared secret here: %s', 'busha-pay-woocommerce' ),
					'<code>' . esc_html( $webhook_url ) . '</code>'
				),
			),
			'live_public_key'        => array(
				'title'       => __( 'Live Public API Key', 'busha-pay-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Used to create and retrieve live payment requests.', 'busha-pay-woocommerce' ),
			),
			'live_webhook_secret'    => array(
				'title'       => __( 'Live Webhook Secret', 'busha-pay-woocommerce' ),
				'type'        => 'text',
				'description' => sprintf(
					/* translators: %s webhook URL. */
					__( 'Register this WooCommerce webhook URL in Busha and paste the shared secret here: %s', 'busha-pay-woocommerce' ),
					'<code>' . esc_html( $webhook_url ) . '</code>'
				),
			),
			'payment_options'        => array(
				'title'       => __( 'Payment Options', 'busha-pay-woocommerce' ),
				'type'        => 'textarea',
				'description' => __(
					'One option per line in this format: Label|Source Currency|Network|Target Currency. Example: USDT (TRON)|USDT|TRX|USDT',
					'busha-pay-woocommerce'
				),
				'default'     => '',
				'desc_tip'    => false,
			),
			'debug'                  => array(
				'title'       => __( 'Debug Log', 'woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Enable logging', 'woocommerce' ),
				'default'     => 'no',
				'description' => sprintf(
					/* translators: %s log file path. */
					__( 'Log Busha API events inside %s', 'busha-pay-woocommerce' ),
					'<code>' . WC_Log_Handler_File::get_log_file_path( 'busha' ) . '</code>'
				),
			),
		);
	}

	/**
	 * Whether the gateway should be available at checkout.
	 *
	 * @return bool
	 */
	public function is_available() {
		return parent::is_available() && $this->has_valid_configuration();
	}

	/**
	 * Render gateway fields on classic checkout.
	 */
	public function payment_fields() {
		if ( $this->description ) {
			echo wp_kses_post( wpautop( $this->description ) );
		}

		$options = $this->get_available_payment_options();
		if ( empty( $options ) ) {
			echo '<p>' . esc_html__( 'Busha payment options are not configured yet. Please contact the store administrator.', 'busha-pay-woocommerce' ) . '</p>';
			return;
		}

		$selected_key = $this->get_selected_payment_option_key();
		if ( empty( $selected_key ) ) {
			$selected_key = $options[0]['key'];
		}

		echo '<fieldset id="wc-busha-payment-options" class="wc-busha-payment-options">';
		echo '<p>' . esc_html__( 'Choose how you want to pay with Busha.', 'busha-pay-woocommerce' ) . '</p>';

		foreach ( $options as $option ) {
			$input_id = 'busha-payment-option-' . esc_attr( $option['key'] );

			echo '<label for="' . esc_attr( $input_id ) . '" style="display:block;margin-bottom:0.75em;">';
			echo '<input type="radio" name="busha_payment_option" id="' . esc_attr( $input_id ) . '" value="' . esc_attr( $option['key'] ) . '" ' . checked( $selected_key, $option['key'], false ) . ' />';
			echo ' <strong>' . esc_html( self::format_payment_option_label( $option ) ) . '</strong>';
			echo '<br /><small>' . esc_html( self::get_payment_option_summary( $option ) ) . '</small>';
			echo '</label>';
		}

		echo '</fieldset>';
	}

	/**
	 * Validate checkout fields.
	 *
	 * @return bool
	 */
	public function validate_fields() {
		if ( ! $this->has_valid_configuration() ) {
			wc_add_notice( __( 'Busha is not configured correctly. Please choose a different payment method.', 'busha-pay-woocommerce' ), 'error' );
			return false;
		}

		if ( ! $this->get_selected_payment_option() ) {
			wc_add_notice( __( 'Please choose a Busha payment option.', 'busha-pay-woocommerce' ), 'error' );
			return false;
		}

		return true;
	}

	/**
	 * Create a Busha payment request and redirect to the order received page.
	 *
	 * @param int $order_id Woo order ID.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			wc_add_notice( __( 'Unable to load the order for Busha payment.', 'busha-pay-woocommerce' ), 'error' );
			return array( 'result' => 'fail' );
		}

		$selected_option = $this->get_selected_payment_option();
		if ( empty( $selected_option ) ) {
			wc_add_notice( __( 'Please choose a valid Busha payment option.', 'busha-pay-woocommerce' ), 'error' );
			return array( 'result' => 'fail' );
		}

		$this->init_api();

		$payload = $this->build_payment_request_payload( $order, $selected_option );
		$result  = Busha_API_Handler::create_payment_request( $payload );

		if ( ! $result[0] || empty( $result[1]['data'] ) || ! is_array( $result[1]['data'] ) ) {
			$message = ! empty( $result[1]['message'] )
				? $result[1]['message']
				: __( 'Busha could not create a payment request for this order.', 'busha-pay-woocommerce' );

			self::log( 'Failed to create payment request for order ' . $order->get_id() . ': ' . $message, 'error' );
			wc_add_notice( $message, 'error' );

			return array( 'result' => 'fail' );
		}

		$payment_request = $result[1]['data'];

		$this->persist_payment_request_data( $order, $payment_request, $selected_option );
		$order->update_status( 'on-hold', __( 'Awaiting Busha payment.', 'busha-pay-woocommerce' ) );
		$order->save();

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	/**
	 * Try an order-specific sync before rendering payment instructions.
	 *
	 * @param int $order_id Woo order ID.
	 */
	public function maybe_sync_order_on_thankyou( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $this->should_sync_order( $order ) ) {
			return;
		}

		$this->sync_order_with_busha( $order );
	}

	/**
	 * Render payment instructions on the thank-you page.
	 *
	 * @param int $order_id Woo order ID.
	 */
	public function render_thankyou_content( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || $this->id !== $order->get_payment_method() ) {
			return;
		}

		$payment_request_id = $order->get_meta( self::META_PAYMENT_REQUEST_ID );
		$status             = strtolower( (string) $order->get_meta( self::META_STATUS ) );
		$address            = $order->get_meta( self::META_PAYIN_ADDRESS );
		$amount             = $order->get_meta( self::META_SOURCE_AMOUNT );
		$currency           = $order->get_meta( self::META_SOURCE_CURRENCY );
		$network            = $order->get_meta( self::META_NETWORK );
		$expires_at         = $order->get_meta( self::META_EXPIRES_AT );
		$option_label       = $order->get_meta( self::META_OPTION_LABEL );

		echo '<section class="woocommerce-busha-instructions">';
		echo '<h2>' . esc_html__( 'Busha Payment Details', 'busha-pay-woocommerce' ) . '</h2>';

		if ( $order->is_paid() || 'completed' === $status ) {
			echo '<p>' . esc_html__( 'Your Busha payment has been confirmed.', 'busha-pay-woocommerce' ) . '</p>';
			echo '</section>';
			return;
		}

		echo '<p>' . esc_html__( 'Send the exact amount to the address below using your selected Busha payment option.', 'busha-pay-woocommerce' ) . '</p>';
		echo '<ul class="woocommerce-order-overview woocommerce-busha-order-overview">';

		if ( $option_label ) {
			echo '<li><strong>' . esc_html__( 'Option:', 'busha-pay-woocommerce' ) . '</strong> ' . esc_html( $option_label ) . '</li>';
		}

		if ( $amount && $currency ) {
			echo '<li><strong>' . esc_html__( 'Amount:', 'busha-pay-woocommerce' ) . '</strong> ' . esc_html( $amount . ' ' . $currency ) . '</li>';
		}

		if ( $network ) {
			echo '<li><strong>' . esc_html__( 'Network:', 'busha-pay-woocommerce' ) . '</strong> ' . esc_html( $network ) . '</li>';
		}

		if ( $address ) {
			echo '<li><strong>' . esc_html__( 'Address:', 'busha-pay-woocommerce' ) . '</strong> <code>' . esc_html( $address ) . '</code></li>';
		}

		if ( $expires_at ) {
			echo '<li><strong>' . esc_html__( 'Expires:', 'busha-pay-woocommerce' ) . '</strong> ' . esc_html( $this->format_date_for_display( $expires_at ) ) . '</li>';
		}

		if ( $status ) {
			echo '<li><strong>' . esc_html__( 'Busha Status:', 'busha-pay-woocommerce' ) . '</strong> ' . esc_html( $status ) . '</li>';
		}

		if ( $payment_request_id ) {
			echo '<li><strong>' . esc_html__( 'Payment Request ID:', 'busha-pay-woocommerce' ) . '</strong> ' . esc_html( $payment_request_id ) . '</li>';
		}

		echo '</ul>';
		echo '<p>' . esc_html__( 'This page will reflect payment confirmation after Busha sends a webhook or the next status refresh completes.', 'busha-pay-woocommerce' ) . '</p>';
		echo '</section>';
	}

	/**
	 * Sync all pending Busha orders from the scheduled job.
	 */
	public function sync_pending_orders() {
		$this->init_api();

		$orders = wc_get_orders(
			array(
				'payment_method' => $this->id,
				'status'         => array( 'on-hold', 'pending' ),
				'limit'          => -1,
				'return'         => 'objects',
				'meta_query'     => array(
					array(
						'key'     => self::META_PAYMENT_REQUEST_ID,
						'compare' => 'EXISTS',
					),
				),
			)
		);

		foreach ( $orders as $order ) {
			$this->sync_order_with_busha( $order );
		}
	}

	/**
	 * Sync a single order with Busha.
	 *
	 * @param WC_Order|mixed $order Order object.
	 * @return bool
	 */
	public function sync_order_with_busha( $order ) {
		if ( ! $this->should_sync_order( $order ) ) {
			return false;
		}

		$payment_request_id = $order->get_meta( self::META_PAYMENT_REQUEST_ID );
		if ( empty( $payment_request_id ) ) {
			return false;
		}

		$this->init_api();

		$result = Busha_API_Handler::retrieve_payment_request( $payment_request_id );
		if ( ! $result[0] || empty( $result[1]['data'] ) || ! is_array( $result[1]['data'] ) ) {
			$message = ! empty( $result[1]['message'] )
				? $result[1]['message']
				: __( 'Unknown Busha retrieval error.', 'busha-pay-woocommerce' );

			self::log( 'Failed to retrieve payment request ' . $payment_request_id . ' for order ' . $order->get_id() . ': ' . $message, 'warning' );
			return false;
		}

		$this->update_order_from_payment_request( $order, $result[1]['data'], 'api' );
		return true;
	}

	/**
	 * Handle the WooCommerce Busha webhook endpoint.
	 */
	public function handle_webhook() {
		$payload = file_get_contents( 'php://input' );

		if ( empty( $payload ) ) {
			wp_die( 'Missing payload.', 'Busha Webhook', array( 'response' => 400 ) );
		}

		if ( ! $this->validate_webhook_signature( $payload ) ) {
			wp_die( 'Invalid signature.', 'Busha Webhook', array( 'response' => 401 ) );
		}

		$data = json_decode( $payload, true );
		if ( ! is_array( $data ) || empty( $data['data'] ) || ! is_array( $data['data'] ) ) {
			wp_die( 'Invalid payload.', 'Busha Webhook', array( 'response' => 400 ) );
		}

		if ( empty( $data['data']['status'] ) && ! empty( $data['event'] ) && 0 === strpos( $data['event'], 'payment_request.' ) ) {
			$data['data']['status'] = substr( $data['event'], strlen( 'payment_request.' ) );
		}

		self::log( 'Webhook received: ' . wp_json_encode( $data ) );

		$order = $this->find_order_for_payment_request( $data['data'] );
		if ( ! $order instanceof WC_Order ) {
			self::log( 'Webhook order lookup failed for payload: ' . wp_json_encode( $data['data'] ), 'warning' );
			wp_die( 'Order not found.', 'Busha Webhook', array( 'response' => 404 ) );
		}

		$this->update_order_from_payment_request( $order, $data['data'], 'webhook' );

		status_header( 200 );
		exit;
	}

	/**
	 * Validate the webhook HMAC signature.
	 *
	 * @param string $payload Raw request body.
	 * @return bool
	 */
	public function validate_webhook_signature( $payload ) {
		if ( empty( $_SERVER['HTTP_X_BU_SIGNATURE'] ) ) {
			return false;
		}

		$signature = base64_decode( trim( (string) wp_unslash( $_SERVER['HTTP_X_BU_SIGNATURE'] ) ), true );
		if ( false === $signature ) {
			return false;
		}

		foreach ( $this->get_candidate_webhook_secrets() as $secret ) {
			$expected = hash_hmac( 'sha256', $payload, $secret, true );

			if ( hash_equals( $expected, $signature ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Initialize the Busha API client.
	 */
	protected function init_api() {
		include_once dirname( __FILE__ ) . '/includes/class-busha-api-handler.php';

		Busha_API_Handler::$log = get_class( $this ) . '::log';
		Busha_API_Handler::set_credentials( $this->get_active_api_url(), $this->get_active_public_key() );
	}

	/**
	 * Return the active public key for the selected mode.
	 *
	 * @return string
	 */
	public function get_active_public_key() {
		return trim(
			(string) (
				$this->testmode
					? $this->get_option( 'sandbox_public_key', '' )
					: $this->get_option( 'live_public_key', '' )
			)
		);
	}

	/**
	 * Return parsed payment options from settings.
	 *
	 * @return array
	 */
	public function get_available_payment_options() {
		return self::parse_payment_options( $this->get_option( 'payment_options', '' ) );
	}

	/**
	 * Get a list of features supported by the gateway.
	 *
	 * @return array
	 */
	public static function get_supported_features() {
		return array( 'products' );
	}

	/**
	 * Parse payment options from the admin textarea.
	 *
	 * @param string $raw Raw textarea value.
	 * @return array
	 */
	public static function parse_payment_options( $raw ) {
		$options = array();
		$lines   = preg_split( '/\r\n|\r|\n/', (string) $raw );

		foreach ( $lines as $index => $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}

			$parts = array_map( 'trim', explode( '|', $line ) );
			if ( 4 !== count( $parts ) ) {
				continue;
			}

			list( $label, $source_currency, $network, $target_currency ) = $parts;

			if ( '' === $label || '' === $source_currency || '' === $network || '' === $target_currency ) {
				continue;
			}

			$options[] = array(
				'key'             => self::build_payment_option_key( $label, $source_currency, $network, $target_currency, $index ),
				'label'           => sanitize_text_field( $label ),
				'source_currency' => strtoupper( sanitize_text_field( $source_currency ) ),
				'network'         => strtoupper( sanitize_text_field( $network ) ),
				'target_currency' => strtoupper( sanitize_text_field( $target_currency ) ),
			);
		}

		return $options;
	}

	/**
	 * Format the customer-facing label for a payment option.
	 *
	 * @param array $option Parsed payment option.
	 * @return string
	 */
	public static function format_payment_option_label( $option ) {
		return ! empty( $option['label'] ) ? $option['label'] : self::get_payment_option_summary( $option );
	}

	/**
	 * Format a short payment option summary.
	 *
	 * @param array $option Parsed payment option.
	 * @return string
	 */
	public static function get_payment_option_summary( $option ) {
		return sprintf(
			'%1$s on %2$s -> %3$s',
			strtoupper( (string) $option['source_currency'] ),
			strtoupper( (string) $option['network'] ),
			strtoupper( (string) $option['target_currency'] )
		);
	}

	/**
	 * Return the gateway webhook URL.
	 *
	 * @return string
	 */
	public function get_webhook_url() {
		return add_query_arg( 'wc-api', 'WC_Gateway_Busha', home_url( '/', 'https' ) );
	}

	/**
	 * Decide whether the gateway has enough configuration to be used.
	 *
	 * @return bool
	 */
	protected function has_valid_configuration() {
		return '' !== $this->get_active_public_key() && ! empty( $this->get_available_payment_options() );
	}

	/**
	 * Get the active Busha API base URL.
	 *
	 * @return string
	 */
	protected function get_active_api_url() {
		return $this->testmode ? 'https://api.sandbox.busha.so' : 'https://api.busha.io';
	}

	/**
	 * Build the payment request payload expected by Busha.
	 *
	 * @param WC_Order $order           Woo order.
	 * @param array    $selected_option Parsed payment option.
	 * @return array
	 */
	protected function build_payment_request_payload( WC_Order $order, $selected_option ) {
		return array(
			'quote_amount'    => wc_format_decimal( $order->get_total(), wc_get_price_decimals() ),
			'quote_currency'  => $order->get_currency(),
			'source_currency' => $selected_option['source_currency'],
			'target_currency' => $selected_option['target_currency'],
			'pay_in'          => array(
				'type'    => 'address',
				'network' => $selected_option['network'],
			),
			'additional_info' => array_filter(
				array(
					'email'        => $order->get_billing_email(),
					'phone_number' => $order->get_billing_phone(),
				)
			),
			'reference'       => $this->build_reference( $order ),
			'dry_run'         => false,
		);
	}

	/**
	 * Resolve the selected payment option from the request.
	 *
	 * @return array|null
	 */
	protected function get_selected_payment_option() {
		$selected_key = $this->get_selected_payment_option_key();

		foreach ( $this->get_available_payment_options() as $option ) {
			if ( $option['key'] === $selected_key ) {
				return $option;
			}
		}

		return null;
	}

	/**
	 * Read the selected option key from the checkout request.
	 *
	 * @return string
	 */
	protected function get_selected_payment_option_key() {
		if ( isset( $_POST['busha_payment_option'] ) ) {
			return sanitize_text_field( wp_unslash( $_POST['busha_payment_option'] ) );
		}

		return '';
	}

	/**
	 * Build a deterministic Busha reference for the order.
	 *
	 * @param WC_Order $order Woo order.
	 * @return string
	 */
	protected function build_reference( WC_Order $order ) {
		return sprintf(
			'wc-order-%1$d-%2$s',
			$order->get_id(),
			substr( hash( 'sha256', $order->get_order_key() ), 0, 12 )
		);
	}

	/**
	 * Save Busha payment request data onto the order.
	 *
	 * @param WC_Order   $order           Woo order.
	 * @param array      $payment_request Busha payment request object.
	 * @param array|null $selected_option Selected option when creating the payment.
	 */
	protected function persist_payment_request_data( WC_Order $order, $payment_request, $selected_option = null ) {
		$payment_request = $this->normalize_payment_request( $payment_request );
		$pay_in          = ! empty( $payment_request['pay_in'] ) && is_array( $payment_request['pay_in'] ) ? $payment_request['pay_in'] : array();

		$payment_request_id = ! empty( $payment_request['id'] ) ? (string) $payment_request['id'] : (string) $order->get_meta( self::META_PAYMENT_REQUEST_ID );
		$reference          = ! empty( $payment_request['reference'] ) ? (string) $payment_request['reference'] : (string) $order->get_meta( self::META_REFERENCE );
		$status             = isset( $payment_request['status'] ) ? (string) $payment_request['status'] : (string) $order->get_meta( self::META_STATUS );
		$source_currency    = ! empty( $payment_request['source_currency'] ) ? (string) $payment_request['source_currency'] : (string) $order->get_meta( self::META_SOURCE_CURRENCY );
		$target_currency    = ! empty( $payment_request['target_currency'] ) ? (string) $payment_request['target_currency'] : (string) $order->get_meta( self::META_TARGET_CURRENCY );
		$network            = ! empty( $pay_in['network'] ) ? (string) $pay_in['network'] : (string) $order->get_meta( self::META_NETWORK );
		$source_amount      = isset( $payment_request['source_amount'] ) ? (string) $payment_request['source_amount'] : (string) $order->get_meta( self::META_SOURCE_AMOUNT );
		$target_amount      = isset( $payment_request['target_amount'] ) ? (string) $payment_request['target_amount'] : (string) $order->get_meta( self::META_TARGET_AMOUNT );
		$quote_amount       = isset( $payment_request['quote_amount'] ) ? (string) $payment_request['quote_amount'] : (string) $order->get_meta( self::META_QUOTE_AMOUNT );
		$quote_currency     = ! empty( $payment_request['quote_currency'] ) ? (string) $payment_request['quote_currency'] : (string) $order->get_meta( self::META_QUOTE_CURRENCY );
		$expires_at         = ! empty( $payment_request['expires_at'] ) ? (string) $payment_request['expires_at'] : (string) $order->get_meta( self::META_EXPIRES_AT );
		$payin_address      = ! empty( $pay_in['address'] ) ? (string) $pay_in['address'] : (string) $order->get_meta( self::META_PAYIN_ADDRESS );

		if ( '' === $reference ) {
			$reference = $this->build_reference( $order );
		}

		if ( '' === $source_currency && ! empty( $selected_option['source_currency'] ) ) {
			$source_currency = (string) $selected_option['source_currency'];
		}

		if ( '' === $target_currency && ! empty( $selected_option['target_currency'] ) ) {
			$target_currency = (string) $selected_option['target_currency'];
		}

		if ( '' === $network && ! empty( $selected_option['network'] ) ) {
			$network = (string) $selected_option['network'];
		}

		if ( '' === $quote_amount ) {
			$quote_amount = wc_format_decimal( $order->get_total(), wc_get_price_decimals() );
		}

		if ( '' === $quote_currency ) {
			$quote_currency = $order->get_currency();
		}

		if ( $this->is_empty_expiry_value( $expires_at ) && ! empty( $pay_in['expires_at'] ) ) {
			$expires_at = (string) $pay_in['expires_at'];
		}

		$order->update_meta_data( self::META_PAYMENT_REQUEST_ID, sanitize_text_field( $payment_request_id ) );
		$order->update_meta_data( self::META_REFERENCE, sanitize_text_field( $reference ) );
		$order->update_meta_data( self::META_STATUS, strtolower( sanitize_text_field( $status ) ) );
		$order->update_meta_data( self::META_SOURCE_CURRENCY, strtoupper( sanitize_text_field( $source_currency ) ) );
		$order->update_meta_data( self::META_TARGET_CURRENCY, strtoupper( sanitize_text_field( $target_currency ) ) );
		$order->update_meta_data( self::META_NETWORK, strtoupper( sanitize_text_field( $network ) ) );
		$order->update_meta_data( self::META_SOURCE_AMOUNT, sanitize_text_field( $source_amount ) );
		$order->update_meta_data( self::META_TARGET_AMOUNT, sanitize_text_field( $target_amount ) );
		$order->update_meta_data( self::META_QUOTE_AMOUNT, sanitize_text_field( $quote_amount ) );
		$order->update_meta_data( self::META_QUOTE_CURRENCY, strtoupper( sanitize_text_field( $quote_currency ) ) );
		$order->update_meta_data( self::META_EXPIRES_AT, sanitize_text_field( $expires_at ) );
		$order->update_meta_data( self::META_PAYIN_ADDRESS, sanitize_text_field( $payin_address ) );
		$order->update_meta_data( self::META_LAST_SYNCED_AT, gmdate( 'c' ) );

		if ( ! empty( $selected_option['key'] ) ) {
			$order->update_meta_data( self::META_OPTION_KEY, sanitize_text_field( $selected_option['key'] ) );
			$order->update_meta_data( self::META_OPTION_LABEL, sanitize_text_field( self::format_payment_option_label( $selected_option ) ) );
		}
	}

	/**
	 * Update the Woo order state using the latest Busha payment request data.
	 *
	 * @param WC_Order $order           Woo order.
	 * @param array    $payment_request Busha payment request object.
	 * @param string   $source          Sync source.
	 */
	protected function update_order_from_payment_request( WC_Order $order, $payment_request, $source ) {
		$payment_request = $this->normalize_payment_request( $payment_request );
		$previous_status = strtolower( (string) $order->get_meta( self::META_STATUS ) );
		$current_status  = strtolower( sanitize_text_field( (string) ( $payment_request['status'] ?? '' ) ) );

		$this->persist_payment_request_data( $order, $payment_request );

		if ( '' === $current_status ) {
			$order->save();
			return;
		}

		$note = $this->build_status_note( $current_status, $source );

		switch ( $current_status ) {
			case 'pending':
			case 'processing':
				if ( ! $order->is_paid() && 'on-hold' !== $order->get_status() ) {
					$order->update_status( 'on-hold', $note );
				} elseif ( $previous_status !== $current_status ) {
					$order->add_order_note( $note );
				}
				break;

			case 'completed':
				if ( ! $order->is_paid() ) {
					$order->payment_complete( sanitize_text_field( (string) ( $payment_request['id'] ?? '' ) ) );
					$order->add_order_note( $note );
				} elseif ( $previous_status !== $current_status ) {
					$order->add_order_note( $note );
				}
				break;

			case 'expired':
			case 'cancelled':
				if ( ! $order->is_paid() && ! in_array( $order->get_status(), array( 'cancelled', 'failed', 'refunded' ), true ) ) {
					$order->update_status( 'cancelled', $note );
				} elseif ( $previous_status !== $current_status ) {
					$order->add_order_note( $note );
				}
				break;

			case 'failed':
				if ( ! $order->is_paid() && 'failed' !== $order->get_status() ) {
					$order->update_status( 'failed', $note );
				} elseif ( $previous_status !== $current_status ) {
					$order->add_order_note( $note );
				}
				break;

			default:
				if ( $previous_status !== $current_status ) {
					$order->add_order_note( $note );
				}
				break;
		}

		$order->save();
	}

	/**
	 * Locate the Woo order for a Busha payment request.
	 *
	 * @param array $payment_request Busha payment request object.
	 * @return WC_Order|null
	 */
	protected function find_order_for_payment_request( $payment_request ) {
		$payment_request = $this->normalize_payment_request( $payment_request );

		if ( ! empty( $payment_request['id'] ) ) {
			$order = $this->find_order_by_meta( self::META_PAYMENT_REQUEST_ID, $payment_request['id'] );
			if ( $order instanceof WC_Order ) {
				return $order;
			}
		}

		if ( ! empty( $payment_request['reference'] ) ) {
			$order = $this->find_order_by_meta( self::META_REFERENCE, $payment_request['reference'] );
			if ( $order instanceof WC_Order ) {
				return $order;
			}
		}

		return null;
	}

	/**
	 * Query a Woo order by one meta field.
	 *
	 * @param string $meta_key   Meta key.
	 * @param string $meta_value Meta value.
	 * @return WC_Order|null
	 */
	protected function find_order_by_meta( $meta_key, $meta_value ) {
		$orders = wc_get_orders(
			array(
				'payment_method' => $this->id,
				'limit'          => 1,
				'return'         => 'objects',
				'meta_query'     => array(
					array(
						'key'   => $meta_key,
						'value' => sanitize_text_field( (string) $meta_value ),
					),
				),
			)
		);

		return ! empty( $orders[0] ) ? $orders[0] : null;
	}

	/**
	 * Return webhook secrets to try while validating signatures.
	 *
	 * @return array
	 */
	protected function get_candidate_webhook_secrets() {
		$secrets = array();
		$ordered = array(
			$this->testmode ? $this->get_option( 'sandbox_webhook_secret', '' ) : $this->get_option( 'live_webhook_secret', '' ),
			$this->testmode ? $this->get_option( 'live_webhook_secret', '' ) : $this->get_option( 'sandbox_webhook_secret', '' ),
		);

		foreach ( $ordered as $secret ) {
			$secret = trim( (string) $secret );
			if ( '' !== $secret && ! in_array( $secret, $secrets, true ) ) {
				$secrets[] = $secret;
			}
		}

		return $secrets;
	}

	/**
	 * Determine whether an order should be synced with Busha.
	 *
	 * @param WC_Order|mixed $order Order object.
	 * @return bool
	 */
	protected function should_sync_order( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return false;
		}

		if ( $this->id !== $order->get_payment_method() ) {
			return false;
		}

		if ( $order->is_paid() ) {
			return false;
		}

		return '' !== (string) $order->get_meta( self::META_PAYMENT_REQUEST_ID );
	}

	/**
	 * Normalize API responses so the gateway can work with both wrapped and raw objects.
	 *
	 * @param array $payment_request Payment request payload.
	 * @return array
	 */
	protected function normalize_payment_request( $payment_request ) {
		if ( ! empty( $payment_request['data'] ) && is_array( $payment_request['data'] ) ) {
			return $payment_request['data'];
		}

		return is_array( $payment_request ) ? $payment_request : array();
	}

	/**
	 * Create a short order note for a Busha status transition.
	 *
	 * @param string $status Busha status.
	 * @param string $source Sync source.
	 * @return string
	 */
	protected function build_status_note( $status, $source ) {
		return sprintf(
			/* translators: 1: Busha status. 2: sync source. */
			__( 'Busha payment request status updated to "%1$s" via %2$s.', 'busha-pay-woocommerce' ),
			$status,
			$source
		);
	}

	/**
	 * Build a stable key for a payment option entry.
	 *
	 * @param string $label           Option label.
	 * @param string $source_currency Source currency.
	 * @param string $network         Network.
	 * @param string $target_currency Target currency.
	 * @param int    $index           Line index.
	 * @return string
	 */
	protected static function build_payment_option_key( $label, $source_currency, $network, $target_currency, $index ) {
		$base = sanitize_title( $label . '-' . $source_currency . '-' . $network . '-' . $target_currency );

		if ( '' === $base ) {
			$base = 'busha-option-' . (int) $index;
		}

		return $base . '-' . substr( md5( $label . '|' . $source_currency . '|' . $network . '|' . $target_currency . '|' . $index ), 0, 8 );
	}

	/**
	 * Format API timestamps for customer/admin display.
	 *
	 * @param string $date_value ISO8601 timestamp.
	 * @return string
	 */
	protected function format_date_for_display( $date_value ) {
		$timestamp = strtotime( (string) $date_value );
		if ( false === $timestamp ) {
			return (string) $date_value;
		}

		if ( function_exists( 'wp_date' ) ) {
			return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
		}

		return date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}

	/**
	 * Detect placeholder or missing expiry values from Busha.
	 *
	 * @param string $expires_at Expiry timestamp from Busha.
	 * @return bool
	 */
	protected function is_empty_expiry_value( $expires_at ) {
		$expires_at = trim( (string) $expires_at );

		if ( '' === $expires_at ) {
			return true;
		}

		return in_array(
			$expires_at,
			array(
				'0001-01-01T00:00:00Z',
				'0001-01-01T00:00:00.000Z',
			),
			true
		);
	}
}
