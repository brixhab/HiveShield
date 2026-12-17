<?php
/**
 * Plugin Name:       HiveShield
 * Plugin URI:        https://github.com/brixhab/HiveShield
 * Description:       Moderation for HivePress classified sites: block vendors and users from the admin, keep them blocked even if they delete their account, and get alerted about spam-reported listings.
 * Version:           0.1.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Brixhab
 * Author URI:        https://brixhab.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       hiveshield
 * Domain Path:       /languages
 *
 * @package HiveShield
 */

defined( 'ABSPATH' ) || exit;

define( 'HIVESHIELD_VERSION', '0.1.0' );
define( 'HIVESHIELD_FILE', __FILE__ );
define( 'HIVESHIELD_PATH', plugin_dir_path( __FILE__ ) );
define( 'HIVESHIELD_URL', plugin_dir_url( __FILE__ ) );
define( 'HIVESHIELD_MIN_PHP', '7.4' );

// Soft-fail on old PHP versions (kept free of newer syntax on purpose).
if ( version_compare( PHP_VERSION, HIVESHIELD_MIN_PHP, '<' ) ) {
	add_action(
		'admin_notices',
		function () {
			echo '<div class="notice notice-error"><p>';
			echo esc_html(
				sprintf(
					/* translators: 1: required PHP version, 2: current PHP version. */
					'HiveShield requires PHP %1$s or higher. You are running PHP %2$s, so the plugin is inactive.',
					HIVESHIELD_MIN_PHP,
					PHP_VERSION
				)
			);
			echo '</p></div>';
		}
	);
	return;
}

require_once HIVESHIELD_PATH . 'includes/class-hiveshield-activator.php';

register_activation_hook( __FILE__, array( 'HiveShield_Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'HiveShield_Activator', 'deactivate' ) );

/**
 * Main plugin class.
 */
final class HiveShield {

	/**
	 * Singleton instance.
	 *
	 * @var HiveShield|null
	 */
	private static $instance = null;

	/**
	 * Gets the instance.
	 *
	 * @return HiveShield
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_action( 'init', array( $this, 'load_textdomain' ), 0 );
		add_action( 'plugins_loaded', array( $this, 'boot' ), 20 );
	}

	/**
	 * Loads translations.
	 */
	public function load_textdomain() {
		load_plugin_textdomain( 'hiveshield', false, dirname( plugin_basename( HIVESHIELD_FILE ) ) . '/languages' );
	}

	/**
	 * Boots the plugin once HivePress is available.
	 */
	public function boot() {
		if ( ! function_exists( 'hivepress' ) ) {
			add_action( 'admin_notices', array( $this, 'missing_hivepress_notice' ) );
			return;
		}

		$files = array(
			'settings',
			'blocklist',
			'blocker',
			'reports',
			'notifier',
			'auth-guard',
			'admin',
		);

		foreach ( $files as $file ) {
			require_once HIVESHIELD_PATH . 'includes/class-hiveshield-' . $file . '.php';
		}

		HiveShield_Activator::maybe_upgrade();

		HiveShield_Settings::init();
		HiveShield_Blocker::init();
		HiveShield_Reports::init();
		HiveShield_Notifier::init();
		HiveShield_Auth_Guard::init();
		HiveShield_Admin::init();
	}

	/**
	 * Admin notice shown when HivePress is not active.
	 */
	public function missing_hivepress_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		echo '<div class="notice notice-warning"><p>';
		echo esc_html__( 'HiveShield needs HivePress to be installed and active. The plugin stays inactive until then.', 'hiveshield' );
		echo '</p></div>';
	}
}

HiveShield::instance();
