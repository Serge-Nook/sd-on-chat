<?php
/**
 * Plugin options.
 *
 * @package SDONChat
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores all plugin options in a single array option.
 */
class WPSiteChat_Settings {

	const OPTION = 'wpsitechat_settings';

	const THEMES = array( 'light', 'dark', 'ocean', 'forest', 'sunset', 'aurora', 'neon', 'matrix', 'space', 'fireflies' );

	const ANIMATED_THEMES = array( 'aurora', 'neon', 'matrix', 'space', 'fireflies' );

	/**
	 * Cached option values.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Default values.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'enabled'                  => 1,
			'disabled_roles'           => array(),
			'global_title'             => 'SD-ON',
			'max_length'               => 2000,
			'edit_minutes'             => 15,
			'max_file_mb'              => 10,
			'file_types'               => 'jpg,jpeg,png,gif,webp,pdf,txt,zip,rar,7z,doc,docx,xls,xlsx,ppt,pptx,odt,ods,mp3,ogg,mp4,webm',
			'history_days'             => 0,
			'poll_interval'            => 4,
			'rate_messages'            => 20,
			'link_previews'            => 1,
			'preview_proxy'            => 1,
			'blocked_domains'          => '',
			'nofollow'                 => 1,
			'stopwords_enabled'        => 0,
			'stopwords'                => '',
			'stickers_enabled'         => 1,
			'disabled_collections'     => array(),
			'default_theme'            => 'light',
			'lock_theme'               => 0,
			'disable_animations'       => 0,
			'format_buttons'           => 1,
			'widget_enabled'           => 1,
			'widget_position'          => 'right',
			'widget_color'             => '#2563eb',
			'widget_offset_bottom'     => 20,
			'widget_offset_side'       => 20,
			'hide_widget_on_shortcode' => 1,
			'email_notifications'      => 1,
			'email_delay'              => 15,
			'email_global'             => 0,
			'fcm_enabled'              => 1,
			'fcm_service_account'      => '',
			'android_latest_version'   => '',
			'android_update_message'   => '',
			'delete_on_uninstall'      => 0,
			'sound_default'            => 1,
			'guest_text'               => '',
			'guest_button_text'        => '',
			'guest_button_url'         => '',
			'profile_nick'             => 1,
			'profile_avatar'           => 1,
			'profile_interval'         => 24,
			'avatar_max_kb'            => 2048,
		);
	}

	/**
	 * All values merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$saved       = get_option( self::OPTION, array() );
			self::$cache = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		}
		return self::$cache;
	}

	/**
	 * Single value.
	 *
	 * @param string $key Option key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Saves values (merged into the stored array).
	 *
	 * @param array $values New values.
	 */
	public static function update( array $values ) {
		$all = array_merge( self::all(), $values );
		update_option( self::OPTION, $all );
		self::$cache = null;
	}

	/**
	 * Clears the in-memory cache.
	 */
	public static function flush() {
		self::$cache = null;
	}

	/**
	 * Guest invitation text (HTML).
	 *
	 * @return string
	 */
	public static function guest_text() {
		$text = (string) self::get( 'guest_text' );
		return '' !== trim( $text ) ? $text : '<p>' . esc_html__( 'To join the chat, you need to register', 'sd-on-chat' ) . '</p>';
	}

	/**
	 * Guest button label.
	 *
	 * @return string
	 */
	public static function guest_button_text() {
		$text = (string) self::get( 'guest_button_text' );
		return '' !== trim( $text ) ? $text : __( 'Log in / Register', 'sd-on-chat' );
	}

	/**
	 * Guest button URL.
	 *
	 * @return string
	 */
	public static function guest_button_url() {
		$url = (string) self::get( 'guest_button_url' );
		if ( '' !== trim( $url ) ) {
			return $url;
		}
		$current = home_url( add_query_arg( array() ) );
		return wp_login_url( $current );
	}

	/**
	 * Allowed upload extensions.
	 *
	 * @return string[]
	 */
	public static function file_types() {
		$types = array_filter( array_map( 'trim', explode( ',', strtolower( (string) self::get( 'file_types' ) ) ) ) );
		return array_values( array_diff( $types, WPSiteChat_Files::FORBIDDEN_EXTENSIONS ) );
	}

	/**
	 * Blocked link domains.
	 *
	 * @return string[]
	 */
	public static function blocked_domains() {
		$lines = preg_split( '/[\s,]+/', strtolower( (string) self::get( 'blocked_domains' ) ) );
		$out   = array();
		foreach ( $lines as $line ) {
			$line = preg_replace( '~^[a-z]+://~', '', trim( $line ) );
			$line = preg_replace( '~^www\.~', '', $line );
			$line = trim( strtok( $line, '/' ), '.' );
			if ( '' !== $line ) {
				$out[] = $line;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Stop-word list.
	 *
	 * @return string[]
	 */
	public static function stopwords() {
		$words = preg_split( '/[\r\n,]+/u', (string) self::get( 'stopwords' ) );
		return array_values( array_filter( array_map( 'trim', $words ) ) );
	}
}
