<?php
/**
 * REST API: /wp-json/wpsitechat/v1/...
 *
 * @package SDONChat
 */

defined( 'ABSPATH' ) || exit;

/**
 * REST controller.
 */
class WPSiteChat_REST {

	const NS = 'wpsitechat/v1';

	/**
	 * Registers routes.
	 */
	public static function register() {
		$chat = array( __CLASS__, 'can_chat' );
		$mod  = array( __CLASS__, 'can_moderate' );
		$id   = '(?P<id>\d+)';

		$routes = array(
			'/poll'                           => array( array( 'GET', 'poll', $chat ) ),
			'/me'                             => array( array( 'GET', 'me', $chat ), array( 'POST', 'save_me', $chat ) ),
			'/me/avatar'                      => array( array( 'POST', 'upload_avatar', $chat ), array( 'DELETE', 'delete_avatar', $chat ) ),
			'/push/token'                     => array( array( 'POST', 'register_push_token', $chat ), array( 'DELETE', 'unregister_push_token', $chat ) ),
			'/users/(?P<user_id>\d+)/reset'   => array( array( 'POST', 'reset_profile', $mod ) ),
			'/conversations'                  => array( array( 'GET', 'conversations', $chat ), array( 'POST', 'create_conversation', $chat ) ),
			"/conversations/$id"              => array( array( 'GET', 'conversation', $chat ), array( 'POST,PUT,PATCH', 'update_conversation', $chat ), array( 'DELETE', 'delete_conversation', $chat ) ),
			"/conversations/$id/participants" => array( array( 'GET', 'participants', $chat ), array( 'POST', 'add_participants', $chat ) ),
			"/conversations/$id/participants/(?P<user_id>\d+)" => array( array( 'DELETE', 'remove_participant', $chat ) ),
			"/conversations/$id/messages"     => array( array( 'GET', 'messages', $chat ) ),
			"/conversations/$id/read"         => array( array( 'POST', 'read', $chat ) ),
			"/conversations/$id/typing"       => array( array( 'POST', 'typing', $chat ) ),
			'/messages'                       => array( array( 'POST', 'send', $chat ) ),
			"/messages/$id"                   => array( array( 'POST,PUT,PATCH', 'edit', $chat ), array( 'DELETE', 'delete_message', $chat ) ),
			"/messages/$id/report"            => array( array( 'POST', 'report', $chat ) ),
			"/messages/$id/reactions"         => array( array( 'POST', 'react', $chat ) ),
			"/conversations/$id/pin"          => array( array( 'POST', 'pin', $chat ) ),
			"/conversations/$id/search"       => array( array( 'GET', 'search', $chat ) ),
			'/files'                          => array( array( 'POST', 'upload', $chat ) ),
			'/users'                          => array( array( 'GET', 'users', $chat ) ),
			'/blocks'                         => array( array( 'GET', 'blocks', $chat ), array( 'POST', 'block', $chat ) ),
			'/blocks/(?P<user_id>\d+)'        => array( array( 'DELETE', 'unblock', $chat ) ),
			'/stickers'                       => array( array( 'GET', 'stickers', $chat ) ),
			'/link-preview'                   => array( array( 'GET', 'link_preview', $chat ) ),
			'/bans'                           => array( array( 'GET', 'bans', $mod ), array( 'POST', 'create_ban', $mod ) ),
			'/bans/(?P<user_id>\d+)'          => array( array( 'DELETE', 'delete_ban', $mod ) ),
			'/reports'                        => array( array( 'GET', 'reports', $mod ) ),
			"/reports/$id"                    => array( array( 'POST', 'resolve_report', $mod ) ),
			'/modlog'                         => array( array( 'GET', 'modlog', $mod ) ),
		);

		foreach ( $routes as $route => $handlers ) {
			$args = array();
			foreach ( $handlers as $h ) {
				$args[] = array(
					'methods'             => $h[0],
					'callback'            => array( __CLASS__, $h[1] ),
					'permission_callback' => $h[2],
				);
			}
			register_rest_route( self::NS, $route, $args );
		}
	}

