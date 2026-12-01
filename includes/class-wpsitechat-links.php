<?php
/**
 * URLs in messages: blocked domains and Open Graph previews.
 *
 * @package SDONChat
 */

defined( 'ABSPATH' ) || exit;

/**
 * Link handling.
 */
class WPSiteChat_Links {

	const URL_REGEX = '~\b(?:https?://|www\.)[^\s<>"\'`]+~iu';

	/**
	 * URLs found in text (same rules as the client-side linkifier).
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	public static function extract_urls( $text ) {
		if ( ! preg_match_all( self::URL_REGEX, (string) $text, $m ) ) {
			return array();
		}
		$out = array();
		foreach ( $m[0] as $url ) {
			$url = rtrim( $url, '.,!?:;)]}*_' );
			if ( 0 === stripos( $url, 'www.' ) ) {
				$url = 'http://' . $url;
			}
			$url = esc_url_raw( $url, array( 'http', 'https' ) );
			if ( $url ) {
				$out[] = $url;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * First blocked domain mentioned in the text (with or without scheme).
	 *
	 * @param string $text Text.
	 * @return string|null
	 */
	public static function find_blocked( $text ) {
		$text = (string) $text;
		foreach ( WPSiteChat_Settings::blocked_domains() as $domain ) {
			$pattern = '~(?<![\p{L}\p{N}.-])(?:[\p{L}\p{N}-]+\.)*' . preg_quote( $domain, '~' ) . '(?![\p{L}\p{N}-]|\.[\p{L}\p{N}])~iu';
			if ( preg_match( $pattern, $text ) ) {
				return $domain;
			}
		}
		return null;
	}

