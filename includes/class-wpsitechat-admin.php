<?php
/**
 * Admin pages: settings, guest access, moderation, export.
 *
 * @package SDONChat
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI.
 */
class WPSiteChat_Admin {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_wpsitechat_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_wpsitechat_mod', array( __CLASS__, 'moderate' ) );
		add_action( 'admin_post_wpsitechat_export', array( __CLASS__, 'export' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WPSITECHAT_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Settings link on the plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=wpsitechat' ) ) . '">' . esc_html__( 'Settings', 'sd-on-chat' ) . '</a>' );
		return $links;
	}

	/**
	 * Menu.
	 */
	public static function menu() {
		$reports = WPSiteChat_Access::is_moderator() ? WPSiteChat_Moderation::open_reports_count() : 0;
		$bubble  = $reports ? ' <span class="awaiting-mod">' . (int) $reports . '</span>' : '';
		add_menu_page( 'SD-ON Chat', 'SD-ON Chat' . $bubble, 'wpsitechat_moderate', 'wpsitechat', array( __CLASS__, 'page_entry' ), 'dashicons-format-chat', 58 );
		add_submenu_page( 'wpsitechat', __( 'Chat settings', 'sd-on-chat' ), __( 'Settings', 'sd-on-chat' ), 'manage_options', 'wpsitechat', array( __CLASS__, 'page_entry' ) );
		add_submenu_page( 'wpsitechat', __( 'Guest access', 'sd-on-chat' ), __( 'Guest access', 'sd-on-chat' ), 'manage_options', 'wpsitechat-guests', array( __CLASS__, 'page_guests' ) );
		add_submenu_page( 'wpsitechat', __( 'Moderation', 'sd-on-chat' ), __( 'Moderation', 'sd-on-chat' ) . $bubble, 'wpsitechat_moderate', 'wpsitechat-moderation', array( __CLASS__, 'page_moderation' ) );
		add_submenu_page( 'wpsitechat', __( 'Export', 'sd-on-chat' ), __( 'Export', 'sd-on-chat' ), 'manage_options', 'wpsitechat-export', array( __CLASS__, 'page_export' ) );
	}

	/**
	 * Settings for admins, moderation for moderators.
	 */
	public static function page_entry() {
		if ( current_user_can( 'manage_options' ) ) {
			self::page_settings();
		} else {
			self::page_moderation();
		}
	}

	/**
	 * Settings tabs.
	 *
	 * @return array
	 */
	private static function tabs() {
		return array(
			'general'  => __( 'General', 'sd-on-chat' ),
			'messages' => __( 'Messages & files', 'sd-on-chat' ),
			'links'    => __( 'Links', 'sd-on-chat' ),
			'look'     => __( 'Appearance', 'sd-on-chat' ),
			'stickers' => __( 'Stickers', 'sd-on-chat' ),
			'notify'   => __( 'Notifications', 'sd-on-chat' ),
			'profile'  => __( 'Profile', 'sd-on-chat' ),
		);
	}

	/**
	 * Field definitions: key => [tab, type, label, description, options].
	 *
	 * @return array
	 */
	private static function fields() {
		$roles = array();
		foreach ( wp_roles()->get_names() as $slug => $name ) {
			if ( 'administrator' !== $slug ) {
				$roles[ $slug ] = translate_user_role( $name );
			}
		}
		$themes  = array();
		$strings = WPSiteChat_Frontend::strings();
		foreach ( WPSiteChat_Settings::THEMES as $t ) {
			$themes[ $t ] = $strings['themes'][ $t ];
		}
		$cols = array();
		foreach ( WPSiteChat_Stickers::collections() as $col ) {
			/* translators: %d: number of stickers. */
			$cols[ $col['id'] ] = $col['title'] . ' (' . sprintf( _n( '%d sticker', '%d stickers', count( $col['items'] ), 'sd-on-chat' ), count( $col['items'] ) ) . ')';
		}
		return array(
			'enabled'                  => array( 'general', 'bool', __( 'Enable chat', 'sd-on-chat' ) ),
			'disabled_roles'           => array( 'general', 'multi', __( 'Disable chat for roles', 'sd-on-chat' ), __( 'Users with only these roles cannot use the chat and are not members of the SD-ON chat. Administrators always have access.', 'sd-on-chat' ), $roles ),
			'global_title'             => array( 'general', 'text', __( 'General chat name', 'sd-on-chat' ), __( 'The general chat cannot be deleted, only renamed.', 'sd-on-chat' ) ),
			'poll_interval'            => array( 'general', 'number', __( 'Update interval, seconds', 'sd-on-chat' ), __( 'How often the browser checks for new messages.', 'sd-on-chat' ) ),
			'widget_enabled'           => array( 'general', 'bool', __( 'Show the corner widget', 'sd-on-chat' ) ),
			'hide_widget_on_shortcode' => array( 'general', 'bool', __( 'Hide the widget on pages with [wpsite_chat]', 'sd-on-chat' ) ),
			'max_length'               => array( 'messages', 'number', __( 'Maximum message length', 'sd-on-chat' ) ),
			'edit_minutes'             => array( 'messages', 'number', __( 'Editing allowed for, minutes', 'sd-on-chat' ) ),
			'rate_messages'            => array( 'messages', 'number', __( 'Messages per minute per user', 'sd-on-chat' ), __( '0 — no limit.', 'sd-on-chat' ) ),
			'max_file_mb'              => array( 'messages', 'number', __( 'Maximum file size, MB', 'sd-on-chat' ), __( '0 — disable attachments limit (server limits still apply).', 'sd-on-chat' ) ),
			'file_types'               => array( 'messages', 'text', __( 'Allowed file types', 'sd-on-chat' ), __( 'Comma-separated extensions. Executable types are always rejected.', 'sd-on-chat' ) ),
			'history_days'             => array( 'messages', 'number', __( 'Delete history older than, days', 'sd-on-chat' ), __( '0 — keep forever. Runs daily.', 'sd-on-chat' ) ),
			'delete_on_uninstall'      => array( 'general', 'bool', __( 'Delete all chat data when the plugin is uninstalled', 'sd-on-chat' ) ),
			'stopwords_enabled'        => array( 'messages', 'bool', __( 'Censor stop-words', 'sd-on-chat' ) ),
			'stopwords'                => array( 'messages', 'textarea', __( 'Stop-words', 'sd-on-chat' ), __( 'One per line. Add * at the end to match word beginnings.', 'sd-on-chat' ) ),
			'link_previews'            => array( 'links', 'bool', __( 'Link previews', 'sd-on-chat' ) ),
			'preview_proxy'            => array( 'links', 'bool', __( 'Load preview images through this site', 'sd-on-chat' ), __( 'Other sites do not see readers\' IP addresses. Images are cached in the chat files folder.', 'sd-on-chat' ) ),
			'nofollow'                 => array( 'links', 'bool', __( 'Add rel="nofollow" to links', 'sd-on-chat' ) ),
			'blocked_domains'          => array( 'links', 'textarea', __( 'Blocked domains', 'sd-on-chat' ), __( 'One per line. Messages with links to these domains (and their subdomains) are rejected.', 'sd-on-chat' ) ),
			'default_theme'            => array( 'look', 'select', __( 'Default theme', 'sd-on-chat' ), '', $themes ),
			'lock_theme'               => array( 'look', 'bool', __( 'Fixed theme (users cannot change it)', 'sd-on-chat' ) ),
			'disable_animations'       => array( 'look', 'bool', __( 'Disable theme animations for everyone', 'sd-on-chat' ) ),
			'format_buttons'           => array( 'look', 'bool', __( 'Show B / I / U buttons', 'sd-on-chat' ), __( 'Markdown syntax works either way.', 'sd-on-chat' ) ),
			'widget_position'          => array(
				'look',
				'select',
				__( 'Widget position', 'sd-on-chat' ),
				'',
				array(
					'right' => __( 'Bottom right', 'sd-on-chat' ),
					'left'  => __( 'Bottom left', 'sd-on-chat' ),
				),
			),
			'widget_offset_bottom'     => array( 'look', 'number', __( 'Widget offset from the bottom, px', 'sd-on-chat' ) ),
			'widget_offset_side'       => array( 'look', 'number', __( 'Widget offset from the side, px', 'sd-on-chat' ) ),
			'widget_color'             => array( 'look', 'color', __( 'Widget button color', 'sd-on-chat' ) ),
			'stickers_enabled'         => array( 'stickers', 'bool', __( 'Animated stickers', 'sd-on-chat' ) ),
			'disabled_collections'     => array( 'stickers', 'multi', __( 'Disabled collections', 'sd-on-chat' ), '', $cols ),
			'sound_default'            => array( 'notify', 'bool', __( 'Sound on by default', 'sd-on-chat' ) ),
			'email_notifications'      => array( 'notify', 'bool', __( 'E-mail digests for offline users', 'sd-on-chat' ) ),
			'email_delay'              => array( 'notify', 'number', __( 'Send after, minutes', 'sd-on-chat' ), __( 'Unread messages are combined into one e-mail.', 'sd-on-chat' ) ),
			'email_global'             => array( 'notify', 'bool', __( 'Include the SD-ON general chat in e-mails', 'sd-on-chat' ) ),
			'fcm_enabled'              => array( 'notify', 'bool', __( 'Firebase push notifications (Android)', 'sd-on-chat' ), __( 'Sends instant push notifications to the Android app via Firebase Cloud Messaging HTTP v1.', 'sd-on-chat' ) ),
			'fcm_service_account'      => array( 'notify', 'fcm_json', __( 'Firebase service account JSON', 'sd-on-chat' ), __( 'Firebase Console → Project settings → Service accounts → Generate new private key. Paste the JSON file contents here.', 'sd-on-chat' ) ),
			'android_latest_version'   => array( 'notify', 'text', __( 'Latest Android app version', 'sd-on-chat' ), __( 'Users with an older version see a warning to update (no download link). Leave empty to disable. Example: 1.2.0', 'sd-on-chat' ) ),
			'android_update_message'   => array( 'notify', 'text', __( 'Update warning text', 'sd-on-chat' ), __( 'Optional. Empty — default warning without a link.', 'sd-on-chat' ) ),
			'profile_nick'             => array( 'profile', 'bool', __( 'Users can change their nickname', 'sd-on-chat' ), __( 'The nickname is the display name on the whole site.', 'sd-on-chat' ) ),
			'profile_avatar'           => array( 'profile', 'bool', __( 'Users can upload an avatar', 'sd-on-chat' ), __( 'The avatar replaces Gravatar and social network avatars on the whole site.', 'sd-on-chat' ) ),
			'profile_interval'         => array( 'profile', 'number', __( 'One change per, hours', 'sd-on-chat' ), __( 'Separately for the nickname and the avatar. 0 — no limit. Administrators are not limited.', 'sd-on-chat' ) ),
			'avatar_max_kb'            => array( 'profile', 'number', __( 'Maximum avatar file size, KB', 'sd-on-chat' ), __( '0 — the attachment size limit.', 'sd-on-chat' ) ),
			'guest_text'               => array( 'guests', 'html', __( 'Invitation text', 'sd-on-chat' ), __( 'Basic HTML is allowed. Empty — default text.', 'sd-on-chat' ) ),
			'guest_button_text'        => array( 'guests', 'text', __( 'Button text', 'sd-on-chat' ), __( 'Empty — «Log in / Register».', 'sd-on-chat' ) ),
			'guest_button_url'         => array( 'guests', 'url', __( 'Button URL', 'sd-on-chat' ), __( 'Empty — the WordPress login page.', 'sd-on-chat' ) ),
		);
	}

	/**
	 * Settings page.
	 */
	public static function page_settings() {
		$tabs = self::tabs();
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'general';
		echo '<div class="wrap"><h1>' . esc_html__( 'SD-ON Chat settings', 'sd-on-chat' ) . '</h1>';
		self::notice();
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $id => $label ) {
			printf( '<a class="nav-tab%s" href="%s">%s</a>', $id === $tab ? ' nav-tab-active' : '', esc_url( admin_url( 'admin.php?page=wpsitechat&tab=' . $id ) ), esc_html( $label ) );
		}
		echo '</nav>';
		self::form( $tab );
		if ( 'general' === $tab ) {
			echo '<h2>' . esc_html__( 'Shortcode', 'sd-on-chat' ) . '</h2><p><code>[wpsite_chat]</code> <code>[wpsite_chat theme="ocean"]</code> <code>[wpsite_chat height="600"]</code> <code>[wpsite_chat chat="sdon"]</code></p>';
			echo '<p class="description">' . esc_html__( 'Author: Горшков Сергей Владимирович', 'sd-on-chat' ) . ' — <a href="https://nookbat.ru/" target="_blank" rel="noopener">nookbat.ru</a></p>';
		}
		echo '</div>';
	}

