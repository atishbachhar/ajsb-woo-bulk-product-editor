<?php
/**
 * Import / Export tab.
 *
 * @package AJSB_BPE
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="ajsb-bpe-columns-2">
	<section class="ajsb-bpe-card">
		<h2><?php esc_html_e( 'Export products', 'ajsb-woo-bulk-product-editor' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Download products as a CSV file. The file uses the same format the importer reads, so you can edit it in a spreadsheet and import it back.', 'ajsb-woo-bulk-product-editor' ); ?></p>
		<div id="ajsb-bpe-export-page"></div>
	</section>
	<section class="ajsb-bpe-card">
		<h2><?php esc_html_e( 'Import products', 'ajsb-woo-bulk-product-editor' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Update existing products from a CSV file, matched by ID or SKU. New products are created only when you choose to.', 'ajsb-woo-bulk-product-editor' ); ?></p>
		<div id="ajsb-bpe-import-page"></div>
	</section>
</div>
