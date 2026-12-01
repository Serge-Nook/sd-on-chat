<?php
/**
 * Conversations and participants.
 *
 * @package SDONChat
 */

defined( 'ABSPATH' ) || exit;

/**
 * Conversation repository.
 */
class WPSiteChat_Chats {

	/**
	 * Request cache of conversation rows.
	 *
	 * @var array
	 */
	private static $rows = array();

	/**
	 * ID of the global SD-ON chat.
	 *
	 * @return int
	 */
	public static function global_id() {
		return (int) get_option( 'wpsitechat_global_id', 0 );
	}

	/**
	 * Whether the conversation is the global SD-ON chat.
	 *
	 * @param int|object $conv Conversation ID or row.
	 * @return bool
	 */
	public static function is_global( $conv ) {
		$row = is_object( $conv ) ? $conv : self::get( (int) $conv );
		return $row && 'global' === $row->type;
	}

	/**
	 * Creates the global SD-ON chat if it does not exist.
	 *
	 * @return int
	 */
	public static function ensure_global() {
		global $wpdb;
		$id = self::global_id();
		if ( $id && self::get( $id, true ) ) {
			return $id;
		}
		$table = WPSiteChat_DB::table( 'conversations' );
		$id    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE type = %s ORDER BY id LIMIT 1', $table, 'global' ) );
		if ( ! $id ) {
			$title = trim( (string) WPSiteChat_Settings::get( 'global_title' ) );
			$wpdb->insert(
				$table,
				array(
					'type'       => 'global',
					'title'      => '' !== $title ? $title : 'SD-ON',
					'created_by' => 0,
					'created_at' => WPSiteChat_DB::now(),
					'updated_at' => WPSiteChat_DB::now(),
				)
			);
			$id = (int) $wpdb->insert_id;
		}
		update_option( 'wpsitechat_global_id', $id, true );
		return $id;
	}

	/**
	 * Adds every user with chat access to the global chat and removes users without access.
	 */
	public static function sync_global_members() {
		$cid   = self::ensure_global();
		$paged = 1;
		do {
			$ids = get_users(
				array(
					'fields'  => 'ID',
					'number'  => 500,
					'paged'   => $paged,
					'orderby' => 'ID',
				)
			);
			foreach ( $ids as $uid ) {
				self::sync_global_user( (int) $uid, $cid );
			}
			++$paged;
		} while ( count( $ids ) === 500 ); // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found
	}

	/**
	 * Syncs global chat membership of one user.
	 *
	 * @param int $user_id User ID.
	 * @param int $cid     Global chat ID (optional).
	 */
	public static function sync_global_user( $user_id, $cid = 0 ) {
		$cid = $cid ? $cid : self::global_id();
		if ( ! $cid ) {
			return;
		}
		if ( WPSiteChat_Access::can_chat( $user_id ) ) {
			self::add_participant( $cid, $user_id );
		} elseif ( WPSiteChat_Settings::get( 'enabled' ) ) {
			self::remove_participant( $cid, $user_id, true );
		}
	}

	/**
	 * Conversation row.
	 *
	 * @param int  $id    Conversation ID.
	 * @param bool $fresh Skip cache.
	 * @return object|null
	 */
	public static function get( $id, $fresh = false ) {
		global $wpdb;
		$id = (int) $id;
		if ( ! $id ) {
			return null;
		}
		if ( $fresh || ! array_key_exists( $id, self::$rows ) ) {
			self::$rows[ $id ] = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', WPSiteChat_DB::table( 'conversations' ), $id ) );
		}
		return self::$rows[ $id ];
	}

	/**
	 * Clears the row cache for a conversation.
	 *
	 * @param int $id Conversation ID.
	 */
	public static function forget( $id ) {
		unset( self::$rows[ (int) $id ] );
	}

	/**
	 * Participant row.
	 *
	 * @param int $cid     Conversation ID.
	 * @param int $user_id User ID.
	 * @return object|null
	 */
	public static function participant( $cid, $user_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE conversation_id = %d AND user_id = %d', WPSiteChat_DB::table( 'participants' ), $cid, $user_id ) );
	}

	/**
	 * Whether the user participates in the conversation.
	 *
	 * @param int $cid     Conversation ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function is_participant( $cid, $user_id ) {
		return (bool) self::participant( $cid, $user_id );
	}

	/**
	 * Participant user IDs.
	 *
	 * @param int $cid Conversation ID.
	 * @return int[]
	 */
	public static function participant_ids( $cid ) {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT user_id FROM %i WHERE conversation_id = %d', WPSiteChat_DB::table( 'participants' ), $cid ) ) );
	}

