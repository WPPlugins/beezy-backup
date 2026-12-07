<?php
namespace BeezyBackup;

defined( 'ABSPATH' ) || exit;

/**
 * Resumable, batched SQL dump written to a gzip file.
 *
 * Format: one SQL statement per line (newlines inside values are escaped,
 * CREATE TABLE is collapsed onto one line). Header comments carry the site
 * metadata used for migration; "-- bzb:complete" marks an intact dump.
 */
final class Db_Dumper {

	const BATCH          = 500;
	const MAX_STATEMENT  = 1048576; // 1 MB per INSERT.

	public static function tables() {
		global $wpdb;
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SHOW FULL TABLES LIKE %s', $wpdb->esc_like( $wpdb->base_prefix ) . '%' ), ARRAY_N ); // phpcs:ignore
		$tables = array();
		foreach ( (array) $rows as $r ) {
			if ( isset( $r[1] ) && 'VIEW' === strtoupper( $r[1] ) ) {
				continue;
			}
			$tables[] = $r[0];
		}
		return apply_filters( 'beezy_backup_db_tables', $tables );
	}

	/**
	 * @return bool true when the dump is complete.
	 */
	public static function run( Job $job, $file, $deadline ) {
		global $wpdb;

		$s = $job->data['db_dump'] ?? array(
			'tables' => self::tables(),
			'ti'     => 0,
			'phase'  => 'header',
			'last'   => null,
			'offset' => 0,
			'meta'   => null,
			'rows'   => 0,
		);

		clearstatcache( true, $file );
		$member_start = file_exists( $file ) ? (int) filesize( $file ) : 0; // Each run appends one gzip member.
		$gz           = gzopen( $file, 'ab6' );
		if ( ! $gz ) {
			throw new \RuntimeException( esc_html( 'Cannot open database dump file for writing: ' . basename( $file ) ) );
		}

		$saved_queries = defined( 'SAVEQUERIES' ) && SAVEQUERIES;
		$put           = static function ( $data ) use ( $gz, $file ) {
			if ( '' !== $data && gzwrite( $gz, $data ) !== strlen( $data ) ) {
				gzclose( $gz );
				throw new \RuntimeException( esc_html( 'Could not write to ' . basename( $file ) . ' (disk full or not writable).' ) );
			}
		};

		while ( microtime( true ) < $deadline ) {
			if ( 'header' === $s['phase'] ) {
				$put( self::header( count( $s['tables'] ) ) );
				$s['phase'] = 'create';
				$job->log( sprintf( 'Dumping %d database tables.', count( $s['tables'] ) ) );
				continue;
			}

			if ( $s['ti'] >= count( $s['tables'] ) ) {
				$put( "SET FOREIGN_KEY_CHECKS=1;\n-- bzb:complete\n" );
				if ( ! gzclose( $gz ) ) {
					throw new \RuntimeException( esc_html( 'Could not finish ' . basename( $file ) . ' (disk full or not writable).' ) );
				}
				self::verify( $file, $member_start );
				$job->log( sprintf( 'Database dump finished: %d rows.', $s['rows'] ) );
				unset( $job->data['db_dump'] );
				return true;
			}

			$table = $s['tables'][ $s['ti'] ];
			$q     = self::quote_id( $table );

			if ( 'create' === $s['phase'] ) {
				$create = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $table ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- live export, nothing to cache.
				if ( empty( $create[1] ) ) {
					$job->log( "Skipping table $table: cannot read structure.", 'warning' );
					++$s['ti'];
					continue;
				}
				$sql = preg_replace( '/\s*[\r\n]+\s*/', ' ', $create[1] );
				$put( "\n-- bzb:table=$table\nDROP TABLE IF EXISTS $q;\n$sql;\n" );
				$s['meta']   = self::table_meta( $table );
				$s['phase']  = 'rows';
				$s['last']   = null;
				$s['offset'] = 0;
				continue;
			}

			// Rows phase.
			$meta = $s['meta'];
			// phpcs:disable WordPress.DB.DirectDatabaseQuery -- live export in batches, nothing to cache.
			if ( $meta['pk'] && null !== $s['last'] ) {
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE %i > %d ORDER BY %i ASC LIMIT %d', $table, $meta['pk'], $s['last'], $meta['pk'], self::BATCH ), ARRAY_A );
			} elseif ( $meta['pk'] ) {
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY %i ASC LIMIT %d', $table, $meta['pk'], self::BATCH ), ARRAY_A );
			} else {
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i LIMIT %d, %d', $table, (int) $s['offset'], self::BATCH ), ARRAY_A );
			}
			// phpcs:enable
			if ( $wpdb->last_error ) {
				throw new \RuntimeException( esc_html( "Error reading table $table: " . $wpdb->last_error ) );
			}
			if ( $saved_queries ) {
				$wpdb->queries = array();
			}

			if ( $rows ) {
				$put( self::inserts( $q, $rows, $meta['cols'] ) );
				$s['rows']   += count( $rows );
				$s['offset'] += count( $rows );
				if ( $meta['pk'] ) {
					$last      = end( $rows );
					$s['last'] = $last[ $meta['pk'] ];
				}
			}
			if ( count( (array) $rows ) < self::BATCH ) {
				++$s['ti'];
				$s['phase'] = 'create';
				$job->progress( sprintf( 'Database: %d/%d tables', $s['ti'], count( $s['tables'] ) ), $s['ti'] / max( 1, count( $s['tables'] ) ) * 100 );
			}
		}

		if ( ! gzclose( $gz ) ) {
			throw new \RuntimeException( esc_html( 'Could not write to ' . basename( $file ) . ' (disk full or not writable).' ) );
		}
		$job->data['db_dump'] = $s;
		return false;
	}

