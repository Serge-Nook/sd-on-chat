<?php
/**
 * Attachments: private storage outside the media library, served only to participants.
 *
 * @package SDONChat
 */

defined( 'ABSPATH' ) || exit;

/**
 * File storage.
 */
class WPSiteChat_Files {

	const FORBIDDEN_EXTENSIONS = array( 'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht', 'phps', 'cgi', 'pl', 'py', 'rb', 'asp', 'aspx', 'jsp', 'sh', 'bash', 'exe', 'dll', 'bat', 'cmd', 'com', 'msi', 'scr', 'vbs', 'js', 'mjs', 'html', 'htm', 'xhtml', 'shtml', 'svg', 'svgz', 'xml', 'htaccess', 'ini', 'swf' );

	const THUMB = 640;

	const MAX_PIXELS = 40000000;

	const INLINE_MIMES = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' );

	/**
	 * Storage directory.
	 *
	 * @return string
	 */
	public static function dir() {
		$upload = wp_upload_dir( null, false );
		return trailingslashit( $upload['basedir'] ) . 'sd-on-chat';
	}

	/**
	 * Creates the storage directory with web-access and PHP execution disabled.
	 */
	public static function protect_dir() {
		$dir = self::dir();
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		$files = array(
			'.htaccess'  => "# SD-ON Chat: files are served by WordPress after an access check.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n<IfModule mod_php.c>\n\tphp_flag engine off\n</IfModule>\nOptions -ExecCGI -Indexes\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization><handlers><clear /></handlers></system.webServer></configuration>\n",
		);
		foreach ( $files as $name => $content ) {
			$path = $dir . '/' . $name;
			if ( ! file_exists( $path ) ) {
				file_put_contents( $path, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- tiny static files.
			}
		}
	}

	/**
	 * Stores an uploaded file.
	 *
	 * @param array $file    Entry of $_FILES.
	 * @param int   $user_id Uploader.
	 * @param int   $cid     Conversation (0 = not yet attached, e.g. avatar for a new group).
	 * @return int|WP_Error
	 */
	public static function store_upload( array $file, $user_id, $cid = 0 ) {
		global $wpdb;
		if ( ! empty( $file['error'] ) || empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'wpsitechat_upload', __( 'The file could not be uploaded.', 'sd-on-chat' ), array( 'status' => 400 ) );
		}
		return self::store( $file['tmp_name'], (string) $file['name'], (int) $file['size'], $user_id, $cid, true );
	}

