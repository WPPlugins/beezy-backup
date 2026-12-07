<?php
namespace BeezyBackup;

defined( 'ABSPATH' ) || exit;

/**
 * Archives one entity (plugins, themes, uploads, others) into one or more
 * split ZIP files, resumably.
 */
final class File_Archiver {

	const MAX_ENTRIES   = 60000;
	const MAX_FILE_SIZE = 2147483000; // ~2 GB: larger files are skipped (ZIP32 limits).

	/**
	 * @return bool true when the entity is fully archived.
	 */
	public static function run( Job $job, $entity, $deadline ) {
		$key = 'files_' . $entity;
		$s   = $job->data[ $key ] ?? null;

		if ( null === $s ) {
			$root = Paths::entity_root( $entity );
			if ( ! $root || ! is_dir( $root ) ) {
				$job->log( sprintf( 'Skipping %s: directory not found.', $entity ), 'warning' );
				return true;
			}
			$list = Paths::work_dir( $job->nonce ) . "/$entity.list";
			list( $count, $bytes ) = self::build_list( $job, $entity, $root, $list );
			$job->log( sprintf( '%s: %d files, %s to archive.', Paths::entity_label( $entity ), $count, size_format( $bytes ) ) );
			$s = array(
				'root'     => $root,
				'list'     => $list,
				'pos'      => 0,
				'count'    => $count,
				'bytes'    => $bytes,
				'done'     => 0,
				'doneb'    => 0,
				'part'     => 1,
				'zip'      => null,
				'archives' => array(),
				'line'     => null,
			);
		}

		$split = (int) Settings::get( 'split_mb' ) * 1048576;
		$fh    = fopen( $s['list'], 'rb' ); // phpcs:ignore
		fseek( $fh, $s['pos'] );

		while ( microtime( true ) < $deadline ) {
			if ( null === $s['zip'] ) {
				$name     = Paths::archive_name( $job->data['time'], $job->nonce, $entity, $s['part'] );
				$s['zip'] = Zip_Writer::open( Paths::backup_dir() . '/' . $name );
				@unlink( $s['zip']['path'] ); // phpcs:ignore -- Fresh part.
				@unlink( $s['zip']['cd'] ); // phpcs:ignore
			}

			if ( null === $s['line'] ) {
				$line = fgets( $fh );
				if ( false === $line ) {
					break; // List exhausted.
				}
				$s['pos']  = ftell( $fh );
				$s['line'] = rtrim( $line, "\n" );
			}

			$parts = explode( "\t", $s['line'] );
			$rel   = (string) $parts[0];
			$size  = (string) ( $parts[1] ?? '' );
			// Only lines this plugin wrote are accepted: "relative/path<TAB>size", no parent or absolute paths.
			if ( 2 !== count( $parts ) || '' === $rel || ! preg_match( '/^(-1|\d+)$/', $size ) || '/' === $rel[0] || preg_match( '#(^|/)\.\.(/|$)#', $rel ) ) {
				$job->log( 'Invalid entry in the file list skipped: ' . wp_json_encode( $s['line'] ), 'warning' );
				$s['line'] = null;
				continue;
			}
			if ( '-1' === $size ) {
				Zip_Writer::add_dir( $s['zip'], $rel );
				$r = true;
			} else {
				$r = Zip_Writer::add_file( $s['zip'], $s['root'] . '/' . $rel, $rel, $deadline );
				if ( null === $r ) {
					$job->log( "Could not read file, skipped: $rel", 'warning' );
					$r = true;
				}
			}
			if ( ! $r ) {
				break; // Large file in progress.
			}
			$s['line']   = null;
			++$s['done'];
			$s['doneb'] += (int) $size;

			if ( $s['zip']['entries'] >= self::MAX_ENTRIES || Zip_Writer::current_size( $s['zip'] ) >= $split ) {
				self::close_part( $job, $s );
				++$s['part'];
			}

			if ( 0 === $s['done'] % 50 ) {
				$job->progress(
					sprintf( '%s: %d/%d files', Paths::entity_label( $entity ), $s['done'], $s['count'] ),
					$s['bytes'] ? $s['doneb'] / $s['bytes'] * 100 : 100
				);
			}
		}

		$finished = null === $s['line'] && feof( $fh );
		fclose( $fh ); // phpcs:ignore

		if ( $finished ) {
			if ( null !== $s['zip'] && ( $s['zip']['entries'] > 0 || empty( $s['archives'] ) ) ) {
				self::close_part( $job, $s );
			} elseif ( null !== $s['zip'] ) {
				@unlink( $s['zip']['path'] ); // phpcs:ignore
				@unlink( $s['zip']['cd'] ); // phpcs:ignore
			}
			$job->data['archives'][ $entity ] = $s['archives'];
			@unlink( $s['list'] ); // phpcs:ignore
			unset( $job->data[ $key ] );
			$job->progress( sprintf( '%s archived', Paths::entity_label( $entity ) ), 100 );
			return true;
		}

		$job->data[ $key ] = $s;
		return false;
	}

