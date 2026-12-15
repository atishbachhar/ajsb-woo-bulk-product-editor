<?php
/**
 * CSV import: upload, column mapping, dry-run preview, batched processing, error report.
 *
 * @package AJSB_BPE
 */

namespace AJSB_BPE;

use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Importer.
 */
final class Import {

	public const PREVIEW_ROWS = 20;
	public const MAX_ERRORS   = 1000;

	/**
	 * Fields a CSV column can be mapped to.
	 *
	 * @return array<string,string>
	 */
	public static function fields(): array {
		$out = array(
			'id'   => __( 'ID (match only)', 'ajsb-woo-bulk-product-editor' ),
			'type' => __( 'Type (new products only)', 'ajsb-woo-bulk-product-editor' ),
		);
		foreach ( Product_Editor::columns() as $key => $col ) {
			if ( $col['editable'] ) {
				$out[ $key ] = $col['label'];
			}
		}
		return $out;
	}

	/**
	 * Store an uploaded CSV and read its header.
	 *
	 * @param array<string,mixed> $file Entry from $_FILES.
	 * @return array<string,mixed>
	 * @throws \InvalidArgumentException When the file is not usable.
	 */
	public static function upload( array $file ): array {
		if ( (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) !== UPLOAD_ERR_OK || empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			throw new \InvalidArgumentException( esc_html__( 'The file could not be uploaded.', 'ajsb-woo-bulk-product-editor' ) );
		}
		$ext = strtolower( pathinfo( (string) ( $file['name'] ?? '' ), PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'csv', 'txt' ), true ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Please upload a .csv file.', 'ajsb-woo-bulk-product-editor' ) );
		}
		if ( (int) $file['size'] > wp_max_upload_size() ) {
			throw new \InvalidArgumentException( esc_html__( 'The file is larger than the upload limit.', 'ajsb-woo-bulk-product-editor' ) );
		}

		$job  = Jobs::create( 'import', array() );
		$path = self::file( $job );

		// Let WordPress validate and move the upload, into the plugin's protected folder under the job's name.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$to_job_dir = static function ( array $dirs ) use ( $path ): array {
			$dirs['path']   = dirname( $path );
			$dirs['subdir'] = '';
			return $dirs;
		};
		add_filter( 'upload_dir', $to_job_dir );
		$moved = wp_handle_upload(
			$file,
			array(
				'test_form'                => false,
				'mimes'                    => array(
					'csv' => 'text/csv',
					'txt' => 'text/plain',
				),
				'unique_filename_callback' => static function () use ( $path ): string {
					return basename( $path );
				},
			)
		);
		remove_filter( 'upload_dir', $to_job_dir );

		if ( ! empty( $moved['error'] ) || empty( $moved['file'] ) || ! is_readable( $path ) ) {
			Jobs::delete( $job );
			throw new \InvalidArgumentException( esc_html__( 'The file could not be saved.', 'ajsb-woo-bulk-product-editor' ) );
		}

