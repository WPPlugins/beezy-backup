<?php
namespace BeezyBackup;

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin bootstrap. Wires hooks; holds no business logic.
 */
final class Plugin {

	/** @var Plugin|null */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {

		Scheduler::init();
		Runner::init();
		Multisite::init();

		if ( is_admin() || wp_doing_ajax() ) {
			add_action( 'admin_init', array( Paths::class, 'repair_plugin_dir' ) );
			Admin::init();
			Ajax::init();
		}

		/**
		 * Fires once Beezy Backup is fully loaded. Add-ons (e.g. Beezy Backup Pro) hook here.
		 */
		do_action( 'beezy_backup_loaded' );
	}

	public static function activate() {
		Paths::repair_plugin_dir();
		Paths::ensure_backup_dir();
		if ( false === get_option( Settings::OPTION ) ) {
			add_option( Settings::OPTION, Settings::defaults(), '', 'no' );
		}
		Scheduler::reschedule();
	}

	public static function deactivate() {
		Scheduler::clear();
		wp_unschedule_hook( 'beezy_backup_resume' );
	}

	/**
	 * Whether the Pro add-on is active and licensed. Pro filters this to true.
	 */
	public static function is_pro() {
		return (bool) apply_filters( 'beezy_backup_is_pro', false );
	}

	public static function pro_url( $campaign = 'plugin' ) {
		return 'https://beezycode.com/plugins/beezy-backup/?utm_source=wp-admin&utm_medium=' . rawurlencode( $campaign ) . '&utm_campaign=beezy-backup-free';
	}
}
