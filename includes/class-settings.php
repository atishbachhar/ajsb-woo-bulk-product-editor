<?php
/**
 * Plugin settings and per-user preferences.
 *
 * @package AJSB_BPE
 */

namespace AJSB_BPE;

defined( 'ABSPATH' ) || exit;

/**
 * Settings storage, sanitising and capability sync.
 */
final class Settings {

	public const OPTION = 'ajsb_bpe_settings';
	public const GROUP  = 'ajsb_bpe_settings_group';
	public const PREFS  = 'ajsb_bpe_prefs';

	/**
	 * Request-level cache.
	 *
	 * @var array<string,mixed>|null
	 */
	private static ?array $cache = null;

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'admin_init', array( self::class, 'register' ) );
		add_filter( 'option_page_capability_' . self::GROUP, static fn() => 'manage_woocommerce' );
		add_action( 'update_option_' . self::OPTION, static fn() => self::$cache = null );
	}

	/**
	 * Default values.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'per_page'          => 50,
			'inline_editing'    => 1,
			'bulk_operations'   => 1,
			'variation_editing' => 1,
			'default_columns'   => array( 'id', 'image', 'name', 'sku', 'type', 'regular_price', 'sale_price', 'stock_status', 'stock_quantity', 'categories', 'status' ),
			'undo'              => 1,
			'undo_limit'        => 50,
			'history_log'       => 1,
			'history_retention' => 90,
			'autosave'          => 1,
			'remember_columns'  => 1,
			'batch_size'        => 25,
			'allowed_roles'     => array( 'shop_manager' ),
		);
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array<string,mixed>
	 */
	public static function all(): array {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = wp_parse_args( is_array( $stored ) ? $stored : array(), self::defaults() );
		}
		return self::$cache;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( string $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	/**
	 * Register the option with the Settings API.
	 */
	public static function register(): void {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( self::class, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);
	}

	/**
	 * Sanitize submitted settings and sync role capabilities.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string,mixed>
	 */
	public static function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$d     = self::defaults();
		$out   = array(
			'per_page'          => min( 500, max( 10, absint( $input['per_page'] ?? $d['per_page'] ) ) ),
			'inline_editing'    => empty( $input['inline_editing'] ) ? 0 : 1,
			'bulk_operations'   => empty( $input['bulk_operations'] ) ? 0 : 1,
			'variation_editing' => empty( $input['variation_editing'] ) ? 0 : 1,
			'default_columns'   => Security::key_list( $input['default_columns'] ?? array(), array_keys( Product_Editor::columns() ) ),
			'undo'              => empty( $input['undo'] ) ? 0 : 1,
			'undo_limit'        => min( 500, max( 5, absint( $input['undo_limit'] ?? $d['undo_limit'] ) ) ),
			'history_log'       => empty( $input['history_log'] ) ? 0 : 1,
			'history_retention' => min( 3650, max( 1, absint( $input['history_retention'] ?? $d['history_retention'] ) ) ),
			'autosave'          => empty( $input['autosave'] ) ? 0 : 1,
			'remember_columns'  => empty( $input['remember_columns'] ) ? 0 : 1,
			'batch_size'        => min( 200, max( 5, absint( $input['batch_size'] ?? $d['batch_size'] ) ) ),
			'allowed_roles'     => Security::key_list( $input['allowed_roles'] ?? array(), array_keys( wp_roles()->roles ) ),
		);
		if ( ! $out['default_columns'] ) {
			$out['default_columns'] = $d['default_columns'];
		}
		self::sync_caps( $out['allowed_roles'] );
		self::$cache = null;
		return $out;
	}

	/**
	 * Grant the editor capability to the chosen roles (administrators always keep it).
	 *
	 * @param mixed $roles Role slugs.
	 */
	public static function sync_caps( $roles ): void {
		$roles = is_array( $roles ) ? $roles : array();
		foreach ( wp_roles()->role_objects as $name => $role ) {
			if ( 'administrator' === $name || in_array( $name, $roles, true ) ) {
				if ( ! $role->has_cap( Security::CAP ) ) {
					$role->add_cap( Security::CAP );
				}
			} elseif ( $role->has_cap( Security::CAP ) ) {
				$role->remove_cap( Security::CAP );
			}
		}
	}

	/**
	 * Current user's column / paging preferences.
	 *
	 * @return array<string,mixed>
	 */
	public static function user_prefs(): array {
		$defaults = array(
			'order'    => array(),
			'hidden'   => null,
			'widths'   => array(),
			'per_page' => (int) self::get( 'per_page' ),
		);
		if ( ! self::get( 'remember_columns' ) ) {
			return $defaults;
		}
		$prefs = get_user_meta( get_current_user_id(), self::PREFS, true );
		return wp_parse_args( is_array( $prefs ) ? $prefs : array(), $defaults );
	}

	/**
	 * Save the current user's preferences.
	 *
	 * @param array<string,mixed> $raw Raw preferences from the browser.
	 */
	public static function save_user_prefs( array $raw ): void {
		if ( ! self::get( 'remember_columns' ) ) {
			return;
		}
		$keys   = array_keys( Product_Editor::columns() );
		$widths = array();
		if ( isset( $raw['widths'] ) && is_array( $raw['widths'] ) ) {
			foreach ( $raw['widths'] as $key => $width ) {
				if ( in_array( (string) $key, $keys, true ) ) {
					$widths[ (string) $key ] = min( 1200, max( 40, absint( $width ) ) );
				}
			}
		}
		$prefs = array(
			'order'    => Security::key_list( $raw['order'] ?? array(), $keys ),
			'hidden'   => Security::key_list( $raw['hidden'] ?? array(), $keys ),
			'widths'   => $widths,
			'per_page' => min( 500, max( 10, absint( $raw['per_page'] ?? self::get( 'per_page' ) ) ) ),
		);
		update_user_meta( get_current_user_id(), self::PREFS, $prefs );
	}

	/**
	 * Forget the current user's preferences (back to the store defaults).
	 */
	public static function reset_user_prefs(): void {
		delete_user_meta( get_current_user_id(), self::PREFS );
	}
}
