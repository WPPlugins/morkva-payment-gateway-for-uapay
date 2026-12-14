( function () {
	// WooCommerce prints "Save changes" after the whole settings block, i.e. under the sidebar.
	// Move it right under the fields; without JS it simply stays where WooCommerce put it.
	const main = document.querySelector( '.mrkv-uapay-settings__main table.form-table' );
	const save = document.querySelector( '#mainform p.submit' );

	if ( main && save ) {
		main.after( save );
	}

	const cfg = window.MrkvUapayAdmin || {};

	document.querySelectorAll( '.mrkv-uapay-copy' ).forEach( ( button ) => {
		button.addEventListener( 'click', () => {
			if ( ! navigator.clipboard ) {
				return;
			}
			navigator.clipboard.writeText( button.dataset.copy ).then( () => {
				const text = button.textContent;
				button.textContent = cfg.copied || text;
				window.setTimeout( () => ( button.textContent = text ), 1500 );
			} );
		} );
	} );

	// Live preview of the checkout logo next to its select: variant, background and width.
	const logoSelect = document.getElementById( 'woocommerce_mrkv_uapay_logo' );
	const logoWidth = document.getElementById( 'woocommerce_mrkv_uapay_logo_width' );

	if ( logoSelect && cfg.logos ) {
		const preview = document.createElement( 'span' );
		preview.className = 'mrkv-uapay-logo-preview';
		const img = document.createElement( 'img' );
		img.alt = 'UAPAY';
		preview.appendChild( img );
		logoSelect.insertAdjacentElement( 'afterend', preview );

		const update = () => {
			const variant = logoSelect.value;
			const width = Math.min( 200, Math.max( 16, parseInt( logoWidth && logoWidth.value, 10 ) || 40 ) );
			preview.hidden = ! cfg.logos[ variant ];
			preview.classList.toggle( 'is-dark', 'dark' === variant );
			if ( cfg.logos[ variant ] ) {
				img.src = cfg.logos[ variant ];
				img.style.width = width + 'px';
			}
		};

		logoSelect.addEventListener( 'change', update );
		if ( logoWidth ) {
			logoWidth.addEventListener( 'input', update );
		}
		update();
	}

	const test = document.querySelector( '.mrkv-uapay-test' );
	const result = document.querySelector( '.mrkv-uapay-test-result' );

	if ( test && result ) {
		test.addEventListener( 'click', () => {
			test.disabled = true;
			result.className = 'mrkv-uapay-test-result';
			result.textContent = cfg.checking || '…';

			const body = new URLSearchParams( { action: 'mrkv_uapay_test', nonce: cfg.nonce } );

			fetch( cfg.ajaxUrl, { method: 'POST', body, credentials: 'same-origin' } )
				.then( ( r ) => r.json() )
				.then( ( res ) => {
					result.classList.add( res.success ? 'is-ok' : 'is-error' );
					result.textContent = ( res.data && res.data.message ) || '';
				} )
				.catch( ( e ) => {
					result.classList.add( 'is-error' );
					result.textContent = String( e );
				} )
				.finally( () => ( test.disabled = false ) );
		} );
	}
} )();
