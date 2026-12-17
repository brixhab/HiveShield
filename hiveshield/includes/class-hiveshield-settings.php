<?php
/**
 * Plugin settings.
 *
 * @package HiveShield
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings storage and settings page.
 */
class HiveShield_Settings {

	const OPTION = 'hiveshield_settings';
	const GROUP  = 'hiveshield_settings_group';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_filter(
			'option_page_capability_' . self::GROUP,
			function () {
				return HiveShield_Admin::cap();
			}
		);
	}

	/**
	 * Registers the setting.
	 */
	public static function register() {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);
	}

	/**
	 * Default values. Messages are empty here and translated lazily.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'notify_enabled'               => 1,
			'notify_emails'                => '',
			'notify_mode'                  => 'instant',
			'suppress_native_email'        => 1,
			'report_threshold'             => 0,
			'phone_meta_key'               => '',
			'block_username'               => 0,
			'block_disposable'             => 0,
			'block_on_delete_with_reports' => 0,
			'login_message'                => '',
			'register_message'             => '',
			'delete_data'                  => 0,
		);
	}

	/**
	 * Default message text.
	 *
	 * @param string $key Message key.
	 * @return string
	 */
	public static function default_message( $key ) {
		if ( 'login_message' === $key ) {
			return __( 'Your account has been suspended. If you think this is a mistake, please contact the site administrator.', 'hiveshield' );
		}

		if ( 'register_message' === $key ) {
			return __( 'Registration is not available for these details. Please contact the site administrator.', 'hiveshield' );
		}

		return '';
	}

	/**
	 * Gets one setting, or all of them.
	 *
	 * @param string|null $key Setting key.
	 * @return mixed
	 */
	public static function get( $key = null ) {
		$saved = get_option( self::OPTION, array() );
		$opts  = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );

		if ( null === $key ) {
			return $opts;
		}

		if ( ! array_key_exists( $key, $opts ) ) {
			return null;
		}

		if ( in_array( $key, array( 'login_message', 'register_message' ), true ) && '' === trim( (string) $opts[ $key ] ) ) {
			return self::default_message( $key );
		}

		return $opts[ $key ];
	}

	/**
	 * Sanitizes submitted settings.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$out   = array();

		$checkboxes = array(
			'notify_enabled',
			'suppress_native_email',
			'block_username',
			'block_disposable',
			'block_on_delete_with_reports',
			'delete_data',
		);

		foreach ( $checkboxes as $key ) {
			$out[ $key ] = empty( $input[ $key ] ) ? 0 : 1;
		}

		$emails = array();

		if ( ! empty( $input['notify_emails'] ) ) {
			foreach ( explode( ',', (string) $input['notify_emails'] ) as $email ) {
				$email = sanitize_email( trim( $email ) );

				if ( $email && is_email( $email ) ) {
					$emails[] = $email;
				}
			}
		}

		$out['notify_emails'] = implode( ', ', array_unique( $emails ) );

		$mode               = isset( $input['notify_mode'] ) ? sanitize_key( $input['notify_mode'] ) : 'instant';
		$out['notify_mode'] = in_array( $mode, array( 'instant', 'digest' ), true ) ? $mode : 'instant';

		$out['report_threshold'] = min( 100, absint( isset( $input['report_threshold'] ) ? $input['report_threshold'] : 0 ) );
		$out['phone_meta_key']   = preg_replace( '/[^A-Za-z0-9_\-]/', '', isset( $input['phone_meta_key'] ) ? (string) $input['phone_meta_key'] : '' );
		$out['login_message']    = sanitize_textarea_field( isset( $input['login_message'] ) ? (string) $input['login_message'] : '' );
		$out['register_message'] = sanitize_textarea_field( isset( $input['register_message'] ) ? (string) $input['register_message'] : '' );

		return $out;
	}

	/**
	 * Gets the notification recipients.
	 *
	 * @return array
	 */
	public static function get_recipients() {
		$list = array();

		foreach ( explode( ',', (string) self::get( 'notify_emails' ) ) as $email ) {
			$email = trim( $email );

			if ( is_email( $email ) ) {
				$list[] = $email;
			}
		}

		if ( ! $list ) {
			$list[] = get_option( 'admin_email' );
		}

		return $list;
	}

	/**
	 * Renders the settings page.
	 */
	public static function render_page() {
		if ( ! current_user_can( HiveShield_Admin::cap() ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'hiveshield' ), 403 );
		}

		$o    = self::get();
		$name = self::OPTION;
		?>
		<div class="wrap hiveshield-wrap">
			<h1><?php esc_html_e( 'HiveShield settings', 'hiveshield' ); ?></h1>
			<?php settings_errors(); ?>
			<form method="post" action="options.php">
				<?php settings_fields( self::GROUP ); ?>

				<h2><?php esc_html_e( 'Report notifications', 'hiveshield' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Alerts', 'hiveshield' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[notify_enabled]" value="1" <?php checked( $o['notify_enabled'], 1 ); ?>> <?php esc_html_e( 'Email me when a listing is reported', 'hiveshield' ); ?></label><br>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[suppress_native_email]" value="1" <?php checked( $o['suppress_native_email'], 1 ); ?>> <?php esc_html_e( 'Replace the default HivePress report email with the HiveShield alert (avoids duplicates)', 'hiveshield' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="hs-emails"><?php esc_html_e( 'Recipients', 'hiveshield' ); ?></label></th>
						<td>
							<input type="text" id="hs-emails" class="regular-text" name="<?php echo esc_attr( $name ); ?>[notify_emails]" value="<?php echo esc_attr( $o['notify_emails'] ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>">
							<p class="description"><?php esc_html_e( 'Comma-separated. Leave empty to use the site admin email.', 'hiveshield' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="hs-mode"><?php esc_html_e( 'Delivery', 'hiveshield' ); ?></label></th>
						<td>
							<select id="hs-mode" name="<?php echo esc_attr( $name ); ?>[notify_mode]">
								<option value="instant" <?php selected( $o['notify_mode'], 'instant' ); ?>><?php esc_html_e( 'Instant (one email per report)', 'hiveshield' ); ?></option>
								<option value="digest" <?php selected( $o['notify_mode'], 'digest' ); ?>><?php esc_html_e( 'Daily digest', 'hiveshield' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="hs-threshold"><?php esc_html_e( 'Auto-hide threshold', 'hiveshield' ); ?></label></th>
						<td>
							<input type="number" id="hs-threshold" min="0" max="100" class="small-text" name="<?php echo esc_attr( $name ); ?>[report_threshold]" value="<?php echo esc_attr( $o['report_threshold'] ); ?>">
							<p class="description"><?php esc_html_e( 'Hide a listing automatically once this many different users have reported it. 0 turns this off. Dismissing the reports restores the listing.', 'hiveshield' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Blocking rules', 'hiveshield' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="hs-phone"><?php esc_html_e( 'Phone number meta key', 'hiveshield' ); ?></label></th>
						<td>
							<input type="text" id="hs-phone" class="regular-text" name="<?php echo esc_attr( $name ); ?>[phone_meta_key]" value="<?php echo esc_attr( $o['phone_meta_key'] ); ?>">
							<p class="description"><?php esc_html_e( 'Optional. The user meta key where your site stores phone numbers. When set, phone numbers are added to the blocklist too and checked whenever they are saved.', 'hiveshield' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Extra checks', 'hiveshield' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[block_username]" value="1" <?php checked( $o['block_username'], 1 ); ?>> <?php esc_html_e( 'Also refuse blocked usernames (can affect innocent people who pick a freed-up username)', 'hiveshield' ); ?></label><br>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[block_disposable]" value="1" <?php checked( $o['block_disposable'], 1 ); ?>> <?php esc_html_e( 'Refuse registration with disposable email domains', 'hiveshield' ); ?></label><br>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[block_on_delete_with_reports]" value="1" <?php checked( $o['block_on_delete_with_reports'], 1 ); ?>> <?php esc_html_e( 'Add a user to the blocklist if their account is deleted while spam reports against them are still pending', 'hiveshield' ); ?></label>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Messages', 'hiveshield' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="hs-login-msg"><?php esc_html_e( 'Blocked login message', 'hiveshield' ); ?></label></th>
						<td><textarea id="hs-login-msg" class="large-text" rows="2" name="<?php echo esc_attr( $name ); ?>[login_message]" placeholder="<?php echo esc_attr( self::default_message( 'login_message' ) ); ?>"><?php echo esc_textarea( $o['login_message'] ); ?></textarea></td>
					</tr>
					<tr>
						<th scope="row"><label for="hs-reg-msg"><?php esc_html_e( 'Blocked registration message', 'hiveshield' ); ?></label></th>
						<td><textarea id="hs-reg-msg" class="large-text" rows="2" name="<?php echo esc_attr( $name ); ?>[register_message]" placeholder="<?php echo esc_attr( self::default_message( 'register_message' ) ); ?>"><?php echo esc_textarea( $o['register_message'] ); ?></textarea></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Uninstall', 'hiveshield' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Data', 'hiveshield' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[delete_data]" value="1" <?php checked( $o['delete_data'], 1 ); ?>> <?php esc_html_e( 'Delete the blocklist, reports and log when the plugin is deleted (blocked people will no longer be blocked)', 'hiveshield' ); ?></label>
						</td>
					</tr>
				</table>

				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
