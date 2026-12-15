<?php
/**
 * Plugin bootstrap: wires every component together.
 *
 * @package AJSB_BPE
 */

namespace AJSB_BPE;

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin class.
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Get the plugin instance.
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register hooks.
	 */
	private function __construct() {
		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_action( 'admin_init', array( $this, 'maybe_upgrade' ) );
		add_action( 'ajsb_bpe_daily_cleanup', array( $this, 'daily_cleanup' ) );

		// Keep the cached "insights" counters honest when products change anywhere.
		foreach ( array( 'woocommerce_update_product', 'woocommerce_new_product', 'woocommerce_delete_product', 'woocommerce_trash_product' ) as $hook ) {
			add_action( $hook, array( Product_Query::class, 'flush_insights' ) );
		}

		Product_Query::init();
		Settings::init();
		Ajax::init();
		Rest_Api::init();
		Export::init();

		if ( is_admin() ) {
			Admin::init();
		}
	}

	/**
	 * Load translations.
	 */
	public function load_textdomain(): void {
		// Not hosted on WordPress.org, so translations shipped in /languages must be registered explicitly.
		load_plugin_textdomain( 'ajsb-woo-bulk-product-editor', false, dirname( plugin_basename( AJSB_BPE_FILE ) ) . '/languages' ); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound
	}

	/**
	 * Activation: create the history table, grant capabilities, schedule cleanup.
	 */
	public static function activate(): void {
		History::install();
		Settings::sync_caps( Settings::get( 'allowed_roles' ) );
		if ( ! wp_next_scheduled( 'ajsb_bpe_daily_cleanup' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'ajsb_bpe_daily_cleanup' );
		}
	}

	/**
	 * Deactivation: stop the scheduled cleanup. Data is removed only on uninstall.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'ajsb_bpe_daily_cleanup' );
	}

	/**
	 * Run install steps after a plugin update (activation hooks do not run on updates).
	 */
	public function maybe_upgrade(): void {
		if ( get_option( 'ajsb_bpe_db_version' ) !== AJSB_BPE_DB_VERSION ) {
			self::activate();
		}
	}

	/**
	 * Daily: purge old history rows and stale export/import files.
	 */
	public function daily_cleanup(): void {
		History::purge( (int) Settings::get( 'history_retention' ) );
		Jobs::cleanup_files();
	}
}
