<?php
/**
 * Field definitions, validation and the single write path for product changes.
 *
 * Every change (inline edit, bulk operation, import, revert, REST) goes through
 * Product_Editor::update_product(), which uses the WooCommerce CRUD API only.
 *
 * @package AJSB_BPE
 */

namespace AJSB_BPE;

use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Product field layer.
 */
final class Product_Editor {

	/**
	 * Column definitions cache.
	 *
	 * @var array<string,array<string,mixed>>|null
	 */
	private static ?array $columns = null;

	/**
	 * Taxonomy used for brands, if any brand plugin (or WooCommerce Brands) is active.
	 */
	public static function brand_taxonomy(): string {
		$candidates = (array) apply_filters( 'ajsb_bpe_brand_taxonomies', array( 'product_brand', 'pwb-brand', 'yith_product_brand', 'berocket_brand' ) );
		foreach ( $candidates as $taxonomy ) {
			if ( is_string( $taxonomy ) && taxonomy_exists( $taxonomy ) ) {
				return $taxonomy;
			}
		}
		return '';
	}

	/**
	 * All columns the editor knows, in default order.
	 *
	 * Keys: label, type, editable, sort, width, variation (applies to variation rows),
	 * options / variation_options (select), taxonomy (taxonomy type).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function columns(): array {
		if ( null !== self::$columns ) {
			return self::$columns;
		}

		$weight_unit = get_option( 'woocommerce_weight_unit', 'kg' );
		$dim_unit    = get_option( 'woocommerce_dimension_unit', 'cm' );

		$statuses = array(
			'publish' => __( 'Published', 'ajsb-woo-bulk-product-editor' ),
			'draft'   => __( 'Draft', 'ajsb-woo-bulk-product-editor' ),
			'pending' => __( 'Pending review', 'ajsb-woo-bulk-product-editor' ),
			'private' => __( 'Private', 'ajsb-woo-bulk-product-editor' ),
		);

		$tax_classes = array( '' => __( 'Standard', 'ajsb-woo-bulk-product-editor' ) );
		$slugs       = \WC_Tax::get_tax_class_slugs();
		$names       = \WC_Tax::get_tax_classes();
		if ( count( $slugs ) === count( $names ) ) {
			$tax_classes += array_combine( $slugs, $names );
		}

		$shipping_classes = array( 0 => __( 'No shipping class', 'ajsb-woo-bulk-product-editor' ) );
		$terms            = get_terms(
			array(
				'taxonomy'   => 'product_shipping_class',
				'hide_empty' => false,
			)
		);
		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				$shipping_classes[ (int) $term->term_id ] = $term->name;
			}
		}

		$cols = array(
			'id'                 => array(
				'label'     => __( 'ID', 'ajsb-woo-bulk-product-editor' ),
				'type'      => 'readonly',
				'editable'  => false,
				'sort'      => 'id',
				'width'     => 70,
				'variation' => true,
			),
			'image'              => array(
				'label'     => __( 'Image', 'ajsb-woo-bulk-product-editor' ),
				'type'      => 'image',
				'width'     => 64,
				'variation' => true,
			),
			'name'               => array(
				'label'     => __( 'Name', 'ajsb-woo-bulk-product-editor' ),
				'type'      => 'text',
				'sort'      => 'title',
				'width'     => 280,
				'variation' => false,
			),
			'sku'                => array(
				'label'     => __( 'SKU', 'ajsb-woo-bulk-product-editor' ),
				'type'      => 'text',
				'sort'      => 'sku',
				'width'     => 140,
				'variation' => true,
			),
			'type'               => array(
				'label'     => __( 'Type', 'ajsb-woo-bulk-product-editor' ),
				'type'      => 'readonly',
				'editable'  => false,
				'width'     => 110,
				'variation' => true,
				'options'   => wc_get_product_types() + array( 'variation' => __( 'Variation', 'ajsb-woo-bulk-product-editor' ) ),
			),
			'regular_price'      => array(
				'label'     => __( 'Regular price', 'ajsb-woo-bulk-product-editor' ),
				'type'      => 'price',
				'sort'      => 'price',
				'width'     => 110,
				'variation' => true,
			),
			'sale_price'         => array(
				'label'     => __( 'Sale price', 'ajsb-woo-bulk-product-editor' ),
				'type'      => 'price',
				'width'     => 110,
				'variation' => true,
			),
			'sale_from'          => array(
				'label'     => __( 'Sale start', 'ajsb-woo-bulk-product-editor' ),
				'type'      => 'date',
				'width'     => 130,
				'variation' => true,
			),
			'sale_to'            => array(
				'label'     => __( 'Sale end', 'ajsb-woo-bulk-product-editor' ),
				'type'      => 'date',
				'width'     => 130,
				'variation' => true,
			),
			'stock_status'       => array(
				'label'     => __( 'Stock status', 'ajsb-woo-bulk-product-editor' ),
				'type'      => 'select',
				'width'     => 125,
				'variation' => true,
				'options'   => wc_get_product_stock_status_options(),
			),
			'stock_quantity'     => array(
				'label'     => __( 'Stock qty', 'ajsb-woo-bulk-product-editor' ),
				'type'      => 'int',
				'sort'      => 'stock',
				'width'     => 95,
				'variation' => true,
			),
			'manage_stock'       => array(
				'label'     => __( 'Manage stock', 'ajsb-woo-bulk-product-editor' ),
				'type'      => 'checkbox',
				'width'     => 105,
				'variation' => true,
			),
			'weight'             => array(
				/* translators: %s: weight unit */
				'label'     => sprintf( __( 'Weight (%s)', 'ajsb-woo-bulk-product-editor' ), $weight_unit ),
				'type'      => 'decimal',
				'width'     => 100,
				'variation' => true,
			),
			'length'             => array(
				/* translators: %s: dimension unit */
				'label'     => sprintf( __( 'Length (%s)', 'ajsb-woo-bulk-product-editor' ), $dim_unit ),
				'type'      => 'decimal',
				'width'     => 100,
				'variation' => true,
			),
			'width'              => array(
				/* translators: %s: dimension unit */
				'label'     => sprintf( __( 'Width (%s)', 'ajsb-woo-bulk-product-editor' ), $dim_unit ),
				'type'      => 'decimal',
				'width'     => 100,
				'variation' => true,
			),
			'height'             => array(
				/* translators: %s: dimension unit */
				'label'     => sprintf( __( 'Height (%s)', 'ajsb-woo-bulk-product-editor' ), $dim_unit ),
				'type'      => 'decimal',
				'width'     => 100,
				'variation' => true,
			),
			'categories'         => array(
				'label'     => __( 'Categories', 'ajsb-woo-bulk-product-editor' ),
				'type'      => 'taxonomy',
				'taxonomy'  => 'product_cat',
				'width'     => 200,
				'variation' => false,
			),
			'tags'               => array(
				'label'     => __( 'Tags', 'ajsb-woo-bulk-product-editor' ),
				'type'      => 'taxonomy',
				'taxonomy'  => 'product_tag',
				'width'     => 180,
				'variation' => false,
			),
		);

		$brand = self::brand_taxonomy();
		if ( $brand ) {
			$cols['brand'] = array(
				'label'     => __( 'Brand', 'ajsb-woo-bulk-product-editor' ),
				'type'      => 'taxonomy',
				'taxonomy'  => $brand,
				'width'     => 160,
				'variation' => false,
			);
		}

		$cols += array(
			'status'             => array(
				'label'             => __( 'Status', 'ajsb-woo-bulk-product-editor' ),
				'type'              => 'select',
				'width'             => 120,
				'variation'         => true,
				'options'           => $statuses,
				'variation_options' => array(
					'publish' => __( 'Enabled', 'ajsb-woo-bulk-product-editor' ),
					'private' => __( 'Disabled', 'ajsb-woo-bulk-product-editor' ),
				),
			),
			'featured'           => array(
				'label'     => __( 'Featured', 'ajsb-woo-bulk-product-editor' ),
				'type'      => 'checkbox',
				'width'     => 90,
				'variation' => false,
			),
			'catalog_visibility' => array(
				'label'     => __( 'Catalog visibility', 'ajsb-woo-bulk-product-editor' ),
				'type'      => 'select',
				'width'     => 150,
				'variation' => false,
				'options'   => wc_get_product_visibility_options(),
			),
			'shipping_class'     => array(
				'label'             => __( 'Shipping class', 'ajsb-woo-bulk-product-editor' ),
				'type'              => 'select',
				'width'             => 140,
				'variation'         => true,
				'options'           => $shipping_classes,
				'variation_options' => array( 0 => __( 'Same as parent', 'ajsb-woo-bulk-product-editor' ) ) + array_slice( $shipping_classes, 1, null, true ),
			),
			'tax_status'         => array(
				'label'     => __( 'Tax status', 'ajsb-woo-bulk-product-editor' ),
				'type'      => 'select',
				'width'     => 120,
				'variation' => false,
				'options'   => array(
					'taxable'  => __( 'Taxable', 'ajsb-woo-bulk-product-editor' ),
					'shipping' => __( 'Shipping only', 'ajsb-woo-bulk-product-editor' ),
					'none'     => __( 'None', 'ajsb-woo-bulk-product-editor' ),
				),
			),
			'tax_class'          => array(
				'label'             => __( 'Tax class', 'ajsb-woo-bulk-product-editor' ),
				'type'              => 'select',
				'width'             => 130,
				'variation'         => true,
				'options'           => $tax_classes,
				'variation_options' => array( 'parent' => __( 'Same as parent', 'ajsb-woo-bulk-product-editor' ) ) + $tax_classes,
			),
			'short_description'  => array(
				'label'     => __( 'Short description', 'ajsb-woo-bulk-product-editor' ),
				'type'      => 'richtext',
				'width'     => 220,
				'variation' => false,
			),
			'description'        => array(
				'label'     => __( 'Description', 'ajsb-woo-bulk-product-editor' ),
				'type'      => 'richtext',
				'width'     => 240,
				'variation' => true,
			),
			'attributes'         => array(
				'label'     => __( 'Attributes', 'ajsb-woo-bulk-product-editor' ),
				'type'      => 'attributes',
				'width'     => 200,
				'variation' => true,
			),
			'date'               => array(
				'label'     => __( 'Created', 'ajsb-woo-bulk-product-editor' ),
				'type'      => 'readonly',
				'editable'  => false,
				'sort'      => 'date',
				'width'     => 140,
				'variation' => true,
			),
		);

		foreach ( $cols as $key => $col ) {
			$cols[ $key ] += array(
				'editable' => true,
				'sort'     => '',
			);
		}

		self::$columns = (array) apply_filters( 'ajsb_bpe_columns', $cols );
		return self::$columns;
	}

	/**
	 * Fields that cannot be edited on this product (by type).
	 *
	 * @param WC_Product $product Product.
	 * @return string[]
	 */
	public static function locked_fields( WC_Product $product ): array {
		$locked = array( 'id', 'type', 'date' );
		if ( $product->is_type( 'variation' ) ) {
			$locked = array_merge( $locked, array( 'name', 'categories', 'tags', 'brand', 'featured', 'catalog_visibility', 'short_description', 'tax_status' ) );
		} else {
			// Parent attributes are defined on the product screen; only variation values are edited here.
			$locked[] = 'attributes';
		}
		if ( $product->is_type( 'variable' ) ) {
			$locked = array_merge( $locked, array( 'regular_price', 'sale_price', 'sale_from', 'sale_to', 'stock_status' ) );
		}
		if ( $product->is_type( 'grouped' ) ) {
			$locked = array_merge( $locked, array( 'regular_price', 'sale_price', 'sale_from', 'sale_to', 'stock_status', 'stock_quantity', 'manage_stock', 'weight', 'length', 'width', 'height', 'shipping_class', 'tax_status', 'tax_class' ) );
		}
		if ( $product->is_type( 'external' ) ) {
			$locked = array_merge( $locked, array( 'stock_status', 'stock_quantity', 'manage_stock', 'weight', 'length', 'width', 'height', 'shipping_class' ) );
		}
		return array_values( array_unique( (array) apply_filters( 'ajsb_bpe_locked_fields', $locked, $product ) ) );
	}

	/**
	 * Read a field in its raw, editable form (the same shape set_value() accepts).
	 *
	 * @param WC_Product $product Product.
	 * @param string     $field   Field key.
	 * @return mixed
	 */
	public static function get_value( WC_Product $product, string $field ) {
		switch ( $field ) {
			case 'id':
				return $product->get_id();
			case 'image':
				return (int) $product->get_image_id( 'edit' );
			case 'name':
				return $product->get_name( 'edit' );
			case 'sku':
				return (string) $product->get_sku( 'edit' );
			case 'type':
				return $product->get_type();
			case 'regular_price':
				return (string) $product->get_regular_price( 'edit' );
			case 'sale_price':
				return (string) $product->get_sale_price( 'edit' );
			case 'sale_from':
				$date = $product->get_date_on_sale_from( 'edit' );
				return $date ? $date->date( 'Y-m-d' ) : '';
			case 'sale_to':
				$date = $product->get_date_on_sale_to( 'edit' );
				return $date ? $date->date( 'Y-m-d' ) : '';
			case 'stock_status':
				return (string) $product->get_stock_status( 'edit' );
			case 'stock_quantity':
				$qty = $product->get_stock_quantity( 'edit' );
				return null === $qty || '' === $qty ? '' : (string) wc_stock_amount( $qty );
			case 'manage_stock':
				return true === $product->get_manage_stock( 'edit' );
			case 'weight':
				return (string) $product->get_weight( 'edit' );
			case 'length':
				return (string) $product->get_length( 'edit' );
			case 'width':
				return (string) $product->get_width( 'edit' );
			case 'height':
				return (string) $product->get_height( 'edit' );
			case 'categories':
				return array_map( 'intval', $product->get_category_ids( 'edit' ) );
			case 'tags':
				return array_map( 'intval', $product->get_tag_ids( 'edit' ) );
			case 'brand':
				$taxonomy = self::brand_taxonomy();
				if ( ! $taxonomy || ! $product->get_id() ) {
					return array();
				}
				$terms = get_the_terms( $product->get_id(), $taxonomy );
				return is_array( $terms ) ? array_map( static fn( $t ) => (int) $t->term_id, $terms ) : array();
			case 'status':
				return (string) $product->get_status( 'edit' );
			case 'featured':
				return (bool) $product->get_featured( 'edit' );
			case 'catalog_visibility':
				return (string) $product->get_catalog_visibility( 'edit' );
			case 'shipping_class':
				return (int) $product->get_shipping_class_id( 'edit' );
			case 'tax_status':
				return (string) $product->get_tax_status( 'edit' );
			case 'tax_class':
				return (string) $product->get_tax_class( 'edit' );
			case 'short_description':
				return (string) $product->get_short_description( 'edit' );
			case 'description':
				return (string) $product->get_description( 'edit' );
			case 'attributes':
				if ( $product->is_type( 'variation' ) ) {
					return (array) $product->get_attributes( 'edit' );
				}
				return self::attribute_summary( $product );
			case 'date':
				$date = $product->get_date_created( 'edit' );
				return $date ? $date->date( 'Y-m-d H:i' ) : '';
		}
		return apply_filters( 'ajsb_bpe_get_value', null, $product, $field );
	}

	/**
	 * Validate and set one field on the product object (not saved yet).
	 *
	 * @param WC_Product            $product  Product.
	 * @param string                $field    Field key.
	 * @param mixed                 $value    Raw value.
	 * @param array<int,callable>   $deferred Callbacks to run after save (receive the product ID).
	 * @throws \InvalidArgumentException When the value is invalid.
	 * @throws \WC_Data_Exception        From WooCommerce setters (e.g. duplicate SKU).
	 */
	public static function set_value( WC_Product $product, string $field, $value, array &$deferred ): void {
		$col          = self::columns()[ $field ];
		$label        = $col['label'];
		$is_variation = $product->is_type( 'variation' );

		switch ( $field ) {
			case 'name':
				$name = trim( wp_strip_all_tags( self::scalar( $value, $label ) ) );
				if ( '' === $name ) {
					throw new \InvalidArgumentException( esc_html__( 'Product name cannot be empty.', 'ajsb-woo-bulk-product-editor' ) );
				}
				$product->set_name( $name );
				return;

			case 'sku':
				$product->set_sku( wc_clean( self::scalar( $value, $label ) ) );
				return;

			case 'regular_price':
				$product->set_regular_price( self::decimal( $value, $label ) );
				return;

			case 'sale_price':
				$product->set_sale_price( self::decimal( $value, $label ) );
				return;

			case 'sale_from':
				$date = self::date( $value, $label );
				$product->set_date_on_sale_from( '' === $date ? '' : $date . ' 00:00:00' );
				return;

			case 'sale_to':
				$date = self::date( $value, $label );
				$product->set_date_on_sale_to( '' === $date ? '' : $date . ' 23:59:59' );
				return;

			case 'stock_status':
				$status = self::option( $value, $col, $label, $is_variation );
				if ( $product->get_manage_stock( 'edit' ) && $status !== $product->get_stock_status( 'edit' ) ) {
					throw new \InvalidArgumentException( esc_html__( 'Stock status follows the stock quantity while "Manage stock" is on. Change the quantity, or turn stock management off first.', 'ajsb-woo-bulk-product-editor' ) );
				}
				$product->set_stock_status( $status );
				return;

			case 'stock_quantity':
				$qty = self::integer( $value, $label );
				if ( '' !== $qty && ! $product->get_manage_stock( 'edit' ) ) {
					$product->set_manage_stock( true );
				}
				$product->set_stock_quantity( $qty );
				return;

			case 'manage_stock':
				$product->set_manage_stock( Security::bool( $value ) );
				return;

			case 'weight':
				$product->set_weight( self::decimal( $value, $label ) );
				return;

			case 'length':
				$product->set_length( self::decimal( $value, $label ) );
				return;

			case 'width':
				$product->set_width( self::decimal( $value, $label ) );
				return;

			case 'height':
				$product->set_height( self::decimal( $value, $label ) );
				return;

			case 'categories':
				$product->set_category_ids( self::term_ids( $value, 'product_cat', $label ) );
				return;

			case 'tags':
				$product->set_tag_ids( self::term_ids( $value, 'product_tag', $label ) );
				return;

			case 'brand':
				$taxonomy   = self::brand_taxonomy();
				$ids        = self::term_ids( $value, $taxonomy, $label );
				$deferred[] = static function ( int $id ) use ( $ids, $taxonomy ) {
					wp_set_object_terms( $id, $ids, $taxonomy );
				};
				return;

			case 'status':
				$status = self::option( $value, $col, $label, $is_variation );
				if ( $is_variation && ! in_array( $status, array( 'publish', 'private' ), true ) ) {
					throw new \InvalidArgumentException( esc_html__( 'A variation can only be enabled or disabled.', 'ajsb-woo-bulk-product-editor' ) );
				}
				if ( ! $is_variation && 'publish' === $status && 'publish' !== $product->get_status( 'edit' ) && ! current_user_can( 'publish_products' ) ) {
					throw new \InvalidArgumentException( esc_html__( 'You are not allowed to publish products.', 'ajsb-woo-bulk-product-editor' ) );
				}
				$product->set_status( $status );
				return;

			case 'featured':
				$product->set_featured( Security::bool( $value ) );
				return;

			case 'catalog_visibility':
				$product->set_catalog_visibility( self::option( $value, $col, $label, false ) );
				return;

			case 'shipping_class':
				$product->set_shipping_class_id( (int) self::option( $value, $col, $label, $is_variation ) );
				return;

			case 'tax_status':
				$product->set_tax_status( self::option( $value, $col, $label, false ) );
				return;

			case 'tax_class':
				$product->set_tax_class( self::option( $value, $col, $label, $is_variation ) );
				return;

			case 'short_description':
				$product->set_short_description( self::html( $value, $label ) );
				return;

			case 'description':
				$product->set_description( self::html( $value, $label ) );
				return;

			case 'image':
				$image_id = is_array( $value ) ? (int) ( $value['id'] ?? 0 ) : absint( $value );
				if ( $image_id && ! wp_attachment_is_image( $image_id ) ) {
					throw new \InvalidArgumentException( esc_html__( 'The selected file is not an image.', 'ajsb-woo-bulk-product-editor' ) );
				}
				$product->set_image_id( $image_id ? $image_id : '' );
				return;

			case 'attributes':
				self::set_variation_attributes( $product, $value );
				return;
		}

		if ( ! has_action( 'ajsb_bpe_set_value' ) ) {
			throw new \InvalidArgumentException( esc_html__( 'This field cannot be edited.', 'ajsb-woo-bulk-product-editor' ) );
		}
		do_action_ref_array( 'ajsb_bpe_set_value', array( $product, $field, $value, &$deferred ) );
	}

	/**
	 * Apply changes to one product and save it through WooCommerce.
	 *
	 * @param WC_Product          $product Product (may be new and unsaved).
	 * @param array<string,mixed> $fields  field => raw value.
	 * @param array<string,mixed> $ctx     batch_id, context, expected_modified, dry_run.
	 * @return array<string,mixed> ok, id, conflict, error, results[field] => {ok, error, old, new, unchanged}.
	 */
	public static function update_product( WC_Product $product, array $fields, array $ctx = array() ): array {
		$id      = (int) $product->get_id();
		$is_new  = 0 === $id;
		$dry_run = ! empty( $ctx['dry_run'] );
		$out     = array(
			'ok'      => true,
			'id'      => $id,
			'results' => array(),
		);

		$allowed = $is_new ? ( Security::can_use() && current_user_can( 'edit_products' ) ) : Security::can_edit_product( $id );
		if ( ! $allowed ) {
			return array_merge(
				$out,
				array(
					'ok'    => false,
					'error' => __( 'You are not allowed to edit this product.', 'ajsb-woo-bulk-product-editor' ),
				)
			);
		}

		if ( ! $is_new && ! empty( $ctx['expected_modified'] ) ) {
			$modified = $product->get_date_modified( 'edit' );
			if ( $modified && $modified->getTimestamp() > (int) $ctx['expected_modified'] ) {
				return array_merge(
					$out,
					array(
						'ok'       => false,
						'conflict' => true,
						'error'    => __( 'Someone else changed this product after you loaded it. The row has been refreshed; please re-apply your change.', 'ajsb-woo-bulk-product-editor' ),
					)
				);
			}
		}

		$columns  = self::columns();
		$locked   = self::locked_fields( $product );
		$deferred = array();
		$applied  = array(); // field => old value.

		foreach ( $fields as $field => $value ) {
			$field = (string) $field;
			if ( ! isset( $columns[ $field ] ) || empty( $columns[ $field ]['editable'] ) ) {
				$out['results'][ $field ] = array(
					'ok'    => false,
					'error' => __( 'This field cannot be edited.', 'ajsb-woo-bulk-product-editor' ),
				);
				continue;
			}
			if ( in_array( $field, $locked, true ) ) {
				$out['results'][ $field ] = array(
					'ok'    => false,
					/* translators: %s: field label */
					'error' => sprintf( __( '%s cannot be edited for this product type.', 'ajsb-woo-bulk-product-editor' ), $columns[ $field ]['label'] ),
				);
				continue;
			}
			$old = self::get_value( $product, $field );
			try {
				self::set_value( $product, $field, $value, $deferred );
				$applied[ $field ] = $old;
			} catch ( \Exception $e ) {
				$out['results'][ $field ] = array(
					'ok'    => false,
					'error' => Security::exception_text( $e ),
				);
			}
		}

		self::cross_validate( $product, $applied, $deferred, $out['results'] );

		if ( ! $applied && ! $is_new ) {
			$out['ok'] = false;
			return $out;
		}

		if ( ! $dry_run ) {
			try {
				$product->save();
			} catch ( \Exception $e ) {
				foreach ( array_keys( $applied ) as $field ) {
					$out['results'][ $field ] = array(
						'ok'    => false,
						'error' => Security::exception_text( $e ),
					);
				}
				$out['ok'] = false;
				return $out;
			}
			$id        = (int) $product->get_id();
			$out['id'] = $id;
			foreach ( $deferred as $callback ) {
				$callback( $id );
			}
			if ( $deferred ) {
				clean_post_cache( $id );
			}
		}

		$batch   = (string) ( $ctx['batch_id'] ?? '' );
		$context = (string) ( $ctx['context'] ?? 'inline' );
		$parent  = (int) $product->get_parent_id();

		if ( $is_new && ! $dry_run ) {
			History::log(
				array(
					'batch_id'   => $batch,
					'context'    => $context,
					'product_id' => $id,
					'parent_id'  => $parent,
					'field'      => '_created',
					'old'        => null,
					'new'        => $product->get_name( 'edit' ),
				)
			);
		}

		foreach ( $applied as $field => $old ) {
			$new       = self::get_value( $product, $field );
			$unchanged = self::same( $old, $new );
			$out['results'][ $field ] = array(
				'ok'        => true,
				'old'       => $old,
				'new'       => $new,
				'unchanged' => $unchanged,
			);
			if ( ! $unchanged && ! $is_new && ! $dry_run ) {
				History::log(
					array(
						'batch_id'   => $batch,
						'context'    => $context,
						'product_id' => $id,
						'parent_id'  => $parent,
						'field'      => $field,
						'old'        => $old,
						'new'        => $new,
					)
				);
			}
		}

		foreach ( $out['results'] as $result ) {
			if ( empty( $result['ok'] ) ) {
				$out['ok'] = false;
			}
		}
		if ( ! $dry_run ) {
			Product_Query::flush_insights();
		}
		return $out;
	}

	/**
	 * Rules that involve more than one field: sale below regular, sale dates in order.
	 *
	 * @param WC_Product                        $product  Product.
	 * @param array<string,mixed>               $applied  Applied fields (field => old value); updated in place.
	 * @param array<int,callable>               $deferred Deferred callbacks.
	 * @param array<string,array<string,mixed>> $results  Results; updated in place.
	 */
	private static function cross_validate( WC_Product $product, array &$applied, array &$deferred, array &$results ): void {
		$rules = array();

		if ( isset( $applied['sale_price'] ) || isset( $applied['regular_price'] ) ) {
			$regular = (string) $product->get_regular_price( 'edit' );
			$sale    = (string) $product->get_sale_price( 'edit' );
			if ( '' !== $sale && ( '' === $regular || (float) $sale >= (float) $regular ) ) {
				$rules[] = array(
					array( 'sale_price', 'regular_price' ),
					__( 'Sale price must be lower than the regular price.', 'ajsb-woo-bulk-product-editor' ),
				);
			}
		}
		if ( isset( $applied['sale_from'] ) || isset( $applied['sale_to'] ) ) {
			$from = $product->get_date_on_sale_from( 'edit' );
			$to   = $product->get_date_on_sale_to( 'edit' );
			if ( $from && $to && $from->getTimestamp() > $to->getTimestamp() ) {
				$rules[] = array(
					array( 'sale_from', 'sale_to' ),
					__( 'The sale start date must be before the end date.', 'ajsb-woo-bulk-product-editor' ),
				);
			}
		}

		foreach ( $rules as list( $fields, $message ) ) {
			foreach ( $fields as $field ) {
				if ( ! array_key_exists( $field, $applied ) ) {
					continue;
				}
				try {
					self::set_value( $product, $field, $applied[ $field ], $deferred ); // Restore the old value.
				} catch ( \Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- old value was valid before.
				}
				unset( $applied[ $field ] );
				$results[ $field ] = array(
					'ok'    => false,
					'error' => $message,
				);
			}
		}
	}

	/**
	 * Human-readable text for a raw value (history and messages).
	 *
	 * @param string $field Field key.
	 * @param mixed  $raw   Raw value.
	 */
	public static function display_text( string $field, $raw ): string {
		if ( '_created' === $field ) {
			return is_scalar( $raw ) ? (string) $raw : '';
		}
		$col = self::columns()[ $field ] ?? null;
		if ( null === $raw || '' === $raw || array() === $raw ) {
			return '';
		}
		if ( ! $col ) {
			return is_scalar( $raw ) ? (string) $raw : (string) wp_json_encode( $raw );
		}
		switch ( $col['type'] ) {
			case 'checkbox':
				return $raw ? __( 'Yes', 'ajsb-woo-bulk-product-editor' ) : __( 'No', 'ajsb-woo-bulk-product-editor' );
			case 'select':
				$options = $col['options'] + ( $col['variation_options'] ?? array() );
				return is_scalar( $raw ) && isset( $options[ $raw ] ) ? (string) $options[ $raw ] : ( is_scalar( $raw ) ? (string) $raw : '' );
			case 'taxonomy':
				$names = array();
				foreach ( Security::int_list( $raw ) as $term_id ) {
					$term    = get_term( $term_id, $col['taxonomy'] );
					$names[] = $term instanceof \WP_Term ? $term->name : '#' . $term_id;
				}
				return implode( ', ', $names );
			case 'image':
				$image_id = is_array( $raw ) ? (int) ( $raw['id'] ?? 0 ) : (int) $raw;
				return $image_id ? sprintf( '%s (#%d)', get_the_title( $image_id ), $image_id ) : '';
			case 'attributes':
				if ( ! is_array( $raw ) ) {
					return (string) $raw;
				}
				$parts = array();
				foreach ( $raw as $key => $val ) {
					$parts[] = wc_attribute_label( (string) $key ) . ': ' . ( '' === $val ? __( 'Any', 'ajsb-woo-bulk-product-editor' ) : $val );
				}
				return implode( ', ', $parts );
			case 'richtext':
				return wp_trim_words( wp_strip_all_tags( (string) $raw ), 20 );
		}
		return is_scalar( $raw ) ? (string) $raw : (string) wp_json_encode( $raw );
	}

	/**
	 * Compare two raw values (order-insensitive for term lists).
	 *
	 * @param mixed $a First.
	 * @param mixed $b Second.
	 */
	public static function same( $a, $b ): bool {
		if ( is_array( $a ) && is_array( $b ) && array_is_list( $a ) && array_is_list( $b ) ) {
			sort( $a );
			sort( $b );
		}
		if ( is_array( $a ) || is_array( $b ) ) {
			return wp_json_encode( $a ) === wp_json_encode( $b );
		}
		if ( is_bool( $a ) || is_bool( $b ) ) {
			return (bool) $a === (bool) $b;
		}
		return (string) $a === (string) $b;
	}

	/**
	 * Attribute summary for a parent product ("Color: Red, Blue; Size: S, M").
	 *
	 * @param WC_Product $product Product.
	 */
	private static function attribute_summary( WC_Product $product ): string {
		$parts = array();
		foreach ( $product->get_attributes( 'edit' ) as $attribute ) {
			if ( ! $attribute instanceof \WC_Product_Attribute ) {
				continue;
			}
			$values = $attribute->is_taxonomy()
				? wc_get_product_terms( $product->get_id(), $attribute->get_name(), array( 'fields' => 'names' ) )
				: $attribute->get_options();
			$parts[] = wc_attribute_label( $attribute->get_name(), $product ) . ': ' . implode( ', ', (array) $values );
		}
		return implode( '; ', $parts );
	}

	/**
	 * Set variation attribute values, checked against the parent's options.
	 *
	 * @param WC_Product $variation Variation.
	 * @param mixed      $value     attribute key => option value.
	 * @throws \InvalidArgumentException When a value is not allowed.
	 */
	private static function set_variation_attributes( WC_Product $variation, $value ): void {
		if ( ! is_array( $value ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Invalid attribute values.', 'ajsb-woo-bulk-product-editor' ) );
		}
		$parent = wc_get_product( $variation->get_parent_id() );
		if ( ! $parent ) {
			throw new \InvalidArgumentException( esc_html__( 'The parent product no longer exists.', 'ajsb-woo-bulk-product-editor' ) );
		}
		$definitions = Variation_Editor::attribute_definitions( $parent );
		$current     = (array) $variation->get_attributes( 'edit' );
		foreach ( $value as $key => $option ) {
			$key = (string) $key;
			if ( ! isset( $definitions[ $key ] ) ) {
				/* translators: %s: attribute name */
				throw new \InvalidArgumentException( esc_html( sprintf( __( 'Unknown attribute "%s".', 'ajsb-woo-bulk-product-editor' ), $key ) ) );
			}
			$option  = is_scalar( $option ) ? (string) $option : '';
			$allowed = array_column( $definitions[ $key ]['options'], 'value' );
			if ( '' !== $option && ! in_array( $option, $allowed, true ) ) {
				/* translators: 1: value, 2: attribute label */
				throw new \InvalidArgumentException( esc_html( sprintf( __( '"%1$s" is not a valid option for %2$s.', 'ajsb-woo-bulk-product-editor' ), $option, $definitions[ $key ]['label'] ) ) );
			}
			$current[ $key ] = $option;
		}
		$variation->set_attributes( $current );
	}

	/**
	 * Reject arrays/objects where a single value is expected.
	 *
	 * @param mixed  $value Value.
	 * @param string $label Field label.
	 * @throws \InvalidArgumentException When not scalar.
	 */
	private static function scalar( $value, string $label ): string {
		if ( null === $value ) {
			return '';
		}
		if ( ! is_scalar( $value ) ) {
			/* translators: %s: field label */
			throw new \InvalidArgumentException( esc_html( sprintf( __( 'Invalid value for %s.', 'ajsb-woo-bulk-product-editor' ), $label ) ) );
		}
		return (string) $value;
	}

	/**
	 * Non-negative decimal or empty string.
	 *
	 * @param mixed  $value Value.
	 * @param string $label Field label.
	 * @throws \InvalidArgumentException When invalid.
	 */
	private static function decimal( $value, string $label ): string {
		$value = trim( self::scalar( $value, $label ) );
		if ( '' === $value ) {
			return '';
		}
		$normal = str_replace( ',', '.', $value );
		if ( ! preg_match( '/^(?:\d+(?:\.\d*)?|\.\d+)$/', $normal ) ) {
			/* translators: %s: field label */
			throw new \InvalidArgumentException( esc_html( sprintf( __( '%s must be a number of 0 or more.', 'ajsb-woo-bulk-product-editor' ), $label ) ) );
		}
		return wc_format_decimal( $normal );
	}

	/**
	 * Whole number (may be negative) or empty string.
	 *
	 * @param mixed  $value Value.
	 * @param string $label Field label.
	 * @throws \InvalidArgumentException When invalid.
	 */
	private static function integer( $value, string $label ): string {
		$value = trim( self::scalar( $value, $label ) );
		if ( '' === $value ) {
			return '';
		}
		if ( ! preg_match( '/^-?\d+$/', $value ) ) {
			/* translators: %s: field label */
			throw new \InvalidArgumentException( esc_html( sprintf( __( '%s must be a whole number.', 'ajsb-woo-bulk-product-editor' ), $label ) ) );
		}
		return $value;
	}

	/**
	 * Date in Y-m-d or empty string.
	 *
	 * @param mixed  $value Value.
	 * @param string $label Field label.
	 * @throws \InvalidArgumentException When invalid.
	 */
	private static function date( $value, string $label ): string {
		$value = trim( self::scalar( $value, $label ) );
		if ( '' === $value ) {
			return '';
		}
		$date = \DateTime::createFromFormat( '!Y-m-d', $value );
		if ( ! $date || $date->format( 'Y-m-d' ) !== $value ) {
			/* translators: %s: field label */
			throw new \InvalidArgumentException( esc_html( sprintf( __( '%s must be a date in YYYY-MM-DD format.', 'ajsb-woo-bulk-product-editor' ), $label ) ) );
		}
		return $value;
	}

	/**
	 * One of the column's options.
	 *
	 * @param mixed               $value        Value.
	 * @param array<string,mixed> $col          Column definition.
	 * @param string              $label        Field label.
	 * @param bool                $is_variation Use variation options when defined.
	 * @throws \InvalidArgumentException When not an option.
	 */
	private static function option( $value, array $col, string $label, bool $is_variation ): string {
		$value   = self::scalar( $value, $label );
		$options = $is_variation && isset( $col['variation_options'] ) ? $col['variation_options'] : $col['options'];
		if ( ! array_key_exists( $value, $options ) ) {
			/* translators: %s: field label */
			throw new \InvalidArgumentException( esc_html( sprintf( __( 'Invalid value for %s.', 'ajsb-woo-bulk-product-editor' ), $label ) ) );
		}
		return $value;
	}

	/**
	 * Validated term IDs.
	 *
	 * @param mixed  $value    IDs, or objects with an id.
	 * @param string $taxonomy Taxonomy.
	 * @param string $label    Field label.
	 * @return int[]
	 * @throws \InvalidArgumentException When a term is unknown or not assignable.
	 */
	private static function term_ids( $value, string $taxonomy, string $label ): array {
		$tax = get_taxonomy( $taxonomy );
		if ( ! $tax || ! current_user_can( $tax->cap->assign_terms ) ) {
			/* translators: %s: field label */
			throw new \InvalidArgumentException( esc_html( sprintf( __( 'You are not allowed to assign %s.', 'ajsb-woo-bulk-product-editor' ), $label ) ) );
		}
		$ids = Security::int_list( $value );
		foreach ( $ids as $term_id ) {
			$term = get_term( $term_id, $taxonomy );
			if ( ! $term instanceof \WP_Term ) {
				/* translators: 1: term ID, 2: field label */
				throw new \InvalidArgumentException( esc_html( sprintf( __( 'Term #%1$d does not exist in %2$s.', 'ajsb-woo-bulk-product-editor' ), $term_id, $label ) ) );
			}
		}
		return $ids;
	}

	/**
	 * HTML content, filtered unless the user may post unfiltered HTML.
	 *
	 * @param mixed  $value Value.
	 * @param string $label Field label.
	 */
	private static function html( $value, string $label ): string {
		$value = self::scalar( $value, $label );
		return current_user_can( 'unfiltered_html' ) ? $value : wp_kses_post( $value );
	}
}
