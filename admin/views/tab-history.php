<?php
/**
 * History tab.
 *
 * @package AJSB_BPE
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="ajsb-bpe-card">
	<h2><?php esc_html_e( 'Change history', 'ajsb-woo-bulk-product-editor' ); ?></h2>
	<p class="description">
		<?php
		if ( AJSB_BPE\Settings::get( 'history_log' ) ) {
			printf(
				/* translators: %d: number of days */
				esc_html__( 'Every change made with this editor, with its previous and new value. Entries are kept for %d days.', 'ajsb-woo-bulk-product-editor' ),
				(int) AJSB_BPE\Settings::get( 'history_retention' )
			);
		} else {
			esc_html_e( 'Change history is turned off in the settings, so new changes are not recorded.', 'ajsb-woo-bulk-product-editor' );
		}
		?>
	</p>
	<div id="ajsb-bpe-history-page"></div>
</section>
