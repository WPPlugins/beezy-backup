<?php
namespace BeezyBackup;

defined( 'ABSPATH' ) || exit;

/**
 * Admin screens: Backups, Settings, Tools, Pro.
 */
final class Admin {

	const SLUG = 'beezy-backup';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'oauth_callback' ) );
		add_action( 'admin_post_beezy_backup_save_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . BEEZY_BACKUP_BASENAME, array( __CLASS__, 'action_links' ) );
		add_action( 'admin_notices', array( __CLASS__, 'setup_notice' ) );
		add_action( 'admin_init', array( __CLASS__, 'dismiss_notice' ) );
	}

	public static function cap() {
		return apply_filters( 'beezy_backup_capability', 'manage_options' );
	}

	public static function url( $tab = 'backups', array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG, 'tab' => $tab ), $args ), admin_url( 'admin.php' ) );
	}

	public static function menu() {
		add_menu_page(
			__( 'Beezy Backup', 'beezy-backup' ),
			__( 'Beezy Backup', 'beezy-backup' ),
			self::cap(),
			self::SLUG,
			array( __CLASS__, 'render' ),
			'dashicons-backup',
			80
		);
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url( 'settings' ) ) . '">' . esc_html__( 'Settings', 'beezy-backup' ) . '</a>' );
		if ( ! Plugin::is_pro() ) {
			$links[] = '<a href="' . esc_url( Plugin::pro_url( 'plugins-list' ) ) . '" target="_blank" style="color:#b26b00;font-weight:600">' . esc_html__( 'Go Pro', 'beezy-backup' ) . '</a>';
		}
		return $links;
	}

	public static function setup_notice() {
		$screen = get_current_screen();
		if ( ! current_user_can( self::cap() ) || ! $screen || 'plugins' !== $screen->id || Backup::active_remotes() || get_option( 'beezy_backup_notice_dismissed' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-info"><p><strong>%s</strong> %s <a href="%s">%s</a> | <a href="%s">%s</a></p></div>',
			esc_html__( 'Beezy Backup is active.', 'beezy-backup' ),
			esc_html__( 'Choose where to store your backups (Google Drive, Dropbox, S3…) so they survive a server failure.', 'beezy-backup' ),
			esc_url( self::url( 'settings' ) ),
			esc_html__( 'Set up remote storage', 'beezy-backup' ),
			esc_url( wp_nonce_url( add_query_arg( 'beezy_backup_dismiss_notice', '1', admin_url( 'plugins.php' ) ), 'beezy_backup_dismiss_notice' ) ),
			esc_html__( 'Dismiss', 'beezy-backup' )
		);
	}

	public static function dismiss_notice() {
		if ( empty( $_GET['beezy_backup_dismiss_notice'] ) || ! current_user_can( self::cap() ) ) {
			return;
		}
		check_admin_referer( 'beezy_backup_dismiss_notice' );
		update_option( 'beezy_backup_notice_dismissed', 1, false );
		wp_safe_redirect( admin_url( 'plugins.php' ) );
		exit;
	}

	public static function assets( $hook ) {
		if ( 'toplevel_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'bzb-admin', BEEZY_BACKUP_URL . 'assets/admin.css', array(), BEEZY_BACKUP_VERSION );
		wp_enqueue_script( 'bzb-admin', BEEZY_BACKUP_URL . 'assets/admin.js', array(), BEEZY_BACKUP_VERSION, true );
		$active = Job::active();
		wp_localize_script(
			'bzb-admin',
			'BeezyBackupAdmin',
			array(
				'ajax'   => admin_url( 'admin-ajax.php' ),
				'nonce'  => wp_create_nonce( 'beezy_backup_ajax' ),
				'active' => $active ? array( 'nonce' => $active->nonce, 'type' => $active->type ) : null,
				'chunk'  => min( 2 * MB_IN_BYTES, (int) wp_max_upload_size() - 1024 ),
				'i18n'   => array(
					'confirmDelete'  => __( 'Delete this backup set from this site and from remote storage? This cannot be undone.', 'beezy-backup' ),
					'confirmCancel'  => __( 'Cancel the running job?', 'beezy-backup' ),
					'complete'       => __( 'Completed', 'beezy-backup' ),
					'failed'         => __( 'Failed', 'beezy-backup' ),
					'cancelled'      => __( 'Cancelled', 'beezy-backup' ),
					'restoreDone'    => __( 'Restore completed. If you restored the database you may need to log in again.', 'beezy-backup' ),
					'uploading'      => __( 'Uploading', 'beezy-backup' ),
					'uploadDone'     => __( 'Upload complete. Archives added to the list.', 'beezy-backup' ),
					'badFile'        => __( 'This does not look like a Beezy Backup archive:', 'beezy-backup' ),
					'preparing'      => __( 'Fetching from remote storage…', 'beezy-backup' ),
					'error'          => __( 'Error', 'beezy-backup' ),
					'selectSomething'=> __( 'Select at least one component.', 'beezy-backup' ),
				),
			)
		);
	}

	/* ------------------------------------------------------------------ */

	public static function render() {
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'beezy-backup' ) );
		}
		$tabs = apply_filters(
			'beezy_backup_admin_tabs',
			array(
				'backups'  => __( 'Backup / Restore', 'beezy-backup' ),
				'settings' => __( 'Settings', 'beezy-backup' ),
				'tools'    => __( 'Tools & Logs', 'beezy-backup' ),
			)
		);
		if ( ! Plugin::is_pro() ) {
			$tabs['pro'] = __( 'Pro', 'beezy-backup' );
		}
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'backups'; // phpcs:ignore
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'backups';
		}
		?>
		<div class="wrap bzb-wrap">
			<h1 class="bzb-title"><span class="bzb-logo" aria-hidden="true"></span><?php esc_html_e( 'Beezy Backup', 'beezy-backup' ); ?>
				<?php if ( Plugin::is_pro() ) : ?><span class="bzb-badge">PRO</span><?php endif; ?>
			</h1>
			<?php self::messages(); ?>
			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $key => $label ) : ?>
					<a href="<?php echo esc_url( self::url( $key ) ); ?>" class="nav-tab <?php echo $tab === $key ? 'nav-tab-active' : ''; ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<div class="bzb-tab">
				<?php
				switch ( $tab ) {
					case 'settings':
						self::tab_settings();
						break;
					case 'tools':
						self::tab_tools();
						break;
					case 'pro':
						self::tab_pro();
						break;
					case 'backups':
						self::tab_backups();
						break;
					default:
						do_action( 'beezy_backup_admin_tab_' . $tab );
				}
				?>
			</div>
		</div>
		<?php
	}

	private static function messages() {
		// phpcs:disable WordPress.Security.NonceVerification
		if ( isset( $_GET['beezy_backup_saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'beezy-backup' ) . '</p></div>';
		}
		if ( isset( $_GET['beezy_backup_msg'] ) ) {
			$type = isset( $_GET['beezy_backup_err'] ) ? 'error' : 'success';
			echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['beezy_backup_msg'] ) ) ) . '</p></div>';
		}
		// phpcs:enable
		$exposed = Paths::exposed_url();
		if ( $exposed ) {
			/* translators: %s: example wp-config.php line */
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Your web server can serve files from the backup folder to anyone who knows their address (it ignores .htaccess, as nginx does). Backup names are random, but for full protection keep backups outside the public folder:', 'beezy-backup' ) . '</p><p><code>define( \'BEEZY_BACKUP_STORAGE_DIR\', \'' . esc_html( Paths::suggested_private_dir() ) . '\' );</code></p><p>' . esc_html__( 'Add this line to wp-config.php (above "That\'s all, stop editing"), or block the folder in your server configuration.', 'beezy-backup' ) . '</p></div>';
		}
		if ( ! class_exists( 'ZipArchive' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The PHP zip extension (ZipArchive) is missing. Backups can be created, but restoring files requires it. Ask your host to enable it.', 'beezy-backup' ) . '</p></div>';
		}
		if ( ! Paths::ensure_backup_dir() ) {
			echo '<div class="notice notice-error"><p>' . esc_html( sprintf( /* translators: %s: value */ __( 'The backup folder %s is not writable.', 'beezy-backup' ), Paths::backup_dir() ) ) . '</p></div>';
		}
	}

	/* ------------------------------ Backups ----------------------------- */

	private static function tab_backups() {
		$history = History::all();
		$remotes = Backup::active_remotes();
		$last    = null;
		foreach ( $history as $s ) {
			if ( ! empty( $s['complete'] ) && empty( $s['imported'] ) ) {
				$last = $s;
				break;
			}
		}
		$next_files = Scheduler::next_run( 'files' );
		$next_db    = Scheduler::next_run( 'db' );
		$fmt        = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		?>
		<div class="bzb-cards">
			<div class="bzb-card bzb-hero">
				<button type="button" class="button button-primary button-hero" id="bzb-backup-now"><?php esc_html_e( 'Backup Now', 'beezy-backup' ); ?></button>
				<p class="description">
					<?php
					if ( $remotes ) {
						$labels = array();
						foreach ( $remotes as $pid ) {
							$p        = Storage_Registry::get( $pid );
							$labels[] = $p::label();
						}
						printf( /* translators: %s: value */ esc_html__( 'Backups are sent to: %s', 'beezy-backup' ), '<strong>' . esc_html( implode( ', ', $labels ) ) . '</strong>' );
					} else {
						printf(
							/* translators: %s: value */ esc_html__( 'Backups are only stored on this server. %s', 'beezy-backup' ),
							'<a href="' . esc_url( self::url( 'settings' ) ) . '">' . esc_html__( 'Add remote storage', 'beezy-backup' ) . '</a>'
						);
					}
					?>
				</p>
			</div>
			<div class="bzb-card">
				<h3><?php esc_html_e( 'Next scheduled backups', 'beezy-backup' ); ?></h3>
				<p><?php esc_html_e( 'Files:', 'beezy-backup' ); ?> <strong><?php echo $next_files ? esc_html( wp_date( $fmt, $next_files ) ) : esc_html__( 'Not scheduled', 'beezy-backup' ); ?></strong></p>
				<p><?php esc_html_e( 'Database:', 'beezy-backup' ); ?> <strong><?php echo $next_db ? esc_html( wp_date( $fmt, $next_db ) ) : esc_html__( 'Not scheduled', 'beezy-backup' ); ?></strong></p>
				<p><a href="<?php echo esc_url( self::url( 'settings' ) ); ?>"><?php esc_html_e( 'Change schedule', 'beezy-backup' ); ?></a></p>
			</div>
			<div class="bzb-card">
				<h3><?php esc_html_e( 'Last successful backup', 'beezy-backup' ); ?></h3>
				<p><strong><?php echo $last ? esc_html( wp_date( $fmt, $last['time'] ) ) : esc_html__( 'None yet', 'beezy-backup' ); ?></strong></p>
				<?php if ( $last ) : ?>
					<p class="description"><?php echo esc_html( sprintf( /* translators: %s: value */ __( '%s ago', 'beezy-backup' ), human_time_diff( $last['time'] ) ) ); ?></p>
				<?php endif; ?>
			</div>
		</div>

		<div class="bzb-card bzb-progress" id="bzb-progress" hidden>
			<div class="bzb-progress-head">
				<h3 id="bzb-progress-title"><?php esc_html_e( 'Working…', 'beezy-backup' ); ?></h3>
				<button type="button" class="button-link bzb-danger" id="bzb-cancel"><?php esc_html_e( 'Cancel', 'beezy-backup' ); ?></button>
			</div>
			<div class="bzb-bar"><span id="bzb-bar-fill" style="width:0"></span></div>
			<p id="bzb-progress-msg" class="description"></p>
			<details><summary><?php esc_html_e( 'Show log', 'beezy-backup' ); ?></summary><pre id="bzb-progress-log" class="bzb-log"></pre></details>
		</div>

		<div class="bzb-card">
			<div class="bzb-row-head">
				<h2><?php esc_html_e( 'Existing backups', 'beezy-backup' ); ?> <span class="count">(<?php echo (int) count( $history ); ?>)</span></h2>
				<div class="bzb-actions">
					<button type="button" class="button" id="bzb-upload-btn"><?php esc_html_e( 'Upload backup files', 'beezy-backup' ); ?></button>
					<button type="button" class="button" data-bzb-rescan="0"><?php esc_html_e( 'Rescan local folder', 'beezy-backup' ); ?></button>
					<?php if ( $remotes ) : ?>
						<button type="button" class="button" data-bzb-rescan="1"><?php esc_html_e( 'Rescan remote storage', 'beezy-backup' ); ?></button>
					<?php endif; ?>
				</div>
			</div>
			<div id="bzb-upload" class="bzb-dropzone" hidden>
				<p><?php esc_html_e( 'Drop Beezy Backup archives here (e.g. from another site, to migrate), or', 'beezy-backup' ); ?> <label class="button"><?php esc_html_e( 'choose files', 'beezy-backup' ); ?><input type="file" id="bzb-upload-input" multiple accept=".zip,.gz" hidden></label></p>
				<div id="bzb-upload-status"></div>
			</div>
			<?php self::history_table( $history, $fmt ); ?>
		</div>

		<?php self::dialogs(); ?>
		<?php
	}

	private static function history_table( array $history, $fmt ) {
		if ( ! $history ) {
			echo '<p class="bzb-empty">' . esc_html__( 'No backups yet. Click "Backup Now" to create your first one.', 'beezy-backup' ) . '</p>';
			return;
		}
		$labels = array(
			'manual'    => __( 'Manual', 'beezy-backup' ),
			'scheduled' => __( 'Scheduled', 'beezy-backup' ),
			'imported'  => __( 'Uploaded / found', 'beezy-backup' ),
		);
		?>
		<table class="widefat striped bzb-table">
			<thead><tr>
				<th><?php esc_html_e( 'Date', 'beezy-backup' ); ?></th>
				<th><?php esc_html_e( 'Contents (click to download)', 'beezy-backup' ); ?></th>
				<th><?php esc_html_e( 'Stored', 'beezy-backup' ); ?></th>
				<th class="bzb-col-actions"><?php esc_html_e( 'Actions', 'beezy-backup' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $history as $nonce => $set ) : ?>
				<?php
				$archives = History::archives( $set );
				$total    = array_sum( array_map( 'intval', (array) $set['sizes'] ) );
				$where    = array();
				$local    = false;
				foreach ( $archives as $names ) {
					foreach ( $names as $n ) {
						$local = $local || History::is_local( $n );
					}
				}
				if ( $local ) {
					$where[] = __( 'This server', 'beezy-backup' );
				}
				foreach ( (array) $set['remotes'] as $pid ) {
					$p       = Storage_Registry::get( $pid );
					$where[] = $p ? $p::label() : $pid;
				}
				?>
				<tr data-set="<?php echo esc_attr( $nonce ); ?>" data-entities="<?php echo esc_attr( wp_json_encode( array_keys( $archives ) ) ); ?>">
					<td>
						<strong><?php echo esc_html( wp_date( $fmt, (int) $set['time'] ) ); ?></strong><br>
						<span class="description"><?php echo esc_html( $labels[ $set['label'] ] ?? $set['label'] ); ?> · <?php echo esc_html( size_format( $total ) ); ?></span>
						<?php if ( empty( $set['complete'] ) ) : ?>
							<br><span class="bzb-tag bzb-tag-warn"><?php esc_html_e( 'Incomplete', 'beezy-backup' ); ?></span>
						<?php endif; ?>
					</td>
					<td class="bzb-chips">
						<?php foreach ( $archives as $entity => $names ) : ?>
							<?php foreach ( $names as $i => $name ) : ?>
								<button type="button" class="bzb-chip" data-bzb-download="<?php echo esc_attr( $name ); ?>" title="<?php echo esc_attr( $name . ' (' . size_format( (int) ( $set['sizes'][ $name ] ?? 0 ) ) . ')' ); ?>">
									<?php echo esc_html( Paths::entity_label( $entity ) . ( count( $names ) > 1 ? ' ' . ( $i + 1 ) : '' ) ); ?>
								</button>
							<?php endforeach; ?>
						<?php endforeach; ?>
					</td>
					<td><?php echo esc_html( $where ? implode( ', ', $where ) : __( 'Missing', 'beezy-backup' ) ); ?></td>
					<td class="bzb-col-actions">
						<button type="button" class="button button-primary" data-bzb-restore><?php esc_html_e( 'Restore', 'beezy-backup' ); ?></button>
						<button type="button" class="button" data-bzb-log="<?php echo esc_attr( $nonce ); ?>"><?php esc_html_e( 'Log', 'beezy-backup' ); ?></button>
						<button type="button" class="button-link bzb-danger" data-bzb-delete><?php esc_html_e( 'Delete', 'beezy-backup' ); ?></button>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	private static function dialogs() {
		$entities = Paths::entities();
		$selected = (array) Settings::get( 'entities' );
		?>
		<dialog id="bzb-dlg-backup" class="bzb-dialog">
			<form method="dialog">
				<h2><?php esc_html_e( 'Backup now', 'beezy-backup' ); ?></h2>
				<p><label><input type="checkbox" name="db" checked> <?php esc_html_e( 'Database', 'beezy-backup' ); ?></label></p>
				<p><label><input type="checkbox" name="files" checked> <?php esc_html_e( 'Files:', 'beezy-backup' ); ?></label></p>
				<ul class="bzb-sub">
					<?php foreach ( $entities as $key => $e ) : ?>
						<li><label><input type="checkbox" name="entities" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $selected, true ) ); ?>> <?php echo esc_html( $e[0] ); ?></label></li>
					<?php endforeach; ?>
				</ul>
				<?php if ( Backup::active_remotes() ) : ?>
					<p><label><input type="checkbox" name="remote" checked> <?php esc_html_e( 'Send to remote storage', 'beezy-backup' ); ?></label></p>
				<?php endif; ?>
				<div class="bzb-dialog-actions">
					<button value="cancel" class="button"><?php esc_html_e( 'Cancel', 'beezy-backup' ); ?></button>
					<button value="ok" class="button button-primary"><?php esc_html_e( 'Start backup', 'beezy-backup' ); ?></button>
				</div>
			</form>
		</dialog>

		<dialog id="bzb-dlg-restore" class="bzb-dialog">
			<form method="dialog">
				<h2><?php esc_html_e( 'Restore backup', 'beezy-backup' ); ?></h2>
				<p><?php esc_html_e( 'Choose the components to restore:', 'beezy-backup' ); ?></p>
				<ul class="bzb-sub" id="bzb-restore-list">
					<li data-entity="db"><label><input type="checkbox" value="db"> <?php esc_html_e( 'Database', 'beezy-backup' ); ?></label></li>
					<?php foreach ( $entities as $key => $e ) : ?>
						<li data-entity="<?php echo esc_attr( $key ); ?>"><label><input type="checkbox" value="<?php echo esc_attr( $key ); ?>"> <?php echo esc_html( $e[0] ); ?></label></li>
					<?php endforeach; ?>
				</ul>
				<div class="bzb-note">
					<p><?php esc_html_e( 'The database is imported into temporary tables first and only switched in when the import has fully succeeded. Replaced files are kept until the restore finishes and rolled back on failure.', 'beezy-backup' ); ?></p>
					<p><?php esc_html_e( 'If the backup comes from a different address or table prefix, URLs and paths are migrated automatically.', 'beezy-backup' ); ?></p>
				</div>
				<div class="bzb-dialog-actions">
					<button value="cancel" class="button"><?php esc_html_e( 'Cancel', 'beezy-backup' ); ?></button>
					<button value="ok" class="button button-primary"><?php esc_html_e( 'Restore', 'beezy-backup' ); ?></button>
				</div>
			</form>
		</dialog>

		<dialog id="bzb-dlg-log" class="bzb-dialog bzb-dialog-wide">
			<form method="dialog">
				<h2><?php esc_html_e( 'Log', 'beezy-backup' ); ?></h2>
				<pre class="bzb-log" id="bzb-log-body"></pre>
				<div class="bzb-dialog-actions"><button class="button"><?php esc_html_e( 'Close', 'beezy-backup' ); ?></button></div>
			</form>
		</dialog>
		<?php
	}

	/* ------------------------------ Settings ---------------------------- */

	private static function tab_settings() {
		$s         = Settings::all();
		$schedules = Scheduler::schedule_options();
		$providers = Storage_Registry::providers();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bzb-settings" id="bzb-settings-form">
			<input type="hidden" name="action" value="beezy_backup_save_settings">
			<?php wp_nonce_field( 'beezy_backup_save_settings' ); ?>

			<div class="bzb-card">
				<h2><?php esc_html_e( 'Schedule', 'beezy-backup' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Files backup', 'beezy-backup' ); ?></th>
						<td>
							<select name="bzb[files_schedule]"><?php self::options( $schedules, $s['files_schedule'] ); ?></select>
							<?php esc_html_e( 'and keep', 'beezy-backup' ); ?>
							<input type="number" min="1" class="small-text" name="bzb[files_retain]" value="<?php echo (int) $s['files_retain']; ?>">
							<?php esc_html_e( 'backups', 'beezy-backup' ); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Database backup', 'beezy-backup' ); ?></th>
						<td>
							<select name="bzb[db_schedule]"><?php self::options( $schedules, $s['db_schedule'] ); ?></select>
							<?php esc_html_e( 'and keep', 'beezy-backup' ); ?>
							<input type="number" min="1" class="small-text" name="bzb[db_retain]" value="<?php echo (int) $s['db_retain']; ?>">
							<?php esc_html_e( 'backups', 'beezy-backup' ); ?>
							<?php if ( ! Plugin::is_pro() ) : ?>
								<p class="description"><?php printf( /* translators: %s: value */ esc_html__( 'Need backups at an exact time (e.g. 03:00), before every update, or incremental backups? %s', 'beezy-backup' ), '<a href="' . esc_url( Plugin::pro_url( 'schedule' ) ) . '" target="_blank">' . esc_html__( 'Beezy Backup Pro', 'beezy-backup' ) . '</a>' ); ?></p>
							<?php endif; ?>
							<?php do_action( 'beezy_backup_settings_schedule_after', $s ); ?>
						</td>
					</tr>
				</table>
			</div>

			<div class="bzb-card">
				<h2><?php esc_html_e( 'Remote storage', 'beezy-backup' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Choose where your backups are sent; you can tick several. Backups stored only on this server are lost if the server fails.', 'beezy-backup' ); ?></p>
				<input type="hidden" name="bzb[remotes][]" value="">
				<div class="bzb-providers">
					<?php foreach ( $providers as $id => $class ) : ?>
						<label class="bzb-provider">
							<input type="checkbox" name="bzb[remotes][]" value="<?php echo esc_attr( $id ); ?>" <?php checked( in_array( $id, (array) $s['remotes'], true ) ); ?>>
							<span><?php echo esc_html( $class::label() ); ?></span>
						</label>
					<?php endforeach; ?>
				</div>
				<?php if ( Storage_Registry::pro_only() ) : ?>
					<p class="description">
						<?php
						printf(
							/* translators: 1: list of storage services, 2: link to the separate Pro plugin */
							esc_html__( 'Other services (%1$s) are available in %2$s, a separate plugin.', 'beezy-backup' ),
							esc_html( implode( ', ', Storage_Registry::pro_only() ) ),
							'<a href="' . esc_url( Plugin::pro_url( 'storage' ) ) . '" target="_blank">' . esc_html__( 'Beezy Backup Pro', 'beezy-backup' ) . '</a>'
						);
						?>
					</p>
				<?php endif; ?>

				<?php foreach ( $providers as $id => $class ) : ?>
					<?php self::provider_fields( $id, $class ); ?>
				<?php endforeach; ?>
			</div>

			<div class="bzb-card">
				<h2><?php esc_html_e( 'What to back up', 'beezy-backup' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Files', 'beezy-backup' ); ?></th>
						<td>
							<?php foreach ( Paths::entities() as $key => $e ) : ?>
								<label class="bzb-inline"><input type="checkbox" name="bzb[entities][]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, (array) $s['entities'], true ) ); ?>> <?php echo esc_html( $e[0] ); ?></label>
							<?php endforeach; ?>
							<p class="description"><?php esc_html_e( 'WordPress core files are not included; they can be reinstalled at any time.', 'beezy-backup' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="bzb-ex-up"><?php esc_html_e( 'Exclude from uploads', 'beezy-backup' ); ?></label></th>
						<td><textarea id="bzb-ex-up" name="bzb[exclude_uploads]" rows="4" class="large-text code"><?php echo esc_textarea( $s['exclude_uploads'] ); ?></textarea>
						<p class="description"><?php esc_html_e( 'One per line. Wildcards allowed, e.g. cache, *.log, 2019/*', 'beezy-backup' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="bzb-ex-ot"><?php esc_html_e( 'Exclude from other wp-content', 'beezy-backup' ); ?></label></th>
						<td><textarea id="bzb-ex-ot" name="bzb[exclude_others]" rows="4" class="large-text code"><?php echo esc_textarea( $s['exclude_others'] ); ?></textarea></td>
					</tr>
				</table>
			</div>

			<div class="bzb-card">
				<h2><?php esc_html_e( 'Advanced', 'beezy-backup' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Email report', 'beezy-backup' ); ?></th>
						<td><input type="email" class="regular-text" name="bzb[report_email]" value="<?php echo esc_attr( $s['report_email'] ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>">
						<p class="description"><?php esc_html_e( 'Receive a summary after each backup. Leave empty to disable.', 'beezy-backup' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Archive split size', 'beezy-backup' ); ?></th>
						<td><input type="number" min="25" max="1500" class="small-text" name="bzb[split_mb]" value="<?php echo (int) $s['split_mb']; ?>"> MB</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Local copies', 'beezy-backup' ); ?></th>
						<td><label><input type="checkbox" name="bzb[delete_local]" value="1" <?php checked( $s['delete_local'] ); ?>> <?php esc_html_e( 'Delete local archives after they were uploaded to remote storage', 'beezy-backup' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Email storage limit', 'beezy-backup' ); ?></th>
						<td><input type="number" min="1" max="100" class="small-text" name="bzb[email_max_mb]" value="<?php echo (int) $s['email_max_mb']; ?>"> MB</td>
					</tr>
				</table>
			</div>
			<?php do_action( 'beezy_backup_settings_after', $s ); ?>
			<?php submit_button( __( 'Save settings', 'beezy-backup' ) ); ?>
		</form>
		<?php
	}

	private static function options( array $schedules, $current ) {
		foreach ( $schedules as $key => $sch ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $key ), selected( $current, $key, false ), esc_html( $sch[0] ) );
		}
	}

	private static function provider_fields( $id, $class ) {
		$p    = Storage_Registry::get( $id );
		$opts = Settings::storage( $id );
		?>
		<div class="bzb-provider-settings" data-provider="<?php echo esc_attr( $id ); ?>">
			<h3><?php echo esc_html( $class::label() ); ?></h3>
			<?php if ( $class::description() && ! $p->uses_oauth() ) : ?>
				<p class="description"><?php echo esc_html( $class::description() ); ?></p>
			<?php endif; ?>
			<?php if ( $p->uses_oauth() ) : ?>
				<?php self::oauth_connect_row( $id, $class, $p ); ?>
				<details class="bzb-own-app" <?php echo '' !== (string) ( $opts['client_id'] ?? '' ) ? 'open' : ''; ?>>
					<summary><?php esc_html_e( 'Advanced: use your own app instead of "Connect with BeezyCode"', 'beezy-backup' ); ?></summary>
					<p class="description"><?php echo esc_html( $class::description() ); ?></p>
			<?php endif; ?>
			<table class="form-table" role="presentation">
				<?php if ( $p->uses_oauth() ) : ?>
					<tr><th scope="row"><?php esc_html_e( 'Redirect URI', 'beezy-backup' ); ?></th><td><code class="bzb-copy"><?php echo esc_html( $class::redirect_uri() ); ?></code></td></tr>
				<?php endif; ?>
				<?php foreach ( $class::fields() as $key => $f ) : ?>
					<?php
					$name  = "beezy_backup_storage[$id][$key]";
					$value = $opts[ $key ] ?? ( $f['default'] ?? '' );
					$fid   = "bzb-$id-$key";
					?>
					<tr>
						<th scope="row"><label for="<?php echo esc_attr( $fid ); ?>"><?php echo esc_html( $f['label'] ); ?></label></th>
						<td>
							<?php if ( 'select' === $f['type'] ) : ?>
								<select id="<?php echo esc_attr( $fid ); ?>" name="<?php echo esc_attr( $name ); ?>">
									<?php foreach ( $f['options'] as $k => $l ) : ?>
										<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $value, $k ); ?>><?php echo esc_html( $l ); ?></option>
									<?php endforeach; ?>
								</select>
							<?php elseif ( 'checkbox' === $f['type'] ) : ?>
								<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="0">
								<input type="checkbox" id="<?php echo esc_attr( $fid ); ?>" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( (bool) $value ); ?>>
							<?php elseif ( 'password' === $f['type'] ) : ?>
								<input type="password" id="<?php echo esc_attr( $fid ); ?>" class="regular-text" autocomplete="new-password" name="<?php echo esc_attr( $name ); ?>" value="" placeholder="<?php echo '' !== (string) $value ? esc_attr__( '•••••••• (saved — leave empty to keep)', 'beezy-backup' ) : ''; ?>">
							<?php else : ?>
								<input type="<?php echo 'number' === $f['type'] ? 'number' : 'text'; ?>" id="<?php echo esc_attr( $fid ); ?>" class="regular-text" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>">
							<?php endif; ?>
							<?php if ( ! empty( $f['help'] ) ) : ?>
								<p class="description"><?php echo esc_html( $f['help'] ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $p->uses_oauth() ) : ?>
				<tr>
					<th scope="row"></th>
					<td>
						<button type="button" class="button" data-bzb-test="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Test connection', 'beezy-backup' ); ?></button>
						<span class="bzb-test-result" aria-live="polite"></span>
					</td>
				</tr>
				<?php endif; ?>
			</table>
			<?php if ( $p->uses_oauth() ) : ?>
				<p class="description"><?php esc_html_e( 'Save settings after entering your own app credentials, then click Connect again.', 'beezy-backup' ); ?></p>
				</details>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function oauth_connect_row( $id, $class, $p ) {
		$connect = wp_nonce_url( self::url( 'settings', array( 'beezy_backup_connect' => $id ) ), 'beezy_backup_connect_' . $id );
		?>
		<div class="bzb-connect">
			<?php if ( $p->is_connected() ) : ?>
				<span class="bzb-tag bzb-tag-ok"><?php esc_html_e( 'Connected', 'beezy-backup' ); ?></span>
				<button type="button" class="button" data-bzb-test="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Test connection', 'beezy-backup' ); ?></button>
				<button type="button" class="button-link bzb-danger" data-bzb-disconnect="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Disconnect', 'beezy-backup' ); ?></button>
			<?php else : ?>
				<a class="button button-primary button-large" href="<?php echo esc_url( $connect ); ?>">
					<?php
					echo $p->uses_relay()
						? esc_html( sprintf( /* translators: %s: value */ __( 'Connect %s with BeezyCode', 'beezy-backup' ), $class::label() ) )
						: esc_html( sprintf( /* translators: %s: value */ __( 'Connect to %s (own app)', 'beezy-backup' ), $class::label() ) );
					?>
				</a>
				<?php if ( $p->uses_relay() ) : ?>
					<p class="description"><?php esc_html_e( 'One click, no developer account needed. Your backups go directly from this site to your account; BeezyCode only helps with the sign-in and never sees your files.', 'beezy-backup' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
			<span class="bzb-test-result" aria-live="polite"></span>
		</div>
		<?php
	}

	public static function save_settings() {
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'beezy-backup' ) );
		}
		check_admin_referer( 'beezy_backup_save_settings' );
		$in = isset( $_POST['bzb'] ) && is_array( $_POST['bzb'] ) ? map_deep( wp_unslash( $_POST['bzb'] ), 'sanitize_textarea_field' ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by map_deep().
		Settings::update( Settings::sanitize( $in ) );

		// Credentials (passwords, secret keys) may contain any printable character, so they are cleaned
		// with clean_secret() here and then sanitized per field type in sanitize_storage().
		$storage = isset( $_POST['beezy_backup_storage'] ) && is_array( $_POST['beezy_backup_storage'] ) ? map_deep( wp_unslash( $_POST['beezy_backup_storage'] ), array( __CLASS__, 'clean_secret' ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by map_deep( clean_secret ).
		foreach ( Storage_Registry::providers() as $id => $class ) {
			if ( isset( $storage[ $id ] ) && is_array( $storage[ $id ] ) ) {
				Settings::update_storage( $id, self::sanitize_storage( $id, $storage[ $id ] ) );
			}
		}
		Storage_Registry::flush();
		Scheduler::reschedule();
		wp_safe_redirect( self::url( 'settings', array( 'beezy_backup_saved' => 1 ) ) );
		exit;
	}

	/**
	 * Sanitize a credential value: valid UTF-8, no control characters except
	 * line breaks and tabs (private keys span several lines). Other characters
	 * are kept because they can be part of a password or secret key.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function clean_secret( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = wp_check_invalid_utf8( (string) $value, true );
		return (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value );
	}

	/**
	 * Sanitize posted provider fields; empty password fields keep the saved value.
	 */
	public static function sanitize_storage( $id, array $values ) {
		$class = Storage_Registry::providers()[ $id ];
		$saved = Settings::storage( $id );
		$out   = array();
		foreach ( $class::fields() as $key => $f ) {
			if ( ! array_key_exists( $key, $values ) ) {
				continue;
			}
			$v = self::clean_secret( $values[ $key ] );
			if ( 'password' === $f['type'] ) {
				if ( '' === $v ) {
					continue;
				}
				$out[ $key ] = trim( $v );
			} elseif ( 'textarea' === $f['type'] ) {
				$out[ $key ] = sanitize_textarea_field( $v );
			} elseif ( 'checkbox' === $f['type'] ) {
				$out[ $key ] = $v ? 1 : 0;
			} elseif ( 'number' === $f['type'] ) {
				$out[ $key ] = '' === $v ? '' : absint( $v );
			} elseif ( 'select' === $f['type'] ) {
				$out[ $key ] = isset( $f['options'][ $v ] ) ? $v : '';
			} else {
				$out[ $key ] = sanitize_text_field( $v );
			}
		}
		// Changing OAuth app credentials invalidates the connection.
		if ( isset( $out['client_id'] ) && ( $saved['client_id'] ?? '' ) !== $out['client_id'] && ! empty( $saved['refresh_token'] ) ) {
			$out['refresh_token'] = '';
			$out['access_token']  = '';
		}
		return $out;
	}

	public static function oauth_callback() {
		// phpcs:disable WordPress.Security.NonceVerification -- OAuth state is verified in handle_callback().
		if ( ! isset( $_GET['page'] ) || self::SLUG !== sanitize_key( wp_unslash( $_GET['page'] ) ) || ! current_user_can( self::cap() ) ) {
			return;
		}
		if ( isset( $_GET['beezy_backup_connect'] ) ) {
			$id = sanitize_key( wp_unslash( $_GET['beezy_backup_connect'] ) );
			check_admin_referer( 'beezy_backup_connect_' . $id );
			$p = Storage_Registry::get( $id );
			if ( $p && $p->uses_oauth() ) {
				wp_redirect( $p->auth_url() ); // phpcs:ignore -- external OAuth provider.
				exit;
			}
		}
		if ( ! isset( $_GET['beezy_backup_oauth'] ) ) {
			return;
		}
		$id = sanitize_key( wp_unslash( $_GET['beezy_backup_oauth'] ) );
		$p  = Storage_Registry::get( $id );
		if ( ! $p || ! $p->uses_oauth() ) {
			return;
		}
		$args = array();
		try {
			if ( isset( $_GET['error'] ) || isset( $_GET['beezy_backup_relay_error'] ) ) {
				throw new \RuntimeException( esc_html( sanitize_text_field( wp_unslash( $_GET['beezy_backup_relay_error'] ?? $_GET['error_description'] ?? $_GET['error'] ) ) ) );
			}
			$state = sanitize_text_field( wp_unslash( $_GET['state'] ?? '' ) );
			if ( isset( $_GET['beezy_backup_relay_code'] ) ) {
				$p->handle_relay_callback( sanitize_text_field( wp_unslash( $_GET['beezy_backup_relay_code'] ) ), $state );
			} else {
				$p->handle_callback( sanitize_text_field( wp_unslash( $_GET['code'] ?? '' ) ), $state );
			}
			$args['beezy_backup_msg'] = sprintf( /* translators: %s: value */ __( 'Connected to %s.', 'beezy-backup' ), $p::label() );
			$remotes = (array) Settings::get( 'remotes' );
			if ( ! in_array( $id, $remotes, true ) ) {
				$remotes[] = $id;
				Settings::update( array( 'remotes' => $remotes ) );
			}
		} catch ( \Throwable $e ) {
			$args['beezy_backup_msg'] = $e->getMessage();
			$args['beezy_backup_err'] = 1;
		}
		// phpcs:enable
		wp_safe_redirect( self::url( 'settings', $args ) );
		exit;
	}

	/* ------------------------------- Tools ------------------------------ */

	private static function tab_tools() {
		$logs = glob( Paths::backup_dir() . '/log.*.txt' );
		usort(
			$logs,
			static function ( $a, $b ) {
				return filemtime( $b ) <=> filemtime( $a );
			}
		);
		$logs = array_slice( (array) $logs, 0, 25 );
		?>
		<div class="bzb-card">
			<h2><?php esc_html_e( 'Recent logs', 'beezy-backup' ); ?></h2>
			<?php if ( ! $logs ) : ?>
				<p class="bzb-empty"><?php esc_html_e( 'No logs yet.', 'beezy-backup' ); ?></p>
			<?php else : ?>
				<table class="widefat striped"><tbody>
				<?php foreach ( $logs as $log ) : ?>
					<?php
					$nonce = substr( basename( $log ), 4, 12 );
					$job   = Job::load( $nonce );
					?>
					<tr>
						<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), filemtime( $log ) ) ); ?></td>
						<td><?php echo esc_html( $job ? ucfirst( $job->type ) : '' ); ?></td>
						<td><?php echo esc_html( $job ? $job->status : '' ); ?></td>
						<td><code><?php echo esc_html( $nonce ); ?></code></td>
						<td><button type="button" class="button" data-bzb-log="<?php echo esc_attr( $nonce ); ?>"><?php esc_html_e( 'View', 'beezy-backup' ); ?></button></td>
					</tr>
				<?php endforeach; ?>
				</tbody></table>
			<?php endif; ?>
		</div>
		<div class="bzb-card">
			<h2><?php esc_html_e( 'System information', 'beezy-backup' ); ?></h2>
			<table class="widefat striped bzb-sysinfo"><tbody>
				<?php foreach ( self::sysinfo() as $k => $v ) : ?>
					<tr><th><?php echo esc_html( $k ); ?></th><td><?php echo esc_html( $v ); ?></td></tr>
				<?php endforeach; ?>
			</tbody></table>
		</div>
		<?php
		self::dialogs();
	}

	public static function sysinfo() {
		global $wpdb;
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( Paths::backup_dir() ) : false; // phpcs:ignore
		return array(
			'Beezy Backup'        => BEEZY_BACKUP_VERSION . ( Plugin::is_pro() ? ' + Pro' : '' ),
			'WordPress'           => get_bloginfo( 'version' ) . ( is_multisite() ? ' (Multisite)' : '' ),
			'PHP'                 => PHP_VERSION,
			'Database'            => $wpdb->db_server_info(),
			'Memory limit'        => ini_get( 'memory_limit' ),
			'Max execution time'  => ini_get( 'max_execution_time' ) . 's',
			'ZipArchive'          => class_exists( 'ZipArchive' ) ? 'yes' : 'no',
			'zlib'                => function_exists( 'gzopen' ) ? 'yes' : 'no',
			'FTP extension'       => function_exists( 'ftp_connect' ) ? 'yes' : 'no',
			'WP-Cron'             => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'disabled (use a real cron)' : 'enabled',
			'Backup folder'       => Paths::backup_dir(),
			'Free disk space'     => false !== $free ? size_format( $free ) : 'unknown',
		);
	}

	private static function tab_pro() {
		$rows = array(
			array( __( 'Scheduled backups (hourly – monthly) & restore', 'beezy-backup' ), true, true ),
			array( __( 'Migration with automatic URL & prefix replacement', 'beezy-backup' ), true, true ),
			array( __( 'Google Drive, Dropbox, S3-compatible (B2, R2, Wasabi…), FTP, email', 'beezy-backup' ), true, true ),
			array( __( 'Safe database restore (temporary tables + atomic swap)', 'beezy-backup' ), true, true ),
			array( __( 'OneDrive, SFTP/SCP, WebDAV, pCloud, Azure, Google Cloud Storage', 'beezy-backup' ), false, true ),
			array( __( 'Several destinations at once', 'beezy-backup' ), true, true ),
			array( __( 'Automatic backup before plugin / theme / core updates', 'beezy-backup' ), false, true ),
			array( __( 'Incremental file backups', 'beezy-backup' ), false, true ),
			array( __( 'Backups at a set time (e.g. 03:00)', 'beezy-backup' ), false, true ),
			array( __( 'Database encryption (AES-256)', 'beezy-backup' ), false, true ),
			array( __( 'Direct site-to-site migration', 'beezy-backup' ), false, true ),
			array( __( 'Non-WordPress tables and extra folders', 'beezy-backup' ), false, true ),
			array( __( 'Multisite networks', 'beezy-backup' ), true, true ),
			array( __( 'WP-CLI commands', 'beezy-backup' ), false, true ),
			array( __( 'Advanced retention rules & SHA-256 checksums in reports', 'beezy-backup' ), false, true ),
			array( __( 'Priority support', 'beezy-backup' ), false, true ),
		);
		?>
		<div class="bzb-card bzb-pro">
			<h2><?php esc_html_e( 'Beezy Backup Pro', 'beezy-backup' ); ?></h2>
			<p><?php esc_html_e( 'Everything in the free version, plus the tools agencies and stores rely on.', 'beezy-backup' ); ?></p>
			<table class="widefat striped bzb-compare">
				<thead><tr><th></th><th><?php esc_html_e( 'Free', 'beezy-backup' ); ?></th><th>Pro</th></tr></thead>
				<tbody>
				<?php foreach ( $rows as $r ) : ?>
					<tr><td><?php echo esc_html( $r[0] ); ?></td><td><?php echo $r[1] ? '✓' : '—'; ?></td><td>✓</td></tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p><a class="button button-primary button-hero" href="<?php echo esc_url( Plugin::pro_url( 'pro-tab' ) ); ?>" target="_blank"><?php esc_html_e( 'See plans on beezycode.com', 'beezy-backup' ); ?></a></p>
		</div>
		<?php
	}
}
