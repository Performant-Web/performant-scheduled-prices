/* global perfspList */
/* eslint-disable no-alert -- Undo asks first, as the issue decides. */
( function () {
	const { apiFetch } = wp;
	const { speak } = wp.a11y;
	const text = perfspList;

	function showError( button, message ) {
		const cell = button.closest( 'td' );
		let notice = cell.querySelector( '.perfsp-error' );
		if ( ! notice ) {
			notice = document.createElement( 'div' );
			notice.className = 'notice notice-error inline perfsp-error';
			notice.appendChild( document.createElement( 'p' ) );
			cell.appendChild( notice );
		}
		notice.firstChild.textContent = message || text.failed;
		button.textContent = text.retry;
		speak( notice.firstChild.textContent, 'assertive' );
	}

	function done( button, action, row ) {
		const tr = button.closest( 'tr' );
		if ( 'cancel' === action ) {
			tr.remove(); // A cancelled change leaves the Pending list.
			speak( text.cancelDone );
			return;
		}
		const status = tr.querySelector( '[data-col="status"]' );
		const reason = tr.querySelector( '[data-col="reason"]' );
		if ( status ) {
			status.textContent = text.undone;
		}
		if ( reason && row && row.reason ) {
			reason.textContent = row.reason;
		}
		button.closest( 'td' ).innerHTML = '';
		speak( text.undoDone );
	}

	function copyDiagnostics( button ) {
		button.disabled = true;
		apiFetch( { path: '/performant-scheduled-prices/v1/diagnostics' } )
			.then( function ( data ) {
				return window.navigator.clipboard.writeText( data.text );
			} )
			.then( function () {
				speak( text.copied );
			} )
			.catch( function () {
				speak( text.copyFailed, 'assertive' );
			} )
			.finally( function () {
				button.disabled = false;
			} );
	}

	document.addEventListener( 'click', function ( event ) {
		const copy = event.target.closest( '[data-perfsp-copy-diagnostics]' );
		if ( copy ) {
			copyDiagnostics( copy );
			return;
		}
		const button = event.target.closest( '[data-perfsp-action]' );
		if ( ! button || button.disabled ) {
			return;
		}
		const action = button.dataset.perfspAction;
		if (
			button.dataset.confirm &&
			! window.confirm( button.dataset.confirm )
		) {
			return;
		}
		button.disabled = true;
		button.classList.add( 'updating-message' ); // WordPress's own spinner on buttons.
		apiFetch( {
			path:
				'/performant-scheduled-prices/v1/changes/' +
				button.dataset.id +
				'/' +
				action,
			method: 'POST',
		} )
			.then( function ( row ) {
				done( button, action, row );
			} )
			.catch( function ( error ) {
				showError( button, error && error.message );
			} )
			.finally( function () {
				button.disabled = false;
				button.classList.remove( 'updating-message' );
			} );
	} );
} )();
