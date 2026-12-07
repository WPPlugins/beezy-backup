<?php
namespace BeezyBackup;

defined( 'ABSPATH' ) || exit;

/**
 * Restore job. Order: fetch archives → verify → files (extract, then swap
 * per top-level folder keeping the previous copy until the end) → database
 * (import into temp tables → prefix/URL migration → atomic swap) → cleanup.
 */
final class Restore {

	/**
	 * @param string   $set_nonce Backup set.
	 * @param string[] $entities  Components to restore: db, plugins, themes, uploads, others.
	 * @return Job|\WP_Error
	 */
	public static function start( $set_nonce, array $entities ) {
		global $wpdb;
		if ( Job::active() ) {
			return new \WP_Error( 'beezy_backup_busy', __( 'Another backup or restore is already running.', 'beezy-backup' ) );
		}
		$set = History::get( $set_nonce );
		if ( ! $set ) {
			return new \WP_Error( 'beezy_backup_missing', __( 'Backup set not found.', 'beezy-backup' ) );
		}

		$available = History::archives( $set );
		$entities  = array_values( array_intersect( $entities, array_keys( $available ) ) );
		if ( ! $entities ) {
			return new \WP_Error( 'beezy_backup_empty', __( 'Nothing selected to restore.', 'beezy-backup' ) );
		}
		if ( in_array( 'db', $entities, true ) && ! ( $wpdb->dbh instanceof \mysqli ) ) {
			return new \WP_Error( 'beezy_backup_driver', __( 'Database restore requires the MySQL/MariaDB (mysqli) database driver.', 'beezy-backup' ) );
		}

		$names = array();
		foreach ( $entities as $e ) {
			$names = array_merge( $names, $available[ $e ] );
		}

		$steps = array( 'fetch', 'verify' );
		foreach ( array( 'plugins', 'themes', 'uploads', 'others' ) as $e ) {
			if ( in_array( $e, $entities, true ) ) {
				$steps[] = 'files:' . $e;
			}
		}
		foreach ( $entities as $e ) { // Add-on entities.
			if ( 'db' !== $e && ! in_array( 'files:' . $e, $steps, true ) ) {
				$steps[] = 'files:' . $e;
			}
		}
		if ( in_array( 'db', $entities, true ) ) {
			array_push( $steps, 'db_gunzip', 'db_import', 'db_prepare', 'db_replace', 'db_swap' );
		}
		$steps[] = 'cleanup';
		/**
		 * Restore steps. Add-ons may insert their own steps, handled through
		 * the `beezy_backup_restore_run_step` filter.
		 */
		$steps = (array) apply_filters( 'beezy_backup_restore_steps', $steps, $entities, $set );

		$job = Job::create(
			'restore',
			$steps,
			array(
				'set'      => $set_nonce,
				'entities' => $entities,
				'names'    => $names,
				'archives' => $available,
				'site'     => array(
					'home'    => get_option( 'home' ),
					'siteurl' => get_option( 'siteurl' ),
					'abspath' => wp_normalize_path( ABSPATH ),
					'content' => wp_normalize_path( WP_CONTENT_DIR ),
				),
			)
		);
		$job->log( sprintf( 'Restore of backup %s started. Components: %s', $set_nonce, implode( ', ', $entities ) ) );
		do_action( 'beezy_backup_restore_started', $job );
		Runner::start( $job );
		return $job;
	}

	public static function run_step( Job $job, $step, $deadline ) {
		if ( 0 === strpos( $step, 'files:' ) ) {
			return self::restore_files( $job, substr( $step, 6 ), $deadline );
		}
		$work = Paths::work_dir( $job->nonce );

		switch ( $step ) {
			case 'fetch':
				$job->progress( __( 'Preparing archives…', 'beezy-backup' ) );
				return Fetch::fetch( $job, $job->data['set'], $job->data['names'], $deadline );

			case 'verify':
				return self::verify( $job );

			case 'db_gunzip':
				$job->progress( __( 'Decompressing database…', 'beezy-backup' ) );
				$gz = Paths::backup_dir() . '/' . $job->data['archives']['db'][0];
				if ( ! Db_Importer::decompress( $job, $gz, "$work/db.sql", $deadline ) ) {
					return false;
				}
				if ( ! Db_Importer::is_complete( "$work/db.sql" ) ) {
					throw new \RuntimeException( esc_html( __( 'The database backup is incomplete (missing end marker). Restore aborted; your site was not changed.', 'beezy-backup' ) ) );
				}
				Db_Importer::drop_temp_tables( $job );
				return true;

			case 'db_import':
				return Db_Importer::import( $job, "$work/db.sql", $deadline );

			case 'db_prepare':
				self::db_prepare( $job );
				return true;

			case 'db_replace':
				return self::db_replace( $job, $deadline );

			case 'db_swap':
				$job->progress( __( 'Activating restored database…', 'beezy-backup' ) );
				Db_Importer::swap( $job, $job->data['db_import']['tables'] );
				wp_cache_flush();
				return true;

			case 'cleanup':
				return self::cleanup( $job );
		}
		return (bool) apply_filters( 'beezy_backup_restore_run_step', true, $job, $step, $deadline );
	}

