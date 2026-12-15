<?php
/**
 * Screen frame: header and tabs.
 *
 * @package AJSB_BPE
 *
 * @var string $tab  Current tab.
 * @var array  $tabs Tabs.
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap ajsb-bpe-wrap">
	<header class="ajsb-bpe-header">
		<div class="ajsb-bpe-header__title">
			<span class="ajsb-bpe-logo" aria-hidden="true"><span class="dashicons dashicons-grid-view"></span></span>
			<h1><?php esc_html_e( 'AJSB Woo Bulk Product Editor', 'ajsb-woo-bulk-product-editor' ); ?></h1>
			<span class="ajsb-bpe-version"><?php echo esc_html( 'v' . AJSB_BPE_VERSION ); ?></span>
		</div>
		<nav class="ajsb-bpe-tabs" aria-label="<?php esc_attr_e( 'Sections', 'ajsb-woo-bulk-product-editor' ); ?>">
			<?php foreach ( $tabs as $ajsb_bpe_slug => $ajsb_bpe_info ) : ?>
				<a href="<?php echo esc_url( AJSB_BPE\Admin::url( $ajsb_bpe_slug ) ); ?>" class="ajsb-bpe-tab<?php echo $ajsb_bpe_slug === $tab ? ' is-active' : ''; ?>" <?php echo $ajsb_bpe_slug === $tab ? 'aria-current="page"' : ''; ?>>
					<?php echo esc_html( $ajsb_bpe_info[0] ); ?>
				</a>
			<?php endforeach; ?>
		</nav>
	</header>
	<hr class="wp-header-end">
	<main class="ajsb-bpe-main">
		<?php include AJSB_BPE_DIR . 'admin/views/tab-' . $tab . '.php'; ?>
	</main>
</div>
