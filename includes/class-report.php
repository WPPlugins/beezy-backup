<?php
namespace BeezyBackup;

defined( 'ABSPATH' ) || exit;

/**
 * Email report after a backup finishes (if an address is configured).
 */
final class Report {

	public static function send( Job $job ) {
		$to = Settings::get( 'report_email' );
		if ( ! $to || ! is_email( $to ) || ! empty( $job->data['reported'] ) ) {
			return;
		}
		$job->data['reported'] = 1;
		$job->save();

		$ok      = 'complete' === $job->status;
		$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$subject = sprintf(
			/* translators: 1: site name, 2: status */
			__( '[%1$s] Backup %2$s', 'beezy-backup' ),
			$site,
			$ok ? __( 'completed', 'beezy-backup' ) : __( 'finished with errors', 'beezy-backup' )
		);

		$set   = History::get( $job->nonce ) ?? array();
		$lines = array(
			sprintf( /* translators: %s: value */ __( 'Site: %s', 'beezy-backup' ), home_url() ),
			sprintf( /* translators: %s: value */ __( 'Backup ID: %s', 'beezy-backup' ), $job->nonce ),
			sprintf( /* translators: %s: value */ __( 'Started: %s', 'beezy-backup' ), wp_date( 'Y-m-d H:i', $job->created ) ),
			'',
			__( 'Archives:', 'beezy-backup' ),
		);
		foreach ( (array) ( $set['sizes'] ?? array() ) as $name => $size ) {
			$lines[] = sprintf( ' - %s (%s)', $name, size_format( $size ) );
		}
		if ( $job->errors ) {
			$lines[] = '';
			$lines[] = __( 'Errors:', 'beezy-backup' );
			foreach ( $job->errors as $e ) {
				$lines[] = ' - ' . $e;
			}
		}
		if ( $job->warnings ) {
			$lines[] = '';
			$lines[] = __( 'Warnings:', 'beezy-backup' );
			foreach ( array_slice( $job->warnings, 0, 30 ) as $w ) {
				$lines[] = ' - ' . $w;
			}
		}
		$lines[] = '';
		$lines[] = '-- ';
		$lines[] = 'Beezy Backup · https://beezycode.com/';

		$body = apply_filters( 'beezy_backup_report_body', implode( "\n", $lines ), $job );
		wp_mail( $to, $subject, $body );
	}
}
