<?php
/**
 * About tab.
 *
 * @package AJSB_BPE
 */

defined( 'ABSPATH' ) || exit;

$ajsb_bpe_shortcuts = array(
	array( __( 'Click, Enter or F2', 'ajsb-woo-bulk-product-editor' ), __( 'Edit the cell', 'ajsb-woo-bulk-product-editor' ) ),
	array( __( 'Enter', 'ajsb-woo-bulk-product-editor' ), __( 'Save the cell', 'ajsb-woo-bulk-product-editor' ) ),
	array( __( 'Esc', 'ajsb-woo-bulk-product-editor' ), __( 'Cancel the edit', 'ajsb-woo-bulk-product-editor' ) ),
	array( __( 'Tab / Shift+Tab', 'ajsb-woo-bulk-product-editor' ), __( 'Save and move to the next / previous cell', 'ajsb-woo-bulk-product-editor' ) ),
	array( __( 'Arrow keys', 'ajsb-woo-bulk-product-editor' ), __( 'Move between cells', 'ajsb-woo-bulk-product-editor' ) ),
	array( __( 'Space', 'ajsb-woo-bulk-product-editor' ), __( 'Toggle a checkbox cell or select the row', 'ajsb-woo-bulk-product-editor' ) ),
	array( __( 'Ctrl+Z / Ctrl+Y', 'ajsb-woo-bulk-product-editor' ), __( 'Undo / redo', 'ajsb-woo-bulk-product-editor' ) ),
	array( __( 'Ctrl+S', 'ajsb-woo-bulk-product-editor' ), __( 'Save pending changes (when auto-save is off)', 'ajsb-woo-bulk-product-editor' ) ),
	array( '/', __( 'Search', 'ajsb-woo-bulk-product-editor' ) ),
	array( '?', __( 'Show shortcuts', 'ajsb-woo-bulk-product-editor' ) ),
);
?>
<div class="ajsb-bpe-columns-2">
	<section class="ajsb-bpe-card">
		<h2><?php esc_html_e( 'About AJSB Woo Bulk Product Editor', 'ajsb-woo-bulk-product-editor' ); ?></h2>
		<p><?php esc_html_e( 'Edit thousands of WooCommerce products from one spreadsheet-style screen: inline editing, bulk operations, variations, filters, CSV import and export, undo and a full change history.', 'ajsb-woo-bulk-product-editor' ); ?></p>
		<ul class="ajsb-bpe-list">
			<li><?php esc_html_e( 'All changes are saved through the WooCommerce product API, so prices, stock, lookup tables and caches stay in sync.', 'ajsb-woo-bulk-product-editor' ); ?></li>
			<li><?php esc_html_e( 'Lists are paged on the server and bulk work runs in small batches, so large catalogs stay fast.', 'ajsb-woo-bulk-product-editor' ); ?></li>
			<li><?php esc_html_e( 'Every change is checked against the user\'s permissions and validated before it is saved.', 'ajsb-woo-bulk-product-editor' ); ?></li>
			<li><?php esc_html_e( 'If two people edit the same product, the second save is stopped and the row reloaded instead of overwriting.', 'ajsb-woo-bulk-product-editor' ); ?></li>
		</ul>
		<p><strong><?php esc_html_e( 'Version', 'ajsb-woo-bulk-product-editor' ); ?>:</strong> <?php echo esc_html( AJSB_BPE_VERSION ); ?> &middot; <strong><?php esc_html_e( 'Author', 'ajsb-woo-bulk-product-editor' ); ?>:</strong> AJS</p>
		<h3><?php esc_html_e( 'CSV format', 'ajsb-woo-bulk-product-editor' ); ?></h3>
		<ul class="ajsb-bpe-list">
			<li><?php esc_html_e( 'Several categories or tags: separate with "|". Sub-categories: "Parent > Child".', 'ajsb-woo-bulk-product-editor' ); ?></li>
			<li><?php esc_html_e( 'Yes/no fields accept yes, no, 1 or 0. Dates use YYYY-MM-DD.', 'ajsb-woo-bulk-product-editor' ); ?></li>
			<li><?php esc_html_e( 'Variation attributes: "Color: Red | Size: Large".', 'ajsb-woo-bulk-product-editor' ); ?></li>
			<li><?php esc_html_e( 'Empty cells leave the value unchanged unless you choose otherwise when importing.', 'ajsb-woo-bulk-product-editor' ); ?></li>
		</ul>
	</section>
	<section class="ajsb-bpe-card">
		<h2><?php esc_html_e( 'Keyboard shortcuts', 'ajsb-woo-bulk-product-editor' ); ?></h2>
		<table class="widefat striped ajsb-bpe-shortcut-table">
			<tbody>
				<?php foreach ( $ajsb_bpe_shortcuts as $ajsb_bpe_row ) : ?>
					<tr><td><kbd><?php echo esc_html( $ajsb_bpe_row[0] ); ?></kbd></td><td><?php echo esc_html( $ajsb_bpe_row[1] ); ?></td></tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</section>
</div>
