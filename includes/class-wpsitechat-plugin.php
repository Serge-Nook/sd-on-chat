<?php
/**
 * Bootstrap.
 *
 * @package SDONChat
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wires hooks.
 */
class WPSiteChat_Plugin {

	/**
	 * Singleton.
	 *
	 * @var WPSiteChat_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Instance.
	 *
	 * @return WPSiteChat_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_action( 'plugins_loaded', array( 'WPSiteChat_Install', 'maybe_upgrade' ) );
		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_action( 'init', array( 'WPSiteChat_Files', 'maybe_serve' ), 20 );
		add_action( 'init', array( 'WPSiteChat_Links', 'maybe_serve_image' ), 20 );
		add_action( 'rest_api_init', array( 'WPSiteChat_REST', 'register' ) );
		add_action( 'user_register', array( $this, 'user_changed' ), 20 );
		add_action( 'set_user_role', array( $this, 'user_changed' ), 20 );
		add_action( 'add_user_role', array( $this, 'user_changed' ), 20 );
		add_action( 'remove_user_role', array( $this, 'user_changed' ), 20 );
		add_action( 'deleted_user', array( $this, 'user_deleted' ) );
		add_filter( 'cron_schedules', array( 'WPSiteChat_Notify', 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- 5 minutes.
		add_action( 'wpsitechat_cron_notify', array( 'WPSiteChat_Notify', 'send_digests' ) );
		add_action( 'wpsitechat_cron_cleanup', array( 'WPSiteChat_Notify', 'cleanup' ) );
		add_action( 'wpsitechat_message_sent', array( 'WPSiteChat_Push', 'on_message_sent' ), 20, 3 );
		add_action( 'admin_bar_menu', array( 'WPSiteChat_Notify', 'admin_bar' ), 90 );
		WPSiteChat_Frontend::init();
		WPSiteChat_Profile::init();
		if ( is_admin() ) {
			WPSiteChat_Admin::init();
		}
	}

	/**
	 * Loads translations.
	 */
	public function load_textdomain() {
		load_plugin_textdomain( 'sd-on-chat', false, dirname( plugin_basename( WPSITECHAT_FILE ) ) . '/languages' );
	}

	/**
	 * Keeps SD-ON membership in sync with roles.
	 *
	 * @param int $user_id User ID.
	 */
	public function user_changed( $user_id ) {
		clean_user_cache( $user_id );
		WPSiteChat_Chats::sync_global_user( (int) $user_id );
	}

	/**
	 * Removes a deleted user's memberships and blocks.
	 *
	 * @param int $user_id User ID.
	 */
	public function user_deleted( $user_id ) {
		global $wpdb;
		$wpdb->delete( WPSiteChat_DB::table( 'participants' ), array( 'user_id' => $user_id ) );
		$wpdb->delete( WPSiteChat_DB::table( 'blocks' ), array( 'user_id' => $user_id ) );
		$wpdb->delete( WPSiteChat_DB::table( 'blocks' ), array( 'blocked_id' => $user_id ) );
		WPSiteChat_Push::delete_user( $user_id );
		WPSiteChat_DB::bump();
	}
}
