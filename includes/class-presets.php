<?php
/**
 * Saved filter presets: private per user, or shared with every editor.
 *
 * @package AJSB_BPE
 */

namespace AJSB_BPE;

defined( 'ABSPATH' ) || exit;

/**
 * Filter preset storage.
 */
final class Presets {

	private const USER_META = 'ajsb_bpe_filter_presets';
	private const SHARED    = 'ajsb_bpe_shared_presets';
	private const MAX       = 100;

	/**
	 * Presets visible to the current user.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function all(): array {
		$out = array();
		foreach ( self::mine() as $id => $preset ) {
			$out[] = self::shape( $id, $preset, false );
		}
		foreach ( self::shared() as $id => $preset ) {
			$out[] = self::shape( $id, $preset, true );
		}
		usort( $out, static fn( $a, $b ) => strcasecmp( $a['name'], $b['name'] ) );
		return $out;
	}

	/**
	 * Create or overwrite a preset.
	 *
	 * @param string              $name    Name.
	 * @param array<string,mixed> $filters Sanitised filters.
	 * @param bool                $shared  Share with all editors.
	 * @return array<int,array<string,mixed>> All presets.
	 * @throws \InvalidArgumentException When the name is empty or sharing is not allowed.
	 */
	public static function save( string $name, array $filters, bool $shared ): array {
		$name = mb_substr( trim( $name ), 0, 80 );
		if ( '' === $name ) {
			throw new \InvalidArgumentException( esc_html__( 'Give the filter a name.', 'ajsb-woo-bulk-product-editor' ) );
		}
		if ( $shared && ! Security::can_manage() ) {
			throw new \InvalidArgumentException( esc_html__( 'Only store managers can share filters.', 'ajsb-woo-bulk-product-editor' ) );
		}
		$list = $shared ? self::shared() : self::mine();
		$id   = '';
		foreach ( $list as $key => $preset ) {
			if ( 0 === strcasecmp( $preset['name'], $name ) ) {
				$id = $key; // Same name overwrites.
			}
		}
		if ( '' === $id ) {
			if ( count( $list ) >= self::MAX ) {
				throw new \InvalidArgumentException( esc_html__( 'Too many saved filters. Delete some first.', 'ajsb-woo-bulk-product-editor' ) );
			}
			$id = ( $shared ? 's' : 'u' ) . strtolower( wp_generate_password( 10, false, false ) );
		}
		$list[ $id ] = array(
			'name'    => $name,
			'filters' => $filters,
			'owner'   => get_current_user_id(),
			'updated' => time(),
		);
		if ( $shared ) {
			update_option( self::SHARED, $list, false );
		} else {
			update_user_meta( get_current_user_id(), self::USER_META, $list );
		}
		return self::all();
	}

	/**
	 * Delete a preset.
	 *
	 * @param string $id Preset ID.
	 * @return array<int,array<string,mixed>> All presets.
	 * @throws \InvalidArgumentException When not allowed.
	 */
	public static function delete( string $id ): array {
		$mine = self::mine();
		if ( isset( $mine[ $id ] ) ) {
			unset( $mine[ $id ] );
			update_user_meta( get_current_user_id(), self::USER_META, $mine );
			return self::all();
		}
		$shared = self::shared();
		if ( isset( $shared[ $id ] ) ) {
			if ( ! Security::can_manage() ) {
				throw new \InvalidArgumentException( esc_html__( 'Only store managers can delete shared filters.', 'ajsb-woo-bulk-product-editor' ) );
			}
			unset( $shared[ $id ] );
			update_option( self::SHARED, $shared, false );
		}
		return self::all();
	}

	/**
	 * The current user's presets.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function mine(): array {
		$list = get_user_meta( get_current_user_id(), self::USER_META, true );
		return is_array( $list ) ? $list : array();
	}

	/**
	 * Shared presets.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function shared(): array {
		$list = get_option( self::SHARED, array() );
		return is_array( $list ) ? $list : array();
	}

	/**
	 * Browser shape of a preset.
	 *
	 * @param string              $id     ID.
	 * @param array<string,mixed> $preset Stored preset.
	 * @param bool                $shared Shared.
	 * @return array<string,mixed>
	 */
	private static function shape( string $id, array $preset, bool $shared ): array {
		$owner = get_userdata( (int) ( $preset['owner'] ?? 0 ) );
		return array(
			'id'         => $id,
			'name'       => (string) ( $preset['name'] ?? '' ),
			'filters'    => Product_Query::sanitize_filters( $preset['filters'] ?? array() ),
			'shared'     => $shared,
			'owner'      => $owner ? $owner->display_name : '',
			'can_delete' => ! $shared || Security::can_manage(),
			'updated'    => wp_date( 'Y-m-d H:i', (int) ( $preset['updated'] ?? 0 ) ),
		);
	}
}
