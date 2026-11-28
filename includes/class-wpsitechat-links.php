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
			'image'       => $row->image,
			'site_name'   => $row->site_name,
		);
	}
}