	private static function verify( Job $job ) {
		foreach ( $job->data['entities'] as $e ) {
			foreach ( $job->data['archives'][ $e ] as $name ) {
				$path = Paths::backup_dir() . '/' . $name;
				if ( ! is_file( $path ) ) {
					throw new \RuntimeException( esc_html( "Missing archive: $name" ) );
				}
				if ( 'db' === $e ) {
					$meta = Db_Importer::read_meta( $path );
					if ( empty( $meta['prefix'] ) ) {
						throw new \RuntimeException( esc_html( "$name is not a Beezy Backup database dump." ) );
					}
					if ( ! empty( $meta['multisite'] ) !== is_multisite() ) {
						throw new \RuntimeException( esc_html( ! empty( $meta['multisite'] ) ? 'This database comes from a Multisite network. Restore it on a Multisite install.' : 'This database comes from a single site and cannot replace a Multisite network.' ) );
					}
					$job->data['dbmeta'] = $meta;
					$job->log( sprintf( 'Database backup from %s (WordPress %s, prefix %s, created %s).', $meta['home'] ?? '?', $meta['wpversion'] ?? '?', $meta['prefix'], $meta['created'] ?? '?' ) );
				} else {
					$zip = new \ZipArchive();
					if ( true !== $zip->open( $path ) ) {
						throw new \RuntimeException( esc_html( "Archive is corrupt or unreadable: $name" ) );
					}
					$zip->close();
				}
			}
		}
		$job->progress( __( 'Archives verified', 'beezy-backup' ), 100 );
		return true;
	}

	/* ------------------------------ Files ------------------------------ */

	private static function skip_prefixes( $entity ) {
		$skip = array();
		if ( 'plugins' === $entity ) {
			// Never overwrite the running copy of Beezy Backup.
			$skip[] = dirname( BEEZY_BACKUP_BASENAME ) . '/';
		}
		foreach ( Paths::hard_excludes( $entity ) as $h ) {
			$skip[] = rtrim( $h, '/' ) . '/';
		}
		return $skip;
	}

	private static function safe_entry( $name ) {
		$name = str_replace( '\\', '/', $name );
		return '' !== $name && '/' !== $name[0] && ! preg_match( '#(^|/)\.\.(/|$)#', $name ) && false === strpos( $name, ':' ) && false === strpos( $name, "\0" );
	}

