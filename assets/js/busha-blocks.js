( function() {
	'use strict';

	if (
		! window.wc ||
		! window.wc.wcBlocksRegistry ||
		! window.wc.wcSettings ||
		! window.wp ||
		! window.wp.element
	) {
		return;
	}

	var registerPaymentMethod = window.wc.wcBlocksRegistry.registerPaymentMethod;
	if ( typeof registerPaymentMethod !== 'function' ) {
		return;
	}

	var settings = window.wc.wcSettings.getSetting( 'busha_data', {} );
	var createElement = window.wp.element.createElement;
	var Fragment = window.wp.element.Fragment;
	var useEffect = window.wp.element.useEffect;
	var useState = window.wp.element.useState;
	var decodeEntities = window.wp.htmlEntities.decodeEntities;
	var __ = window.wp.i18n.__;

	var title = decodeEntities( settings.title || 'Busha' );
	var description = decodeEntities( settings.description || '' );
	var paymentOptions = Array.isArray( settings.payment_options ) ? settings.payment_options : [];

	var Label = function() {
		return createElement( 'span', null, title );
	};

	var Content = function( props ) {
		var eventRegistration = props.eventRegistration;
		var emitResponse = props.emitResponse;
		var defaultOption = paymentOptions.length ? paymentOptions[0].key : '';
		var state = useState( defaultOption );
		var selectedOption = state[0];
		var setSelectedOption = state[1];

		useEffect(
			function() {
				if (
					! eventRegistration ||
					! eventRegistration.onPaymentSetup ||
					! emitResponse ||
					! emitResponse.responseTypes
				) {
					return function() {};
				}

				var unsubscribe = eventRegistration.onPaymentSetup( function() {
					if ( ! selectedOption ) {
						return {
							type: emitResponse.responseTypes.ERROR,
							message: __( 'Please choose a Busha payment option.', 'busha-pay-woocommerce' )
						};
					}

						return {
							type: emitResponse.responseTypes.SUCCESS,
							meta: {
								paymentMethodData: {
									busha_payment_option: selectedOption
								}
							}
						};
					} );

				return function() {
					if ( typeof unsubscribe === 'function' ) {
						unsubscribe();
					}
				};
			},
			[ eventRegistration, emitResponse, selectedOption ]
		);

		if ( ! paymentOptions.length ) {
			return createElement(
				'p',
				null,
				__( 'Busha payment options are not configured yet.', 'busha-pay-woocommerce' )
			);
		}

		return createElement(
			Fragment,
			null,
			description ? createElement( 'p', null, description ) : null,
			createElement(
				'div',
				{ className: 'wc-busha-block-options' },
				paymentOptions.map( function( option ) {
					var optionId = 'wc-busha-block-option-' + option.key;

					return createElement(
						'label',
						{
							key: option.key,
							htmlFor: optionId,
							style: { display: 'block', marginBottom: '0.75em' }
						},
						createElement( 'input', {
							type: 'radio',
							id: optionId,
							name: 'wc-busha-block-option',
							value: option.key,
							checked: selectedOption === option.key,
							onChange: function() {
								setSelectedOption( option.key );
							}
						} ),
						' ',
						createElement( 'strong', null, decodeEntities( option.label || '' ) ),
						createElement( 'br' ),
						createElement( 'small', null, decodeEntities( option.summary || '' ) )
					);
				} )
			)
		);
	};

	registerPaymentMethod( {
		name: 'busha',
		label: createElement( Label, null ),
		ariaLabel: title,
		content: createElement( Content, null ),
		edit: createElement( Content, null ),
		canMakePayment: function() {
			return paymentOptions.length > 0;
		},
		supports: {
			features: settings.supports || [ 'products' ]
		}
	} );
}() );