	/**
	 * Permission: chat users.
	 *
	 * @return true|WP_Error
	 */
	public static function can_chat() {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'wpsitechat_login', __( 'Please log in to use the chat.', 'sd-on-chat' ), array( 'status' => 401 ) );
		}
		if ( ! WPSiteChat_Access::can_chat() ) {
			return new WP_Error( 'wpsitechat_disabled', __( 'The chat is not available for your account.', 'sd-on-chat' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Permission: moderators.
	 *
	 * @return true|WP_Error
	 */
	public static function can_moderate() {
		$ok = self::can_chat();
		if ( true !== $ok ) {
			return $ok;
		}
		return WPSiteChat_Access::is_moderator() ? true : new WP_Error( 'wpsitechat_forbidden', __( 'Moderators only.', 'sd-on-chat' ), array( 'status' => 403 ) );
	}

	/**
	 * Error helper.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @return WP_Error
	 */
	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/**
	 * Conversation the current user participates in, or an error.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return object|WP_Error
	 */
	private static function own_conversation( WP_REST_Request $req ) {
		$conv = WPSiteChat_Chats::get( (int) $req['id'] );
		if ( ! $conv ) {
			return self::error( 'wpsitechat_not_found', __( 'Chat not found.', 'sd-on-chat' ), 404 );
		}
		if ( ! WPSiteChat_Chats::is_participant( (int) $conv->id, get_current_user_id() ) ) {
			return self::error( 'wpsitechat_forbidden', __( 'You are not a member of this chat.', 'sd-on-chat' ), 403 );
		}
		return $conv;
	}

	/**
	 * Whether the current user manages a group (room admin or site admin).
	 *
	 * @param object $conv Conversation row.
	 * @return bool
	 */
	private static function manages( $conv ) {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		if ( 'group' !== $conv->type ) {
			return false;
		}
		$p = WPSiteChat_Chats::participant( (int) $conv->id, get_current_user_id() );
		return $p && 'admin' === $p->role;
	}

	/**
	 * Current user data.
	 *
	 * @return array
	 */
	public static function me_data() {
		$uid = get_current_user_id();
		return array_merge(
			WPSiteChat_Access::user_card( $uid ),
			array(
				'is_moderator' => WPSiteChat_Access::is_moderator( $uid ),
				'is_admin'     => current_user_can( 'manage_options' ),
				'prefs'        => WPSiteChat_Access::prefs( $uid ),
				'ban'          => WPSiteChat_Moderation::ban_info( WPSiteChat_Moderation::active_ban( $uid ) ),
				'blocked'      => WPSiteChat_Moderation::blocked_ids( $uid ),
				'profile'      => WPSiteChat_Profile::info( $uid ),
			)
		);
	}

	/**
	 * GET /me.
	 *
	 * @return WP_REST_Response
	 */
	public static function me() {
		return rest_ensure_response( self::me_data() );
	}

	/**
	 * POST /me — user preferences.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function save_me( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		if ( null !== $req['name'] ) {
			$ban = WPSiteChat_Moderation::active_ban( $uid );
			if ( $ban ) {
				return WPSiteChat_Moderation::ban_error( $ban );
			}
			$done = WPSiteChat_Profile::set_nick( $uid, (string) $req['name'] );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
		}
		if ( null !== $req['theme'] ) {
			if ( WPSiteChat_Settings::get( 'lock_theme' ) ) {
				return self::error( 'wpsitechat_theme_locked', __( 'The theme is fixed by the administrator.', 'sd-on-chat' ), 403 );
			}
			$theme = sanitize_key( $req['theme'] );
			if ( ! in_array( $theme, WPSiteChat_Settings::THEMES, true ) ) {
				return self::error( 'wpsitechat_theme', __( 'Unknown theme.', 'sd-on-chat' ), 400 );
			}
			update_user_meta( $uid, 'wpsitechat_theme', $theme );
		}
		foreach ( array( 'sound', 'animations', 'email', 'notifications' ) as $flag ) {
			if ( null !== $req[ $flag ] ) {
				update_user_meta( $uid, 'wpsitechat_' . $flag, rest_sanitize_boolean( $req[ $flag ] ) ? 1 : 0 );
			}
		}
		if ( is_array( $req['recent_emoji'] ) ) {
			$recent = array();
			foreach ( array_slice( $req['recent_emoji'], 0, 24 ) as $e ) {
				$e = (string) $e;
				if ( '' !== $e && mb_strlen( $e ) <= 16 && ! preg_match( '/[\p{L}\p{N}<>&"\']/u', $e ) ) {
					$recent[] = $e;
				}
			}
			update_user_meta( $uid, 'wpsitechat_recent_emoji', array_values( array_unique( $recent ) ) );
		}
		return self::fresh_me();
	}

	/**
	 * Current user data with a fresh name and avatar.
	 *
	 * @return WP_REST_Response
	 */
	private static function fresh_me() {
		$uid  = get_current_user_id();
		$data = self::me_data();
		$user = get_userdata( $uid );
		if ( $user ) {
			$data['name']   = $user->display_name ? $user->display_name : $user->user_login;
			$data['avatar'] = get_avatar_url( $uid, array( 'size' => 64 ) );
		}
		return rest_ensure_response( $data );
	}

	/**
	 * POST /me/avatar — upload (multipart "file").
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function upload_avatar( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		$ban = WPSiteChat_Moderation::active_ban( $uid );
		if ( $ban ) {
			return WPSiteChat_Moderation::ban_error( $ban );
		}
		$files = $req->get_file_params();
		if ( empty( $files['file'] ) ) {
			return self::error( 'wpsitechat_upload', __( 'The file could not be uploaded.', 'sd-on-chat' ), 400 );
		}
		if ( ! WPSiteChat_Rate::hit( 'avatar', 10, 600 ) ) {
			return self::error( 'wpsitechat_rate', __( 'Too many requests.', 'sd-on-chat' ), 429 );
		}
		$done = WPSiteChat_Profile::set_avatar( $uid, $files['file'] );
		return is_wp_error( $done ) ? $done : self::fresh_me();
	}

	/**
	 * DELETE /me/avatar — back to the default avatar.
	 *
	 * @return WP_REST_Response
	 */
	public static function delete_avatar() {
		$uid = get_current_user_id();
		WPSiteChat_Profile::remove_avatar( $uid, $uid );
		return self::fresh_me();
	}

	/**
	 * POST /users/{user_id}/reset — moderator resets nickname or avatar (what = nick|avatar).
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function reset_profile( WP_REST_Request $req ) {
		$target = absint( $req['user_id'] );
		$me     = get_current_user_id();
		if ( ! get_userdata( $target ) || ( is_multisite() && ! is_user_member_of_blog( $target ) ) ) {
			return self::error( 'wpsitechat_user', __( 'User not found.', 'sd-on-chat' ), 404 );
		}
		if ( $target !== $me && WPSiteChat_Access::is_moderator( $target ) && ! current_user_can( 'manage_options' ) ) {
			return self::error( 'wpsitechat_forbidden', __( 'You cannot do this to another moderator.', 'sd-on-chat' ), 403 );
		}
		if ( 'nick' === $req['what'] ) {
			WPSiteChat_Profile::reset_nick( $target, $me );
		} elseif ( 'avatar' === $req['what'] ) {
			WPSiteChat_Profile::remove_avatar( $target, $me );
		} else {
			return self::error( 'wpsitechat_bad', __( 'Unknown action.', 'sd-on-chat' ), 400 );
		}
		return rest_ensure_response( array( 'ok' => true ) );
	}

	/**
	 * GET /poll — list changes, unread counter and new messages of open chats.
	 *
	 * Query: since (UNIX time from the previous response), open = "cid:after_id:loaded_upto,..." (max 3).
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function poll( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		if ( ! WPSiteChat_Rate::hit( 'poll', 120, 60 ) ) {
			return self::error( 'wpsitechat_rate', __( 'Too many requests.', 'sd-on-chat' ), 429 );
		}
		WPSiteChat_Access::touch( $uid );
		if ( WPSiteChat_Chats::global_id() && ! WPSiteChat_Chats::is_participant( WPSiteChat_Chats::global_id(), $uid ) ) {
			WPSiteChat_Chats::sync_global_user( $uid );
		}
		$now   = time();
		$since = absint( $req['since'] );
		$out   = array(
			'now'              => $now,
			'conversation_ids' => WPSiteChat_Chats::ids_for_user( $uid ),
			'conversations'    => WPSiteChat_Chats::list_for_user( $uid, $since ? $since - 2 : 0 ),
			'unread_total'     => array_sum( WPSiteChat_Chats::unread_map( $uid ) ),
			'ban'              => WPSiteChat_Moderation::ban_info( WPSiteChat_Moderation::active_ban( $uid ) ),
			'open'             => new stdClass(),
		);
		$open  = array();
		foreach ( array_slice( explode( ',', (string) $req['open'] ), 0, 3 ) as $spec ) {
			$parts = array_map( 'absint', explode( ':', $spec ) );
			$cid   = isset( $parts[0] ) ? $parts[0] : 0;
			if ( ! $cid || ! WPSiteChat_Chats::is_participant( $cid, $uid ) ) {
				continue;
			}
			$after        = isset( $parts[1] ) ? $parts[1] : 0;
			$upto         = isset( $parts[2] ) ? $parts[2] : $after;
			$open[ $cid ] = array(
				'messages'  => WPSiteChat_Messages::format_many( WPSiteChat_Messages::newer( $cid, $after ) ),
				'changed'   => $since && $upto ? WPSiteChat_Messages::format_many( WPSiteChat_Messages::changed( $cid, $upto, $since - 2 ) ) : array(),
				'typing'    => WPSiteChat_Chats::typing( $cid, $uid ),
				'read_upto' => WPSiteChat_Chats::read_upto( $cid, $uid ),
			);
		}
		if ( $open ) {
			$out['open'] = $open;
		}
		return rest_ensure_response( $out );
	}

	/**
	 * GET /conversations.
	 *
	 * @return WP_REST_Response
	 */
	public static function conversations() {
		return rest_ensure_response( WPSiteChat_Chats::list_for_user( get_current_user_id() ) );
	}

	/**
	 * POST /conversations — {type: direct, user_id} or {type: group, title, members[], avatar_file}.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function create_conversation( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		if ( ! WPSiteChat_Rate::hit( 'create', 20, 600 ) ) {
			return self::error( 'wpsitechat_rate', __( 'Too many requests.', 'sd-on-chat' ), 429 );
		}
		if ( 'group' === $req['type'] ) {
			$title = mb_substr( sanitize_text_field( (string) $req['title'] ), 0, 100 );
			if ( '' === $title ) {
				return self::error( 'wpsitechat_title', __( 'Please enter a chat name.', 'sd-on-chat' ), 400 );
			}
			$avatar = absint( $req['avatar_file'] );
			if ( $avatar && ! self::own_image( $avatar ) ) {
				return self::error( 'wpsitechat_file', __( 'The attachment is not available.', 'sd-on-chat' ), 400 );
			}
			$members = array_slice( array_map( 'absint', (array) $req['members'] ), 0, 200 );
			$cid     = WPSiteChat_Chats::create_group( $title, $uid, $members, $avatar );
		} else {
			$peer = absint( $req['user_id'] );
			if ( ! $peer || $peer === $uid || ! WPSiteChat_Access::can_chat( $peer ) ) {
				return self::error( 'wpsitechat_user', __( 'User not found.', 'sd-on-chat' ), 404 );
			}
			if ( in_array( $uid, WPSiteChat_Moderation::blocked_ids( $peer ), true ) ) {
				return self::error( 'wpsitechat_blocked', __( 'You cannot message this user.', 'sd-on-chat' ), 403 );
			}
			$cid = WPSiteChat_Chats::direct( $uid, $peer );
			if ( in_array( $peer, WPSiteChat_Moderation::blocked_ids( $uid ), true ) ) {
				WPSiteChat_Moderation::unblock( $uid, $peer );
			}
		}
		return rest_ensure_response( WPSiteChat_Chats::summary( $cid, $uid ) );
	}

	/**
	 * Whether a file is an image uploaded by the current user.
	 *
	 * @param int $file_id File ID.
	 * @return bool
	 */
	private static function own_image( $file_id ) {
		$file = WPSiteChat_Files::get( $file_id );
		return $file && get_current_user_id() === (int) $file->user_id && in_array( $file->mime, WPSiteChat_Files::INLINE_MIMES, true );
	}

	/**
	 * GET /conversations/{id}.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function conversation( WP_REST_Request $req ) {
		$conv = self::own_conversation( $req );
		if ( is_wp_error( $conv ) ) {
			return $conv;
		}
		$data                 = WPSiteChat_Chats::summary( (int) $conv->id, get_current_user_id() );
		$data['manage']       = self::manages( $conv );
		$data['members_list'] = 'global' === $conv->type ? array() : WPSiteChat_Chats::members( (int) $conv->id );
		return rest_ensure_response( $data );
	}

	/**
	 * POST /conversations/{id} — rename / change avatar.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function update_conversation( WP_REST_Request $req ) {
		$conv = self::own_conversation( $req );
		if ( is_wp_error( $conv ) ) {
			return $conv;
		}
		$global = 'global' === $conv->type;
		if ( 'direct' === $conv->type || ( $global && ! current_user_can( 'manage_options' ) ) || ( ! $global && ! self::manages( $conv ) ) ) {
			return self::error( 'wpsitechat_forbidden', __( 'Only the chat admin can do this.', 'sd-on-chat' ), 403 );
		}
		$data = array();
		if ( null !== $req['title'] ) {
			$title = mb_substr( sanitize_text_field( (string) $req['title'] ), 0, 100 );
			if ( '' === $title ) {
				return self::error( 'wpsitechat_title', __( 'Please enter a chat name.', 'sd-on-chat' ), 400 );
			}
			$data['title'] = $title;
			if ( $global ) {
				WPSiteChat_Settings::update( array( 'global_title' => $title ) );
			}
		}
		if ( null !== $req['avatar_file'] && ! $global ) {
			$avatar = absint( $req['avatar_file'] );
			if ( $avatar && ! self::own_image( $avatar ) ) {
				return self::error( 'wpsitechat_file', __( 'The attachment is not available.', 'sd-on-chat' ), 400 );
			}
			if ( $avatar ) {
				WPSiteChat_Files::attach( $avatar, (int) $conv->id );
			}
			if ( $conv->avatar_file && (int) $conv->avatar_file !== $avatar ) {
				WPSiteChat_Files::delete( (int) $conv->avatar_file );
			}
			$data['avatar_file'] = $avatar;
		}
		if ( $data ) {
			WPSiteChat_Chats::update( (int) $conv->id, $data );
			if ( isset( $data['title'] ) && $data['title'] !== $conv->title ) {
				WPSiteChat_Messages::system( (int) $conv->id, get_current_user_id(), 'renamed', 0, $data['title'] );
			}
		}
		return self::conversation( $req );
	}

	/**
	 * DELETE /conversations/{id}.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function delete_conversation( WP_REST_Request $req ) {
		$conv = self::own_conversation( $req );
		if ( is_wp_error( $conv ) ) {
			return $conv;
		}
		if ( 'global' === $conv->type ) {
			return self::error( 'wpsitechat_global', __( 'The SD-ON chat cannot be deleted.', 'sd-on-chat' ), 403 );
		}
		if ( 'direct' === $conv->type || ! self::manages( $conv ) ) {
			return self::error( 'wpsitechat_forbidden', __( 'Only the chat admin can do this.', 'sd-on-chat' ), 403 );
		}
		WPSiteChat_Chats::delete( (int) $conv->id );
		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * GET /conversations/{id}/participants.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function participants( WP_REST_Request $req ) {
		$conv = self::own_conversation( $req );
		if ( is_wp_error( $conv ) ) {
			return $conv;
		}
		return rest_ensure_response( WPSiteChat_Chats::members( (int) $conv->id, 'global' === $conv->type ? 100 : 500 ) );
	}

	/**
	 * POST /conversations/{id}/participants — {user_ids: []}.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function add_participants( WP_REST_Request $req ) {
		$conv = self::own_conversation( $req );
		if ( is_wp_error( $conv ) ) {
			return $conv;
		}
		if ( 'group' !== $conv->type || ! self::manages( $conv ) ) {
			return self::error( 'wpsitechat_forbidden', __( 'Only the chat admin can do this.', 'sd-on-chat' ), 403 );
		}
		foreach ( array_slice( array_map( 'absint', (array) $req['user_ids'] ), 0, 100 ) as $uid ) {
			if ( WPSiteChat_Access::can_chat( $uid ) && WPSiteChat_Chats::add_participant( (int) $conv->id, $uid ) ) {
				WPSiteChat_Messages::system( (int) $conv->id, get_current_user_id(), 'added', $uid );
			}
		}
		return rest_ensure_response( WPSiteChat_Chats::members( (int) $conv->id ) );
	}

	/**
	 * DELETE /conversations/{id}/participants/{user_id} — leave or remove.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function remove_participant( WP_REST_Request $req ) {
		$conv = self::own_conversation( $req );
		if ( is_wp_error( $conv ) ) {
			return $conv;
		}
		$me     = get_current_user_id();
		$target = absint( $req['user_id'] );
		if ( 'global' === $conv->type ) {
			return self::error( 'wpsitechat_global', __( 'You cannot leave or be removed from the SD-ON chat.', 'sd-on-chat' ), 403 );
		}
		if ( 'direct' === $conv->type ) {
			return self::error( 'wpsitechat_forbidden', __( 'Direct chats have no members to manage.', 'sd-on-chat' ), 403 );
		}
		if ( $target !== $me && ! self::manages( $conv ) ) {
			return self::error( 'wpsitechat_forbidden', __( 'Only the chat admin can do this.', 'sd-on-chat' ), 403 );
		}
		if ( ! WPSiteChat_Chats::remove_participant( (int) $conv->id, $target ) ) {
			return self::error( 'wpsitechat_not_found', __( 'User not found.', 'sd-on-chat' ), 404 );
		}
		WPSiteChat_Messages::system( (int) $conv->id, $me, $target === $me ? 'left' : 'removed', $target );
		if ( $target === $me ) {
			self::hand_over( $conv, $me );
		}
		return rest_ensure_response( array( 'removed' => $target ) );
	}

	/**
	 * Makes the oldest member admin when the last admin leaves; deletes empty rooms.
	 *
	 * @param object $conv Conversation.
	 * @param int    $left User who left.
	 */
	private static function hand_over( $conv, $left ) {
		global $wpdb;
		$table  = WPSiteChat_DB::table( 'participants' );
		$admins = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE conversation_id = %d AND role = %s', $table, $conv->id, 'admin' ) );
		if ( $admins ) {
			return;
		}
		$next = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT user_id FROM %i WHERE conversation_id = %d ORDER BY joined_at ASC LIMIT 1', $table, $conv->id ) );
		if ( $next ) {
			$wpdb->update(
				$table,
				array( 'role' => 'admin' ),
				array(
					'conversation_id' => $conv->id,
					'user_id'         => $next,
				)
			);
		} else {
			WPSiteChat_Chats::delete( (int) $conv->id );
		}
	}

	/**
	 * GET /conversations/{id}/messages?before=ID&limit=30.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function messages( WP_REST_Request $req ) {
		$conv = self::own_conversation( $req );
		if ( is_wp_error( $conv ) ) {
			return $conv;
		}
		$limit = $req['limit'] ? absint( $req['limit'] ) : WPSiteChat_Messages::PAGE;
		$rows  = WPSiteChat_Messages::history( (int) $conv->id, absint( $req['before'] ), $limit );
		return rest_ensure_response(
			array(
				'messages'  => WPSiteChat_Messages::format_many( $rows ),
				'has_more'  => count( $rows ) >= min( 100, max( 1, $limit ) ),
				'read_upto' => WPSiteChat_Chats::read_upto( (int) $conv->id, get_current_user_id() ),
				'typing'    => WPSiteChat_Chats::typing( (int) $conv->id, get_current_user_id() ),
			)
		);
	}

	/**
	 * POST /conversations/{id}/read — {message_id}.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function read( WP_REST_Request $req ) {
		$conv = self::own_conversation( $req );
		if ( is_wp_error( $conv ) ) {
			return $conv;
		}
		$uid  = get_current_user_id();
		$upto = WPSiteChat_Chats::mark_read( (int) $conv->id, $uid, absint( $req['message_id'] ) );
		return rest_ensure_response(
			array(
				'last_read_id' => $upto,
				'unread_total' => array_sum( WPSiteChat_Chats::unread_map( $uid ) ),
			)
		);
	}

	/**
	 * POST /conversations/{id}/typing.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function typing( WP_REST_Request $req ) {
		$conv = self::own_conversation( $req );
		if ( is_wp_error( $conv ) ) {
			return $conv;
		}
		if ( ! WPSiteChat_Moderation::active_ban( get_current_user_id() ) && WPSiteChat_Rate::hit( 'typing', 30, 60 ) ) {
			WPSiteChat_Chats::set_typing( (int) $conv->id, get_current_user_id() );
		}
		return rest_ensure_response( array( 'ok' => true ) );
	}

	/**
	 * POST /messages — {conversation_id, body, sticker, file_id}.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function send( WP_REST_Request $req ) {
		$id = WPSiteChat_Messages::send(
			get_current_user_id(),
			absint( $req['conversation_id'] ),
			array(
				'body'     => is_string( $req['body'] ) ? $req['body'] : '',
				'sticker'  => is_string( $req['sticker'] ) ? $req['sticker'] : '',
				'file_id'  => absint( $req['file_id'] ),
				'reply_to' => absint( $req['reply_to'] ),
			)
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$response = rest_ensure_response( WPSiteChat_Messages::format( WPSiteChat_Messages::get( $id ) ) );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * Message the current user can see, or an error.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return object|WP_Error
	 */
	private static function visible_message( WP_REST_Request $req ) {
		$msg = WPSiteChat_Messages::get( (int) $req['id'] );
		if ( ! $msg ) {
			return self::error( 'wpsitechat_not_found', __( 'Message not found.', 'sd-on-chat' ), 404 );
		}
		if ( ! WPSiteChat_Chats::is_participant( (int) $msg->conversation_id, get_current_user_id() ) && ! WPSiteChat_Access::is_moderator() ) {
			return self::error( 'wpsitechat_forbidden', __( 'You are not a member of this chat.', 'sd-on-chat' ), 403 );
		}
		return $msg;
	}

	/**
	 * POST /messages/{id} — {body}.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function edit( WP_REST_Request $req ) {
		$msg = self::visible_message( $req );
		if ( is_wp_error( $msg ) ) {
			return $msg;
		}
		$done = WPSiteChat_Messages::edit( $msg, get_current_user_id(), is_string( $req['body'] ) ? $req['body'] : '' );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		return rest_ensure_response( WPSiteChat_Messages::format( WPSiteChat_Messages::get( (int) $msg->id ) ) );
	}

	/**
	 * DELETE /messages/{id}.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function delete_message( WP_REST_Request $req ) {
		$msg = self::visible_message( $req );
		if ( is_wp_error( $msg ) ) {
			return $msg;
		}
		$done = WPSiteChat_Messages::remove( $msg, get_current_user_id() );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		return rest_ensure_response( WPSiteChat_Messages::format( WPSiteChat_Messages::get( (int) $msg->id ) ) );
	}

	/**
	 * POST /messages/{id}/report — {reason}.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function react( WP_REST_Request $req ) {
		$msg = self::visible_message( $req );
		if ( is_wp_error( $msg ) ) {
			return $msg;
		}
		if ( ! WPSiteChat_Chats::is_participant( (int) $msg->conversation_id, get_current_user_id() ) ) {
			return self::error( 'wpsitechat_forbidden', __( 'You are not a member of this chat.', 'sd-on-chat' ), 403 );
		}
		if ( 'system' === $msg->type || ! empty( $msg->deleted_at ) ) {
			return self::error( 'wpsitechat_reaction', __( 'Unknown reaction.', 'sd-on-chat' ), 400 );
		}
		$ban = WPSiteChat_Moderation::active_ban( get_current_user_id() );
		if ( $ban ) {
			return WPSiteChat_Moderation::ban_error( $ban );
		}
		if ( ! WPSiteChat_Rate::hit( 'react', 60, 60 ) ) {
			return self::error( 'wpsitechat_rate', __( 'Too many requests.', 'sd-on-chat' ), 429 );
		}
		$out = WPSiteChat_Messages::toggle_reaction( $msg, get_current_user_id(), (string) $req['emoji'] );
		return is_wp_error( $out ) ? $out : rest_ensure_response( $out );
	}

	/**
	 * POST /conversations/{id}/pin — {message_id}, 0 unpins.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function pin( WP_REST_Request $req ) {
		global $wpdb;
		$uid = get_current_user_id();
		$cid = absint( $req['id'] );
		$row = WPSiteChat_Chats::get( $cid );
		$me  = WPSiteChat_Chats::participant( $cid, $uid );
		if ( ! $row || ! $me ) {
			return self::error( 'wpsitechat_forbidden', __( 'You are not a member of this chat.', 'sd-on-chat' ), 403 );
		}
		$row          = clone $row;
		$row->my_role = $me->role;
		if ( ! WPSiteChat_Chats::can_pin( $row, $uid ) ) {
			return self::error( 'wpsitechat_forbidden', __( 'Only chat admins can pin messages.', 'sd-on-chat' ), 403 );
		}
		$mid = absint( $req['message_id'] );
		if ( $mid ) {
			$msg = WPSiteChat_Messages::get( $mid );
			if ( ! $msg || (int) $msg->conversation_id !== $cid || 'system' === $msg->type || ! empty( $msg->deleted_at ) ) {
				return self::error( 'wpsitechat_not_found', __( 'Message not found.', 'sd-on-chat' ), 404 );
			}
		}
		$wpdb->update(
			WPSiteChat_DB::table( 'conversations' ),
			array(
				'pinned_message_id' => $mid,
				'updated_at'        => WPSiteChat_DB::now(),
			),
			array( 'id' => $cid )
		);
		WPSiteChat_Chats::forget( $cid );
		return rest_ensure_response( WPSiteChat_Chats::summary( $cid, $uid ) );
	}

	/**
	 * GET /conversations/{id}/search?q=
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function search( WP_REST_Request $req ) {
		$cid = absint( $req['id'] );
		if ( ! WPSiteChat_Chats::is_participant( $cid, get_current_user_id() ) ) {
			return self::error( 'wpsitechat_forbidden', __( 'You are not a member of this chat.', 'sd-on-chat' ), 403 );
		}
		if ( ! WPSiteChat_Rate::hit( 'search', 60, 60 ) ) {
			return self::error( 'wpsitechat_rate', __( 'Too many requests.', 'sd-on-chat' ), 429 );
		}
		$q = trim( sanitize_text_field( (string) $req['q'] ) );
		if ( mb_strlen( $q ) < 2 ) {
			return rest_ensure_response( array() );
		}
		return rest_ensure_response( WPSiteChat_Messages::format_many( WPSiteChat_Messages::search( $cid, mb_substr( $q, 0, 100 ) ) ) );
	}

	/**
	 * POST /messages/{id}/report.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function report( WP_REST_Request $req ) {
		$msg = self::visible_message( $req );
		if ( is_wp_error( $msg ) ) {
			return $msg;
		}
		$id = WPSiteChat_Moderation::report( $msg, get_current_user_id(), (string) $req['reason'] );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		return rest_ensure_response( array( 'report_id' => $id ) );
	}

	/**
	 * POST /files — multipart "file", optional conversation_id.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function upload( WP_REST_Request $req ) {
		$uid   = get_current_user_id();
		$cid   = absint( $req['conversation_id'] );
		$files = $req->get_file_params();
		if ( $cid && ! WPSiteChat_Chats::is_participant( $cid, $uid ) ) {
			return self::error( 'wpsitechat_forbidden', __( 'You are not a member of this chat.', 'sd-on-chat' ), 403 );
		}
		$ban = WPSiteChat_Moderation::active_ban( $uid );
		if ( $ban ) {
			return WPSiteChat_Moderation::ban_error( $ban );
		}
		if ( empty( $files['file'] ) ) {
			return self::error( 'wpsitechat_upload', __( 'The file could not be uploaded.', 'sd-on-chat' ), 400 );
		}
		if ( ! WPSiteChat_Rate::hit( 'upload', 20, 600 ) ) {
			return self::error( 'wpsitechat_rate', __( 'Too many requests.', 'sd-on-chat' ), 429 );
		}
		$id = WPSiteChat_Files::store_upload( $files['file'], $uid, $cid );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$response = rest_ensure_response( WPSiteChat_Files::format( WPSiteChat_Files::get( $id ) ) );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * GET /users?search= — people to start a chat with.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function users( WP_REST_Request $req ) {
		if ( ! WPSiteChat_Rate::hit( 'search', 60, 60 ) ) {
			return self::error( 'wpsitechat_rate', __( 'Too many requests.', 'sd-on-chat' ), 429 );
		}
		$search = trim( sanitize_text_field( (string) $req['search'] ) );
		$me     = get_current_user_id();
		$args   = array(
			'number'  => 30,
			'exclude' => array( $me ),
			'orderby' => 'display_name',
			'fields'  => array( 'ID' ),
		);
		if ( '' !== $search ) {
			$args['search']         = '*' . $search . '*';
			$args['search_columns'] = array( 'user_login', 'user_nicename', 'display_name' );
		}
		$disabled = (array) WPSiteChat_Settings::get( 'disabled_roles' );
		$out      = array();
		foreach ( get_users( $args ) as $u ) {
			if ( $disabled && ! WPSiteChat_Access::can_chat( (int) $u->ID ) ) {
				continue;
			}
			$out[] = WPSiteChat_Access::user_card( (int) $u->ID );
		}
		return rest_ensure_response( $out );
	}

	/**
	 * GET /blocks.
	 *
	 * @return WP_REST_Response
	 */
	public static function blocks() {
		return rest_ensure_response( array_map( array( 'WPSiteChat_Access', 'user_card' ), WPSiteChat_Moderation::blocked_ids( get_current_user_id() ) ) );
	}

	/**
	 * POST /blocks — {user_id}.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function block( WP_REST_Request $req ) {
		if ( ! WPSiteChat_Moderation::block( get_current_user_id(), absint( $req['user_id'] ) ) ) {
			return self::error( 'wpsitechat_user', __( 'User not found.', 'sd-on-chat' ), 400 );
		}
		return self::blocks();
	}

	/**
	 * DELETE /blocks/{user_id}.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public static function unblock( WP_REST_Request $req ) {
		WPSiteChat_Moderation::unblock( get_current_user_id(), absint( $req['user_id'] ) );
		return self::blocks();
	}

	/**
	 * GET /stickers.
	 *
	 * @return WP_REST_Response
	 */
	public static function stickers() {
		return rest_ensure_response( WPSiteChat_Stickers::enabled() );
	}

	/**
	 * GET /link-preview?url=.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function link_preview( WP_REST_Request $req ) {
		if ( ! WPSiteChat_Settings::get( 'link_previews' ) ) {
			return self::error( 'wpsitechat_disabled', __( 'Link previews are disabled.', 'sd-on-chat' ), 403 );
		}
		if ( ! WPSiteChat_Rate::hit( 'preview_api', 20, 60 ) ) {
			return self::error( 'wpsitechat_rate', __( 'Too many requests.', 'sd-on-chat' ), 429 );
		}
		$urls = WPSiteChat_Links::extract_urls( (string) $req['url'] );
		if ( ! $urls ) {
			return self::error( 'wpsitechat_url', __( 'Invalid URL.', 'sd-on-chat' ), 400 );
		}
		$domain = WPSiteChat_Links::find_blocked( $urls[0] );
		if ( $domain ) {
			/* translators: %s: domain. */
			return self::error( 'wpsitechat_blocked_domain', sprintf( __( 'Links to %s are not allowed.', 'sd-on-chat' ), $domain ), 403 );
		}
		return rest_ensure_response( WPSiteChat_Links::format( WPSiteChat_Links::preview( $urls[0], get_current_user_id() ) ) );
	}

	/**
	 * GET /bans.
	 *
	 * @return WP_REST_Response
	 */
	public static function bans() {
		return rest_ensure_response( WPSiteChat_Moderation::active_bans() );
	}

	/**
	 * POST /bans — {user_id, duration: 10min|60min|forever, reason}.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function create_ban( WP_REST_Request $req ) {
		$id = WPSiteChat_Moderation::ban( absint( $req['user_id'] ), get_current_user_id(), (string) $req['duration'], (string) $req['reason'] );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$response = rest_ensure_response( WPSiteChat_Moderation::ban_info( WPSiteChat_Moderation::active_ban( absint( $req['user_id'] ) ) ) );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * DELETE /bans/{user_id}.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public static function delete_ban( WP_REST_Request $req ) {
		$uid = absint( $req['user_id'] );
		if ( WPSiteChat_Access::is_moderator( $uid ) && ! current_user_can( 'manage_options' ) ) {
			return self::error( 'wpsitechat_user', __( 'This user cannot be blocked.', 'sd-on-chat' ), 403 );
		}
		return rest_ensure_response( array( 'lifted' => WPSiteChat_Moderation::unban( $uid, get_current_user_id() ) ) );
	}

	/**
	 * GET /reports?status=open.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public static function reports( WP_REST_Request $req ) {
		$status = in_array( $req['status'], array( 'open', 'resolved', 'dismissed', 'all' ), true ) ? $req['status'] : 'open';
		return rest_ensure_response( WPSiteChat_Moderation::reports( $status ) );
	}

	/**
	 * POST /reports/{id} — {status: resolved|dismissed, delete_message: bool}.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public static function resolve_report( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		if ( rest_sanitize_boolean( $req['delete_message'] ) ) {
			global $wpdb;
			$mid = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT message_id FROM %i WHERE id = %d', WPSiteChat_DB::table( 'reports' ), (int) $req['id'] ) );
			$msg = $mid ? WPSiteChat_Messages::get( $mid ) : null;
			if ( $msg ) {
				WPSiteChat_Messages::remove( $msg, $uid );
			}
		}
		return rest_ensure_response( array( 'resolved' => WPSiteChat_Moderation::resolve( (int) $req['id'], $uid, (string) $req['status'] ) ) );
	}

	/**
	 * GET /modlog?page=.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public static function modlog( WP_REST_Request $req ) {
		$out = array();
		foreach ( WPSiteChat_Moderation::logs( max( 1, absint( $req['page'] ) ) ) as $row ) {
			$out[] = array(
				'id'         => (int) $row->id,
				'actor'      => WPSiteChat_Access::user_card( (int) $row->actor_id ),
				'action'     => $row->action,
				'target'     => $row->target_user ? WPSiteChat_Access::user_card( (int) $row->target_user ) : null,
				'message_id' => (int) $row->target_message,
				'details'    => $row->details,
				'created_at' => WPSiteChat_DB::iso( $row->created_at ),
			);
		}
		return rest_ensure_response( $out );
	}

	/**
	 * POST /push/token.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function register_push_token( WP_REST_Request $req ) {
		$ok = WPSiteChat_Push::register_token( get_current_user_id(), (string) $req['token'], (string) $req['version'] );
		if ( ! $ok ) {
			return self::error( 'wpsitechat_push_token', __( 'Invalid push token.', 'sd-on-chat' ), 400 );
		}
		return rest_ensure_response( array( 'ok' => true ) );
	}

	/**
	 * DELETE /push/token.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public static function unregister_push_token( WP_REST_Request $req ) {
		WPSiteChat_Push::unregister_token( get_current_user_id(), (string) $req['token'] );
		return rest_ensure_response( array( 'ok' => true ) );
	}
}
