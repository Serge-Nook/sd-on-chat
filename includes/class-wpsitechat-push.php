<?php
/**
 * Firebase Cloud Messaging (HTTP v1) push notifications for the Android app.
 *
 * @package SDONChat
 */

defined( 'ABSPATH' ) || exit;

/**
 * Push token storage and FCM HTTP v1 sender.
 */
class WPSiteChat_Push {

	const MAX_TOKENS_PER_USER = 10;
	const MAX_SEND_PER_MSG    = 50;

	/**
	 * Queued message notifications to flush after the HTTP response.
	 *
	 * @var array
	 */
	private static $queue = array();

	/**
	 * Whether the shutdown flush hook has been registered.
	 *
	 * @var bool
	 */
	private static $shutdown_hooked = false;

	/**
	 * Registers or refreshes a device FCM token for a user.
	 *
	 * @param int    $user_id     User ID.
	 * @param string $token       FCM registration token.
	 * @param string $app_version App version name.
	 * @return bool
	 */
	public static function register_token( $user_id, $token, $app_version = '' ) {
		global $wpdb;
		$user_id     = (int) $user_id;
		$token       = trim( (string) $token );
		$app_version = substr( sanitize_text_field( (string) $app_version ), 0, 32 );
		if ( ! $user_id || strlen( $token ) < 20 || strlen( $token ) > 255 || ! preg_match( '/^[A-Za-z0-9_:\-.]+$/', $token ) ) {
			return false;
		}
		$table       = WPSiteChat_DB::table( 'push_tokens' );
		$now         = WPSiteChat_DB::now();
		$raw_session = function_exists( 'wp_get_session_token' ) ? (string) wp_get_session_token() : '';
		if ( '' === $raw_session && function_exists( 'wp_parse_auth_cookie' ) ) {
			$parsed      = wp_parse_auth_cookie( '', 'logged_in' );
			$raw_session = is_array( $parsed ) && ! empty( $parsed['token'] ) ? (string) $parsed['token'] : '';
		}
		$session_hash = '' !== $raw_session ? hash( 'sha256', $raw_session ) : '';
		$ok           = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (user_id, token, platform, app_version, session_hash, updated_at) VALUES (%d, %s, %s, %s, %s, %s) ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), app_version = VALUES(app_version), session_hash = VALUES(session_hash), updated_at = VALUES(updated_at)',
				$table,
				$user_id,
				$token,
				'android',
				$app_version,
				$session_hash,
				$now
			)
		);
		if ( false === $ok ) {
			return false;
		}
		$keep = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE user_id = %d ORDER BY updated_at DESC, id DESC LIMIT %d',
				$table,
				$user_id,
				self::MAX_TOKENS_PER_USER
			)
		);
		if ( count( $keep ) >= self::MAX_TOKENS_PER_USER ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- integer list.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE user_id = %d AND id NOT IN (' . WPSiteChat_DB::ids( $keep ) . ')', $table, $user_id ) );
		}
		return true;
	}

	/**
	 * Removes a device token for a user.
	 *
	 * @param int    $user_id User ID.
	 * @param string $token   FCM registration token.
	 */
	public static function unregister_token( $user_id, $token ) {
		global $wpdb;
		$token = trim( (string) $token );
		if ( ! $user_id || '' === $token ) {
			return;
		}
		$wpdb->delete(
			WPSiteChat_DB::table( 'push_tokens' ),
			array(
				'user_id' => (int) $user_id,
				'token'   => $token,
			)
		);
	}

	/**
	 * Deletes an invalid or unregistered token.
	 *
	 * @param string $token FCM registration token.
	 */
	public static function delete_token( $token ) {
		global $wpdb;
		$wpdb->delete( WPSiteChat_DB::table( 'push_tokens' ), array( 'token' => (string) $token ) );
	}

	/**
	 * Removes all tokens belonging to a user.
	 *
	 * @param int $user_id User ID.
	 */
	public static function delete_user( $user_id ) {
		global $wpdb;
		$wpdb->delete( WPSiteChat_DB::table( 'push_tokens' ), array( 'user_id' => (int) $user_id ) );
	}

	/**
	 * Deletes tokens not refreshed in 90 days.
	 */
	public static function cleanup_stale() {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE updated_at < %s',
				WPSiteChat_DB::table( 'push_tokens' ),
				WPSiteChat_DB::now( -90 * DAY_IN_SECONDS )
			)
		);
	}

	/**
	 * Validates and parses a Firebase service account JSON string.
	 *
	 * @param string $json Raw JSON.
	 * @return array|WP_Error
	 */
	public static function parse_service_account( $json ) {
		$data = json_decode( (string) $json, true );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'wpsitechat_fcm_json', __( 'Firebase service account must be valid JSON.', 'sd-on-chat' ) );
		}
		$project_id   = isset( $data['project_id'] ) ? trim( (string) $data['project_id'] ) : '';
		$client_email = isset( $data['client_email'] ) ? trim( (string) $data['client_email'] ) : '';
		$private_key  = isset( $data['private_key'] ) ? (string) $data['private_key'] : '';
		if ( '' === $project_id || ! preg_match( '/^[a-z0-9-]+$/', $project_id ) || ! is_email( $client_email ) || '' === $private_key ) {
			return new WP_Error( 'wpsitechat_fcm_fields', __( 'The JSON is missing project_id, client_email or private_key.', 'sd-on-chat' ) );
		}
		if ( ! function_exists( 'openssl_pkey_get_private' ) || ! function_exists( 'openssl_sign' ) ) {
			return new WP_Error( 'wpsitechat_fcm_openssl', __( 'The PHP OpenSSL extension is required for Firebase push notifications.', 'sd-on-chat' ) );
		}
		$pkey = openssl_pkey_get_private( $private_key );
		if ( false === $pkey ) {
			return new WP_Error( 'wpsitechat_fcm_key', __( 'The private_key in the Firebase JSON is not a valid PEM key.', 'sd-on-chat' ) );
		}
		return array(
			'project_id'   => $project_id,
			'client_email' => $client_email,
			'private_key'  => $private_key,
		);
	}

	/**
	 * Summary for the admin settings screen.
	 *
	 * @return array
	 */
	public static function status() {
		global $wpdb;
		$raw    = (string) WPSiteChat_Settings::get( 'fcm_service_account' );
		$parsed = '' !== trim( $raw ) ? self::parse_service_account( $raw ) : null;
		$ok     = is_array( $parsed );
		$count  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', WPSiteChat_DB::table( 'push_tokens' ) ) );
		return array(
			'configured'   => $ok,
			'project_id'   => $ok ? $parsed['project_id'] : '',
			'client_email' => $ok ? $parsed['client_email'] : '',
			'tokens'       => $count,
			'openssl'      => function_exists( 'openssl_sign' ),
		);
	}

	/**
	 * Queues push notifications for a newly created message to run after the HTTP response.
	 *
	 * @param int $msg_id    Message ID.
	 * @param int $cid       Conversation ID.
	 * @param int $sender_id Sender user ID.
	 */
	public static function on_message_sent( $msg_id, $cid, $sender_id ) {
		if ( ! WPSiteChat_Settings::get( 'fcm_enabled' ) ) {
			return;
		}
		if ( '' === trim( (string) WPSiteChat_Settings::get( 'fcm_service_account' ) ) ) {
			return;
		}
		self::$queue[] = array( (int) $msg_id, (int) $cid, (int) $sender_id );
		if ( ! self::$shutdown_hooked ) {
			self::$shutdown_hooked = true;
			add_action( 'shutdown', array( __CLASS__, 'flush_queue' ), 99 );
		}
	}

	/**
	 * Flushes queued push notifications after finishing the client response when possible.
	 */
	public static function flush_queue() {
		if ( empty( self::$queue ) ) {
			return;
		}
		$items       = self::$queue;
		self::$queue = array();
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}
		foreach ( $items as $item ) {
			self::deliver_message( $item[0], $item[1], $item[2] );
		}
	}

	/**
	 * Sends push notifications for a single message.
	 *
	 * @param int $msg_id    Message ID.
	 * @param int $cid       Conversation ID.
	 * @param int $sender_id Sender user ID.
	 */
	public static function deliver_message( $msg_id, $cid, $sender_id ) {
		global $wpdb;
		if ( ! WPSiteChat_Settings::get( 'fcm_enabled' ) ) {
			return;
		}
		$raw = trim( (string) WPSiteChat_Settings::get( 'fcm_service_account' ) );
		if ( '' === $raw ) {
			return;
		}
		$row  = WPSiteChat_Messages::get( (int) $msg_id );
		$conv = WPSiteChat_Chats::get( (int) $cid );
		if ( ! $row || ! $conv || 'system' === $row->type || ! empty( $row->deleted_at ) ) {
			return;
		}
		if ( 'global' === $conv->type ) {
			$recipients = empty( $row->mentions ) ? array() : array_map( 'intval', explode( ',', $row->mentions ) );
		} else {
			$recipients = WPSiteChat_Chats::participant_ids( (int) $cid );
		}
		$recipients = array_values( array_diff( array_unique( array_filter( $recipients ) ), array( (int) $sender_id ) ) );
		if ( ! $recipients ) {
			return;
		}
		$table = WPSiteChat_DB::table( 'push_tokens' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- integer list.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, token, session_hash FROM %i WHERE user_id IN (' . WPSiteChat_DB::ids( $recipients ) . ') ORDER BY updated_at DESC LIMIT %d', $table, self::MAX_SEND_PER_MSG ) );
		if ( ! $rows ) {
			return;
		}
		$eligible = array();
		$checked  = array();
		$sessions = array();
		$now_ts   = time();
		foreach ( $rows as $r ) {
			$uid = (int) $r->user_id;
			if ( ! array_key_exists( $uid, $checked ) ) {
				$checked[ $uid ] = WPSiteChat_Access::can_chat( $uid )
					&& ! in_array( (int) $cid, WPSiteChat_Chats::hidden_ids( $uid ), true )
					&& ! in_array( (int) $sender_id, WPSiteChat_Moderation::blocked_ids( $uid ), true );
			}
			if ( ! $checked[ $uid ] ) {
				continue;
			}
			$shash = isset( $r->session_hash ) ? (string) $r->session_hash : '';
			if ( ! array_key_exists( $uid, $sessions ) ) {
				$meta             = get_user_meta( $uid, 'session_tokens', true );
				$sessions[ $uid ] = is_array( $meta ) ? $meta : array();
			}
			if ( '' !== $shash ) {
				if ( empty( $sessions[ $uid ][ $shash ] ) || ( isset( $sessions[ $uid ][ $shash ]['expiration'] ) && (int) $sessions[ $uid ][ $shash ]['expiration'] < $now_ts ) ) {
					self::delete_token( (string) $r->token );
					continue;
				}
			} elseif ( empty( $sessions[ $uid ] ) ) {
				self::delete_token( (string) $r->token );
				continue;
			}
			$eligible[] = (string) $r->token;
		}
		if ( ! $eligible ) {
			return;
		}
		$sa = self::parse_service_account( $raw );
		if ( is_wp_error( $sa ) ) {
			return;
		}
		$access_token = self::access_token( $sa );
		if ( ! $access_token ) {
			return;
		}
		$sender = WPSiteChat_Access::user_card( (int) $sender_id );
		$title  = 'group' === $conv->type ? $conv->title : ( 'global' === $conv->type ? WPSiteChat_Settings::get( 'global_title' ) : $sender['name'] );
		$text   = WPSiteChat_Messages::cut( WPSiteChat_Messages::plain( $row ), 200 );
		$data   = array(
			'cid'    => (string) (int) $cid,
			'mid'    => (string) (int) $msg_id,
			'title'  => (string) $title,
			'sender' => (string) $sender['name'],
			'text'   => (string) $text,
		);
		$url    = 'https://fcm.googleapis.com/v1/projects/' . rawurlencode( $sa['project_id'] ) . '/messages:send';
		$wp_px  = class_exists( 'WP_HTTP_Proxy' ) ? new WP_HTTP_Proxy() : null;
		$proxy  = $wp_px && $wp_px->is_enabled() && $wp_px->send_through_proxy( $url );
		if ( ! $proxy && count( $eligible ) > 1 && class_exists( 'WpOrg\\Requests\\Requests' ) ) {
			self::send_batch( $url, $access_token, $eligible, $data );
			return;
		}
		foreach ( $eligible as $device_token ) {
			self::send_one( $url, $access_token, $device_token, $data );
		}
	}

	/**
	 * Sends FCM HTTP v1 data messages concurrently using Requests::request_multiple.
	 *
	 * @param string $url           FCM endpoint.
	 * @param string $access_token  OAuth2 bearer token.
	 * @param array  $device_tokens Target device tokens.
	 * @param array  $data          String key-value data payload.
	 */
	private static function send_batch( $url, $access_token, array $device_tokens, array $data ) {
		$headers  = array(
			'Authorization' => 'Bearer ' . $access_token,
			'Content-Type'  => 'application/json; charset=utf-8',
		);
		$requests = array();
		foreach ( $device_tokens as $device_token ) {
			$payload                   = array(
				'message' => array(
					'token'   => $device_token,
					'data'    => $data,
					'android' => array(
						'priority' => 'HIGH',
					),
				),
			);
			$requests[ $device_token ] = array(
				'url'     => $url,
				'headers' => $headers,
				'data'    => wp_json_encode( $payload ),
				'type'    => 'POST',
			);
		}
		$responses = WpOrg\Requests\Requests::request_multiple(
			$requests,
			array(
				'timeout' => 3,
			)
		);
		foreach ( $responses as $device_token => $res ) {
			if ( ! is_object( $res ) || ! isset( $res->status_code ) ) {
				continue;
			}
			$code = (int) $res->status_code;
			$body = isset( $res->body ) ? (string) $res->body : '';
			if ( 404 === $code || false !== strpos( $body, 'UNREGISTERED' ) || ( 400 === $code && false !== strpos( $body, 'not a valid FCM registration token' ) ) ) {
				self::delete_token( (string) $device_token );
			}
		}
	}

	/**
	 * Sends a single FCM HTTP v1 data message.
	 *
	 * @param string $url          FCM endpoint.
	 * @param string $access_token OAuth2 bearer token.
	 * @param string $device_token Target device token.
	 * @param array  $data         String key-value data payload.
	 * @return bool
	 */
	private static function send_one( $url, $access_token, $device_token, array $data ) {
		$payload = array(
			'message' => array(
				'token'   => $device_token,
				'data'    => $data,
				'android' => array(
					'priority' => 'HIGH',
				),
			),
		);
		$res     = wp_remote_post(
			$url,
			array(
				'timeout' => 5,
				'headers' => array(
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json; charset=utf-8',
				),
				'body'    => wp_json_encode( $payload ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return false;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( $code >= 200 && $code < 300 ) {
			return true;
		}
		$body = (string) wp_remote_retrieve_body( $res );
		if ( 404 === $code || false !== strpos( $body, 'UNREGISTERED' ) || ( 400 === $code && false !== strpos( $body, 'not a valid FCM registration token' ) ) ) {
			self::delete_token( $device_token );
		}
		return false;
	}

	/**
	 * Gets or refreshes a Google OAuth2 access token for FCM.
	 *
	 * @param array $sa Parsed service account.
	 * @return string Empty string on failure.
	 */
	public static function access_token( array $sa ) {
		$key    = 'wpsitechat_fcm_at_' . md5( $sa['project_id'] . '|' . $sa['client_email'] );
		$cached = get_transient( $key );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}
		$jwt = self::sign_jwt( $sa );
		if ( '' === $jwt ) {
			return '';
		}
		$res = wp_remote_post(
			'https://oauth2.googleapis.com/token',
			array(
				'timeout' => 5,
				'body'    => array(
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $jwt,
				),
			)
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return '';
		}
		$data  = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		$token = is_array( $data ) && ! empty( $data['access_token'] ) ? (string) $data['access_token'] : '';
		if ( '' !== $token ) {
			$ttl = ! empty( $data['expires_in'] ) ? max( 60, min( 3300, (int) $data['expires_in'] - 300 ) ) : 50 * MINUTE_IN_SECONDS;
			set_transient( $key, $token, $ttl );
		}
		return $token;
	}

	/**
	 * Creates an RS256-signed JWT assertion for Google OAuth2.
	 *
	 * @param array $sa Parsed service account.
	 * @return string
	 */
	public static function sign_jwt( array $sa ) {
		$now   = time();
		$head  = self::b64url(
			wp_json_encode(
				array(
					'alg' => 'RS256',
					'typ' => 'JWT',
				)
			)
		);
		$claim = self::b64url(
			wp_json_encode(
				array(
					'iss'   => $sa['client_email'],
					'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
					'aud'   => 'https://oauth2.googleapis.com/token',
					'iat'   => $now,
					'exp'   => $now + 3600,
				)
			)
		);
		$input = $head . '.' . $claim;
		$pkey  = openssl_pkey_get_private( $sa['private_key'] );
		if ( false === $pkey ) {
			return '';
		}
		$sig = '';
		$ok  = openssl_sign( $input, $sig, $pkey, OPENSSL_ALGO_SHA256 );
		return $ok ? $input . '.' . self::b64url( $sig ) : '';
	}

	/**
	 * URL-safe base64 without padding.
	 *
	 * @param string $data Raw bytes.
	 * @return string
	 */
	private static function b64url( $data ) {
		return rtrim( strtr( base64_encode( (string) $data ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- JWT encoding.
	}
}
