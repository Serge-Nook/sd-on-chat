<?php
/**
 * User profile: site-wide nickname (display name) and avatar.
 *
 * @package SDONChat
 */

defined( 'ABSPATH' ) || exit;

/**
 * Nickname and avatar changes with the admin-defined interval.
 */
class WPSiteChat_Profile {

	const DIR  = 'sd-on-chat-avatars';
	const SIZE = 256;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'pre_get_avatar_data', array( __CLASS__, 'avatar' ), 20, 2 );
		add_action( 'delete_user', array( __CLASS__, 'delete_file' ) );
		add_action( 'wpmu_delete_user', array( __CLASS__, 'delete_file' ) );
	}

	/**
	 * User ID from anything get_avatar() accepts.
	 *
	 * @param mixed $id_or_email User ID, e-mail, WP_User, WP_Post or WP_Comment.
	 * @return int
	 */
	public static function user_id_from( $id_or_email ) {
		if ( is_numeric( $id_or_email ) ) {
			return (int) $id_or_email;
		}
		if ( $id_or_email instanceof WP_User ) {
			return (int) $id_or_email->ID;
		}
		if ( $id_or_email instanceof WP_Post ) {
			return (int) $id_or_email->post_author;
		}
		if ( $id_or_email instanceof WP_Comment ) {
			return (int) $id_or_email->user_id;
		}
		if ( is_string( $id_or_email ) && is_email( $id_or_email ) ) {
			$user = get_user_by( 'email', $id_or_email );
			return $user ? (int) $user->ID : 0;
		}
		return 0;
	}

	/**
	 * Uploaded avatar wins over Gravatar and social network avatars.
	 *
	 * @param array $args        Avatar data.
	 * @param mixed $id_or_email Avatar owner.
	 * @return array
	 */
	public static function avatar( $args, $id_or_email ) {
		if ( ! empty( $args['force_default'] ) ) {
			return $args;
		}
		$url = self::avatar_url( self::user_id_from( $id_or_email ) );
		if ( $url ) {
			$args['url']          = $url;
			$args['found_avatar'] = true;
		}
		return $args;
	}

	/**
	 * Avatar folder.
	 *
	 * @param bool $url URL instead of path.
	 * @return string
	 */
	private static function dir( $url = false ) {
		$up = wp_upload_dir( null, false );
		return trailingslashit( $url ? $up['baseurl'] : $up['basedir'] ) . self::DIR;
	}

	/**
	 * Uploaded avatar URL or ''.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	public static function avatar_url( $user_id ) {
		$file = $user_id ? (string) get_user_meta( $user_id, 'wpsitechat_avatar', true ) : '';
		return '' === $file ? '' : self::dir( true ) . '/' . rawurlencode( basename( $file ) );
	}

	/**
	 * Time when the next change is allowed (0 = now).
	 *
	 * @param int    $user_id User ID.
	 * @param string $what    nick|avatar.
	 * @return int
	 */
	public static function next_change( $user_id, $what ) {
		$hours = (int) WPSiteChat_Settings::get( 'profile_interval' );
		if ( ! $hours || user_can( $user_id, 'manage_options' ) ) {
			return 0;
		}
		$next = (int) get_user_meta( $user_id, 'wpsitechat_' . $what . '_changed', true ) + $hours * HOUR_IN_SECONDS;
		return $next > time() ? $next : 0;
	}

	/**
	 * Profile state for the client.
	 *
	 * @param int $user_id User ID.
	 * @return array
	 */
	public static function info( $user_id ) {
		return array(
			'nick'          => (bool) WPSiteChat_Settings::get( 'profile_nick' ),
			'avatar'        => (bool) WPSiteChat_Settings::get( 'profile_avatar' ),
			'custom_avatar' => '' !== self::avatar_url( $user_id ),
			'next_nick'     => self::next_change( $user_id, 'nick' ),
			'next_avatar'   => self::next_change( $user_id, 'avatar' ),
			'max_avatar_kb' => self::max_kb(),
		);
	}

	/**
	 * Avatar size limit in KB.
	 *
	 * @return int
	 */
	private static function max_kb() {
		$kb = (int) WPSiteChat_Settings::get( 'avatar_max_kb' );
		return $kb ? $kb : (int) WPSiteChat_Settings::get( 'max_file_mb' ) * 1024;
	}

	/**
	 * "Try again later" error.
	 *
	 * @param int $next Allowed time.
	 * @return WP_Error
	 */
	private static function wait_error( $next ) {
		/* translators: %s: date and time. */
		return new WP_Error( 'wpsitechat_profile_wait', sprintf( __( 'You can change it again after %s.', 'sd-on-chat' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next ) ), array( 'status' => 429 ) );
	}

	/**
	 * Whether a nickname belongs to another user.
	 *
	 * @param string $name    Nickname.
	 * @param int    $user_id Current user.
	 * @return bool
	 */
	public static function taken( $name, $user_id ) {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE ID <> %d AND ( display_name = %s OR user_login = %s ) LIMIT 1', $wpdb->users, $user_id, $name, $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Changes the site-wide display name.
	 *
	 * @param int    $user_id User ID.
	 * @param string $name    New nickname.
	 * @return true|WP_Error
	 */
	public static function set_nick( $user_id, $name ) {
		if ( ! WPSiteChat_Settings::get( 'profile_nick' ) ) {
			return new WP_Error( 'wpsitechat_profile_off', __( 'Changing the nickname is disabled.', 'sd-on-chat' ), array( 'status' => 403 ) );
		}
		$user = get_userdata( $user_id );
		$name = trim( preg_replace( '/\s+/u', ' ', sanitize_text_field( (string) $name ) ) );
		if ( ! $user || $name === $user->display_name ) {
			return true;
		}
		$len = mb_strlen( $name );
		if ( $len < 2 || $len > 32 ) {
			return new WP_Error( 'wpsitechat_nick', __( 'The nickname must be 2 to 32 characters long.', 'sd-on-chat' ), array( 'status' => 400 ) );
		}
		if ( ! preg_match( '/^[\p{L}\p{N}][\p{L}\p{N} ._\-]*$/u', $name ) ) {
			return new WP_Error( 'wpsitechat_nick', __( 'The nickname may contain letters, digits, spaces and . _ -', 'sd-on-chat' ), array( 'status' => 400 ) );
		}
		if ( WPSiteChat_Messages::censor( $name ) !== $name ) {
			return new WP_Error( 'wpsitechat_nick', __( 'This nickname is not allowed.', 'sd-on-chat' ), array( 'status' => 400 ) );
		}
		if ( self::taken( $name, $user_id ) ) {
			return new WP_Error( 'wpsitechat_nick_taken', __( 'This nickname is already taken.', 'sd-on-chat' ), array( 'status' => 409 ) );
		}
		$next = self::next_change( $user_id, 'nick' );
		if ( $next ) {
			return self::wait_error( $next );
		}
		$result = wp_update_user(
			array(
				'ID'           => $user_id,
				'display_name' => $name,
				'nickname'     => $name,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		update_user_meta( $user_id, 'wpsitechat_nick_changed', time() );
		WPSiteChat_Moderation::log( $user_id, 'nick', $user_id, 0, $user->display_name . ' → ' . $name );
		return true;
	}

	/**
	 * Saves an uploaded avatar, cropped to a square.
	 *
	 * @param int   $user_id User ID.
	 * @param array $file    Entry of $_FILES.
	 * @return true|WP_Error
	 */
	public static function set_avatar( $user_id, array $file ) {
		if ( ! WPSiteChat_Settings::get( 'profile_avatar' ) ) {
			return new WP_Error( 'wpsitechat_profile_off', __( 'Changing the avatar is disabled.', 'sd-on-chat' ), array( 'status' => 403 ) );
		}
		$next = self::next_change( $user_id, 'avatar' );
		if ( $next ) {
			return self::wait_error( $next );
		}
		if ( ! empty( $file['error'] ) || empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'wpsitechat_upload', __( 'The file could not be uploaded.', 'sd-on-chat' ), array( 'status' => 400 ) );
		}
		$max = self::max_kb();
		if ( $max && (int) $file['size'] > $max * 1024 ) {
			/* translators: %d: size in KB. */
			return new WP_Error( 'wpsitechat_size', sprintf( __( 'The avatar must not be larger than %d KB.', 'sd-on-chat' ), $max ), array( 'status' => 413 ) );
		}
		$mimes = array(
			'jpg|jpeg' => 'image/jpeg',
			'png'      => 'image/png',
			'gif'      => 'image/gif',
			'webp'     => 'image/webp',
		);
		$check = wp_check_filetype_and_ext( $file['tmp_name'], (string) $file['name'], $mimes );
		$info  = $check['type'] ? @getimagesize( $file['tmp_name'] ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid images.
		if ( ! $info ) {
			return new WP_Error( 'wpsitechat_type', __( 'Upload a JPG, PNG, GIF or WebP image.', 'sd-on-chat' ), array( 'status' => 415 ) );
		}
		if ( (int) $info[0] * (int) $info[1] > WPSiteChat_Files::MAX_PIXELS ) {
			return new WP_Error( 'wpsitechat_size', __( 'The image is too large.', 'sd-on-chat' ), array( 'status' => 413 ) );
		}
		$editor = wp_get_image_editor( $file['tmp_name'], array( 'mime_type' => $check['type'] ) );
		if ( is_wp_error( $editor ) ) {
			return $editor;
		}
		$editor->resize( self::SIZE, self::SIZE, true );
		$jpeg = 'image/jpeg' === $check['type'];
		$dir  = self::dir();
		$name = $user_id . '-' . strtolower( wp_generate_password( 12, false ) ) . ( $jpeg ? '.jpg' : '.png' );
		wp_mkdir_p( $dir );
		$saved = $editor->save( $dir . '/' . $name, $jpeg ? 'image/jpeg' : 'image/png' );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		self::delete_file( $user_id );
		update_user_meta( $user_id, 'wpsitechat_avatar', basename( $saved['path'] ) );
		update_user_meta( $user_id, 'wpsitechat_avatar_changed', time() );
		WPSiteChat_Moderation::log( $user_id, 'avatar', $user_id );
		return true;
	}

	/**
	 * Deletes the uploaded avatar file and meta.
	 *
	 * @param int $user_id User ID.
	 */
	public static function delete_file( $user_id ) {
		$file = (string) get_user_meta( $user_id, 'wpsitechat_avatar', true );
		if ( '' !== $file && is_file( self::dir() . '/' . basename( $file ) ) ) {
			wp_delete_file( self::dir() . '/' . basename( $file ) );
		}
		delete_user_meta( $user_id, 'wpsitechat_avatar' );
	}

	/**
	 * Removes the uploaded avatar (by the user or a moderator).
	 *
	 * @param int $user_id User ID.
	 * @param int $by      Actor.
	 */
	public static function remove_avatar( $user_id, $by ) {
		self::delete_file( $user_id );
		if ( $by !== $user_id ) {
			WPSiteChat_Moderation::log( $by, 'reset_avatar', $user_id );
		}
	}

	/**
	 * Moderator reset of the nickname to the login.
	 *
	 * @param int $user_id User ID.
	 * @param int $by      Moderator.
	 */
	public static function reset_nick( $user_id, $by ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}
		wp_update_user(
			array(
				'ID'           => $user_id,
				'display_name' => $user->user_login,
				'nickname'     => $user->user_login,
			)
		);
		WPSiteChat_Moderation::log( $by, 'reset_nick', $user_id, 0, $user->display_name . ' → ' . $user->user_login );
	}
}
