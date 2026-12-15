<?php
/**
 * Bulk operations and reverts, processed in batches.
 *
 * @package AJSB_BPE
 */

namespace AJSB_BPE;

use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Bulk edit engine.
 */
final class Bulk_Actions {

	/**
	 * Operations available per field, for the bulk edit form.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function operations(): array {
		$set      = array( 'set' => __( 'Set to', 'ajsb-woo-bulk-product-editor' ) );
		$numeric  = array(
			'set'            => __( 'Set to', 'ajsb-woo-bulk-product-editor' ),
			'increase_pct'   => __( 'Increase by percentage', 'ajsb-woo-bulk-product-editor' ),
			'decrease_pct'   => __( 'Decrease by percentage', 'ajsb-woo-bulk-product-editor' ),
			'increase_fixed' => __( 'Increase by fixed amount', 'ajsb-woo-bulk-product-editor' ),
			'decrease_fixed' => __( 'Decrease by fixed amount', 'ajsb-woo-bulk-product-editor' ),
			'clear'          => __( 'Clear value', 'ajsb-woo-bulk-product-editor' ),
		);
		$terms    = array(
			'set'    => __( 'Replace with', 'ajsb-woo-bulk-product-editor' ),
			'append' => __( 'Add', 'ajsb-woo-bulk-product-editor' ),
			'remove' => __( 'Remove', 'ajsb-woo-bulk-product-editor' ),
		);
		$text     = array(
			'append'  => __( 'Append text', 'ajsb-woo-bulk-product-editor' ),
			'prepend' => __( 'Prepend text', 'ajsb-woo-bulk-product-editor' ),
			'replace' => __( 'Find and replace', 'ajsb-woo-bulk-product-editor' ),
		);
		$date     = $set + array( 'clear' => __( 'Clear value', 'ajsb-woo-bulk-product-editor' ) );
		$sale     = $numeric + array( 'regular_minus_pct' => __( 'Set to regular price minus percentage', 'ajsb-woo-bulk-product-editor' ) );
		$stock    = array(
			'set'            => __( 'Set to', 'ajsb-woo-bulk-product-editor' ),
			'increase_fixed' => __( 'Increase by', 'ajsb-woo-bulk-product-editor' ),
			'decrease_fixed' => __( 'Decrease by', 'ajsb-woo-bulk-product-editor' ),
		);

		$map = array(
			'regular_price'      => array( 'pricing', $numeric ),
			'sale_price'         => array( 'pricing', $sale ),
			'sale_from'          => array( 'pricing', $date ),
			'sale_to'            => array( 'pricing', $date ),
			'stock_quantity'     => array( 'inventory', $stock ),
			'stock_status'       => array( 'inventory', $set ),
			'manage_stock'       => array( 'inventory', $set ),
			'categories'         => array( 'organization', $terms ),
			'tags'               => array( 'organization', $terms ),
			'brand'              => array( 'organization', $terms ),
			'status'             => array( 'visibility', $set ),
			'featured'           => array( 'visibility', $set ),
			'catalog_visibility' => array( 'visibility', $set ),
			'weight'             => array( 'shipping', $numeric ),
			'length'             => array( 'shipping', $numeric ),
			'width'              => array( 'shipping', $numeric ),
			'height'             => array( 'shipping', $numeric ),
			'shipping_class'     => array( 'shipping', $set ),
			'tax_status'         => array( 'shipping', $set ),
			'tax_class'          => array( 'shipping', $set ),
			'name'               => array( 'content', $text ),
			'short_description'  => array( 'content', $set + $text + array( 'clear' => __( 'Clear value', 'ajsb-woo-bulk-product-editor' ) ) ),
			'description'        => array( 'content', $set + $text + array( 'clear' => __( 'Clear value', 'ajsb-woo-bulk-product-editor' ) ) ),
			'image'              => array(
				'content',
				array(
					'set'   => __( 'Set to', 'ajsb-woo-bulk-product-editor' ),
					'clear' => __( 'Remove image', 'ajsb-woo-bulk-product-editor' ),
				),
			),
		);

		$columns = Product_Editor::columns();
		$ops     = array();
		foreach ( $map as $field => list( $group, $modes ) ) {
			if ( ! isset( $columns[ $field ] ) ) {
				continue;
			}
			$ops[ $field ] = array(
				'label'     => $columns[ $field ]['label'],
				'type'      => $columns[ $field ]['type'],
				'group'     => $group,
				'modes'     => $modes,
				'variation' => (bool) $columns[ $field ]['variation'],
			);
		}
		return (array) apply_filters( 'ajsb_bpe_bulk_operations', $ops );
	}

	/**
	 * Validate an operation spec from the browser.
	 *
	 * @param mixed $raw Raw spec: field, mode, value, find, replace, include_variations.
	 * @return array<string,mixed>
	 * @throws \InvalidArgumentException When invalid.
	 */
	public static function sanitize_spec( $raw ): array {
		$raw   = is_array( $raw ) ? $raw : array();
		$ops   = self::operations();
		$field = isset( $raw['field'] ) && is_string( $raw['field'] ) ? $raw['field'] : '';
		$mode  = isset( $raw['mode'] ) && is_string( $raw['mode'] ) ? $raw['mode'] : '';
		if ( ! isset( $ops[ $field ] ) || ! isset( $ops[ $field ]['modes'][ $mode ] ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Choose a field and an operation.', 'ajsb-woo-bulk-product-editor' ) );
		}
		$value = $raw['value'] ?? '';
		$type  = $ops[ $field ]['type'];

		if ( in_array( $mode, array( 'increase_pct', 'decrease_pct', 'increase_fixed', 'decrease_fixed', 'regular_minus_pct' ), true ) ) {
			$value = str_replace( ',', '.', trim( is_scalar( $value ) ? (string) $value : '' ) );
			if ( ! is_numeric( $value ) || (float) $value < 0 ) {
				throw new \InvalidArgumentException( esc_html__( 'Enter an amount of 0 or more.', 'ajsb-woo-bulk-product-editor' ) );
			}
			if ( str_ends_with( $mode, '_pct' ) && 'increase_pct' !== $mode && (float) $value > 100 ) {
				throw new \InvalidArgumentException( esc_html__( 'A decrease cannot be more than 100%.', 'ajsb-woo-bulk-product-editor' ) );
			}
		} elseif ( 'taxonomy' === $type ) {
			$value = Security::int_list( $value );
			if ( ! $value && 'set' !== $mode ) {
				throw new \InvalidArgumentException( esc_html__( 'Choose at least one term.', 'ajsb-woo-bulk-product-editor' ) );
			}
		} elseif ( 'checkbox' === $type ) {
			$value = Security::bool( $value );
		} elseif ( 'replace' === $mode ) {
			$value = '';
		} elseif ( ! is_scalar( $value ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Invalid value.', 'ajsb-woo-bulk-product-editor' ) );
		}

		$find = isset( $raw['find'] ) && is_scalar( $raw['find'] ) ? (string) $raw['find'] : '';
		if ( 'replace' === $mode && '' === $find ) {
			throw new \InvalidArgumentException( esc_html__( 'Enter the text to find.', 'ajsb-woo-bulk-product-editor' ) );
		}
		if ( in_array( $mode, array( 'append', 'prepend' ), true ) && 'taxonomy' !== $type && '' === (string) $value ) {
			throw new \InvalidArgumentException( esc_html__( 'Enter the text to add.', 'ajsb-woo-bulk-product-editor' ) );
		}

		return array(
			'field'              => $field,
			'mode'               => $mode,
			'value'              => $value,
			'find'               => $find,
			'replace'            => isset( $raw['replace'] ) && is_scalar( $raw['replace'] ) ? (string) $raw['replace'] : '',
			'include_variations' => ! empty( $raw['include_variations'] ),
		);
	}

	/**
	 * Resolve the product IDs a scope refers to.
	 *
	 * @param mixed $scope {type: ids, ids: []} or {type: filters, filters: {}}.
	 * @return int[]
	 */
	public static function scope_ids( $scope ): array {
		$scope = is_array( $scope ) ? $scope : array();
		if ( 'ids' === ( $scope['type'] ?? '' ) ) {
			return Security::int_list( $scope['ids'] ?? array() );
		}
		return Product_Query::ids( Product_Query::sanitize_filters( $scope['filters'] ?? array() ) );
	}

	/**
	 * Create a bulk job (not run yet: the browser confirms first).
	 *
	 * @param array<string,mixed> $spec Sanitised spec.
	 * @param int[]               $ids  Product IDs.
	 * @return array<string,mixed>
	 */
	public static function create_job( array $spec, array $ids ): array {
		$job = Jobs::create(
			'bulk',
			array(
				'spec'     => $spec,
				'total'    => count( $ids ),
				'offset'   => 0,
				'batch_id' => wp_generate_uuid4(),
				'updated'  => 0,
				'skipped'  => 0,
				'failed'   => 0,
				'errors'   => array(),
			)
		);
		Jobs::put_ids( $job['id'], $ids );
		return $job;
	}

	/**
	 * Create a revert job for a whole batch.
	 *
	 * @param string $batch_id Batch to revert.
	 * @return array<string,mixed>
	 */
	public static function create_revert_job( string $batch_id ): array {
		$ids = History::batch_entry_ids( $batch_id );
		$job = Jobs::create(
			'revert',
			array(
				'source'   => $batch_id,
				'total'    => count( $ids ),
				'offset'   => 0,
				'batch_id' => wp_generate_uuid4(),
				'updated'  => 0,
				'skipped'  => 0,
				'failed'   => 0,
				'errors'   => array(),
			)
		);
		Jobs::put_ids( $job['id'], $ids );
		return $job;
	}

	/**
	 * Process the next batch of a bulk or revert job.
	 *
	 * @param array<string,mixed> $job Job.
	 * @return array<string,mixed> Updated job.
	 */
	public static function process( array $job ): array {
		$size  = (int) Settings::get( 'batch_size' );
		$start = microtime( true );
		$ids   = Jobs::slice_ids( $job['id'], (int) $job['offset'], $size );

		if ( 'bulk' === $job['type'] ) {
			_prime_post_caches( $ids, true, true );
		}
		foreach ( $ids as $id ) {
			++$job['offset'];
			if ( 'revert' === $job['type'] ) {
				$result = self::revert_entry( $id, $job['batch_id'] );
				self::tally( $job, $result['status'], $result['message'] );
			} else {
				self::apply_to_product( $job, $id );
			}
			if ( microtime( true ) - $start > Jobs::time_budget() ) {
				break;
			}
		}
		if ( ! $ids ) {
			$job['offset'] = $job['total'];
		}
		$job['done'] = $job['offset'] >= $job['total'];
		return $job;
	}

	/**
	 * Apply the job's operation to one product (and its variations when asked).
	 *
	 * @param array<string,mixed> $job Job (updated in place).
	 * @param int                 $id  Product ID.
	 */
	private static function apply_to_product( array &$job, int $id ): void {
		$spec    = $job['spec'];
		$field   = $spec['field'];
		$product = wc_get_product( $id );
		if ( ! $product ) {
			/* translators: %d: product ID */
			self::tally( $job, 'failed', sprintf( __( 'Product #%d not found.', 'ajsb-woo-bulk-product-editor' ), $id ) );
			return;
		}

		$targets = array( $product );
		$column  = Product_Editor::columns()[ $field ];
		if ( $spec['include_variations'] && $column['variation'] && $product->is_type( 'variable' ) && Settings::get( 'variation_editing' ) ) {
			$children = array_map( 'intval', $product->get_children() );
			_prime_post_caches( $children, true, true );
			$targets = array_merge( $targets, array_filter( array_map( 'wc_get_product', $children ) ) );
		}

		foreach ( $targets as $target ) {
			if ( in_array( $field, Product_Editor::locked_fields( $target ), true ) ) {
				// Not applicable to this product type (e.g. price on a variable parent).
				if ( count( $targets ) === 1 ) {
					self::tally( $job, 'skipped' );
				}
				continue;
			}
			$new = self::compute( $target, $spec );
			if ( null === $new ) {
				self::tally( $job, 'skipped' );
				continue;
			}
			$result = Product_Editor::update_product(
				$target,
				array( $field => $new ),
				array(
					'batch_id' => $job['batch_id'],
					'context'  => 'bulk',
				)
			);
			$field_result = $result['results'][ $field ] ?? array();
			if ( ! empty( $field_result['ok'] ) ) {
				self::tally( $job, empty( $field_result['unchanged'] ) ? 'updated' : 'skipped' );
			} else {
				$message = $field_result['error'] ?? ( $result['error'] ?? __( 'Unknown error.', 'ajsb-woo-bulk-product-editor' ) );
				self::tally( $job, 'failed', sprintf( '#%d %s: %s', $target->get_id(), wp_strip_all_tags( $target->get_name() ), $message ) );
			}
		}
	}

	/**
	 * New value for a product under an operation, or null to skip.
	 *
	 * @param WC_Product          $product Product.
	 * @param array<string,mixed> $spec    Spec.
	 * @return mixed|null
	 */
	public static function compute( WC_Product $product, array $spec ) {
		$field   = $spec['field'];
		$mode    = $spec['mode'];
		$value   = $spec['value'];
		$type    = Product_Editor::columns()[ $field ]['type'];
		$current = Product_Editor::get_value( $product, $field );

		switch ( $mode ) {
			case 'set':
				$new = $value;
				break;

			case 'clear':
				$new = 'image' === $field ? 0 : ( 'taxonomy' === $type ? array() : '' );
				break;

			case 'increase_pct':
			case 'decrease_pct':
			case 'increase_fixed':
			case 'decrease_fixed':
				if ( '' === (string) $current ) {
					return null; // Nothing to adjust.
				}
				$number = (float) $current;
				$amount = (float) $value;
				$number = match ( $mode ) {
					'increase_pct'   => $number * ( 1 + $amount / 100 ),
					'decrease_pct'   => $number * ( 1 - $amount / 100 ),
					'increase_fixed' => $number + $amount,
					'decrease_fixed' => $number - $amount,
				};
				$new = self::round( $field, $number );
				break;

			case 'regular_minus_pct':
				$regular = (string) $product->get_regular_price( 'edit' );
				if ( '' === $regular ) {
					return null;
				}
				$new = self::round( 'sale_price', (float) $regular * ( 1 - (float) $value / 100 ) );
				break;

			case 'append':
				$new = 'taxonomy' === $type
					? array_values( array_unique( array_merge( Security::int_list( $current ), Security::int_list( $value ) ) ) )
					: (string) $current . (string) $value;
				break;

			case 'prepend':
				$new = (string) $value . (string) $current;
				break;

			case 'remove':
				$new = array_values( array_diff( Security::int_list( $current ), Security::int_list( $value ) ) );
				break;

			case 'replace':
				$new = str_replace( $spec['find'], $spec['replace'], (string) $current );
				break;

			default:
				return null;
		}

		return Product_Editor::same( $current, $new ) ? null : $new;
	}

	/**
	 * Revert one history entry to its old value.
	 *
	 * @param int    $entry_id Entry ID.
	 * @param string $batch_id Batch ID for the revert's own history entries.
	 * @return array{status:string,message:string}
	 */
	public static function revert_entry( int $entry_id, string $batch_id ): array {
		$entry = History::get( $entry_id );
		if ( ! $entry || $entry['reverted'] ) {
			return array(
				'status'  => 'skipped',
				'message' => '',
			);
		}
		if ( ! Security::can_manage() && get_current_user_id() !== $entry['user_id'] ) {
			return array(
				'status'  => 'failed',
				'message' => __( 'Only store managers can revert changes made by other users.', 'ajsb-woo-bulk-product-editor' ),
			);
		}
		$label = sprintf( '#%d %s', $entry['product_id'], $entry['product'] );
		if ( '_created' === $entry['field'] ) {
			return array(
				'status'  => 'skipped',
				/* translators: %s: product */
				'message' => sprintf( __( '%s: created products are not deleted automatically.', 'ajsb-woo-bulk-product-editor' ), $label ),
			);
		}
		$product = wc_get_product( $entry['product_id'] );
		if ( ! $product ) {
			return array(
				'status'  => 'failed',
				/* translators: %s: product */
				'message' => sprintf( __( '%s no longer exists.', 'ajsb-woo-bulk-product-editor' ), $label ),
			);
		}
		if ( ! Product_Editor::same( Product_Editor::get_value( $product, $entry['field'] ), $entry['new'] ) ) {
			return array(
				'status'  => 'failed',
				/* translators: 1: product, 2: field label */
				'message' => sprintf( __( '%1$s: %2$s has changed again since, so it was left as it is.', 'ajsb-woo-bulk-product-editor' ), $label, $entry['field_label'] ),
			);
		}
		$result = Product_Editor::update_product(
			$product,
			array( $entry['field'] => $entry['old'] ),
			array(
				'batch_id' => $batch_id,
				'context'  => 'revert',
			)
		);
		$field_result = $result['results'][ $entry['field'] ] ?? array();
		if ( empty( $field_result['ok'] ) ) {
			return array(
				'status'  => 'failed',
				'message' => $label . ': ' . ( $field_result['error'] ?? ( $result['error'] ?? __( 'Unknown error.', 'ajsb-woo-bulk-product-editor' ) ) ),
			);
		}
		History::mark_reverted( $entry_id );
		return array(
			'status'  => 'updated',
			'message' => '',
		);
	}

	/**
	 * Public job status for the browser.
	 *
	 * @param array<string,mixed> $job Job.
	 * @return array<string,mixed>
	 */
	public static function status( array $job ): array {
		return array(
			'job_id'   => $job['id'],
			'batch_id' => $job['batch_id'],
			'total'    => (int) $job['total'],
			'offset'   => (int) $job['offset'],
			'updated'  => (int) $job['updated'],
			'skipped'  => (int) $job['skipped'],
			'failed'   => (int) $job['failed'],
			'errors'   => array_slice( $job['errors'], -200 ),
			'done'     => ! empty( $job['done'] ),
		);
	}

	/**
	 * Count an outcome on the job.
	 *
	 * @param array<string,mixed> $job     Job (updated in place).
	 * @param string              $status  updated|skipped|failed.
	 * @param string              $message Error message.
	 */
	private static function tally( array &$job, string $status, string $message = '' ): void {
		++$job[ $status ];
		if ( '' !== $message ) {
			$job['errors'][] = $message;
			if ( count( $job['errors'] ) > 200 ) {
				$job['errors'] = array_slice( $job['errors'], -200 );
			}
		}
	}

	/**
	 * Round a computed number for its field.
	 *
	 * @param string $field  Field.
	 * @param float  $number Number.
	 */
	private static function round( string $field, float $number ): string {
		if ( 'stock_quantity' === $field ) {
			return (string) (int) round( $number );
		}
		$number = max( 0, $number );
		if ( in_array( $field, array( 'regular_price', 'sale_price' ), true ) ) {
			return wc_format_decimal( $number, wc_get_price_decimals() );
		}
		return wc_format_decimal( $number, 4, true );
	}
}
