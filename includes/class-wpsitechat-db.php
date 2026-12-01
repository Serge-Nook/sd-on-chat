<?php
/**
 * Table names and small DB helpers.
 *
 * @package SDONChat
 */

defined( 'ABSPATH' ) || exit;

/**
 * Database helpers.
 */
class WPSiteChat_DB {

	/**
	 * Full table name.
	 *
	 * @param string $name Short name: conversations, participants, messages, files, bans, link_previews, reports, blocks, modlog.
	 * @return string
	 */
	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'chat_' . $name;
	}

	/**
	 * Current UTC time in MySQL format.
	 *
	 * @param int $offset Seconds to add.
	 * @return string
	 */
	public static function now( $offset = 0 ) {
		return gmdate( 'Y-m-d H:i:s', time() + $offset );
	}

	/**
	 * MySQL UTC datetime to ISO 8601.
	 *
	 * @param string|null $value Datetime.
	 * @return string|null
	 */
	public static function iso( $value ) {
		if ( empty( $value ) || '0000-00-00 00:00:00' === $value ) {
			return null;
		}
		return str_replace( ' ', 'T', $value ) . 'Z';
	}

	/**
	 * Comma-separated list of integers for IN() clauses.
	 *
	 * @param array $ids IDs.
	 * @return string
	 */
	public static function ids( array $ids ) {
		$ids = array_unique( array_map( 'absint', $ids ) );
		$ids = array_filter( $ids );
		return $ids ? implode( ',', $ids ) : '0';
	}

	/**
	 * Bumps the global revision counter (invalidates unread caches).
	 */
	public static function bump() {
		update_option( 'wpsitechat_rev', (int) get_option( 'wpsitechat_rev', 0 ) + 1, true );
	}

	/**
	 * Current revision counter.
	 *
	 * @return int
	 */
	public static function rev() {
		return (int) get_option( 'wpsitechat_rev', 0 );
	}
}