	/**
	 * Guest access page.
	 */
	public static function page_guests() {
		echo '<div class="wrap"><h1>' . esc_html__( 'Guest access', 'sd-on-chat' ) . '</h1>';
		self::notice();
		echo '<p>' . esc_html__( 'Guests do not see the chat. On pages with [wpsite_chat] they see this invitation instead.', 'sd-on-chat' ) . '</p>';
		self::form( 'guests' );
		echo '<h2>' . esc_html__( 'Preview', 'sd-on-chat' ) . '</h2>';
		wp_enqueue_style( 'wpsitechat', WPSITECHAT_URL . 'assets/css/chat.css', array(), WPSITECHAT_VERSION );
		echo WPSiteChat_Frontend::guest_screen( 320 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in guest_screen().
		echo '</div>';
	}

	/**
	 * Saved notice.
	 */
	private static function notice() {
		$err = get_transient( 'wpsitechat_admin_error_' . get_current_user_id() );
		if ( is_string( $err ) && '' !== $err ) {
			delete_transient( 'wpsitechat_admin_error_' . get_current_user_id() );
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $err ) . '</p></div>';
		}
		if ( isset( $_GET['updated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Saved.', 'sd-on-chat' ) . '</p></div>';
		}
	}

	/**
	 * Renders a settings form for a tab.
	 *
	 * @param string $tab Tab.
	 */
	private static function form( $tab ) {
		$values = WPSiteChat_Settings::all();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'wpsitechat_save' );
		echo '<input type="hidden" name="action" value="wpsitechat_save"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '"><table class="form-table" role="presentation">';
		foreach ( self::fields() as $key => $f ) {
			if ( $f[0] !== $tab ) {
				continue;
			}
			$name = 'wpsitechat[' . $key . ']';
			$val  = $values[ $key ];
			echo '<tr><th scope="row"><label for="wpsc-' . esc_attr( $key ) . '">' . esc_html( $f[2] ) . '</label></th><td>';
			switch ( $f[1] ) {
				case 'bool':
					echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="0"><input type="checkbox" id="wpsc-' . esc_attr( $key ) . '" name="' . esc_attr( $name ) . '" value="1"' . checked( (bool) $val, true, false ) . '>';
					break;
				case 'number':
					echo '<input type="number" min="0" step="1" class="small-text" id="wpsc-' . esc_attr( $key ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $val ) . '">';
					break;
				case 'textarea':
				case 'html':
					echo '<textarea class="large-text" rows="5" id="wpsc-' . esc_attr( $key ) . '" name="' . esc_attr( $name ) . '">' . esc_textarea( $val ) . '</textarea>';
					break;
				case 'select':
					echo '<select id="wpsc-' . esc_attr( $key ) . '" name="' . esc_attr( $name ) . '">';
					foreach ( $f[4] as $opt => $label ) {
						echo '<option value="' . esc_attr( $opt ) . '"' . selected( $val, $opt, false ) . '>' . esc_html( $label ) . '</option>';
					}
					echo '</select>';
					break;
				case 'multi':
					echo '<input type="hidden" name="' . esc_attr( $name ) . '[]" value="">';
					foreach ( $f[4] as $opt => $label ) {
						echo '<label style="display:block"><input type="checkbox" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( $opt ) . '"' . checked( in_array( $opt, (array) $val, true ), true, false ) . '> ' . esc_html( $label ) . '</label>';
					}
					break;
				case 'fcm_json':
					$st = WPSiteChat_Push::status();
					if ( $st['configured'] ) {
						/* translators: 1: Firebase project ID, 2: service account e-mail, 3: registered device count. */
						echo '<p style="margin-top:0"><strong>' . esc_html__( 'Configured', 'sd-on-chat' ) . ':</strong> ' . esc_html( sprintf( __( 'project %1$s (%2$s), devices: %3$d', 'sd-on-chat' ), $st['project_id'], $st['client_email'], $st['tokens'] ) ) . '</p>';
						echo '<p><label><input type="checkbox" name="wpsitechat_clear_fcm" value="1"> ' . esc_html__( 'Remove saved Firebase key', 'sd-on-chat' ) . '</label></p>';
					} else {
						/* translators: %d: registered device count. */
						echo '<p style="margin-top:0">' . esc_html( sprintf( __( 'Not configured. Registered devices: %d', 'sd-on-chat' ), $st['tokens'] ) ) . '</p>';
					}
					echo '<textarea class="large-text code" rows="5" id="wpsc-' . esc_attr( $key ) . '" name="' . esc_attr( $name ) . '" placeholder="' . esc_attr__( 'Paste Firebase service account JSON to set or replace…', 'sd-on-chat' ) . '"></textarea>';
					break;
				case 'color':
					echo '<input type="color" id="wpsc-' . esc_attr( $key ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $val ) . '">';
					break;
				default:
					echo '<input type="' . ( 'url' === $f[1] ? 'url' : 'text' ) . '" class="regular-text" id="wpsc-' . esc_attr( $key ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $val ) . '">';
			}
			if ( ! empty( $f[3] ) ) {
				echo '<p class="description">' . esc_html( $f[3] ) . '</p>';
			}
			echo '</td></tr>';
		}
		echo '</table>';
		submit_button();
		echo '</form>';
	}

