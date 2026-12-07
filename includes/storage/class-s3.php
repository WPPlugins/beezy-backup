<?php
namespace BeezyBackup\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Amazon S3 and S3-compatible storage (Backblaze B2, Cloudflare R2, Wasabi,
 * DigitalOcean Spaces, MinIO…), with AWS Signature V4 and multipart uploads.
 */
class S3 extends Provider {

	public static function id() {
		return 's3';
	}

	public static function label() {
		return __( 'Amazon S3 / S3-compatible', 'beezy-backup' );
	}

	public static function description() {
		return __( 'Works with Amazon S3, Backblaze B2, Cloudflare R2, Wasabi, DigitalOcean Spaces, MinIO and any other S3-compatible service.', 'beezy-backup' );
	}

	public static function presets() {
		return array(
			'aws'    => array( 'Amazon S3', '' ),
			'b2'     => array( 'Backblaze B2', 's3.{region}.backblazeb2.com' ),
			'r2'     => array( 'Cloudflare R2', '{account-id}.r2.cloudflarestorage.com' ),
			'wasabi' => array( 'Wasabi', 's3.{region}.wasabisys.com' ),
			'do'     => array( 'DigitalOcean Spaces', '{region}.digitaloceanspaces.com' ),
			'other'  => array( __( 'Other S3-compatible', 'beezy-backup' ), '' ),
		);
	}

	public static function fields() {
		$presets = array();
		foreach ( self::presets() as $k => $p ) {
			$presets[ $k ] = $p[0];
		}
		return array(
			'preset'     => array(
				'type'    => 'select',
				'label'   => __( 'Provider', 'beezy-backup' ),
				'options' => $presets,
			),
			'access_key' => array(
				'type'     => 'text',
				'label'    => __( 'Access key ID', 'beezy-backup' ),
				'required' => true,
			),
			'secret_key' => array(
				'type'     => 'password',
				'label'    => __( 'Secret access key', 'beezy-backup' ),
				'required' => true,
			),
			'bucket'     => array(
				'type'     => 'text',
				'label'    => __( 'Bucket', 'beezy-backup' ),
				'required' => true,
			),
			'region'     => array(
				'type'  => 'text',
				'label' => __( 'Region', 'beezy-backup' ),
				'help'  => __( 'e.g. eu-central-1, us-west-004 (B2), auto (R2).', 'beezy-backup' ),
			),
			'endpoint'   => array(
				'type'  => 'text',
				'label' => __( 'Endpoint', 'beezy-backup' ),
				'help'  => __( 'Leave empty for Amazon S3. Examples: s3.eu-central-003.backblazeb2.com, <account>.r2.cloudflarestorage.com, https://minio.example.com:9000', 'beezy-backup' ),
			),
			'path'       => array(
				'type'  => 'text',
				'label' => __( 'Folder in bucket', 'beezy-backup' ),
				'help'  => __( 'Optional, e.g. backups/my-site', 'beezy-backup' ),
			),
			'path_style' => array(
				'type'  => 'checkbox',
				'label' => __( 'Use path-style URLs', 'beezy-backup' ),
				'help'  => __( 'Needed for MinIO and some self-hosted services.', 'beezy-backup' ),
			),
		);
	}

	private function key( $name ) {
		$dir = $this->remote_dir();
		return ( '' !== $dir ? $dir . '/' : '' ) . $name;
	}

