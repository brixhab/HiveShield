<?php
/**
 * Activation, deactivation and database setup.
 *
 * @package HiveShield
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handles plugin lifecycle.
 */
class HiveShield_Activator {

	const DB_VERSION = '1';

	/**
	 * Runs on activation.
	 */
	public static function activate() {
		if ( version_compare( PHP_VERSION, HIVESHIELD_MIN_PHP, '<' ) ) {
			deactivate_plugins( plugin_basename( HIVESHIELD_FILE ) );
			wp_die(
				esc_html(
					sprintf(
						/* translators: %s: PHP version. */
						__( 'HiveShield requires PHP %s or higher.', 'hiveshield' ),
						HIVESHIELD_MIN_PHP
					)
				),
				esc_html__( 'Plugin activation error', 'hiveshield' ),
				array( 'back_link' => true )
			);
		}

		self::install();
	}

	/**
	 * Runs on deactivation. Data is kept.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( 'hiveshield_daily' );
	}

	/**
	 * Re-runs the installer if the stored database version is outdated.
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'hiveshield_db_version' ) !== self::DB_VERSION || ! wp_next_scheduled( 'hiveshield_daily' ) ) {
			self::install();
		}
	}

	/**
	 * Creates tables, secret salt and the daily cron event.
	 */
	public static function install() {
		self::create_tables();

		if ( ! get_option( 'hiveshield_salt' ) ) {
			add_option( 'hiveshield_salt', wp_generate_password( 64, true, true ), '', 'no' );
		}

		if ( ! wp_next_scheduled( 'hiveshield_daily' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'hiveshield_daily' );
		}

		update_option( 'hiveshield_db_version', self::DB_VERSION );
	}

	/**
	 * Creates the custom tables.
	 */
	private static function create_tables() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$p       = $wpdb->prefix . 'hiveshield_';

		dbDelta(
			"CREATE TABLE {$p}blocks (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  label varchar(191) NOT NULL DEFAULT '',
  reason text NULL,
  block_type varchar(10) NOT NULL DEFAULT 'permanent',
  source varchar(20) NOT NULL DEFAULT 'admin',
  status varchar(10) NOT NULL DEFAULT 'active',
  expires_at datetime NULL DEFAULT NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  lifted_by bigint(20) unsigned NOT NULL DEFAULT 0,
  lifted_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY user_id (user_id),
  KEY status (status)
) $charset;"
		);

		dbDelta(
			"CREATE TABLE {$p}identifiers (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  block_id bigint(20) unsigned NOT NULL,
  id_type varchar(20) NOT NULL,
  id_hash char(64) NOT NULL,
  PRIMARY KEY  (id),
  KEY lookup (id_type,id_hash),
  KEY block_id (block_id)
) $charset;"
		);

		dbDelta(
			"CREATE TABLE {$p}reports (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  listing_id bigint(20) unsigned NOT NULL,
  vendor_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  reporter_id bigint(20) unsigned NOT NULL DEFAULT 0,
  details text NULL,
  status varchar(12) NOT NULL DEFAULT 'pending',
  created_at datetime NOT NULL,
  handled_by bigint(20) unsigned NOT NULL DEFAULT 0,
  handled_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY listing_id (listing_id),
  KEY vendor_user_id (vendor_user_id),
  KEY status (status)
) $charset;"
		);

		dbDelta(
			"CREATE TABLE {$p}log (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  action varchar(40) NOT NULL,
  actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
  target_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  target_label varchar(191) NOT NULL DEFAULT '',
  listing_id bigint(20) unsigned NOT NULL DEFAULT 0,
  details text NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY created_at (created_at)
) $charset;"
		);
	}
}
