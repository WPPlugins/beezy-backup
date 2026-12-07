<?php
namespace BeezyBackup;

defined( 'ABSPATH' ) || exit;

/**
 * A resumable job (backup, restore, download). State lives in a JSON file, not
 * in the database, so a database restore cannot clobber the running job.
 */
final class Job {

	public $nonce;
	public $type;
	public $status   = 'running';
	public $steps    = array();
	public $step     = 0;
	public $data     = array();
	public $created  = 0;
	public $updated  = 0;
	public $secret   = '';
	public $message  = '';
	public $percent  = 0;
	public $errors   = array();
	public $warnings = array();

	public static function create( $type, array $steps, array $data = array(), $nonce = null ) {
		$job          = new self();
		$job->nonce   = $nonce ? $nonce : Paths::new_nonce();
		$job->type    = $type;
		$job->steps   = array_values( $steps );
		$job->data    = $data;
		$job->created = time();
		$job->updated = time();
		$job->secret  = wp_generate_password( 32, false, false );
		$job->save();
		@file_put_contents( self::active_file(), $job->nonce, LOCK_EX ); // phpcs:ignore
		return $job;
	}

	public static function file( $nonce ) {
		return Paths::backup_dir() . '/job-' . $nonce . '.json';
	}

	public static function active_file() {
		return Paths::backup_dir() . '/active-job';
	}

	/** @return Job|null */
	public static function load( $nonce ) {
		if ( ! preg_match( '/^[a-z0-9]{12}$/', (string) $nonce ) ) {
			return null;
		}
		$file = self::file( $nonce );
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$raw = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$job = new self();
		foreach ( $raw as $k => $v ) {
			if ( property_exists( $job, $k ) ) {
				$job->$k = $v;
			}
		}
		return $job;
	}

	/** @return Job|null */
	public static function active() {
		$file = self::active_file();
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$job = self::load( trim( (string) file_get_contents( $file ) ) ); // phpcs:ignore
		return ( $job && 'running' === $job->status ) ? $job : null;
	}

	public function save() {
		$this->updated = time();
		$tmp           = self::file( $this->nonce ) . '.tmp';
		file_put_contents( $tmp, wp_json_encode( get_object_vars( $this ) ), LOCK_EX ); // phpcs:ignore
		// Atomic replace: readers must never see a half-written job file, which WP_Filesystem::move() (delete + rename) cannot guarantee.
		rename( $tmp, self::file( $this->nonce ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
	}

	public function current_step() {
		return $this->steps[ $this->step ] ?? null;
	}

	public function next_step() {
		++$this->step;
		unset( $this->data['cursor'] );
		$this->save();
	}

	public function is_done() {
		return 'running' !== $this->status || $this->step >= count( $this->steps );
	}

	public function log( $message, $level = 'info' ) {
		Logger::log( $this->nonce, $message, $level );
		if ( 'error' === $level ) {
			$this->errors[] = $message;
		} elseif ( 'warning' === $level ) {
			$this->warnings[] = $message;
		}
	}

	public function progress( $message, $percent = null ) {
		$this->message = $message;
		if ( null !== $percent ) {
			$this->percent = max( 0, min( 100, (int) $percent ) );
		}
	}

	public function finish( $status ) {
		$this->status = $status;
		if ( 'complete' === $status ) {
			$this->percent = 100;
		}
		$this->save();
		if ( is_readable( self::active_file() ) && trim( (string) file_get_contents( self::active_file() ) ) === $this->nonce ) { // phpcs:ignore
			@unlink( self::active_file() ); // phpcs:ignore
		}
	}

	/** Public status for the admin UI. */
	public function to_status() {
		$total = max( 1, count( $this->steps ) );
		return array(
			'nonce'    => $this->nonce,
			'type'     => $this->type,
			'status'   => $this->status,
			'step'     => $this->current_step(),
			'message'  => $this->message,
			'percent'  => $this->percent,
			'overall'  => 'running' === $this->status ? (int) floor( ( $this->step + $this->percent / 100 ) / $total * 100 ) : 100,
			'updated'  => $this->updated,
			'errors'   => $this->errors,
			'warnings' => $this->warnings,
			'log'      => Logger::tail( $this->nonce, 12 ),
		);
	}
}
