<?php
/**
 * E-mail digests, admin bar counter and cron jobs.
 *
 * @package SDONChat
 */

defined( 'ABSPATH' ) || exit;

/**
 * Notifications and maintenance.
 */
class WPSiteChat_Notify {

	/**
	 * Schedules cron events.
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( 'wpsitechat_cron_notify' ) ) {
			wp_schedule_event( time() + 300, 'wpsitechat_5min', 'wpsitechat_cron_notify' );
		}
		if ( ! wp_next_scheduled( 'wpsitechat_cron_cleanup' ) ) {
			wp_schedule_event( time() + 3600, 'daily', 'wpsitechat_cron_cleanup' );
		}
	}

	/**
	 * Removes cron events.
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( 'wpsitechat_cron_notify' );
		wp_clear_scheduled_hook( 'wpsitechat_cron_cleanup' );
	}

	/**
	 * Adds the 5-minute schedule.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function cron_schedules( $schedules ) {
		$schedules['wpsitechat_5min'] = array(
			'interval' => 300,
			'display'  => 'SD-ON Chat: 5 min',
		);
		return $schedules;
	}

	/**
	 * Sends one combined e-mail per offline user with unread messages older than N minutes.
	 */
	public static function send_digests() {
		global $wpdb;
		if ( ! WPSiteChat_Settings::get( 'enabled' ) || ! WPSiteChat_Settings::get( 'email_notifications' ) ) {
			return;
		}
		$delay  = max( 1, (int) WPSiteChat_Settings::get( 'email_delay' ) ) * MINUTE_IN_SECONDS;
		$global = WPSiteChat_Settings::get( 'email_global' ) ? 0 : WPSiteChat_Chats::global_id();
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.user_id, p.conversation_id, COUNT(*) AS cnt, MAX(m.id) AS max_id FROM %i p INNER JOIN %i m ON m.conversation_id = p.conversation_id AND m.id > GREATEST(p.last_read_id, p.notified_id) WHERE m.sender_id <> p.user_id AND m.deleted_at IS NULL AND m.type <> %s AND m.created_at < %s AND p.conversation_id <> %d GROUP BY p.user_id, p.conversation_id LIMIT 2000',
				WPSiteChat_DB::table( 'participants' ),
				WPSiteChat_DB::table( 'messages' ),
				'system',
				WPSiteChat_DB::now( -$delay ),
				$global
			)
		);
		$users  = array();
		foreach ( $rows as $row ) {
			$users[ (int) $row->user_id ][] = $row;
		}
		$sent = 0;
		foreach ( $users as $uid => $convs ) {
			if ( $sent >= 50 ) {
				break;
			}
			$seen  = (int) get_user_meta( $uid, 'wpsitechat_last_seen', true );
			$prefs = WPSiteChat_Access::prefs( $uid );
			$user  = get_userdata( $uid );
			$mark  = true;
			if ( $user && $prefs['email'] && WPSiteChat_Access::can_chat( $uid ) ) {
				if ( time() - $seen < $delay ) {
					continue;
				}
				$mark = self::mail( $user, $convs );
				++$sent;
			}
			if ( $mark ) {
				foreach ( $convs as $row ) {
					$wpdb->query( $wpdb->prepare( 'UPDATE %i SET notified_id = GREATEST(notified_id, %d) WHERE conversation_id = %d AND user_id = %d', WPSiteChat_DB::table( 'participants' ), $row->max_id, $row->conversation_id, $uid ) );
				}
			}
		}
	}

	/**
	 * Sends a digest.
	 *
	 * @param WP_User $user  Recipient.
	 * @param array   $convs Rows: conversation_id, cnt.
	 * @return bool
	 */
	private static function mail( $user, array $convs ) {
		$lines = array();
		$total = 0;
		foreach ( $convs as $row ) {
			$summary = WPSiteChat_Chats::summary( (int) $row->conversation_id, $user->ID );
			if ( ! $summary ) {
				continue;
			}
			$total += (int) $row->cnt;
			/* translators: 1: chat name, 2: number of messages. */
			$line = sprintf( __( '%1$s: %2$d new', 'sd-on-chat' ), $summary['title'], (int) $row->cnt );
			if ( $summary['last'] && '' !== $summary['last']['text'] ) {
				$line .= "\n    " . $summary['last']['sender_name'] . ': ' . $summary['last']['text'];
			}
			$lines[] = $line;
		}
		if ( ! $lines ) {
			return true;
		}
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		/* translators: 1: site name, 2: number of messages. */
		$subject = sprintf( __( '[%1$s] You have %2$d unread chat messages', 'sd-on-chat' ), $site, $total );
		$link    = home_url( '/#wpsitechat' );
		/* translators: %s: user name. */
		$body = sprintf( __( 'Hello, %s!', 'sd-on-chat' ), $user->display_name ) . "\n\n" . implode( "\n\n", $lines ) . "\n\n" . __( 'Open the chat:', 'sd-on-chat' ) . ' ' . $link . "\n\n" . __( 'You can turn off these e-mails in the chat settings.', 'sd-on-chat' );
		return wp_mail( $user->user_email, $subject, $body );
	}

	/**
	 * Daily cleanup: old history, orphan files, stale previews.
	 */
	public static function cleanup() {
		global $wpdb;
		$days = (int) WPSiteChat_Settings::get( 'history_days' );
		if ( $days > 0 ) {
			self::purge_older_than( $days );
		}
		WPSiteChat_Files::cleanup_orphans();
		WPSiteChat_Push::cleanup_stale();
		$wpdb->query( $wpdb->prepare( 'DELETE l FROM %i l LEFT JOIN %i m ON m.preview_id = l.id WHERE m.id IS NULL AND l.fetched_at < %s', WPSiteChat_DB::table( 'link_previews' ), WPSiteChat_DB::table( 'messages' ), WPSiteChat_DB::now( -30 * DAY_IN_SECONDS ) ) );
	}

	/**
	 * Deletes messages older than N days.
	 *
	 * @param int $days Days.
	 * @return int Deleted messages.
	 */
	public static function purge_older_than( $days ) {
		global $wpdb;
		$m      = WPSiteChat_DB::table( 'messages' );
		$cutoff = WPSiteChat_DB::now( -$days * DAY_IN_SECONDS );
		$files  = $wpdb->get_col( $wpdb->prepare( 'SELECT file_id FROM %i WHERE created_at < %s AND file_id > 0', $m, $cutoff ) );
		foreach ( $files as $fid ) {
			WPSiteChat_Files::delete( (int) $fid );
		}
		$wpdb->query( $wpdb->prepare( 'DELETE r FROM %i r INNER JOIN %i x ON x.id = r.message_id WHERE x.created_at < %s', WPSiteChat_DB::table( 'reports' ), $m, $cutoff ) );
		$deleted = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', $m, $cutoff ) );
		if ( $deleted ) {
			WPSiteChat_DB::bump();
		}
		return $deleted;
	}

	/**
	 * Admin bar node with the unread counter.
	 *
	 * @param WP_Admin_Bar $bar Admin bar.
	 */
	public static function admin_bar( $bar ) {
		if ( ! is_user_logged_in() || ! WPSiteChat_Access::can_chat() ) {
			return;
		}
		$count = array_sum( WPSiteChat_Chats::unread_map( get_current_user_id() ) );
		$bar->add_node(
			array(
				'id'    => 'wpsitechat',
				'title' => '<span class="ab-icon dashicons dashicons-format-chat" aria-hidden="true"></span><span class="ab-label">' . esc_html__( 'Chat', 'sd-on-chat' ) . '</span><span class="wpsitechat-ab-dot' . ( $count ? ' is-active' : '' ) . '">' . ( $count ? (int) $count : '' ) . '</span>',
				'href'  => home_url( '/#wpsitechat' ),
				'meta'  => array( 'class' => 'wpsitechat-ab' ),
			)
		);
	}
}
