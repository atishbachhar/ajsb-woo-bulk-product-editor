<?php
/**
 * Bulk Actions tab.
 *
 * @package AJSB_BPE
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="ajsb-bpe-columns-2">
	<section class="ajsb-bpe-card">
		<h2><?php esc_html_e( 'Run a bulk operation', 'ajsb-woo-bulk-product-editor' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Apply one change to every product in the store or every product matching a saved filter. To work on hand-picked products, select them in the Product Editor and use "Bulk edit" there.', 'ajsb-woo-bulk-product-editor' ); ?>
		</p>
		<div id="ajsb-bpe-bulk-page"></div>
	</section>
	<section class="ajsb-bpe-card">
		<h2><?php esc_html_e( 'Recent operations', 'ajsb-woo-bulk-product-editor' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Bulk operations and imports can be reverted. A product changed again since is left as it is.', 'ajsb-woo-bulk-product-editor' ); ?></p>
		<div id="ajsb-bpe-batches"></div>
	</section>
</div>