	private static function restore_files( Job $job, $entity, $deadline ) {
		$root = Paths::entity_root( $entity );
		if ( ! $root ) {
			$job->log( "Unknown component $entity, skipped.", 'warning' );
			return true;
		}
		$work  = Paths::work_dir( $job->nonce );
		$tmp   = "$work/new-$entity";
		$old   = "$work/old-$entity";
		$key   = 'restore_' . $entity;
		$s     = $job->data[ $key ] ?? array(
			'phase' => 'extract',
			'part'  => 0,
			'index' => 0,
			'moved' => 0,
		);
		$parts = $job->data['archives'][ $entity ];
		$skip  = self::skip_prefixes( $entity );

		if ( 'extract' === $s['phase'] ) {
			wp_mkdir_p( $tmp );
			while ( $s['part'] < count( $parts ) && microtime( true ) < $deadline ) {
				$zip = new \ZipArchive();
				if ( true !== $zip->open( Paths::backup_dir() . '/' . $parts[ $s['part'] ] ) ) {
					throw new \RuntimeException( esc_html( 'Cannot open ' . $parts[ $s['part'] ] ) );
				}
				$count = $zip->numFiles;
				$job->progress( sprintf( /* translators: %1$s: value, %2$d: number, %3$d: number */ __( 'Extracting %1$s (%2$d/%3$d files)…', 'beezy-backup' ), Paths::entity_label( $entity ), $s['index'], $count ), $s['index'] / max( 1, $count ) * 100 );
				while ( $s['index'] < $count && microtime( true ) < $deadline ) {
					$batch = array();
					$bytes = 0;
					for ( $i = $s['index']; $i < $count && count( $batch ) < 500 && $bytes < 64 * MB_IN_BYTES; $i++ ) {
						$st   = $zip->statIndex( $i );
						$name = $st['name'];
						if ( ! self::safe_entry( $name ) ) {
							$job->log( "Unsafe path in archive skipped: $name", 'warning' );
							continue;
						}
						foreach ( $skip as $p ) {
							if ( 0 === strpos( $name, $p ) || rtrim( $p, '/' ) === rtrim( $name, '/' ) ) {
								continue 2;
							}
						}
						$batch[] = $name;
						$bytes  += (int) $st['size'];
					}
					if ( $batch && ! $zip->extractTo( $tmp, $batch ) ) {
						throw new \RuntimeException( esc_html( sprintf( 'Extraction failed in %s. Check free disk space.', $parts[ $s['part'] ] ) ) );
					}
					$s['index'] = $i;
				}
				$zip->close();
				if ( $s['index'] >= $count ) {
					++$s['part'];
					$s['index'] = 0;
				}
			}
			if ( $s['part'] < count( $parts ) ) {
				$job->data[ $key ] = $s;
				return false;
			}
			$s['phase'] = 'swap';
			$job->log( sprintf( '%s extracted.', Paths::entity_label( $entity ) ) );
		}

		if ( 'swap' === $s['phase'] ) {
			if ( ! wp_mkdir_p( $root ) || ! wp_is_writable( $root ) ) {
				throw new \RuntimeException( esc_html( sprintf( 'The %s directory is not writable: %s', $entity, $root ) ) );
			}
			wp_mkdir_p( $old );
			$items = array_values( array_diff( (array) scandir( $tmp ), array( '.', '..' ) ) );
			foreach ( $items as $item ) {
				$target = "$root/$item";
				if ( file_exists( $target ) || is_link( $target ) ) {
					if ( ! Paths::move( $target, "$old/$item" ) ) {
						throw new \RuntimeException( esc_html( "Could not move the existing $target out of the way (permissions?)." ) );
					}
				}
				if ( ! Paths::move( "$tmp/$item", $target ) ) {
					// Put the original back before failing.
					if ( file_exists( "$old/$item" ) ) {
						Paths::move( "$old/$item", $target );
					}
					throw new \RuntimeException( esc_html( "Could not move restored $item into $root (permissions?)." ) );
				}
				++$s['moved'];
			}
			$job->log( sprintf( '%s restored (%d top-level items replaced).', Paths::entity_label( $entity ), $s['moved'] ) );
			if ( 'plugins' === $entity || 'themes' === $entity ) {
				wp_clean_plugins_cache();
				if ( function_exists( 'wp_clean_themes_cache' ) ) {
					wp_clean_themes_cache();
				}
			}
			unset( $job->data[ $key ] );
			$job->progress( sprintf( /* translators: %s: value */ __( '%s restored', 'beezy-backup' ), Paths::entity_label( $entity ) ), 100 );
			return true;
		}
		return true;
	}

	/* ----------------------------- Database ---------------------------- */

