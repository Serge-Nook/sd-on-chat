<?php
/**
 * Uninstall: removes data only when "Delete data on uninstall" is enabled.
 *
 * @package SDONChat
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$wpsitechat_settings = get_option( 'wpsitechat_settings', array() );
if ( empty( $wpsitechat_settings['delete_on_uninstall'] ) ) {
	return;
}

global $wpdb;
foreach ( array( 'conversations', 'participants', 'messages', 'files', 'bans', 'link_previews', 'reports', 'blocks', 'modlog', 'reactions', 'push_tokens' ) as $wpsitechat_table ) {
	$wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( $wpdb->prefix . 'chat_' . $wpsitechat_table ) . '`' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
}
foreach ( array( 'wpsitechat_theme', 'wpsitechat_recent_emoji', 'wpsitechat_sound', 'wpsitechat_animations', 'wpsitechat_email', 'wpsitechat_notifications', 'wpsitechat_last_seen' ) as $wpsitechat_key ) {
	delete_metadata( 'user', 0, $wpsitechat_key, '', true );
}
// User meta is shared by the whole network: keep avatars and change times for the other sites.
if ( ! is_multisite() ) {
	foreach ( array( 'wpsitechat_avatar', 'wpsitechat_nick_changed', 'wpsitechat_avatar_changed' ) as $wpsitechat_key ) {
		delete_metadata( 'user', 0, $wpsitechat_key, '', true );
	}
}
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", 'wpsitechat\_%', '\_transient\_wpsitechat\_%', '\_transient\_timeout\_wpsitechat\_%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

$wpsitechat_upload = wp_upload_dir();
require_once ABSPATH . 'wp-admin/includes/file.php';
WP_Filesystem();
global $wp_filesystem;
foreach ( array( 'sd-on-chat', 'sd-on-chat-avatars' ) as $wpsitechat_sub ) {
	$wpsitechat_dir = trailingslashit( $wpsitechat_upload['basedir'] ) . $wpsitechat_sub;
	if ( $wp_filesystem && is_dir( $wpsitechat_dir ) ) {
		$wp_filesystem->rmdir( $wpsitechat_dir, true );
	}
}
remove_role( 'wpsitechat_moderator' );
foreach ( wp_roles()->role_objects as $wpsitechat_role ) {
	$wpsitechat_role->remove_cap( 'wpsitechat_moderate' );
}
wp_clear_scheduled_hook( 'wpsitechat_cron_notify' );
wp_clear_scheduled_hook( 'wpsitechat_cron_cleanup' );
