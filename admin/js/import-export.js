/**
 * AJSB Woo Bulk Product Editor — Import / Export tab.
 */
( function ( window, document ) {
	'use strict';

	const B = window.AJSBBPE;
	const { cfg, __, _n, sprintf, esc, el } = B;

	const STATUS_LABELS = {
		updated: __( 'Update', 'ajsb-woo-bulk-product-editor' ),
		created: __( 'Create', 'ajsb-woo-bulk-product-editor' ),
		skipped: __( 'Skip', 'ajsb-woo-bulk-product-editor' ),
		failed: __( 'Error', 'ajsb-woo-bulk-product-editor' ),
	};

	class Importer {
		constructor( container ) {
			this.box = container;
			this.job = null;
			this.mapping = [];
			this.options = { match_by: 'auto', create_new: false, clear_empty: false, create_terms: false, download_images: false };
			this.stepUpload();
		}

		steps( current ) {
			const names = [ __( 'Upload', 'ajsb-woo-bulk-product-editor' ), __( 'Map columns', 'ajsb-woo-bulk-product-editor' ), __( 'Preview', 'ajsb-woo-bulk-product-editor' ), __( 'Import', 'ajsb-woo-bulk-product-editor' ) ];
			return '<ol class="ajsb-bpe-steps">' + names.map( ( n, i ) => `<li class="${ i === current ? 'is-current' : i < current ? 'is-done' : '' }">${ esc( n ) }</li>` ).join( '' ) + '</ol>';
		}

		stepUpload() {
			const max = ( cfg.maxUpload / 1048576 ).toFixed( 0 );
			this.box.innerHTML =
				this.steps( 0 ) +
				'<form class="ajsb-bpe-form ajsb-bpe-dropzone">' +
				`<label class="ajsb-bpe-file"><span class="dashicons dashicons-media-spreadsheet" aria-hidden="true"></span><strong>${ esc( __( 'Choose a CSV file', 'ajsb-woo-bulk-product-editor' ) ) }</strong>` +
				`<span class="description">${ esc( sprintf( __( 'or drop it here · up to %s MB · comma, semicolon or tab separated', 'ajsb-woo-bulk-product-editor' ), max ) ) }</span>` +
				'<input type="file" name="file" accept=".csv,text/csv,.txt"></label>' +
				`<p class="ajsb-bpe-file-name" hidden></p><p><button type="submit" class="button button-primary" disabled>${ esc( __( 'Upload and continue', 'ajsb-woo-bulk-product-editor' ) ) }</button></p></form>`;
			const form = this.box.querySelector( 'form' );
			const input = form.querySelector( 'input[type=file]' );
			const button = form.querySelector( 'button' );
			const show = () => {
				const file = input.files[ 0 ];
				form.querySelector( '.ajsb-bpe-file-name' ).hidden = ! file;
				form.querySelector( '.ajsb-bpe-file-name' ).textContent = file ? file.name : '';
				button.disabled = ! file;
			};
			input.addEventListener( 'change', show );
			[ 'dragenter', 'dragover' ].forEach( ( t ) =>
				form.addEventListener( t, ( e ) => {
					e.preventDefault();
					form.classList.add( 'is-over' );
				} )
			);
			[ 'dragleave', 'drop' ].forEach( ( t ) => form.addEventListener( t, () => form.classList.remove( 'is-over' ) ) );
			form.addEventListener( 'drop', ( e ) => {
				e.preventDefault();
				if ( e.dataTransfer.files.length ) {
					input.files = e.dataTransfer.files;
					show();
				}
			} );
			form.addEventListener( 'submit', async ( e ) => {
				e.preventDefault();
				const file = input.files[ 0 ];
				if ( ! file ) {
					return;
				}
				if ( file.size > cfg.maxUpload ) {
					B.toast( __( 'The file is larger than the upload limit.', 'ajsb-woo-bulk-product-editor' ), 'error' );
					return;
				}
				button.disabled = true;
				button.textContent = __( 'Uploading…', 'ajsb-woo-bulk-product-editor' );
				try {
					this.job = await B.upload( 'import_upload', file );
					this.mapping = this.job.mapping.slice();
					this.stepMap();
				} catch ( err ) {
					B.toast( err.message, 'error' );
					button.disabled = false;
					button.textContent = __( 'Upload and continue', 'ajsb-woo-bulk-product-editor' );
				}
			} );
		}

		stepMap() {
			const job = this.job;
			const fields = cfg.importFields;
			const o = this.options;
			const opt = ( name, label, help ) =>
				`<label class="ajsb-bpe-toggle"><input type="checkbox" name="${ name }" ${ o[ name ] ? 'checked' : '' }><span>${ esc( label ) }</span></label>` + ( help ? `<p class="description">${ esc( help ) }</p>` : '' );
			this.box.innerHTML =
				this.steps( 1 ) +
				`<p><strong>${ esc( job.name ) }</strong> · ${ esc( sprintf( _n( '%s data row', '%s data rows', job.total, 'ajsb-woo-bulk-product-editor' ), B.formatNumber( job.total ) ) ) }</p>` +
				'<div class="ajsb-bpe-table-scroll"><table class="widefat striped ajsb-bpe-table ajsb-bpe-map"><thead><tr>' +
				`<th>${ esc( __( 'CSV column', 'ajsb-woo-bulk-product-editor' ) ) }</th><th>${ esc( __( 'Example', 'ajsb-woo-bulk-product-editor' ) ) }</th><th>${ esc( __( 'Import into', 'ajsb-woo-bulk-product-editor' ) ) }</th></tr></thead><tbody>` +
				job.headers
					.map(
						( h, i ) =>
							`<tr><td><strong>${ esc( h || sprintf( __( 'Column %d', 'ajsb-woo-bulk-product-editor' ), i + 1 ) ) }</strong></td>` +
							`<td class="ajsb-bpe-muted">${ esc( B.stripTags( ( job.sample[ 0 ] || [] )[ i ] || '' ).slice( 0, 60 ) ) }</td>` +
							`<td><select data-index="${ i }"><option value="">${ esc( __( '— Don\'t import —', 'ajsb-woo-bulk-product-editor' ) ) }</option>` +
							fields.map( ( f ) => `<option value="${ esc( f.value ) }" ${ this.mapping[ i ] === f.value ? 'selected' : '' }>${ esc( f.label ) }</option>` ).join( '' ) +
							'</select></td></tr>'
					)
					.join( '' ) +
				'</tbody></table></div>' +
				'<form class="ajsb-bpe-form ajsb-bpe-import-options">' +
				`<fieldset><legend>${ esc( __( 'Match rows to existing products by', 'ajsb-woo-bulk-product-editor' ) ) }</legend>` +
				[ [ 'auto', __( 'ID, then SKU', 'ajsb-woo-bulk-product-editor' ) ], [ 'id', __( 'ID only', 'ajsb-woo-bulk-product-editor' ) ], [ 'sku', __( 'SKU only', 'ajsb-woo-bulk-product-editor' ) ] ]
					.map( ( [ v, l ] ) => `<label class="ajsb-bpe-radio"><input type="radio" name="match_by" value="${ v }" ${ o.match_by === v ? 'checked' : '' }> ${ esc( l ) }</label>` )
					.join( '' ) +
				'</fieldset>' +
				opt( 'create_new', __( 'Create new products for rows that match nothing', 'ajsb-woo-bulk-product-editor' ), __( 'New products are saved as drafts unless a status column says otherwise. A name is required.', 'ajsb-woo-bulk-product-editor' ) ) +
				opt( 'clear_empty', __( 'Empty cells clear the value', 'ajsb-woo-bulk-product-editor' ), __( 'Off: empty cells leave the current value unchanged.', 'ajsb-woo-bulk-product-editor' ) ) +
				opt( 'create_terms', __( 'Create missing categories, tags and brands', 'ajsb-woo-bulk-product-editor' ) ) +
				( cfg.canUpload ? opt( 'download_images', __( 'Download images from URLs not in the media library', 'ajsb-woo-bulk-product-editor' ) ) : '' ) +
				`<p class="ajsb-bpe-buttons"><button type="button" class="button" data-back>${ esc( __( 'Start over', 'ajsb-woo-bulk-product-editor' ) ) }</button>` +
				`<button type="submit" class="button button-primary">${ esc( __( 'Preview import', 'ajsb-woo-bulk-product-editor' ) ) }</button></p></form>`;

			this.box.querySelectorAll( 'select[data-index]' ).forEach( ( s ) => s.addEventListener( 'change', () => ( this.mapping[ Number( s.dataset.index ) ] = s.value ) ) );
			const form = this.box.querySelector( '.ajsb-bpe-import-options' );
			form.querySelector( '[data-back]' ).addEventListener( 'click', () => this.cancel() );
			form.addEventListener( 'submit', async ( e ) => {
				e.preventDefault();
				this.options = {
					match_by: form.querySelector( '[name=match_by]:checked' ).value,
					create_new: !! form.querySelector( '[name=create_new]:checked' ),
					clear_empty: !! form.querySelector( '[name=clear_empty]:checked' ),
					create_terms: !! form.querySelector( '[name=create_terms]:checked' ),
					download_images: !! form.querySelector( '[name=download_images]:checked' ),
				};
				const button = form.querySelector( '[type=submit]' );
				button.disabled = true;
				try {
					const preview = await B.api( 'import_preview', { job_id: this.job.job_id, mapping: this.mapping, options: this.options } );
					this.stepPreview( preview );
				} catch ( err ) {
					B.toast( err.message, 'error' );
					button.disabled = false;
				}
			} );
		}

		stepPreview( preview ) {
			const s = preview.summary || {};
			const parts = Object.keys( STATUS_LABELS )
				.filter( ( k ) => s[ k ] )
				.map( ( k ) => `<span class="ajsb-bpe-pill is-${ k }">${ esc( STATUS_LABELS[ k ] ) }: ${ s[ k ] }</span>` )
				.join( ' ' );
			this.box.innerHTML =
				this.steps( 2 ) +
				`<p>${ esc( sprintf( __( 'Dry run of the first %1$d of %2$s rows. Nothing has been saved yet.', 'ajsb-woo-bulk-product-editor' ), preview.rows.length, B.formatNumber( preview.total ) ) ) }</p>` +
				`<p class="ajsb-bpe-pills">${ parts }</p>` +
				'<div class="ajsb-bpe-table-scroll"><table class="widefat striped ajsb-bpe-table ajsb-bpe-preview"><thead><tr>' +
				[ __( 'Line', 'ajsb-woo-bulk-product-editor' ), __( 'Result', 'ajsb-woo-bulk-product-editor' ), __( 'Product', 'ajsb-woo-bulk-product-editor' ), __( 'Changes', 'ajsb-woo-bulk-product-editor' ), __( 'Notes', 'ajsb-woo-bulk-product-editor' ) ]
					.map( ( h ) => `<th>${ esc( h ) }</th>` )
					.join( '' ) +
				'</tr></thead><tbody>' +
				preview.rows
					.map(
						( r ) =>
							`<tr><td>${ r.line }</td><td><span class="ajsb-bpe-pill is-${ esc( r.status ) }">${ esc( STATUS_LABELS[ r.status ] || r.status ) }</span></td>` +
							`<td>${ esc( r.product ) }</td>` +
							`<td>${ r.changes.length ? r.changes.map( ( c ) => `<div><strong>${ esc( c.field ) }</strong>: <del>${ esc( c.old || '—' ) }</del> → <ins>${ esc( c.new || '—' ) }</ins></div>` ).join( '' ) : '<span class="ajsb-bpe-muted">—</span>' }</td>` +
							`<td>${ r.messages.map( ( m ) => `<div class="${ r.status === 'failed' ? 'ajsb-bpe-error' : '' }">${ esc( m ) }</div>` ).join( '' ) }</td></tr>`
					)
					.join( '' ) +
				'</tbody></table></div>' +
				`<p class="ajsb-bpe-buttons"><button type="button" class="button" data-back>${ esc( __( 'Back to mapping', 'ajsb-woo-bulk-product-editor' ) ) }</button>` +
				`<button type="button" class="button button-primary" data-run>${ esc( sprintf( _n( 'Import %s row', 'Import %s rows', preview.total, 'ajsb-woo-bulk-product-editor' ), B.formatNumber( preview.total ) ) ) }</button></p>`;
			this.box.querySelector( '[data-back]' ).addEventListener( 'click', () => this.stepMap() );
			this.box.querySelector( '[data-run]' ).addEventListener( 'click', () => this.run( preview.total ) );
		}

		async run( total ) {
			const ok = await B.confirm(
				sprintf(
					_n( 'Import %s row now? Existing products will be updated', 'Import %s rows now? Existing products will be updated', total, 'ajsb-woo-bulk-product-editor' ),
					B.formatNumber( total )
				) + ( this.options.create_new ? __( ' and new products created.', 'ajsb-woo-bulk-product-editor' ) : '.' ),
				{ title: __( 'Start import', 'ajsb-woo-bulk-product-editor' ), confirmLabel: __( 'Import', 'ajsb-woo-bulk-product-editor' ) }
			);
			if ( ! ok ) {
				return;
			}
			this.box.innerHTML = this.steps( 3 );
			const result = await B.runJob( {
				type: 'import',
				status: { job_id: this.job.job_id, total, offset: 0, done: false, stats: {} },
				title: __( 'Importing products', 'ajsb-woo-bulk-product-editor' ),
				render: ( st ) =>
					sprintf(
						__( '%1$s of %2$s rows · %3$s updated · %4$s created · %5$s failed', 'ajsb-woo-bulk-product-editor' ),
						B.formatNumber( st.offset ),
						B.formatNumber( st.total ),
						B.formatNumber( ( st.stats || {} ).updated || 0 ),
						B.formatNumber( ( st.stats || {} ).created || 0 ),
						B.formatNumber( ( st.stats || {} ).failed || 0 )
					),
			} );
			const st = result.status;
			const stats = st.stats || {};
			if ( result.error ) {
				B.toast( result.error.message, 'error' );
			}
			const actions = [];
			if ( ( stats.updated || 0 ) > 0 && st.batch_id && cfg.settings.history_log && B.revertBatch ) {
				actions.push( { label: __( 'Revert this import', 'ajsb-woo-bulk-product-editor' ), action: () => B.revertBatch( st.batch_id ) } );
			}
			B.resultDialog( {
				title: result.cancelled || result.error ? __( 'Import stopped', 'ajsb-woo-bulk-product-editor' ) : __( 'Import finished', 'ajsb-woo-bulk-product-editor' ),
				stats: [
					[ __( 'Updated', 'ajsb-woo-bulk-product-editor' ), stats.updated || 0, 'good' ],
					[ __( 'Created', 'ajsb-woo-bulk-product-editor' ), stats.created || 0, 'good' ],
					[ __( 'Unchanged or skipped', 'ajsb-woo-bulk-product-editor' ), stats.skipped || 0 ],
					[ __( 'Failed', 'ajsb-woo-bulk-product-editor' ), stats.failed || 0, stats.failed ? 'bad' : '' ],
				],
				errors: st.errors || [],
				actions,
			} );
			this.job = null;
			this.stepUpload();
		}

		async cancel() {
			if ( this.job ) {
				B.api( 'job_cancel', { type: 'import', job_id: this.job.job_id } ).catch( () => {} );
			}
			this.job = null;
			this.stepUpload();
		}
	}

	document.addEventListener( 'DOMContentLoaded', () => {
		const exportBox = document.getElementById( 'ajsb-bpe-export-page' );
		if ( exportBox ) {
			B.ExportForm( exportBox, { scopes: B.presetScopes(), columns: cfg.settings.default_columns } );
		}
		const importBox = document.getElementById( 'ajsb-bpe-import-page' );
		if ( importBox ) {
			new Importer( importBox ); // eslint-disable-line no-new
		}
	} );
}( window, document ) );
