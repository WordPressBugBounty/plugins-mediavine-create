/* The wp-admin "Interactive Mode is off" notice (PHP Interactive_Mode_Notice). */
( function () {
	var data = window.creInteractiveModeNotice;
	var notice = document.getElementById( 'cre-interactive-mode-notice' );
	if ( ! data || ! notice ) {
		return;
	}

	var title = document.getElementById( 'cre-interactive-mode-title' );
	var error = notice.querySelector( '[data-cre-error]' );
	var buttons = notice.querySelectorAll( '[data-cre-save]' );
	var saving = false;

	function save( button ) {
		var on = 'on' === button.getAttribute( 'data-cre-save' );
		var label = button.textContent;

		if ( saving ) {
			return;
		}
		saving = true;
		error.textContent = '';
		button.textContent = data.saving;

		window
			.fetch( data.url, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': data.nonce },
				body: JSON.stringify( { id: data.id, slug: data.slug, value: on } ),
			} )
			.then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( response.status );
				}
				title.textContent = on ? data.turnedOn : data.declined;
				notice.querySelectorAll( '[data-cre-details], .cre-brand-actions' ).forEach( function ( part ) {
					part.remove();
				} );
				// The pressed button is gone: move focus to what replaced it.
				title.focus();
			} )
			.catch( function () {
				saving = false;
				button.textContent = label;
				error.textContent = data.error;
			} );
	}

	buttons.forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			save( button );
		} );
	} );
} )();
