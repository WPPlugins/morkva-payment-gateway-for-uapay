// Order-pay page in frame mode. Normally UAPAY's redirect takes the whole window to the
// thank-you page (see MRKV_UAPAY_CALLBACK::leave()); this poll covers the case where the
// buyer pays but never presses "back to the site" inside the frame.
( function () {
	const cfg = window.MrkvUapayFrame;
	if ( ! cfg || ! window.fetch ) {
		return;
	}

	const INTERVAL = 5000;
	const MAX_POLLS = 360; // 30 minutes.
	let polls = 0;

	function poll() {
		if ( ++polls > MAX_POLLS || document.hidden ) {
			return schedule();
		}

		const body = new URLSearchParams( {
			action: 'mrkv_uapay_status',
			order_id: String( cfg.orderId ),
			key: cfg.key,
		} );

		fetch( cfg.ajaxUrl, { method: 'POST', body, credentials: 'same-origin' } )
			.then( ( r ) => r.json() )
			.then( ( res ) => {
				if ( res && res.success && res.data.done && res.data.redirect ) {
					window.location.href = res.data.redirect;
					return;
				}
				schedule();
			} )
			.catch( schedule );
	}

	function schedule() {
		if ( polls <= MAX_POLLS ) {
			window.setTimeout( poll, INTERVAL );
		}
	}

	schedule();
} )();
