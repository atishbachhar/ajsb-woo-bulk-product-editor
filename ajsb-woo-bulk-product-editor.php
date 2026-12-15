<?php
/**
 * Plugin Name:          AJSB Woo Bulk Product Editor
 * Description:          Spreadsheet-style bulk editor for WooCommerce products and variations: inline editing, bulk operations, advanced filters, CSV import/export, undo/redo and change history.
 * Version:              1.0.0
 * Author:               AJS
 * Requires at least:    6.5
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.0
 * WC tested up to:      11.3
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          ajsb-woo-bulk-product-editor
 * Domain Path:          /languages
 *
 * @package AJSB_BPE
 */

defined( 'ABSPATH' ) || exit;

define( 'AJSB_BPE_VERSION', '1.0.0' );
define( 'AJSB_BPE_DB_VERSION', '1' );
define( 'AJSB_BPE_FILE', __FILE__ );
define( 'AJSB_BPE_DIR', plugin_dir_path( __FILE__ ) );
define( 'AJSB_BPE_URL', plugin_dir_url( __FILE__ ) );

/*
 * Class autoloader: AJSB_BPE\Product_Query => includes/class-product-query.php.
 */
spl_autoload_register(
	static function ( $class_name ) {
		if ( ! str_starts_with( $class_name, 'AJSB_BPE\\' ) ) {
			return;
		}
		$slug = strtolower( str_replace( '_', '-', substr( $class_name, strlen( 'AJSB_BPE\\' ) ) ) );
		$file = AJSB_BPE_DIR . 'includes/class-' . $slug . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( 'AJSB_BPE\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'AJSB_BPE\Plugin', 'deactivate' ) );

// The plugin edits products only, but declares HPOS compatibility so WooCommerce does not warn.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', AJSB_BPE_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					echo '<div class="notice notice-error"><p>' .
						esc_html__( 'AJSB Woo Bulk Product Editor requires WooCommerce to be installed and active.', 'ajsb-woo-bulk-product-editor' ) .
						'</p></div>';
				}
			);
			return;
		}
		AJSB_BPE\Plugin::instance();
	}
);
