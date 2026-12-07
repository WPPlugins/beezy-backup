=== Beezy Backup ===
Contributors: beezycode
Tags: backup, restore, migrate, google drive, s3
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.7
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Scheduled backups to Google Drive, Dropbox, S3-compatible storage, FTP or email. Safe one-click restore and site migration.

== Description ==

Beezy Backup backs up your database and files on a schedule, sends them to the storage you choose, and restores or migrates your site in a few clicks.

= Backup =

* Database, plugins, themes, uploads and other wp-content files
* Manual, or every 1, 2, 4, 8, 12 hours, daily, weekly, fortnightly or monthly
* Separate schedules and retention for files and database
* Built for shared hosting: work is done in short, resumable steps, so large sites back up even with a low PHP time limit
* Large archives are split automatically

= Remote storage (free) =

Send each backup to one or several remote destinations. Every feature in this plugin works without a license or account.


* Google Drive (one-click "Connect with BeezyCode", or your own app)
* Dropbox (one-click, or your own app)
* Amazon S3 and **any S3-compatible service**: Backblaze B2, Cloudflare R2, Wasabi, DigitalOcean Spaces, MinIO…
* FTP / FTPS
* Email (small sites)

= Safe restore =

* Choose which components to restore
* The database is imported into temporary tables and switched in with one atomic operation only when the import fully succeeded. A failed restore never leaves you with a half-restored database.
* Replaced files are kept until the restore finishes and rolled back automatically on failure.
* WordPress Multisite: the whole network is backed up and restored by network administrators, including moves to a new domain or path.

= Migration =

Upload archives from another site and restore: URLs, paths and the table prefix are updated automatically, including inside serialized data.

= Beezy Backup Pro =

Beezy Backup Pro is a separate plugin, sold on beezycode.com. It adds OneDrive, SFTP/SCP, WebDAV, pCloud, Azure and Google Cloud Storage; automatic backups before updates; incremental backups; backups at a set time; database encryption; direct site-to-site migration; WP-CLI; priority support. [Learn more](https://beezycode.com/plugins/beezy-backup/).

== Installation ==

1. Install and activate the plugin.
2. Go to **Beezy Backup → Settings**, choose a remote storage and a schedule.
3. Click **Backup Now** on the Backup / Restore tab.

== Frequently Asked Questions ==

= Where are local backups stored? =

In `wp-content/beezy-backups-<random>`, protected by .htaccess and web.config, with a long random folder name for servers that ignore those files (such as nginx). Beezy Backup tests once a day whether the folder can be read from the web and shows a warning if it can.

To keep backups completely outside the public folder, add this to wp-config.php (the folder must be writable by PHP):

`define( 'BEEZY_BACKUP_STORAGE_DIR', '/home/you/beezy-backups' );`

Move any existing backups into the new folder, then click "Rescan local folder" on the Backup / Restore tab.

= How do I migrate a site? =

Install Beezy Backup on the new site, open Backup / Restore, click **Upload backup files**, select all archives of one backup, then click **Restore**.

= Are WordPress core files backed up? =

No. They can be reinstalled from wordpress.org at any time; your content, plugins, themes and uploads are included.

== External services ==

This plugin connects to third-party services only when you configure them as backup storage:

* BeezyCode connection service (beezycode.com) – only when you click "Connect … with BeezyCode" for Google Drive or Dropbox. It handles the sign-in with Google/Dropbox, hands your site its own access token once, and refreshes access tokens for your site. Your site's address is shown during sign-in; backup files never pass through BeezyCode. Not used if you enter your own app credentials. [Terms](https://beezycode.com/terms/), [Privacy](https://beezycode.com/privacy/)
* Google Drive (Google LLC) – archives are uploaded to your Drive. [Terms](https://policies.google.com/terms), [Privacy](https://policies.google.com/privacy)
* Dropbox (Dropbox, Inc.) – archives are uploaded to your Dropbox app folder. [Terms](https://www.dropbox.com/terms), [Privacy](https://www.dropbox.com/privacy)
* Amazon S3 (Amazon Web Services) or the S3-compatible provider you enter – archives are uploaded to your bucket. [AWS Terms](https://aws.amazon.com/service-terms/), [AWS Privacy](https://aws.amazon.com/privacy/)
* The FTP server or email address you enter.

Apart from the optional connection service above, no data is sent to BeezyCode.

== Screenshots ==

1. Backups on this site, with the next scheduled runs and the last successful backup.
2. A backup in progress. Work is done in short steps, so it finishes even on shared hosting.
3. Choose what to restore: database, plugins, themes, uploads or other files.
4. Schedules, retention and remote storage in Settings.

== Changelog ==

= 1.0.7 =
* Files and folders whose names contain line breaks or tabs are skipped (with a warning in the log), and the internal file list only accepts entries in the format the plugin writes.

= 1.0.6 =
* Every write to a backup file is checked, and each finished archive is verified before the backup is marked complete; a failed backup never triggers retention.
* Moving files during a restore never follows symbolic links.

= 1.0.5 =
* Database restore no longer runs statements from the backup file as they are: each table is re-created and every row is inserted through prepared statements, and anything Beezy Backup did not write stops the restore before the live site is touched.

= 1.0.4 =
* Several remote destinations per backup, and an hourly schedule.
* Each restore imports into temporary tables with its own random prefix and only removes those tables.
* All database queries use prepared statements, including table and column names.

= 1.0.3 =
* Fixed: 1.0.2 stored backups inside the plugin folder and blocked the plugin's own styles and scripts. Existing backups are moved to the backup folder automatically.
* The wp-config constant for a private backup folder is BEEZY_BACKUP_STORAGE_DIR.

= 1.0.2 =
* Multisite networks are backed up and restored in the free plugin.
* Backups can be stored outside the public folder (BEEZY_BACKUP_STORAGE_DIR), with a daily check that the backup folder is not readable from the web.
* Settings input is sanitized as soon as it is received.

= 1.0.1 =
* Developer hooks for add-ons: backup/restore steps, retention, exclusions, search & replace pairs.
* Fixed: a "translation loading was triggered too early" notice when another plugin reads cron intervals before init.

= 1.0.0 =
* First public release.

== Upgrade Notice ==

= 1.0.0 =
First public release.
