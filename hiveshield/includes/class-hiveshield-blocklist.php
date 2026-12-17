<?php
/**
 * Blocklist data layer: hashed identifiers, block records and the activity log.
 *
 * @package HiveShield
 */

defined( 'ABSPATH' ) || exit;

/**
 * Database access for blocks and identifiers.
 */
class HiveShield_Blocklist {

	/**
	 * Full table name.
	 *
	 * @param string $key blocks|identifiers|reports|log.
	 * @return string
	 */
	public static function table( $key ) {
		global $wpdb;

		return $wpdb->prefix . 'hiveshield_' . $key;
	}

	/**
	 * Current UTC time in MySQL format.
	 *
	 * @return string
	 */
	public static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Secret key used for hashing identifiers.
	 *
	 * @return string
	 */
	public static function get_salt() {
		$salt = get_option( 'hiveshield_salt' );

		if ( ! $salt ) {
			add_option( 'hiveshield_salt', wp_generate_password( 64, true, true ), '', 'no' );
			$salt = get_option( 'hiveshield_salt' );
		}

		return (string) $salt;
	}

	/**
	 * Normalizes an identifier so that trivial variations match.
	 *
	 * @param string $type  email|phone|username.
	 * @param string $value Raw value.
	 * @return string Empty string if the value is unusable.
	 */
	public static function normalize( $type, $value ) {
		$value = trim( (string) $value );

		if ( '' === $value ) {
			return '';
		}

		if ( 'email' === $type ) {
			$value = strtolower( $value );
			$at    = strrpos( $value, '@' );

			if ( false === $at || 0 === $at ) {
				return '';
			}

			$local  = substr( $value, 0, $at );
			$domain = substr( $value, $at + 1 );
			$plus   = strpos( $local, '+' );

			if ( false !== $plus && $plus > 0 ) {
				$local = substr( $local, 0, $plus );
			}

			if ( 'googlemail.com' === $domain ) {
				$domain = 'gmail.com';
			}

			if ( 'gmail.com' === $domain ) {
				$local = str_replace( '.', '', $local );
			}

			$value = $local . '@' . $domain;
		} elseif ( 'phone' === $type ) {
			$digits = preg_replace( '/\D+/', '', $value );

			if ( strlen( $digits ) < 8 ) {
				return '';
			}

			// The last 8 digits ignore country codes and trunk prefixes.
			$value = substr( $digits, -8 );
		} else {
			$value = strtolower( $value );
		}

		/**
		 * Filters a normalized identifier.
		 *
		 * @param string $value Normalized value.
		 * @param string $type  Identifier type.
		 */
		return (string) apply_filters( 'hiveshield_normalize_identifier', $value, $type );
	}

	/**
	 * One-way keyed hash of a normalized identifier.
	 *
	 * @param string $type  Identifier type.
	 * @param string $value Raw value.
	 * @return string Empty string if the value is unusable.
	 */
	public static function make_hash( $type, $value ) {
		$normalized = self::normalize( $type, $value );

		if ( '' === $normalized ) {
			return '';
		}

		return hash_hmac( 'sha256', $type . '|' . $normalized, self::get_salt() );
	}

	/**
	 * Masks an email for display (j***@example.com).
	 *
	 * @param string $email Email.
	 * @return string
	 */
	public static function mask_email( $email ) {
		$email = (string) $email;
		$at    = strrpos( $email, '@' );

		if ( false === $at || $at < 1 ) {
			return '***';
		}

		return substr( $email, 0, 1 ) . '***' . substr( $email, $at );
	}

	/**
	 * Inserts a block record.
	 *
	 * @param array $data Column values.
	 * @return int Block ID or 0.
	 */
	public static function insert_block( array $data ) {
		global $wpdb;

		$ok = $wpdb->insert(
			self::table( 'blocks' ),
			array(
				'user_id'    => (int) $data['user_id'],
				'label'      => (string) $data['label'],
				'reason'     => (string) $data['reason'],
				'block_type' => (string) $data['block_type'],
				'source'     => (string) $data['source'],
				'status'     => 'active',
				'expires_at' => $data['expires_at'],
				'created_by' => (int) $data['created_by'],
				'created_at' => self::now(),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
		);

		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Gets a block record.
	 *
	 * @param int $id Block ID.
	 * @return object|null
	 */
	public static function get_block( $id ) {
		global $wpdb;

		$table = self::table( 'blocks' );

		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", (int) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Adds a hashed identifier to a block.
	 *
	 * @param int    $block_id Block ID.
	 * @param string $type     Identifier type.
	 * @param string $hash     Hash.
	 */
	public static function add_identifier( $block_id, $type, $hash ) {
		global $wpdb;

		$wpdb->insert(
			self::table( 'identifiers' ),
			array(
				'block_id' => (int) $block_id,
				'id_type'  => $type,
				'id_hash'  => $hash,
			),
			array( '%d', '%s', '%s' )
		);
	}

	/**
	 * Removes all identifiers of a block.
	 *
	 * @param int $block_id Block ID.
	 */
	public static function delete_identifiers( $block_id ) {
		global $wpdb;

		$wpdb->delete( self::table( 'identifiers' ), array( 'block_id' => (int) $block_id ), array( '%d' ) );
	}

	/**
	 * Whether a block record is currently in force.
	 *
	 * @param object|null $block Block row.
	 * @return bool
	 */
	public static function is_active( $block ) {
		if ( ! $block || 'active' !== $block->status ) {
			return false;
		}

		if ( ! empty( $block->expires_at ) && strtotime( $block->expires_at . ' UTC' ) <= time() ) {
			return false;
		}

		return true;
	}

	/**
	 * Finds an active block matching any of the given [type, hash] pairs.
	 *
	 * @param array $pairs List of array( type, hash ).
	 * @return object|null
	 */
	public static function find_active_block( array $pairs ) {
		global $wpdb;

		$conditions = array();
		$args       = array();

		foreach ( $pairs as $pair ) {
			if ( empty( $pair[0] ) || empty( $pair[1] ) ) {
				continue;
			}

			$conditions[] = '(i.id_type = %s AND i.id_hash = %s)';
			$args[]       = $pair[0];
			$args[]       = $pair[1];
		}

		if ( ! $conditions ) {
			return null;
		}

		$blocks      = self::table( 'blocks' );
		$identifiers = self::table( 'identifiers' );
		$args[]      = self::now();

		$sql = "SELECT b.* FROM $blocks b INNER JOIN $identifiers i ON i.block_id = b.id WHERE b.status = 'active' AND (" . implode( ' OR ', $conditions ) . ') AND (b.expires_at IS NULL OR b.expires_at > %s) ORDER BY b.id DESC LIMIT 1';

		return $wpdb->get_row( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Writes an activity log entry.
	 *
	 * @param string $action Action key.
	 * @param array  $args   actor_id, target_user_id, target_label, listing_id, details.
	 */
	public static function log( $action, array $args = array() ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'actor_id'       => get_current_user_id(),
				'target_user_id' => 0,
				'target_label'   => '',
				'listing_id'     => 0,
				'details'        => '',
			)
		);

		$wpdb->insert(
			self::table( 'log' ),
			array(
				'action'         => substr( (string) $action, 0, 40 ),
				'actor_id'       => (int) $args['actor_id'],
				'target_user_id' => (int) $args['target_user_id'],
				'target_label'   => substr( (string) $args['target_label'], 0, 191 ),
				'listing_id'     => (int) $args['listing_id'],
				'details'        => (string) $args['details'],
				'created_at'     => self::now(),
			),
			array( '%s', '%d', '%d', '%s', '%d', '%s', '%s' )
		);
	}
}