	public function upload( $local, $name, array &$state, $deadline ) {
		clearstatcache( true, $local );
		$size = filesize( $local );
		$key  = $this->key( $name );

		if ( $size <= self::CHUNK ) {
			$body = (string) file_get_contents( $local ); // phpcs:ignore
			$this->call( 'PUT', $key, array(), array( 'content-type' => 'application/octet-stream' ), $body );
			return true;
		}

		if ( empty( $state['upload_id'] ) ) {
			list( , $xml ) = $this->call( 'POST', $key, array( 'uploads' => '' ), array( 'content-type' => 'application/octet-stream' ) );
			if ( ! preg_match( '#<UploadId>([^<]+)</UploadId>#', $xml, $m ) ) {
				throw new \RuntimeException( esc_html( 'S3 did not return an UploadId.' ) );
			}
			$state = array(
				'upload_id' => html_entity_decode( $m[1], ENT_XML1 ),
				'part'      => 1,
				'offset'    => 0,
				'etags'     => array(),
			);
		}

		while ( $state['offset'] < $size && microtime( true ) < $deadline ) {
			$chunk = self::read_chunk( $local, $state['offset'], self::CHUNK );
			list( , , $headers ) = $this->call(
				'PUT',
				$key,
				array(
					'partNumber' => (string) $state['part'],
					'uploadId'   => $state['upload_id'],
				),
				array( 'content-type' => 'application/octet-stream' ),
				$chunk
			);
			$etag = isset( $headers['etag'] ) ? $headers['etag'] : '';
			if ( is_array( $etag ) ) {
				$etag = reset( $etag );
			}
			if ( '' === $etag ) {
				throw new \RuntimeException( esc_html( 'S3 did not return an ETag for part ' . $state['part'] ) );
			}
			$state['etags'][ $state['part'] ] = $etag;
			$state['offset']                 += strlen( $chunk );
			++$state['part'];
		}

		if ( $state['offset'] < $size ) {
			return false;
		}

		$xml = '<CompleteMultipartUpload>';
		foreach ( $state['etags'] as $n => $etag ) {
			$xml .= '<Part><PartNumber>' . (int) $n . '</PartNumber><ETag>' . esc_xml_compat( $etag ) . '</ETag></Part>';
		}
		$xml .= '</CompleteMultipartUpload>';
		list( , $resp ) = $this->call( 'POST', $key, array( 'uploadId' => $state['upload_id'] ), array( 'content-type' => 'application/xml' ), $xml );
		if ( false !== strpos( $resp, '<Error>' ) ) {
			throw new \RuntimeException( esc_html( 'S3 multipart completion failed: ' . self::error_message( $resp ) ) );
		}
		return true;
	}

	public function download( $name, $local, array &$state, $deadline ) {
		$key = $this->key( $name );
		if ( ! isset( $state['size'] ) ) {
			list( , , $h ) = $this->call( 'HEAD', $key );
			$state = array(
				'size'   => (int) ( $h['content-length'] ?? 0 ),
				'offset' => 0,
			);
		}
		while ( $state['offset'] < $state['size'] && microtime( true ) < $deadline ) {
			$end = min( $state['size'], $state['offset'] + self::CHUNK ) - 1;
			list( , $body ) = $this->call( 'GET', $key, array(), array( 'range' => "bytes={$state['offset']}-$end" ) );
			self::append( $local, $body, $state['offset'] );
			$state['offset'] += strlen( $body );
			if ( '' === $body ) {
				throw new \RuntimeException( esc_html( 'Empty response while downloading ' . $name ) );
			}
		}
		if ( 0 === $state['size'] ) {
			self::append( $local, '', 0 );
		}
		return $state['offset'] >= $state['size'];
	}

	public function delete( $name ) {
		$this->call( 'DELETE', $this->key( $name ) );
		return true;
	}

	public function list_files() {
		$files  = array();
		$prefix = $this->remote_dir();
		$prefix = '' !== $prefix ? $prefix . '/' : '';
		$token  = null;
		do {
			$q = array(
				'list-type' => '2',
				'prefix'    => $prefix,
			);
			if ( $token ) {
				$q['continuation-token'] = $token;
			}
			list( , $xml ) = $this->call( 'GET', '', $q );
			preg_match_all( '#<Contents>.*?<Key>([^<]+)</Key>.*?<Size>(\d+)</Size>.*?</Contents>#s', $xml, $m, PREG_SET_ORDER );
			foreach ( $m as $row ) {
				$k = html_entity_decode( $row[1], ENT_XML1 );
				$n = substr( $k, strlen( $prefix ) );
				if ( '' !== $n && false === strpos( $n, '/' ) ) {
					$files[ $n ] = (int) $row[2];
				}
			}
			$token = preg_match( '#<NextContinuationToken>([^<]+)</NextContinuationToken>#', $xml, $t ) ? html_entity_decode( $t[1], ENT_XML1 ) : null;
		} while ( $token );
		return $files;
	}

	public function test() {
		$name = 'beezy-backup-test-' . wp_generate_password( 6, false, false ) . '.txt';
		$this->call( 'PUT', $this->key( $name ), array(), array( 'content-type' => 'text/plain' ), 'Beezy Backup connection test' );
		$this->call( 'DELETE', $this->key( $name ) );
		return __( 'Connected. A test file was written and deleted successfully.', 'beezy-backup' );
	}

	/* ------------------------------------------------------------------ */

	private function endpoint() {
		$region   = $this->region();
		$endpoint = trim( (string) $this->opt( 'endpoint' ) );
		$scheme   = 'https';
		if ( preg_match( '#^(https?)://#i', $endpoint, $m ) ) {
			$scheme   = strtolower( $m[1] );
			$endpoint = substr( $endpoint, strlen( $m[0] ) );
		}
		$endpoint = rtrim( $endpoint, '/' );
		if ( '' === $endpoint ) {
			// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- S3 API endpoint used to upload the user's own backups, not offloaded plugin assets.
			$endpoint = 'us-east-1' === $region ? 's3.amazonaws.com' : "s3.$region.amazonaws.com";
		}
		return array( $scheme, str_replace( '{region}', $region, $endpoint ) );
	}

