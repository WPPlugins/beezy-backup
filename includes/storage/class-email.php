<?php
namespace BeezyBackup\Storage;

use BeezyBackup\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Send archives as email attachments (small sites only). Archives above the
 * configured size are skipped with a warning.
 */
class Email extends Provider {

	public static function id() {
		return 'email';
	}

	public static function label() {
		return __( 'Email', 'beezy-backup' );
	}

	public static function description() {
		return __( 'Only suitable for small sites: most mail servers reject attachments over 10–25 MB.', 'beezy-backup' );
	}

	public static function fields() {
		return array(
			'to' => array(
				'type'     => 'text',
				'label'    => __( 'Send to', 'beezy-backup' ),
				'required' => true,
			),
		);
	}

	public function upload( $local, $name, array &$state, $deadline ) {
		$max = (int) Settings::get( 'email_max_mb' ) * MB_IN_BYTES;
		if ( filesize( $local ) > $max ) {
			throw new \RuntimeException( esc_html( sprintf( 'Archive is larger than %s and was not emailed.', size_format( $max ) ) ) );
		}
		$error = $this->send(
			sanitize_email( $this->opt( 'to' ) ),
			sprintf( '[%s] Backup archive: %s', wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), $name ),
			sprintf( "Backup archive from %s attached: %s\n\nBeezy Backup", home_url(), $name ),
			array( $local )
		);
		if ( null !== $error ) {
			throw new \RuntimeException( esc_html( 'The archive could not be emailed. ' . $error ) );
		}
		return true;
	}

	public function download( $name, $local, array &$state, $deadline ) {
		throw new \RuntimeException( esc_html( 'Archives sent by email must be uploaded manually.' ) );
	}

	public function delete( $name ) {
		return true;
	}

	public function list_files() {
		return array();
	}

	public function test() {
		$error = $this->send( sanitize_email( $this->opt( 'to' ) ), 'Beezy Backup test', 'This is a test email from Beezy Backup on ' . home_url() );
		if ( null !== $error ) {
			throw new \RuntimeException( esc_html( $error ) );
		}
		return __( 'Test email sent. If it does not arrive, check the spam folder.', 'beezy-backup' );
	}

	/**
	 * Send through wp_mail() and explain failures in plain words.
	 *
	 * @return string|null Error message, or null when the email was sent.
	 */
	private function send( $to, $subject, $body, array $attachments = array() ) {
		$reason  = '';
		$capture = static function ( $err ) use ( &$reason ) {
			if ( is_wp_error( $err ) ) {
				$reason = $err->get_error_message();
			}
		};
		add_action( 'wp_mail_failed', $capture );
		try {
			$ok = wp_mail( $to, $subject, $body, '', $attachments );
		} catch ( \Throwable $e ) {
			$ok     = false;
			$reason = $e->getMessage();
		}
		remove_action( 'wp_mail_failed', $capture );
		if ( $ok ) {
			return null;
		}
		$msg = 'This site could not send email. Install and set up an SMTP plugin (for example FluentSMTP or WP Mail SMTP), then test again.';
		return $reason ? $msg . ' Details: ' . $reason : $msg;
	}
}
