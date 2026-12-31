<?php
/**
 * Activation, tables, roles.
 *
 * @package SDONChat
 */

defined( 'ABSPATH' ) || exit;

/**
 * Installer.
 */
class WPSiteChat_Install {

	const DB_VERSION = '6';

	/**
	 * Activation hook.
	 */
	public static function activate() {
		self::create_tables();
		self::add_roles();
		WPSiteChat_Files::protect_dir();
		WPSiteChat_Chats::ensure_global();
		WPSiteChat_Chats::sync_global_members();
		WPSiteChat_Notify::schedule();
		update_option( 'wpsitechat_db_version', self::DB_VERSION );
	}

	/**
	 * Deactivation hook.
	 */
	public static function deactivate() {
		WPSiteChat_Notify::unschedule();
	}

	/**
	 * Runs upgrades when the plugin was updated without re-activation.
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'wpsitechat_db_version' ) !== self::DB_VERSION ) {
			self::activate();
		}
	}

	/**
	 * Creates or updates tables.
	 */
	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		$t = array(
			'conversations' => WPSiteChat_DB::table( 'conversations' ),
			'participants'  => WPSiteChat_DB::table( 'participants' ),
			'messages'      => WPSiteChat_DB::table( 'messages' ),
			'files'         => WPSiteChat_DB::table( 'files' ),
			'bans'          => WPSiteChat_DB::table( 'bans' ),
			'link_previews' => WPSiteChat_DB::table( 'link_previews' ),
			'reports'       => WPSiteChat_DB::table( 'reports' ),
			'blocks'        => WPSiteChat_DB::table( 'blocks' ),
			'modlog'        => WPSiteChat_DB::table( 'modlog' ),
			'reactions'     => WPSiteChat_DB::table( 'reactions' ),
			'push_tokens'   => WPSiteChat_DB::table( 'push_tokens' ),
		);

		$sql = "CREATE TABLE {$t['conversations']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			type varchar(10) NOT NULL DEFAULT 'group',
			title varchar(190) NOT NULL DEFAULT '',
			avatar_file bigint(20) unsigned NOT NULL DEFAULT 0,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			direct_key varchar(50) DEFAULT NULL,
			last_message_id bigint(20) unsigned NOT NULL DEFAULT 0,
			pinned_message_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY direct_key (direct_key),
			KEY type (type),
			KEY updated_at (updated_at)
		) $c;
		CREATE TABLE {$t['participants']} (
			conversation_id bigint(20) unsigned NOT NULL,
			user_id bigint(20) unsigned NOT NULL,
			role varchar(10) NOT NULL DEFAULT 'member',
			last_read_id bigint(20) unsigned NOT NULL DEFAULT 0,
			notified_id bigint(20) unsigned NOT NULL DEFAULT 0,
			joined_at datetime NOT NULL,
			PRIMARY KEY  (conversation_id,user_id),
			KEY user_id (user_id,joined_at)
		) $c;
		CREATE TABLE {$t['messages']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			conversation_id bigint(20) unsigned NOT NULL,
			sender_id bigint(20) unsigned NOT NULL DEFAULT 0,
			type varchar(10) NOT NULL DEFAULT 'text',
			body text NOT NULL,
			file_id bigint(20) unsigned NOT NULL DEFAULT 0,
			sticker varchar(64) NOT NULL DEFAULT '',
			preview_id bigint(20) unsigned NOT NULL DEFAULT 0,
			reply_to bigint(20) unsigned NOT NULL DEFAULT 0,
			mentions varchar(255) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			edited_at datetime DEFAULT NULL,
			deleted_at datetime DEFAULT NULL,
			deleted_by bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY conversation_id (conversation_id,id),
			KEY conversation_updated (conversation_id,updated_at),
			KEY sender_id (sender_id),
			KEY reply_to (reply_to),
			KEY created_at (created_at)
		) $c;
		CREATE TABLE {$t['reactions']} (
			message_id bigint(20) unsigned NOT NULL,
			user_id bigint(20) unsigned NOT NULL,
			emoji varchar(32) NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (message_id,user_id,emoji),
			KEY user_id (user_id)
		) $c;
		CREATE TABLE {$t['files']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL,
			conversation_id bigint(20) unsigned NOT NULL DEFAULT 0,
			path varchar(255) NOT NULL,
			name varchar(255) NOT NULL,
			mime varchar(100) NOT NULL,
			size bigint(20) unsigned NOT NULL DEFAULT 0,
			width int(10) unsigned NOT NULL DEFAULT 0,
			height int(10) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY conversation_id (conversation_id),
			KEY user_id (user_id)
		) $c;
		CREATE TABLE {$t['bans']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL,
			banned_by bigint(20) unsigned NOT NULL,
			expires_at datetime DEFAULT NULL,
			reason varchar(255) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			lifted_at datetime DEFAULT NULL,
			lifted_by bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY user_id (user_id,lifted_at)
		) $c;
		CREATE TABLE {$t['link_previews']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			url_hash char(32) NOT NULL,
			url text NOT NULL,
			title varchar(255) NOT NULL DEFAULT '',
			description text NOT NULL,
			image text NOT NULL,
			site_name varchar(190) NOT NULL DEFAULT '',
			fetched_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY url_hash (url_hash)
		) $c;
		CREATE TABLE {$t['reports']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			message_id bigint(20) unsigned NOT NULL,
			reporter_id bigint(20) unsigned NOT NULL,
			reason varchar(255) NOT NULL DEFAULT '',
			status varchar(10) NOT NULL DEFAULT 'open',
			created_at datetime NOT NULL,
			resolved_by bigint(20) unsigned NOT NULL DEFAULT 0,
			resolved_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY message_id (message_id)
		) $c;
		CREATE TABLE {$t['blocks']} (
			user_id bigint(20) unsigned NOT NULL,
			blocked_id bigint(20) unsigned NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (user_id,blocked_id),
			KEY blocked_id (blocked_id)
		) $c;
		CREATE TABLE {$t['modlog']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			actor_id bigint(20) unsigned NOT NULL,
			action varchar(30) NOT NULL,
			target_user bigint(20) unsigned NOT NULL DEFAULT 0,
			target_message bigint(20) unsigned NOT NULL DEFAULT 0,
			details text NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY created_at (created_at)
		) $c;
		CREATE TABLE {$t['push_tokens']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL,
			token varchar(255) NOT NULL,
			platform varchar(16) NOT NULL DEFAULT 'android',
			app_version varchar(32) NOT NULL DEFAULT '',
			session_hash varchar(64) NOT NULL DEFAULT '',
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token (token),
			KEY user_id (user_id),
			KEY updated_at (updated_at)
		) $c;";

		dbDelta( $sql );
	}

	/**
	 * Adds the chat moderator role and capabilities.
	 */
	public static function add_roles() {
		$caps = array(
			'read'                => true,
			'wpsitechat_moderate' => true,
		);
		if ( ! get_role( 'wpsitechat_moderator' ) ) {
			add_role( 'wpsitechat_moderator', 'Chat moderator', $caps );
		}
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			$admin->add_cap( 'wpsitechat_moderate' );
		}
	}
}
