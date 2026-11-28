<?php
/**
 * Access checks.
 *
 * @package SDONChat
 */

defined( 'ABSPATH' ) || exit;

/**
 * Who may use and moderate the chat.
 */
class WPSiteChat_Access {

	/**
	 * Whether a user may use the chat.
	 *
	 * @param int $user_id User ID (0 = current).
	 * @return bool
	 */
	public static function can_chat( $user_id = 0 ) {
		if ( ! WPSiteChat_Settings::get( 'enabled' ) ) {
			return false;
		}
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return false;
		}
		if ( user_can( $user, 'manage_options' ) ) {
			return true;
		}
		$disabled = (array) WPSiteChat_Settings::get( 'disabled_roles' );
		$roles    = (array) $user->roles;
		if ( ! $roles ) {
			return ! in_array( '', $disabled, true );
		}
		return (bool) array_diff( $roles, $disabled );
	}

	/**
	 * Whether a user is a chat moderator or administrator.
	 *
	 * @param int $user_id User ID (0 = current).
	 * @return bool
	 */
	public static function is_moderator( $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		return $user_id && ( user_can( $user_id, 'wpsitechat_moderate' ) || user_can( $user_id, 'manage_options' ) );
	}

	/**
	 * Public user card.
	 *
	 * @param int $user_id User ID.
	 * @return array
	 */
	public static function user_card( $user_id ) {
		static $cache = array();
		$user_id      = (int) $user_id;
		if ( isset( $cache[ $user_id ] ) ) {
			return $cache[ $user_id ];
		}
		$user = $user_id ? get_userdata( $user_id ) : false;
		if ( ! $user ) {
			$card = array(
				'id'     => $user_id,
				'name'   => __( 'Deleted user', 'sd-on-chat' ),
				'avatar' => get_avatar_url( 0, array( 'size' => 64 ) ),
				'online' => false,
			);
		} else {
			$seen = (int) get_user_meta( $user_id, 'wpsitechat_last_seen', true );
			$card = array(
				'id'     => $user_id,
				'name'   => $user->display_name ? $user->display_name : $user->user_login,
				'avatar' => get_avatar_url( $user_id, array( 'size' => 64 ) ),
				'online' => $seen && ( time() - $seen ) < 120,
				'mod'    => self::is_moderator( $user_id ),
			);
		}
		$cache[ $user_id ] = $card;
		return $card;
	}

	/**
	 * Updates "last seen" at most once per minute.
	 *
	 * @param int $user_id User ID.
	 */
	public static function touch( $user_id ) {
		$seen = (int) get_user_meta( $user_id, 'wpsitechat_last_seen', true );
		if ( time() - $seen > 60 ) {
			update_user_meta( $user_id, 'wpsitechat_last_seen', time() );
		}
	}

	/**
	 * User preferences stored in usermeta.
	 *
	 * @param int $user_id User ID.
	 * @return array
	 */
	public static function prefs( $user_id ) {
		$theme = (string) get_user_meta( $user_id, 'wpsitechat_theme', true );
		if ( WPSiteChat_Settings::get( 'lock_theme' ) || ! in_array( $theme, WPSiteChat_Settings::THEMES, true ) ) {
			$theme = (string) WPSiteChat_Settings::get( 'default_theme' );
		}
		$sound  = get_user_meta( $user_id, 'wpsitechat_sound', true );
		$anim   = get_user_meta( $user_id, 'wpsitechat_animations', true );
		$email  = get_user_meta( $user_id, 'wpsitechat_email', true );
		$push   = get_user_meta( $user_id, 'wpsitechat_notifications', true );
		$recent = get_user_meta( $user_id, 'wpsitechat_recent_emoji', true );
		return array(
			'theme'         => $theme,
			'sound'         => '' === $sound ? (bool) WPSiteChat_Settings::get( 'sound_default' ) : (bool) $sound,
			'animations'    => '' === $anim ? true : (bool) $anim,
			'email'         => '' === $email ? true : (bool) $email,
			'notifications' => (bool) $push,
			'recent_emoji'  => is_array( $recent ) ? array_values( $recent ) : array(),
		);
	}
}
