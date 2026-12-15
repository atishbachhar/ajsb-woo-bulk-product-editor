/**
 * AJSB Woo Bulk Product Editor — bulk edit form, revert and recent operations.
 */
( function ( window, document ) {
	'use strict';

	const B = window.AJSBBPE;
	const { cfg, __, _n, sprintf, esc, el } = B;

	const GROUPS = {
		pricing: __( 'Pricing', 'ajsb-woo-bulk-product-editor' ),
		inventory: __( 'Inventory', 'ajsb-woo-bulk-product-editor' ),
		organization: __( 'Organization', 'ajsb-woo-bulk-product-editor' ),
		visibility: __( 'Status and visibility', 'ajsb-woo-bulk-product-editor' ),
		shipping: __( 'Shipping and tax', 'ajsb-woo-bulk-product-editor' ),
		content: __( 'Content', 'ajsb-woo-bulk-product-editor' ),
	};
	const RELATIVE = [ 'increase_pct', 'decrease_pct', 'increase_fixed', 'decrease_fixed', 'regular_minus_pct' ];

	const column = ( key ) => cfg.columns.find( ( c ) => c.key === key ) || {};

	/** Pick one image from the media library. */
	function pickImage( onSelect ) {
		if ( ! window.wp || ! window.wp.media ) {
			B.toast( __( 'The media library is not available on this page.', 'ajsb-woo-bulk-product-editor' ), 'error' );
			return;
		}
		const frame = window.wp.media( {
			title: __( 'Choose product image', 'ajsb-woo-bulk-product-editor' ),
			library: { type: 'image' },
			multiple: false,
			button: { text: __( 'Use this image', 'ajsb-woo-bulk-product-editor' ) },
		} );
		frame.on( 'select', () => {
			const a = frame.state().get( 'selection' ).first().toJSON();
			const url = ( a.sizes && a.sizes.thumbnail && a.sizes.thumbnail.url ) || a.url;
			onSelect( { id: a.id, url } );
		} );
		frame.open();
	}

	/**
	 * The bulk edit form.
	 *
	 * @param {HTMLElement} container
	 * @param {Object}      opts scopes [{label, scope(), count}], inline (render own submit button), onDone
	 */
	class BulkForm {
		constructor( container, opts ) {
			this.opts = opts;
			this.terms = null;
			this.image = null;
			this.form = el( '<form class="ajsb-bpe-form ajsb-bpe-bulk-form" novalidate></form>' );
			const groups = {};
			cfg.operations.forEach( ( op ) => {
				( groups[ op.group ] = groups[ op.group ] || [] ).push( op );
			} );
			const scopes = opts.scopes || [];
			this.form.innerHTML =
				( scopes.length > 1
					? `<fieldset><legend>${ esc( __( 'Products', 'ajsb-woo-bulk-product-editor' ) ) }</legend>` +
					  scopes.map( ( s, i ) => `<label class="ajsb-bpe-radio"><input type="radio" name="scope" value="${ i }" ${ i === 0 ? 'checked' : '' }> ${ esc( s.label ) }</label>` ).join( '' ) +
					  '</fieldset>'
					: '' ) +
				'<div class="ajsb-bpe-form__row">' +
				`<label>${ esc( __( 'Field', 'ajsb-woo-bulk-product-editor' ) ) }<select name="field" required>` +
				`<option value="">${ esc( __( '— Choose a field —', 'ajsb-woo-bulk-product-editor' ) ) }</option>` +
				Object.keys( GROUPS )
					.filter( ( g ) => groups[ g ] )
					.map( ( g ) => `<optgroup label="${ esc( GROUPS[ g ] ) }">` + groups[ g ].map( ( op ) => `<option value="${ esc( op.field ) }">${ esc( op.label ) }</option>` ).join( '' ) + '</optgroup>' )
					.join( '' ) +
				'</select></label>' +
				`<label>${ esc( __( 'Operation', 'ajsb-woo-bulk-product-editor' ) ) }<select name="mode" disabled></select></label>` +
				'</div>' +
				'<div class="ajsb-bpe-bulk-value"></div>' +
				`<label class="ajsb-bpe-toggle" data-variations hidden><input type="checkbox" name="include_variations" checked><span>${ esc( __( 'Also apply to the variations of variable products', 'ajsb-woo-bulk-product-editor' ) ) }</span></label>` +
				'<p class="description" data-hint></p>' +
				( opts.inline ? `<p><button type="submit" class="button button-primary">${ esc( __( 'Review and apply', 'ajsb-woo-bulk-product-editor' ) ) }</button></p>` : '' );

			this.field = this.form.querySelector( '[name=field]' );
			this.mode = this.form.querySelector( '[name=mode]' );
			this.valueBox = this.form.querySelector( '.ajsb-bpe-bulk-value' );
			this.field.addEventListener( 'change', () => this.onField() );
			this.mode.addEventListener( 'change', () => this.renderValue() );
			this.form.addEventListener( 'submit', ( e ) => {
				e.preventDefault();
				this.submit();
			} );
			container.appendChild( this.form );
		}

		op() {
			return cfg.operations.find( ( o ) => o.field === this.field.value );
		}

		onField() {
			const op = this.op();
			this.mode.innerHTML = op ? op.modes.map( ( m ) => `<option value="${ esc( m.value ) }">${ esc( m.label ) }</option>` ).join( '' ) : '';
			this.mode.disabled = ! op;
			this.form.querySelector( '[data-variations]' ).hidden = ! ( op && op.variation && cfg.settings.variation_editing );
			this.renderValue();
		}

		renderValue() {
			const op = this.op();
			const mode = this.mode.value;
			const box = this.valueBox;
			const hint = this.form.querySelector( '[data-hint]' );
			box.innerHTML = '';
			hint.textContent = '';
			this.terms = null;
			this.image = null;
			if ( ! op || mode === 'clear' ) {
				return;
			}
			const col = column( op.field );
			const label = ( text, input ) => {
				const wrap = el( `<label>${ esc( text ) }</label>` );
				wrap.appendChild( input );
				box.appendChild( wrap );
				return input;
			};

			if ( RELATIVE.includes( mode ) ) {
				const pct = mode.endsWith( '_pct' );
				const input = label( pct ? __( 'Percentage', 'ajsb-woo-bulk-product-editor' ) : __( 'Amount', 'ajsb-woo-bulk-product-editor' ), el( '<input type="number" name="value" min="0" step="any" required>' ) );
				if ( pct && mode !== 'increase_pct' ) {
					input.max = '100';
				}
				if ( op.field === 'stock_quantity' ) {
					input.step = '1';
				}
				hint.textContent = op.field === 'stock_quantity' ? '' : __( 'Products with an empty value are skipped. Results are rounded to the store\'s decimals.', 'ajsb-woo-bulk-product-editor' );
				return;
			}
			if ( mode === 'replace' ) {
				label( __( 'Find', 'ajsb-woo-bulk-product-editor' ), el( '<input type="text" name="find" required>' ) );
				label( __( 'Replace with', 'ajsb-woo-bulk-product-editor' ), el( '<input type="text" name="replace">' ) );
				hint.textContent = __( 'Matching is case-sensitive. Leave "Replace with" empty to remove the text.', 'ajsb-woo-bulk-product-editor' );
				return;
			}
			if ( op.type === 'taxonomy' ) {
				const wrap = el( `<div class="ajsb-bpe-field"><span class="ajsb-bpe-field__label">${ esc( mode === 'remove' ? __( 'Terms to remove', 'ajsb-woo-bulk-product-editor' ) : __( 'Terms', 'ajsb-woo-bulk-product-editor' ) ) }</span></div>` );
				box.appendChild( wrap );
				this.terms = new B.TermSelect( wrap, { taxonomy: col.taxonomy } );
				if ( mode === 'set' ) {
					hint.textContent = __( 'Replaces all existing terms. Leave empty to remove every term.', 'ajsb-woo-bulk-product-editor' );
				}
				return;
			}
			if ( mode === 'append' || mode === 'prepend' ) {
				label( __( 'Text', 'ajsb-woo-bulk-product-editor' ), op.type === 'richtext' ? el( '<textarea name="value" rows="4" required></textarea>' ) : el( '<input type="text" name="value" required>' ) );
				return;
			}
			// mode === 'set'
			switch ( op.type ) {
				case 'price':
				case 'decimal':
					label( __( 'New value', 'ajsb-woo-bulk-product-editor' ), el( '<input type="number" name="value" min="0" step="any">' ) );
					hint.textContent = __( 'Leave empty to clear the value.', 'ajsb-woo-bulk-product-editor' );
					break;
				case 'int':
					label( __( 'New value', 'ajsb-woo-bulk-product-editor' ), el( '<input type="number" name="value" step="1" required>' ) );
					hint.textContent = op.field === 'stock_quantity' ? __( 'Stock management is switched on where needed.', 'ajsb-woo-bulk-product-editor' ) : '';
					break;
				case 'date':
					label( __( 'Date', 'ajsb-woo-bulk-product-editor' ), el( '<input type="date" name="value" required>' ) );
					break;
				case 'select': {
					const select = el( '<select name="value"></select>' );
					select.innerHTML = ( col.options || [] ).map( ( o ) => `<option value="${ esc( o.value ) }">${ esc( o.label ) }</option>` ).join( '' );
					label( __( 'New value', 'ajsb-woo-bulk-product-editor' ), select );
					if ( op.field === 'stock_status' ) {
						hint.textContent = __( 'Products that manage stock are skipped: their status follows the quantity.', 'ajsb-woo-bulk-product-editor' );
					}
					if ( op.field === 'status' ) {
						hint.textContent = __( 'Variations accept only Published (enabled) or Private (disabled).', 'ajsb-woo-bulk-product-editor' );
					}
					break;
				}
				case 'checkbox': {
					const select = el( `<select name="value"><option value="1">${ esc( __( 'Yes', 'ajsb-woo-bulk-product-editor' ) ) }</option><option value="0">${ esc( __( 'No', 'ajsb-woo-bulk-product-editor' ) ) }</option></select>` );
					label( __( 'New value', 'ajsb-woo-bulk-product-editor' ), select );
					break;
				}
				case 'richtext':
					label( __( 'New content (HTML allowed)', 'ajsb-woo-bulk-product-editor' ), el( '<textarea name="value" rows="6"></textarea>' ) );
					break;
				case 'image': {
					const wrap = el( `<div class="ajsb-bpe-field ajsb-bpe-image-pick"><span class="ajsb-bpe-thumb is-empty"></span><button type="button" class="button">${ esc( __( 'Choose image', 'ajsb-woo-bulk-product-editor' ) ) }</button></div>` );
					wrap.querySelector( 'button' ).addEventListener( 'click', () =>
						pickImage( ( img ) => {
							this.image = img;
							const thumb = wrap.querySelector( '.ajsb-bpe-thumb' );
							thumb.classList.remove( 'is-empty' );
							thumb.innerHTML = `<img src="${ esc( img.url ) }" alt="">`;
						} )
					);
					box.appendChild( wrap );
					break;
				}
				default:
					label( __( 'New value', 'ajsb-woo-bulk-product-editor' ), el( '<input type="text" name="value">' ) );
			}
		}

		/** The spec, or null after telling the user what is missing. */
		collect() {
			const op = this.op();
			if ( ! op ) {
				B.toast( __( 'Choose a field to change.', 'ajsb-woo-bulk-product-editor' ), 'error' );
				this.field.focus();
				return null;
			}
			const get = ( name ) => {
				const input = this.form.querySelector( `[name=${ name }]` );
				return input ? input.value : '';
			};
			const spec = {
				field: op.field,
				mode: this.mode.value,
				value: get( 'value' ),
				find: get( 'find' ),
				replace: get( 'replace' ),
				include_variations: !! this.form.querySelector( '[name=include_variations]:checked' ),
			};
			if ( this.terms ) {
				spec.value = this.terms.ids();
				spec.valueLabel = this.terms.value().map( ( t ) => t.name ).join( ', ' );
			}
			if ( op.type === 'image' && spec.mode === 'set' ) {
				if ( ! this.image ) {
					B.toast( __( 'Choose an image.', 'ajsb-woo-bulk-product-editor' ), 'error' );
					return null;
				}
				spec.value = this.image.id;
			}
			const invalid = [ ...this.form.querySelectorAll( 'input[required], textarea[required]' ) ].find( ( i ) => ! i.value.trim() || ! i.checkValidity() );
			if ( invalid ) {
				B.toast( __( 'Fill in the value for this operation.', 'ajsb-woo-bulk-product-editor' ), 'error' );
				invalid.focus();
				return null;
			}
			return spec;
		}

		describe( spec ) {
			const op = this.op();
			const mode = op.modes.find( ( m ) => m.value === spec.mode );
			const col = column( spec.field );
			let value = '';
			if ( spec.mode === 'replace' ) {
				value = sprintf( __( '"%1$s" → "%2$s"', 'ajsb-woo-bulk-product-editor' ), spec.find, spec.replace );
			} else if ( RELATIVE.includes( spec.mode ) ) {
				value = spec.mode.endsWith( '_pct' ) ? spec.value + '%' : spec.field === 'stock_quantity' ? spec.value : B.formatPrice( spec.value );
			} else if ( spec.valueLabel !== undefined ) {
				value = spec.valueLabel || __( '(none)', 'ajsb-woo-bulk-product-editor' );
			} else if ( op.type === 'select' ) {
				value = ( ( col.options || [] ).find( ( o ) => o.value === spec.value ) || {} ).label || spec.value;
			} else if ( op.type === 'checkbox' ) {
				value = spec.value === '1' ? __( 'Yes', 'ajsb-woo-bulk-product-editor' ) : __( 'No', 'ajsb-woo-bulk-product-editor' );
			} else if ( op.type === 'image' ) {
				value = spec.mode === 'set' ? '#' + spec.value : '';
			} else if ( spec.mode !== 'clear' ) {
				value = B.stripTags( spec.value ).slice( 0, 80 ) || __( '(empty)', 'ajsb-woo-bulk-product-editor' );
			}
			return `${ op.label }: ${ mode ? mode.label.toLowerCase() : spec.mode } ${ value }`.trim();
		}

		scope() {
			const scopes = this.opts.scopes || [];
			const radio = this.form.querySelector( '[name=scope]:checked' );
			return scopes[ radio ? Number( radio.value ) : 0 ];
		}

		/** Validate, confirm with the real count, run in batches, report. Returns true when it ran. */
		async submit() {
			const spec = this.collect();
			if ( ! spec ) {
				return false;
			}
			const scope = this.scope();
			const payloadSpec = { ...spec };
			delete payloadSpec.valueLabel;

			let status;
			try {
				status = await B.api( 'bulk_prepare', { spec: payloadSpec, scope: scope.scope() } );
			} catch ( e ) {
				B.toast( e.message, 'error' );
				return false;
			}

			const message = el( '<div class="ajsb-bpe-confirm"></div>' );
			message.innerHTML =
				`<p>${ esc( __( 'You are about to apply:', 'ajsb-woo-bulk-product-editor' ) ) }</p>` +
				`<p class="ajsb-bpe-confirm__op">${ esc( this.describe( spec ) ) }</p>` +
				`<p>${ sprintf( esc( _n( 'to %s product.', 'to %s products.', status.total, 'ajsb-woo-bulk-product-editor' ) ), `<strong>${ B.formatNumber( status.total ) }</strong>` ) }` +
				( spec.include_variations && this.op().variation ? ' ' + esc( __( 'Variations of variable products are included.', 'ajsb-woo-bulk-product-editor' ) ) : '' ) +
				'</p>' +
				( cfg.settings.history_log
					? `<p class="description">${ esc( __( 'You can revert this operation afterwards from Bulk Actions → Recent operations.', 'ajsb-woo-bulk-product-editor' ) ) }</p>`
					: `<p class="description is-warning">${ esc( __( 'Change history is off, so this operation cannot be reverted.', 'ajsb-woo-bulk-product-editor' ) ) }</p>` );

			const ok = await B.confirm( message, {
				title: __( 'Confirm bulk edit', 'ajsb-woo-bulk-product-editor' ),
				confirmLabel: sprintf( _n( 'Apply to %s product', 'Apply to %s products', status.total, 'ajsb-woo-bulk-product-editor' ), B.formatNumber( status.total ) ),
			} );
			if ( ! ok ) {
				B.api( 'job_cancel', { type: 'bulk', job_id: status.job_id } ).catch( () => {} );
				return false;
			}
			if ( this.opts.onConfirmed ) {
				this.opts.onConfirmed();
			}

			const result = await B.runJob( {
				type: 'bulk',
				status,
				title: __( 'Applying bulk edit', 'ajsb-woo-bulk-product-editor' ),
				render: ( st ) =>
					sprintf(
						__( '%1$s of %2$s products · %3$s updated · %4$s failed', 'ajsb-woo-bulk-product-editor' ),
						B.formatNumber( st.offset ),
						B.formatNumber( st.total ),
						B.formatNumber( st.updated ),
						B.formatNumber( st.failed )
					),
			} );
			reportJob( result, {
				done: __( 'Bulk edit finished', 'ajsb-woo-bulk-product-editor' ),
				stopped: __( 'Bulk edit stopped', 'ajsb-woo-bulk-product-editor' ),
				onRevert: this.opts.onDone,
			} );
			if ( this.opts.onDone ) {
				this.opts.onDone();
			}
			return true;
		}
	}

	/** Summarise a finished bulk or revert job. */
	function reportJob( result, labels ) {
		const st = result.status;
		if ( result.error ) {
			B.toast( result.error.message, 'error' );
		}
		const actions = [];
		if ( labels.onRevert !== false && st.updated > 0 && st.batch_id && cfg.settings.history_log ) {
			actions.push( {
				label: __( 'Revert this operation', 'ajsb-woo-bulk-product-editor' ),
				action: () => {
					revertBatch( st.batch_id, labels.onRevert );
				},
			} );
		}
		B.resultDialog( {
			title: result.cancelled || result.error ? labels.stopped : labels.done,
			stats: [
				[ __( 'Updated', 'ajsb-woo-bulk-product-editor' ), st.updated, 'good' ],
				[ __( 'Unchanged or not applicable', 'ajsb-woo-bulk-product-editor' ), st.skipped ],
				[ __( 'Failed', 'ajsb-woo-bulk-product-editor' ), st.failed, st.failed ? 'bad' : '' ],
			],
			errors: st.errors,
			actions,
		} );
	}

	/** Revert a whole batch (bulk operation or import). */
	async function revertBatch( batchId, onDone ) {
		const ok = await B.confirm( __( 'Put back the previous values for every product this operation changed? Products changed again since are left as they are.', 'ajsb-woo-bulk-product-editor' ), {
			title: __( 'Revert operation', 'ajsb-woo-bulk-product-editor' ),
			confirmLabel: __( 'Revert', 'ajsb-woo-bulk-product-editor' ),
			danger: true,
		} );
		if ( ! ok ) {
			return;
		}
		let status;
		try {
			status = await B.api( 'revert_batch', { batch_id: batchId } );
		} catch ( e ) {
			B.toast( e.message, 'error' );
			return;
		}
		const result = await B.runJob( { type: 'revert', status, title: __( 'Reverting', 'ajsb-woo-bulk-product-editor' ) } );
		reportJob( result, { done: __( 'Revert finished', 'ajsb-woo-bulk-product-editor' ), stopped: __( 'Revert stopped', 'ajsb-woo-bulk-product-editor' ), onRevert: false } );
		if ( onDone ) {
			onDone();
		}
	}

	/** Open the bulk form in a dialog (from the grid). */
	function openBulkModal( { scopes, onDone } ) {
		const content = el( '<div></div>' );
		let dialog = null;
		const form = new BulkForm( content, {
			scopes,
			onDone,
			onConfirmed: () => dialog && dialog.close(), // Close the form before the progress dialog opens.
		} );
		dialog = B.modal( {
			title: __( 'Bulk edit', 'ajsb-woo-bulk-product-editor' ),
			content,
			size: 'medium',
			buttons: [
				{ label: __( 'Cancel', 'ajsb-woo-bulk-product-editor' ) },
				{
					label: __( 'Review and apply', 'ajsb-woo-bulk-product-editor' ),
					primary: true,
					action: async () => {
						await form.submit();
						return false; // Stays open when the user backs out of the confirmation.
					},
				},
			],
		} );
		form.field.focus();
		return dialog;
	}

	/** Recent operations table. */
	class BatchList {
		constructor( container ) {
			this.container = container;
			this.container.addEventListener( 'click', ( e ) => {
				const btn = e.target.closest( '[data-revert]' );
				if ( btn ) {
					revertBatch( btn.dataset.revert, () => this.load() );
				}
			} );
			this.load();
		}

		async load() {
			this.container.innerHTML = `<p class="ajsb-bpe-muted">${ esc( __( 'Loading…', 'ajsb-woo-bulk-product-editor' ) ) }</p>`;
			let batches;
			try {
				batches = await B.api( 'batches' );
			} catch ( e ) {
				this.container.innerHTML = `<p class="ajsb-bpe-error">${ esc( e.message ) }</p>`;
				return;
			}
			if ( ! batches.length ) {
				this.container.innerHTML = `<p class="ajsb-bpe-muted">${ esc( __( 'No bulk operations or imports yet.', 'ajsb-woo-bulk-product-editor' ) ) }</p>`;
				return;
			}
			const contexts = { bulk: __( 'Bulk edit', 'ajsb-woo-bulk-product-editor' ), import: __( 'Import', 'ajsb-woo-bulk-product-editor' ), revert: __( 'Revert', 'ajsb-woo-bulk-product-editor' ) };
			this.container.innerHTML =
				'<table class="widefat striped ajsb-bpe-table"><thead><tr>' +
				[ __( 'When', 'ajsb-woo-bulk-product-editor' ), __( 'Operation', 'ajsb-woo-bulk-product-editor' ), __( 'By', 'ajsb-woo-bulk-product-editor' ), __( 'Products', 'ajsb-woo-bulk-product-editor' ), '' ]
					.map( ( h ) => `<th>${ esc( h ) }</th>` )
					.join( '' ) +
				'</tr></thead><tbody>' +
				batches
					.map( ( b ) => {
						const fully = b.reverted >= b.changes;
						const label = contexts[ b.context ] || b.context;
						return (
							'<tr>' +
							`<td>${ esc( b.created_at ) }</td>` +
							`<td><strong>${ esc( label ) }</strong>${ b.context === 'bulk' ? ' · ' + esc( b.field_label ) : '' }` +
							( b.reverted ? ` <span class="ajsb-bpe-pill is-muted">${ esc( fully ? __( 'Reverted', 'ajsb-woo-bulk-product-editor' ) : __( 'Partly reverted', 'ajsb-woo-bulk-product-editor' ) ) }</span>` : '' ) +
							'</td>' +
							`<td>${ esc( b.user ) }</td>` +
							`<td>${ B.formatNumber( b.products ) }</td>` +
							'<td class="ajsb-bpe-actions">' +
							`<a href="${ esc( cfg.urls.history + '&batch=' + encodeURIComponent( b.batch_id ) ) }">${ esc( __( 'Changes', 'ajsb-woo-bulk-product-editor' ) ) }</a>` +
							( ! fully && b.context !== 'revert' && cfg.settings.history_log ? ` <button type="button" class="button button-small" data-revert="${ esc( b.batch_id ) }">${ esc( __( 'Revert', 'ajsb-woo-bulk-product-editor' ) ) }</button>` : '' ) +
							'</td></tr>'
						);
					} )
					.join( '' ) +
				'</tbody></table>';
		}
	}

	B.BulkForm = BulkForm;
	B.openBulkModal = openBulkModal;
	B.revertBatch = revertBatch;
	B.pickImage = pickImage;

	document.addEventListener( 'DOMContentLoaded', () => {
		const page = document.getElementById( 'ajsb-bpe-bulk-page' );
		if ( ! page ) {
			return;
		}
		const list = new BatchList( document.getElementById( 'ajsb-bpe-batches' ) );
		new BulkForm( page, { scopes: B.presetScopes(), inline: true, onDone: () => list.load() } ); // eslint-disable-line no-new
	} );
}( window, document ) );
