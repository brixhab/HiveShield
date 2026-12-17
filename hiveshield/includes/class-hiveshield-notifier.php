<?php
/**
 * Email alerts for reported listings.
 *
 * @package HiveShield
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sends report alerts and the daily digest.
 */
class HiveShield_Notifier {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'hiveshield_daily', array( __CLASS__, 'send_digest' ) );
	}

	/**
	 * Sends an instant alert if configured.
	 *
	 * @param int  $report_id   Report ID.
	 * @param bool $auto_hidden Whether the listing was auto-hidden.
	 */
	public static function maybe_send_instant( $report_id, $auto_hidden = false ) {
		if ( ! HiveShield_Settings::get( 'notify_enabled' ) || 'instant' !== HiveShield_Settings::get( 'notify_mode' ) ) {
			return;
		}

		$report = HiveShield_Reports::get_report( $report_id );

		if ( ! $report ) {
			return;
		}

		$listing    = get_post( $report->listing_id );
		$title      = $listing ? get_the_title( $listing ) : '#' . (int) $report->listing_id;
		$vendor     = get_userdata( (int) $report->vendor_user_id );
		$reporter   = $report->reporter_id ? get_userdata( (int) $report->reporter_id ) : false;
		$queue_url  = admin_url( 'admin.php?page=hiveshield-reports&listing_id=' . (int) $report->listing_id );
		$reporters  = HiveShield_Reports::count_distinct_reporters( $report->listing_id );
		$site_name  = wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES );

		/* translators: 1: site name, 2: listing title. */
		$subject = sprintf( __( '[%1$s] Listing reported: %2$s', 'hiveshield' ), $site_name, $title );

		$html  = '<p>' . esc_html__( 'A listing was reported as spam or abuse.', 'hiveshield' ) . '</p>';
		$html .= '<table cellpadding="4" style="border-collapse:collapse">';
		$html .= '<tr><td><strong>' . esc_html__( 'Listing', 'hiveshield' ) . '</strong></td><td>';
		$html .= $listing ? '<a href="' . esc_url( get_permalink( $listing ) ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );
		$html .= '</td></tr>';
		$html .= '<tr><td><strong>' . esc_html__( 'Vendor', 'hiveshield' ) . '</strong></td><td>';
		$html .= $vendor ? esc_html( $vendor->display_name . ' (' . $vendor->user_login . ', ' . $vendor->user_email . ')' ) : esc_html__( 'Account no longer exists', 'hiveshield' );
		$html .= '</td></tr>';
		$html .= '<tr><td><strong>' . esc_html__( 'Reported by', 'hiveshield' ) . '</strong></td><td>';
		$html .= $reporter ? esc_html( $reporter->display_name . ' (' . $reporter->user_login . ')' ) : '&mdash;';
		$html .= '</td></tr>';
		$html .= '<tr><td><strong>' . esc_html__( 'Different reporters so far', 'hiveshield' ) . '</strong></td><td>' . (int) $reporters . '</td></tr>';
		$html .= '</table>';

		if ( '' !== trim( (string) $report->details ) ) {
			$html .= '<p><strong>' . esc_html__( 'Details', 'hiveshield' ) . '</strong><br>' . nl2br( esc_html( $report->details ) ) . '</p>';
		}

		if ( $auto_hidden ) {
			$html .= '<p><em>' . esc_html__( 'The listing was hidden automatically because the report threshold was reached.', 'hiveshield' ) . '</em></p>';
		}

		$html .= '<p><a href="' . esc_url( $queue_url ) . '">' . esc_html__( 'Review this listing and block the vendor', 'hiveshield' ) . '</a></p>';

		self::send( $subject, $html, $report );
	}

	/**
	 * Sends the daily digest of new pending reports.
	 */
	public static function send_digest() {
		global $wpdb;

		if ( ! HiveShield_Settings::get( 'notify_enabled' ) || 'digest' !== HiveShield_Settings::get( 'notify_mode' ) ) {
			return;
		}

		$table = HiveShield_Blocklist::table( 'reports' );
		$since = get_option( 'hiveshield_last_digest' );
		$since = $since ? $since : gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$now   = HiveShield_Blocklist::now();

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT listing_id, COUNT(*) AS total FROM $table WHERE status = 'pending' AND created_at > %s GROUP BY listing_id ORDER BY total DESC LIMIT 100", $since ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		update_option( 'hiveshield_last_digest', $now, false );

		if ( ! $rows ) {
			return;
		}

		$site_name = wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES );

		/* translators: 1: site name, 2: number of listings. */
		$subject = sprintf( _n( '[%1$s] %2$d reported listing to review', '[%1$s] %2$d reported listings to review', count( $rows ), 'hiveshield' ), $site_name, count( $rows ) );

		$html = '<p>' . esc_html__( 'New spam reports since the last digest:', 'hiveshield' ) . '</p><ul>';

		foreach ( $rows as $row ) {
			$title = get_the_title( (int) $row->listing_id );
			$title = '' !== $title ? $title : '#' . (int) $row->listing_id;
			$url   = admin_url( 'admin.php?page=hiveshield-reports&listing_id=' . (int) $row->listing_id );

			/* translators: %d: number of reports. */
			$html .= '<li><a href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a> &ndash; ' . esc_html( sprintf( _n( '%d report', '%d reports', (int) $row->total, 'hiveshield' ), (int) $row->total ) ) . '</li>';
		}

		$html .= '</ul><p><a href="' . esc_url( admin_url( 'admin.php?page=hiveshield-reports' ) ) . '">' . esc_html__( 'Open the reports queue', 'hiveshield' ) . '</a></p>';

		self::send( $subject, $html, null );
	}

	/**
	 * Sends an HTML email to the configured recipients.
	 *
	 * @param string      $subject Subject.
	 * @param string      $html    HTML body.
	 * @param object|null $report  Report row, if any.
	 */
	private static function send( $subject, $html, $report ) {
		/**
		 * Filters the alert email before it is sent.
		 *
		 * @param array       $email  to, subject, message, headers.
		 * @param object|null $report Report row, or null for digests.
		 */
		$email = apply_filters(
			'hiveshield_alert_email',
			array(
				'to'      => HiveShield_Settings::get_recipients(),
				'subject' => $subject,
				'message' => $html,
				'headers' => array( 'Content-Type: text/html; charset=UTF-8' ),
			),
			$report
		);

		if ( empty( $email['to'] ) ) {
			return;
		}

		wp_mail( $email['to'], $email['subject'], $email['message'], $email['headers'] );
	}
}
