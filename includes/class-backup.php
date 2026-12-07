<?php
namespace BeezyBackup;

defined( 'ABSPATH' ) || exit;

/**
 * Backup job: database dump, file archives, upload to remote storage, retention.
 */
final class Backup {

	/**
	 * @param array $args { db: bool, entities: string[], remote: bool, label: string }
	 * @return Job|\WP_Error
	 */
	public static function start( array $args ) {
		if ( Job::active() ) {
			return new \WP_Error( 'beezy_backup_busy', __( 'Another backup or restore is already running.', 'beezy-backup' ) );
		}
		if ( ! Paths::ensure_backup_dir() ) {
			return new \WP_Error( 'beezy_backup_dir', __( 'The backup directory is not writable.', 'beezy-backup' ) );
		}

		$args = wp_parse_args(
			$args,
			array(
				'db'       => true,
				'entities' => Settings::get( 'entities' ),
				'remote'   => true,
				'label'    => 'manual',
			)
		);
		$args['entities'] = array_values( array_intersect( (array) $args['entities'], array_keys( Paths::entities() ) ) );
		$args             = apply_filters( 'beezy_backup_backup_args', $args );

		if ( ! $args['db'] && ! $args['entities'] ) {
			return new \WP_Error( 'beezy_backup_empty', __( 'Nothing selected to back up.', 'beezy-backup' ) );
		}

		$steps = array( 'init' );
		if ( $args['db'] ) {
			$steps[] = 'db';
		}
		foreach ( $args['entities'] as $e ) {
			$steps[] = 'files:' . $e;
		}
		$remotes = $args['remote'] ? self::active_remotes() : array();
		if ( $remotes ) {
			$steps[] = 'upload';
		}
		$steps[] = 'finish';
		/**
		 * Backup steps. Add-ons may insert their own steps, handled through
		 * the `beezy_backup_backup_run_step` filter.
		 */
		$steps = (array) apply_filters( 'beezy_backup_backup_steps', $steps, $args, $remotes );

		$job = Job::create(
			'backup',
			$steps,
			array(
				'time'     => time(),
				'args'     => $args,
				'remotes'  => $remotes,
				'archives' => array(),
			)
		);
		History::save(
			$job->nonce,
			array(
				'time'  => $job->data['time'],
				'label' => $args['label'],
			)
		);
		do_action( 'beezy_backup_backup_started', $job );
		Runner::start( $job );
		return $job;
	}

	/**
	 * Remote storage destinations for this backup: every destination ticked in
	 * Settings that is configured. Add-ons can add their own destinations.
	 */
	public static function active_remotes() {
		$ids = (array) apply_filters( 'beezy_backup_remote_destinations', (array) Settings::get( 'remotes' ) );
		$out = array();
		foreach ( array_unique( $ids ) as $pid ) {
			$p = Storage_Registry::get( $pid );
			if ( $p && $p->is_configured() ) {
				$out[] = $pid;
			}
		}
		return $out;
	}

	public static function run_step( Job $job, $step, $deadline ) {
		if ( 0 === strpos( $step, 'files:' ) ) {
			$entity = substr( $step, 6 );
			$done   = File_Archiver::run( $job, $entity, $deadline );
			if ( $done ) {
				self::record_archives( $job, $entity, $job->data['archives'][ $entity ] ?? array() );
			}
			return $done;
		}

		switch ( $step ) {
			case 'init':
				return self::step_init( $job );

			case 'db':
				$name = Paths::archive_name( $job->data['time'], $job->nonce, 'db' );
				if ( empty( $job->data['db_dump'] ) ) {
					@unlink( Paths::backup_dir() . '/' . $name ); // phpcs:ignore
				}
				$job->progress( __( 'Backing up database…', 'beezy-backup' ) );
				$done = Db_Dumper::run( $job, Paths::backup_dir() . '/' . $name, $deadline );
				if ( $done ) {
					$job->data['archives']['db'] = array( $name );
					self::record_archives( $job, 'db', array( $name ) );
				}
				return $done;

			case 'upload':
				return self::step_upload( $job, $deadline );

			case 'finish':
				return self::step_finish( $job );
		}

		return (bool) apply_filters( 'beezy_backup_backup_run_step', true, $job, $step, $deadline );
	}

	private static function step_init( Job $job ) {
		global $wpdb;
		$job->log( sprintf( 'Backup started (%s). Site: %s', $job->data['args']['label'], home_url() ) );
		$job->log( sprintf( 'Database: %s, MySQL %s, prefix %s', DB_NAME, $wpdb->db_version(), $wpdb->base_prefix ) );
		$job->log( sprintf( 'Components: %s', implode( ', ', array_merge( $job->data['args']['db'] ? array( 'db' ) : array(), $job->data['args']['entities'] ) ) ) );
		if ( $job->data['remotes'] ) {
			$job->log( 'Remote storage: ' . implode( ', ', $job->data['remotes'] ) );
		}
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( Paths::backup_dir() ) : false; // phpcs:ignore
		if ( false !== $free ) {
			$job->log( 'Free disk space: ' . size_format( $free ) );
			if ( $free < 100 * MB_IN_BYTES ) {
				$job->log( 'Less than 100 MB of disk space is free; the backup may fail.', 'warning' );
			}
		}
		$job->progress( __( 'Starting backup…', 'beezy-backup' ), 100 );
		return true;
	}

