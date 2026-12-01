<?php
/**
 * Messages.
 *
 * @package SDONChat
 */

defined( 'ABSPATH' ) || exit;

/**
 * Message repository and send pipeline.
 */
class WPSiteChat_Messages {

	/**
	 * Upper bound for a message length (the body column holds 65,535 bytes).
	 */
	const HARD_MAX = 16000;


	const PAGE = 30;

	/**
	 * Message row.
	 *
	 * @param int $id Message ID.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', WPSiteChat_DB::table( 'messages' ), $id ) );
	}

	/**
	 * Validates and sends a message on behalf of a user.
	 *
	 * @param int   $user_id Sender.
	 * @param int   $cid     Conversation ID.
	 * @param array $data    body, sticker, file_id.
	 * @return int|WP_Error Message ID.
	 */
	public static function send( $user_id, $cid, array $data ) {
		$conv = WPSiteChat_Chats::get( $cid );
		if ( ! $conv || ! WPSiteChat_Chats::is_participant( $cid, $user_id ) ) {
			return new WP_Error( 'wpsitechat_forbidden', __( 'You are not a member of this chat.', 'sd-on-chat' ), array( 'status' => 403 ) );
		}
		$ban = WPSiteChat_Moderation::active_ban( $user_id );
		if ( $ban ) {
			return WPSiteChat_Moderation::ban_error( $ban );
		}
		if ( 'direct' === $conv->type ) {
			foreach ( WPSiteChat_Chats::participant_ids( $cid ) as $peer ) {
				if ( $peer !== (int) $user_id && WPSiteChat_Moderation::is_blocked_between( $user_id, $peer ) ) {
					return new WP_Error( 'wpsitechat_blocked', __( 'You cannot message this user.', 'sd-on-chat' ), array( 'status' => 403 ) );
				}
			}
		}
		if ( ! WPSiteChat_Rate::hit( 'send', (int) WPSiteChat_Settings::get( 'rate_messages' ), 60, $user_id ) ) {
			return new WP_Error( 'wpsitechat_rate', __( 'Too many messages. Please wait a little.', 'sd-on-chat' ), array( 'status' => 429 ) );
		}

		$sticker = isset( $data['sticker'] ) ? (string) $data['sticker'] : '';
		$file_id = isset( $data['file_id'] ) ? (int) $data['file_id'] : 0;
		$body    = self::clean( isset( $data['body'] ) ? (string) $data['body'] : '' );
		$reply   = isset( $data['reply_to'] ) ? self::reply_target( (int) $data['reply_to'], $cid ) : 0;

		if ( '' !== $sticker ) {
			if ( ! WPSiteChat_Stickers::is_available( $sticker ) ) {
				return new WP_Error( 'wpsitechat_sticker', __( 'This sticker is not available.', 'sd-on-chat' ), array( 'status' => 400 ) );
			}
			return self::insert(
				$cid,
				$user_id,
				'sticker',
				'',
				array(
					'sticker'  => $sticker,
					'reply_to' => $reply,
				)
			);
		}

		$check = self::check_body( $body, $file_id > 0 );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$extra = array( 'reply_to' => $reply );
		$type  = 'text';
		if ( $file_id ) {
			$file = WPSiteChat_Files::get( $file_id );
			if ( ! $file || (int) $file->user_id !== (int) $user_id || ( $file->conversation_id && (int) $file->conversation_id !== (int) $cid ) || self::file_used( $file_id ) ) {
				return new WP_Error( 'wpsitechat_file', __( 'The attachment is not available.', 'sd-on-chat' ), array( 'status' => 400 ) );
			}
			WPSiteChat_Files::attach( $file_id, $cid );
			$extra['file_id'] = $file_id;
			$type             = 'file';
		}
		$body              = self::censor( $body );
		$extra['mentions'] = implode( ',', self::find_mentions( $cid, $body, $user_id ) );
		if ( WPSiteChat_Settings::get( 'link_previews' ) ) {
			$urls = WPSiteChat_Links::extract_urls( $body );
			if ( $urls ) {
				$preview = WPSiteChat_Links::preview( $urls[0], $user_id );
				if ( $preview ) {
					$extra['preview_id'] = (int) $preview->id;
				}
			}
		}
		return self::insert( $cid, $user_id, $type, $body, $extra );
	}

