<?php
/**
 * Front end: assets, corner widget, [wpsite_chat] shortcode, guest screen.
 *
 * @package SDONChat
 */

defined( 'ABSPATH' ) || exit;

/**
 * Front end.
 */
class WPSiteChat_Frontend {

	/**
	 * Whether a shortcode block was rendered on this page.
	 *
	 * @var bool
	 */
	private static $inline = false;

	/**
	 * Whether the app has been enqueued and localized.
	 *
	 * @var bool
	 */
	private static $enqueued = false;

	/**
	 * Rendering the mobile app page.
	 *
	 * @var bool
	 */
	private static $app = false;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		add_action( 'wp_footer', array( __CLASS__, 'widget' ), 20 );
		add_action( 'wp_head', array( __CLASS__, 'admin_bar_css' ) );
		add_action( 'admin_head', array( __CLASS__, 'admin_bar_css' ) );
		add_shortcode( 'wpsite_chat', array( __CLASS__, 'shortcode' ) );
		add_action( 'template_redirect', array( __CLASS__, 'app_page' ), 0 );
	}

	/**
	 * Full-screen chat page for the mobile app: /?sdon_app=1.
	 */
	public static function app_check() {
		global $wpdb;
		$uid = get_current_user_id();
		if ( ! $uid ) {
			wp_send_json( array( 'login' => false ), 401 );
		}
		$after = isset( $_GET['after'] ) ? absint( wp_unslash( $_GET['after'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$max   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', WPSiteChat_DB::table( 'messages' ) ) );
		$items = array();
		if ( $after && WPSiteChat_Access::can_chat( $uid ) ) {
			$hidden  = WPSiteChat_Chats::hidden_ids( $uid );
			$blocked = WPSiteChat_Moderation::blocked_ids( $uid );
			$skip    = '';
			if ( $hidden ) {
				$skip .= ' AND m.conversation_id NOT IN (' . WPSiteChat_DB::ids( $hidden ) . ')';
			}
			if ( $blocked ) {
				$skip .= ' AND m.sender_id NOT IN (' . WPSiteChat_DB::ids( $blocked ) . ')';
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- integer lists.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT m.conversation_id, MAX(m.id) AS last_id, COUNT(*) AS n FROM %i m INNER JOIN %i p ON p.conversation_id = m.conversation_id AND p.user_id = %d INNER JOIN %i c ON c.id = m.conversation_id WHERE m.id > %d AND m.id > p.last_read_id AND m.sender_id <> %d AND m.deleted_at IS NULL AND m.type <> 'system' AND ( c.type <> 'global' OR FIND_IN_SET( %d, m.mentions ) )" . $skip . ' GROUP BY m.conversation_id ORDER BY last_id DESC LIMIT 30', WPSiteChat_DB::table( 'messages' ), WPSiteChat_DB::table( 'participants' ), $uid, WPSiteChat_DB::table( 'conversations' ), $after, $uid, $uid ) );
			foreach ( $rows as $agg ) {
				$row     = WPSiteChat_Messages::get( (int) $agg->last_id );
				$conv    = WPSiteChat_Chats::get( (int) $agg->conversation_id );
				$sender  = WPSiteChat_Access::user_card( (int) $row->sender_id );
				$items[] = array(
					'id'     => (int) $row->id,
					'cid'    => (int) $row->conversation_id,
					'count'  => (int) $agg->n,
					'title'  => 'group' === $conv->type ? $conv->title : ( 'global' === $conv->type ? WPSiteChat_Settings::get( 'global_title' ) : $sender['name'] ),
					'sender' => $sender['name'],
					'text'   => WPSiteChat_Messages::plain( $row ),
				);
			}
		}
		wp_send_json(
			array(
				'login'  => true,
				'max_id' => $max,
				'items'  => $items,
			)
		);
	}

	/**
	 * Public JSON with the latest Android app version for update warnings: /?sdon_app=version.
	 */
	public static function app_version() {
		wp_send_json(
			array(
				'latest_version' => trim( (string) WPSiteChat_Settings::get( 'android_latest_version' ) ),
				'message'        => trim( (string) WPSiteChat_Settings::get( 'android_update_message' ) ),
			)
		);
	}

	/**
	 * Registers or removes an Android FCM push token: POST /?sdon_app=push.
	 */
	public static function app_push() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'POST' !== $method ) {
			wp_send_json( array( 'ok' => false ), 405 );
		}
		$header = isset( $_SERVER['HTTP_X_SDON_APP'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_SDON_APP'] ) ) ) : '';
		if ( '1' !== $header ) {
			wp_send_json( array( 'ok' => false ), 403 );
		}
		$uid = get_current_user_id();
		if ( ! $uid ) {
			wp_send_json( array( 'login' => false ), 401 );
		}
		if ( ! WPSiteChat_Access::can_chat( $uid ) ) {
			wp_send_json( array( 'ok' => false ), 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- authenticated via session cookie + custom X-SDON-App header.
		$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : 'register';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- authenticated via session cookie + custom X-SDON-App header.
		$token = isset( $_POST['token'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['token'] ) ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- authenticated via session cookie + custom X-SDON-App header.
		$version = isset( $_POST['version'] ) ? sanitize_text_field( wp_unslash( $_POST['version'] ) ) : '';
		if ( 'unregister' === $action ) {
			WPSiteChat_Push::unregister_token( $uid, $token );
			wp_send_json( array( 'ok' => true ) );
		}
		$ok = WPSiteChat_Push::register_token( $uid, $token, $version );
		wp_send_json( array( 'ok' => $ok ), $ok ? 200 : 400 );
	}

	/**
	 * Android app page (?sdon_app=1).
	 */
	public static function app_page() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page switch.
		if ( empty( $_GET['sdon_app'] ) ) {
			return;
		}
		nocache_headers();
		$mode = sanitize_key( wp_unslash( $_GET['sdon_app'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'check' === $mode ) {
			self::app_check();
		}
		if ( 'version' === $mode ) {
			self::app_version();
		}
		if ( 'push' === $mode ) {
			self::app_push();
		}
		header( "Content-Security-Policy: frame-ancestors 'none'; object-src 'none'; base-uri 'self'" );
		$url = self::app_url();
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( $url ) );
			exit;
		}
		self::$app = true;
		self::register();
		$allowed = WPSiteChat_Access::can_chat();
		if ( $allowed ) {
			self::enqueue();
		} else {
			wp_enqueue_style( 'wpsitechat' );
		}
		?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover,interactive-widget=resizes-content">
<meta name="robots" content="noindex">
<title><?php echo esc_html( get_bloginfo( 'name' ) ); ?></title>
		<?php wp_print_styles( 'wpsitechat' ); ?>
<style>html,body{margin:0;min-height:100%;background:#0f1d2f}.wpsc-app-chat{height:100%;overflow:hidden}.wpsc-mode-app{height:100vh!important;height:100dvh!important}.wpsc-app-out{display:block;margin:16px auto;text-align:center;color:#94a3b8}</style>
</head>
<body class="wpsc-app-body<?php echo $allowed ? ' wpsc-app-chat' : ''; ?>">
		<?php
		if ( $allowed ) {
			echo '<div class="wpsc-root wpsc-mode-inline wpsc-mode-app" data-mode="inline" data-theme-force="" data-chat="0"></div>';
			wp_print_scripts( 'wpsitechat-app' );
		} else {
			echo self::guest_screen( 420, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
			echo '<a class="wpsc-app-out" href="' . esc_url( wp_logout_url( $url ) ) . '">' . esc_html__( 'Log out', 'sd-on-chat' ) . '</a>';
		}
		?>
</body>
</html>
		<?php
		exit;
	}

	/**
	 * Address of the app page.
	 *
	 * @return string
	 */
	public static function app_url() {
		return add_query_arg( 'sdon_app', '1', home_url( '/' ) );
	}

	/**
	 * Registers scripts and styles; enqueues them for chat users.
	 */
	public static function register_assets() {
		self::register();
		if ( WPSiteChat_Access::can_chat() ) {
			self::enqueue();
		} elseif ( is_admin_bar_showing() ) {
			self::register();
			wp_enqueue_style( 'wpsitechat' );
		}
	}

	/**
	 * Registers script and style handles (block themes may render shortcodes before wp_enqueue_scripts).
	 */
	public static function register() {
		if ( wp_script_is( 'wpsitechat-app', 'registered' ) ) {
			return;
		}
		$v   = WPSITECHAT_VERSION;
		$url = WPSITECHAT_URL . 'assets/';
		wp_register_style( 'wpsitechat', $url . 'css/chat.css', array(), $v );
		wp_register_script( 'wpsitechat-purify', $url . 'vendor/purify.min.js', array(), '3.5.0', true );
		wp_register_script( 'wpsitechat-core', $url . 'js/core.js', array( 'wpsitechat-purify' ), $v, true );
		wp_register_script( 'wpsitechat-themes', $url . 'js/themes.js', array( 'wpsitechat-core' ), $v, true );
		wp_register_script( 'wpsitechat-pickers', $url . 'js/pickers.js', array( 'wpsitechat-core' ), $v, true );
		wp_register_script( 'wpsitechat-app', $url . 'js/app.js', array( 'wpsitechat-core', 'wpsitechat-themes', 'wpsitechat-pickers' ), $v, true );
	}

	/**
	 * Enqueues the chat app with its configuration.
	 */
	public static function enqueue() {
		if ( self::$enqueued ) {
			return;
		}
		self::$enqueued = true;
		self::register();
		wp_enqueue_style( 'wpsitechat' );
		wp_enqueue_script( 'wpsitechat-app' );
		wp_localize_script( 'wpsitechat-core', 'WPSiteChatConfig', self::config() );
	}

	/**
	 * Client configuration.
	 *
	 * @return array
	 */
	public static function config() {
		$s = WPSiteChat_Settings::all();
		return array(
			'rest'      => esc_url_raw( rest_url( WPSiteChat_REST::NS . '/' ) ),
			'app'       => self::$app,
			'open'      => self::$app && isset( $_GET['c'] ) ? absint( wp_unslash( $_GET['c'] ) ) : 0, // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'logout'    => self::$app ? html_entity_decode( wp_logout_url( self::app_url() ) ) : '',
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'ajax'      => admin_url( 'admin-ajax.php' ),
			'assets'    => WPSITECHAT_URL . 'assets/',
			'version'   => WPSITECHAT_VERSION,
			'me'        => WPSiteChat_REST::me_data(),
			'global_id' => WPSiteChat_Chats::global_id(),
			'settings'  => array(
				'poll'               => max( 2, (int) $s['poll_interval'] ),
				'max_length'         => ( (int) $s['max_length'] > 0 ) ? min( (int) $s['max_length'], WPSiteChat_Messages::HARD_MAX ) : WPSiteChat_Messages::HARD_MAX,
				'edit_minutes'       => (int) $s['edit_minutes'],
				'max_file_mb'        => (float) $s['max_file_mb'],
				'file_types'         => WPSiteChat_Settings::file_types(),
				'link_previews'      => (bool) $s['link_previews'],
				'nofollow'           => (bool) $s['nofollow'],
				'stickers'           => (bool) $s['stickers_enabled'],
				'default_theme'      => $s['default_theme'],
				'lock_theme'         => (bool) $s['lock_theme'],
				'disable_animations' => (bool) $s['disable_animations'],
				'format_buttons'     => (bool) $s['format_buttons'],
				'position'           => 'left' === $s['widget_position'] ? 'left' : 'right',
				'offset_bottom'      => min( 400, (int) $s['widget_offset_bottom'] ),
				'offset_side'        => min( 400, (int) $s['widget_offset_side'] ),
				'color'              => sanitize_hex_color( $s['widget_color'] ) ? sanitize_hex_color( $s['widget_color'] ) : '#2563eb',
				'themes'             => WPSiteChat_Settings::THEMES,
				'animated'           => WPSiteChat_Settings::ANIMATED_THEMES,
			),
			'locale'    => str_replace( '_', '-', determine_locale() ),
			'i18n'      => self::strings(),
		);
	}

	/**
	 * UI strings.
	 *
	 * @return array
	 */
	public static function strings() {
		return array(
			'chats'               => __( 'Chats', 'sd-on-chat' ),
			'open_chat'           => __( 'Open chat', 'sd-on-chat' ),
			'logout'              => __( 'Log out', 'sd-on-chat' ),
			'download'            => __( 'Download', 'sd-on-chat' ),
			'react'               => __( 'Reaction', 'sd-on-chat' ),
			'pin_msg'             => __( 'Pin', 'sd-on-chat' ),
			'unpin_msg'           => __( 'Unpin', 'sd-on-chat' ),
			'search_msgs'         => __( 'Search messages', 'sd-on-chat' ),
			'no_results'          => __( 'Nothing found', 'sd-on-chat' ),
			'share_to'            => __( 'Send to chat', 'sd-on-chat' ),
			'prev'                => __( 'Previous', 'sd-on-chat' ),
			'next'                => __( 'Next', 'sd-on-chat' ),
			'image'               => __( 'Image', 'sd-on-chat' ),
			'profile'             => __( 'Profile', 'sd-on-chat' ),
			'nickname'            => __( 'Nickname', 'sd-on-chat' ),
			'change_avatar'       => __( 'Change avatar', 'sd-on-chat' ),
			'remove_avatar'       => __( 'Remove avatar', 'sd-on-chat' ),
			/* translators: %s: date and time. */
			'next_change'         => __( 'Next change: %s', 'sd-on-chat' ),
			'saved'               => __( 'Saved', 'sd-on-chat' ),
			'reset_nick'          => __( 'Reset nickname', 'sd-on-chat' ),
			'reset_avatar'        => __( 'Reset avatar', 'sd-on-chat' ),
			'close'               => __( 'Close', 'sd-on-chat' ),
			'back'                => __( 'Back', 'sd-on-chat' ),
			'search'              => __( 'Search chats and people…', 'sd-on-chat' ),
			'people'              => __( 'People', 'sd-on-chat' ),
			'no_chats'            => __( 'No chats yet. Find someone to start a conversation.', 'sd-on-chat' ),
			'nothing_found'       => __( 'Nothing found', 'sd-on-chat' ),
			'new_group'           => __( 'New group', 'sd-on-chat' ),
			'group_name'          => __( 'Group name', 'sd-on-chat' ),
			'group_avatar'        => __( 'Group picture', 'sd-on-chat' ),
			'add_members'         => __( 'Add members', 'sd-on-chat' ),
			'create'              => __( 'Create', 'sd-on-chat' ),
			'save'                => __( 'Save', 'sd-on-chat' ),
			'cancel'              => __( 'Cancel', 'sd-on-chat' ),
			'members'             => __( 'Members', 'sd-on-chat' ),
			/* translators: %d: number of members. */
			'members_n'           => __( '%d members', 'sd-on-chat' ),
			'admin'               => __( 'admin', 'sd-on-chat' ),
			'online'              => __( 'online', 'sd-on-chat' ),
			'offline'             => __( 'offline', 'sd-on-chat' ),
			'typing'              => __( 'typing…', 'sd-on-chat' ),
			/* translators: %s: names. */
			'typing_names'        => __( '%s is typing…', 'sd-on-chat' ),
			'chat_info'           => __( 'Chat info', 'sd-on-chat' ),
			'rename'              => __( 'Rename', 'sd-on-chat' ),
			'remove'              => __( 'Remove', 'sd-on-chat' ),
			'leave'               => __( 'Leave chat', 'sd-on-chat' ),
			'delete_chat'         => __( 'Delete chat', 'sd-on-chat' ),
			'confirm_leave'       => __( 'Leave this chat?', 'sd-on-chat' ),
			'confirm_delete_chat' => __( 'Delete this chat for everyone?', 'sd-on-chat' ),
			'global_hint'         => __( 'The general chat of all site members. You cannot leave it.', 'sd-on-chat' ),
			'write'               => __( 'Write a message…', 'sd-on-chat' ),
			'send'                => __( 'Send', 'sd-on-chat' ),
			'attach'              => __( 'Attach file', 'sd-on-chat' ),
			'emoji'               => __( 'Emoji', 'sd-on-chat' ),
			'stickers'            => __( 'Stickers', 'sd-on-chat' ),
			'bold'                => __( 'Bold', 'sd-on-chat' ),
			'italic'              => __( 'Italic', 'sd-on-chat' ),
			'underline'           => __( 'Underline', 'sd-on-chat' ),
			'load_more'           => __( 'Loading history…', 'sd-on-chat' ),
			'start'               => __( 'This is the beginning of the conversation.', 'sd-on-chat' ),
			'today'               => __( 'Today', 'sd-on-chat' ),
			'yesterday'           => __( 'Yesterday', 'sd-on-chat' ),
			'edited'              => __( 'edited', 'sd-on-chat' ),
			'deleted'             => __( 'Message deleted', 'sd-on-chat' ),
			'sent'                => __( 'Sent', 'sd-on-chat' ),
			'read'                => __( 'Read', 'sd-on-chat' ),
			'edit'                => __( 'Edit', 'sd-on-chat' ),
			'editing'             => __( 'Editing message', 'sd-on-chat' ),
			'delete'              => __( 'Delete', 'sd-on-chat' ),
			'confirm_delete'      => __( 'Delete this message?', 'sd-on-chat' ),
			'copy'                => __( 'Copy text', 'sd-on-chat' ),
			'report'              => __( 'Report', 'sd-on-chat' ),
			'report_reason'       => __( 'What is wrong with this message?', 'sd-on-chat' ),
			'report_sent'         => __( 'Thank you! Moderators will review the report.', 'sd-on-chat' ),
			'reasons'             => array( __( 'Spam', 'sd-on-chat' ), __( 'Insults', 'sd-on-chat' ), __( 'Inappropriate content', 'sd-on-chat' ), __( 'Fraud', 'sd-on-chat' ) ),
			'other_reason'        => __( 'Other reason…', 'sd-on-chat' ),
			'mute'                => __( 'Block in chat', 'sd-on-chat' ),
			'mute_10'             => __( '10 minutes', 'sd-on-chat' ),
			'mute_60'             => __( '60 minutes', 'sd-on-chat' ),
			'mute_forever'        => __( 'Forever', 'sd-on-chat' ),
			'mute_reason'         => __( 'Reason (optional)', 'sd-on-chat' ),
			'muted_done'          => __( 'The user is blocked in the chat.', 'sd-on-chat' ),
			'unmute'              => __( 'Unblock', 'sd-on-chat' ),
			/* translators: %s: time left. */
			'banned_left'         => __( 'You are blocked in the chat. Time left: %s', 'sd-on-chat' ),
			'banned_forever'      => __( 'You are blocked in the chat permanently.', 'sd-on-chat' ),
			'block_user'          => __( 'Block user', 'sd-on-chat' ),
			'unblock_user'        => __( 'Unblock user', 'sd-on-chat' ),
			'confirm_block'       => __( 'Block this user? Your direct chat will be hidden and you will not get notifications from them.', 'sd-on-chat' ),
			'blocked_users'       => __( 'Blocked users', 'sd-on-chat' ),
			'no_blocked'          => __( 'Nobody is blocked.', 'sd-on-chat' ),
			'hidden_message'      => __( 'Message from a blocked user', 'sd-on-chat' ),
			'write_direct'        => __( 'Write a message', 'sd-on-chat' ),
			'settings'            => __( 'Settings', 'sd-on-chat' ),
			'theme'               => __( 'Theme', 'sd-on-chat' ),
			'sound'               => __( 'Sound for new messages', 'sd-on-chat' ),
			'animations'          => __( 'Theme animations', 'sd-on-chat' ),
			'browser_notify'      => __( 'Browser notifications', 'sd-on-chat' ),
			'email_notify'        => __( 'E-mail when I am offline', 'sd-on-chat' ),
			'themes'              => array(
				'light'     => __( 'Light', 'sd-on-chat' ),
				'dark'      => __( 'Dark', 'sd-on-chat' ),
				'ocean'     => __( 'Ocean', 'sd-on-chat' ),
				'forest'    => __( 'Forest', 'sd-on-chat' ),
				'sunset'    => __( 'Sunset', 'sd-on-chat' ),
				'aurora'    => __( 'Aurora', 'sd-on-chat' ),
				'neon'      => __( 'Neon', 'sd-on-chat' ),
				'matrix'    => __( 'Matrix', 'sd-on-chat' ),
				'space'     => __( 'Space', 'sd-on-chat' ),
				'fireflies' => __( 'Fireflies', 'sd-on-chat' ),
			),
			'emoji_search'        => __( 'Search emoji', 'sd-on-chat' ),
			'emoji_groups'        => array(
				'recent'     => __( 'Frequently used', 'sd-on-chat' ),
				'smileys'    => __( 'Smileys', 'sd-on-chat' ),
				'people'     => __( 'People', 'sd-on-chat' ),
				'animals'    => __( 'Animals & nature', 'sd-on-chat' ),
				'food'       => __( 'Food & drink', 'sd-on-chat' ),
				'travel'     => __( 'Travel & places', 'sd-on-chat' ),
				'activities' => __( 'Activities', 'sd-on-chat' ),
				'objects'    => __( 'Objects', 'sd-on-chat' ),
				'symbols'    => __( 'Symbols', 'sd-on-chat' ),
				'flags'      => __( 'Flags', 'sd-on-chat' ),
			),
			'sticker'             => __( 'Sticker', 'sd-on-chat' ),
			'file'                => __( 'File', 'sd-on-chat' ),
			'uploading'           => __( 'Uploading…', 'sd-on-chat' ),
			/* translators: %s: size in MB. */
			'file_too_big'        => __( 'The file is too large (maximum %s MB).', 'sd-on-chat' ),
			'file_type'           => __( 'This file type is not allowed.', 'sd-on-chat' ),
			'error'               => __( 'Something went wrong. Please try again.', 'sd-on-chat' ),
			'offline_error'       => __( 'No connection. Retrying…', 'sd-on-chat' ),
			/* translators: %d: maximum length. */
			'too_long'            => __( 'The message is too long (maximum %d characters).', 'sd-on-chat' ),
			'new_message'         => __( 'New message', 'sd-on-chat' ),
			'you'                 => __( 'You', 'sd-on-chat' ),
			/* translators: %1$s: actor name, %2$s: target user name, %3$s: chat title. */
			'ev_created'          => __( '%1$s created the group «%3$s»', 'sd-on-chat' ),
			/* translators: %1$s: actor name, %2$s: target user name, %3$s: chat title. */
			'ev_added'            => __( '%1$s added %2$s', 'sd-on-chat' ),
			/* translators: %1$s: actor name, %2$s: target user name, %3$s: chat title. */
			'ev_removed'          => __( '%1$s removed %2$s', 'sd-on-chat' ),
			/* translators: %1$s: actor name, %2$s: target user name, %3$s: chat title. */
			'ev_left'             => __( '%1$s left the chat', 'sd-on-chat' ),
			/* translators: %1$s: actor name, %2$s: target user name, %3$s: chat title. */
			'ev_renamed'          => __( '%1$s renamed the chat to «%3$s»', 'sd-on-chat' ),
			'moderator'           => __( 'moderator', 'sd-on-chat' ),
			'unread'              => __( 'New messages', 'sd-on-chat' ),
			'reply'               => __( 'Reply', 'sd-on-chat' ),
			/* translators: %s: user name. */
			'replying_to'         => __( 'Reply to %s', 'sd-on-chat' ),
			'reply_missing'       => __( 'The original message is not loaded.', 'sd-on-chat' ),
			'fullscreen'          => __( 'Full screen', 'sd-on-chat' ),
			'exit_fullscreen'     => __( 'Exit full screen', 'sd-on-chat' ),
		);
	}

	/**
	 * Corner widget root.
	 */
	public static function widget() {
		if ( ! WPSiteChat_Access::can_chat() || ! WPSiteChat_Settings::get( 'widget_enabled' ) ) {
			return;
		}
		if ( self::$inline && WPSiteChat_Settings::get( 'hide_widget_on_shortcode' ) ) {
			return;
		}
		self::enqueue();
		echo '<div id="wpsitechat-widget" class="wpsc-root wpsc-mode-widget" data-mode="widget"></div>';
	}

	/**
	 * [wpsite_chat theme="ocean" height="600" chat="sdon"].
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function shortcode( $atts ) {
		$atts         = shortcode_atts(
			array(
				'theme'  => '',
				'height' => 600,
				'chat'   => '',
			),
			$atts,
			'wpsite_chat'
		);
		self::$inline = true;
		$height       = max( 300, min( 2000, absint( $atts['height'] ) ) );
		if ( ! is_user_logged_in() || ! WPSiteChat_Access::can_chat() ) {
			self::register();
			wp_enqueue_style( 'wpsitechat' );
			return self::guest_screen( $height, is_user_logged_in() );
		}
		self::enqueue();
		$theme = sanitize_key( $atts['theme'] );
		$theme = in_array( $theme, WPSiteChat_Settings::THEMES, true ) ? $theme : '';
		$chat  = strtolower( trim( (string) $atts['chat'] ) );
		$chat  = in_array( $chat, array( 'sdon', 'sd-on', 'global' ), true ) ? WPSiteChat_Chats::global_id() : absint( $chat );
		return sprintf(
			'<div class="wpsc-root wpsc-mode-inline" data-mode="inline" data-theme-force="%1$s" data-chat="%2$d" style="height:%3$dpx"></div>',
			esc_attr( $theme ),
			(int) $chat,
			(int) $height
		);
	}

	/**
	 * Invitation for guests.
	 *
	 * @param int  $height    Block height.
	 * @param bool $logged_in Logged in but without access.
	 * @return string
	 */
	public static function guest_screen( $height, $logged_in = false ) {
		$theme = (string) WPSiteChat_Settings::get( 'default_theme' );
		$html  = '<div class="wpsc-root wpsc-guest wpsc-theme-' . esc_attr( $theme ) . '" style="min-height:' . (int) min( $height, 420 ) . 'px"><div class="wpsc-guest-card">';
		$html .= '<div class="wpsc-guest-icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="48" height="48"><path fill="currentColor" d="M4 4h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H8l-4 4V6a2 2 0 0 1 2-2zm3 5v2h10V9H7zm0 4v2h7v-2H7z"/></svg></div>';
		if ( $logged_in ) {
			$html .= '<div class="wpsc-guest-text"><p>' . esc_html__( 'The chat is not available for your account.', 'sd-on-chat' ) . '</p></div>';
		} else {
			$html .= '<div class="wpsc-guest-text">' . wp_kses_post( WPSiteChat_Settings::guest_text() ) . '</div>';
			$html .= '<a class="wpsc-guest-button" href="' . esc_url( WPSiteChat_Settings::guest_button_url() ) . '">' . esc_html( WPSiteChat_Settings::guest_button_text() ) . '</a>';
		}
		return $html . '</div></div>';
	}

	/**
	 * Unread dot styles for the admin bar.
	 */
	public static function admin_bar_css() {
		if ( ! is_admin_bar_showing() || ! is_user_logged_in() ) {
			return;
		}
		echo '<style id="wpsitechat-ab-css">#wpadminbar .wpsitechat-ab .ab-icon:before{content:"\f125";top:2px}#wpadminbar .wpsitechat-ab-dot{display:none;margin-left:4px;min-width:16px;height:16px;padding:0 4px;border-radius:8px;background:#d63638;color:#fff;font-size:10px;line-height:16px;text-align:center;vertical-align:middle}#wpadminbar .wpsitechat-ab-dot.is-active{display:inline-block}</style>';
	}
}
