<?php
/**
 * Admin interface: menus, list-table actions, pages and request handlers.
 *
 * @package HiveShield
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI.
 */
class HiveShield_Admin {

	/**
	 * Capability required to moderate.
	 *
	 * @return string
	 */
	public static function cap() {
		return (string) apply_filters( 'hiveshield_capability', 'manage_options' );
	}

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 90 );

		if ( ! is_admin() ) {
			return;
		}

		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );

		// Users list and profile.
		add_filter( 'user_row_actions', array( __CLASS__, 'user_row_actions' ), 10, 2 );
		add_filter( 'bulk_actions-users', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-users', array( __CLASS__, 'handle_users_bulk' ), 10, 3 );
		add_filter( 'manage_users_columns', array( __CLASS__, 'user_columns' ) );
		add_filter( 'manage_users_custom_column', array( __CLASS__, 'user_column_content' ), 10, 3 );
		add_action( 'show_user_profile', array( __CLASS__, 'profile_section' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'profile_section' ) );

		// HivePress vendors list.
		add_filter( 'post_row_actions', array( __CLASS__, 'vendor_row_actions' ), 10, 2 );
		add_filter( 'bulk_actions-edit-hp_vendor', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-hp_vendor', array( __CLASS__, 'handle_vendors_bulk' ), 10, 3 );
		add_filter( 'manage_hp_vendor_posts_columns', array( __CLASS__, 'user_columns' ) );
		add_action( 'manage_hp_vendor_posts_custom_column', array( __CLASS__, 'vendor_column_content' ), 10, 2 );

		// Request handlers.
		add_action( 'admin_post_hiveshield_block_user', array( __CLASS__, 'handle_block_user' ) );
		add_action( 'admin_post_hiveshield_unblock', array( __CLASS__, 'handle_unblock' ) );
		add_action( 'admin_post_hiveshield_report_action', array( __CLASS__, 'handle_report_action' ) );
		add_action( 'admin_post_hiveshield_manual_block', array( __CLASS__, 'handle_manual_block' ) );
	}

	/**
	 * Stops the request if the current user may not moderate.
	 */
	private static function require_cap() {
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'hiveshield' ), 403 );
		}
	}

	/**
	 * Registers menus.
	 */
	public static function menu() {
		$cap     = self::cap();
		$pending = HiveShield_Reports::count_pending_listings();
		$bubble  = $pending > 0 ? ' <span class="awaiting-mod">' . (int) $pending . '</span>' : '';

		add_menu_page(
			__( 'HiveShield', 'hiveshield' ),
			__( 'HiveShield', 'hiveshield' ) . $bubble,
			$cap,
			'hiveshield-reports',
			array( __CLASS__, 'page_reports' ),
			'dashicons-shield',
			58
		);

		add_submenu_page( 'hiveshield-reports', __( 'Reports', 'hiveshield' ), __( 'Reports', 'hiveshield' ), $cap, 'hiveshield-reports', array( __CLASS__, 'page_reports' ) );
		add_submenu_page( 'hiveshield-reports', __( 'Blocklist', 'hiveshield' ), __( 'Blocklist', 'hiveshield' ), $cap, 'hiveshield-blocklist', array( __CLASS__, 'page_blocklist' ) );
		add_submenu_page( 'hiveshield-reports', __( 'Activity log', 'hiveshield' ), __( 'Activity log', 'hiveshield' ), $cap, 'hiveshield-log', array( __CLASS__, 'page_log' ) );
		add_submenu_page( 'hiveshield-reports', __( 'Settings', 'hiveshield' ), __( 'Settings', 'hiveshield' ), $cap, 'hiveshield-settings', array( 'HiveShield_Settings', 'render_page' ) );

		// Hidden page (no menu entry): the block form.
		add_submenu_page( 'options.php', __( 'Block account', 'hiveshield' ), __( 'Block account', 'hiveshield' ), $cap, 'hiveshield-block', array( __CLASS__, 'page_block' ) );
	}

	/**
	 * Loads assets where they are needed.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function enqueue( $hook ) {
		$screens = array( 'users.php', 'user-edit.php', 'profile.php', 'edit.php' );

		if ( false === strpos( (string) $hook, 'hiveshield' ) && ! in_array( $hook, $screens, true ) ) {
			return;
		}

		wp_enqueue_style( 'hiveshield-admin', HIVESHIELD_URL . 'assets/css/admin.css', array(), HIVESHIELD_VERSION );
		wp_enqueue_script( 'hiveshield-admin', HIVESHIELD_URL . 'assets/js/admin.js', array(), HIVESHIELD_VERSION, true );
	}

	/**
	 * Admin bar badge with the number of listings waiting for review.
	 *
	 * @param WP_Admin_Bar $bar Admin bar.
	 */
	public static function admin_bar( $bar ) {
		if ( ! current_user_can( self::cap() ) ) {
			return;
		}

		$count = HiveShield_Reports::count_pending_listings();

		if ( $count < 1 ) {
			return;
		}

		$bar->add_node(
			array(
				'id'    => 'hiveshield',
				'title' => esc_html(
					sprintf(
						/* translators: %d: number of reported listings. */
						_n( 'HiveShield: %d reported listing', 'HiveShield: %d reported listings', $count, 'hiveshield' ),
						$count
					)
				),
				'href'  => admin_url( 'admin.php?page=hiveshield-reports' ),
			)
		);
	}

	/**
	 * Shows result messages after an action.
	 */
	public static function notices() {
		if ( empty( $_GET['hiveshield_msg'] ) || ! current_user_can( self::cap() ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}

		$msg     = sanitize_key( wp_unslash( $_GET['hiveshield_msg'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$n       = isset( $_GET['n'] ) ? absint( $_GET['n'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$skipped = isset( $_GET['skipped'] ) ? absint( $_GET['skipped'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$class   = 'notice-success';
		$text    = '';

		switch ( $msg ) {
			case 'blocked':
				/* translators: %d: number of accounts. */
				$text = sprintf( _n( '%d account blocked.', '%d accounts blocked.', $n, 'hiveshield' ), $n );

				if ( $skipped ) {
					/* translators: %d: number of accounts. */
					$text .= ' ' . sprintf( __( '%d skipped (administrators, yourself or already blocked).', 'hiveshield' ), $skipped );
				}
				break;
			case 'unblocked':
				/* translators: %d: number of accounts. */
				$text = sprintf( _n( '%d block lifted.', '%d blocks lifted.', $n, 'hiveshield' ), $n );
				break;
			case 'manual_added':
				$text = __( 'Added to the blocklist.', 'hiveshield' );
				break;
			case 'report_dismissed':
				$text = __( 'Reports dismissed.', 'hiveshield' );
				break;
			case 'report_hidden':
				$text = __( 'Listing hidden.', 'hiveshield' );
				break;
			case 'error':
				$class = 'notice-error';
				$text  = isset( $_GET['err'] ) ? sanitize_text_field( wp_unslash( $_GET['err'] ) ) : __( 'Something went wrong.', 'hiveshield' ); // phpcs:ignore WordPress.Security.NonceVerification
				break;
		}

		if ( '' !== $text ) {
			printf( '<div class="notice %s is-dismissible"><p>%s</p></div>', esc_attr( $class ), esc_html( $text ) );
		}
	}

	/**
	 * Redirects back to a HiveShield page with a message.
	 *
	 * @param string $page Page slug.
	 * @param array  $args Query args.
	 */
	private static function redirect( $page, array $args ) {
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=' . $page ) ) );
		exit;
	}

	/**
	 * Redirects with an error message.
	 *
	 * @param string $page    Page slug.
	 * @param string $message Message.
	 */
	private static function redirect_error( $page, $message ) {
		self::redirect(
			$page,
			array(
				'hiveshield_msg' => 'error',
				'err'            => rawurlencode( $message ),
			)
		);
	}

	/**
	 * Whether a user may be blocked from the UI.
	 *
	 * @param WP_User $user User.
	 * @return bool
	 */
	private static function can_block( $user ) {
		return current_user_can( self::cap() ) && $user instanceof WP_User && $user->ID !== get_current_user_id() && ! user_can( $user, 'manage_options' );
	}

	/**
	 * URL of the block form.
	 *
	 * @param array $user_ids     User IDs.
	 * @param int   $from_listing Optional listing ID the block comes from.
	 * @return string
	 */
	private static function block_url( array $user_ids, $from_listing = 0 ) {
		$args = array(
			'page'     => 'hiveshield-block',
			'user_ids' => implode( ',', array_map( 'absint', $user_ids ) ),
		);

		if ( $from_listing ) {
			$args['from_listing'] = (int) $from_listing;
		}

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * URL that lifts a block (nonce protected).
	 *
	 * @param int $block_id Block ID.
	 * @return string
	 */
	private static function unblock_url( $block_id ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'   => 'hiveshield_unblock',
					'block_id' => (int) $block_id,
				),
				admin_url( 'admin-post.php' )
			),
			'hiveshield_unblock_' . (int) $block_id
		);
	}

	/**
	 * Status badge HTML.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	private static function status_badge( $user_id ) {
		$block = HiveShield_Blocker::get_active_block_for_user( $user_id );

		if ( ! $block ) {
			return '<span class="hiveshield-badge hiveshield-badge--ok">' . esc_html__( 'Active', 'hiveshield' ) . '</span>';
		}

		$title = '' !== (string) $block->reason ? $block->reason : '';
		$label = $block->expires_at
			/* translators: %s: date. */
			? sprintf( __( 'Blocked until %s', 'hiveshield' ), wp_date( get_option( 'date_format' ), strtotime( $block->expires_at . ' UTC' ) ) )
			: __( 'Blocked', 'hiveshield' );

		return '<span class="hiveshield-badge hiveshield-badge--blocked" title="' . esc_attr( $title ) . '">' . esc_html( $label ) . '</span>';
	}

	/* ---------------------------------------------------------------------
	 * Users list
	 * ------------------------------------------------------------------ */

	/**
	 * Adds Block / Unblock to user rows.
	 *
	 * @param array   $actions Row actions.
	 * @param WP_User $user    User.
	 * @return array
	 */
	public static function user_row_actions( $actions, $user ) {
		if ( ! self::can_block( $user ) ) {
			return $actions;
		}

		$block = HiveShield_Blocker::get_active_block_for_user( $user->ID );

		if ( $block ) {
			$actions['hiveshield'] = '<a href="' . esc_url( self::unblock_url( $block->id ) ) . '" data-hiveshield-confirm="' . esc_attr__( 'Lift this block and restore the account?', 'hiveshield' ) . '">' . esc_html__( 'Unblock', 'hiveshield' ) . '</a>';
		} else {
			$actions['hiveshield'] = '<a href="' . esc_url( self::block_url( array( $user->ID ) ) ) . '" class="submitdelete">' . esc_html__( 'Block', 'hiveshield' ) . '</a>';
		}

		return $actions;
	}

	/**
	 * Adds bulk actions.
	 *
	 * @param array $actions Bulk actions.
	 * @return array
	 */
	public static function bulk_actions( $actions ) {
		if ( current_user_can( self::cap() ) ) {
			$actions['hiveshield_block']   = __( 'Block (HiveShield)', 'hiveshield' );
			$actions['hiveshield_unblock'] = __( 'Unblock (HiveShield)', 'hiveshield' );
		}

		return $actions;
	}

	/**
	 * Handles bulk actions on the users list.
	 *
	 * @param string $redirect_to Redirect URL.
	 * @param string $action      Action.
	 * @param array  $user_ids    User IDs.
	 * @return string
	 */
	public static function handle_users_bulk( $redirect_to, $action, $user_ids ) {
		return self::handle_bulk( $redirect_to, $action, array_map( 'absint', (array) $user_ids ) );
	}

	/**
	 * Handles bulk actions on the vendors list.
	 *
	 * @param string $redirect_to Redirect URL.
	 * @param string $action      Action.
	 * @param array  $post_ids    Vendor post IDs.
	 * @return string
	 */
	public static function handle_vendors_bulk( $redirect_to, $action, $post_ids ) {
		$user_ids = array();

		foreach ( (array) $post_ids as $post_id ) {
			$author = (int) get_post_field( 'post_author', (int) $post_id );

			if ( $author ) {
				$user_ids[] = $author;
			}
		}

		return self::handle_bulk( $redirect_to, $action, array_values( array_unique( $user_ids ) ) );
	}

	/**
	 * Shared bulk handler.
	 *
	 * @param string $redirect_to Redirect URL.
	 * @param string $action      Action.
	 * @param array  $user_ids    User IDs.
	 * @return string
	 */
	private static function handle_bulk( $redirect_to, $action, array $user_ids ) {
		if ( ! current_user_can( self::cap() ) || ! $user_ids ) {
			return $redirect_to;
		}

		if ( 'hiveshield_block' === $action ) {
			return self::block_url( $user_ids );
		}

		if ( 'hiveshield_unblock' === $action ) {
			$count = 0;

			foreach ( $user_ids as $user_id ) {
				$block = HiveShield_Blocker::get_active_block_for_user( $user_id );

				if ( $block && true === HiveShield_Blocker::unblock( $block->id ) ) {
					++$count;
				}
			}

			return add_query_arg(
				array(
					'hiveshield_msg' => 'unblocked',
					'n'              => $count,
				),
				$redirect_to
			);
		}

		return $redirect_to;
	}

	/**
	 * Adds the status column.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public static function user_columns( $columns ) {
		$columns['hiveshield'] = __( 'HiveShield', 'hiveshield' );

		return $columns;
	}

	/**
	 * Status column on the users list.
	 *
	 * @param string $output  Current output.
	 * @param string $column  Column key.
	 * @param int    $user_id User ID.
	 * @return string
	 */
	public static function user_column_content( $output, $column, $user_id ) {
		if ( 'hiveshield' === $column ) {
			return self::status_badge( $user_id );
		}

		return $output;
	}

	/**
	 * Status column on the vendors list.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Vendor post ID.
	 */
	public static function vendor_column_content( $column, $post_id ) {
		if ( 'hiveshield' === $column ) {
			echo wp_kses_post( self::status_badge( (int) get_post_field( 'post_author', $post_id ) ) );
		}
	}

	/**
	 * Adds Block / Unblock to vendor rows.
	 *
	 * @param array   $actions Row actions.
	 * @param WP_Post $post    Post.
	 * @return array
	 */
	public static function vendor_row_actions( $actions, $post ) {
		if ( ! $post || 'hp_vendor' !== $post->post_type ) {
			return $actions;
		}

		$user = get_userdata( (int) $post->post_author );

		if ( ! $user ) {
			return $actions;
		}

		return self::user_row_actions( $actions, $user );
	}

	/**
	 * Block status on the user profile screen.
	 *
	 * @param WP_User $user User.
	 */
	public static function profile_section( $user ) {
		if ( ! self::can_block( $user ) ) {
			return;
		}

		$block = HiveShield_Blocker::get_active_block_for_user( $user->ID );
		?>
		<h2><?php esc_html_e( 'HiveShield', 'hiveshield' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th><?php esc_html_e( 'Status', 'hiveshield' ); ?></th>
				<td>
					<?php echo wp_kses_post( self::status_badge( $user->ID ) ); ?>
					<?php if ( $block ) : ?>
						<a class="button" href="<?php echo esc_url( self::unblock_url( $block->id ) ); ?>"><?php esc_html_e( 'Unblock', 'hiveshield' ); ?></a>
					<?php else : ?>
						<a class="button" href="<?php echo esc_url( self::block_url( array( $user->ID ) ) ); ?>"><?php esc_html_e( 'Block this account', 'hiveshield' ); ?></a>
					<?php endif; ?>
				</td>
			</tr>
		</table>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Request handlers
	 * ------------------------------------------------------------------ */

	/**
	 * Blocks one or more accounts.
	 */
	public static function handle_block_user() {
		self::require_cap();
		check_admin_referer( 'hiveshield_block_user' );

		$ids          = self::parse_ids( isset( $_POST['user_ids'] ) ? wp_unslash( $_POST['user_ids'] ) : '' );
		$reason       = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '';
		$type         = isset( $_POST['block_type'] ) && 'temporary' === $_POST['block_type'] ? 'temporary' : 'permanent';
		$from_listing = isset( $_POST['from_listing'] ) ? absint( $_POST['from_listing'] ) : 0;
		$expires      = 0;

		if ( ! $ids ) {
			self::redirect_error( 'hiveshield-blocklist', __( 'No accounts selected.', 'hiveshield' ) );
		}

		if ( 'temporary' === $type ) {
			$date = isset( $_POST['expires'] ) ? sanitize_text_field( wp_unslash( $_POST['expires'] ) ) : '';
			$dt   = DateTime::createFromFormat( 'Y-m-d H:i:s', $date . ' 23:59:59', wp_timezone() );

			if ( ! $dt || $dt->format( 'Y-m-d' ) !== $date || $dt->getTimestamp() <= time() ) {
				self::redirect_error( 'hiveshield-blocklist', __( 'Please choose an end date in the future for a temporary block.', 'hiveshield' ) );
			}

			$expires = $dt->getTimestamp();
		}

		$done    = 0;
		$skipped = 0;

		foreach ( $ids as $user_id ) {
			$result = HiveShield_Blocker::block_user(
				$user_id,
				array(
					'reason'  => $reason,
					'type'    => $type,
					'expires' => $expires,
					'source'  => 'admin',
				)
			);

			if ( is_wp_error( $result ) ) {
				++$skipped;
			} else {
				++$done;
			}
		}

		self::redirect(
			$from_listing ? 'hiveshield-reports' : 'hiveshield-blocklist',
			array(
				'hiveshield_msg' => 'blocked',
				'n'              => $done,
				'skipped'        => $skipped,
			)
		);
	}

	/**
	 * Lifts a block.
	 */
	public static function handle_unblock() {
		self::require_cap();

		$block_id = isset( $_GET['block_id'] ) ? absint( $_GET['block_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification

		check_admin_referer( 'hiveshield_unblock_' . $block_id );

		$result = HiveShield_Blocker::unblock( $block_id );

		if ( is_wp_error( $result ) ) {
			self::redirect_error( 'hiveshield-blocklist', $result->get_error_message() );
		}

		self::redirect(
			'hiveshield-blocklist',
			array(
				'hiveshield_msg' => 'unblocked',
				'n'              => 1,
			)
		);
	}

	/**
	 * Dismisses or hides a reported listing.
	 */
	public static function handle_report_action() {
		self::require_cap();
		check_admin_referer( 'hiveshield_report_action' );

		$listing_id = isset( $_POST['listing_id'] ) ? absint( $_POST['listing_id'] ) : 0;
		$do         = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';

		if ( ! $listing_id ) {
			self::redirect_error( 'hiveshield-reports', __( 'Listing not found.', 'hiveshield' ) );
		}

		if ( 'dismiss' === $do ) {
			HiveShield_Reports::dismiss( $listing_id );
			self::redirect( 'hiveshield-reports', array( 'hiveshield_msg' => 'report_dismissed' ) );
		}

		if ( 'hide' === $do ) {
			if ( ! HiveShield_Reports::hide( $listing_id ) ) {
				self::redirect_error( 'hiveshield-reports', __( 'The listing could not be hidden. It may have been deleted.', 'hiveshield' ) );
			}

			self::redirect( 'hiveshield-reports', array( 'hiveshield_msg' => 'report_hidden' ) );
		}

		self::redirect_error( 'hiveshield-reports', __( 'Unknown action.', 'hiveshield' ) );
	}

	/**
	 * Adds an email / phone to the blocklist by hand.
	 */
	public static function handle_manual_block() {
		self::require_cap();
		check_admin_referer( 'hiveshield_manual_block' );

		$email  = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$phone  = isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '';
		$reason = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '';

		if ( '' !== $email && ! is_email( $email ) ) {
			self::redirect_error( 'hiveshield-blocklist', __( 'That email address is not valid.', 'hiveshield' ) );
		}

		if ( '' === $email && '' === HiveShield_Blocklist::normalize( 'phone', $phone ) ) {
			self::redirect_error( 'hiveshield-blocklist', __( 'Enter an email address or a phone number (at least 8 digits).', 'hiveshield' ) );
		}

		$ids = array();

		if ( '' !== $email ) {
			$ids['email'] = $email;
		}

		if ( '' !== HiveShield_Blocklist::normalize( 'phone', $phone ) ) {
			$ids['phone'] = $phone;
		}

		// An existing account with this email is blocked properly, content included.
		$existing = '' !== $email ? get_user_by( 'email', $email ) : false;

		if ( $existing ) {
			$result = HiveShield_Blocker::block_user( $existing->ID, array( 'reason' => $reason ) );
		} else {
			$label = '' !== $email ? HiveShield_Blocklist::mask_email( $email ) : '***' . substr( preg_replace( '/\D+/', '', $phone ), -4 );

			$result = HiveShield_Blocker::block_identifiers( $ids, $label, array( 'reason' => $reason ) );
		}

		if ( is_wp_error( $result ) ) {
			self::redirect_error( 'hiveshield-blocklist', $result->get_error_message() );
		}

		self::redirect( 'hiveshield-blocklist', array( 'hiveshield_msg' => 'manual_added' ) );
	}

	/**
	 * Parses a comma-separated list of IDs.
	 *
	 * @param string $raw Raw value.
	 * @return array
	 */
	private static function parse_ids( $raw ) {
		$ids = array_filter( array_map( 'absint', explode( ',', sanitize_text_field( (string) $raw ) ) ) );

		return array_values( array_unique( $ids ) );
	}

	/* ---------------------------------------------------------------------
	 * Pages
	 * ------------------------------------------------------------------ */

	/**
	 * Block form.
	 */
	public static function page_block() {
		self::require_cap();

		$ids          = self::parse_ids( isset( $_GET['user_ids'] ) ? wp_unslash( $_GET['user_ids'] ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification
		$from_listing = isset( $_GET['from_listing'] ) ? absint( $_GET['from_listing'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$targets      = array();
		$skipped      = array();

		foreach ( $ids as $id ) {
			$user = get_userdata( $id );

			if ( ! $user ) {
				continue;
			}

			if ( ! self::can_block( $user ) || HiveShield_Blocker::is_user_blocked( $id ) ) {
				$skipped[] = $user->user_login;
				continue;
			}

			$targets[] = $user;
		}

		$reason = $from_listing
			/* translators: %d: listing ID. */
			? sprintf( __( 'Spam reports on listing #%d', 'hiveshield' ), $from_listing )
			: '';
		?>
		<div class="wrap hiveshield-wrap">
			<h1><?php esc_html_e( 'Block account', 'hiveshield' ); ?></h1>

			<?php if ( $skipped ) : ?>
				<div class="notice notice-warning inline"><p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: usernames. */
							__( 'Skipped (administrator, yourself, or already blocked): %s', 'hiveshield' ),
							implode( ', ', $skipped )
						)
					);
					?>
				</p></div>
			<?php endif; ?>

			<?php if ( ! $targets ) : ?>
				<p><?php esc_html_e( 'There is no account to block.', 'hiveshield' ); ?></p>
				<p><a class="button" href="<?php echo esc_url( admin_url( 'users.php' ) ); ?>"><?php esc_html_e( 'Back to users', 'hiveshield' ); ?></a></p>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="hiveshield_block_user">
					<input type="hidden" name="user_ids" value="<?php echo esc_attr( implode( ',', wp_list_pluck( $targets, 'ID' ) ) ); ?>">
					<input type="hidden" name="from_listing" value="<?php echo esc_attr( $from_listing ); ?>">
					<?php wp_nonce_field( 'hiveshield_block_user' ); ?>

					<h2><?php esc_html_e( 'Accounts to block', 'hiveshield' ); ?></h2>
					<ul class="hiveshield-list">
						<?php foreach ( $targets as $user ) : ?>
							<li><strong><?php echo esc_html( $user->display_name ); ?></strong> (<?php echo esc_html( $user->user_login ); ?>, <?php echo esc_html( $user->user_email ); ?>)</li>
						<?php endforeach; ?>
					</ul>

					<p class="description">
						<?php esc_html_e( 'Blocking logs the person out everywhere, hides their vendor profile and listings, and adds their email (and phone number or username, if known) to the blocklist. They cannot log in, and cannot register again, even if the account is deleted.', 'hiveshield' ); ?>
					</p>

					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="hs-reason"><?php esc_html_e( 'Reason (internal)', 'hiveshield' ); ?></label></th>
							<td><textarea id="hs-reason" name="reason" rows="3" class="large-text"><?php echo esc_textarea( $reason ); ?></textarea></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Duration', 'hiveshield' ); ?></th>
							<td>
								<label><input type="radio" name="block_type" value="permanent" checked> <?php esc_html_e( 'Permanent', 'hiveshield' ); ?></label><br>
								<label><input type="radio" name="block_type" value="temporary"> <?php esc_html_e( 'Temporary', 'hiveshield' ); ?></label>
							</td>
						</tr>
						<tr id="hiveshield-expiry-row" style="display:none">
							<th scope="row"><label for="hs-expires"><?php esc_html_e( 'Blocked until', 'hiveshield' ); ?></label></th>
							<td><input type="date" id="hs-expires" name="expires" min="<?php echo esc_attr( wp_date( 'Y-m-d', time() + DAY_IN_SECONDS ) ); ?>"></td>
						</tr>
					</table>

					<?php submit_button( __( 'Block', 'hiveshield' ), 'primary' ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Reports queue.
	 */
	public static function page_reports() {
		self::require_cap();

		$tab        = isset( $_GET['tab'] ) && 'handled' === sanitize_key( wp_unslash( $_GET['tab'] ) ) ? 'handled' : 'pending'; // phpcs:ignore WordPress.Security.NonceVerification
		$listing_id = isset( $_GET['listing_id'] ) ? absint( $_GET['listing_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$base       = admin_url( 'admin.php?page=hiveshield-reports' );
		?>
		<div class="wrap hiveshield-wrap">
			<h1><?php esc_html_e( 'Reported listings', 'hiveshield' ); ?></h1>
			<h2 class="nav-tab-wrapper">
				<a class="nav-tab <?php echo 'pending' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( $base ); ?>"><?php esc_html_e( 'Pending', 'hiveshield' ); ?></a>
				<a class="nav-tab <?php echo 'handled' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'tab', 'handled', $base ) ); ?>"><?php esc_html_e( 'Handled', 'hiveshield' ); ?></a>
			</h2>
			<?php
			if ( 'handled' === $tab ) {
				self::render_handled_reports();
			} else {
				self::render_pending_reports( $listing_id, $base );
			}
			?>
		</div>
		<?php
	}

	/**
	 * Pending reports table.
	 *
	 * @param int    $listing_id Optional listing filter.
	 * @param string $base       Base URL.
	 */
	private static function render_pending_reports( $listing_id, $base ) {
		$groups = HiveShield_Reports::get_pending_groups( $listing_id );

		if ( $listing_id ) {
			echo '<p><a href="' . esc_url( $base ) . '">&larr; ' . esc_html__( 'Show all pending reports', 'hiveshield' ) . '</a></p>';
		}

		if ( ! $groups ) {
			echo '<p>' . esc_html__( 'Nothing to review. No pending reports.', 'hiveshield' ) . '</p>';
			return;
		}
		?>
		<table class="wp-list-table widefat striped hiveshield-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Listing', 'hiveshield' ); ?></th>
					<th><?php esc_html_e( 'Vendor', 'hiveshield' ); ?></th>
					<th><?php esc_html_e( 'Reports', 'hiveshield' ); ?></th>
					<th><?php esc_html_e( 'Details', 'hiveshield' ); ?></th>
					<th><?php esc_html_e( 'Actions', 'hiveshield' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php
			foreach ( $groups as $group ) :
				$post   = get_post( (int) $group->listing_id );
				$vendor = get_userdata( (int) $group->vendor_user_id );
				$list   = HiveShield_Reports::get_reports_for_listing( $group->listing_id, 5 );
				?>
				<tr>
					<td>
						<?php if ( $post ) : ?>
							<strong><a href="<?php echo esc_url( get_edit_post_link( $post->ID ) ); ?>"><?php echo esc_html( get_the_title( $post ) ); ?></a></strong><br>
							<a href="<?php echo esc_url( get_permalink( $post ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View', 'hiveshield' ); ?></a>
							&middot; <?php echo esc_html( ucfirst( $post->post_status ) ); ?>
						<?php else : ?>
							<em><?php echo esc_html( sprintf( /* translators: %d: listing ID. */ __( 'Listing #%d (deleted)', 'hiveshield' ), (int) $group->listing_id ) ); ?></em>
						<?php endif; ?>
					</td>
					<td>
						<?php if ( $vendor ) : ?>
							<a href="<?php echo esc_url( get_edit_user_link( $vendor->ID ) ); ?>"><?php echo esc_html( $vendor->display_name ); ?></a><br>
							<?php echo esc_html( $vendor->user_email ); ?><br>
							<?php echo wp_kses_post( self::status_badge( $vendor->ID ) ); ?>
						<?php else : ?>
							<em><?php esc_html_e( 'Account no longer exists', 'hiveshield' ); ?></em>
						<?php endif; ?>
					</td>
					<td>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: number of reports, 2: number of different reporters. */
								_n( '%1$d report from %2$d user', '%1$d reports from %2$d users', (int) $group->total, 'hiveshield' ),
								(int) $group->total,
								(int) $group->reporters
							)
						);
						?>
						<br><small><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $group->latest . ' UTC' ) ) ); ?></small>
					</td>
					<td class="hiveshield-details">
						<?php foreach ( $list as $report ) : ?>
							<?php $reporter = $report->reporter_id ? get_userdata( (int) $report->reporter_id ) : false; ?>
							<div class="hiveshield-detail">
								<small><?php echo esc_html( $reporter ? $reporter->user_login : '—' ); ?>:</small>
								<?php echo nl2br( esc_html( wp_trim_words( (string) $report->details, 40 ) ) ); ?>
							</div>
						<?php endforeach; ?>
					</td>
					<td class="hiveshield-actions">
						<?php foreach ( array( 'dismiss' => __( 'Dismiss', 'hiveshield' ), 'hide' => __( 'Hide listing', 'hiveshield' ) ) as $do => $label ) : ?>
							<?php if ( 'hide' === $do && ( ! $post || ! in_array( $post->post_status, array( 'publish', 'pending' ), true ) ) ) { continue; } ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="hiveshield-inline">
								<input type="hidden" name="action" value="hiveshield_report_action">
								<input type="hidden" name="do" value="<?php echo esc_attr( $do ); ?>">
								<input type="hidden" name="listing_id" value="<?php echo esc_attr( $group->listing_id ); ?>">
								<?php wp_nonce_field( 'hiveshield_report_action' ); ?>
								<button type="submit" class="button" data-hiveshield-confirm="<?php echo esc_attr( 'dismiss' === $do ? __( 'Dismiss all pending reports on this listing?', 'hiveshield' ) : __( 'Hide this listing from the site?', 'hiveshield' ) ); ?>"><?php echo esc_html( $label ); ?></button>
							</form>
						<?php endforeach; ?>
						<?php if ( $vendor && self::can_block( $vendor ) && ! HiveShield_Blocker::is_user_blocked( $vendor->ID ) ) : ?>
							<a class="button button-primary" href="<?php echo esc_url( self::block_url( array( $vendor->ID ), $group->listing_id ) ); ?>"><?php esc_html_e( 'Block vendor', 'hiveshield' ); ?></a>
						<?php elseif ( $vendor && user_can( $vendor, 'manage_options' ) ) : ?>
							<small><?php esc_html_e( 'Administrator', 'hiveshield' ); ?></small>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Handled reports table.
	 */
	private static function render_handled_reports() {
		$rows = HiveShield_Reports::get_handled( 100 );

		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No handled reports yet.', 'hiveshield' ) . '</p>';
			return;
		}

		$labels = array(
			'dismissed' => __( 'Dismissed', 'hiveshield' ),
			'hidden'    => __( 'Listing hidden', 'hiveshield' ),
			'blocked'   => __( 'Vendor blocked', 'hiveshield' ),
		);
		?>
		<table class="wp-list-table widefat striped hiveshield-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Handled', 'hiveshield' ); ?></th>
					<th><?php esc_html_e( 'Listing', 'hiveshield' ); ?></th>
					<th><?php esc_html_e( 'Vendor', 'hiveshield' ); ?></th>
					<th><?php esc_html_e( 'Reporter', 'hiveshield' ); ?></th>
					<th><?php esc_html_e( 'Outcome', 'hiveshield' ); ?></th>
					<th><?php esc_html_e( 'By', 'hiveshield' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php
			foreach ( $rows as $row ) :
				$vendor   = get_userdata( (int) $row->vendor_user_id );
				$reporter = $row->reporter_id ? get_userdata( (int) $row->reporter_id ) : false;
				$handler  = $row->handled_by ? get_userdata( (int) $row->handled_by ) : false;
				$title    = get_the_title( (int) $row->listing_id );
				?>
				<tr>
					<td><?php echo esc_html( $row->handled_at ? wp_date( get_option( 'date_format' ), strtotime( $row->handled_at . ' UTC' ) ) : '—' ); ?></td>
					<td><?php echo esc_html( '' !== $title ? $title : '#' . (int) $row->listing_id ); ?></td>
					<td><?php echo esc_html( $vendor ? $vendor->user_login : '—' ); ?></td>
					<td><?php echo esc_html( $reporter ? $reporter->user_login : '—' ); ?></td>
					<td><?php echo esc_html( isset( $labels[ $row->status ] ) ? $labels[ $row->status ] : $row->status ); ?></td>
					<td><?php echo esc_html( $handler ? $handler->user_login : __( 'System', 'hiveshield' ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Blocklist page.
	 */
	public static function page_blocklist() {
		global $wpdb;

		self::require_cap();

		$table    = HiveShield_Blocklist::table( 'blocks' );
		$show_all = isset( $_GET['show'] ) && 'all' === sanitize_key( wp_unslash( $_GET['show'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$paged    = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$per_page = 30;
		$where    = $show_all ? '1=1' : "status = 'active'";
		$total    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE $where" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE $where ORDER BY id DESC LIMIT %d OFFSET %d", $per_page, ( $paged - 1 ) * $per_page ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$base     = admin_url( 'admin.php?page=hiveshield-blocklist' );
		?>
		<div class="wrap hiveshield-wrap">
			<h1><?php esc_html_e( 'Blocklist', 'hiveshield' ); ?></h1>

			<details class="hiveshield-card">
				<summary><?php esc_html_e( 'Block an email address or phone number', 'hiveshield' ); ?></summary>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="hiveshield_manual_block">
					<?php wp_nonce_field( 'hiveshield_manual_block' ); ?>
					<table class="form-table" role="presentation">
						<tr><th scope="row"><label for="hs-m-email"><?php esc_html_e( 'Email', 'hiveshield' ); ?></label></th><td><input type="email" id="hs-m-email" name="email" class="regular-text"></td></tr>
						<tr><th scope="row"><label for="hs-m-phone"><?php esc_html_e( 'Phone', 'hiveshield' ); ?></label></th><td><input type="text" id="hs-m-phone" name="phone" class="regular-text"></td></tr>
						<tr><th scope="row"><label for="hs-m-reason"><?php esc_html_e( 'Reason (internal)', 'hiveshield' ); ?></label></th><td><textarea id="hs-m-reason" name="reason" rows="2" class="large-text"></textarea></td></tr>
					</table>
					<?php submit_button( __( 'Add to blocklist', 'hiveshield' ), 'secondary' ); ?>
				</form>
			</details>

			<p>
				<a href="<?php echo esc_url( $base ); ?>" <?php echo $show_all ? '' : 'style="font-weight:600"'; ?>><?php esc_html_e( 'Active', 'hiveshield' ); ?></a> |
				<a href="<?php echo esc_url( add_query_arg( 'show', 'all', $base ) ); ?>" <?php echo $show_all ? 'style="font-weight:600"' : ''; ?>><?php esc_html_e( 'All (including lifted)', 'hiveshield' ); ?></a>
			</p>

			<?php if ( ! $rows ) : ?>
				<p><?php esc_html_e( 'The blocklist is empty.', 'hiveshield' ); ?></p>
			<?php else : ?>
				<table class="wp-list-table widefat striped hiveshield-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Account', 'hiveshield' ); ?></th>
							<th><?php esc_html_e( 'Duration', 'hiveshield' ); ?></th>
							<th><?php esc_html_e( 'Reason', 'hiveshield' ); ?></th>
							<th><?php esc_html_e( 'Blocked', 'hiveshield' ); ?></th>
							<th><?php esc_html_e( 'Status', 'hiveshield' ); ?></th>
							<th></th>
						</tr>
					</thead>
					<tbody>
					<?php
					foreach ( $rows as $row ) :
						$user    = $row->user_id ? get_userdata( (int) $row->user_id ) : false;
						$creator = $row->created_by ? get_userdata( (int) $row->created_by ) : false;
						$active  = HiveShield_Blocklist::is_active( $row );
						?>
						<tr>
							<td>
								<?php if ( $user ) : ?>
									<a href="<?php echo esc_url( get_edit_user_link( $user->ID ) ); ?>"><?php echo esc_html( $row->label ); ?></a>
								<?php else : ?>
									<?php echo esc_html( $row->label ); ?>
									<?php if ( $row->user_id ) : ?>
										<br><small><?php esc_html_e( 'Account deleted. Block still in force.', 'hiveshield' ); ?></small>
									<?php endif; ?>
								<?php endif; ?>
							</td>
							<td>
								<?php
								echo $row->expires_at
									? esc_html( sprintf( /* translators: %s: date. */ __( 'Until %s', 'hiveshield' ), wp_date( get_option( 'date_format' ), strtotime( $row->expires_at . ' UTC' ) ) ) )
									: esc_html__( 'Permanent', 'hiveshield' );
								?>
							</td>
							<td><?php echo esc_html( $row->reason ); ?></td>
							<td>
								<?php echo esc_html( wp_date( get_option( 'date_format' ), strtotime( $row->created_at . ' UTC' ) ) ); ?><br>
								<small><?php echo esc_html( $creator ? $creator->user_login : __( 'System', 'hiveshield' ) ); ?> &middot; <?php echo esc_html( $row->source ); ?></small>
							</td>
							<td>
								<?php
								if ( $active ) {
									echo '<span class="hiveshield-badge hiveshield-badge--blocked">' . esc_html__( 'Blocked', 'hiveshield' ) . '</span>';
								} elseif ( 'lifted' === $row->status ) {
									echo '<span class="hiveshield-badge hiveshield-badge--ok">' . esc_html__( 'Lifted', 'hiveshield' ) . '</span>';
								} else {
									echo '<span class="hiveshield-badge hiveshield-badge--ok">' . esc_html__( 'Expired', 'hiveshield' ) . '</span>';
								}
								?>
							</td>
							<td>
								<?php if ( 'active' === $row->status ) : ?>
									<a class="button" href="<?php echo esc_url( self::unblock_url( $row->id ) ); ?>" data-hiveshield-confirm="<?php echo esc_attr__( 'Lift this block?', 'hiveshield' ); ?>"><?php esc_html_e( 'Unblock', 'hiveshield' ); ?></a>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php
				$links = paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%', $show_all ? add_query_arg( 'show', 'all', $base ) : $base ),
						'format'  => '',
						'current' => $paged,
						'total'   => max( 1, (int) ceil( $total / $per_page ) ),
					)
				);

				if ( $links ) {
					echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( $links ) . '</div></div>';
				}
				?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Activity log page.
	 */
	public static function page_log() {
		global $wpdb;

		self::require_cap();

		$table    = HiveShield_Blocklist::table( 'log' );
		$paged    = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$per_page = 50;
		$total    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table ORDER BY id DESC LIMIT %d OFFSET %d", $per_page, ( $paged - 1 ) * $per_page ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$labels = array(
			'user_blocked'         => __( 'Account blocked', 'hiveshield' ),
			'user_unblocked'       => __( 'Block lifted', 'hiveshield' ),
			'identifier_blocked'   => __( 'Identifier blocked', 'hiveshield' ),
			'account_flagged'      => __( 'Account matched blocklist', 'hiveshield' ),
			'blocked_user_deleted' => __( 'Blocked user deleted account', 'hiveshield' ),
			'registration_refused' => __( 'Registration refused', 'hiveshield' ),
			'report_received'      => __( 'Listing reported', 'hiveshield' ),
			'report_dismissed'     => __( 'Reports dismissed', 'hiveshield' ),
			'listing_hidden'       => __( 'Listing hidden', 'hiveshield' ),
		);
		?>
		<div class="wrap hiveshield-wrap">
			<h1><?php esc_html_e( 'Activity log', 'hiveshield' ); ?></h1>
			<?php if ( ! $rows ) : ?>
				<p><?php esc_html_e( 'Nothing has happened yet.', 'hiveshield' ); ?></p>
			<?php else : ?>
				<table class="wp-list-table widefat striped hiveshield-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'When', 'hiveshield' ); ?></th>
							<th><?php esc_html_e( 'Event', 'hiveshield' ); ?></th>
							<th><?php esc_html_e( 'By', 'hiveshield' ); ?></th>
							<th><?php esc_html_e( 'Target', 'hiveshield' ); ?></th>
							<th><?php esc_html_e( 'Details', 'hiveshield' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php
					foreach ( $rows as $row ) :
						$actor = $row->actor_id ? get_userdata( (int) $row->actor_id ) : false;
						$title = $row->listing_id ? get_the_title( (int) $row->listing_id ) : '';
						?>
						<tr>
							<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $row->created_at . ' UTC' ) ) ); ?></td>
							<td><?php echo esc_html( isset( $labels[ $row->action ] ) ? $labels[ $row->action ] : $row->action ); ?></td>
							<td><?php echo esc_html( $actor ? $actor->user_login : __( 'System', 'hiveshield' ) ); ?></td>
							<td>
								<?php
								echo esc_html( $row->target_label );

								if ( $row->listing_id ) {
									echo esc_html( ( '' !== $row->target_label ? ' · ' : '' ) . ( '' !== $title ? $title : '#' . (int) $row->listing_id ) );
								}
								?>
							</td>
							<td><?php echo esc_html( $row->details ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php
				$links = paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%', admin_url( 'admin.php?page=hiveshield-log' ) ),
						'format'  => '',
						'current' => $paged,
						'total'   => max( 1, (int) ceil( $total / $per_page ) ),
					)
				);

				if ( $links ) {
					echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( $links ) . '</div></div>';
				}
				?>
			<?php endif; ?>
		</div>
		<?php
	}
}
