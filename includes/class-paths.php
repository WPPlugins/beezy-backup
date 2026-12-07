<?php
namespace BeezyBackup;

defined( 'ABSPATH' ) || exit;

/**
 * Filesystem locations, backup naming and exclusion rules.
 */
final class Paths {

	const DIR_OPTION = 'beezy_backup_dir';

	/** Regex for archive names we create / accept on upload. */
	const FILE_REGEX = '/^backup_(\d{4}-\d{2}-\d{2}-\d{4})_(.*)_([a-z0-9]{12})-(db\.gz(?:\.crypt)?|([a-z]{2,20})(\d*)\.zip)$/';

	/**
	 * Backup directory.
	 *
	 * Define BEEZY_BACKUP_STORAGE_DIR in wp-config.php to keep backups outside the
	 * public folder. Otherwise backups go to wp-content/beezy-backups-<random>,
	 * protected by .htaccess / web.config; the long random suffix keeps the
	 * address unguessable on servers that ignore those files (nginx).
	 */
	public static function backup_dir() {
		if ( defined( 'BEEZY_BACKUP_STORAGE_DIR' ) && is_string( BEEZY_BACKUP_STORAGE_DIR ) && '' !== BEEZY_BACKUP_STORAGE_DIR ) {
			$dir = BEEZY_BACKUP_STORAGE_DIR;
		} else {
			$name = get_option( self::DIR_OPTION );
			if ( ! $name || ! preg_match( '/^beezy-backups-[a-z0-9]{8,32}$/', $name ) ) {
				$name = 'beezy-backups-' . strtolower( wp_generate_password( 24, false, false ) );
				update_option( self::DIR_OPTION, $name, false );
			}
			$dir = trailingslashit( WP_CONTENT_DIR ) . $name;
		}
		$dir = apply_filters( 'beezy_backup_backup_dir', $dir );
		return untrailingslashit( wp_normalize_path( $dir ) );
	}

