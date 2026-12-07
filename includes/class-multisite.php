<?php
namespace BeezyBackup;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress Multisite: the whole network is backed up and restored from the
 * main site's Beezy Backup screen, by network administrators only.
 */
final class Multisite {

	public static function init() {
		if ( ! is_multisite() ) {
			return;
		}
		add_filter( 'beezy_backup_capability', array( __CLASS__, 'cap' ) );
		add_action( 'admin_menu', array( __CLASS__, 'hide_on_subsites' ), 99 );
		add_action( 'network_admin_menu', array( __CLASS__, 'network_menu' ) );
		add_filter( 'beezy_backup_search_replace_pairs', array( __CLASS__, 'pairs' ), 10, 3 );
		add_filter( 'beezy_backup_restore_steps', array( __CLASS__, 'steps' ), 40, 2 );
		add_filter( 'beezy_backup_restore_run_step', array( __CLASS__, 'run_step' ), 10, 3 );
	}

	public static function cap() {
		return 'manage_network_options';
	}

	public static function hide_on_subsites() {
		if ( ! is_main_site() ) {
			remove_menu_page( 'beezy-backup' );
		}
	}

	public static function network_menu() {
		add_menu_page(
			__( 'Beezy Backup', 'beezy-backup' ),
			__( 'Beezy Backup', 'beezy-backup' ),
			'manage_network_options',
			'beezy-backup-network',
			array( __CLASS__, 'redirect' ),
			'dashicons-backup',
			80
		);
	}

	public static function redirect() {
		$url = add_query_arg( array( 'page' => Admin::SLUG, 'tab' => 'backups' ), get_admin_url( get_main_site_id(), 'admin.php' ) );
		printf( '<div class="wrap"><h1>%s</h1><p><a class="button button-primary" href="%s">%s</a></p></div>', esc_html__( 'Beezy Backup', 'beezy-backup' ), esc_url( $url ), esc_html__( 'Open Beezy Backup for the whole network', 'beezy-backup' ) );
	}

	/**
	 * Migrating a network to a new domain: wp_blogs / wp_site store bare
	 * domains, so the host itself is replaced too (only when it changed).
	 */
	public static function pairs( $pairs, $old, $new ) {
		$oh = wp_parse_url( (string) ( $old['home'] ?? '' ), PHP_URL_HOST );
		$nh = wp_parse_url( (string) ( $new['home'] ?? '' ), PHP_URL_HOST );
		if ( $oh && $nh && $oh !== $nh && ! empty( $old['multisite'] ) ) {
			$pairs[ $oh ] = $nh;
		}
		return $pairs;
	}

	public static function steps( $steps, $entities ) {
		$i = array_search( 'db_replace', $steps, true );
		if ( false !== $i ) {
			array_splice( $steps, $i + 1, 0, array( 'network_paths' ) );
		}
		return $steps;
	}

	/**
	 * After search & replace: make sure the network rows point at this
	 * install's domain and path (covers path-only moves, e.g. /old/ → /).
	 */
	public static function run_step( $result, $job, $step ) {
		if ( 'network_paths' !== $step ) {
			return $result;
		}
		global $wpdb;
		$meta = (array) ( $job->data['dbmeta'] ?? array() );
		if ( empty( $meta['multisite'] ) ) {
			return true;
		}
		$new_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$new_path = trailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		$old_path = trailingslashit( (string) wp_parse_url( (string) ( $meta['home'] ?? '' ), PHP_URL_PATH ) );
		$tmp      = Db_Importer::tmp( $job ) . $wpdb->base_prefix;
		if ( $old_path !== $new_path ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery -- temporary restore tables, no cache involved.
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET path = CONCAT(%s, SUBSTRING(path, %d)) WHERE path LIKE %s', $tmp . 'blogs', $new_path, strlen( $old_path ) + 1, $wpdb->esc_like( $old_path ) . '%' ) );
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET path = %s WHERE path = %s', $tmp . 'site', $new_path, $old_path ) );
			// phpcs:enable
		}
		$job->log( sprintf( 'Network paths checked (domain %s, path %s).', $new_host, $new_path ) );
		return true;
	}
}
