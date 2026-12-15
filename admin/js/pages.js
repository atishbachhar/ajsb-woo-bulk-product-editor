/**
 * AJSB Woo Bulk Product Editor — Saved Filters and History tabs.
 */
( function ( window, document ) {
	'use strict';

	const B = window.AJSBBPE;
	const { cfg, __, _n, sprintf, esc } = B;

	/* ---------------- Saved filters ---------------- */

	/** One-line description of a filter set. */
	function summarize( f ) {
		const parts = [];
		const fo = cfg.filterOptions;
		const labels = ( list, values ) => ( values || [] ).map( ( v ) => ( list.find( ( o ) => o.value === v ) || { label: v } ).label ).join( ', ' );
		const range = ( label, min, max ) => {
			if ( min !== '' && max !== '' ) {
				parts.push( `${ label } ${ min }–${ max }` );
			} else if ( min !== '' ) {
				parts.push( `${ label } ≥ ${ min }` );
			} else if ( max !== '' ) {
				parts.push( `${ label } ≤ ${ max }` );
			}
		};
		if ( f.search ) {
			parts.push( sprintf( __( 'search "%s"', 'ajsb-woo-bulk-product-editor' ), f.search ) );
		}
		if ( f.name ) {
			parts.push( sprintf( __( 'name contains "%s"', 'ajsb-woo-bulk-product-editor' ), f.name ) );
		}
		if ( f.sku ) {
			parts.push( sprintf( __( 'SKU contains "%s"', 'ajsb-woo-bulk-product-editor' ), f.sku ) );
		}
		if ( f.ids && f.ids.length ) {
			parts.push( sprintf( __( 'IDs %s', 'ajsb-woo-bulk-product-editor' ), f.ids.join( ', ' ) ) );
		}
		if ( f.type && f.type.length ) {
			parts.push( labels( fo.types, f.type ) );
		}
		[ [ 'category', __( 'categories', 'ajsb-woo-bulk-product-editor' ) ], [ 'tag', __( 'tags', 'ajsb-woo-bulk-product-editor' ) ], [ 'brand', __( 'brands', 'ajsb-woo-bulk-product-editor' ) ] ].forEach( ( [ k, l ] ) => {
			if ( f[ k ] && f[ k ].length ) {
				parts.push( `${ f[ k ].length } ${ l }` );
			}
		} );
		range( __( 'regular price', 'ajsb-woo-bulk-product-editor' ), f.regular_min, f.regular_max );
		range( __( 'sale price', 'ajsb-woo-bulk-product-editor' ), f.sale_min, f.sale_max );
		range( __( 'stock', 'ajsb-woo-bulk-product-editor' ), f.stock_min, f.stock_max );
		if ( f.stock_status && f.stock_status.length ) {
			parts.push( labels( fo.stockStatuses, f.stock_status ) );
		}
		if ( f.status && f.status.length ) {
			parts.push( labels( fo.statuses, f.status ) );
		}
		if ( f.featured ) {
			parts.push( f.featured === 'yes' ? __( 'featured', 'ajsb-woo-bulk-product-editor' ) : __( 'not featured', 'ajsb-woo-bulk-product-editor' ) );
		}
		if ( f.sale ) {
			parts.push( f.sale === 'with' ? __( 'with sale price', 'ajsb-woo-bulk-product-editor' ) : __( 'without sale price', 'ajsb-woo-bulk-product-editor' ) );
		}
		if ( f.missing && f.missing.length ) {
			parts.push( sprintf( __( 'missing %s', 'ajsb-woo-bulk-product-editor' ), f.missing.join( ', ' ).replace( /_/g, ' ' ) ) );
		}
		if ( f.duplicates ) {
			parts.push( f.duplicates === 'sku' ? __( 'duplicate SKUs', 'ajsb-woo-bulk-product-editor' ) : __( 'duplicate names', 'ajsb-woo-bulk-product-editor' ) );
		}
		return parts.join( ' · ' ) || __( 'All products', 'ajsb-woo-bulk-product-editor' );
	}

	function renderPresets( box ) {
		const presets = cfg.presets || [];
		if ( ! presets.length ) {
			box.innerHTML = `<p class="ajsb-bpe-muted">${ esc( __( 'No saved filters yet.', 'ajsb-woo-bulk-product-editor' ) ) } <a href="${ esc( cfg.urls.editor ) }">${ esc( __( 'Open the Product Editor', 'ajsb-woo-bulk-product-editor' ) ) }</a></p>`;
			return;
		}
		box.innerHTML =
			'<table class="widefat striped ajsb-bpe-table"><thead><tr>' +
			[ __( 'Name', 'ajsb-woo-bulk-product-editor' ), __( 'Filters', 'ajsb-woo-bulk-product-editor' ), __( 'Visible to', 'ajsb-woo-bulk-product-editor' ), __( 'Saved', 'ajsb-woo-bulk-product-editor' ), '' ].map( ( h ) => `<th>${ esc( h ) }</th>` ).join( '' ) +
			'</tr></thead><tbody>' +
			presets
				.map(
					( p ) =>
						`<tr><td><strong>${ esc( p.name ) }</strong></td><td>${ esc( summarize( p.filters ) ) }</td>` +
						`<td>${ p.shared ? `<span class="ajsb-bpe-pill is-shared">${ esc( __( 'Everyone', 'ajsb-woo-bulk-product-editor' ) ) }</span> ${ esc( sprintf( __( 'by %s', 'ajsb-woo-bulk-product-editor' ), p.owner ) ) }` : esc( __( 'Only you', 'ajsb-woo-bulk-product-editor' ) ) }</td>` +
						`<td>${ esc( p.updated ) }</td><td class="ajsb-bpe-actions">` +
						`<a class="button button-small" href="${ esc( cfg.urls.editor + '&preset=' + encodeURIComponent( p.id ) ) }">${ esc( __( 'Open in editor', 'ajsb-woo-bulk-product-editor' ) ) }</a>` +
						( p.can_delete ? ` <button type="button" class="button button-small ajsb-bpe-danger" data-delete="${ esc( p.id ) }">${ esc( __( 'Delete', 'ajsb-woo-bulk-product-editor' ) ) }</button>` : '' ) +
						'</td></tr>'
				)
				.join( '' ) +
			'</tbody></table>';
	}

	function initPresets( box ) {
		renderPresets( box );
		box.addEventListener( 'click', async ( e ) => {
			const btn = e.target.closest( '[data-delete]' );
			if ( ! btn ) {
				return;
			}
			const preset = cfg.presets.find( ( p ) => p.id === btn.dataset.delete );
			const ok = await B.confirm( sprintf( __( 'Delete the saved filter "%s"?', 'ajsb-woo-bulk-product-editor' ), preset ? preset.name : '' ), {
				title: __( 'Delete filter', 'ajsb-woo-bulk-product-editor' ),
				confirmLabel: __( 'Delete', 'ajsb-woo-bulk-product-editor' ),
				danger: true,
			} );
			if ( ! ok ) {
				return;
			}
			try {
				cfg.presets = await B.api( 'filters_delete', { id: btn.dataset.delete } );
				renderPresets( box );
				B.toast( __( 'Filter deleted.', 'ajsb-woo-bulk-product-editor' ) );
			} catch ( err ) {
				B.toast( err.message, 'error' );
			}
		} );
	}

	/* ---------------- History ---------------- */

	const CONTEXTS = {
		inline: __( 'Inline edit', 'ajsb-woo-bulk-product-editor' ),
		bulk: __( 'Bulk edit', 'ajsb-woo-bulk-product-editor' ),
		import: __( 'Import', 'ajsb-woo-bulk-product-editor' ),
		revert: __( 'Revert', 'ajsb-woo-bulk-product-editor' ),
	};

	class HistoryView {
		constructor( box ) {
			this.box = box;
			const initial = cfg.initial || {};
			this.q = { product_id: initial.product || '', batch_id: initial.batch || '', context: '', mine: ! cfg.canManage, page: 1 };
			this.box.addEventListener( 'click', ( e ) => this.onClick( e ) );
			this.render();
			this.load();
		}

		render() {
			const q = this.q;
			this.box.innerHTML =
				'<form class="ajsb-bpe-history-filters">' +
				`<label>${ esc( __( 'Product ID', 'ajsb-woo-bulk-product-editor' ) ) } <input type="number" min="1" name="product_id" value="${ esc( q.product_id ) }" class="small-text"></label>` +
				`<label>${ esc( __( 'Source', 'ajsb-woo-bulk-product-editor' ) ) } <select name="context"><option value="">${ esc( __( 'All', 'ajsb-woo-bulk-product-editor' ) ) }</option>` +
				Object.entries( CONTEXTS ).map( ( [ k, l ] ) => `<option value="${ k }" ${ q.context === k ? 'selected' : '' }>${ esc( l ) }</option>` ).join( '' ) +
				'</select></label>' +
				( cfg.canManage ? `<label class="ajsb-bpe-toggle"><input type="checkbox" name="mine" ${ q.mine ? 'checked' : '' }><span>${ esc( __( 'Only my changes', 'ajsb-woo-bulk-product-editor' ) ) }</span></label>` : '' ) +
				( q.batch_id
					? `<span class="ajsb-bpe-chip">${ esc( __( 'One operation', 'ajsb-woo-bulk-product-editor' ) ) }<button type="button" data-clear-batch aria-label="${ esc( __( 'Show all operations', 'ajsb-woo-bulk-product-editor' ) ) }">&times;</button></span>` +
					  ( cfg.settings.history_log ? ` <button type="button" class="button" data-revert-batch>${ esc( __( 'Revert this whole operation', 'ajsb-woo-bulk-product-editor' ) ) }</button>` : '' )
					: '' ) +
				`<button type="submit" class="button">${ esc( __( 'Filter', 'ajsb-woo-bulk-product-editor' ) ) }</button></form>` +
				'<div class="ajsb-bpe-history-table"></div>';

			const form = this.box.querySelector( 'form' );
			form.addEventListener( 'submit', ( e ) => {
				e.preventDefault();
				this.q.product_id = form.product_id.value;
				this.q.context = form.context.value;
				this.q.mine = form.mine ? form.mine.checked : true;
				this.q.page = 1;
				this.load();
			} );
			form.addEventListener( 'change', ( e ) => {
				if ( e.target.name === 'context' || e.target.name === 'mine' ) {
					form.requestSubmit();
				}
			} );
			form.addEventListener( 'click', ( e ) => {
				if ( e.target.closest( '[data-clear-batch]' ) ) {
					this.q.batch_id = '';
					this.q.page = 1;
					this.render();
					this.load();
				}
				if ( e.target.closest( '[data-revert-batch]' ) && B.revertBatch ) {
					B.revertBatch( this.q.batch_id, () => this.load() );
				}
			} );
		}

		async load() {
			const table = this.box.querySelector( '.ajsb-bpe-history-table' );
			table.innerHTML = `<p class="ajsb-bpe-muted">${ esc( __( 'Loading…', 'ajsb-woo-bulk-product-editor' ) ) }</p>`;
			let data;
			try {
				data = await B.api( 'history', this.q );
			} catch ( e ) {
				table.innerHTML = `<p class="ajsb-bpe-error">${ esc( e.message ) }</p>`;
				return;
			}
			if ( ! data.entries.length ) {
				table.innerHTML = `<p class="ajsb-bpe-muted">${ esc( __( 'No changes recorded.', 'ajsb-woo-bulk-product-editor' ) ) }</p>`;
				return;
			}
			const pages = Math.max( 1, Math.ceil( data.total / data.per_page ) );
			const value = ( text ) => ( text === '' || text === null ? '<span class="ajsb-bpe-muted">—</span>' : esc( text ) );
			table.innerHTML =
				'<div class="ajsb-bpe-table-scroll"><table class="widefat striped ajsb-bpe-table"><thead><tr>' +
				[ __( 'When', 'ajsb-woo-bulk-product-editor' ), __( 'User', 'ajsb-woo-bulk-product-editor' ), __( 'Product', 'ajsb-woo-bulk-product-editor' ), __( 'Field', 'ajsb-woo-bulk-product-editor' ), __( 'Previous value', 'ajsb-woo-bulk-product-editor' ), __( 'New value', 'ajsb-woo-bulk-product-editor' ), __( 'Source', 'ajsb-woo-bulk-product-editor' ), '' ]
					.map( ( h ) => `<th>${ esc( h ) }</th>` )
					.join( '' ) +
				'</tr></thead><tbody>' +
				data.entries
					.map(
						( e ) =>
							`<tr class="${ e.reverted ? 'is-reverted' : '' }"><td>${ esc( e.created_at ) }</td><td>${ esc( e.user ) }</td>` +
							`<td><a href="${ esc( cfg.urls.editor + '&product=' + ( e.parent_id || e.product_id ) ) }">#${ e.product_id }</a> ${ esc( e.product ) }</td>` +
							`<td>${ esc( e.field_label ) }</td><td class="ajsb-bpe-old">${ value( e.old_display ) }</td><td class="ajsb-bpe-new">${ value( e.new_display ) }</td>` +
							`<td><button type="button" class="button-link" data-batch="${ esc( e.batch_id ) }" title="${ esc( __( 'Show this whole operation', 'ajsb-woo-bulk-product-editor' ) ) }">${ esc( CONTEXTS[ e.context ] || e.context ) }</button></td>` +
							'<td class="ajsb-bpe-actions">' +
							( e.reverted
								? `<span class="ajsb-bpe-pill is-muted">${ esc( __( 'Reverted', 'ajsb-woo-bulk-product-editor' ) ) }</span>`
								: e.field !== '_created'
									? `<button type="button" class="button button-small" data-revert="${ e.id }">${ esc( __( 'Revert', 'ajsb-woo-bulk-product-editor' ) ) }</button>`
									: '' ) +
							'</td></tr>'
					)
					.join( '' ) +
				'</tbody></table></div>' +
				'<div class="ajsb-bpe-pager">' +
				`<span>${ esc( sprintf( _n( '%s change', '%s changes', data.total, 'ajsb-woo-bulk-product-editor' ), B.formatNumber( data.total ) ) ) }</span>` +
				`<button type="button" class="button" data-hpage="${ this.q.page - 1 }" ${ this.q.page <= 1 ? 'disabled' : '' }>‹ ${ esc( __( 'Newer', 'ajsb-woo-bulk-product-editor' ) ) }</button>` +
				`<span>${ esc( sprintf( __( 'Page %1$d of %2$d', 'ajsb-woo-bulk-product-editor' ), this.q.page, pages ) ) }</span>` +
				`<button type="button" class="button" data-hpage="${ this.q.page + 1 }" ${ this.q.page >= pages ? 'disabled' : '' }>${ esc( __( 'Older', 'ajsb-woo-bulk-product-editor' ) ) } ›</button></div>`;
		}

		async onClick( e ) {
			const page = e.target.closest( '[data-hpage]' );
			if ( page && ! page.disabled ) {
				this.q.page = Number( page.dataset.hpage );
				this.load();
				return;
			}
			const batch = e.target.closest( '[data-batch]' );
			if ( batch && batch.dataset.batch ) {
				this.q.batch_id = batch.dataset.batch;
				this.q.page = 1;
				this.render();
				this.load();
				return;
			}
			const revert = e.target.closest( '[data-revert]' );
			if ( revert ) {
				const ok = await B.confirm( __( 'Put back the previous value of this field?', 'ajsb-woo-bulk-product-editor' ), {
					title: __( 'Revert change', 'ajsb-woo-bulk-product-editor' ),
					confirmLabel: __( 'Revert', 'ajsb-woo-bulk-product-editor' ),
				} );
				if ( ! ok ) {
					return;
				}
				try {
					await B.api( 'revert_entry', { id: Number( revert.dataset.revert ) } );
					B.toast( __( 'Change reverted.', 'ajsb-woo-bulk-product-editor' ) );
					this.load();
				} catch ( err ) {
					B.toast( err.message, 'error' );
				}
			}
		}
	}

	document.addEventListener( 'DOMContentLoaded', () => {
		const presets = document.getElementById( 'ajsb-bpe-presets-page' );
		if ( presets ) {
			initPresets( presets );
		}
		const history = document.getElementById( 'ajsb-bpe-history-page' );
		if ( history ) {
			new HistoryView( history ); // eslint-disable-line no-new
		}
	} );
}( window, document ) );
