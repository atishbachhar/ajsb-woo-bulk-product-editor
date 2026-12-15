<?php
/**
 * Settings tab (Settings API form).
 *
 * @package AJSB_BPE
 */

defined( 'ABSPATH' ) || exit;

use AJSB_BPE\Settings;
use AJSB_BPE\Product_Editor;

$ajsb_bpe_s    = Settings::all();
$ajsb_bpe_name = Settings::OPTION;

$ajsb_bpe_toggle = static function ( string $key, string $label, string $help = '' ) use ( $ajsb_bpe_s, $ajsb_bpe_name ) {
	?>
	<label class="ajsb-bpe-toggle">
		<input type="checkbox" name="<?php echo esc_attr( $ajsb_bpe_name . '[' . $key . ']' ); ?>" value="1" <?php checked( ! empty( $ajsb_bpe_s[ $key ] ) ); ?>>
		<span><?php echo esc_html( $label ); ?></span>
	</label>
	<?php if ( $help ) : ?>
		<p class="description"><?php echo esc_html( $help ); ?></p>
		<?php
	endif;
};
?>
<form method="post" action="options.php" class="ajsb-bpe-settings">
	<?php settings_fields( Settings::GROUP ); ?>

	<section class="ajsb-bpe-card">
		<h2><?php esc_html_e( 'Editing', 'ajsb-woo-bulk-product-editor' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Features', 'ajsb-woo-bulk-product-editor' ); ?></th>
				<td>
					<?php
					$ajsb_bpe_toggle( 'inline_editing', __( 'Inline editing in the grid', 'ajsb-woo-bulk-product-editor' ) );
					$ajsb_bpe_toggle( 'bulk_operations', __( 'Bulk operations', 'ajsb-woo-bulk-product-editor' ) );
					$ajsb_bpe_toggle( 'variation_editing', __( 'Variable product editing (expand rows to edit variations)', 'ajsb-woo-bulk-product-editor' ) );
					?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Saving', 'ajsb-woo-bulk-product-editor' ); ?></th>
				<td>
					<?php $ajsb_bpe_toggle( 'autosave', __( 'Save each cell as soon as it is edited', 'ajsb-woo-bulk-product-editor' ), __( 'When off, edits are collected and saved together with the "Save changes" button (Ctrl+S).', 'ajsb-woo-bulk-product-editor' ) ); ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Undo', 'ajsb-woo-bulk-product-editor' ); ?></th>
				<td>
					<?php $ajsb_bpe_toggle( 'undo', __( 'Undo and redo for recent edits', 'ajsb-woo-bulk-product-editor' ) ); ?>
					<p>
						<label>
							<?php esc_html_e( 'Steps to remember', 'ajsb-woo-bulk-product-editor' ); ?>
							<input type="number" class="small-text" min="5" max="500" name="<?php echo esc_attr( $ajsb_bpe_name ); ?>[undo_limit]" value="<?php echo esc_attr( (string) $ajsb_bpe_s['undo_limit'] ); ?>">
						</label>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Change history', 'ajsb-woo-bulk-product-editor' ); ?></th>
				<td>
					<?php $ajsb_bpe_toggle( 'history_log', __( 'Record every change with its previous and new value', 'ajsb-woo-bulk-product-editor' ), __( 'Needed to revert bulk operations and imports.', 'ajsb-woo-bulk-product-editor' ) ); ?>
					<p>
						<label>
							<?php esc_html_e( 'Keep entries for', 'ajsb-woo-bulk-product-editor' ); ?>
							<input type="number" class="small-text" min="1" max="3650" name="<?php echo esc_attr( $ajsb_bpe_name ); ?>[history_retention]" value="<?php echo esc_attr( (string) $ajsb_bpe_s['history_retention'] ); ?>">
							<?php esc_html_e( 'days', 'ajsb-woo-bulk-product-editor' ); ?>
						</label>
					</p>
				</td>
			</tr>
		</table>
	</section>

	<section class="ajsb-bpe-card">
		<h2><?php esc_html_e( 'Grid', 'ajsb-woo-bulk-product-editor' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="ajsb-bpe-per-page"><?php esc_html_e( 'Products per page', 'ajsb-woo-bulk-product-editor' ); ?></label></th>
				<td>
					<input type="number" id="ajsb-bpe-per-page" class="small-text" min="10" max="500" name="<?php echo esc_attr( $ajsb_bpe_name ); ?>[per_page]" value="<?php echo esc_attr( (string) $ajsb_bpe_s['per_page'] ); ?>">
					<p class="description"><?php esc_html_e( 'Default for users who have not picked their own.', 'ajsb-woo-bulk-product-editor' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Default visible columns', 'ajsb-woo-bulk-product-editor' ); ?></th>
				<td>
					<div class="ajsb-bpe-check-grid">
						<?php foreach ( Product_Editor::columns() as $ajsb_bpe_key => $ajsb_bpe_col ) : ?>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( $ajsb_bpe_name ); ?>[default_columns][]" value="<?php echo esc_attr( $ajsb_bpe_key ); ?>" <?php checked( in_array( $ajsb_bpe_key, (array) $ajsb_bpe_s['default_columns'], true ) || 'name' === $ajsb_bpe_key ); ?> <?php disabled( 'name' === $ajsb_bpe_key ); ?>>
								<?php echo esc_html( $ajsb_bpe_col['label'] ); ?>
							</label>
						<?php endforeach; ?>
						<input type="hidden" name="<?php echo esc_attr( $ajsb_bpe_name ); ?>[default_columns][]" value="name">
					</div>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Column preferences', 'ajsb-woo-bulk-product-editor' ); ?></th>
				<td>
					<?php $ajsb_bpe_toggle( 'remember_columns', __( 'Remember each user\'s column order, widths, visibility and page size', 'ajsb-woo-bulk-product-editor' ) ); ?>
				</td>
			</tr>
		</table>
	</section>

	<section class="ajsb-bpe-card">
		<h2><?php esc_html_e( 'Performance and access', 'ajsb-woo-bulk-product-editor' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="ajsb-bpe-batch"><?php esc_html_e( 'Batch size', 'ajsb-woo-bulk-product-editor' ); ?></label></th>
				<td>
					<input type="number" id="ajsb-bpe-batch" class="small-text" min="5" max="200" name="<?php echo esc_attr( $ajsb_bpe_name ); ?>[batch_size]" value="<?php echo esc_attr( (string) $ajsb_bpe_s['batch_size'] ); ?>">
					<p class="description"><?php esc_html_e( 'Products processed per request in bulk operations and imports. Lower it if your host times out.', 'ajsb-woo-bulk-product-editor' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Who can use the editor', 'ajsb-woo-bulk-product-editor' ); ?></th>
				<td>
					<div class="ajsb-bpe-check-grid">
						<?php foreach ( wp_roles()->roles as $ajsb_bpe_role => $ajsb_bpe_info ) : ?>
							<?php
							$ajsb_bpe_role_obj = get_role( $ajsb_bpe_role );
							if ( ! $ajsb_bpe_role_obj || ! $ajsb_bpe_role_obj->has_cap( 'edit_products' ) ) {
								continue;
							}
							?>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( $ajsb_bpe_name ); ?>[allowed_roles][]" value="<?php echo esc_attr( $ajsb_bpe_role ); ?>" <?php checked( 'administrator' === $ajsb_bpe_role || in_array( $ajsb_bpe_role, (array) $ajsb_bpe_s['allowed_roles'], true ) ); ?> <?php disabled( 'administrator' === $ajsb_bpe_role ); ?>>
								<?php echo esc_html( translate_user_role( $ajsb_bpe_info['name'] ) ); ?>
							</label>
						<?php endforeach; ?>
					</div>
					<p class="description"><?php esc_html_e( 'Only roles that can edit products are listed. Users still need permission to edit each product they change; settings are limited to store managers.', 'ajsb-woo-bulk-product-editor' ); ?></p>
				</td>
			</tr>
		</table>
	</section>

	<?php submit_button(); ?>
</form>