	/**
	 * Saves a settings tab.
	 */
	public static function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'sd-on-chat' ), 403 );
		}
		check_admin_referer( 'wpsitechat_save' );
		$tab   = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : 'general';
		$input = isset( $_POST['wpsitechat'] ) && is_array( $_POST['wpsitechat'] ) ? wp_unslash( $_POST['wpsitechat'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per field below.
		$old   = WPSiteChat_Settings::all();
		$new   = array();
		foreach ( self::fields() as $key => $f ) {
			if ( $f[0] !== $tab || ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$raw = $input[ $key ];
			switch ( $f[1] ) {
				case 'bool':
					$new[ $key ] = empty( $raw ) ? 0 : 1;
					break;
				case 'number':
					$new[ $key ] = max( 0, (int) $raw );
					break;
				case 'textarea':
					$new[ $key ] = sanitize_textarea_field( (string) $raw );
					break;
				case 'html':
					$new[ $key ] = wp_kses_post( (string) $raw );
					break;
				case 'select':
					$new[ $key ] = isset( $f[4][ $raw ] ) ? (string) $raw : $old[ $key ];
					break;
				case 'multi':
					$new[ $key ] = array_values( array_intersect( array_map( 'sanitize_key', (array) $raw ), array_map( 'strval', array_keys( $f[4] ) ) ) );
					break;
				case 'fcm_json':
					if ( ! empty( $_POST['wpsitechat_clear_fcm'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
						$new[ $key ] = '';
					} elseif ( '' !== trim( (string) $raw ) ) {
						$parsed = WPSiteChat_Push::parse_service_account( (string) $raw );
						if ( is_wp_error( $parsed ) ) {
							set_transient( 'wpsitechat_admin_error_' . get_current_user_id(), $parsed->get_error_message(), 60 );
						} else {
							$new[ $key ] = wp_json_encode( $parsed );
						}
					}
					break;
				case 'color':
					$color       = sanitize_hex_color( (string) $raw );
					$new[ $key ] = $color ? $color : $old[ $key ];
					break;
				case 'url':
					$new[ $key ] = esc_url_raw( trim( (string) $raw ) );
					break;
				default:
					$new[ $key ] = sanitize_text_field( (string) $raw );
			}
		}
		if ( isset( $new['poll_interval'] ) ) {
			$new['poll_interval'] = max( 2, $new['poll_interval'] );
		}
		if ( isset( $new['global_title'] ) && '' === trim( $new['global_title'] ) ) {
			$new['global_title'] = 'SD-ON';
		}
		WPSiteChat_Settings::update( $new );
		if ( isset( $new['global_title'] ) && $new['global_title'] !== $old['global_title'] ) {
			WPSiteChat_Chats::update( WPSiteChat_Chats::ensure_global(), array( 'title' => $new['global_title'] ) );
		}
		if ( ( isset( $new['disabled_roles'] ) && $new['disabled_roles'] !== $old['disabled_roles'] ) || ( isset( $new['enabled'] ) && $new['enabled'] && ! $old['enabled'] ) ) {
			WPSiteChat_Chats::sync_global_members();
		}
		$page = 'guests' === $tab ? 'wpsitechat-guests' : 'wpsitechat&tab=' . $tab;
		wp_safe_redirect( admin_url( 'admin.php?page=' . $page . '&updated=1' ) );
		exit;
	}

	/**
	 * Moderation page: reports, active blocks, log.
	 */
	public static function page_moderation() {
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'reports'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tabs = array(
			'reports' => __( 'Reports', 'sd-on-chat' ),
			'bans'    => __( 'Active blocks', 'sd-on-chat' ),
			'log'     => __( 'Moderation log', 'sd-on-chat' ),
		);
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'reports';
		$base = admin_url( 'admin.php?page=wpsitechat-moderation' );
		echo '<div class="wrap"><h1>' . esc_html__( 'Chat moderation', 'sd-on-chat' ) . '</h1>';
		self::notice();
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $id => $label ) {
			printf( '<a class="nav-tab%s" href="%s">%s</a>', $id === $tab ? ' nav-tab-active' : '', esc_url( $base . '&tab=' . $id ), esc_html( $label ) );
		}
		echo '</nav>';
		$date = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$fmt  = static function ( $iso ) use ( $date ) {
			return $iso ? wp_date( $date, strtotime( $iso ) ) : '—';
		};
		if ( 'reports' === $tab ) {
			$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'open'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$status = in_array( $status, array( 'open', 'resolved', 'dismissed', 'all' ), true ) ? $status : 'open';
			echo '<p><a href="' . esc_url( $base . '&tab=reports&status=open' ) . '">' . esc_html__( 'Open', 'sd-on-chat' ) . '</a> | <a href="' . esc_url( $base . '&tab=reports&status=all' ) . '">' . esc_html__( 'All', 'sd-on-chat' ) . '</a></p>';
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Date', 'sd-on-chat' ) . '</th><th>' . esc_html__( 'Author', 'sd-on-chat' ) . '</th><th>' . esc_html__( 'Message', 'sd-on-chat' ) . '</th><th>' . esc_html__( 'Reason', 'sd-on-chat' ) . '</th><th>' . esc_html__( 'Reported by', 'sd-on-chat' ) . '</th><th>' . esc_html__( 'Actions', 'sd-on-chat' ) . '</th></tr></thead><tbody>';
			$rows = WPSiteChat_Moderation::reports( $status );
			if ( ! $rows ) {
				echo '<tr><td colspan="6">' . esc_html__( 'No reports.', 'sd-on-chat' ) . '</td></tr>';
			}
			foreach ( $rows as $r ) {
				echo '<tr><td>' . esc_html( $fmt( $r['created_at'] ) ) . '</td><td>' . esc_html( $r['sender']['name'] ) . '</td><td>' . ( $r['deleted'] ? '<em>' . esc_html__( 'Message deleted', 'sd-on-chat' ) . '</em>' : esc_html( WPSiteChat_Messages::cut( $r['body'], 300 ) ) ) . '</td><td>' . esc_html( $r['reason'] ) . '</td><td>' . esc_html( $r['reporter']['name'] ) . '</td><td>';
				if ( 'open' === $r['status'] ) {
					self::action_form(
						'resolve',
						array(
							'report'         => $r['id'],
							'delete_message' => 1,
						),
						__( 'Delete message', 'sd-on-chat' ),
						'button-primary'
					);
					self::action_form( 'dismiss', array( 'report' => $r['id'] ), __( 'Dismiss', 'sd-on-chat' ) );
					if ( $r['sender']['id'] ) {
						foreach ( array(
							'10min'   => __( '10 minutes', 'sd-on-chat' ),
							'60min'   => __( '60 minutes', 'sd-on-chat' ),
							'forever' => __( 'Forever', 'sd-on-chat' ),
						) as $d => $label ) {
							/* translators: %s: duration. */
							self::action_form(
								'ban',
								array(
									'user'     => $r['sender']['id'],
									'duration' => $d,
									'reason'   => $r['reason'],
									'report'   => $r['id'],
								),
								/* translators: %s: user name. */
								sprintf( __( 'Block: %s', 'sd-on-chat' ), $label )
							);
						}
					}
				} else {
					echo esc_html( 'resolved' === $r['status'] ? __( 'Resolved', 'sd-on-chat' ) : __( 'Dismissed', 'sd-on-chat' ) );
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		} elseif ( 'bans' === $tab ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:1em 0">';
			wp_nonce_field( 'wpsitechat_mod' );
			echo '<input type="hidden" name="action" value="wpsitechat_mod"><input type="hidden" name="do" value="ban">';
			echo '<input type="text" name="user_login" placeholder="' . esc_attr__( 'Login or e-mail', 'sd-on-chat' ) . '" required> <select name="duration"><option value="10min">' . esc_html__( '10 minutes', 'sd-on-chat' ) . '</option><option value="60min">' . esc_html__( '60 minutes', 'sd-on-chat' ) . '</option><option value="forever">' . esc_html__( 'Forever', 'sd-on-chat' ) . '</option></select> <input type="text" name="reason" placeholder="' . esc_attr__( 'Reason (optional)', 'sd-on-chat' ) . '"> ';
			submit_button( __( 'Block in chat', 'sd-on-chat' ), 'secondary', 'submit', false );
			echo '</form>';
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'User', 'sd-on-chat' ) . '</th><th>' . esc_html__( 'Until', 'sd-on-chat' ) . '</th><th>' . esc_html__( 'Reason', 'sd-on-chat' ) . '</th><th>' . esc_html__( 'Blocked by', 'sd-on-chat' ) . '</th><th>' . esc_html__( 'Date', 'sd-on-chat' ) . '</th><th></th></tr></thead><tbody>';
			$rows = WPSiteChat_Moderation::active_bans();
			if ( ! $rows ) {
				echo '<tr><td colspan="6">' . esc_html__( 'No active blocks.', 'sd-on-chat' ) . '</td></tr>';
			}
			foreach ( $rows as $b ) {
				echo '<tr><td>' . esc_html( $b['user']['name'] ) . '</td><td>' . esc_html( $b['forever'] ? __( 'Forever', 'sd-on-chat' ) : $fmt( $b['expires_at'] ) ) . '</td><td>' . esc_html( $b['reason'] ) . '</td><td>' . esc_html( $b['by']['name'] ) . '</td><td>' . esc_html( $fmt( $b['created_at'] ) ) . '</td><td>';
				self::action_form( 'unban', array( 'user' => $b['user']['id'] ), __( 'Unblock', 'sd-on-chat' ) );
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		} else {
			$labels = array(
				'ban'              => __( 'Blocked', 'sd-on-chat' ),
				'unban'            => __( 'Unblocked', 'sd-on-chat' ),
				'delete_message'   => __( 'Deleted a message', 'sd-on-chat' ),
				'report_resolved'  => __( 'Resolved a report', 'sd-on-chat' ),
				'report_dismissed' => __( 'Dismissed a report', 'sd-on-chat' ),
				'nick'             => __( 'Changed nickname', 'sd-on-chat' ),
				'avatar'           => __( 'Changed avatar', 'sd-on-chat' ),
				'reset_nick'       => __( 'Reset nickname', 'sd-on-chat' ),
				'reset_avatar'     => __( 'Reset avatar', 'sd-on-chat' ),
			);
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Date', 'sd-on-chat' ) . '</th><th>' . esc_html__( 'Moderator', 'sd-on-chat' ) . '</th><th>' . esc_html__( 'Action', 'sd-on-chat' ) . '</th><th>' . esc_html__( 'User', 'sd-on-chat' ) . '</th><th>' . esc_html__( 'Details', 'sd-on-chat' ) . '</th></tr></thead><tbody>';
			foreach ( WPSiteChat_Moderation::logs( 1, 200 ) as $row ) {
				$actor  = WPSiteChat_Access::user_card( (int) $row->actor_id );
				$target = $row->target_user ? WPSiteChat_Access::user_card( (int) $row->target_user ) : null;
				echo '<tr><td>' . esc_html( $fmt( WPSiteChat_DB::iso( $row->created_at ) ) ) . '</td><td>' . esc_html( $actor['name'] ) . '</td><td>' . esc_html( isset( $labels[ $row->action ] ) ? $labels[ $row->action ] : $row->action ) . '</td><td>' . esc_html( $target ? $target['name'] : '—' ) . '</td><td>' . esc_html( $row->details ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}

	/**
	 * Small POST form with one button.
	 *
	 * @param string $action Action.
	 * @param array  $fields Hidden fields.
	 * @param string $label  Button label.
	 * @param string $css_class Button class.
	 */
	private static function action_form( $action, array $fields, $label, $css_class = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:2px">';
		wp_nonce_field( 'wpsitechat_mod' );
		echo '<input type="hidden" name="action" value="wpsitechat_mod"><input type="hidden" name="do" value="' . esc_attr( $action ) . '">';
		foreach ( $fields as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		echo '<button type="submit" class="button button-small ' . esc_attr( $css_class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * Handles moderation actions.
	 */
	public static function moderate() {
		if ( ! WPSiteChat_Access::is_moderator() ) {
			wp_die( esc_html__( 'Access denied.', 'sd-on-chat' ), 403 );
		}
		check_admin_referer( 'wpsitechat_mod' );
		$me     = get_current_user_id();
		$do     = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$report = isset( $_POST['report'] ) ? absint( $_POST['report'] ) : 0;
		$user   = isset( $_POST['user'] ) ? absint( $_POST['user'] ) : 0;
		$tab    = 'reports';
		if ( ! $user && ! empty( $_POST['user_login'] ) ) {
			$login = sanitize_text_field( wp_unslash( $_POST['user_login'] ) );
			$u     = get_user_by( 'login', $login );
			$u     = $u ? $u : get_user_by( 'email', $login );
			$user  = $u ? (int) $u->ID : 0;
			$tab   = 'bans';
		}
		$error = '';
		switch ( $do ) {
			case 'resolve':
			case 'dismiss':
				if ( 'resolve' === $do && ! empty( $_POST['delete_message'] ) ) {
					$req = new WP_REST_Request( 'POST' );
					$req->set_param( 'id', $report );
					$req->set_param( 'delete_message', true );
					$req->set_param( 'status', 'resolved' );
					WPSiteChat_REST::resolve_report( $req );
				} else {
					WPSiteChat_Moderation::resolve( $report, $me, 'resolve' === $do ? 'resolved' : 'dismissed' );
				}
				break;
			case 'ban':
				$duration = isset( $_POST['duration'] ) ? sanitize_key( wp_unslash( $_POST['duration'] ) ) : '';
				$reason   = isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : '';
				$res      = WPSiteChat_Moderation::ban( $user, $me, $duration, $reason );
				if ( is_wp_error( $res ) ) {
					$error = $res->get_error_message();
				} elseif ( $report ) {
					WPSiteChat_Moderation::resolve( $report, $me, 'resolved' );
				}
				break;
			case 'unban':
				WPSiteChat_Moderation::unban( $user, $me );
				$tab = 'bans';
				break;
		}
		if ( $error ) {
			wp_die( esc_html( $error ), '', array( 'back_link' => true ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=wpsitechat-moderation&tab=' . $tab . '&updated=1' ) );
		exit;
	}

	/**
	 * Export page.
	 */
	public static function page_export() {
		global $wpdb;
		$convs = $wpdb->get_results( $wpdb->prepare( 'SELECT id, type, title, direct_key FROM %i ORDER BY type = %s DESC, id DESC LIMIT 1000', WPSiteChat_DB::table( 'conversations' ), 'global' ) );
		echo '<div class="wrap"><h1>' . esc_html__( 'Export chats (CSV)', 'sd-on-chat' ) . '</h1><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'wpsitechat_export' );
		echo '<input type="hidden" name="action" value="wpsitechat_export"><table class="form-table"><tr><th>' . esc_html__( 'Chat', 'sd-on-chat' ) . '</th><td><select name="conversation"><option value="0">' . esc_html__( 'All chats', 'sd-on-chat' ) . '</option>';
		foreach ( $convs as $c ) {
			$label = $c->title;
			if ( 'direct' === $c->type ) {
				$ids   = array_map( 'intval', explode( ':', (string) $c->direct_key ) );
				$label = implode(
					' ↔ ',
					array_map(
						static function ( $id ) {
							return WPSiteChat_Access::user_card( $id )['name'];
						},
						$ids
					)
				); // phpcs:ignore Generic.Functions.OpeningFunctionBraceKernighanRitchie,Generic.WhiteSpace.ScopeIndent
			}
			echo '<option value="' . (int) $c->id . '">' . esc_html( '#' . $c->id . ' ' . $label ) . '</option>';
		}
		echo '</select></td></tr><tr><th>' . esc_html__( 'From', 'sd-on-chat' ) . '</th><td><input type="date" name="from"></td></tr><tr><th>' . esc_html__( 'To', 'sd-on-chat' ) . '</th><td><input type="date" name="to"></td></tr></table>';
		submit_button( __( 'Download CSV', 'sd-on-chat' ) );
		echo '</form></div>';
	}

	/**
	 * Streams the CSV export.
	 */
	public static function export() {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'sd-on-chat' ), 403 );
		}
		check_admin_referer( 'wpsitechat_export' );
		$cid  = isset( $_POST['conversation'] ) ? absint( $_POST['conversation'] ) : 0;
		$from = isset( $_POST['from'] ) ? sanitize_text_field( wp_unslash( $_POST['from'] ) ) : '';
		$to   = isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '';
		$from = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ? $from . ' 00:00:00' : '1970-01-01 00:00:00';
		$to   = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ? $to . ' 23:59:59' : '9999-12-31 23:59:59';
		$m    = WPSiteChat_DB::table( 'messages' );
		$c    = WPSiteChat_DB::table( 'conversations' );
		$out  = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming output.
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="sd-on-chat-' . gmdate( 'Y-m-d' ) . '.csv"' );
		echo "\xEF\xBB\xBF"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- UTF-8 BOM for Excel.
		fputcsv( $out, array( 'message_id', 'chat_id', 'chat', 'date_utc', 'user_id', 'user', 'type', 'text', 'file', 'edited', 'deleted' ) );
		$last = 0;
		do {
			if ( $cid ) {
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT m.*, c.title, c.type AS ctype FROM %i m INNER JOIN %i c ON c.id = m.conversation_id WHERE m.id > %d AND m.conversation_id = %d AND m.created_at BETWEEN %s AND %s ORDER BY m.id LIMIT 1000', $m, $c, $last, $cid, $from, $to ) );
			} else {
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT m.*, c.title, c.type AS ctype FROM %i m INNER JOIN %i c ON c.id = m.conversation_id WHERE m.id > %d AND m.created_at BETWEEN %s AND %s ORDER BY m.id LIMIT 1000', $m, $c, $last, $from, $to ) );
			}
			foreach ( $rows as $r ) {
				$last = (int) $r->id;
				$user = WPSiteChat_Access::user_card( (int) $r->sender_id );
				$file = $r->file_id ? WPSiteChat_Files::get( (int) $r->file_id ) : null;
				$text = 'system' === $r->type ? $r->body : ( $r->deleted_at ? '' : $r->body );
				fputcsv( $out, array( $r->id, $r->conversation_id, 'direct' === $r->ctype ? 'direct' : self::csv_safe( $r->title ), $r->created_at, $r->sender_id, self::csv_safe( $user['name'] ), $r->type, self::csv_safe( $text ), self::csv_safe( $file ? $file->name : $r->sticker ), $r->edited_at ? 1 : 0, $r->deleted_at ? 1 : 0 ) );
			}
		} while ( count( $rows ) === 1000 ); // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Protects spreadsheet apps from formula injection.
	 *
	 * @param string $text Cell.
	 * @return string
	 */
	private static function csv_safe( $text ) {
		return preg_match( '/^[=+\-@\t\r]/', (string) $text ) ? "'" . $text : (string) $text;
	}
}
