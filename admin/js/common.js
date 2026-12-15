/**
 * AJSB Woo Bulk Product Editor — shared helpers and components.
 *
 * Exposes window.AJSBBPE: api(), toast(), modal(), confirm(), TermSelect,
 * runJob(), ExportForm and formatting helpers used by the other scripts.
 */
( function ( window, document ) {
	'use strict';

	const cfg = window.ajsbBpeConfig || {};
	const { __, _n, sprintf } = window.wp.i18n;

	/* ------------------------------------------------------------------ *
	 * Basics
	 * ------------------------------------------------------------------ */

	const ESC_MAP = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
	const esc = ( value ) => String( value ?? '' ).replace( /[&<>"']/g, ( c ) => ESC_MAP[ c ] );

	const debounce = ( fn, wait ) => {
		let timer;
		const wrapped = ( ...args ) => {
			clearTimeout( timer );
			timer = setTimeout( () => fn( ...args ), wait );
		};
		wrapped.cancel = () => clearTimeout( timer );
		return wrapped;
	};

	/** Plain text from HTML without executing anything (DOMParser documents are inert). */
	const stripTags = ( html ) => {
		if ( ! html ) {
			return '';
		}
		const doc = new window.DOMParser().parseFromString( String( html ), 'text/html' );
		return ( doc.body.textContent || '' ).replace( /\s+/g, ' ' ).trim();
	};

	const formatNumber = ( n ) => Number( n || 0 ).toLocaleString();

	const formatPrice = ( value ) => {
		if ( value === '' || value === null || value === undefined ) {
			return '';
		}
		const cur = cfg.currency || {};
		const n = parseFloat( value );
		if ( Number.isNaN( n ) ) {
			return String( value );
		}
		const fixed = n.toFixed( cur.decimals ?? 2 );
		const [ int, dec ] = fixed.split( '.' );
		const withSep = int.replace( /\B(?=(\d{3})+(?!\d))/g, cur.thousandSep ?? ',' );
		const number = dec ? withSep + ( cur.decimalSep ?? '.' ) + dec : withSep;
		return ( cur.format || '%1$s%2$s' ).replace( '%1$s', cur.symbol || '' ).replace( '%2$s', number );
	};

	const el = ( html ) => {
		const tpl = document.createElement( 'template' );
		tpl.innerHTML = html.trim();
		return tpl.content.firstElementChild;
	};

	/* ------------------------------------------------------------------ *
	 * Server
	 * ------------------------------------------------------------------ */

	async function send( action, body ) {
		body.append( 'action', 'ajsb_bpe_' + action );
		body.append( 'nonce', cfg.nonce );
		let response;
		try {
			response = await window.fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body } );
		} catch ( e ) {
			throw new Error( __( 'Network error. Check your connection and try again.', 'ajsb-woo-bulk-product-editor' ) );
		}
		let json = null;
		try {
			json = await response.json();
		} catch ( e ) {
			/* translators: %d: HTTP status code */
			throw new Error( sprintf( __( 'Unexpected server response (HTTP %d).', 'ajsb-woo-bulk-product-editor' ), response.status ) );
		}
		if ( ! json || ! json.success ) {
			const err = new Error( ( json && json.data && json.data.message ) || __( 'The request failed.', 'ajsb-woo-bulk-product-editor' ) );
			err.data = json && json.data;
			throw err;
		}
		return json.data;
	}

	/** Call an AJAX action with a JSON payload. */
	const api = ( action, payload = {} ) => {
		const body = new window.FormData();
		body.append( 'payload', JSON.stringify( payload ) );
		return send( action, body );
	};

	/** Upload a file to an AJAX action. */
	const upload = ( action, file ) => {
		const body = new window.FormData();
		body.append( 'file', file );
		return send( action, body );
	};

	/* ------------------------------------------------------------------ *
	 * Toasts
	 * ------------------------------------------------------------------ */

	let toastBox = null;
	function toast( message, type = 'success', timeout = 4500 ) {
		if ( ! toastBox ) {
			toastBox = el( '<div class="ajsb-bpe-toasts" role="status" aria-live="polite"></div>' );
			document.body.appendChild( toastBox );
		}
		const icon = { success: 'yes-alt', error: 'warning', warning: 'flag', info: 'info' }[ type ] || 'info';
		const node = el(
			`<div class="ajsb-bpe-toast is-${ esc( type ) }"><span class="dashicons dashicons-${ icon }" aria-hidden="true"></span>` +
				`<div class="ajsb-bpe-toast__msg"></div><button type="button" class="ajsb-bpe-toast__close" aria-label="${ esc( __( 'Dismiss', 'ajsb-woo-bulk-product-editor' ) ) }">&times;</button></div>`
		);
		node.querySelector( '.ajsb-bpe-toast__msg' ).textContent = message;
		const close = () => {
			node.classList.add( 'is-leaving' );
			setTimeout( () => node.remove(), 200 );
		};
		node.querySelector( 'button' ).addEventListener( 'click', close );
		toastBox.appendChild( node );
		if ( timeout ) {
			setTimeout( close, type === 'error' ? timeout * 2 : timeout );
		}
		return node;
	}

	/* ------------------------------------------------------------------ *
	 * Modals
	 * ------------------------------------------------------------------ */

	/** Open modals, topmost last: only the topmost reacts to keys. */
	const modalStack = [];

	/**
	 * @param {Object} opts title, content (Node|string html), buttons [{label, primary, danger, action(close) → false keeps open}], size, locked, onClose.
	 */
	function modal( opts ) {
		const previous = document.activeElement;
		const id = 'ajsb-bpe-modal-' + Math.random().toString( 36 ).slice( 2 );
		const root = el(
			`<div class="ajsb-bpe-modal-backdrop"><div class="ajsb-bpe-modal ${ opts.size ? 'is-' + esc( opts.size ) : '' }" role="dialog" aria-modal="true" aria-labelledby="${ id }">` +
				`<header class="ajsb-bpe-modal__head"><h2 id="${ id }"></h2><button type="button" class="ajsb-bpe-modal__x" aria-label="${ esc( __( 'Close', 'ajsb-woo-bulk-product-editor' ) ) }">&times;</button></header>` +
				'<div class="ajsb-bpe-modal__body"></div><footer class="ajsb-bpe-modal__foot"></footer></div></div>'
		);
		root.querySelector( 'h2' ).textContent = opts.title || '';
		const body = root.querySelector( '.ajsb-bpe-modal__body' );
		if ( typeof opts.content === 'string' ) {
			body.innerHTML = opts.content;
		} else if ( opts.content ) {
			body.appendChild( opts.content );
		}

		let closed = false;
		const close = () => {
			if ( closed ) {
				return;
			}
			closed = true;
			document.removeEventListener( 'keydown', onKey, true );
			if ( opts.onClose ) {
				opts.onClose(); // Before removal, so editors (TinyMCE) can tear down cleanly.
			}
			root.remove();
			modalStack.splice( modalStack.indexOf( root ), 1 );
			if ( ! modalStack.length ) {
				document.body.classList.remove( 'ajsb-bpe-modal-open' );
			}
			if ( previous && previous.focus ) {
				previous.focus( { preventScroll: true } );
			}
		};

		const foot = root.querySelector( 'footer' );
		const setButtons = ( buttons ) => {
			foot.innerHTML = '';
			( buttons || [] ).forEach( ( b ) => {
				const btn = el( `<button type="button" class="button ${ b.primary ? 'button-primary' : '' } ${ b.danger ? 'ajsb-bpe-danger' : '' }"></button>` );
				btn.textContent = b.label;
				btn.addEventListener( 'click', async () => {
					if ( ! b.action ) {
						close();
						return;
					}
					btn.disabled = true;
					try {
						const keep = await b.action( close, btn );
						if ( keep !== false ) {
							close();
						}
					} finally {
						btn.disabled = false;
					}
				} );
				foot.appendChild( btn );
			} );
			foot.hidden = ! foot.children.length;
		};
		setButtons( opts.buttons );

		const onKey = ( e ) => {
			if ( modalStack[ modalStack.length - 1 ] !== root ) {
				return;
			}
			if ( e.key === 'Escape' && ! opts.locked ) {
				e.stopPropagation();
				e.preventDefault();
				close();
			} else if ( e.key === 'Tab' ) {
				const focusables = [ ...root.querySelectorAll( 'button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])' ) ].filter(
					( n ) => ! n.disabled && n.offsetParent !== null
				);
				if ( ! focusables.length ) {
					return;
				}
				const first = focusables[ 0 ];
				const last = focusables[ focusables.length - 1 ];
				if ( e.shiftKey && document.activeElement === first ) {
					e.preventDefault();
					last.focus();
				} else if ( ! e.shiftKey && document.activeElement === last ) {
					e.preventDefault();
					first.focus();
				}
			}
		};
		document.addEventListener( 'keydown', onKey, true );
		root.querySelector( '.ajsb-bpe-modal__x' ).addEventListener( 'click', () => ! opts.locked && close() );
		root.querySelector( '.ajsb-bpe-modal__x' ).hidden = !! opts.locked;
		root.addEventListener( 'mousedown', ( e ) => {
			if ( e.target === root && ! opts.locked ) {
				close();
			}
		} );

		document.body.appendChild( root );
		modalStack.push( root );
		document.body.classList.add( 'ajsb-bpe-modal-open' );
		const autofocus = body.querySelector( '[autofocus], input:not([type=hidden]), select, textarea' ) || foot.querySelector( '.button-primary' ) || foot.querySelector( 'button' );
		if ( autofocus ) {
			autofocus.focus();
		}
		return { root, body, close, setButtons, setTitle: ( t ) => ( root.querySelector( 'h2' ).textContent = t ) };
	}

	/** Confirmation dialog; resolves true when confirmed. */
	function confirmDialog( message, opts = {} ) {
		return new Promise( ( resolve ) => {
			let answer = false;
			const content = typeof message === 'string' ? el( '<div class="ajsb-bpe-confirm"></div>' ) : message;
			if ( typeof message === 'string' ) {
				content.textContent = message;
			}
			modal( {
				title: opts.title || __( 'Are you sure?', 'ajsb-woo-bulk-product-editor' ),
				content,
				onClose: () => resolve( answer ),
				buttons: [
					{ label: opts.cancelLabel || __( 'Cancel', 'ajsb-woo-bulk-product-editor' ) },
					{
						label: opts.confirmLabel || __( 'Confirm', 'ajsb-woo-bulk-product-editor' ),
						primary: ! opts.danger,
						danger: !! opts.danger,
						action: () => {
							answer = true;
						},
					},
				],
			} );
		} );
	}

	/* ------------------------------------------------------------------ *
	 * Taxonomy picker
	 * ------------------------------------------------------------------ */

	const termCache = new Map();
	async function fetchTerms( taxonomy, search ) {
		const key = taxonomy + '|' + search;
		if ( ! termCache.has( key ) ) {
			termCache.set( key, api( 'get_terms', { taxonomy, search } ).catch( ( e ) => {
				termCache.delete( key );
				throw e;
			} ) );
		}
		return termCache.get( key );
	}

	/** Searchable, lazily loaded multi-select of terms. */
	class TermSelect {
		/**
		 * @param {HTMLElement} container
		 * @param {Object}      opts taxonomy, selected [{id,name}], onChange
		 */
		constructor( container, opts ) {
			this.taxonomy = opts.taxonomy;
			this.selected = new Map( ( opts.selected || [] ).map( ( t ) => [ Number( t.id ), t.name || '#' + t.id ] ) );
			this.onChange = opts.onChange || ( () => {} );
			this.root = el(
				'<div class="ajsb-bpe-terms"><div class="ajsb-bpe-terms__chips"></div>' +
					`<input type="search" class="ajsb-bpe-terms__search" placeholder="${ esc( __( 'Search terms…', 'ajsb-woo-bulk-product-editor' ) ) }" aria-label="${ esc( __( 'Search terms', 'ajsb-woo-bulk-product-editor' ) ) }">` +
					'<div class="ajsb-bpe-terms__list" role="group"></div></div>'
			);
			container.appendChild( this.root );
			this.chips = this.root.querySelector( '.ajsb-bpe-terms__chips' );
			this.list = this.root.querySelector( '.ajsb-bpe-terms__list' );
			this.search = this.root.querySelector( 'input' );
			this.search.addEventListener( 'input', debounce( () => this.load(), 250 ) );
			this.search.addEventListener( 'keydown', ( e ) => {
				if ( e.key === 'Enter' ) {
					e.preventDefault(); // Enter applies the picker, handled by the owner.
				}
			} );
			this.list.addEventListener( 'change', ( e ) => {
				const id = Number( e.target.value );
				if ( e.target.checked ) {
					this.selected.set( id, e.target.dataset.name );
				} else {
					this.selected.delete( id );
				}
				this.renderChips();
				this.onChange( this.value() );
			} );
			this.chips.addEventListener( 'click', ( e ) => {
				const btn = e.target.closest( 'button[data-id]' );
				if ( btn ) {
					this.selected.delete( Number( btn.dataset.id ) );
					const box = this.list.querySelector( `input[value="${ btn.dataset.id }"]` );
					if ( box ) {
						box.checked = false;
					}
					this.renderChips();
					this.onChange( this.value() );
				}
			} );
			this.renderChips();
			this.load();
			this.resolveNames();
		}

		/** Fetch names for selected IDs we only know by number (e.g. from a saved filter). */
		async resolveNames() {
			const unknown = [ ...this.selected ].filter( ( [ , name ] ) => ! name || name.startsWith( '#' ) ).map( ( [ id ] ) => id );
			if ( ! unknown.length ) {
				return;
			}
			try {
				const terms = await api( 'get_terms', { taxonomy: this.taxonomy, include: unknown } );
				terms.forEach( ( t ) => this.selected.has( t.id ) && this.selected.set( t.id, t.name ) );
				this.renderChips();
			} catch ( e ) {
				// Names stay as IDs; the filter still works.
			}
		}

		async load() {
			this.list.innerHTML = `<div class="ajsb-bpe-terms__msg">${ esc( __( 'Loading…', 'ajsb-woo-bulk-product-editor' ) ) }</div>`;
			try {
				const terms = await fetchTerms( this.taxonomy, this.search.value.trim() );
				if ( ! terms.length ) {
					this.list.innerHTML = `<div class="ajsb-bpe-terms__msg">${ esc( __( 'No terms found.', 'ajsb-woo-bulk-product-editor' ) ) }</div>`;
					return;
				}
				this.list.innerHTML = terms
					.map( ( t ) => {
						const depth = ( t.path.match( / > /g ) || [] ).length;
						return `<label style="--depth:${ depth }"><input type="checkbox" value="${ t.id }" data-name="${ esc( t.name ) }" ${ this.selected.has( t.id ) ? 'checked' : '' }>` +
							`<span title="${ esc( t.path ) }">${ esc( t.name ) }</span><small>${ formatNumber( t.count ) }</small></label>`;
					} )
					.join( '' );
				terms.forEach( ( t ) => {
					if ( this.selected.has( t.id ) ) {
						this.selected.set( t.id, t.name );
					}
				} );
				this.renderChips();
			} catch ( e ) {
				this.list.innerHTML = `<div class="ajsb-bpe-terms__msg is-error">${ esc( e.message ) }</div>`;
			}
		}

		renderChips() {
			this.chips.innerHTML = this.selected.size
				? [ ...this.selected ].map( ( [ id, name ] ) => `<span class="ajsb-bpe-chip">${ esc( name ) }<button type="button" data-id="${ id }" aria-label="${ esc( sprintf( __( 'Remove %s', 'ajsb-woo-bulk-product-editor' ), name ) ) }">&times;</button></span>` ).join( '' )
				: `<span class="ajsb-bpe-muted">${ esc( __( 'None selected', 'ajsb-woo-bulk-product-editor' ) ) }</span>`;
		}

		value() {
			return [ ...this.selected ].map( ( [ id, name ] ) => ( { id, name } ) );
		}

		ids() {
			return [ ...this.selected.keys() ];
		}

		focus() {
			this.search.focus();
		}
	}

	/* ------------------------------------------------------------------ *
	 * Batched jobs with a progress dialog
	 * ------------------------------------------------------------------ */

	/**
	 * Run a server job to completion, one batch per request.
	 *
	 * @param {Object} opts type (bulk|revert|export|import), status (first status), title, render(status) → text.
	 * @return {Promise<{status: Object, cancelled: boolean, error: Error|null}>}
	 */
	async function runJob( opts ) {
		let cancelled = false;
		const content = el(
			'<div class="ajsb-bpe-progress"><div class="ajsb-bpe-progress__bar"><span></span></div><p class="ajsb-bpe-progress__text"></p></div>'
		);
		const bar = content.querySelector( '.ajsb-bpe-progress__bar span' );
		const text = content.querySelector( '.ajsb-bpe-progress__text' );
		const dialog = modal( {
			title: opts.title,
			content,
			locked: true,
			buttons: [
				{
					label: __( 'Cancel', 'ajsb-woo-bulk-product-editor' ),
					action: () => {
						cancelled = true;
						text.textContent = __( 'Stopping after the current batch…', 'ajsb-woo-bulk-product-editor' );
						return false;
					},
				},
			],
		} );

		const update = ( st ) => {
			const pct = st.total ? Math.min( 100, Math.round( ( st.offset / st.total ) * 100 ) ) : 100;
			bar.style.width = pct + '%';
			bar.parentElement.setAttribute( 'aria-valuenow', String( pct ) );
			text.textContent = opts.render
				? opts.render( st )
				: sprintf( __( '%1$s of %2$s processed (%3$d%%)', 'ajsb-woo-bulk-product-editor' ), formatNumber( st.offset ), formatNumber( st.total ), pct );
		};
		bar.parentElement.setAttribute( 'role', 'progressbar' );
		bar.parentElement.setAttribute( 'aria-valuemin', '0' );
		bar.parentElement.setAttribute( 'aria-valuemax', '100' );

		let status = opts.status;
		let error = null;
		update( status );
		while ( ! status.done && ! cancelled ) {
			try {
				status = await api( 'job_process', { type: opts.type, job_id: status.job_id } );
				update( status );
			} catch ( e ) {
				error = e;
				break;
			}
		}
		if ( cancelled && ! status.done ) {
			await api( 'job_cancel', { type: opts.type, job_id: status.job_id } ).catch( () => {} );
		}
		dialog.close();
		return { status, cancelled: cancelled && ! status.done, error };
	}

	/** Summary dialog after a job, with an error list and CSV error report. */
	function resultDialog( { title, stats, errors, actions = [] } ) {
		const content = el( '<div class="ajsb-bpe-result"></div>' );
		content.innerHTML =
			'<div class="ajsb-bpe-stats">' +
			stats.map( ( [ label, value, tone ] ) => `<div class="ajsb-bpe-stat ${ tone ? 'is-' + esc( tone ) : '' }"><strong>${ formatNumber( value ) }</strong><span>${ esc( label ) }</span></div>` ).join( '' ) +
			'</div>';
		if ( errors && errors.length ) {
			const list = el( '<details class="ajsb-bpe-errors" open><summary></summary><ul></ul></details>' );
			list.querySelector( 'summary' ).textContent = sprintf( _n( '%d problem', '%d problems', errors.length, 'ajsb-woo-bulk-product-editor' ), errors.length );
			const text = ( e ) => {
				if ( typeof e === 'string' ) {
					return e;
				}
				const where = e.line ? sprintf( __( 'Line %s', 'ajsb-woo-bulk-product-editor' ), e.line ) + ( e.product ? ` (${ e.product })` : '' ) + ': ' : '';
				return where + e.message;
			};
			list.querySelector( 'ul' ).innerHTML = errors.slice( 0, 200 ).map( ( e ) => `<li>${ esc( text( e ) ) }</li>` ).join( '' );
			content.appendChild( list );
			actions = [
				{
					label: __( 'Download error report', 'ajsb-woo-bulk-product-editor' ),
					action: () => {
						downloadCsv( 'error-report.csv', [ [ 'Line', 'Product', 'Status', 'Message' ] ].concat(
							errors.map( ( e ) => ( typeof e === 'string' ? [ '', '', '', e ] : [ e.line ?? '', e.product ?? '', e.status ?? '', e.message ?? '' ] ) )
						) );
						return false;
					},
				},
				...actions,
			];
		}
		modal( { title, content, buttons: [ ...actions, { label: __( 'Close', 'ajsb-woo-bulk-product-editor' ), primary: true } ] } );
	}

	/** Build and download a CSV file in the browser. */
	function downloadCsv( filename, rows ) {
		const csv = rows.map( ( r ) => r.map( ( c ) => '"' + String( c ?? '' ).replace( /"/g, '""' ) + '"' ).join( ',' ) ).join( '\r\n' );
		const url = window.URL.createObjectURL( new window.Blob( [ '﻿' + csv ], { type: 'text/csv;charset=utf-8' } ) );
		const a = el( '<a hidden></a>' );
		a.href = url;
		a.download = filename;
		document.body.appendChild( a );
		a.click();
		a.remove();
		setTimeout( () => window.URL.revokeObjectURL( url ), 1000 );
	}

	/* ------------------------------------------------------------------ *
	 * Export form (Import/Export tab and the editor's Export button)
	 * ------------------------------------------------------------------ */

	/**
	 * @param {HTMLElement} container
	 * @param {Object}      opts scopes [{key, label, scope}], columns (preselected keys), onDone
	 */
	function ExportForm( container, opts ) {
		const columns = ( cfg.columns || [] ).filter( ( c ) => c.key !== 'id' && c.key !== 'type' );
		const selected = new Set( opts.columns && opts.columns.length ? opts.columns : cfg.settings.default_columns );
		const form = el( '<form class="ajsb-bpe-form"></form>' );
		form.innerHTML =
			`<fieldset><legend>${ esc( __( 'Products', 'ajsb-woo-bulk-product-editor' ) ) }</legend>` +
			opts.scopes.map( ( s, i ) => `<label class="ajsb-bpe-radio"><input type="radio" name="scope" value="${ i }" ${ i === 0 ? 'checked' : '' }> ${ esc( s.label ) }</label>` ).join( '' ) +
			'</fieldset>' +
			( cfg.settings.variation_editing
				? `<label class="ajsb-bpe-toggle"><input type="checkbox" name="variations" checked><span>${ esc( __( 'Include variations of variable products', 'ajsb-woo-bulk-product-editor' ) ) }</span></label>`
				: '' ) +
			`<fieldset><legend>${ esc( __( 'Columns', 'ajsb-woo-bulk-product-editor' ) ) } <button type="button" class="button-link" data-all>${ esc( __( 'All', 'ajsb-woo-bulk-product-editor' ) ) }</button> · <button type="button" class="button-link" data-none>${ esc( __( 'None', 'ajsb-woo-bulk-product-editor' ) ) }</button></legend>` +
			`<p class="description">${ esc( __( 'ID, parent ID and type are always included.', 'ajsb-woo-bulk-product-editor' ) ) }</p><div class="ajsb-bpe-check-grid">` +
			columns.map( ( c ) => `<label><input type="checkbox" name="col" value="${ esc( c.key ) }" ${ selected.has( c.key ) ? 'checked' : '' }> ${ esc( c.label ) }</label>` ).join( '' ) +
			'</div></fieldset>' +
			( opts.inline === false ? '' : `<p><button type="submit" class="button button-primary">${ esc( __( 'Export CSV', 'ajsb-woo-bulk-product-editor' ) ) }</button></p>` );

		form.querySelector( '[data-all]' ).addEventListener( 'click', () => form.querySelectorAll( '[name=col]' ).forEach( ( b ) => ( b.checked = true ) ) );
		form.querySelector( '[data-none]' ).addEventListener( 'click', () => form.querySelectorAll( '[name=col]' ).forEach( ( b ) => ( b.checked = false ) ) );

		const run = async () => {
			const scope = opts.scopes[ Number( form.querySelector( '[name=scope]:checked' ).value ) ].scope();
			const cols = [ ...form.querySelectorAll( '[name=col]:checked' ) ].map( ( b ) => b.value );
			if ( ! cols.length ) {
				toast( __( 'Choose at least one column.', 'ajsb-woo-bulk-product-editor' ), 'error' );
				return false;
			}
			let status;
			try {
				status = await api( 'export_start', { scope, columns: cols, variations: !! form.querySelector( '[name=variations]:checked' ) } );
			} catch ( e ) {
				toast( e.message, 'error' );
				return false;
			}
			const result = await runJob( {
				type: 'export',
				status,
				title: __( 'Exporting products', 'ajsb-woo-bulk-product-editor' ),
				render: ( st ) => sprintf( __( '%1$s of %2$s products, %3$s rows written', 'ajsb-woo-bulk-product-editor' ), formatNumber( st.offset ), formatNumber( st.total ), formatNumber( st.rows ) ),
			} );
			if ( result.error ) {
				toast( result.error.message, 'error' );
			} else if ( result.status.done && result.status.download_url ) {
				window.location.href = result.status.download_url;
				toast( sprintf( _n( '%s row exported.', '%s rows exported.', result.status.rows, 'ajsb-woo-bulk-product-editor' ), formatNumber( result.status.rows ) ) );
				if ( opts.onDone ) {
					opts.onDone();
				}
			}
			return true;
		};
		form.addEventListener( 'submit', ( e ) => {
			e.preventDefault();
			run();
		} );
		container.appendChild( form );
		return { form, run };
	}

	/** Scopes for forms outside the grid: all products, or a saved filter. */
	function presetScopes( countLabel ) {
		const scopes = [ { label: countLabel || __( 'All products', 'ajsb-woo-bulk-product-editor' ), scope: () => ( { type: 'filters', filters: {} } ) } ];
		( cfg.presets || [] ).forEach( ( p ) => {
			scopes.push( {
				label: sprintf( __( 'Products matching the saved filter "%s"', 'ajsb-woo-bulk-product-editor' ), p.name ),
				scope: () => ( { type: 'filters', filters: p.filters } ),
			} );
		} );
		return scopes;
	}

	window.AJSBBPE = {
		cfg,
		__,
		_n,
		sprintf,
		esc,
		el,
		debounce,
		stripTags,
		formatNumber,
		formatPrice,
		api,
		upload,
		toast,
		modal,
		confirm: confirmDialog,
		TermSelect,
		runJob,
		resultDialog,
		downloadCsv,
		ExportForm,
		presetScopes,
	};
}( window, document ) );