	private static function record_archives( Job $job, $entity, array $names ) {
		$set   = History::get( $job->nonce ) ?? array();
		$sizes = (array) ( $set['sizes'] ?? array() );
		foreach ( $names as $n ) {
			$sizes[ $n ] = (int) @filesize( Paths::backup_dir() . '/' . $n ); // phpcs:ignore
		}
		$update = array( 'sizes' => $sizes );
		if ( 'db' === $entity ) {
			$update['db'] = $names;
		} else {
			$files            = (array) ( $set['files'] ?? array() );
			$files[ $entity ] = $names;
			$update['files']  = $files;
		}
		History::save( $job->nonce, $update );
	}

	private static function step_upload( Job $job, $deadline ) {
		$u = $job->data['upload'] ?? null;
		if ( null === $u ) {
			$queue = array();
			foreach ( $job->data['archives'] as $names ) {
				foreach ( $names as $name ) {
					foreach ( $job->data['remotes'] as $pid ) {
						$queue[] = array( $name, $pid );
					}
				}
			}
			$u = array(
				'queue' => $queue,
				'i'     => 0,
				'state' => array(),
				'ok'    => array(),
			);
		}

		while ( $u['i'] < count( $u['queue'] ) && microtime( true ) < $deadline ) {
			list( $name, $pid ) = $u['queue'][ $u['i'] ];
			$p    = Storage_Registry::get( $pid );
			$path = Paths::backup_dir() . '/' . $name;
			$job->progress( sprintf( /* translators: %1$s: value, %2$s: value */ __( 'Uploading %1$s to %2$s…', 'beezy-backup' ), $name, $p ? $p::label() : $pid ), $u['i'] / max( 1, count( $u['queue'] ) ) * 100 );

			try {
				if ( ! $p ) {
					throw new \RuntimeException( esc_html( 'Unknown storage provider.' ) );
				}
				if ( empty( $u['state'] ) ) {
					$job->log( sprintf( 'Uploading %s (%s) to %s.', $name, size_format( filesize( $path ) ), $p::label() ) );
				}
				$done = $p->upload( $path, $name, $u['state'], $deadline );
			} catch ( \Throwable $e ) {
				$job->log( sprintf( 'Upload of %s to %s failed: %s', $name, $pid, $e->getMessage() ), 'error' );
				$u['state'] = array();
				++$u['i'];
				continue;
			}
			if ( $done ) {
				$job->log( sprintf( 'Uploaded %s to %s.', $name, $p::label() ) );
				$u['ok'][ $pid ][] = $name;
				$u['state']        = array();
				++$u['i'];
			}
			$job->data['upload'] = $u;
			$job->save();
		}

		$job->data['upload'] = $u;
		return $u['i'] >= count( $u['queue'] );
	}

	private static function step_finish( Job $job ) {
		$set      = History::get( $job->nonce ) ?? array();
		$all      = array();
		$uploaded = $job->data['upload']['ok'] ?? array();
		foreach ( $job->data['archives'] as $names ) {
			$all = array_merge( $all, $names );
		}

		// Remotes that received every archive.
		$complete_remotes = array();
		foreach ( $uploaded as $pid => $names ) {
			if ( ! array_diff( $all, $names ) ) {
				$complete_remotes[] = $pid;
			}
		}

		History::save(
			$job->nonce,
			array(
				'remotes'  => array_values( array_unique( array_merge( (array) ( $set['remotes'] ?? array() ), array_keys( $uploaded ) ) ) ),
				'complete' => empty( $job->errors ),
				'meta'     => array(
					'siteurl' => get_option( 'siteurl' ),
					'wp'      => get_bloginfo( 'version' ),
				),
			)
		);

		if ( $complete_remotes && Settings::get( 'delete_local' ) ) {
			foreach ( $all as $name ) {
				@unlink( Paths::backup_dir() . '/' . $name ); // phpcs:ignore
			}
			$job->log( 'Local copies deleted (stored remotely).' );
		}

		if ( empty( $job->errors ) ) {
			/**
			 * Return false to replace the built-in "keep the last N backups" retention.
			 */
			if ( apply_filters( 'beezy_backup_use_default_retention', true, $job ) ) {
				History::apply_retention( $job );
			}
			do_action( 'beezy_backup_retention', $job );
		} else {
			$job->log( 'Retention skipped because the backup had errors.', 'warning' );
		}

		Paths::rmdir_recursive( Paths::work_dir( $job->nonce ) );

		$total = 0;
		foreach ( (array) ( History::get( $job->nonce )['sizes'] ?? array() ) as $s ) {
			$total += (int) $s;
		}
		$job->log(
			empty( $job->errors )
				? sprintf( 'Backup completed successfully. Total size: %s.', size_format( $total ) )
				: sprintf( 'Backup finished with %d error(s).', count( $job->errors ) ),
			empty( $job->errors ) ? 'info' : 'warning'
		);
		$job->progress( empty( $job->errors ) ? __( 'Backup completed', 'beezy-backup' ) : __( 'Backup finished with errors — see the log', 'beezy-backup' ), 100 );
		$job->finish( empty( $job->errors ) ? 'complete' : 'failed' );
		Report::send( $job );
		do_action( 'beezy_backup_backup_finished', $job );
		return true;
	}

	public static function on_fail( Job $job ) {
		History::save( $job->nonce, array( 'complete' => false ) );
		Report::send( $job );
	}

	public static function on_cancel( Job $job ) {
		History::delete_archives( $job->nonce, null, $job );
		Paths::rmdir_recursive( Paths::work_dir( $job->nonce ) );
		foreach ( (array) glob( Paths::backup_dir() . '/backup_*_' . $job->nonce . '-*' ) as $f ) {
			@unlink( $f ); // phpcs:ignore
		}
	}
}