	private static function db_prepare( Job $job ) {
		global $wpdb;
		$meta   = $job->data['dbmeta'];
		$old    = (string) $meta['prefix'];
		$new    = $wpdb->base_prefix;
		$tables = array_flip( $job->data['db_import']['tables'] );
		$tmp    = Db_Importer::tmp( $job );
		$t_opts = $tmp . $new . 'options';
		$t_um   = $tmp . $new . 'usermeta';

		if ( ! isset( $tables[ $new . 'options' ] ) ) {
			$job->log( 'The backup has no options table; migration steps skipped.', 'warning' );
			return;
		}

		// 1. Table prefix change: rename prefixed option/usermeta keys.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- temporary restore tables of this job, nothing to cache.
		if ( $old !== $new ) {
			$job->log( "Changing table prefix from $old to $new." );
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_name = %s WHERE option_name = %s', $t_opts, $new . 'user_roles', $old . 'user_roles' ) );
			if ( isset( $tables[ $new . 'usermeta' ] ) ) {
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_key = CONCAT(%s, SUBSTRING(meta_key, %d)) WHERE meta_key LIKE %s', $t_um, $new, strlen( $old ) + 1, $wpdb->esc_like( $old ) . '%' ) );
			}
		}

		// 2. Keep this site's Beezy Backup settings, history and credentials (plus options add-ons name).
		$like = $wpdb->esc_like( 'beezy_backup_' ) . '%';
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $t_opts, $like ) );
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM %i WHERE option_name LIKE %s', $t_opts, $wpdb->options, $like ) );
		/**
		 * Extra option names to carry over from the current site into the restored database.
		 *
		 * @param string[] $names Option names.
		 */
		foreach ( (array) apply_filters( 'beezy_backup_keep_options', array() ) as $name ) {
			$name = (string) $name;
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $t_opts, $name ) );
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM %i WHERE option_name = %s', $t_opts, $wpdb->options, $name ) );
		}

		// 3. Keep Beezy Backup active after the restore.
		$active = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $t_opts, 'active_plugins' ) );
		$list   = maybe_unserialize( $active );
		$list   = is_array( $list ) ? $list : array();
		$keep   = apply_filters( 'beezy_backup_keep_active_plugins', array( BEEZY_BACKUP_BASENAME ) );
		$change = false;
		foreach ( $keep as $basename ) {
			if ( ! in_array( $basename, $list, true ) && file_exists( WP_PLUGIN_DIR . '/' . $basename ) ) {
				$list[] = $basename;
				$change = true;
			}
		}
		if ( $change ) {
			sort( $list );
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s', $t_opts, serialize( array_values( $list ) ), 'active_plugins' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- WordPress stores active_plugins serialized.
		}

		// 4. Migration: different URL or path.
		$pairs = Search_Replace::pairs( $meta, $job->data['site'] );
		if ( $pairs ) {
			$job->log( sprintf( 'Migration detected: %s → %s. Running search & replace.', $meta['home'] ?? '?', $job->data['site']['home'] ) );
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s', $t_opts, '', 'rewrite_rules' ) );
		}
		// phpcs:enable
		$job->data['pairs']   = $pairs;
		$job->data['replace'] = array(
			'tables' => array_values( array_map( static function ( $t ) use ( $tmp ) {
				return $tmp . $t;
			}, $job->data['db_import']['tables'] ) ),
			'ti'     => 0,
			'state'  => array(),
		);
	}

	private static function db_replace( Job $job, $deadline ) {
		global $wpdb;
		$pairs = $job->data['pairs'] ?? array();
		$r     = &$job->data['replace'];
		if ( ! $pairs || empty( $r ) ) {
			return true;
		}
		while ( $r['ti'] < count( $r['tables'] ) && microtime( true ) < $deadline ) {
			$table = $r['tables'][ $r['ti'] ];
			$job->progress( sprintf( /* translators: %s: value */ __( 'Updating URLs in %s…', 'beezy-backup' ), substr( $table, strlen( Db_Importer::tmp( $job ) ) ) ), $r['ti'] / max( 1, count( $r['tables'] ) ) * 100 );
			if ( Search_Replace::table( $table, $pairs, $r['state'], $deadline ) ) {
				if ( ! empty( $r['state']['changed'] ) ) {
					$job->log( sprintf( 'Search & replace: %d rows updated in %s.', $r['state']['changed'], substr( $table, strlen( Db_Importer::tmp( $job ) ) ) ) );
				}
				++$r['ti'];
				$r['state'] = array();
			}
		}
		// Make sure the core URLs are exactly the new site's.
		if ( $r['ti'] >= count( $r['tables'] ) ) {
			$t_opts = Db_Importer::tmp( $job ) . $wpdb->base_prefix . 'options';
			foreach ( array( 'home', 'siteurl' ) as $k ) {
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s', $t_opts, $job->data['site'][ $k ], $k ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- temporary restore table.
			}
			return true;
		}
		return false;
	}

	/* ----------------------------- Cleanup ----------------------------- */

	private static function cleanup( Job $job ) {
		Paths::rmdir_recursive( Paths::work_dir( $job->nonce ) );
		if ( Settings::get( 'delete_local' ) ) {
			foreach ( (array) ( $job->data['fetched'] ?? array() ) as $name ) {
				@unlink( Paths::backup_dir() . '/' . $name ); // phpcs:ignore
			}
		}
		$job->log( 'Restore completed successfully.' );
		$job->progress( __( 'Restore completed', 'beezy-backup' ), 100 );
		$job->finish( 'complete' );
		do_action( 'beezy_backup_restore_finished', $job );
		return true;
	}

	/**
	 * On failure: put back any files already moved, drop temp tables.
	 */
	public static function on_fail( Job $job ) {
		$work = Paths::backup_dir() . '/work-' . $job->nonce;
		foreach ( (array) $job->data['entities'] as $entity ) {
			$old  = "$work/old-$entity";
			$root = Paths::entity_root( $entity );
			if ( ! $root || ! is_dir( $old ) ) {
				continue;
			}
			foreach ( array_diff( (array) scandir( $old ), array( '.', '..' ) ) as $item ) {
				$target = "$root/$item";
				if ( is_dir( $target ) && ! is_link( $target ) ) {
					Paths::rmdir_recursive( $target );
				} elseif ( file_exists( $target ) || is_link( $target ) ) {
					@unlink( $target ); // phpcs:ignore
				}
				Paths::move( "$old/$item", $target );
			}
			$job->log( sprintf( 'Rolled back %s to its state before the restore.', Paths::entity_label( $entity ) ), 'warning' );
		}
		if ( in_array( 'db', (array) $job->data['entities'], true ) && 'db_swap' !== $job->current_step() ) {
			Db_Importer::drop_temp_tables( $job );
		}
		Paths::rmdir_recursive( $work );
	}

	public static function on_cancel( Job $job ) {
		self::on_fail( $job );
	}
}
