( function () {
	const settings = window.wc.wcSettings.getSetting( 'mrkv_uapay_data', {} );
	const { createElement } = window.wp.element;
	const { decodeEntities } = window.wp.htmlEntities;
	const label = decodeEntities( settings.title || '' );

	const { useEffect } = window.wp.element;

	// Description is plain text from the settings; render it as text, not HTML.
	const Description = () => createElement( 'div', null, decodeEntities( settings.description || '' ) );

	// Frame mode: the Checkout block does not follow a "#…" redirect, so hand the hash to
	// assets/js/checkout-modal.js ourselves; it opens the modal and takes care of navigation.
	const Content = ( props ) => {
		const onCheckoutSuccess = props.eventRegistration && props.eventRegistration.onCheckoutSuccess;

		useEffect( () => {
			if ( ! onCheckoutSuccess ) {
				return undefined;
			}
			return onCheckoutSuccess( ( { processingResponse } ) => {
				const details = ( processingResponse && processingResponse.paymentDetails ) || {};
				const redirect = String( details.redirect || '' );
				if ( 0 !== redirect.indexOf( '#mrkv-uapay-pay=' ) ) {
					return true;
				}
				window.location.hash = redirect.slice( 1 );
				// Keep the block from redirecting while the modal is open.
				return new Promise( () => {} );
			} );
		}, [ onCheckoutSuccess ] );

		return createElement( Description );
	};

	window.wc.wcBlocksRegistry.registerPaymentMethod( {
		name: 'mrkv_uapay',
		label: createElement(
			'span',
			{ style: { display: 'inline-flex', alignItems: 'center', gap: '12px' } },
			label,
			settings.logo
				? createElement( 'img', { className: 'mrkv-uapay-logo-checkout', src: settings.logo, alt: 'UAPAY', style: { width: ( settings.logoWidth || 40 ) + 'px', height: 'auto' } } )
				: null
		),
		content: createElement( Content ),
		edit: createElement( Description ),
		canMakePayment: () => true,
		ariaLabel: label,
		supports: {
			features: settings.supports || [ 'products' ],
		},
	} );
} )();
