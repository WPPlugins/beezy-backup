<?php
namespace BeezyBackup;

defined( 'ABSPATH' ) || exit;

/**
 * Per-job log file: <backup dir>/log.<nonce>.txt
 */
final class Logger {

	public static function path( $nonce ) {
		return Paths::backup_dir() . '/log.' . $nonce . '.txt';
	}

	public static function log( $nonce, $message, $level = 'info' ) {
		if ( ! $nonce ) {
			return;
		}
		static $start = array();
		if ( ! isset( $start[ $nonce ] ) ) {
			$start[ $nonce ] = microtime( true );
		}
		$line = sprintf(
			"[%s] %-7s %s\n",
			gmdate( 'Y-m-d H:i:s' ),
			strtoupper( $level ),
			is_scalar( $message ) ? $message : wp_json_encode( $message )
		);
		@file_put_contents( self::path( $nonce ), $line, FILE_APPEND | LOCK_EX ); // phpcs:ignore
		do_action( 'beezy_backup_log', $nonce, $message, $level );
	}

	public static function tail( $nonce, $lines = 30 ) {
		$file = self::path( $nonce );
		if ( ! is_readable( $file ) ) {
			return '';
		}
		$size = filesize( $file );
		$fh   = fopen( $file, 'rb' ); // phpcs:ignore
		$read = min( $size, 64 * 1024 );
		fseek( $fh, -$read, SEEK_END );
		$data = fread( $fh, $read ); // phpcs:ignore
		fclose( $fh ); // phpcs:ignore
		$all = explode( "\n", trim( $data ) );
		return implode( "\n", array_slice( $all, -$lines ) );
	}
}
