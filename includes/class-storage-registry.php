<?php
namespace BeezyBackup;

defined( 'ABSPATH' ) || exit;

/**
 * Registry of remote storage providers. Pro registers more via the
 * `beezy_backup_storage_providers` filter (id => class extending Storage\Provider).
 */
final class Storage_Registry {

	/** @var array<string,Storage\Provider> */
	private static $instances = array();

	public static function providers() {
		return apply_filters(
			'beezy_backup_storage_providers',
			array(
				'gdrive'  => Storage\Google_Drive::class,
				'dropbox' => Storage\Dropbox::class,
				's3'      => Storage\S3::class,
				'ftp'     => Storage\Ftp::class,
				'email'   => Storage\Email::class,
			)
		);
	}

	/**
	 * Providers advertised in the free UI but only available in Pro.
	 */
	public static function pro_only() {
		if ( Plugin::is_pro() ) {
			return array();
		}
		return array(
			'onedrive' => 'Microsoft OneDrive',
			'sftp'     => 'SFTP / SCP',
			'webdav'   => 'WebDAV (Nextcloud, ownCloud)',
			'pcloud'   => 'pCloud',
			'azure'    => 'Microsoft Azure',
			'gcs'      => 'Google Cloud Storage',
		);
	}

	/** @return Storage\Provider|null */
	public static function get( $id ) {
		if ( isset( self::$instances[ $id ] ) ) {
			return self::$instances[ $id ];
		}
		$all = self::providers();
		if ( ! isset( $all[ $id ] ) || ! class_exists( $all[ $id ] ) ) {
			return null;
		}
		$class                  = $all[ $id ];
		self::$instances[ $id ] = new $class( Settings::storage( $id ) );
		return self::$instances[ $id ];
	}

	public static function flush() {
		self::$instances = array();
	}
}
