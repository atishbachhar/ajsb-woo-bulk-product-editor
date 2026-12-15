<?php
/**
 * Batch job state for bulk operations, reverts, imports and exports.
 *
 * Job state lives in a transient; large ID lists and data files live in a
 * protected folder under uploads so they never bloat the options table.
 *
 * @package AJSB_BPE
 */

namespace AJSB_BPE;

defined( 'ABSPATH' ) || exit;

/**
 * Job storage.
 */
final class Jobs {

	private const PREFIX = 'ajsb_bpe_job_';

	/**
	 * Create a job owned by the current user.
	 *
	 * @param string              $type Job type.
	 * @param array<string,mixed> $data Job data.
	 * @return array<string,mixed> The job, including its id.
	 */
	public static function create( string $type, array $data ): array {
		$job = array_merge(
			$data,
			array(
				'id'      => strtolower( wp_generate_password( 20, false, false ) ),
				'type'    => $type,
				'user'    => get_current_user_id(),
				'created' => time(),
			)
		);
		self::save( $job );
		return $job;
	}

	/**
	 * Load a job; only its owner may load it.
	 *
	 * @param mixed  $id   Job ID.
	 * @param string $type Expected type.
	 * @return array<string,mixed>|null
	 */
	public static function get( $id, string $type ): ?array {
		$id = is_string( $id ) ? preg_replace( '/[^a-z0-9]/', '', $id ) : '';
		if ( '' === $id ) {
			return null;
		}
		$job = get_transient( self::PREFIX . $id );
		if ( ! is_array( $job ) || ( $job['type'] ?? '' ) !== $type || (int) ( $job['user'] ?? 0 ) !== get_current_user_id() ) {
			return null;
		}
		return $job;
	}

	/**
	 * Persist job state.
	 *
	 * @param array<string,mixed> $job Job.
	 */
	public static function save( array $job ): void {
		set_transient( self::PREFIX . $job['id'], $job, DAY_IN_SECONDS );
	}

	/**
	 * Delete a job and its ID list file.
	 *
	 * @param array<string,mixed> $job Job.
	 */
	public static function delete( array $job ): void {
		delete_transient( self::PREFIX . $job['id'] );
		$file = self::path( $job['id'] . '.ids.json' );
		if ( is_file( $file ) ) {
			wp_delete_file( $file );
		}
	}

	/**
	 * Store the job's ID list.
	 *
	 * @param string $job_id Job ID.
	 * @param int[]  $ids    IDs.
	 */
	public static function put_ids( string $job_id, array $ids ): void {
		file_put_contents( self::path( $job_id . '.ids.json' ), wp_json_encode( array_values( array_map( 'intval', $ids ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * A slice of the job's ID list.
	 *
	 * @param string $job_id Job ID.
	 * @param int    $offset Offset.
	 * @param int    $length Length.
	 * @return int[]
	 */
	public static function slice_ids( string $job_id, int $offset, int $length ): array {
		$file = self::path( $job_id . '.ids.json' );
		if ( ! is_file( $file ) ) {
			return array();
		}
		$ids = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return is_array( $ids ) ? array_map( 'intval', array_slice( $ids, $offset, $length ) ) : array();
	}

	/**
	 * Protected working folder (uploads/ajsb-bpe), created on demand.
	 */
	public static function dir(): string {
		$upload = wp_upload_dir( null, false );
		$dir    = trailingslashit( $upload['basedir'] ) . 'ajsb-bpe';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( ! is_file( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		if ( ! is_file( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		return $dir;
	}

	/**
	 * Absolute path of a file in the working folder.
	 *
	 * @param string $name File name.
	 */
	public static function path( string $name ): string {
		return self::dir() . '/' . sanitize_file_name( $name );
	}

	/**
	 * Remove working files older than a day.
	 */
	public static function cleanup_files(): void {
		$dir   = self::dir();
		$files = array_merge( (array) glob( $dir . '/*.csv' ), (array) glob( $dir . '/*.json' ) );
		foreach ( array_filter( $files ) as $file ) {
			if ( filemtime( $file ) < time() - DAY_IN_SECONDS ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Seconds of work allowed per batch request.
	 */
	public static function time_budget(): int {
		$max = (int) ini_get( 'max_execution_time' );
		return $max > 0 ? max( 5, min( 20, (int) floor( $max * 0.6 ) ) ) : 20;
	}
}
