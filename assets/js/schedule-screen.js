/* global perfspSchedule */
( function () {
	const { apiFetch } = wp;
	const { speak } = wp.a11y;
	const cfg = perfspSchedule;
	const text = cfg.text;
	const base = '/performant-scheduled-prices/v1';
	const $ = ( id ) => document.getElementById( id );

	const batch = []; // { id, name, regular, sale, price }
	const rule = { type: '', value: '' }; // one rule for the batch; a row with no price takes it (F11)
	let term = null; // { taxonomy, id, name }: a category or tag stands in for the batch (F12)
	let ticked = {}; // product id => whether the owner left the row ticked in a term preview
	let file = null; // a chosen CSV file (F13); it stands in for the batch and is sent again on each Preview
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

	function ruleReady() {
		return '' !== rule.type && '' !== rule.value.trim();
	}

	function rowReady( item ) {
		return '' !== item.price.trim() || ruleReady();
	}

	function termReady() {
		return rule.type
			? ruleReady()
			: '' !== $( 'perfsp-term-price' ).value.trim();
	}

	function updatePreviewButton() {
		if ( file ) {
			$( 'perfsp-preview' ).disabled = false;
			return;
		}
		$( 'perfsp-preview' ).disabled = term
			? ! termReady()
			: ! batch.length || ! batch.every( rowReady );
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
				placeholder: rule.type ? text.fromRule : '',
			} );
			input.setAttribute( 'aria-label', item.name );
			input.addEventListener( 'input', () => {
				item.price = input.value;
				updatePreviewButton();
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
		table.hidden = ! batch.length || !! term || !! file;
		updatePreviewButton();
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
		const query = $( 'perfsp-search' ).value.trim();
		if ( query.length < 2 ) {
			renderResults( null );
			return;
		}
		apiFetch( {
			path: base + '/products?search=' + encodeURIComponent( query ),
		} )
			.then( renderResults )
			.catch( ( error ) => fail( error, search ) );
	}

	// A typed price wins over the batch rule for its own row (the hand edit SPEC F11 asks for).
	function itemPayload( item ) {
		const price = item.price.trim();
		if ( price ) {
			return { product_id: item.id, new_price: price };
		}
		return {
			product_id: item.id,
			rule: { type: rule.type, value: rule.value.trim() },
		};
	}

	function when() {
		return {
			date: $( 'perfsp-date' ).value,
			time: $( 'perfsp-time' ).value,
		};
	}

	function payload( extra ) {
		return Object.assign(
			{ items: batch.map( itemPayload ) },
			when(),
			extra
		);
	}

	// One price or the rule, never both: the same for every product of the term.
	function termItem( productId ) {
		if ( rule.type ) {
			return {
				product_id: productId,
				rule: { type: rule.type, value: rule.value.trim() },
			};
		}
		return {
			product_id: productId,
			new_price: $( 'perfsp-term-price' ).value.trim(),
		};
	}

	function termPayload() {
		const body = Object.assign(
			{ term: { taxonomy: term.taxonomy, id: term.id } },
			when()
		);
		const item = termItem( 0 );
		return Object.assign( body, {
			new_price: item.new_price,
			rule: item.rule,
		} );
	}

	function leftOutLine( data ) {
		const list = data.left_out || [];
		if ( ! list.length ) {
			return null;
		}
		const total = list.reduce( ( sum, entry ) => sum + entry.count, 0 );
		const parts = list.map( ( entry ) => entry.count + ' ' + entry.reason );
		return el( 'p', {
			id: 'perfsp-left-out',
			textContent: text.leftOut
				.replace( '%1$s', total )
				.replace( '%2$s', parts.join( ', ' ) ),
		} );
	}

	function tickedRows() {
		return preview.rows.filter(
			( row ) => ! row.errors.length && ticked[ row.product_id ]
		);
	}

	function updateCount() {
		const all = preview.rows.filter( ( row ) => ! row.errors.length );
		const count = tickedRows().length;
		$( 'perfsp-count' ).textContent = text.ticked
			.replace( '%1$s', count )
			.replace( '%2$s', all.length );
		$( 'perfsp-confirm' ).disabled = ! count;
	}

	function tickCell( row ) {
		if ( row.errors.length ) {
			return el( 'td' );
		}
		const box = el( 'input', {
			type: 'checkbox',
			checked: !! ticked[ row.product_id ],
		} );
		box.setAttribute( 'aria-label', text.include + ': ' + row.name );
		box.addEventListener( 'change', () => {
			ticked[ row.product_id ] = box.checked;
			updateCount();
		} );
		return el( 'td', {}, [ box ] );
	}

	// Rows of an import can have their own time; a batch with one time shows no "When" cell.
	function hasOwnTimes( data ) {
		const times = data.rows
			.filter( ( row ) => ! row.errors.length )
			.map( ( row ) => row.run_at_gmt );
		return times.some( ( at ) => at !== times[ 0 ] );
	}

	function refusedList( data ) {
		const list = data.refused || [];
		if ( ! list.length ) {
			return null;
		}
		return el( 'div', { id: 'perfsp-refused' }, [
			el( 'p', { textContent: text.skipped } ),
			el(
				'ul',
				{},
				list.map( ( entry ) =>
					el( 'li', {
						textContent: text.skipLine
							.replace( '%1$s', entry.line )
							.replace( '%2$s', entry.product )
							.replace( '%3$s', entry.reason ),
					} )
				)
			),
		] );
	}

	function renderPreview( data ) {
		preview = data;
		const panel = $( 'perfsp-preview-panel' );
		panel.textContent = '';
		panel.appendChild( el( 'h2', { textContent: data.summary } ) );
		panel.appendChild( el( 'p', { textContent: data.when } ) );
		const out = term ? leftOutLine( data ) : null;
		if ( out ) {
			panel.appendChild( out );
		}
		if ( term ) {
			ticked = {};
			data.rows.forEach( ( row ) => {
				ticked[ row.product_id ] = ! row.errors.length;
			} );
			panel.appendChild( el( 'p', { id: 'perfsp-count' } ) );
		}
		const body = el( 'tbody' );
		const showWhen = hasOwnTimes( data );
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
			if ( row.rule ) {
				const note = ( text.rules[ row.rule.type ] || '' ).replace(
					'%s',
					row.rule.value
				);
				notes.appendChild( el( 'div', { textContent: note } ) );
			}
			if ( row.changed ) {
				notes.appendChild(
					el( 'strong', { textContent: text.changed } )
				);
			}
			const cells = [
				el( 'td', { textContent: row.name } ),
				el( 'td', {
					textContent: row.old_price + ' → ' + row.new_price,
				} ),
				notes,
			];
			if ( showWhen ) {
				cells.splice( 2, 0, el( 'td', { textContent: row.when } ) );
			}
			body.appendChild(
				el( 'tr', {}, term ? [ tickCell( row ), ...cells ] : cells )
			);
		} );
		const heads = [ text.product, text.oldNew, text.notes ];
		if ( showWhen ) {
			heads.splice( 2, 0, text.when );
		}
		if ( term ) {
			heads.unshift( text.include );
		}
		const head = el( 'thead', {}, [
			el(
				'tr',
				{},
				heads.map( ( t ) =>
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
		const refused = refusedList( data );
		if ( refused ) {
			panel.appendChild( refused );
		}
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
		if ( term ) {
			updateCount();
		}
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
			if ( ! ( row.product_id in shown ) ) {
				shown[ row.product_id ] = row.old_price;
			}
		} );
		renderPreview( data );
	}

	function doPreview() {
		if ( file ) {
			previewFile();
			return;
		}
		if ( term ? ! termReady() : ! batch.every( rowReady ) ) {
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
			data: term ? termPayload() : payload( {} ),
		} )
			.then( showPreview )
			.catch( ( error ) => fail( error, doPreview ) );
	}

	// The file goes up as multipart on each Preview; the server reads it in place and keeps nothing.
	function previewFile() {
		if ( ! $( 'perfsp-date' ).value || ! $( 'perfsp-time' ).value ) {
			show( text.needWhen, 'error' );
			return;
		}
		show( '' );
		const form = new window.FormData();
		form.append( 'file', file );
		form.append( 'date', $( 'perfsp-date' ).value );
		form.append( 'time', $( 'perfsp-time' ).value );
		apiFetch( { path: base + '/preview', method: 'POST', body: form } )
			.then( showPreview )
			.catch( ( error ) => fail( error, previewFile ) );
	}

	// The previewed rows go back as explicit items; a row with its own time carries it.
	function fileItems() {
		return preview.rows
			.filter( ( row ) => ! row.errors.length )
			.map( ( row ) => {
				const item = {
					product_id: row.product_id,
					new_price: row.new_price,
				};
				if ( row.date ) {
					item.date = row.date;
					item.time = row.time;
				}
				return item;
			} );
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

	function confirmError( error ) {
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
	}

	function sendConfirm( token, items ) {
		const ids = items.map( ( item ) => String( item.product_id ) );
		const kept = {};
		Object.keys( shown )
			.filter( ( id ) => ! term || ids.includes( id ) )
			.forEach( ( id ) => {
				kept[ id ] = shown[ id ];
			} );
		return apiFetch( {
			path: base + '/batches',
			method: 'POST',
			data: Object.assign( { items }, when(), {
				batch_id: preview.batch_id,
				token,
				shown: kept,
			} ),
		} )
			.then( done )
			.catch( confirmError );
	}

	function confirm() {
		$( 'perfsp-confirm' ).disabled = true;
		if ( file ) {
			sendConfirm( preview.token, fileItems() );
			return;
		}
		if ( ! term ) {
			sendConfirm( preview.token, batch.map( itemPayload ) );
			return;
		}
		const items = tickedRows().map( ( row ) => termItem( row.product_id ) );
		const valid = preview.rows.filter( ( row ) => ! row.errors.length );
		if ( items.length === valid.length ) {
			sendConfirm( preview.token, items );
			return;
		}
		// The token covers the rows previewed, so leaving some out needs a fresh preview of the rest (nothing is stored).
		apiFetch( {
			path: base + '/preview',
			method: 'POST',
			data: Object.assign(
				{ items, batch_id: preview.batch_id },
				when()
			),
		} )
			.then( ( data ) => sendConfirm( data.token, items ) )
			.catch( confirmError );
	}

	function renderTerms( found ) {
		const box = $( 'perfsp-term-results' );
		box.textContent = '';
		if ( ! found ) {
			return;
		}
		if ( ! found.length ) {
			box.appendChild( el( 'p', { textContent: text.noTerms } ) );
			return;
		}
		const list = el( 'ul' );
		found.forEach( ( match ) => {
			const line = text.termLine
				.replace( '%1$s', match.name )
				.replace( '%2$s', text.termKinds[ match.taxonomy ] )
				.replace( '%3$s', match.count );
			list.appendChild(
				el( 'li', { textContent: line + ' ' }, [
					el( 'button', {
						type: 'button',
						className: 'button',
						textContent: text.choose,
						onclick: () => chooseTerm( match ),
					} ),
				] )
			);
		} );
		box.appendChild( list );
	}

	function setTerm( chosen ) {
		term = chosen;
		$( 'perfsp-term-chosen' ).hidden = ! term;
		$( 'perfsp-term-name' ).textContent = term ? term.name : '';
		$( 'perfsp-term-results' ).textContent = '';
		$( 'perfsp-term-search' ).value = '';
		renderBatch();
	}

	function chooseTerm( chosen ) {
		$( 'perfsp-results' ).textContent = '';
		$( 'perfsp-search' ).value = '';
		setTerm( chosen );
	}

	function searchTerms() {
		const value = $( 'perfsp-term-search' ).value.trim();
		if ( value.length < 2 ) {
			renderTerms( null );
			return;
		}
		apiFetch( {
			path: base + '/terms?search=' + encodeURIComponent( value ),
		} )
			.then( renderTerms )
			.catch( ( error ) => fail( error, searchTerms ) );
	}

	function setFile( chosen ) {
		file = chosen;
		$( 'perfsp-import-chosen' ).hidden = ! file;
		$( 'perfsp-import-name' ).textContent = file
			? text.fileName.replace( '%s', file.name )
			: '';
		$( 'perfsp-rules' ).hidden = !! file;
		if ( ! file ) {
			$( 'perfsp-import-file' ).value = '';
		}
		renderBatch();
	}

	$( 'perfsp-import-file' ).addEventListener( 'change', ( event ) =>
		setFile( event.target.files[ 0 ] || null )
	);
	$( 'perfsp-import-clear' ).addEventListener( 'click', () =>
		setFile( null )
	);

	let termTimer = null;
	$( 'perfsp-term-search' ).addEventListener( 'input', () => {
		clearTimeout( termTimer );
		termTimer = setTimeout( searchTerms, 300 );
	} );
	$( 'perfsp-term-clear' ).addEventListener( 'click', () => setTerm( null ) );
	$( 'perfsp-term-price' ).addEventListener( 'input', updatePreviewButton );
	$( 'perfsp-search' ).addEventListener( 'input', () => {
		clearTimeout( timer );
		timer = setTimeout( search, 300 );
	} );
	$( 'perfsp-rule-type' ).addEventListener( 'change', ( event ) => {
		rule.type = event.target.value;
		$( 'perfsp-rule-value-wrap' ).hidden = ! rule.type;
		renderBatch();
	} );
	$( 'perfsp-rule-value' ).addEventListener( 'input', ( event ) => {
		rule.value = event.target.value;
		updatePreviewButton();
	} );
	$( 'perfsp-preview' ).addEventListener( 'click', doPreview );
	renderBatch();
} )();
