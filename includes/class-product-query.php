<?php
/**
 * Server-side product listing: filters, search, sorting, pagination and row formatting.
 *
 * @package AJSB_BPE
 */

namespace AJSB_BPE;

use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Builds WP_Query requests for the grid, bulk jobs and exports.
 */
final class Product_Query {

	/** Sort keys the grid may request. */
	public const ORDERBY = array( 'id', 'title', 'price', 'stock', 'date', 'sku' );

	/** Product statuses listed when no status filter is set. */
	public const STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future' );

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_filter( 'posts_clauses', array( self::class, 'clauses' ), 10, 2 );
	}

	/**
	 * Normalise filters from the browser into a known shape.
	 *
	 * @param mixed $raw Raw filters.
	 * @return array<string,mixed>
	 */
	public static function sanitize_filters( $raw ): array {
		$f   = is_array( $raw ) ? $raw : array();
		$txt = static fn( $key ) => isset( $f[ $key ] ) && is_scalar( $f[ $key ] ) ? trim( sanitize_text_field( (string) $f[ $key ] ) ) : '';
		$num = static function ( $key ) use ( $f ) {
			$v = isset( $f[ $key ] ) && is_scalar( $f[ $key ] ) ? str_replace( ',', '.', trim( (string) $f[ $key ] ) ) : '';
			return is_numeric( $v ) ? (float) $v : '';
		};

		return array(
			'search'       => $txt( 'search' ),
			'name'         => $txt( 'name' ),
			'sku'          => $txt( 'sku' ),
			'ids'          => Security::int_list( $f['ids'] ?? array() ),
			'type'         => Security::key_list( $f['type'] ?? array(), array_keys( wc_get_product_types() ) ),
			'category'     => Security::int_list( $f['category'] ?? array() ),
			'tag'          => Security::int_list( $f['tag'] ?? array() ),
			'brand'        => Security::int_list( $f['brand'] ?? array() ),
			'regular_min'  => $num( 'regular_min' ),
			'regular_max'  => $num( 'regular_max' ),
			'sale_min'     => $num( 'sale_min' ),
			'sale_max'     => $num( 'sale_max' ),
			'stock_status' => Security::key_list( $f['stock_status'] ?? array(), array_keys( wc_get_product_stock_status_options() ) ),
			'stock_min'    => $num( 'stock_min' ),
			'stock_max'    => $num( 'stock_max' ),
			'status'       => Security::key_list( $f['status'] ?? array(), self::STATUSES ),
			'featured'     => Security::key_list( $f['featured'] ?? '', array( 'yes', 'no' ) )[0] ?? '',
			'sale'         => Security::key_list( $f['sale'] ?? '', array( 'with', 'without' ) )[0] ?? '',
			'missing'      => Security::key_list( $f['missing'] ?? array(), array( 'image', 'sku', 'description', 'short_description', 'price', 'category' ) ),
			'duplicates'   => Security::key_list( $f['duplicates'] ?? '', array( 'sku', 'name' ) )[0] ?? '',
		);
	}

	/**
	 * WP_Query arguments for a filter set.
	 *
	 * @param array<string,mixed> $f        Sanitised filters.
	 * @param string              $orderby  Sort key.
	 * @param string              $order    asc|desc.
	 * @param int                 $per_page Page size (-1 for all).
	 * @param int                 $page     Page number.
	 * @return array<string,mixed>
	 */
	public static function query_args( array $f, string $orderby = 'id', string $order = 'desc', int $per_page = 50, int $page = 1 ): array {
		$orderby = in_array( $orderby, self::ORDERBY, true ) ? $orderby : 'id';
		$order   = 'asc' === strtolower( $order ) ? 'ASC' : 'DESC';

		$args = array(
			'post_type'              => 'product',
			'post_status'            => $f['status'] ? $f['status'] : self::STATUSES,
			'fields'                 => 'ids',
			'posts_per_page'         => $per_page,
			'paged'                  => max( 1, $page ),
			'ignore_sticky_posts'    => true,
			'suppress_filters'       => false,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'orderby'                => array(
				'id'    => 'ID',
				'title' => 'title',
				'date'  => 'date',
			)[ $orderby ] ?? 'ID',
			'order'                  => $order,
			'ajsb_bpe_filters'        => $f,
			'ajsb_bpe_orderby'        => $orderby,
		);

		if ( $f['ids'] ) {
			$args['post__in'] = $f['ids'];
		}

		$tax = array();
		if ( $f['type'] ) {
			$tax[] = array(
				'taxonomy' => 'product_type',
				'field'    => 'slug',
				'terms'    => $f['type'],
			);
		}
		foreach ( array(
			'category' => 'product_cat',
			'tag'      => 'product_tag',
			'brand'    => Product_Editor::brand_taxonomy(),
		) as $key => $taxonomy ) {
			if ( $f[ $key ] && $taxonomy ) {
				$tax[] = array(
					'taxonomy'         => $taxonomy,
					'field'            => 'term_id',
					'terms'            => $f[ $key ],
					'include_children' => true,
				);
			}
		}
		if ( $f['featured'] ) {
			$tax[] = array(
				'taxonomy' => 'product_visibility',
				'field'    => 'name',
				'terms'    => array( 'featured' ),
				'operator' => 'yes' === $f['featured'] ? 'IN' : 'NOT IN',
			);
		}
		if ( in_array( 'category', $f['missing'], true ) ) {
			$tax[] = array(
				'taxonomy' => 'product_cat',
				'operator' => 'NOT EXISTS',
			);
		}
		if ( $tax ) {
			$args['tax_query'] = array_merge( array( 'relation' => 'AND' ), $tax ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		}

		$meta = array();
		foreach ( array(
			'regular' => '_regular_price',
			'sale'    => '_sale_price',
			'stock'   => '_stock',
		) as $prefix => $meta_key ) {
			$min = $f[ $prefix . '_min' ];
			$max = $f[ $prefix . '_max' ];
			if ( '' === $min && '' === $max ) {
				continue;
			}
			$clause = array(
				'key'  => $meta_key,
				'type' => 'DECIMAL(20,6)',
			);
			if ( '' !== $min && '' !== $max ) {
				$clause += array(
					'value'   => array( $min, $max ),
					'compare' => 'BETWEEN',
				);
			} elseif ( '' !== $min ) {
				$clause += array(
					'value'   => $min,
					'compare' => '>=',
				);
			} else {
				$clause += array(
					'value'   => $max,
					'compare' => '<=',
				);
			}
			$meta[] = $clause;
		}
		foreach ( array(
			'image' => '_thumbnail_id',
			'sku'   => '_sku',
			'price' => '_price',
		) as $missing => $meta_key ) {
			if ( in_array( $missing, $f['missing'], true ) ) {
				$meta[] = array(
					'relation' => 'OR',
					array(
						'key'     => $meta_key,
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => $meta_key,
						'value'   => array( '', '0' ),
						'compare' => 'IN',
					),
				);
			}
		}
		if ( $f['stock_status'] ) {
			$meta[] = array(
				'key'     => '_stock_status',
				'value'   => $f['stock_status'],
				'compare' => 'IN',
			);
		}
		if ( $meta ) {
			$args['meta_query'] = array_merge( array( 'relation' => 'AND' ), $meta ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		}

		return $args;
	}

	/**
	 * Add the conditions WP_Query cannot express: search across title/SKU/ID
	 * (including variation SKUs), duplicates, empty content and lookup-table sorting.
	 *
	 * @param array<string,string> $clauses Query clauses.
	 * @param \WP_Query            $query   Query.
	 * @return array<string,string>
	 */
	public static function clauses( $clauses, $query ) {
		$f = $query->get( 'ajsb_bpe_filters' );
		if ( ! is_array( $f ) || ! isset( $f['search'] ) ) {
			return $clauses;
		}
		global $wpdb;
		$posts = $wpdb->posts;
		$meta  = $wpdb->postmeta;
		$where = '';

		// "Product or one of its variations has a SKU matching ..." subquery.
		$sku_match = static function ( string $like ) use ( $wpdb ): string {
			return $wpdb->prepare(
				'(%i.ID IN (SELECT post_id FROM %i WHERE meta_key = \'_sku\' AND meta_value LIKE %s)
				OR %i.ID IN (SELECT v.post_parent FROM %i v INNER JOIN %i vm ON vm.post_id = v.ID AND vm.meta_key = \'_sku\'
					WHERE v.post_type = \'product_variation\' AND vm.meta_value LIKE %s))',
				$wpdb->posts,
				$wpdb->postmeta,
				$like,
				$wpdb->posts,
				$wpdb->posts,
				$wpdb->postmeta,
				$like
			);
		};

		if ( '' !== $f['search'] ) {
			$like  = '%' . $wpdb->esc_like( $f['search'] ) . '%';
			$parts = array(
				$wpdb->prepare( "{$posts}.post_title LIKE %s", $like ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$sku_match( $like ),
			);
			if ( ctype_digit( $f['search'] ) ) {
				$parts[] = $wpdb->prepare( "{$posts}.ID = %d", (int) $f['search'] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			$where .= ' AND (' . implode( ' OR ', $parts ) . ')';
		}
		if ( '' !== $f['name'] ) {
			$where .= $wpdb->prepare( " AND {$posts}.post_title LIKE %s", '%' . $wpdb->esc_like( $f['name'] ) . '%' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( '' !== $f['sku'] ) {
			$where .= ' AND ' . $sku_match( '%' . $wpdb->esc_like( $f['sku'] ) . '%' );
		}
		if ( in_array( 'description', $f['missing'], true ) ) {
			$where .= " AND {$posts}.post_content = ''";
		}
		if ( in_array( 'short_description', $f['missing'], true ) ) {
			$where .= " AND {$posts}.post_excerpt = ''";
		}
		if ( 'with' === $f['sale'] || 'without' === $f['sale'] ) {
			$has_sale = "({$posts}.ID IN (SELECT post_id FROM {$meta} WHERE meta_key = '_sale_price' AND meta_value <> '')
				OR {$posts}.ID IN (SELECT v.post_parent FROM {$posts} v INNER JOIN {$meta} vm ON vm.post_id = v.ID AND vm.meta_key = '_sale_price'
					WHERE v.post_type = 'product_variation' AND vm.meta_value <> ''))";
			$where   .= 'with' === $f['sale'] ? " AND {$has_sale}" : " AND NOT {$has_sale}";
		}
		if ( 'name' === $f['duplicates'] ) {
			$where .= " AND {$posts}.post_title IN (SELECT d.post_title FROM (
				SELECT post_title FROM {$posts} WHERE post_type = 'product' AND post_status NOT IN ('trash','auto-draft')
				GROUP BY post_title HAVING COUNT(*) > 1) d)";
		}
		if ( 'sku' === $f['duplicates'] ) {
			$dupes  = "SELECT pm.post_id FROM {$meta} pm INNER JOIN (
					SELECT m2.meta_value FROM {$meta} m2 INNER JOIN {$posts} p2 ON p2.ID = m2.post_id
					WHERE m2.meta_key = '_sku' AND m2.meta_value <> '' AND p2.post_status NOT IN ('trash','auto-draft')
					AND p2.post_type IN ('product','product_variation')
					GROUP BY m2.meta_value HAVING COUNT(*) > 1
				) d ON d.meta_value = pm.meta_value WHERE pm.meta_key = '_sku'";
			$where .= " AND ({$posts}.ID IN ({$dupes}) OR {$posts}.ID IN (SELECT v.post_parent FROM {$posts} v WHERE v.post_type = 'product_variation' AND v.ID IN ({$dupes})))";
		}

		$clauses['where'] .= $where;

		$orderby = (string) $query->get( 'ajsb_bpe_orderby' );
		$column  = array(
			'price' => 'min_price',
			'stock' => 'stock_quantity',
			'sku'   => 'sku',
		)[ $orderby ] ?? '';
		if ( $column ) {
			$lookup             = $wpdb->prefix . 'wc_product_meta_lookup';
			$order              = 'ASC' === strtoupper( (string) $query->get( 'order' ) ) ? 'ASC' : 'DESC';
			$clauses['join']   .= " LEFT JOIN {$lookup} ajsb_lk ON ajsb_lk.product_id = {$posts}.ID";
			$clauses['orderby'] = "ajsb_lk.{$column} IS NULL ASC, ajsb_lk.{$column} {$order}, {$posts}.ID {$order}";
		}

		return $clauses;
	}

	/**
	 * One page of formatted rows.
	 *
	 * @param array<string,mixed> $filters  Sanitised filters.
	 * @param int                 $page     Page.
	 * @param int                 $per_page Page size.
	 * @param string              $orderby  Sort key.
	 * @param string              $order    Direction.
	 * @return array<string,mixed>
	 */
	public static function page( array $filters, int $page, int $per_page, string $orderby, string $order ): array {
		$per_page = min( 500, max( 10, $per_page ) );
		$query    = new \WP_Query( self::query_args( $filters, $orderby, $order, $per_page, $page ) );
		$ids      = array_map( 'intval', $query->posts );
		return array(
			'rows'     => self::rows( $ids ),
			'total'    => (int) $query->found_posts,
			'pages'    => (int) $query->max_num_pages,
			'page'     => max( 1, $page ),
			'per_page' => $per_page,
		);
	}

	/**
	 * Every matching product ID (for bulk jobs and exports).
	 *
	 * @param array<string,mixed> $filters Sanitised filters.
	 * @return int[]
	 */
	public static function ids( array $filters ): array {
		$args                  = self::query_args( $filters, 'id', 'asc', -1, 1 );
		$args['no_found_rows'] = true;
		$query                 = new \WP_Query( $args );
		return array_map( 'intval', $query->posts );
	}

	/**
	 * Number of matching products.
	 *
	 * @param array<string,mixed> $filters Sanitised filters.
	 */
	public static function count( array $filters ): int {
		$query = new \WP_Query( self::query_args( $filters, 'id', 'desc', 1, 1 ) );
		return (int) $query->found_posts;
	}

	/**
	 * Format rows for the grid, priming caches first to avoid per-row queries.
	 *
	 * @param int[] $ids Product or variation IDs.
	 * @return array<int,array<string,mixed>>
	 */
	public static function rows( array $ids ): array {
		if ( ! $ids ) {
			return array();
		}
		_prime_post_caches( $ids, true, true );
		$products = array_filter( array_map( 'wc_get_product', $ids ) );

		$thumbs = array();
		foreach ( $products as $product ) {
			if ( $product->get_image_id( 'edit' ) ) {
				$thumbs[] = (int) $product->get_image_id( 'edit' );
			}
		}
		if ( $thumbs ) {
			_prime_post_caches( array_unique( $thumbs ), false, true );
		}

		return array_values( array_map( array( self::class, 'format_row' ), $products ) );
	}

	/**
	 * One product as a grid row.
	 *
	 * @param WC_Product $product Product or variation.
	 * @return array<string,mixed>
	 */
	public static function format_row( WC_Product $product ): array {
		$columns      = Product_Editor::columns();
		$is_variation = $product->is_type( 'variation' );
		$values       = array();
		$display      = array();

		foreach ( array_keys( $columns ) as $field ) {
			$values[ $field ] = Product_Editor::get_value( $product, $field );
		}

		// Shape values the grid needs to render without extra lookups.
		$image_id        = (int) $values['image'];
		$values['image'] = array(
			'id'  => $image_id,
			'url' => $image_id ? (string) wp_get_attachment_image_url( $image_id, 'thumbnail' ) : '',
		);
		foreach ( $columns as $field => $col ) {
			if ( 'taxonomy' === $col['type'] ) {
				$values[ $field ] = self::terms_for( $product, $col['taxonomy'], $values[ $field ] );
			}
		}

		if ( $is_variation ) {
			$values['name'] = wp_strip_all_tags( wc_get_formatted_variation( $product, true, true, false ) );
			if ( '' === $values['name'] ) {
				$values['name'] = $product->get_name( 'edit' );
			}
			$values['type'] = 'variation';
		}

		if ( $product->is_type( 'variable' ) ) {
			$display['regular_price'] = self::price_range( (string) $product->get_variation_regular_price( 'min' ), (string) $product->get_variation_regular_price( 'max' ) );
			$display['sale_price']    = $product->is_on_sale( 'edit' ) ? self::price_range( (string) $product->get_variation_sale_price( 'min' ), (string) $product->get_variation_sale_price( 'max' ) ) : '';
		}

		$modified = $product->get_date_modified( 'edit' );
		$edit_id  = $is_variation ? $product->get_parent_id() : $product->get_id();

		return array(
			'id'        => $product->get_id(),
			'parent_id' => $product->get_parent_id(),
			'kind'      => $is_variation ? 'variation' : 'product',
			'type'      => $is_variation ? 'variation' : $product->get_type(),
			'can_edit'  => Security::can_edit_product( $product->get_id() ),
			'modified'  => $modified ? $modified->getTimestamp() : 0,
			'edit_url'  => (string) get_edit_post_link( $edit_id, 'raw' ),
			'view_url'  => (string) get_permalink( $product->get_id() ),
			'children'  => $product->is_type( 'variable' ) ? count( $product->get_children() ) : 0,
			'locked'    => Product_Editor::locked_fields( $product ),
			'flags'     => array(
				'no_sku'   => '' === $values['sku'],
				'no_image' => 0 === $image_id,
				'no_desc'  => ! $is_variation && '' === trim( (string) $values['description'] ),
				'no_price' => '' === (string) $product->get_price( 'edit' ) && ! $product->is_type( 'grouped' ),
			),
			'values'    => $values,
			'display'   => $display,
		);
	}

	/**
	 * Term ID list to [{id, name}], using the primed term cache.
	 *
	 * @param WC_Product $product  Product.
	 * @param string     $taxonomy Taxonomy.
	 * @param mixed      $ids      Term IDs.
	 * @return array<int,array{id:int,name:string}>
	 */
	private static function terms_for( WC_Product $product, string $taxonomy, $ids ): array {
		$out = array();
		foreach ( Security::int_list( $ids ) as $term_id ) {
			$term = get_term( $term_id, $taxonomy );
			if ( $term instanceof \WP_Term ) {
				$out[] = array(
					'id'   => (int) $term->term_id,
					'name' => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
				);
			}
		}
		return $out;
	}

	/**
	 * "10.00 – 20.00" or a single price.
	 *
	 * @param string $min Min.
	 * @param string $max Max.
	 */
	private static function price_range( string $min, string $max ): string {
		if ( '' === $min ) {
			return '';
		}
		$fmt = static fn( $v ) => html_entity_decode( wp_strip_all_tags( wc_price( (float) $v ) ), ENT_QUOTES, 'UTF-8' );
		return $min === $max || '' === $max ? $fmt( $min ) : $fmt( $min ) . ' – ' . $fmt( $max );
	}

	/**
	 * Store health counters for the dashboard strip (cached for 15 minutes).
	 *
	 * @return array<string,int>
	 */
	public static function insights(): array {
		$cached = get_transient( 'ajsb_bpe_insights' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$counts = array();
		foreach ( self::insight_filters() as $key => $filters ) {
			$counts[ $key ] = self::count( self::sanitize_filters( $filters ) );
		}
		set_transient( 'ajsb_bpe_insights', $counts, 15 * MINUTE_IN_SECONDS );
		return $counts;
	}

	/**
	 * Filter sets behind each insight card.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function insight_filters(): array {
		return array(
			'total'           => array(),
			'missing_sku'     => array( 'missing' => array( 'sku' ) ),
			'missing_image'   => array( 'missing' => array( 'image' ) ),
			'missing_desc'    => array( 'missing' => array( 'description' ) ),
			'duplicate_sku'   => array( 'duplicates' => 'sku' ),
			'duplicate_name'  => array( 'duplicates' => 'name' ),
			'out_of_stock'    => array( 'stock_status' => array( 'outofstock' ) ),
			'drafts'          => array( 'status' => array( 'draft', 'pending' ) ),
		);
	}

	/**
	 * Drop the cached insight counters.
	 */
	public static function flush_insights(): void {
		delete_transient( 'ajsb_bpe_insights' );
	}
}
