<?php
/**
 * CSV export, written in batches to a protected file and then downloaded.
 *
 * @package AJSB_BPE
 */

namespace AJSB_BPE;

use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Exporter.
 */
final class Export {

	/** Separator between several terms in one cell. */
	public const LIST_SEPARATOR = ' | ';

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'admin_post_ajsb_bpe_export_download', array( self::class, 'download' ) );
	}

	/**
	 * Start an export job and write the header row.
	 *
	 * @param int[]    $ids        Product IDs.
	 * @param string[] $columns    Requested columns.
	 * @param bool     $variations Include variations of variable products.
	 * @return array<string,mixed>
	 */
	public static function start( array $ids, array $columns, bool $variations ): array {
		$all     = Product_Editor::columns();
		$columns = array_values( array_diff( Security::key_list( $columns, array_keys( $all ) ), array( 'id', 'type' ) ) );
		if ( ! $columns ) {
			$columns = array( 'name', 'sku', 'regular_price', 'sale_price', 'stock_quantity' );
		}

		$job = Jobs::create(
			'export',
			array(
				'columns'    => $columns,
				'variations' => $variations && Settings::get( 'variation_editing' ),
				'total'      => count( $ids ),
				'offset'     => 0,
				'rows'       => 0,
			)
		);
		Jobs::put_ids( $job['id'], $ids );

		$header = array( __( 'ID', 'ajsb-woo-bulk-product-editor' ), __( 'Parent ID', 'ajsb-woo-bulk-product-editor' ), __( 'Type', 'ajsb-woo-bulk-product-editor' ) );
		foreach ( $columns as $key ) {
			$header[] = $all[ $key ]['label'];
		}
		$handle = fopen( self::file( $job ), 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $handle, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- UTF-8 BOM so Excel reads accents.
		fputcsv( $handle, $header, ',', '"', '' );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return $job;
	}

	/**
	 * Append the next batch of rows.
	 *
	 * @param array<string,mixed> $job Job.
	 * @return array<string,mixed>
	 */
	public static function process( array $job ): array {
		$size   = max( 25, (int) Settings::get( 'batch_size' ) * 4 );
		$start  = microtime( true );
		$ids    = Jobs::slice_ids( $job['id'], (int) $job['offset'], $size );
		$handle = fopen( self::file( $job ), 'a' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		_prime_post_caches( $ids, true, true );
		foreach ( $ids as $id ) {
			++$job['offset'];
			$product = wc_get_product( $id );
			if ( ! $product || ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			fputcsv( $handle, self::row( $product, $job['columns'] ), ',', '"', '' );
			++$job['rows'];
			if ( $job['variations'] && $product->is_type( 'variable' ) ) {
				$children = array_map( 'intval', $product->get_children() );
				_prime_post_caches( $children, true, true );
				foreach ( $children as $child_id ) {
					$variation = wc_get_product( $child_id );
					if ( $variation ) {
						fputcsv( $handle, self::row( $variation, $job['columns'] ), ',', '"', '' );
						++$job['rows'];
					}
				}
			}
			if ( microtime( true ) - $start > Jobs::time_budget() ) {
				break;
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( ! $ids ) {
			$job['offset'] = $job['total'];
		}
		$job['done'] = $job['offset'] >= $job['total'];
		return $job;
	}

	/**
	 * Browser-facing status, with a download link when finished.
	 *
	 * @param array<string,mixed> $job Job.
	 * @return array<string,mixed>
	 */
	public static function status( array $job ): array {
		$status = array(
			'job_id' => $job['id'],
			'total'  => (int) $job['total'],
			'offset' => (int) $job['offset'],
			'rows'   => (int) $job['rows'],
			'done'   => ! empty( $job['done'] ),
		);
		if ( $status['done'] ) {
			$status['download_url'] = wp_nonce_url(
				add_query_arg(
					array(
						'action' => 'ajsb_bpe_export_download',
						'job'    => $job['id'],
					),
					admin_url( 'admin-post.php' )
				),
				'ajsb_bpe_download_' . $job['id']
			);
		}
		return $status;
	}

	/**
	 * Stream the finished file and delete it.
	 */
	public static function download(): void {
		$job_id = isset( $_GET['job'] ) ? sanitize_key( wp_unslash( $_GET['job'] ) ) : '';
		check_admin_referer( 'ajsb_bpe_download_' . $job_id );
		if ( ! Security::can_use() ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'ajsb-woo-bulk-product-editor' ), 403 );
		}
		$job = Jobs::get( $job_id, 'export' );
		if ( ! $job || empty( $job['done'] ) || ! is_file( self::file( $job ) ) ) {
			wp_die( esc_html__( 'This export has expired. Please run it again.', 'ajsb-woo-bulk-product-editor' ), 404 );
		}
		$file = self::file( $job );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="products-' . gmdate( 'Y-m-d-His' ) . '.csv"' );
		header( 'Content-Length: ' . filesize( $file ) );
		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		wp_delete_file( $file );
		Jobs::delete( $job );
		exit;
	}

	/**
	 * One CSV row.
	 *
	 * @param WC_Product $product Product.
	 * @param string[]   $columns Columns.
	 * @return string[]
	 */
	private static function row( WC_Product $product, array $columns ): array {
		$row = array(
			(string) $product->get_id(),
			$product->get_parent_id() ? (string) $product->get_parent_id() : '',
			$product->get_type(),
		);
		foreach ( $columns as $field ) {
			$row[] = self::safe( self::cell( $product, $field ) );
		}
		return $row;
	}

	/**
	 * A field as CSV text (the same format the importer reads).
	 *
	 * @param WC_Product $product Product.
	 * @param string     $field   Field.
	 */
	public static function cell( WC_Product $product, string $field ): string {
		$col = Product_Editor::columns()[ $field ];
		$raw = Product_Editor::get_value( $product, $field );

		switch ( $col['type'] ) {
			case 'image':
				return $raw ? (string) wp_get_attachment_url( (int) $raw ) : '';
			case 'checkbox':
				return $raw ? 'yes' : 'no';
			case 'taxonomy':
				$paths = array();
				foreach ( Security::int_list( $raw ) as $term_id ) {
					$paths[] = self::term_path( $term_id, $col['taxonomy'] );
				}
				return implode( self::LIST_SEPARATOR, array_filter( $paths ) );
			case 'attributes':
				if ( ! is_array( $raw ) ) {
					return (string) $raw;
				}
				$parent = wc_get_product( $product->get_parent_id() );
				$defs   = $parent ? Variation_Editor::attribute_definitions( $parent ) : array();
				$parts  = array();
				foreach ( $raw as $key => $value ) {
					$label = $defs[ $key ]['label'] ?? wc_attribute_label( (string) $key );
					foreach ( $defs[ $key ]['options'] ?? array() as $option ) {
						if ( $option['value'] === $value ) {
							$value = $option['label'];
						}
					}
					$parts[] = $label . ': ' . ( '' === $value ? '*' : $value );
				}
				return implode( self::LIST_SEPARATOR, $parts );
		}
		if ( 'shipping_class' === $field ) {
			$term = $raw ? get_term( (int) $raw, 'product_shipping_class' ) : null;
			return $term instanceof \WP_Term ? $term->slug : '';
		}
		return is_scalar( $raw ) ? (string) $raw : '';
	}

	/**
	 * "Parent > Child" path of a term.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function term_path( int $term_id, string $taxonomy ): string {
		$names = array();
		foreach ( array_reverse( get_ancestors( $term_id, $taxonomy, 'taxonomy' ) ) as $ancestor ) {
			$term = get_term( $ancestor, $taxonomy );
			if ( $term instanceof \WP_Term ) {
				$names[] = $term->name;
			}
		}
		$term = get_term( $term_id, $taxonomy );
		if ( ! $term instanceof \WP_Term ) {
			return '';
		}
		$names[] = $term->name;
		return html_entity_decode( implode( ' > ', $names ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Stop spreadsheet apps from running cell content as a formula.
	 *
	 * @param string $value Cell.
	 */
	private static function safe( string $value ): string {
		if ( '' !== $value && in_array( $value[0], array( '=', '+', '@', "\t", "\r" ), true ) ) {
			return "'" . $value;
		}
		if ( '' !== $value && '-' === $value[0] && ! is_numeric( $value ) ) {
			return "'" . $value;
		}
		return $value;
	}

	/**
	 * Path of the job's CSV file.
	 *
	 * @param array<string,mixed> $job Job.
	 */
	private static function file( array $job ): string {
		return Jobs::path( 'export-' . $job['id'] . '.csv' );
	}
}
