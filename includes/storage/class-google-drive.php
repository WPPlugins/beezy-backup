<?php
namespace BeezyBackup\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Google Drive (API v3) with resumable uploads. Uses the narrow drive.file
 * scope: the plugin only sees files it created itself.
 */
class Google_Drive extends Oauth_Provider {

	const FOLDER_MIME = 'application/vnd.google-apps.folder';

	public static function id() {
		return 'gdrive';
	}

	public static function label() {
		return 'Google Drive';
	}

	public static function description() {
		return __( 'In Google Cloud Console enable the Google Drive API, create an OAuth client of type "Web application" and add the redirect URI below as an authorized redirect URI.', 'beezy-backup' );
	}

	public static function fields() {
		return array(
			'client_id'     => array(
				'type'     => 'text',
				'label'    => __( 'Client ID', 'beezy-backup' ),
			),
			'client_secret' => array(
				'type'     => 'password',
				'label'    => __( 'Client secret', 'beezy-backup' ),
			),
			'folder'        => array(
				'type'  => 'text',
				'label' => __( 'Folder name', 'beezy-backup' ),
				'help'  => __( 'Created in the root of your Drive. Default: BeezyBackup', 'beezy-backup' ),
			),
		);
	}

	protected function authorize_endpoint() {
		return 'https://accounts.google.com/o/oauth2/v2/auth';
	}

	protected function token_endpoint() {
		return 'https://oauth2.googleapis.com/token';
	}

	protected function scope() {
		return 'https://www.googleapis.com/auth/drive.file';
	}

	protected function needs_secret() {
		return true;
	}

	protected function extra_auth_params() {
		return array(
			'access_type' => 'offline',
			'prompt'      => 'consent',
		);
	}

	public function is_configured() {
		return parent::is_configured() && ( $this->opt( 'relay' ) || '' !== (string) $this->opt( 'client_secret' ) );
	}

	private function json( $method, $url, $data = null, array $headers = array() ) {
		$args = array(
			'headers'     => $headers,
			'timeout'     => 60,
			'redirection' => 0,
		);
		if ( null !== $data ) {
			$args['headers']['Content-Type'] = 'application/json; charset=UTF-8';
			$args['body']                    = wp_json_encode( $data );
		}
		list( $code, $resp, $h ) = $this->api( $method, $url, $args );
		if ( $code < 200 || $code >= 300 ) {
			$j   = json_decode( $resp, true );
			$msg = $j['error']['message'] ?? substr( $resp, 0, 300 );
			throw new \RuntimeException( esc_html( sprintf( 'Google Drive: HTTP %d %s', $code, $msg ) ) );
		}
		return array( json_decode( $resp, true ), $h );
	}

	private function folder_name() {
		return (string) $this->opt( 'folder', 'BeezyBackup' );
	}

	private function folder_id() {
		$cached = (string) $this->opt( 'folder_id' );
		if ( '' !== $cached && $this->opt( 'folder_id_for' ) === $this->folder_name() ) {
			return $cached;
		}
		$name   = $this->folder_name();
		$q      = sprintf( "name = '%s' and mimeType = '%s' and 'root' in parents and trashed = false", addcslashes( $name, "'\\" ), self::FOLDER_MIME );
		list( $res ) = $this->json( 'GET', 'https://www.googleapis.com/drive/v3/files?' . http_build_query( array( 'q' => $q, 'fields' => 'files(id)', 'spaces' => 'drive' ) ) );
		if ( ! empty( $res['files'][0]['id'] ) ) {
			$id = $res['files'][0]['id'];
		} else {
			list( $res ) = $this->json(
				'POST',
				'https://www.googleapis.com/drive/v3/files?fields=id',
				array(
					'name'     => $name,
					'mimeType' => self::FOLDER_MIME,
				)
			);
			$id = $res['id'];
		}
		$this->save_opts(
			array(
				'folder_id'     => $id,
				'folder_id_for' => $name,
			)
		);
		return $id;
	}

	private function find( $name ) {
		$q = sprintf( "name = '%s' and '%s' in parents and trashed = false", addcslashes( $name, "'\\" ), $this->folder_id() );
		list( $res ) = $this->json( 'GET', 'https://www.googleapis.com/drive/v3/files?' . http_build_query( array( 'q' => $q, 'fields' => 'files(id,size)' ) ) );
		return (array) ( $res['files'] ?? array() );
	}

	protected function after_connect() {
		$this->folder_id();
	}

