<?php
/**
 * Bans (mutes), reports, user block lists and the moderation log.
 *
 * @package SDONChat
 */

defined( 'ABSPATH' ) || exit;

/**
 * Moderation.
 */
class WPSiteChat_Moderation {

	const DURATIONS = array(
		'10min'   => 600,
		'60min'   => 3600,
		'forever' => 0,
	);

	/**
	 * Request cache of active bans.
	 *
	 * @var array
	 */
	private static $bans = array();

	/**
	 * Request cache of block lists.
	 *
	 * @var array
	 */
	private static $blocks = array();

	/**
	 * Active ban of a user.
	 *
	 * @param int $user_id User ID.
	 * @return object|null
	 */
	public static function active_ban( $user_id ) {
		global $wpdb;
		$user_id = (int) $user_id;
		if ( ! array_key_exists( $user_id, self::$bans ) ) {
			self::$bans[ $user_id ] = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE user_id = %d AND lifted_at IS NULL AND (expires_at IS NULL OR expires_at > %s) ORDER BY expires_at IS NULL DESC, expires_at DESC LIMIT 1',
					WPSiteChat_DB::table( 'bans' ),
					$user_id,
					WPSiteChat_DB::now()
				)
			);
		}
		return self::$bans[ $user_id ];
	}

	/**
	 * Ban info for the client.
	 *
	 * @param object|null $ban Ban row.
	 * @return array|null
	 */
	public static function ban_info( $ban ) {
		if ( ! $ban ) {
			return null;
		}
		return array(
			'forever'  => null === $ban->expires_at,
			'until'    => WPSiteChat_DB::iso( $ban->expires_at ),
			'until_ts' => $ban->expires_at ? strtotime( $ban->expires_at . ' UTC' ) : 0,
			'reason'   => $ban->reason,
			'message'  => self::ban_message( $ban ),
		);
	}

	/**
	 * Human-readable ban message.
	 *
	 * @param object $ban Ban row.
	 * @return string
	 */
	public static function ban_message( $ban ) {
		if ( null === $ban->expires_at ) {
			return __( 'You are blocked in the chat permanently.', 'sd-on-chat' );
		}
		$ts = strtotime( $ban->expires_at . ' UTC' );
		/* translators: %s: date and time. */
		return sprintf( __( 'You are blocked until %s.', 'sd-on-chat' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) );
	}

	/**
	 * REST error for a banned user.
	 *
	 * @param object $ban Ban row.
	 * @return WP_Error
	 */
	public static function ban_error( $ban ) {
		return new WP_Error(
			'wpsitechat_banned',
			self::ban_message( $ban ),
			array(
				'status' => 403,
				'ban'    => self::ban_info( $ban ),
			)
		);
	}

	/**
	 * Blocks a user from sending messages.
	 *
	 * @param int    $user_id  Target.
	 * @param int    $by       Moderator.
	 * @param string $duration 10min|60min|forever.
	 * @param string $reason   Reason.
	 * @return int|WP_Error Ban ID.
	 */
	public static function ban( $user_id, $by, $duration, $reason = '' ) {
		global $wpdb;
		if ( ! isset( self::DURATIONS[ $duration ] ) ) {
			return new WP_Error( 'wpsitechat_duration', __( 'Unknown block duration.', 'sd-on-chat' ), array( 'status' => 400 ) );
		}
		if ( ! get_userdata( $user_id ) || (int) $user_id === (int) $by ) {
			return new WP_Error( 'wpsitechat_user', __( 'This user cannot be blocked.', 'sd-on-chat' ), array( 'status' => 400 ) );
		}
		if ( user_can( $user_id, 'manage_options' ) || ( WPSiteChat_Access::is_moderator( $user_id ) && ! user_can( $by, 'manage_options' ) ) ) {
			return new WP_Error( 'wpsitechat_user', __( 'This user cannot be blocked.', 'sd-on-chat' ), array( 'status' => 403 ) );
		}
		self::lift_all( $user_id, $by );
		$seconds = self::DURATIONS[ $duration ];
		$reason  = mb_substr( sanitize_text_field( $reason ), 0, 255 );
		$wpdb->insert(
			WPSiteChat_DB::table( 'bans' ),
			array(
				'user_id'    => $user_id,
				'banned_by'  => $by,
				'expires_at' => $seconds ? WPSiteChat_DB::now( $seconds ) : null,
				'reason'     => $reason,
				'created_at' => WPSiteChat_DB::now(),
			)
		);
		$id = (int) $wpdb->insert_id;
		unset( self::$bans[ (int) $user_id ] );
		self::log( $by, 'ban', $user_id, 0, $duration . ( '' !== $reason ? ': ' . $reason : '' ) );
		return $id;
	}

	/**
	 * Lifts active bans without logging.
	 *
	 * @param int $user_id Target.
	 * @param int $by      Moderator.
	 * @return int Rows lifted.
	 */
	private static function lift_all( $user_id, $by ) {
		global $wpdb;
		unset( self::$bans[ (int) $user_id ] );
		return (int) $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET lifted_at = %s, lifted_by = %d WHERE user_id = %d AND lifted_at IS NULL AND (expires_at IS NULL OR expires_at > %s)',
				WPSiteChat_DB::table( 'bans' ),
				WPSiteChat_DB::now(),
				$by,
				$user_id,
				WPSiteChat_DB::now()
			)
		);
	}

	/**
	 * Lifts a ban early.
	 *
	 * @param int $user_id Target.
	 * @param int $by      Moderator.
	 * @return bool
	 */
	public static function unban( $user_id, $by ) {
		$done = self::lift_all( $user_id, $by );
		if ( $done ) {
			self::log( $by, 'unban', $user_id );
		}
		return $done > 0;
	}

	/**
	 * Active bans.
	 *
	 * @return array
	 */
	public static function active_bans() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE lifted_at IS NULL AND (expires_at IS NULL OR expires_at > %s) ORDER BY created_at DESC LIMIT 500', WPSiteChat_DB::table( 'bans' ), WPSiteChat_DB::now() ) );
		$out  = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'id'         => (int) $row->id,
				'user'       => WPSiteChat_Access::user_card( (int) $row->user_id ),
				'by'         => WPSiteChat_Access::user_card( (int) $row->banned_by ),
				'forever'    => null === $row->expires_at,
				'expires_at' => WPSiteChat_DB::iso( $row->expires_at ),
				'reason'     => $row->reason,
				'created_at' => WPSiteChat_DB::iso( $row->created_at ),
			);
		}
		return $out;
	}

	/**
	 * Writes a moderation log entry.
	 *
	 * @param int    $actor   Actor.
	 * @param string $action  Action.
	 * @param int    $user    Target user.
	 * @param int    $message Target message.
	 * @param string $details Details.
	 */
	public static function log( $actor, $action, $user = 0, $message = 0, $details = '' ) {
		global $wpdb;
		$wpdb->insert(
			WPSiteChat_DB::table( 'modlog' ),
			array(
				'actor_id'       => $actor,
				'action'         => $action,
				'target_user'    => $user,
				'target_message' => $message,
				'details'        => (string) $details,
				'created_at'     => WPSiteChat_DB::now(),
			)
		);
	}

	/**
	 * Log entries.
	 *
	 * @param int $page  Page (1-based).
	 * @param int $limit Page size.
	 * @return array Rows.
	 */
	public static function logs( $page = 1, $limit = 50 ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', WPSiteChat_DB::table( 'modlog' ), $limit, max( 0, $page - 1 ) * $limit ) );
	}

	/**
	 * Files a report on a message.
	 *
	 * @param object $msg      Message row.
	 * @param int    $reporter Reporter.
	 * @param string $reason   Reason.
	 * @return int|WP_Error
	 */
	public static function report( $msg, $reporter, $reason ) {
		global $wpdb;
		$reason = mb_substr( sanitize_text_field( $reason ), 0, 255 );
		if ( '' === $reason ) {
			return new WP_Error( 'wpsitechat_reason', __( 'Please specify a reason.', 'sd-on-chat' ), array( 'status' => 400 ) );
		}
		if ( (int) $msg->sender_id === (int) $reporter ) {
			return new WP_Error( 'wpsitechat_own', __( 'You cannot report your own message.', 'sd-on-chat' ), array( 'status' => 400 ) );
		}
		$table    = WPSiteChat_DB::table( 'reports' );
		$existing = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE message_id = %d AND reporter_id = %d AND status = %s', $table, $msg->id, $reporter, 'open' ) );
		if ( $existing ) {
			return $existing;
		}
		if ( ! WPSiteChat_Rate::hit( 'report', 10, 600, $reporter ) ) {
			return new WP_Error( 'wpsitechat_rate', __( 'Too many reports. Please wait a little.', 'sd-on-chat' ), array( 'status' => 429 ) );
		}
		$wpdb->insert(
			$table,
			array(
				'message_id'  => $msg->id,
				'reporter_id' => $reporter,
				'reason'      => $reason,
				'status'      => 'open',
				'created_at'  => WPSiteChat_DB::now(),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Reports with their messages.
	 *
	 * @param string $status open|resolved|dismissed|all.
	 * @return array
	 */
	public static function reports( $status = 'open' ) {
		global $wpdb;
		$r = WPSiteChat_DB::table( 'reports' );
		$m = WPSiteChat_DB::table( 'messages' );
		if ( 'all' === $status ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT r.*, m.sender_id, m.conversation_id, m.body, m.type AS message_type, m.deleted_at FROM %i r LEFT JOIN %i m ON m.id = r.message_id ORDER BY r.id DESC LIMIT 200', $r, $m ) );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT r.*, m.sender_id, m.conversation_id, m.body, m.type AS message_type, m.deleted_at FROM %i r LEFT JOIN %i m ON m.id = r.message_id WHERE r.status = %s ORDER BY r.id DESC LIMIT 200', $r, $m, $status ) );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'id'              => (int) $row->id,
				'message_id'      => (int) $row->message_id,
				'conversation_id' => (int) $row->conversation_id,
				'reason'          => $row->reason,
				'status'          => $row->status,
				'reporter'        => WPSiteChat_Access::user_card( (int) $row->reporter_id ),
				'sender'          => WPSiteChat_Access::user_card( (int) $row->sender_id ),
				'body'            => $row->deleted_at ? '' : (string) $row->body,
				'deleted'         => ! empty( $row->deleted_at ),
				'created_at'      => WPSiteChat_DB::iso( $row->created_at ),
			);
		}
		return $out;
	}

	/**
	 * Closes a report.
	 *
	 * @param int    $id     Report ID.
	 * @param int    $by     Moderator.
	 * @param string $status resolved|dismissed.
	 * @return bool
	 */
	public static function resolve( $id, $by, $status = 'resolved' ) {
		global $wpdb;
		$status = 'dismissed' === $status ? 'dismissed' : 'resolved';
		$done   = $wpdb->update(
			WPSiteChat_DB::table( 'reports' ),
			array(
				'status'      => $status,
				'resolved_by' => $by,
				'resolved_at' => WPSiteChat_DB::now(),
			),
			array( 'id' => $id )
		);
		if ( $done ) {
			self::log( $by, 'report_' . $status, 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT message_id FROM %i WHERE id = %d', WPSiteChat_DB::table( 'reports' ), $id ) ) );
		}
		return (bool) $done;
	}

	/**
	 * Number of open reports.
	 *
	 * @return int
	 */
	public static function open_reports_count() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', WPSiteChat_DB::table( 'reports' ), 'open' ) );
	}

	/**
	 * Users blocked by a user.
	 *
	 * @param int $user_id User ID.
	 * @return int[]
	 */
	public static function blocked_ids( $user_id ) {
		global $wpdb;
		$user_id = (int) $user_id;
		if ( ! isset( self::$blocks[ $user_id ] ) ) {
			self::$blocks[ $user_id ] = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT blocked_id FROM %i WHERE user_id = %d', WPSiteChat_DB::table( 'blocks' ), $user_id ) ) );
		}
		return self::$blocks[ $user_id ];
	}

	/**
	 * Whether either user blocked the other.
	 *
	 * @param int $a User A.
	 * @param int $b User B.
	 * @return bool
	 */
	public static function is_blocked_between( $a, $b ) {
		return in_array( (int) $b, self::blocked_ids( $a ), true ) || in_array( (int) $a, self::blocked_ids( $b ), true );
	}

	/**
	 * Adds a user to the block list.
	 *
	 * @param int $user_id User.
	 * @param int $blocked Blocked user.
	 * @return bool
	 */
	public static function block( $user_id, $blocked ) {
		global $wpdb;
		if ( (int) $user_id === (int) $blocked || ! get_userdata( $blocked ) ) {
			return false;
		}
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (user_id, blocked_id, created_at) VALUES (%d, %d, %s)', WPSiteChat_DB::table( 'blocks' ), $user_id, $blocked, WPSiteChat_DB::now() ) );
		self::blocks_changed( $user_id );
		return true;
	}

	/**
	 * Removes a user from the block list.
	 *
	 * @param int $user_id User.
	 * @param int $blocked Blocked user.
	 * @return bool
	 */
	public static function unblock( $user_id, $blocked ) {
		global $wpdb;
		$done = $wpdb->delete(
			WPSiteChat_DB::table( 'blocks' ),
			array(
				'user_id'    => $user_id,
				'blocked_id' => $blocked,
			)
		);
		self::blocks_changed( $user_id );
		$cid = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE direct_key = %s', WPSiteChat_DB::table( 'conversations' ), WPSiteChat_Chats::direct_key( $user_id, $blocked ) ) );
		if ( $cid ) {
			WPSiteChat_Chats::touch( $cid );
		}
		return (bool) $done;
	}

	/**
	 * Invalidates block caches.
	 *
	 * @param int $user_id User.
	 */
	private static function blocks_changed( $user_id ) {
		self::$blocks = array();
		WPSiteChat_Chats::forget_unread( $user_id );
	}
}