	/** Whether the backup folder sits inside the public web root. */
	public static function is_public_dir() {
		$root = trailingslashit( wp_normalize_path( ABSPATH ) );
		$dir  = trailingslashit( self::backup_dir() );
		return 0 === strpos( $dir, $root ) || 0 === strpos( $dir, trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ) );
	}

	/** A folder next to the WordPress install, outside the public folder. */
	public static function suggested_private_dir() {
		return wp_normalize_path( dirname( untrailingslashit( ABSPATH ) ) ) . '/beezy-backups';
	}

	/**
	 * Checks once a day whether the web server serves files from the backup
	 * folder despite .htaccess (nginx ignores it). Only this site is requested.
	 *
	 * @return bool True when a test file was publicly readable.
	 */
	public static function exposed_url() {
		if ( ! self::is_public_dir() ) {
			return false;
		}
		$cached = get_transient( 'beezy_backup_exposed' );
		if ( false !== $cached ) {
			return 'yes' === $cached;
		}
		$dir     = self::backup_dir();
		$content = trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
		$exposed = false;
		if ( self::ensure_backup_dir() && 0 === strpos( trailingslashit( $dir ), $content ) ) {
			$probe = 'probe-' . strtolower( wp_generate_password( 12, false, false ) ) . '.txt';
			$token = wp_generate_password( 20, false, false );
			if ( false !== file_put_contents( "$dir/$probe", $token ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
				$url = content_url( substr( trailingslashit( $dir ), strlen( $content ) ) . $probe );
				$r   = wp_remote_get(
					$url,
					array(
						'timeout'   => 5,
						'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
					)
				);
				$exposed = ! is_wp_error( $r ) && 200 === (int) wp_remote_retrieve_response_code( $r ) && trim( wp_remote_retrieve_body( $r ) ) === $token;
				wp_delete_file( "$dir/$probe" );
			}
		}
		set_transient( 'beezy_backup_exposed', $exposed ? 'yes' : 'no', DAY_IN_SECONDS );
		return $exposed;
	}

	/**
	 * Version 1.0.2 read the backup folder from BEEZY_BACKUP_DIR, which is also
	 * the plugin's own path, so backups and the deny-all .htaccess landed in the
	 * plugin folder (blocking its CSS and JS). Move everything we created there
	 * to the real backup folder and remove the protection files.
	 */
	public static function repair_plugin_dir() {
		$plugin = untrailingslashit( wp_normalize_path( BEEZY_BACKUP_DIR ) );
		$marker = "$plugin/.htaccess";
		if ( ! is_file( $marker ) || false === strpos( (string) file_get_contents( $marker ), '# Beezy Backup' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			return;
		}
		$target = self::backup_dir();
		if ( $target === $plugin ) {
			return;
		}
		wp_delete_file( $marker );
		foreach ( array( 'web.config', 'index.html', 'index.php' ) as $f ) {
			if ( is_file( "$plugin/$f" ) && filesize( "$plugin/$f" ) < 200 ) {
				wp_delete_file( "$plugin/$f" );
			}
		}
		self::ensure_backup_dir();
		foreach ( (array) scandir( $plugin ) as $f ) {
			if ( preg_match( '/^(backup_.+|log\..+\.txt|lock-.+|job-.+\.json|active-job|work-.+|probe-.+)$/', (string) $f ) ) {
				if ( ! file_exists( "$target/$f" ) ) {
					@rename( "$plugin/$f", "$target/$f" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
				} elseif ( is_file( "$plugin/$f" ) ) {
					wp_delete_file( "$plugin/$f" );
				}
			}
		}
		delete_transient( 'beezy_backup_exposed' );
	}

	public static function ensure_backup_dir() {
		$dir = self::backup_dir();
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		$protect = array(
			'.htaccess'  => "# Beezy Backup\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
			'index.html' => '',
			'web.config' => "<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
		);
		foreach ( $protect as $file => $content ) {
			if ( ! file_exists( "$dir/$file" ) ) {
				@file_put_contents( "$dir/$file", $content ); // phpcs:ignore
			}
		}
		return is_dir( $dir ) && wp_is_writable( $dir );
	}

	/** Working directory for a job (lists, temp extraction, state). */
	public static function work_dir( $nonce ) {
		$dir = self::backup_dir() . '/work-' . $nonce;
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		return $dir;
	}

	/**
	 * Backup entities => [label, root directory].
	 */
	public static function entities() {
		$uploads  = wp_upload_dir( null, false );
		$entities = array(
			'plugins' => array( __( 'Plugins', 'beezy-backup' ), wp_normalize_path( WP_PLUGIN_DIR ) ),
			'themes'  => array( __( 'Themes', 'beezy-backup' ), wp_normalize_path( get_theme_root() ) ),
			'uploads' => array( __( 'Uploads', 'beezy-backup' ), wp_normalize_path( $uploads['basedir'] ) ),
			'others'  => array( __( 'Other wp-content', 'beezy-backup' ), wp_normalize_path( WP_CONTENT_DIR ) ),
		);
		return apply_filters( 'beezy_backup_entities', $entities );
	}

	public static function entity_root( $entity ) {
		$e = self::entities();
		return isset( $e[ $entity ] ) ? untrailingslashit( $e[ $entity ][1] ) : '';
	}

	public static function entity_label( $entity ) {
		$e = self::entities();
		if ( 'db' === $entity ) {
			return __( 'Database', 'beezy-backup' );
		}
		return isset( $e[ $entity ] ) ? $e[ $entity ][0] : $entity;
	}

	/**
	 * Top-level paths (relative to the entity root) that are always skipped.
	 */
	public static function hard_excludes( $entity ) {
		$root    = self::entity_root( $entity );
		$skip    = array();
		$content = wp_normalize_path( WP_CONTENT_DIR );
		$backup  = self::backup_dir();

		if ( 'others' === $entity ) {
			foreach ( array( 'plugins', 'themes', 'uploads' ) as $e ) {
				$r = self::entity_root( $e );
				if ( 0 === strpos( $r . '/', $content . '/' ) ) {
					$skip[] = ltrim( substr( $r, strlen( $content ) ), '/' );
				}
			}
		}
		if ( 0 === strpos( $backup . '/', $root . '/' ) ) {
			$skip[] = ltrim( substr( $backup, strlen( $root ) ), '/' );
		}
		// Any other copy of our backup dir and restore leftovers.
		$skip[] = 'beezy-backups-*';
		/**
		 * Top-level paths (relative to the entity root) never backed up or restored.
		 */
		return array_filter( (array) apply_filters( 'beezy_backup_hard_excludes', $skip, $entity, $root ) );
	}

	/**
	 * User exclusion patterns for an entity (one per line, glob style, matched
	 * against the relative path and the base name).
	 */
	public static function user_excludes( $entity ) {
		$key = 'exclude_' . $entity;
		$raw = (string) Settings::get( $key );
		$out = array();
		foreach ( preg_split( '/[\r\n,]+/', $raw ) as $line ) {
			$line = trim( str_replace( '\\', '/', $line ), " /\t" );
			if ( '' !== $line ) {
				$out[] = $line;
			}
		}
		return $out;
	}

	public static function is_excluded( $relative, array $patterns ) {
		$base = basename( $relative );
		foreach ( $patterns as $p ) {
			if ( fnmatch( $p, $relative ) || ( false === strpos( $p, '/' ) && fnmatch( $p, $base ) ) ) {
				return true;
			}
		}
		return false;
	}

	public static function site_slug() {
		$slug = sanitize_title( get_bloginfo( 'name' ) );
		$slug = preg_replace( '/[^a-z0-9-]/', '', $slug );
		return substr( $slug ? $slug : 'site', 0, 40 );
	}

	public static function archive_name( $timestamp, $nonce, $entity, $part = 1 ) {
		$date   = gmdate( 'Y-m-d-Hi', $timestamp + (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) );
		$suffix = 'db' === $entity ? 'db.gz' : $entity . ( $part > 1 ? $part : '' ) . '.zip';
		return sprintf( 'backup_%s_%s_%s-%s', $date, self::site_slug(), $nonce, $suffix );
	}

	/**
	 * Parse an archive file name. Returns [nonce, entity, part, date] or null.
	 */
	public static function parse_archive_name( $name ) {
		if ( ! preg_match( self::FILE_REGEX, $name, $m ) ) {
			return null;
		}
		$entity = 0 === strpos( $m[4], 'db.gz' ) ? 'db' : $m[5];
		return array(
			'nonce'  => $m[3],
			'entity' => $entity,
			'part'   => 'db' === $entity ? 1 : max( 1, (int) ( $m[6] ?? 1 ) ),
			'date'   => $m[1],
		);
	}

	public static function new_nonce() {
		return strtolower( wp_generate_password( 12, false, false ) );
	}

	/**
	 * Delete a directory tree.
	 */
	public static function rmdir_recursive( $dir ) {
		if ( ! is_dir( $dir ) || is_link( $dir ) ) {
			return is_link( $dir ) ? @unlink( $dir ) : true; // phpcs:ignore
		}
		$it = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $it as $f ) {
			if ( $f->isDir() && ! $f->isLink() ) {
				@rmdir( $f->getPathname() ); // phpcs:ignore
			} else {
				@unlink( $f->getPathname() ); // phpcs:ignore
			}
		}
		return @rmdir( $dir ); // phpcs:ignore
	}

	/**
	 * Direct filesystem handler (backups are written by PHP itself, so the
	 * "direct" method is always the right one here).
	 *
	 * @return \WP_Filesystem_Direct
	 */
	public static function fs() {
		static $fs = null;
		if ( null === $fs ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			$fs = new \WP_Filesystem_Direct( null );
		}
		return $fs;
	}

	/**
	 * Move a file, directory or symbolic link; falls back to copy + delete
	 * across filesystems.
	 *
	 * Symbolic links are moved as links and never followed, so nothing outside
	 * $src can be read, moved or deleted. A file is only removed from $src after
	 * its copy has been written completely.
	 */
	public static function move( $src, $dst ) {
		// phpcs:disable WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions -- low-level move with checked results.
		if ( ! file_exists( $src ) && ! is_link( $src ) ) {
			return false;
		}
		if ( is_link( $src ) ) {
			// Re-create the link itself; PHP's own cross-device rename would copy its target.
			$target = readlink( $src );
			if ( false === $target || ! @symlink( $target, $dst ) ) {
				return false;
			}
			return @unlink( $src );
		}
		if ( @rename( $src, $dst ) ) {
			return true;
		}
		if ( is_dir( $src ) ) {
			if ( ! is_dir( $dst ) && ! wp_mkdir_p( $dst ) ) {
				return false;
			}
			$items = @scandir( $src );
			if ( false === $items ) {
				return false;
			}
			$ok = true;
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$ok = self::move( "$src/$item", "$dst/$item" ) && $ok;
			}
			if ( $ok ) {
				@rmdir( $src );
			}
			return $ok;
		}
		if ( is_file( $src ) && @copy( $src, $dst ) ) {
			clearstatcache( true, $dst );
			if ( filesize( $dst ) === filesize( $src ) ) {
				return @unlink( $src );
			}
			@unlink( $dst );
		}
		return false;
		// phpcs:enable
	}
}
