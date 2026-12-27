/* global perfspSchedule */
( function () {
	const { apiFetch } = wp;
	const { speak } = wp.a11y;
	const cfg = perfspSchedule;
	const text = cfg.text;
	const base = '/performant-scheduled-prices/v1';
	const $ = ( id ) => document.getElementById( id );

	const batch = []; // { id, name, regular, sale, price }
	let preview = null;
	let shown = {};
	let timer = null;

	function el( tag, props, children ) {
		const node = document.createElement( tag );
		Object.assign( node, props || {} );
		( children || [] ).forEach( ( child ) =>
			node.appendChild(
				'string' === typeof child
					? document.createTextNode( child )
					: child
			)
		);
		return node;
	}

	function show( message, type, retry ) {
		const box = $( 'perfsp-messages' );
		box.textContent = '';
		if ( ! message ) {
			return;
		}
		const p = el( 'p', { textContent: message } );
		if ( retry ) {
			p.appendChild( document.createTextNode( ' ' ) );
			p.appendChild(
				el( 'button', {
					type: 'button',
					className: 'button',
					textContent: text.retry,
					onclick: retry,
				} )
			);
		}
		box.appendChild(
			el( 'div', { className: 'notice inline notice-' + type }, [ p ] )
		);
		speak( message, 'assertive' );
	}

	function fail( error, retry ) {
		show( ( error && error.message ) || text.failed, 'error', retry );
	}

	function priceCell( item ) {
		const cell = el( 'td', { textContent: item.regular } );
		if ( item.sale ) {
			cell.appendChild( el( 'br' ) );
			cell.appendChild(
				el( 'em', { textContent: text.onSale + ' ' + item.sale } )
			);
		}
		return cell;
	}

	function renderBatch() {
		const table = $( 'perfsp-batch' );
		const body = table.querySelector( 'tbody' );
		body.textContent = '';
		batch.forEach( ( item, index ) => {
			const input = el( 'input', {
				type: 'text',
				value: item.price,
				className: 'small-text',
				inputMode: 'decimal',
			} );
			input.setAttribute( 'aria-label', item.name );
			input.addEventListener( 'input', () => {
				item.price = input.value;
			} );
			body.appendChild(
				el( 'tr', {}, [
					el( 'td', { textContent: item.name } ),
					priceCell( item ),
					el( 'td', {}, [ input ] ),
					el( 'td', {}, [
						el( 'button', {
							type: 'button',
							className: 'button-link',
							textContent: text.remove,
							onclick: () => {
								batch.splice( index, 1 );
								renderBatch();
							},
						} ),
					] ),
				] )
			);
		} );
		table.hidden = ! batch.length;
		$( 'perfsp-preview' ).disabled = ! batch.length;
	}

	function renderResults( products ) {
		const box = $( 'perfsp-results' );
		box.textContent = '';
		if ( ! products ) {
			return;
		}
		if ( ! products.length ) {
			box.appendChild( el( 'p', { textContent: text.noResults } ) );
			return;
		}
		const full = batch.length >= cfg.maxItems;
		if ( full ) {
			box.appendChild( el( 'p', { textContent: text.full } ) );
		}
		const list = el( 'ul' );
		products.forEach( ( product ) => {
			const added = batch.some( ( item ) => item.id === product.id );
			const li = el( 'li', {
				textContent:
					product.name +
					( product.sku ? ' (' + product.sku + ')' : '' ) +
					' — ' +
					product.regular_price +
					' ',
			} );
			if ( product.waiting ) {
				li.appendChild(
					el( 'em', { textContent: text.waiting + ' ' } )
				);
			}
			if ( ! added ) {
				li.appendChild(
					el( 'button', {
						type: 'button',
						className: 'button',
						textContent: text.add,
						disabled: full,
						onclick: () => {
							batch.push( {
								id: product.id,
								name: product.name,
								regular: product.regular_price,
								sale: product.sale_price,
								price: '',
							} );
							renderBatch();
							renderResults( products );
						},
					} )
				);
			}
			list.appendChild( li );
		} );
		box.appendChild( list );
	}

	function search() {
		const term = $( 'perfsp-search' ).value.trim();
		if ( term.length < 2 ) {
			renderResults( null );
			return;
		}
		apiFetch( {
			path: base + '/products?search=' + encodeURIComponent( term ),
		} )
			.then( renderResults )
			.catch( ( error ) => fail( error, search ) );
	}

	function payload( extra ) {
		return Object.assign(
			{
				items: batch.map( ( item ) => ( {
					product_id: item.id,
					new_price: item.price.trim(),
				} ) ),
				date: $( 'perfsp-date' ).value,
				time: $( 'perfsp-time' ).value,
			},
			extra
		);
	}

	function renderPreview( data ) {
		preview = data;
		const panel = $( 'perfsp-preview-panel' );
		panel.textContent = '';
		panel.appendChild( el( 'h2', { textContent: data.summary } ) );
		panel.appendChild( el( 'p', { textContent: data.when } ) );
		const body = el( 'tbody' );
		data.rows.forEach( ( row ) => {
			const notes = el( 'td' );
			row.errors.forEach( ( message ) =>
				notes.appendChild(
					el( 'div', {
						className: 'perfsp-error',
						textContent: message,
					} )
				)
			);
			row.warnings.forEach( ( message ) =>
				notes.appendChild( el( 'div', { textContent: message } ) )
			);
			if ( row.changed ) {
				notes.appendChild(
					el( 'strong', { textContent: text.changed } )
				);
			}
			body.appendChild(
				el( 'tr', {}, [
					el( 'td', { textContent: row.name } ),
					el( 'td', {
						textContent: row.old_price + ' → ' + row.new_price,
					} ),
					notes,
				] )
			);
		} );
		const head = el( 'thead', {}, [
			el(
				'tr',
				{},
				[ text.product, text.oldNew, text.notes ].map( ( t ) =>
					el( 'th', { scope: 'col', textContent: t } )
				)
			),
		] );
		panel.appendChild(
			el( 'table', { className: 'wp-list-table widefat fixed striped' }, [
				head,
				body,
			] )
		);
		panel.appendChild(
			el( 'p', {}, [
				el( 'button', {
					type: 'button',
					id: 'perfsp-confirm',
					className: 'button button-primary',
					textContent: text.confirm,
					disabled: ! data.valid_count,
					onclick: confirm,
				} ),
				document.createTextNode( ' ' ),
				el( 'button', {
					type: 'button',
					className: 'button',
					textContent: text.back,
					onclick: backToEdit,
				} ),
			] )
		);
		panel.hidden = false;
		$( 'perfsp-edit' ).hidden = true;
	}

	function backToEdit() {
		$( 'perfsp-preview-panel' ).hidden = true;
		$( 'perfsp-edit' ).hidden = false;
		show( '' );
	}

	// Used for every preview shown, including a re-shown one after a stale 409. `shown` must follow
	// the preview: the server compares it with the prices it rebuilds, so a stale `shown` refuses every Confirm.
	function showPreview( data ) {
		shown = {};
		data.rows.forEach( ( row ) => {
			shown[ row.product_id ] = row.old_price;
		} );
		renderPreview( data );
	}

	function doPreview() {
		if ( batch.some( ( item ) => '' === item.price.trim() ) ) {
			show( text.needPrice, 'error' );
			return;
		}
		if ( ! $( 'perfsp-date' ).value || ! $( 'perfsp-time' ).value ) {
			show( text.needWhen, 'error' );
			return;
		}
		show( '' );
		apiFetch( {
			path: base + '/preview',
			method: 'POST',
			data: payload( {} ),
		} )
			.then( showPreview )
			.catch( ( error ) => fail( error, doPreview ) );
	}

	function done( data ) {
		const target = cfg.pendingUrl + '&perfsp_scheduled=' + data.saved;
		if ( ! data.not_saved.length ) {
			window.location.href = target;
			return;
		}
		const panel = $( 'perfsp-preview-panel' );
		panel.textContent = '';
		panel.appendChild( el( 'p', { textContent: text.notSaved } ) );
		panel.appendChild(
			el(
				'ul',
				{},
				data.not_saved.map( ( row ) =>
					el( 'li', {
						textContent: row.name + ': ' + row.errors.join( ' ' ),
					} )
				)
			)
		);
		panel.appendChild(
			el( 'p', {}, [
				el( 'a', {
					href: target,
					className: 'button button-primary',
					textContent: text.continue,
				} ),
			] )
		);
	}

	function confirm() {
		$( 'perfsp-confirm' ).disabled = true;
		apiFetch( {
			path: base + '/batches',
			method: 'POST',
			data: payload( {
				batch_id: preview.batch_id,
				token: preview.token,
				shown,
			} ),
		} )
			.then( done )
			.catch( ( error ) => {
				if (
					error &&
					'perfsp_stale_preview' === error.code &&
					error.data &&
					error.data.preview
				) {
					showPreview( error.data.preview );
					show( error.message, 'warning' );
					return;
				}
				$( 'perfsp-confirm' ).disabled = false;
				fail( error, confirm );
			} );
	}

	$( 'perfsp-search' ).addEventListener( 'input', () => {
		clearTimeout( timer );
		timer = setTimeout( search, 300 );
	} );
	$( 'perfsp-preview' ).addEventListener( 'click', doPreview );
	renderBatch();
} )();