		$handle    = fopen( $path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$delimiter = self::detect_delimiter( (string) fgets( $handle ) );
		rewind( $handle );
		$bom = fread( $handle, 3 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		if ( "\xEF\xBB\xBF" !== $bom ) {
			rewind( $handle );
		}
		$headers = self::read_row( $handle, $delimiter );
		if ( ! $headers || ! array_filter( $headers, 'strlen' ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			self::cleanup( $job );
			throw new \InvalidArgumentException( esc_html__( 'The file has no header row.', 'ajsb-woo-bulk-product-editor' ) );
		}
		$data_start = ftell( $handle );
		$sample     = array();
		$total      = 0;
		while ( null !== ( $row = self::read_row( $handle, $delimiter ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			if ( ! array_filter( $row, 'strlen' ) ) {
				continue;
			}
			++$total;
			if ( count( $sample ) < 5 ) {
				$sample[] = $row;
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( 0 === $total ) {
			self::cleanup( $job );
			throw new \InvalidArgumentException( esc_html__( 'The file has no data rows.', 'ajsb-woo-bulk-product-editor' ) );
		}

		$job = array_merge(
			$job,
			array(
				'name'       => sanitize_file_name( (string) $file['name'] ),
				'delimiter'  => $delimiter,
				'headers'    => $headers,
				'data_start' => $data_start,
				'pos'        => $data_start,
				'line'       => 1,
				'total'      => $total,
				'offset'     => 0,
				'mapping'    => array(),
				'options'    => array(),
				'batch_id'   => wp_generate_uuid4(),
				'stats'      => array(
					'updated' => 0,
					'created' => 0,
					'skipped' => 0,
					'failed'  => 0,
				),
				'errors'     => array(),
				'images'     => array(),
			)
		);
		Jobs::save( $job );

		return array(
			'job_id'  => $job['id'],
			'name'    => $job['name'],
			'headers' => $headers,
			'sample'  => $sample,
			'total'   => $total,
			'mapping' => self::auto_map( $headers ),
		);
	}

	/**
	 * Save mapping and options on the job.
	 *
	 * @param array<string,mixed> $job     Job.
	 * @param mixed               $mapping Field per column index.
	 * @param mixed               $options Options.
	 * @return array<string,mixed>
	 * @throws \InvalidArgumentException When the mapping cannot work.
	 */
	public static function configure( array $job, $mapping, $options ): array {
		$fields  = self::fields();
		$mapping = is_array( $mapping ) ? $mapping : array();
		$clean   = array();
		foreach ( array_keys( $job['headers'] ) as $index ) {
			$field = isset( $mapping[ $index ] ) && is_string( $mapping[ $index ] ) ? $mapping[ $index ] : '';
			if ( '' === $field || ! isset( $fields[ $field ] ) ) {
				continue;
			}
			if ( in_array( $field, $clean, true ) ) {
				/* translators: %s: field label */
				throw new \InvalidArgumentException( esc_html( sprintf( __( '"%s" is mapped to more than one column.', 'ajsb-woo-bulk-product-editor' ), $fields[ $field ] ) ) );
			}
			$clean[ $index ] = $field;
		}

		$options = is_array( $options ) ? $options : array();
		$opts    = array(
			'match_by'        => in_array( $options['match_by'] ?? '', array( 'auto', 'id', 'sku' ), true ) ? $options['match_by'] : 'auto',
			'create_new'      => ! empty( $options['create_new'] ),
			'clear_empty'     => ! empty( $options['clear_empty'] ),
			'create_terms'    => ! empty( $options['create_terms'] ),
			'download_images' => ! empty( $options['download_images'] ),
		);

		$has_id  = in_array( 'id', $clean, true );
		$has_sku = in_array( 'sku', $clean, true );
		if ( ! $opts['create_new'] && ( ( 'id' === $opts['match_by'] && ! $has_id ) || ( 'sku' === $opts['match_by'] && ! $has_sku ) || ( 'auto' === $opts['match_by'] && ! $has_id && ! $has_sku ) ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Map an ID or SKU column so rows can be matched to existing products.', 'ajsb-woo-bulk-product-editor' ) );
		}
		if ( $opts['create_new'] && ! current_user_can( 'publish_products' ) && ! current_user_can( 'edit_products' ) ) {
			throw new \InvalidArgumentException( esc_html__( 'You are not allowed to create products.', 'ajsb-woo-bulk-product-editor' ) );
		}
		if ( count( array_diff( $clean, array( 'id' ) ) ) === 0 ) {
			throw new \InvalidArgumentException( esc_html__( 'Map at least one field to import.', 'ajsb-woo-bulk-product-editor' ) );
		}

		$job['mapping'] = $clean;
		$job['options'] = $opts;
		return $job;
	}

	/**
	 * Dry-run the first rows.
	 *
	 * @param array<string,mixed> $job Job.
	 * @return array<int,array<string,mixed>>
	 */
	public static function preview( array $job ): array {
		$handle = fopen( self::file( $job ), 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fseek( $handle, (int) $job['data_start'] );
		$out  = array();
		$line = 1;
		while ( count( $out ) < self::PREVIEW_ROWS && null !== ( $row = self::read_row( $handle, $job['delimiter'] ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			++$line;
			if ( ! array_filter( $row, 'strlen' ) ) {
				continue;
			}
			$out[] = array( 'line' => $line ) + self::process_row( $row, $job, true );
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $out;
	}

	/**
	 * Import the next batch of rows.
	 *
	 * @param array<string,mixed> $job Job.
	 * @return array<string,mixed>
	 */
	public static function process( array $job ): array {
		$size   = (int) Settings::get( 'batch_size' );
		$start  = microtime( true );
		$handle = fopen( self::file( $job ), 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fseek( $handle, (int) $job['pos'] );
		$done = 0;

		while ( $done < $size ) {
			$row = self::read_row( $handle, $job['delimiter'] );
			if ( null === $row ) {
				$job['offset'] = $job['total'];
				break;
			}
			++$job['line'];
			if ( ! array_filter( $row, 'strlen' ) ) {
				continue;
			}
			++$done;
			++$job['offset'];
			$result = self::process_row( $row, $job, false );
			++$job['stats'][ $result['status'] ];
			if ( $result['messages'] && count( $job['errors'] ) < self::MAX_ERRORS ) {
				$job['errors'][] = array(
					'line'    => $job['line'],
					'product' => $result['product'],
					'status'  => $result['status'],
					'message' => implode( ' ', $result['messages'] ),
				);
			}
			if ( microtime( true ) - $start > Jobs::time_budget() ) {
				break;
			}
		}
		$job['pos'] = ftell( $handle );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$job['done'] = $job['offset'] >= $job['total'];
		if ( $job['done'] ) {
			wp_delete_file( self::file( $job ) );
		}
		return $job;
	}

	/**
	 * Browser-facing status.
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
			'stats'    => $job['stats'],
			'errors'   => $job['errors'],
			'done'     => ! empty( $job['done'] ),
		);
	}

	/**
	 * Delete the job and its file.
	 *
	 * @param array<string,mixed> $job Job.
	 */
	public static function cleanup( array $job ): void {
		if ( is_file( self::file( $job ) ) ) {
			wp_delete_file( self::file( $job ) );
		}
		Jobs::delete( $job );
	}

	/**
	 * Import (or dry-run) one CSV row.
	 *
	 * @param string[]            $cells Cells.
	 * @param array<string,mixed> $job   Job (image cache updated in place).
	 * @param bool                $dry   Dry run.
	 * @return array{status:string,product:string,action:string,messages:string[],changes:array<int,array<string,string>>}
	 */
	private static function process_row( array $cells, array &$job, bool $dry ): array {
		$opts = $job['options'];
		$data = array();
		foreach ( $job['mapping'] as $index => $field ) {
			$value = self::unescape( trim( (string) ( $cells[ $index ] ?? '' ) ) );
			if ( '' === $value && ( ! $opts['clear_empty'] || in_array( $field, array( 'id', 'type', 'name' ), true ) ) ) {
				continue;
			}
			$data[ $field ] = $value;
		}

		$result = array(
			'status'   => 'skipped',
			'product'  => '',
			'action'   => '',
			'messages' => array(),
			'changes'  => array(),
		);

		$product = self::find( $data, $opts['match_by'] );
		$is_new  = false;
		if ( $product ) {
			$result['product'] = sprintf( '#%d %s', $product->get_id(), wp_strip_all_tags( $product->get_name() ) );
			$result['action']  = 'update';
		} else {
			if ( ! $opts['create_new'] ) {
				$result['messages'][] = __( 'No product matches this row\'s ID or SKU.', 'ajsb-woo-bulk-product-editor' );
				return $result;
			}
			$type = strtolower( $data['type'] ?? 'simple' );
			if ( ! array_key_exists( $type, wc_get_product_types() ) ) {
				$result['status']     = 'failed';
				/* translators: %s: product type */
				$result['messages'][] = sprintf( __( 'Unknown product type "%s".', 'ajsb-woo-bulk-product-editor' ), $type );
				return $result;
			}
			if ( empty( $data['name'] ) ) {
				$result['status']     = 'failed';
				$result['messages'][] = __( 'A name is required to create a product.', 'ajsb-woo-bulk-product-editor' );
				return $result;
			}
			$class   = \WC_Product_Factory::get_classname_from_product_type( $type );
			$product = class_exists( $class ) ? new $class() : new \WC_Product_Simple();
			if ( ! isset( $data['status'] ) ) {
				$product->set_status( 'draft' );
			}
			$is_new            = true;
			$result['product'] = $data['name'];
			$result['action']  = 'create';
		}
		unset( $data['id'], $data['type'] );

		$fields = array();
		foreach ( $data as $field => $value ) {
			try {
				$notes = array();
				$conv  = self::convert( $field, $value, $product, $job, $dry, $notes );
				if ( null !== $conv ) {
					$fields[ $field ] = $conv;
				}
				foreach ( $notes as $note ) {
					$result['messages'][] = $note;
				}
			} catch ( \Exception $e ) {
				$result['messages'][] = self::label( $field ) . ': ' . Security::exception_text( $e );
			}
		}

		if ( ! $fields && ! $is_new ) {
			$result['status'] = $result['messages'] ? 'failed' : 'skipped';
			return $result;
		}

		$saved = Product_Editor::update_product(
			$product,
			$fields,
			array(
				'batch_id' => $job['batch_id'],
				'context'  => 'import',
				'dry_run'  => $dry,
			)
		);
		if ( ! empty( $saved['error'] ) ) {
			$result['status']     = 'failed';
			$result['messages'][] = $saved['error'];
			return $result;
		}

		$changed = false;
		foreach ( $saved['results'] as $field => $field_result ) {
			if ( empty( $field_result['ok'] ) ) {
				$result['messages'][] = self::label( $field ) . ': ' . $field_result['error'];
			} elseif ( empty( $field_result['unchanged'] ) ) {
				$changed             = true;
				$result['changes'][] = array(
					'field' => self::label( $field ),
					'old'   => Product_Editor::display_text( $field, $field_result['old'] ),
					'new'   => Product_Editor::display_text( $field, $field_result['new'] ),
				);
			}
		}

		if ( $is_new ) {
			$result['status'] = $dry || $saved['id'] ? 'created' : 'failed';
		} elseif ( $changed ) {
			$result['status'] = 'updated';
		} else {
			$result['status'] = $result['messages'] ? 'failed' : 'skipped';
		}
		return $result;
	}

	/**
	 * Find the product a row refers to.
	 *
	 * @param array<string,string> $data     Row data.
	 * @param string               $match_by auto|id|sku.
	 */
	private static function find( array $data, string $match_by ): ?WC_Product {
		if ( 'sku' !== $match_by && ! empty( $data['id'] ) && ctype_digit( $data['id'] ) ) {
			$product = wc_get_product( (int) $data['id'] );
			if ( $product && 'trash' !== $product->get_status( 'edit' ) ) {
				return $product;
			}
		}
		if ( 'id' !== $match_by && ! empty( $data['sku'] ) ) {
			$id = wc_get_product_id_by_sku( $data['sku'] );
			if ( $id ) {
				$product = wc_get_product( $id );
				return $product ? $product : null;
			}
		}
		return null;
	}

	/**
	 * CSV text to the raw value Product_Editor expects.
	 *
	 * @param string              $field   Field.
	 * @param string              $value   Cell.
	 * @param WC_Product          $product Product.
	 * @param array<string,mixed> $job     Job (image cache updated in place).
	 * @param bool                $dry     Dry run.
	 * @param string[]            $notes   Notes for the preview.
	 * @return mixed|null Null to leave the field unchanged.
	 * @throws \InvalidArgumentException When the value cannot be understood.
	 */
	private static function convert( string $field, string $value, WC_Product $product, array &$job, bool $dry, array &$notes ) {
		$col = Product_Editor::columns()[ $field ];
		switch ( $col['type'] ) {
			case 'checkbox':
				$v = strtolower( $value );
				if ( in_array( $v, array( '1', 'yes', 'true', 'y', 'on' ), true ) ) {
					return true;
				}
				if ( in_array( $v, array( '0', 'no', 'false', 'n', 'off', '' ), true ) ) {
					return false;
				}
				throw new \InvalidArgumentException( esc_html__( 'Use yes or no.', 'ajsb-woo-bulk-product-editor' ) );

			case 'select':
				return self::match_option( $field, $value, $col, $product->is_type( 'variation' ) );

			case 'taxonomy':
				return self::term_ids( $value, $col['taxonomy'], ! empty( $job['options']['create_terms'] ), $dry, $notes );

			case 'image':
				return self::image_id( $value, $product, $job, $dry, $notes );

			case 'attributes':
				return self::attributes( $value, $product );

			case 'date':
				if ( '' === $value || preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
					return $value;
				}
				$date = date_create( $value );
				if ( ! $date ) {
					throw new \InvalidArgumentException( esc_html__( 'Use the YYYY-MM-DD date format.', 'ajsb-woo-bulk-product-editor' ) );
				}
				return $date->format( 'Y-m-d' );
		}
		return $value;
	}

	/**
	 * Match a cell to a select option by key or label (and a few common spellings).
	 *
	 * @param string              $field        Field.
	 * @param string              $value        Cell.
	 * @param array<string,mixed> $col          Column.
	 * @param bool                $is_variation Variation.
	 * @throws \InvalidArgumentException When nothing matches.
	 */
	private static function match_option( string $field, string $value, array $col, bool $is_variation ): string {
		$v       = strtolower( trim( $value ) );
		$aliases = array(
			'status'       => $is_variation
				? array(
					'1'        => 'publish',
					'yes'      => 'publish',
					'enabled'  => 'publish',
					'0'        => 'private',
					'-1'       => 'private',
					'no'       => 'private',
					'disabled' => 'private',
				)
				: array(
					'1'         => 'publish',
					'yes'       => 'publish',
					'published' => 'publish',
					'0'         => 'draft',
					'-1'        => 'draft',
					'no'        => 'draft',
				),
			'stock_status' => array(
				'1'            => 'instock',
				'yes'          => 'instock',
				'in stock'     => 'instock',
				'0'            => 'outofstock',
				'no'           => 'outofstock',
				'out of stock' => 'outofstock',
				'backorder'    => 'onbackorder',
				'backorders'   => 'onbackorder',
				'on backorder' => 'onbackorder',
			),
			'tax_class'    => array( 'standard' => '' ),
		);
		if ( isset( $aliases[ $field ][ $v ] ) ) {
			return $aliases[ $field ][ $v ];
		}
		$options = $is_variation && isset( $col['variation_options'] ) ? $col['variation_options'] : $col['options'];
		foreach ( $options as $key => $label ) {
			if ( strtolower( (string) $key ) === $v || strtolower( html_entity_decode( (string) $label, ENT_QUOTES, 'UTF-8' ) ) === $v ) {
				return (string) $key;
			}
		}
		if ( 'shipping_class' === $field ) {
			$term = get_term_by( 'slug', sanitize_title( $value ), 'product_shipping_class' );
			if ( $term ) {
				return (string) $term->term_id;
			}
		}
		/* translators: %s: value */
		throw new \InvalidArgumentException( esc_html( sprintf( __( '"%s" is not one of the allowed values.', 'ajsb-woo-bulk-product-editor' ), $value ) ) );
	}

	/**
	 * "Clothing > Shirts | Sale" to term IDs, creating terms when allowed.
	 *
	 * @param string   $value    Cell.
	 * @param string   $taxonomy Taxonomy.
	 * @param bool     $create   Create missing terms.
	 * @param bool     $dry      Dry run.
	 * @param string[] $notes    Notes.
	 * @return int[]|null Null in a dry run when terms would be created.
	 * @throws \InvalidArgumentException When a term is missing and may not be created.
	 */
	private static function term_ids( string $value, string $taxonomy, bool $create, bool $dry, array &$notes ): ?array {
		static $cache = array();
		if ( '' === trim( $value ) ) {
			return array();
		}
		$items = str_contains( $value, '|' ) ? explode( '|', $value ) : explode( ',', $value );
		$ids   = array();
		foreach ( $items as $item ) {
			$item = trim( $item );
			if ( '' === $item ) {
				continue;
			}
			if ( ctype_digit( $item ) && get_term( (int) $item, $taxonomy ) instanceof \WP_Term ) {
				$ids[] = (int) $item;
				continue;
			}
			$key = $taxonomy . '|' . strtolower( $item );
			if ( isset( $cache[ $key ] ) ) {
				$ids[] = $cache[ $key ];
				continue;
			}
			$parent = 0;
			foreach ( array_map( 'trim', explode( '>', $item ) ) as $name ) {
				$found = term_exists( $name, $taxonomy, $parent );
				if ( ! $found && 0 === $parent ) {
					$found = term_exists( $name, $taxonomy );
				}
				if ( $found ) {
					$parent = (int) ( is_array( $found ) ? $found['term_id'] : $found );
					continue;
				}
				if ( ! $create ) {
					/* translators: %s: term name */
					throw new \InvalidArgumentException( esc_html( sprintf( __( '"%s" does not exist (enable "Create missing categories and tags").', 'ajsb-woo-bulk-product-editor' ), $name ) ) );
				}
				$tax = get_taxonomy( $taxonomy );
				if ( ! $tax || ! current_user_can( $tax->cap->edit_terms ) ) {
					throw new \InvalidArgumentException( esc_html__( 'You are not allowed to create terms.', 'ajsb-woo-bulk-product-editor' ) );
				}
				if ( $dry ) {
					/* translators: %s: term name */
					$notes[] = sprintf( __( '"%s" will be created.', 'ajsb-woo-bulk-product-editor' ), $name );
					$parent  = -1;
					break;
				}
				$inserted = wp_insert_term( $name, $taxonomy, array( 'parent' => $parent ) );
				if ( is_wp_error( $inserted ) ) {
					throw new \InvalidArgumentException( esc_html( $inserted->get_error_message() ) );
				}
				$parent = (int) $inserted['term_id'];
			}
			if ( $parent > 0 ) {
				$cache[ $key ] = $parent;
				$ids[]         = $parent;
			}
		}
		if ( $dry && $notes ) {
			return null; // Terms still to be created: show the note, not a misleading "cleared" change.
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Image cell (attachment ID, media library URL, or external URL when downloading is on).
	 *
	 * @param string              $value   Cell.
	 * @param WC_Product          $product Product.
	 * @param array<string,mixed> $job     Job.
	 * @param bool                $dry     Dry run.
	 * @param string[]            $notes   Notes.
	 * @return int|null
	 * @throws \InvalidArgumentException When the image cannot be found or downloaded.
	 */
	private static function image_id( string $value, WC_Product $product, array &$job, bool $dry, array &$notes ): ?int {
		$value = trim( explode( ',', $value )[0] );
		if ( '' === $value ) {
			return 0;
		}
		if ( ctype_digit( $value ) ) {
			return (int) $value;
		}
		$url = esc_url_raw( $value );
		if ( ! wp_http_validate_url( $url ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Not a valid image URL or attachment ID.', 'ajsb-woo-bulk-product-editor' ) );
		}
		$found = attachment_url_to_postid( $url );
		if ( $found ) {
			return $found;
		}
		if ( isset( $job['images'][ $url ] ) ) {
			return (int) $job['images'][ $url ];
		}
		if ( empty( $job['options']['download_images'] ) ) {
			throw new \InvalidArgumentException( esc_html__( 'The image is not in the media library (enable "Download images from URLs").', 'ajsb-woo-bulk-product-editor' ) );
		}
		if ( ! current_user_can( 'upload_files' ) ) {
			throw new \InvalidArgumentException( esc_html__( 'You are not allowed to upload files.', 'ajsb-woo-bulk-product-editor' ) );
		}
		if ( $dry ) {
			$notes[] = __( 'The image will be downloaded.', 'ajsb-woo-bulk-product-editor' );
			return null;
		}
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$id = media_sideload_image( $url, $product->get_id(), null, 'id' );
		if ( is_wp_error( $id ) ) {
			throw new \InvalidArgumentException( esc_html( $id->get_error_message() ) );
		}
		$job['images'][ $url ] = (int) $id;
		return (int) $id;
	}

	/**
	 * "Color: Red | Size: Large" to variation attribute values.
	 *
	 * @param string     $value   Cell.
	 * @param WC_Product $product Variation.
	 * @return array<string,string>
	 * @throws \InvalidArgumentException When not a variation or an attribute is unknown.
	 */
	private static function attributes( string $value, WC_Product $product ): array {
		if ( ! $product->is_type( 'variation' ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Attributes can only be imported for variations.', 'ajsb-woo-bulk-product-editor' ) );
		}
		$parent = wc_get_product( $product->get_parent_id() );
		$defs   = $parent ? Variation_Editor::attribute_definitions( $parent ) : array();
		$out    = array();
		foreach ( array_filter( array_map( 'trim', explode( '|', $value ) ) ) as $pair ) {
			$parts = array_map( 'trim', explode( ':', $pair, 2 ) );
			if ( count( $parts ) !== 2 ) {
				continue;
			}
			list( $name, $option ) = $parts;
			$def                   = null;
			foreach ( $defs as $candidate ) {
				if ( strtolower( $candidate['label'] ) === strtolower( $name ) || $candidate['key'] === sanitize_title( $name ) || $candidate['key'] === 'pa_' . sanitize_title( $name ) ) {
					$def = $candidate;
				}
			}
			if ( ! $def ) {
				/* translators: %s: attribute name */
				throw new \InvalidArgumentException( esc_html( sprintf( __( 'Unknown attribute "%s".', 'ajsb-woo-bulk-product-editor' ), $name ) ) );
			}
			$match = '*' === $option ? '' : $option;
			foreach ( $def['options'] as $candidate ) {
				if ( strtolower( $candidate['label'] ) === strtolower( $option ) || $candidate['value'] === $option ) {
					$match = $candidate['value'];
				}
			}
			$out[ $def['key'] ] = $match;
		}
		return $out;
	}

	/**
	 * Suggest a field for each header.
	 *
	 * @param string[] $headers Headers.
	 * @return array<int,string>
	 */
	public static function auto_map( array $headers ): array {
		$norm    = static fn( $s ) => preg_replace( '/[^a-z0-9]/', '', strtolower( remove_accents( (string) $s ) ) );
		$aliases = array(
			'id'                 => array( 'id', 'productid', 'postid' ),
			'type'               => array( 'type', 'producttype' ),
			'sku'                => array( 'sku', 'productsku' ),
			'name'               => array( 'name', 'title', 'productname', 'producttitle' ),
			'regular_price'      => array( 'regularprice', 'price' ),
			'sale_price'         => array( 'saleprice' ),
			'sale_from'          => array( 'salestart', 'saledatefrom', 'datesalepricebegins', 'salestartdate', 'salefrom' ),
			'sale_to'            => array( 'saleend', 'saledateto', 'datesalepriceends', 'saleenddate', 'saleto' ),
			'stock_status'       => array( 'stockstatus', 'instock' ),
			'stock_quantity'     => array( 'stock', 'stockqty', 'stockquantity', 'qty', 'quantity' ),
			'manage_stock'       => array( 'managestock' ),
			'categories'         => array( 'categories', 'category', 'productcategories' ),
			'tags'               => array( 'tags', 'tag', 'producttags' ),
			'brand'              => array( 'brand', 'brands' ),
			'status'             => array( 'status', 'productstatus', 'published' ),
			'featured'           => array( 'featured', 'isfeatured' ),
			'catalog_visibility' => array( 'visibility', 'catalogvisibility', 'visibilityincatalog' ),
			'shipping_class'     => array( 'shippingclass' ),
			'tax_status'         => array( 'taxstatus' ),
			'tax_class'          => array( 'taxclass' ),
			'short_description'  => array( 'shortdescription', 'excerpt' ),
			'description'        => array( 'description', 'content', 'longdescription' ),
			'image'              => array( 'image', 'images', 'imageurl', 'featuredimage', 'mainimage' ),
			'attributes'         => array( 'attributes', 'variationattributes' ),
		);
		$fields = self::fields();
		foreach ( Product_Editor::columns() as $key => $col ) {
			$aliases[ $key ][] = $norm( $col['label'] );
		}
		$out  = array();
		$used = array();
		foreach ( $headers as $index => $header ) {
			$h          = $norm( $header );
			$out[ $index ] = '';
			foreach ( $aliases as $field => $names ) {
				$prefix_match = in_array( $field, array( 'weight', 'length', 'width', 'height' ), true ) && str_starts_with( $h, $field );
				if ( isset( $fields[ $field ] ) && ! isset( $used[ $field ] ) && ( in_array( $h, $names, true ) || $prefix_match ) ) {
					$out[ $index ]  = $field;
					$used[ $field ] = true;
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Read one CSV row (null at end of file), converting non-UTF-8 text.
	 *
	 * @param resource $handle    File handle.
	 * @param string   $delimiter Delimiter.
	 * @return string[]|null
	 */
	private static function read_row( $handle, string $delimiter ): ?array {
		$row = fgetcsv( $handle, 0, $delimiter, '"', '' );
		if ( false === $row || null === $row ) {
			return null;
		}
		foreach ( $row as $i => $cell ) {
			$cell = (string) $cell;
			if ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $cell, 'UTF-8' ) ) {
				$cell = mb_convert_encoding( $cell, 'UTF-8', 'Windows-1252' );
			}
			$row[ $i ] = $cell;
		}
		return $row;
	}

	/**
	 * Pick the delimiter that appears most in the header line.
	 *
	 * @param string $line First line.
	 */
	private static function detect_delimiter( string $line ): string {
		$best  = ',';
		$count = 0;
		foreach ( array( ',', ';', "\t", '|' ) as $delimiter ) {
			$n = substr_count( $line, $delimiter );
			if ( $n > $count ) {
				$best  = $delimiter;
				$count = $n;
			}
		}
		return $best;
	}

	/**
	 * Undo the formula guard the exporter adds ("'=..." back to "=...").
	 *
	 * @param string $value Cell.
	 */
	private static function unescape( string $value ): string {
		if ( strlen( $value ) > 1 && "'" === $value[0] && in_array( $value[1], array( '=', '+', '@', '-' ), true ) ) {
			return substr( $value, 1 );
		}
		return $value;
	}

	/**
	 * Label of a field.
	 *
	 * @param string $field Field.
	 */
	private static function label( string $field ): string {
		return self::fields()[ $field ] ?? $field;
	}

	/**
	 * Path of the job's uploaded file.
	 *
	 * @param array<string,mixed> $job Job.
	 */
	private static function file( array $job ): string {
		return Jobs::path( 'import-' . $job['id'] . '.csv' );
	}
}
