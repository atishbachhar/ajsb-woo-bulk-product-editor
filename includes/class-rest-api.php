<?php
/**
 * REST API (namespace ajsb-bpe/v1) for integrations and scripts.
 *
 * Uses the same query and write paths as the admin screens, so the same
 * validation, permissions and change history apply.
 *
 * @package AJSB_BPE
 */

namespace AJSB_BPE;

use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * REST routes.
 */
final class Rest_Api {

	public const NS = 'ajsb-bpe/v1';

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * Register routes.
	 */
	public static function routes(): void {
		$permission = static fn() => Security::can_use();

		register_rest_route(
			self::NS,
			'/products',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => $permission,
				'callback'            => static function ( WP_REST_Request $request ) {
					$filters = $request->get_param( 'filters' );
					if ( is_string( $filters ) ) {
						$filters = json_decode( $filters, true );
					}
					return rest_ensure_response(
						Product_Query::page(
							Product_Query::sanitize_filters( is_array( $filters ) ? $filters : array( 'search' => (string) $request->get_param( 'search' ) ) ),
							absint( $request->get_param( 'page' ) ?? 1 ),
							absint( $request->get_param( 'per_page' ) ?? Settings::get( 'per_page' ) ),
							sanitize_key( (string) ( $request->get_param( 'orderby' ) ?? 'id' ) ),
							sanitize_key( (string) ( $request->get_param( 'order' ) ?? 'desc' ) )
						)
					);
				},
			)
		);

		register_rest_route(
			self::NS,
			'/products/(?P<id>\d+)/variations',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => $permission,
				'callback'            => static function ( WP_REST_Request $request ) {
					$data = Variation_Editor::rows( absint( $request['id'] ) );
					return null === $data
						? new \WP_Error( 'ajsb_bpe_not_variable', __( 'This product has no variations.', 'ajsb-woo-bulk-product-editor' ), array( 'status' => 404 ) )
						: rest_ensure_response( $data );
				},
			)
		);

		register_rest_route(
			self::NS,
			'/changes',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => $permission,
				'callback'            => static function ( WP_REST_Request $request ) {
					try {
						return rest_ensure_response( Ajax::save_changes( array( 'changes' => $request->get_param( 'changes' ) ) ) );
					} catch ( \InvalidArgumentException $e ) {
						return new \WP_Error( 'ajsb_bpe_invalid', Security::exception_text( $e ), array( 'status' => 400 ) );
					}
				},
				'args'                => array(
					'changes' => array(
						'required'    => true,
						'type'        => 'array',
						'description' => __( 'List of {id, field, value} changes.', 'ajsb-woo-bulk-product-editor' ),
					),
				),
			)
		);
	}
}