	private function region() {
		$r = trim( (string) $this->opt( 'region' ) );
		if ( '' === $r ) {
			$endpoint = (string) $this->opt( 'endpoint' );
			if ( preg_match( '#r2\.cloudflarestorage\.com#', $endpoint ) ) {
				return 'auto';
			}
			if ( preg_match( '#s3\.([a-z0-9-]+)\.(backblazeb2|wasabisys)\.com#', $endpoint, $m ) ) {
				return $m[1];
			}
			if ( preg_match( '#^(?:https?://)?([a-z0-9-]+)\.digitaloceanspaces\.com#', $endpoint, $m ) ) {
				return $m[1];
			}
			return 'us-east-1';
		}
		return $r;
	}

	/**
	 * Signed request. $key '' addresses the bucket itself.
	 *
	 * @return array [code, body, headers]
	 */
	protected function call( $method, $key, array $query = array(), array $headers = array(), $body = '' ) {
		list( $scheme, $endpoint ) = $this->endpoint();
		$bucket = trim( (string) $this->opt( 'bucket' ) );
		$region = $this->region();

		$path_style = $this->opt( 'path_style' ) || false !== strpos( $bucket, '.' ) && 'https' === $scheme;
		if ( $path_style ) {
			$host = $endpoint;
			$path = $bucket . ( '' !== $key ? '/' . $key : '' );
		} else {
			$host = $bucket . '.' . $endpoint;
			$path = $key;
		}
		$uri = '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
		if ( '' === $path ) {
			$uri = '/';
		}

		ksort( $query );
		$qs = array();
		foreach ( $query as $k => $v ) {
			$qs[] = rawurlencode( $k ) . '=' . rawurlencode( $v );
		}
		$qs = implode( '&', $qs );

		$amz_date = gmdate( 'Ymd\THis\Z' );
		$date     = substr( $amz_date, 0, 8 );
		$hash     = hash( 'sha256', $body );

		$headers = array_change_key_case( $headers, CASE_LOWER );
		$headers['host']                 = $host;
		$headers['x-amz-date']           = $amz_date;
		$headers['x-amz-content-sha256'] = $hash;
		ksort( $headers );

		$canon_headers = '';
		foreach ( $headers as $k => $v ) {
			$canon_headers .= $k . ':' . trim( preg_replace( '/\s+/', ' ', (string) $v ) ) . "\n";
		}
		$signed = implode( ';', array_keys( $headers ) );
		$canon  = "$method\n$uri\n$qs\n$canon_headers\n$signed\n$hash";
		$scope  = "$date/$region/s3/aws4_request";
		$sts    = "AWS4-HMAC-SHA256\n$amz_date\n$scope\n" . hash( 'sha256', $canon );

		$k = hash_hmac( 'sha256', $date, 'AWS4' . $this->opt( 'secret_key' ), true );
		$k = hash_hmac( 'sha256', $region, $k, true );
		$k = hash_hmac( 'sha256', 's3', $k, true );
		$k = hash_hmac( 'sha256', 'aws4_request', $k, true );

		$headers['authorization'] = sprintf(
			'AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
			$this->opt( 'access_key' ),
			$scope,
			$signed,
			hash_hmac( 'sha256', $sts, $k )
		);

		$url = "$scheme://$host$uri" . ( '' !== $qs ? "?$qs" : '' );
		list( $code, $resp, $h ) = $this->http(
			$method,
			$url,
			array(
				'headers' => $headers,
				'body'    => '' === $body ? null : $body,
			)
		);
		if ( $code < 200 || $code >= 300 ) {
			throw new \RuntimeException( esc_html( sprintf( 'S3 %s %s returned HTTP %d: %s', $method, '' !== $key ? $key : $bucket, $code, self::error_message( $resp ) ) ) );
		}
		return array( $code, $resp, $h );
	}

	private static function error_message( $xml ) {
		$code = preg_match( '#<Code>([^<]+)</Code>#', $xml, $m ) ? $m[1] : '';
		$msg  = preg_match( '#<Message>([^<]+)</Message>#', $xml, $n ) ? $n[1] : '';
		$out  = trim( "$code $msg" );
		return '' !== $out ? $out : wp_strip_all_tags( substr( $xml, 0, 200 ) );
	}
}

/**
 * esc_xml() exists since WP 5.5; keep a tiny fallback for safety.
 */
function esc_xml_compat( $s ) {
	return htmlspecialchars( (string) $s, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
}
