/**
 * Payment finished inside the UAPAY frame: navigate the whole window
 * to the "Continue" link's address (thank-you or order payment page).
 */
( function () {
	var link = document.getElementById( 'mrkv-uapay-continue' );

	if ( link && link.href ) {
		window.top.location.href = link.href;
	}
} )();
