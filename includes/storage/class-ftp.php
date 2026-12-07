<?php
namespace BeezyBackup\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * FTP and explicit FTPS (FTP over TLS) with resumable transfers.
 */
class Ftp extends Provider {

	public static function id() {
		return 'ftp';
	}

	public static function label() {
		return __( 'FTP / FTPS', 'beezy-backup' );
	}

	public static function fields() {
		return array(
			'host'    => array(
				'type'     => 'text',
				'label'    => __( 'Host', 'beezy-backup' ),
				'required' => true,
			),
			'port'    => array(
				'type'  => 'number',
				'label' => __( 'Port', 'beezy-backup' ),
				'help'  => '21',
			),
			'user'    => array(
				'type'     => 'text',
				'label'    => __( 'Username', 'beezy-backup' ),
				'required' => true,
			),
			'pass'    => array(
				'type'  => 'password',
				'label' => __( 'Password', 'beezy-backup' ),
			),
			'path'    => array(
				'type'  => 'text',
				'label' => __( 'Remote folder', 'beezy-backup' ),
				'help'  => __( 'Must exist, e.g. /backups/my-site', 'beezy-backup' ),
			),
			'ssl'     => array(
				'type'  => 'checkbox',
				'label' => __( 'Use FTPS (explicit TLS)', 'beezy-backup' ),
			),
			'passive' => array(
				'type'    => 'checkbox',
				'label'   => __( 'Passive mode', 'beezy-backup' ),
				'default' => 1,
			),
		);
	}

	public function is_configured() {
		return function_exists( 'ftp_connect' ) && parent::is_configured();
	}

	private function connect() {
		if ( ! function_exists( 'ftp_connect' ) ) {
			throw new \RuntimeException( esc_html( 'The PHP FTP extension is not available on this server.' ) );
		}
		$host = $this->opt( 'host' );
		$port = (int) $this->opt( 'port', 21 );
		$conn = $this->opt( 'ssl' ) && function_exists( 'ftp_ssl_connect' ) ? @ftp_ssl_connect( $host, $port, 30 ) : @ftp_connect( $host, $port, 30 ); // phpcs:ignore
		if ( ! $conn ) {
			throw new \RuntimeException( esc_html( "Could not connect to FTP server $host:$port." ) );
		}
		if ( ! @ftp_login( $conn, $this->opt( 'user' ), $this->opt( 'pass' ) ) ) { // phpcs:ignore
			ftp_close( $conn );
			throw new \RuntimeException( esc_html( 'FTP login failed. Check username and password.' ) );
		}
		ftp_pasv( $conn, '0' !== (string) $this->opt( 'passive', '1' ) );
		return $conn;
	}

	private function remote( $name ) {
		$dir = '/' . trim( (string) $this->opt( 'path', '' ), '/' );
		return rtrim( $dir, '/' ) . '/' . $name;
	}

	public function upload( $local, $name, array &$state, $deadline ) {
		$conn   = $this->connect();
		$remote = $this->remote( $name );
		$start  = empty( $state['started'] ) ? 0 : max( 0, (int) ftp_size( $conn, $remote ) );
		$state['started'] = 1;

		$fh = fopen( $local, 'rb' ); // phpcs:ignore
		fseek( $fh, $start );
		$r = ftp_nb_fput( $conn, $remote, $fh, FTP_BINARY, $start );
		while ( FTP_MOREDATA === $r && microtime( true ) < $deadline ) {
			$r = ftp_nb_continue( $conn );
		}
		fclose( $fh ); // phpcs:ignore
		ftp_close( $conn );

		if ( FTP_FAILED === $r ) {
			throw new \RuntimeException( esc_html( "FTP upload of $name failed." ) );
		}
		return FTP_FINISHED === $r;
	}

	public function download( $name, $local, array &$state, $deadline ) {
		$conn  = $this->connect();
		clearstatcache( true, $local );
		$start = empty( $state['started'] ) ? 0 : ( file_exists( $local ) ? filesize( $local ) : 0 );
		$state['started'] = 1;

		$fh = fopen( $local, $start ? 'ab' : 'wb' ); // phpcs:ignore
		$r  = ftp_nb_fget( $conn, $fh, $this->remote( $name ), FTP_BINARY, $start );
		while ( FTP_MOREDATA === $r && microtime( true ) < $deadline ) {
			$r = ftp_nb_continue( $conn );
		}
		fclose( $fh ); // phpcs:ignore
		ftp_close( $conn );
		if ( FTP_FAILED === $r ) {
			throw new \RuntimeException( esc_html( "FTP download of $name failed." ) );
		}
		return FTP_FINISHED === $r;
	}

	public function delete( $name ) {
		$conn = $this->connect();
		@ftp_delete( $conn, $this->remote( $name ) ); // phpcs:ignore
		ftp_close( $conn );
		return true;
	}

	public function list_files() {
		$conn  = $this->connect();
		$dir   = '/' . trim( (string) $this->opt( 'path', '' ), '/' );
		$names = (array) @ftp_nlist( $conn, $dir ); // phpcs:ignore
		$files = array();
		foreach ( $names as $n ) {
			$b = basename( $n );
			if ( 0 === strpos( $b, 'backup_' ) ) {
				$files[ $b ] = (int) ftp_size( $conn, rtrim( $dir, '/' ) . '/' . $b );
			}
		}
		ftp_close( $conn );
		return $files;
	}

	public function test() {
		$conn = $this->connect();
		$name = 'beezy-backup-test-' . wp_generate_password( 6, false, false ) . '.txt';
		$tmp  = fopen( 'php://temp', 'w+b' ); // phpcs:ignore
		fwrite( $tmp, 'Beezy Backup connection test' ); // phpcs:ignore
		rewind( $tmp );
		$ok = @ftp_fput( $conn, $this->remote( $name ), $tmp, FTP_BINARY ); // phpcs:ignore
		fclose( $tmp ); // phpcs:ignore
		if ( $ok ) {
			@ftp_delete( $conn, $this->remote( $name ) ); // phpcs:ignore
		}
		ftp_close( $conn );
		if ( ! $ok ) {
			throw new \RuntimeException( esc_html( 'Logged in, but could not write to the remote folder. Check that it exists and is writable.' ) );
		}
		return __( 'Connected. A test file was written and deleted successfully.', 'beezy-backup' );
	}
}
