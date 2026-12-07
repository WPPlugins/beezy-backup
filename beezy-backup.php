<?php
/**
 * Plugin Name:       Beezy Backup
 * Plugin URI:        https://beezycode.com/plugins/beezy-backup/
 * Description:       Scheduled backups of your database and files to Google Drive, Dropbox, any S3-compatible storage (Amazon S3, Backblaze B2, Cloudflare R2, Wasabi…), FTP or email. One-click restore and site migration.
 * Version:           1.0.7
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            BeezyCode
 * Author URI:        https://beezycode.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       beezy-backup
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'BEEZY_BACKUP_VERSION' ) ) {
	return; // Another copy is already loaded.
}

define( 'BEEZY_BACKUP_VERSION', '1.0.7' );
define( 'BEEZY_BACKUP_FILE', __FILE__ );
define( 'BEEZY_BACKUP_DIR', plugin_dir_path( __FILE__ ) );
define( 'BEEZY_BACKUP_URL', plugin_dir_url( __FILE__ ) );
define( 'BEEZY_BACKUP_BASENAME', plugin_basename( __FILE__ ) );

/**
 * PSR-4-ish autoloader following WordPress file naming:
 * BeezyBackup\Db_Dumper          -> includes/class-db-dumper.php
 * BeezyBackup\Storage\Dropbox    -> includes/storage/class-dropbox.php
 */
spl_autoload_register(
	static function ( $class ) {
		if ( 0 !== strpos( $class, 'BeezyBackup\\' ) ) {
			return;
		}
		$parts = explode( '\\', substr( $class, strlen( 'BeezyBackup\\' ) ) );
		$name  = array_pop( $parts );
		$dir   = $parts ? strtolower( implode( '/', $parts ) ) . '/' : '';
		$file  = BEEZY_BACKUP_DIR . 'includes/' . $dir . 'class-' . strtolower( str_replace( '_', '-', $name ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( 'BeezyBackup\\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'BeezyBackup\\Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'BeezyBackup\\Plugin', 'instance' ) );
