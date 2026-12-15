<?php
/**
 * Product Editor tab. The grid is rendered by admin/js/grid.js.
 *
 * @package AJSB_BPE
 */

defined( 'ABSPATH' ) || exit;
?>
<div id="ajsb-bpe-editor" class="ajsb-bpe-editor">
	<div class="ajsb-bpe-insights" id="ajsb-bpe-insights" aria-label="<?php esc_attr_e( 'Catalog health', 'ajsb-woo-bulk-product-editor' ); ?>"></div>

	<div class="ajsb-bpe-toolbar" role="toolbar" aria-label="<?php esc_attr_e( 'Editor tools', 'ajsb-woo-bulk-product-editor' ); ?>">
		<div class="ajsb-bpe-toolbar__group">
			<label class="ajsb-bpe-search">
				<span class="dashicons dashicons-search" aria-hidden="true"></span>
				<span class="screen-reader-text"><?php esc_html_e( 'Search products', 'ajsb-woo-bulk-product-editor' ); ?></span>
				<input type="search" id="ajsb-bpe-search" autocomplete="off" placeholder="<?php esc_attr_e( 'Search name, SKU or ID', 'ajsb-woo-bulk-product-editor' ); ?>">
				<kbd>/</kbd>
			</label>
			<button type="button" class="button" id="ajsb-bpe-filters-toggle" aria-expanded="false" aria-controls="ajsb-bpe-filter-panel">
				<span class="dashicons dashicons-filter" aria-hidden="true"></span><?php esc_html_e( 'Filters', 'ajsb-woo-bulk-product-editor' ); ?>
				<span class="ajsb-bpe-count" id="ajsb-bpe-filter-count" hidden></span>
			</button>
			<label class="screen-reader-text" for="ajsb-bpe-presets"><?php esc_html_e( 'Saved filters', 'ajsb-woo-bulk-product-editor' ); ?></label>
			<select id="ajsb-bpe-presets" class="ajsb-bpe-presets"></select>
		</div>
		<div class="ajsb-bpe-toolbar__group">
			<span class="ajsb-bpe-pending" id="ajsb-bpe-pending" hidden>
				<button type="button" class="button button-primary" id="ajsb-bpe-save"></button>
				<button type="button" class="button" id="ajsb-bpe-discard"><?php esc_html_e( 'Discard', 'ajsb-woo-bulk-product-editor' ); ?></button>
			</span>
			<span class="ajsb-bpe-undo-group">
				<button type="button" class="button ajsb-bpe-icon-btn" id="ajsb-bpe-undo" disabled title="<?php esc_attr_e( 'Undo (Ctrl+Z)', 'ajsb-woo-bulk-product-editor' ); ?>">
					<span class="dashicons dashicons-undo" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Undo', 'ajsb-woo-bulk-product-editor' ); ?></span>
				</button>
				<button type="button" class="button ajsb-bpe-icon-btn" id="ajsb-bpe-redo" disabled title="<?php esc_attr_e( 'Redo (Ctrl+Y)', 'ajsb-woo-bulk-product-editor' ); ?>">
					<span class="dashicons dashicons-redo" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Redo', 'ajsb-woo-bulk-product-editor' ); ?></span>
				</button>
			</span>
			<button type="button" class="button" id="ajsb-bpe-bulk" disabled>
				<span class="dashicons dashicons-edit-page" aria-hidden="true"></span><?php esc_html_e( 'Bulk edit', 'ajsb-woo-bulk-product-editor' ); ?>
			</button>
			<button type="button" class="button" id="ajsb-bpe-export">
				<span class="dashicons dashicons-download" aria-hidden="true"></span><?php esc_html_e( 'Export', 'ajsb-woo-bulk-product-editor' ); ?>
			</button>
			<button type="button" class="button" id="ajsb-bpe-columns" aria-expanded="false">
				<span class="dashicons dashicons-columns" aria-hidden="true"></span><?php esc_html_e( 'Columns', 'ajsb-woo-bulk-product-editor' ); ?>
			</button>
			<button type="button" class="button ajsb-bpe-icon-btn" id="ajsb-bpe-shortcuts" title="<?php esc_attr_e( 'Keyboard shortcuts (?)', 'ajsb-woo-bulk-product-editor' ); ?>">
				<span class="dashicons dashicons-editor-help" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Keyboard shortcuts', 'ajsb-woo-bulk-product-editor' ); ?></span>
			</button>
		</div>
	</div>

	<div id="ajsb-bpe-filter-panel" class="ajsb-bpe-filter-panel" hidden></div>
	<div id="ajsb-bpe-columns-panel" class="ajsb-bpe-columns-panel" hidden></div>
	<div id="ajsb-bpe-selection-bar" class="ajsb-bpe-selection-bar" hidden></div>

	<div class="ajsb-bpe-grid-wrap" id="ajsb-bpe-grid-wrap">
		<table class="ajsb-bpe-grid" id="ajsb-bpe-grid" role="grid" aria-label="<?php esc_attr_e( 'Products', 'ajsb-woo-bulk-product-editor' ); ?>">
			<colgroup></colgroup>
			<thead></thead>
			<tbody></tbody>
		</table>
		<div class="ajsb-bpe-empty" id="ajsb-bpe-empty" hidden><?php esc_html_e( 'No products match your search and filters.', 'ajsb-woo-bulk-product-editor' ); ?></div>
		<div class="ajsb-bpe-loading" id="ajsb-bpe-loading" hidden><span class="spinner is-active"></span></div>
	</div>

	<div class="ajsb-bpe-footer" id="ajsb-bpe-footer"></div>
	<div class="screen-reader-text" id="ajsb-bpe-live" aria-live="polite"></div>
</div>
