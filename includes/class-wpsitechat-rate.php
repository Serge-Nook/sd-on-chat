<?php
/**
 * Simple per-user rate limiting.
 *
 * @package SDONChat
 */

defined( 'ABSPATH' ) || exit;

/**
 * Fixed-window counters stored in transients.
 */
class WPSiteChat_Rate {

	/**
	 * Registers a hit; returns false when the limit is exceeded.
	 *
	 * @param string $bucket  Bucket name.
	 * @param int    $limit   Max hits per window.
	 * @param int    $window  Window in seconds.
	 * @param int    $user_id User ID (0 = current).
	 * @return bool
	 */
	public static function hit( $bucket, $limit, $window = 60, $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( $limit <= 0 ) {
			return true;
		}
		$key  = 'wpsitechat_rl_' . $bucket . '_' . $user_id;
		$data = get_transient( $key );
		$now  = time();
		if ( ! is_array( $data ) || $data['start'] + $window <= $now ) {
			$data = array(
				'start' => $now,
				'count' => 0,
			);
		}
		++$data['count'];
		set_transient( $key, $data, $window );
		return $data['count'] <= $limit;
	}
}
