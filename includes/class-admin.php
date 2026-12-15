<?php
/**
 * Admin menu, assets and screens.
 *
 * @package AJSB_BPE
 */

namespace AJSB_BPE;

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI.
 */
final class Admin {

	public const SLUG = 'ajsb-woo-bulk-product-editor';

	/**
	 * Screen hook suffix.
	 *
	 * @var string
	 */
	private static string $hook = '';

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( AJSB_BPE_FILE ), array( self::class, 'action_links' ) );
	}

	/**
	 * Tabs: slug => [label, needs manage capability].
	 *
	 * @return array<string,array{0:string,1:bool}>
	 */
	public static function tabs(): array {
		$tabs = array(
			'editor'        => array( __( 'Product Editor', 'ajsb-woo-bulk-product-editor' ), false ),
			'bulk'          => array( __( 'Bulk Actions', 'ajsb-woo-bulk-product-editor' ), false ),
			'import-export' => array( __( 'Import / Export', 'ajsb-woo-bulk-product-editor' ), false ),
			'filters'       => array( __( 'Saved Filters', 'ajsb-woo-bulk-product-editor' ), false ),
			'history'       => array( __( 'History', 'ajsb-woo-bulk-product-editor' ), false ),
			'settings'      => array( __( 'Settings', 'ajsb-woo-bulk-product-editor' ), true ),
			'about'         => array( __( 'About', 'ajsb-woo-bulk-product-editor' ), false ),
		);
		if ( ! Settings::get( 'bulk_operations' ) ) {
			unset( $tabs['bulk'] );
		}
		return array_filter( $tabs, static fn( $tab ) => ! $tab[1] || Security::can_manage() );
	}

	/**
	 * Current tab.
	 */
	public static function current_tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'editor';
		return array_key_exists( $tab, self::tabs() ) ? $tab : 'editor';
	}

	/**
	 * URL of a tab.
	 *
	 * @param string              $tab  Tab.
	 * @param array<string,mixed> $args Extra query args.
	 */
	public static function url( string $tab = 'editor', array $args = array() ): string {
		return add_query_arg(
			array_merge(
				array(
					'page' => self::SLUG,
					'tab'  => $tab,
				),
				$args
			),
			admin_url( 'edit.php?post_type=product' )
		);
	}

	/**
	 * Products → AJSB Bulk Editor.
	 */
	public static function menu(): void {
		self::$hook = (string) add_submenu_page(
			'edit.php?post_type=product',
			__( 'AJSB Woo Bulk Product Editor', 'ajsb-woo-bulk-product-editor' ),
			__( 'AJSB Bulk Editor', 'ajsb-woo-bulk-product-editor' ),
			Security::CAP,
			self::SLUG,
			array( self::class, 'render' )
		);
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Open editor', 'ajsb-woo-bulk-product-editor' ) . '</a>' );
		return $links;
	}

	/**
	 * Enqueue assets on the plugin screen only.
	 *
	 * @param string $hook Current screen hook.
	 */
	public static function assets( string $hook ): void {
		if ( $hook !== self::$hook || ! Security::can_use() ) {
			return;
		}
		$tab = self::current_tab();
		// Version + file time, so browsers pick up every change to an asset.
		$ver = static function ( string $file ): string {
			$mtime = filemtime( AJSB_BPE_DIR . 'admin/' . $file );
			return AJSB_BPE_VERSION . ( $mtime ? '.' . $mtime : '' );
		};
		$url = AJSB_BPE_URL . 'admin/';

		wp_enqueue_style( 'ajsb-bpe-admin', $url . 'css/admin.css', array( 'dashicons' ), $ver( 'css/admin.css' ) );

		if ( in_array( $tab, array( 'editor', 'bulk' ), true ) ) {
			wp_enqueue_media();
			wp_enqueue_editor();
		}

		wp_enqueue_script( 'ajsb-bpe-common', $url . 'js/common.js', array( 'wp-i18n' ), $ver( 'js/common.js' ), true );
		wp_add_inline_script( 'ajsb-bpe-common', 'window.ajsbBpeConfig = ' . wp_json_encode( self::config( $tab ) ) . ';', 'before' );
		wp_set_script_translations( 'ajsb-bpe-common', 'ajsb-woo-bulk-product-editor', AJSB_BPE_DIR . 'languages' );

		$scripts = array(
			'editor'        => array( 'bulk', 'grid' ),
			'bulk'          => array( 'bulk' ),
			'import-export' => array( 'bulk', 'import-export' ),
			'filters'       => array( 'pages' ),
			'history'       => array( 'bulk', 'pages' ),
		);
		$deps    = array( 'ajsb-bpe-common' );
		foreach ( $scripts[ $tab ] ?? array() as $name ) {
			$handle = 'ajsb-bpe-' . $name;
			wp_enqueue_script( $handle, $url . 'js/' . $name . '.js', $deps, $ver( 'js/' . $name . '.js' ), true );
			wp_set_script_translations( $handle, 'ajsb-woo-bulk-product-editor', AJSB_BPE_DIR . 'languages' );
			$deps[] = $handle;
		}
	}

	/**
	 * Configuration handed to the scripts.
	 *
	 * @param string $tab Current tab.
	 * @return array<string,mixed>
	 */
	private static function config( string $tab ): array {
		$columns = array();
		foreach ( Product_Editor::columns() as $key => $col ) {
			$columns[] = array(
				'key'              => $key,
				'label'            => $col['label'],
				'type'             => $col['type'],
				'editable'         => (bool) $col['editable'],
				'sort'             => (string) $col['sort'],
				'width'            => (int) $col['width'],
				'variation'        => (bool) $col['variation'],
				'taxonomy'         => $col['taxonomy'] ?? '',
				'options'          => isset( $col['options'] ) ? self::pairs( $col['options'] ) : null,
				'variationOptions' => isset( $col['variation_options'] ) ? self::pairs( $col['variation_options'] ) : null,
			);
		}

		$operations = array();
		foreach ( Bulk_Actions::operations() as $field => $op ) {
			$op['field']  = $field;
			$op['modes']  = self::pairs( $op['modes'] );
			$operations[] = $op;
		}

		$settings = Settings::all();
		unset( $settings['allowed_roles'] );

		return array(
			'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
			'nonce'         => wp_create_nonce( Security::NONCE ),
			'tab'           => $tab,
			'urls'          => array(
				'editor'  => self::url( 'editor' ),
				'bulk'    => self::url( 'bulk' ),
				'history' => self::url( 'history' ),
				'filters' => self::url( 'filters' ),
			),
			'columns'       => $columns,
			'settings'      => $settings,
			'prefs'         => Settings::user_prefs(),
			'operations'    => $operations,
			'presets'       => Presets::all(),
			'filterOptions' => array(
				'types'         => self::pairs( wc_get_product_types() ),
				'stockStatuses' => self::pairs( wc_get_product_stock_status_options() ),
				'statuses'      => self::pairs(
					array(
						'publish' => __( 'Published', 'ajsb-woo-bulk-product-editor' ),
						'draft'   => __( 'Draft', 'ajsb-woo-bulk-product-editor' ),
						'pending' => __( 'Pending review', 'ajsb-woo-bulk-product-editor' ),
						'private' => __( 'Private', 'ajsb-woo-bulk-product-editor' ),
						'future'  => __( 'Scheduled', 'ajsb-woo-bulk-product-editor' ),
					)
				),
			),
			'brandTaxonomy' => Product_Editor::brand_taxonomy(),
			'currency'      => array(
				'symbol'      => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
				'decimals'    => wc_get_price_decimals(),
				'decimalSep'  => wc_get_price_decimal_separator(),
				'thousandSep' => wc_get_price_thousand_separator(),
				'format'      => html_entity_decode( get_woocommerce_price_format(), ENT_QUOTES, 'UTF-8' ),
			),
			'canManage'     => Security::can_manage(),
			'canUpload'     => current_user_can( 'upload_files' ),
			'importFields'  => self::pairs( Import::fields() ),
			'maxUpload'     => wp_max_upload_size(),
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only deep links.
			'initial'       => array(
				'preset'  => isset( $_GET['preset'] ) ? sanitize_key( wp_unslash( $_GET['preset'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				'product' => isset( $_GET['product'] ) ? absint( $_GET['product'] ) : 0, // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				'batch'   => isset( $_GET['batch'] ) ? sanitize_text_field( wp_unslash( $_GET['batch'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			),
		);
	}

	/**
	 * Associative options to an ordered list of {value, label} (JSON keeps the order).
	 *
	 * @param array<string|int,string> $options Options.
	 * @return array<int,array{value:string,label:string}>
	 */
	private static function pairs( array $options ): array {
		$out = array();
		foreach ( $options as $value => $label ) {
			$out[] = array(
				'value' => (string) $value,
				'label' => html_entity_decode( (string) $label, ENT_QUOTES, 'UTF-8' ),
			);
		}
		return $out;
	}

	/**
	 * Render the screen.
	 */
	public static function render(): void {
		if ( ! Security::can_use() ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'ajsb-woo-bulk-product-editor' ) );
		}
		$tab  = self::current_tab();
		$tabs = self::tabs();
		include AJSB_BPE_DIR . 'admin/views/page.php';
	}
}