	private static function close_part( Job $job, array &$s ) {
		Zip_Writer::finalize( $s['zip'] );
		$name            = basename( $s['zip']['path'] );
		$s['archives'][] = $name;
		$job->log( sprintf( 'Created %s (%d entries, %s).', $name, $s['zip']['entries'], size_format( filesize( $s['zip']['path'] ) ) ) );
		$s['zip'] = null;
	}

	/**
	 * Walk the entity root and write "relative/path\tsize" lines. Empty
	 * directories are written with size -1.
	 */
	private static function build_list( Job $job, $entity, $root, $list_file ) {
		$hard     = Paths::hard_excludes( $entity );
		$user     = Paths::user_excludes( $entity );
		$patterns = array_merge( $hard, $user );
		$out      = fopen( $list_file, 'wb' ); // phpcs:ignore
		if ( ! $out ) {
			throw new \RuntimeException( esc_html( 'Cannot write the file list ' . basename( $list_file ) . '.' ) );
		}
		$put   = static function ( $line ) use ( $out, $list_file ) {
			if ( fwrite( $out, $line ) !== strlen( $line ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				throw new \RuntimeException( esc_html( 'Could not write to ' . basename( $list_file ) . ' (disk full or not writable).' ) );
			}
		};
		$count    = 0;
		$bytes    = 0;
		$skipped  = 0;

		$stack = array( '' );
		while ( $stack ) {
			$rel_dir = array_pop( $stack );
			$abs_dir = '' === $rel_dir ? $root : "$root/$rel_dir";
			$items   = @scandir( $abs_dir ); // phpcs:ignore
			if ( false === $items ) {
				$job->log( "Cannot read directory, skipped: $rel_dir", 'warning' );
				continue;
			}
			$has_children = false;
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$rel = '' === $rel_dir ? $item : "$rel_dir/$item";
				$abs = "$root/$rel";
				// The list is one "path<TAB>size" line per entry, so a name containing a line break or tab
				// (file or folder) could add entries of its own. Such names are skipped with their contents.
				if ( false !== strpbrk( $item, "\n\r\t" ) ) {
					$job->log( 'Name with control characters skipped: ' . wp_json_encode( $rel ), 'warning' );
					continue;
				}
				if ( Paths::is_excluded( $rel, $patterns ) ) {
					continue;
				}
				$has_children = true;
				if ( is_link( $abs ) ) {
					++$skipped;
					continue;
				}
				if ( is_dir( $abs ) ) {
					$stack[] = $rel;
					continue;
				}
				if ( ! is_file( $abs ) ) {
					continue;
				}
				$size = (int) @filesize( $abs ); // phpcs:ignore
				if ( $size > self::MAX_FILE_SIZE ) {
					$job->log( sprintf( 'File larger than 2 GB skipped: %s (%s)', $rel, size_format( $size ) ), 'warning' );
					continue;
				}
				$put( "$rel\t$size\n" );
				++$count;
				$bytes += $size;
			}
			if ( ! $has_children && '' !== $rel_dir ) {
				$put( "$rel_dir\t-1\n" );
			}
		}
		fclose( $out ); // phpcs:ignore
		if ( $skipped ) {
			$job->log( sprintf( '%d symbolic links were not followed.', $skipped ) );
		}
		return array( $count, $bytes );
	}
}
