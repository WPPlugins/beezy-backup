<?php
namespace BeezyBackup\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Shared OAuth 2.0 (authorization code + PKCE + refresh token) logic.
 *
 * Two modes:
 *  - Relay (default): "Connect with BeezyCode" — beezycode.com holds the app
 *    credentials; the site receives its own refresh token via a one-time code
 *    and refreshes access tokens through the relay.
 *  - Own app (advanced): the site owner enters their own client ID/secret.
 */
abstract class Oauth_Provider extends Provider {

	abstract protected function authorize_endpoint();

	abstract protected function token_endpoint();

	abstract protected function scope();

	protected function extra_auth_params() {
		return array();
	}

	protected function needs_secret() {
		return false;
	}

	public function uses_oauth() {
		return true;
	}

	public function is_configured() {
		return '' !== (string) $this->opt( 'refresh_token' ) && ( $this->opt( 'relay' ) || '' !== (string) $this->opt( 'client_id' ) );
	}

	/**
	 * Without own app credentials the hosted "Connect with BeezyCode" relay is used.
	 */
	public function uses_relay() {
		return '' === (string) $this->opt( 'client_id' );
	}

	public static function relay_base() {
		$base = defined( 'BEEZY_BACKUP_RELAY_URL' ) ? BEEZY_BACKUP_RELAY_URL : 'https://beezycode.com';
		return untrailingslashit( (string) apply_filters( 'beezy_backup_oauth_relay', $base ) );
	}

	public function is_connected() {
		return $this->is_configured();
	}

	public static function redirect_uri() {
		return admin_url( 'admin.php?page=beezy-backup&beezy_backup_oauth=' . static::id() );
	}

	public function auth_url() {
		$state    = wp_generate_password( 24, false, false );
		$verifier = wp_generate_password( 64, false, false );
		set_transient(
			'beezy_backup_oauth_' . $state,
			array(
				'provider' => static::id(),
				'verifier' => $verifier,
				'user'     => get_current_user_id(),
			),
			30 * MINUTE_IN_SECONDS
		);
		if ( $this->uses_relay() ) {
			return self::relay_base() . '/connect/' . static::id() . '/?' . http_build_query(
				array(
					'return' => static::redirect_uri(),
					'state'  => $state,
				),
				'',
				'&',
				PHP_QUERY_RFC3986
			);
		}
		$challenge = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
		$params    = array_merge(
			array(
				'client_id'             => $this->opt( 'client_id' ),
				'redirect_uri'          => static::redirect_uri(),
				'response_type'         => 'code',
				'state'                 => $state,
				'code_challenge'        => $challenge,
				'code_challenge_method' => 'S256',
			),
			$this->scope() ? array( 'scope' => $this->scope() ) : array(),
			$this->extra_auth_params()
		);
		return $this->authorize_endpoint() . '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	private function consume_state( $state ) {
		$data = get_transient( 'beezy_backup_oauth_' . $state );
		delete_transient( 'beezy_backup_oauth_' . $state );
		if ( ! is_array( $data ) || $data['provider'] !== static::id() || (int) $data['user'] !== get_current_user_id() ) {
			throw new \RuntimeException( esc_html( __( 'The authorization request expired or is invalid. Please try again.', 'beezy-backup' ) ) );
		}
		return $data;
	}

	/**
	 * Relay mode: claim the tokens with the one-time code (server to server).
	 */
	public function handle_relay_callback( $code, $state ) {
		$this->consume_state( $state );
		list( $status, $resp ) = $this->http(
			'POST',
			self::relay_base() . '/wp-json/beezy/v1/oauth/claim',
			array(
				'body'    => array( 'code' => $code ),
				'timeout' => 30,
			)
		);
		$json = json_decode( $resp, true );
		if ( 200 !== $status || empty( $json['tokens']['refresh_token'] ) || ( $json['provider'] ?? '' ) !== static::id() ) {
			throw new \RuntimeException( esc_html( sprintf( /* translators: %s: value */ __( 'Could not complete the connection (%s). Please try again.', 'beezy-backup' ), $json['message'] ?? 'HTTP ' . $status ) ) );
		}
		$tok = $json['tokens'];
		$this->save_opts(
			array(
				'relay'         => 1,
				'refresh_token' => $tok['refresh_token'],
				'access_token'  => $tok['access_token'],
				'expires'       => time() + (int) ( $tok['expires_in'] ?? 3600 ) - 120,
			)
		);
		$this->after_connect();
	}

