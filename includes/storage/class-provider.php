<?php
namespace BeezyBackup\Storage;

use BeezyBackup\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Base class for remote storage. Uploads and downloads are chunked and
 * resumable: $state is persisted by the job between requests.
 */
abstract class Provider {

	const CHUNK = 8388608; // 8 MB

	/** @var array */
	protected $opts;

	public function __construct( array $opts ) {
		$this->opts = $opts;
	}

	abstract public static function id();

	abstract public static function label();

	public static function description() {
		return '';
	}

	/**
	 * Settings fields: key => [type(text|password|select|checkbox|number), label, help, options[], required]
	 */
	abstract public static function fields();

	/** Upload (part of) a file. Return true when complete. */
	abstract public function upload( $local, $name, array &$state, $deadline );

	/** Download (part of) a file to $local. Return true when complete. */
	abstract public function download( $name, $local, array &$state, $deadline );

	abstract public function delete( $name );

	/** @return array name => size */
	abstract public function list_files();

	/** Throw an exception describing the problem, or return a success message. */
	abstract public function test();

	public function opt( $key, $default = '' ) {
		return isset( $this->opts[ $key ] ) && '' !== $this->opts[ $key ] ? $this->opts[ $key ] : $default;
	}

	public function is_configured() {
		foreach ( static::fields() as $key => $f ) {
			if ( ! empty( $f['required'] ) && '' === (string) $this->opt( $key ) ) {
				return false;
			}
		}
		return true;
	}

	/** OAuth providers return true and implement the oauth_* methods. */
	public function uses_oauth() {
		return false;
	}

	protected function save_opts( array $values ) {
		$this->opts = array_merge( $this->opts, $values );
		Settings::update_storage( static::id(), $values );
	}

	/**
	 * HTTP helper. Returns [code, body, headers]; throws on transport errors.
	 */
	protected function http( $method, $url, array $args = array() ) {
		$args = array_merge(
			array(
				'method'  => $method,
				'timeout' => 120,
				'headers' => array(),
			),
			$args
		);
		// Disable "Expect: 100-continue": some S3-compatible servers and proxies drop the body.
		if ( ! isset( $args['headers']['Expect'] ) && ! isset( $args['headers']['expect'] ) ) {
			$args['headers']['Expect'] = '';
		}
		$res = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			throw new \RuntimeException( esc_html( $res->get_error_message() ) );
		}
		return array(
			(int) wp_remote_retrieve_response_code( $res ),
			(string) wp_remote_retrieve_body( $res ),
			wp_remote_retrieve_headers( $res ),
		);
	}

	protected static function read_chunk( $file, $offset, $length ) {
		$fh = fopen( $file, 'rb' ); // phpcs:ignore
		if ( ! $fh ) {
			throw new \RuntimeException( esc_html( 'Cannot read ' . basename( $file ) ) );
		}
		fseek( $fh, $offset );
		$data = fread( $fh, $length ); // phpcs:ignore
		fclose( $fh ); // phpcs:ignore
		return false === $data ? '' : $data;
	}

	protected static function append( $file, $data, $offset ) {
		$fh = fopen( $file, 0 === $offset ? 'wb' : 'r+b' ); // phpcs:ignore
		if ( ! $fh ) {
			throw new \RuntimeException( esc_html( 'Cannot write ' . basename( $file ) ) );
		}
		fseek( $fh, $offset );
		$written = fwrite( $fh, $data ); // phpcs:ignore
		fclose( $fh ); // phpcs:ignore
		if ( strlen( $data ) !== $written ) {
			throw new \RuntimeException( esc_html( 'Could not write ' . basename( $file ) . ' (disk full or not writable).' ) );
		}
	}

	protected function remote_dir() {
		return trim( (string) $this->opt( 'path', '' ), '/' );
	}
}