	public function upload( $local, $name, array &$state, $deadline ) {
		clearstatcache( true, $local );
		$size = filesize( $local );

		if ( empty( $state['session'] ) ) {
			// Replace an existing file of the same name (e.g. re-upload).
			foreach ( $this->find( $name ) as $f ) {
				$this->api( 'DELETE', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode( $f['id'] ) );
			}
			list( , $h ) = $this->json(
				'POST',
				'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable',
				array(
					'name'    => $name,
					'parents' => array( $this->folder_id() ),
				),
				array(
					'X-Upload-Content-Type'   => 'application/octet-stream',
					'X-Upload-Content-Length' => (string) $size,
				)
			);
			if ( empty( $h['location'] ) ) {
				throw new \RuntimeException( esc_html( 'Google Drive did not return an upload session.' ) );
			}
			$state = array(
				'session' => is_array( $h['location'] ) ? reset( $h['location'] ) : $h['location'],
				'offset'  => 0,
			);
		}

		do {
			$chunk = 0 === $size ? '' : self::read_chunk( $local, $state['offset'], self::CHUNK );
			$len   = strlen( $chunk );
			$range = 0 === $size ? 'bytes */0' : sprintf( 'bytes %d-%d/%d', $state['offset'], $state['offset'] + $len - 1, $size );
			list( $code, $resp, $h ) = $this->api(
				'PUT',
				$state['session'],
				array(
					'headers'     => array(
						'Content-Range'  => $range,
						'Content-Type'   => 'application/octet-stream',
					),
					'body'        => $chunk,
					'timeout'     => 180,
					'redirection' => 0,
				)
			);
			if ( 200 === $code || 201 === $code ) {
				return true;
			}
			if ( 308 !== $code ) {
				if ( 404 === $code || 410 === $code ) {
					$state = array(); // Session expired: restart next tick.
				}
				throw new \RuntimeException( esc_html( sprintf( 'Google Drive upload failed: HTTP %d %s', $code, substr( $resp, 0, 300 ) ) ) );
			}
			$range_hdr       = $h['range'] ?? '';
			$state['offset'] = preg_match( '/bytes=0-(\d+)/', is_array( $range_hdr ) ? reset( $range_hdr ) : $range_hdr, $m ) ? (int) $m[1] + 1 : 0;
		} while ( $state['offset'] < $size && microtime( true ) < $deadline );

		return false;
	}

	public function download( $name, $local, array &$state, $deadline ) {
		if ( ! isset( $state['id'] ) ) {
			$files = $this->find( $name );
			if ( ! $files ) {
				throw new \RuntimeException( esc_html( "File not found on Google Drive: $name" ) );
			}
			$state = array(
				'id'     => $files[0]['id'],
				'size'   => (int) ( $files[0]['size'] ?? 0 ),
				'offset' => 0,
			);
			if ( 0 === $state['size'] ) {
				self::append( $local, '', 0 );
				return true;
			}
		}
		while ( $state['offset'] < $state['size'] && microtime( true ) < $deadline ) {
			$end = min( $state['size'], $state['offset'] + self::CHUNK ) - 1;
			list( $code, $body ) = $this->api(
				'GET',
				'https://www.googleapis.com/drive/v3/files/' . rawurlencode( $state['id'] ) . '?alt=media',
				array(
					'headers' => array( 'Range' => "bytes={$state['offset']}-$end" ),
					'timeout' => 180,
				)
			);
			if ( ( 200 !== $code && 206 !== $code ) || '' === $body ) {
				throw new \RuntimeException( esc_html( sprintf( 'Google Drive download failed: HTTP %d', $code ) ) );
			}
			self::append( $local, $body, $state['offset'] );
			$state['offset'] += strlen( $body );
		}
		return $state['offset'] >= $state['size'];
	}

	public function delete( $name ) {
		foreach ( $this->find( $name ) as $f ) {
			$this->api( 'DELETE', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode( $f['id'] ) );
		}
		return true;
	}

	public function list_files() {
		$files = array();
		$token = null;
		do {
			$q = array(
				'q'        => sprintf( "'%s' in parents and trashed = false", $this->folder_id() ),
				'fields'   => 'nextPageToken,files(name,size)',
				'pageSize' => 1000,
			);
			if ( $token ) {
				$q['pageToken'] = $token;
			}
			list( $res ) = $this->json( 'GET', 'https://www.googleapis.com/drive/v3/files?' . http_build_query( $q ) );
			foreach ( (array) ( $res['files'] ?? array() ) as $f ) {
				$files[ $f['name'] ] = (int) ( $f['size'] ?? 0 );
			}
			$token = $res['nextPageToken'] ?? null;
		} while ( $token );
		return $files;
	}

	public function test() {
		list( $about ) = $this->json( 'GET', 'https://www.googleapis.com/drive/v3/about?fields=user(emailAddress)' );
		$this->folder_id();
		return sprintf( /* translators: %1$s: value, %2$s: value */ __( 'Connected to Google Drive (%1$s). Backups go to the folder "%2$s".', 'beezy-backup' ), $about['user']['emailAddress'] ?? '', $this->folder_name() );
	}
}
