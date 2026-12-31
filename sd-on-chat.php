<?php
/**
 * Plugin Name:       SD-ON Chat
 * Plugin URI:        https://nookbat.ru/sdon/
 * Description:       Real-time chat for registered users: direct messages, group rooms and the global SD-ON chat, moderation, emoji, animated stickers, link previews and 10 themes.
 * Version:           0.4.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            Горшков Сергей Владимирович
 * Author URI:        https://nookbat.ru/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sd-on-chat
 * Domain Path:       /languages
 *
 * @package SDONChat
 */

defined( 'ABSPATH' ) || exit;

define( 'WPSITECHAT_VERSION', '0.4.0' );
define( 'WPSITECHAT_FILE', __FILE__ );
define( 'WPSITECHAT_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPSITECHAT_URL', plugin_dir_url( __FILE__ ) );

require_once WPSITECHAT_DIR . 'includes/class-wpsitechat-settings.php';
require_once WPSITECHAT_DIR . 'includes/class-wpsitechat-db.php';
require_once WPSITECHAT_DIR . 'includes/class-wpsitechat-install.php';
require_once WPSITECHAT_DIR . 'includes/class-wpsitechat-access.php';
require_once WPSITECHAT_DIR . 'includes/class-wpsitechat-rate.php';
require_once WPSITECHAT_DIR . 'includes/class-wpsitechat-chats.php';
require_once WPSITECHAT_DIR . 'includes/class-wpsitechat-messages.php';
require_once WPSITECHAT_DIR . 'includes/class-wpsitechat-moderation.php';
require_once WPSITECHAT_DIR . 'includes/class-wpsitechat-links.php';
require_once WPSITECHAT_DIR . 'includes/class-wpsitechat-files.php';
require_once WPSITECHAT_DIR . 'includes/class-wpsitechat-profile.php';
require_once WPSITECHAT_DIR . 'includes/class-wpsitechat-stickers.php';
require_once WPSITECHAT_DIR . 'includes/class-wpsitechat-rest.php';
require_once WPSITECHAT_DIR . 'includes/class-wpsitechat-push.php';
require_once WPSITECHAT_DIR . 'includes/class-wpsitechat-notify.php';
require_once WPSITECHAT_DIR . 'includes/class-wpsitechat-frontend.php';
require_once WPSITECHAT_DIR . 'includes/class-wpsitechat-admin.php';
require_once WPSITECHAT_DIR . 'includes/class-wpsitechat-plugin.php';

register_activation_hook( __FILE__, array( 'WPSiteChat_Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WPSiteChat_Install', 'deactivate' ) );

WPSiteChat_Plugin::instance();
