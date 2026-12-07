<?php
namespace BeezyBackup;

defined( 'ABSPATH' ) || exit;

/**
 * Drives jobs forward in short, time-boxed "ticks" so large sites work on
 * shared hosting with low max_execution_time. Ticks are chained through a
 * non-blocking loopback request, with WP-Cron and the admin status poll as
 * fallbacks. A file lock prevents two ticks of the same job running at once.
 */
final class Runner {

	const MAX_TICKS = 5000;

	public static function init() {
		add_action( 'beezy_backup_resume', array( __CLASS__, 'tick' ) );
		add_action( 'wp_ajax_beezy_backup_tick', array( __CLASS__, 'ajax_tick' ) );
		add_action( 'wp_ajax_nopriv_beezy_backup_tick', array( __CLASS__, 'ajax_tick' ) );
	}

	public static function handlers() {
		return apply_filters(
			'beezy_backup_job_handlers',
			array(
				'backup'  => Backup::class,
				'restore' => Restore::class,
				'fetch'   => Fetch::class,
			)
		);
	}

	public static function budget() {
		$max = (int) ini_get( 'max_execution_time' );
		$b   = $max > 0 ? min( 25, max( 5, $max - 8 ) ) : 25;
		return (float) apply_filters( 'beezy_backup_tick_budget', $b );
	}

	/**
	 * Start a job: run the first tick soon in the background.
	 */
	public static function start( Job $job ) {
		$job->log( sprintf( 'Job %s (%s) created. Beezy Backup %s, WordPress %s, PHP %s', $job->nonce, $job->type, BEEZY_BACKUP_VERSION, get_bloginfo( 'version' ), PHP_VERSION ) );
		$job->save();
		self::schedule_resume( $job );
		self::spawn( $job );
	}

	public static function ajax_tick() {
		// phpcs:disable WordPress.Security.NonceVerification -- authenticated by per-job secret.
		$nonce = isset( $_POST['nonce'] ) ? sanitize_key( wp_unslash( $_POST['nonce'] ) ) : '';
		$key   = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		// phpcs:enable
		$job = Job::load( $nonce );
		if ( ! $job || '' === $key || ! hash_equals( (string) $job->secret, $key ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		self::tick( $nonce );
		wp_die( '', '', array( 'response' => 200 ) );
	}

	/**
	 * Run one time-boxed slice of a job.
	 *
	 * @return string running|busy|complete|failed|cancelled|missing
	 */
	public static function tick( $nonce, $budget = null ) {
		$job = Job::load( $nonce );
		if ( ! $job ) {
			return 'missing';
		}
		if ( 'running' !== $job->status ) {
			return $job->status;
		}

		$lock_file = Paths::backup_dir() . '/lock-' . $nonce;
		$lock      = @fopen( $lock_file, 'c' ); // phpcs:ignore
		if ( ! $lock || ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			return 'busy';
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore
		}
		ignore_user_abort( true );
		wp_raise_memory_limit( 'admin' );

		$job      = Job::load( $nonce ); // Reload under lock.
		$handlers = self::handlers();
		$handler  = $handlers[ $job->type ] ?? null;
		$deadline = microtime( true ) + ( null === $budget ? self::budget() : (float) $budget );

		$job->data['ticks'] = (int) ( $job->data['ticks'] ?? 0 ) + 1;
		if ( ! $handler || $job->data['ticks'] > self::MAX_TICKS ) {
			$job->log( 'Job cannot continue (unknown type or too many resumptions).', 'error' );
			$job->finish( 'failed' );
		}

		while ( 'running' === $job->status && ! $job->is_done() && microtime( true ) < $deadline ) {
			$step = $job->current_step();
			try {
				$done = call_user_func( array( $handler, 'run_step' ), $job, $step, $deadline );
			} catch ( \Throwable $e ) {
				$job->log( sprintf( 'Step "%s" failed: %s (%s:%d)', $step, $e->getMessage(), basename( $e->getFile() ), $e->getLine() ), 'error' );
				if ( method_exists( $handler, 'on_fail' ) ) {
					call_user_func( array( $handler, 'on_fail' ), $job );
				}
				$job->finish( 'failed' );
				break;
			}
			if ( 'running' !== $job->status ) {
				break; // Handler finished or cancelled the job.
			}
			if ( $done ) {
				$job->next_step();
			} else {
				$job->save();
			}
		}

		if ( 'running' === $job->status && $job->is_done() ) {
			$job->finish( 'complete' );
		}

		flock( $lock, LOCK_UN );
		fclose( $lock ); // phpcs:ignore

		if ( 'running' === $job->status ) {
			self::schedule_resume( $job );
			self::spawn( $job );
		} else {
			wp_clear_scheduled_hook( 'beezy_backup_resume', array( $job->nonce ) );
			@unlink( $lock_file ); // phpcs:ignore
			do_action( 'beezy_backup_job_finished', $job );
		}
		return $job->status;
	}

	/** Fallback in case the loopback request is blocked. */
	public static function schedule_resume( Job $job ) {
		wp_clear_scheduled_hook( 'beezy_backup_resume', array( $job->nonce ) );
		wp_schedule_single_event( time() + 60, 'beezy_backup_resume', array( $job->nonce ) );
	}

	public static function spawn( Job $job ) {
		if ( apply_filters( 'beezy_backup_disable_loopback', false ) ) {
			return;
		}
		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
				'body'      => array(
					'action' => 'beezy_backup_tick',
					'nonce'  => $job->nonce,
					'key'    => $job->secret,
				),
			)
		);
	}

	/**
	 * Called by the admin status poll: if the job looks stalled (loopback and
	 * cron both failing), push it forward from the browser's request.
	 */
	public static function nudge( Job $job ) {
		if ( 'running' === $job->status && time() - (int) $job->updated > 40 ) {
			self::tick( $job->nonce, min( 20, self::budget() ) );
		}
	}

	public static function cancel( Job $job ) {
		$job->log( 'Job cancelled by user.', 'warning' );
		$handlers = self::handlers();
		$handler  = $handlers[ $job->type ] ?? null;
		if ( $handler && method_exists( $handler, 'on_cancel' ) ) {
			call_user_func( array( $handler, 'on_cancel' ), $job );
		}
		$job->finish( 'cancelled' );
		wp_clear_scheduled_hook( 'beezy_backup_resume', array( $job->nonce ) );
	}
}
