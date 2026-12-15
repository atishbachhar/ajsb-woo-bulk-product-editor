<?php
/**
 * Capability checks, nonce verification and input helpers.
 *
 * @package AJSB_BPE
 */

namespace AJSB_BPE;

defined( 'ABSPATH' ) || exit;

/**
 * Security helpers. Every request handler goes through here.
 */
final class Security {

	/** Capability that grants access to the editor. Granted to roles in Settings. */
	public const CAP = 'ajsb_bpe_use_editor';

	/** Nonce action shared by all AJAX requests. */
	public const NONCE = 'ajsb_bpe_nonce';

	/**
	 * May the current user open the editor at all?
	 */
	public static function can_use(): bool {
		return current_user_can( self::CAP ) && current_user_can( 'edit_products' );
	}

	/**
	 * May the current user change plugin settings and shared data?
	 */
	public static function can_manage(): bool {
		return current_user_can( 'manage_woocommerce' );
	}

	/**
	 * May the current user edit this specific product or variation?
	 *
	 * @param int $product_id Product or variation ID.
	 */
	public static function can_edit_product( int $product_id ): bool {
		return $product_id > 0 && self::can_use() && current_user_can( 'edit_post', $product_id );
	}

	/**
	 * Verify nonce and capability for an AJAX request; ends the request on failure.
	 *
	 * @param string $level 'use' for editor actions, 'manage' for settings-level actions.
	 */
	public static function verify_ajax( string $level = 'use' ): void {
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session has expired. Please reload the page.', 'ajsb-woo-bulk-product-editor' ) ), 403 );
		}
		$allowed = 'manage' === $level ? ( self::can_use() && self::can_manage() ) : self::can_use();
		if ( ! $allowed ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'ajsb-woo-bulk-product-editor' ) ), 403 );
		}
	}

	/**
	 * Decode the JSON "payload" field every AJAX request sends.
	 *
	 * @return array<string,mixed>
	 */
	public static function payload(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in verify_ajax(); values are sanitized field by field by the consumers.
		$raw = isset( $_POST['payload'] ) ? wp_unslash( $_POST['payload'] ) : '';
		if ( ! is_string( $raw ) || '' === $raw ) {
			return array();
		}
		$data = json_decode( $raw, true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Parse a list of positive integers from an array or a "1, 2, 3" string.
	 *
	 * @param mixed $value Raw value.
	 * @return int[]
	 */
	public static function int_list( $value ): array {
		if ( is_string( $value ) || is_int( $value ) ) {
			$value = preg_split( '/[\s,]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$ids = array();
		foreach ( $value as $item ) {
			if ( is_array( $item ) && isset( $item['id'] ) ) {
				$item = $item['id'];
			}
			if ( is_scalar( $item ) && ctype_digit( (string) $item ) && (int) $item > 0 ) {
				$ids[] = (int) $item;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Keep only allowed string keys from a raw list.
	 *
	 * @param mixed    $value   Raw value.
	 * @param string[] $allowed Allowed keys.
	 * @return string[]
	 */
	public static function key_list( $value, array $allowed ): array {
		if ( ! is_array( $value ) ) {
			$value = '' === (string) $value ? array() : array( $value );
		}
		$out = array();
		foreach ( $value as $item ) {
			if ( is_scalar( $item ) && in_array( (string) $item, $allowed, true ) ) {
				$out[] = (string) $item;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Interpret common truthy spellings.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function bool( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		return in_array( strtolower( trim( (string) $value ) ), array( '1', 'yes', 'true', 'on', 'y' ), true );
	}

	/**
	 * Plain text of an exception message for JSON responses.
	 *
	 * Messages are HTML-escaped where they are thrown; the admin scripts insert
	 * them with textContent, so they are decoded once here to avoid double escaping.
	 *
	 * @param \Throwable $e Exception.
	 * @return string
	 */
	public static function exception_text( \Throwable $e ): string {
		return wp_strip_all_tags( html_entity_decode( $e->getMessage(), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
}
