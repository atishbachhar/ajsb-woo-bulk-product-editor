<?php
/**
 * AJAX endpoints used by the admin screens.
 *
 * Every request sends `nonce` and a JSON `payload`; Security::verify_ajax()
 * checks the nonce and capability before any handler runs.
 *
 * @package AJSB_BPE
 */

namespace AJSB_BPE;

defined( 'ABSPATH' ) || exit;

/**
 * AJAX controller.
 */
final class Ajax {

	/**
	 * Action => required access level.
	 */
	private const ACTIONS = array(
		'get_products'   => 'use',
		'get_variations' => 'use',
		'save_changes'   => 'use',
		'get_terms'      => 'use',
		'save_prefs'     => 'use',
		'reset_prefs'    => 'use',
		'insights'       => 'use',
		'bulk_prepare'   => 'use',
		'job_process'    => 'use',
		'job_cancel'     => 'use',
		'revert_entry'   => 'use',
		'revert_batch'   => 'use',
		'history'        => 'use',
		'batches'        => 'use',
		'filters_save'   => 'use',
		'filters_delete' => 'use',
		'export_start'   => 'use',
		'import_upload'  => 'use',
		'import_preview' => 'use',
	);

	/**
	 * Register handlers.
	 */
	public static function init(): void {
		foreach ( self::ACTIONS as $action => $level ) {
			add_action(
				'wp_ajax_ajsb_bpe_' . $action,
				static function () use ( $action, $level ) {
					Security::verify_ajax( $level );
					try {
						wp_send_json_success( call_user_func( array( self::class, $action ), Security::payload() ) );
					} catch ( \InvalidArgumentException $e ) {
						wp_send_json_error( array( 'message' => Security::exception_text( $e ) ), 400 );
					}
				}
			);
		}
	}

	/**
	 * Fail unless a feature is switched on.
	 *
	 * @param string $setting Setting key.
	 * @throws \InvalidArgumentException When disabled.
	 */
	private static function require_feature( string $setting ): void {
		if ( ! Settings::get( $setting ) ) {
			throw new \InvalidArgumentException( esc_html__( 'This feature is turned off in the settings.', 'ajsb-woo-bulk-product-editor' ) );
		}
	}

	/**
	 * Grid page.
	 *
	 * @param array<string,mixed> $p Payload.
	 * @return array<string,mixed>
	 */
	public static function get_products( array $p ): array {
		return Product_Query::page(
			Product_Query::sanitize_filters( $p['filters'] ?? array() ),
			absint( $p['page'] ?? 1 ),
			absint( $p['per_page'] ?? Settings::get( 'per_page' ) ),
			sanitize_key( (string) ( $p['orderby'] ?? 'id' ) ),
			sanitize_key( (string) ( $p['order'] ?? 'desc' ) )
		);
	}

	/**
	 * Variations of a variable product.
	 *
	 * @param array<string,mixed> $p Payload.
	 * @return array<string,mixed>
	 * @throws \InvalidArgumentException When not variable.
	 */
	public static function get_variations( array $p ): array {
		self::require_feature( 'variation_editing' );
		$data = Variation_Editor::rows( absint( $p['parent_id'] ?? 0 ) );
		if ( null === $data ) {
			throw new \InvalidArgumentException( esc_html__( 'This product has no variations.', 'ajsb-woo-bulk-product-editor' ) );
		}
		return $data;
	}

