<?php
namespace BeezyBackup;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin settings (single non-autoloaded option) and remote storage credentials.
 */
final class Settings {

	const OPTION         = 'beezy_backup_settings';
	const STORAGE_OPTION = 'beezy_backup_storage';

	public static function defaults() {
		return array(
			'files_schedule'  => 'manual',
			'files_retain'    => 2,
			'db_schedule'     => 'manual',
			'db_retain'       => 2,
			'entities'        => array( 'plugins', 'themes', 'uploads', 'others' ),
			'exclude_uploads' => "backup*\n*backups\nbackwpup*\nwp-clone\nsnapshots\ncache",
			'exclude_others'  => "upgrade\ncache\nupdraft\nai1wm-backups\nbackup*\n*backups\ndebug.log\nwflogs",
			'split_mb'        => 400,
			'remotes'         => array(),
			'delete_local'    => 1,
			'report_email'    => '',
			'email_max_mb'    => 10,
		);
	}

	public static function all() {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		// Before 1.0.4 a single destination was stored as "remote".
		if ( ! isset( $saved['remotes'] ) && isset( $saved['remote'] ) ) {
			$saved['remotes'] = '' !== (string) $saved['remote'] ? array( (string) $saved['remote'] ) : array();
		}
		unset( $saved['remote'] );
		return wp_parse_args( $saved, self::defaults() );
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	public static function update( array $values ) {
		$all = array_merge( self::all(), $values );
		update_option( self::OPTION, $all, false );
		return $all;
	}

	/**
	 * Sanitize the settings form submission.
	 */
	public static function sanitize( array $in ) {
		$schedules = array_keys( Scheduler::schedule_options() );
		$entities  = array_keys( Paths::entities() );
		$providers = array_keys( Storage_Registry::providers() );

		$out = array(
			'files_schedule'  => in_array( $in['files_schedule'] ?? '', $schedules, true ) ? $in['files_schedule'] : 'manual',
			'db_schedule'     => in_array( $in['db_schedule'] ?? '', $schedules, true ) ? $in['db_schedule'] : 'manual',
			'files_retain'    => max( 1, min( 9999, absint( $in['files_retain'] ?? 2 ) ) ),
			'db_retain'       => max( 1, min( 9999, absint( $in['db_retain'] ?? 2 ) ) ),
			'entities'        => array_values( array_intersect( (array) ( $in['entities'] ?? array() ), $entities ) ),
			'exclude_uploads' => sanitize_textarea_field( $in['exclude_uploads'] ?? '' ),
			'exclude_others'  => sanitize_textarea_field( $in['exclude_others'] ?? '' ),
			'split_mb'        => max( 25, min( 1500, absint( $in['split_mb'] ?? 400 ) ) ),
			'delete_local'    => empty( $in['delete_local'] ) ? 0 : 1,
			'report_email'    => sanitize_email( $in['report_email'] ?? '' ),
			'email_max_mb'    => max( 1, min( 100, absint( $in['email_max_mb'] ?? 10 ) ) ),
		);

		$out['remotes'] = array_values( array_unique( array_intersect( array_map( 'strval', (array) ( $in['remotes'] ?? array() ) ), $providers ) ) );

		/**
		 * Filter the sanitized settings before they are saved.
		 *
		 * @param array $out Sanitized settings.
		 */
		return apply_filters( 'beezy_backup_sanitize_settings', $out );
	}

	/* ---------- Storage credentials ---------- */

	public static function storage( $provider_id ) {
		$all = get_option( self::STORAGE_OPTION, array() );
		return isset( $all[ $provider_id ] ) && is_array( $all[ $provider_id ] ) ? $all[ $provider_id ] : array();
	}

	public static function update_storage( $provider_id, array $values, $replace = false ) {
		$all = get_option( self::STORAGE_OPTION, array() );
		if ( ! is_array( $all ) ) {
			$all = array();
		}
		$current             = $replace ? array() : ( $all[ $provider_id ] ?? array() );
		$all[ $provider_id ] = array_merge( $current, $values );
		update_option( self::STORAGE_OPTION, $all, false );
	}
}
