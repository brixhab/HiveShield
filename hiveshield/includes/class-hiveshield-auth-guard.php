<?php
/**
 * Enforces blocks on login, registration and active sessions.
 *
 * @package HiveShield
 */

defined( 'ABSPATH' ) || exit;

/**
 * Login / registration guard.
 */
class HiveShield_Auth_Guard {

	/**
	 * Hooks.
	 */
	public static function init() {
		// Active sessions.
		add_action( 'init', array( __CLASS__, 'enforce_logged_in' ), 1 );
		add_action( 'wp_login', array( __CLASS__, 'on_wp_login' ), 1, 2 );
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'rest_guard' ), 99 );
		add_filter( 'wp_authenticate_application_password_errors', array( __CLASS__, 'app_password_guard' ), 10, 2 );
		add_action( 'wp_footer', array( __CLASS__, 'render_notice' ) );

		// Login.
		add_filter( 'authenticate', array( __CLASS__, 'filter_authenticate' ), 100 );
		add_filter( 'hivepress/v1/forms/user_login/errors', array( __CLASS__, 'hp_login_errors' ), 10, 2 );

		// Registration.
		add_filter( 'hivepress/v1/forms/user_register/errors', array( __CLASS__, 'hp_register_errors' ), 10, 2 );
		add_filter( 'registration_errors', array( __CLASS__, 'core_registration_errors' ), 10, 3 );
		add_action( 'user_register', array( __CLASS__, 'on_user_register' ), 99 );
		add_action( 'added_user_meta', array( __CLASS__, 'on_user_meta' ), 10, 4 );
		add_action( 'updated_user_meta', array( __CLASS__, 'on_user_meta' ), 10, 4 );
	}

	/**
	 * Message for blocked logins.
	 *
	 * @return string
	 */
	private static function login_message() {
		return (string) HiveShield_Settings::get( 'login_message' );
	}

	/**
	 * Message for blocked registrations.
	 *
	 * @return string
	 */
	private static function register_message() {
		return (string) HiveShield_Settings::get( 'register_message' );
	}

	/**
	 * Whether this looks like a REST request (REST_REQUEST is not defined yet at init).
	 *
	 * @return bool
	 */
	private static function is_rest_like() {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return true;
		}

		$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

		return false !== strpos( $uri, '/wp-json/' ) || isset( $_GET['rest_route'] ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	/**
	 * Logs out a blocked user who still has a session.
	 */
	public static function enforce_logged_in() {
		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || ! is_user_logged_in() ) {
			return;
		}

		if ( ! HiveShield_Blocker::is_user_blocked( get_current_user_id() ) ) {
			return;
		}

		wp_logout();

		if ( wp_doing_ajax() || self::is_rest_like() ) {
			return;
		}

		wp_safe_redirect( add_query_arg( 'hiveshield_notice', 'blocked', home_url( '/' ) ) );
		exit;
	}

	/**
	 * Catches logins that bypass the authenticate filter (e.g. social login).
	 *
	 * @param string  $user_login Username.
	 * @param WP_User $user       User.
	 */
	public static function on_wp_login( $user_login, $user ) {
		if ( ! $user instanceof WP_User ) {
			return;
		}

		if ( HiveShield_Blocker::find_block_for_user( $user ) ) {
			HiveShield_Blocker::destroy_sessions( $user->ID );
			wp_clear_auth_cookie();
			wp_set_current_user( 0 );
		}
	}

	/**
	 * Blocks REST requests of blocked users.
	 *
	 * @param mixed $result Existing result.
	 * @return mixed
	 */
	public static function rest_guard( $result ) {
		if ( is_wp_error( $result ) || ! is_user_logged_in() ) {
			return $result;
		}

		if ( HiveShield_Blocker::is_user_blocked( get_current_user_id() ) ) {
			return new WP_Error( 'hiveshield_blocked', self::login_message(), array( 'status' => 403 ) );
		}

		return $result;
	}

	/**
	 * Blocks application password logins of blocked users.
	 *
	 * @param WP_Error $error Errors.
	 * @param WP_User  $user  User.
	 * @return WP_Error
	 */
	public static function app_password_guard( $error, $user ) {
		if ( $error instanceof WP_Error && $user instanceof WP_User && HiveShield_Blocker::find_block_for_user( $user ) ) {
			$error->add( 'hiveshield_blocked', self::login_message() );
		}

		return $error;
	}

	/**
	 * Core login check (runs after the password was verified).
	 *
	 * @param WP_User|WP_Error|null $user User.
	 * @return WP_User|WP_Error|null
	 */
	public static function filter_authenticate( $user ) {
		if ( $user instanceof WP_User && HiveShield_Blocker::find_block_for_user( $user ) ) {
			return new WP_Error( 'hiveshield_blocked', esc_html( self::login_message() ) );
		}

		return $user;
	}

	/**
	 * Shows a clear message on the HivePress login form.
	 *
	 * HivePress checks the password itself and ignores failures of wp_signon(),
	 * so the message has to be added during form validation.
	 *
	 * @param array  $errors Form errors.
	 * @param object $form   HivePress form.
	 * @return array
	 */
	public static function hp_login_errors( $errors, $form ) {
		if ( ! is_array( $errors ) || $errors || ! is_object( $form ) || ! is_callable( array( $form, 'get_value' ) ) ) {
			return $errors;
		}

		$login    = trim( (string) $form->get_value( 'username_or_email' ) );
		$password = (string) $form->get_value( 'password' );

		if ( '' === $login || '' === $password ) {
			return $errors;
		}

		$user = is_email( $login ) ? get_user_by( 'email', $login ) : get_user_by( 'login', $login );

		// Only reveal the block to someone who knows the password.
		if ( ! $user || ! wp_check_password( $password, $user->user_pass, $user->ID ) ) {
			return $errors;
		}

		if ( HiveShield_Blocker::find_block_for_user( $user ) ) {
			$errors[] = self::login_message();
		}

		return $errors;
	}

	/**
	 * Refuses registration on the HivePress form.
	 *
	 * @param array  $errors Form errors.
	 * @param object $form   HivePress form.
	 * @return array
	 */
	public static function hp_register_errors( $errors, $form ) {
		if ( ! is_array( $errors ) || ! is_object( $form ) || ! is_callable( array( $form, 'get_value' ) ) ) {
			return $errors;
		}

		$ids   = array();
		$email = $form->get_value( 'email' );

		if ( is_scalar( $email ) && '' !== (string) $email ) {
			$ids['email'] = (string) $email;
		}

		$username = $form->get_value( 'username' );

		if ( is_scalar( $username ) && '' !== (string) $username ) {
			$ids['username'] = (string) $username;
		}

		$phone_key = HiveShield_Settings::get( 'phone_meta_key' );

		if ( $phone_key ) {
			$phone = $form->get_value( $phone_key );

			if ( is_scalar( $phone ) && '' !== (string) $phone ) {
				$ids['phone'] = (string) $phone;
			}
		}

		if ( ! $ids ) {
			return $errors;
		}

		if ( HiveShield_Blocker::match( $ids ) ) {
			HiveShield_Blocklist::log(
				'registration_refused',
				array(
					'actor_id'     => 0,
					'target_label' => isset( $ids['email'] ) ? HiveShield_Blocklist::mask_email( $ids['email'] ) : '',
					'details'      => __( 'HivePress registration form.', 'hiveshield' ),
				)
			);

			$errors[] = self::register_message();
		} elseif ( isset( $ids['email'] ) && self::is_disposable( $ids['email'] ) ) {
			$errors[] = __( 'Please use a permanent email address.', 'hiveshield' );
		}

		return $errors;
	}

	/**
	 * Refuses registration on the core WordPress form.
	 *
	 * @param WP_Error $errors     Errors.
	 * @param string   $login      Sanitized username.
	 * @param string   $user_email Email.
	 * @return WP_Error
	 */
	public static function core_registration_errors( $errors, $login, $user_email ) {
		if ( ! $errors instanceof WP_Error ) {
			return $errors;
		}

		if ( HiveShield_Blocker::match(
			array(
				'email'    => $user_email,
				'username' => $login,
			)
		) ) {
			HiveShield_Blocklist::log(
				'registration_refused',
				array(
					'actor_id'     => 0,
					'target_label' => HiveShield_Blocklist::mask_email( $user_email ),
					'details'      => __( 'WordPress registration form.', 'hiveshield' ),
				)
			);

			$errors->add( 'hiveshield_blocked', esc_html( self::register_message() ) );
		} elseif ( self::is_disposable( $user_email ) ) {
			$errors->add( 'hiveshield_disposable', esc_html__( 'Please use a permanent email address.', 'hiveshield' ) );
		}

		return $errors;
	}

	/**
	 * Safety net: any account created from blocked details is flagged immediately,
	 * whatever route was used (social login, API, other plugins).
	 *
	 * @param int $user_id New user ID.
	 */
	public static function on_user_register( $user_id ) {
		if ( is_admin() && ! wp_doing_ajax() && current_user_can( 'create_users' ) ) {
			return;
		}

		$user = get_userdata( (int) $user_id );

		if ( ! $user ) {
			return;
		}

		$row = HiveShield_Blocker::match( HiveShield_Blocker::get_user_identifiers( $user ) );

		if ( $row ) {
			HiveShield_Blocker::flag_user( $user->ID, $row, 'registration' );
		}
	}

	/**
	 * Checks a phone number when it is saved to the configured meta key.
	 *
	 * @param int    $meta_id    Meta ID.
	 * @param int    $user_id    User ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Meta value.
	 */
	public static function on_user_meta( $meta_id, $user_id, $meta_key, $meta_value ) {
		$key = HiveShield_Settings::get( 'phone_meta_key' );

		if ( ! $key || $key !== $meta_key || ! is_scalar( $meta_value ) ) {
			return;
		}

		if ( HiveShield_Blocker::is_user_blocked( $user_id ) ) {
			return;
		}

		$row = HiveShield_Blocker::match( array( 'phone' => (string) $meta_value ) );

		if ( $row ) {
			HiveShield_Blocker::flag_user( (int) $user_id, $row, 'phone' );
		}
	}

	/**
	 * Whether an email uses a disposable domain (only when enabled in settings).
	 *
	 * @param string $email Email.
	 * @return bool
	 */
	public static function is_disposable( $email ) {
		if ( ! HiveShield_Settings::get( 'block_disposable' ) ) {
			return false;
		}

		$at = strrpos( (string) $email, '@' );

		if ( false === $at ) {
			return false;
		}

		$domain = strtolower( substr( (string) $email, $at + 1 ) );

		$list = array(
			'mailinator.com',
			'guerrillamail.com',
			'guerrillamail.net',
			'guerrillamail.org',
			'sharklasers.com',
			'grr.la',
			'10minutemail.com',
			'10minutemail.net',
			'temp-mail.org',
			'temp-mail.io',
			'tempmail.com',
			'tempmail.net',
			'tempmailo.com',
			'throwawaymail.com',
			'yopmail.com',
			'yopmail.net',
			'trashmail.com',
			'trashmail.net',
			'getnada.com',
			'nada.email',
			'maildrop.cc',
			'dispostable.com',
			'fakeinbox.com',
			'mailnesia.com',
			'mintemail.com',
			'mytemp.email',
			'tempail.com',
			'emailondeck.com',
			'moakt.com',
			'mohmal.com',
			'burnermail.io',
			'inboxkitten.com',
			'mailcatch.com',
			'spambox.us',
			'tempinbox.com',
			'discard.email',
			'dropmail.me',
			'anonbox.net',
			'fakemail.net',
			'emailfake.com',
			'1secmail.com',
			'1secmail.net',
			'1secmail.org',
			'harakirimail.com',
		);

		/**
		 * Filters the list of disposable email domains.
		 *
		 * @param array $list Domains.
		 */
		$list = (array) apply_filters( 'hiveshield_disposable_domains', $list );

		return in_array( $domain, $list, true );
	}

	/**
	 * Prints a notice after a blocked user was logged out.
	 */
	public static function render_notice() {
		if ( empty( $_GET['hiveshield_notice'] ) || 'blocked' !== sanitize_key( wp_unslash( $_GET['hiveshield_notice'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}

		echo '<div role="alert" style="position:fixed;left:0;right:0;bottom:0;z-index:99999;background:#7f1d1d;color:#fff;padding:12px 16px;text-align:center;font:14px/1.4 sans-serif;">';
		echo esc_html( self::login_message() );
		echo '</div>';
	}
}