	/**
	 * Cached preview row.
	 *
	 * @param int $id Preview ID.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', WPSiteChat_DB::table( 'link_previews' ), $id ) );
	}

	/**
	 * Preview for a URL: from cache or fetched (rate limited per user).
	 *
	 * @param string $url     URL.
	 * @param int    $user_id User requesting the fetch.
	 * @return object|null
	 */
	public static function preview( $url, $user_id = 0 ) {
		global $wpdb;
		$table = WPSiteChat_DB::table( 'link_previews' );
		$hash  = md5( $url );
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE url_hash = %s', $table, $hash ) );
		if ( $row && strtotime( $row->fetched_at . ' UTC' ) > time() - WEEK_IN_SECONDS ) {
			return '' !== $row->title || '' !== $row->description ? $row : null;
		}
		if ( ! WPSiteChat_Rate::hit( 'preview', 15, 60, $user_id ) ) {
			return $row;
		}
		$data = self::fetch( $url );
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (url_hash, url, title, description, image, site_name, fetched_at) VALUES (%s, %s, %s, %s, %s, %s, %s) ON DUPLICATE KEY UPDATE title = VALUES(title), description = VALUES(description), image = VALUES(image), site_name = VALUES(site_name), fetched_at = VALUES(fetched_at)',
				$table,
				$hash,
				$url,
				$data['title'],
				$data['description'],
				$data['image'],
				$data['site_name'],
				WPSiteChat_DB::now()
			)
		);
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE url_hash = %s', $table, $hash ) );
		return $row && ( '' !== $row->title || '' !== $row->description ) ? $row : null;
	}

	/**
	 * Downloads a page and parses Open Graph / Twitter Card / <title>.
	 *
	 * @param string $url URL.
	 * @return array
	 */
	public static function fetch( $url ) {
		$empty    = array(
			'title'       => '',
			'description' => '',
			'image'       => '',
			'site_name'   => '',
		);
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 4,
				'redirection'         => 3,
				'limit_response_size' => 512 * KB_IN_BYTES,
				'user-agent'          => 'Mozilla/5.0 (compatible; SD-ON Chat link preview; +' . home_url( '/' ) . ')',
				'headers'             => array( 'Accept' => 'text/html,application/xhtml+xml' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return $empty;
		}
		$type = (string) wp_remote_retrieve_header( $response, 'content-type' );
		if ( '' !== $type && false === stripos( $type, 'html' ) ) {
			return $empty;
		}
		$html = (string) wp_remote_retrieve_body( $response );
		if ( preg_match( '~charset=["\']?([\w-]+)~i', $type . ' ' . substr( $html, 0, 2048 ), $cm ) && 'utf-8' !== strtolower( $cm[1] ) && function_exists( 'mb_convert_encoding' ) ) {
			$converted = @mb_convert_encoding( $html, 'UTF-8', $cm[1] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unknown charsets.
			if ( false !== $converted ) {
				$html = $converted;
			}
		}
		$meta = array();
		if ( preg_match_all( '~<meta\s[^>]*>~i', $html, $tags ) ) {
			foreach ( $tags[0] as $tag ) {
				if ( preg_match( '~(?:property|name)\s*=\s*["\']([^"\']+)["\']~i', $tag, $k ) && preg_match( '~content\s*=\s*("([^"]*)"|\'([^\']*)\')~i', $tag, $v ) ) {
					$key = strtolower( trim( $k[1] ) );
					if ( ! isset( $meta[ $key ] ) ) {
						$meta[ $key ] = html_entity_decode( '' !== $v[2] ? $v[2] : ( isset( $v[3] ) ? $v[3] : '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
					}
				}
			}
		}
		$pick  = static function ( array $keys ) use ( $meta ) {
			foreach ( $keys as $key ) {
				if ( ! empty( $meta[ $key ] ) ) {
					return trim( $meta[ $key ] );
				}
			}
			return '';
		};
		$title = $pick( array( 'og:title', 'twitter:title' ) );
		if ( '' === $title && preg_match( '~<title[^>]*>(.*?)</title>~is', $html, $tm ) ) {
			$title = trim( html_entity_decode( $tm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		}
		$image = $pick( array( 'og:image', 'og:image:url', 'twitter:image', 'twitter:image:src' ) );
		if ( '' !== $image && ! preg_match( '~^https?://~i', $image ) ) {
			$image = WP_Http::make_absolute_url( $image, $url );
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		return array(
			'title'       => WPSiteChat_Messages::cut( wp_strip_all_tags( $title ), 200 ),
			'description' => WPSiteChat_Messages::cut( wp_strip_all_tags( $pick( array( 'og:description', 'twitter:description', 'description' ) ) ), 300 ),
			'image'       => esc_url_raw( $image, array( 'http', 'https' ) ),
			'site_name'   => WPSiteChat_Messages::cut( wp_strip_all_tags( $pick( array( 'og:site_name' ) ) ? $pick( array( 'og:site_name' ) ) : (string) $host ), 100 ),
		);
	}

	/**
	 * API representation.
	 *
	 * @param object|null $row Preview row.
	 * @return array|null
	 */
	public static function format( $row ) {
		if ( ! $row || ( '' === $row->title && '' === $row->description ) ) {
			return null;
		}
		return array(
			'url'         => $row->url,
			'title'       => $row->title,
			'description' => $row->description,
			'image'       => ( '' !== $row->image && WPSiteChat_Settings::get( 'preview_proxy' ) ) ? add_query_arg( 'wpsitechat_preview', (int) $row->id, home_url( '/' ) ) : $row->image,
			'site_name'   => $row->site_name,
		);
	}

	/**
	 * Whether the user can read a message that shows this preview.
	 *
	 * @param int $id      Preview ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function can_view( $id, $user_id ) {
		global $wpdb;
		if ( WPSiteChat_Access::is_moderator( $user_id ) ) {
			return true;
		}
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i m INNER JOIN %i p ON p.conversation_id = m.conversation_id AND p.user_id = %d WHERE m.preview_id = %d AND m.deleted_at IS NULL LIMIT 1', WPSiteChat_DB::table( 'messages' ), WPSiteChat_DB::table( 'participants' ), $user_id, $id ) );
	}

	/**
	 * Serves ?wpsitechat_preview=ID: the preview image fetched by the server, so readers' IPs stay private.
	 */
	public static function maybe_serve_image() {
		if ( ! isset( $_GET['wpsitechat_preview'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only image.
			return;
		}
		$id   = absint( wp_unslash( $_GET['wpsitechat_preview'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$row  = $id && is_user_logged_in() && WPSiteChat_Access::can_chat() && self::can_view( $id, get_current_user_id() ) ? self::get( $id ) : null;
		$dir  = WPSiteChat_Files::dir() . '/previews';
		$ext  = array(
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/gif'  => 'gif',
			'image/webp' => 'webp',
		);
		$path = '';
		$mime = '';
		if ( $row && '' !== $row->image ) {
			foreach ( $ext as $m => $e ) {
				if ( is_file( "$dir/$id.$e" ) ) {
					$path = "$dir/$id.$e";
					$mime = $m;
				}
			}
			if ( ! $path && ! get_transient( 'wpsitechat_pimg_' . $id ) ) {
				set_transient( 'wpsitechat_pimg_' . $id, 1, HOUR_IN_SECONDS );
				$res  = wp_safe_remote_get(
					$row->image,
					array(
						'timeout'             => 8,
						'redirection'         => 3,
						'limit_response_size' => 3 * MB_IN_BYTES,
						'user-agent'          => 'Mozilla/5.0 (compatible; SD-ON Chat)',
					)
				);
				$body = is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ? '' : wp_remote_retrieve_body( $res );
				$info = '' !== $body ? @getimagesizefromstring( $body ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- remote data.
				if ( $info && isset( $ext[ $info['mime'] ] ) ) {
					wp_mkdir_p( $dir );
					$path = "$dir/$id." . $ext[ $info['mime'] ];
					$mime = $info['mime'];
					file_put_contents( $path, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				}
			}
		}
		nocache_headers();
		if ( ! $path ) {
			status_header( 404 );
			exit;
		}
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		status_header( 200 );
		header( 'Content-Type: ' . $mime );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; sandbox" );
		header( 'Cache-Control: private, max-age=604800' );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming image.
		exit;
	}
}