	/**
	 * Exchange the authorization code. Throws on failure.
	 */
	public function handle_callback( $code, $state ) {
		$data = $this->consume_state( $state );
		$body = array(
			'grant_type'    => 'authorization_code',
			'code'          => $code,
			'client_id'     => $this->opt( 'client_id' ),
			'redirect_uri'  => static::redirect_uri(),
			'code_verifier' => $data['verifier'],
		);
		if ( $this->needs_secret() ) {
			$body['client_secret'] = $this->opt( 'client_secret' );
		}
		$tok = $this->token_request( $body );
		if ( empty( $tok['refresh_token'] ) ) {
			throw new \RuntimeException( esc_html( __( 'No refresh token was returned. Remove the app\'s access from your account and connect again.', 'beezy-backup' ) ) );
		}
		$this->save_opts(
			array(
				'relay'         => 0,
				'refresh_token' => $tok['refresh_token'],
				'access_token'  => $tok['access_token'],
				'expires'       => time() + (int) ( $tok['expires_in'] ?? 3600 ) - 120,
			)
		);
		$this->after_connect();
	}

	protected function after_connect() {}

	public function disconnect() {
		$this->save_opts(
			array(
				'refresh_token' => '',
				'access_token'  => '',
				'expires'       => 0,
				'folder_id'     => '',
				'relay'         => 0,
			)
		);
	}

	protected function access_token() {
		if ( $this->opt( 'access_token' ) && (int) $this->opt( 'expires', 0 ) > time() ) {
			return $this->opt( 'access_token' );
		}
		if ( $this->opt( 'relay' ) ) {
			list( $status, $resp ) = $this->http(
				'POST',
				self::relay_base() . '/wp-json/beezy/v1/oauth/' . static::id() . '/refresh',
				array(
					'body'    => array( 'refresh_token' => $this->opt( 'refresh_token' ) ),
					'timeout' => 30,
				)
			);
			$tok = json_decode( $resp, true );
			if ( 200 !== $status || empty( $tok['access_token'] ) ) {
				throw new \RuntimeException( esc_html( sprintf( /* translators: %1$s: value, %2$s: value */ __( 'Could not refresh the %1$s connection: %2$s. Try reconnecting in Settings.', 'beezy-backup' ), static::label(), $tok['message'] ?? 'HTTP ' . $status ) ) );
			}
		} else {
			$body = array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $this->opt( 'refresh_token' ),
				'client_id'     => $this->opt( 'client_id' ),
			);
			if ( $this->needs_secret() ) {
				$body['client_secret'] = $this->opt( 'client_secret' );
			}
			$tok = $this->token_request( $body );
		}
		$save = array(
			'access_token' => $tok['access_token'],
			'expires'      => time() + (int) ( $tok['expires_in'] ?? 3600 ) - 120,
		);
		// Some providers (e.g. Microsoft) rotate the refresh token on every use.
		if ( ! empty( $tok['refresh_token'] ) && is_string( $tok['refresh_token'] ) ) {
			$save['refresh_token'] = $tok['refresh_token'];
		}
		$this->save_opts( $save );
		return $tok['access_token'];
	}

	private function token_request( array $body ) {
		list( $code, $resp ) = $this->http(
			'POST',
			$this->token_endpoint(),
			array(
				'body'    => $body,
				'timeout' => 30,
			)
		);
		$json = json_decode( $resp, true );
		if ( 200 !== $code || empty( $json['access_token'] ) ) {
			$msg = $json['error_description'] ?? ( $json['error'] ?? substr( $resp, 0, 200 ) );
			throw new \RuntimeException( esc_html( sprintf( /* translators: %1$d: number, %2$s: value */ __( 'Authorization failed (HTTP %1$d): %2$s', 'beezy-backup' ), $code, is_string( $msg ) ? $msg : wp_json_encode( $msg ) ) ) );
		}
		return $json;
	}

	/** Authenticated request; retries once with a fresh token on 401. */
	protected function api( $method, $url, array $args = array() ) {
		$args['headers'] = array_merge( $args['headers'] ?? array(), array( 'Authorization' => 'Bearer ' . $this->access_token() ) );
		$res             = $this->http( $method, $url, $args );
		if ( 401 === $res[0] ) {
			$this->opts['expires']        = 0;
			$args['headers']['Authorization'] = 'Bearer ' . $this->access_token();
			$res                          = $this->http( $method, $url, $args );
		}
		return $res;
	}
}
