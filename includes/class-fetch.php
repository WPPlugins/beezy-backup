<?php
namespace BeezyBackup;

defined( 'ABSPATH' ) || exit;

/**
 * Job (and shared helper) that downloads archives from remote storage into
 * the local backup directory, e.g. before a restore or a browser download.
 */
final class Fetch {

	/**
	 * @return Job|\WP_Error
	 */
	public static function start( $set_nonce, array $names ) {
		if ( Job::active() ) {
			return new \WP_Error( 'beezy_backup_busy', __( 'Another backup or restore is already running.', 'beezy-backup' ) );
		}
		$job = Job::create( 'fetch', array( 'fetch' ), array( 'set' => $set_nonce, 'names' => array_values( $names ) ) );
		Runner::start( $job );
		return $job;
	}

	public static function run_step( Job $job, $step, $deadline ) {
		if ( 'fetch' === $step ) {
			return self::fetch( $job, $job->data['set'], $job->data['names'], $deadline );
		}
		return true;
	}

	/**
	 * Download missing archives. Returns true when all are local.
	 */
	public static function fetch( Job $job, $set_nonce, array $names, $deadline ) {
		$set     = History::get( $set_nonce );
		$remotes = (array) ( $set['remotes'] ?? array() );
		$f       = $job->data['fetch'] ?? array(
			'i'     => 0,
			'state' => array(),
			'pid'   => 0,
		);

		while ( $f['i'] < count( $names ) && microtime( true ) < $deadline ) {
			$name  = $names[ $f['i'] ];
			$local = Paths::backup_dir() . '/' . $name;
			$part  = $local . '.part';

			if ( is_file( $local ) && empty( $f['state'] ) ) {
				++$f['i'];
				continue;
			}
			if ( ! isset( $remotes[ $f['pid'] ] ) ) {
				throw new \RuntimeException( esc_html( sprintf( 'Archive %s is not available locally or on any configured remote storage.', $name ) ) );
			}
			$pid = $remotes[ $f['pid'] ];
			$p   = Storage_Registry::get( $pid );
			if ( ! $p || ! $p->is_configured() ) {
				++$f['pid'];
				continue;
			}
			if ( empty( $f['state'] ) ) {
				$job->log( sprintf( 'Downloading %s from %s.', $name, $p::label() ) );
			}
			$job->progress( sprintf( /* translators: %s: value */ __( 'Downloading %s…', 'beezy-backup' ), $name ), $f['i'] / max( 1, count( $names ) ) * 100 );
			try {
				$done = $p->download( $name, $part, $f['state'], $deadline );
			} catch ( \Throwable $e ) {
				$job->log( sprintf( 'Download from %s failed: %s', $p::label(), $e->getMessage() ), 'warning' );
				@unlink( $part ); // phpcs:ignore
				$f['state'] = array();
				++$f['pid']; // Try the next remote.
				continue;
			}
			if ( $done ) {
				Paths::move( $part, $local );
				$job->data['fetched'][] = $name;
				$job->log( sprintf( 'Downloaded %s (%s).', $name, size_format( filesize( $local ) ) ) );
				$f = array(
					'i'     => $f['i'] + 1,
					'state' => array(),
					'pid'   => 0,
				);
			}
			$job->data['fetch'] = $f;
			$job->save();
		}

		$job->data['fetch'] = $f;
		if ( $f['i'] >= count( $names ) ) {
			unset( $job->data['fetch'] );
			return true;
		}
		return false;
	}
}
