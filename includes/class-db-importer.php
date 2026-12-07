<?php
namespace BeezyBackup;

defined( 'ABSPATH' ) || exit;

/**
 * Imports a Beezy Backup SQL dump into *temporary* tables. Each restore uses
 * its own random prefix (bzbt<id>_), so only tables created by that restore
 * are ever dropped. The live site is untouched until Restore swaps the tables
 * in one atomic RENAME TABLE statement — a failed import never leaves a
 * half-restored site.
 */
final class Db_Importer {

	/** Prefix of temporary tables of restores made before 1.0.4. */
	const TMP = 'bzbt_';

	/** Random id of this restore's temporary tables. */
	private static function id( Job $job ) {
		if ( empty( $job->data['tmp_id'] ) || ! preg_match( '/^[a-z0-9]{6}$/', (string) $job->data['tmp_id'] ) ) {
			$job->data['tmp_id'] = strtolower( wp_generate_password( 6, false, false ) );
		}
		return $job->data['tmp_id'];
	}

	/** Prefix of the temporary tables a restore imports into, e.g. bzbt3k9x2a_. */
	public static function tmp( Job $job ) {
		return 'bzbt' . self::id( $job ) . '_';
	}

	/** Prefix the live tables are renamed to during the swap, e.g. bzbo3k9x2a_. */
	public static function old( Job $job ) {
		return 'bzbo' . self::id( $job ) . '_';
	}

	/** Read the "-- bzb:key=value" header of a dump (.gz or .sql). */
	public static function read_meta( $file ) {
		$gz   = '.gz' === substr( $file, -3 );
		$fh   = $gz ? gzopen( $file, 'rb' ) : fopen( $file, 'rb' ); // phpcs:ignore
		$meta = array();
		if ( ! $fh ) {
			return $meta;
		}
		for ( $i = 0; $i < 40; $i++ ) {
			$line = $gz ? gzgets( $fh ) : fgets( $fh );
			if ( false === $line ) {
				break;
			}
			if ( preg_match( '/^-- bzb:([a-z]+)=(.*)$/', rtrim( $line, "\r\n" ), $m ) ) {
				$meta[ $m[1] ] = $m[2];
			} elseif ( 0 !== strpos( $line, '--' ) ) {
				break;
			}
		}
		$gz ? gzclose( $fh ) : fclose( $fh ); // phpcs:ignore
		return $meta;
	}

	/**
	 * Decompress .gz to .sql (resumable). Returns true when done.
	 */
	public static function decompress( Job $job, $gz_file, $sql_file, $deadline ) {
		$s  = $job->data['db_gunzip'] ?? array( 'out' => 0 );
		$in = gzopen( $gz_file, 'rb' );
		if ( ! $in ) {
			throw new \RuntimeException( esc_html( 'Cannot open database archive.' ) );
		}
		if ( $s['out'] > 0 ) {
			gzseek( $in, $s['out'] );
		}
		$out = fopen( $sql_file, $s['out'] > 0 ? 'ab' : 'wb' ); // phpcs:ignore
		if ( ! $out ) {
			gzclose( $in );
			throw new \RuntimeException( esc_html( 'Cannot write the temporary database file. Your live site was not changed.' ) );
		}
		while ( ! gzeof( $in ) && microtime( true ) < $deadline ) {
			$buf = gzread( $in, 4194304 );
			if ( false === $buf ) {
				throw new \RuntimeException( esc_html( 'The database archive is corrupt.' ) );
			}
			if ( fwrite( $out, $buf ) !== strlen( $buf ) ) { // phpcs:ignore
				fclose( $out ); // phpcs:ignore
				gzclose( $in );
				throw new \RuntimeException( esc_html( 'Could not unpack the database backup (disk full?). Your live site was not changed.' ) );
			}
			$s['out'] += strlen( $buf );
		}
		$done = gzeof( $in );
		gzclose( $in );
		fclose( $out ); // phpcs:ignore
		$job->data['db_gunzip'] = $s;
		if ( $done ) {
			unset( $job->data['db_gunzip'] );
		}
		return $done;
	}

