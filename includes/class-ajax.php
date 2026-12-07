<?php
namespace BeezyBackup;

defined( 'ABSPATH' ) || exit;

/**
 * Admin AJAX endpoints.
 */
final class Ajax {

	public static function init() {
		$actions = array( 'backup_now', 'status', 'cancel', 'restore', 'delete_set', 'download_prepare', 'upload_chunk', 'rescan', 'test_storage', 'log', 'disconnect' );
		foreach ( $actions as $a ) {
			add_action( 'wp_ajax_beezy_backup_' . $a, array( __CLASS__, $a ) );
		}
		add_action( 'wp_ajax_beezy_backup_download', array( __CLASS__, 'download' ) );
		// Restore status must keep working after the users table was replaced.
		add_action( 'wp_ajax_beezy_backup_job_status', array( __CLASS__, 'job_status' ) );
		add_action( 'wp_ajax_nopriv_beezy_backup_job_status', array( __CLASS__, 'job_status' ) );
	}

	private static function guard() {
		if ( ! current_user_can( Admin::cap() ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'beezy-backup' ) ), 403 );
		}
		check_ajax_referer( 'beezy_backup_ajax', '_ajax_nonce' );
	}

	/**
	 * Read a POST field. Callers run guard() (capability + nonce) first.
	 * Scalars are sanitized as text; arrays are sanitized recursively.
	 * Storage credential fields are sanitized per field by the provider.
	 */
	private static function post( $key, $default = '' ) {
		if ( ! isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
			return $default;
		}
		$value = wp_unslash( $_POST[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in guard(); sanitized below.
		return self::clean( $value );
	}

	/**
	 * Storage credentials (passwords, secret keys) must reach
	 * Admin::sanitize_storage() untouched: it sanitizes each field by type.
	 */
	private static function storage_fields() {
		if ( ! isset( $_POST['fields'] ) || ! is_array( $_POST['fields'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
			return array();
		}
		return map_deep( wp_unslash( $_POST['fields'] ), array( Admin::class, 'clean_secret' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in guard(); cleaned by map_deep( clean_secret ), then sanitized per field type by Admin::sanitize_storage().
	}

	private static function clean( $value ) {
		if ( is_array( $value ) ) {
			return array_map( array( __CLASS__, 'clean' ), $value );
		}
		return sanitize_textarea_field( (string) $value );
	}

	private static function job_response( $job ) {
		if ( is_wp_error( $job ) ) {
			wp_send_json_error( array( 'message' => $job->get_error_message() ) );
		}
		wp_send_json_success(
			array(
				'nonce' => $job->nonce,
				'key'   => $job->secret,
				'type'  => $job->type,
			)
		);
	}

	public static function backup_now() {
		self::guard();
		$entities = array_map( 'sanitize_key', (array) self::post( 'entities', array() ) );
		self::job_response(
			Backup::start(
				array(
					'db'       => '1' === self::post( 'db' ),
					'entities' => '1' === self::post( 'files' ) ? $entities : array(),
					'remote'   => '1' === self::post( 'remote' ),
					'label'    => 'manual',
				)
			)
		);
	}

	public static function status() {
		self::guard();
		$nonce = sanitize_key( self::post( 'nonce' ) );
		$job   = $nonce ? Job::load( $nonce ) : Job::active();
		if ( ! $job ) {
			wp_send_json_success( array( 'status' => 'none' ) );
		}
		Runner::nudge( $job );
		wp_send_json_success( Job::load( $job->nonce )->to_status() );
	}

	/**
	 * Status by job secret (no login needed) — used while a restore runs,
	 * because the database swap can invalidate the current session.
	 */
	public static function job_status() {
		$job = Job::load( sanitize_key( self::post( 'nonce' ) ) );
		$key = sanitize_text_field( self::post( 'key' ) );
		if ( ! $job || '' === $key || ! hash_equals( (string) $job->secret, $key ) ) {
			wp_send_json_error( array( 'message' => 'Invalid job.' ), 403 );
		}
		Runner::nudge( $job );
		$status = Job::load( $job->nonce )->to_status();
		if ( 'running' !== $status['status'] ) {
			// Job finished: the secret has done its job.
			$done         = Job::load( $job->nonce );
			$done->secret = '';
			$done->save();
		}
		wp_send_json_success( $status );
	}

	public static function cancel() {
		self::guard();
		$job = Job::load( sanitize_key( self::post( 'nonce' ) ) );
		if ( $job && 'running' === $job->status ) {
			Runner::cancel( $job );
		}
		wp_send_json_success();
	}

	public static function restore() {
		self::guard();
		$entities = array_map( 'sanitize_key', (array) self::post( 'entities', array() ) );
		self::job_response( Restore::start( sanitize_key( self::post( 'set' ) ), $entities ) );
	}

	public static function delete_set() {
		self::guard();
		$nonce = sanitize_key( self::post( 'set' ) );
		$a     = Job::active();
		if ( $a && $a->nonce === $nonce ) {
			wp_send_json_error( array( 'message' => __( 'This backup is still running.', 'beezy-backup' ) ) );
		}
		History::delete_archives( $nonce );
		History::remove( $nonce );
		wp_send_json_success();
	}

	private static function set_for_archive( $name ) {
		$p = Paths::parse_archive_name( $name );
		if ( ! $p ) {
			return null;
		}
		$set = History::get( $p['nonce'] );
		if ( ! $set ) {
			return null;
		}
		foreach ( History::archives( $set ) as $names ) {
			if ( in_array( $name, $names, true ) ) {
				return $p['nonce'];
			}
		}
		return null;
	}

	/**
	 * Returns a download URL if the archive is local, or starts a fetch job.
	 */
	public static function download_prepare() {
		self::guard();
		$name  = sanitize_file_name( self::post( 'name' ) );
		$nonce = self::set_for_archive( $name );
		if ( ! $nonce ) {
			wp_send_json_error( array( 'message' => __( 'Unknown archive.', 'beezy-backup' ) ) );
		}
		if ( History::is_local( $name ) ) {
			wp_send_json_success(
				array(
					'url' => add_query_arg(
						array(
							'action'      => 'beezy_backup_download',
							'name'        => rawurlencode( $name ),
							'_ajax_nonce' => wp_create_nonce( 'beezy_backup_download' ),
						),
						admin_url( 'admin-ajax.php' )
					),
				)
			);
		}
		self::job_response( Fetch::start( $nonce, array( $name ) ) );
	}

	public static function download() {
		if ( ! current_user_can( Admin::cap() ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		check_ajax_referer( 'beezy_backup_download' );
		$name = isset( $_GET['name'] ) ? sanitize_file_name( wp_unslash( $_GET['name'] ) ) : '';
		$path = Paths::backup_dir() . '/' . $name;
		if ( ! Paths::parse_archive_name( $name ) || ! is_file( $path ) ) {
			wp_die( esc_html__( 'File not found.', 'beezy-backup' ), '', array( 'response' => 404 ) );
		}
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		$fh = fopen( $path, 'rb' ); // phpcs:ignore
		while ( ! feof( $fh ) ) {
			echo fread( $fh, 1048576 ); // phpcs:ignore
			flush();
		}
		fclose( $fh ); // phpcs:ignore
		exit;
	}

	/**
	 * Chunked upload of archives (e.g. from another site for migration).
	 */
	public static function upload_chunk() {
		self::guard();
		$name   = sanitize_file_name( self::post( 'name' ) );
		$offset = (int) self::post( 'offset', 0 );
		$total  = (int) self::post( 'total', 0 );
		if ( ! Paths::parse_archive_name( $name ) ) {
			wp_send_json_error( array( 'message' => __( 'This does not look like a Beezy Backup archive (backup_YYYY-MM-DD-HHMM_site_xxxxxxxxxxxx-db.gz / -plugins.zip …).', 'beezy-backup' ) ) );
		}
		$tmp_name = isset( $_FILES['chunk']['tmp_name'] ) ? sanitize_text_field( $_FILES['chunk']['tmp_name'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in guard(); temp path from PHP, verified with is_uploaded_file().
		if ( '' === $tmp_name || ! is_uploaded_file( $tmp_name ) ) {
			wp_send_json_error( array( 'message' => __( 'Upload failed.', 'beezy-backup' ) ) );
		}
		Paths::ensure_backup_dir();
		$part = Paths::backup_dir() . '/' . $name . '.upload';
		clearstatcache( true, $part );
		$current = file_exists( $part ) ? filesize( $part ) : 0;
		if ( 0 === $offset ) {
			$current = 0;
		} elseif ( $offset !== $current ) {
			wp_send_json_error( array( 'message' => 'Offset mismatch.', 'expected' => $current ) );
		}
		$in  = fopen( $tmp_name, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a chunk.
		$out = fopen( $part, 0 === $offset ? 'wb' : 'ab' ); // phpcs:ignore
		if ( ! $in || ! $out ) {
			wp_send_json_error( array( 'message' => __( 'Upload failed: the backup folder is not writable.', 'beezy-backup' ) ) );
		}
		$copied = stream_copy_to_stream( $in, $out );
		fclose( $in ); // phpcs:ignore
		fclose( $out ); // phpcs:ignore
		if ( false === $copied || (int) $copied !== (int) filesize( $tmp_name ) ) {
			wp_send_json_error( array( 'message' => __( 'Upload failed: the chunk could not be saved (disk full?).', 'beezy-backup' ) ) );
		}
		clearstatcache( true, $part );
		$size = filesize( $part );
		if ( $total > 0 && $size >= $total ) {
			Paths::move( $part, Paths::backup_dir() . '/' . $name );
			History::rescan();
			wp_send_json_success( array( 'done' => true ) );
		}
		wp_send_json_success(
			array(
				'done'   => false,
				'offset' => $size,
			)
		);
	}

	public static function rescan() {
		self::guard();
		$added = History::rescan();
		if ( '1' === self::post( 'remote' ) ) {
			foreach ( Backup::active_remotes() as $pid ) {
				try {
					$added += History::rescan( Storage_Registry::get( $pid )->list_files(), $pid );
				} catch ( \Throwable $e ) {
					wp_send_json_error( array( 'message' => $e->getMessage() ) );
				}
			}
		}
		wp_send_json_success( array( 'added' => $added ) );
	}

	public static function test_storage() {
		self::guard();
		$id      = sanitize_key( self::post( 'provider' ) );
		$classes = Storage_Registry::providers();
		if ( ! isset( $classes[ $id ] ) ) {
			wp_send_json_error( array( 'message' => 'Unknown provider.' ) );
		}
		$posted = self::storage_fields();
		$opts   = array_merge( Settings::storage( $id ), Admin::sanitize_storage( $id, $posted ) );
		$class  = $classes[ $id ];
		$p      = new $class( $opts );
		try {
			if ( ! $p->is_configured() ) {
				throw new \RuntimeException( esc_html( __( 'Please fill in the required fields, or connect first (Google Drive / Dropbox).', 'beezy-backup' ) ) );
			}
			wp_send_json_success( array( 'message' => $p->test() ) );
		} catch ( \Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	public static function log() {
		self::guard();
		$nonce = sanitize_key( self::post( 'nonce' ) );
		$file  = Logger::path( $nonce );
		if ( ! preg_match( '/^[a-z0-9]{12}$/', $nonce ) || ! is_readable( $file ) ) {
			wp_send_json_success( array( 'log' => __( 'No log available for this backup.', 'beezy-backup' ) ) );
		}
		wp_send_json_success( array( 'log' => (string) file_get_contents( $file ) ) ); // phpcs:ignore
	}

	public static function disconnect() {
		self::guard();
		$p = Storage_Registry::get( sanitize_key( self::post( 'provider' ) ) );
		if ( $p && $p->uses_oauth() ) {
			$p->disconnect();
		}
		wp_send_json_success();
	}
}
