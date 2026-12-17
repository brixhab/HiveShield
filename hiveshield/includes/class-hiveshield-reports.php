<?php
/**
 * Spam report capture and handling.
 *
 * HivePress's built-in "Report listing" form only sends an email. HiveShield
 * captures each report when that email is sent, stores it, and builds a queue.
 *
 * @package HiveShield
 */

defined( 'ABSPATH' ) || exit;

/**
 * Listing reports.
 */
class HiveShield_Reports {

	const META_REPORT_PREV = '_hiveshield_report_prev_status';
	const META_AUTO        = '_hiveshield_auto_hidden';

	/**
	 * Cached pending count.
	 *
	 * @var int|null
	 */
	private static $pending_count = null;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'hivepress/v1/emails/listing_report/send', array( __CLASS__, 'capture_native_report' ) );
		add_filter( 'hivepress/v1/emails/listing_report', array( __CLASS__, 'maybe_suppress_native_email' ), 20 );
	}

	/**
	 * Reads the listing and details from the tokens of HivePress's report email.
	 *
	 * @param mixed $tokens Email tokens.
	 * @return array|null
	 */
	private static function read_tokens( $tokens ) {
		if ( ! is_array( $tokens ) || empty( $tokens['listing'] ) || ! is_object( $tokens['listing'] ) || ! is_callable( array( $tokens['listing'], 'get_id' ) ) ) {
			return null;
		}

		return array(
			'listing_id' => (int) $tokens['listing']->get_id(),
			'details'    => isset( $tokens['report_details'] ) ? (string) $tokens['report_details'] : '',
		);
	}

	/**
	 * Stores a report sent through the HivePress report form.
	 *
	 * @param object $email HivePress email object.
	 */
	public static function capture_native_report( $email ) {
		if ( ! is_object( $email ) || ! is_callable( array( $email, 'get_tokens' ) ) ) {
			return;
		}

		$data = self::read_tokens( $email->get_tokens() );

		if ( $data && $data['listing_id'] ) {
			self::add_report( $data['listing_id'], get_current_user_id(), $data['details'] );
		}
	}

	/**
	 * Empties the default HivePress report email when HiveShield sends its own alert.
	 *
	 * @param array $args Email properties.
	 * @return array
	 */
	public static function maybe_suppress_native_email( $args ) {
		if ( ! is_array( $args ) || ! HiveShield_Settings::get( 'notify_enabled' ) || ! HiveShield_Settings::get( 'suppress_native_email' ) ) {
			return $args;
		}

		// Only suppress when the report can actually be captured.
		$tokens = isset( $args['tokens'] ) ? $args['tokens'] : null;

		if ( self::read_tokens( $tokens ) ) {
			$args['body'] = '';
		}

		return $args;
	}

	/**
	 * Stores a report.
	 *
	 * @param int    $listing_id  Listing ID.
	 * @param int    $reporter_id Reporting user ID.
	 * @param string $details     Report text.
	 * @return int Report ID, or 0 if ignored.
	 */
	public static function add_report( $listing_id, $reporter_id, $details = '' ) {
		global $wpdb;

		$listing_id  = (int) $listing_id;
		$reporter_id = (int) $reporter_id;
		$post        = get_post( $listing_id );

		if ( ! $post || 'hp_listing' !== $post->post_type ) {
			return 0;
		}

		$vendor_user = (int) $post->post_author;

		if ( $reporter_id && $reporter_id === $vendor_user ) {
			return 0;
		}

		$table = HiveShield_Blocklist::table( 'reports' );

		if ( $reporter_id ) {
			$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE listing_id = %d AND reporter_id = %d AND status = 'pending' LIMIT 1", $listing_id, $reporter_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			if ( $exists ) {
				return 0;
			}
		}

		$ok = $wpdb->insert(
			$table,
			array(
				'listing_id'     => $listing_id,
				'vendor_user_id' => $vendor_user,
				'reporter_id'    => $reporter_id,
				'details'        => sanitize_textarea_field( (string) $details ),
				'status'         => 'pending',
				'created_at'     => HiveShield_Blocklist::now(),
			),
			array( '%d', '%d', '%d', '%s', '%s', '%s' )
		);

		if ( ! $ok ) {
			return 0;
		}

		$report_id           = (int) $wpdb->insert_id;
		self::$pending_count = null;
		$auto_hidden         = false;
		$threshold           = absint( HiveShield_Settings::get( 'report_threshold' ) );

		if ( $threshold > 0 && 'publish' === $post->post_status && ! user_can( $vendor_user, 'manage_options' ) && self::count_distinct_reporters( $listing_id ) >= $threshold ) {
			$auto_hidden = self::hide_listing( $listing_id, true );
		}

		HiveShield_Blocklist::log(
			'report_received',
			array(
				'actor_id'       => $reporter_id,
				'target_user_id' => $vendor_user,
				'listing_id'     => $listing_id,
				'details'        => $auto_hidden ? __( 'Listing auto-hidden: report threshold reached.', 'hiveshield' ) : '',
			)
		);

		/**
		 * Fires when a listing report has been stored.
		 *
		 * @param int    $report_id   Report ID.
		 * @param int    $listing_id  Listing ID.
		 * @param int    $reporter_id Reporter user ID.
		 * @param string $details     Report text.
		 */
		do_action( 'hiveshield_report_received', $report_id, $listing_id, $reporter_id, $details );

		HiveShield_Notifier::maybe_send_instant( $report_id, $auto_hidden );

		return $report_id;
	}

	/**
	 * Gets one report.
	 *
	 * @param int $id Report ID.
	 * @return object|null
	 */
	public static function get_report( $id ) {
		global $wpdb;

		$table = HiveShield_Blocklist::table( 'reports' );

		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", (int) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Hides a listing because of reports.
	 *
	 * @param int  $listing_id Listing ID.
	 * @param bool $auto       True if hidden automatically by the threshold.
	 * @return bool
	 */
	public static function hide_listing( $listing_id, $auto = false ) {
		$post = get_post( (int) $listing_id );

		if ( ! $post || 'hp_listing' !== $post->post_type ) {
			return false;
		}

		if ( ! in_array( $post->post_status, array( 'publish', 'pending' ), true ) ) {
			return true;
		}

		update_post_meta( $post->ID, self::META_REPORT_PREV, $post->post_status );

		if ( $auto ) {
			update_post_meta( $post->ID, self::META_AUTO, 1 );
		}

		$result = wp_update_post(
			array(
				'ID'          => $post->ID,
				'post_status' => 'draft',
			),
			true
		);

		return ! is_wp_error( $result );
	}

	/**
	 * Restores a listing hidden because of reports.
	 *
	 * @param int $listing_id Listing ID.
	 */
	public static function restore_listing( $listing_id ) {
		$post = get_post( (int) $listing_id );

		if ( ! $post ) {
			return;
		}

		$prev = get_post_meta( $post->ID, self::META_REPORT_PREV, true );

		if ( 'draft' === $post->post_status && in_array( $prev, array( 'publish', 'pending' ), true ) ) {
			wp_update_post(
				array(
					'ID'          => $post->ID,
					'post_status' => $prev,
				)
			);
		}

		delete_post_meta( $post->ID, self::META_REPORT_PREV );
		delete_post_meta( $post->ID, self::META_AUTO );
	}

	/**
	 * Sets the status of all pending reports of a listing.
	 *
	 * @param int      $listing_id Listing ID.
	 * @param string   $status     New status.
	 * @param int|null $actor_id   Actor.
	 */
	private static function set_status_for_listing( $listing_id, $status, $actor_id = null ) {
		global $wpdb;

		$table = HiveShield_Blocklist::table( 'reports' );
		$actor = null === $actor_id ? get_current_user_id() : (int) $actor_id;

		$wpdb->query( $wpdb->prepare( "UPDATE $table SET status = %s, handled_by = %d, handled_at = %s WHERE listing_id = %d AND status = 'pending'", $status, $actor, HiveShield_Blocklist::now(), (int) $listing_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		self::$pending_count = null;
	}

	/**
	 * Dismisses the pending reports of a listing.
	 *
	 * @param int      $listing_id Listing ID.
	 * @param int|null $actor_id   Actor.
	 * @return bool
	 */
	public static function dismiss( $listing_id, $actor_id = null ) {
		$listing_id = (int) $listing_id;

		self::set_status_for_listing( $listing_id, 'dismissed', $actor_id );

		if ( get_post_meta( $listing_id, self::META_AUTO, true ) ) {
			self::restore_listing( $listing_id );
		}

		HiveShield_Blocklist::log(
			'report_dismissed',
			array(
				'target_user_id' => (int) get_post_field( 'post_author', $listing_id ),
				'listing_id'     => $listing_id,
			)
		);

		return true;
	}

	/**
	 * Hides a reported listing and closes its pending reports.
	 *
	 * @param int      $listing_id Listing ID.
	 * @param int|null $actor_id   Actor.
	 * @return bool
	 */
	public static function hide( $listing_id, $actor_id = null ) {
		$listing_id = (int) $listing_id;

		if ( ! self::hide_listing( $listing_id, false ) ) {
			return false;
		}

		self::set_status_for_listing( $listing_id, 'hidden', $actor_id );

		HiveShield_Blocklist::log(
			'listing_hidden',
			array(
				'target_user_id' => (int) get_post_field( 'post_author', $listing_id ),
				'listing_id'     => $listing_id,
			)
		);

		return true;
	}

	/**
	 * Closes the pending reports against a user (used when the user is blocked).
	 *
	 * @param int      $user_id  Vendor user ID.
	 * @param string   $status   New status.
	 * @param int|null $actor_id Actor.
	 */
	public static function resolve_for_user( $user_id, $status, $actor_id = null ) {
		global $wpdb;

		$table = HiveShield_Blocklist::table( 'reports' );
		$actor = null === $actor_id ? get_current_user_id() : (int) $actor_id;

		$wpdb->query( $wpdb->prepare( "UPDATE $table SET status = %s, handled_by = %d, handled_at = %s WHERE vendor_user_id = %d AND status = 'pending'", $status, $actor, HiveShield_Blocklist::now(), (int) $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		self::$pending_count = null;
	}

	/**
	 * Number of pending reports against a user.
	 *
	 * @param int $user_id Vendor user ID.
	 * @return int
	 */
	public static function count_pending_for_user( $user_id ) {
		global $wpdb;

		$table = HiveShield_Blocklist::table( 'reports' );

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE vendor_user_id = %d AND status = 'pending'", (int) $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Number of listings with pending reports.
	 *
	 * @return int
	 */
	public static function count_pending_listings() {
		global $wpdb;

		if ( null === self::$pending_count ) {
			$table               = HiveShield_Blocklist::table( 'reports' );
			self::$pending_count = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT listing_id) FROM $table WHERE status = 'pending'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		return self::$pending_count;
	}

	/**
	 * Number of different users with a pending report on a listing.
	 *
	 * @param int $listing_id Listing ID.
	 * @return int
	 */
	public static function count_distinct_reporters( $listing_id ) {
		global $wpdb;

		$table = HiveShield_Blocklist::table( 'reports' );

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT reporter_id) FROM $table WHERE listing_id = %d AND status = 'pending'", (int) $listing_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Pending reports grouped by listing.
	 *
	 * @param int $listing_id Optional listing filter.
	 * @param int $limit      Max rows.
	 * @return array
	 */
	public static function get_pending_groups( $listing_id = 0, $limit = 200 ) {
		global $wpdb;

		$table = HiveShield_Blocklist::table( 'reports' );
		$where = "status = 'pending'";
		$args  = array();

		if ( $listing_id ) {
			$where .= ' AND listing_id = %d';
			$args[] = (int) $listing_id;
		}

		$sql = "SELECT listing_id, vendor_user_id, COUNT(*) AS total, COUNT(DISTINCT reporter_id) AS reporters, MAX(created_at) AS latest FROM $table WHERE $where GROUP BY listing_id, vendor_user_id ORDER BY latest DESC LIMIT " . (int) $limit;

		if ( $args ) {
			$sql = $wpdb->prepare( $sql, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}

		return $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Pending reports of one listing, newest first.
	 *
	 * @param int $listing_id Listing ID.
	 * @param int $limit      Max rows.
	 * @return array
	 */
	public static function get_reports_for_listing( $listing_id, $limit = 5 ) {
		global $wpdb;

		$table = HiveShield_Blocklist::table( 'reports' );

		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE listing_id = %d AND status = 'pending' ORDER BY created_at DESC LIMIT %d", (int) $listing_id, (int) $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Recently handled reports.
	 *
	 * @param int $limit Max rows.
	 * @return array
	 */
	public static function get_handled( $limit = 100 ) {
		global $wpdb;

		$table = HiveShield_Blocklist::table( 'reports' );

		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE status <> 'pending' ORDER BY handled_at DESC, id DESC LIMIT %d", (int) $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