	/**
	 * Verify a dump ends with the completion marker.
	 */
	public static function is_complete( $sql_file ) {
		$size = filesize( $sql_file );
		$fh   = fopen( $sql_file, 'rb' ); // phpcs:ignore
		fseek( $fh, max( 0, $size - 200 ) );
		$tail = fread( $fh, 200 ); // phpcs:ignore
		fclose( $fh ); // phpcs:ignore
		return false !== strpos( (string) $tail, '-- bzb:complete' );
	}

	/**
	 * Final (live) table name for a table name found in the dump.
	 */
	public static function map_table( $name, $old_prefix, $new_prefix ) {
		if ( '' !== $old_prefix && 0 === strpos( $name, $old_prefix ) ) {
			return $new_prefix . substr( $name, strlen( $old_prefix ) );
		}
		return $name;
	}

	/**
	 * Re-create one statement of the dump against this restore's temporary table.
	 *
	 * Nothing from the dump is executed as-is: the table name always comes from
	 * %i, row values are parsed and passed to prepare() one by one, and a
	 * CREATE TABLE body is only accepted after a strict check (one table, no
	 * further statements, no SELECT/LIKE, known table options only).
	 *
	 * @param string $type  DROP TABLE IF EXISTS | CREATE TABLE | INSERT INTO.
	 * @param string $table Temporary table name.
	 * @param string $rest  Statement text after the table name.
	 * @return bool
	 * @throws \UnexpectedValueException When the statement is not in the format Beezy Backup writes.
	 */
	private static function run( $type, $table, $rest ) {
		global $wpdb;
		$rest = rtrim( trim( $rest ), ';' );
		// Keep binary-safe values intact (wpdb would otherwise re-check the query's charset).
		$wpdb->check_current_query = false;
		$wpdb->suppress_errors( true );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- restore into this job's temporary tables, nothing to cache.
		switch ( $type ) {
			case 'DROP TABLE IF EXISTS':
				if ( '' !== trim( $rest ) ) {
					throw new \UnexpectedValueException( 'DROP with more than one table' );
				}
				return false !== $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );

			case 'CREATE TABLE':
				// The body is a checked column/index list plus table options, with every "%" escaped (no placeholders).
				$body = self::create_body( $rest );
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter
				return false !== $wpdb->query( $wpdb->prepare( 'CREATE TABLE %i ' . $body, $table ) );

			case 'INSERT INTO':
				list( $tuples, $args ) = self::insert_values( $rest );
				array_unshift( $args, $table );
				// $tuples holds only placeholders ("%s", "UNHEX(%s)") and NULL, built by insert_values(); every value is in $args.
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter
				return false !== $wpdb->query( $wpdb->prepare( 'INSERT INTO %i VALUES ' . $tuples, $args ) );
		}
		// phpcs:enable
		throw new \UnexpectedValueException( 'unknown statement' );
	}

	/**
	 * Check a CREATE TABLE body as written by SHOW CREATE TABLE:
	 * "( column and index definitions ) table options".
	 *
	 * @throws \UnexpectedValueException
	 */
	private static function create_body( $rest ) {
		$rest = trim( $rest );
		if ( '(' !== substr( $rest, 0, 1 ) ) {
			throw new \UnexpectedValueException( 'CREATE without a column list' );
		}
		// Walk the text outside quotes and backticks.
		$len   = strlen( $rest );
		$depth = 0;
		$close = -1;
		$bare  = '';
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $rest[ $i ];
			if ( "'" === $c || '"' === $c || '`' === $c ) {
				for ( ++$i; $i < $len; $i++ ) {
					if ( '`' !== $c && '\\' === $rest[ $i ] ) {
						++$i;
					} elseif ( $rest[ $i ] === $c ) {
						if ( $i + 1 < $len && $rest[ $i + 1 ] === $c ) {
							++$i; // Doubled quote inside a quoted string.
						} else {
							break;
						}
					}
				}
				$bare .= ' ';
				continue;
			}
			if ( ';' === $c ) {
				throw new \UnexpectedValueException( 'more than one statement' );
			}
			if ( '(' === $c ) {
				++$depth;
			} elseif ( ')' === $c ) {
				--$depth;
				if ( 0 === $depth && $close < 0 ) {
					$close = $i;
				}
				if ( $depth < 0 ) {
					throw new \UnexpectedValueException( 'unbalanced parentheses' );
				}
			} elseif ( $close >= 0 && 0 === $depth ) {
				$bare .= $c;
			}
		}
		if ( 0 !== $depth || $close < 0 ) {
			throw new \UnexpectedValueException( 'unbalanced parentheses' );
		}
		$inner = substr( $rest, 0, $close + 1 );
		if ( preg_match( '/\b(SELECT|LIKE|UNION|INTO|PROCEDURE|TRIGGER)\b/i', preg_replace( "/'(?:[^'\\\\]|\\\\.|'')*'|`(?:[^`]|``)*`/s", ' ', $inner ) ) ) {
			throw new \UnexpectedValueException( 'CREATE with a query' );
		}
		// Table options after the column list: only the ones SHOW CREATE TABLE writes.
		$opts = trim( $bare );
		$ok   = '/^(?:(?:DEFAULT\s+)?(?:ENGINE|AUTO_INCREMENT|CHARSET|CHARACTER\s+SET|COLLATE|ROW_FORMAT|COMMENT|KEY_BLOCK_SIZE|PACK_KEYS|CHECKSUM|DELAY_KEY_WRITE|STATS_PERSISTENT|STATS_AUTO_RECALC|STATS_SAMPLE_PAGES|PAGE_CHECKSUM|TRANSACTIONAL|AVG_ROW_LENGTH|MAX_ROWS|MIN_ROWS|PAGE_COMPRESSED|PAGE_COMPRESSION_LEVEL|ENCRYPTED|ENCRYPTION_KEY_ID)\s*=?\s*[A-Za-z0-9_]*\s*)*$/i';
		if ( '' !== $opts && ! preg_match( $ok, $opts ) ) {
			throw new \UnexpectedValueException( 'unknown table options' );
		}
		return strtr( $rest, array( '%' => '%%' ) );
	}

	/**
	 * Parse "VALUES (...),(...)" as written by Db_Dumper into placeholders and values.
	 *
	 * @return array [ tuples SQL with placeholders, values ]
	 * @throws \UnexpectedValueException
	 */
	private static function insert_values( $rest ) {
		if ( ! preg_match( '/^VALUES\s*/', $rest, $m ) ) {
			throw new \UnexpectedValueException( 'INSERT without VALUES' );
		}
		$token = '/\G\s*(?:(\()|(\))|(,)|(NULL)|\'((?:[^\'\\\\]++|\\\\.)*+)\'|0x([0-9A-Fa-f]+)|(-?[0-9][0-9.eE+\-]*))/As';
		$pos    = strlen( $m[0] );
		$len    = strlen( $rest );
		$tuples = array();
		$args   = array();
		$row    = null;
		$expect = 'open';
		while ( $pos < $len ) {
			if ( ! preg_match( $token, $rest, $t, 0, $pos ) ) {
				if ( '' === trim( substr( $rest, $pos ) ) ) {
					break;
				}
				throw new \UnexpectedValueException( 'unexpected value' );
			}
			$pos += strlen( $t[0] );
			if ( isset( $t[1] ) && '' !== $t[1] ) {
				if ( 'open' !== $expect ) {
					throw new \UnexpectedValueException( 'malformed row' );
				}
				$row    = array();
				$expect = 'value';
			} elseif ( isset( $t[2] ) && '' !== $t[2] ) {
				if ( 'more' !== $expect ) {
					throw new \UnexpectedValueException( 'malformed row' );
				}
				$tuples[] = '(' . implode( ',', $row ) . ')';
				$expect   = 'sep';
			} elseif ( isset( $t[3] ) && '' !== $t[3] ) {
				if ( 'more' === $expect ) {
					$expect = 'value';
				} elseif ( 'sep' === $expect ) {
					$expect = 'open';
				} else {
					throw new \UnexpectedValueException( 'malformed row' );
				}
			} else {
				if ( 'value' !== $expect ) {
					throw new \UnexpectedValueException( 'malformed row' );
				}
				if ( isset( $t[4] ) && '' !== $t[4] ) {
					$row[] = 'NULL';
				} elseif ( isset( $t[6] ) && '' !== $t[6] ) {
					$row[]  = 'UNHEX(%s)';
					$args[] = $t[6];
				} elseif ( isset( $t[7] ) && '' !== $t[7] ) {
					if ( ! is_numeric( $t[7] ) ) {
						throw new \UnexpectedValueException( 'invalid number' );
					}
					$row[]  = '%s';
					$args[] = $t[7];
				} else {
					$row[]  = '%s';
					$args[] = self::unescape( $t[5] );
				}
				$expect = 'more';
			}
		}
		if ( 'sep' !== $expect || ! $tuples ) {
			throw new \UnexpectedValueException( 'incomplete INSERT' );
		}
		return array( implode( ',', $tuples ), $args );
	}

	/** Reverse of Db_Dumper::escape(). */
	private static function unescape( $s ) {
		if ( false === strpos( $s, '\\' ) ) {
			return $s;
		}
		return strtr(
			$s,
			array(
				'\\\\' => '\\',
				"\\'"    => "'",
				'\\"'    => '"',
				'\\0'    => "\0",
				'\\n'    => "\n",
				'\\r'    => "\r",
				'\\Z'    => "\x1a",
				'\\t'    => "\t",
			)
		);
	}

	public static function session_setup() {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- session settings, nothing to cache.
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS=0' );
		$wpdb->query( "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO'" );
		$wpdb->query( $wpdb->prepare( 'SET NAMES %s', preg_replace( '/[^a-z0-9_]/i', '', (string) $wpdb->charset ) ) );
		// phpcs:enable
	}

	/**
	 * Import statements into temporary tables. Returns true when done.
	 */
	public static function import( Job $job, $sql_file, $deadline ) {
		global $wpdb;
		self::session_setup();
		$meta = $job->data['dbmeta'];
		$old  = (string) ( $meta['prefix'] ?? $wpdb->base_prefix );
		$new  = $wpdb->base_prefix;
		$tmp  = self::tmp( $job );
		$s    = $job->data['db_import'] ?? array(
			'pos'    => 0,
			'stmts'  => 0,
			'tables' => array(),
			'size'   => filesize( $sql_file ),
		);

		$fh = fopen( $sql_file, 'rb' ); // phpcs:ignore
		fseek( $fh, $s['pos'] );
		$buffer = '';

		while ( microtime( true ) < $deadline ) {
			$line = fgets( $fh );
			if ( false === $line ) {
				break;
			}
			if ( '' === $buffer && ( 0 === strpos( $line, '--' ) || '' === trim( $line ) ) ) {
				$s['pos'] = ftell( $fh );
				continue;
			}
			$buffer .= $line;
			if ( ';' !== substr( rtrim( $line ), -1 ) ) {
				continue; // Statement continues on next line.
			}
			$sql    = rtrim( $buffer );
			$buffer = '';

			if ( preg_match( '/^SET (NAMES|FOREIGN_KEY_CHECKS|SQL_MODE)/i', $sql ) ) {
				$s['pos'] = ftell( $fh );
				continue; // Session settings are handled by session_setup().
			}

			// Only the three statement types the dumper writes are accepted, and each one is
			// pointed at this restore's own temporary table. Anything else aborts the restore.
			if ( ! preg_match( '/^(DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO) `((?:[^`]|``)+)`/', $sql, $m ) ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				throw new \RuntimeException( esc_html( sprintf( 'Unexpected statement in the database backup (%s…). Your live site was not changed.', substr( $sql, 0, 40 ) ) ) );
			}
			$orig  = str_replace( '``', '`', $m[2] );
			$final = self::map_table( $orig, $old, $new );
			if ( ! preg_match( '/^[A-Za-z0-9_$\-]+$/', $final ) || strlen( $tmp . $final ) > 64 ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				throw new \RuntimeException( esc_html( "Unsupported table name in the database backup: $final. Your live site was not changed." ) );
			}
			if ( 'CREATE TABLE' === $m[1] ) {
				$s['tables'][] = $final;
				$job->progress( sprintf( /* translators: %s: value */ __( 'Importing table %s…', 'beezy-backup' ), $final ), $s['pos'] / max( 1, $s['size'] ) * 100 );
			}

			try {
				$ok = self::run( $m[1], $tmp . $final, substr( $sql, strlen( $m[0] ) ) );
				if ( ! $ok && 'CREATE TABLE' === $m[1] && preg_match( '/collation|character set/i', $wpdb->last_error ) ) {
					// MySQL 8 collations on MariaDB / older MySQL.
					$ok = self::run( $m[1], $tmp . $final, preg_replace( '/utf8mb4_0900_[a-z_]+/', 'utf8mb4_unicode_520_ci', substr( $sql, strlen( $m[0] ) ) ) );
					if ( $ok && empty( $s['collation_note'] ) ) {
						$job->log( 'Converted MySQL 8 collations to utf8mb4_unicode_520_ci for compatibility.' );
						$s['collation_note'] = 1;
					}
				}
			} catch ( \UnexpectedValueException $e ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				throw new \RuntimeException( esc_html( sprintf( 'The database backup contains a statement Beezy Backup did not write (%s, table %s). Your live site was not changed.', $e->getMessage(), $orig ) ) );
			}
			if ( ! $ok ) {
				$error = $wpdb->last_error;
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				throw new \RuntimeException( esc_html( sprintf( 'Database import error: %s (table %s). Your live site was not changed.', $error, $final ) ) );
			}
			++$s['stmts'];
			$s['pos'] = ftell( $fh );
		}

		$eof  = feof( $fh );
		fclose( $fh ); // phpcs:ignore
		if ( $eof && '' !== trim( $buffer ) ) {
			throw new \RuntimeException( esc_html( 'The database dump ends with an incomplete statement (truncated file?). Your live site was not changed.' ) );
		}
		$done = $eof;
		$job->data['db_import'] = $s;
		if ( $done ) {
			$job->log( sprintf( 'Imported %d statements into %d temporary tables.', $s['stmts'], count( $s['tables'] ) ) );
		}
		return $done;
	}

	/**
	 * Swap temporary tables into place atomically, then drop the old ones.
	 */
	public static function swap( Job $job, array $tables ) {
		global $wpdb;
		self::session_setup();
		$tmp      = self::tmp( $job );
		$prev     = self::old( $job );
		$existing = array_flip( (array) $wpdb->get_col( 'SHOW TABLES' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- live table list needed during restore.
		$args     = array();
		$old      = array();
		foreach ( array_unique( $tables ) as $t ) {
			if ( ! isset( $existing[ $tmp . $t ] ) ) {
				continue;
			}
			if ( isset( $existing[ $t ] ) ) {
				array_push( $args, $t, $prev . $t );
				$old[] = $prev . $t;
			}
			array_push( $args, $tmp . $t, $t );
		}
		if ( ! $args ) {
			throw new \RuntimeException( esc_html( 'No tables to restore.' ) );
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one %i pair per table; tables of this restore only.
		$ok = $wpdb->query( $wpdb->prepare( 'RENAME TABLE ' . implode( ', ', array_fill( 0, count( $args ) / 2, '%i TO %i' ) ), $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- two identifiers per table, counted above.
		if ( false === $ok ) {
			throw new \RuntimeException( esc_html( 'Could not swap restored tables into place: ' . $wpdb->last_error . '. Your live site was not changed.' ) );
		}
		foreach ( $old as $t ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $t ) );
		}
		// phpcs:enable
		$job->log( sprintf( 'Swapped %d restored tables into place.', count( $tables ) ) );
	}

	/**
	 * Remove the temporary tables of this restore (failed or cancelled restore).
	 * Only tables with this restore's random prefix are touched.
	 */
	public static function drop_temp_tables( Job $job ) {
		global $wpdb;
		$tmp = self::tmp( $job );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- table list of this restore, nothing to cache.
		$list = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $tmp ) . '%' ) );
		foreach ( $list as $t ) {
			if ( 0 === strpos( $t, $tmp ) ) {
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $t ) );
			}
		}
		// phpcs:enable
	}
}