	private static function header( $count ) {
		global $wpdb;
		$meta = array(
			'version'   => BEEZY_BACKUP_VERSION,
			'wpversion' => get_bloginfo( 'version' ),
			'siteurl'   => get_option( 'siteurl' ),
			'home'      => get_option( 'home' ),
			'prefix'    => $wpdb->base_prefix,
			'abspath'   => wp_normalize_path( ABSPATH ),
			'content'   => wp_normalize_path( WP_CONTENT_DIR ),
			'charset'   => $wpdb->charset,
			'multisite' => is_multisite() ? 1 : 0,
			'tables'    => $count,
			'created'   => gmdate( 'c' ),
		);
		$out = "-- Beezy Backup database dump\n";
		foreach ( $meta as $k => $v ) {
			$out .= "-- bzb:$k=" . str_replace( array( "\r", "\n" ), '', (string) $v ) . "\n";
		}
		$out .= "SET NAMES {$wpdb->charset};\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n";
		return $out;
	}

	private static function table_meta( $table ) {
		global $wpdb;
		$cols = array();
		$ints = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A ) as $c ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- live export.
			$type = strtolower( $c['Type'] );
			if ( preg_match( '/^(tinyint|smallint|mediumint|int|integer|bigint|decimal|numeric|float|double|real)\b/', $type ) ) {
				$kind = 'num';
			} elseif ( preg_match( '/(blob|binary|^bit)/', $type ) ) {
				$kind = 'bin';
			} else {
				$kind = 'str';
			}
			$cols[ $c['Field'] ] = $kind;
			if ( preg_match( '/^(tinyint|smallint|mediumint|int|integer|bigint)\b/', $type ) ) {
				$ints[ $c['Field'] ] = true;
			}
		}
		$pk   = null;
		$keys = $wpdb->get_results( $wpdb->prepare( 'SHOW KEYS FROM %i WHERE Key_name = %s', $table, 'PRIMARY' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- live export.
		if ( is_array( $keys ) && 1 === count( $keys ) && isset( $ints[ $keys[0]['Column_name'] ] ) ) {
			$pk = $keys[0]['Column_name'];
		}
		return array(
			'cols' => $cols,
			'pk'   => $pk,
		);
	}

	private static function inserts( $q, array $rows, array $cols ) {
		$out  = '';
		$stmt = '';
		foreach ( $rows as $row ) {
			$vals = array();
			foreach ( $row as $field => $v ) {
				$vals[] = self::value( $v, $cols[ $field ] ?? 'str' );
			}
			$tuple = '(' . implode( ',', $vals ) . ')';
			if ( '' === $stmt ) {
				$stmt = "INSERT INTO $q VALUES $tuple";
			} else {
				$stmt .= ",$tuple";
			}
			if ( strlen( $stmt ) >= self::MAX_STATEMENT ) {
				$out .= $stmt . ";\n";
				$stmt = '';
			}
		}
		if ( '' !== $stmt ) {
			$out .= $stmt . ";\n";
		}
		return $out;
	}

	private static function value( $v, $kind ) {
		if ( null === $v ) {
			return 'NULL';
		}
		if ( 'num' === $kind && is_numeric( $v ) ) {
			return (string) $v;
		}
		if ( 'bin' === $kind ) {
			return '' === $v ? "''" : '0x' . bin2hex( $v );
		}
		return "'" . self::escape( (string) $v ) . "'";
	}

	public static function escape( $s ) {
		return strtr(
			$s,
			array(
				'\\'   => '\\\\',
				"\0"   => '\\0',
				"\n"   => '\\n',
				"\r"   => '\\r',
				"'"    => "\\'",
				"\x1a" => '\\Z',
			)
		);
	}

	/**
	 * Read the end of the finished dump back and check the completion marker,
	 * so a truncated or damaged file is never treated as a good backup.
	 *
	 * @throws \RuntimeException
	 */
	public static function verify( $file, $member_start = 0 ) {
		// The last gzip member holds the end of the dump; earlier members were checked as they were written.
		$fh   = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$data = false;
		if ( $fh ) {
			fseek( $fh, (int) $member_start );
			$data = stream_get_contents( $fh );
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		$plain = is_string( $data ) && '' !== $data ? @gzdecode( $data ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! is_string( $plain ) || false === strpos( substr( $plain, -200 ), '-- bzb:complete' ) ) {
			throw new \RuntimeException( esc_html( basename( $file ) . ' is incomplete or damaged after writing (disk full?). The backup was stopped and older backups were kept.' ) );
		}
		return true;
	}

	public static function quote_id( $name ) {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}
}
