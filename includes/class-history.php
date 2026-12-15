<?php
/**
 * Change history: every edit made through the plugin, with old and new values.
 *
 * @package AJSB_BPE
 */

namespace AJSB_BPE;

defined( 'ABSPATH' ) || exit;

/**
 * Stores and queries the change log in the plugin's own table.
 */
final class History {

	/**
	 * Table name.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'ajsb_bpe_history';
	}

	/**
	 * Create or upgrade the table.
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				batch_id varchar(40) NOT NULL DEFAULT '',
				context varchar(20) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				product_id bigint(20) unsigned NOT NULL DEFAULT 0,
				parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
				field varchar(64) NOT NULL DEFAULT '',
				old_value longtext NULL,
				new_value longtext NULL,
				created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				reverted tinyint(1) NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY batch_id (batch_id),
				KEY product_id (product_id),
				KEY created_at (created_at)
			) {$charset};"
		);
		update_option( 'ajsb_bpe_db_version', AJSB_BPE_DB_VERSION, false );
	}

	/**
	 * Is logging switched on?
	 */
	public static function enabled(): bool {
		return (bool) Settings::get( 'history_log' );
	}

	/**
	 * Record one change.
	 *
	 * @param array<string,mixed> $entry batch_id, context, product_id, parent_id, field, old, new.
	 */
	public static function log( array $entry ): void {
		global $wpdb;
		if ( ! self::enabled() ) {
			return;
		}
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- plugin's own table.
			self::table(),
			array(
				'batch_id'   => substr( (string) ( $entry['batch_id'] ?? '' ), 0, 40 ),
				'context'    => substr( (string) ( $entry['context'] ?? 'inline' ), 0, 20 ),
				'user_id'    => get_current_user_id(),
				'product_id' => (int) ( $entry['product_id'] ?? 0 ),
				'parent_id'  => (int) ( $entry['parent_id'] ?? 0 ),
				'field'      => substr( (string) ( $entry['field'] ?? '' ), 0, 64 ),
				'old_value'  => wp_json_encode( $entry['old'] ?? null ),
				'new_value'  => wp_json_encode( $entry['new'] ?? null ),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Paged list of entries.
	 *
	 * @param array<string,mixed> $args product_id, batch_id, context, user_id, page, per_page.
	 * @return array{entries: array<int,array<string,mixed>>, total: int}
	 */
	public static function query( array $args ): array {
		global $wpdb;
		$per_page = min( 200, max( 10, (int) ( $args['per_page'] ?? 50 ) ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$product  = (int) ( $args['product_id'] ?? 0 );
		$batch    = (string) ( $args['batch_id'] ?? '' );
		$context  = (string) ( $args['context'] ?? '' );
		$user     = (int) ( $args['user_id'] ?? 0 );

		$table    = self::table();
		$offset   = ( $page - 1 ) * $per_page;

		// An empty filter value turns its condition into a constant TRUE, which MySQL folds away.

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- custom table; results change with every edit.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE (%d = 0 OR product_id = %d OR parent_id = %d) AND (%s = '' OR batch_id = %s) AND (%s = '' OR context = %s) AND (%d = 0 OR user_id = %d)",
				$table,
				$product,
				$product,
				$product,
				$batch,
				$batch,
				$context,
				$context,
				$user,
				$user
			)
		);
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE (%d = 0 OR product_id = %d OR parent_id = %d) AND (%s = '' OR batch_id = %s) AND (%s = '' OR context = %s) AND (%d = 0 OR user_id = %d) ORDER BY id DESC LIMIT %d OFFSET %d",
				$table,
				$product,
				$product,
				$product,
				$batch,
				$batch,
				$context,
				$context,
				$user,
				$user,
				$per_page,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable

		return array(
			'entries' => array_map( array( self::class, 'format' ), $rows ? $rows : array() ),
			'total'   => $total,
		);
	}

	/**
	 * Recent batches (bulk operations, imports, reverts) with their size.
	 *
	 * @param int      $limit    How many.
	 * @param string[] $contexts Contexts to include.
	 * @return array<int,array<string,mixed>>
	 */
	public static function batches( int $limit = 20, array $contexts = array( 'bulk', 'import', 'revert' ) ): array {
		global $wpdb;
		$contexts = array_values( array_slice( $contexts ? $contexts : array( 'bulk' ), 0, 3 ) );
		$contexts = array_pad( $contexts, 3, $contexts[0] );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- custom table; results change with every edit.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT batch_id, MIN(context) AS context, MIN(user_id) AS user_id, MIN(field) AS field, MIN(created_at) AS created_at,
					COUNT(*) AS changes, COUNT(DISTINCT product_id) AS products, SUM(reverted) AS reverted, MAX(id) AS last_id
				FROM %i WHERE context IN (%s, %s, %s) AND batch_id <> ''
				GROUP BY batch_id ORDER BY last_id DESC LIMIT %d",
				self::table(),
				$contexts[0],
				$contexts[1],
				$contexts[2],
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable
		$out = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$user  = get_userdata( (int) $row['user_id'] );
			$out[] = array(
				'batch_id'   => $row['batch_id'],
				'context'    => $row['context'],
				'field'      => $row['field'],
				'field_label' => self::field_label( $row['field'] ),
				'user'       => $user ? $user->display_name : __( 'Unknown', 'ajsb-woo-bulk-product-editor' ),
				'created_at' => get_date_from_gmt( $row['created_at'], 'Y-m-d H:i' ),
				'changes'    => (int) $row['changes'],
				'products'   => (int) $row['products'],
				'reverted'   => (int) $row['reverted'],
			);
		}
		return $out;
	}

	/**
	 * One entry.
	 *
	 * @param int $id Entry ID.
	 * @return array<string,mixed>|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
		return $row ? self::format( $row ) : null;
	}

	/**
	 * Entry IDs in a batch, newest first (the order they must be undone in).
	 *
	 * @param string $batch_id Batch ID.
	 * @return int[]
	 */
	public static function batch_entry_ids( string $batch_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE batch_id = %s AND reverted = 0 ORDER BY id DESC', self::table(), $batch_id ) );
		return array_map( 'intval', $ids );
	}

	/**
	 * Mark entries as reverted.
	 *
	 * @param int $id Entry ID.
	 */
	public static function mark_reverted( int $id ): void {
		global $wpdb;
		$wpdb->update( self::table(), array( 'reverted' => 1 ), array( 'id' => $id ), array( '%d' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Delete entries older than N days.
	 *
	 * @param int $days Retention in days.
	 */
	public static function purge( int $days ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', self::table(), gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS ) ) );
	}

	/**
	 * Human label for a field key.
	 *
	 * @param string $field Field key.
	 */
	public static function field_label( string $field ): string {
		if ( '_created' === $field ) {
			return __( 'Product created', 'ajsb-woo-bulk-product-editor' );
		}
		$columns = Product_Editor::columns();
		return isset( $columns[ $field ] ) ? $columns[ $field ]['label'] : $field;
	}

	/**
	 * Decode and enrich a database row.
	 *
	 * @param array<string,mixed> $row Row.
	 * @return array<string,mixed>
	 */
	private static function format( array $row ): array {
		$user  = get_userdata( (int) $row['user_id'] );
		$old   = json_decode( (string) $row['old_value'], true );
		$new   = json_decode( (string) $row['new_value'], true );
		$field = (string) $row['field'];
		return array(
			'id'          => (int) $row['id'],
			'batch_id'    => $row['batch_id'],
			'context'     => $row['context'],
			'user'        => $user ? $user->display_name : __( 'Unknown', 'ajsb-woo-bulk-product-editor' ),
			'user_id'     => (int) $row['user_id'],
			'product_id'  => (int) $row['product_id'],
			'parent_id'   => (int) $row['parent_id'],
			'product'     => self::product_title( (int) $row['product_id'] ),
			'field'       => $field,
			'field_label' => self::field_label( $field ),
			'old'         => $old,
			'new'         => $new,
			'old_display' => Product_Editor::display_text( $field, $old ),
			'new_display' => Product_Editor::display_text( $field, $new ),
			'created_at'  => get_date_from_gmt( $row['created_at'], 'Y-m-d H:i:s' ),
			'reverted'    => (bool) $row['reverted'],
		);
	}

	/**
	 * Product title for display, cached per request.
	 *
	 * @param int $id Product ID.
	 */
	private static function product_title( int $id ): string {
		static $titles = array();
		if ( ! isset( $titles[ $id ] ) ) {
			$product        = wc_get_product( $id );
			$titles[ $id ] = $product ? wp_strip_all_tags( $product->get_name() ) : sprintf( /* translators: %d: product ID */ __( 'Deleted product #%d', 'ajsb-woo-bulk-product-editor' ), $id );
		}
		return $titles[ $id ];
	}
}
