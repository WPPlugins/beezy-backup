<?php
namespace BeezyBackup;

defined( 'ABSPATH' ) || exit;

/**
 * Minimal append-only ZIP writer whose state is a plain array, so archiving
 * can stop after any chunk and resume in a later request — even in the middle
 * of a large file. Output is a standard ZIP readable by ZipArchive/unzip.
 *
 * Limits (kept far from ZIP32 boundaries by the archiver): < 65,000 entries
 * and < 4 GB per archive.
 */
final class Zip_Writer {

	const CHUNK = 8388608; // 8 MB

	/** Extensions that are already compressed: stored, not deflated. */
	const STORE_EXT = 'jpg,jpeg,png,gif,webp,avif,heic,mp4,m4v,mov,webm,mkv,avi,mp3,m4a,ogg,wav,flac,zip,gz,tgz,bz2,xz,7z,rar,woff,woff2,pdf,docx,xlsx,pptx';

	public static function open( $path ) {
		return array(
			'path'    => $path,
			'cd'      => $path . '.cd',
			'entries' => 0,
			'cur'     => null,
		);
	}

	/**
	 * Append bytes to a file and fail loudly when the disk refuses them, so a
	 * truncated archive can never be reported as a successful backup.
	 *
	 * @throws \RuntimeException
	 */
	private static function append( $path, $data ) {
		if ( '' === $data ) {
			return;
		}
		$written = file_put_contents( $path, $data, FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( strlen( $data ) !== $written ) {
			throw new \RuntimeException( esc_html( 'Could not write to ' . basename( $path ) . ' (disk full or not writable).' ) );
		}
	}

	/** @throws \RuntimeException */
	private static function fwrite_all( $fh, $data, $path ) {
		if ( '' === $data ) {
			return;
		}
		$written = fwrite( $fh, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		if ( strlen( $data ) !== $written ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			throw new \RuntimeException( esc_html( 'Could not write to ' . basename( $path ) . ' (disk full or not writable).' ) );
		}
	}

	/** @throws \RuntimeException */
	private static function open_out( $path, $mode ) {
		$fh = fopen( $path, $mode ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $fh ) {
			throw new \RuntimeException( esc_html( 'Cannot open ' . basename( $path ) . ' for writing.' ) );
		}
		return $fh;
	}

	/**
	 * Add (part of) a file. Returns true when the whole file has been written.
	 */
	public static function add_file( array &$z, $abs, $rel, $deadline ) {
		if ( null === $z['cur'] ) {
			clearstatcache( true, $z['path'] );
			$size = @filesize( $abs ); // phpcs:ignore
			if ( false === $size || ! is_readable( $abs ) ) {
				return null; // Unreadable: caller logs and skips.
			}
			$ext    = strtolower( pathinfo( $rel, PATHINFO_EXTENSION ) );
			$store  = in_array( $ext, explode( ',', self::STORE_EXT ), true ) || 0 === $size;
			$z['cur'] = array(
				'rel'    => $rel,
				'size'   => $size,
				'pos'    => 0,
				'crc'    => 0,
				'csize'  => 0,
				'method' => $store ? 0 : 8,
				'offset' => file_exists( $z['path'] ) ? filesize( $z['path'] ) : 0,
				'mtime'  => (int) @filemtime( $abs ), // phpcs:ignore
				'perms'  => (int) @fileperms( $abs ), // phpcs:ignore
			);
			$c = &$z['cur'];

			// Small file: read, compress and write in one go with final sizes.
			if ( $size <= self::CHUNK ) {
				$data = (string) file_get_contents( $abs ); // phpcs:ignore
				$c['size'] = strlen( $data );
				$c['crc']  = crc32( $data );
				$payload   = $data;
				if ( 8 === $c['method'] ) {
					$def = gzdeflate( $data, 6 );
					if ( false !== $def && strlen( $def ) < strlen( $data ) ) {
						$payload = $def;
					} else {
						$c['method'] = 0;
					}
				}
				$c['csize'] = strlen( $payload );
				$c['pos']   = $c['size'];
				self::append( $z['path'], self::local_header( $c ) . $payload );
				self::close_entry( $z );
				return true;
			}

			// Large file: header now, patch sizes/CRC when done.
			self::append( $z['path'], self::local_header( $c ) );
		}

		$c   = &$z['cur'];
		$in  = fopen( $abs, 'rb' ); // phpcs:ignore
		$out = fopen( $z['path'], 'ab' ); // phpcs:ignore
		if ( ! $in || ! $out ) {
			throw new \RuntimeException( esc_html( 'Cannot read ' . $rel . ' or write ' . basename( $z['path'] ) ) );
		}
		fseek( $in, $c['pos'] );
		while ( $c['pos'] < $c['size'] ) {
			$chunk = fread( $in, self::CHUNK ); // phpcs:ignore
			if ( false === $chunk || '' === $chunk ) {
				break; // File shrank while reading.
			}
			$len      = strlen( $chunk );
			$last     = ( $c['pos'] + $len ) >= $c['size'];
			$c['crc'] = self::crc32_combine( $c['crc'], crc32( $chunk ), $len );
			if ( 8 === $c['method'] ) {
				$ctx   = deflate_init( ZLIB_ENCODING_RAW, array( 'level' => 6 ) );
				$chunk = deflate_add( $ctx, $chunk, $last ? ZLIB_FINISH : ZLIB_SYNC_FLUSH );
			}
			self::fwrite_all( $out, $chunk, $z['path'] );
			$c['csize'] += strlen( $chunk );
			$c['pos']   += $len;
			if ( ! $last && microtime( true ) > $deadline ) {
				break;
			}
		}
		fclose( $in ); // phpcs:ignore
		fclose( $out ); // phpcs:ignore

		if ( $c['pos'] < $c['size'] && ! feof_check( $abs, $c['pos'] ) ) {
			return false; // Continue next tick.
		}
		if ( $c['pos'] < $c['size'] ) {
			// File got shorter while archiving: finish the stream with what we have.
			$c['size'] = $c['pos'];
			if ( 8 === $c['method'] ) {
				$ctx = deflate_init( ZLIB_ENCODING_RAW, array( 'level' => 6 ) );
				$end = deflate_add( $ctx, '', ZLIB_FINISH );
				self::append( $z['path'], $end );
				$c['csize'] += strlen( $end );
			}
		}

		// Patch CRC and sizes into the local header.
		$fh = self::open_out( $z['path'], 'r+b' );
		if ( 0 !== fseek( $fh, $c['offset'] + 14 ) ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			throw new \RuntimeException( esc_html( 'Could not update ' . basename( $z['path'] ) . '.' ) );
		}
		self::fwrite_all( $fh, pack( 'VVV', $c['crc'], $c['csize'], $c['size'] ), $z['path'] );
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		self::close_entry( $z );
		return true;
	}

	public static function add_dir( array &$z, $rel ) {
		clearstatcache( true, $z['path'] );
		$c = array(
			'rel'    => rtrim( $rel, '/' ) . '/',
			'size'   => 0,
			'crc'    => 0,
			'csize'  => 0,
			'method' => 0,
			'offset' => file_exists( $z['path'] ) ? filesize( $z['path'] ) : 0,
			'mtime'  => time(),
			'perms'  => 040755,
		);
		self::append( $z['path'], self::local_header( $c ) );
		$z['cur'] = $c;
		self::close_entry( $z );
	}

	/**
	 * Write central directory + end record, then check the finished file.
	 *
	 * @throws \RuntimeException When the archive is incomplete; the backup then fails
	 *                           and no older backups are removed by retention.
	 */
	public static function finalize( array &$z ) {
		clearstatcache( true, $z['path'] );
		if ( ! file_exists( $z['path'] ) && false === file_put_contents( $z['path'], '' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			throw new \RuntimeException( esc_html( 'Cannot create ' . basename( $z['path'] ) . '.' ) );
		}
		$offset = filesize( $z['path'] );
		$cd     = '';
		if ( file_exists( $z['cd'] ) ) {
			$cd = file_get_contents( $z['cd'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false === $cd ) {
				throw new \RuntimeException( esc_html( 'Cannot read the file index of ' . basename( $z['path'] ) . '.' ) );
			}
		}
		$eocd = pack( 'VvvvvVVv', 0x06054b50, 0, 0, $z['entries'], $z['entries'], strlen( $cd ), $offset, 0 );
		self::append( $z['path'], $cd . $eocd );
		self::verify( $z['path'], $z['entries'] );
		wp_delete_file( $z['cd'] );
	}

	/**
	 * Check that a ZIP file ends with a valid end record whose central directory
	 * fits exactly and lists the expected number of entries.
	 *
	 * @throws \RuntimeException
	 */
	public static function verify( $path, $entries = null ) {
		clearstatcache( true, $path );
		$size = (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$fh   = $size >= 22 ? fopen( $path, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$end  = false;
		if ( $fh ) {
			fseek( $fh, -22, SEEK_END );
			$end = fread( $fh, 22 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		$r = ( is_string( $end ) && 22 === strlen( $end ) ) ? unpack( 'Vsig/vdisk/vcddisk/vn1/vn/Vcdsize/Vcdoff/vclen', $end ) : false;
		if ( ! $r || 0x06054b50 !== $r['sig'] || $r['cdoff'] + $r['cdsize'] + 22 !== $size || ( null !== $entries && (int) $entries !== $r['n'] ) ) {
			throw new \RuntimeException( esc_html( basename( $path ) . ' is incomplete or damaged after writing (disk full?). The backup was stopped and older backups were kept.' ) );
		}
		return true;
	}

	public static function current_size( array $z ) {
		clearstatcache( true, $z['path'] );
		return file_exists( $z['path'] ) ? filesize( $z['path'] ) : 0;
	}

	private static function close_entry( array &$z ) {
		$c = $z['cur'];
		list( $t, $d ) = self::dos_time( $c['mtime'] );
		$name  = $c['rel'];
		$attr  = ( ( $c['perms'] & 0xFFFF ) << 16 ) | ( '/' === substr( $name, -1 ) ? 0x10 : 0 );
		$entry = pack(
			'VvvvvvvVVVvvvvvVV',
			0x02014b50,
			0x0314, // Made by: Unix, v2.0.
			20,
			0x0800, // UTF-8 names.
			$c['method'],
			$t,
			$d,
			$c['crc'],
			$c['csize'],
			$c['size'],
			strlen( $name ),
			0,
			0,
			0,
			0,
			$attr,
			$c['offset']
		) . $name;
		self::append( $z['cd'], $entry );
		++$z['entries'];
		$z['cur'] = null;
	}

	private static function local_header( array $c ) {
		list( $t, $d ) = self::dos_time( $c['mtime'] );
		return pack(
			'VvvvvvVVVvv',
			0x04034b50,
			20,
			0x0800,
			$c['method'],
			$t,
			$d,
			$c['crc'],
			$c['csize'],
			$c['size'],
			strlen( $c['rel'] ),
			0
		) . $c['rel'];
	}

	private static function dos_time( $ts ) {
		$ts = max( 315532800, (int) $ts ); // 1980-01-01.
		$g  = getdate( $ts );
		$t  = ( $g['hours'] << 11 ) | ( $g['minutes'] << 5 ) | ( $g['seconds'] >> 1 );
		$d  = ( ( $g['year'] - 1980 ) << 9 ) | ( $g['mon'] << 5 ) | $g['mday'];
		return array( $t, $d );
	}

	/* ---- crc32_combine (port of zlib's algorithm) ---- */

	private static function gf2_times( array $mat, $vec ) {
		$sum = 0;
		$i   = 0;
		while ( $vec ) {
			if ( $vec & 1 ) {
				$sum ^= $mat[ $i ];
			}
			$vec >>= 1;
			++$i;
		}
		return $sum;
	}

	private static function gf2_square( array $mat ) {
		$sq = array();
		for ( $n = 0; $n < 32; $n++ ) {
			$sq[ $n ] = self::gf2_times( $mat, $mat[ $n ] );
		}
		return $sq;
	}

	public static function crc32_combine( $crc1, $crc2, $len2 ) {
		if ( $len2 <= 0 ) {
			return $crc1;
		}
		if ( 0 === $crc1 && 0 === $len2 ) {
			return $crc2;
		}
		$odd    = array( 0xedb88320 );
		$row    = 1;
		for ( $n = 1; $n < 32; $n++ ) {
			$odd[ $n ] = $row;
			$row     <<= 1;
		}
		$even = self::gf2_square( $odd );
		$odd  = self::gf2_square( $even );
		do {
			$even = self::gf2_square( $odd );
			if ( $len2 & 1 ) {
				$crc1 = self::gf2_times( $even, $crc1 );
			}
			$len2 >>= 1;
			if ( 0 === $len2 ) {
				break;
			}
			$odd = self::gf2_square( $even );
			if ( $len2 & 1 ) {
				$crc1 = self::gf2_times( $odd, $crc1 );
			}
			$len2 >>= 1;
		} while ( 0 !== $len2 );
		return ( $crc1 ^ $crc2 ) & 0xFFFFFFFF;
	}
}

/**
 * True when $pos is at or beyond the current end of $file (it shrank).
 */
function feof_check( $file, $pos ) {
	clearstatcache( true, $file );
	return @filesize( $file ) <= $pos; // phpcs:ignore
}
