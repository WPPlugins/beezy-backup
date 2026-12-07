<?php
namespace BeezyBackup;

defined( 'ABSPATH' ) || exit;

/**
 * WP-Cron schedules for automatic file and database backups.
 */
final class Scheduler {

	const HOOK_FILES = 'beezy_backup_cron_files';
	const HOOK_DB    = 'beezy_backup_cron_db';
	const HOOK_BOTH  = 'beezy_backup_cron_both';

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ); // phpcs:ignore
		add_action( self::HOOK_FILES, array( __CLASS__, 'run_files' ) );
		add_action( self::HOOK_DB, array( __CLASS__, 'run_db' ) );
		add_action( self::HOOK_BOTH, array( __CLASS__, 'run_both' ) );
		add_action( 'beezy_backup_backup_finished', array( __CLASS__, 'maybe_run_pending' ) );
	}

	/** schedule key => [label, interval seconds]. */
	public static function schedule_options() {
		return apply_filters(
			'beezy_backup_schedule_options',
			array(
				'manual'          => array( __( 'Manual', 'beezy-backup' ), 0 ),
				'beezy_backup_every1h'     => array( __( 'Every hour', 'beezy-backup' ), HOUR_IN_SECONDS ),
				'beezy_backup_every2h'     => array( __( 'Every 2 hours', 'beezy-backup' ), 2 * HOUR_IN_SECONDS ),
				'beezy_backup_every4h'     => array( __( 'Every 4 hours', 'beezy-backup' ), 4 * HOUR_IN_SECONDS ),
				'beezy_backup_every8h'     => array( __( 'Every 8 hours', 'beezy-backup' ), 8 * HOUR_IN_SECONDS ),
				'beezy_backup_every12h'    => array( __( 'Every 12 hours', 'beezy-backup' ), 12 * HOUR_IN_SECONDS ),
				'daily'           => array( __( 'Daily', 'beezy-backup' ), DAY_IN_SECONDS ),
				'weekly'          => array( __( 'Weekly', 'beezy-backup' ), WEEK_IN_SECONDS ),
				'beezy_backup_fortnightly' => array( __( 'Fortnightly', 'beezy-backup' ), 2 * WEEK_IN_SECONDS ),
				'beezy_backup_monthly'     => array( __( 'Monthly', 'beezy-backup' ), 30 * DAY_IN_SECONDS ),
			)
		);
	}

	/**
	 * The same intervals with English labels, for code that reads cron
	 * schedules before init (translations may only load from init on).
	 */
	public static function schedule_intervals() {
		return apply_filters(
			'beezy_backup_schedule_intervals',
			array(
				'beezy_backup_every1h'     => array( 'Every hour', HOUR_IN_SECONDS ),
				'beezy_backup_every2h'     => array( 'Every 2 hours', 2 * HOUR_IN_SECONDS ),
				'beezy_backup_every4h'     => array( 'Every 4 hours', 4 * HOUR_IN_SECONDS ),
				'beezy_backup_every8h'     => array( 'Every 8 hours', 8 * HOUR_IN_SECONDS ),
				'beezy_backup_every12h'    => array( 'Every 12 hours', 12 * HOUR_IN_SECONDS ),
				'beezy_backup_fortnightly' => array( 'Fortnightly', 2 * WEEK_IN_SECONDS ),
				'beezy_backup_monthly'     => array( 'Monthly', 30 * DAY_IN_SECONDS ),
			)
		);
	}

	public static function cron_schedules( $schedules ) {
		$list = did_action( 'init' ) ? self::schedule_options() : self::schedule_intervals();
		foreach ( $list as $key => list( $label, $interval ) ) {
			if ( $interval && ! isset( $schedules[ $key ] ) ) {
				$schedules[ $key ] = array(
					'interval' => $interval,
					'display'  => $label,
				);
			}
		}
		return $schedules;
	}

	public static function clear() {
		wp_clear_scheduled_hook( self::HOOK_FILES );
		wp_clear_scheduled_hook( self::HOOK_DB );
		wp_clear_scheduled_hook( self::HOOK_BOTH );
	}

	public static function reschedule() {
		self::clear();
		$files = Settings::get( 'files_schedule' );
		$db    = Settings::get( 'db_schedule' );
		$opts  = self::schedule_options();

		/**
		 * Filter the first run timestamp (Pro uses this for "run at a set time").
		 */
		$first = static function ( $type, $schedule ) {
			return (int) apply_filters( 'beezy_backup_schedule_first_run', time() + 10 * MINUTE_IN_SECONDS, $type, $schedule );
		};

		if ( 'manual' !== $files && $files === $db && isset( $opts[ $files ] ) ) {
			wp_schedule_event( $first( 'both', $files ), $files, self::HOOK_BOTH );
			return;
		}
		if ( 'manual' !== $files && isset( $opts[ $files ] ) ) {
			wp_schedule_event( $first( 'files', $files ), $files, self::HOOK_FILES );
		}
		if ( 'manual' !== $db && isset( $opts[ $db ] ) ) {
			wp_schedule_event( $first( 'db', $db ), $db, self::HOOK_DB );
		}
	}

	public static function next_run( $type ) {
		$hook = 'files' === $type ? self::HOOK_FILES : self::HOOK_DB;
		$ts   = wp_next_scheduled( $hook );
		if ( ! $ts ) {
			$ts = wp_next_scheduled( self::HOOK_BOTH );
		}
		return $ts;
	}

	public static function run_files() {
		self::run( false, true );
	}

	public static function run_db() {
		self::run( true, false );
	}

	public static function run_both() {
		self::run( true, true );
	}

	private static function run( $db, $files ) {
		$args = array(
			'db'       => $db,
			'entities' => $files ? Settings::get( 'entities' ) : array(),
			'remote'   => true,
			'label'    => 'scheduled',
		);
		$r = Backup::start( $args );
		if ( is_wp_error( $r ) && 'beezy_backup_busy' === $r->get_error_code() ) {
			// Run once the current job ends.
			update_option( 'beezy_backup_pending_scheduled', $args, false );
		}
	}

	public static function maybe_run_pending() {
		$pending = get_option( 'beezy_backup_pending_scheduled' );
		if ( $pending ) {
			delete_option( 'beezy_backup_pending_scheduled' );
			Backup::start( $pending );
		}
	}
}
