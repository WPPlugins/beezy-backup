<?php
/**
 * Uninstall: remove settings, history and schedules. Backup archives are kept
 * on disk and on remote storage on purpose — delete them manually if needed.
 *
 * @package BeezyBackup
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$beezy_backup_options = array(
	'beezy_backup_settings',
	'beezy_backup_storage',
	'beezy_backup_history',
	'beezy_backup_dir',
	'beezy_backup_pending_scheduled',
	'beezy_backup_notice_dismissed',
);
foreach ( $beezy_backup_options as $beezy_backup_option ) {
	delete_option( $beezy_backup_option );
}

$beezy_backup_hooks = array( 'beezy_backup_cron_files', 'beezy_backup_cron_db', 'beezy_backup_cron_both', 'beezy_backup_resume' );
foreach ( $beezy_backup_hooks as $beezy_backup_hook ) {
	wp_unschedule_hook( $beezy_backup_hook );
}
