<?php
/**
 * Variable product support: loading variations and their attribute options.
 *
 * @package AJSB_BPE
 */

namespace AJSB_BPE;

use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Variation rows for the grid. Variation writes go through Product_Editor,
 * which saves through WC_Product_Variation so parent prices and stock re-sync.
 */
final class Variation_Editor {

	/**
	 * Most variations loaded per parent.
	 */
	public const LIMIT = 500;

	/**
	 * Rows and attribute definitions for a variable product.
	 *
	 * @param int $parent_id Parent product ID.
	 * @return array<string,mixed>|null Null when the product is not variable.
	 */
	public static function rows( int $parent_id ): ?array {
		$parent = wc_get_product( $parent_id );
		if ( ! $parent || ! $parent->is_type( 'variable' ) ) {
			return null;
		}
		$ids = array_slice( array_map( 'intval', $parent->get_children() ), 0, self::LIMIT );
		return array(
			'parent_id'  => $parent_id,
			'rows'       => Product_Query::rows( $ids ),
			'attributes' => array_values( self::attribute_definitions( $parent ) ),
			'truncated'  => count( $parent->get_children() ) > self::LIMIT,
		);
	}

	/**
	 * Attributes used for variations, with their allowed options.
	 *
	 * @param WC_Product $parent Variable product.
	 * @return array<string,array{key:string,label:string,options:array<int,array{value:string,label:string}>}>
	 */
	public static function attribute_definitions( WC_Product $parent ): array {
		static $cache = array();
		$parent_id    = $parent->get_id();
		if ( isset( $cache[ $parent_id ] ) ) {
			return $cache[ $parent_id ];
		}
		$defs = array();
		foreach ( $parent->get_attributes( 'edit' ) as $attribute ) {
			if ( ! $attribute instanceof \WC_Product_Attribute || ! $attribute->get_variation() ) {
				continue;
			}
			$key     = sanitize_title( $attribute->get_name() );
			$options = array();
			if ( $attribute->is_taxonomy() ) {
				$terms = wc_get_product_terms( $parent_id, $attribute->get_name(), array( 'fields' => 'all' ) );
				foreach ( $terms as $term ) {
					$options[] = array(
						'value' => $term->slug,
						'label' => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
					);
				}
			} else {
				foreach ( $attribute->get_options() as $option ) {
					$options[] = array(
						'value' => (string) $option,
						'label' => (string) $option,
					);
				}
			}
			$defs[ $key ] = array(
				'key'     => $key,
				'label'   => wc_attribute_label( $attribute->get_name(), $parent ),
				'options' => $options,
			);
		}
		$cache[ $parent_id ] = $defs;
		return $defs;
	}
}