	/**
	 * Adds a participant. New participants start with everything read.
	 *
	 * @param int    $cid     Conversation ID.
	 * @param int    $user_id User ID.
	 * @param string $role    member|admin.
	 * @return bool True when inserted.
	 */
	public static function add_participant( $cid, $user_id, $role = 'member' ) {
		global $wpdb;
		$conv = self::get( $cid );
		if ( ! $conv || ! $user_id ) {
			return false;
		}
		$done = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (conversation_id, user_id, role, last_read_id, notified_id, joined_at) VALUES (%d, %d, %s, %d, %d, %s)',
				WPSiteChat_DB::table( 'participants' ),
				$cid,
				$user_id,
				$role,
				$conv->last_message_id,
				$conv->last_message_id,
				WPSiteChat_DB::now()
			)
		);
		if ( $done ) {
			self::touch( $cid );
		}
		return (bool) $done;
	}

	/**
	 * Removes a participant. The global chat refuses unless forced (role sync).
	 *
	 * @param int  $cid     Conversation ID.
	 * @param int  $user_id User ID.
	 * @param bool $force   Allow for the global chat.
	 * @return bool
	 */
	public static function remove_participant( $cid, $user_id, $force = false ) {
		global $wpdb;
		if ( ! $force && self::is_global( $cid ) ) {
			return false;
		}
		$done = $wpdb->delete(
			WPSiteChat_DB::table( 'participants' ),
			array(
				'conversation_id' => $cid,
				'user_id'         => $user_id,
			)
		);
		if ( $done ) {
			self::touch( $cid );
			WPSiteChat_DB::bump();
		}
		return (bool) $done;
	}

	/**
	 * Sets updated_at to now.
	 *
	 * @param int $cid Conversation ID.
	 */
	public static function touch( $cid ) {
		global $wpdb;
		$wpdb->update( WPSiteChat_DB::table( 'conversations' ), array( 'updated_at' => WPSiteChat_DB::now() ), array( 'id' => $cid ) );
		self::forget( $cid );
	}

	/**
	 * Direct key for a pair of users.
	 *
	 * @param int $a User A.
	 * @param int $b User B.
	 * @return string
	 */
	public static function direct_key( $a, $b ) {
		return min( $a, $b ) . ':' . max( $a, $b );
	}

	/**
	 * Finds or creates a direct conversation.
	 *
	 * @param int $a User A.
	 * @param int $b User B.
	 * @return int
	 */
	public static function direct( $a, $b ) {
		global $wpdb;
		$table = WPSiteChat_DB::table( 'conversations' );
		$key   = self::direct_key( $a, $b );
		$id    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE direct_key = %s', $table, $key ) );
		if ( ! $id ) {
			$wpdb->insert(
				$table,
				array(
					'type'       => 'direct',
					'title'      => '',
					'created_by' => $a,
					'direct_key' => $key,
					'created_at' => WPSiteChat_DB::now(),
					'updated_at' => WPSiteChat_DB::now(),
				)
			);
			$id = (int) $wpdb->insert_id;
			if ( ! $id ) {
				$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE direct_key = %s', $table, $key ) );
			}
		}
		self::add_participant( $id, $a );
		self::add_participant( $id, $b );
		return $id;
	}

	/**
	 * Creates a group room.
	 *
	 * @param string $title       Title.
	 * @param int    $creator     Creator (room admin).
	 * @param int[]  $members     Other members.
	 * @param int    $avatar_file Uploaded avatar file ID.
	 * @return int
	 */
	public static function create_group( $title, $creator, array $members, $avatar_file = 0 ) {
		global $wpdb;
		$wpdb->insert(
			WPSiteChat_DB::table( 'conversations' ),
			array(
				'type'        => 'group',
				'title'       => $title,
				'avatar_file' => $avatar_file,
				'created_by'  => $creator,
				'created_at'  => WPSiteChat_DB::now(),
				'updated_at'  => WPSiteChat_DB::now(),
			)
		);
		$cid = (int) $wpdb->insert_id;
		if ( $avatar_file ) {
			WPSiteChat_Files::attach( $avatar_file, $cid );
		}
		self::add_participant( $cid, $creator, 'admin' );
		WPSiteChat_Messages::system( $cid, $creator, 'created', 0, $title );
		foreach ( $members as $uid ) {
			if ( (int) $uid !== (int) $creator && WPSiteChat_Access::can_chat( $uid ) && self::add_participant( $cid, (int) $uid ) ) {
				WPSiteChat_Messages::system( $cid, $creator, 'added', (int) $uid );
			}
		}
		return $cid;
	}

	/**
	 * Updates title/avatar.
	 *
	 * @param int   $cid  Conversation ID.
	 * @param array $data Fields: title, avatar_file.
	 */
	public static function update( $cid, array $data ) {
		global $wpdb;
		$data['updated_at'] = WPSiteChat_DB::now();
		$wpdb->update( WPSiteChat_DB::table( 'conversations' ), $data, array( 'id' => $cid ) );
		self::forget( $cid );
		WPSiteChat_DB::bump();
	}

	/**
	 * Deletes a conversation with its messages and files.
	 *
	 * @param int $cid Conversation ID.
	 * @return bool
	 */
	public static function delete( $cid ) {
		global $wpdb;
		if ( self::is_global( $cid ) ) {
			return false;
		}
		$files = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE conversation_id = %d', WPSiteChat_DB::table( 'files' ), $cid ) );
		foreach ( $files as $fid ) {
			WPSiteChat_Files::delete( (int) $fid );
		}
		$wpdb->query( $wpdb->prepare( 'DELETE r FROM %i r INNER JOIN %i m ON m.id = r.message_id WHERE m.conversation_id = %d', WPSiteChat_DB::table( 'reports' ), WPSiteChat_DB::table( 'messages' ), $cid ) );
		$wpdb->delete( WPSiteChat_DB::table( 'messages' ), array( 'conversation_id' => $cid ) );
		$wpdb->delete( WPSiteChat_DB::table( 'participants' ), array( 'conversation_id' => $cid ) );
		$wpdb->delete( WPSiteChat_DB::table( 'conversations' ), array( 'id' => $cid ) );
		self::forget( $cid );
		WPSiteChat_DB::bump();
		return true;
	}

	/**
	 * Members with roles.
	 *
	 * @param int $cid   Conversation ID.
	 * @param int $limit Max members.
	 * @return array
	 */
	public static function members( $cid, $limit = 200 ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, role FROM %i WHERE conversation_id = %d ORDER BY role = %s DESC, joined_at LIMIT %d', WPSiteChat_DB::table( 'participants' ), $cid, 'admin', $limit ) );
		$out  = array();
		foreach ( $rows as $row ) {
			$card         = WPSiteChat_Access::user_card( $row->user_id );
			$card['role'] = $row->role;
			$out[]        = $card;
		}
		return $out;
	}

	/**
	 * Member count.
	 *
	 * @param int $cid Conversation ID.
	 * @return int
	 */
	public static function member_count( $cid ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE conversation_id = %d', WPSiteChat_DB::table( 'participants' ), $cid ) );
	}

	/**
	 * Unread counts per conversation for a user (cached by revision).
	 *
	 * @param int $user_id User ID.
	 * @return array conversation_id => count
	 */
	public static function unread_map( $user_id ) {
		global $wpdb;
		$key    = 'wpsitechat_unread_' . $user_id;
		$rev    = WPSiteChat_DB::rev();
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['rev'] ) && $cached['rev'] === $rev ) {
			return $cached['map'];
		}
		$blocked = WPSiteChat_Moderation::blocked_ids( $user_id );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- integer list / prepared fragment.
				'SELECT m.conversation_id AS cid, COUNT(*) AS cnt FROM %i p INNER JOIN %i m ON m.conversation_id = p.conversation_id AND m.id > p.last_read_id WHERE p.user_id = %d AND m.sender_id <> %d AND m.deleted_at IS NULL AND m.type <> %s AND m.sender_id NOT IN (' . WPSiteChat_DB::ids( $blocked ) . ') GROUP BY m.conversation_id', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list.
				// phpcs:enable
				WPSiteChat_DB::table( 'participants' ),
				WPSiteChat_DB::table( 'messages' ),
				$user_id,
				$user_id,
				'system'
			)
		);
		$map = array();
		foreach ( $rows as $row ) {
			$map[ (int) $row->cid ] = (int) $row->cnt;
		}
		$hidden = self::hidden_ids( $user_id );
		foreach ( $hidden as $cid ) {
			unset( $map[ $cid ] );
		}
		set_transient(
			$key,
			array(
				'rev' => $rev,
				'map' => $map,
			),
			HOUR_IN_SECONDS
		);
		return $map;
	}

	/**
	 * Drops the cached unread counts of a user.
	 *
	 * @param int $user_id User ID.
	 */
	public static function forget_unread( $user_id ) {
		delete_transient( 'wpsitechat_unread_' . $user_id );
	}

	/**
	 * Direct conversations hidden because the user blocked the peer.
	 *
	 * @param int $user_id User ID.
	 * @return int[]
	 */
	public static function hidden_ids( $user_id ) {
		$blocked = WPSiteChat_Moderation::blocked_ids( $user_id );
		$out     = array();
		foreach ( $blocked as $peer ) {
			$out[] = self::direct_key( $user_id, $peer );
		}
		if ( ! $out ) {
			return array();
		}
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $out ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- dynamic placeholder list.
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE direct_key IN ($placeholders)", array_merge( array( WPSiteChat_DB::table( 'conversations' ) ), $out ) ) ) );
	}

	/**
	 * Conversation summaries for the user's list.
	 *
	 * @param int $user_id User ID.
	 * @param int $since   Only conversations changed after this UNIX time (0 = all).
	 * @return array
	 */
	public static function list_for_user( $user_id, $since = 0 ) {
		global $wpdb;
		$where = '';
		if ( $since ) {
			$date  = gmdate( 'Y-m-d H:i:s', $since );
			$where = $wpdb->prepare( ' AND (c.updated_at >= %s OR p.joined_at >= %s)', $date, $date );
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- integer list / prepared fragment.
				'SELECT c.*, p.role AS my_role, p.last_read_id FROM %i c INNER JOIN %i p ON p.conversation_id = c.id AND p.user_id = %d WHERE 1=1' . $where . ' ORDER BY c.last_message_id DESC, c.id DESC LIMIT 300', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prepared above.
				// phpcs:enable
				WPSiteChat_DB::table( 'conversations' ),
				WPSiteChat_DB::table( 'participants' ),
				$user_id
			)
		);
		return self::summaries( $rows, $user_id );
	}

	/**
	 * IDs of all visible conversations of a user.
	 *
	 * @param int $user_id User ID.
	 * @return int[]
	 */
	public static function ids_for_user( $user_id ) {
		global $wpdb;
		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT conversation_id FROM %i WHERE user_id = %d', WPSiteChat_DB::table( 'participants' ), $user_id ) ) );
		return array_values( array_diff( $ids, self::hidden_ids( $user_id ) ) );
	}

	/**
	 * Single summary.
	 *
	 * @param int $cid     Conversation ID.
	 * @param int $user_id Viewer.
	 * @return array|null
	 */
	public static function summary( $cid, $user_id ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT c.*, p.role AS my_role, p.last_read_id FROM %i c INNER JOIN %i p ON p.conversation_id = c.id AND p.user_id = %d WHERE c.id = %d',
				WPSiteChat_DB::table( 'conversations' ),
				WPSiteChat_DB::table( 'participants' ),
				$user_id,
				$cid
			)
		);
		$list = self::summaries( $rows, $user_id );
		return $list ? $list[0] : null;
	}

	/**
	 * Builds summaries from joined rows.
	 *
	 * @param array $rows    Rows.
	 * @param int   $user_id Viewer.
	 * @return array
	 */
	private static function summaries( array $rows, $user_id ) {
		global $wpdb;
		if ( ! $rows ) {
			return array();
		}
		$hidden  = self::hidden_ids( $user_id );
		$unread  = self::unread_map( $user_id );
		$last    = array();
		$peers   = array();
		$counts  = array();
		$msg_ids = array();
		$direct  = array();
		$groups  = array();
		foreach ( $rows as $row ) {
			if ( $row->last_message_id ) {
				$msg_ids[] = (int) $row->last_message_id;
			}
			if ( 'direct' === $row->type ) {
				$direct[] = (int) $row->id;
			} else {
				$groups[] = (int) $row->id;
			}
		}
		if ( $msg_ids ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- integer list.
			foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id IN (' . WPSiteChat_DB::ids( $msg_ids ) . ')', WPSiteChat_DB::table( 'messages' ) ) ) as $m ) {
				$last[ (int) $m->conversation_id ] = $m;
			}
		}
		if ( $direct ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- integer list.
			foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT conversation_id, user_id FROM %i WHERE user_id <> %d AND conversation_id IN (' . WPSiteChat_DB::ids( $direct ) . ')', WPSiteChat_DB::table( 'participants' ), $user_id ) ) as $p ) {
				$peers[ (int) $p->conversation_id ] = (int) $p->user_id;
			}
		}
		if ( $groups ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- integer list.
			foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT conversation_id, COUNT(*) AS cnt FROM %i WHERE conversation_id IN (' . WPSiteChat_DB::ids( $groups ) . ') GROUP BY conversation_id', WPSiteChat_DB::table( 'participants' ) ) ) as $p ) {
				$counts[ (int) $p->conversation_id ] = (int) $p->cnt;
			}
		}
		$out = array();
		foreach ( $rows as $row ) {
			$cid = (int) $row->id;
			if ( in_array( $cid, $hidden, true ) ) {
				continue;
			}
			$item = array(
				'id'           => $cid,
				'type'         => $row->type,
				'title'        => $row->title,
				'avatar'       => $row->avatar_file ? WPSiteChat_Files::url( (int) $row->avatar_file ) : WPSITECHAT_URL . 'assets/img/group.svg',
				'pinned'       => 'global' === $row->type,
				'role'         => $row->my_role,
				'owner'        => (int) $row->created_by,
				'members'      => isset( $counts[ $cid ] ) ? $counts[ $cid ] : ( 'direct' === $row->type ? 2 : 0 ),
				'peer'         => null,
				'last'         => isset( $last[ $cid ] ) ? WPSiteChat_Messages::short( $last[ $cid ] ) : null,
				'unread'       => isset( $unread[ $cid ] ) ? $unread[ $cid ] : 0,
				'last_read_id' => (int) $row->last_read_id,
				'pin'          => empty( $row->pinned_message_id ) ? null : WPSiteChat_Messages::reply_card( (int) $row->pinned_message_id ),
				'can_pin'      => self::can_pin( $row, $user_id ),
				'updated_at'   => WPSiteChat_DB::iso( $row->updated_at ),
			);
			if ( 'global' === $row->type ) {
				$item['avatar'] = WPSITECHAT_URL . 'assets/img/sdon.svg';
			}
			if ( 'direct' === $row->type ) {
				$peer           = isset( $peers[ $cid ] ) ? $peers[ $cid ] : 0;
				$item['peer']   = WPSiteChat_Access::user_card( $peer );
				$item['title']  = $item['peer']['name'];
				$item['avatar'] = $item['peer']['avatar'];
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * Whether a user may pin messages in a conversation (joined row with my_role).
	 *
	 * @param object $row     Conversation row.
	 * @param int    $user_id User ID.
	 * @return bool
	 */
	public static function can_pin( $row, $user_id ) {
		if ( 'direct' === $row->type || WPSiteChat_Access::is_moderator( $user_id ) ) {
			return true;
		}
		return 'group' === $row->type && isset( $row->my_role ) && 'admin' === $row->my_role;
	}

	/**
	 * Highest last_read_id among the other participants.
	 *
	 * @param int $cid     Conversation ID.
	 * @param int $user_id Viewer.
	 * @return int
	 */
	public static function read_upto( $cid, $user_id ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(last_read_id) FROM %i WHERE conversation_id = %d AND user_id <> %d', WPSiteChat_DB::table( 'participants' ), $cid, $user_id ) );
	}

	/**
	 * Marks messages read up to an ID.
	 *
	 * @param int $cid        Conversation ID.
	 * @param int $user_id    User ID.
	 * @param int $message_id Message ID (0 = latest).
	 * @return int New last_read_id.
	 */
	public static function mark_read( $cid, $user_id, $message_id = 0 ) {
		global $wpdb;
		$conv = self::get( $cid, true );
		if ( ! $conv ) {
			return 0;
		}
		$upto = $message_id ? min( (int) $message_id, (int) $conv->last_message_id ) : (int) $conv->last_message_id;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET last_read_id = GREATEST(last_read_id, %d), notified_id = GREATEST(notified_id, %d) WHERE conversation_id = %d AND user_id = %d', WPSiteChat_DB::table( 'participants' ), $upto, $upto, $cid, $user_id ) );
		self::forget_unread( $user_id );
		return $upto;
	}

	/**
	 * Typing users of a conversation (excluding the viewer).
	 *
	 * @param int $cid     Conversation ID.
	 * @param int $user_id Viewer.
	 * @return string[] Names.
	 */
	public static function typing( $cid, $user_id ) {
		$data = get_transient( 'wpsitechat_typing_' . $cid );
		$out  = array();
		if ( is_array( $data ) ) {
			foreach ( $data as $uid => $ts ) {
				if ( (int) $uid !== (int) $user_id && time() - $ts < 6 ) {
					$card  = WPSiteChat_Access::user_card( $uid );
					$out[] = $card['name'];
				}
			}
		}
		return $out;
	}

	/**
	 * Registers that a user is typing.
	 *
	 * @param int $cid     Conversation ID.
	 * @param int $user_id User ID.
	 */
	public static function set_typing( $cid, $user_id ) {
		$key  = 'wpsitechat_typing_' . $cid;
		$data = get_transient( $key );
		$data = is_array( $data ) ? $data : array();
		foreach ( $data as $uid => $ts ) {
			if ( time() - $ts > 10 ) {
				unset( $data[ $uid ] );
			}
		}
		$data[ $user_id ] = time();
		set_transient( $key, $data, 30 );
	}
}
