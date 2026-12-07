<?php
namespace BeezyBackup\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Dropbox (API v2) with chunked upload sessions. Uses PKCE, so only the
 * app key is needed — no app secret is stored on the site.
 */
class Dropbox extends Oauth_Provider {

	public static function id() {
		return 'dropbox';
	}

	public static function label() {
		return 'Dropbox';
	}

	public static function description() {
		return __( 'Create an app at dropbox.com/developers (scoped access, "App folder"), enable account_info.read, files.content.write, files.content.read and files.metadata.read, and add the redirect URI below.', 'beezy-backup' );
	}

	public static function fields() {
		return array(
			'client_id' => array(
				'type'     => 'text',
				'label'    => __( 'App key', 'beezy-backup' ),
			),
			'path'      => array(
				'type'  => 'text',
				'label' => __( 'Folder', 'beezy-backup' ),
				'help'  => __( 'Optional sub-folder inside the app folder, e.g. my-site', 'beezy-backup' ),
			),
		);
	}

	protected function authorize_endpoint() {
		return 'https://www.dropbox.com/oauth2/authorize';
	}

	protected function token_endpoint() {
		return 'https://api.dropboxapi.com/oauth2/token';
	}

	protected function scope() {
		return '';
	}

	protected function extra_auth_params() {
		return array( 'token_access_type' => 'offline' );
	}

	private function path( $name = '' ) {
		$p = trim( $this->remote_dir() . '/' . $name, '/' );
		return '' === $p ? '' : '/' . $p;
	}

	private static function arg( array $a ) {
		return wp_json_encode( $a, JSON_UNESCAPED_SLASHES );
	}

	private function content( $endpoint, array $arg, $body = '', array $headers = array() ) {
		$headers = array_merge(
			array(
				'Content-Type'    => 'application/octet-stream',
				'Dropbox-API-Arg' => self::arg( $arg ),
			),
			$headers
		);
		$headers = array_filter( $headers, 'strlen' );
		list( $code, $resp, $h ) = $this->api(
			'POST',
			'https://content.dropboxapi.com/2/' . $endpoint,
			array(
				'headers' => $headers,
				'body'    => $body,
				'timeout' => 180,
			)
		);
		if ( $code < 200 || $code >= 300 ) {
			throw new \RuntimeException( esc_html( sprintf( 'Dropbox %s: HTTP %d %s', $endpoint, $code, substr( $resp, 0, 300 ) ) ) );
		}
		return array( $resp, $h );
	}

	private function rpc( $endpoint, $data, $allow_409 = false ) {
		list( $code, $resp ) = $this->api(
			'POST',
			'https://api.dropboxapi.com/2/' . $endpoint,
			array(
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => null === $data ? 'null' : wp_json_encode( $data, JSON_UNESCAPED_SLASHES ),
				'timeout' => 60,
			)
		);
		if ( 409 === $code && $allow_409 ) {
			return null;
		}
		if ( 200 !== $code ) {
			throw new \RuntimeException( esc_html( sprintf( 'Dropbox %s: HTTP %d %s', $endpoint, $code, substr( $resp, 0, 300 ) ) ) );
		}
		return json_decode( $resp, true );
	}

	public function upload( $local, $name, array &$state, $deadline ) {
		clearstatcache( true, $local );
		$size   = filesize( $local );
		$commit = array(
			'path'       => $this->path( $name ),
			'mode'       => 'overwrite',
			'autorename' => false,
			'mute'       => true,
		);

		if ( $size <= self::CHUNK ) {
			$this->content( 'files/upload', $commit, (string) file_get_contents( $local ) ); // phpcs:ignore
			return true;
		}

		if ( empty( $state['session'] ) ) {
			$chunk         = self::read_chunk( $local, 0, self::CHUNK );
			list( $resp )  = $this->content( 'files/upload_session/start', array( 'close' => false ), $chunk );
			$json          = json_decode( $resp, true );
			if ( empty( $json['session_id'] ) ) {
				throw new \RuntimeException( esc_html( 'Dropbox did not return an upload session.' ) );
			}
			$state = array(
				'session' => $json['session_id'],
				'offset'  => strlen( $chunk ),
			);
		}

		while ( microtime( true ) < $deadline ) {
			$chunk  = self::read_chunk( $local, $state['offset'], self::CHUNK );
			$cursor = array(
				'session_id' => $state['session'],
				'offset'     => $state['offset'],
			);
			if ( $state['offset'] + strlen( $chunk ) >= $size ) {
				$this->content(
					'files/upload_session/finish',
					array(
						'cursor' => $cursor,
						'commit' => $commit,
					),
					$chunk
				);
				return true;
			}
			$this->content(
				'files/upload_session/append_v2',
				array(
					'cursor' => $cursor,
					'close'  => false,
				),
				$chunk
			);
			$state['offset'] += strlen( $chunk );
		}
		return false;
	}

	public function download( $name, $local, array &$state, $deadline ) {
		if ( ! isset( $state['size'] ) ) {
			$meta  = $this->rpc( 'files/get_metadata', array( 'path' => $this->path( $name ) ) );
			$state = array(
				'size'   => (int) ( $meta['size'] ?? 0 ),
				'offset' => 0,
			);
			if ( 0 === $state['size'] ) {
				self::append( $local, '', 0 );
				return true;
			}
		}
		while ( $state['offset'] < $state['size'] && microtime( true ) < $deadline ) {
			$end           = min( $state['size'], $state['offset'] + self::CHUNK ) - 1;
			list( $body ) = $this->content( 'files/download', array( 'path' => $this->path( $name ) ), '', array( 'Range' => "bytes={$state['offset']}-$end", 'Content-Type' => '' ) );
			if ( '' === $body ) {
				throw new \RuntimeException( esc_html( 'Empty response while downloading ' . $name ) );
			}
			self::append( $local, $body, $state['offset'] );
			$state['offset'] += strlen( $body );
		}
		return $state['offset'] >= $state['size'];
	}

	public function delete( $name ) {
		$this->rpc( 'files/delete_v2', array( 'path' => $this->path( $name ) ), true );
		return true;
	}

	public function list_files() {
		$files = array();
		$res   = $this->rpc( 'files/list_folder', array( 'path' => $this->path() ), true );
		while ( $res ) {
			foreach ( (array) $res['entries'] as $e ) {
				if ( 'file' === ( $e['.tag'] ?? '' ) ) {
					$files[ $e['name'] ] = (int) $e['size'];
				}
			}
			$res = ! empty( $res['has_more'] ) ? $this->rpc( 'files/list_folder/continue', array( 'cursor' => $res['cursor'] ) ) : null;
		}
		return $files;
	}

	public function test() {
		$acc = $this->rpc( 'users/get_current_account', null );
		return sprintf( /* translators: %s: value */ __( 'Connected to Dropbox account %s.', 'beezy-backup' ), $acc['email'] ?? '' );
	}
}
