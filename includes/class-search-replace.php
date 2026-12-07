<?php
namespace BeezyBackup;

defined( 'ABSPATH' ) || exit;

/**
 * Serialization-safe search & replace across database tables, resumable by
 * primary key. Used when restoring a backup on a different URL or path.
 */
final class Search_Replace {

	const BATCH = 300;

	/**
	 * Build the replacement pairs for moving from $old to $new URLs/paths.
	 */
	public static function pairs( array $old, array $new ) {
		$pairs = array();
		foreach ( array( 'home', 'siteurl' ) as $k ) {
			$o = untrailingslashit( (string) ( $old[ $k ] ?? '' ) );
			$n = untrailingslashit( (string) ( $new[ $k ] ?? '' ) );
			if ( '' === $o || '' === $n || $o === $n ) {
				continue;
			}
			$hostpath = preg_replace( '#^https?:#i', '', $o ); // //example.com/path
			$new_hp   = preg_replace( '#^https?:#i', '', $n );
			foreach ( array( 'http:', 'https:' ) as $scheme ) {
				$pairs[ $scheme . $hostpath ]                           = $n;
				$pairs[ str_replace( '/', '\\/', $scheme . $hostpath ) ] = str_replace( '/', '\\/', $n );
			}
			// Protocol-relative and urlencoded variants.
			$pairs[ $hostpath ]                       = $new_hp;
			$pairs[ rawurlencode( $o ) ]              = rawurlencode( $n );
		}
		foreach ( array( 'abspath', 'content' ) as $k ) {
			$o = untrailingslashit( (string) ( $old[ $k ] ?? '' ) );
			$n = untrailingslashit( (string) ( $new[ $k ] ?? '' ) );
			if ( '' !== $o && '' !== $n && $o !== $n && strlen( $o ) > 3 ) {
				$pairs[ $o ] = $n;
			}
		}
		/**
		 * Search & replace pairs used when restoring onto another URL or path.
		 */
		$pairs = (array) apply_filters( 'beezy_backup_search_replace_pairs', $pairs, $old, $new );
		// Longest first so specific strings win over their prefixes.
		uksort(
			$pairs,
			static function ( $a, $b ) {
				return strlen( $b ) <=> strlen( $a );
			}
		);
		return array_filter(
			$pairs,
			static function ( $to, $from ) {
				return $from !== $to;
			},
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * Process one table batch-by-batch. Returns true when the table is done.
	 *
	 * @param array $s state: last (pk), changed (count)
	 */
	public static function table( $table, array $pairs, array &$s, $deadline ) {
		global $wpdb;
		$cols = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- restore tables, nothing to cache.
		$pk   = null;
		$text = array();
		$pks  = array();
		foreach ( (array) $cols as $c ) {
			if ( 'PRI' === $c['Key'] ) {
				$pks[] = $c['Field'];
			}
			if ( preg_match( '/(char|text|blob|json|enum|set)/i', $c['Type'] ) && ! preg_match( '/^(enum|set)/i', $c['Type'] ) ) {
				$text[] = $c['Field'];
			}
		}
		if ( 1 === count( $pks ) ) {
			$pk = $pks[0];
		}
		if ( ! $text || ! $pairs ) {
			return true;
		}
		if ( ! $pk ) {
			return self::table_without_pk( $table, $text, $pairs, $s );
		}

		// Every identifier and value goes through prepare() (%i / %s / %d).
		$select = array_values( array_unique( array_merge( array( $pk ), $text ) ) );
		$largs  = array();
		foreach ( $text as $col ) {
			foreach ( array_keys( $pairs ) as $n ) {
				array_push( $largs, $col, '%' . $wpdb->esc_like( $n ) . '%' );
			}
		}

		while ( microtime( true ) < $deadline ) {
			$after = isset( $s['last'] );
			$args  = array_merge( $select, array( $table ), $largs, $after ? array( $pk, $s['last'] ) : array(), array( $pk, self::BATCH ) );
			// Placeholders only: one %i per selected column, one "%i LIKE %s" per column/needle pair.
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ' . implode( ', ', array_fill( 0, count( $select ), '%i' ) ) . ' FROM %i WHERE (' . implode( ' OR ', array_fill( 0, count( $largs ) / 2, '%i LIKE %s' ) ) . ')' . ( $after ? ' AND %i > %s' : '' ) . ' ORDER BY %i ASC LIMIT %d', $args ), ARRAY_A );
			if ( $wpdb->last_error ) {
				throw new \RuntimeException( esc_html( "Search/replace failed on $table: " . $wpdb->last_error ) );
			}
			foreach ( (array) $rows as $row ) {
				$update = array();
				foreach ( $text as $col ) {
					if ( null === $row[ $col ] ) {
						continue;
					}
					$new = self::replace( $row[ $col ], $pairs );
					if ( $new !== $row[ $col ] ) {
						$update[ $col ] = $new;
					}
				}
				if ( $update ) {
					$uargs = array( $table );
					foreach ( $update as $col => $val ) {
						array_push( $uargs, $col, $val );
					}
					array_push( $uargs, $pk, $row[ $pk ] );
					// One "%i = %s" per changed column; row-by-row rewrite of the restored tables.
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
					$wpdb->query( $wpdb->prepare( 'UPDATE %i SET ' . implode( ', ', array_fill( 0, count( $update ), '%i = %s' ) ) . ' WHERE %i = %s', $uargs ) );
					$s['changed'] = (int) ( $s['changed'] ?? 0 ) + 1;
				}
				$s['last'] = $row[ $pk ];
			}
			if ( count( (array) $rows ) < self::BATCH ) {
				return true;
			}
		}
		return false;
	}

	private static function table_without_pk( $table, array $text, array $pairs, array &$s ) {
		global $wpdb;
		// Plain string replace only (no serialized data) for tables without a primary key.
		foreach ( $text as $col ) {
			foreach ( $pairs as $from => $to ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- restore tables, nothing to cache.
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET %i = REPLACE(%i, %s, %s) WHERE %i LIKE %s', $table, $col, $col, $from, $to, $col, '%' . $wpdb->esc_like( $from ) . '%' ) );
			}
		}
		return true;
	}

	/**
	 * Replace inside a value, recursing into serialized data and JSON-safe.
	 */
	public static function replace( $data, array $pairs ) {
		if ( is_string( $data ) ) {
			if ( self::is_serialized( $data ) ) {
				$u = @unserialize( $data, array( 'allowed_classes' => array( 'stdClass' ) ) ); // phpcs:ignore
				if ( false !== $u || 'b:0;' === $data ) {
					if ( ! self::has_incomplete( $u ) ) {
						return serialize( self::replace_deep( $u, $pairs ) ); // phpcs:ignore
					}
				}
				// Could not safely unserialize: fall back to length-fixing replace.
				return self::replace_serialized_string( $data, $pairs );
			}
			return strtr( $data, $pairs );
		}
		return $data;
	}

	private static function replace_deep( $data, array $pairs ) {
		if ( is_string( $data ) ) {
			return self::replace( $data, $pairs );
		}
		if ( is_array( $data ) ) {
			$out = array();
			foreach ( $data as $k => $v ) {
				$out[ is_string( $k ) ? strtr( $k, $pairs ) : $k ] = self::replace_deep( $v, $pairs );
			}
			return $out;
		}
		if ( $data instanceof \stdClass ) {
			foreach ( get_object_vars( $data ) as $k => $v ) {
				$data->$k = self::replace_deep( $v, $pairs );
			}
		}
		return $data;
	}

	private static function has_incomplete( $data ) {
		if ( $data instanceof \__PHP_Incomplete_Class ) {
			return true;
		}
		if ( is_array( $data ) || $data instanceof \stdClass ) {
			foreach ( (array) $data as $v ) {
				if ( self::has_incomplete( $v ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Replace inside serialized data containing class instances without
	 * instantiating them: rewrite each s:N:"..."; token and fix its length.
	 */
	private static function replace_serialized_string( $data, array $pairs ) {
		$out = '';
		$len = strlen( $data );
		$i   = 0;
		while ( $i < $len ) {
			if ( 's' === $data[ $i ] && ':' === ( $data[ $i + 1 ] ?? '' ) && preg_match( '/\Gs:(\d+):"/', $data, $m, 0, $i ) ) {
				$n     = (int) $m[1];
				$start = $i + strlen( $m[0] );
				$str   = substr( $data, $start, $n );
				if ( '";' === substr( $data, $start + $n, 2 ) ) {
					$new  = self::replace( $str, $pairs );
					$out .= 's:' . strlen( $new ) . ':"' . $new . '";';
					$i    = $start + $n + 2;
					continue;
				}
			}
			$out .= $data[ $i ];
			++$i;
		}
		return $out;
	}

	private static function is_serialized( $data ) {
		$data = trim( $data );
		if ( strlen( $data ) < 4 || ':' !== $data[1] ) {
			return 'N;' === $data;
		}
		return (bool) preg_match( '/^([adObis]):/', $data ) && in_array( substr( $data, -1 ), array( ';', '}' ), true );
	}
}