	/**
	 * Validates and moves a file into storage.
	 *
	 * @param string $tmp      Temporary path.
	 * @param string $name     Original file name.
	 * @param int    $size     Size in bytes.
	 * @param int    $user_id  Uploader.
	 * @param int    $cid      Conversation.
	 * @param bool   $uploaded Whether $tmp came from an HTTP upload.
	 * @return int|WP_Error
	 */
	public static function store( $tmp, $name, $size, $user_id, $cid = 0, $uploaded = false ) {
		global $wpdb;
		/**
		 * Lets an antivirus (e.g. ClamAV) reject a file: return WP_Error or false.
		 *
		 * @param true|WP_Error|false $ok      Result.
		 * @param string              $tmp     Temporary path.
		 * @param string              $name    Original name.
		 * @param int                 $user_id Uploader.
		 */
		$scan = apply_filters( 'wpsitechat_scan_file', true, $tmp, $name, $user_id );
		if ( true !== $scan ) {
			return is_wp_error( $scan ) ? $scan : new WP_Error( 'wpsitechat_virus', __( 'The file was rejected by the virus scanner.', 'sd-on-chat' ), array( 'status' => 415 ) );
		}
		$max = (float) WPSiteChat_Settings::get( 'max_file_mb' ) * MB_IN_BYTES;
		if ( $max > 0 && $size > $max ) {
			/* translators: %s: size in MB. */
			return new WP_Error( 'wpsitechat_too_big', sprintf( __( 'The file is too large (maximum %s MB).', 'sd-on-chat' ), WPSiteChat_Settings::get( 'max_file_mb' ) ), array( 'status' => 413 ) );
		}
		$name  = sanitize_file_name( wp_basename( $name ) );
		$parts = explode( '.', strtolower( $name ) );
		$ext   = count( $parts ) > 1 ? end( $parts ) : '';
		foreach ( $parts as $i => $part ) {
			if ( $i > 0 && in_array( $part, self::FORBIDDEN_EXTENSIONS, true ) ) {
				$ext = '';
			}
		}
		if ( '' === $ext || ! in_array( $ext, WPSiteChat_Settings::file_types(), true ) ) {
			return new WP_Error( 'wpsitechat_type', __( 'This file type is not allowed.', 'sd-on-chat' ), array( 'status' => 415 ) );
		}
		$check = wp_check_filetype_and_ext( $tmp, $name );
		$mime  = $check['type'] ? $check['type'] : 'application/octet-stream';
		if ( $check['ext'] && $check['ext'] !== $ext && ! ( 'jpeg' === $ext && 'jpg' === $check['ext'] ) ) {
			return new WP_Error( 'wpsitechat_type', __( 'This file type is not allowed.', 'sd-on-chat' ), array( 'status' => 415 ) );
		}
		$width  = 0;
		$height = 0;
		if ( in_array( $mime, self::INLINE_MIMES, true ) ) {
			$info = @getimagesize( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid images.
			if ( ! $info ) {
				return new WP_Error( 'wpsitechat_type', __( 'The image is damaged.', 'sd-on-chat' ), array( 'status' => 415 ) );
			}
			$width  = (int) $info[0];
			$height = (int) $info[1];
		}
		self::protect_dir();
		$rel  = gmdate( 'Y/m' ) . '/' . wp_generate_password( 32, false ) . '.bin';
		$path = self::dir() . '/' . $rel;
		wp_mkdir_p( dirname( $path ) );
		$moved = $uploaded ? move_uploaded_file( $tmp, $path ) : copy( $tmp, $path );
		if ( ! $moved ) {
			return new WP_Error( 'wpsitechat_upload', __( 'The file could not be uploaded.', 'sd-on-chat' ), array( 'status' => 500 ) );
		}
		$wpdb->insert(
			WPSiteChat_DB::table( 'files' ),
			array(
				'user_id'         => $user_id,
				'conversation_id' => $cid,
				'path'            => $rel,
				'name'            => $name,
				'mime'            => $mime,
				'size'            => (int) filesize( $path ),
				'width'           => $width,
				'height'          => $height,
				'created_at'      => WPSiteChat_DB::now(),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * File row.
	 *
	 * @param int $id File ID.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', WPSiteChat_DB::table( 'files' ), $id ) );
	}

	/**
	 * Assigns a file to a conversation.
	 *
	 * @param int $id  File ID.
	 * @param int $cid Conversation ID.
	 */
	public static function attach( $id, $cid ) {
		global $wpdb;
		$wpdb->update( WPSiteChat_DB::table( 'files' ), array( 'conversation_id' => $cid ), array( 'id' => $id ) );
	}

	/**
	 * Deletes a file from disk and DB.
	 *
	 * @param int $id File ID.
	 */
	public static function delete( $id ) {
		global $wpdb;
		$row = self::get( $id );
		if ( ! $row ) {
			return;
		}
		$path = self::dir() . '/' . $row->path;
		if ( file_exists( $path ) ) {
			wp_delete_file( $path );
		}
		foreach ( (array) glob( $path . '.thumb.*' ) as $thumb ) {
			wp_delete_file( $thumb );
		}
		$wpdb->delete( WPSiteChat_DB::table( 'files' ), array( 'id' => $id ) );
	}

	/**
	 * Download URL.
	 *
	 * @param int $id File ID.
	 * @return string
	 */
	public static function url( $id ) {
		return add_query_arg( 'wpsitechat_file', (int) $id, home_url( '/' ) );
	}

	/**
	 * API representation.
	 *
	 * @param object $row File row.
	 * @return array
	 */
	public static function format( $row ) {
		return array(
			'id'       => (int) $row->id,
			'name'     => $row->name,
			'mime'     => $row->mime,
			'size'     => (int) $row->size,
			'url'      => self::url( (int) $row->id ),
			'is_image' => in_array( $row->mime, self::INLINE_MIMES, true ),
			'thumb'    => in_array( $row->mime, self::INLINE_MIMES, true ) ? add_query_arg( 'size', 'thumb', self::url( (int) $row->id ) ) : '',
			'width'    => (int) $row->width,
			'height'   => (int) $row->height,
		);
	}

	/**
	 * Whether a user may download a file.
	 *
	 * @param object $row     File row.
	 * @param int    $user_id User ID.
	 * @return bool
	 */
	public static function can_view( $row, $user_id ) {
		if ( ! $user_id || ! WPSiteChat_Access::can_chat( $user_id ) ) {
			return false;
		}
		if ( (int) $row->user_id === (int) $user_id ) {
			return true;
		}
		if ( $row->conversation_id && WPSiteChat_Chats::is_participant( (int) $row->conversation_id, $user_id ) ) {
			return true;
		}
		return $row->conversation_id && WPSiteChat_Access::is_moderator( $user_id );
	}

	/**
	 * Reduced copy of a large image, created on first request; '' when the original should be used.
	 *
	 * @param object $row File row.
	 * @return string Path.
	 */
	public static function thumb_path( $row ) {
		$ext = array(
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/webp' => 'webp',
		);
		if ( ! isset( $ext[ $row->mime ] ) || max( (int) $row->width, (int) $row->height ) <= self::THUMB || (int) $row->width * (int) $row->height > self::MAX_PIXELS ) {
			return '';
		}
		$thumb = self::dir() . '/' . $row->path . '.thumb.' . $ext[ $row->mime ];
		if ( is_file( $thumb ) ) {
			return $thumb;
		}
		$editor = wp_get_image_editor( self::dir() . '/' . $row->path, array( 'mime_type' => $row->mime ) );
		if ( is_wp_error( $editor ) || is_wp_error( $editor->resize( self::THUMB, self::THUMB, false ) ) ) {
			return '';
		}
		$saved = $editor->save( $thumb, $row->mime );
		return ( is_wp_error( $saved ) || empty( $saved['path'] ) || ! is_file( $saved['path'] ) ) ? '' : $saved['path'];
	}

	/**
	 * Serves ?wpsitechat_file=ID.
	 */
	public static function maybe_serve() {
		if ( ! isset( $_GET['wpsitechat_file'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only download protected by an access check.
			return;
		}
		$id = absint( wp_unslash( $_GET['wpsitechat_file'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( self::url( $id ) ) );
			exit;
		}
		$row  = self::get( $id );
		$path = $row ? self::dir() . '/' . $row->path : '';
		if ( ! $row || ! self::can_view( $row, get_current_user_id() ) || ! is_file( $path ) ) {
			status_header( 404 );
			nocache_headers();
			exit;
		}
		$inline = in_array( $row->mime, self::INLINE_MIMES, true );
		$mime   = $row->mime;
		$thumb  = $inline && isset( $_GET['size'] ) && 'thumb' === $_GET['size'] ? self::thumb_path( $row ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $thumb ) {
			$path = $thumb;
			$type = wp_check_filetype( $thumb );
			$mime = $type['type'] ? $type['type'] : $mime;
		}
		$name = str_replace( array( '"', "\r", "\n" ), '', $row->name );
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		status_header( 200 );
		header( 'Content-Type: ' . ( $inline ? $mime : 'application/octet-stream' ) );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'Content-Disposition: ' . ( $inline ? 'inline' : 'attachment' ) . '; filename="' . $name . '"; filename*=UTF-8\'\'' . rawurlencode( $row->name ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; sandbox" );
		header( 'Cache-Control: private, max-age=86400' );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming download.
		exit;
	}

	/**
	 * Deletes files that were uploaded but never sent.
	 */
	public static function cleanup_orphans() {
		global $wpdb;
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT f.id FROM %i f LEFT JOIN %i m ON m.file_id = f.id LEFT JOIN %i c ON c.avatar_file = f.id WHERE m.id IS NULL AND c.id IS NULL AND f.created_at < %s LIMIT 500',
				WPSiteChat_DB::table( 'files' ),
				WPSiteChat_DB::table( 'messages' ),
				WPSiteChat_DB::table( 'conversations' ),
				WPSiteChat_DB::now( -DAY_IN_SECONDS )
			)
		);
		foreach ( $ids as $id ) {
			self::delete( (int) $id );
		}
	}
}
