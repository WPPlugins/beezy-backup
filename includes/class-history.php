<?php
namespace BeezyBackup;

defined( 'ABSPATH' ) || exit;

/**
 * Backup sets: one per backup run (nonce), listing its archives and where they are stored.
 */
final class History {

	const OPTION = 'beezy_backup_history';

	public static function all() {
		$h = get_option( self::OPTION, array() );
		if ( ! is_array( $h ) ) {
			$h = array();
		}
		uasort(
			$h,
			static function ( $a, $b ) {
				return (int) ( $b['time'] ?? 0 ) <=> (int) ( $a['time'] ?? 0 );
			}
		);
		return $h;
	}

	public static function get( $nonce ) {
		$h = self::all();
		return $h[ $nonce ] ?? null;
	}

	public static function save( $nonce, array $set ) {
		$h           = get_option( self::OPTION, array() );
		$h           = is_array( $h ) ? $h : array();
		$h[ $nonce ] = array_merge(
			array(
				'time'     => time(),
				'label'    => 'manual',
				'files'    => array(),
				'db'       => array(),
				'sizes'    => array(),
				'remotes'  => array(),
				'complete' => false,
				'imported' => false,
				'meta'     => array(),
			),
			$h[ $nonce ] ?? array(),
			$set
		);
		update_option( self::OPTION, $h, false );
		return $h[ $nonce ];
	}

	public static function remove( $nonce ) {
		$h = get_option( self::OPTION, array() );
		unset( $h[ $nonce ] );
		update_option( self::OPTION, $h, false );
	}

	/** All archive names in a set, keyed by entity. */
	public static function archives( array $set ) {
		$out = array();
		if ( ! empty( $set['db'] ) ) {
			$out['db'] = (array) $set['db'];
		}
		foreach ( (array) $set['files'] as $entity => $names ) {
			if ( $names ) {
				$out[ $entity ] = (array) $names;
			}
		}
		return $out;
	}

	public static function is_local( $name ) {
		return is_file( Paths::backup_dir() . '/' . $name );
	}

	/**
	 * Delete archives of a set (locally and on remote storage). $entities null = all.
	 */
	public static function delete_archives( $nonce, $entities = null, $job = null ) {
		$set = self::get( $nonce );
		if ( ! $set ) {
			return;
		}
		foreach ( self::archives( $set ) as $entity => $names ) {
			if ( null !== $entities && ! in_array( $entity, (array) $entities, true ) ) {
				continue;
			}
			foreach ( $names as $name ) {
				@unlink( Paths::backup_dir() . '/' . $name ); // phpcs:ignore
				foreach ( (array) $set['remotes'] as $pid ) {
					$p = Storage_Registry::get( $pid );
					if ( $p && $p->is_configured() ) {
						try {
							$p->delete( $name );
						} catch ( \Throwable $e ) {
							if ( $job ) {
								$job->log( sprintf( 'Could not delete %s from %s: %s', $name, $p::label(), $e->getMessage() ), 'warning' );
							}
						}
					}
				}
				unset( $set['sizes'][ $name ] );
			}
			if ( 'db' === $entity ) {
				$set['db'] = array();
			} else {
				unset( $set['files'][ $entity ] );
			}
		}
		if ( empty( $set['db'] ) && empty( $set['files'] ) ) {
			self::remove( $nonce );
			@unlink( Logger::path( $nonce ) ); // phpcs:ignore
			@unlink( Job::file( $nonce ) ); // phpcs:ignore
		} else {
			$h           = get_option( self::OPTION, array() );
			$h[ $nonce ] = $set;
			update_option( self::OPTION, $h, false );
		}
	}

	/**
	 * Apply retention: keep the newest N sets containing files / database.
	 */
	public static function apply_retention( $job = null ) {
		$keep_files = (int) Settings::get( 'files_retain' );
		$keep_db    = (int) Settings::get( 'db_retain' );
		$files_seen = 0;
		$db_seen    = 0;
		$active = Job::active();
		foreach ( self::all() as $nonce => $set ) {
			if ( ! empty( $set['imported'] ) || ! empty( $set['locked'] ) || ( $active && $active->nonce === $nonce ) ) {
				continue;
			}
			if ( empty( $set['complete'] ) ) {
				// Failed/abandoned backups are cleaned up after a week.
				if ( (int) $set['time'] < time() - WEEK_IN_SECONDS ) {
					self::delete_archives( $nonce, null, $job );
					self::remove( $nonce );
				}
				continue;
			}
			if ( ! empty( $set['files'] ) ) {
				++$files_seen;
				if ( $files_seen > $keep_files ) {
					if ( $job ) {
						$job->log( "Retention: deleting file archives of backup $nonce." );
					}
					self::delete_archives( $nonce, array_keys( $set['files'] ), $job );
				}
			}
			if ( ! empty( $set['db'] ) ) {
				++$db_seen;
				if ( $db_seen > $keep_db ) {
					if ( $job ) {
						$job->log( "Retention: deleting database archive of backup $nonce." );
					}
					self::delete_archives( $nonce, array( 'db' ), $job );
				}
			}
		}
	}

	/**
	 * Rebuild history from archives found in the backup directory (e.g. after
	 * uploading archives from another site) and, optionally, from a remote.
	 */
	public static function rescan( $remote_files = array(), $remote_id = null ) {
		$found = array();
		foreach ( (array) @scandir( Paths::backup_dir() ) as $f ) { // phpcs:ignore
			$p = Paths::parse_archive_name( $f );
			if ( $p ) {
				$found[ $f ] = array( $p, filesize( Paths::backup_dir() . '/' . $f ), false );
			}
		}
		foreach ( (array) $remote_files as $f => $size ) {
			$p = Paths::parse_archive_name( $f );
			if ( $p && ! isset( $found[ $f ] ) ) {
				$found[ $f ] = array( $p, (int) $size, true );
			}
		}
		$h     = self::all();
		$added = 0;
		foreach ( $found as $name => list( $p, $size, $remote ) ) {
			$n = $p['nonce'];
			if ( ! isset( $h[ $n ] ) ) {
				$dt     = \DateTime::createFromFormat( 'Y-m-d-Hi', $p['date'], wp_timezone() );
				$h[ $n ] = array(
					'time'     => $dt ? $dt->getTimestamp() : time(),
					'label'    => 'imported',
					'files'    => array(),
					'db'       => array(),
					'sizes'    => array(),
					'remotes'  => array(),
					'complete' => true,
					'imported' => true,
					'meta'     => array(),
				);
				++$added;
			}
			if ( 'db' === $p['entity'] ) {
				$h[ $n ]['db'] = array_values( array_unique( array_merge( (array) $h[ $n ]['db'], array( $name ) ) ) );
			} else {
				$list = (array) ( $h[ $n ]['files'][ $p['entity'] ] ?? array() );
				if ( ! in_array( $name, $list, true ) ) {
					$list[] = $name;
					natsort( $list );
				}
				$h[ $n ]['files'][ $p['entity'] ] = array_values( $list );
			}
			$h[ $n ]['sizes'][ $name ] = $size;
			if ( $remote && $remote_id && ! in_array( $remote_id, (array) $h[ $n ]['remotes'], true ) ) {
				$h[ $n ]['remotes'][] = $remote_id;
			}
		}
		update_option( self::OPTION, $h, false );
		return $added;
	}
}
