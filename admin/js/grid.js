/**
 * AJSB Woo Bulk Product Editor — the spreadsheet grid.
 *
 * Server-side paging/sorting/filtering, inline editing with keyboard
 * navigation, variations, selection, undo/redo, column preferences.
 */
( function ( window, document ) {
	'use strict';

	const B = window.AJSBBPE;
	const { cfg, __, _n, sprintf, esc, el } = B;
	const S = cfg.settings;
	const COLS = new Map( cfg.columns.map( ( c ) => [ c.key, c ] ) );
	const INLINE = [ 'text', 'price', 'decimal', 'int', 'date', 'select' ];
	const SELECT_W = 40;
	const PER_PAGE = [ 20, 50, 100, 200, 500 ];

	/* ---------------- value helpers ---------------- */

	const isEmpty = ( v ) => v === '' || v === null || v === undefined || ( Array.isArray( v ) && ! v.length );

	/** Comparable form of a value (term lists → sorted IDs, images → ID). */
	const norm = ( v ) => {
		if ( Array.isArray( v ) ) {
			return JSON.stringify( v.map( ( t ) => Number( typeof t === 'object' ? t.id : t ) ).sort( ( a, b ) => a - b ) );
		}
		if ( v && typeof v === 'object' ) {
			return 'id' in v ? String( v.id || 0 ) : JSON.stringify( v );
		}
		if ( typeof v === 'boolean' ) {
			return v ? '1' : '0';
		}
		return String( v ?? '' );
	};
	const same = ( a, b ) => norm( a ) === norm( b );

	/** Value as sent to the server. */
	const wire = ( col, v ) => {
		if ( col.type === 'taxonomy' ) {
			return ( v || [] ).map( ( t ) => ( typeof t === 'object' ? t.id : t ) );
		}
		if ( col.type === 'image' ) {
			return v && typeof v === 'object' ? v.id : v;
		}
		return v;
	};

	const optionsFor = ( col, row ) => ( row && row.kind === 'variation' && col.variationOptions ? col.variationOptions : col.options ) || [];
	const optionLabel = ( col, row, value ) => {
		const opt = optionsFor( col, row ).find( ( o ) => o.value === String( value ?? '' ) );
		return opt ? opt.label : String( value ?? '' );
	};

	/** Short text for a raw value (toasts after save / undo). */
	function rawText( col, raw ) {
		if ( isEmpty( raw ) && col.type !== 'checkbox' ) {
			return __( '(empty)', 'ajsb-woo-bulk-product-editor' );
		}
		switch ( col.type ) {
			case 'price':
				return B.formatPrice( raw );
			case 'checkbox':
				return raw ? __( 'Yes', 'ajsb-woo-bulk-product-editor' ) : __( 'No', 'ajsb-woo-bulk-product-editor' );
			case 'select':
				return optionLabel( col, null, raw ) || ( col.variationOptions || [] ).reduce( ( a, o ) => ( o.value === String( raw ) ? o.label : a ), String( raw ) );
			case 'taxonomy':
				return sprintf( _n( '%d term', '%d terms', raw.length, 'ajsb-woo-bulk-product-editor' ), raw.length );
			case 'image':
				return raw ? __( 'image set', 'ajsb-woo-bulk-product-editor' ) : __( 'no image', 'ajsb-woo-bulk-product-editor' );
			case 'richtext':
				return B.stripTags( raw ).slice( 0, 40 ) || __( '(empty)', 'ajsb-woo-bulk-product-editor' );
			case 'attributes':
				return typeof raw === 'object' ? Object.values( raw ).map( ( v ) => v || __( 'Any', 'ajsb-woo-bulk-product-editor' ) ).join( ', ' ) : String( raw );
		}
		return String( raw );
	}

	/** Client-side validation (the server validates again). Returns an error or ''. */
	function validate( col, value ) {
		const v = String( value ?? '' ).trim();
		if ( col.key === 'name' && ! v ) {
			return __( 'Product name cannot be empty.', 'ajsb-woo-bulk-product-editor' );
		}
		if ( ( col.type === 'price' || col.type === 'decimal' ) && v && ! /^(\d+([.,]\d*)?|[.,]\d+)$/.test( v ) ) {
			return sprintf( __( '%s must be a number of 0 or more.', 'ajsb-woo-bulk-product-editor' ), col.label );
		}
		if ( col.type === 'int' && v && ! /^-?\d+$/.test( v ) ) {
			return sprintf( __( '%s must be a whole number.', 'ajsb-woo-bulk-product-editor' ), col.label );
		}
		if ( col.type === 'date' && v && ! /^\d{4}-\d{2}-\d{2}$/.test( v ) ) {
			return sprintf( __( '%s must be a date in YYYY-MM-DD format.', 'ajsb-woo-bulk-product-editor' ), col.label );
		}
		return '';
	}

	/* ================================================================== */

	class Grid {
		constructor( root ) {
			this.root = root;
			this.$ = ( id ) => document.getElementById( 'ajsb-bpe-' + id );
			this.wrap = this.$( 'grid-wrap' );
			this.table = this.$( 'grid' );
			this.thead = this.table.querySelector( 'thead' );
			this.tbody = this.table.querySelector( 'tbody' );
			this.colgroup = this.table.querySelector( 'colgroup' );

			this.rows = new Map(); // id → row (products and loaded variations)
			this.order = []; // product IDs on this page
			this.variations = new Map(); // parent ID → { ids, attributes, truncated } | 'loading'
			this.attrDefs = new Map(); // parent ID → attribute definitions
			this.expanded = new Set();
			this.selected = new Set();
			this.allMatching = false;
			this.lastClicked = null;
			this.pending = new Map(); // "id:field" → { id, field, value }
			this.undoStack = [];
			this.redoStack = [];
			this.active = null; // { id, col }
			this.editing = null;
			this.saving = 0;
			this.requestId = 0;

			const prefs = cfg.prefs || {};
			const keys = cfg.columns.map( ( c ) => c.key ).filter( ( k ) => k !== 'name' );
			this.prefs = {
				order: [ ...( prefs.order || [] ).filter( ( k ) => keys.includes( k ) ), ...keys.filter( ( k ) => ! ( prefs.order || [] ).includes( k ) ) ],
				hidden: new Set( Array.isArray( prefs.hidden ) ? prefs.hidden : keys.filter( ( k ) => ! S.default_columns.includes( k ) ) ),
				widths: prefs.widths || {},
			};
			this.state = {
				filters: {},
				page: 1,
				perPage: Number( prefs.per_page ) || Number( S.per_page ) || 50,
				orderby: 'id',
				order: 'desc',
				total: 0,
				pages: 1,
			};

			this.savePrefs = B.debounce( () => this.persistPrefs(), 700 );
			this.reloadInsights = B.debounce( () => this.loadInsights(), 4000 );

			this.bindToolbar();
			this.bindGrid();
			this.bindKeyboard();
			this.renderPresets();
			this.renderHead();
			this.loadInsights();

			const initial = cfg.initial || {};
			const preset = ( cfg.presets || [] ).find( ( p ) => p.id === initial.preset );
			if ( preset ) {
				this.applyFilters( preset.filters, false );
				this.$( 'presets' ).value = preset.id;
			} else if ( initial.product ) {
				this.state.filters = { ids: [ initial.product ] };
			}
			this.updateFilterBadge();
			this.load();

			window.addEventListener( 'beforeunload', ( e ) => {
				if ( this.pending.size || this.saving ) {
					e.preventDefault();
					e.returnValue = '';
				}
			} );
		}

		/* ---------------- columns ---------------- */

		visibleColumns() {
			return [ COLS.get( 'name' ), ...this.prefs.order.filter( ( k ) => ! this.prefs.hidden.has( k ) ).map( ( k ) => COLS.get( k ) ) ];
		}

		width( col ) {
			return Number( this.prefs.widths[ col.key ] ) || col.width || 120;
		}

		persistPrefs() {
			if ( ! S.remember_columns ) {
				return;
			}
			B.api( 'save_prefs', {
				order: this.prefs.order,
				hidden: [ ...this.prefs.hidden ],
				widths: this.prefs.widths,
				per_page: this.state.perPage,
			} ).catch( () => {} );
		}

		/* ---------------- loading ---------------- */

		/** Run a navigation, asking first when unsaved edits would be lost. */
		async navigate( change ) {
			if ( this.pending.size ) {
				const ok = await B.confirm(
					sprintf( _n( 'You have %d unsaved change. Discard it?', 'You have %d unsaved changes. Discard them?', this.pending.size, 'ajsb-woo-bulk-product-editor' ), this.pending.size ),
					{ title: __( 'Unsaved changes', 'ajsb-woo-bulk-product-editor' ), confirmLabel: __( 'Discard', 'ajsb-woo-bulk-product-editor' ), danger: true }
				);
				if ( ! ok ) {
					return;
				}
				this.pending.clear();
				this.updatePendingUI();
			}
			change();
			this.load();
		}

		async load() {
			const id = ++this.requestId;
			this.$( 'loading' ).hidden = false;
			const st = this.state;
			let data;
			try {
				data = await B.api( 'get_products', { filters: st.filters, page: st.page, per_page: st.perPage, orderby: st.orderby, order: st.order } );
			} catch ( e ) {
				if ( id === this.requestId ) {
					this.$( 'loading' ).hidden = true;
					B.toast( e.message, 'error' );
				}
				return;
			}
			if ( id !== this.requestId ) {
				return; // A newer request superseded this one.
			}
			st.total = data.total;
			st.pages = Math.max( 1, data.pages );
			if ( st.page > st.pages && data.total ) {
				st.page = st.pages;
				this.load();
				return;
			}
			this.rows.clear();
			this.variations.clear();
			this.order = data.rows.map( ( r ) => r.id );
			data.rows.forEach( ( r ) => this.rows.set( r.id, r ) );
			this.expanded = new Set( [ ...this.expanded ].filter( ( pid ) => this.order.includes( pid ) ) );
			await Promise.all( [ ...this.expanded ].map( ( pid ) => this.fetchVariations( pid ) ) );

			this.$( 'loading' ).hidden = true;
			this.$( 'empty' ).hidden = data.rows.length > 0;
			this.renderBody();
			this.renderFooter();
			this.updateSelectionUI();
			this.announce( sprintf( _n( '%s product found.', '%s products found.', data.total, 'ajsb-woo-bulk-product-editor' ), B.formatNumber( data.total ) ) );
		}

		async fetchVariations( parentId ) {
			try {
				const data = await B.api( 'get_variations', { parent_id: parentId } );
				data.rows.forEach( ( r ) => this.rows.set( r.id, r ) );
				this.attrDefs.set( parentId, data.attributes );
				this.variations.set( parentId, { ids: data.rows.map( ( r ) => r.id ), truncated: data.truncated } );
			} catch ( e ) {
				this.expanded.delete( parentId );
				B.toast( e.message, 'error' );
			}
		}

		async toggleExpand( parentId ) {
			if ( this.expanded.has( parentId ) ) {
				this.expanded.delete( parentId );
				this.renderBody();
				return;
			}
			this.expanded.add( parentId );
			this.variations.set( parentId, 'loading' );
			this.renderBody();
			await this.fetchVariations( parentId );
			this.renderBody();
		}

		/* ---------------- rendering ---------------- */

		renderHead() {
			const cols = this.visibleColumns();
			this.colgroup.innerHTML = `<col style="width:${ SELECT_W }px">` + cols.map( ( c ) => `<col data-col="${ esc( c.key ) }" style="width:${ this.width( c ) }px">` ).join( '' );
			this.table.style.width = SELECT_W + cols.reduce( ( sum, c ) => sum + this.width( c ), 0 ) + 'px';
			this.thead.innerHTML =
				'<tr>' +
				`<th class="col-select is-sticky" scope="col"><input type="checkbox" data-select-all aria-label="${ esc( __( 'Select all rows on this page', 'ajsb-woo-bulk-product-editor' ) ) }"></th>` +
				cols
					.map( ( c ) => {
						const sorted = c.sort && this.state.orderby === c.sort;
						const aria = sorted ? ( this.state.order === 'asc' ? 'ascending' : 'descending' ) : 'none';
						const label = c.sort
							? `<button type="button" class="ajsb-bpe-sort" data-sort="${ esc( c.sort ) }">${ esc( c.label ) }<span class="ajsb-bpe-sort__ind ${ sorted ? 'is-' + this.state.order : '' }" aria-hidden="true"></span></button>`
							: `<span>${ esc( c.label ) }</span>`;
						return `<th scope="col" data-col="${ esc( c.key ) }" class="${ c.key === 'name' ? 'is-sticky col-name' : '' }" ${ c.sort ? `aria-sort="${ aria }"` : '' }>${ label }<span class="ajsb-bpe-resizer" data-resize="${ esc( c.key ) }" aria-hidden="true"></span></th>`;
					} )
					.join( '' ) +
				'</tr>';
		}

		renderBody() {
			this.editing = null; // A full re-render drops any open inline editor (its value is discarded).
			const cols = this.visibleColumns();
			let html = '';
			this.order.forEach( ( id ) => {
				const row = this.rows.get( id );
				if ( ! row ) {
					return;
				}
				html += this.rowHtml( row, cols );
				if ( this.expanded.has( id ) ) {
					const v = this.variations.get( id );
					if ( v === 'loading' || ! v ) {
						html += `<tr class="ajsb-bpe-row is-variation is-loading"><td colspan="${ cols.length + 1 }"><span class="spinner is-active"></span> ${ esc( __( 'Loading variations…', 'ajsb-woo-bulk-product-editor' ) ) }</td></tr>`;
					} else {
						v.ids.forEach( ( vid ) => this.rows.get( vid ) && ( html += this.rowHtml( this.rows.get( vid ), cols ) ) );
						if ( ! v.ids.length ) {
							html += `<tr class="ajsb-bpe-row is-variation"><td colspan="${ cols.length + 1 }" class="ajsb-bpe-muted">${ esc( __( 'This product has no variations yet.', 'ajsb-woo-bulk-product-editor' ) ) }</td></tr>`;
						}
						if ( v.truncated ) {
							html += `<tr class="ajsb-bpe-row is-variation"><td colspan="${ cols.length + 1 }" class="ajsb-bpe-muted">${ esc( __( 'Only the first 500 variations are shown. Use the product screen for the rest.', 'ajsb-woo-bulk-product-editor' ) ) }</td></tr>`;
						}
					}
				}
			} );
			this.tbody.innerHTML = html;
			this.restoreActive();
		}

		rowHtml( row, cols ) {
			const isVar = row.kind === 'variation';
			const cls = [ 'ajsb-bpe-row', isVar ? 'is-variation' : '', this.selected.has( row.id ) ? 'is-selected' : '', 'status-' + esc( row.values.status ) ];
			return (
				`<tr class="${ cls.join( ' ' ) }" data-id="${ row.id }"${ isVar ? ` data-parent="${ row.parent_id }"` : '' }>` +
				`<td class="col-select is-sticky"><input type="checkbox" data-select aria-label="${ esc( sprintf( __( 'Select %s', 'ajsb-woo-bulk-product-editor' ), row.values.name ) ) }" ${ this.selected.has( row.id ) ? 'checked' : '' }></td>` +
				cols.map( ( c ) => this.cellHtml( row, c ) ).join( '' ) +
				'</tr>'
			);
		}

		isEditable( row, col ) {
			if ( ! S.inline_editing || ! col.editable || ! row.can_edit || row.locked.includes( col.key ) ) {
				return false;
			}
			return row.kind !== 'variation' || col.variation;
		}

		value( row, key ) {
			const p = this.pending.get( row.id + ':' + key );
			return p ? p.value : row.values[ key ];
		}

		cellHtml( row, col ) {
			const editable = this.isEditable( row, col );
			const dirty = this.pending.has( row.id + ':' + col.key );
			const cls = [ 'cell-' + col.type, editable ? 'is-editable' : 'is-readonly', dirty ? 'is-dirty' : '', col.key === 'name' ? 'is-sticky col-name' : '' ];
			let title = '';
			if ( ! editable && col.editable && S.inline_editing ) {
				title = row.kind === 'variation' && ! col.variation ? __( 'Not used by variations', 'ajsb-woo-bulk-product-editor' ) : __( 'Not editable for this product type', 'ajsb-woo-bulk-product-editor' );
			}
			if ( col.type === 'richtext' || col.type === 'taxonomy' ) {
				title = col.type === 'richtext' ? B.stripTags( this.value( row, col.key ) ).slice( 0, 300 ) : ( this.value( row, col.key ) || [] ).map( ( t ) => t.name ).join( ', ' );
			}
			return `<td data-col="${ esc( col.key ) }" class="${ cls.join( ' ' ) }" tabindex="-1"${ title ? ` title="${ esc( title ) }"` : '' }>${ this.cellContent( row, col ) }</td>`;
		}

		cellContent( row, col ) {
			const value = this.value( row, col.key );
			const dash = '<span class="ajsb-bpe-dash">—</span>';
			switch ( col.key ) {
				case 'name':
					return this.nameCell( row, value );
				case 'type':
					return `<span class="ajsb-bpe-type">${ esc( optionLabel( col, null, value ) ) }</span>`;
			}
			if ( row.display && row.display[ col.key ] !== undefined && row.locked.includes( col.key ) ) {
				return row.display[ col.key ] ? `<span class="ajsb-bpe-range">${ esc( row.display[ col.key ] ) }</span>` : dash;
			}
			switch ( col.type ) {
				case 'image':
					return value && value.url ? `<img src="${ esc( value.url ) }" alt="" loading="lazy" class="ajsb-bpe-thumb">` : '<span class="ajsb-bpe-thumb is-empty dashicons dashicons-format-image" aria-hidden="true"></span>';
				case 'price':
					return isEmpty( value ) ? dash : esc( B.formatPrice( value ) );
				case 'select': {
					if ( isEmpty( value ) && col.key !== 'tax_class' ) {
						return dash;
					}
					const label = optionLabel( col, row, value );
					return col.key === 'status' || col.key === 'stock_status' ? `<span class="ajsb-bpe-pill is-${ esc( value ) }">${ esc( label ) }</span>` : esc( label );
				}
				case 'checkbox':
					return value
						? `<span class="ajsb-bpe-check is-on" role="img" aria-label="${ esc( __( 'Yes', 'ajsb-woo-bulk-product-editor' ) ) }"></span>`
						: `<span class="ajsb-bpe-check" role="img" aria-label="${ esc( __( 'No', 'ajsb-woo-bulk-product-editor' ) ) }"></span>`;
				case 'taxonomy': {
					const terms = value || [];
					if ( ! terms.length ) {
						return dash;
					}
					const shown = terms.slice( 0, 3 ).map( ( t ) => `<span class="ajsb-bpe-chip">${ esc( t.name ) }</span>` ).join( '' );
					return shown + ( terms.length > 3 ? `<span class="ajsb-bpe-more">+${ terms.length - 3 }</span>` : '' );
				}
				case 'richtext': {
					const text = B.stripTags( value );
					return text ? `<span class="ajsb-bpe-clip">${ esc( text.slice( 0, 140 ) ) }</span>` : dash;
				}
				case 'attributes':
					return this.attributesText( row, value ) || dash;
			}
			return isEmpty( value ) ? dash : esc( value );
		}

		nameCell( row, value ) {
			if ( row.kind === 'variation' ) {
				return `<div class="ajsb-bpe-name is-variation"><span class="ajsb-bpe-indent" aria-hidden="true">↳</span><span class="ajsb-bpe-name__text">${ esc( value ) }</span>${ this.flags( row ) }</div>`;
			}
			const canExpand = row.children > 0 && S.variation_editing;
			const open = this.expanded.has( row.id );
			const expander = canExpand
				? `<button type="button" class="ajsb-bpe-expander${ open ? ' is-open' : '' }" data-expand aria-expanded="${ open }" title="${ esc( sprintf( _n( '%d variation', '%d variations', row.children, 'ajsb-woo-bulk-product-editor' ), row.children ) ) }"><span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span><span class="screen-reader-text">${ esc( __( 'Show variations', 'ajsb-woo-bulk-product-editor' ) ) }</span></button>`
				: '<span class="ajsb-bpe-expander-space"></span>';
			const actions =
				'<span class="ajsb-bpe-row-actions">' +
				( row.edit_url ? `<a href="${ esc( row.edit_url ) }" target="_blank" rel="noopener" title="${ esc( __( 'Open product screen', 'ajsb-woo-bulk-product-editor' ) ) }"><span class="dashicons dashicons-external" aria-hidden="true"></span><span class="screen-reader-text">${ esc( __( 'Edit', 'ajsb-woo-bulk-product-editor' ) ) }</span></a>` : '' ) +
				( row.view_url ? `<a href="${ esc( row.view_url ) }" target="_blank" rel="noopener" title="${ esc( __( 'View in store', 'ajsb-woo-bulk-product-editor' ) ) }"><span class="dashicons dashicons-visibility" aria-hidden="true"></span><span class="screen-reader-text">${ esc( __( 'View', 'ajsb-woo-bulk-product-editor' ) ) }</span></a>` : '' ) +
				`<a href="${ esc( cfg.urls.history + '&product=' + row.id ) }" title="${ esc( __( 'Change history', 'ajsb-woo-bulk-product-editor' ) ) }"><span class="dashicons dashicons-backup" aria-hidden="true"></span><span class="screen-reader-text">${ esc( __( 'History', 'ajsb-woo-bulk-product-editor' ) ) }</span></a>` +
				'</span>';
			return `<div class="ajsb-bpe-name">${ expander }<span class="ajsb-bpe-name__text">${ esc( value ) }</span>${ this.flags( row ) }${ actions }</div>`;
		}

		flags( row ) {
			const out = [];
			const f = row.flags || {};
			if ( f.no_sku ) {
				out.push( [ 'no-sku', __( 'SKU', 'ajsb-woo-bulk-product-editor' ), __( 'Missing SKU', 'ajsb-woo-bulk-product-editor' ) ] );
			}
			if ( f.no_image ) {
				out.push( [ 'no-image', __( 'IMG', 'ajsb-woo-bulk-product-editor' ), __( 'Missing image', 'ajsb-woo-bulk-product-editor' ) ] );
			}
			if ( f.no_price && row.type !== 'variable' ) {
				out.push( [ 'no-price', __( 'PRICE', 'ajsb-woo-bulk-product-editor' ), __( 'Missing price', 'ajsb-woo-bulk-product-editor' ) ] );
			}
			return out.length ? '<span class="ajsb-bpe-flags">' + out.map( ( [ c, t, title ] ) => `<span class="ajsb-bpe-flag is-${ c }" title="${ esc( title ) }">${ esc( t ) }</span>` ).join( '' ) + '</span>' : '';
		}

		attributesText( row, value ) {
			if ( row.kind !== 'variation' ) {
				return esc( value || '' );
			}
			const defs = this.attrDefs.get( row.parent_id ) || [];
			return Object.entries( value || {} )
				.map( ( [ key, v ] ) => {
					const def = defs.find( ( d ) => d.key === key );
					const opt = def && def.options.find( ( o ) => o.value === v );
					return `<span class="ajsb-bpe-chip">${ esc( def ? def.label : key ) }: ${ esc( v === '' ? __( 'Any', 'ajsb-woo-bulk-product-editor' ) : opt ? opt.label : v ) }</span>`;
				} )
				.join( '' );
		}

		cellEl( id, key ) {
			return this.tbody.querySelector( `tr[data-id="${ id }"] td[data-col="${ key }"]` );
		}

		renderCell( id, key ) {
			const td = this.cellEl( id, key );
			const row = this.rows.get( id );
			if ( ! td || ! row ) {
				return;
			}
			const fresh = el( `<table><tbody><tr>${ this.cellHtml( row, COLS.get( key ) ) }</tr></tbody></table>` ).querySelector( 'td' );
			const hadFocus = this.hasFocus( td );
			td.replaceWith( fresh );
			this.restoreActive( hadFocus );
		}

		/** Replace a row's data and re-render it (and its parent's expander state). */
		updateRow( row ) {
			this.rows.set( row.id, row );
			const tr = this.tbody.querySelector( `tr[data-id="${ row.id }"]` );
			if ( ! tr ) {
				return;
			}
			const fresh = el( `<table><tbody>${ this.rowHtml( row, this.visibleColumns() ) }</tbody></table>` ).querySelector( 'tr' );
			const hadFocus = this.hasFocus( tr );
			if ( this.editing && this.editing.row.id === row.id ) {
				// Keep the open editor: refresh the row's other cells around it.
				this.editing.row = row;
				fresh.querySelectorAll( 'td[data-col]' ).forEach( ( td ) => {
					const old = tr.querySelector( `td[data-col="${ td.dataset.col }"]` );
					if ( old && td.dataset.col !== this.editing.col.key ) {
						old.replaceWith( td );
					}
				} );
				tr.className = fresh.className;
			} else {
				tr.replaceWith( fresh );
			}
			this.restoreActive( hadFocus && ! this.editing );
		}

		renderFooter() {
			const st = this.state;
			const from = st.total ? ( st.page - 1 ) * st.perPage + 1 : 0;
			const to = Math.min( st.total, st.page * st.perPage );
			const sizes = [ ...new Set( [ ...PER_PAGE, st.perPage ] ) ].sort( ( a, b ) => a - b );
			this.$( 'footer' ).innerHTML =
				`<div class="ajsb-bpe-footer__info">${ esc( sprintf( __( '%1$s–%2$s of %3$s products', 'ajsb-woo-bulk-product-editor' ), B.formatNumber( from ), B.formatNumber( to ), B.formatNumber( st.total ) ) ) }</div>` +
				'<div class="ajsb-bpe-pager">' +
				`<label>${ esc( __( 'Per page', 'ajsb-woo-bulk-product-editor' ) ) } <select data-per-page>${ sizes.map( ( n ) => `<option ${ n === st.perPage ? 'selected' : '' }>${ n }</option>` ).join( '' ) }</select></label>` +
				`<button type="button" class="button" data-page="1" ${ st.page <= 1 ? 'disabled' : '' } aria-label="${ esc( __( 'First page', 'ajsb-woo-bulk-product-editor' ) ) }">«</button>` +
				`<button type="button" class="button" data-page="${ st.page - 1 }" ${ st.page <= 1 ? 'disabled' : '' } aria-label="${ esc( __( 'Previous page', 'ajsb-woo-bulk-product-editor' ) ) }">‹</button>` +
				`<span class="ajsb-bpe-pager__current"><input type="number" min="1" max="${ st.pages }" value="${ st.page }" data-page-input aria-label="${ esc( __( 'Current page', 'ajsb-woo-bulk-product-editor' ) ) }"> ${ esc( sprintf( __( 'of %s', 'ajsb-woo-bulk-product-editor' ), B.formatNumber( st.pages ) ) ) }</span>` +
				`<button type="button" class="button" data-page="${ st.page + 1 }" ${ st.page >= st.pages ? 'disabled' : '' } aria-label="${ esc( __( 'Next page', 'ajsb-woo-bulk-product-editor' ) ) }">›</button>` +
				`<button type="button" class="button" data-page="${ st.pages }" ${ st.page >= st.pages ? 'disabled' : '' } aria-label="${ esc( __( 'Last page', 'ajsb-woo-bulk-product-editor' ) ) }">»</button>` +
				'</div>';
		}

		announce( text ) {
			this.$( 'live' ).textContent = text;
		}

		/* ---------------- toolbar ---------------- */

		bindToolbar() {
			const search = this.$( 'search' );
			const runSearch = B.debounce( () => {
				const value = search.value.trim();
				if ( ( this.state.filters.search || '' ) === value ) {
					return;
				}
				this.navigate( () => {
					this.state.filters = { ...this.state.filters, search: value };
					this.state.page = 1;
					this.allMatching = false;
				} );
			}, 350 );
			search.addEventListener( 'input', runSearch );
			search.addEventListener( 'keydown', ( e ) => {
				if ( e.key === 'Enter' ) {
					e.preventDefault();
					runSearch.cancel();
					runSearch();
				} else if ( e.key === 'Escape' && search.value ) {
					search.value = '';
					runSearch();
				}
			} );

			this.$( 'filters-toggle' ).addEventListener( 'click', () => this.toggleFilterPanel() );
			this.$( 'columns' ).addEventListener( 'click', () => this.toggleColumnsPanel() );
			this.$( 'undo' ).addEventListener( 'click', () => this.undo() );
			this.$( 'redo' ).addEventListener( 'click', () => this.redo() );
			this.$( 'save' ).addEventListener( 'click', () => this.savePending() );
			this.$( 'discard' ).addEventListener( 'click', () => this.discardPending() );
			this.$( 'bulk' ).addEventListener( 'click', () => this.openBulk() );
			this.$( 'export' ).addEventListener( 'click', () => this.openExport() );
			this.$( 'shortcuts' ).addEventListener( 'click', () => this.showShortcuts() );
			this.$( 'presets' ).addEventListener( 'change', ( e ) => this.onPreset( e.target ) );
			this.$( 'bulk' ).hidden = ! S.bulk_operations;
			this.$( 'undo' ).parentElement.hidden = ! S.undo;

			this.$( 'footer' ).addEventListener( 'click', ( e ) => {
				const btn = e.target.closest( '[data-page]' );
				if ( btn && ! btn.disabled ) {
					this.goTo( Number( btn.dataset.page ) );
				}
			} );
			this.$( 'footer' ).addEventListener( 'change', ( e ) => {
				if ( e.target.matches( '[data-per-page]' ) ) {
					this.navigate( () => {
						this.state.perPage = Number( e.target.value );
						this.state.page = 1;
						this.savePrefs();
					} );
				} else if ( e.target.matches( '[data-page-input]' ) ) {
					this.goTo( Number( e.target.value ) );
				}
			} );
			this.$( 'selection-bar' ).addEventListener( 'click', ( e ) => {
				if ( e.target.closest( '[data-select-matching]' ) ) {
					this.allMatching = true;
					this.updateSelectionUI();
				} else if ( e.target.closest( '[data-clear-selection]' ) ) {
					this.selected.clear();
					this.allMatching = false;
					this.renderBody();
					this.updateSelectionUI();
				}
			} );
			this.$( 'insights' ).addEventListener( 'click', ( e ) => {
				const card = e.target.closest( '[data-insight]' );
				if ( card && this.insightFilters ) {
					this.navigate( () => {
						this.applyFilters( this.insightFilters[ card.dataset.insight ] || {}, false );
						this.$( 'presets' ).value = '';
					} );
				} else if ( e.target.closest( '[data-insights-refresh]' ) ) {
					this.loadInsights( true );
				}
			} );
		}

		goTo( page ) {
			const p = Math.min( Math.max( 1, page || 1 ), this.state.pages );
			if ( p === this.state.page ) {
				this.renderFooter();
				return;
			}
			this.navigate( () => ( this.state.page = p ) );
			this.wrap.scrollTop = 0;
		}

		async loadInsights( refresh = false ) {
			const box = this.$( 'insights' );
			let data;
			try {
				data = await B.api( 'insights', { refresh } );
			} catch ( e ) {
				box.hidden = true;
				return;
			}
			this.insightFilters = data.filters;
			const labels = {
				total: [ __( 'Products', 'ajsb-woo-bulk-product-editor' ), '' ],
				missing_sku: [ __( 'Missing SKU', 'ajsb-woo-bulk-product-editor' ), 'warn' ],
				missing_image: [ __( 'Missing image', 'ajsb-woo-bulk-product-editor' ), 'warn' ],
				missing_desc: [ __( 'No description', 'ajsb-woo-bulk-product-editor' ), 'warn' ],
				duplicate_sku: [ __( 'Duplicate SKUs', 'ajsb-woo-bulk-product-editor' ), 'bad' ],
				duplicate_name: [ __( 'Duplicate names', 'ajsb-woo-bulk-product-editor' ), 'warn' ],
				out_of_stock: [ __( 'Out of stock', 'ajsb-woo-bulk-product-editor' ), 'bad' ],
				drafts: [ __( 'Drafts & pending', 'ajsb-woo-bulk-product-editor' ), '' ],
			};
			box.innerHTML =
				Object.entries( labels )
					.map( ( [ key, [ label, tone ] ] ) => {
						const n = data.counts[ key ] || 0;
						return `<button type="button" class="ajsb-bpe-insight ${ n && tone ? 'is-' + tone : '' }" data-insight="${ key }" title="${ esc( __( 'Show these products', 'ajsb-woo-bulk-product-editor' ) ) }"><strong>${ B.formatNumber( n ) }</strong><span>${ esc( label ) }</span></button>`;
					} )
					.join( '' ) +
				`<button type="button" class="ajsb-bpe-insight-refresh button-link" data-insights-refresh title="${ esc( __( 'Recount', 'ajsb-woo-bulk-product-editor' ) ) }"><span class="dashicons dashicons-update" aria-hidden="true"></span><span class="screen-reader-text">${ esc( __( 'Recount', 'ajsb-woo-bulk-product-editor' ) ) }</span></button>`;
		}

		/* ---------------- filters ---------------- */

		toggleFilterPanel( force ) {
			const panel = this.$( 'filter-panel' );
			const open = force !== undefined ? force : panel.hidden;
			if ( open && ! panel.dataset.built ) {
				this.buildFilterPanel( this.state.filters );
			}
			panel.hidden = ! open;
			this.$( 'filters-toggle' ).setAttribute( 'aria-expanded', String( open ) );
			if ( open ) {
				this.$( 'columns-panel' ).hidden = true;
				const first = panel.querySelector( 'input' );
				if ( first ) {
					first.focus();
				}
			}
		}

		buildFilterPanel( f ) {
			const panel = this.$( 'filter-panel' );
			panel.dataset.built = '1';
			const fo = cfg.filterOptions;
			const checks = ( name, options, values ) =>
				options.map( ( o ) => `<label><input type="checkbox" name="${ name }" value="${ esc( o.value ) }" ${ ( values || [] ).includes( o.value ) ? 'checked' : '' }> ${ esc( o.label ) }</label>` ).join( '' );
			const range = ( label, prefix ) =>
				`<div class="ajsb-bpe-field"><span class="ajsb-bpe-field__label">${ esc( label ) }</span><div class="ajsb-bpe-range-inputs">` +
				`<input type="number" step="any" name="${ prefix }_min" value="${ esc( f[ prefix + '_min' ] ?? '' ) }" placeholder="${ esc( __( 'Min', 'ajsb-woo-bulk-product-editor' ) ) }" aria-label="${ esc( label + ' ' + __( 'minimum', 'ajsb-woo-bulk-product-editor' ) ) }">` +
				`<span>–</span><input type="number" step="any" name="${ prefix }_max" value="${ esc( f[ prefix + '_max' ] ?? '' ) }" placeholder="${ esc( __( 'Max', 'ajsb-woo-bulk-product-editor' ) ) }" aria-label="${ esc( label + ' ' + __( 'maximum', 'ajsb-woo-bulk-product-editor' ) ) }"></div></div>`;
			const select = ( name, label, options ) =>
				`<label class="ajsb-bpe-field"><span class="ajsb-bpe-field__label">${ esc( label ) }</span><select name="${ name }">` +
				options.map( ( [ v, l ] ) => `<option value="${ v }" ${ ( f[ name ] || '' ) === v ? 'selected' : '' }>${ esc( l ) }</option>` ).join( '' ) +
				'</select></label>';
			const missing = [
				[ 'image', __( 'Image', 'ajsb-woo-bulk-product-editor' ) ],
				[ 'sku', __( 'SKU', 'ajsb-woo-bulk-product-editor' ) ],
				[ 'description', __( 'Description', 'ajsb-woo-bulk-product-editor' ) ],
				[ 'short_description', __( 'Short description', 'ajsb-woo-bulk-product-editor' ) ],
				[ 'price', __( 'Price', 'ajsb-woo-bulk-product-editor' ) ],
				[ 'category', __( 'Category', 'ajsb-woo-bulk-product-editor' ) ],
			];

			panel.innerHTML =
				'<form class="ajsb-bpe-filters" novalidate><div class="ajsb-bpe-filters__grid">' +
				`<label class="ajsb-bpe-field"><span class="ajsb-bpe-field__label">${ esc( __( 'Product name', 'ajsb-woo-bulk-product-editor' ) ) }</span><input type="text" name="name" value="${ esc( f.name || '' ) }"></label>` +
				`<label class="ajsb-bpe-field"><span class="ajsb-bpe-field__label">${ esc( __( 'SKU contains', 'ajsb-woo-bulk-product-editor' ) ) }</span><input type="text" name="sku" value="${ esc( f.sku || '' ) }"></label>` +
				`<label class="ajsb-bpe-field"><span class="ajsb-bpe-field__label">${ esc( __( 'Product IDs', 'ajsb-woo-bulk-product-editor' ) ) }</span><input type="text" name="ids" value="${ esc( ( f.ids || [] ).join( ', ' ) ) }" placeholder="12, 15, 20"></label>` +
				`<fieldset class="ajsb-bpe-field"><legend class="ajsb-bpe-field__label">${ esc( __( 'Product type', 'ajsb-woo-bulk-product-editor' ) ) }</legend><div class="ajsb-bpe-checks">${ checks( 'type', fo.types, f.type ) }</div></fieldset>` +
				`<div class="ajsb-bpe-field" data-terms="category"><span class="ajsb-bpe-field__label">${ esc( __( 'Category', 'ajsb-woo-bulk-product-editor' ) ) }</span></div>` +
				`<div class="ajsb-bpe-field" data-terms="tag"><span class="ajsb-bpe-field__label">${ esc( __( 'Tag', 'ajsb-woo-bulk-product-editor' ) ) }</span></div>` +
				( cfg.brandTaxonomy ? `<div class="ajsb-bpe-field" data-terms="brand"><span class="ajsb-bpe-field__label">${ esc( __( 'Brand', 'ajsb-woo-bulk-product-editor' ) ) }</span></div>` : '' ) +
				range( __( 'Regular price', 'ajsb-woo-bulk-product-editor' ), 'regular' ) +
				range( __( 'Sale price', 'ajsb-woo-bulk-product-editor' ), 'sale' ) +
				range( __( 'Stock quantity', 'ajsb-woo-bulk-product-editor' ), 'stock' ) +
				`<fieldset class="ajsb-bpe-field"><legend class="ajsb-bpe-field__label">${ esc( __( 'Stock status', 'ajsb-woo-bulk-product-editor' ) ) }</legend><div class="ajsb-bpe-checks">${ checks( 'stock_status', fo.stockStatuses, f.stock_status ) }</div></fieldset>` +
				`<fieldset class="ajsb-bpe-field"><legend class="ajsb-bpe-field__label">${ esc( __( 'Product status', 'ajsb-woo-bulk-product-editor' ) ) }</legend><div class="ajsb-bpe-checks">${ checks( 'status', fo.statuses, f.status ) }</div></fieldset>` +
				select( 'featured', __( 'Featured', 'ajsb-woo-bulk-product-editor' ), [ [ '', __( 'Any', 'ajsb-woo-bulk-product-editor' ) ], [ 'yes', __( 'Featured only', 'ajsb-woo-bulk-product-editor' ) ], [ 'no', __( 'Not featured', 'ajsb-woo-bulk-product-editor' ) ] ] ) +
				select( 'sale', __( 'Sale price', 'ajsb-woo-bulk-product-editor' ), [ [ '', __( 'Any', 'ajsb-woo-bulk-product-editor' ) ], [ 'with', __( 'With a sale price', 'ajsb-woo-bulk-product-editor' ) ], [ 'without', __( 'Without a sale price', 'ajsb-woo-bulk-product-editor' ) ] ] ) +
				select( 'duplicates', __( 'Duplicates', 'ajsb-woo-bulk-product-editor' ), [ [ '', __( 'Don\'t check', 'ajsb-woo-bulk-product-editor' ) ], [ 'sku', __( 'Duplicate SKUs', 'ajsb-woo-bulk-product-editor' ) ], [ 'name', __( 'Duplicate names', 'ajsb-woo-bulk-product-editor' ) ] ] ) +
				`<fieldset class="ajsb-bpe-field"><legend class="ajsb-bpe-field__label">${ esc( __( 'Missing', 'ajsb-woo-bulk-product-editor' ) ) }</legend><div class="ajsb-bpe-checks">${ checks( 'missing', missing.map( ( [ value, label ] ) => ( { value, label } ) ), f.missing ) }</div></fieldset>` +
				'</div><div class="ajsb-bpe-filters__actions">' +
				`<button type="submit" class="button button-primary">${ esc( __( 'Apply filters', 'ajsb-woo-bulk-product-editor' ) ) }</button>` +
				`<button type="button" class="button" data-reset>${ esc( __( 'Clear all', 'ajsb-woo-bulk-product-editor' ) ) }</button>` +
				`<button type="button" class="button-link" data-save-preset>${ esc( __( 'Save as a filter…', 'ajsb-woo-bulk-product-editor' ) ) }</button>` +
				'</div></form>';

			this.termSelects = {};
			const taxonomies = { category: 'product_cat', tag: 'product_tag', brand: cfg.brandTaxonomy };
			panel.querySelectorAll( '[data-terms]' ).forEach( ( box ) => {
				const key = box.dataset.terms;
				this.termSelects[ key ] = new B.TermSelect( box, { taxonomy: taxonomies[ key ], selected: ( f[ key ] || [] ).map( ( id ) => ( { id, name: '#' + id } ) ) } );
			} );

			const form = panel.querySelector( 'form' );
			form.addEventListener( 'submit', ( e ) => {
				e.preventDefault();
				this.navigate( () => {
					this.applyFilters( { ...this.collectFilters(), search: this.state.filters.search || '' }, false );
					this.$( 'presets' ).value = '';
				} );
			} );
			form.querySelector( '[data-reset]' ).addEventListener( 'click', () => {
				this.navigate( () => {
					this.$( 'search' ).value = '';
					this.applyFilters( {}, true );
					this.$( 'presets' ).value = '';
				} );
			} );
			form.querySelector( '[data-save-preset]' ).addEventListener( 'click', () => this.savePreset() );
		}

		collectFilters() {
			const form = this.$( 'filter-panel' ).querySelector( 'form' );
			if ( ! form ) {
				return { ...this.state.filters };
			}
			const data = new window.FormData( form );
			const f = {};
			[ 'name', 'sku', 'featured', 'sale', 'duplicates', 'regular_min', 'regular_max', 'sale_min', 'sale_max', 'stock_min', 'stock_max' ].forEach( ( k ) => {
				const v = String( data.get( k ) || '' ).trim();
				if ( v ) {
					f[ k ] = v;
				}
			} );
			[ 'type', 'stock_status', 'status', 'missing' ].forEach( ( k ) => {
				const v = data.getAll( k );
				if ( v.length ) {
					f[ k ] = v;
				}
			} );
			const ids = String( data.get( 'ids' ) || '' ).split( /[\s,]+/ ).map( Number ).filter( ( n ) => n > 0 );
			if ( ids.length ) {
				f.ids = ids;
			}
			Object.entries( this.termSelects || {} ).forEach( ( [ k, ts ] ) => {
				if ( ts.ids().length ) {
					f[ k ] = ts.ids();
				}
			} );
			return f;
		}

		/** Replace the current filters (does not load; callers go through navigate()). */
		applyFilters( filters, clearSearch ) {
			const search = clearSearch ? '' : filters.search || '';
			this.state.filters = { ...filters, search };
			this.$( 'search' ).value = search;
			this.state.page = 1;
			this.allMatching = false;
			const panel = this.$( 'filter-panel' );
			if ( panel.dataset.built ) {
				this.buildFilterPanel( this.state.filters );
			}
			this.updateFilterBadge();
		}

		updateFilterBadge() {
			const count = Object.entries( this.state.filters ).filter( ( [ k, v ] ) => k !== 'search' && ! isEmpty( v ) ).length;
			const badge = this.$( 'filter-count' );
			badge.hidden = ! count;
			badge.textContent = String( count );
		}

		renderPresets() {
			const select = this.$( 'presets' );
			const current = select.value;
			select.innerHTML =
				`<option value="">${ esc( __( 'Saved filters…', 'ajsb-woo-bulk-product-editor' ) ) }</option>` +
				( cfg.presets || [] ).map( ( p ) => `<option value="${ esc( p.id ) }">${ esc( p.name ) }${ p.shared ? ' ' + esc( __( '(shared)', 'ajsb-woo-bulk-product-editor' ) ) : '' }</option>` ).join( '' ) +
				`<option disabled>──────</option><option value="__save">${ esc( __( 'Save current filters…', 'ajsb-woo-bulk-product-editor' ) ) }</option>` +
				`<option value="__manage">${ esc( __( 'Manage saved filters', 'ajsb-woo-bulk-product-editor' ) ) }</option>`;
			select.value = ( cfg.presets || [] ).some( ( p ) => p.id === current ) ? current : '';
		}

		onPreset( select ) {
			const value = select.value;
			if ( value === '__save' ) {
				select.value = '';
				this.savePreset();
				return;
			}
			if ( value === '__manage' ) {
				window.location.href = cfg.urls.filters;
				return;
			}
			const preset = ( cfg.presets || [] ).find( ( p ) => p.id === value );
			this.navigate( () => this.applyFilters( preset ? preset.filters : {}, ! preset ) );
		}

		savePreset() {
			const filters = this.$( 'filter-panel' ).dataset.built ? { ...this.collectFilters(), search: this.state.filters.search || '' } : this.state.filters;
			const content = el(
				`<div class="ajsb-bpe-form"><label>${ esc( __( 'Name', 'ajsb-woo-bulk-product-editor' ) ) }<input type="text" name="name" maxlength="80" autofocus></label>` +
					( cfg.canManage ? `<label class="ajsb-bpe-toggle"><input type="checkbox" name="shared"><span>${ esc( __( 'Share with everyone who uses the editor', 'ajsb-woo-bulk-product-editor' ) ) }</span></label>` : '' ) +
					`<p class="description">${ esc( __( 'Saving with an existing name replaces that filter.', 'ajsb-woo-bulk-product-editor' ) ) }</p></div>`
			);
			const save = async () => {
				const name = content.querySelector( '[name=name]' ).value.trim();
				if ( ! name ) {
					B.toast( __( 'Give the filter a name.', 'ajsb-woo-bulk-product-editor' ), 'error' );
					return false;
				}
				try {
					cfg.presets = await B.api( 'filters_save', { name, filters, shared: !! content.querySelector( '[name=shared]:checked' ) } );
				} catch ( e ) {
					B.toast( e.message, 'error' );
					return false;
				}
				this.renderPresets();
				const saved = cfg.presets.find( ( p ) => p.name.toLowerCase() === name.toLowerCase() );
				if ( saved ) {
					this.$( 'presets' ).value = saved.id;
				}
				B.toast( __( 'Filter saved.', 'ajsb-woo-bulk-product-editor' ) );
				return true;
			};
			const dialog = B.modal( {
				title: __( 'Save filter', 'ajsb-woo-bulk-product-editor' ),
				content,
				buttons: [ { label: __( 'Cancel', 'ajsb-woo-bulk-product-editor' ) }, { label: __( 'Save', 'ajsb-woo-bulk-product-editor' ), primary: true, action: save } ],
			} );
			content.querySelector( '[name=name]' ).addEventListener( 'keydown', ( e ) => {
				if ( e.key === 'Enter' ) {
					e.preventDefault();
					save().then( ( ok ) => ok && dialog.close() );
				}
			} );
		}

		/* ---------------- columns panel ---------------- */

		toggleColumnsPanel( force ) {
			const panel = this.$( 'columns-panel' );
			const open = force !== undefined ? force : panel.hidden;
			panel.hidden = ! open;
			this.$( 'columns' ).setAttribute( 'aria-expanded', String( open ) );
			if ( open ) {
				this.$( 'filter-panel' ).hidden = true;
				this.renderColumnsPanel();
			}
		}

		renderColumnsPanel() {
			const panel = this.$( 'columns-panel' );
			panel.innerHTML =
				`<div class="ajsb-bpe-columns-panel__head"><strong>${ esc( __( 'Columns', 'ajsb-woo-bulk-product-editor' ) ) }</strong>` +
				`<span class="description">${ esc( __( 'Drag to reorder, or use the arrows. Name always stays first. Drag a header edge to resize.', 'ajsb-woo-bulk-product-editor' ) ) }</span>` +
				`<button type="button" class="button-link" data-reset-cols>${ esc( __( 'Reset to default', 'ajsb-woo-bulk-product-editor' ) ) }</button></div>` +
				'<ul class="ajsb-bpe-col-list">' +
				this.prefs.order
					.map( ( key, i ) => {
						const c = COLS.get( key );
						return (
							`<li draggable="true" data-col="${ esc( key ) }"><span class="dashicons dashicons-menu ajsb-bpe-handle" aria-hidden="true"></span>` +
							`<label><input type="checkbox" ${ this.prefs.hidden.has( key ) ? '' : 'checked' }> ${ esc( c.label ) }</label>` +
							`<span class="ajsb-bpe-col-move"><button type="button" class="button-link" data-move="-1" ${ i === 0 ? 'disabled' : '' } aria-label="${ esc( sprintf( __( 'Move %s up', 'ajsb-woo-bulk-product-editor' ), c.label ) ) }">↑</button>` +
							`<button type="button" class="button-link" data-move="1" ${ i === this.prefs.order.length - 1 ? 'disabled' : '' } aria-label="${ esc( sprintf( __( 'Move %s down', 'ajsb-woo-bulk-product-editor' ), c.label ) ) }">↓</button></span></li>`
						);
					} )
					.join( '' ) +
				'</ul>';

			if ( panel.dataset.bound ) {
				return;
			}
			panel.dataset.bound = '1';
			let dragKey = null;
			panel.addEventListener( 'change', ( e ) => {
				const li = e.target.closest( 'li' );
				if ( li ) {
					if ( e.target.checked ) {
						this.prefs.hidden.delete( li.dataset.col );
					} else {
						this.prefs.hidden.add( li.dataset.col );
					}
					this.columnsChanged();
				}
			} );
			panel.addEventListener( 'click', ( e ) => {
				const move = e.target.closest( '[data-move]' );
				if ( move ) {
					const key = move.closest( 'li' ).dataset.col;
					const i = this.prefs.order.indexOf( key );
					const j = i + Number( move.dataset.move );
					if ( j >= 0 && j < this.prefs.order.length ) {
						this.prefs.order.splice( i, 1 );
						this.prefs.order.splice( j, 0, key );
						this.columnsChanged( true );
						const again = panel.querySelector( `li[data-col="${ key }"] [data-move="${ move.dataset.move }"]` );
						if ( again && ! again.disabled ) {
							again.focus();
						}
					}
				}
				if ( e.target.closest( '[data-reset-cols]' ) ) {
					const keys = cfg.columns.map( ( c ) => c.key ).filter( ( k ) => k !== 'name' );
					this.prefs = { order: keys, hidden: new Set( keys.filter( ( k ) => ! S.default_columns.includes( k ) ) ), widths: {} };
					this.columnsChanged( true );
					if ( S.remember_columns ) {
						B.api( 'reset_prefs' ).catch( () => {} );
					}
				}
			} );
			panel.addEventListener( 'dragstart', ( e ) => {
				const li = e.target.closest( 'li' );
				dragKey = li && li.dataset.col;
				if ( li ) {
					li.classList.add( 'is-dragging' );
					e.dataTransfer.effectAllowed = 'move';
					e.dataTransfer.setData( 'text/plain', dragKey );
				}
			} );
			panel.addEventListener( 'dragend', () => {
				dragKey = null;
				panel.querySelectorAll( '.is-dragging, .is-drop-before, .is-drop-after' ).forEach( ( n ) => n.classList.remove( 'is-dragging', 'is-drop-before', 'is-drop-after' ) );
			} );
			panel.addEventListener( 'dragover', ( e ) => {
				const li = e.target.closest( 'li' );
				if ( ! li || ! dragKey ) {
					return;
				}
				e.preventDefault();
				const after = e.clientY > li.getBoundingClientRect().top + li.offsetHeight / 2;
				panel.querySelectorAll( '.is-drop-before, .is-drop-after' ).forEach( ( n ) => n.classList.remove( 'is-drop-before', 'is-drop-after' ) );
				li.classList.add( after ? 'is-drop-after' : 'is-drop-before' );
			} );
			panel.addEventListener( 'drop', ( e ) => {
				const li = e.target.closest( 'li' );
				if ( ! li || ! dragKey || li.dataset.col === dragKey ) {
					return;
				}
				e.preventDefault();
				const after = li.classList.contains( 'is-drop-after' );
				const order = this.prefs.order.filter( ( k ) => k !== dragKey );
				order.splice( order.indexOf( li.dataset.col ) + ( after ? 1 : 0 ), 0, dragKey );
				this.prefs.order = order;
				this.columnsChanged( true );
			} );
		}

		columnsChanged( rerenderPanel ) {
			this.renderHead();
			this.renderBody();
			if ( rerenderPanel ) {
				this.renderColumnsPanel();
			}
			this.savePrefs();
		}

		/* ---------------- grid events ---------------- */

		bindGrid() {
			// Sorting and select-all.
			this.thead.addEventListener( 'click', ( e ) => {
				const sort = e.target.closest( '[data-sort]' );
				if ( sort ) {
					this.navigate( () => {
						const key = sort.dataset.sort;
						this.state.order = this.state.orderby === key && this.state.order === 'asc' ? 'desc' : 'asc';
						this.state.orderby = key;
						this.state.page = 1;
						this.renderHead();
					} );
				}
			} );
			this.thead.addEventListener( 'change', ( e ) => {
				if ( e.target.matches( '[data-select-all]' ) ) {
					this.tbody.querySelectorAll( 'tr[data-id]' ).forEach( ( tr ) => {
						const id = Number( tr.dataset.id );
						if ( e.target.checked ) {
							this.selected.add( id );
						} else {
							this.selected.delete( id );
						}
					} );
					if ( ! e.target.checked ) {
						this.allMatching = false;
					}
					this.renderBody();
					this.updateSelectionUI();
				}
			} );

			// Column resizing.
			this.thead.addEventListener( 'pointerdown', ( e ) => {
				const handle = e.target.closest( '[data-resize]' );
				if ( ! handle ) {
					return;
				}
				e.preventDefault();
				const key = handle.dataset.resize;
				const col = this.colgroup.querySelector( `col[data-col="${ key }"]` );
				const startX = e.clientX;
				const startW = col.getBoundingClientRect().width || this.width( COLS.get( key ) );
				const tableW = this.table.getBoundingClientRect().width;
				handle.setPointerCapture( e.pointerId );
				document.body.classList.add( 'ajsb-bpe-resizing' );
				const move = ( ev ) => {
					const w = Math.max( 50, Math.round( startW + ev.clientX - startX ) );
					col.style.width = w + 'px';
					this.table.style.width = tableW + ( w - startW ) + 'px';
					this.prefs.widths[ key ] = w;
				};
				const up = () => {
					handle.removeEventListener( 'pointermove', move );
					handle.removeEventListener( 'pointerup', up );
					document.body.classList.remove( 'ajsb-bpe-resizing' );
					this.savePrefs();
				};
				handle.addEventListener( 'pointermove', move );
				handle.addEventListener( 'pointerup', up );
			} );
			this.thead.addEventListener( 'dblclick', ( e ) => {
				const handle = e.target.closest( '[data-resize]' );
				if ( handle ) {
					delete this.prefs.widths[ handle.dataset.resize ];
					this.renderHead();
					this.savePrefs();
				}
			} );

			// Body: selection, expand, edit.
			this.tbody.addEventListener( 'click', ( e ) => {
				const tr = e.target.closest( 'tr[data-id]' );
				if ( ! tr ) {
					return;
				}
				const id = Number( tr.dataset.id );
				if ( e.target.matches( '[data-select]' ) ) {
					this.toggleSelect( id, e.target.checked, e.shiftKey );
					return;
				}
				if ( e.target.closest( '[data-expand]' ) ) {
					this.toggleExpand( id );
					return;
				}
				if ( e.target.closest( 'a' ) ) {
					return;
				}
				const td = e.target.closest( 'td[data-col]' );
				if ( ! td || ( this.editing && this.editing.td === td ) ) {
					return;
				}
				this.setActive( id, td.dataset.col );
				if ( td.classList.contains( 'is-editable' ) ) {
					this.startEdit( td );
				}
			} );
		}

		toggleSelect( id, checked, range ) {
			const ids = [ ...this.tbody.querySelectorAll( 'tr[data-id]' ) ].map( ( tr ) => Number( tr.dataset.id ) );
			let targets = [ id ];
			if ( range && this.lastClicked !== null && ids.includes( this.lastClicked ) ) {
				const a = ids.indexOf( this.lastClicked );
				const b = ids.indexOf( id );
				targets = ids.slice( Math.min( a, b ), Math.max( a, b ) + 1 );
			}
			targets.forEach( ( t ) => ( checked ? this.selected.add( t ) : this.selected.delete( t ) ) );
			this.lastClicked = id;
			if ( ! checked ) {
				this.allMatching = false;
			}
			targets.forEach( ( t ) => {
				const tr = this.tbody.querySelector( `tr[data-id="${ t }"]` );
				if ( tr ) {
					tr.classList.toggle( 'is-selected', checked );
					tr.querySelector( '[data-select]' ).checked = checked;
				}
			} );
			this.updateSelectionUI();
		}

		updateSelectionUI() {
			const visible = [ ...this.tbody.querySelectorAll( 'tr[data-id]' ) ].map( ( tr ) => Number( tr.dataset.id ) );
			const onPage = visible.filter( ( id ) => this.selected.has( id ) ).length;
			const all = this.thead.querySelector( '[data-select-all]' );
			if ( all ) {
				all.checked = visible.length > 0 && onPage === visible.length;
				all.indeterminate = onPage > 0 && onPage < visible.length;
			}
			const count = this.allMatching ? this.state.total : this.selected.size;
			this.$( 'bulk' ).disabled = ! count;
			const bar = this.$( 'selection-bar' );
			bar.hidden = ! count;
			if ( ! count ) {
				return;
			}
			const allProductsOnPage = this.order.length && this.order.every( ( id ) => this.selected.has( id ) );
			let html = this.allMatching
				? esc( sprintf( __( 'All %s products matching the current filters are selected.', 'ajsb-woo-bulk-product-editor' ), B.formatNumber( this.state.total ) ) )
				: esc( sprintf( _n( '%s row selected.', '%s rows selected.', count, 'ajsb-woo-bulk-product-editor' ), B.formatNumber( count ) ) );
			if ( ! this.allMatching && allProductsOnPage && this.state.total > this.order.length ) {
				html += ` <button type="button" class="button-link" data-select-matching>${ esc( sprintf( __( 'Select all %s matching products', 'ajsb-woo-bulk-product-editor' ), B.formatNumber( this.state.total ) ) ) }</button>`;
			}
			html += ` <button type="button" class="button-link" data-clear-selection>${ esc( __( 'Clear selection', 'ajsb-woo-bulk-product-editor' ) ) }</button>`;
			bar.innerHTML = html;
		}

		/* ---------------- active cell & keyboard ---------------- */

		setActive( id, col, focus = true ) {
			this.tbody.querySelectorAll( 'td.is-active' ).forEach( ( td ) => td.classList.remove( 'is-active' ) );
			this.active = { id, col };
			const td = this.cellEl( id, col );
			if ( td ) {
				td.classList.add( 'is-active' );
				if ( focus ) {
					td.focus( { preventScroll: true } );
					td.scrollIntoView( { block: 'nearest', inline: 'nearest' } );
				}
			}
		}

		/** True when keyboard focus is inside node (or was just lost to <body>). */
		hasFocus( node ) {
			const a = document.activeElement;
			return !! a && ( node.contains( a ) || a === document.body );
		}

		/** Re-mark the active cell after a re-render; refocus it if it had focus. */
		restoreActive( refocus = false ) {
			if ( this.active ) {
				const td = this.cellEl( this.active.id, this.active.col );
				if ( td ) {
					td.classList.add( 'is-active' );
					if ( refocus && ! this.editing ) {
						td.focus( { preventScroll: true } );
					}
				}
			}
		}

		/** Move the active cell. dx/dy in cells; editableOnly skips read-only cells (Tab). */
		move( dx, dy, editableOnly = false ) {
			if ( ! this.active ) {
				return null;
			}
			const trs = [ ...this.tbody.querySelectorAll( 'tr[data-id]' ) ];
			const keys = this.visibleColumns().map( ( c ) => c.key );
			let r = trs.findIndex( ( tr ) => Number( tr.dataset.id ) === this.active.id );
			let c = keys.indexOf( this.active.col );
			if ( r < 0 || c < 0 ) {
				return null;
			}
			for ( let guard = 0; guard < trs.length * keys.length; guard++ ) {
				if ( dx ) {
					c += dx;
					if ( c >= keys.length ) {
						c = 0;
						r++;
					} else if ( c < 0 ) {
						c = keys.length - 1;
						r--;
					}
				} else {
					r += dy;
				}
				if ( r < 0 || r >= trs.length ) {
					return null;
				}
				const td = trs[ r ].querySelector( `td[data-col="${ keys[ c ] }"]` );
				if ( td && ( ! editableOnly || td.classList.contains( 'is-editable' ) ) ) {
					this.setActive( Number( trs[ r ].dataset.id ), keys[ c ] );
					return td;
				}
				if ( dy && ! editableOnly ) {
					return null;
				}
			}
			return null;
		}

		bindKeyboard() {
			document.addEventListener( 'keydown', ( e ) => {
				if ( document.body.classList.contains( 'ajsb-bpe-modal-open' ) ) {
					return;
				}
				const target = e.target;
				const inField = target.matches && target.matches( 'input, textarea, select, [contenteditable="true"]' );
				const mod = e.ctrlKey || e.metaKey;
				const key = e.key.toLowerCase();

				if ( mod && key === 's' ) {
					e.preventDefault();
					if ( this.editing ) {
						this.finishInline( true );
					}
					this.savePending();
					return;
				}
				if ( inField ) {
					return; // Inline editors handle their own keys.
				}
				if ( mod && key === 'z' && ! e.shiftKey ) {
					e.preventDefault();
					this.undo();
					return;
				}
				if ( mod && ( key === 'y' || ( key === 'z' && e.shiftKey ) ) ) {
					e.preventDefault();
					this.redo();
					return;
				}
				if ( mod || e.altKey ) {
					return;
				}
				if ( e.key === '/' ) {
					e.preventDefault();
					this.$( 'search' ).focus();
					return;
				}
				if ( e.key === '?' ) {
					e.preventDefault();
					this.showShortcuts();
					return;
				}
				if ( ! this.active || ! this.wrap.contains( target ) ) {
					return;
				}
				const td = this.cellEl( this.active.id, this.active.col );
				switch ( e.key ) {
					case 'ArrowUp':
						e.preventDefault();
						this.move( 0, -1 );
						return;
					case 'ArrowDown':
						e.preventDefault();
						this.move( 0, 1 );
						return;
					case 'ArrowLeft':
						e.preventDefault();
						this.move( -1, 0 );
						return;
					case 'ArrowRight':
						e.preventDefault();
						this.move( 1, 0 );
						return;
					case 'Tab':
						if ( this.move( e.shiftKey ? -1 : 1, 0 ) ) {
							e.preventDefault();
						}
						return;
					case 'Enter':
					case 'F2':
						e.preventDefault();
						if ( td && td.classList.contains( 'is-editable' ) ) {
							this.startEdit( td );
						}
						return;
					case ' ':
						e.preventDefault();
						if ( td && td.classList.contains( 'cell-checkbox' ) && td.classList.contains( 'is-editable' ) ) {
							this.startEdit( td );
						} else {
							this.toggleSelect( this.active.id, ! this.selected.has( this.active.id ), e.shiftKey );
						}
						return;
					case 'Escape':
						this.tbody.querySelectorAll( 'td.is-active' ).forEach( ( n ) => n.classList.remove( 'is-active' ) );
						this.active = null;
						return;
					case 'Delete':
					case 'Backspace':
						if ( td && td.classList.contains( 'is-editable' ) && [ 'text', 'price', 'decimal', 'int', 'date' ].includes( COLS.get( this.active.col ).type ) && this.active.col !== 'name' ) {
							e.preventDefault();
							this.commit( this.rows.get( this.active.id ), COLS.get( this.active.col ), '' );
						}
						return;
				}
				// Typing a character starts editing a text-like cell with that character.
				if ( e.key.length === 1 && td && td.classList.contains( 'is-editable' ) && [ 'text', 'price', 'decimal', 'int' ].includes( COLS.get( this.active.col ).type ) ) {
					e.preventDefault();
					this.startEdit( td, e.key );
				}
			} );
		}

		/* ---------------- editing ---------------- */

		startEdit( td, initial ) {
			const id = Number( td.closest( 'tr' ).dataset.id );
			const row = this.rows.get( id );
			const col = COLS.get( td.dataset.col );
			if ( ! row || ! col || ! this.isEditable( row, col ) ) {
				return;
			}
			if ( this.editing ) {
				this.finishInline( true, false );
			}
			this.setActive( id, col.key, false );
			const value = this.value( row, col.key );

			switch ( col.type ) {
				case 'checkbox':
					this.commit( row, col, ! value );
					return;
				case 'taxonomy':
					this.editTerms( row, col, value );
					return;
				case 'image':
					this.editImage( row, col, value );
					return;
				case 'richtext':
					this.editRichText( row, col, value );
					return;
				case 'attributes':
					this.editAttributes( row, col, value );
					return;
			}
			if ( ! INLINE.includes( col.type ) ) {
				return;
			}

			let input;
			if ( col.type === 'select' ) {
				input = el( '<select class="ajsb-bpe-input"></select>' );
				input.innerHTML = optionsFor( col, row ).map( ( o ) => `<option value="${ esc( o.value ) }">${ esc( o.label ) }</option>` ).join( '' );
				input.value = String( value ?? '' );
			} else {
				input = el( '<input class="ajsb-bpe-input" autocomplete="off">' );
				input.type = col.type === 'date' ? 'date' : 'text';
				if ( col.type === 'price' || col.type === 'decimal' ) {
					input.inputMode = 'decimal';
				} else if ( col.type === 'int' ) {
					input.inputMode = 'numeric';
				}
				input.value = initial !== undefined ? initial : String( value ?? '' );
			}
			input.setAttribute( 'aria-label', col.label );
			td.classList.add( 'is-editing' );
			td.innerHTML = '';
			td.appendChild( input );
			input.focus();
			if ( initial === undefined && input.select && input.type === 'text' ) {
				input.select();
			}
			this.editing = { td, row, col, input };

			input.addEventListener( 'keydown', ( e ) => {
				if ( e.key === 'Enter' ) {
					e.preventDefault();
					this.finishInline( true );
				} else if ( e.key === 'Escape' ) {
					e.preventDefault();
					e.stopPropagation();
					this.finishInline( false );
				} else if ( e.key === 'Tab' ) {
					e.preventDefault();
					if ( this.finishInline( true ) ) {
						const next = this.move( e.shiftKey ? -1 : 1, 0, true );
						if ( next && INLINE.includes( COLS.get( next.dataset.col ).type ) ) {
							this.startEdit( next );
						}
					}
				}
			} );
			input.addEventListener( 'blur', () => {
				if ( this.editing && this.editing.input === input ) {
					this.finishInline( true, false, true );
				}
			} );
			if ( col.type === 'select' ) {
				input.addEventListener( 'change', () => this.finishInline( true ) );
			}
		}

		/**
		 * Close the inline editor. Returns false when the value is invalid and the editor stays open.
		 *
		 * @param {boolean} save     Commit the value.
		 * @param {boolean} refocus  Focus the cell afterwards.
		 * @param {boolean} fromBlur Focus already left: cancel instead of staying open on error.
		 */
		finishInline( save, refocus = true, fromBlur = false ) {
			const ed = this.editing;
			if ( ! ed ) {
				return true;
			}
			let value = ed.input.value;
			if ( save ) {
				const error = validate( ed.col, value );
				if ( error ) {
					B.toast( error, 'error' );
					if ( ! fromBlur ) {
						ed.input.classList.add( 'has-error' );
						ed.input.setAttribute( 'aria-invalid', 'true' );
						ed.input.focus();
						return false;
					}
					save = false;
				}
			}
			this.editing = null;
			if ( ( ed.col.type === 'price' || ed.col.type === 'decimal' ) && save ) {
				value = value.trim().replace( ',', '.' );
			} else if ( save && ed.col.type !== 'select' ) {
				value = ed.col.type === 'text' ? value.trim() : value;
			}
			this.renderCell( ed.row.id, ed.col.key );
			if ( save ) {
				this.commit( this.rows.get( ed.row.id ) || ed.row, ed.col, value );
			}
			if ( refocus ) {
				this.setActive( ed.row.id, ed.col.key );
			}
			return true;
		}

		/** A new value for a cell: save now (auto-save) or queue it. */
		commit( row, col, value ) {
			if ( ! row ) {
				return;
			}
			if ( same( value, this.value( row, col.key ) ) ) {
				return;
			}
			if ( S.autosave ) {
				this.save( [ { id: row.id, field: col.key, value } ] );
				return;
			}
			const key = row.id + ':' + col.key;
			if ( same( value, row.values[ col.key ] ) ) {
				this.pending.delete( key );
			} else {
				this.pending.set( key, { id: row.id, field: col.key, value } );
			}
			this.renderCell( row.id, col.key );
			this.updatePendingUI();
		}

		updatePendingUI() {
			const n = this.pending.size;
			this.$( 'pending' ).hidden = ! n;
			this.$( 'save' ).textContent = sprintf( _n( 'Save %d change', 'Save %d changes', n, 'ajsb-woo-bulk-product-editor' ), n );
		}

		savePending() {
			if ( ! this.pending.size ) {
				return;
			}
			this.save( [ ...this.pending.values() ] );
		}

		discardPending() {
			const ids = [ ...this.pending.values() ];
			this.pending.clear();
			ids.forEach( ( p ) => this.renderCell( p.id, p.field ) );
			this.updatePendingUI();
		}

		/**
		 * Send changes to the server and apply the results.
		 *
		 * @param {Array}  changes [{id, field, value}]
		 * @param {Object} opts    undoable, verb (toast prefix)
		 * @return {Promise<boolean>} true when everything saved.
		 */
		async save( changes, opts = {} ) {
			const undoable = opts.undoable !== false;
			changes.forEach( ( c ) => {
				const td = this.cellEl( c.id, c.field );
				if ( td ) {
					td.classList.add( 'is-saving' );
					td.classList.remove( 'is-error' );
				}
			} );
			this.saving++;
			let data;
			try {
				data = await B.api( 'save_changes', {
					changes: changes.map( ( c ) => ( {
						id: c.id,
						field: c.field,
						value: wire( COLS.get( c.field ), c.value ),
						modified: opts.ignoreConflicts ? 0 : ( this.rows.get( c.id ) || {} ).modified || 0,
					} ) ),
				} );
			} catch ( e ) {
				this.saving--;
				changes.forEach( ( c ) => {
					const td = this.cellEl( c.id, c.field );
					if ( td ) {
						td.classList.remove( 'is-saving' );
					}
				} );
				B.toast( e.message, 'error' );
				return false;
			}
			this.saving--;

			const undoItems = [];
			const errors = [];
			data.products.forEach( ( p ) => {
				if ( p.row ) {
					this.updateRow( p.row );
				}
				if ( p.conflict || ( p.error && ! Object.keys( p.results || {} ).length ) ) {
					errors.push( p.error );
					changes.filter( ( c ) => c.id === p.id ).forEach( ( c ) => this.pending.delete( c.id + ':' + c.field ) );
					return;
				}
				Object.entries( p.results || {} ).forEach( ( [ field, r ] ) => {
					const key = p.id + ':' + field;
					if ( r.ok ) {
						this.pending.delete( key );
						if ( ! r.unchanged ) {
							undoItems.push( { id: p.id, field, old: r.old, new: r.new } );
						}
					} else {
						const name = ( this.rows.get( p.id ) || { values: {} } ).values.name || '#' + p.id;
						errors.push( `${ name } — ${ COLS.get( field ) ? COLS.get( field ).label : field }: ${ r.error }` );
						this.markError( p.id, field, r.error );
					}
				} );
			} );
			( data.parents || [] ).forEach( ( r ) => this.updateRow( r ) );
			changes.forEach( ( c ) => {
				const td = this.cellEl( c.id, c.field );
				if ( td ) {
					td.classList.remove( 'is-saving' );
				}
			} );

			if ( undoable && undoItems.length && S.undo ) {
				this.undoStack.push( undoItems );
				if ( this.undoStack.length > Number( S.undo_limit || 50 ) ) {
					this.undoStack.shift();
				}
				this.redoStack = [];
			}
			this.updateUndoUI();
			this.updatePendingUI();

			errors.forEach( ( msg ) => B.toast( msg, 'error' ) );
			if ( undoItems.length ) {
				const verb = opts.verb || __( 'Saved', 'ajsb-woo-bulk-product-editor' );
				let message;
				if ( undoItems.length === 1 ) {
					const u = undoItems[ 0 ];
					const col = COLS.get( u.field );
					message = `${ verb } · ${ col.label }: ${ rawText( col, u.old ) } → ${ rawText( col, u.new ) }`;
				} else {
					message = sprintf( _n( '%1$s %2$d change.', '%1$s %2$d changes.', undoItems.length, 'ajsb-woo-bulk-product-editor' ), verb, undoItems.length );
				}
				B.toast( message, 'success', 2500 );
				this.announce( message );
				this.reloadInsights();
			}
			return ! errors.length;
		}

		markError( id, field, message ) {
			const td = this.cellEl( id, field );
			if ( td ) {
				td.classList.add( 'is-error' );
				td.title = message;
			}
		}

		updateUndoUI() {
			this.$( 'undo' ).disabled = ! this.undoStack.length;
			this.$( 'redo' ).disabled = ! this.redoStack.length;
		}

		async undo() {
			if ( ! S.undo || ! this.undoStack.length || this.saving ) {
				return;
			}
			const group = this.undoStack.pop();
			this.updateUndoUI();
			const ok = await this.save( group.map( ( c ) => ( { id: c.id, field: c.field, value: c.old } ) ), { undoable: false, verb: __( 'Undone', 'ajsb-woo-bulk-product-editor' ), ignoreConflicts: true } );
			( ok ? this.redoStack : this.undoStack ).push( group );
			this.updateUndoUI();
		}

		async redo() {
			if ( ! S.undo || ! this.redoStack.length || this.saving ) {
				return;
			}
			const group = this.redoStack.pop();
			this.updateUndoUI();
			const ok = await this.save( group.map( ( c ) => ( { id: c.id, field: c.field, value: c.new } ) ), { undoable: false, verb: __( 'Redone', 'ajsb-woo-bulk-product-editor' ), ignoreConflicts: true } );
			( ok ? this.undoStack : this.redoStack ).push( group );
			this.updateUndoUI();
		}

		/* ---------------- dialog editors ---------------- */

		dialogTitle( row, col ) {
			return `${ col.label } — ${ row.values.name }`;
		}

		editTerms( row, col, value ) {
			const content = el( '<div class="ajsb-bpe-term-editor"></div>' );
			const picker = new B.TermSelect( content, { taxonomy: col.taxonomy, selected: value || [] } );
			const apply = () => this.commit( this.rows.get( row.id ), col, picker.value() );
			const dialog = B.modal( {
				title: this.dialogTitle( row, col ),
				content,
				size: 'medium',
				onClose: () => this.setActive( row.id, col.key ),
				buttons: [ { label: __( 'Cancel', 'ajsb-woo-bulk-product-editor' ) }, { label: __( 'Apply', 'ajsb-woo-bulk-product-editor' ), primary: true, action: apply } ],
			} );
			content.addEventListener( 'keydown', ( e ) => {
				if ( e.key === 'Enter' && ( e.ctrlKey || e.metaKey || e.target === picker.search ) ) {
					e.preventDefault();
					apply();
					dialog.close();
				}
			} );
			picker.focus();
		}

		editImage( row, col, value ) {
			const choose = () => B.pickImage( ( img ) => this.commit( this.rows.get( row.id ), col, img ) );
			if ( ! value || ! value.id ) {
				choose();
				return;
			}
			B.modal( {
				title: this.dialogTitle( row, col ),
				content: `<div class="ajsb-bpe-image-preview"><img src="${ esc( value.url ) }" alt=""></div>`,
				onClose: () => this.setActive( row.id, col.key ),
				buttons: [
					{ label: __( 'Cancel', 'ajsb-woo-bulk-product-editor' ) },
					{ label: __( 'Remove image', 'ajsb-woo-bulk-product-editor' ), danger: true, action: () => this.commit( this.rows.get( row.id ), col, { id: 0, url: '' } ) },
					{ label: __( 'Change image', 'ajsb-woo-bulk-product-editor' ), primary: true, action: choose },
				],
			} );
		}

		editRichText( row, col, value ) {
			const id = 'ajsb-bpe-rte-' + Date.now();
			const content = el( `<div class="ajsb-bpe-rte"><textarea id="${ id }" rows="16"></textarea></div>` );
			content.querySelector( 'textarea' ).value = value || '';
			const hasEditor = window.wp && window.wp.editor && window.wp.editor.initialize;
			let removed = false;
			const teardown = () => {
				if ( hasEditor && ! removed ) {
					removed = true;
					try {
						window.wp.editor.remove( id );
					} catch ( e ) {
						// Already gone.
					}
				}
			};
			const read = () => {
				if ( hasEditor && window.wp.editor.getContent ) {
					return window.wp.editor.getContent( id );
				}
				return content.querySelector( 'textarea' ).value;
			};
			B.modal( {
				title: this.dialogTitle( row, col ),
				content,
				size: 'large',
				onClose: () => {
					teardown();
					this.setActive( row.id, col.key );
				},
				buttons: [
					{ label: __( 'Cancel', 'ajsb-woo-bulk-product-editor' ) },
					{
						label: __( 'Save', 'ajsb-woo-bulk-product-editor' ),
						primary: true,
						action: () => {
							const html = read();
							teardown();
							this.commit( this.rows.get( row.id ), col, html );
						},
					},
				],
			} );
			if ( hasEditor ) {
				window.wp.editor.initialize( id, {
					tinymce: {
						wpautop: true,
						toolbar1: 'formatselect,bold,italic,bullist,numlist,blockquote,alignleft,aligncenter,alignright,link,unlink,undo,redo',
					},
					quicktags: true,
					mediaButtons: false,
				} );
			}
		}

		editAttributes( row, col, value ) {
			const defs = this.attrDefs.get( row.parent_id ) || [];
			if ( ! defs.length ) {
				B.toast( __( 'The parent product has no attributes used for variations.', 'ajsb-woo-bulk-product-editor' ), 'warning' );
				return;
			}
			const content = el( '<div class="ajsb-bpe-form"></div>' );
			content.innerHTML = defs
				.map(
					( d ) =>
						`<label>${ esc( d.label ) }<select name="${ esc( d.key ) }"><option value="">${ esc( sprintf( __( 'Any %s', 'ajsb-woo-bulk-product-editor' ), d.label ) ) }</option>` +
						d.options.map( ( o ) => `<option value="${ esc( o.value ) }" ${ ( value || {} )[ d.key ] === o.value ? 'selected' : '' }>${ esc( o.label ) }</option>` ).join( '' ) +
						'</select></label>'
				)
				.join( '' );
			B.modal( {
				title: this.dialogTitle( row, col ),
				content,
				onClose: () => this.setActive( row.id, col.key ),
				buttons: [
					{ label: __( 'Cancel', 'ajsb-woo-bulk-product-editor' ) },
					{
						label: __( 'Apply', 'ajsb-woo-bulk-product-editor' ),
						primary: true,
						action: () => {
							const out = {};
							content.querySelectorAll( 'select' ).forEach( ( s ) => ( out[ s.name ] = s.value ) );
							this.commit( this.rows.get( row.id ), col, out );
						},
					},
				],
			} );
		}

		/* ---------------- bulk, export, help ---------------- */

		selectionScopes() {
			if ( this.allMatching ) {
				const filters = { ...this.state.filters };
				return [ { label: sprintf( __( 'All %s products matching the current filters', 'ajsb-woo-bulk-product-editor' ), B.formatNumber( this.state.total ) ), scope: () => ( { type: 'filters', filters } ) } ];
			}
			const ids = [ ...this.selected ];
			return [ { label: sprintf( _n( '%s selected row', '%s selected rows', ids.length, 'ajsb-woo-bulk-product-editor' ), B.formatNumber( ids.length ) ), scope: () => ( { type: 'ids', ids } ) } ];
		}

		async openBulk() {
			if ( this.pending.size ) {
				B.toast( __( 'Save or discard your pending changes first.', 'ajsb-woo-bulk-product-editor' ), 'warning' );
				return;
			}
			B.openBulkModal( {
				scopes: this.selectionScopes(),
				onDone: () => {
					this.load();
					this.loadInsights( true );
				},
			} );
		}

		openExport() {
			const filters = { ...this.state.filters };
			const scopes = [];
			if ( this.selected.size && ! this.allMatching ) {
				const ids = [ ...this.selected ];
				scopes.push( { label: sprintf( _n( 'Selected (%s product)', 'Selected (%s products)', ids.length, 'ajsb-woo-bulk-product-editor' ), B.formatNumber( ids.length ) ), scope: () => ( { type: 'ids', ids } ) } );
			}
			scopes.push( { label: sprintf( __( 'Matching the current search and filters (%s)', 'ajsb-woo-bulk-product-editor' ), B.formatNumber( this.state.total ) ), scope: () => ( { type: 'filters', filters } ) } );
			scopes.push( { label: __( 'All products', 'ajsb-woo-bulk-product-editor' ), scope: () => ( { type: 'filters', filters: {} } ) } );
			const content = el( '<div></div>' );
			let dialog = null;
			const form = B.ExportForm( content, {
				scopes,
				inline: false,
				columns: this.visibleColumns().map( ( c ) => c.key ),
			} );
			dialog = B.modal( {
				title: __( 'Export products', 'ajsb-woo-bulk-product-editor' ),
				content,
				size: 'medium',
				buttons: [
					{ label: __( 'Cancel', 'ajsb-woo-bulk-product-editor' ) },
					{
						label: __( 'Export CSV', 'ajsb-woo-bulk-product-editor' ),
						primary: true,
						action: async () => {
							dialog.close();
							await form.run();
						},
					},
				],
			} );
		}

		showShortcuts() {
			const rows = [
				[ __( 'Click, Enter or F2', 'ajsb-woo-bulk-product-editor' ), __( 'Edit the cell', 'ajsb-woo-bulk-product-editor' ) ],
				[ __( 'Enter', 'ajsb-woo-bulk-product-editor' ), __( 'Save the cell', 'ajsb-woo-bulk-product-editor' ) ],
				[ __( 'Esc', 'ajsb-woo-bulk-product-editor' ), __( 'Cancel the edit', 'ajsb-woo-bulk-product-editor' ) ],
				[ __( 'Tab / Shift+Tab', 'ajsb-woo-bulk-product-editor' ), __( 'Save and edit the next / previous cell', 'ajsb-woo-bulk-product-editor' ) ],
				[ __( 'Arrow keys', 'ajsb-woo-bulk-product-editor' ), __( 'Move between cells', 'ajsb-woo-bulk-product-editor' ) ],
				[ __( 'Type a character', 'ajsb-woo-bulk-product-editor' ), __( 'Start editing with that character', 'ajsb-woo-bulk-product-editor' ) ],
				[ __( 'Delete', 'ajsb-woo-bulk-product-editor' ), __( 'Clear the cell', 'ajsb-woo-bulk-product-editor' ) ],
				[ __( 'Space', 'ajsb-woo-bulk-product-editor' ), __( 'Toggle a yes/no cell, or select the row', 'ajsb-woo-bulk-product-editor' ) ],
				[ __( 'Shift+click a checkbox', 'ajsb-woo-bulk-product-editor' ), __( 'Select a range of rows', 'ajsb-woo-bulk-product-editor' ) ],
				[ __( 'Ctrl+Z / Ctrl+Y', 'ajsb-woo-bulk-product-editor' ), __( 'Undo / redo', 'ajsb-woo-bulk-product-editor' ) ],
				[ __( 'Ctrl+S', 'ajsb-woo-bulk-product-editor' ), __( 'Save pending changes', 'ajsb-woo-bulk-product-editor' ) ],
				[ '/', __( 'Search', 'ajsb-woo-bulk-product-editor' ) ],
				[ '?', __( 'This help', 'ajsb-woo-bulk-product-editor' ) ],
			];
			B.modal( {
				title: __( 'Keyboard shortcuts', 'ajsb-woo-bulk-product-editor' ),
				content: '<table class="widefat striped ajsb-bpe-shortcut-table"><tbody>' + rows.map( ( [ k, v ] ) => `<tr><td><kbd>${ esc( k ) }</kbd></td><td>${ esc( v ) }</td></tr>` ).join( '' ) + '</tbody></table>',
				buttons: [ { label: __( 'Close', 'ajsb-woo-bulk-product-editor' ), primary: true } ],
			} );
		}
	}

	document.addEventListener( 'DOMContentLoaded', () => {
		const root = document.getElementById( 'ajsb-bpe-editor' );
		if ( root ) {
			window.AJSBBPE.grid = new Grid( root );
		}
	} );
}( window, document ) );