	/**
	 * Validates a reply target: a visible message of the same chat.
	 *
	 * @param int $id  Message ID.
	 * @param int $cid Conversation ID.
	 * @return int
	 */
	private static function reply_target( $id, $cid ) {
		if ( $id <= 0 ) {
			return 0;
		}
		$row = self::get( $id );
		return ( $row && (int) $row->conversation_id === (int) $cid && 'system' !== $row->type && empty( $row->deleted_at ) ) ? (int) $row->id : 0;
	}

	/**
	 * Short quote of a replied-to message.
	 *
	 * @param int $id Message ID.
	 * @return array|null
	 */
	public static function reply_card( $id ) {
		$row = self::get( $id );
		if ( ! $row ) {
			return null;
		}
		$sender = WPSiteChat_Access::user_card( (int) $row->sender_id );
		return array(
			'id'      => (int) $row->id,
			'name'    => $sender['name'],
			'text'    => self::cut( self::plain( $row ), 140 ),
			'deleted' => ! empty( $row->deleted_at ),
		);
	}

	/**
	 * Validates message text.
	 *
	 * @param string $body       Text.
	 * @param bool   $allow_empty Allow empty text (attachments).
	 * @return true|WP_Error
	 */
	public static function check_body( $body, $allow_empty = false ) {
		if ( '' === trim( $body ) && ! $allow_empty ) {
			return new WP_Error( 'wpsitechat_empty', __( 'The message is empty.', 'sd-on-chat' ), array( 'status' => 400 ) );
		}
		$max = (int) WPSiteChat_Settings::get( 'max_length' );
		if ( $max <= 0 || $max > self::HARD_MAX ) {
			$max = self::HARD_MAX;
		}
		if ( mb_strlen( $body ) > $max ) {
			/* translators: %d: maximum length. */
			return new WP_Error( 'wpsitechat_too_long', sprintf( __( 'The message is too long (maximum %d characters).', 'sd-on-chat' ), $max ), array( 'status' => 400 ) );
		}
		$domain = WPSiteChat_Links::find_blocked( $body );
		if ( $domain ) {
			/* translators: %s: domain. */
			return new WP_Error( 'wpsitechat_blocked_domain', sprintf( __( 'Links to %s are not allowed.', 'sd-on-chat' ), $domain ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Normalises raw text: valid UTF-8, no control characters, at most two empty lines.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function clean( $text ) {
		$text = wp_check_invalid_utf8( $text, true );
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
		$text = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text );
		$text = preg_replace( "/\n{4,}/", "\n\n\n", $text );
		return trim( (string) $text );
	}

	/**
	 * Replaces stop-words with asterisks.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function censor( $text ) {
		if ( ! WPSiteChat_Settings::get( 'stopwords_enabled' ) ) {
			return $text;
		}
		foreach ( WPSiteChat_Settings::stopwords() as $word ) {
			$prefix = '*' === substr( $word, -1 );
			$word   = rtrim( $word, '*' );
			if ( '' === $word ) {
				continue;
			}
			$pattern = '/(?<![\p{L}\p{N}])' . preg_quote( $word, '/' ) . ( $prefix ? '[\p{L}\p{N}]*' : '(?![\p{L}\p{N}])' ) . '/iu';
			$text    = preg_replace_callback(
				$pattern,
				static function ( $m ) {
					return str_repeat( '*', mb_strlen( $m[0] ) );
				},
				$text
			);
		}
		return $text;
	}

	/**
	 * Whether a file is already attached to a message.
	 *
	 * @param int $file_id File ID.
	 * @return bool
	 */
	private static function file_used( $file_id ) {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE file_id = %d LIMIT 1', WPSiteChat_DB::table( 'messages' ), $file_id ) );
	}

	/**
	 * Inserts a message row.
	 *
	 * @param int    $cid     Conversation ID.
	 * @param int    $user_id Sender.
	 * @param string $type    text|file|sticker|system.
	 * @param string $body    Body.
	 * @param array  $extra   Extra columns.
	 * @return int|WP_Error
	 */
	public static function insert( $cid, $user_id, $type, $body, array $extra = array() ) {
		global $wpdb;
		$now = WPSiteChat_DB::now();
		$ok  = $wpdb->insert(
			WPSiteChat_DB::table( 'messages' ),
			array_merge(
				array(
					'conversation_id' => $cid,
					'sender_id'       => $user_id,
					'type'            => $type,
					'body'            => $body,
					'created_at'      => $now,
					'updated_at'      => $now,
				),
				$extra
			)
		);
		$id = (int) $wpdb->insert_id;
		if ( false === $ok || ! $id ) {
			return new WP_Error( 'wpsitechat_db', __( 'The message could not be saved.', 'sd-on-chat' ), array( 'status' => 500 ) );
		}
		$wpdb->update(
			WPSiteChat_DB::table( 'conversations' ),
			array(
				'last_message_id' => $id,
				'updated_at'      => $now,
			),
			array( 'id' => $cid )
		);
		if ( 'system' !== $type ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET last_read_id = %d WHERE conversation_id = %d AND user_id = %d', WPSiteChat_DB::table( 'participants' ), $id, $cid, $user_id ) );
		}
		WPSiteChat_Chats::forget( $cid );
		WPSiteChat_DB::bump();
		$typing = get_transient( 'wpsitechat_typing_' . $cid );
		if ( is_array( $typing ) && isset( $typing[ $user_id ] ) ) {
			unset( $typing[ $user_id ] );
			set_transient( 'wpsitechat_typing_' . $cid, $typing, 30 );
		}
		do_action( 'wpsitechat_message_sent', $id, $cid, $user_id );
		return $id;
	}

	/**
	 * Adds a system event message.
	 *
	 * @param int    $cid    Conversation ID.
	 * @param int    $actor  Actor.
	 * @param string $action created|added|removed|left|renamed.
	 * @param int    $target Target user.
	 * @param string $text   Extra text (title).
	 * @return int
	 */
	public static function system( $cid, $actor, $action, $target = 0, $text = '' ) {
		return self::insert(
			$cid,
			$actor,
			'system',
			wp_json_encode(
				array(
					'action' => $action,
					'target' => (int) $target,
					'text'   => (string) $text,
				)
			)
		);
	}

	/**
	 * Edits a message body.
	 *
	 * @param object $msg     Message row.
	 * @param int    $user_id Editor.
	 * @param string $body    New text.
	 * @return true|WP_Error
	 */
	public static function edit( $msg, $user_id, $body ) {
		global $wpdb;
		if ( (int) $msg->sender_id !== (int) $user_id || ! in_array( $msg->type, array( 'text', 'file' ), true ) || $msg->deleted_at ) {
			return new WP_Error( 'wpsitechat_forbidden', __( 'You cannot edit this message.', 'sd-on-chat' ), array( 'status' => 403 ) );
		}
		$minutes = (int) WPSiteChat_Settings::get( 'edit_minutes' );
		if ( $minutes >= 0 && time() - strtotime( $msg->created_at . ' UTC' ) > $minutes * MINUTE_IN_SECONDS ) {
			return new WP_Error( 'wpsitechat_edit_expired', __( 'The time to edit this message has expired.', 'sd-on-chat' ), array( 'status' => 403 ) );
		}
		$ban = WPSiteChat_Moderation::active_ban( $user_id );
		if ( $ban ) {
			return WPSiteChat_Moderation::ban_error( $ban );
		}
		$body  = self::clean( $body );
		$check = self::check_body( $body, 'file' === $msg->type );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$body    = self::censor( $body );
		$preview = 0;
		if ( WPSiteChat_Settings::get( 'link_previews' ) ) {
			$urls = WPSiteChat_Links::extract_urls( $body );
			if ( $urls ) {
				$row     = WPSiteChat_Links::preview( $urls[0], $user_id );
				$preview = $row ? (int) $row->id : 0;
			}
		}
		$now = WPSiteChat_DB::now();
		$wpdb->update(
			WPSiteChat_DB::table( 'messages' ),
			array(
				'body'       => $body,
				'preview_id' => $preview,
				'mentions'   => implode( ',', self::find_mentions( (int) $msg->conversation_id, $body, (int) $msg->sender_id ) ),
				'edited_at'  => $now,
				'updated_at' => $now,
			),
			array( 'id' => $msg->id )
		);
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET updated_at = %s WHERE reply_to = %d AND conversation_id = %d', WPSiteChat_DB::table( 'messages' ), $now, $msg->id, $msg->conversation_id ) );
		WPSiteChat_Chats::touch( (int) $msg->conversation_id );
		return true;
	}

	/**
	 * Soft-deletes a message.
	 *
	 * @param object $msg     Message row.
	 * @param int    $user_id Actor.
	 * @return true|WP_Error
	 */
	public static function remove( $msg, $user_id ) {
		global $wpdb;
		$own = (int) $msg->sender_id === (int) $user_id;
		$mod = WPSiteChat_Access::is_moderator( $user_id );
		if ( ( ! $own && ! $mod ) || 'system' === $msg->type ) {
			return new WP_Error( 'wpsitechat_forbidden', __( 'You cannot delete this message.', 'sd-on-chat' ), array( 'status' => 403 ) );
		}
		if ( $msg->deleted_at ) {
			return true;
		}
		$now = WPSiteChat_DB::now();
		$wpdb->update(
			WPSiteChat_DB::table( 'messages' ),
			array(
				'body'       => '',
				'preview_id' => 0,
				'deleted_at' => $now,
				'deleted_by' => $user_id,
				'updated_at' => $now,
			),
			array( 'id' => $msg->id )
		);
		if ( $msg->file_id ) {
			WPSiteChat_Files::delete( (int) $msg->file_id );
		}
		if ( ! $own ) {
			WPSiteChat_Moderation::log( $user_id, 'delete_message', (int) $msg->sender_id, (int) $msg->id, self::cut( $msg->body, 200 ) );
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET updated_at = %s WHERE reply_to = %d AND conversation_id = %d', WPSiteChat_DB::table( 'messages' ), $now, $msg->id, $msg->conversation_id ) );
		WPSiteChat_Chats::touch( (int) $msg->conversation_id );
		WPSiteChat_DB::bump();
		return true;
	}

	/**
	 * Page of history, oldest first.
	 *
	 * @param int $cid    Conversation ID.
	 * @param int $before Load messages with ID lower than this (0 = latest).
	 * @param int $limit  Page size.
	 * @return array Rows.
	 */
	public static function history( $cid, $before = 0, $limit = self::PAGE ) {
		global $wpdb;
		$limit = max( 1, min( 100, (int) $limit ) );
		if ( $before ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE conversation_id = %d AND id < %d ORDER BY id DESC LIMIT %d', WPSiteChat_DB::table( 'messages' ), $cid, $before, $limit ) );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE conversation_id = %d ORDER BY id DESC LIMIT %d', WPSiteChat_DB::table( 'messages' ), $cid, $limit ) );
		}
		return array_reverse( $rows );
	}

	/**
	 * Messages newer than an ID.
	 *
	 * @param int $cid   Conversation ID.
	 * @param int $after Message ID.
	 * @return array Rows.
	 */
	public static function newer( $cid, $after ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE conversation_id = %d AND id > %d ORDER BY id ASC LIMIT 100', WPSiteChat_DB::table( 'messages' ), $cid, $after ) );
	}

	/**
	 * Already-loaded messages changed (edited/deleted) after a time.
	 *
	 * @param int $cid   Conversation ID.
	 * @param int $upto  Highest loaded ID.
	 * @param int $since UNIX time.
	 * @return array Rows.
	 */
	public static function changed( $cid, $upto, $since ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE conversation_id = %d AND updated_at >= %s AND id <= %d AND updated_at > created_at LIMIT 200', WPSiteChat_DB::table( 'messages' ), $cid, gmdate( 'Y-m-d H:i:s', $since ), $upto ) );
	}

	/**
	 * API representation of a message.
	 *
	 * @param object $row Row.
	 * @return array
	 */
	public static function format( $row ) {
		$deleted = ! empty( $row->deleted_at );
		$out     = array(
			'id'              => (int) $row->id,
			'conversation_id' => (int) $row->conversation_id,
			'sender'          => WPSiteChat_Access::user_card( (int) $row->sender_id ),
			'type'            => $row->type,
			'body'            => $deleted ? '' : $row->body,
			'file'            => null,
			'sticker'         => null,
			'preview'         => null,
			'reply'           => null,
			'created_at'      => WPSiteChat_DB::iso( $row->created_at ),
			'edited'          => ! empty( $row->edited_at ),
			'deleted'         => $deleted,
		);
		if ( 'system' === $row->type ) {
			$data         = json_decode( $row->body, true );
			$out['body']  = '';
			$out['event'] = is_array( $data ) ? $data : array();
			if ( ! empty( $data['target'] ) ) {
				$out['event']['target_name'] = WPSiteChat_Access::user_card( (int) $data['target'] )['name'];
			}
		}
		if ( ! $deleted && $row->file_id ) {
			$file        = WPSiteChat_Files::get( (int) $row->file_id );
			$out['file'] = $file ? WPSiteChat_Files::format( $file ) : null;
		}
		if ( ! $deleted && '' !== $row->sticker ) {
			$out['sticker'] = WPSiteChat_Stickers::format( $row->sticker );
		}
		if ( ! $deleted && $row->preview_id && WPSiteChat_Settings::get( 'link_previews' ) ) {
			$out['preview'] = WPSiteChat_Links::format( WPSiteChat_Links::get( (int) $row->preview_id ) );
		}
		if ( ! $deleted && ! empty( $row->reply_to ) ) {
			$out['reply'] = self::reply_card( (int) $row->reply_to );
		}
		$out['mentions'] = empty( $row->mentions ) || $deleted ? array() : array_map( 'intval', explode( ',', $row->mentions ) );
		if ( ! $deleted && 'system' !== $row->type ) {
			self::load_reactions( array( (int) $row->id ) );
			$out['reactions'] = self::$reactions[ (int) $row->id ];
		} else {
			$out['reactions'] = array();
		}
		return $out;
	}

	/**
	 * Formats a list of rows.
	 *
	 * @param array $rows Rows.
	 * @return array
	 */
	public static function format_many( array $rows ) {
		$users = array();
		$ids   = array();
		foreach ( $rows as $row ) {
			$users[] = (int) $row->sender_id;
			$ids[]   = (int) $row->id;
		}
		if ( $users ) {
			cache_users( array_unique( $users ) );
		}
		self::load_reactions( $ids );
		return array_map( array( __CLASS__, 'format' ), $rows );
	}

	/**
	 * User IDs mentioned as "@Display Name" among the chat members.
	 *
	 * @param int    $cid     Conversation ID.
	 * @param string $body    Text.
	 * @param int    $user_id Sender.
	 * @return int[]
	 */
	public static function find_mentions( $cid, $body, $user_id ) {
		global $wpdb;
		if ( false === strpos( $body, '@' ) || ! preg_match_all( '/(?<![\p{L}\p{N}])@([\p{L}\p{N}][\p{L}\p{N}._\-]*(?: [\p{L}\p{N}][\p{L}\p{N}._\-]*){0,3})/u', $body, $m ) ) {
			return array();
		}
		$names = array();
		foreach ( array_slice( $m[1], 0, 20 ) as $chunk ) {
			$words = explode( ' ', $chunk );
			for ( $i = count( $words ); $i > 0; $i-- ) {
				$names[] = trim( rtrim( implode( ' ', array_slice( $words, 0, $i ) ), '.-_' ) );
			}
		}
		$names = array_values( array_unique( array_filter( $names ) ) );
		if ( ! $names ) {
			return array();
		}
		$place = implode( ',', array_fill( 0, count( $names ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above.
		$found = $wpdb->get_col( $wpdb->prepare( "SELECT u.ID FROM %i u INNER JOIN %i p ON p.user_id = u.ID AND p.conversation_id = %d WHERE u.ID <> %d AND u.display_name IN ($place) LIMIT 20", array_merge( array( $wpdb->users, WPSiteChat_DB::table( 'participants' ), $cid, $user_id ), $names ) ) );
		return array_map( 'intval', $found );
	}

	/**
	 * Reactions cache: message ID => list.
	 *
	 * @var array
	 */
	private static $reactions = array();

	/**
	 * Loads reactions of several messages at once.
	 *
	 * @param int[] $ids Message IDs.
	 */
	public static function load_reactions( array $ids ) {
		global $wpdb;
		$ids = array_diff( array_map( 'intval', $ids ), array_keys( self::$reactions ) );
		if ( ! $ids ) {
			return;
		}
		foreach ( $ids as $id ) {
			self::$reactions[ $id ] = array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- integer list.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT message_id, emoji, COUNT(*) AS n, MAX(user_id = %d) AS me FROM %i WHERE message_id IN (' . WPSiteChat_DB::ids( $ids ) . ') GROUP BY message_id, emoji ORDER BY MIN(created_at)', get_current_user_id(), WPSiteChat_DB::table( 'reactions' ) ) );
		foreach ( $rows as $r ) {
			self::$reactions[ (int) $r->message_id ][] = array(
				'e'  => $r->emoji,
				'n'  => (int) $r->n,
				'me' => (bool) $r->me,
			);
		}
	}

	/**
	 * Adds or removes the user's reaction.
	 *
	 * @param object $msg     Message row.
	 * @param int    $user_id User ID.
	 * @param string $emoji   Emoji.
	 * @return array|WP_Error Formatted message.
	 */
	public static function toggle_reaction( $msg, $user_id, $emoji ) {
		global $wpdb;
		$emoji = trim( (string) $emoji );
		if ( '' === $emoji || mb_strlen( $emoji ) > 8 || strlen( $emoji ) > 32 || preg_match( '/[\p{L}\p{N}\s<>&"\']/u', $emoji ) ) {
			return new WP_Error( 'wpsitechat_reaction', __( 'Unknown reaction.', 'sd-on-chat' ), array( 'status' => 400 ) );
		}
		$t    = WPSiteChat_DB::table( 'reactions' );
		$mine = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE message_id = %d AND user_id = %d AND emoji = %s', $t, $msg->id, $user_id, $emoji ) );
		if ( $mine ) {
			$wpdb->delete(
				$t,
				array(
					'message_id' => $msg->id,
					'user_id'    => $user_id,
					'emoji'      => $emoji,
				)
			);
		} else {
			$distinct = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT emoji) FROM %i WHERE message_id = %d', $t, $msg->id ) );
			$own      = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE message_id = %d AND user_id = %d', $t, $msg->id, $user_id ) );
			if ( $distinct >= 20 || $own >= 3 ) {
				return new WP_Error( 'wpsitechat_reaction', __( 'Too many reactions.', 'sd-on-chat' ), array( 'status' => 400 ) );
			}
			$wpdb->insert(
				$t,
				array(
					'message_id' => $msg->id,
					'user_id'    => $user_id,
					'emoji'      => $emoji,
					'created_at' => WPSiteChat_DB::now(),
				)
			);
		}
		$wpdb->update( WPSiteChat_DB::table( 'messages' ), array( 'updated_at' => WPSiteChat_DB::now() ), array( 'id' => $msg->id ) );
		unset( self::$reactions[ (int) $msg->id ] );
		return self::format( self::get( (int) $msg->id ) );
	}

	/**
	 * Text search inside a conversation.
	 *
	 * @param int    $cid   Conversation ID.
	 * @param string $query Text.
	 * @return array Rows, newest first.
	 */
	public static function search( $cid, $query ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE conversation_id = %d AND deleted_at IS NULL AND type IN ('text','file') AND body LIKE %s ORDER BY id DESC LIMIT 30", WPSiteChat_DB::table( 'messages' ), $cid, '%' . $wpdb->esc_like( $query ) . '%' ) );
	}

	/**
	 * Short representation for the conversation list.
	 *
	 * @param object $row Row.
	 * @return array
	 */
	public static function short( $row ) {
		$sender = WPSiteChat_Access::user_card( (int) $row->sender_id );
		return array(
			'id'          => (int) $row->id,
			'sender_id'   => (int) $row->sender_id,
			'sender_name' => $sender['name'],
			'type'        => $row->type,
			'text'        => self::plain( $row ),
			'deleted'     => ! empty( $row->deleted_at ),
			'created_at'  => WPSiteChat_DB::iso( $row->created_at ),
		);
	}

	/**
	 * Plain-text preview (emails, lists, CSV).
	 *
	 * @param object $row Row.
	 * @return string
	 */
	public static function plain( $row ) {
		if ( ! empty( $row->deleted_at ) ) {
			return __( 'Message deleted', 'sd-on-chat' );
		}
		if ( 'sticker' === $row->type ) {
			return __( '[Sticker]', 'sd-on-chat' );
		}
		if ( 'system' === $row->type ) {
			return '';
		}
		$text = preg_replace( '/(\*\*|__)(.+?)\1/u', '$2', (string) $row->body );
		$text = preg_replace( '/\*(.+?)\*/u', '$1', $text );
		if ( 'file' === $row->type && '' === trim( $text ) ) {
			$file = WPSiteChat_Files::get( (int) $row->file_id );
			/* translators: %s: file name. */
			$text = sprintf( __( '[File] %s', 'sd-on-chat' ), $file ? $file->name : '' );
		}
		return self::cut( $text, 140 );
	}

	/**
	 * Cuts plain text to a length.
	 *
	 * @param string $text Text.
	 * @param int    $len  Max characters.
	 * @return string
	 */
	public static function cut( $text, $len ) {
		$text = trim( preg_replace( '/\s+/u', ' ', (string) $text ) );
		return mb_strlen( $text ) > $len ? mb_substr( $text, 0, $len - 1 ) . '…' : $text;
	}
}
