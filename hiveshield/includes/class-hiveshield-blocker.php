<?php
/**
 * Block / unblock logic.
 *
 * @package HiveShield
 */

defined( 'ABSPATH' ) || exit;

/**
 * Blocks and unblocks accounts.
 */
class HiveShield_Blocker {

	const META_BLOCK = '_hiveshield_block_id';
	const META_PREV  = '_hiveshield_prev_status';

	/**
	 * Per-request cache of active blocks by user ID.
	 *
	 * @var array
	 */
	private static $cache = array();

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'hiveshield_daily', array( __CLASS__, 'daily' ) );
		add_action( 'delete_user', array( __CLASS__, 'on_delete_user' ), 10, 1 );
	}

	/**
	 * Post types hidden when an account is blocked.
	 *
	 * @return array
	 */
	public static function content_post_types() {
		return (array) apply_filters( 'hiveshield_content_post_types', array( 'hp_listing', 'hp_vendor' ) );
	}

	/**
	 * Identifiers of a user, keyed by type.
	 *
	 * @param WP_User $user User.
	 * @return array
	 */
	public static function get_user_identifiers( $user ) {
		$ids = array(
			'email'    => $user->user_email,
			'username' => $user->user_login,
		);

		$key = HiveShield_Settings::get( 'phone_meta_key' );

		if ( $key ) {
			$phone = get_user_meta( $user->ID, $key, true );

			if ( is_scalar( $phone ) && '' !== (string) $phone ) {
				$ids['phone'] = (string) $phone;
			}
		}

		/**
		 * Filters the identifiers stored when a user is blocked.
		 *
		 * @param array   $ids  Identifiers keyed by type.
		 * @param WP_User $user User.
		 */
		return (array) apply_filters( 'hiveshield_user_identifiers', $ids, $user );
	}

	/**
	 * Builds [type, hash] pairs from identifiers.
	 *
	 * @param array $ids              Identifiers keyed by type.
	 * @param bool  $for_enforcement  Skip username unless enabled in settings.
	 * @return array
	 */
	public static function get_pairs( array $ids, $for_enforcement = true ) {
		$pairs = array();

		foreach ( $ids as $type => $raw ) {
			if ( ! is_scalar( $raw ) ) {
				continue;
			}

			if ( $for_enforcement && 'username' === $type && ! HiveShield_Settings::get( 'block_username' ) ) {
				continue;
			}

			$hash = HiveShield_Blocklist::make_hash( $type, (string) $raw );

			if ( '' !== $hash ) {
				$pairs[] = array( $type, $hash );
			}
		}

		return $pairs;
	}

	/**
	 * Finds an active block matching the given identifiers.
	 *
	 * @param array $ids Identifiers keyed by type.
	 * @return object|null
	 */
	public static function match( array $ids ) {
		return HiveShield_Blocklist::find_active_block( self::get_pairs( $ids, true ) );
	}

	/**
	 * Active block flagged on a user account.
	 *
	 * @param int $user_id User ID.
	 * @return object|null
	 */
	public static function get_active_block_for_user( $user_id ) {
		$user_id = (int) $user_id;

		if ( ! $user_id ) {
			return null;
		}

		if ( array_key_exists( $user_id, self::$cache ) ) {
			return self::$cache[ $user_id ];
		}

		$result   = null;
		$block_id = (int) get_user_meta( $user_id, self::META_BLOCK, true );

		if ( $block_id ) {
			$row = HiveShield_Blocklist::get_block( $block_id );

			if ( HiveShield_Blocklist::is_active( $row ) ) {
				$result = $row;
			} elseif ( $row && 'active' === $row->status ) {
				// A temporary block that has run out.
				self::unblock( $row->id, 0, __( 'Block expired.', 'hiveshield' ) );
			} else {
				delete_user_meta( $user_id, self::META_BLOCK );
				self::restore_content( $user_id );
			}
		}

		self::$cache[ $user_id ] = $result;

		return $result;
	}

	/**
	 * Whether the user account is blocked.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function is_user_blocked( $user_id ) {
		return (bool) self::get_active_block_for_user( $user_id );
	}

	/**
	 * Finds the block for a user, also catching accounts that match the blocklist
	 * but were not flagged yet (e.g. created through another route).
	 *
	 * @param WP_User $user User.
	 * @return object|null
	 */
	public static function find_block_for_user( $user ) {
		if ( ! $user instanceof WP_User || user_can( $user, 'manage_options' ) ) {
			return null;
		}

		$row = self::get_active_block_for_user( $user->ID );

		if ( $row ) {
			return $row;
		}

		$row = self::match( self::get_user_identifiers( $user ) );

		if ( $row ) {
			self::flag_user( $user->ID, $row, 'login' );
		}

		return $row;
	}

	/**
	 * Flags an existing account as blocked by an existing block record.
	 *
	 * @param int    $user_id User ID.
	 * @param object $block   Block row.
	 * @param string $source  What triggered this.
	 */
	public static function flag_user( $user_id, $block, $source = '' ) {
		$user_id = (int) $user_id;
		$user    = get_userdata( $user_id );

		if ( ! $user || ! $block || user_can( $user, 'manage_options' ) ) {
			return;
		}

		update_user_meta( $user_id, self::META_BLOCK, (int) $block->id );
		self::$cache = array();

		self::hide_content( $user_id );
		self::destroy_sessions( $user_id );

		HiveShield_Blocklist::log(
			'account_flagged',
			array(
				'actor_id'       => 0,
				'target_user_id' => $user_id,
				'target_label'   => $user->user_login,
				/* translators: 1: block ID, 2: trigger. */
				'details'        => sprintf( __( 'Account matches block #%1$d (%2$s).', 'hiveshield' ), (int) $block->id, $source ),
			)
		);

		do_action( 'hiveshield_user_flagged', $user_id, $block, $source );
	}

	/**
	 * Blocks a user account (and their vendor profile and listings).
	 *
	 * @param int   $user_id User ID.
	 * @param array $args    reason, type (permanent|temporary), expires (UTC timestamp), source, actor_id, skip_content.
	 * @return int|WP_Error Block ID.
	 */
	public static function block_user( $user_id, array $args = array() ) {
		$user = get_userdata( (int) $user_id );

		if ( ! $user ) {
			return new WP_Error( 'hiveshield_no_user', __( 'User not found.', 'hiveshield' ) );
		}

		$args = wp_parse_args(
			$args,
			array(
				'source'       => 'admin',
				'actor_id'     => get_current_user_id(),
				'skip_content' => false,
			)
		);

		if ( user_can( $user, 'manage_options' ) || ( is_multisite() && is_super_admin( $user->ID ) ) ) {
			return new WP_Error( 'hiveshield_protected', __( 'Administrators cannot be blocked.', 'hiveshield' ) );
		}

		if ( 'admin' === $args['source'] && (int) $user->ID === get_current_user_id() ) {
			return new WP_Error( 'hiveshield_self', __( 'You cannot block yourself.', 'hiveshield' ) );
		}

		if ( self::get_active_block_for_user( $user->ID ) ) {
			return new WP_Error( 'hiveshield_already_blocked', __( 'This account is already blocked.', 'hiveshield' ) );
		}

		$block_id = self::create_block( $user->ID, $user->user_login, self::get_user_identifiers( $user ), $args );

		if ( is_wp_error( $block_id ) ) {
			return $block_id;
		}

		update_user_meta( $user->ID, self::META_BLOCK, $block_id );
		self::$cache = array();

		if ( empty( $args['skip_content'] ) ) {
			self::hide_content( $user->ID );
		}

		self::destroy_sessions( $user->ID );
		HiveShield_Reports::resolve_for_user( $user->ID, 'blocked', $args['actor_id'] );

		HiveShield_Blocklist::log(
			'user_blocked',
			array(
				'actor_id'       => (int) $args['actor_id'],
				'target_user_id' => $user->ID,
				'target_label'   => $user->user_login,
				'details'        => self::describe( $args ),
			)
		);

		do_action( 'hiveshield_user_blocked', $user->ID, $block_id, $args );

		return $block_id;
	}

	/**
	 * Blocks identifiers that do not belong to an existing account.
	 *
	 * @param array  $ids   Identifiers keyed by type.
	 * @param string $label Display label.
	 * @param array  $args  Same as block_user().
	 * @return int|WP_Error Block ID.
	 */
	public static function block_identifiers( array $ids, $label, array $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'source'   => 'manual',
				'actor_id' => get_current_user_id(),
			)
		);

		$block_id = self::create_block( 0, $label, $ids, $args );

		if ( is_wp_error( $block_id ) ) {
			return $block_id;
		}

		HiveShield_Blocklist::log(
			'identifier_blocked',
			array(
				'actor_id'     => (int) $args['actor_id'],
				'target_label' => $label,
				'details'      => self::describe( $args ),
			)
		);

		return $block_id;
	}

	/**
	 * Lifts a block.
	 *
	 * @param int      $block_id Block ID.
	 * @param int|null $actor_id Who lifts it (0 = system).
	 * @param string   $note     Optional note for the log.
	 * @return true|WP_Error
	 */
	public static function unblock( $block_id, $actor_id = null, $note = '' ) {
		global $wpdb;

		$row = HiveShield_Blocklist::get_block( $block_id );

		if ( ! $row ) {
			return new WP_Error( 'hiveshield_no_block', __( 'Block not found.', 'hiveshield' ) );
		}

		if ( 'active' !== $row->status ) {
			return new WP_Error( 'hiveshield_not_active', __( 'This block was already lifted.', 'hiveshield' ) );
		}

		$actor_id = null === $actor_id ? get_current_user_id() : (int) $actor_id;

		$wpdb->update(
			HiveShield_Blocklist::table( 'blocks' ),
			array(
				'status'    => 'lifted',
				'lifted_by' => $actor_id,
				'lifted_at' => HiveShield_Blocklist::now(),
			),
			array( 'id' => (int) $row->id ),
			array( '%s', '%d', '%s' ),
			array( '%d' )
		);

		HiveShield_Blocklist::delete_identifiers( $row->id );

		$user_ids = get_users(
			array(
				'meta_key'   => self::META_BLOCK, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => (int) $row->id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'fields'     => 'ID',
			)
		);

		foreach ( $user_ids as $uid ) {
			delete_user_meta( (int) $uid, self::META_BLOCK );
			self::restore_content( (int) $uid );
		}

		self::$cache = array();

		HiveShield_Blocklist::log(
			'user_unblocked',
			array(
				'actor_id'       => $actor_id,
				'target_user_id' => (int) $row->user_id,
				'target_label'   => $row->label,
				'details'        => $note,
			)
		);

		do_action( 'hiveshield_user_unblocked', (int) $row->user_id, (int) $row->id );

		return true;
	}

	/**
	 * Creates the block record and its hashed identifiers.
	 *
	 * @param int    $user_id User ID (0 if none).
	 * @param string $label   Display label.
	 * @param array  $ids     Identifiers keyed by type.
	 * @param array  $args    Block arguments.
	 * @return int|WP_Error
	 */
	private static function create_block( $user_id, $label, array $ids, array $args ) {
		$args = wp_parse_args(
			$args,
			array(
				'reason'   => '',
				'type'     => 'permanent',
				'expires'  => 0,
				'source'   => 'admin',
				'actor_id' => get_current_user_id(),
			)
		);

		$type    = 'temporary' === $args['type'] ? 'temporary' : 'permanent';
		$expires = null;

		if ( 'temporary' === $type ) {
			$timestamp = (int) $args['expires'];

			if ( $timestamp <= time() ) {
				return new WP_Error( 'hiveshield_bad_expiry', __( 'The end date of a temporary block must be in the future.', 'hiveshield' ) );
			}

			$expires = gmdate( 'Y-m-d H:i:s', $timestamp );
		}

		$block_id = HiveShield_Blocklist::insert_block(
			array(
				'user_id'    => (int) $user_id,
				'label'      => (string) $label,
				'reason'     => (string) $args['reason'],
				'block_type' => $type,
				'source'     => substr( (string) $args['source'], 0, 20 ),
				'expires_at' => $expires,
				'created_by' => (int) $args['actor_id'],
			)
		);

		if ( ! $block_id ) {
			return new WP_Error( 'hiveshield_db', __( 'The block could not be saved.', 'hiveshield' ) );
		}

		$seen = array();

		foreach ( $ids as $id_type => $raw ) {
			if ( ! is_scalar( $raw ) ) {
				continue;
			}

			$hash = HiveShield_Blocklist::make_hash( $id_type, (string) $raw );

			if ( '' === $hash || isset( $seen[ $id_type . $hash ] ) ) {
				continue;
			}

			$seen[ $id_type . $hash ] = true;

			HiveShield_Blocklist::add_identifier( $block_id, $id_type, $hash );
		}

		return $block_id;
	}

	/**
	 * Short description of block arguments for the log.
	 *
	 * @param array $args Block arguments.
	 * @return string
	 */
	private static function describe( array $args ) {
		$parts = array();

		if ( ! empty( $args['reason'] ) ) {
			$parts[] = $args['reason'];
		}

		if ( isset( $args['type'] ) && 'temporary' === $args['type'] && ! empty( $args['expires'] ) ) {
			/* translators: %s: date. */
			$parts[] = sprintf( __( 'Until %s', 'hiveshield' ), wp_date( get_option( 'date_format' ), (int) $args['expires'] ) );
		}

		if ( ! empty( $args['source'] ) && 'admin' !== $args['source'] ) {
			/* translators: %s: source key. */
			$parts[] = sprintf( __( 'Source: %s', 'hiveshield' ), $args['source'] );
		}

		return implode( ' | ', $parts );
	}

	/**
	 * Hides the vendor profile and listings of a user.
	 *
	 * @param int $user_id User ID.
	 */
	public static function hide_content( $user_id ) {
		$ids = get_posts(
			array(
				'post_type'        => self::content_post_types(),
				'post_status'      => array( 'publish', 'pending' ),
				'author'           => (int) $user_id,
				'posts_per_page'   => -1,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);

		foreach ( $ids as $post_id ) {
			$status = get_post_status( $post_id );

			update_post_meta( $post_id, self::META_PREV, $status );
			wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => 'draft',
				)
			);
		}
	}

	/**
	 * Restores content that HiveShield hid for this user.
	 *
	 * @param int $user_id User ID.
	 */
	public static function restore_content( $user_id ) {
		$ids = get_posts(
			array(
				'post_type'        => self::content_post_types(),
				'post_status'      => 'draft',
				'author'           => (int) $user_id,
				'meta_key'         => self::META_PREV, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'posts_per_page'   => -1,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);

		foreach ( $ids as $post_id ) {
			$prev = get_post_meta( $post_id, self::META_PREV, true );
			$prev = in_array( $prev, array( 'publish', 'pending' ), true ) ? $prev : 'draft';

			wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => $prev,
				)
			);

			delete_post_meta( $post_id, self::META_PREV );
		}
	}

	/**
	 * Logs a user out of every device.
	 *
	 * @param int $user_id User ID.
	 */
	public static function destroy_sessions( $user_id ) {
		if ( class_exists( 'WP_Session_Tokens' ) ) {
			WP_Session_Tokens::get_instance( (int) $user_id )->destroy_all();
		}
	}

	/**
	 * Fires just before a user is deleted.
	 *
	 * @param int $user_id User ID.
	 */
	public static function on_delete_user( $user_id ) {
		$user_id = (int) $user_id;
		$user    = get_userdata( $user_id );

		if ( ! $user ) {
			return;
		}

		if ( self::get_active_block_for_user( $user_id ) ) {
			HiveShield_Blocklist::log(
				'blocked_user_deleted',
				array(
					'target_user_id' => $user_id,
					'target_label'   => $user->user_login,
					'details'        => __( 'Account deleted. The block stays in force.', 'hiveshield' ),
				)
			);
			return;
		}

		if ( ! HiveShield_Settings::get( 'block_on_delete_with_reports' ) || ! HiveShield_Reports::count_pending_for_user( $user_id ) ) {
			return;
		}

		self::block_user(
			$user_id,
			array(
				'reason'       => __( 'Account deleted while spam reports were pending.', 'hiveshield' ),
				'source'       => 'auto_delete',
				'actor_id'     => 0,
				'skip_content' => true,
			)
		);
	}

	/**
	 * Daily maintenance: lift expired blocks and prune the log.
	 */
	public static function daily() {
		global $wpdb;

		$blocks = HiveShield_Blocklist::table( 'blocks' );
		$log    = HiveShield_Blocklist::table( 'log' );

		$expired = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $blocks WHERE status = 'active' AND expires_at IS NOT NULL AND expires_at <= %s", HiveShield_Blocklist::now() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		foreach ( $expired as $id ) {
			self::unblock( (int) $id, 0, __( 'Block expired.', 'hiveshield' ) );
		}

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - YEAR_IN_SECONDS );

		$wpdb->query( $wpdb->prepare( "DELETE FROM $log WHERE created_at < %s", $cutoff ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
