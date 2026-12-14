// Frame mode on the checkout: process_payment() answers with "#mrkv-uapay-pay=<order id>:<order key>"
// instead of a page URL. WooCommerce (classic and block checkout) "redirects" to that hash without
// reloading, and this script opens the UAPAY form in a modal on the same page.
// After paying, the UAPAY redirect inside the frame takes the whole window to the thank-you page
// (MRKV_UAPAY_CALLBACK::leave()); the poll below covers a buyer who never presses "back to the site".
// Closing the modal goes to the order payment page, where the buyer can try again.
( function () {
	const cfg = window.MrkvUapayModal || {};
	const HASH = /^#mrkv-uapay-pay=(\d+):([A-Za-z0-9_]+)$/;
	const POLL_MS = 5000;
	let opened = false;

	function status( orderId, key ) {
		const body = new URLSearchParams( { action: 'mrkv_uapay_status', order_id: String( orderId ), key } );
		return fetch( cfg.ajaxUrl, { method: 'POST', body, credentials: 'same-origin' } ).then( ( r ) => r.json() );
	}

	function poll( orderId, key ) {
		window.setTimeout( () => {
			status( orderId, key )
				.then( ( res ) => {
					if ( res && res.success && res.data.done && res.data.redirect ) {
						window.location.href = res.data.redirect;
						return;
					}
					poll( orderId, key );
				} )
				.catch( () => poll( orderId, key ) );
		}, POLL_MS );
	}

	function open( url, cancelUrl, orderId, key ) {
		const overlay = document.createElement( 'div' );
		overlay.className = 'mrkv-uapay-modal';
		overlay.setAttribute( 'role', 'dialog' );
		overlay.setAttribute( 'aria-modal', 'true' );
		overlay.setAttribute( 'aria-label', cfg.title || 'UAPAY' );

		const box = document.createElement( 'div' );
		box.className = 'mrkv-uapay-modal__box';

		const close = document.createElement( 'button' );
		close.type = 'button';
		close.className = 'mrkv-uapay-modal__close';
		close.setAttribute( 'aria-label', cfg.close || 'Close' );
		close.textContent = '×';

		const frame = document.createElement( 'iframe' );
		frame.className = 'mrkv-uapay-modal__frame';
		frame.src = url;
		frame.allow = 'payment';
		frame.title = cfg.title || 'UAPAY';

		const fallback = document.createElement( 'p' );
		fallback.className = 'mrkv-uapay-modal__fallback';
		fallback.append( ( cfg.fallback || '' ) + ' ' );
		const link = document.createElement( 'a' );
		link.href = url;
		link.target = '_top';
		link.textContent = cfg.fallbackLink || url;
		fallback.appendChild( link );

		box.append( close, frame, fallback );
		overlay.appendChild( box );
		document.body.appendChild( overlay );
		document.documentElement.classList.add( 'mrkv-uapay-modal-open' );
		close.focus();

		const leave = () => {
			window.location.href = cancelUrl;
		};
		close.addEventListener( 'click', leave );
		document.addEventListener( 'keydown', ( e ) => {
			if ( 'Escape' === e.key ) {
				leave();
			}
		} );

		poll( orderId, key );
	}

	function handle() {
		const m = window.location.hash.match( HASH );
		if ( ! m || opened ) {
			return;
		}
		opened = true;
		const [ , orderId, key ] = m;
		// Drop the hash so a reload does not reopen a stale invoice.
		window.history.replaceState( null, '', window.location.pathname + window.location.search );

		status( orderId, key )
			.then( ( res ) => {
				if ( ! res || ! res.success ) {
					throw new Error( 'status' );
				}
				if ( res.data.done && res.data.redirect ) {
					window.location.href = res.data.redirect;
				} else if ( res.data.url ) {
					open( res.data.url, res.data.cancel, orderId, key );
				} else {
					window.location.href = res.data.cancel;
				}
			} )
			.catch( () => {
				opened = false;
				window.location.reload();
			} );
	}

	window.addEventListener( 'hashchange', handle );
	handle();
} )();