	/**
	 * Save inline edits (also used by undo/redo).
	 *
	 * @param array<string,mixed> $p Payload: changes [{id, field, value, modified}].
	 * @return array<string,mixed>
	 * @throws \InvalidArgumentException When the request is malformed.
	 */
	public static function save_changes( array $p ): array {
		self::require_feature( 'inline_editing' );
		$changes = $p['changes'] ?? null;
		if ( ! is_array( $changes ) || ! $changes || count( $changes ) > 1000 ) {
			throw new \InvalidArgumentException( esc_html__( 'Nothing to save.', 'ajsb-woo-bulk-product-editor' ) );
		}

		$grouped = array();
		foreach ( $changes as $change ) {
			$id    = is_array( $change ) ? absint( $change['id'] ?? 0 ) : 0;
			$field = is_array( $change ) && is_string( $change['field'] ?? null ) ? $change['field'] : '';
			if ( ! $id || '' === $field ) {
				continue;
			}
			$grouped[ $id ]['fields'][ $field ] = $change['value'] ?? '';
			$grouped[ $id ]['modified']         = absint( $change['modified'] ?? 0 );
		}

		$batch   = wp_generate_uuid4();
		$out     = array();
		$parents = array();
		foreach ( $grouped as $id => $group ) {
			$product = wc_get_product( $id );
			if ( ! $product ) {
				$out[] = array(
					'id'    => $id,
					'ok'    => false,
					'error' => __( 'Product not found. It may have been deleted.', 'ajsb-woo-bulk-product-editor' ),
				);
				continue;
			}
			if ( $product->is_type( 'variation' ) && ! Settings::get( 'variation_editing' ) ) {
				$out[] = array(
					'id'    => $id,
					'ok'    => false,
					'error' => __( 'Variation editing is turned off in the settings.', 'ajsb-woo-bulk-product-editor' ),
				);
				continue;
			}
			$result = Product_Editor::update_product(
				$product,
				$group['fields'],
				array(
					'batch_id'          => $batch,
					'context'           => 'inline',
					'expected_modified' => $group['modified'],
				)
			);
			if ( $product->is_type( 'variation' ) ) {
				$parents[ $product->get_parent_id() ] = true;
			}
			$fresh         = wc_get_product( $id );
			$result['id']  = $id;
			$result['row'] = $fresh ? Product_Query::format_row( $fresh ) : null;
			$out[]         = $result;
		}

		// Re-sync parents now (WooCommerce would otherwise defer it) so price ranges and stock are current.
		$parent_rows = array();
		foreach ( array_keys( $parents ) as $parent_id ) {
			\WC_Product_Variable::sync( $parent_id );
			wc_delete_product_transients( $parent_id );
			$parent = wc_get_product( $parent_id );
			if ( $parent ) {
				$parent_rows[] = Product_Query::format_row( $parent );
			}
		}

		return array(
			'products' => $out,
			'parents'  => $parent_rows,
			'batch_id' => $batch,
		);
	}

	/**
	 * Terms for the taxonomy pickers.
	 *
	 * @param array<string,mixed> $p Payload: taxonomy, search, include.
	 * @return array<int,array<string,mixed>>
	 * @throws \InvalidArgumentException For other taxonomies.
	 */
	public static function get_terms( array $p ): array {
		$taxonomy = sanitize_key( (string) ( $p['taxonomy'] ?? '' ) );
		$allowed  = array_filter( array( 'product_cat', 'product_tag', Product_Editor::brand_taxonomy() ) );
		if ( ! in_array( $taxonomy, $allowed, true ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Unknown taxonomy.', 'ajsb-woo-bulk-product-editor' ) );
		}
		$args    = array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => false,
			'orderby'    => 'name',
		);
		$include = Security::int_list( $p['include'] ?? array() );
		if ( $include ) {
			$args['include'] = $include;
		} else {
			$args['number'] = 200;
			$search         = sanitize_text_field( (string) ( $p['search'] ?? '' ) );
			if ( '' !== $search ) {
				$args['search'] = $search;
			}
		}
		$terms = get_terms( $args );
		$out   = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$out[] = array(
				'id'    => (int) $term->term_id,
				'name'  => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
				'path'  => Export::term_path( (int) $term->term_id, $taxonomy ),
				'count' => (int) $term->count,
			);
		}
		usort( $out, static fn( $a, $b ) => strnatcasecmp( $a['path'], $b['path'] ) );
		return $out;
	}

	/**
	 * Save column preferences.
	 *
	 * @param array<string,mixed> $p Payload.
	 * @return array<string,mixed>
	 */
	public static function save_prefs( array $p ): array {
		Settings::save_user_prefs( $p );
		return Settings::user_prefs();
	}

	/**
	 * Reset column preferences.
	 *
	 * @return array<string,mixed>
	 */
	public static function reset_prefs(): array {
		Settings::reset_user_prefs();
		return Settings::user_prefs();
	}

	/**
	 * Store health counters.
	 *
	 * @param array<string,mixed> $p Payload: refresh.
	 * @return array<string,mixed>
	 */
	public static function insights( array $p ): array {
		if ( ! empty( $p['refresh'] ) ) {
			Product_Query::flush_insights();
		}
		return array(
			'counts'  => Product_Query::insights(),
			'filters' => Product_Query::insight_filters(),
		);
	}

	/**
	 * Validate a bulk operation and create its job (run after the user confirms).
	 *
	 * @param array<string,mixed> $p Payload: spec, scope.
	 * @return array<string,mixed>
	 * @throws \InvalidArgumentException When nothing matches.
	 */
	public static function bulk_prepare( array $p ): array {
		self::require_feature( 'bulk_operations' );
		$spec = Bulk_Actions::sanitize_spec( $p['spec'] ?? array() );
		$ids  = Bulk_Actions::scope_ids( $p['scope'] ?? array() );
		if ( ! $ids ) {
			throw new \InvalidArgumentException( esc_html__( 'No products match.', 'ajsb-woo-bulk-product-editor' ) );
		}
		return Bulk_Actions::status( Bulk_Actions::create_job( $spec, $ids ) );
	}

	/**
	 * Run the next batch of a job (bulk, revert or export).
	 *
	 * @param array<string,mixed> $p Payload: job_id, type.
	 * @return array<string,mixed>
	 * @throws \InvalidArgumentException When the job is unknown.
	 */
	public static function job_process( array $p ): array {
		$type = (string) ( $p['type'] ?? '' );
		if ( 'import' === $type ) {
			return self::import_process( $p );
		}
		if ( ! in_array( $type, array( 'bulk', 'revert', 'export' ), true ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Unknown job.', 'ajsb-woo-bulk-product-editor' ) );
		}
		$job = Jobs::get( $p['job_id'] ?? '', $type );
		if ( ! $job ) {
			throw new \InvalidArgumentException( esc_html__( 'This job has expired. Please start again.', 'ajsb-woo-bulk-product-editor' ) );
		}
		if ( 'export' === $type ) {
			$job = Export::process( $job );
			Jobs::save( $job );
			return Export::status( $job );
		}
		if ( 'bulk' === $type ) {
			self::require_feature( 'bulk_operations' );
		}
		$job = Bulk_Actions::process( $job );
		if ( ! empty( $job['done'] ) ) {
			Jobs::delete( $job );
		} else {
			Jobs::save( $job );
		}
		return Bulk_Actions::status( $job );
	}

	/**
	 * Cancel a job.
	 *
	 * @param array<string,mixed> $p Payload: job_id, type.
	 * @return array<string,mixed>
	 */
	public static function job_cancel( array $p ): array {
		$type = (string) ( $p['type'] ?? '' );
		$job  = in_array( $type, array( 'bulk', 'revert', 'export', 'import' ), true ) ? Jobs::get( $p['job_id'] ?? '', $type ) : null;
		if ( $job ) {
			if ( 'import' === $type ) {
				Import::cleanup( $job );
			} else {
				Jobs::delete( $job );
			}
		}
		return array( 'cancelled' => true );
	}

	/**
	 * Revert one history entry.
	 *
	 * @param array<string,mixed> $p Payload: id.
	 * @return array<string,mixed>
	 * @throws \InvalidArgumentException When the revert fails.
	 */
	public static function revert_entry( array $p ): array {
		$result = Bulk_Actions::revert_entry( absint( $p['id'] ?? 0 ), wp_generate_uuid4() );
		if ( 'updated' !== $result['status'] ) {
			throw new \InvalidArgumentException( esc_html( $result['message'] ? $result['message'] : __( 'This change was already reverted.', 'ajsb-woo-bulk-product-editor' ) ) );
		}
		return $result;
	}

	/**
	 * Start reverting a whole batch.
	 *
	 * @param array<string,mixed> $p Payload: batch_id.
	 * @return array<string,mixed>
	 * @throws \InvalidArgumentException When there is nothing to revert.
	 */
	public static function revert_batch( array $p ): array {
		$batch = preg_replace( '/[^a-f0-9-]/', '', strtolower( (string) ( $p['batch_id'] ?? '' ) ) );
		$job   = Bulk_Actions::create_revert_job( (string) $batch );
		if ( 0 === (int) $job['total'] ) {
			Jobs::delete( $job );
			throw new \InvalidArgumentException( esc_html__( 'Nothing left to revert in this operation.', 'ajsb-woo-bulk-product-editor' ) );
		}
		return Bulk_Actions::status( $job );
	}

	/**
	 * Change history page.
	 *
	 * @param array<string,mixed> $p Payload: product_id, batch_id, context, mine, page.
	 * @return array<string,mixed>
	 */
	public static function history( array $p ): array {
		$args = array(
			'product_id' => absint( $p['product_id'] ?? 0 ),
			'batch_id'   => preg_replace( '/[^a-f0-9-]/', '', strtolower( (string) ( $p['batch_id'] ?? '' ) ) ),
			'context'    => sanitize_key( (string) ( $p['context'] ?? '' ) ),
			'user_id'    => ! empty( $p['mine'] ) || ! Security::can_manage() ? get_current_user_id() : 0,
			'page'       => absint( $p['page'] ?? 1 ),
			'per_page'   => 50,
		);
		return History::query( $args ) + array( 'per_page' => 50 );
	}

	/**
	 * Recent bulk operations, imports and reverts.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function batches(): array {
		return History::batches( 30 );
	}

	/**
	 * Save a filter preset.
	 *
	 * @param array<string,mixed> $p Payload: name, filters, shared.
	 * @return array<int,array<string,mixed>>
	 */
	public static function filters_save( array $p ): array {
		return Presets::save(
			sanitize_text_field( (string) ( $p['name'] ?? '' ) ),
			Product_Query::sanitize_filters( $p['filters'] ?? array() ),
			! empty( $p['shared'] )
		);
	}

	/**
	 * Delete a filter preset.
	 *
	 * @param array<string,mixed> $p Payload: id.
	 * @return array<int,array<string,mixed>>
	 */
	public static function filters_delete( array $p ): array {
		return Presets::delete( sanitize_key( (string) ( $p['id'] ?? '' ) ) );
	}

	/**
	 * Start an export.
	 *
	 * @param array<string,mixed> $p Payload: scope, columns, variations.
	 * @return array<string,mixed>
	 * @throws \InvalidArgumentException When nothing matches.
	 */
	public static function export_start( array $p ): array {
		$ids = Bulk_Actions::scope_ids( $p['scope'] ?? array() );
		if ( ! $ids ) {
			throw new \InvalidArgumentException( esc_html__( 'No products match.', 'ajsb-woo-bulk-product-editor' ) );
		}
		$columns = is_array( $p['columns'] ?? null ) ? $p['columns'] : array();
		return Export::status( Export::start( $ids, $columns, ! empty( $p['variations'] ) ) );
	}

	/**
	 * Receive a CSV upload.
	 *
	 * @return array<string,mixed>
	 * @throws \InvalidArgumentException When no file was sent.
	 */
	public static function import_upload(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput -- nonce verified; the file is validated in Import::upload().
		$file = isset( $_FILES['file'] ) && is_array( $_FILES['file'] ) ? $_FILES['file'] : null;
		if ( ! $file ) {
			throw new \InvalidArgumentException( esc_html__( 'Choose a CSV file to upload.', 'ajsb-woo-bulk-product-editor' ) );
		}
		$data           = Import::upload( $file );
		$data['fields'] = Import::fields();
		return $data;
	}

	/**
	 * Save the mapping and dry-run the first rows.
	 *
	 * @param array<string,mixed> $p Payload: job_id, mapping, options.
	 * @return array<string,mixed>
	 * @throws \InvalidArgumentException When the job is unknown.
	 */
	public static function import_preview( array $p ): array {
		$job = Jobs::get( $p['job_id'] ?? '', 'import' );
		if ( ! $job ) {
			throw new \InvalidArgumentException( esc_html__( 'This import has expired. Please upload the file again.', 'ajsb-woo-bulk-product-editor' ) );
		}
		$job = Import::configure( $job, $p['mapping'] ?? array(), $p['options'] ?? array() );
		Jobs::save( $job );
		$rows    = Import::preview( $job );
		$summary = array_count_values( array_column( $rows, 'status' ) );
		return array(
			'rows'    => $rows,
			'summary' => $summary,
			'total'   => (int) $job['total'],
		);
	}

	/**
	 * Import the next batch.
	 *
	 * @param array<string,mixed> $p Payload: job_id.
	 * @return array<string,mixed>
	 * @throws \InvalidArgumentException When the job is unknown or not configured.
	 */
	private static function import_process( array $p ): array {
		$job = Jobs::get( $p['job_id'] ?? '', 'import' );
		if ( ! $job || empty( $job['mapping'] ) ) {
			throw new \InvalidArgumentException( esc_html__( 'This import has expired. Please upload the file again.', 'ajsb-woo-bulk-product-editor' ) );
		}
		$job = Import::process( $job );
		if ( ! empty( $job['done'] ) ) {
			Import::cleanup( $job );
		} else {
			Jobs::save( $job );
		}
		return Import::status( $job );
	}
}
